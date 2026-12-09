-- =============================================================================
-- SDA Church Treasury App — Part 8: Teller desk, bulk receipt printing,
-- reconciliation by payment reference
-- Target: PostgreSQL 14+ (tested on 16). Run after 007.
--
-- 1. Teller statement and closing position
--    v_money_account_statement : every movement of a drawer, safe, bank or
--                                mobile money account with the balance before
--                                and after it (derived, never stored)
--    v_teller_day_totals       : what each teller collected per day, money
--                                account and payment method
--    teller_closing_position() : one screen for the teller before closing:
--                                collected today (cash / not cash), since the
--                                last close, voids pending, drawer balance
-- 2. Bulk receipt printing (thermal printer, receipts put in envelopes)
--    Select by date range or by one teller's day closure; every print is
--    recorded, so a reprint shows as copy 2, 3 ... with a reason.
-- 3. Reconciliation by payment reference
--    Non-cash receipts carry the bank slip / mobile money code (part 4,
--    receipts.payment_reference, required). Statement lines are matched to
--    receipts on that reference and the amount.
-- =============================================================================


-- =============================================================================
-- 1. TELLER STATEMENT AND CLOSING POSITION
-- =============================================================================

-- One row per journal entry that moved money in or out of a money account,
-- oldest first, with a running balance. A receipt split across several funds
-- is one row here (the old system showed one row per split).
CREATE VIEW v_money_account_statement WITH (security_invoker = true) AS
WITH moves AS (
    SELECT l.church_id, l.money_account_id, l.entry_id,
           e.entry_number, e.entry_date, e.posted_at, e.source_type, e.source_id, e.description,
           sum(l.debit - l.credit) AS amount               -- money accounts are assets
    FROM journal_lines l
    JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    WHERE l.money_account_id IS NOT NULL
    GROUP BY l.church_id, l.money_account_id, l.entry_id,
             e.entry_number, e.entry_date, e.posted_at, e.source_type, e.source_id, e.description
    HAVING sum(l.debit - l.credit) <> 0
)
SELECT m.church_id, m.money_account_id, ma.name AS money_account_name, ma.kind AS money_account_kind,
       m.entry_date, m.posted_at, m.entry_number, m.source_type, m.source_id,
       r.receipt_number, r.payment_method, r.payment_reference,
       coalesce(r.payer_name, trim(p.first_name || ' ' || p.last_name), m.description) AS description,
       CASE WHEN m.amount > 0 THEN m.amount END  AS money_in,
       CASE WHEN m.amount < 0 THEN -m.amount END AS money_out,
       sum(m.amount) OVER w - m.amount           AS balance_before,
       sum(m.amount) OVER w                      AS balance_after
FROM moves m
JOIN money_accounts ma ON ma.id = m.money_account_id
LEFT JOIN receipts r ON m.source_type = 'receipt' AND r.id = m.source_id
LEFT JOIN people   p ON p.id = r.person_id
WINDOW w AS (PARTITION BY m.church_id, m.money_account_id
             ORDER BY m.entry_date, m.posted_at, m.entry_number
             ROWS UNBOUNDED PRECEDING);

-- What each teller collected, per business day, money account and payment
-- method. Voided receipts are counted apart; a receipt with an open void
-- request still counts as collected until the void is approved.
CREATE VIEW v_teller_day_totals WITH (security_invoker = true) AS
SELECT r.church_id, r.issued_by AS teller_user_id, r.receipt_date AS business_date,
       r.money_account_id, ma.name AS money_account_name, ma.kind AS money_account_kind,
       r.payment_method,
       count(*) FILTER (WHERE r.status IN ('issued', 'void_requested'))                  AS receipts_count,
       coalesce(sum(r.total_amount) FILTER (WHERE r.status IN ('issued', 'void_requested')), 0) AS collected,
       count(*) FILTER (WHERE r.status = 'void_requested')                               AS void_requested_count,
       coalesce(sum(r.total_amount) FILTER (WHERE r.status = 'void_requested'), 0)        AS void_requested_total,
       count(*) FILTER (WHERE r.status = 'voided')                                       AS voided_count,
       coalesce(sum(r.total_amount) FILTER (WHERE r.status = 'voided'), 0)                AS voided_total
