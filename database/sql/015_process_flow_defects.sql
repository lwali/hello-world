-- =============================================================================
-- SDA Church Treasury App — Part 15: the seven plain defects from the process
-- flow review (9 December 2026).
-- Target: PostgreSQL 14+ (tested on 16). Run after 014.
--
-- 1. Reversing a ledger entry is closed to the app. reverse_journal_entry can
--    no longer be called by app users; it is reached only through the steps
--    that own it (approve_receipt_void, reverse_manual_entry), each with its
--    own permission. Every posting is also tied to its document: a journal
--    entry of source 'receipt' is posted only for a draft receipt, a
--    'receipt_void' only for a receipt with an open void request, and so on
--    (journal_posting_check), and one document posts one entry.
-- 2. Every money step checks its permission in the database. The checks sit
--    in the tables' guard triggers, so they hold for the functions and for a
--    direct UPDATE alike: receipts (issue, ask for a void, approve or reject
--    it), collection batches (count), payment vouchers (prepare, approve,
--    pay, void), transfers between money accounts, moves between funds,
--    expense requests (ask, approve, reject), budgets (manage, approve),
--    accounting periods (close, reopen) and manual journal entries (post).
--    Each guard also records who did it from app.current_user_id, so the
--    maker and the checker cannot be typed in.
-- 3. Finished records are frozen: a posted, rejected or cancelled money
--    transfer; a counted batch; an approved voucher; an approved or
--    superseded budget and its lines; a decided expense request and its
--    lines; a closed accounting period. An expense request is approved only
--    by someone with 'expenses.approve', who is recorded.
-- 4. Rejecting a receipt void needs 'receipts.void.approve' and a reason, and
--    every void request, approval and rejection is written to
--    approval_actions.
-- 5. The church's own date (church_today) replaces the server's date. The
--    column defaults and next_document_number are changed here; the other
--    places are one-word corrections made in the earlier files themselves:
--    004 (pledge_date), 005 (payment, transfer and request dates), 006
--    (close_teller_day), 007 (church_has_service, the messaging rule,
--    v_church_subscriptions, subscribe_church, subscribe_default_package),
--    008 (teller_closing_position, print run numbers), 009 (v_my_groups).
-- 6. A member login stops working when the person is transferred out,
--    removed or marked deceased (with or without a date of death):
--    my_person_id and member_churches need a status of member or non-member.
--    grant_member_login (009) and complete_member_signup (011) refuse such a
--    person; those two conditions are corrected in their own files.
-- 7. A cash receipt in a collection batch must go into the batch's own drawer,
--    so the batch count compares like with like. A batch's drawer cannot be
--    changed once it holds cash receipts. (A bank or mobile money gift
--    recorded during the same service stays in the batch and in its own
--    account; the count only covers cash.)
--
-- Permission errors raise SQLSTATE 42501 (insufficient_privilege).
-- =============================================================================

CREATE OR REPLACE FUNCTION require_permission(p_code text, p_action text) RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT has_permission(p_code) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', p_action, p_code
            USING ERRCODE = 'insufficient_privilege';
    END IF;
END $$;

-- The same message the subscription lock gives; for SECURITY DEFINER steps,
-- which skip the row-level security policies that carry the lock.
-- p_finishing marks a step that only finishes work already open (deciding a
-- void). Today that makes no difference: a lapsed church can only read.
-- Part 18 lets such steps through for a few days after a lapse.
CREATE OR REPLACE FUNCTION require_church_access(p_finishing boolean DEFAULT false) RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF church_access() <> 'full' THEN
        RAISE EXCEPTION 'This church has no active platform subscription; it can only read its records';
    END IF;
END $$;

-- Only the named keys of a row, for comparing some columns of OLD and NEW
CREATE OR REPLACE FUNCTION jsonb_only(p_row jsonb, p_keys text[]) RETURNS jsonb
LANGUAGE sql IMMUTABLE AS $$
    SELECT coalesce(jsonb_object_agg(k, p_row -> k), '{}'::jsonb) FROM unnest(p_keys) AS k
$$;

ALTER TABLE approval_actions DROP CONSTRAINT approval_actions_action_check;
ALTER TABLE approval_actions ADD CONSTRAINT approval_actions_action_check CHECK (action IN
    ('submitted', 'approved', 'rejected', 'returned', 'commented', 'paid', 'voided', 'reversed', 'cancelled'));


