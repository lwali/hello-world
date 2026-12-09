-- =============================================================================
-- SDA Church Treasury App — Part 16: the closes in order, a cash count at the
-- teller's day close, and the teller's hand-over of cash.
-- Target: PostgreSQL 14+ (tested on 16). Run after 015.
--
-- Decisions 1, 2 and 3 of the process flow review, answered 9 December 2026.
--
-- 1. Each close requires the one before it (decision 1):
--      batch counted -> teller's day closed -> Sabbath closed -> month closed
--    * close_sabbath now also refuses while any teller has receipts for that
--      Sabbath on a day they have not closed, or issued after their last
--      close of that day. (It already refused while a batch was uncounted.)
--    * close_accounting_period(period) closes a month: only after the month
--      has ended, only when every earlier month is closed, and only when the
--      month's last Sabbath is closed. An unreconciled bank or mobile money
--      account does not stop it; the function returns a warning instead.
--    * reopen_accounting_period(period, reason) follows the Sabbath rule:
--      the latest closed month only, with 'ledger.close_period', a reason,
--      and recorded (who, when, why, times_closed). A Sabbath inside a closed
--      month cannot be reopened until that month is reopened.
--    The rules sit in the guard triggers, so a direct UPDATE gets them too.
--
-- 2. The teller's day close includes a cash count (decision 2):
--    close_teller_day takes the cash counted. The cash expected is what the
--    ledger says is in the cash drawers the teller looks after
--    (money_accounts.custodian_user_id). Both, and the difference, are kept
--    on teller_day_closures; a difference needs a note. The hand-over to the
--    safe is linked to the close. A teller who takes cash therefore needs a
--    drawer in their own name. Cash receipts no longer need a collection
--    batch: the day close counts the drawer whether or not a batch was used.
--
-- 3. The teller hands over from their own drawer (decision 3):
--    A teller (anyone with 'receipts.create') may ask for a 'teller_close'
--    transfer out of a drawer they are custodian of, without
--    'transfers.create': request_cash_handover(to_account, amount). The
--    Assistant Treasurer now holds 'transfers.approve' next to the Treasurer
--    and the Administrator. The person who asked never approves.
-- =============================================================================


-- =============================================================================
-- 1. HAND-OVER (decision 3)
-- =============================================================================
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'transfers.approve' FROM roles r
 WHERE r.name = 'Assistant Treasurer' AND r.is_system
ON CONFLICT DO NOTHING;
-- (new churches: seed_church_roles in part 2 gives it)

-- Is this money account a cash drawer the user looks after?
CREATE OR REPLACE FUNCTION is_own_drawer(p_money_account_id uuid, p_user_id uuid DEFAULT current_app_user_id())
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT EXISTS (SELECT 1 FROM money_accounts m
                   WHERE m.id = p_money_account_id AND m.church_id = current_church_id()
                     AND m.kind = 'cash_drawer' AND m.custodian_user_id = p_user_id)
$$;

-- May the signed-in user ask for this transfer? Anyone with
-- 'transfers.create'; or a teller, for a hand-over out of their own drawer.
-- Replaces part 15's rule; money_transfers_guard calls it.
CREATE OR REPLACE FUNCTION money_transfer_request_check(t money_transfers, p_action text) RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF t.kind = 'teller_close' AND has_permission('receipts.create') AND is_own_drawer(t.from_money_account_id) THEN
        RETURN;
    END IF;
    IF t.kind = 'teller_close' AND NOT has_permission('transfers.create') THEN
        RAISE EXCEPTION 'A teller hands over cash from their own drawer only'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    PERFORM require_permission('transfers.create', p_action);
END $$;

-- What the ledger says a money account holds. Runs as the caller.
CREATE OR REPLACE FUNCTION money_account_balance(p_money_account_id uuid) RETURNS numeric
LANGUAGE sql STABLE AS $$
    SELECT coalesce(sum(l.debit - l.credit), 0)
    FROM journal_lines l
    JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    WHERE l.money_account_id = p_money_account_id AND l.church_id = current_church_id()
$$;