FROM receipts r
JOIN money_accounts ma ON ma.id = r.money_account_id
WHERE r.status <> 'draft'
GROUP BY r.church_id, r.issued_by, r.receipt_date, r.money_account_id, ma.name, ma.kind, r.payment_method;

-- The teller's closing screen. One row:
--   collected / cash / not cash  : receipts the teller issued on the day
--   since_last_close             : issued after the last close of that day
--                                  (all of the day when not closed yet)
--   void_requested_total         : included above, still waiting for a decision
--   drawer_balance               : money now in the cash drawers the teller
--                                  looks after (money_accounts.custodian_user_id)
-- Another teller's position needs 'tellers.supervise' (a supervisor).
CREATE OR REPLACE FUNCTION teller_closing_position(p_business_date  date DEFAULT church_today(),
                                                   p_teller_user_id uuid DEFAULT NULL)
RETURNS TABLE (teller_user_id uuid, business_date date,
               receipts_count int, collected numeric, cash_collected numeric, non_cash_collected numeric,
               since_last_close_count int, since_last_close_total numeric,
               void_requested_count int, void_requested_total numeric,
               drawer_balance numeric, last_closed_at timestamptz, times_closed int)
LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_teller uuid := coalesce(p_teller_user_id, current_app_user_id());
    v_close  teller_day_closures;
BEGIN
    IF v_teller IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'Only a supervisor can see another teller''s position';
    END IF;
    SELECT * INTO v_close FROM teller_day_closures c
    WHERE c.church_id = current_church_id() AND c.teller_user_id = v_teller
      AND c.business_date = p_business_date;

    RETURN QUERY
    SELECT v_teller, p_business_date,
           count(*)::int,
           coalesce(sum(r.total_amount), 0),
           coalesce(sum(r.total_amount) FILTER (WHERE r.payment_method = 'cash'), 0),
           coalesce(sum(r.total_amount) FILTER (WHERE r.payment_method <> 'cash'), 0),
           (count(*) FILTER (WHERE v_close.closed_at IS NULL OR r.issued_at > v_close.closed_at))::int,
           coalesce(sum(r.total_amount) FILTER (WHERE v_close.closed_at IS NULL OR r.issued_at > v_close.closed_at), 0),
           (count(*) FILTER (WHERE r.status = 'void_requested'))::int,
           coalesce(sum(r.total_amount) FILTER (WHERE r.status = 'void_requested'), 0),
           (SELECT coalesce(sum(b.balance), 0) FROM v_money_account_balances b
              JOIN money_accounts ma ON ma.id = b.money_account_id
             WHERE ma.church_id = current_church_id() AND ma.custodian_user_id = v_teller
               AND ma.kind = 'cash_drawer'),
           v_close.closed_at,
           v_close.times_closed::int
    FROM receipts r
    WHERE r.church_id = current_church_id() AND r.issued_by = v_teller
      AND r.receipt_date = p_business_date AND r.status IN ('issued', 'void_requested');
END $$;


-- =============================================================================
-- 2. BULK RECEIPT PRINTING
-- Givers get a paper receipt. After the day is closed the treasurer (or the
-- teller, for their own receipts) prints them in one run on a thermal
-- printer; they are cut and put in the givers' envelopes.
--
-- Who gets one (p_which):
--   'not_opted_out' (default) : every receipt with a giver (not anonymous),
--                               except people who asked to stop paper
--                               receipts (people.wants_paper_receipt = false)
--   'named'                   : every receipt with a giver, opted out or not
--   'all'                     : every receipt, anonymous ones too
-- What a run selects (create_receipt_print_run):
--   * by date range       : receipts dated p_date_from .. p_date_to,
--                           optionally for one teller
--   * by a teller closure : the receipts that teller issued on that business
--                           date (the same receipts the closure counted)
--   Only receipts that are 'issued' (not with a void pending, not voided).
--   By default only receipts of days the teller has already closed, so a
--   receipt is not put in an envelope and then voided the same day.
--   By default receipts already printed are left out; including them makes
--   reprints, which need a reason.
-- Every printed copy is a row in receipt_prints: copy 1 is the original,
-- copy 2 and later are reprints and the printout says COPY / NAKALA.
-- Nothing here can be edited or deleted.
-- =============================================================================
-- true by default: everyone gets a paper receipt; false stops them for this giver
ALTER TABLE people ADD COLUMN wants_paper_receipt boolean NOT NULL DEFAULT true;

