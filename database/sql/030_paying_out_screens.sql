-- =============================================================================
-- SDA Church Treasury App — Part 30: what the paying-out screens need.
-- Target: PostgreSQL 14+ (tested on 16). Run after 029.
--
-- Written with the Phase 4 screens: expense requests, payment vouchers, the
-- two-person void of a payment, and the remittance to the conference. The
-- steps themselves were already in the database (parts 5, 12, 15, 17, 22 and
-- 23). Six things were still missing.
--
-- 1. PAYEES, EXPENSE CATEGORIES AND VOUCHER LINES ASK FOR A PERMISSION. Any
--    user of the church could add a payee, change an expense category or add
--    a line to someone else's draft voucher. Now:
--      * a payee is added or changed with 'payments.create' or
--        'remittances.manage';
--      * an expense category with 'settings.manage' or 'ledger.post' (the
--        Administrator, who sets the church up, or the Treasurer), and it
--        points at an expense account;
--      * a voucher line with what preparing the voucher itself needs.
--
-- 2. ASKING FOR AN EXPENSE IS ONE STEP. request_expense(fund, description,
--    lines, ...) writes the request with its lines and submits it, so it is
--    numbered and waits for a second person. The total is the sum of the
--    lines. Conference money (tithe, conference offerings) is remitted, not
--    spent: a request names a church fund.
--
-- 3. PREPARING A VOUCHER IS ONE STEP. prepare_payment_voucher(account, method,
--    lines, ...) takes the approved requests it pays and how much of each,
--    writes the voucher's lines on the ledger accounts of each request's own
--    categories, and leaves the voucher waiting for approval. It refuses at
--    once a request that is not approved, and an amount that is more than
--    what is left of the request after what other vouchers already pay or
--    are waiting to pay. The way of paying fits the account: cash from a
--    drawer, safe or petty cash box, a cheque or bank transfer from a bank
--    account, mobile money from a mobile money account.
--
-- 4. A VOUCHER CAN BE SENT BACK. An approver could only approve. Now
--    return_payment_voucher(id, reason) sends a waiting voucher back to the
--    person who prepared it, and withdraw_payment_approval(id, reason) does
--    the same to an approved one that is not yet paid; both are written in
--    the approval trail. The preparer sends it again
--    (resend_payment_voucher) or discards it (discard_payment_voucher).
--    pay_payment_voucher(id, reference, cheque number) records the slip or
--    cheque number given at the time of paying and posts the voucher.
--
-- 5. PREPARING A REMITTANCE IS ONE STEP. prepare_remittance(account, method,
--    period, lines, ...) takes the conference funds and the amount of each,
--    clears each fund's own Due to Conference account, names the conference
--    as the payee (adding it to the payees the first time) and leaves the
--    voucher waiting for approval. It refuses more than is owed after what
--    is already waiting. v_remittance_owed shows, per fund, what is owed and
--    what is waiting.
--
-- 6. VOUCHERS WITH THE NAMES THE SCREENS SHOW: v_payments.
--
-- Nothing changes in who may do what: preparing needs 'payments.create'
-- ('remittances.manage' for a remittance), approving and voiding need
-- 'payments.approve', and nobody approves what they prepared or asked for.
-- The Administrator holds none of these (part 26).
-- =============================================================================


-- =============================================================================
-- 1. PERMISSIONS ON PAYEES, EXPENSE CATEGORIES AND VOUCHER LINES
-- =============================================================================
CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON payees
    FOR EACH ROW EXECUTE FUNCTION permission_guard('payments.create|remittances.manage', 'add or change a payee');

CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON expense_categories
    FOR EACH ROW EXECUTE FUNCTION permission_guard('settings.manage|ledger.post', 'add or change an expense category');

