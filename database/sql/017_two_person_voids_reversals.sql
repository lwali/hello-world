-- =============================================================================
-- SDA Church Treasury App — Part 17: one rule for undoing money.
-- Target: PostgreSQL 14+ (tested on 16). Run after 016.
--
-- Decision 4 of the process flow review, answered 9 December 2026: undoing
-- money always takes two people. One person asks with a reason; a different
-- person who holds the approve permission decides; every step is recorded.
-- Receipt voids already worked this way (parts 4 and 15). This part brings
-- the same rule to:
--   * a whole payment voucher            request_payment_void(payment, reason)
--   * one line of a payment voucher      request_payment_line_void(line, reason)
--   * a move between funds               request_fund_transfer_reversal(id, reason)
--   * a transfer between money accounts  request_money_transfer_reversal(id, reason)
-- and one set of decisions for all four:
--   approve_void_request(request)        by someone else, with the approve permission
--   reject_void_request(request, reason) same permission, with a reason
--   cancel_void_request(request)         the person who asked, while it is waiting
--
--                       ask                               decide
--   payment, line       payments.create or .approve       payments.approve
--   fund transfer       funds.transfer.request or .approve funds.transfer.approve
--   money transfer      transfers.create or .approve      transfers.approve
--
-- The one-person void_payment and void_payment_line of part 12 are removed.
-- A reversed transfer gets the status 'reversed' and keeps its reversing
-- entry. Like every void, a reversal is dated today, reported on the coming
-- open Sabbath, and is not stopped by the no-negative-fund rule.
-- =============================================================================

ALTER TYPE money_transfer_status_type ADD VALUE IF NOT EXISTS 'reversed';

ALTER TABLE fund_transfers  ADD COLUMN reversal_entry_id uuid,
    ADD CONSTRAINT fund_transfers_reversal_fk FOREIGN KEY (church_id, reversal_entry_id)
        REFERENCES journal_entries (church_id, id);
ALTER TABLE money_transfers ADD COLUMN reversal_entry_id uuid,
    ADD CONSTRAINT money_transfers_reversal_fk FOREIGN KEY (church_id, reversal_entry_id)
        REFERENCES journal_entries (church_id, id);


-- =============================================================================
-- 1. VOID REQUESTS
-- =============================================================================
CREATE TABLE void_requests (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL REFERENCES churches(id),
    document_type     text NOT NULL CHECK (document_type IN ('payment', 'payment_line', 'fund_transfer', 'money_transfer')),
    document_id       uuid NOT NULL,              -- the payment, payment line or transfer
    payment_id        uuid,                       -- payment and payment_line: the voucher
    reason            text NOT NULL CHECK (btrim(reason) <> ''),
    status            text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected', 'cancelled')),
    requested_by      uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    requested_at      timestamptz NOT NULL DEFAULT now(),
    decided_by        uuid REFERENCES users(id),
    decided_at        timestamptz,
    decision_note     text,
    reversal_entry_id uuid,                       -- the reversing journal entry, once approved
    UNIQUE (church_id, id),
    CHECK (decided_by IS NULL OR decided_by IS DISTINCT FROM requested_by OR status = 'cancelled'),   -- maker-checker
    CHECK (status <> 'approved' OR reversal_entry_id IS NOT NULL),
    CHECK (status <> 'rejected' OR nullif(btrim(decision_note), '') IS NOT NULL),
    CHECK ((document_type IN ('payment', 'payment_line')) = (payment_id IS NOT NULL)),
    FOREIGN KEY (church_id, payment_id)        REFERENCES payments (church_id, id),
    FOREIGN KEY (church_id, reversal_entry_id) REFERENCES journal_entries (church_id, id)
);
-- one open request per document, and one open request per voucher
CREATE UNIQUE INDEX void_requests_one_open ON void_requests (church_id, document_type, document_id) WHERE status = 'pending';
CREATE UNIQUE INDEX void_requests_one_open_per_payment ON void_requests (church_id, payment_id)
    WHERE status = 'pending' AND payment_id IS NOT NULL;
CREATE INDEX void_requests_status_idx ON void_requests (church_id, status);

