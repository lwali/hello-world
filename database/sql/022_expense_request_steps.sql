-- =============================================================================
-- SDA Church Treasury App — Part 22: expense requests have their own steps and
-- are tied to the vouchers that pay them.
-- Target: PostgreSQL 14+ (tested on 16). Run after 021.
--
-- Finding 12 of the process flow review (approved 9 December 2026). Until now
-- a voucher could pay a request that was never approved, or pay more than
-- was asked, and voiding the payment left the request "paid".
--
--   * Steps, like a move between funds has:
--       submit_expense_request(id)                 draft -> submitted, numbered
--       approve_expense_request(id, note, board_vote_date)
--       reject_expense_request(id, reason)
--       cancel_expense_request(id, reason)
--     The rules themselves stay in the table's guard (part 15): who may ask,
--     that a different person with 'expenses.approve' decides, that a refusal
--     has a reason. The functions are the named steps for the screens.
--   * A voucher line that names a request (payment_lines.expense_request_id)
--     is checked when the voucher is approved and again when it is paid: the
--     request must be approved, and what the voucher pays for it, added to
--     what other vouchers already paid, may not be more than the request.
--   * A request may be paid by more than one voucher. It becomes 'paid' when
--     the paid, not voided lines reach its amount, and stays 'approved' until
--     then. Voiding a voucher or one of its lines sets it back to 'approved'.
--   * v_expense_requests shows each request with what is paid and what is left.
-- =============================================================================

-- What vouchers have paid for a request: lines of paid vouchers, not voided
CREATE OR REPLACE FUNCTION expense_request_paid(p_request_id uuid) RETURNS numeric
LANGUAGE sql STABLE AS $$
    SELECT coalesce(sum(l.amount), 0)
    FROM payment_lines l
    JOIN payments p ON p.id = l.payment_id AND p.status = 'paid'
    LEFT JOIN payment_line_voids v ON v.payment_line_id = l.id
    WHERE l.expense_request_id = p_request_id AND v.id IS NULL
$$;

-- Replaces part 15's guard: 'paid' means paid in full, and a void sets the
-- request back to approved.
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
        -- paid means paid in full; a part payment leaves the request approved
        IF expense_request_paid(OLD.id) < OLD.total_amount THEN NEW.status := 'approved'; END IF;
        v_step := ARRAY['status'];
    ELSIF OLD.status = 'paid' AND NEW.status = 'approved' THEN
        IF expense_request_paid(OLD.id) >= OLD.total_amount THEN
            RAISE EXCEPTION 'Expense request % is paid in full; it goes back to approved only when a payment is voided',
                coalesce(OLD.request_number, OLD.id::text);
        END IF;
        v_step := ARRAY['status'];
    ELSIF OLD.status IN ('draft', 'submitted', 'approved') AND NEW.status = 'cancelled' THEN
        IF OLD.requested_by IS DISTINCT FROM v_me THEN
            PERFORM require_permission('expenses.approve', 'cancel someone else''s expense request');
        END IF;
        IF OLD.status = 'approved' AND expense_request_paid(OLD.id) > 0 THEN
            RAISE EXCEPTION 'Expense request % is partly paid and cannot be cancelled', coalesce(OLD.request_number, OLD.id::text);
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

-- Replaces part 15's function: going back from paid to approved is not a decision
CREATE OR REPLACE FUNCTION expense_requests_trail() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.status IN ('submitted', 'approved', 'rejected', 'cancelled')
       AND (TG_OP = 'INSERT' OR (NEW.status <> OLD.status AND OLD.status <> 'paid')) THEN
        INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
        VALUES (NEW.church_id, 'expense_request', NEW.id, NEW.status::text, NEW.decision_note);
    END IF;
    RETURN NULL;
END $$;