-- =============================================================================
-- 1. THE LEDGER: who may post what, and reversing
-- =============================================================================
-- Called when a journal entry becomes posted. The permission belongs to the
-- step that posts it, and the document it names must be at that step.
CREATE OR REPLACE FUNCTION journal_posting_check(e journal_entries) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id(); v_ok boolean;
BEGIN
    CASE e.source_type::text
    WHEN 'manual', 'opening_balance', 'year_end' THEN
        PERFORM require_permission('ledger.post', 'post a journal entry');
    WHEN 'reversal' THEN
        PERFORM require_permission('ledger.post', 'reverse a journal entry');
        SELECT o.source_type IN ('manual', 'opening_balance') AND o.status = 'posted'
               AND o.reversed_by_entry_id IS NULL INTO v_ok
        FROM journal_entries o WHERE o.id = e.reverses_entry_id AND o.church_id = e.church_id;
        IF v_ok IS NOT TRUE THEN
            RAISE EXCEPTION 'Only a manual or opening balance entry is reversed this way; a receipt, payment or transfer is voided through its own step';
        END IF;
    WHEN 'receipt' THEN
        PERFORM require_permission('receipts.create', 'issue a receipt');
        IF NOT EXISTS (SELECT 1 FROM receipts r WHERE r.id = e.source_id AND r.church_id = e.church_id
                       AND r.status = 'draft') THEN
            RAISE EXCEPTION 'A receipt entry is posted only by issuing a draft receipt (post_receipt)';
        END IF;
    WHEN 'receipt_void' THEN
        PERFORM require_permission('receipts.void.approve', 'approve a receipt void');
        IF NOT EXISTS (SELECT 1 FROM receipts r WHERE r.id = e.source_id AND r.church_id = e.church_id
                       AND r.status = 'void_requested' AND r.journal_entry_id = e.reverses_entry_id
                       AND r.void_requested_by IS DISTINCT FROM v_me) THEN
            RAISE EXCEPTION 'A receipt is voided only by approving its void request, by someone other than the requester';
        END IF;
    WHEN 'payment' THEN
        IF NOT (has_permission('payments.create') OR has_permission('payments.approve')) THEN
            PERFORM require_permission('payments.create', 'pay a voucher');
        END IF;
        IF NOT EXISTS (SELECT 1 FROM payments p WHERE p.id = e.source_id AND p.church_id = e.church_id
                       AND p.status = 'approved') THEN
            RAISE EXCEPTION 'A payment entry is posted only by paying an approved voucher (post_payment)';
        END IF;
    WHEN 'payment_void' THEN
        PERFORM require_permission('payments.approve', 'void a payment');
        IF NOT EXISTS (SELECT 1 FROM payments p WHERE p.id = e.source_id AND p.church_id = e.church_id
                       AND p.status = 'paid') THEN
            RAISE EXCEPTION 'Only a paid voucher can be voided (void_payment, void_payment_line)';
        END IF;
    WHEN 'transfer' THEN
        PERFORM require_permission('transfers.approve', 'approve a transfer between money accounts');
        IF NOT EXISTS (SELECT 1 FROM money_transfers t WHERE t.id = e.source_id AND t.church_id = e.church_id
                       AND t.status = 'pending_approval' AND t.requested_by IS DISTINCT FROM v_me) THEN
            RAISE EXCEPTION 'A transfer is posted only by approving it, by someone other than the requester';
        END IF;
    WHEN 'fund_transfer' THEN
        PERFORM require_permission('funds.transfer.approve', 'approve moving money between funds');
        IF NOT EXISTS (SELECT 1 FROM fund_transfers t WHERE t.id = e.source_id AND t.church_id = e.church_id
                       AND t.status = 'pending_approval' AND t.requested_by IS DISTINCT FROM v_me) THEN
            RAISE EXCEPTION 'A fund transfer is posted only by approving it, by someone other than the requester';
        END IF;
    ELSE
        RAISE EXCEPTION 'Journal source % has no posting step', e.source_type;
    END CASE;
END $$;

-- Replaces part 3's trigger function: the same, plus journal_posting_check
-- at the moment an entry is posted.
-- Replaced in part 21 (021_...sql): creates the next fiscal year when needed; year-end entries
CREATE OR REPLACE FUNCTION journal_entries_before() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_status period_status_type;
BEGIN
    IF TG_OP = 'UPDATE' AND OLD.status = 'posted' THEN
        -- only the reversal link may change on a posted entry, and the report
        -- date of a receipt's entry when the treasurer moves that receipt to
        -- another Sabbath (move_receipt_report_date, part 4)
        IF (to_jsonb(NEW) - ARRAY['reversed_by_entry_id', 'report_date'])
           <> (to_jsonb(OLD) - ARRAY['reversed_by_entry_id', 'report_date']) THEN
            RAISE EXCEPTION 'Journal entry % is posted and cannot be changed; reverse it instead', OLD.entry_number;
        END IF;
        IF NEW.reversed_by_entry_id IS DISTINCT FROM OLD.reversed_by_entry_id
           AND (OLD.reversed_by_entry_id IS NOT NULL OR NOT EXISTS (
                    SELECT 1 FROM journal_entries x WHERE x.id = NEW.reversed_by_entry_id
                       AND x.church_id = OLD.church_id AND x.status = 'posted' AND x.reverses_entry_id = OLD.id)) THEN
            RAISE EXCEPTION 'Journal entry % is marked reversed only by its posted reversing entry', OLD.entry_number;
        END IF;
        IF NEW.report_date IS DISTINCT FROM OLD.report_date THEN
            IF OLD.source_type <> 'receipt' THEN
                RAISE EXCEPTION 'Journal entry % is posted; its report date cannot be changed', OLD.entry_number;
            END IF;
            PERFORM check_report_date_move(OLD.source_id, OLD.report_date, NEW.report_date);
        END IF;
        RETURN NEW;
    END IF;

    SELECT id, status INTO NEW.period_id, v_status
    FROM accounting_periods
    WHERE church_id = NEW.church_id AND NEW.entry_date BETWEEN start_date AND end_date;

    IF NEW.status = 'posted' THEN
        PERFORM journal_posting_check(NEW);
        IF NEW.period_id IS NULL THEN
            RAISE EXCEPTION 'No accounting period covers %; create the fiscal year first', NEW.entry_date;
        ELSIF v_status = 'closed' THEN
            RAISE EXCEPTION 'Accounting period for % is closed', NEW.entry_date;
        END IF;
        NEW.report_date := coalesce(NEW.report_date, default_report_date(NEW.church_id, NEW.entry_date));
        IF sabbath_is_closed(NEW.church_id, NEW.report_date) THEN
            RAISE EXCEPTION 'The report for Sabbath % is closed; post to a later Sabbath or reopen it', NEW.report_date;
        END IF;
        NEW.entry_number := coalesce(NEW.entry_number, next_document_number('journal', NEW.entry_date));
        NEW.posted_at    := now();
        NEW.posted_by    := current_app_user_id();
    END IF;
    RETURN NEW;
END $$;

-- one document, one posting
CREATE UNIQUE INDEX journal_entries_one_per_document ON journal_entries (church_id, source_type, source_id)
    WHERE status = 'posted' AND source_type IN ('receipt', 'receipt_void', 'payment', 'transfer', 'fund_transfer');

-- Reversing is no longer open to the app: it runs only inside the steps below.
REVOKE EXECUTE ON FUNCTION reverse_journal_entry(uuid, text, date, journal_source_type) FROM PUBLIC, app_user;

