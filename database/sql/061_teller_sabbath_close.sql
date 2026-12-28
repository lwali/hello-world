-- =============================================================================
-- SDA Church Treasury App — Part 61: the teller closes a Sabbath, not a day.
-- Target: PostgreSQL 14+ (tested on 16). Run after 060.
--
-- Until now a teller closed each day (parts 6 and 16) and the Treasurer closed
-- the Sabbath's report. A day could be closed again and again, nobody approved
-- it, and a teller could go on receiving with last week still open.
--
-- From this part there is ONE close a week for whoever collects:
--
--   * The window is the week that ends on the Sabbath at midnight, in the
--     church's time zone. A receipt keeps the date it was received and is
--     reported on that Sabbath, as before (part 3).
--   * close_teller_sabbath() starts the close: the cash count against the
--     drawer, the hand-over, and every receipt the teller issued that is not in
--     a close yet. It may be started before the Sabbath ends, once for a
--     Sabbath. It waits for approval.
--   * approve_teller_close() / reject_teller_close(): the Treasurer or the
--     Assistant Treasurer ('teller_closes.approve') approves it or sends it
--     back with a reason. Nobody approves a close that is their own or that
--     they started. Approving moves no money: the hand-over of the cash is
--     still approved by the Treasurer alone (part 60).
--   * NO RECORDING while a close waits for approval, and none once the Sabbath
--     has passed with receipts not in a close: teller_block_reason(). The
--     receipts guard refuses a new receipt, so it holds for everyone who
--     collects (a teller, the Assistant Treasurer, the Treasurer) on every
--     screen, and for a member's own gift checked by the office. Members are
--     never stopped from sending one.
--   * What a teller records after their close for a Sabbath is reported on the
--     following Sabbath (receipt_report_date), and is closed with that one.
--   * Receipt messages that are held go out when the close is approved. One
--     receipt's messages can still be sent by hand (release_held_notifications).
--   * The Treasurer closes a Sabbath's report only when every receipt reported
--     on it is in an approved close (open_teller_days, close_sabbath).
--
-- teller_day_closures keeps its name and its rows. A new row's business_date is
-- the Sabbath it closes. Which receipts a close holds is kept in
-- teller_closure_receipts, so nothing is worked out from times of day. Closes
-- made before this part count as approved and keep the receipts they covered.
-- close_teller_day and teller_closing_position are dropped.
-- =============================================================================

-- =============================================================================
-- 1. WHO APPROVES
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('teller_closes.approve', 'receipts', 'Approve a teller''s Sabbath close, or send it back')
ON CONFLICT (code) DO NOTHING;

UPDATE permissions
   SET description = 'Supervise tellers: start another teller''s Sabbath close, see their closing position, print and send their receipts'' messages'
 WHERE code = 'tellers.supervise';

INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'teller_closes.approve'
  FROM roles r
 WHERE r.is_system AND r.name IN ('Treasurer', 'Assistant Treasurer')
ON CONFLICT DO NOTHING;