CREATE TABLE receipt_print_runs (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL REFERENCES churches(id),
    run_number        text,                          -- from document_sequences ('print_run')
    selection         text NOT NULL CHECK (selection IN ('date_range', 'teller_closure', 'single')),
    date_from         date,
    date_to           date,
    teller_user_id    uuid REFERENCES users(id),     -- only this teller's receipts (NULL = all tellers)
    closure_id        uuid,                          -- selection 'teller_closure'
    which_receipts    text NOT NULL DEFAULT 'not_opted_out'
                      CHECK (which_receipts IN ('not_opted_out', 'named', 'all')),
    closed_days_only  boolean NOT NULL DEFAULT true,
    include_printed   boolean NOT NULL DEFAULT false,
    reprint_reason    text,                          -- required when reprints are included
    printer_name      text,                          -- 'Front desk thermal'
    receipts_count    int NOT NULL DEFAULT 0,
    requested_by      uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at        timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (church_id, run_number),
    CHECK (selection <> 'date_range'     OR (date_from IS NOT NULL AND date_to IS NOT NULL AND date_to >= date_from)),
    CHECK (selection <> 'teller_closure' OR closure_id IS NOT NULL),
    CHECK (NOT include_printed OR reprint_reason IS NOT NULL),
    FOREIGN KEY (church_id, closure_id) REFERENCES teller_day_closures (church_id, id)
);

CREATE TABLE receipt_prints (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL,
    receipt_id       uuid NOT NULL,
    run_id           uuid NOT NULL,
    seq              int NOT NULL,                   -- order in the run (envelope order)
    copy_number      smallint NOT NULL CHECK (copy_number >= 1),   -- 1 = original, 2+ = reprint
    reason           text,                           -- why it was reprinted
    printed_by       uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    printed_at       timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (receipt_id, copy_number),
    UNIQUE (run_id, seq),
    CHECK (copy_number = 1 OR reason IS NOT NULL),
    FOREIGN KEY (church_id, receipt_id) REFERENCES receipts (church_id, id),
    FOREIGN KEY (church_id, run_id)     REFERENCES receipt_print_runs (church_id, id)
);
CREATE INDEX receipt_prints_receipt_idx ON receipt_prints (church_id, receipt_id);

CREATE OR REPLACE FUNCTION receipt_prints_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    -- the only change ever made: a new run's receipt count, written once
    IF TG_TABLE_NAME = 'receipt_print_runs' AND TG_OP = 'UPDATE' AND OLD.receipts_count = 0
       AND (to_jsonb(NEW) - 'receipts_count') = (to_jsonb(OLD) - 'receipts_count') THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Print records are permanent and cannot be changed or deleted';
END $$;
CREATE TRIGGER trg_receipt_prints_guard BEFORE UPDATE OR DELETE ON receipt_prints
    FOR EACH ROW EXECUTE FUNCTION receipt_prints_guard();
CREATE TRIGGER trg_receipt_print_runs_guard BEFORE UPDATE OR DELETE ON receipt_print_runs
    FOR EACH ROW EXECUTE FUNCTION receipt_prints_guard();

-- The receipts a run would print (also the preview before printing).
CREATE OR REPLACE FUNCTION receipts_for_printing(p_date_from date, p_date_to date,
                                                 p_teller_user_id uuid, p_closure_id uuid,
                                                 p_which text, p_closed_days_only boolean,
                                                 p_include_printed boolean)