-- Reverse a manual or opening balance entry. Needs 'ledger.post' and a reason;
-- recorded in approval_actions.
CREATE OR REPLACE FUNCTION reverse_manual_entry(p_entry_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE e journal_entries; v_rev uuid;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('ledger.post', 'reverse a journal entry');
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for reversing the entry'; END IF;
    SELECT * INTO e FROM journal_entries WHERE id = p_entry_id AND church_id = current_church_id();
    IF e.id IS NULL THEN RAISE EXCEPTION 'Journal entry not found'; END IF;
    IF e.source_type NOT IN ('manual', 'opening_balance') THEN
        RAISE EXCEPTION 'Entry % comes from a % and is undone through that document''s own void step',
            e.entry_number, e.source_type;
    END IF;
    v_rev := reverse_journal_entry(e.id, btrim(p_reason), church_today(e.church_id), 'reversal');
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (e.church_id, 'journal_entry', e.id, 'reversed', btrim(p_reason));
    RETURN v_rev;
END $$;


-- =============================================================================
-- 2. RECEIPTS: issue, ask for a void, approve or reject it
-- =============================================================================
ALTER TABLE receipts
    ADD COLUMN void_rejected_by     uuid REFERENCES users(id),
    ADD COLUMN void_rejected_at     timestamptz,
    ADD COLUMN void_rejection_reason text;

-- Replaces part 4's guard. Issued receipts stay frozen; each change of status
-- now needs its permission, and who asked, approved or rejected is taken from
-- the signed-in user.
CREATE OR REPLACE FUNCTION receipts_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    -- (payment_reference_key is generated: it is NULL in NEW inside a BEFORE
    --  trigger, and it follows payment_reference, which stays frozen)
    v_void   text[] := ARRAY['void_reason', 'void_requested_by', 'void_requested_at',
                             'voided_by', 'voided_at', 'void_entry_id',
                             'void_rejected_by', 'void_rejected_at', 'void_rejection_reason'];
    v_frozen text[];
    v_me     uuid := current_app_user_id();
BEGIN
    v_frozen := v_void || ARRAY['status', 'notes', 'payment_reference_key'];
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft receipt can be deleted'; END IF;
        RETURN OLD;
    END IF;
    IF OLD.status <> 'draft'
       AND (to_jsonb(NEW) - v_frozen - ARRAY['report_date', 'report_date_reason', 'report_date_set_by'])
           <> (to_jsonb(OLD) - v_frozen - ARRAY['report_date', 'report_date_reason', 'report_date_set_by']) THEN
        RAISE EXCEPTION 'Receipt % is issued and cannot be changed; void it instead', OLD.receipt_number;
    END IF;
    IF OLD.status <> 'draft' AND (NEW.report_date, NEW.report_date_reason, NEW.report_date_set_by)
                                 IS DISTINCT FROM (OLD.report_date, OLD.report_date_reason, OLD.report_date_set_by) THEN
        IF OLD.status NOT IN ('issued', 'void_requested') THEN
            RAISE EXCEPTION 'Receipt % is voided; its report date cannot be changed', OLD.receipt_number;
        END IF;
        PERFORM check_report_date_move(OLD.id, OLD.report_date, NEW.report_date);
    END IF;

    IF NEW.status = OLD.status THEN
        -- no step is being taken: the void workflow columns stay as they are
        IF OLD.status <> 'draft' AND jsonb_only(to_jsonb(NEW), v_void) <> jsonb_only(to_jsonb(OLD), v_void) THEN
            RAISE EXCEPTION 'The void details of receipt % change only through its void steps', OLD.receipt_number;
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.status = 'draft' AND NEW.status = 'issued' THEN
        PERFORM require_permission('receipts.create', 'issue a receipt');
        IF NOT EXISTS (SELECT 1 FROM journal_entries e WHERE e.id = NEW.journal_entry_id AND e.status = 'posted'
                          AND e.source_type = 'receipt' AND e.source_id = NEW.id) THEN
            RAISE EXCEPTION 'A receipt is issued only by post_receipt, which posts it to the ledger';
        END IF;
        NEW.issued_by := v_me;
    ELSIF OLD.status = 'issued' AND NEW.status = 'void_requested' THEN
        PERFORM require_permission('receipts.void.request', 'ask for a receipt void');
        IF nullif(btrim(NEW.void_reason), '') IS NULL THEN
            RAISE EXCEPTION 'Give a reason for voiding receipt %', OLD.receipt_number;
        END IF;
        NEW.void_reason := btrim(NEW.void_reason);
        NEW.void_requested_by := v_me;  NEW.void_requested_at := now();
        NEW.void_rejected_by := NULL;   NEW.void_rejected_at := NULL;  NEW.void_rejection_reason := NULL;
    ELSIF OLD.status = 'void_requested' AND NEW.status = 'voided' THEN
        PERFORM require_permission('receipts.void.approve', 'approve a receipt void');
        IF OLD.void_requested_by IS NOT DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'A void must be approved by someone other than the requester';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM journal_entries e WHERE e.id = NEW.void_entry_id AND e.status = 'posted'
                          AND e.source_type = 'receipt_void' AND e.reverses_entry_id = OLD.journal_entry_id) THEN
            RAISE EXCEPTION 'A receipt is voided only by approve_receipt_void, which reverses it in the ledger';
        END IF;
        NEW.void_reason := OLD.void_reason;  NEW.void_requested_by := OLD.void_requested_by;
        NEW.void_requested_at := OLD.void_requested_at;
        NEW.voided_by := v_me;  NEW.voided_at := now();
    ELSIF OLD.status = 'void_requested' AND NEW.status = 'issued' THEN
        PERFORM require_permission('receipts.void.approve', 'reject a receipt void');
        IF nullif(btrim(NEW.void_rejection_reason), '') IS NULL THEN
            RAISE EXCEPTION 'Give a reason for rejecting the void of receipt %', OLD.receipt_number;
        END IF;
        NEW.void_rejection_reason := btrim(NEW.void_rejection_reason);
        NEW.void_rejected_by := v_me;  NEW.void_rejected_at := now();
        NEW.void_reason := OLD.void_reason;  NEW.void_requested_by := OLD.void_requested_by;
        NEW.void_requested_at := OLD.void_requested_at;
    ELSIF OLD.status = 'voided' THEN
        RAISE EXCEPTION 'A voided receipt cannot be reinstated';
    ELSE
        RAISE EXCEPTION 'Receipt % cannot go from % to %', coalesce(OLD.receipt_number, OLD.id::text), OLD.status, NEW.status;
    END IF;
    RETURN NEW;
END $$;

