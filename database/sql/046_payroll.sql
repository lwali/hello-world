-- =============================================================================
-- SDA Church Treasury App — Part 46: payroll and church workers' allowances.
-- Target: PostgreSQL 14+ (tested on 16). Run after 045.
--
-- A local church pays a few people itself: a guard, a cleaner, a secretary, a
-- Bible worker, and helpers who get an allowance. (Pastors are paid by the
-- conference and are not on a church's payroll.) This part keeps those
-- workers, works out each month's pay, has a second person approve it, and
-- hands the amounts to the paying-out steps the church already uses.
--
-- 1. WHO.
--      'payroll.manage'   keeps the workers and the pay items, prepares the
--                         month's pay run and sends it for approval
--                         (Treasurer, Assistant Treasurer);
--      'payroll.approve'  approves a pay run, never one the same person
--                         prepared or sent (Treasurer, Pastor / Elder);
--      'payroll.view'     reads the workers, the runs and the payslips
--                         (those two roles' holders and the Auditor).
--    Pay is private: the row-level security of every payroll table asks for
--    one of the three, so the Administrator, the Clerk and the tellers read
--    no worker and no pay.
--
-- 2. WORKERS AND PAY ITEMS.
--      payroll_workers       a worker: a person on record or a name, the job,
--                            the monthly pay (or allowance), the church fund
--                            and department that pay, how the worker is paid;
--      payroll_items         the church's list of pay items: an allowance
--                            (added to the pay), a deduction (taken from it)
--                            or a contribution of the church (paid on top,
--                            such as the employer's share of a pension fund).
--                            An item is a fixed amount, a percentage of the
--                            basic pay, or a percentage of the gross pay. A
--                            deduction or contribution names who it is paid
--                            to (a payee), or, for a deduction such as an
--                            advance repaid, that the church keeps it;
--      payroll_worker_items  the items a worker gets every month, each with
--                            the worker's own amount or percentage when it
--                            differs from the item's usual one.
--    Nothing here works out income tax from tax bands. PAYE is a deduction
--    like any other: its amount is typed for the month.
--
-- 3. THE MONTH'S PAY RUN (payroll_runs, payroll_run_lines,
--    payroll_run_line_items). One run a month. Its steps:
--      prepare_payroll_run(month, pay date, notes)  a draft with a line for
--                            each worker at work in the month, worked out from
--                            the worker's pay and items;
--      set_payroll_line / add_payroll_line / remove_payroll_line /
--      refresh_payroll_run   change the draft: this month's amounts for one
--                            worker, a worker added or left out, or the whole
--                            draft worked out again;
--      submit_payroll_run    sends it for approval;
--      return_payroll_run    back to a draft, with a reason;
--      approve_payroll_run   by someone else. From here the run is fixed;
--      cancel_payroll_run    a draft or a sent run, or an approved one that
--                            no voucher has paid or is waiting to pay.
--    The run's tables are written by these steps only.
--
-- 4. PAYING. Approving a run makes expense requests that are already
--    approved (the run's approval is their approval), per fund and
--    department:
--      * one for the net pay of the workers;
--      * one for each payee the run owes: what was taken from the workers'
--        pay for it and what the church adds (a tax office, a pension fund).
--    A deduction the church keeps makes no request. From there the money
--    leaves as any other: a payment voucher prepared by one person, approved
--    by another, paid from a money account, and refused when it would take a
--    fund below zero. One voucher can pay all the workers, or one voucher
--    each. Pay is an expense of the fund on the day it is paid, like every
--    other expense; nothing is posted by the run itself.
--    A request of a pay run is not made, changed or cancelled by hand: it
--    follows its run.
--
-- 5. FOR THE SCREENS.
--      payroll_worker_pay(worker)     what a worker's month comes to now
--      v_payroll_workers, v_payroll_runs
--      payroll_run_sheet(run)         a run with its lines, items and requests
--      payroll_summary(from, to)      approved runs of a period: per worker,
--                                     per item and per month
--      seed_payroll_defaults(church)  the ledger account, the three expense
--                                     categories and the usual pay items
-- =============================================================================


-- =============================================================================
-- 1. THE PERMISSIONS
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('payroll.view',    'payroll', 'See the workers, their pay, the pay runs and the payslips'),
    ('payroll.manage',  'payroll', 'Keep the workers and their pay, and prepare the monthly pay run'),
    ('payroll.approve', 'payroll', 'Approve a pay run that someone else prepared')
ON CONFLICT (code) DO NOTHING;

-- Part 44's function with the payroll permissions for the Assistant Treasurer
-- and the Pastor / Elder. The Treasurer has every permission outside
-- administration and the Auditor every '.view', so both have theirs already.
CREATE OR REPLACE FUNCTION seed_church_roles(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO roles (church_id, name, description, is_system) VALUES
        (p_church_id, 'Administrator',       'Sets up the church, its users and money accounts; records no money', true),
        (p_church_id, 'Treasurer',           'Runs the treasury', true),
        (p_church_id, 'Assistant Treasurer', 'Records giving, prepares payments, and is a second person on approvals', true),
        (p_church_id, 'Receiver / Teller',   'Records tithes and offerings only', true),
        (p_church_id, 'Clerk',               'Keeps the membership records', true),
        (p_church_id, 'Pastor / Elder',      'Views members and reports; a second person on approvals', true),
        (p_church_id, 'Auditor',             'Read-only access to everything incl. audit log', true)
    ON CONFLICT DO NOTHING;

    INSERT INTO role_permissions (church_id, role_id, permission_code)
    SELECT p_church_id, r.id, p.code
    FROM roles r
    JOIN permissions p ON
        (r.name = 'Administrator'       AND p.code = ANY (administrator_permissions()))
     OR (r.name = 'Treasurer'           AND p.module NOT IN ('admin') )
     OR (r.name = 'Treasurer'           AND p.code = 'audit.view')
     OR (r.name = 'Assistant Treasurer' AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.void.approve',
                                                      'tellers.supervise', 'receipts.print', 'batches.close',
                                                      'members.chat', 'expenses.request', 'payments.create',
                                                      'payments.approve', 'transfers.create', 'transfers.approve',
                                                      'funds.transfer.request', 'funds.transfer.approve',
                                                      'ledger.view', 'pledges.manage', 'assets.view',
                                                      'payroll.view', 'payroll.manage'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage', 'sms.bulk'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view',
                                                      'receipts.void.approve', 'payments.approve',
                                                      'funds.transfer.approve', 'transfers.approve', 'sms.bulk',
                                                      'assets.view', 'payroll.view', 'payroll.approve'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, x.code
FROM roles r
JOIN (VALUES ('Treasurer', 'payroll.view'), ('Treasurer', 'payroll.manage'), ('Treasurer', 'payroll.approve'),
             ('Assistant Treasurer', 'payroll.view'), ('Assistant Treasurer', 'payroll.manage'),
             ('Pastor / Elder', 'payroll.view'), ('Pastor / Elder', 'payroll.approve'),
             ('Auditor', 'payroll.view')) AS x(role, code) ON x.role = r.name
WHERE r.is_system
ON CONFLICT DO NOTHING;

CREATE OR REPLACE FUNCTION payroll_readable() RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT has_permission('payroll.view') OR has_permission('payroll.manage') OR has_permission('payroll.approve')
$$;

CREATE OR REPLACE FUNCTION require_payroll_read() RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT payroll_readable() THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see the payroll', 'payroll.view'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
END $$;

-- True inside a payroll step; the run's tables and the requests of a run are
-- written only then.
CREATE OR REPLACE FUNCTION payroll_step() RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT coalesce(current_setting('app.payroll_step', true), '') = 'on'
$$;


-- =============================================================================
-- 2. THE TABLES
-- =============================================================================
ALTER TABLE expense_categories
    ADD COLUMN payroll_use text CHECK (payroll_use IN ('pay', 'allowance', 'employer'));
CREATE UNIQUE INDEX expense_categories_payroll_use_uq ON expense_categories (church_id, payroll_use)
    WHERE payroll_use IS NOT NULL;
COMMENT ON COLUMN expense_categories.payroll_use IS
    'The category a pay run charges: pay (workers'' pay), allowance (workers on an allowance), employer (the church''s own contributions)';

CREATE TABLE payroll_items (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL REFERENCES churches(id) DEFAULT current_church_id(),
    name            text NOT NULL CHECK (btrim(name) <> ''),
    kind            text NOT NULL CHECK (kind IN ('allowance', 'deduction', 'employer')),
    calc            text NOT NULL DEFAULT 'fixed' CHECK (calc IN ('fixed', 'percent_basic', 'percent_gross')),
    rate            numeric(14,4) CHECK (rate >= 0),     -- the usual amount, or the usual percentage
    payee_id        uuid,                                -- who a deduction or a contribution is paid to
    kept_by_church  boolean NOT NULL DEFAULT false,      -- a deduction the church keeps (an advance repaid)
    is_active       boolean NOT NULL DEFAULT true,
    sort_order      integer NOT NULL DEFAULT 0,
    UNIQUE (church_id, name),
    UNIQUE (church_id, id),
    CHECK (calc = 'fixed' OR rate IS NULL OR rate <= 100),
    CHECK (kind <> 'allowance' OR (calc <> 'percent_gross' AND payee_id IS NULL AND NOT kept_by_church)),
    CHECK (kind <> 'employer' OR NOT kept_by_church),
    CHECK (NOT (kept_by_church AND payee_id IS NOT NULL)),
    FOREIGN KEY (church_id, payee_id) REFERENCES payees (church_id, id)
);

CREATE TABLE payroll_workers (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL REFERENCES churches(id) DEFAULT current_church_id(),
    person_id       uuid,                                -- when the worker is in people
    name            text NOT NULL CHECK (btrim(name) <> ''),
    job_title       text,
    kind            text NOT NULL DEFAULT 'employee' CHECK (kind IN ('employee', 'allowance')),
    start_date      date NOT NULL DEFAULT church_today(),
    end_date        date,
    basic_pay       numeric(14,2) NOT NULL DEFAULT 0 CHECK (basic_pay >= 0),   -- a month's pay, or a month's allowance
    fund_id         uuid NOT NULL,                       -- the church fund that pays
    group_id        uuid,                                -- the department, if one
    pay_method      text CHECK (pay_method IN ('cash', 'bank_transfer', 'mobile_money', 'cheque')),
    bank_name       text,
    pay_account     text,                                -- bank account or mobile money number
    tax_number      text,                                -- TIN
    pension_number  text,                                -- the worker's number at the pension fund
    notes           text,
    is_active       boolean NOT NULL DEFAULT true,
    created_by      uuid REFERENCES users(id),
    created_at      timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (end_date IS NULL OR end_date >= start_date),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, fund_id)   REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, group_id)  REFERENCES groups (church_id, id)
);
CREATE UNIQUE INDEX payroll_workers_person_uq ON payroll_workers (church_id, person_id) WHERE person_id IS NOT NULL;

CREATE TABLE payroll_worker_items (
    id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id   uuid NOT NULL REFERENCES churches(id) DEFAULT current_church_id(),
    worker_id   uuid NOT NULL,
    item_id     uuid NOT NULL,
    value       numeric(14,4) CHECK (value >= 0),        -- the worker's own amount or percentage; empty: the item's usual one
    UNIQUE (worker_id, item_id),
    FOREIGN KEY (church_id, worker_id) REFERENCES payroll_workers (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, item_id)   REFERENCES payroll_items (church_id, id)
);

CREATE TABLE payroll_runs (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL REFERENCES churches(id) DEFAULT current_church_id(),
    run_number      text NOT NULL,
    period_month    date NOT NULL CHECK (period_month = date_trunc('month', period_month)::date),
    pay_date        date,
    status          text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'cancelled')),
    notes           text,
    prepared_by     uuid NOT NULL REFERENCES users(id),
    prepared_at     timestamptz NOT NULL DEFAULT now(),
    submitted_by    uuid REFERENCES users(id),
    submitted_at    timestamptz,
    approved_by     uuid REFERENCES users(id),
    approved_at     timestamptz,
    decision_note   text,                                -- why it was sent back or cancelled, or a note on approval
    UNIQUE (church_id, id),
    UNIQUE (church_id, run_number),
    CHECK (approved_by IS NULL OR (approved_by IS DISTINCT FROM prepared_by AND approved_by IS DISTINCT FROM submitted_by))
);
CREATE UNIQUE INDEX payroll_runs_month_uq ON payroll_runs (church_id, period_month) WHERE status <> 'cancelled';

CREATE TABLE payroll_run_lines (
    id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id   uuid NOT NULL REFERENCES churches(id) DEFAULT current_church_id(),
    run_id      uuid NOT NULL,
    worker_id   uuid NOT NULL,
    worker_name text NOT NULL,
    job_title   text,
    kind        text NOT NULL,
    fund_id     uuid NOT NULL,
    group_id    uuid,
    basic       numeric(14,2) NOT NULL DEFAULT 0 CHECK (basic >= 0),
    allowances  numeric(14,2) NOT NULL DEFAULT 0,
    gross       numeric(14,2) NOT NULL DEFAULT 0,
    deductions  numeric(14,2) NOT NULL DEFAULT 0,
    employer    numeric(14,2) NOT NULL DEFAULT 0,
    net         numeric(14,2) NOT NULL DEFAULT 0 CHECK (net >= 0),
    note        text,
    UNIQUE (run_id, worker_id),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, run_id)    REFERENCES payroll_runs (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, worker_id) REFERENCES payroll_workers (church_id, id),
    FOREIGN KEY (church_id, fund_id)   REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, group_id)  REFERENCES groups (church_id, id)
);