-- An expense category posts to an expense account
CREATE OR REPLACE FUNCTION expense_categories_account_check() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF nullif(btrim(NEW.name), '') IS NULL THEN RAISE EXCEPTION 'Give the expense category a name'; END IF;
    IF NOT EXISTS (SELECT 1 FROM ledger_accounts a
                    WHERE a.id = NEW.account_id AND a.church_id = NEW.church_id
                      AND a.account_type = 'expense' AND NOT a.is_header) THEN
        RAISE EXCEPTION 'An expense category points at an expense account of the ledger';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_expense_categories_account_check BEFORE INSERT OR UPDATE OF account_id, name ON expense_categories
    FOR EACH ROW EXECUTE FUNCTION expense_categories_account_check();

-- Replaces part 5's guard: a line is written with what preparing its voucher needs
CREATE OR REPLACE FUNCTION payment_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_status payment_status_type; v_kind payment_kind_type;
BEGIN
    SELECT p.status, p.kind INTO v_status, v_kind FROM payments p
     WHERE p.id = CASE WHEN TG_OP = 'DELETE' THEN OLD.payment_id ELSE NEW.payment_id END;
    IF v_status IN ('approved', 'paid', 'voided') THEN
        RAISE EXCEPTION 'Lines of an approved payment cannot be changed';
    END IF;
    IF v_status IS NOT NULL THEN          -- NULL: the voucher itself is being deleted
        PERFORM payments_prepare_permission(v_kind);
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;


-- =============================================================================
-- 2. ASKING FOR AN EXPENSE
-- =============================================================================
--   p_lines  [{"category_id": "...", "amount": 45000, "description": "..."}, ...]
--            ("quantity" and "unit_amount" may be given instead of "amount")
-- Returns the request's id. The request is submitted: numbered, and waiting
-- for someone else with 'expenses.approve'.
CREATE OR REPLACE FUNCTION request_expense(p_fund_id uuid, p_description text, p_lines jsonb,
                                           p_group_id uuid DEFAULT NULL, p_payee_id uuid DEFAULT NULL,
                                           p_needed_by date DEFAULT NULL, p_request_date date DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid; f funds; x record; v_n int := 0; v_total numeric(14,2) := 0; v_quantity numeric; v_unit numeric;
BEGIN
    PERFORM require_permission('expenses.request', 'ask for an expense');
    IF nullif(btrim(p_description), '') IS NULL THEN RAISE EXCEPTION 'Say what the money is for'; END IF;
    IF p_request_date > church_today() THEN RAISE EXCEPTION 'An expense request cannot be dated after today'; END IF;
    SELECT * INTO f FROM funds WHERE id = p_fund_id AND church_id = current_church_id() AND is_active;
    IF f.id IS NULL THEN RAISE EXCEPTION 'The fund was not found or is no longer in use'; END IF;
    IF f.fund_class = 'conference' THEN
        RAISE EXCEPTION 'Fund % holds conference money, which is remitted and not spent; choose a fund of the church', f.code;
    END IF;
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' OR jsonb_array_length(p_lines) = 0 THEN
        RAISE EXCEPTION 'An expense request needs at least one line with a category and an amount';
    END IF;

    FOR x IN SELECT * FROM jsonb_array_elements(p_lines) AS t(line) LOOP
        v_quantity := coalesce((x.line ->> 'quantity')::numeric, 1);
        v_unit     := coalesce((x.line ->> 'unit_amount')::numeric, (x.line ->> 'amount')::numeric);
        IF v_unit IS NULL OR v_unit <= 0 OR v_quantity <= 0 THEN
            RAISE EXCEPTION 'Each line of an expense request needs an amount more than zero';
        END IF;
        v_total := v_total + round(v_quantity * v_unit, 2);
    END LOOP;

    INSERT INTO expense_requests (church_id, request_date, needed_by, group_id, fund_id, payee_id, description, total_amount)
    VALUES (current_church_id(), coalesce(p_request_date, church_today()), p_needed_by, p_group_id, f.id, p_payee_id,
            btrim(p_description), v_total)
    RETURNING id INTO v_id;

    FOR x IN SELECT * FROM jsonb_array_elements(p_lines) AS t(line) LOOP
        v_n := v_n + 1;
        IF NOT EXISTS (SELECT 1 FROM expense_categories c
                        WHERE c.id = (x.line ->> 'category_id')::uuid AND c.church_id = current_church_id() AND c.is_active) THEN
            RAISE EXCEPTION 'Line % has no expense category, or one that is no longer in use', v_n;
        END IF;
        INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, description, quantity, unit_amount)
        VALUES (current_church_id(), v_id, v_n, (x.line ->> 'category_id')::uuid, nullif(btrim(x.line ->> 'description'), ''),
                coalesce((x.line ->> 'quantity')::numeric, 1),
                coalesce((x.line ->> 'unit_amount')::numeric, (x.line ->> 'amount')::numeric));
    END LOOP;

    PERFORM submit_expense_request(v_id);
    RETURN v_id;