-- A receipt starts as a draft, entered by someone who may issue receipts.
-- Defect 7: a cash receipt in a batch goes into the batch's own drawer, and a
-- draft joins only a batch that is still open.
CREATE OR REPLACE FUNCTION receipts_entry_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE b collection_batches;
BEGIN
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('receipts.create', 'record a receipt');
        IF NEW.status <> 'draft' THEN
            RAISE EXCEPTION 'A receipt is entered as a draft and issued with post_receipt';
        END IF;
    END IF;
    IF NEW.batch_id IS NOT NULL AND NEW.status IN ('draft', 'issued')
       AND (TG_OP = 'INSERT' OR OLD.status = 'draft') THEN
        SELECT * INTO b FROM collection_batches WHERE id = NEW.batch_id;
        IF b.status <> 'open' THEN
            RAISE EXCEPTION 'The collection batch is already closed';
        END IF;
        IF NEW.payment_method = 'cash' AND NEW.money_account_id <> b.money_account_id THEN
            RAISE EXCEPTION 'A cash receipt in batch % must go into the batch''s own drawer (%)',
                coalesce(b.batch_number, b.label, b.id::text),
                (SELECT name FROM money_accounts WHERE id = b.money_account_id);
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_receipts_entry_guard BEFORE INSERT OR UPDATE ON receipts
    FOR EACH ROW EXECUTE FUNCTION receipts_entry_guard();

-- Every void request and its outcome goes into the approval trail
CREATE OR REPLACE FUNCTION receipts_void_trail() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.status = 'issued' AND NEW.status = 'void_requested' THEN
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (NEW.church_id, 'receipt', NEW.id, 'submitted', 'Void requested: ' || NEW.void_reason);
    ELSIF OLD.status = 'void_requested' AND NEW.status = 'voided' THEN
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (NEW.church_id, 'receipt', NEW.id, 'voided', NEW.void_reason);
    ELSIF OLD.status = 'void_requested' AND NEW.status = 'issued' THEN
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (NEW.church_id, 'receipt', NEW.id, 'rejected', 'Void rejected: ' || NEW.void_rejection_reason);
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_receipts_void_trail AFTER UPDATE OF status ON receipts
    FOR EACH ROW EXECUTE FUNCTION receipts_void_trail();

-- Replaces part 4's function. It now runs with the owner's rights, because
-- reversing is closed to the app; the permission, the church, the
-- subscription lock and the two-person rule are checked here and again in the
-- guards.
CREATE OR REPLACE FUNCTION approve_receipt_void(p_receipt_id uuid) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE r receipts; v_rev uuid;
BEGIN
    PERFORM require_church_access(true);
    PERFORM require_permission('receipts.void.approve', 'approve a receipt void');
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL OR r.status <> 'void_requested' THEN RAISE EXCEPTION 'No void request on this receipt'; END IF;
    IF r.void_requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'A void must be approved by someone other than the requester';
    END IF;
    v_rev := reverse_journal_entry(r.journal_entry_id, 'void receipt ' || r.receipt_number || ': ' || r.void_reason,
                                   church_today(r.church_id), 'receipt_void');
    UPDATE receipts SET status = 'voided', void_entry_id = v_rev WHERE id = r.id;
    RETURN v_rev;
END $$;

