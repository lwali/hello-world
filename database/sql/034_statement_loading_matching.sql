-- =============================================================================
-- SDA Church Treasury App — Part 34: loading a bank or mobile money statement
-- and matching it to what is recorded.
-- Target: PostgreSQL 14+ (tested on 16). Run after 033.
--
-- Written with the Reconciliation screen and the first real statement layout
-- (a bank's Excel statement). Parts 5, 8 and 23 already had the statement
-- lines, matching by reference and the bank charge. What was missing:
--
-- 1. LOADING IS A STEP. load_statement(account, lines, format, ...) takes the
--    lines the screen read from the file and does the rest in the database:
--      * it needs 'bank.reconcile' and a bank or mobile money account;
--      * a statement that names another account number than the money account
--        has is refused;
--      * when the statement gives its opening and closing balance, the lines
--        must add up to them;
--      * a line already loaded is not loaded twice, so a statement for January
--        to March can follow one for January and February. Two lines of the
--        same day with the same reference and amount are both kept
--        (occurrence 1, 2 ...);
--      * each load is recorded in statement_imports (who, when, which file,
--        how many lines were new);
--      * what can be matched is matched at once.
--    remove_statement_load(import) takes back a load that went to the wrong
--    account, as long as none of its lines is matched.
--
--    The database does not know any bank's file layout. The screen reads the
--    file (app/Banking/Statements: one class per layout) and hands over
--    date, value date, description, reference, amount (+ in, - out) and the
--    balance after each line.
--
-- 2. A STATEMENT LINE IS THE BANK'S WORD. Loading and matching need
--    'bank.reconcile' on the table itself, not only in the steps. A line's
--    date, description, reference and amount cannot be changed, and a matched
--    line cannot be deleted.
--
-- 3. MATCHING GOES FURTHER THAN THE SAME REFERENCE.
--      * match_statement_references also marks a line whose reference is
--        close to a record's: the same number with or without leading zeros
--        (cheque 321 is 000000000321 at the bank), or one written inside the
--        other (the teller typed part of the bank's reference, or the number
--        is in the bank's description). Still only with the same amount, and
--        only when exactly one record and one line fit each other.
--      * statement_line_candidates(line) lists the records of the same amount
--        that are not matched yet: those with a close reference first, then
--        those dated near the line. match_statement_line(line, entry) is the
--        user saying which one it is; unmatch_statement_line(line, reason)
--        undoes a match.
--      * set_statement_line_aside(line, reason) puts a line out of the way
--        (money from before the church started here, for example) and
--        restore_statement_line(line) brings it back;
--        set_statement_lines_aside(account, before, reason) does it for
--        everything before a date.
--
-- 4. DOES THE BANK AGREE WITH THE BOOKS. statement_reconciliation(account,
--    as_of) gives the statement's balance and the ledger's, what is on the
--    statement and not in the books, what is in the books and not on the
--    statement (ledger_not_on_statement lists it), and anything left
--    unexplained. v_statement_lines is what the screen lists.
--
-- Who may: 'bank.reconcile' (the Treasurer) for everything here; recording a
-- charge also needs 'ledger.post', as before.
-- =============================================================================


-- =============================================================================
-- 1. THE TABLES
-- =============================================================================
CREATE TABLE statement_imports (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL REFERENCES churches(id),
    money_account_id  uuid NOT NULL,
    format            text NOT NULL,              -- the layout the screen read: 'nbc' ...
    file_name         text,
    period_from       date,
    period_to         date,
    opening_balance   numeric(14,2),
    closing_balance   numeric(14,2),
    line_count        int NOT NULL,               -- lines in the file
    new_line_count    int NOT NULL DEFAULT 0,     -- lines that were not loaded before
    matched_count     int NOT NULL DEFAULT 0,     -- lines matched as it was loaded
    loaded_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    loaded_at         timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id)
);
CREATE INDEX statement_imports_account_idx ON statement_imports (church_id, money_account_id, loaded_at);

ALTER TABLE statement_lines
    ADD COLUMN import_id        uuid,
    ADD COLUMN line_no          int,                     -- its place in the file
    ADD COLUMN value_date       date,
    ADD COLUMN balance_after    numeric(14,2),           -- as the statement shows it
    ADD COLUMN occurrence       int NOT NULL DEFAULT 1 CHECK (occurrence >= 1),
    ADD COLUMN matched_how      text CHECK (matched_how IN ('reference', 'close_reference', 'confirmed', 'charge')),
    ADD COLUMN set_aside_reason text,
    ADD COLUMN set_aside_by     uuid REFERENCES users(id),
    ADD COLUMN set_aside_at     timestamptz,
    ADD COLUMN note             text,                    -- why a match was undone
    ADD FOREIGN KEY (church_id, import_id) REFERENCES statement_imports (church_id, id);

UPDATE statement_lines sl
   SET matched_how = CASE WHEN (SELECT e.source_type FROM journal_entries e WHERE e.id = sl.matched_entry_id) = 'manual'
                          THEN 'charge' ELSE 'reference' END
 WHERE sl.matched_entry_id IS NOT NULL;

ALTER TABLE statement_lines
    ADD CONSTRAINT statement_lines_matched_how_set CHECK ((matched_entry_id IS NULL) = (matched_how IS NULL)),
    ADD CONSTRAINT statement_lines_aside_or_matched CHECK (set_aside_at IS NULL OR matched_entry_id IS NULL),
    ADD CONSTRAINT statement_lines_aside_reason CHECK (set_aside_at IS NULL OR nullif(btrim(set_aside_reason), '') IS NOT NULL);

-- The same line is loaded once. Part 5's rule compared the reference as
-- typed; this one compares it as letters and digits, and lets two lines of
-- one day with the same reference and amount stand (occurrence).
DO $$
DECLARE c text;
BEGIN
    FOR c IN SELECT conname FROM pg_constraint WHERE conrelid = 'statement_lines'::regclass AND contype = 'u' LOOP
        EXECUTE format('ALTER TABLE statement_lines DROP CONSTRAINT %I', c);
    END LOOP;
END $$;
CREATE UNIQUE INDEX statement_lines_once_uq
    ON statement_lines (church_id, money_account_id, statement_date, coalesce(reference_key, ''), amount, occurrence);
CREATE INDEX statement_lines_account_date_idx ON statement_lines (church_id, money_account_id, statement_date);
CREATE INDEX statement_lines_matched_idx ON statement_lines (matched_entry_id) WHERE matched_entry_id IS NOT NULL;

-- The bank's own columns do not change, and a matched line is not deleted.
CREATE OR REPLACE FUNCTION statement_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_bank text[] := ARRAY['church_id', 'money_account_id', 'statement_date', 'value_date', 'description',
                               'reference', 'amount', 'balance_after', 'import_id', 'line_no', 'occurrence', 'import_batch'];
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.matched_entry_id IS NOT NULL THEN
            RAISE EXCEPTION 'A matched statement line cannot be removed; undo the match first';
        END IF;
        RETURN OLD;
    END IF;
    IF jsonb_only(to_jsonb(NEW), v_bank) IS DISTINCT FROM jsonb_only(to_jsonb(OLD), v_bank) THEN
        RAISE EXCEPTION 'A statement line is the bank''s own record and cannot be changed';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_statement_lines_guard BEFORE UPDATE OR DELETE ON statement_lines
    FOR EACH ROW EXECUTE FUNCTION statement_lines_guard();

CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON statement_lines
    FOR EACH ROW EXECUTE FUNCTION permission_guard('bank.reconcile', 'load or reconcile a statement');
CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON statement_imports
    FOR EACH ROW EXECUTE FUNCTION permission_guard('bank.reconcile', 'load or reconcile a statement');


-- =============================================================================
-- 2. WHAT THE STATEMENT IS MATCHED TO
-- =============================================================================
-- Every record that should be on a bank or mobile money statement: a receipt
-- paid straight into the account, a posted transfer on its bank side, a paid
-- voucher not in cash. + money in, - money out. on_statement says whether a
-- statement line of that account is matched to it.
CREATE VIEW v_bank_records WITH (security_invoker = true) AS
SELECT x.*,
       EXISTS (SELECT 1 FROM statement_lines sl
                WHERE sl.matched_entry_id = x.journal_entry_id AND sl.money_account_id = x.money_account_id) AS on_statement
FROM (
    SELECT r.church_id, 'receipt'::text AS record_type, r.id AS record_id, r.receipt_number AS record_number,
           coalesce(r.payment_reference_date, r.receipt_date) AS record_date, r.money_account_id,
           r.payment_reference AS reference, r.payment_reference_key AS reference_key,
           r.total_amount AS signed_amount, r.journal_entry_id,
           coalesce(trim(p.first_name || ' ' || p.last_name), h.name, g.name, r.payer_name) AS description
    FROM receipts r
    LEFT JOIN people p     ON p.id = r.person_id
    LEFT JOIN households h ON h.id = r.household_id
    LEFT JOIN groups g     ON g.id = r.group_id
    WHERE r.status IN ('issued', 'void_requested') AND r.journal_entry_id IS NOT NULL
      AND is_bank_or_mobile(r.money_account_id)
    UNION ALL
    SELECT d.church_id, d.document_type, d.document_id, d.document_number, d.document_date, d.money_account_id,
           d.reference, d.reference_key, d.signed_amount, d.journal_entry_id, d.description
    FROM v_bank_documents d
    WHERE d.journal_entry_id IS NOT NULL
) x;

-- Is a record's reference the statement line's, or close to it?
--   p_line_key   the line's reference as letters and digits
--   p_line_text  the line's reference and description together, the same way
--   p_record_key the record's reference, the same way
CREATE OR REPLACE FUNCTION reference_close(p_line_key text, p_line_text text, p_record_key text) RETURNS boolean
LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
    SELECT p_record_key IS NOT NULL AND coalesce(
           p_line_key = p_record_key
        -- the same number with or without leading zeros
        OR (ltrim(p_line_key, '0') <> '' AND ltrim(p_line_key, '0') = ltrim(p_record_key, '0'))
        -- what was typed is inside the bank's reference or description
        OR (length(p_record_key) >= 6 AND position(p_record_key IN p_line_text) > 0)
        -- the bank's reference is inside what was typed
        OR (length(ltrim(p_line_key, '0')) >= 6 AND position(ltrim(p_line_key, '0') IN p_record_key) > 0),
        false)
$$;

-- Replaces part 23's function. As before: receipts, then transfers and
-- vouchers, by the same reference and amount. New: lines set aside are left
-- alone, how a line was matched is recorded, and a third pass marks a line
-- whose reference is close to exactly one record of the same amount that
-- fits no other line. Returns how many lines were marked.
CREATE OR REPLACE FUNCTION match_statement_references(p_money_account_id uuid,
                                                      p_from date DEFAULT NULL, p_to date DEFAULT NULL)
RETURNS int LANGUAGE plpgsql AS $$
DECLARE v_n int; v_m int; v_c int;
BEGIN
    IF NOT has_permission('bank.reconcile') THEN
        RAISE EXCEPTION 'You do not have permission to reconcile statements';
    END IF;
    UPDATE statement_lines sl
       SET matched_entry_id = r.journal_entry_id,
           matched_how      = 'reference',
           reconciled_by    = current_app_user_id(),
           reconciled_at    = now()
      FROM receipts r
     WHERE sl.church_id = current_church_id()
       AND sl.money_account_id = p_money_account_id
       AND sl.matched_entry_id IS NULL AND sl.set_aside_at IS NULL
       AND (p_from IS NULL OR sl.statement_date >= p_from)
       AND (p_to   IS NULL OR sl.statement_date <= p_to)
       AND r.church_id = sl.church_id AND r.money_account_id = sl.money_account_id
       AND r.payment_reference_key = sl.reference_key
       AND r.total_amount = sl.amount
       AND r.status IN ('issued', 'void_requested')
       -- only one line per receipt, and the receipt not already matched elsewhere
       AND NOT EXISTS (SELECT 1 FROM statement_lines o
                       WHERE o.matched_entry_id = r.journal_entry_id)
       AND (SELECT count(*) FROM statement_lines d
             WHERE d.church_id = sl.church_id AND d.money_account_id = sl.money_account_id
               AND d.reference_key = sl.reference_key AND d.amount = sl.amount
               AND d.matched_entry_id IS NULL AND d.set_aside_at IS NULL) = 1;
    GET DIAGNOSTICS v_n = ROW_COUNT;

    UPDATE statement_lines sl
       SET matched_entry_id = d.journal_entry_id,
           matched_how      = 'reference',
           reconciled_by    = current_app_user_id(),
           reconciled_at    = now()
      FROM v_bank_documents d
     WHERE sl.church_id = current_church_id()
       AND sl.money_account_id = p_money_account_id
       AND sl.matched_entry_id IS NULL AND sl.set_aside_at IS NULL
       AND (p_from IS NULL OR sl.statement_date >= p_from)
       AND (p_to   IS NULL OR sl.statement_date <= p_to)
       AND d.church_id = sl.church_id AND d.money_account_id = sl.money_account_id
       AND d.reference_key = sl.reference_key
       AND d.signed_amount = sl.amount
       -- a transfer between two bank accounts is on both statements: one line per account
       AND NOT EXISTS (SELECT 1 FROM statement_lines o
                       WHERE o.matched_entry_id = d.journal_entry_id AND o.money_account_id = sl.money_account_id)
       AND (SELECT count(*) FROM statement_lines x
             WHERE x.church_id = sl.church_id AND x.money_account_id = sl.money_account_id
               AND x.reference_key = sl.reference_key AND x.amount = sl.amount
               AND x.matched_entry_id IS NULL AND x.set_aside_at IS NULL) = 1
       AND (SELECT count(*) FROM v_bank_documents y
             WHERE y.church_id = sl.church_id AND y.money_account_id = sl.money_account_id
               AND y.reference_key = sl.reference_key AND y.signed_amount = sl.amount) = 1;
    GET DIAGNOSTICS v_m = ROW_COUNT;

    -- a close reference: exactly one record for the line and one line for the record
    WITH pairs AS (
        SELECT sl.id AS line_id, b.journal_entry_id
        FROM statement_lines sl
        JOIN v_bank_records b ON b.church_id = sl.church_id AND b.money_account_id = sl.money_account_id
                             AND b.signed_amount = sl.amount AND NOT b.on_statement
                             AND reference_close(sl.reference_key,
                                                 reference_key(coalesce(sl.reference, '') || coalesce(sl.description, '')),
                                                 b.reference_key)
        WHERE sl.church_id = current_church_id()
          AND sl.money_account_id = p_money_account_id
          AND sl.matched_entry_id IS NULL AND sl.set_aside_at IS NULL
          AND (p_from IS NULL OR sl.statement_date >= p_from)
          AND (p_to   IS NULL OR sl.statement_date <= p_to)
    ), once AS (
        SELECT line_id, journal_entry_id,
               count(*) OVER (PARTITION BY line_id)          AS records_for_line,
               count(*) OVER (PARTITION BY journal_entry_id) AS lines_for_record
        FROM pairs
    )
    UPDATE statement_lines sl
       SET matched_entry_id = o.journal_entry_id,
           matched_how      = 'close_reference',
           reconciled_by    = current_app_user_id(),
           reconciled_at    = now()
      FROM once o
     WHERE o.line_id = sl.id AND o.records_for_line = 1 AND o.lines_for_record = 1;
    GET DIAGNOSTICS v_c = ROW_COUNT;
    RETURN v_n + v_m + v_c;
END $$;

-- The records a line could be: the same amount on the same account, not on a
-- statement yet, with a close reference or dated within p_days of the line.
CREATE OR REPLACE FUNCTION statement_line_candidates(p_statement_line_id uuid, p_days int DEFAULT 10)
RETURNS TABLE (record_type text, record_id uuid, record_number text, record_date date, reference text,
               description text, amount numeric, journal_entry_id uuid, same_reference boolean)
LANGUAGE plpgsql STABLE AS $$
DECLARE sl statement_lines;
BEGIN
    PERFORM require_permission('bank.reconcile', 'reconcile a statement');
    SELECT * INTO sl FROM statement_lines WHERE id = p_statement_line_id AND church_id = current_church_id();
    IF sl.id IS NULL OR sl.matched_entry_id IS NOT NULL THEN RETURN; END IF;
    RETURN QUERY
    SELECT c.record_type, c.record_id, c.record_number, c.record_date, c.reference, c.description,
           c.signed_amount, c.journal_entry_id, c.close
    FROM (SELECT b.*, reference_close(sl.reference_key,
                                      reference_key(coalesce(sl.reference, '') || coalesce(sl.description, '')),
                                      b.reference_key) AS close
            FROM v_bank_records b
           WHERE b.church_id = sl.church_id AND b.money_account_id = sl.money_account_id
             AND b.signed_amount = sl.amount AND NOT b.on_statement) c
    WHERE c.close OR abs(c.record_date - sl.statement_date) <= p_days
    ORDER BY c.close DESC, abs(c.record_date - sl.statement_date), c.record_number
    LIMIT 10;
END $$;

-- The user says which record a line is. The amounts must be the same.
CREATE OR REPLACE FUNCTION match_statement_line(p_statement_line_id uuid, p_journal_entry_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE sl statement_lines; b record;
BEGIN
    PERFORM require_permission('bank.reconcile', 'reconcile a statement');
    PERFORM require_church_access();
    SELECT * INTO sl FROM statement_lines WHERE id = p_statement_line_id AND church_id = current_church_id() FOR UPDATE;
    IF sl.id IS NULL THEN RAISE EXCEPTION 'Statement line not found'; END IF;
    IF sl.matched_entry_id IS NOT NULL THEN RAISE EXCEPTION 'This statement line is already reconciled'; END IF;
    IF sl.set_aside_at IS NOT NULL THEN RAISE EXCEPTION 'This statement line is set aside; bring it back first'; END IF;
    SELECT * INTO b FROM v_bank_records r
     WHERE r.church_id = sl.church_id AND r.money_account_id = sl.money_account_id
       AND r.journal_entry_id = p_journal_entry_id
     LIMIT 1;
    IF b.journal_entry_id IS NULL THEN
        RAISE EXCEPTION 'That record is not a receipt, transfer or payment of this account';
    END IF;
    IF b.on_statement THEN RAISE EXCEPTION '% is already matched to another statement line', b.record_number; END IF;
    IF b.signed_amount <> sl.amount THEN
        RAISE EXCEPTION 'The amounts differ: the statement shows % and % is %', sl.amount, b.record_number, b.signed_amount;
    END IF;
    UPDATE statement_lines
       SET matched_entry_id = p_journal_entry_id, matched_how = 'confirmed',
           reconciled_by = current_app_user_id(), reconciled_at = now()
     WHERE id = sl.id;
END $$;

CREATE OR REPLACE FUNCTION unmatch_statement_line(p_statement_line_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE sl statement_lines;
BEGIN
    PERFORM require_permission('bank.reconcile', 'reconcile a statement');
    PERFORM require_church_access();
    SELECT * INTO sl FROM statement_lines WHERE id = p_statement_line_id AND church_id = current_church_id() FOR UPDATE;
    IF sl.id IS NULL THEN RAISE EXCEPTION 'Statement line not found'; END IF;
    IF sl.matched_entry_id IS NULL THEN RAISE EXCEPTION 'This statement line is not matched'; END IF;
    IF sl.matched_how = 'charge' THEN
        RAISE EXCEPTION 'This line was recorded as a bank charge; the charge is in the ledger and the match stays with it';
    END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for undoing the match'; END IF;
    UPDATE statement_lines
       SET matched_entry_id = NULL, matched_how = NULL, reconciled_by = NULL, reconciled_at = NULL,
           note = btrim(p_reason)
     WHERE id = sl.id;
END $$;

CREATE OR REPLACE FUNCTION set_statement_line_aside(p_statement_line_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE sl statement_lines;
BEGIN
    PERFORM require_permission('bank.reconcile', 'reconcile a statement');
    PERFORM require_church_access();
    SELECT * INTO sl FROM statement_lines WHERE id = p_statement_line_id AND church_id = current_church_id() FOR UPDATE;
    IF sl.id IS NULL THEN RAISE EXCEPTION 'Statement line not found'; END IF;
    IF sl.matched_entry_id IS NOT NULL THEN RAISE EXCEPTION 'This statement line is already reconciled'; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for setting the line aside'; END IF;
    UPDATE statement_lines
       SET set_aside_reason = btrim(p_reason), set_aside_by = current_app_user_id(), set_aside_at = now()
     WHERE id = sl.id;
END $$;

-- Everything on the account's statement before a date that is not matched:
-- the months before the church started here. Returns how many were set aside.
CREATE OR REPLACE FUNCTION set_statement_lines_aside(p_money_account_id uuid, p_before date, p_reason text) RETURNS int
LANGUAGE plpgsql AS $$
DECLARE v_n int;
BEGIN
    PERFORM require_permission('bank.reconcile', 'reconcile a statement');
    PERFORM require_church_access();
    IF p_before IS NULL THEN RAISE EXCEPTION 'Give the date before which the lines are set aside'; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for setting the line aside'; END IF;
    UPDATE statement_lines
       SET set_aside_reason = btrim(p_reason), set_aside_by = current_app_user_id(), set_aside_at = now()
     WHERE church_id = current_church_id() AND money_account_id = p_money_account_id
       AND statement_date < p_before AND matched_entry_id IS NULL AND set_aside_at IS NULL;
    GET DIAGNOSTICS v_n = ROW_COUNT;
    RETURN v_n;
END $$;

CREATE OR REPLACE FUNCTION restore_statement_line(p_statement_line_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE sl statement_lines;
BEGIN
    PERFORM require_permission('bank.reconcile', 'reconcile a statement');
    PERFORM require_church_access();
    SELECT * INTO sl FROM statement_lines WHERE id = p_statement_line_id AND church_id = current_church_id() FOR UPDATE;
    IF sl.id IS NULL THEN RAISE EXCEPTION 'Statement line not found'; END IF;
    IF sl.set_aside_at IS NULL THEN RAISE EXCEPTION 'This statement line is not set aside'; END IF;
    UPDATE statement_lines SET set_aside_reason = NULL, set_aside_by = NULL, set_aside_at = NULL WHERE id = sl.id;
END $$;

-- Replaces part 23's function. New: how the line was matched is recorded
-- ('charge'), a line set aside is refused, and a line may share its reference
-- with a transfer or voucher that is already matched to another line. A fund
-- that does not hold the charge is refused here, in plain words.
CREATE OR REPLACE FUNCTION record_bank_charge(p_statement_line_id uuid, p_fund_id uuid DEFAULT NULL,
                                              p_description text DEFAULT NULL, p_entry_date date DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE sl statement_lines; v_fund uuid; v_expense uuid; v_cash uuid; v_entry uuid; v_text text;
BEGIN
    PERFORM require_permission('bank.reconcile', 'record a bank charge');
    PERFORM require_permission('ledger.post', 'record a bank charge');
    SELECT * INTO sl FROM statement_lines WHERE id = p_statement_line_id AND church_id = current_church_id() FOR UPDATE;
    IF sl.id IS NULL THEN RAISE EXCEPTION 'Statement line not found'; END IF;
    IF sl.matched_entry_id IS NOT NULL THEN RAISE EXCEPTION 'This statement line is already reconciled'; END IF;
    IF sl.set_aside_at IS NOT NULL THEN RAISE EXCEPTION 'This statement line is set aside; bring it back first'; END IF;
    IF sl.amount >= 0 THEN RAISE EXCEPTION 'A charge is money out; this line is money in'; END IF;
    -- a voucher or transfer with this reference that is not on the statement yet is
    -- what the line is; one already matched to its own line is not (M-Pesa gives a
    -- settlement and its charge the same code)
    IF EXISTS (SELECT 1 FROM v_bank_records d WHERE d.money_account_id = sl.money_account_id
                  AND d.reference_key = sl.reference_key AND d.signed_amount < 0 AND NOT d.on_statement) THEN
        RAISE EXCEPTION 'A voucher or transfer already carries this reference; match it instead of recording a charge';
    END IF;
    v_fund := coalesce(p_fund_id, (SELECT id FROM funds WHERE church_id = sl.church_id
                                     AND fund_class = 'local_unrestricted' ORDER BY code LIMIT 1));
    IF v_fund IS NULL OR NOT EXISTS (SELECT 1 FROM funds WHERE id = v_fund AND church_id = sl.church_id) THEN
        RAISE EXCEPTION 'Say which fund bears the charge';
    END IF;
    -- the ledger refuses an overspent fund when the work is finished; say so now, in plain words
    IF fund_balance(v_fund) < -sl.amount THEN
        RAISE EXCEPTION 'The fund % holds %, which is less than the charge of %; choose another fund to bear it',
            (SELECT name FROM funds WHERE id = v_fund), fund_balance(v_fund), -sl.amount;
    END IF;
    SELECT id INTO v_expense FROM ledger_accounts WHERE church_id = sl.church_id AND system_tag = 'bank_charges';
    IF v_expense IS NULL THEN RAISE EXCEPTION 'The chart of accounts has no bank charges account (system tag bank_charges)'; END IF;
    SELECT ledger_account_id INTO v_cash FROM money_accounts WHERE id = sl.money_account_id;
    v_text := coalesce(nullif(btrim(p_description), ''), nullif(btrim(sl.description), ''), 'Bank charge')
              || coalesce(' (' || sl.reference || ')', '');

    INSERT INTO journal_entries (church_id, entry_date, source_type, description)
    VALUES (sl.church_id, coalesce(p_entry_date, sl.statement_date), 'manual', v_text)
    RETURNING id INTO v_entry;
    INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit, memo) VALUES
        (sl.church_id, v_entry, 1, v_expense, v_fund, NULL,                -sl.amount, 0, v_text),
        (sl.church_id, v_entry, 2, v_cash,    v_fund, sl.money_account_id, 0, -sl.amount, v_text);
    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry;
    UPDATE statement_lines
       SET matched_entry_id = v_entry, matched_how = 'charge',
           reconciled_by = current_app_user_id(), reconciled_at = now()
     WHERE id = sl.id;
    RETURN v_entry;
END $$;


-- =============================================================================
-- 3. LOADING A STATEMENT
-- =============================================================================
-- p_lines: [{"date": "2027-01-04", "value_date": "2027-01-04", "description": "...",
--            "reference": "...", "amount": -7500, "balance": 120000}, ...] in the
-- file's order. amount is + for money in and - for money out. value_date,
-- description, reference and balance may be missing.
-- Returns {"import_id", "lines", "new_lines", "already_loaded", "matched"};
-- import_id is null when every line was loaded before.
CREATE OR REPLACE FUNCTION load_statement(p_money_account_id uuid, p_lines jsonb, p_format text,
                                          p_file_name text DEFAULT NULL, p_account_number text DEFAULT NULL,
                                          p_period_from date DEFAULT NULL, p_period_to date DEFAULT NULL,
                                          p_opening_balance numeric DEFAULT NULL, p_closing_balance numeric DEFAULT NULL)
RETURNS jsonb LANGUAGE plpgsql AS $$
DECLARE
    ma money_accounts;
    v_import uuid; v_count int; v_bad int; v_sum numeric; v_first date; v_last date;
    v_new int; v_matched int := 0; v_theirs text; v_ours text;
BEGIN
    PERFORM require_permission('bank.reconcile', 'load a statement');
    PERFORM require_church_access();
    SELECT * INTO ma FROM money_accounts WHERE id = p_money_account_id AND church_id = current_church_id();
    IF ma.id IS NULL THEN RAISE EXCEPTION 'Money account not found'; END IF;
    IF ma.kind NOT IN ('bank', 'mobile_money') THEN
        RAISE EXCEPTION 'A statement is loaded for a bank or mobile money account; % is neither', ma.name;
    END IF;
    IF nullif(btrim(p_format), '') IS NULL THEN RAISE EXCEPTION 'Say which layout the statement has'; END IF;
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' OR jsonb_array_length(p_lines) = 0 THEN
        RAISE EXCEPTION 'The statement has no lines';
    END IF;

    -- the statement names its account: it must be this one
    v_theirs := regexp_replace(coalesce(p_account_number, ''), '[\s-]', '', 'g');
    v_ours   := regexp_replace(coalesce(ma.account_number, ''), '[\s-]', '', 'g');
    IF v_theirs ~ '^[0-9]{5,}$' AND v_ours ~ '^[0-9]{5,}$' AND v_theirs <> v_ours THEN
        RAISE EXCEPTION 'This statement is for account %; % is account %', v_theirs, ma.name, v_ours;
    END IF;

    SELECT count(*), count(*) FILTER (WHERE x.date IS NULL OR x.amount IS NULL OR x.amount = 0),
           sum(x.amount), min(x.date), max(x.date)
      INTO v_count, v_bad, v_sum, v_first, v_last
      FROM jsonb_to_recordset(p_lines) AS x(date date, amount numeric);
    IF v_bad > 0 THEN
        RAISE EXCEPTION 'Every statement line needs its date and an amount that is not zero';
    END IF;
    IF v_last > church_today() THEN
        RAISE EXCEPTION 'The statement has a line dated %, which is after today', v_last;
    END IF;
    IF p_opening_balance IS NOT NULL AND p_closing_balance IS NOT NULL
       AND p_opening_balance + v_sum <> p_closing_balance THEN
        RAISE EXCEPTION 'The statement does not add up: it opens with % and its lines come to %, but it closes with %',
            p_opening_balance, v_sum, p_closing_balance;
    END IF;

    INSERT INTO statement_imports (church_id, money_account_id, format, file_name, period_from, period_to,
                                   opening_balance, closing_balance, line_count)
    VALUES (ma.church_id, ma.id, btrim(p_format), nullif(btrim(p_file_name), ''),
            coalesce(p_period_from, v_first), coalesce(p_period_to, v_last),
            p_opening_balance, p_closing_balance, v_count)
    RETURNING id INTO v_import;

    INSERT INTO statement_lines (church_id, money_account_id, statement_date, value_date, description, reference,
                                 amount, balance_after, import_batch, import_id, line_no, occurrence)
    SELECT ma.church_id, ma.id, x.date, x.value_date, nullif(btrim(x.description), ''), nullif(btrim(x.reference), ''),
           x.amount, x.balance, nullif(btrim(p_file_name), ''), v_import, a.n::int,
           row_number() OVER (PARTITION BY x.date, reference_key(x.reference), x.amount ORDER BY a.n)::int
    FROM jsonb_array_elements(p_lines) WITH ORDINALITY AS a(line, n),
         jsonb_to_record(a.line) AS x(date date, value_date date, description text, reference text,
                                      amount numeric, balance numeric)
    ORDER BY a.n
    ON CONFLICT (church_id, money_account_id, statement_date, coalesce(reference_key, ''), amount, occurrence)
    DO NOTHING;
    GET DIAGNOSTICS v_new = ROW_COUNT;

    IF v_new = 0 THEN
        DELETE FROM statement_imports WHERE id = v_import;
        v_import := NULL;
    ELSE
        v_matched := match_statement_references(ma.id);
        UPDATE statement_imports SET new_line_count = v_new, matched_count = v_matched WHERE id = v_import;
    END IF;
    RETURN jsonb_build_object('import_id', v_import, 'lines', v_count, 'new_lines', v_new,
                              'already_loaded', v_count - v_new, 'matched', v_matched);
END $$;

-- Take back a load (it went to the wrong account). Refused once one of its
-- lines is matched. Returns how many lines were removed.
CREATE OR REPLACE FUNCTION remove_statement_load(p_import_id uuid) RETURNS int
LANGUAGE plpgsql AS $$
DECLARE i statement_imports; v_n int;
BEGIN
    PERFORM require_permission('bank.reconcile', 'remove a loaded statement');
    PERFORM require_church_access();
    SELECT * INTO i FROM statement_imports WHERE id = p_import_id AND church_id = current_church_id() FOR UPDATE;
    IF i.id IS NULL THEN RAISE EXCEPTION 'That loaded statement was not found'; END IF;
    SELECT count(*) INTO v_n FROM statement_lines WHERE import_id = i.id AND matched_entry_id IS NOT NULL;
    IF v_n > 0 THEN
        RAISE EXCEPTION '% of its lines are matched; undo those matches before removing the statement', v_n;
    END IF;
    DELETE FROM statement_lines WHERE import_id = i.id;
    GET DIAGNOSTICS v_n = ROW_COUNT;
    DELETE FROM statement_imports WHERE id = i.id;
    RETURN v_n;
END $$;


-- =============================================================================
-- 4. WHAT THE SCREEN READS
-- =============================================================================
CREATE VIEW v_statement_lines WITH (security_invoker = true) AS
SELECT sl.church_id, sl.id, sl.money_account_id, sl.import_id, sl.line_no,
       sl.statement_date, sl.value_date, sl.description, sl.reference, sl.amount, sl.balance_after,
       CASE WHEN sl.matched_entry_id IS NOT NULL THEN 'matched'
            WHEN sl.set_aside_at IS NOT NULL     THEN 'set_aside'
            ELSE 'unmatched' END AS status,
       sl.matched_how, sl.matched_entry_id, e.entry_number, e.source_type::text AS matched_what,
       e.source_id AS matched_source_id, e.entry_date AS matched_date, e.description AS matched_description,
       coalesce(r.receipt_number, t.transfer_number, p.voucher_number) AS matched_number,
       sl.reconciled_at, ru.full_name AS reconciled_by_name,
       sl.set_aside_reason, sl.set_aside_at, au.full_name AS set_aside_by_name, sl.note,
       coalesce(i.loaded_at, '-infinity'::timestamptz) AS loaded_at
FROM statement_lines sl
LEFT JOIN statement_imports i ON i.id = sl.import_id
LEFT JOIN journal_entries e   ON e.id = sl.matched_entry_id
LEFT JOIN receipts r          ON e.source_type = 'receipt'  AND r.id = e.source_id
LEFT JOIN money_transfers t   ON e.source_type = 'transfer' AND t.id = e.source_id
LEFT JOIN payments p          ON e.source_type = 'payment'  AND p.id = e.source_id
LEFT JOIN users ru            ON ru.id = sl.reconciled_by
LEFT JOIN users au            ON au.id = sl.set_aside_by;

CREATE VIEW v_statement_imports WITH (security_invoker = true) AS
SELECT i.church_id, i.id, i.money_account_id, ma.name AS money_account_name, i.format, i.file_name,
       i.period_from, i.period_to, i.opening_balance, i.closing_balance,
       i.line_count, i.new_line_count, i.matched_count, i.loaded_at, u.full_name AS loaded_by_name,
       (SELECT count(*) FROM statement_lines sl WHERE sl.import_id = i.id AND sl.matched_entry_id IS NOT NULL) AS matched_now,
       (SELECT count(*) FROM statement_lines sl WHERE sl.import_id = i.id AND sl.matched_entry_id IS NULL
                                                  AND sl.set_aside_at IS NULL) AS unmatched_now
FROM statement_imports i
JOIN money_accounts ma ON ma.id = i.money_account_id
LEFT JOIN users u ON u.id = i.loaded_by;

-- Does the bank agree with the books on a date (default: the last statement
-- line's date)? NULL when no statement is loaded for the account.
--   statement_balance      what the statement shows after its last line up to the date
--   book_balance           what the ledger says the account held on the date
--   first_date             where the comparison starts: the first statement line that shows a balance
--   not_in_books           statement lines from there to the date not matched to a record
--   set_aside              of those, the lines set aside
--   not_on_statement       ledger entries on the account, from the first statement
--                          line's date to the date, that no statement line is matched to
--   start_difference       statement less ledger before the first statement line
--   unexplained            what is left of the difference after all of the above
CREATE OR REPLACE FUNCTION statement_reconciliation(p_money_account_id uuid, p_as_of date DEFAULT NULL)
RETURNS jsonb LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_first date; v_last date; v_as_of date;
    v_stmt numeric; v_stmt_start numeric; v_book numeric; v_book_start numeric;
    v_lines_n int; v_lines_in numeric; v_lines_out numeric; v_aside_n int; v_aside_net numeric;
    v_books_n int; v_books_in numeric; v_books_out numeric;
    v_matched_n int; v_diff numeric; v_start_diff numeric;
BEGIN
    IF NOT (has_permission('bank.reconcile') OR has_permission('ledger.view')) THEN
        PERFORM require_permission('bank.reconcile', 'see a reconciliation');
    END IF;
    SELECT min(statement_date), max(statement_date) INTO v_first, v_last
      FROM statement_lines WHERE church_id = current_church_id() AND money_account_id = p_money_account_id;
    IF v_first IS NULL THEN RETURN NULL; END IF;
    v_as_of := coalesce(p_as_of, v_last);
    -- the comparison starts where the statement first shows a balance
    v_first := coalesce((SELECT min(statement_date) FROM statement_lines
                          WHERE church_id = current_church_id() AND money_account_id = p_money_account_id
                            AND balance_after IS NOT NULL), v_first);

    SELECT l.balance_after INTO v_stmt FROM v_statement_lines l
     WHERE l.church_id = current_church_id() AND l.money_account_id = p_money_account_id
       AND l.statement_date <= v_as_of AND l.balance_after IS NOT NULL
     ORDER BY l.statement_date DESC, l.loaded_at DESC, l.line_no DESC NULLS LAST LIMIT 1;
    SELECT l.balance_after - l.amount INTO v_stmt_start FROM v_statement_lines l
     WHERE l.church_id = current_church_id() AND l.money_account_id = p_money_account_id
       AND l.balance_after IS NOT NULL
     ORDER BY l.statement_date, l.loaded_at, l.line_no NULLS FIRST LIMIT 1;

    SELECT coalesce(sum(jl.debit - jl.credit) FILTER (WHERE e.entry_date <= v_as_of), 0),
           coalesce(sum(jl.debit - jl.credit) FILTER (WHERE e.entry_date < v_first), 0)
      INTO v_book, v_book_start
      FROM journal_lines jl JOIN journal_entries e ON e.id = jl.entry_id AND e.status = 'posted'
     WHERE jl.church_id = current_church_id() AND jl.money_account_id = p_money_account_id;

    SELECT count(*) FILTER (WHERE matched_entry_id IS NULL),
           coalesce(sum(amount)  FILTER (WHERE matched_entry_id IS NULL AND amount > 0), 0),
           coalesce(sum(-amount) FILTER (WHERE matched_entry_id IS NULL AND amount < 0), 0),
           count(*) FILTER (WHERE set_aside_at IS NOT NULL),
           coalesce(sum(amount) FILTER (WHERE set_aside_at IS NOT NULL), 0),
           count(*) FILTER (WHERE matched_entry_id IS NOT NULL)
      INTO v_lines_n, v_lines_in, v_lines_out, v_aside_n, v_aside_net, v_matched_n
      FROM statement_lines
     WHERE church_id = current_church_id() AND money_account_id = p_money_account_id
       AND statement_date BETWEEN v_first AND v_as_of;

    SELECT count(*), coalesce(sum(x.net) FILTER (WHERE x.net > 0), 0), coalesce(sum(-x.net) FILTER (WHERE x.net < 0), 0)
      INTO v_books_n, v_books_in, v_books_out
      FROM (SELECT e.id, sum(jl.debit - jl.credit) AS net
              FROM journal_entries e JOIN journal_lines jl ON jl.entry_id = e.id
             WHERE e.church_id = current_church_id() AND e.status = 'posted'
               AND jl.money_account_id = p_money_account_id
               AND e.entry_date BETWEEN v_first AND v_as_of
             GROUP BY e.id) x
     WHERE x.net <> 0
       AND NOT EXISTS (SELECT 1 FROM statement_lines sl
                        WHERE sl.matched_entry_id = x.id AND sl.money_account_id = p_money_account_id);

    v_diff := v_stmt - v_book;
    v_start_diff := v_stmt_start - v_book_start;
    RETURN jsonb_build_object(
        'as_of', v_as_of, 'first_date', v_first, 'last_date', v_last,
        'statement_balance', v_stmt, 'book_balance', v_book, 'difference', v_diff,
        'matched', v_matched_n,
        'not_in_books', jsonb_build_object('count', v_lines_n, 'money_in', v_lines_in, 'money_out', v_lines_out),
        'set_aside', jsonb_build_object('count', v_aside_n, 'net', v_aside_net),
        'not_on_statement', jsonb_build_object('count', v_books_n, 'money_in', v_books_in, 'money_out', v_books_out),
        'start_difference', v_start_diff,
        'unexplained', v_diff - v_start_diff - (v_lines_in - v_lines_out) + (v_books_in - v_books_out));
END $$;


-- The ledger's movements of the account between two dates that no statement
-- line is matched to: what statement_reconciliation counts as not_on_statement,
-- line by line, in the words of the account statement (part 28).
CREATE OR REPLACE FUNCTION ledger_not_on_statement(p_money_account_id uuid, p_from date, p_to date)
RETURNS TABLE (journal_entry_id uuid, entry_date date, entry_number text, what text, source_id uuid,
               document_number text, transfer_kind text, detail text, reference text, other_account text,
               money_in numeric, money_out numeric)
LANGUAGE sql STABLE AS $$
    SELECT e.id, s.entry_date, s.entry_number, s.what, s.source_id, s.document_number, s.transfer_kind,
           s.detail, s.reference, s.other_account, s.money_in, s.money_out
    FROM money_account_statement(p_money_account_id, p_from, p_to) s
    JOIN journal_entries e ON e.church_id = current_church_id() AND e.entry_number = s.entry_number
    WHERE NOT EXISTS (SELECT 1 FROM statement_lines sl
                       WHERE sl.matched_entry_id = e.id AND sl.money_account_id = p_money_account_id)
    ORDER BY s.entry_date, s.entry_number
$$;


-- =============================================================================
-- 5. RLS, AUDIT, GRANTS
-- =============================================================================
ALTER TABLE statement_imports ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON statement_imports
    USING (church_id = current_church_id())
    WITH CHECK (church_id = current_church_id());
SELECT enable_audit('statement_imports');

GRANT SELECT, INSERT, UPDATE, DELETE ON statement_imports TO app_user;
GRANT SELECT ON v_bank_records, v_statement_lines, v_statement_imports TO app_user;

REVOKE EXECUTE ON FUNCTION statement_lines_guard(), reference_close(text, text, text),
    statement_line_candidates(uuid, int), match_statement_line(uuid, uuid), unmatch_statement_line(uuid, text),
    set_statement_line_aside(uuid, text), set_statement_lines_aside(uuid, date, text), restore_statement_line(uuid),
    load_statement(uuid, jsonb, text, text, text, date, date, numeric, numeric), remove_statement_load(uuid),
    statement_reconciliation(uuid, date), ledger_not_on_statement(uuid, date, date)
    FROM PUBLIC;
GRANT EXECUTE ON FUNCTION reference_close(text, text, text),
    statement_line_candidates(uuid, int), match_statement_line(uuid, uuid), unmatch_statement_line(uuid, text),
    set_statement_line_aside(uuid, text), set_statement_lines_aside(uuid, date, text), restore_statement_line(uuid),
    load_statement(uuid, jsonb, text, text, text, date, date, numeric, numeric), remove_statement_load(uuid),
    statement_reconciliation(uuid, date), ledger_not_on_statement(uuid, date, date)
    TO app_user;