END $$;


-- =============================================================================
-- 3. PREPARING A VOUCHER FOR APPROVED REQUESTS
-- =============================================================================
-- Does the way of paying fit the account? NULL when it does, else the reason.
CREATE OR REPLACE FUNCTION payment_method_problem(p_method payment_method_type, p_money_account_id uuid)
RETURNS text LANGUAGE plpgsql STABLE AS $$
DECLARE m money_accounts;
BEGIN
    SELECT * INTO m FROM money_accounts WHERE id = p_money_account_id AND church_id = current_church_id() AND is_active;
    IF m.id IS NULL THEN RETURN 'The account to pay from was not found or is no longer in use'; END IF;
    IF p_method = 'cash' AND m.kind NOT IN ('cash_drawer', 'safe', 'petty_cash') THEN
        RETURN format('Cash is paid from a drawer, a safe or a petty cash box, not from %s', m.name);
    ELSIF p_method IN ('cheque', 'bank_transfer') AND m.kind <> 'bank' THEN
        RETURN format('A cheque or a bank transfer is paid from a bank account, not from %s', m.name);
    ELSIF p_method = 'mobile_money' AND m.kind <> 'mobile_money' THEN
        RETURN format('A mobile money payment is paid from a mobile money account, not from %s', m.name);
    END IF;
    RETURN NULL;
END $$;

-- What is left of an approved request that no standing voucher pays or is
-- waiting to pay (drafts and vouchers waiting for approval count; voided
-- vouchers and voided lines do not). p_except leaves one voucher out.
CREATE OR REPLACE FUNCTION expense_request_uncommitted(p_request_id uuid, p_except uuid DEFAULT NULL) RETURNS numeric
LANGUAGE sql STABLE AS $$
    SELECT r.total_amount - coalesce((
               SELECT sum(l.amount)
               FROM payment_lines l
               JOIN payments p ON p.id = l.payment_id AND p.status <> 'voided'
               LEFT JOIN payment_line_voids v ON v.payment_line_id = l.id
               WHERE l.expense_request_id = r.id AND v.id IS NULL AND p.id IS DISTINCT FROM p_except), 0)
    FROM expense_requests r WHERE r.id = p_request_id AND r.church_id = current_church_id()
$$;

-- Shared by prepare_payment_voucher and prepare_remittance: the voucher's own row
CREATE OR REPLACE FUNCTION payment_voucher_open(p_kind payment_kind_type, p_money_account_id uuid,
                                                p_method payment_method_type, p_total numeric, p_payee_id uuid,
                                                p_description text, p_payment_date date, p_cheque_number text,
                                                p_reference text, p_period_start date, p_period_end date)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid; v_problem text;
