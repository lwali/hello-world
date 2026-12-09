-- =============================================================================
-- SDA Church Treasury App — Part 23: reconciliation also covers bank deposits,
-- payments by bank or mobile money, and bank charges; a batch is marked
-- deposited when its deposit is approved.
-- Target: PostgreSQL 14+ (tested on 16). Run after 022.
--
-- Finding 11 of the process flow review (approved 9 December 2026). Until now
-- only money in by receipt was matched to the bank or mobile money statement.
--
--   * The same reference rule as receipts.
--       - A transfer that touches a bank or mobile money account (a deposit,
--         a withdrawal) needs its reference (the slip or transaction number)
--         before it can be approved.
--       - A voucher not paid in cash needs its reference, or its cheque
--         number, before it can be paid. The reference or cheque number can
--         be filled in once on an approved or paid voucher that has none.
--       - References are compared as letters and digits only (reference_key),
--         and the same one cannot be used twice between the same accounts or
--         for two vouchers from the same account.
--   * match_statement_references(account) now also marks statement lines that
--     match a posted transfer into or out of the account, or a paid voucher
--     from it, by reference and amount. v_document_reconciliation shows each
--     transfer and voucher as reconciled, matched, amount_differs or
--     not_on_statement, as v_reference_reconciliation does for receipts.
--     v_statement_lines_unmatched lists what is left on a statement, money in
--     and money out.
--   * record_bank_charge(statement_line, fund, description): a charge the
--     bank or mobile operator took is posted from its statement line to
--     'Bank and mobile money charges' and the line is marked reconciled.
--     Needs 'bank.reconcile' and 'ledger.post'.
--   * link_batches_to_deposit(transfer, batches) names the counted batches a
--     deposit carries. They become 'deposited' when the transfer is approved
--     (at once if it already is), and are set free again if it is rejected
--     or cancelled.
-- =============================================================================

-- A reference as compared everywhere: upper case letters and digits only
CREATE OR REPLACE FUNCTION reference_key(p_reference text) RETURNS text
LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
    SELECT nullif(upper(regexp_replace(p_reference, '[^A-Za-z0-9]', '', 'g')), '')
$$;

CREATE OR REPLACE FUNCTION is_bank_or_mobile(p_money_account_id uuid) RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT EXISTS (SELECT 1 FROM money_accounts WHERE id = p_money_account_id AND kind IN ('bank', 'mobile_money'))
$$;


-- =============================================================================
-- 1. THE REFERENCE RULE
-- =============================================================================
CREATE OR REPLACE FUNCTION money_transfers_reference_check() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF reference_key(NEW.reference) IS NULL
       AND (is_bank_or_mobile(NEW.from_money_account_id) OR is_bank_or_mobile(NEW.to_money_account_id)) THEN
        RAISE EXCEPTION 'A transfer into or out of a bank or mobile money account needs its reference (the slip or transaction number) before it is approved';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_money_transfers_reference_check BEFORE UPDATE OF status ON money_transfers
    FOR EACH ROW WHEN (NEW.status = 'posted' AND OLD.status = 'pending_approval')
    EXECUTE FUNCTION money_transfers_reference_check();

CREATE UNIQUE INDEX money_transfers_reference_uq
    ON money_transfers (church_id, from_money_account_id, to_money_account_id, reference_key(reference))
    WHERE reference_key(reference) IS NOT NULL AND status IN ('pending_approval', 'posted');
CREATE INDEX money_transfers_reference_idx ON money_transfers (church_id, reference_key(reference))
    WHERE reference_key(reference) IS NOT NULL;

CREATE OR REPLACE FUNCTION payments_reference_check() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.method <> 'cash' AND reference_key(coalesce(NEW.reference, NEW.cheque_number)) IS NULL THEN
        RAISE EXCEPTION 'A payment by % needs its reference or cheque number before it is paid; enter it on the voucher', NEW.method;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payments_reference_check BEFORE UPDATE OF status ON payments
    FOR EACH ROW WHEN (NEW.status = 'paid' AND OLD.status = 'approved')
    EXECUTE FUNCTION payments_reference_check();