-- =============================================================================
-- THE STEPS
-- =============================================================================
CREATE OR REPLACE FUNCTION submit_expense_request(p_request_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE r expense_requests; v_lines numeric; v_number text;
BEGIN
    SELECT * INTO r FROM expense_requests WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Expense request not found'; END IF;
    IF r.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft expense request can be submitted (this one is %)', r.status; END IF;
    SELECT sum(amount) INTO v_lines FROM expense_request_lines WHERE request_id = r.id;
    IF v_lines IS NOT NULL AND v_lines <> r.total_amount THEN
        RAISE EXCEPTION 'The lines add up to % but the request is for %', v_lines, r.total_amount;
    END IF;
    UPDATE expense_requests
       SET status = 'submitted',
           request_number = coalesce(request_number, next_document_number('expense_request', request_date))
     WHERE id = r.id RETURNING request_number INTO v_number;
    RETURN v_number;
END $$;

CREATE OR REPLACE FUNCTION approve_expense_request(p_request_id uuid, p_note text DEFAULT NULL,
                                                   p_board_vote_date date DEFAULT NULL) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE r expense_requests; v_number text;
BEGIN
    SELECT * INTO r FROM expense_requests WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Expense request not found'; END IF;
    IF r.status <> 'submitted' THEN RAISE EXCEPTION 'Only a submitted expense request can be approved (this one is %)', r.status; END IF;
    UPDATE expense_requests
       SET status = 'approved', decision_note = nullif(btrim(p_note), ''),
           board_vote_date = coalesce(p_board_vote_date, board_vote_date),
           request_number = coalesce(request_number, next_document_number('expense_request', request_date))
     WHERE id = r.id RETURNING request_number INTO v_number;
    RETURN v_number;
END $$;

CREATE OR REPLACE FUNCTION reject_expense_request(p_request_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE r expense_requests;
BEGIN
    SELECT * INTO r FROM expense_requests WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Expense request not found'; END IF;
    IF r.status <> 'submitted' THEN RAISE EXCEPTION 'Only a submitted expense request can be rejected (this one is %)', r.status; END IF;
    UPDATE expense_requests SET status = 'rejected', decision_note = btrim(p_reason) WHERE id = r.id;
END $$;

CREATE OR REPLACE FUNCTION cancel_expense_request(p_request_id uuid, p_reason text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE r expense_requests;
BEGIN
    SELECT * INTO r FROM expense_requests WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Expense request not found'; END IF;
    IF r.status NOT IN ('draft', 'submitted', 'approved') THEN
        RAISE EXCEPTION 'An expense request that is % cannot be cancelled', r.status;
    END IF;
    UPDATE expense_requests SET status = 'cancelled', decision_note = coalesce(nullif(btrim(p_reason), ''), decision_note)
     WHERE id = r.id;
END $$;


-- =============================================================================
-- VOUCHERS AND THE REQUESTS THEY PAY
-- =============================================================================
-- Approving or paying a voucher: every request it names is approved and not overpaid
CREATE OR REPLACE FUNCTION payments_expense_request_check() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE x record; q expense_requests; v_paid numeric;
BEGIN
    FOR x IN SELECT l.expense_request_id AS id, sum(l.amount) AS amount
             FROM payment_lines l
             WHERE l.payment_id = NEW.id AND l.expense_request_id IS NOT NULL
             GROUP BY l.expense_request_id ORDER BY l.expense_request_id LOOP
        SELECT * INTO q FROM expense_requests WHERE id = x.id FOR UPDATE;
        IF q.status <> 'approved' THEN
            RAISE EXCEPTION 'Expense request % is %; a voucher pays only an approved request',
                coalesce(q.request_number, q.description), q.status;
        END IF;
        v_paid := expense_request_paid(q.id);
        IF x.amount + v_paid > q.total_amount THEN
            RAISE EXCEPTION 'Expense request % is for % and % is already paid; this voucher would pay % more',
                coalesce(q.request_number, q.description), q.total_amount, v_paid, x.amount;
        END IF;
    END LOOP;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payments_expense_request_check BEFORE UPDATE OF status ON payments
    FOR EACH ROW WHEN (NEW.status IN ('approved', 'paid') AND OLD.status IS DISTINCT FROM NEW.status)
    EXECUTE FUNCTION payments_expense_request_check();

-- Paid in full -> 'paid'; short again after a void -> 'approved'
CREATE OR REPLACE FUNCTION expense_request_refresh(p_request_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    UPDATE expense_requests r
       SET status = CASE WHEN expense_request_paid(r.id) >= r.total_amount THEN 'paid' ELSE 'approved' END::request_status_type
     WHERE r.id = p_request_id AND r.status IN ('approved', 'paid')
       AND r.status <> CASE WHEN expense_request_paid(r.id) >= r.total_amount THEN 'paid' ELSE 'approved' END::request_status_type;
END $$;

CREATE OR REPLACE FUNCTION payments_refresh_expense_requests() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM expense_request_refresh(x.id)
    FROM (SELECT DISTINCT expense_request_id AS id FROM payment_lines
          WHERE payment_id = NEW.id AND expense_request_id IS NOT NULL ORDER BY 1) x;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_payments_refresh_expense_requests AFTER UPDATE OF status ON payments
    FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status AND 'paid' IN (OLD.status::text, NEW.status::text))
    EXECUTE FUNCTION payments_refresh_expense_requests();

CREATE OR REPLACE FUNCTION payment_line_voids_refresh_expense_request() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM expense_request_refresh(l.expense_request_id)
    FROM payment_lines l WHERE l.id = NEW.payment_line_id AND l.expense_request_id IS NOT NULL;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_payment_line_voids_refresh_request AFTER INSERT ON payment_line_voids
    FOR EACH ROW EXECUTE FUNCTION payment_line_voids_refresh_expense_request();

-- A line of an approved or paid voucher cannot be pointed at another request
CREATE OR REPLACE FUNCTION payment_lines_request_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM payments p WHERE p.id = NEW.payment_id AND p.status NOT IN ('draft', 'pending_approval')) THEN
        RAISE EXCEPTION 'The expense request a voucher line pays is fixed once the voucher is approved';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payment_lines_request_guard BEFORE UPDATE OF expense_request_id ON payment_lines
    FOR EACH ROW WHEN (OLD.expense_request_id IS DISTINCT FROM NEW.expense_request_id)
    EXECUTE FUNCTION payment_lines_request_guard();

CREATE VIEW v_expense_requests WITH (security_invoker = true) AS
SELECT r.church_id, r.id AS request_id, r.request_number, r.request_date, r.needed_by, r.group_id, r.fund_id,
       f.code AS fund_code, r.payee_id, r.description, r.total_amount, r.status, r.board_vote_date,
       r.requested_by, ru.full_name AS requested_by_name,
       r.decided_by, du.full_name AS decided_by_name, r.decided_at, r.decision_note,
       expense_request_paid(r.id) AS paid,
       r.total_amount - expense_request_paid(r.id) AS left_to_pay
FROM expense_requests r
JOIN funds f ON f.id = r.fund_id
LEFT JOIN users ru ON ru.id = r.requested_by
LEFT JOIN users du ON du.id = r.decided_by;

GRANT SELECT ON v_expense_requests TO app_user;
GRANT EXECUTE ON FUNCTION expense_request_paid(uuid), submit_expense_request(uuid),
    approve_expense_request(uuid, text, date), reject_expense_request(uuid, text),
    cancel_expense_request(uuid, text), expense_request_refresh(uuid) TO app_user;