RETURNS TABLE (receipt_id uuid, seq int)
LANGUAGE sql STABLE AS $$
    WITH c AS (SELECT * FROM teller_day_closures
               WHERE id = p_closure_id AND church_id = current_church_id())
    SELECT r.id, (row_number() OVER (ORDER BY p.member_number NULLS LAST, p.last_name, p.first_name,
                                             r.receipt_date, r.receipt_number))::int
    FROM receipts r
    LEFT JOIN people p ON p.id = r.person_id
    WHERE r.church_id = current_church_id()
      AND r.status = 'issued'
      AND CASE WHEN p_closure_id IS NOT NULL
               THEN (r.issued_by, r.receipt_date) = (SELECT teller_user_id, business_date FROM c)
                    AND r.issued_at <= (SELECT closed_at FROM c)
               ELSE r.receipt_date BETWEEN p_date_from AND p_date_to
                    AND (p_teller_user_id IS NULL OR r.issued_by = p_teller_user_id) END
      AND CASE p_which WHEN 'not_opted_out' THEN r.payer_type <> 'anonymous'
                                                AND coalesce(p.wants_paper_receipt, true)
                       WHEN 'named'         THEN r.payer_type <> 'anonymous'
                       ELSE true END
      AND (NOT p_closed_days_only OR EXISTS (
               SELECT 1 FROM teller_day_closures d
               WHERE d.church_id = r.church_id AND d.teller_user_id = r.issued_by
                 AND d.business_date >= r.receipt_date AND d.closed_at >= r.issued_at))
      AND (p_include_printed OR NOT EXISTS (SELECT 1 FROM receipt_prints x WHERE x.receipt_id = r.id))
$$;