-- Rejecting takes a reason now (the old one-argument form is gone)
DROP FUNCTION reject_receipt_void(uuid);
CREATE OR REPLACE FUNCTION reject_receipt_void(p_receipt_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM require_church_access(true);
    PERFORM require_permission('receipts.void.approve', 'reject a receipt void');
    UPDATE receipts SET status = 'issued', void_rejection_reason = p_reason
     WHERE id = p_receipt_id AND church_id = current_church_id() AND status = 'void_requested';
    IF NOT FOUND THEN RAISE EXCEPTION 'No void request on this receipt'; END IF;
END $$;


-- =============================================================================
-- 3. COLLECTION BATCHES: counting needs 'batches.close'; a counted batch is frozen
-- =============================================================================
CREATE OR REPLACE FUNCTION collection_batches_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_sum numeric(14,2);
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'open' THEN RAISE EXCEPTION 'A counted batch cannot be deleted'; END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NOT (has_permission('receipts.create') OR has_permission('batches.close')) THEN
            PERFORM require_permission('receipts.create', 'open a collection batch');
        END IF;
        IF NEW.status <> 'open' THEN RAISE EXCEPTION 'A collection batch starts open and is counted with close_collection_batch'; END IF;
        RETURN NEW;
    END IF;

    IF OLD.status = 'open' AND NEW.status = 'open' THEN
        IF NEW.money_account_id <> OLD.money_account_id
           AND EXISTS (SELECT 1 FROM receipts r WHERE r.batch_id = OLD.id AND r.payment_method = 'cash') THEN
            RAISE EXCEPTION 'This batch already holds cash receipts; its drawer cannot be changed';
        END IF;
        RETURN NEW;
    ELSIF OLD.status = 'open' AND NEW.status = 'counted' THEN
        PERFORM require_permission('batches.close', 'count and close a collection batch');
        IF NEW.counted_by_2 IS NULL THEN
            RAISE EXCEPTION 'A batch is counted by two people; name the second counter';
        END IF;
        IF EXISTS (SELECT 1 FROM receipts WHERE batch_id = OLD.id AND status = 'draft') THEN
            RAISE EXCEPTION 'Batch still has draft receipts';
        END IF;
        SELECT coalesce(sum(total_amount), 0) INTO v_sum
        FROM receipts WHERE batch_id = OLD.id AND status IN ('issued', 'void_requested') AND payment_method = 'cash';
        IF NEW.counted_total IS DISTINCT FROM v_sum THEN
            RAISE EXCEPTION 'Counted cash % does not match receipted cash %', NEW.counted_total, v_sum;
        END IF;
        NEW.counted_by_1 := current_app_user_id();
        NEW.counted_at   := now();
        IF NEW.counted_by_2 = NEW.counted_by_1 THEN
            RAISE EXCEPTION 'The second counter must be someone else';
        END IF;
        IF (to_jsonb(NEW) - ARRAY['status', 'counted_total', 'denominations', 'counted_by_1', 'counted_by_2',
                                  'counted_at', 'batch_number', 'notes'])
           <> (to_jsonb(OLD) - ARRAY['status', 'counted_total', 'denominations', 'counted_by_1', 'counted_by_2',
                                     'counted_at', 'batch_number', 'notes']) THEN
            RAISE EXCEPTION 'Only the count can be recorded when a batch is closed';
        END IF;
        RETURN NEW;
    ELSIF OLD.status <> 'open'
          AND (NEW.status = OLD.status OR (OLD.status, NEW.status) IN (('counted', 'posted'), ('counted', 'deposited'),
                                                                       ('posted', 'deposited'))) THEN
        -- after the count only the banking status, its transfer and the notes move on
        IF (to_jsonb(NEW) - ARRAY['status', 'deposit_transfer_id', 'notes'])
           <> (to_jsonb(OLD) - ARRAY['status', 'deposit_transfer_id', 'notes']) THEN
            RAISE EXCEPTION 'Batch % is counted and cannot be changed', coalesce(OLD.batch_number, OLD.id::text);
        END IF;
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Batch % cannot go from % to %', coalesce(OLD.batch_number, OLD.id::text), OLD.status, NEW.status;
END $$;
CREATE TRIGGER trg_collection_batches_guard BEFORE INSERT OR UPDATE OR DELETE ON collection_batches
    FOR EACH ROW EXECUTE FUNCTION collection_batches_guard();


-- =============================================================================
-- 4. PAYMENT VOUCHERS: prepare, approve, pay, void
-- Preparing needs 'payments.create' ('remittances.manage' for a remittance);
-- approving and voiding need 'payments.approve'; paying an approved voucher
-- needs either. An approved voucher is frozen: it is paid, or the approval is
-- withdrawn (back to draft) by someone with 'payments.approve'.
-- =============================================================================
CREATE OR REPLACE FUNCTION payments_prepare_permission(p_kind payment_kind_type) RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF p_kind = 'remittance' THEN
        PERFORM require_permission('remittances.manage', 'prepare a remittance to the conference');
    ELSE
        PERFORM require_permission('payments.create', 'prepare a payment voucher');
    END IF;
END $$;

-- Replaces part 5's guard
-- Replaced in part 23 (023_...sql): the reference can be filled in once on an approved or paid voucher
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
DROP TRIGGER trg_payments_guard ON payments;
CREATE TRIGGER trg_payments_guard BEFORE INSERT OR UPDATE OR DELETE ON payments
    FOR EACH ROW EXECUTE FUNCTION payments_guard();


-- =============================================================================
-- 5. TRANSFERS BETWEEN MONEY ACCOUNTS: ask, approve; frozen once decided
-- =============================================================================
-- Two small rules that later parts widen, kept apart from the guards:
-- who may ask for a transfer (part 16 adds the teller's hand-over), and what
-- may still change on a transfer that is decided (nothing; part 17 adds the
-- reversal of a posted one).
CREATE OR REPLACE FUNCTION money_transfer_request_check(t money_transfers, p_action text) RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    PERFORM require_permission('transfers.create', p_action);
END $$;

CREATE OR REPLACE FUNCTION decided_transfer_change_allowed(p_old jsonb, p_new jsonb) RETURNS boolean
LANGUAGE plpgsql STABLE AS $$
BEGIN
    RETURN false;
END $$;

CREATE OR REPLACE FUNCTION money_transfers_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id(); v_step text[];
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'pending_approval' THEN
            RAISE EXCEPTION 'Transfer % is % and cannot be deleted', coalesce(OLD.transfer_number, OLD.id::text), OLD.status;
        END IF;
        PERFORM money_transfer_request_check(OLD, 'withdraw a transfer between money accounts');
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        PERFORM money_transfer_request_check(NEW, 'move money between money accounts');
        IF NEW.status <> 'pending_approval' THEN
            RAISE EXCEPTION 'A transfer starts as waiting for approval and is posted with approve_money_transfer';
        END IF;
        NEW.requested_by := v_me;
        NEW.approved_by := NULL;  NEW.approved_at := NULL;  NEW.journal_entry_id := NULL;
        RETURN NEW;
    END IF;

    IF OLD.status <> 'pending_approval' THEN
        IF decided_transfer_change_allowed(to_jsonb(OLD), to_jsonb(NEW)) THEN RETURN NEW; END IF;
        RAISE EXCEPTION 'Transfer % is % and cannot be changed', coalesce(OLD.transfer_number, OLD.id::text), OLD.status;
    END IF;
    IF NEW.status = 'pending_approval' THEN
        PERFORM money_transfer_request_check(OLD, 'change a transfer between money accounts');
        PERFORM money_transfer_request_check(NEW, 'change a transfer between money accounts');
        v_step := ARRAY['transfer_date', 'kind', 'from_money_account_id', 'to_money_account_id', 'amount',
                        'reference', 'description', 'float_transfer_id'];
    ELSIF NEW.status = 'posted' THEN
        PERFORM require_permission('transfers.approve', 'approve a transfer between money accounts');
        IF OLD.requested_by IS NOT DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'A transfer must be approved by someone other than the requester';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM journal_entries e WHERE e.id = NEW.journal_entry_id AND e.status = 'posted'
                          AND e.source_type = 'transfer' AND e.source_id = OLD.id) THEN
            RAISE EXCEPTION 'A transfer is posted only by approve_money_transfer';
        END IF;
        NEW.approved_by := v_me;  NEW.approved_at := now();
        v_step := ARRAY['status', 'approved_by', 'approved_at', 'journal_entry_id', 'transfer_number'];
    ELSIF NEW.status = 'rejected' THEN
        PERFORM require_permission('transfers.approve', 'reject a transfer between money accounts');
        v_step := ARRAY['status'];
    ELSIF NEW.status = 'cancelled' THEN
        IF OLD.requested_by IS DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'Only the person who asked for it can cancel a transfer';
        END IF;
        v_step := ARRAY['status'];
    ELSE
        RAISE EXCEPTION 'Transfer % cannot go from % to %', coalesce(OLD.transfer_number, OLD.id::text), OLD.status, NEW.status;
    END IF;
    IF (to_jsonb(NEW) - v_step) <> (to_jsonb(OLD) - v_step) THEN
        RAISE EXCEPTION 'That step cannot change the rest of transfer %', coalesce(OLD.transfer_number, OLD.id::text);
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_money_transfers_guard BEFORE INSERT OR UPDATE OR DELETE ON money_transfers
    FOR EACH ROW EXECUTE FUNCTION money_transfers_guard();


-- =============================================================================
-- 6. MOVES BETWEEN FUNDS: the permissions of part 12's functions, also for a
-- direct write. Replaces part 12's guard.
-- =============================================================================
CREATE OR REPLACE FUNCTION fund_transfers_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id();
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A fund transfer cannot be deleted; cancel or reject it';
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.status <> 'pending_approval' THEN
        IF decided_transfer_change_allowed(to_jsonb(OLD), to_jsonb(NEW)) THEN RETURN NEW; END IF;
        RAISE EXCEPTION 'Fund transfer % is % and cannot be changed', coalesce(OLD.transfer_number, OLD.id::text), OLD.status;
    END IF;
    IF EXISTS (SELECT 1 FROM funds f WHERE f.id IN (NEW.from_fund_id, NEW.to_fund_id) AND f.fund_class = 'conference') THEN
        RAISE EXCEPTION 'Conference money (tithe, conference offerings) cannot be moved to another fund; remit it';
    END IF;
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('funds.transfer.request', 'move money between funds');
        IF NEW.status <> 'pending_approval' THEN
            RAISE EXCEPTION 'A fund transfer starts as waiting for approval';
        END IF;
        NEW.requested_by := v_me;  NEW.requested_at := now();
        NEW.approved_by := NULL;  NEW.approved_at := NULL;  NEW.journal_entry_id := NULL;
        RETURN NEW;
    END IF;
    IF (NEW.requested_by, NEW.requested_at) IS DISTINCT FROM (OLD.requested_by, OLD.requested_at) THEN
        RAISE EXCEPTION 'Who asked for a fund transfer cannot be changed';
    END IF;
    IF NEW.status = 'pending_approval' THEN
        IF OLD.requested_by IS DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'Only the person who asked for it can change a fund transfer';
        END IF;
    ELSIF NEW.status = 'posted' THEN
        PERFORM require_permission('funds.transfer.approve', 'approve moving money between funds');
        IF OLD.requested_by IS NOT DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'A fund transfer must be approved by someone other than the requester';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM journal_entries e WHERE e.id = NEW.journal_entry_id
                          AND e.source_type = 'fund_transfer' AND e.source_id = NEW.id AND e.status = 'posted') THEN
            RAISE EXCEPTION 'A fund transfer is posted only by approve_fund_transfer';
        END IF;
        NEW.approved_by := v_me;  NEW.approved_at := now();
    ELSIF NEW.status = 'rejected' THEN
        PERFORM require_permission('funds.transfer.approve', 'reject moving money between funds');
    ELSIF NEW.status = 'cancelled' THEN
        IF OLD.requested_by IS DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'Only the person who asked for it can cancel a fund transfer';
        END IF;
    ELSE
        RAISE EXCEPTION 'Fund transfer % cannot go from % to %', coalesce(OLD.transfer_number, OLD.id::text), OLD.status, NEW.status;
    END IF;
    RETURN NEW;