BEGIN
    PERFORM payments_prepare_permission(p_kind);
    v_problem := payment_method_problem(p_method, p_money_account_id);
    IF v_problem IS NOT NULL THEN RAISE EXCEPTION '%', v_problem; END IF;
    IF p_payment_date > church_today() THEN RAISE EXCEPTION 'A payment cannot be dated after today'; END IF;
    IF p_method = 'cheque' AND nullif(btrim(p_cheque_number), '') IS NULL THEN
        RAISE EXCEPTION 'Write the cheque number: a cheque is approved with its number on it';
    END IF;
    IF p_payee_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payees y WHERE y.id = p_payee_id
                                                 AND y.church_id = current_church_id() AND y.is_active) THEN
        RAISE EXCEPTION 'The payee was not found or is no longer in use';
    END IF;
    INSERT INTO payments (church_id, payment_date, kind, money_account_id, payee_id, method, cheque_number, reference,
                          total_amount, period_start, period_end, description, status)
    VALUES (current_church_id(), coalesce(p_payment_date, church_today()), p_kind, p_money_account_id, p_payee_id, p_method,
            nullif(btrim(p_cheque_number), ''), nullif(btrim(p_reference), ''), p_total, p_period_start, p_period_end,
            btrim(p_description), 'pending_approval')
    RETURNING id INTO v_id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action)
    VALUES (current_church_id(), 'payment', v_id, 'submitted');
    RETURN v_id;
END $$;

--   p_lines  [{"expense_request_id": "...", "amount": 45000}, ...]
-- Returns the voucher's id. The voucher waits for someone else with
-- 'payments.approve' (approve_payment) and is then paid (pay_payment_voucher).
CREATE OR REPLACE FUNCTION prepare_payment_voucher(p_money_account_id uuid, p_method payment_method_type, p_lines jsonb,
                                                   p_payee_id uuid DEFAULT NULL, p_description text DEFAULT NULL,
                                                   p_payment_date date DEFAULT NULL, p_cheque_number text DEFAULT NULL,
                                                   p_reference text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE
    v_id uuid; x record; a record; r expense_requests; v_n int := 0; v_total numeric(14,2) := 0;
    v_rest numeric(14,2); v_take numeric(14,2); v_free numeric(14,2);
    v_payees uuid[]; v_what text[] := ARRAY[]::text[];
BEGIN
    PERFORM payments_prepare_permission('expense');
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' OR jsonb_array_length(p_lines) = 0 THEN
        RAISE EXCEPTION 'Choose at least one approved expense request to pay';
    END IF;

    -- the requests, checked before anything is written
    FOR x IN SELECT (t.line ->> 'expense_request_id')::uuid AS request_id, sum((t.line ->> 'amount')::numeric) AS amount
             FROM jsonb_array_elements(p_lines) AS t(line) GROUP BY 1 LOOP
        SELECT * INTO r FROM expense_requests WHERE id = x.request_id AND church_id = current_church_id();
        IF r.id IS NULL THEN RAISE EXCEPTION 'Expense request not found'; END IF;
        IF r.status <> 'approved' THEN
            RAISE EXCEPTION 'Expense request % is %; a voucher pays only an approved request',
                coalesce(r.request_number, r.description), r.status;
        END IF;
        IF x.amount IS NULL OR x.amount <= 0 THEN
            RAISE EXCEPTION 'Write how much of % this voucher pays', r.request_number;
        END IF;
        v_free := expense_request_uncommitted(r.id);
        IF x.amount > v_free THEN
            RAISE EXCEPTION 'Expense request % has % left that no other voucher pays or is waiting to pay; % is more than that',
                r.request_number, to_char(v_free, 'FM999,999,999,990.00'), to_char(x.amount, 'FM999,999,999,990.00');
        END IF;
        v_total  := v_total + x.amount;
        v_payees := v_payees || r.payee_id;
        v_what   := v_what || (r.request_number || ' ' || r.description);
    END LOOP;

    -- the payee of the requests, when they all name the same one
    IF p_payee_id IS NULL AND (SELECT count(DISTINCT y) = 1 AND count(y) = cardinality(v_payees) FROM unnest(v_payees) AS y) THEN
        p_payee_id := v_payees[1];
    END IF;

    v_id := payment_voucher_open('expense', p_money_account_id, p_method, v_total, p_payee_id,
                                 coalesce(nullif(btrim(p_description), ''), array_to_string(v_what, '; ')),
                                 p_payment_date, p_cheque_number, p_reference, NULL, NULL);

    -- each request's amount goes on the ledger accounts of its own lines, in their order
    FOR x IN SELECT (t.line ->> 'expense_request_id')::uuid AS request_id, sum((t.line ->> 'amount')::numeric) AS amount,
                    min(t.ord) AS ord
             FROM jsonb_array_elements(p_lines) WITH ORDINALITY AS t(line, ord) GROUP BY 1 ORDER BY 3 LOOP
        SELECT * INTO r FROM expense_requests WHERE id = x.request_id;
        v_rest := x.amount;
        FOR a IN SELECT c.account_id, sum(l.amount) AS asked, min(l.line_no) AS first_line,
                        coalesce((SELECT sum(pl.amount)
                                  FROM payment_lines pl
                                  JOIN payments p ON p.id = pl.payment_id AND p.status <> 'voided' AND p.id <> v_id
                                  LEFT JOIN payment_line_voids v ON v.payment_line_id = pl.id
                                  WHERE pl.expense_request_id = r.id AND pl.account_id = c.account_id AND v.id IS NULL), 0) AS covered
                 FROM expense_request_lines l JOIN expense_categories c ON c.id = l.category_id
                 WHERE l.request_id = r.id GROUP BY c.account_id ORDER BY 3 LOOP
            v_take := least(v_rest, greatest(a.asked - a.covered, 0));
            IF v_take > 0 THEN
                v_n := v_n + 1;
                INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, group_id,
                                           expense_request_id, amount, description)
                VALUES (current_church_id(), v_id, v_n, a.account_id, r.fund_id, r.group_id, r.id, v_take,
                        r.request_number || ' ' || r.description);
                v_rest := v_rest - v_take;
            END IF;
        END LOOP;
        IF v_rest > 0 THEN
            RAISE EXCEPTION 'Expense request % has no lines left to pay % against', r.request_number,
                to_char(v_rest, 'FM999,999,999,990.00');
        END IF;
    END LOOP;
    RETURN v_id;