CREATE TABLE payroll_run_line_items (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL REFERENCES churches(id) DEFAULT current_church_id(),
    line_id         uuid NOT NULL,
    item_id         uuid NOT NULL,
    name            text NOT NULL,
    kind            text NOT NULL CHECK (kind IN ('allowance', 'deduction', 'employer')),
    amount          numeric(14,2) NOT NULL CHECK (amount > 0),
    payee_id        uuid,
    kept_by_church  boolean NOT NULL DEFAULT false,
    sort_order      integer NOT NULL DEFAULT 0,
    UNIQUE (line_id, item_id),
    FOREIGN KEY (church_id, line_id)  REFERENCES payroll_run_lines (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, item_id)  REFERENCES payroll_items (church_id, id),
    FOREIGN KEY (church_id, payee_id) REFERENCES payees (church_id, id)
);

ALTER TABLE expense_requests
    ADD COLUMN payroll_run_id uuid,
    ADD CONSTRAINT expense_requests_payroll_run_fk FOREIGN KEY (church_id, payroll_run_id) REFERENCES payroll_runs (church_id, id);
CREATE INDEX expense_requests_payroll_run_idx ON expense_requests (church_id, payroll_run_id) WHERE payroll_run_id IS NOT NULL;

DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['payroll_items', 'payroll_workers', 'payroll_worker_items',
                             'payroll_runs', 'payroll_run_lines', 'payroll_run_line_items'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id() AND (SELECT payroll_readable()))
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;
SELECT enable_subscription_lock('payroll_items', 'payroll_workers', 'payroll_worker_items',
                                'payroll_runs', 'payroll_run_lines', 'payroll_run_line_items');
SELECT enable_audit('payroll_items', 'payroll_workers', 'payroll_worker_items', 'payroll_runs', 'payroll_run_lines');


-- =============================================================================
-- 3. GUARDS: WORKERS AND PAY ITEMS
-- =============================================================================
CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_items
    FOR EACH ROW EXECUTE FUNCTION permission_guard('payroll.manage', 'add or change a pay item');
CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_workers
    FOR EACH ROW EXECUTE FUNCTION permission_guard('payroll.manage', 'add or change a worker on the payroll');
CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_worker_items
    FOR EACH ROW EXECUTE FUNCTION permission_guard('payroll.manage', 'add or change a worker on the payroll');

CREATE OR REPLACE FUNCTION payroll_items_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF EXISTS (SELECT 1 FROM payroll_run_line_items i WHERE i.item_id = OLD.id) THEN
            RAISE EXCEPTION 'Pay item % has been used in a pay run and is not deleted; mark it as no longer in use', OLD.name;
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'UPDATE' AND NEW.church_id IS DISTINCT FROM OLD.church_id THEN
        RAISE EXCEPTION 'A pay item stays in its church';
    END IF;
    IF TG_OP = 'UPDATE' AND NEW.kind IS DISTINCT FROM OLD.kind
       AND EXISTS (SELECT 1 FROM payroll_run_line_items i WHERE i.item_id = OLD.id) THEN
        RAISE EXCEPTION 'Pay item % has been used in a pay run; what kind of item it is cannot change. Add a new item instead', OLD.name;
    END IF;
    NEW.name := btrim(NEW.name);
    IF NEW.payee_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payees y WHERE y.id = NEW.payee_id AND y.is_active) THEN
        RAISE EXCEPTION 'The payee of a pay item was not found or is no longer in use';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payroll_items_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_items
    FOR EACH ROW EXECUTE FUNCTION payroll_items_guard();

CREATE OR REPLACE FUNCTION payroll_workers_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE f funds;
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF EXISTS (SELECT 1 FROM payroll_run_lines l WHERE l.worker_id = OLD.id) THEN
            RAISE EXCEPTION '% has been in a pay run and is not deleted; give the last day of work instead', OLD.name;
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        NEW.created_by := coalesce(current_app_user_id(), NEW.created_by);
        NEW.created_at := now();
    ELSIF NEW.church_id IS DISTINCT FROM OLD.church_id OR NEW.created_by IS DISTINCT FROM OLD.created_by
          OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'A worker stays in the church, and who entered the worker is not changed';
    END IF;
    NEW.name := btrim(NEW.name);
    SELECT * INTO f FROM funds WHERE id = NEW.fund_id AND church_id = NEW.church_id;
    IF f.id IS NULL OR NOT f.is_active THEN RAISE EXCEPTION 'The fund that pays the worker was not found or is no longer in use'; END IF;
    IF f.fund_class = 'conference' THEN
        RAISE EXCEPTION 'Fund % holds conference money, which is remitted and not spent; a worker is paid from a fund of the church', f.code;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payroll_workers_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_workers
    FOR EACH ROW EXECUTE FUNCTION payroll_workers_guard();


-- =============================================================================
-- 4. GUARDS: THE RUN IS WRITTEN BY ITS STEPS, AND SO ARE ITS REQUESTS
-- =============================================================================
CREATE OR REPLACE FUNCTION payroll_run_tables_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF app_is_acting() AND NOT payroll_step() THEN
        RAISE EXCEPTION 'A pay run is changed by its steps (prepare, change a line, send, approve, cancel), not by hand';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_payroll_runs_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_runs
    FOR EACH ROW EXECUTE FUNCTION payroll_run_tables_guard();
CREATE TRIGGER trg_payroll_run_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_run_lines
    FOR EACH ROW EXECUTE FUNCTION payroll_run_tables_guard();
CREATE TRIGGER trg_payroll_run_line_items_guard BEFORE INSERT OR UPDATE OR DELETE ON payroll_run_line_items
    FOR EACH ROW EXECUTE FUNCTION payroll_run_tables_guard();

-- Replaces part 22's guard. New: a request of a pay run is made approved by
-- approving the run (asked by who sent the run, decided by who approved it),
-- is cancelled only with its run, and never changes which run it belongs to.
-- Everything else is as it was.
CREATE OR REPLACE FUNCTION expense_requests_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id(); v_step text[]; v_payroll boolean := payroll_step();
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft expense request can be deleted; cancel it instead'; END IF;
        PERFORM require_permission('expenses.request', 'delete an expense request');
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.payroll_run_id IS NOT NULL THEN
            IF NOT v_payroll THEN
                RAISE EXCEPTION 'An expense request of a pay run is made by approving the run';
            END IF;
            IF NEW.status <> 'approved' OR NEW.decided_by IS DISTINCT FROM v_me OR NEW.requested_by IS NULL THEN
                RAISE EXCEPTION 'An expense request of a pay run starts approved, by the person who approved the run';
            END IF;
            NEW.decided_at := now();
            RETURN NEW;
        END IF;
        PERFORM require_permission('expenses.request', 'ask for an expense');
        IF NEW.status NOT IN ('draft', 'submitted') THEN
            RAISE EXCEPTION 'An expense request starts as a draft or submitted; someone else approves it';
        END IF;
        NEW.requested_by := v_me;
        NEW.decided_by := NULL;  NEW.decided_at := NULL;  NEW.decision_note := NULL;
        RETURN NEW;
    END IF;

    IF NEW.payroll_run_id IS DISTINCT FROM OLD.payroll_run_id THEN
        RAISE EXCEPTION 'An expense request does not move into or out of a pay run';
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
        IF OLD.payroll_run_id IS NOT NULL THEN
            IF NOT v_payroll THEN
                RAISE EXCEPTION 'Expense request % belongs to a pay run; cancel the pay run instead',
                    coalesce(OLD.request_number, OLD.id::text);
            END IF;
        ELSIF OLD.requested_by IS DISTINCT FROM v_me THEN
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

-- Replaces part 15's guard: approving a pay run writes the lines of its
-- (already approved) requests. Everything else is as it was.
CREATE OR REPLACE FUNCTION expense_request_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_status request_status_type; v_run uuid;
BEGIN
    SELECT status, payroll_run_id INTO v_status, v_run FROM expense_requests
     WHERE id = CASE WHEN TG_OP = 'DELETE' THEN OLD.request_id ELSE NEW.request_id END;
    IF v_status IS NULL THEN RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END; END IF;   -- request being deleted
    IF TG_OP = 'INSERT' AND v_run IS NOT NULL AND v_status = 'approved' AND payroll_step() THEN
        RETURN NEW;
    END IF;
    IF v_status NOT IN ('draft', 'submitted') THEN
        RAISE EXCEPTION 'Lines of an expense request that is % cannot be changed', v_status;
    END IF;
    PERFORM require_permission('expenses.request', 'change an expense request');
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;


-- =============================================================================
-- 5. WHAT A WORKER'S MONTH COMES TO
-- =============================================================================
-- An item's amount for a pay: p_value is the amount for a fixed item, the
-- percentage otherwise.
CREATE OR REPLACE FUNCTION payroll_item_amount(p_calc text, p_value numeric, p_basic numeric, p_gross numeric) RETURNS numeric
LANGUAGE sql IMMUTABLE AS $$
    SELECT round(CASE p_calc WHEN 'fixed'         THEN coalesce(p_value, 0)
                             WHEN 'percent_basic' THEN coalesce(p_basic, 0) * coalesce(p_value, 0) / 100
                             WHEN 'percent_gross' THEN coalesce(p_gross, 0) * coalesce(p_value, 0) / 100
                             ELSE 0 END, 2)
$$;

-- The items a worker gets every month, each with its amount for a basic pay.
-- Allowances are worked out first; the gross pay is the basic pay and the
-- allowances; deductions and the church's contributions follow.
CREATE OR REPLACE FUNCTION payroll_worker_items_for(p_worker_id uuid, p_basic numeric)
RETURNS TABLE (item_id uuid, name text, kind text, calc text, value numeric, amount numeric,
               payee_id uuid, kept_by_church boolean, sort_order integer)