END $$;


-- =============================================================================
-- 7. EXPENSE REQUESTS: ask, approve or reject; frozen once decided
-- There are still no functions for these steps (finding 12); the screen sets
-- the status, and this guard holds the rules: asking needs 'expenses.request',
-- deciding needs 'expenses.approve' and a different person, who is recorded;
-- rejecting needs decision_note. A request becomes paid only through a paid
-- voucher line that names it.
-- =============================================================================
-- Replaced in part 22 (022_...sql): paid means paid in full; a void sets the request back
CREATE OR REPLACE FUNCTION expense_requests_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id(); v_step text[];
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft expense request can be deleted; cancel it instead'; END IF;
        PERFORM require_permission('expenses.request', 'delete an expense request');
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('expenses.request', 'ask for an expense');
        IF NEW.status NOT IN ('draft', 'submitted') THEN
            RAISE EXCEPTION 'An expense request starts as a draft or submitted; someone else approves it';
        END IF;
        NEW.requested_by := v_me;
        NEW.decided_by := NULL;  NEW.decided_at := NULL;  NEW.decision_note := NULL;
        RETURN NEW;
    END IF;

    IF OLD.status IN ('draft', 'submitted') AND NEW.status IN ('draft', 'submitted') THEN
        PERFORM require_permission('expenses.request', 'change an expense request');
        IF jsonb_only(to_jsonb(NEW), ARRAY['requested_by', 'decided_by', 'decided_at', 'decision_note'])
           IS DISTINCT FROM jsonb_only(to_jsonb(OLD), ARRAY['requested_by', 'decided_by', 'decided_at', 'decision_note']) THEN
            RAISE EXCEPTION 'Who asked for and decided an expense request is recorded by its steps, not typed in';
        END IF;
        RETURN NEW;
    ELSIF OLD.status = 'submitted' AND NEW.status IN ('approved', 'rejected') THEN
        PERFORM require_permission('expenses.approve', 'approve or reject an expense request');
        IF OLD.requested_by IS NOT DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'An expense request must be decided by someone other than the person who asked';
        END IF;
        IF NEW.status = 'rejected' AND nullif(btrim(NEW.decision_note), '') IS NULL THEN
            RAISE EXCEPTION 'Give a reason (decision_note) for rejecting the expense request';
        END IF;
        NEW.decided_by := v_me;  NEW.decided_at := now();
        v_step := ARRAY['status', 'decided_by', 'decided_at', 'decision_note', 'board_vote_date', 'request_number'];
    ELSIF OLD.status = 'approved' AND NEW.status = 'paid' THEN
        IF NOT EXISTS (SELECT 1 FROM payment_lines pl JOIN payments p ON p.id = pl.payment_id
                       WHERE pl.expense_request_id = OLD.id AND p.status = 'paid') THEN
            RAISE EXCEPTION 'An expense request becomes paid when a voucher that names it is paid';
        END IF;
        v_step := ARRAY['status'];
    ELSIF OLD.status IN ('draft', 'submitted', 'approved') AND NEW.status = 'cancelled' THEN
        IF OLD.requested_by IS DISTINCT FROM v_me THEN
            PERFORM require_permission('expenses.approve', 'cancel someone else''s expense request');
        END IF;
        v_step := ARRAY['status', 'decision_note'];
    ELSIF NEW.status = OLD.status THEN
        v_step := ARRAY[]::text[];
    ELSE
        RAISE EXCEPTION 'Expense request % cannot go from % to %', coalesce(OLD.request_number, OLD.id::text), OLD.status, NEW.status;
    END IF;
    IF (to_jsonb(NEW) - v_step) <> (to_jsonb(OLD) - v_step) THEN
        RAISE EXCEPTION 'Expense request % is % and cannot be changed', coalesce(OLD.request_number, OLD.id::text), OLD.status;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_expense_requests_guard BEFORE INSERT OR UPDATE OR DELETE ON expense_requests
    FOR EACH ROW EXECUTE FUNCTION expense_requests_guard();