END $$;


-- =============================================================================
-- 4. SENDING A VOUCHER BACK, SENDING IT AGAIN, DISCARDING IT, PAYING IT
-- =============================================================================
-- Replaces part 23's guard. The one change: someone with 'payments.approve'
-- may send a waiting voucher back to its preparer (pending_approval -> draft)
-- without holding the permission to prepare one.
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
        -- an approver sends a waiting voucher back, changing nothing else (part 30)
        IF OLD.status = 'pending_approval' AND NEW.status = 'draft' AND has_permission('payments.approve')
           AND (to_jsonb(NEW) - 'status') = (to_jsonb(OLD) - 'status') THEN
            RETURN NEW;
        END IF;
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

-- An approver sends a waiting voucher back to the person who prepared it.
CREATE OR REPLACE FUNCTION return_payment_voucher(p_payment_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE p payments;
BEGIN
    PERFORM require_permission('payments.approve', 'send a voucher back');
    SELECT * INTO p FROM payments WHERE id = p_payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.status <> 'pending_approval' THEN RAISE EXCEPTION 'Only a voucher that is waiting for approval can be sent back (this one is %)', p.status; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Say why the voucher is sent back'; END IF;
    IF p.prepared_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'You prepared this voucher; discard it instead';
    END IF;
    UPDATE payments SET status = 'draft' WHERE id = p.id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (p.church_id, 'payment', p.id, 'returned', btrim(p_reason));
END $$;

-- The approval of a voucher that is not yet paid is withdrawn; it goes back to its preparer.
CREATE OR REPLACE FUNCTION withdraw_payment_approval(p_payment_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE p payments;
BEGIN
    PERFORM require_permission('payments.approve', 'withdraw the approval of a payment');
    SELECT * INTO p FROM payments WHERE id = p_payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.status <> 'approved' THEN RAISE EXCEPTION 'Only an approved voucher that is not yet paid can have its approval withdrawn (this one is %)', p.status; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Say why the approval is withdrawn'; END IF;
    UPDATE payments SET status = 'draft' WHERE id = p.id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (p.church_id, 'payment', p.id, 'returned', 'Approval withdrawn: ' || btrim(p_reason));
END $$;

-- The preparer sends a voucher that came back for approval again.
CREATE OR REPLACE FUNCTION resend_payment_voucher(p_payment_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE p payments;
BEGIN
    SELECT * INTO p FROM payments WHERE id = p_payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.status <> 'draft' THEN RAISE EXCEPTION 'Only a voucher that was sent back can be sent again (this one is %)', p.status; END IF;
    UPDATE payments SET status = 'pending_approval' WHERE id = p.id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action)
    VALUES (p.church_id, 'payment', p.id, 'submitted');
END $$;

-- A voucher that is not approved is discarded; nothing was paid. The guard
-- asks for the permission to prepare one.
CREATE OR REPLACE FUNCTION discard_payment_voucher(p_payment_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE p payments;
BEGIN
    SELECT * INTO p FROM payments WHERE id = p_payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.status NOT IN ('draft', 'pending_approval') THEN
        RAISE EXCEPTION 'A voucher that is % cannot be discarded', p.status;
    END IF;
    DELETE FROM payments WHERE id = p.id;
END $$;

-- Pay an approved voucher: the slip, transaction or cheque number is recorded
-- if it was not on the voucher yet, and the voucher is posted (post_payment).
-- Returns the voucher number.
CREATE OR REPLACE FUNCTION pay_payment_voucher(p_payment_id uuid, p_reference text DEFAULT NULL,
                                               p_cheque_number text DEFAULT NULL) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE p payments;
BEGIN
    SELECT * INTO p FROM payments WHERE id = p_payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.status <> 'approved' THEN RAISE EXCEPTION 'Payment must be approved before it is paid'; END IF;
    IF p.reference IS NULL AND nullif(btrim(p_reference), '') IS NOT NULL THEN
        UPDATE payments SET reference = btrim(p_reference) WHERE id = p.id;
    END IF;
    IF p.cheque_number IS NULL AND nullif(btrim(p_cheque_number), '') IS NOT NULL THEN
        UPDATE payments SET cheque_number = btrim(p_cheque_number) WHERE id = p.id;
    END IF;
    RETURN post_payment(p.id);
END $$;


-- =============================================================================
-- 5. REMITTANCE TO THE CONFERENCE
-- =============================================================================
-- Per conference fund: what is owed, and what vouchers not yet paid already carry
CREATE VIEW v_remittance_owed WITH (security_invoker = true) AS
SELECT d.church_id, d.fund_id, d.code, f.name, f.name_local, d.remit_to_org_id, o.name AS conference,
       f.default_account_id, d.amount_due,
       coalesce((SELECT sum(l.amount)
                 FROM payment_lines l
                 JOIN payments p ON p.id = l.payment_id AND p.kind = 'remittance'
                                AND p.status IN ('draft', 'pending_approval', 'approved')
                 WHERE l.fund_id = d.fund_id), 0) AS waiting
FROM v_remittance_due d
JOIN funds f ON f.id = d.fund_id
LEFT JOIN organizations o ON o.id = d.remit_to_org_id;

--   p_lines  [{"fund_id": "...", "amount": 250000}, ...]
-- Returns the voucher's id; it waits for someone else with 'payments.approve'.
CREATE OR REPLACE FUNCTION prepare_remittance(p_money_account_id uuid, p_method payment_method_type,
                                              p_period_start date, p_period_end date, p_lines jsonb,
                                              p_payee_id uuid DEFAULT NULL, p_description text DEFAULT NULL,
                                              p_payment_date date DEFAULT NULL, p_cheque_number text DEFAULT NULL,
                                              p_reference text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE
    v_id uuid; x record; w v_remittance_owed; v_n int := 0; v_total numeric(14,2) := 0;
    v_org uuid; v_org_name text;
BEGIN
    PERFORM payments_prepare_permission('remittance');
    IF p_period_start IS NULL OR p_period_end IS NULL OR p_period_end < p_period_start THEN
        RAISE EXCEPTION 'Give the period the remittance covers, from its first day to its last';
    END IF;
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' OR jsonb_array_length(p_lines) = 0 THEN
        RAISE EXCEPTION 'Write the amount to remit for at least one fund';
    END IF;

    FOR x IN SELECT (t.line ->> 'fund_id')::uuid AS fund_id, sum((t.line ->> 'amount')::numeric) AS amount
             FROM jsonb_array_elements(p_lines) AS t(line) GROUP BY 1 LOOP
        SELECT * INTO w FROM v_remittance_owed WHERE fund_id = x.fund_id AND church_id = current_church_id();
        IF w.fund_id IS NULL THEN RAISE EXCEPTION 'Only a conference fund is remitted'; END IF;
        IF x.amount IS NULL OR x.amount <= 0 THEN RAISE EXCEPTION 'Write the amount to remit for fund %', w.code; END IF;
        IF w.default_account_id IS NULL THEN RAISE EXCEPTION 'Fund % has no Due to Conference account', w.code; END IF;
        IF x.amount > w.amount_due - w.waiting THEN
            IF w.waiting > 0 THEN
                RAISE EXCEPTION 'Fund % owes % and % is already on a remittance that is not yet paid, so % cannot be remitted',
                    w.code, to_char(w.amount_due, 'FM999,999,999,990.00'), to_char(w.waiting, 'FM999,999,999,990.00'),
                    to_char(x.amount, 'FM999,999,999,990.00');
            END IF;
            RAISE EXCEPTION 'Fund % owes %, less than the % to remit',
                w.code, to_char(w.amount_due, 'FM999,999,999,990.00'), to_char(x.amount, 'FM999,999,999,990.00');
        END IF;
        v_total := v_total + x.amount;
        v_org   := coalesce(v_org, w.remit_to_org_id);
    END LOOP;

    -- the conference as the payee; added to the payees the first time
    IF p_payee_id IS NULL AND v_org IS NOT NULL THEN
        SELECT id INTO p_payee_id FROM payees
         WHERE church_id = current_church_id() AND organization_id = v_org AND is_active ORDER BY name LIMIT 1;
        IF p_payee_id IS NULL THEN
            SELECT name INTO v_org_name FROM organizations WHERE id = v_org;
            INSERT INTO payees (church_id, name, kind, organization_id)
            VALUES (current_church_id(), v_org_name, 'organization', v_org)
            ON CONFLICT (church_id, name) DO UPDATE SET organization_id = EXCLUDED.organization_id, is_active = true
            RETURNING id INTO p_payee_id;
        END IF;
    END IF;

    v_id := payment_voucher_open('remittance', p_money_account_id, p_method, v_total, p_payee_id,
                                 coalesce(nullif(btrim(p_description), ''),
                                          'Remittance to the conference, ' || to_char(p_period_start, 'DD Mon YYYY')
                                          || ' to ' || to_char(p_period_end, 'DD Mon YYYY')),
                                 p_payment_date, p_cheque_number, p_reference, p_period_start, p_period_end);

    FOR x IN SELECT (t.line ->> 'fund_id')::uuid AS fund_id, sum((t.line ->> 'amount')::numeric) AS amount, min(t.ord) AS ord
             FROM jsonb_array_elements(p_lines) WITH ORDINALITY AS t(line, ord) GROUP BY 1 ORDER BY 3 LOOP
        SELECT * INTO w FROM v_remittance_owed WHERE fund_id = x.fund_id;
        v_n := v_n + 1;
        INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount, description)
        VALUES (current_church_id(), v_id, v_n, w.default_account_id, w.fund_id, x.amount, w.name);
    END LOOP;
    RETURN v_id;
END $$;


-- =============================================================================
-- 6. VOUCHERS WITH THE NAMES THE SCREENS SHOW
-- =============================================================================
CREATE VIEW v_payments WITH (security_invoker = true) AS
SELECT p.church_id, p.id, p.voucher_number, p.payment_date, p.kind, p.method, p.cheque_number, p.reference,
       p.total_amount, payment_standing_amount(p.id) AS standing_amount,
       p.period_start, p.period_end, p.description, p.status, p.created_at,
       p.money_account_id, m.name AS account_name, m.kind AS account_kind,
       p.payee_id, y.name AS payee_name,
       p.prepared_by, pu.full_name AS prepared_by_name,
       p.approved_by, au.full_name AS approved_by_name, p.approved_at,
       p.paid_by,     du.full_name AS paid_by_name,     p.paid_at,
       p.void_reason,
       (SELECT string_agg(DISTINCT r.request_number, ', ')
          FROM payment_lines l JOIN expense_requests r ON r.id = l.expense_request_id
         WHERE l.payment_id = p.id) AS request_numbers,
       -- why it came back, while it is back with its preparer
       b.comment AS returned_note, bu.full_name AS returned_by_name, b.acted_at AS returned_at,
       -- the void request that is waiting, if any (one per voucher, part 17)
       q.id AS void_request_id, q.document_type AS void_document_type, q.document_id AS void_document_id,
       q.reason AS void_request_reason, q.requested_by AS void_requested_by, qu.full_name AS void_requested_by_name,
       q.requested_at AS void_requested_at, ql.line_no AS void_line_no, ql.amount AS void_line_amount
FROM payments p
JOIN money_accounts m ON m.id = p.money_account_id
LEFT JOIN payees y ON y.id = p.payee_id
LEFT JOIN users pu ON pu.id = p.prepared_by
LEFT JOIN users au ON au.id = p.approved_by
LEFT JOIN users du ON du.id = p.paid_by
LEFT JOIN LATERAL (SELECT a.comment, a.user_id, a.acted_at FROM approval_actions a
                    WHERE a.document_type = 'payment' AND a.document_id = p.id AND a.action = 'returned'
                    ORDER BY a.acted_at DESC, a.id DESC LIMIT 1) b ON p.status = 'draft'
LEFT JOIN users bu ON bu.id = b.user_id
LEFT JOIN void_requests q ON q.payment_id = p.id AND q.status = 'pending'
LEFT JOIN payment_lines ql ON q.document_type = 'payment_line' AND ql.id = q.document_id
LEFT JOIN users qu ON qu.id = q.requested_by;


-- =============================================================================
-- 7. GRANTS
-- =============================================================================
GRANT SELECT ON v_payments, v_remittance_owed TO app_user;
REVOKE EXECUTE ON FUNCTION expense_categories_account_check(),
    request_expense(uuid, text, jsonb, uuid, uuid, date, date),
    payment_method_problem(payment_method_type, uuid), expense_request_uncommitted(uuid, uuid),
    payment_voucher_open(payment_kind_type, uuid, payment_method_type, numeric, uuid, text, date, text, text, date, date),
    prepare_payment_voucher(uuid, payment_method_type, jsonb, uuid, text, date, text, text),
    return_payment_voucher(uuid, text), withdraw_payment_approval(uuid, text), resend_payment_voucher(uuid),
    discard_payment_voucher(uuid), pay_payment_voucher(uuid, text, text),
    prepare_remittance(uuid, payment_method_type, date, date, jsonb, uuid, text, date, text, text)
    FROM PUBLIC;
GRANT EXECUTE ON FUNCTION request_expense(uuid, text, jsonb, uuid, uuid, date, date),
    payment_method_problem(payment_method_type, uuid), expense_request_uncommitted(uuid, uuid),
    payment_voucher_open(payment_kind_type, uuid, payment_method_type, numeric, uuid, text, date, text, text, date, date),
    prepare_payment_voucher(uuid, payment_method_type, jsonb, uuid, text, date, text, text),
    return_payment_voucher(uuid, text), withdraw_payment_approval(uuid, text), resend_payment_voucher(uuid),
    discard_payment_voucher(uuid), pay_payment_voucher(uuid, text, text),
    prepare_remittance(uuid, payment_method_type, date, date, jsonb, uuid, text, date, text, text)
    TO app_user;