LANGUAGE sql STABLE AS $$
    WITH mine AS (
        SELECT i.id, i.name, i.kind, i.calc, coalesce(wi.value, i.rate, 0) AS value, i.payee_id, i.kept_by_church, i.sort_order
        FROM payroll_worker_items wi
        JOIN payroll_items i ON i.id = wi.item_id AND i.is_active
        WHERE wi.worker_id = p_worker_id AND wi.church_id = current_church_id()
    ), gross AS (
        SELECT coalesce(p_basic, 0) + coalesce(sum(payroll_item_amount(m.calc, m.value, p_basic, 0)) FILTER (WHERE m.kind = 'allowance'), 0) AS gross
        FROM mine m
    )
    SELECT m.id, m.name, m.kind, m.calc, m.value, payroll_item_amount(m.calc, m.value, p_basic, g.gross),
           m.payee_id, m.kept_by_church, m.sort_order
    FROM mine m CROSS JOIN gross g
$$;

CREATE OR REPLACE FUNCTION payroll_worker_pay(p_worker_id uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE w payroll_workers; v jsonb;
BEGIN
    PERFORM require_payroll_read();
    SELECT * INTO w FROM payroll_workers WHERE id = p_worker_id AND church_id = current_church_id();
    IF w.id IS NULL THEN RAISE EXCEPTION 'Worker not found'; END IF;
    SELECT jsonb_build_object(
        'basic', w.basic_pay,
        'allowances', coalesce(sum(i.amount) FILTER (WHERE i.kind = 'allowance'), 0),
        'gross', w.basic_pay + coalesce(sum(i.amount) FILTER (WHERE i.kind = 'allowance'), 0),
        'deductions', coalesce(sum(i.amount) FILTER (WHERE i.kind = 'deduction'), 0),
        'employer', coalesce(sum(i.amount) FILTER (WHERE i.kind = 'employer'), 0),
        'net', w.basic_pay + coalesce(sum(i.amount) FILTER (WHERE i.kind = 'allowance'), 0)
                           - coalesce(sum(i.amount) FILTER (WHERE i.kind = 'deduction'), 0),
        'items', coalesce(jsonb_agg(jsonb_build_object('item_id', i.item_id, 'name', i.name, 'kind', i.kind, 'calc', i.calc,
                                                       'value', i.value, 'amount', i.amount)
                                    ORDER BY array_position(ARRAY['allowance', 'deduction', 'employer'], i.kind), i.sort_order, i.name)
                          FILTER (WHERE i.item_id IS NOT NULL), '[]'::jsonb))
    INTO v
    FROM payroll_worker_items_for(w.id, w.basic_pay) i;
    RETURN v;
END $$;


-- =============================================================================
-- 6. THE PAY RUN'S STEPS
-- =============================================================================
CREATE OR REPLACE FUNCTION payroll_month_name(p_month date) RETURNS text
LANGUAGE sql IMMUTABLE AS $$ SELECT to_char(p_month, 'FMMonth YYYY') $$;

-- A draft run, locked for the step that changes it.
CREATE OR REPLACE FUNCTION payroll_draft(p_run_id uuid) RETURNS payroll_runs
LANGUAGE plpgsql AS $$
DECLARE r payroll_runs;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('payroll.manage', 'prepare a pay run');
    SELECT * INTO r FROM payroll_runs WHERE id = p_run_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Pay run not found'; END IF;
    IF r.status <> 'draft' THEN
        RAISE EXCEPTION 'Pay run % is % and is no longer changed', r.run_number,
            CASE r.status WHEN 'submitted' THEN 'waiting for approval' ELSE r.status END;
    END IF;
    RETURN r;
END $$;

-- Sets a line's totals from its basic pay and its items.
CREATE OR REPLACE FUNCTION payroll_line_totals(p_line_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE l payroll_run_lines; v_all numeric; v_ded numeric; v_emp numeric;
BEGIN
    SELECT * INTO l FROM payroll_run_lines WHERE id = p_line_id;
    SELECT coalesce(sum(amount) FILTER (WHERE kind = 'allowance'), 0), coalesce(sum(amount) FILTER (WHERE kind = 'deduction'), 0),
           coalesce(sum(amount) FILTER (WHERE kind = 'employer'), 0)
      INTO v_all, v_ded, v_emp FROM payroll_run_line_items WHERE line_id = p_line_id;
    IF l.basic + v_all - v_ded < 0 THEN
        RAISE EXCEPTION 'The deductions of % (%) are more than the pay (%)', l.worker_name,
            to_char(v_ded, 'FM999,999,999,990.00'), to_char(l.basic + v_all, 'FM999,999,999,990.00');
    END IF;
    UPDATE payroll_run_lines
       SET allowances = v_all, gross = l.basic + v_all, deductions = v_ded, employer = v_emp, net = l.basic + v_all - v_ded
     WHERE id = p_line_id;
END $$;

-- A worker's line in a run, worked out from the worker's pay and items.
CREATE OR REPLACE FUNCTION payroll_fill_line(p_run_id uuid, p_worker_id uuid) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE w payroll_workers; v_line uuid;
BEGIN
    SELECT * INTO w FROM payroll_workers WHERE id = p_worker_id AND church_id = current_church_id();
    INSERT INTO payroll_run_lines (church_id, run_id, worker_id, worker_name, job_title, kind, fund_id, group_id, basic)
    VALUES (w.church_id, p_run_id, w.id, w.name, w.job_title, w.kind, w.fund_id, w.group_id, w.basic_pay)
    RETURNING id INTO v_line;
    INSERT INTO payroll_run_line_items (church_id, line_id, item_id, name, kind, amount, payee_id, kept_by_church, sort_order)
    SELECT w.church_id, v_line, i.item_id, i.name, i.kind, i.amount, i.payee_id, i.kept_by_church, i.sort_order
    FROM payroll_worker_items_for(w.id, w.basic_pay) i WHERE i.amount > 0;
    PERFORM payroll_line_totals(v_line);
    RETURN v_line;
END $$;

-- Was the worker at work in the month?
CREATE OR REPLACE FUNCTION payroll_worker_in_month(w payroll_workers, p_month date) RETURNS boolean
LANGUAGE sql IMMUTABLE AS $$
    SELECT w.is_active AND w.start_date <= (p_month + interval '1 month - 1 day')::date
       AND (w.end_date IS NULL OR w.end_date >= p_month)
$$;

CREATE OR REPLACE FUNCTION prepare_payroll_run(p_month date, p_pay_date date DEFAULT NULL, p_notes text DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE v_month date := date_trunc('month', p_month)::date; v_id uuid; v_other text; w payroll_workers; v_n integer := 0;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('payroll.manage', 'prepare a pay run');
    IF p_month IS NULL THEN RAISE EXCEPTION 'Choose the month of the pay run'; END IF;
    IF v_month > (date_trunc('month', church_today()) + interval '1 month')::date THEN
        RAISE EXCEPTION 'A pay run is prepared for this month or the next at the latest, not for %', payroll_month_name(v_month);
    END IF;
    SELECT run_number INTO v_other FROM payroll_runs
     WHERE church_id = current_church_id() AND period_month = v_month AND status <> 'cancelled';
    IF v_other IS NOT NULL THEN
        RAISE EXCEPTION '% already has a pay run (%); a month has one', payroll_month_name(v_month), v_other;
    END IF;
    IF p_pay_date < v_month THEN RAISE EXCEPTION 'The pay date cannot be before the month that is paid'; END IF;

    PERFORM set_config('app.payroll_step', 'on', true);
    INSERT INTO payroll_runs (church_id, run_number, period_month, pay_date, notes, prepared_by)
    VALUES (current_church_id(), next_document_number('payroll', v_month), v_month, p_pay_date, nullif(btrim(p_notes), ''),
            current_app_user_id())
    RETURNING id INTO v_id;
    FOR w IN SELECT * FROM payroll_workers WHERE church_id = current_church_id() ORDER BY name LOOP
        CONTINUE WHEN NOT payroll_worker_in_month(w, v_month);
        PERFORM payroll_fill_line(v_id, w.id);
        v_n := v_n + 1;
    END LOOP;
    PERFORM set_config('app.payroll_step', 'off', true);
    IF v_n = 0 THEN
        RAISE EXCEPTION 'No worker is at work in %; add the workers first', payroll_month_name(v_month);
    END IF;
    RETURN v_id;
END $$;

-- The whole draft worked out again from the workers' pay as it is now. What
-- was typed for this month only is lost.
CREATE OR REPLACE FUNCTION refresh_payroll_run(p_run_id uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE r payroll_runs := payroll_draft(p_run_id); w payroll_workers; v_n integer := 0;
BEGIN
    PERFORM set_config('app.payroll_step', 'on', true);
    DELETE FROM payroll_run_lines WHERE run_id = r.id;
    FOR w IN SELECT * FROM payroll_workers WHERE church_id = current_church_id() ORDER BY name LOOP
        CONTINUE WHEN NOT payroll_worker_in_month(w, r.period_month);
        PERFORM payroll_fill_line(r.id, w.id);
        v_n := v_n + 1;
    END LOOP;
    PERFORM set_config('app.payroll_step', 'off', true);
    RETURN v_n;
END $$;

-- This month's amounts for one worker.
--   p_items  [{"item_id": "...", "amount": 35000}, ...]   every item of the line; one left out or at 0 is dropped
CREATE OR REPLACE FUNCTION set_payroll_line(p_line_id uuid, p_basic numeric, p_items jsonb, p_note text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE l payroll_run_lines; r payroll_runs; x record; i payroll_items;
BEGIN
    SELECT * INTO l FROM payroll_run_lines WHERE id = p_line_id AND church_id = current_church_id();
    IF l.id IS NULL THEN RAISE EXCEPTION 'That line is not in a pay run of this church'; END IF;
    r := payroll_draft(l.run_id);
    IF p_basic IS NULL OR p_basic < 0 THEN RAISE EXCEPTION 'Write the pay of % for the month; it cannot be below zero', l.worker_name; END IF;
    IF p_items IS NOT NULL AND jsonb_typeof(p_items) <> 'array' THEN RAISE EXCEPTION 'Give the pay items of the line as a list'; END IF;

    PERFORM set_config('app.payroll_step', 'on', true);
    UPDATE payroll_run_lines SET basic = round(p_basic, 2), note = nullif(btrim(p_note), '') WHERE id = l.id;
    DELETE FROM payroll_run_line_items WHERE line_id = l.id;
    FOR x IN SELECT t.item_id, sum(t.amount) AS amount
             FROM jsonb_to_recordset(coalesce(p_items, '[]'::jsonb)) AS t(item_id uuid, amount numeric) GROUP BY 1 LOOP
        CONTINUE WHEN x.amount IS NULL OR x.amount = 0;
        IF x.amount < 0 THEN RAISE EXCEPTION 'An amount on a pay line cannot be below zero'; END IF;
        SELECT * INTO i FROM payroll_items WHERE id = x.item_id AND church_id = current_church_id();
        IF i.id IS NULL THEN RAISE EXCEPTION 'A pay item of the line was not found'; END IF;
        INSERT INTO payroll_run_line_items (church_id, line_id, item_id, name, kind, amount, payee_id, kept_by_church, sort_order)
        VALUES (l.church_id, l.id, i.id, i.name, i.kind, round(x.amount, 2), i.payee_id, i.kept_by_church, i.sort_order);
    END LOOP;
    PERFORM payroll_line_totals(l.id);
    PERFORM set_config('app.payroll_step', 'off', true);
END $$;

CREATE OR REPLACE FUNCTION add_payroll_line(p_run_id uuid, p_worker_id uuid) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE r payroll_runs := payroll_draft(p_run_id); w payroll_workers; v_line uuid;
BEGIN
    SELECT * INTO w FROM payroll_workers WHERE id = p_worker_id AND church_id = current_church_id();
    IF w.id IS NULL THEN RAISE EXCEPTION 'Worker not found'; END IF;
    IF EXISTS (SELECT 1 FROM payroll_run_lines WHERE run_id = r.id AND worker_id = w.id) THEN
        RAISE EXCEPTION '% is already in this pay run', w.name;
    END IF;
    PERFORM set_config('app.payroll_step', 'on', true);
    v_line := payroll_fill_line(r.id, w.id);
    PERFORM set_config('app.payroll_step', 'off', true);
    RETURN v_line;
END $$;

CREATE OR REPLACE FUNCTION remove_payroll_line(p_line_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE l payroll_run_lines; r payroll_runs;
BEGIN
    SELECT * INTO l FROM payroll_run_lines WHERE id = p_line_id AND church_id = current_church_id();
    IF l.id IS NULL THEN RAISE EXCEPTION 'That line is not in a pay run of this church'; END IF;
    r := payroll_draft(l.run_id);
    PERFORM set_config('app.payroll_step', 'on', true);
    DELETE FROM payroll_run_lines WHERE id = l.id;
    PERFORM set_config('app.payroll_step', 'off', true);
END $$;

-- Sends the draft for approval. Everything the approval needs is checked now.
CREATE OR REPLACE FUNCTION submit_payroll_run(p_run_id uuid, p_pay_date date DEFAULT NULL, p_notes text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE r payroll_runs := payroll_draft(p_run_id); v_what text;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM payroll_run_lines WHERE run_id = r.id AND net + deductions + employer > 0) THEN
        RAISE EXCEPTION 'Pay run % has nothing to pay', r.run_number;
    END IF;
    IF coalesce(p_pay_date, r.pay_date) < r.period_month THEN RAISE EXCEPTION 'The pay date cannot be before the month that is paid'; END IF;
    -- a deduction or a contribution says where the money goes
    SELECT string_agg(DISTINCT i.name, ', ') INTO v_what
    FROM payroll_run_line_items i JOIN payroll_run_lines l ON l.id = i.line_id
    WHERE l.run_id = r.id AND i.kind IN ('deduction', 'employer') AND i.payee_id IS NULL AND NOT i.kept_by_church;
    IF v_what IS NOT NULL THEN
        RAISE EXCEPTION 'Say who is paid what is taken or added for: %. Choose the payee on the pay item, then work the pay run out again', v_what;
    END IF;
    SELECT string_agg(DISTINCT f.code, ', ') INTO v_what
    FROM payroll_run_lines l JOIN funds f ON f.id = l.fund_id
    WHERE l.run_id = r.id AND (f.fund_class = 'conference' OR NOT f.is_active);
    IF v_what IS NOT NULL THEN
        RAISE EXCEPTION 'Fund % cannot pay workers: it holds conference money or is no longer in use', v_what;
    END IF;
    IF (SELECT count(*) FROM expense_categories WHERE church_id = current_church_id() AND payroll_use IS NOT NULL AND is_active) < 3 THEN
        RAISE EXCEPTION 'The expense categories for workers'' pay are missing or no longer in use; the Treasurer or the Administrator puts them back under Payees and expense categories';
    END IF;

    PERFORM set_config('app.payroll_step', 'on', true);
    UPDATE payroll_runs
       SET status = 'submitted', submitted_by = current_app_user_id(), submitted_at = now(), decision_note = NULL,
           pay_date = coalesce(p_pay_date, pay_date), notes = coalesce(nullif(btrim(p_notes), ''), notes)
     WHERE id = r.id;
    PERFORM set_config('app.payroll_step', 'off', true);
END $$;

-- Back to a draft: by an approver with a reason, or by the person who sent it.
CREATE OR REPLACE FUNCTION return_payroll_run(p_run_id uuid, p_reason text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE r payroll_runs; v_me uuid := current_app_user_id();
BEGIN
    PERFORM require_church_access();
    SELECT * INTO r FROM payroll_runs WHERE id = p_run_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Pay run not found'; END IF;
    IF r.status <> 'submitted' THEN RAISE EXCEPTION 'Pay run % is not waiting for approval', r.run_number; END IF;
    IF r.submitted_by IS NOT DISTINCT FROM v_me THEN
        PERFORM require_permission('payroll.manage', 'take a pay run back');
    ELSE
        PERFORM require_permission('payroll.approve', 'send a pay run back');
        IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Say why the pay run is sent back'; END IF;
    END IF;
    PERFORM set_config('app.payroll_step', 'on', true);
    UPDATE payroll_runs SET status = 'draft', decision_note = nullif(btrim(p_reason), ''), submitted_by = NULL, submitted_at = NULL
     WHERE id = r.id;
    PERFORM set_config('app.payroll_step', 'off', true);
END $$;

-- Approves the run and makes its expense requests. Returns how many.
CREATE OR REPLACE FUNCTION approve_payroll_run(p_run_id uuid, p_note text DEFAULT NULL) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE
    r payroll_runs; v_me uuid := current_app_user_id(); g record; v_req uuid; v_n integer := 0; v_line integer;
    v_pay uuid; v_allowance uuid; v_employer uuid; v_month text; v_today date := church_today();
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('payroll.approve', 'approve a pay run');
    SELECT * INTO r FROM payroll_runs WHERE id = p_run_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Pay run not found'; END IF;
    IF r.status <> 'submitted' THEN RAISE EXCEPTION 'Pay run % is not waiting for approval', r.run_number; END IF;
    IF v_me IS NOT DISTINCT FROM r.prepared_by OR v_me IS NOT DISTINCT FROM r.submitted_by THEN
        RAISE EXCEPTION 'A pay run is approved by someone other than the person who prepared or sent it';
    END IF;
    SELECT id INTO v_pay       FROM expense_categories WHERE church_id = r.church_id AND payroll_use = 'pay' AND is_active;
    SELECT id INTO v_allowance FROM expense_categories WHERE church_id = r.church_id AND payroll_use = 'allowance' AND is_active;
    SELECT id INTO v_employer  FROM expense_categories WHERE church_id = r.church_id AND payroll_use = 'employer' AND is_active;
    IF v_pay IS NULL OR v_allowance IS NULL OR v_employer IS NULL THEN
        RAISE EXCEPTION 'The expense categories for workers'' pay are missing or no longer in use; the Treasurer or the Administrator puts them back under Payees and expense categories';
    END IF;
    v_month := payroll_month_name(r.period_month);

    PERFORM set_config('app.payroll_step', 'on', true);
    UPDATE payroll_runs SET status = 'approved', approved_by = v_me, approved_at = now(), decision_note = nullif(btrim(p_note), '')
     WHERE id = r.id;

    -- the net pay, per fund and department
    FOR g IN SELECT l.fund_id, l.group_id, count(*) AS workers,
                    coalesce(sum(l.net) FILTER (WHERE l.kind = 'employee'), 0) AS pay,
                    coalesce(sum(l.net) FILTER (WHERE l.kind <> 'employee'), 0) AS allowance
             FROM payroll_run_lines l WHERE l.run_id = r.id AND l.net > 0
             GROUP BY l.fund_id, l.group_id ORDER BY 1, 2 LOOP
        INSERT INTO expense_requests (church_id, request_number, request_date, needed_by, group_id, fund_id, payee_id, description,
                                      total_amount, status, requested_by, decided_by, decision_note, payroll_run_id)
        VALUES (r.church_id, next_document_number('expense_request', v_today), v_today, r.pay_date, g.group_id, g.fund_id, NULL,
                format('Net pay, %s (%s), %s', v_month, r.run_number,
                       CASE WHEN g.workers = 1 THEN '1 worker' ELSE g.workers || ' workers' END),
                g.pay + g.allowance, 'approved', coalesce(r.submitted_by, r.prepared_by), v_me, 'Pay run ' || r.run_number, r.id)
        RETURNING id INTO v_req;
        v_line := 0;
        IF g.pay > 0 THEN
            v_line := v_line + 1;
            INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, description, quantity, unit_amount)
            VALUES (r.church_id, v_req, v_line, v_pay, 'Net pay', 1, g.pay);
        END IF;
        IF g.allowance > 0 THEN
            v_line := v_line + 1;
            INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, description, quantity, unit_amount)
            VALUES (r.church_id, v_req, v_line, v_allowance, 'Allowances', 1, g.allowance);
        END IF;
        v_n := v_n + 1;
    END LOOP;

    -- what the run owes each payee: taken from the workers' pay, and added by the church
    FOR g IN SELECT l.fund_id, l.group_id, i.payee_id, y.name AS payee,
                    coalesce(sum(i.amount) FILTER (WHERE i.kind = 'deduction' AND l.kind = 'employee'), 0) AS from_pay,
                    coalesce(sum(i.amount) FILTER (WHERE i.kind = 'deduction' AND l.kind <> 'employee'), 0) AS from_allowance,
                    coalesce(sum(i.amount) FILTER (WHERE i.kind = 'employer'), 0) AS added,
                    string_agg(DISTINCT i.name, ', ' ORDER BY i.name) AS items
             FROM payroll_run_line_items i
             JOIN payroll_run_lines l ON l.id = i.line_id
             JOIN payees y ON y.id = i.payee_id
             WHERE l.run_id = r.id AND i.kind IN ('deduction', 'employer')
             GROUP BY l.fund_id, l.group_id, i.payee_id, y.name ORDER BY 4, 1, 2 LOOP
        INSERT INTO expense_requests (church_id, request_number, request_date, needed_by, group_id, fund_id, payee_id, description,
                                      total_amount, status, requested_by, decided_by, decision_note, payroll_run_id)
        VALUES (r.church_id, next_document_number('expense_request', v_today), v_today, r.pay_date, g.group_id, g.fund_id, g.payee_id,
                format('%s, %s (%s): %s', g.payee, v_month, r.run_number, g.items),
                g.from_pay + g.from_allowance + g.added, 'approved', coalesce(r.submitted_by, r.prepared_by), v_me,
                'Pay run ' || r.run_number, r.id)
        RETURNING id INTO v_req;
        v_line := 0;
        IF g.from_pay > 0 THEN
            v_line := v_line + 1;
            INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, description, quantity, unit_amount)
            VALUES (r.church_id, v_req, v_line, v_pay, 'Taken from the workers'' pay', 1, g.from_pay);
        END IF;
        IF g.from_allowance > 0 THEN
            v_line := v_line + 1;
            INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, description, quantity, unit_amount)
            VALUES (r.church_id, v_req, v_line, v_allowance, 'Taken from the workers'' allowances', 1, g.from_allowance);
        END IF;
        IF g.added > 0 THEN
            v_line := v_line + 1;
            INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, description, quantity, unit_amount)
            VALUES (r.church_id, v_req, v_line, v_employer, 'Added by the church', 1, g.added);
        END IF;
        v_n := v_n + 1;
    END LOOP;
    PERFORM set_config('app.payroll_step', 'off', true);
    RETURN v_n;
END $$;

-- A draft or a sent run is cancelled by whoever prepares runs or approves
-- them. An approved run is cancelled by an approver, with a reason, while no
-- voucher has paid or is waiting to pay any of its requests; the requests are
-- cancelled with it.
CREATE OR REPLACE FUNCTION cancel_payroll_run(p_run_id uuid, p_reason text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE r payroll_runs; v_busy text;
BEGIN
    PERFORM require_church_access();
    SELECT * INTO r FROM payroll_runs WHERE id = p_run_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Pay run not found'; END IF;
    IF r.status = 'cancelled' THEN RAISE EXCEPTION 'Pay run % is already cancelled', r.run_number; END IF;
    IF r.status = 'approved' THEN
        PERFORM require_permission('payroll.approve', 'cancel an approved pay run');
        IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Say why the approved pay run is cancelled'; END IF;
        SELECT string_agg(q.request_number, ', ' ORDER BY q.request_number) INTO v_busy
        FROM expense_requests q
        WHERE q.payroll_run_id = r.id AND q.status <> 'cancelled'
          AND (q.status = 'paid' OR expense_request_uncommitted(q.id) < q.total_amount);
        IF v_busy IS NOT NULL THEN
            RAISE EXCEPTION 'Pay run % is being paid: a voucher pays or is waiting to pay %. Void or discard the vouchers first', r.run_number, v_busy;
        END IF;
    ELSIF NOT (has_permission('payroll.manage') OR has_permission('payroll.approve')) THEN
        PERFORM require_permission('payroll.manage', 'cancel a pay run');
    END IF;
    PERFORM set_config('app.payroll_step', 'on', true);
    UPDATE expense_requests SET status = 'cancelled', decision_note = 'Pay run ' || r.run_number || ' cancelled: ' || btrim(p_reason)
     WHERE payroll_run_id = r.id AND status = 'approved';
    UPDATE payroll_runs SET status = 'cancelled', decision_note = nullif(btrim(p_reason), '') WHERE id = r.id;
    PERFORM set_config('app.payroll_step', 'off', true);
END $$;


-- =============================================================================
-- 7. FOR THE SCREENS
-- =============================================================================
CREATE VIEW v_payroll_workers WITH (security_invoker = true) AS
SELECT w.*, f.code AS fund_code, f.name AS fund_name, f.name_local AS fund_name_local, g.name AS group_name,
       p.member_number,
       (SELECT count(*) FROM payroll_run_lines l JOIN payroll_runs r ON r.id = l.run_id AND r.status = 'approved'
         WHERE l.worker_id = w.id) AS runs,
       (SELECT max(r.period_month) FROM payroll_run_lines l JOIN payroll_runs r ON r.id = l.run_id AND r.status = 'approved'
         WHERE l.worker_id = w.id) AS last_paid_month
FROM payroll_workers w
JOIN funds f ON f.id = w.fund_id
LEFT JOIN groups g ON g.id = w.group_id
LEFT JOIN people p ON p.id = w.person_id;

CREATE VIEW v_payroll_runs WITH (security_invoker = true) AS
SELECT r.*, pu.full_name AS prepared_by_name, su.full_name AS submitted_by_name, au.full_name AS approved_by_name,
       t.workers, t.basic, t.allowances, t.gross, t.deductions, t.employer, t.net, t.gross + t.employer AS cost,
       q.requests, q.requested, q.paid,
       CASE WHEN r.status <> 'approved' THEN r.status
            WHEN q.requested > 0 AND q.paid >= q.requested THEN 'paid'
            WHEN q.paid > 0 THEN 'part_paid'
            ELSE 'approved' END AS state
FROM payroll_runs r
LEFT JOIN users pu ON pu.id = r.prepared_by
LEFT JOIN users su ON su.id = r.submitted_by
LEFT JOIN users au ON au.id = r.approved_by
CROSS JOIN LATERAL (
    SELECT count(*) AS workers, coalesce(sum(l.basic), 0) AS basic, coalesce(sum(l.allowances), 0) AS allowances,
           coalesce(sum(l.gross), 0) AS gross, coalesce(sum(l.deductions), 0) AS deductions,
           coalesce(sum(l.employer), 0) AS employer, coalesce(sum(l.net), 0) AS net
    FROM payroll_run_lines l WHERE l.run_id = r.id
) t
CROSS JOIN LATERAL (
    SELECT count(*) AS requests, coalesce(sum(x.total_amount), 0) AS requested, coalesce(sum(expense_request_paid(x.id)), 0) AS paid
    FROM expense_requests x WHERE x.payroll_run_id = r.id AND x.status <> 'cancelled'
) q;

-- A run with everything its screen, its pay sheet and its payslips show.
CREATE OR REPLACE FUNCTION payroll_run_sheet(p_run_id uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE v jsonb;
BEGIN
    PERFORM require_payroll_read();
    SELECT to_jsonb(r) INTO v FROM v_payroll_runs r WHERE r.id = p_run_id AND r.church_id = current_church_id();
    IF v IS NULL THEN RAISE EXCEPTION 'Pay run not found'; END IF;

    RETURN jsonb_build_object(
        'run', v,
        -- the items the run uses, in the order of the sheet's columns
        'items', coalesce((SELECT jsonb_agg(to_jsonb(c) ORDER BY array_position(ARRAY['allowance', 'deduction', 'employer'], c.kind), c.sort_order, c.name)
                           FROM (SELECT i.item_id, min(i.name) AS name, min(i.kind) AS kind, min(i.sort_order) AS sort_order,
                                        sum(i.amount) AS total, bool_or(i.kept_by_church) AS kept_by_church,
                                        (SELECT y.name FROM payees y WHERE y.id = min(i.payee_id::text)::uuid) AS payee
                                 FROM payroll_run_line_items i JOIN payroll_run_lines l ON l.id = i.line_id
                                 WHERE l.run_id = p_run_id GROUP BY i.item_id) c), '[]'::jsonb),
        'lines', coalesce((SELECT jsonb_agg(jsonb_build_object(
                                'line_id', l.id, 'worker_id', l.worker_id, 'name', l.worker_name, 'job_title', l.job_title, 'kind', l.kind,
                                'fund_id', l.fund_id, 'fund_code', f.code, 'fund_name', f.name, 'group_name', g.name,
                                'basic', l.basic, 'allowances', l.allowances, 'gross', l.gross, 'deductions', l.deductions,
                                'employer', l.employer, 'net', l.net, 'note', l.note,
                                'pay_method', w.pay_method, 'bank_name', w.bank_name, 'pay_account', w.pay_account,
                                'tax_number', w.tax_number, 'pension_number', w.pension_number,
                                'items', coalesce((SELECT jsonb_object_agg(i.item_id, i.amount) FROM payroll_run_line_items i WHERE i.line_id = l.id), '{}'::jsonb))
                              ORDER BY l.worker_name)
                           FROM payroll_run_lines l
                           JOIN payroll_workers w ON w.id = l.worker_id
                           JOIN funds f ON f.id = l.fund_id
                           LEFT JOIN groups g ON g.id = l.group_id
                           WHERE l.run_id = p_run_id), '[]'::jsonb),
        'requests', coalesce((SELECT jsonb_agg(jsonb_build_object(
                                'request_id', x.id, 'request_number', x.request_number, 'description', x.description,
                                'fund_code', f.code, 'payee', y.name, 'total', x.total_amount, 'status', x.status,
                                'paid', expense_request_paid(x.id)) ORDER BY x.request_number)
                              FROM expense_requests x
                              JOIN funds f ON f.id = x.fund_id
                              LEFT JOIN payees y ON y.id = x.payee_id
                              WHERE x.payroll_run_id = p_run_id), '[]'::jsonb));
END $$;

-- Approved runs from one month to another: per worker, per item, per month.
CREATE OR REPLACE FUNCTION payroll_summary(p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE v_from date := date_trunc('month', p_from)::date; v_to date := date_trunc('month', p_to)::date;
BEGIN
    PERFORM require_payroll_read();
    IF p_from IS NULL OR p_to IS NULL OR v_to < v_from THEN RAISE EXCEPTION 'Give the months of the summary, from the first to the last'; END IF;
    IF v_to > (v_from + interval '35 months')::date THEN RAISE EXCEPTION 'A payroll summary covers three years at most'; END IF;

    RETURN (
        WITH runs AS (
            SELECT * FROM v_payroll_runs r
            WHERE r.church_id = current_church_id() AND r.status = 'approved' AND r.period_month BETWEEN v_from AND v_to
        ), lines AS (
            SELECT l.*, r.period_month FROM payroll_run_lines l JOIN runs r ON r.id = l.run_id
        ), items AS (
            SELECT i.*, l.period_month, l.worker_id FROM payroll_run_line_items i JOIN lines l ON l.id = i.line_id
        )
        SELECT jsonb_build_object(
            'from', v_from, 'to', v_to,
            'months', coalesce((SELECT jsonb_agg(jsonb_build_object(
                                    'run_id', r.id, 'month', r.period_month, 'run_number', r.run_number, 'workers', r.workers,
                                    'basic', r.basic, 'allowances', r.allowances, 'gross', r.gross, 'deductions', r.deductions,
                                    'employer', r.employer, 'net', r.net, 'cost', r.cost, 'paid', r.paid, 'requested', r.requested)
                                  ORDER BY r.period_month) FROM runs r), '[]'::jsonb),
            'workers', coalesce((SELECT jsonb_agg(to_jsonb(w) ORDER BY w.name)
                                 FROM (SELECT l.worker_id, max(l.worker_name) AS name, max(l.job_title) AS job_title, count(*) AS months,
                                              sum(l.basic) AS basic, sum(l.allowances) AS allowances, sum(l.gross) AS gross,
                                              sum(l.deductions) AS deductions, sum(l.employer) AS employer, sum(l.net) AS net,
                                              coalesce((SELECT jsonb_object_agg(x.item_id, x.total)
                                                        FROM (SELECT i.item_id, sum(i.amount) AS total FROM items i
                                                               WHERE i.worker_id = l.worker_id GROUP BY i.item_id) x), '{}'::jsonb) AS items
                                       FROM lines l GROUP BY l.worker_id) w), '[]'::jsonb),
            'items', coalesce((SELECT jsonb_agg(to_jsonb(c) ORDER BY array_position(ARRAY['allowance', 'deduction', 'employer'], c.kind), c.sort_order, c.name)
                               FROM (SELECT i.item_id, min(i.name) AS name, min(i.kind) AS kind, min(i.sort_order) AS sort_order,
                                            sum(i.amount) AS total, bool_or(i.kept_by_church) AS kept_by_church,
                                            (SELECT y.name FROM payees y WHERE y.id = min(i.payee_id::text)::uuid) AS payee
                                     FROM items i GROUP BY i.item_id) c), '[]'::jsonb))
    );
END $$;


-- =============================================================================
-- 8. THE USUAL ACCOUNT, CATEGORIES AND PAY ITEMS
-- =============================================================================
CREATE OR REPLACE FUNCTION seed_payroll_defaults(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_account uuid; v_code text; v_fund uuid;
BEGIN
    SELECT id INTO v_account FROM ledger_accounts WHERE church_id = p_church_id AND system_tag = 'payroll';
    IF v_account IS NULL THEN
        -- 5050 when the church has not used it, else the next free code after it
        SELECT c::text INTO v_code FROM generate_series(5050, 5099) c
         WHERE NOT EXISTS (SELECT 1 FROM ledger_accounts a WHERE a.church_id = p_church_id AND a.code = c::text)
         ORDER BY c LIMIT 1;
        INSERT INTO ledger_accounts (church_id, code, name, account_type, is_header, system_tag, parent_id)
        VALUES (p_church_id, v_code, 'Workers'' pay and allowances', 'expense', false, 'payroll',
                (SELECT id FROM ledger_accounts WHERE church_id = p_church_id AND code = '5000' AND is_header))
        RETURNING id INTO v_account;
    END IF;
    SELECT id INTO v_fund FROM funds WHERE church_id = p_church_id AND code = 'LOCAL';

    INSERT INTO expense_categories (church_id, name, account_id, default_fund_id, payroll_use)
    SELECT p_church_id, x.name, v_account, v_fund, x.use
    FROM (VALUES ('Workers'' pay',                         'pay'),
                 ('Workers'' allowances',                  'allowance'),
                 ('Church''s contributions for workers',   'employer')) AS x(name, use)
    WHERE NOT EXISTS (SELECT 1 FROM expense_categories c WHERE c.church_id = p_church_id AND c.payroll_use = x.use)
    ON CONFLICT DO NOTHING;

    INSERT INTO payroll_items (church_id, name, kind, calc, rate, kept_by_church, sort_order)
    SELECT p_church_id, x.name, x.kind, x.calc, x.rate, x.kept, x.sort_order
    FROM (VALUES
        ('Transport allowance',          'allowance', 'fixed',         NULL::numeric, false, 10),
        ('Housing allowance',            'allowance', 'fixed',         NULL,          false, 20),
        ('Other allowance',              'allowance', 'fixed',         NULL,          false, 30),
        ('PAYE (income tax)',            'deduction', 'fixed',         NULL,          false, 40),
        ('Pension fund, worker''s share','deduction', 'percent_gross', 10,            false, 50),
        ('Advance repaid',               'deduction', 'fixed',         NULL,          true,  60),
        ('Pension fund, church''s share','employer',  'percent_gross', 10,            false, 70)
    ) AS x(name, kind, calc, rate, kept, sort_order)
    WHERE NOT EXISTS (SELECT 1 FROM payroll_items i WHERE i.church_id = p_church_id)
    ON CONFLICT DO NOTHING;
END $$;

-- Part 44's function with the payroll defaults added.
CREATE OR REPLACE FUNCTION setup_church(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM seed_church_defaults(p_church_id);     -- 001: group types and roles
    PERFORM seed_church_roles(p_church_id);        -- 002: user roles and permissions
    PERFORM seed_ledger_defaults(p_church_id);     -- 003: chart of accounts and funds
    PERFORM seed_giving_defaults(p_church_id);     -- 004: giving categories and splits
    PERFORM seed_expense_defaults(p_church_id);    -- 005: expense categories
    PERFORM seed_asset_defaults(p_church_id);      -- 044: asset categories
    PERFORM seed_payroll_defaults(p_church_id);    -- 046: the pay account, categories and items
    INSERT INTO church_settings (church_id, key, value) VALUES
        (p_church_id, 'notifications.guardians_of_minors', 'true'),
        (p_church_id, 'notifications.minor_age',           '18'),
        (p_church_id, 'notifications.send_mode',           '"teller_close"'),
        (p_church_id, 'notifications.auto_release_hours',  '0')
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist (those that have their chart of accounts)
SELECT seed_payroll_defaults(c.id) FROM churches c
WHERE EXISTS (SELECT 1 FROM ledger_accounts a WHERE a.church_id = c.id AND a.code = '5000');


-- =============================================================================
-- 9. GRANTS
-- =============================================================================
GRANT SELECT, INSERT, UPDATE, DELETE ON payroll_items, payroll_workers, payroll_worker_items,
    payroll_runs, payroll_run_lines, payroll_run_line_items TO app_user;
GRANT SELECT ON v_payroll_workers, v_payroll_runs TO app_user;

REVOKE EXECUTE ON FUNCTION payroll_readable(), require_payroll_read(), payroll_step(), payroll_items_guard(), payroll_workers_guard(),
    payroll_run_tables_guard(), payroll_item_amount(text, numeric, numeric, numeric), payroll_worker_items_for(uuid, numeric),
    payroll_worker_pay(uuid), payroll_month_name(date), payroll_draft(uuid), payroll_line_totals(uuid), payroll_fill_line(uuid, uuid),
    payroll_worker_in_month(payroll_workers, date), prepare_payroll_run(date, date, text), refresh_payroll_run(uuid),
    set_payroll_line(uuid, numeric, jsonb, text), add_payroll_line(uuid, uuid), remove_payroll_line(uuid),
    submit_payroll_run(uuid, date, text), return_payroll_run(uuid, text), approve_payroll_run(uuid, text),
    cancel_payroll_run(uuid, text), payroll_run_sheet(uuid), payroll_summary(date, date), seed_payroll_defaults(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION payroll_readable(), require_payroll_read(), payroll_step(),
    payroll_item_amount(text, numeric, numeric, numeric), payroll_worker_items_for(uuid, numeric),
    payroll_worker_pay(uuid), payroll_month_name(date), payroll_draft(uuid), payroll_line_totals(uuid), payroll_fill_line(uuid, uuid),
    payroll_worker_in_month(payroll_workers, date), prepare_payroll_run(date, date, text), refresh_payroll_run(uuid),
    set_payroll_line(uuid, numeric, jsonb, text), add_payroll_line(uuid, uuid), remove_payroll_line(uuid),
    submit_payroll_run(uuid, date, text), return_payroll_run(uuid, text), approve_payroll_run(uuid, text),
    cancel_payroll_run(uuid, text), payroll_run_sheet(uuid), payroll_summary(date, date) TO app_user;