-- A decided request is frozen; none is deleted
CREATE OR REPLACE FUNCTION void_requests_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A void request cannot be deleted; cancel or reject it';
    END IF;
    IF OLD.status <> 'pending' THEN
        RAISE EXCEPTION 'This void request is already %', OLD.status;
    END IF;
    IF (NEW.church_id, NEW.document_type, NEW.document_id, NEW.payment_id, NEW.reason, NEW.requested_by, NEW.requested_at)
       IS DISTINCT FROM (OLD.church_id, OLD.document_type, OLD.document_id, OLD.payment_id, OLD.reason, OLD.requested_by, OLD.requested_at) THEN
        RAISE EXCEPTION 'What a void request asks for cannot be changed';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_void_requests_guard BEFORE UPDATE OR DELETE ON void_requests
    FOR EACH ROW EXECUTE FUNCTION void_requests_guard();

-- Asking needs the document's ask or approve permission; deciding needs its
-- approve permission.
CREATE OR REPLACE FUNCTION void_request_permission(p_document_type text, p_decide boolean, p_action text)
RETURNS void LANGUAGE plpgsql STABLE AS $$
DECLARE v_ask text; v_approve text;
BEGIN
    CASE p_document_type
        WHEN 'payment', 'payment_line' THEN v_ask := 'payments.create';        v_approve := 'payments.approve';
        WHEN 'fund_transfer'           THEN v_ask := 'funds.transfer.request'; v_approve := 'funds.transfer.approve';
        WHEN 'money_transfer'          THEN v_ask := 'transfers.create';       v_approve := 'transfers.approve';
    END CASE;
    IF p_decide THEN
        PERFORM require_permission(v_approve, p_action);
    ELSIF NOT (has_permission(v_ask) OR has_permission(v_approve)) THEN
        PERFORM require_permission(v_ask, p_action);
    END IF;
END $$;

-- Writes the request and its line in the approval trail (inside the request functions)
CREATE OR REPLACE FUNCTION void_request_open(p_document_type text, p_document_id uuid, p_payment_id uuid,
                                             p_trail_type text, p_trail_id uuid, p_reason text, p_comment text)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid;