-- Part 60's function with 'teller_closes.approve' for the Assistant Treasurer
-- (the Treasurer has every permission outside the admin module).
CREATE OR REPLACE FUNCTION seed_church_roles(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO roles (church_id, name, description, is_system) VALUES
        (p_church_id, 'Administrator',       'Sets up the church, its users and money accounts; records no money', true),
        (p_church_id, 'Treasurer',           'Runs the treasury', true),
        (p_church_id, 'Assistant Treasurer', 'Records giving and prepares payments; the Treasurer approves', true),
        (p_church_id, 'Receiver / Teller',   'Records tithes and offerings only', true),
        (p_church_id, 'Clerk',               'Keeps the membership records', true),
        (p_church_id, 'Pastor / Elder',      'Views members and reports; approves expense requests and budgets', true),
        (p_church_id, 'Auditor',             'Read-only access to everything incl. audit log', true)
    ON CONFLICT DO NOTHING;

    INSERT INTO role_permissions (church_id, role_id, permission_code)
    SELECT p_church_id, r.id, p.code
    FROM roles r
    JOIN permissions p ON
        (r.name = 'Administrator'       AND p.code = ANY (administrator_permissions()))
     OR (r.name = 'Treasurer'           AND p.module NOT IN ('admin') )
     OR (r.name = 'Treasurer'           AND p.code = 'audit.view')
     OR (r.name = 'Assistant Treasurer' AND p.code IN ('receipts.view', 'receipts.create',
                                                      'receipts.void.request',
                                                      'tellers.supervise', 'teller_closes.approve', 'receipts.print', 'batches.close',
                                                      'members.chat', 'expenses.request', 'payments.create',
                                                      'remittances.manage',
                                                      'transfers.create', 'funds.transfer.request',
                                                      'ledger.view', 'pledges.manage',
                                                      'payroll.view', 'payroll.manage'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage', 'sms.bulk'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view',
                                                      'sms.bulk',
                                                      'assets.view', 'payroll.view', 'payroll.approve',
                                                      'budgets.view', 'accounts.view'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;


-- =============================================================================
-- 2. THE CLOSE AND ITS RECEIPTS
-- =============================================================================
ALTER TABLE teller_day_closures
    ADD COLUMN status        text NOT NULL DEFAULT 'approved'
        CHECK (status IN ('pending_approval', 'approved', 'rejected')),
    ADD COLUMN decided_by    uuid REFERENCES users(id),
    ADD COLUMN decided_at    timestamptz,
    ADD COLUMN decision_note text,
    ADD CONSTRAINT teller_day_closures_rejected_reason
        CHECK (status <> 'rejected' OR nullif(btrim(decision_note), '') IS NOT NULL);
ALTER TABLE teller_day_closures ALTER COLUMN status SET DEFAULT 'pending_approval';

-- The receipts in a close. A receipt is in one close at most; a close that is
-- sent back lets its receipts go.
CREATE TABLE teller_closure_receipts (
    church_id  uuid NOT NULL REFERENCES churches(id),
    closure_id uuid NOT NULL,
    receipt_id uuid NOT NULL PRIMARY KEY,
    FOREIGN KEY (church_id, closure_id) REFERENCES teller_day_closures (church_id, id),
    FOREIGN KEY (church_id, receipt_id) REFERENCES receipts (church_id, id)
);
CREATE INDEX teller_closure_receipts_closure_idx ON teller_closure_receipts (closure_id);

-- closes made day by day: each keeps the receipts it covered (part 16's rule)
INSERT INTO teller_closure_receipts (church_id, closure_id, receipt_id)
SELECT r.church_id, c.id, r.id
  FROM receipts r
  JOIN teller_day_closures c ON c.church_id = r.church_id AND c.teller_user_id = r.issued_by
                            AND c.business_date = r.receipt_date AND c.closed_at >= r.issued_at
 WHERE r.status <> 'draft';

ALTER TABLE teller_closure_receipts ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON teller_closure_receipts
    USING (church_id = current_church_id())
    WITH CHECK (church_id = current_church_id());
GRANT SELECT ON teller_closure_receipts TO app_user;

-- Both tables are written by the steps of this part only.
CREATE OR REPLACE FUNCTION teller_close_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF app_is_acting() AND coalesce(current_setting('app.teller_close_step', true), '') <> 'on' THEN
        RAISE EXCEPTION 'A teller''s Sabbath close is started, approved and sent back by its own steps';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_teller_close_guard BEFORE INSERT OR UPDATE OR DELETE ON teller_day_closures
    FOR EACH ROW EXECUTE FUNCTION teller_close_guard();
CREATE TRIGGER trg_teller_close_guard BEFORE INSERT OR UPDATE OR DELETE ON teller_closure_receipts
    FOR EACH ROW EXECUTE FUNCTION teller_close_guard();


-- =============================================================================
-- 3. WHAT IS NOT CLOSED, AND WHO MAY NOT RECORD
-- =============================================================================
-- The receipts a person issued that are in no close yet.
CREATE OR REPLACE FUNCTION teller_unclosed_receipts(p_teller_user_id uuid DEFAULT current_app_user_id())
RETURNS SETOF receipts LANGUAGE sql STABLE AS $$
    SELECT r.* FROM receipts r
     WHERE r.church_id = current_church_id() AND r.issued_by = p_teller_user_id
       AND r.status IN ('issued', 'void_requested')
       AND NOT EXISTS (SELECT 1 FROM teller_closure_receipts x WHERE x.receipt_id = r.id)
$$;

-- The same, with the receipts of a close that still waits for approval: what
-- the person answers for until the close is approved.
CREATE OR REPLACE FUNCTION teller_closing_receipts(p_teller_user_id uuid DEFAULT current_app_user_id())
RETURNS SETOF receipts LANGUAGE sql STABLE AS $$
    SELECT r.* FROM receipts r
     WHERE r.church_id = current_church_id() AND r.issued_by = p_teller_user_id
       AND r.status IN ('issued', 'void_requested')
       AND NOT EXISTS (SELECT 1 FROM teller_closure_receipts x
                         JOIN teller_day_closures c ON c.id = x.closure_id
                        WHERE x.receipt_id = r.id AND c.status = 'approved')
$$;

-- The latest Sabbath a person has closed or asked to close (NULL if none).
CREATE OR REPLACE FUNCTION teller_last_closed_sabbath(p_teller_user_id uuid DEFAULT current_app_user_id())
RETURNS date LANGUAGE sql STABLE AS $$
    SELECT max(c.business_date) FROM teller_day_closures c
     WHERE c.church_id = current_church_id() AND c.teller_user_id = p_teller_user_id
       AND c.status IN ('pending_approval', 'approved')
$$;

-- The Sabbath a person's next close is for: the earliest Sabbath their
-- receipts not yet closed are reported on, and always one after the last
-- Sabbath they closed. NULL when they have nothing to close.
CREATE OR REPLACE FUNCTION teller_open_sabbath(p_teller_user_id uuid DEFAULT current_app_user_id())
RETURNS date LANGUAGE sql STABLE AS $$
    SELECT CASE WHEN min(r.report_date) IS NOT NULL
                THEN greatest(min(r.report_date), next_sabbath(teller_last_closed_sabbath(p_teller_user_id) + 1)) END
      FROM teller_unclosed_receipts(p_teller_user_id) r
$$;

-- The Sabbath a receipt dated p_date is reported on when p_user_id records it:
-- the church's rule (part 3), and never a Sabbath that person has closed.
CREATE OR REPLACE FUNCTION receipt_report_date(p_church_id uuid, p_date date,
                                               p_user_id uuid DEFAULT current_app_user_id())
RETURNS date LANGUAGE sql STABLE AS $$
    SELECT greatest(default_report_date(p_church_id, p_date),
                    next_sabbath((SELECT max(c.business_date) FROM teller_day_closures c
                                   WHERE c.church_id = p_church_id AND c.teller_user_id = p_user_id
                                     AND c.status IN ('pending_approval', 'approved')) + 1))
$$;

-- Why a person may not record a receipt now, or NULL when they may.
--   * their Sabbath close waits for approval, or
--   * a Sabbath has ended (Saturday midnight, the church's time) and receipts
--     they issued before it ended are in no close.
CREATE OR REPLACE FUNCTION teller_block_reason(p_user_id uuid DEFAULT current_app_user_id())
RETURNS text LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_church  uuid := current_church_id();
    v_sunday  date := next_sabbath(church_today(v_church)) - 6;      -- the first day of this week
    v_zone    text := coalesce((SELECT c.timezone FROM churches c WHERE c.id = v_church), 'UTC');
    v_pending date;
BEGIN
    IF p_user_id IS NULL THEN RETURN NULL; END IF;
    SELECT c.business_date INTO v_pending FROM teller_day_closures c
     WHERE c.church_id = v_church AND c.teller_user_id = p_user_id AND c.status = 'pending_approval'
     ORDER BY c.business_date LIMIT 1;
    IF v_pending IS NOT NULL THEN
        RETURN format('Your Sabbath close for %s waits for approval; you can record again once the Treasurer or the Assistant Treasurer has approved it',
                      v_pending);
    END IF;
    IF EXISTS (SELECT 1 FROM teller_unclosed_receipts(p_user_id) r
                WHERE (r.issued_at AT TIME ZONE v_zone)::date < v_sunday) THEN
        RETURN format('Sabbath %s has passed and your collections are not closed; do your Sabbath close and have it approved before you record again',
                      v_sunday - 1);
    END IF;
    RETURN NULL;
END $$;

-- Replaces part 57's function. The second rule is now by Sabbath: no receipt
-- dated in a week the person has closed already, except today.
CREATE OR REPLACE FUNCTION receipt_date_refusal(p_date date, p_user_id uuid DEFAULT current_app_user_id())
RETURNS text LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_church uuid := current_church_id();
    v_closed date := last_closed_sabbath(v_church);
    v_own    date;
BEGIN
    IF p_date IS NULL THEN
        RETURN NULL;
    END IF;
    IF v_closed IS NOT NULL AND p_date <= v_closed THEN
        RETURN format('A receipt cannot be dated %s: the report for Sabbath %s is closed. Date it after that Sabbath',
                      p_date, v_closed);
    END IF;
    SELECT max(c.business_date) INTO v_own FROM teller_day_closures c
     WHERE c.church_id = v_church AND c.teller_user_id = p_user_id
       AND c.status IN ('pending_approval', 'approved');
    IF p_date < church_today(v_church) AND p_date <= v_own THEN
        RETURN format('A receipt cannot be dated %s: you have already closed Sabbath %s. Date it today', p_date, v_own);
    END IF;
    RETURN NULL;
END $$;

-- Replaces part 57's guard: the same checks, and nobody records while their
-- close waits or after a Sabbath they have not closed.
CREATE OR REPLACE FUNCTION receipts_entry_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE b collection_batches; v_why text;
BEGIN
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('receipts.create', 'record a receipt');
        IF NEW.status <> 'draft' THEN
            RAISE EXCEPTION 'A receipt is entered as a draft and issued with post_receipt';
        END IF;
    END IF;
    IF NEW.status IN ('draft', 'issued') AND (TG_OP = 'INSERT' OR OLD.status = 'draft') THEN
        IF NEW.batch_id IS NOT NULL THEN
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
        IF app_is_acting() THEN
            v_why := may_receive_into(NEW.money_account_id, NEW.payment_method);
            IF v_why IS NOT NULL THEN
                RAISE EXCEPTION '%', v_why USING ERRCODE = 'insufficient_privilege';
            END IF;
            v_why := teller_block_reason();
            IF v_why IS NOT NULL THEN
                RAISE EXCEPTION '%', v_why;
            END IF;
        END IF;
        IF TG_OP = 'INSERT' OR NEW.status = 'issued' OR NEW.receipt_date IS DISTINCT FROM OLD.receipt_date THEN
            v_why := receipt_date_refusal(NEW.receipt_date);
            IF v_why IS NOT NULL THEN
                RAISE EXCEPTION '%', v_why;
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END $$;

-- Replaces part 4's function: the Sabbath is receipt_report_date.
CREATE OR REPLACE FUNCTION post_receipt(p_receipt_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE
    r        receipts;
    v_cash   uuid;
    v_sum    numeric(14,2);
    v_entry  uuid;
    v_line   int := 0;
    l        record;
    a        record;
    v_left   numeric(14,2);
    v_part   numeric(14,2);
    v_n      int;
    v_i      int;
    v_report date;
    v_moved  boolean := false;
BEGIN
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Receipt % not found', p_receipt_id; END IF;
    IF r.status <> 'draft' THEN RAISE EXCEPTION 'Receipt is already %', r.status; END IF;

    SELECT coalesce(sum(amount), 0) INTO v_sum FROM receipt_lines WHERE receipt_id = r.id;
    IF v_sum <> r.total_amount THEN
        RAISE EXCEPTION 'Receipt lines (%) do not match the total (%)', v_sum, r.total_amount;
    END IF;
    IF EXISTS (SELECT 1 FROM receipt_lines rl JOIN giving_categories c ON c.id = rl.category_id
               WHERE rl.receipt_id = r.id AND c.requires_giver AND r.payer_type = 'anonymous') THEN
        RAISE EXCEPTION 'This receipt has a category (e.g. tithe) that must name the giver';
    END IF;
    IF EXISTS (SELECT 1 FROM collection_batches b WHERE b.id = r.batch_id AND b.status <> 'open') THEN
        RAISE EXCEPTION 'The collection batch is already closed';
    END IF;

    -- The Sabbath it is reported on: the coming open Sabbath, unless someone
    -- allowed to chose another open one and said why.
    v_report := receipt_report_date(r.church_id, r.receipt_date);
    IF r.report_date IS NOT NULL AND r.report_date <> v_report THEN
        IF NOT has_permission('receipts.report_date') THEN
            RAISE EXCEPTION 'Only the treasurer can report a receipt on a Sabbath other than %', v_report;
        END IF;
        IF nullif(btrim(r.report_date_reason), '') IS NULL THEN
            RAISE EXCEPTION 'Give a reason for reporting this receipt on Sabbath % instead of %', r.report_date, v_report;
        END IF;
        IF sabbath_is_closed(r.church_id, r.report_date) THEN
            RAISE EXCEPTION 'The report for Sabbath % is closed', r.report_date;
        END IF;
        v_report := r.report_date;
        v_moved  := true;
    END IF;

    SELECT ledger_account_id INTO v_cash FROM money_accounts WHERE id = r.money_account_id;

    INSERT INTO journal_entries (church_id, entry_date, report_date, source_type, source_id, description)
    VALUES (r.church_id, r.receipt_date, v_report, 'receipt', r.id,
            'Receipt ' || coalesce(r.payer_name, ''))
    RETURNING id INTO v_entry;

    FOR l IN SELECT * FROM receipt_lines WHERE receipt_id = r.id ORDER BY line_no LOOP
        v_left := l.amount;
        SELECT count(*) INTO v_n FROM giving_category_allocations
        WHERE category_id = l.category_id AND r.receipt_date >= effective_from
          AND (effective_to IS NULL OR r.receipt_date <= effective_to);
        IF v_n = 0 THEN
            RAISE EXCEPTION 'Giving category % has no allocation rule for %', l.category_id, r.receipt_date;
        END IF;
        v_i := 0;
        FOR a IN SELECT * FROM giving_category_allocations
                 WHERE category_id = l.category_id AND r.receipt_date >= effective_from
                   AND (effective_to IS NULL OR r.receipt_date <= effective_to)
                 ORDER BY sort_order, percentage DESC, id
        LOOP
            v_i := v_i + 1;
            -- last allocation takes the rounding remainder
            v_part := CASE WHEN v_i = v_n THEN v_left ELSE round(l.amount * a.percentage / 100, 2) END;
            v_left := v_left - v_part;
            CONTINUE WHEN v_part = 0;
            v_line := v_line + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id, person_id,
                                       money_account_id, debit, memo)
            VALUES (r.church_id, v_entry, v_line, v_cash, a.fund_id, l.group_id, r.person_id,
                    r.money_account_id, v_part, l.memo);
            v_line := v_line + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id, person_id, credit, memo)
            VALUES (r.church_id, v_entry, v_line, a.account_id, a.fund_id, l.group_id, r.person_id, v_part, l.memo);
        END LOOP;
    END LOOP;

    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry;

    UPDATE receipts
       SET receipt_number   = next_document_number('receipt', r.receipt_date),
           status           = 'issued',
           report_date      = v_report,
           report_date_reason = CASE WHEN v_moved THEN btrim(r.report_date_reason) END,
           report_date_set_by = CASE WHEN v_moved THEN current_app_user_id() END,
           journal_entry_id = v_entry,
           issued_by        = current_app_user_id(),
           issued_at        = now()
     WHERE id = r.id
    RETURNING receipt_number INTO r.receipt_number;
    RETURN r.receipt_number;
END $$;

-- Replaces part 54's function: the batch of the Sabbath the receipt will be reported on.
CREATE OR REPLACE FUNCTION automatic_batch(p_money_account_id uuid, p_method payment_method_type,
                                           p_receipt_date date DEFAULT church_today(), p_report_date date DEFAULT NULL)
RETURNS TABLE (batch_id uuid, label text, money_account_id uuid, report_date date)
LANGUAGE plpgsql STABLE AS $$
DECLARE d money_accounts; v_sabbath date; v_n int;
BEGIN
    IF p_method <> 'cash' THEN RETURN; END IF;
    SELECT * INTO d FROM money_accounts m WHERE m.id = p_money_account_id AND m.church_id = current_church_id();
    IF d.id IS NULL THEN RETURN; END IF;

    v_sabbath := coalesce(p_report_date, receipt_report_date(current_church_id(), p_receipt_date));

    RETURN QUERY SELECT b.id, b.label, b.money_account_id, b.report_date FROM collection_batches b
                  WHERE b.church_id = current_church_id() AND b.money_account_id = d.id
                    AND b.report_date = v_sabbath AND b.status = 'open';
    IF FOUND THEN RETURN; END IF;

    SELECT count(*) INTO v_n FROM collection_batches b
     WHERE b.church_id = current_church_id() AND b.money_account_id = d.id AND b.report_date = v_sabbath;
    RETURN QUERY SELECT NULL::uuid,
                        'SAB-' || to_char(v_sabbath, 'YYYY-MM-DD') || ' ' || d.name
                               || CASE WHEN v_n > 0 THEN format(' (%s)', v_n + 1) ELSE '' END,
                        d.id, v_sabbath;
END $$;


-- =============================================================================
-- 4. STARTING, APPROVING AND SENDING BACK A CLOSE
-- =============================================================================
DROP FUNCTION close_teller_day(date, uuid, uuid, text, numeric, text, jsonb);
DROP FUNCTION teller_closing_position(date, uuid);

-- The teller starts their Sabbath close (a supervisor may start it for them).
--   p_counted_cash      the cash counted in the teller's drawer(s). Required
--                       when the ledger shows cash there or the close holds
--                       cash receipts.
--   p_difference_note   required when the count differs from the ledger.
--   p_money_transfer_id the hand-over, waiting or approved.
-- Returns the close, which waits for approval. From here the teller records
-- nothing until it is approved or sent back.
CREATE OR REPLACE FUNCTION close_teller_sabbath(p_teller_user_id    uuid DEFAULT NULL,
                                                p_money_transfer_id uuid DEFAULT NULL,
                                                p_notes             text DEFAULT NULL,
                                                p_counted_cash      numeric DEFAULT NULL,
                                                p_difference_note   text DEFAULT NULL,
                                                p_denominations     jsonb DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_teller   uuid := coalesce(p_teller_user_id, current_app_user_id());
    v_sabbath  date;
    v_id       uuid;
    v_cnt      int;
    v_total    numeric(14,2);
    v_cash     numeric(14,2);
    v_drawers  uuid[];
    v_expected numeric(14,2);
    v_counted  numeric(14,2) := p_counted_cash;
    v_note     text := nullif(btrim(p_difference_note), '');
BEGIN
    PERFORM require_church_access(true);      -- a finishing step: also allowed in the grace after a lapse (part 18)
    IF v_teller IS NULL THEN
        RAISE EXCEPTION 'No teller given and app.current_user_id is not set';
    END IF;
    IF v_teller IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'Only a supervisor can start another teller''s Sabbath close';
    END IF;
    PERFORM 1 FROM users WHERE id = v_teller FOR UPDATE;      -- one close at a time for a teller
    SELECT c.business_date INTO v_sabbath FROM teller_day_closures c
     WHERE c.church_id = current_church_id() AND c.teller_user_id = v_teller AND c.status = 'pending_approval' LIMIT 1;
    IF v_sabbath IS NOT NULL THEN
        RAISE EXCEPTION 'The Sabbath close for % already waits for approval', v_sabbath;
    END IF;

    v_sabbath := teller_open_sabbath(v_teller);
    IF v_sabbath IS NULL THEN
        RAISE EXCEPTION 'There are no receipts to close';
    END IF;
    -- one close a week: after a close for this week's Sabbath the next one waits for its own week
    IF v_sabbath > next_sabbath(church_today()) THEN
        RAISE EXCEPTION 'Sabbath % is already closed for this teller; the next close is for Sabbath % and can be started from %',
            v_sabbath - 7, v_sabbath, v_sabbath - 6;
    END IF;

    SELECT count(*), coalesce(sum(total_amount), 0),
           coalesce(sum(total_amount) FILTER (WHERE payment_method = 'cash'), 0)
      INTO v_cnt, v_total, v_cash
    FROM teller_unclosed_receipts(v_teller);

    -- the cash count: counted against what the ledger says the teller's drawers hold
    SELECT coalesce(array_agg(m.id), '{}') INTO v_drawers FROM money_accounts m
     WHERE m.church_id = current_church_id() AND m.kind = 'cash_drawer' AND m.custodian_user_id = v_teller;
    SELECT coalesce(sum(l.debit - l.credit), 0) INTO v_expected
    FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    WHERE l.church_id = current_church_id() AND l.money_account_id = ANY (v_drawers);
    IF cardinality(v_drawers) = 0 AND v_cash > 0 THEN
        RAISE EXCEPTION 'This teller took cash for Sabbath % but has no cash drawer in their name; make them the custodian of their drawer before the Sabbath close', v_sabbath;
    END IF;
    IF v_counted IS NULL THEN
        IF v_expected <> 0 OR v_cash > 0 THEN
            RAISE EXCEPTION 'Count the cash in the drawer and enter the amount to start the Sabbath close';
        END IF;
        v_counted := CASE WHEN cardinality(v_drawers) > 0 THEN 0 END;
    ELSIF v_counted < 0 THEN
        RAISE EXCEPTION 'The cash counted cannot be less than 0';
    END IF;
    IF v_counted IS NOT NULL AND v_counted <> v_expected AND v_note IS NULL THEN
        RAISE EXCEPTION 'The cash counted (%) differs from the cash expected (%) by %; add a note explaining the difference',
            v_counted, v_expected, v_counted - v_expected;
    END IF;
    IF p_money_transfer_id IS NOT NULL AND NOT EXISTS (
           SELECT 1 FROM money_transfers t
           WHERE t.id = p_money_transfer_id AND t.church_id = current_church_id() AND t.kind = 'teller_close'
             AND t.from_money_account_id = ANY (v_drawers) AND t.status IN ('pending_approval', 'posted')) THEN
        RAISE EXCEPTION 'The hand-over must be a teller close transfer out of this teller''s own drawer, waiting or approved';
    END IF;

    PERFORM set_config('app.teller_close_step', 'on', true);
    INSERT INTO teller_day_closures (church_id, teller_user_id, business_date, status, receipts_count,
                                     receipts_total, cash_total, non_cash_total,
                                     notifications_released, money_transfer_id, notes,
                                     counted_cash, expected_cash, difference_note, denominations)
    VALUES (current_church_id(), v_teller, v_sabbath, 'pending_approval', v_cnt, v_total, v_cash, v_total - v_cash,
            0, p_money_transfer_id, p_notes,
            v_counted, CASE WHEN v_counted IS NOT NULL THEN v_expected END, v_note, p_denominations)
    ON CONFLICT (church_id, teller_user_id, business_date) DO UPDATE      -- a close that was sent back, started again
       SET status            = 'pending_approval',
           closed_at         = now(),
           closed_by         = current_app_user_id(),
           times_closed      = teller_day_closures.times_closed + 1,
           receipts_count    = EXCLUDED.receipts_count,
           receipts_total    = EXCLUDED.receipts_total,
           cash_total        = EXCLUDED.cash_total,
           non_cash_total    = EXCLUDED.non_cash_total,
           money_transfer_id = coalesce(EXCLUDED.money_transfer_id, teller_day_closures.money_transfer_id),
           notes             = EXCLUDED.notes,
           counted_cash      = EXCLUDED.counted_cash,
           expected_cash     = EXCLUDED.expected_cash,
           difference_note   = EXCLUDED.difference_note,
           denominations     = EXCLUDED.denominations,
           decided_by        = NULL,
           decided_at        = NULL,
           decision_note     = NULL
    RETURNING id INTO v_id;

    INSERT INTO teller_closure_receipts (church_id, closure_id, receipt_id)
    SELECT r.church_id, v_id, r.id FROM teller_unclosed_receipts(v_teller) r;
    PERFORM set_config('app.teller_close_step', 'off', true);
    RETURN v_id;
END $$;

-- The Treasurer or the Assistant Treasurer approves a close. The held messages
-- of its receipts go to the sender (a receipt with an open void request keeps
-- its message until the void is decided). Returns how many messages went.
CREATE OR REPLACE FUNCTION approve_teller_close(p_closure_id uuid, p_note text DEFAULT NULL)
RETURNS int LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE c teller_day_closures; v_n int;
BEGIN
    PERFORM require_church_access(true);
    PERFORM require_permission('teller_closes.approve', 'approve a teller''s Sabbath close');
    SELECT * INTO c FROM teller_day_closures
     WHERE id = p_closure_id AND church_id = current_church_id() FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Teller day closure not found'; END IF;
    IF c.status <> 'pending_approval' THEN
        RAISE EXCEPTION 'This Sabbath close does not wait for approval';
    END IF;
    IF current_app_user_id() IN (c.teller_user_id, c.closed_by) THEN
        RAISE EXCEPTION 'Nobody approves a Sabbath close that is their own or that they started';
    END IF;

    UPDATE notification_outbox o
       SET status = 'queued', released_at = now(), next_attempt_at = now()
      FROM teller_closure_receipts x JOIN receipts r ON r.id = x.receipt_id
     WHERE x.closure_id = c.id AND o.receipt_id = r.id AND o.status = 'held' AND r.status = 'issued';
    GET DIAGNOSTICS v_n = ROW_COUNT;

    PERFORM set_config('app.teller_close_step', 'on', true);
    UPDATE teller_day_closures
       SET status = 'approved', decided_by = current_app_user_id(), decided_at = now(),
           decision_note = nullif(btrim(p_note), ''),
           notifications_released = notifications_released + v_n
     WHERE id = c.id;
    PERFORM set_config('app.teller_close_step', 'off', true);
    RETURN v_n;
END $$;

-- Sent back with a reason: its receipts are open again and the teller starts
-- the close anew.
CREATE OR REPLACE FUNCTION reject_teller_close(p_closure_id uuid, p_reason text)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE c teller_day_closures;
BEGIN
    PERFORM require_church_access(true);
    PERFORM require_permission('teller_closes.approve', 'send back a teller''s Sabbath close');
    IF nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason for sending the Sabbath close back';
    END IF;
    SELECT * INTO c FROM teller_day_closures
     WHERE id = p_closure_id AND church_id = current_church_id() FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Teller day closure not found'; END IF;
    IF c.status <> 'pending_approval' THEN
        RAISE EXCEPTION 'This Sabbath close does not wait for approval';
    END IF;

    PERFORM set_config('app.teller_close_step', 'on', true);
    DELETE FROM teller_closure_receipts WHERE closure_id = c.id;
    UPDATE teller_day_closures
       SET status = 'rejected', decided_by = current_app_user_id(), decided_at = now(),
           decision_note = btrim(p_reason)
     WHERE id = c.id;
    PERFORM set_config('app.teller_close_step', 'off', true);
END $$;

-- The teller's closing screen in one row: the Sabbath their next close is for
-- (or the one that waits for approval), where it stands, what it holds and the
-- cash their drawers should hold.
--   state: open | overdue (the Sabbath has passed) | pending_approval
--   opens_on: the first day the close can be started, when this week's Sabbath
--   is closed already and what is open belongs to the next one
-- Another teller's position needs 'tellers.supervise'.
CREATE OR REPLACE FUNCTION teller_sabbath_position(p_teller_user_id uuid DEFAULT NULL)
RETURNS TABLE (teller_user_id uuid, sabbath date, state text, blocked_reason text,
               receipts_count int, collected numeric, cash_collected numeric, non_cash_collected numeric,
               void_requested_count int, void_requested_total numeric,
               drawer_balance numeric, pending_closure_id uuid, opens_on date)
LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_teller  uuid := coalesce(p_teller_user_id, current_app_user_id());
    v_pending teller_day_closures;
    v_why     text;
    v_sabbath date;
BEGIN
    IF v_teller IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'Only a supervisor can see another teller''s position';
    END IF;
    SELECT * INTO v_pending FROM teller_day_closures c
     WHERE c.church_id = current_church_id() AND c.teller_user_id = v_teller AND c.status = 'pending_approval'
     ORDER BY c.business_date LIMIT 1;
    v_why := teller_block_reason(v_teller);
    v_sabbath := coalesce(v_pending.business_date, teller_open_sabbath(v_teller),
                          receipt_report_date(current_church_id(), church_today(), v_teller));

    RETURN QUERY
    SELECT v_teller,
           v_sabbath,
           CASE WHEN v_pending.id IS NOT NULL THEN 'pending_approval' WHEN v_why IS NOT NULL THEN 'overdue' ELSE 'open' END,
           v_why,
           count(*)::int,
           coalesce(sum(r.total_amount), 0),
           coalesce(sum(r.total_amount) FILTER (WHERE r.payment_method = 'cash'), 0),
           coalesce(sum(r.total_amount) FILTER (WHERE r.payment_method <> 'cash'), 0),
           (count(*) FILTER (WHERE r.status = 'void_requested'))::int,
           coalesce(sum(r.total_amount) FILTER (WHERE r.status = 'void_requested'), 0),
           (SELECT coalesce(sum(b.balance), 0) FROM v_money_account_balances b
              JOIN money_accounts ma ON ma.id = b.money_account_id
             WHERE ma.church_id = current_church_id() AND ma.custodian_user_id = v_teller
               AND ma.kind = 'cash_drawer'),
           v_pending.id,
           CASE WHEN v_pending.id IS NULL AND v_sabbath > next_sabbath(church_today()) THEN v_sabbath - 6 END
    FROM teller_closing_receipts(v_teller) r;
END $$;

-- The same receipts by money account and payment method.
CREATE OR REPLACE FUNCTION teller_sabbath_totals(p_teller_user_id uuid DEFAULT NULL)
RETURNS TABLE (money_account_name text, payment_method payment_method_type, receipts_count int, collected numeric,
               first_date date, last_date date)
LANGUAGE plpgsql STABLE AS $$
DECLARE v_teller uuid := coalesce(p_teller_user_id, current_app_user_id());
BEGIN
    IF v_teller IS DISTINCT FROM current_app_user_id() AND NOT has_permission('tellers.supervise') THEN
        RAISE EXCEPTION 'Only a supervisor can see another teller''s position';
    END IF;
    RETURN QUERY
    SELECT ma.name, r.payment_method, count(*)::int, sum(r.total_amount), min(r.receipt_date), max(r.receipt_date)
      FROM teller_closing_receipts(v_teller) r
      JOIN money_accounts ma ON ma.id = r.money_account_id
     GROUP BY ma.name, r.payment_method
     ORDER BY ma.name, r.payment_method;
END $$;


-- =============================================================================
-- 5. WHAT LEANS ON THE CLOSE
-- =============================================================================
-- Replaces part 6's trigger function: a refused void lets the message go when
-- the receipt's close is approved.
CREATE OR REPLACE FUNCTION receipts_notify() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$   -- app users cannot write the outbox
BEGIN
    IF NEW.status = 'issued' AND OLD.status = 'draft' THEN
        -- 'held' until the teller closes the day (or 'queued' in immediate mode)
        PERFORM enqueue_receipt_notifications(NEW.id, 'receipt_issued');

    ELSIF NEW.status = 'voided' AND OLD.status <> 'voided' THEN
        -- Withdraw every message about this receipt that has not gone out yet.
        UPDATE notification_outbox
           SET status = 'cancelled', cancelled_reason = 'receipt voided before the message went out'
         WHERE receipt_id = NEW.id AND event_type = 'receipt_issued'
           AND status IN ('held', 'queued', 'failed');
        -- Send a cancellation only if the original may already have reached someone.
        IF EXISTS (SELECT 1 FROM notification_outbox
                   WHERE receipt_id = NEW.id AND event_type = 'receipt_issued'
                     AND status IN ('sending', 'sent', 'delivered')) THEN
            PERFORM enqueue_receipt_notifications(NEW.id, 'receipt_voided');
        END IF;

    ELSIF NEW.status = 'issued' AND OLD.status = 'void_requested' THEN
        -- Void request rejected. If the receipt is in a Sabbath close that is
        -- approved, the messages kept back while the request was open go out now.
        IF EXISTS (SELECT 1 FROM teller_closure_receipts x
                   JOIN teller_day_closures c ON c.id = x.closure_id
                   WHERE x.receipt_id = NEW.id AND c.status = 'approved') THEN
            UPDATE notification_outbox
               SET status = 'queued', released_at = now(), next_attempt_at = now()
             WHERE receipt_id = NEW.id AND status = 'held';
        END IF;
    END IF;
    RETURN NULL;
END $$;

-- Replaces part 8's function: the receipts of a close are the ones it holds,
-- and "closed only" means in an approved close.
CREATE OR REPLACE FUNCTION receipts_for_printing(p_date_from date, p_date_to date,
                                                 p_teller_user_id uuid, p_closure_id uuid,
                                                 p_which text, p_closed_days_only boolean,
                                                 p_include_printed boolean)
RETURNS TABLE (receipt_id uuid, seq int)
LANGUAGE sql STABLE AS $$
    SELECT r.id, (row_number() OVER (ORDER BY p.member_number NULLS LAST, p.last_name, p.first_name,
                                             r.receipt_date, r.receipt_number))::int
    FROM receipts r
    LEFT JOIN people p ON p.id = r.person_id
    WHERE r.church_id = current_church_id()
      AND r.status = 'issued'
      AND CASE WHEN p_closure_id IS NOT NULL
               THEN EXISTS (SELECT 1 FROM teller_closure_receipts x
                            WHERE x.closure_id = p_closure_id AND x.receipt_id = r.id)
               ELSE r.receipt_date BETWEEN p_date_from AND p_date_to
                    AND (p_teller_user_id IS NULL OR r.issued_by = p_teller_user_id) END
      AND CASE p_which WHEN 'not_opted_out' THEN r.payer_type <> 'anonymous'
                                                AND coalesce(p.wants_paper_receipt, true)
                       WHEN 'named'         THEN r.payer_type <> 'anonymous'
                       ELSE true END
      AND (NOT p_closed_days_only OR EXISTS (
               SELECT 1 FROM teller_closure_receipts x
               JOIN teller_day_closures d ON d.id = x.closure_id
               WHERE x.receipt_id = r.id AND d.status = 'approved'))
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

-- Replaces part 16's function. One row per teller and Sabbath that stands in
-- the way of closing p_report_date: receipts reported on that Sabbath (or an
-- earlier one still open) that are not in an approved close. business_date is
-- the Sabbath.
CREATE OR REPLACE FUNCTION open_teller_days(p_report_date date)
RETURNS TABLE (teller_user_id uuid, teller_name text, business_date date, receipts_not_closed int)
LANGUAGE sql STABLE AS $$
    SELECT r.issued_by, u.full_name, r.report_date, count(*)::int
    FROM receipts r
    LEFT JOIN users u ON u.id = r.issued_by
    WHERE r.church_id = current_church_id() AND r.status IN ('issued', 'void_requested')
      AND r.report_date <= p_report_date
      AND r.report_date > coalesce(last_closed_sabbath(current_church_id()), '-infinity'::date)
      AND NOT EXISTS (SELECT 1 FROM teller_closure_receipts x
                        JOIN teller_day_closures c ON c.id = x.closure_id
                       WHERE x.receipt_id = r.id AND c.status = 'approved')
    GROUP BY r.issued_by, u.full_name, r.report_date
    ORDER BY r.report_date, u.full_name
$$;

-- Replaces part 16's function: the same, in the words of the Sabbath close.
CREATE OR REPLACE FUNCTION close_sabbath(p_report_date date DEFAULT NULL, p_notes text DEFAULT NULL)
RETURNS date LANGUAGE plpgsql AS $$
DECLARE
    v_today date := church_today();
    v_date  date := coalesce(p_report_date, next_sabbath(church_today() - 6));   -- latest Sabbath up to today
    v_batch text;
    v_open  record;
BEGIN
    IF NOT has_permission('sabbath.close') THEN
        RAISE EXCEPTION 'You do not have permission to close a Sabbath''s report';
    END IF;
    IF extract(isodow FROM v_date) <> 6 THEN
        RAISE EXCEPTION '% is not a Sabbath (Saturday)', v_date;
    END IF;
    IF v_date > v_today THEN
        RAISE EXCEPTION 'Sabbath % has not come yet; it cannot be closed', v_date;
    END IF;
    IF sabbath_is_closed(current_church_id(), v_date) THEN
        RAISE EXCEPTION 'The report for Sabbath % is already closed', v_date;
    END IF;
    SELECT coalesce(b.batch_number, b.label, b.id::text) INTO v_batch
    FROM collection_batches b
    WHERE b.church_id = current_church_id() AND b.status = 'open'
      AND EXISTS (SELECT 1 FROM receipts r WHERE r.batch_id = b.id AND r.status <> 'draft'
                                             AND r.report_date <= v_date)
    ORDER BY b.batch_date LIMIT 1;
    IF v_batch IS NOT NULL THEN
        RAISE EXCEPTION 'Collection batch % is not counted yet; close it before closing Sabbath %', v_batch, v_date;
    END IF;
    SELECT * INTO v_open FROM open_teller_days(v_date) LIMIT 1;
    IF FOUND THEN
        RAISE EXCEPTION 'The Sabbath close of % is not done and approved (% receipts reported on Sabbath %); finish it before closing Sabbath %',
            coalesce(v_open.teller_name, 'a teller'), v_open.receipts_not_closed, v_open.business_date, v_date;
    END IF;

    INSERT INTO sabbath_closures (church_id, report_date, notes)
    VALUES (current_church_id(), v_date, p_notes)
    ON CONFLICT (church_id, report_date) DO UPDATE
       SET status = 'closed', times_closed = sabbath_closures.times_closed + 1,
           closed_by = current_app_user_id(), closed_at = now(),
           notes = coalesce(EXCLUDED.notes, sabbath_closures.notes);
    RETURN v_date;
END $$;


REVOKE EXECUTE ON FUNCTION close_teller_sabbath(uuid, uuid, text, numeric, text, jsonb),
    approve_teller_close(uuid, text), reject_teller_close(uuid, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION close_teller_sabbath(uuid, uuid, text, numeric, text, jsonb),
    approve_teller_close(uuid, text), reject_teller_close(uuid, text) TO app_user;