-- Replaced in part 22 (022_...sql)
CREATE OR REPLACE FUNCTION expense_requests_trail() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.status IN ('submitted', 'approved', 'rejected', 'cancelled')
       AND (TG_OP = 'INSERT' OR NEW.status <> OLD.status) THEN
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (NEW.church_id, 'expense_request', NEW.id, NEW.status::text, NEW.decision_note);
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_expense_requests_trail AFTER INSERT OR UPDATE OF status ON expense_requests
    FOR EACH ROW EXECUTE FUNCTION expense_requests_trail();

CREATE OR REPLACE FUNCTION expense_request_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_status request_status_type;
BEGIN
    SELECT status INTO v_status FROM expense_requests
     WHERE id = CASE WHEN TG_OP = 'DELETE' THEN OLD.request_id ELSE NEW.request_id END;
    IF v_status IS NULL THEN RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END; END IF;   -- request being deleted
    IF v_status NOT IN ('draft', 'submitted') THEN
        RAISE EXCEPTION 'Lines of an expense request that is % cannot be changed', v_status;
    END IF;
    PERFORM require_permission('expenses.request', 'change an expense request');
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_expense_request_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON expense_request_lines
    FOR EACH ROW EXECUTE FUNCTION expense_request_lines_guard();


-- =============================================================================
-- 8. BUDGETS: 'budgets.manage' to write a draft, 'budgets.approve' to approve
-- or supersede; an approved budget and its lines are frozen
-- =============================================================================
CREATE OR REPLACE FUNCTION budgets_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_step text[];
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft budget can be deleted'; END IF;
        PERFORM require_permission('budgets.manage', 'delete a budget');
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('budgets.manage', 'enter a budget');
        IF NEW.status <> 'draft' THEN RAISE EXCEPTION 'A budget starts as a draft; someone with ''budgets.approve'' approves it'; END IF;
        NEW.approved_by := NULL;  NEW.approved_at := NULL;
        RETURN NEW;
    END IF;
    IF OLD.status = 'draft' AND NEW.status = 'draft' THEN
        PERFORM require_permission('budgets.manage', 'change a budget');
        IF (NEW.approved_by, NEW.approved_at) IS DISTINCT FROM (OLD.approved_by, OLD.approved_at) THEN
            RAISE EXCEPTION 'Who approved a budget is recorded by approving it';
        END IF;
        RETURN NEW;
    ELSIF OLD.status = 'draft' AND NEW.status = 'approved' THEN
        PERFORM require_permission('budgets.approve', 'approve a budget');
        NEW.approved_by := current_app_user_id();  NEW.approved_at := now();
        v_step := ARRAY['status', 'approved_by', 'approved_at', 'board_vote_date', 'business_vote_date', 'notes'];
    ELSIF OLD.status = 'approved' AND NEW.status = 'superseded' THEN
        PERFORM require_permission('budgets.approve', 'supersede a budget');
        v_step := ARRAY['status', 'notes'];
    ELSIF NEW.status = OLD.status THEN
        v_step := ARRAY[]::text[];
    ELSE
        RAISE EXCEPTION 'Budget % cannot go from % to %; enter a new version instead', OLD.name, OLD.status, NEW.status;
    END IF;
    IF (to_jsonb(NEW) - v_step) <> (to_jsonb(OLD) - v_step) THEN
        RAISE EXCEPTION 'Budget % is % and cannot be changed; enter a new version instead', OLD.name, OLD.status;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_budgets_guard BEFORE INSERT OR UPDATE OR DELETE ON budgets
    FOR EACH ROW EXECUTE FUNCTION budgets_guard();

CREATE OR REPLACE FUNCTION budget_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_line uuid; v_budget uuid; v_status budget_status_type;
BEGIN
    IF TG_TABLE_NAME = 'budget_lines' THEN
        v_budget := CASE WHEN TG_OP = 'DELETE' THEN OLD.budget_id ELSE NEW.budget_id END;
    ELSE
        v_line := CASE WHEN TG_OP = 'DELETE' THEN OLD.budget_line_id ELSE NEW.budget_line_id END;
        SELECT budget_id INTO v_budget FROM budget_lines WHERE id = v_line;
    END IF;
    SELECT status INTO v_status FROM budgets WHERE id = v_budget;
    IF v_status IS NULL THEN RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END; END IF;   -- budget being deleted
    IF v_status <> 'draft' THEN
        RAISE EXCEPTION 'The lines of a budget that is % cannot be changed; enter a new version instead', v_status;
    END IF;
    PERFORM require_permission('budgets.manage', 'change a budget');
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_budget_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON budget_lines
    FOR EACH ROW EXECUTE FUNCTION budget_lines_guard();
CREATE TRIGGER trg_budget_line_periods_guard BEFORE INSERT OR UPDATE OR DELETE ON budget_line_periods
    FOR EACH ROW EXECUTE FUNCTION budget_lines_guard();