-- The teller asks to hand cash over, for example to the main safe. With no
-- amount: everything the drawer holds. With no drawer named: the teller's own
-- (they must have exactly one). Approved by someone else with
-- approve_money_transfer; link it to the day with close_teller_day.
CREATE OR REPLACE FUNCTION request_cash_handover(p_to_money_account_id uuid, p_amount numeric DEFAULT NULL,
                                                 p_from_money_account_id uuid DEFAULT NULL,
                                                 p_description text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_from uuid := p_from_money_account_id; v_n int; v_amount numeric; v_id uuid;
BEGIN
    IF v_from IS NULL THEN
        SELECT count(*), (array_agg(id))[1] INTO v_n, v_from FROM money_accounts
         WHERE church_id = current_church_id() AND kind = 'cash_drawer' AND is_active
           AND custodian_user_id = current_app_user_id();
        IF v_n = 0 THEN RAISE EXCEPTION 'You have no cash drawer in your name to hand over from'; END IF;
        IF v_n > 1 THEN RAISE EXCEPTION 'You look after more than one drawer; say which one you are handing over from'; END IF;
    END IF;
    v_amount := coalesce(p_amount, money_account_balance(v_from));
    IF v_amount <= 0 THEN RAISE EXCEPTION 'There is no cash in the drawer to hand over'; END IF;
    INSERT INTO money_transfers (church_id, transfer_date, kind, from_money_account_id, to_money_account_id,
                                 amount, description)
    VALUES (current_church_id(), church_today(), 'teller_close', v_from, p_to_money_account_id, v_amount,
            coalesce(nullif(btrim(p_description), ''), 'Teller hand-over'))
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;


-- =============================================================================
-- 2. CASH COUNT AT THE TELLER'S DAY CLOSE (decision 2)
-- =============================================================================
ALTER TABLE teller_day_closures
    ADD COLUMN counted_cash    numeric(14,2) CHECK (counted_cash >= 0),   -- what the teller counted in the drawer
    ADD COLUMN expected_cash   numeric(14,2),                             -- what the ledger said the drawer held
    ADD COLUMN cash_difference numeric(14,2) GENERATED ALWAYS AS (counted_cash - expected_cash) STORED,
    ADD COLUMN difference_note text,
    ADD COLUMN denominations   jsonb,                                     -- {"10000": 12, "5000": 3, ...}
    ADD CONSTRAINT teller_day_closures_difference_note
        CHECK (counted_cash IS NULL OR counted_cash = expected_cash OR nullif(btrim(difference_note), '') IS NOT NULL);

-- Replaces part 6's close_teller_day (three more arguments, so the old form is dropped).
--   p_counted_cash     the cash counted in the teller's drawer(s). Required when
--                      the ledger shows cash there or the teller took cash that
--                      day; may be left out when there is none (0 is recorded).
--   p_difference_note  required when the count differs from the ledger. The
--                      difference is recorded, not corrected; the treasurer
--                      deals with it (a manual entry, or a void and a new receipt).
--   p_money_transfer_id the hand-over (a 'teller_close' transfer out of the
--                      teller's drawer, waiting or approved), linked to the day.
-- A second close on the same day records the newest count.
DROP FUNCTION close_teller_day(date, uuid, uuid, text);
CREATE OR REPLACE FUNCTION close_teller_day(p_business_date     date DEFAULT church_today(),
                                            p_teller_user_id    uuid DEFAULT NULL,
                                            p_money_transfer_id uuid DEFAULT NULL,
                                            p_notes             text DEFAULT NULL,
                                            p_counted_cash      numeric DEFAULT NULL,
                                            p_difference_note   text DEFAULT NULL,
                                            p_denominations     jsonb DEFAULT NULL)
RETURNS int LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_teller   uuid := coalesce(p_teller_user_id, current_app_user_id());
    v_n        int;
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
        RAISE EXCEPTION 'Only a supervisor can close another teller''s day';
    END IF;

    SELECT count(*), coalesce(sum(total_amount), 0),
           coalesce(sum(total_amount) FILTER (WHERE payment_method = 'cash'), 0)
      INTO v_cnt, v_total, v_cash
    FROM receipts
    WHERE church_id = current_church_id()
      AND issued_by = v_teller AND receipt_date = p_business_date AND status IN ('issued', 'void_requested');

    -- the cash count: counted against what the ledger says the teller's drawers hold
    SELECT coalesce(array_agg(m.id), '{}') INTO v_drawers FROM money_accounts m
     WHERE m.church_id = current_church_id() AND m.kind = 'cash_drawer' AND m.custodian_user_id = v_teller;
    SELECT coalesce(sum(l.debit - l.credit), 0) INTO v_expected
    FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    WHERE l.church_id = current_church_id() AND l.money_account_id = ANY (v_drawers);
    IF cardinality(v_drawers) = 0 AND v_cash > 0 THEN
        RAISE EXCEPTION 'This teller took cash on % but has no cash drawer in their name; make them the custodian of their drawer before closing the day', p_business_date;
    END IF;
    IF v_counted IS NULL THEN
        IF v_expected <> 0 OR v_cash > 0 THEN
            RAISE EXCEPTION 'Count the cash in the drawer and enter the amount to close the day';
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

    UPDATE notification_outbox o
       SET status = 'queued', released_at = now(), next_attempt_at = now()
      FROM receipts r
     WHERE o.receipt_id = r.id AND o.status = 'held' AND r.church_id = current_church_id()
       AND r.issued_by = v_teller AND r.receipt_date <= p_business_date AND r.status = 'issued';
    GET DIAGNOSTICS v_n = ROW_COUNT;

    INSERT INTO teller_day_closures (church_id, teller_user_id, business_date, receipts_count,
                                     receipts_total, cash_total, non_cash_total,
                                     notifications_released, money_transfer_id, notes,
                                     counted_cash, expected_cash, difference_note, denominations)
    VALUES (current_church_id(), v_teller, p_business_date, v_cnt, v_total, v_cash, v_total - v_cash,
            v_n, p_money_transfer_id, p_notes,
            v_counted, CASE WHEN v_counted IS NOT NULL THEN v_expected END, v_note, p_denominations)
    ON CONFLICT (church_id, teller_user_id, business_date) DO UPDATE
       SET closed_at              = now(),
           closed_by              = current_app_user_id(),
           times_closed           = teller_day_closures.times_closed + 1,
           receipts_count         = EXCLUDED.receipts_count,
           receipts_total         = EXCLUDED.receipts_total,
           cash_total             = EXCLUDED.cash_total,
           non_cash_total         = EXCLUDED.non_cash_total,
           notifications_released = teller_day_closures.notifications_released + EXCLUDED.notifications_released,
           money_transfer_id      = coalesce(EXCLUDED.money_transfer_id, teller_day_closures.money_transfer_id),
           notes                  = coalesce(EXCLUDED.notes, teller_day_closures.notes),
           counted_cash           = EXCLUDED.counted_cash,
           expected_cash          = EXCLUDED.expected_cash,
           difference_note        = EXCLUDED.difference_note,
           denominations          = coalesce(EXCLUDED.denominations, teller_day_closures.denominations);
    RETURN v_n;
END $$;


-- =============================================================================
-- 3. THE CLOSES IN ORDER (decision 1)
-- =============================================================================
-- 3a. A Sabbath closes only when every teller's day up to it is closed.
-- One row per teller and day that still stands in the way of closing
-- p_report_date: receipts reported on that Sabbath (or an earlier one still
-- open) on a day the teller has not closed, or issued after their last close.
CREATE OR REPLACE FUNCTION open_teller_days(p_report_date date)
RETURNS TABLE (teller_user_id uuid, teller_name text, business_date date, receipts_not_closed int)
LANGUAGE sql STABLE AS $$
    SELECT r.issued_by, u.full_name, r.receipt_date, count(*)::int
    FROM receipts r
    LEFT JOIN users u ON u.id = r.issued_by
    WHERE r.church_id = current_church_id() AND r.status <> 'draft'
      AND r.report_date <= p_report_date
      AND r.report_date > coalesce(last_closed_sabbath(current_church_id()), '-infinity'::date)
      AND NOT EXISTS (SELECT 1 FROM teller_day_closures c
                      WHERE c.church_id = r.church_id AND c.teller_user_id = r.issued_by
                        AND c.business_date = r.receipt_date AND c.closed_at >= r.issued_at)
    GROUP BY r.issued_by, u.full_name, r.receipt_date
    ORDER BY r.receipt_date, u.full_name
$$;

-- Replaces part 4's close_sabbath: the same, plus the teller days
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
        RAISE EXCEPTION 'The teller''s day of % for % is not closed (% receipts since the last close); close it before closing Sabbath %',
            v_open.business_date, coalesce(v_open.teller_name, 'a teller'), v_open.receipts_not_closed, v_date;
    END IF;

    INSERT INTO sabbath_closures (church_id, report_date, notes)
    VALUES (current_church_id(), v_date, p_notes)
    ON CONFLICT (church_id, report_date) DO UPDATE
       SET status = 'closed', times_closed = sabbath_closures.times_closed + 1,
           closed_by = current_app_user_id(), closed_at = now(),
           notes = coalesce(EXCLUDED.notes, sabbath_closures.notes);
    RETURN v_date;
END $$;

-- 3b. Closing and reopening a month
ALTER TABLE accounting_periods
    ADD COLUMN times_closed   smallint NOT NULL DEFAULT 0,
    ADD COLUMN close_notes    text,
    ADD COLUMN reopened_by    uuid REFERENCES users(id),
    ADD COLUMN reopened_at    timestamptz,
    ADD COLUMN reopen_reason  text;

-- The last Sabbath on or before a date
CREATE OR REPLACE FUNCTION last_sabbath_on_or_before(p_date date) RETURNS date
LANGUAGE sql IMMUTABLE AS $$
    SELECT p_date - (extract(isodow FROM p_date)::int + 1) % 7
$$;

-- Replaces part 15's guard: the permission, plus the order of the closes and
-- the reopen rule.
CREATE OR REPLACE FUNCTION accounting_periods_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_keep text[] := ARRAY['status', 'closed_by', 'closed_at', 'times_closed', 'close_notes',
                           'reopened_by', 'reopened_at', 'reopen_reason'];
    v_sabbath date;
    v_other   date;
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'closed' THEN RAISE EXCEPTION 'A closed accounting period cannot be deleted'; END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'open' THEN RAISE EXCEPTION 'An accounting period starts open'; END IF;
        NEW.closed_by := NULL;  NEW.closed_at := NULL;  NEW.times_closed := 0;
        NEW.reopened_by := NULL;  NEW.reopened_at := NULL;  NEW.reopen_reason := NULL;
        RETURN NEW;
    END IF;

    IF OLD.status = 'open' AND NEW.status = 'closed' THEN
        PERFORM require_permission('ledger.close_period', 'close an accounting period');
        IF church_today(OLD.church_id) <= OLD.end_date THEN
            RAISE EXCEPTION 'The period % to % has not ended yet; it cannot be closed', OLD.start_date, OLD.end_date;
        END IF;
        SELECT min(start_date) INTO v_other FROM accounting_periods
         WHERE church_id = OLD.church_id AND status = 'open' AND end_date < OLD.start_date;
        IF v_other IS NOT NULL THEN
            RAISE EXCEPTION 'Close the earlier period starting % first; months close in order', v_other;
        END IF;
        v_sabbath := last_sabbath_on_or_before(OLD.end_date);
        IF v_sabbath >= OLD.start_date AND NOT sabbath_is_closed(OLD.church_id, v_sabbath) THEN
            RAISE EXCEPTION 'Close the report for Sabbath % first; a month closes only after its last Sabbath is closed', v_sabbath;
        END IF;
        NEW.closed_by := current_app_user_id();  NEW.closed_at := now();
        NEW.times_closed := OLD.times_closed + 1;
        -- the last reopen is in the audit log; a new reopen must give its own reason
        NEW.reopened_by := NULL;  NEW.reopened_at := NULL;  NEW.reopen_reason := NULL;
    ELSIF OLD.status = 'closed' AND NEW.status = 'open' THEN
        PERFORM require_permission('ledger.close_period', 'reopen an accounting period');
        IF nullif(btrim(NEW.reopen_reason), '') IS NULL THEN
            RAISE EXCEPTION 'Give a reason for reopening the period % to %', OLD.start_date, OLD.end_date;
        END IF;
        SELECT max(start_date) INTO v_other FROM accounting_periods
         WHERE church_id = OLD.church_id AND status = 'closed' AND start_date > OLD.end_date;
        IF v_other IS NOT NULL THEN
            RAISE EXCEPTION 'Only the latest closed period (starting %) can be reopened', v_other;
        END IF;
        IF EXISTS (SELECT 1 FROM fiscal_years y WHERE y.id = OLD.fiscal_year_id AND y.status = 'closed') THEN
            RAISE EXCEPTION 'The fiscal year is closed; reopen it first';
        END IF;
        NEW.reopen_reason := btrim(NEW.reopen_reason);
        NEW.reopened_by := current_app_user_id();  NEW.reopened_at := now();
        NEW.closed_by := OLD.closed_by;  NEW.closed_at := OLD.closed_at;  NEW.times_closed := OLD.times_closed;
    ELSIF OLD.status = 'closed' AND to_jsonb(NEW) <> to_jsonb(OLD) THEN
        RAISE EXCEPTION 'A closed accounting period cannot be changed; reopen it first';
    ELSIF jsonb_only(to_jsonb(NEW), v_keep) <> jsonb_only(to_jsonb(OLD), v_keep) THEN
        RAISE EXCEPTION 'Who closed or reopened a period is recorded by closing or reopening it';
    END IF;
    IF (to_jsonb(NEW) - v_keep) <> (to_jsonb(OLD) - v_keep) AND NEW.status <> OLD.status THEN
        RAISE EXCEPTION 'Closing or reopening a period cannot change its dates';
    END IF;
    RETURN NEW;
END $$;

-- Close a month. With no period named: the earliest open period that has
-- ended. Returns what was closed and any warnings. Warnings do not stop the
-- close: non-cash receipts of the month not yet reconciled to a statement,
-- and statement money in the month that no receipt claims.
CREATE OR REPLACE FUNCTION close_accounting_period(p_period_id uuid DEFAULT NULL, p_notes text DEFAULT NULL)
RETURNS jsonb LANGUAGE plpgsql AS $$
DECLARE p accounting_periods; v_unrec int; v_unclaimed int; v_warn text[] := '{}';
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('ledger.close_period', 'close an accounting period');
    IF p_period_id IS NULL THEN
        SELECT * INTO p FROM accounting_periods
         WHERE church_id = current_church_id() AND status = 'open' AND end_date < church_today()
         ORDER BY start_date LIMIT 1 FOR UPDATE;
        IF p.id IS NULL THEN RAISE EXCEPTION 'There is no open period that has ended'; END IF;
    ELSE
        SELECT * INTO p FROM accounting_periods WHERE id = p_period_id AND church_id = current_church_id() FOR UPDATE;
        IF p.id IS NULL THEN RAISE EXCEPTION 'Accounting period not found'; END IF;
    END IF;
    IF p.status = 'closed' THEN
        RAISE EXCEPTION 'The period % to % is already closed', p.start_date, p.end_date;
    END IF;

    UPDATE accounting_periods SET status = 'closed', close_notes = coalesce(nullif(btrim(p_notes), ''), close_notes)
     WHERE id = p.id;

    SELECT count(*) INTO v_unrec FROM v_reference_reconciliation
     WHERE receipt_date BETWEEN p.start_date AND p.end_date AND match_status <> 'reconciled';
    SELECT count(*) INTO v_unclaimed FROM v_statement_lines_without_receipt
     WHERE statement_date BETWEEN p.start_date AND p.end_date;
    IF v_unrec > 0 THEN
        v_warn := v_warn || format('%s bank or mobile money receipts of this month are not reconciled to a statement yet', v_unrec);
    END IF;
    IF v_unclaimed > 0 THEN
        v_warn := v_warn || format('%s statement lines of this month show money in that no receipt claims', v_unclaimed);
    END IF;
    RETURN jsonb_build_object('period_id', p.id, 'start_date', p.start_date, 'end_date', p.end_date,
                              'status', 'closed', 'unreconciled_receipts', v_unrec,
                              'unclaimed_statement_lines', v_unclaimed, 'warnings', to_jsonb(v_warn));
END $$;

CREATE OR REPLACE FUNCTION reopen_accounting_period(p_period_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('ledger.close_period', 'reopen an accounting period');
    IF nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason for reopening the period';
    END IF;
    UPDATE accounting_periods SET status = 'open', reopen_reason = p_reason
     WHERE id = p_period_id AND church_id = current_church_id() AND status = 'closed';
    IF NOT FOUND THEN RAISE EXCEPTION 'That period is not closed'; END IF;
END $$;

-- 3c. A Sabbath inside a closed month is reopened only after the month.
-- Replaces part 3's guard: the same, plus that rule.
CREATE OR REPLACE FUNCTION sabbath_closures_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_last date;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A Sabbath closure cannot be deleted; reopen it instead';
    END IF;
    IF NOT has_permission('sabbath.close') THEN
        RAISE EXCEPTION 'You do not have permission to close or reopen a Sabbath''s report';
    END IF;
    IF TG_OP = 'UPDATE' AND (NEW.church_id, NEW.report_date) IS DISTINCT FROM (OLD.church_id, OLD.report_date) THEN
        RAISE EXCEPTION 'A closure''s church and Sabbath cannot be changed';
    END IF;
    SELECT max(report_date) INTO v_last FROM sabbath_closures
     WHERE church_id = NEW.church_id AND status = 'closed' AND id <> NEW.id;
    IF NEW.status = 'closed' AND (TG_OP = 'INSERT' OR OLD.status = 'reopened') THEN
        IF NEW.report_date > church_today(NEW.church_id) THEN
            RAISE EXCEPTION 'Sabbath % has not come yet; it cannot be closed', NEW.report_date;
        END IF;
        IF NEW.report_date <= v_last THEN
            RAISE EXCEPTION 'Sabbath % is already closed (the report for % is closed)', NEW.report_date, v_last;
        END IF;
    ELSIF TG_OP = 'UPDATE' AND NEW.status = 'reopened' AND OLD.status = 'closed' THEN
        IF NEW.report_date < v_last THEN
            RAISE EXCEPTION 'Only the latest closed Sabbath (%) can be reopened', v_last;
        END IF;
        IF EXISTS (SELECT 1 FROM accounting_periods p
                   WHERE p.church_id = NEW.church_id AND p.status = 'closed'
                     AND NEW.report_date BETWEEN p.start_date AND p.end_date) THEN
            RAISE EXCEPTION 'Sabbath % is in a closed month; reopen the month first', NEW.report_date;
        END IF;
    ELSIF TG_OP = 'UPDATE' AND NEW.status = OLD.status AND NEW.status = 'closed'
          AND (to_jsonb(NEW) - 'notes') <> (to_jsonb(OLD) - 'notes') THEN
        RAISE EXCEPTION 'A closed Sabbath can only be reopened';
    END IF;
    RETURN NEW;
END $$;

-- The ladder at a glance, for the Treasurer's closing screen: what still
-- stands in the way of closing a Sabbath.
CREATE VIEW v_sabbath_close_blockers WITH (security_invoker = true) AS
SELECT s.church_id, s.report_date,
       (SELECT count(*) FROM collection_batches b
         WHERE b.church_id = s.church_id AND b.status = 'open'
           AND EXISTS (SELECT 1 FROM receipts r WHERE r.batch_id = b.id AND r.status <> 'draft'
                                                  AND r.report_date <= s.report_date)) AS batches_not_counted,
       (SELECT count(*) FROM open_teller_days(s.report_date))                         AS teller_days_not_closed
FROM v_sabbath_reports s
WHERE s.status = 'open' AND s.church_id = current_church_id();


-- =============================================================================
-- 4. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION close_teller_day(date, uuid, uuid, text, numeric, text, jsonb) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION close_teller_day(date, uuid, uuid, text, numeric, text, jsonb),
    request_cash_handover(uuid, numeric, uuid, text), is_own_drawer(uuid, uuid), money_account_balance(uuid),
    open_teller_days(date), close_accounting_period(uuid, text), reopen_accounting_period(uuid, text),
    last_sabbath_on_or_before(date) TO app_user;
GRANT SELECT ON v_sabbath_close_blockers TO app_user;