-- Make a print run and record every copy in it. Returns the run id; the app
-- then reads v_receipt_print_items for that run and sends it to the printer.
-- Give EITHER p_closure_id OR p_date_from + p_date_to.
-- A teller can print only their own receipts; any other selection needs
-- 'tellers.supervise' (a supervisor or treasurer).
CREATE OR REPLACE FUNCTION create_receipt_print_run(p_date_from        date    DEFAULT NULL,
                                                    p_date_to          date    DEFAULT NULL,
                                                    p_closure_id       uuid    DEFAULT NULL,
                                                    p_teller_user_id   uuid    DEFAULT NULL,
                                                    p_which            text    DEFAULT 'not_opted_out',
                                                    p_closed_days_only boolean DEFAULT true,
                                                    p_include_printed  boolean DEFAULT false,
                                                    p_reprint_reason   text    DEFAULT NULL,
                                                    p_printer_name     text    DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_teller  uuid := p_teller_user_id;
    v_close   teller_day_closures;
    v_run     uuid;
    v_n       int;
    v_from    date := p_date_from;
    v_to      date := p_date_to;
BEGIN
    IF current_church_id() IS NULL THEN RAISE EXCEPTION 'app.current_church_id is not set'; END IF;
    IF NOT has_permission('receipts.print') THEN
        RAISE EXCEPTION 'You do not have permission to print receipts';
    END IF;
    IF (p_closure_id IS NULL) = (p_date_from IS NULL OR p_date_to IS NULL) THEN
        RAISE EXCEPTION 'Choose either a teller day closure or a date range (from and to)';
    END IF;
    IF p_include_printed AND nullif(trim(p_reprint_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason to reprint receipts that were already printed';
    END IF;
    IF p_which NOT IN ('not_opted_out', 'named', 'all') THEN
        RAISE EXCEPTION 'Which receipts: not_opted_out, named or all';
    END IF;
    IF p_closure_id IS NOT NULL THEN
        SELECT * INTO v_close FROM teller_day_closures
        WHERE id = p_closure_id AND church_id = current_church_id();
        IF NOT FOUND THEN RAISE EXCEPTION 'Teller day closure not found'; END IF;
        v_teller := v_close.teller_user_id;
        v_from := v_close.business_date; v_to := v_close.business_date;
    END IF;
    -- a teller prints their own receipts; anything wider needs a supervisor
    IF v_teller IS NULL AND NOT has_permission('tellers.supervise') THEN
        v_teller := current_app_user_id();
    END IF;
    IF v_teller IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'You can print only your own receipts; a supervisor can print other tellers'' receipts';
    END IF;

    INSERT INTO receipt_print_runs (church_id, run_number, selection, date_from, date_to, teller_user_id,
        closure_id, which_receipts, closed_days_only, include_printed, reprint_reason, printer_name)
    VALUES (current_church_id(), next_document_number('print_run', church_today()),
        CASE WHEN p_closure_id IS NULL THEN 'date_range' ELSE 'teller_closure' END,
        v_from, v_to, v_teller, p_closure_id, p_which, p_closed_days_only,
        p_include_printed, nullif(trim(p_reprint_reason), ''), p_printer_name)
    RETURNING id INTO v_run;

    INSERT INTO receipt_prints (church_id, receipt_id, run_id, seq, copy_number, reason)
    SELECT current_church_id(), s.receipt_id, v_run, s.seq,
           1 + (SELECT count(*) FROM receipt_prints x WHERE x.receipt_id = s.receipt_id),
           CASE WHEN EXISTS (SELECT 1 FROM receipt_prints x WHERE x.receipt_id = s.receipt_id)
                THEN nullif(trim(p_reprint_reason), '') END
    FROM receipts_for_printing(v_from, v_to, v_teller, p_closure_id, p_which,
                               p_closed_days_only, p_include_printed) s;
    GET DIAGNOSTICS v_n = ROW_COUNT;
    IF v_n = 0 THEN
        RAISE EXCEPTION 'No receipts to print for that selection';
    END IF;
    UPDATE receipt_print_runs SET receipts_count = v_n WHERE id = v_run;
    RETURN v_run;
END $$;

-- Print one receipt at the desk (the giver is waiting). The first print is
-- the original; any later one is a reprint and needs a reason.
-- Returns the copy number.
CREATE OR REPLACE FUNCTION print_receipt(p_receipt_id uuid, p_reason text DEFAULT NULL,
                                         p_printer_name text DEFAULT NULL)
RETURNS int LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE r receipts; v_copy int; v_run uuid;
BEGIN
    IF NOT has_permission('receipts.print') THEN
        RAISE EXCEPTION 'You do not have permission to print receipts';
    END IF;
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id AND church_id = current_church_id();
    IF NOT FOUND THEN RAISE EXCEPTION 'Receipt not found'; END IF;
    IF r.issued_by IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'You can print only your own receipts';
    END IF;
    IF r.status <> 'issued' THEN
        RAISE EXCEPTION 'Receipt % is %; it cannot be printed', r.receipt_number, r.status;
    END IF;
    SELECT 1 + count(*) INTO v_copy FROM receipt_prints WHERE receipt_id = r.id;
    IF v_copy > 1 AND nullif(trim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Receipt % was already printed; give a reason for the reprint', r.receipt_number;
    END IF;
    INSERT INTO receipt_print_runs (church_id, run_number, selection, date_from, date_to, teller_user_id,
        which_receipts, closed_days_only, include_printed, reprint_reason, printer_name, receipts_count)
    VALUES (current_church_id(), next_document_number('print_run', church_today()), 'single',
        r.receipt_date, r.receipt_date, r.issued_by, 'all', false, v_copy > 1,
        CASE WHEN v_copy > 1 THEN trim(p_reason) END, p_printer_name, 1)
    RETURNING id INTO v_run;
    INSERT INTO receipt_prints (church_id, receipt_id, run_id, seq, copy_number, reason)
    VALUES (current_church_id(), r.id, v_run, 1, v_copy, CASE WHEN v_copy > 1 THEN trim(p_reason) END);
    RETURN v_copy;
END $$;

-- What the printer gets: one row per receipt in a run, in envelope order.
-- Every printed receipt carries the system's receipt number, which leads to
-- its receipt lines (receipt_lines.receipt_id) and its ledger entry
-- (receipts.journal_entry_id, printed as journal_entry_number). A non-cash
-- receipt also carries the bank / mobile money reference it was paid with,
-- which leads to the statement line (v_reference_reconciliation).
CREATE VIEW v_receipt_print_items WITH (security_invoker = true) AS
SELECT rp.church_id, rp.run_id, rp.seq, rp.copy_number, (rp.copy_number > 1) AS is_reprint,
       r.id AS receipt_id, r.receipt_number, je.entry_number AS journal_entry_number,
       r.receipt_date, r.report_date, r.total_amount, c.currency_code,
       r.payment_method, r.payment_reference, r.payment_reference_date,
       p.member_number,
       coalesce(trim(p.first_name || ' ' || p.last_name), h.name, g.name, r.payer_name) AS giver_name,
       (SELECT string_agg(coalesce(gc.name_local, gc.name) || ' ' ||
                          to_char(rl.amount, 'FM999,999,999,990.00'), E'\n' ORDER BY rl.line_no)
          FROM receipt_lines rl JOIN giving_categories gc ON gc.id = rl.category_id
         WHERE rl.receipt_id = r.id) AS lines,
       u.full_name AS issued_by_name, r.issued_at,
       rp.printed_at
FROM receipt_prints rp
JOIN receipts r    ON r.id = rp.receipt_id
JOIN churches c    ON c.id = r.church_id
LEFT JOIN journal_entries je ON je.id = r.journal_entry_id
LEFT JOIN people p     ON p.id = r.person_id
LEFT JOIN households h ON h.id = r.household_id
LEFT JOIN groups g     ON g.id = r.group_id
LEFT JOIN users u      ON u.id = r.issued_by;

-- Has a receipt been printed, how often, and was it voided afterwards?
CREATE VIEW v_receipt_print_status WITH (security_invoker = true) AS
SELECT r.church_id, r.id AS receipt_id, r.receipt_number, r.status,
       count(rp.id)                       AS times_printed,
       min(rp.printed_at)                 AS first_printed_at,
       max(rp.printed_at)                 AS last_printed_at,
       (count(rp.id) > 1)                 AS was_reprinted,
       (r.status = 'voided' AND count(rp.id) > 0) AS voided_after_print
FROM receipts r
LEFT JOIN receipt_prints rp ON rp.receipt_id = r.id
WHERE r.status <> 'draft'
GROUP BY r.church_id, r.id, r.receipt_number, r.status;


-- =============================================================================
-- 3. RECONCILIATION BY PAYMENT REFERENCE
-- Each non-cash receipt names the bank slip / mobile money code it was paid
-- with. When the bank or mobile money statement is loaded into
-- statement_lines (part 5), each receipt is looked up on the same money
-- account by that reference (compared without spaces, dashes or case):
--   reconciled        : the statement line is matched to this receipt
--   matched           : same reference and amount, not marked yet
--   amount_differs    : the reference is on the statement with another amount
--   not_on_statement  : the reference is not on any loaded statement line
-- match_statement_references() marks every exact match in one go.
-- =============================================================================
CREATE VIEW v_reference_reconciliation WITH (security_invoker = true) AS
SELECT r.church_id, r.money_account_id, ma.name AS money_account_name,
       r.id AS receipt_id, r.receipt_number, r.receipt_date, r.payment_reference_date,
       r.payment_method, r.payment_reference, r.total_amount, r.status AS receipt_status,
       s.id AS statement_line_id, s.statement_date, s.reference AS statement_reference,
       s.amount AS statement_amount,
       CASE WHEN s.id IS NULL                          THEN 'not_on_statement'
            WHEN s.matched_entry_id = r.journal_entry_id THEN 'reconciled'
            WHEN s.amount <> r.total_amount            THEN 'amount_differs'
            ELSE 'matched' END AS match_status
FROM receipts r
JOIN money_accounts ma ON ma.id = r.money_account_id
LEFT JOIN LATERAL (
    SELECT sl.* FROM statement_lines sl
    WHERE sl.church_id = r.church_id AND sl.money_account_id = r.money_account_id
      AND sl.reference_key = r.payment_reference_key
    ORDER BY (sl.matched_entry_id = r.journal_entry_id) DESC NULLS LAST,
             (sl.amount = r.total_amount) DESC,
             abs(sl.statement_date - coalesce(r.payment_reference_date, r.receipt_date))
    LIMIT 1) s ON true
WHERE r.payment_method <> 'cash' AND r.status IN ('issued', 'void_requested');

-- Money in on a statement that no receipt claims (someone deposited and
-- nobody receipted it, or the reference was typed wrongly).
-- Replaced in part 23 (023_...sql): also leaves out lines a deposit claims
CREATE VIEW v_statement_lines_without_receipt WITH (security_invoker = true) AS
SELECT sl.church_id, sl.money_account_id, sl.id AS statement_line_id, sl.statement_date,
       sl.reference, sl.description, sl.amount
FROM statement_lines sl
WHERE sl.amount > 0 AND sl.matched_entry_id IS NULL
  AND NOT EXISTS (SELECT 1 FROM receipts r
                  WHERE r.church_id = sl.church_id AND r.money_account_id = sl.money_account_id
                    AND r.payment_reference_key = sl.reference_key
                    AND r.status IN ('issued', 'void_requested'));

-- Mark every statement line whose reference and amount match exactly one
-- unmatched receipt on that account. Returns how many were matched.
-- Replaced in part 23 (023_...sql): also matches transfers and vouchers
CREATE OR REPLACE FUNCTION match_statement_references(p_money_account_id uuid,
                                                      p_from date DEFAULT NULL, p_to date DEFAULT NULL)
RETURNS int LANGUAGE plpgsql AS $$
DECLARE v_n int;
BEGIN
    IF NOT has_permission('bank.reconcile') THEN
        RAISE EXCEPTION 'You do not have permission to reconcile statements';
    END IF;
    UPDATE statement_lines sl
       SET matched_entry_id = r.journal_entry_id,
           reconciled_by    = current_app_user_id(),
           reconciled_at    = now()
      FROM receipts r
     WHERE sl.church_id = current_church_id()
       AND sl.money_account_id = p_money_account_id
       AND sl.matched_entry_id IS NULL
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
               AND d.matched_entry_id IS NULL) = 1;
    GET DIAGNOSTICS v_n = ROW_COUNT;
    RETURN v_n;
END $$;


-- =============================================================================
-- 4. RLS, audit, subscription lock, grants
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['receipt_print_runs', 'receipt_prints'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;
SELECT enable_subscription_lock('receipt_print_runs', 'receipt_prints');
-- the print functions write as the table owner and skip row-level security
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON receipt_print_runs
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();

SELECT enable_audit('receipt_print_runs');

GRANT SELECT ON receipt_print_runs, receipt_prints, v_money_account_statement, v_teller_day_totals,
                v_receipt_print_items, v_receipt_print_status, v_reference_reconciliation,
                v_statement_lines_without_receipt TO app_user;
-- print records come only from create_receipt_print_run / print_receipt
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON receipt_print_runs, receipt_prints FROM app_user;
GRANT EXECUTE ON FUNCTION teller_closing_position(date, uuid),
    create_receipt_print_run(date, date, uuid, uuid, text, boolean, boolean, text, text),
    print_receipt(uuid, text, text),
    match_statement_references(uuid, date, date) TO app_user;
REVOKE EXECUTE ON FUNCTION receipt_prints_guard() FROM PUBLIC;
-- preview of what a run would print (runs as the caller, row-level security applies)
GRANT EXECUTE ON FUNCTION receipts_for_printing(date, date, uuid, uuid, text, boolean, boolean) TO app_user;