-- =============================================================================
-- 9. ACCOUNTING PERIODS AND FISCAL YEARS: closing and reopening need
-- 'ledger.close_period'; who closed is recorded; a closed one is frozen
-- =============================================================================
CREATE OR REPLACE FUNCTION accounting_periods_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'closed' THEN RAISE EXCEPTION 'A closed accounting period cannot be deleted'; END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'open' THEN RAISE EXCEPTION 'An accounting period starts open'; END IF;
        NEW.closed_by := NULL;  NEW.closed_at := NULL;
        RETURN NEW;
    END IF;
    IF NEW.status <> OLD.status THEN
        PERFORM require_permission('ledger.close_period', 'close or reopen an accounting period');
        IF NEW.status = 'closed' THEN
            NEW.closed_by := current_app_user_id();  NEW.closed_at := now();
        END IF;
        IF (to_jsonb(NEW) - ARRAY['status', 'closed_by', 'closed_at'])
           <> (to_jsonb(OLD) - ARRAY['status', 'closed_by', 'closed_at']) THEN
            RAISE EXCEPTION 'Closing or reopening a period cannot change its dates';
        END IF;
    ELSIF OLD.status = 'closed' AND to_jsonb(NEW) <> to_jsonb(OLD) THEN
        RAISE EXCEPTION 'A closed accounting period cannot be changed; reopen it first';
    ELSIF (NEW.closed_by, NEW.closed_at) IS DISTINCT FROM (OLD.closed_by, OLD.closed_at) THEN
        RAISE EXCEPTION 'Who closed a period is recorded by closing it';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_accounting_periods_guard BEFORE INSERT OR UPDATE OR DELETE ON accounting_periods
    FOR EACH ROW EXECUTE FUNCTION accounting_periods_guard();

-- Replaced in part 21 (021_...sql): a year closes and reopens only through its steps
CREATE OR REPLACE FUNCTION fiscal_years_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'closed' OR EXISTS (SELECT 1 FROM accounting_periods p
                                            WHERE p.fiscal_year_id = OLD.id AND p.status = 'closed') THEN
            RAISE EXCEPTION 'A fiscal year that is closed, or has a closed period, cannot be deleted';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'open' THEN RAISE EXCEPTION 'A fiscal year starts open'; END IF;
        RETURN NEW;
    END IF;
    IF NEW.status <> OLD.status THEN
        PERFORM require_permission('ledger.close_period', 'close or reopen a fiscal year');
    ELSIF OLD.status = 'closed' AND to_jsonb(NEW) <> to_jsonb(OLD) THEN
        RAISE EXCEPTION 'A closed fiscal year cannot be changed; reopen it first';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_fiscal_years_guard BEFORE INSERT OR UPDATE OR DELETE ON fiscal_years
    FOR EACH ROW EXECUTE FUNCTION fiscal_years_guard();


-- =============================================================================
-- 10. THE CHURCH'S OWN DATE (defect 5): defaults, and document numbers
-- =============================================================================
ALTER TABLE membership_transfers ALTER COLUMN requested_date SET DEFAULT church_today();
ALTER TABLE group_memberships    ALTER COLUMN start_date     SET DEFAULT church_today();
ALTER TABLE church_users         ALTER COLUMN start_date     SET DEFAULT church_today();

-- Replaces part 2's function: a document number's year is the church's year
CREATE OR REPLACE FUNCTION next_document_number(p_doc_type text, p_date date DEFAULT church_today())
RETURNS text LANGUAGE plpgsql AS $$
DECLARE
    v_year  smallint := extract(year FROM coalesce(p_date, church_today()));
    v_n     bigint;
    v_pref  text;
BEGIN
    INSERT INTO document_sequences (church_id, doc_type, year, prefix)
    VALUES (current_church_id(), p_doc_type, v_year,
            upper(left(p_doc_type, 3)) || '-' || v_year || '-')
    ON CONFLICT DO NOTHING;

    UPDATE document_sequences
       SET next_value = next_value + 1
     WHERE church_id = current_church_id() AND doc_type = p_doc_type AND year = v_year
    RETURNING next_value - 1, prefix INTO v_n, v_pref;

    RETURN v_pref || lpad(v_n::text, 6, '0');
END $$;


-- =============================================================================
-- 11. MEMBER LOGINS (defect 6): only for a person who is a member or
-- non-member of this church now. Replaces part 9's two functions.
-- =============================================================================
-- Replaced in part 20 (020_...sql): reads people.is_active
CREATE OR REPLACE FUNCTION my_person_id() RETURNS uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT ml.person_id
    FROM member_logins ml
    JOIN users    u ON u.id = ml.user_id
    JOIN churches c ON c.id = ml.church_id
    JOIN people   p ON p.id = ml.person_id
    WHERE ml.church_id = current_church_id()
      AND ml.user_id   = current_app_user_id()
      AND ml.status = 'active' AND u.is_active AND c.is_active
      AND NOT p.is_archived AND p.date_of_death IS NULL
      AND p.membership_status IN ('member', 'non_member')
$$;

-- Replaced in part 20 (020_...sql): reads people.is_active
CREATE OR REPLACE FUNCTION member_churches()
RETURNS TABLE (church_id uuid, church_name text, person_id uuid, person_name text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT c.id, c.name, p.id, trim(coalesce(p.preferred_name, p.first_name) || ' ' || p.last_name)
    FROM member_logins ml
    JOIN users    u ON u.id = ml.user_id
    JOIN churches c ON c.id = ml.church_id
    JOIN people   p ON p.id = ml.person_id
    WHERE ml.user_id = current_app_user_id() AND ml.status = 'active'
      AND u.is_active AND c.is_active AND NOT p.is_archived AND p.date_of_death IS NULL
      AND p.membership_status IN ('member', 'non_member')
    ORDER BY c.name
$$;


-- =============================================================================
-- 12. GRANTS
-- A SECURITY DEFINER function is closed to PUBLIC and granted to the staff app
-- only (part 9's rule).
-- =============================================================================
REVOKE EXECUTE ON FUNCTION approve_receipt_void(uuid), reject_receipt_void(uuid, text),
    reverse_manual_entry(uuid, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION approve_receipt_void(uuid), reverse_manual_entry(uuid, text),
    reject_receipt_void(uuid, text), require_permission(text, text), require_church_access(boolean),
    jsonb_only(jsonb, text[]) TO app_user;