BEGIN
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason'; END IF;
    IF p_payment_id IS NOT NULL AND EXISTS (SELECT 1 FROM void_requests WHERE church_id = current_church_id()
                                               AND payment_id = p_payment_id AND status = 'pending') THEN
        RAISE EXCEPTION 'This voucher already has a void request waiting for a decision';
    END IF;
    IF EXISTS (SELECT 1 FROM void_requests WHERE church_id = current_church_id() AND document_type = p_document_type
                  AND document_id = p_document_id AND status = 'pending') THEN
        RAISE EXCEPTION 'There is already a request waiting for a decision on this';
    END IF;
    INSERT INTO void_requests (church_id, document_type, document_id, payment_id, reason, requested_by)
    VALUES (current_church_id(), p_document_type, p_document_id, p_payment_id, btrim(p_reason), current_app_user_id())
    RETURNING id INTO v_id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (current_church_id(), p_trail_type, p_trail_id, 'submitted', p_comment || btrim(p_reason));
    RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION request_payment_void(p_payment_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE p payments;
BEGIN
    PERFORM require_church_access();
    PERFORM void_request_permission('payment', false, 'ask for a payment void');
    SELECT * INTO p FROM payments WHERE id = p_payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.status <> 'paid' THEN RAISE EXCEPTION 'Only a paid voucher can be voided (this one is %)', p.status; END IF;
    RETURN void_request_open('payment', p.id, p.id, 'payment', p.id, p_reason, 'Void requested: ');
END $$;

CREATE OR REPLACE FUNCTION request_payment_line_void(p_line_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE l payment_lines; p payments;
BEGIN
    PERFORM require_church_access();
    PERFORM void_request_permission('payment_line', false, 'ask for a payment void');
    SELECT * INTO l FROM payment_lines WHERE id = p_line_id AND church_id = current_church_id();
    IF l.id IS NULL THEN RAISE EXCEPTION 'Payment line not found'; END IF;
    SELECT * INTO p FROM payments WHERE id = l.payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.status <> 'paid' THEN RAISE EXCEPTION 'Only a line of a paid payment can be voided (this one is %)', p.status; END IF;
    IF EXISTS (SELECT 1 FROM payment_line_voids WHERE payment_line_id = l.id) THEN
        RAISE EXCEPTION 'Line % of % is already voided', l.line_no, p.voucher_number;
    END IF;
    RETURN void_request_open('payment_line', l.id, p.id, 'payment', p.id, p_reason,
                             'Void of line ' || l.line_no || ' requested: ');
END $$;

CREATE OR REPLACE FUNCTION request_fund_transfer_reversal(p_transfer_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE t fund_transfers;
BEGIN
    PERFORM require_church_access();
    PERFORM void_request_permission('fund_transfer', false, 'ask to reverse a move between funds');
    SELECT * INTO t FROM fund_transfers WHERE id = p_transfer_id AND church_id = current_church_id() FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'Fund transfer not found'; END IF;
    IF t.status <> 'posted' THEN RAISE EXCEPTION 'Only a posted fund transfer can be reversed (this one is %)', t.status; END IF;
    RETURN void_request_open('fund_transfer', t.id, NULL, 'fund_transfer', t.id, p_reason, 'Reversal requested: ');
END $$;

-- What stands in the way of reversing a posted money transfer (NULL: nothing)
CREATE OR REPLACE FUNCTION money_transfer_reversal_blocker(t money_transfers) RETURNS text
LANGUAGE plpgsql STABLE AS $$
DECLARE v_have numeric;
BEGIN
    IF t.kind = 'float_issue' AND float_outstanding(t.id) <> t.amount THEN
        RETURN 'This float has payments or returns against it; return what is left with return_float instead';
    END IF;
    SELECT coalesce(sum(l.debit - l.credit), 0) INTO v_have
    FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    WHERE l.money_account_id = t.to_money_account_id AND l.church_id = t.church_id;
    IF v_have < t.amount THEN
        RETURN format('The receiving account now holds %s, less than the %s transferred; make a transfer back for what is left instead',
                      v_have, t.amount);
    END IF;
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION request_money_transfer_reversal(p_transfer_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE t money_transfers; v_block text;
BEGIN
    PERFORM require_church_access();
    PERFORM void_request_permission('money_transfer', false, 'ask to reverse a transfer between money accounts');
    SELECT * INTO t FROM money_transfers WHERE id = p_transfer_id AND church_id = current_church_id() FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'Transfer not found'; END IF;
    IF t.status <> 'posted' THEN RAISE EXCEPTION 'Only a posted transfer can be reversed (this one is %)', t.status; END IF;
    v_block := money_transfer_reversal_blocker(t);
    IF v_block IS NOT NULL THEN RAISE EXCEPTION '%', v_block; END IF;
    RETURN void_request_open('money_transfer', t.id, NULL, 'money_transfer', t.id, p_reason, 'Reversal requested: ');
END $$;


-- =============================================================================
-- 2. DECIDING
-- =============================================================================
-- Approve: does the void or the reversal. Returns the reversing journal entry.
CREATE OR REPLACE FUNCTION approve_void_request(p_request_id uuid) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    q void_requests; p payments; l payment_lines; ft fund_transfers; mt money_transfers;
    v_entry uuid; v_lines uuid[]; v_block text; v_me uuid := current_app_user_id();
BEGIN
    PERFORM require_church_access(true);
    SELECT * INTO q FROM void_requests WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF q.id IS NULL THEN RAISE EXCEPTION 'Void request not found'; END IF;
    PERFORM void_request_permission(q.document_type, true, 'approve this void or reversal');
    IF q.status <> 'pending' THEN RAISE EXCEPTION 'This void request is already %', q.status; END IF;
    IF q.requested_by IS NOT DISTINCT FROM v_me THEN
        RAISE EXCEPTION 'A void or reversal must be approved by someone other than the person who asked';
    END IF;

    IF q.document_type IN ('payment', 'payment_line') THEN
        SELECT * INTO p FROM payments WHERE id = q.payment_id AND church_id = q.church_id FOR UPDATE;
        IF p.status <> 'paid' THEN RAISE EXCEPTION 'Voucher % is % and can no longer be voided', p.voucher_number, p.status; END IF;
        IF q.document_type = 'payment_line' THEN
            SELECT * INTO l FROM payment_lines WHERE id = q.document_id;
            IF EXISTS (SELECT 1 FROM payment_line_voids WHERE payment_line_id = l.id) THEN
                RAISE EXCEPTION 'Line % of % is already voided', l.line_no, p.voucher_number;
            END IF;
            v_lines := ARRAY[l.id];
        ELSE
            SELECT array_agg(x.id ORDER BY x.line_no) INTO v_lines FROM payment_lines x
             WHERE x.payment_id = p.id
               AND NOT EXISTS (SELECT 1 FROM payment_line_voids v WHERE v.payment_line_id = x.id);
        END IF;
        v_entry := post_payment_line_reversal(p, v_lines, q.reason);
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (p.church_id, 'payment', p.id, 'voided',
                CASE WHEN q.document_type = 'payment_line' THEN 'Line ' || l.line_no || ': ' ELSE '' END || q.reason);
        -- the voucher itself is voided once no line is left standing
        IF NOT EXISTS (SELECT 1 FROM payment_lines x WHERE x.payment_id = p.id
                         AND NOT EXISTS (SELECT 1 FROM payment_line_voids v WHERE v.payment_line_id = x.id)) THEN
            UPDATE payments SET status = 'voided', void_reason = q.reason, void_entry_id = v_entry WHERE id = p.id;
        END IF;

    ELSIF q.document_type = 'fund_transfer' THEN
        SELECT * INTO ft FROM fund_transfers WHERE id = q.document_id AND church_id = q.church_id FOR UPDATE;
        IF ft.status <> 'posted' THEN RAISE EXCEPTION 'Fund transfer % is % and can no longer be reversed', ft.transfer_number, ft.status; END IF;
        v_entry := reverse_journal_entry(ft.journal_entry_id, q.reason, church_today(ft.church_id), 'reversal');
        UPDATE fund_transfers SET status = 'reversed', reversal_entry_id = v_entry WHERE id = ft.id;
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (ft.church_id, 'fund_transfer', ft.id, 'reversed', q.reason);

    ELSE
        SELECT * INTO mt FROM money_transfers WHERE id = q.document_id AND church_id = q.church_id FOR UPDATE;
        IF mt.status <> 'posted' THEN RAISE EXCEPTION 'Transfer % is % and can no longer be reversed', mt.transfer_number, mt.status; END IF;
        v_block := money_transfer_reversal_blocker(mt);
        IF v_block IS NOT NULL THEN RAISE EXCEPTION '%', v_block; END IF;
        v_entry := reverse_journal_entry(mt.journal_entry_id, q.reason, church_today(mt.church_id), 'reversal');
        UPDATE money_transfers SET status = 'reversed', reversal_entry_id = v_entry WHERE id = mt.id;
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (mt.church_id, 'money_transfer', mt.id, 'reversed', q.reason);
    END IF;

    UPDATE void_requests SET status = 'approved', decided_by = v_me, decided_at = now(), reversal_entry_id = v_entry
     WHERE id = q.id;
    RETURN v_entry;
END $$;

-- The document a request is about, for the approval trail
CREATE OR REPLACE FUNCTION void_request_trail(q void_requests, p_action text, p_comment text) RETURNS void
LANGUAGE sql AS $$
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (q.church_id,
            CASE WHEN q.document_type = 'payment_line' THEN 'payment' ELSE q.document_type END,
            coalesce(q.payment_id, q.document_id), p_action, p_comment)
$$;

CREATE OR REPLACE FUNCTION reject_void_request(p_request_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE q void_requests;
BEGIN
    PERFORM require_church_access(true);
    SELECT * INTO q FROM void_requests WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF q.id IS NULL THEN RAISE EXCEPTION 'Void request not found'; END IF;
    PERFORM void_request_permission(q.document_type, true, 'reject this void or reversal');
    IF q.status <> 'pending' THEN RAISE EXCEPTION 'This void request is already %', q.status; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for rejecting the request'; END IF;
    IF q.requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'Cancel your own request instead of rejecting it';
    END IF;
    UPDATE void_requests SET status = 'rejected', decided_by = current_app_user_id(), decided_at = now(),
                             decision_note = btrim(p_reason)
     WHERE id = q.id;
    PERFORM void_request_trail(q, 'rejected', 'Void or reversal rejected: ' || btrim(p_reason));
END $$;

CREATE OR REPLACE FUNCTION cancel_void_request(p_request_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE q void_requests;
BEGIN
    PERFORM require_church_access(true);
    SELECT * INTO q FROM void_requests WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF q.id IS NULL OR q.status <> 'pending' THEN RAISE EXCEPTION 'Only a waiting void request can be cancelled'; END IF;
    IF q.requested_by IS DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'Only the person who asked can cancel a void request';
    END IF;
    UPDATE void_requests SET status = 'cancelled', decided_by = current_app_user_id(), decided_at = now()
     WHERE id = q.id;
    PERFORM void_request_trail(q, 'cancelled', 'Void or reversal request withdrawn');
END $$;

-- The one-person voids are gone
DROP FUNCTION void_payment(uuid, text);
DROP FUNCTION void_payment_line(uuid, text);


-- =============================================================================
-- 3. THE GUARDS FOLLOW
-- =============================================================================
-- Is there a request, waiting, from someone else, for this document?
CREATE OR REPLACE FUNCTION void_request_waiting(p_types text[], p_document_id uuid, p_payment_id uuid DEFAULT NULL)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT EXISTS (SELECT 1 FROM void_requests q
                   WHERE q.church_id = current_church_id() AND q.status = 'pending'
                     AND q.document_type = ANY (p_types)
                     AND (q.document_id = p_document_id OR q.payment_id = p_payment_id)
                     AND q.requested_by IS DISTINCT FROM current_app_user_id())
$$;

-- Replaces part 15's check: a payment void and a transfer reversal are posted
-- only while a request from someone else is waiting.
CREATE OR REPLACE FUNCTION journal_posting_check(e journal_entries) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id(); o journal_entries;
BEGIN
    CASE e.source_type::text
    WHEN 'manual', 'opening_balance', 'year_end' THEN
        PERFORM require_permission('ledger.post', 'post a journal entry');
    WHEN 'reversal' THEN
        SELECT * INTO o FROM journal_entries x WHERE x.id = e.reverses_entry_id AND x.church_id = e.church_id;
        IF o.id IS NULL OR o.status <> 'posted' OR o.reversed_by_entry_id IS NOT NULL THEN
            RAISE EXCEPTION 'A reversal names a posted entry that is not reversed yet';
        END IF;
        IF o.source_type IN ('manual', 'opening_balance') THEN
            PERFORM require_permission('ledger.post', 'reverse a journal entry');
        ELSIF o.source_type = 'fund_transfer' THEN
            PERFORM require_permission('funds.transfer.approve', 'reverse a move between funds');
            IF NOT void_request_waiting(ARRAY['fund_transfer'], o.source_id) THEN
                RAISE EXCEPTION 'A fund transfer is reversed only by approving a reversal request from someone else';
            END IF;
        ELSIF o.source_type = 'transfer' THEN
            PERFORM require_permission('transfers.approve', 'reverse a transfer between money accounts');
            IF NOT void_request_waiting(ARRAY['money_transfer'], o.source_id) THEN
                RAISE EXCEPTION 'A transfer is reversed only by approving a reversal request from someone else';
            END IF;
        ELSE
            RAISE EXCEPTION 'A receipt or payment is voided through its own step, not reversed';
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
                       AND p.status = 'paid')
           OR NOT void_request_waiting(ARRAY['payment', 'payment_line'], NULL, e.source_id) THEN
            RAISE EXCEPTION 'A paid voucher is voided only by approving a void request from someone else';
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

-- reverse_manual_entry (part 15) keeps working: the check above lets a
-- reversal of a manual or opening balance entry through with 'ledger.post'.

-- Replaces part 15's rule (both transfer guards call it): a posted transfer
-- becomes 'reversed' with its posted reversing entry, and nothing else changes.
CREATE OR REPLACE FUNCTION decided_transfer_change_allowed(p_old jsonb, p_new jsonb) RETURNS boolean
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT (p_old ->> 'status' = 'posted' AND p_new ->> 'status' = 'reversed') THEN
        RETURN false;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM journal_entries e
                   WHERE e.id = (p_new ->> 'reversal_entry_id')::uuid AND e.status = 'posted'
                     AND e.source_type = 'reversal'
                     AND e.reverses_entry_id = (p_old ->> 'journal_entry_id')::uuid) THEN
        RAISE EXCEPTION 'A transfer is reversed only by approving a reversal request (approve_void_request)';
    END IF;
    IF (p_new - ARRAY['status', 'reversal_entry_id']) <> (p_old - ARRAY['status', 'reversal_entry_id']) THEN
        RAISE EXCEPTION 'Reversing a transfer cannot change the rest of it';
    END IF;
    RETURN true;
END $$;

-- Floats: a reversed return no longer counts as returned (v_payer_floats and
-- float_outstanding count only returns that are waiting or posted), and a
-- reversed float issue leaves the list of floats.

-- Requests with what they are about, for the approver's queue
CREATE VIEW v_void_requests WITH (security_invoker = true) AS
SELECT q.church_id, q.id AS request_id, q.document_type, q.document_id, q.payment_id, q.status,
       coalesce(p.voucher_number, ft.transfer_number, mt.transfer_number) AS document_number,
       CASE q.document_type WHEN 'payment'      THEN p.total_amount
                            WHEN 'payment_line' THEN pl.amount
                            WHEN 'fund_transfer' THEN ft.amount
                            ELSE mt.amount END AS amount,
       pl.line_no AS payment_line_no,
       q.reason, q.requested_by, ru.full_name AS requested_by_name, q.requested_at,
       q.decided_by, du.full_name AS decided_by_name, q.decided_at, q.decision_note, q.reversal_entry_id
FROM void_requests q
LEFT JOIN payments p         ON p.id  = q.payment_id
LEFT JOIN payment_lines pl   ON q.document_type = 'payment_line'   AND pl.id = q.document_id
LEFT JOIN fund_transfers ft  ON q.document_type = 'fund_transfer'  AND ft.id = q.document_id
LEFT JOIN money_transfers mt ON q.document_type = 'money_transfer' AND mt.id = q.document_id
LEFT JOIN users ru ON ru.id = q.requested_by
LEFT JOIN users du ON du.id = q.decided_by;


-- =============================================================================
-- 4. RLS, subscription lock, audit, grants
-- =============================================================================
ALTER TABLE void_requests ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON void_requests
    USING (church_id = current_church_id()) WITH CHECK (church_id = current_church_id());
SELECT enable_subscription_lock('void_requests');
SELECT enable_audit('void_requests');

-- written only by the functions above
GRANT SELECT ON void_requests, v_void_requests TO app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON void_requests FROM app_user;
REVOKE EXECUTE ON FUNCTION request_payment_void(uuid, text), request_payment_line_void(uuid, text),
    request_fund_transfer_reversal(uuid, text), request_money_transfer_reversal(uuid, text),
    approve_void_request(uuid), reject_void_request(uuid, text), cancel_void_request(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION request_payment_void(uuid, text), request_payment_line_void(uuid, text),
    request_fund_transfer_reversal(uuid, text), request_money_transfer_reversal(uuid, text),
    approve_void_request(uuid), reject_void_request(uuid, text), cancel_void_request(uuid),
    void_request_waiting(text[], uuid, uuid), void_request_permission(text, boolean, text) TO app_user;
REVOKE EXECUTE ON FUNCTION void_request_open(text, uuid, uuid, text, uuid, text, text),
    void_request_trail(void_requests, text, text) FROM PUBLIC, app_user;