CREATE UNIQUE INDEX payments_reference_uq
    ON payments (church_id, money_account_id, method, reference_key(coalesce(reference, cheque_number)))
    WHERE method <> 'cash' AND reference_key(coalesce(reference, cheque_number)) IS NOT NULL
      AND status IN ('approved', 'paid');

-- Replaces part 15's guard: the reference or cheque number can be filled in
-- once on an approved or paid voucher (it is often known only after paying).
CREATE OR REPLACE FUNCTION payments_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_me   uuid := current_app_user_id();
    v_sum  numeric(14,2);
    v_step text[];      -- the columns the step being taken may change
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status NOT IN ('draft', 'pending_approval') THEN
            RAISE EXCEPTION 'Only a draft payment can be deleted';
        END IF;
        PERFORM payments_prepare_permission(OLD.kind);
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        PERFORM payments_prepare_permission(NEW.kind);
        IF NEW.status NOT IN ('draft', 'pending_approval') THEN
            RAISE EXCEPTION 'A payment voucher starts as a draft; it is approved with approve_payment and paid with post_payment';
        END IF;
        NEW.prepared_by := v_me;
        NEW.approved_by := NULL;  NEW.approved_at := NULL;  NEW.paid_by := NULL;  NEW.paid_at := NULL;
        NEW.journal_entry_id := NULL;  NEW.void_reason := NULL;  NEW.void_entry_id := NULL;
        RETURN NEW;
    END IF;

    IF OLD.status IN ('draft', 'pending_approval') AND NEW.status IN ('draft', 'pending_approval') THEN
        PERFORM payments_prepare_permission(OLD.kind);
        IF NEW.kind <> OLD.kind THEN PERFORM payments_prepare_permission(NEW.kind); END IF;
        IF jsonb_only(to_jsonb(NEW), ARRAY['prepared_by', 'approved_by', 'approved_at', 'paid_by', 'paid_at',
                                  'journal_entry_id', 'void_reason', 'void_entry_id'])
           IS DISTINCT FROM jsonb_only(to_jsonb(OLD), ARRAY['prepared_by', 'approved_by', 'approved_at', 'paid_by',
                                  'paid_at', 'journal_entry_id', 'void_reason', 'void_entry_id']) THEN
            RAISE EXCEPTION 'Who prepared, approved and paid a voucher is recorded by its steps, not typed in';
        END IF;
        RETURN NEW;
    ELSIF OLD.status IN ('draft', 'pending_approval') AND NEW.status = 'approved' THEN
        PERFORM require_permission('payments.approve', 'approve a payment');
        IF OLD.prepared_by IS NOT DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'A payment must be approved by someone other than the person who prepared it';
        END IF;
        SELECT coalesce(sum(amount), 0) INTO v_sum FROM payment_lines WHERE payment_id = OLD.id;
        IF v_sum <> OLD.total_amount THEN
            RAISE EXCEPTION 'Payment lines (%) do not match the total (%)', v_sum, OLD.total_amount;
        END IF;
        NEW.approved_by := v_me;  NEW.approved_at := now();
        v_step := ARRAY['status', 'approved_by', 'approved_at'];
    ELSIF OLD.status = 'approved' AND NEW.status = 'draft' THEN
        PERFORM require_permission('payments.approve', 'withdraw the approval of a payment');
        NEW.approved_by := NULL;  NEW.approved_at := NULL;
        v_step := ARRAY['status', 'approved_by', 'approved_at'];
    ELSIF OLD.status = 'approved' AND NEW.status = 'paid' THEN
        IF NOT (has_permission('payments.create') OR has_permission('payments.approve')) THEN
            PERFORM require_permission('payments.create', 'pay a voucher');
        END IF;
        IF NOT EXISTS (SELECT 1 FROM journal_entries e WHERE e.id = NEW.journal_entry_id AND e.status = 'posted'
                          AND e.source_type = 'payment' AND e.source_id = OLD.id) THEN
            RAISE EXCEPTION 'A voucher is paid only by post_payment, which posts it to the ledger';
        END IF;
        NEW.paid_by := v_me;  NEW.paid_at := now();
        v_step := ARRAY['status', 'paid_by', 'paid_at', 'journal_entry_id', 'voucher_number'];
    ELSIF OLD.status = 'paid' AND NEW.status = 'voided' THEN
        PERFORM require_permission('payments.approve', 'void a payment');
        IF nullif(btrim(NEW.void_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for voiding the payment'; END IF;
        IF NOT EXISTS (SELECT 1 FROM journal_entries e WHERE e.id = NEW.void_entry_id AND e.status = 'posted'
                          AND e.source_type = 'payment_void' AND e.source_id = OLD.id) THEN
            RAISE EXCEPTION 'A voucher is voided only by void_payment or void_payment_line';
        END IF;
        v_step := ARRAY['status', 'void_reason', 'void_entry_id'];
    ELSIF NEW.status = OLD.status THEN
        v_step := ARRAY[]::text[];
        -- the reference and the cheque number can be filled in once (part 23)
        IF OLD.status IN ('approved', 'paid') THEN
            IF NOT (has_permission('payments.create') OR has_permission('payments.approve')) THEN
                PERFORM require_permission('payments.create', 'change a voucher');
            END IF;
            IF OLD.reference IS NULL AND NEW.reference IS NOT NULL THEN v_step := v_step || 'reference'::text; END IF;
            IF OLD.cheque_number IS NULL AND NEW.cheque_number IS NOT NULL THEN v_step := v_step || 'cheque_number'::text; END IF;
        END IF;
    ELSE
        RAISE EXCEPTION 'Payment % cannot go from % to %', coalesce(OLD.voucher_number, OLD.id::text), OLD.status, NEW.status;
    END IF;

    IF (to_jsonb(NEW) - v_step) <> (to_jsonb(OLD) - v_step) THEN
        IF OLD.status IN ('paid', 'voided') THEN
            RAISE EXCEPTION 'Payment % is paid and cannot be changed; void it instead', OLD.voucher_number;
        END IF;
        RAISE EXCEPTION 'An approved voucher cannot be changed; withdraw the approval first (set it back to draft)';
    END IF;
    RETURN NEW;
END $$;


-- =============================================================================
-- 2. MATCHING TRANSFERS AND VOUCHERS TO THE STATEMENT
-- =============================================================================
-- What a paid voucher took out of its account: its lines that still stand
CREATE OR REPLACE FUNCTION payment_standing_amount(p_payment_id uuid) RETURNS numeric
LANGUAGE sql STABLE AS $$
    SELECT coalesce(sum(l.amount), 0)
    FROM payment_lines l LEFT JOIN payment_line_voids v ON v.payment_line_id = l.id
    WHERE l.payment_id = p_payment_id AND v.id IS NULL
$$;

-- Every posted transfer on its bank or mobile money side(s), and every paid
-- voucher not in cash, as the statement should show it: + money in, - money out.
CREATE VIEW v_bank_documents WITH (security_invoker = true) AS
SELECT t.church_id, 'transfer'::text AS document_type, t.id AS document_id, t.transfer_number AS document_number,
       t.transfer_date AS document_date, t.to_money_account_id AS money_account_id,
       t.reference, reference_key(t.reference) AS reference_key, t.amount AS signed_amount,
       t.journal_entry_id, t.description
FROM money_transfers t
WHERE t.status = 'posted' AND is_bank_or_mobile(t.to_money_account_id)
UNION ALL
SELECT t.church_id, 'transfer', t.id, t.transfer_number, t.transfer_date, t.from_money_account_id,
       t.reference, reference_key(t.reference), -t.amount, t.journal_entry_id, t.description
FROM money_transfers t
WHERE t.status = 'posted' AND is_bank_or_mobile(t.from_money_account_id)
UNION ALL
SELECT p.church_id, 'payment', p.id, p.voucher_number, p.payment_date, p.money_account_id,
       coalesce(p.reference, p.cheque_number), reference_key(coalesce(p.reference, p.cheque_number)),
       -payment_standing_amount(p.id), p.journal_entry_id, p.description
FROM payments p
WHERE p.status = 'paid' AND p.method <> 'cash';

CREATE VIEW v_document_reconciliation WITH (security_invoker = true) AS
SELECT d.church_id, d.money_account_id, ma.name AS money_account_name,
       d.document_type, d.document_id, d.document_number, d.document_date, d.description,
       d.reference, d.signed_amount AS amount,
       s.id AS statement_line_id, s.statement_date, s.reference AS statement_reference, s.amount AS statement_amount,
       CASE WHEN s.id IS NULL                            THEN 'not_on_statement'
            WHEN s.matched_entry_id = d.journal_entry_id THEN 'reconciled'
            WHEN s.amount <> d.signed_amount             THEN 'amount_differs'
            ELSE 'matched' END AS match_status
FROM v_bank_documents d
JOIN money_accounts ma ON ma.id = d.money_account_id
LEFT JOIN LATERAL (
    SELECT sl.* FROM statement_lines sl
    WHERE sl.church_id = d.church_id AND sl.money_account_id = d.money_account_id
      AND sl.reference_key = d.reference_key
    ORDER BY (sl.matched_entry_id = d.journal_entry_id) DESC NULLS LAST,
             (sl.amount = d.signed_amount) DESC,
             abs(sl.statement_date - d.document_date)
    LIMIT 1) s ON true;

-- Replaces part 8's view: money in that neither a receipt nor a deposit claims
CREATE OR REPLACE VIEW v_statement_lines_without_receipt WITH (security_invoker = true) AS
SELECT sl.church_id, sl.money_account_id, sl.id AS statement_line_id, sl.statement_date,
       sl.reference, sl.description, sl.amount
FROM statement_lines sl
WHERE sl.amount > 0 AND sl.matched_entry_id IS NULL
  AND NOT EXISTS (SELECT 1 FROM receipts r
                  WHERE r.church_id = sl.church_id AND r.money_account_id = sl.money_account_id
                    AND r.payment_reference_key = sl.reference_key
                    AND r.status IN ('issued', 'void_requested'))
  AND NOT EXISTS (SELECT 1 FROM v_bank_documents d
                  WHERE d.church_id = sl.church_id AND d.money_account_id = sl.money_account_id
                    AND d.reference_key = sl.reference_key AND d.signed_amount > 0);

-- Everything on a statement that is not reconciled yet, in and out, with the
-- record that carries the same reference, if any.
CREATE VIEW v_statement_lines_unmatched WITH (security_invoker = true) AS
SELECT sl.church_id, sl.money_account_id, ma.name AS money_account_name, sl.id AS statement_line_id,
       sl.statement_date, sl.reference, sl.description, sl.amount,
       CASE WHEN sl.amount > 0 THEN 'in' ELSE 'out' END AS direction,
       coalesce((SELECT 'receipt' FROM receipts r
                  WHERE r.church_id = sl.church_id AND r.money_account_id = sl.money_account_id
                    AND r.payment_reference_key = sl.reference_key AND r.status IN ('issued', 'void_requested') LIMIT 1),
                (SELECT d.document_type FROM v_bank_documents d
                  WHERE d.church_id = sl.church_id AND d.money_account_id = sl.money_account_id
                    AND d.reference_key = sl.reference_key LIMIT 1)) AS same_reference_on
FROM statement_lines sl
JOIN money_accounts ma ON ma.id = sl.money_account_id
WHERE sl.matched_entry_id IS NULL;

-- Replaces part 8's function: receipts as before, then transfers and vouchers.
-- A line is marked when its reference and amount match exactly one record on
-- that account that is not matched yet. Returns how many lines were marked.
CREATE OR REPLACE FUNCTION match_statement_references(p_money_account_id uuid,
                                                      p_from date DEFAULT NULL, p_to date DEFAULT NULL)
RETURNS int LANGUAGE plpgsql AS $$
DECLARE v_n int; v_m int;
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

    UPDATE statement_lines sl
       SET matched_entry_id = d.journal_entry_id,
           reconciled_by    = current_app_user_id(),
           reconciled_at    = now()
      FROM v_bank_documents d
     WHERE sl.church_id = current_church_id()
       AND sl.money_account_id = p_money_account_id
       AND sl.matched_entry_id IS NULL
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
               AND x.matched_entry_id IS NULL) = 1
       AND (SELECT count(*) FROM v_bank_documents y
             WHERE y.church_id = sl.church_id AND y.money_account_id = sl.money_account_id
               AND y.reference_key = sl.reference_key AND y.signed_amount = sl.amount) = 1;
    GET DIAGNOSTICS v_m = ROW_COUNT;
    RETURN v_n + v_m;
END $$;


-- =============================================================================
-- 3. BANK CHARGES
-- =============================================================================
-- A charge on the statement (money out that no voucher or transfer claims) is
-- posted as an expense of p_fund_id (default: the local church budget) and the
-- line is marked reconciled. Dated the statement's date; pass p_entry_date
-- when that month is already closed. Returns the journal entry.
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
    IF sl.amount >= 0 THEN RAISE EXCEPTION 'A charge is money out; this line is money in'; END IF;
    IF EXISTS (SELECT 1 FROM v_bank_documents d WHERE d.money_account_id = sl.money_account_id
                  AND d.reference_key = sl.reference_key AND d.signed_amount < 0) THEN
        RAISE EXCEPTION 'A voucher or transfer already carries this reference; match it instead of recording a charge';
    END IF;
    v_fund := coalesce(p_fund_id, (SELECT id FROM funds WHERE church_id = sl.church_id
                                     AND fund_class = 'local_unrestricted' ORDER BY code LIMIT 1));
    IF v_fund IS NULL OR NOT EXISTS (SELECT 1 FROM funds WHERE id = v_fund AND church_id = sl.church_id) THEN
        RAISE EXCEPTION 'Say which fund bears the charge';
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
       SET matched_entry_id = v_entry, reconciled_by = current_app_user_id(), reconciled_at = now()
     WHERE id = sl.id;
    RETURN v_entry;
END $$;


-- =============================================================================
-- 4. A BATCH IS DEPOSITED WHEN ITS DEPOSIT IS APPROVED
-- =============================================================================
-- Name the counted batches a deposit (or a hand-over to the safe) carries.
-- Needs 'batches.close' or 'transfers.create'. Returns how many were linked.
CREATE OR REPLACE FUNCTION link_batches_to_deposit(p_transfer_id uuid, p_batch_ids uuid[]) RETURNS int
LANGUAGE plpgsql AS $$
DECLARE t money_transfers; b collection_batches; v_n int := 0;
BEGIN
    IF NOT (has_permission('batches.close') OR has_permission('transfers.create')) THEN
        PERFORM require_permission('transfers.create', 'link a batch to its deposit');
    END IF;
    SELECT * INTO t FROM money_transfers WHERE id = p_transfer_id AND church_id = current_church_id();
    IF t.id IS NULL THEN RAISE EXCEPTION 'Transfer not found'; END IF;
    IF t.status NOT IN ('pending_approval', 'posted') THEN
        RAISE EXCEPTION 'Transfer % is %; a batch is linked to a deposit that is waiting or approved',
            coalesce(t.transfer_number, t.id::text), t.status;
    END IF;
    FOR b IN SELECT * FROM collection_batches
              WHERE id = ANY (p_batch_ids) AND church_id = current_church_id() ORDER BY id FOR UPDATE LOOP
        IF b.status = 'open' THEN
            RAISE EXCEPTION 'Batch % is not counted yet', coalesce(b.batch_number, b.label);
        END IF;
        IF b.deposit_transfer_id IS NOT NULL AND b.deposit_transfer_id <> t.id
           AND EXISTS (SELECT 1 FROM money_transfers o WHERE o.id = b.deposit_transfer_id
                          AND o.status IN ('pending_approval', 'posted')) THEN
            RAISE EXCEPTION 'Batch % already belongs to another deposit', coalesce(b.batch_number, b.label);
        END IF;
        IF b.status = 'deposited' AND t.status <> 'posted' THEN
            RAISE EXCEPTION 'Batch % is already deposited; link it to an approved deposit', coalesce(b.batch_number, b.label);
        END IF;
        UPDATE collection_batches
           SET deposit_transfer_id = t.id,
               status = CASE WHEN t.status = 'posted' THEN 'deposited' ELSE status END
         WHERE id = b.id;
        v_n := v_n + 1;
    END LOOP;
    IF v_n <> coalesce(cardinality(p_batch_ids), 0) THEN RAISE EXCEPTION 'A batch was not found'; END IF;
    RETURN v_n;
END $$;

CREATE OR REPLACE FUNCTION money_transfers_mark_batches() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.status = 'posted' THEN
        UPDATE collection_batches SET status = 'deposited'
         WHERE church_id = NEW.church_id AND deposit_transfer_id = NEW.id AND status IN ('counted', 'posted');
    ELSIF NEW.status IN ('rejected', 'cancelled') THEN
        UPDATE collection_batches SET deposit_transfer_id = NULL
         WHERE church_id = NEW.church_id AND deposit_transfer_id = NEW.id AND status <> 'deposited';
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_money_transfers_mark_batches AFTER UPDATE OF status ON money_transfers
    FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
    EXECUTE FUNCTION money_transfers_mark_batches();

-- a waiting deposit that is deleted lets its batches go
CREATE OR REPLACE FUNCTION money_transfers_unlink_batches() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    UPDATE collection_batches SET deposit_transfer_id = NULL
     WHERE church_id = OLD.church_id AND deposit_transfer_id = OLD.id;
    RETURN OLD;
END $$;
CREATE TRIGGER trg_money_transfers_unlink_batches BEFORE DELETE ON money_transfers
    FOR EACH ROW EXECUTE FUNCTION money_transfers_unlink_batches();

-- Each counted batch and where its money went
CREATE VIEW v_batch_deposits WITH (security_invoker = true) AS
SELECT b.church_id, b.id AS batch_id, b.batch_number, b.batch_date, b.label, b.status AS batch_status,
       b.counted_total, b.money_account_id, b.deposit_transfer_id,
       t.transfer_number, t.transfer_date, t.status AS transfer_status, t.reference AS deposit_reference,
       t.to_money_account_id AS deposited_to, ma.name AS deposited_to_name
FROM collection_batches b
LEFT JOIN money_transfers t ON t.id = b.deposit_transfer_id
LEFT JOIN money_accounts ma ON ma.id = t.to_money_account_id
WHERE b.status <> 'open';


-- =============================================================================
-- 5. GRANTS
-- =============================================================================
GRANT SELECT ON v_bank_documents, v_document_reconciliation, v_statement_lines_unmatched, v_batch_deposits TO app_user;
GRANT EXECUTE ON FUNCTION reference_key(text), is_bank_or_mobile(uuid), payment_standing_amount(uuid),
    record_bank_charge(uuid, uuid, text, date), link_batches_to_deposit(uuid, uuid[]) TO app_user;
