-- =============================================================================
-- SDA Church Treasury App — Part 21: the fiscal year rolls over by itself, a
-- year-end step, and a church setup that ends ready for the first receipt.
-- Target: PostgreSQL 14+ (tested on 16). Run after 020.
--
-- Findings 8 and 9 of the process flow review (approved 9 December 2026).
--
-- Finding 8. Year end.
--   * The next fiscal year is created automatically. Until now somebody had
--     to create it by hand, and if nobody did, no receipt could be issued on
--     the first day of the new year. Now:
--       - posting anything dated after the church's last fiscal year creates
--         the following year on the spot (ensure_fiscal_year);
--       - closing a month, and create_due_fiscal_years() for a daily job,
--         create it ahead of time, once the last year has
--         'fiscal_year.create_ahead_days' (church setting, 92 by default: from
--         1 October for a calendar year) or fewer days left.
--     A new year follows the last one: twelve monthly periods, same length.
--     The first year is still chosen by hand (create_fiscal_year or
--     onboard_church), because only the church knows when its year starts.
--   * close_fiscal_year(year, notes) is the year-end step. It needs
--     'ledger.close_period', the year to have ended, all its months closed
--     (which, from part 16, means every Sabbath and teller day in it too) and
--     every earlier year closed. It posts one 'year_end' journal entry dated
--     the last day of the year that moves each fund's income and expenses
--     into that fund's fund balance account (3100), so the new year starts
--     with income and expenses at zero. A fund's balance (v_fund_balances)
--     does not change: it always was income less expenses, in every year.
--   * reopen_fiscal_year(year, reason): the latest closed year only, with the
--     same permission and a reason. It takes the year-end entry back, after
--     which the year's last month can be reopened as usual.
--   * A fiscal year's status changes only through these two steps.
--
-- Finding 9. Church setup.
--   * onboard_church(church, first_admin_user, fiscal_year_start, money_accounts)
--     does what setup_church left out, in one call by the platform admin: the
--     roles, chart, funds and categories (setup_church), the first fiscal
--     year, the money accounts and the church's first Administrator.
--   * church_setup_status(church) is the checklist: what is in place, what is
--     missing, and whether the church can issue its first receipt today.
-- =============================================================================


-- =============================================================================
-- 1. THE NEXT FISCAL YEAR, AUTOMATICALLY
-- =============================================================================
-- Makes sure a fiscal year covers p_date, by adding the year(s) that follow
-- the church's last one. Does nothing when the date is already covered, lies
-- before the first year, is further ahead than the create-ahead window, or
-- the church has no fiscal year yet. Returns the year that covers the date.
CREATE OR REPLACE FUNCTION ensure_fiscal_year(p_church_id uuid, p_date date) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE last fiscal_years; v_id uuid; v_start date; v_name text; v_ahead int; i int; n int := 0;
BEGIN
    SELECT id INTO v_id FROM fiscal_years
     WHERE church_id = p_church_id AND p_date BETWEEN start_date AND end_date;
    IF v_id IS NOT NULL THEN RETURN v_id; END IF;
    v_ahead := least(greatest((church_setting(p_church_id, 'fiscal_year.create_ahead_days', '92') #>> '{}')::int, 0), 366);
    IF p_date > church_today(p_church_id) + v_ahead THEN RETURN NULL; END IF;
    PERFORM pg_advisory_xact_lock(hashtext('fiscal_year:' || p_church_id::text));
    LOOP
        SELECT * INTO last FROM fiscal_years WHERE church_id = p_church_id ORDER BY end_date DESC LIMIT 1;
        IF last.id IS NULL OR p_date < last.start_date THEN RETURN NULL; END IF;
        IF p_date <= last.end_date THEN RETURN last.id; END IF;
        n := n + 1;
        IF n > 5 THEN RETURN NULL; END IF;
        v_start := last.end_date + 1;
        v_name  := to_char(v_start, 'YYYY') ||
                   CASE WHEN extract(month FROM v_start) <> 1 OR extract(day FROM v_start) <> 1
                        THEN '/' || to_char(v_start + interval '1 year' - interval '1 day', 'YY') ELSE '' END;
        IF EXISTS (SELECT 1 FROM fiscal_years WHERE church_id = p_church_id AND name = v_name) THEN
            v_name := v_name || ' (from ' || to_char(v_start, 'DD Mon') || ')';
        END IF;
        INSERT INTO fiscal_years (church_id, name, start_date, end_date)
        VALUES (p_church_id, v_name, v_start, (v_start + interval '1 year' - interval '1 day')::date)
        RETURNING id INTO v_id;
        FOR i IN 1..12 LOOP
            INSERT INTO accounting_periods (church_id, fiscal_year_id, period_no, start_date, end_date)
            VALUES (p_church_id, v_id, i,
                    (v_start + (i - 1) * interval '1 month')::date,
                    (v_start + i * interval '1 month' - interval '1 day')::date);
        END LOOP;
    END LOOP;
END $$;

-- Creates the next year for a church whose last year is about to end (or has
-- ended). Safe to call at any time, for example at sign-in. Returns true when
-- a year was created.
CREATE OR REPLACE FUNCTION ensure_next_fiscal_year(p_church_id uuid DEFAULT current_church_id()) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_end date; v_ahead int;
BEGIN
    IF p_church_id IS NULL THEN RETURN false; END IF;
    IF current_app_user_id() IS NOT NULL AND NOT is_platform_admin()
       AND p_church_id IS DISTINCT FROM current_church_id() THEN
        RAISE EXCEPTION 'Not your church';
    END IF;
    SELECT max(end_date) INTO v_end FROM fiscal_years WHERE church_id = p_church_id;
    IF v_end IS NULL THEN RETURN false; END IF;
    v_ahead := least(greatest((church_setting(p_church_id, 'fiscal_year.create_ahead_days', '92') #>> '{}')::int, 0), 366);
    IF v_end >= church_today(p_church_id) + v_ahead THEN RETURN false; END IF;
    -- the day after the last year, or today when the church has been away for longer
    PERFORM ensure_fiscal_year(p_church_id, greatest(v_end + 1, church_today(p_church_id)));
    RETURN (SELECT max(end_date) FROM fiscal_years WHERE church_id = p_church_id) > v_end;
END $$;

-- For a daily job: every active church. Platform admin, or the operator.
CREATE OR REPLACE FUNCTION create_due_fiscal_years() RETURNS int
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c record; n int := 0;
BEGIN
    IF current_app_user_id() IS NOT NULL THEN PERFORM require_platform_admin(); END IF;
    FOR c IN SELECT id FROM churches WHERE is_active LOOP
        IF ensure_next_fiscal_year(c.id) THEN n := n + 1; END IF;
    END LOOP;
    RETURN n;
END $$;

-- closing a month is a good moment to look ahead
CREATE OR REPLACE FUNCTION accounting_periods_ensure_next_year() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM ensure_next_fiscal_year(NEW.church_id);
    RETURN NULL;
END $$;
CREATE TRIGGER trg_accounting_periods_next_year AFTER UPDATE OF status ON accounting_periods
    FOR EACH ROW WHEN (NEW.status = 'closed' AND OLD.status = 'open')
    EXECUTE FUNCTION accounting_periods_ensure_next_year();

-- Replaces part 15's function: a posting dated after the last fiscal year
-- creates the next one, and a year-end entry is posted only by the year-end
-- steps (into the year's closed last month).
CREATE OR REPLACE FUNCTION journal_entries_before() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_status period_status_type;
        v_year_end boolean := coalesce(current_setting('app.year_end', true), '') = 'on';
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
    IF NEW.period_id IS NULL AND ensure_fiscal_year(NEW.church_id, NEW.entry_date) IS NOT NULL THEN
        SELECT id, status INTO NEW.period_id, v_status      -- the next fiscal year was just created
        FROM accounting_periods
        WHERE church_id = NEW.church_id AND NEW.entry_date BETWEEN start_date AND end_date;
    END IF;

    IF NEW.status = 'posted' THEN
        IF NEW.source_type = 'year_end' THEN
            IF NOT v_year_end THEN
                RAISE EXCEPTION 'A year-end entry is posted only by close_fiscal_year and reopen_fiscal_year';
            END IF;
        ELSE
            PERFORM journal_posting_check(NEW);
        END IF;
        IF NEW.period_id IS NULL THEN
            RAISE EXCEPTION 'No accounting period covers %; create the fiscal year first', NEW.entry_date;
        ELSIF v_status = 'closed' AND NEW.source_type <> 'year_end' THEN
            RAISE EXCEPTION 'Accounting period for % is closed', NEW.entry_date;
        END IF;
        NEW.report_date := coalesce(NEW.report_date, default_report_date(NEW.church_id, NEW.entry_date));
        IF NEW.source_type <> 'year_end' AND sabbath_is_closed(NEW.church_id, NEW.report_date) THEN
            RAISE EXCEPTION 'The report for Sabbath % is closed; post to a later Sabbath or reopen it', NEW.report_date;
        END IF;
        NEW.entry_number := coalesce(NEW.entry_number, next_document_number('journal', NEW.entry_date));
        NEW.posted_at    := now();
        NEW.posted_by    := current_app_user_id();
    END IF;
    RETURN NEW;
END $$;


-- =============================================================================
-- 2. THE YEAR-END STEP
-- =============================================================================
ALTER TABLE fiscal_years
    ADD COLUMN closed_by         uuid REFERENCES users(id),
    ADD COLUMN closed_at         timestamptz,
    ADD COLUMN close_notes       text,
    ADD COLUMN times_closed      integer NOT NULL DEFAULT 0,
    ADD COLUMN year_end_entry_id uuid,
    ADD COLUMN reopened_by       uuid REFERENCES users(id),
    ADD COLUMN reopened_at       timestamptz,
    ADD COLUMN reopen_reason     text,
    ADD FOREIGN KEY (church_id, year_end_entry_id) REFERENCES journal_entries (church_id, id);

-- Replaces part 15's guard: the status changes only through close_fiscal_year
-- and reopen_fiscal_year.
CREATE OR REPLACE FUNCTION fiscal_years_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_step boolean := coalesce(current_setting('app.year_end', true), '') = 'on';
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'closed' OR OLD.times_closed > 0
           OR EXISTS (SELECT 1 FROM accounting_periods p WHERE p.fiscal_year_id = OLD.id AND p.status = 'closed') THEN
            RAISE EXCEPTION 'A fiscal year that is or was closed, or has a closed period, cannot be deleted';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'open' THEN RAISE EXCEPTION 'A fiscal year starts open'; END IF;
        RETURN NEW;
    END IF;
    IF v_step THEN RETURN NEW; END IF;
    IF NEW.status <> OLD.status THEN
        RAISE EXCEPTION 'A fiscal year is closed with close_fiscal_year and reopened with reopen_fiscal_year';
    ELSIF OLD.status = 'closed' AND to_jsonb(NEW) <> to_jsonb(OLD) THEN
        RAISE EXCEPTION 'A closed fiscal year cannot be changed; reopen it first';
    ELSIF (to_jsonb(NEW) -> 'closed_by', to_jsonb(NEW) -> 'closed_at', to_jsonb(NEW) -> 'times_closed',
           to_jsonb(NEW) -> 'year_end_entry_id', to_jsonb(NEW) -> 'reopened_by', to_jsonb(NEW) -> 'reopened_at',
           to_jsonb(NEW) -> 'reopen_reason')
          IS DISTINCT FROM
          (to_jsonb(OLD) -> 'closed_by', to_jsonb(OLD) -> 'closed_at', to_jsonb(OLD) -> 'times_closed',
           to_jsonb(OLD) -> 'year_end_entry_id', to_jsonb(OLD) -> 'reopened_by', to_jsonb(OLD) -> 'reopened_at',
           to_jsonb(OLD) -> 'reopen_reason') THEN
        RAISE EXCEPTION 'The record of a year''s close and reopening is kept by the year-end steps';
    END IF;
    RETURN NEW;
END $$;

-- Close a fiscal year. Without a year: the earliest open year that has ended.
-- Returns the year, its year-end entry and the year's result (income less expenses).
CREATE OR REPLACE FUNCTION close_fiscal_year(p_fiscal_year_id uuid DEFAULT NULL, p_notes text DEFAULT NULL)
RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE fy fiscal_years; v_entry uuid; v_equity uuid; v_number text; v_income numeric; v_expense numeric; v_open int;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('ledger.close_period', 'close a fiscal year');
    IF p_fiscal_year_id IS NULL THEN
        SELECT * INTO fy FROM fiscal_years
         WHERE church_id = current_church_id() AND status = 'open' AND end_date < church_today()
         ORDER BY start_date LIMIT 1 FOR UPDATE;
    ELSE
        SELECT * INTO fy FROM fiscal_years
         WHERE id = p_fiscal_year_id AND church_id = current_church_id() FOR UPDATE;
    END IF;
    IF fy.id IS NULL THEN RAISE EXCEPTION 'No fiscal year to close'; END IF;
    IF fy.status = 'closed' THEN RAISE EXCEPTION 'Fiscal year % is already closed', fy.name; END IF;
    IF fy.end_date >= church_today() THEN
        RAISE EXCEPTION 'Fiscal year % has not ended yet (it ends on %)', fy.name, fy.end_date;
    END IF;
    IF EXISTS (SELECT 1 FROM fiscal_years WHERE church_id = fy.church_id AND status = 'open'
                  AND start_date < fy.start_date) THEN
        RAISE EXCEPTION 'Close the earlier fiscal year first; years close in order';
    END IF;
    SELECT count(*) INTO v_open FROM accounting_periods WHERE fiscal_year_id = fy.id AND status = 'open';
    IF v_open > 0 THEN
        RAISE EXCEPTION 'Fiscal year % still has % open month(s); close every month before the year', fy.name, v_open;
    END IF;
    SELECT id INTO v_equity FROM ledger_accounts
     WHERE church_id = fy.church_id AND system_tag = 'fund_balance' AND NOT is_header;
    IF v_equity IS NULL THEN RAISE EXCEPTION 'The chart of accounts has no fund balance account (system tag fund_balance)'; END IF;

    -- what each fund earned and spent in the year, per account (debit less credit)
    CREATE TEMP TABLE _year_end ON COMMIT DROP AS
    SELECT l.fund_id, l.account_id, a.account_type, sum(l.debit - l.credit) AS net
    FROM journal_lines l
    JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type IN ('income', 'expense')
    WHERE l.church_id = fy.church_id AND e.entry_date BETWEEN fy.start_date AND fy.end_date
    GROUP BY l.fund_id, l.account_id, a.account_type
    HAVING sum(l.debit - l.credit) <> 0;
    SELECT coalesce(-sum(net) FILTER (WHERE account_type = 'income'), 0),
           coalesce( sum(net) FILTER (WHERE account_type = 'expense'), 0)
      INTO v_income, v_expense FROM _year_end;

    PERFORM set_config('app.year_end', 'on', true);
    IF EXISTS (SELECT 1 FROM _year_end) THEN
        INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description)
        VALUES (fy.church_id, fy.end_date, 'year_end', fy.id,
                'Year end ' || fy.name || ': income and expenses closed to the fund balances')
        RETURNING id INTO v_entry;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, debit, credit, memo)
        SELECT fy.church_id, v_entry, row_number() OVER (ORDER BY x.fund_id, x.ord, x.account_id),
               x.account_id, x.fund_id, greatest(-x.net, 0), greatest(x.net, 0), x.memo
        FROM (SELECT fund_id, account_id, net, 1 AS ord, 'Closed at year end'::text AS memo FROM _year_end
              UNION ALL
              SELECT fund_id, v_equity, -sum(net), 2, 'Result for the year' FROM _year_end
              GROUP BY fund_id HAVING sum(net) <> 0) x;
        UPDATE journal_entries SET status = 'posted' WHERE id = v_entry RETURNING entry_number INTO v_number;
    END IF;
    UPDATE fiscal_years
       SET status = 'closed', closed_by = current_app_user_id(), closed_at = now(),
           close_notes = coalesce(nullif(btrim(p_notes), ''), close_notes), times_closed = times_closed + 1,
           year_end_entry_id = v_entry, reopened_by = NULL, reopened_at = NULL, reopen_reason = NULL
     WHERE id = fy.id;
    PERFORM set_config('app.year_end', 'off', true);
    DROP TABLE _year_end;
    PERFORM ensure_fiscal_year(fy.church_id, fy.end_date + 1);       -- the new year exists
    RETURN jsonb_build_object('fiscal_year_id', fy.id, 'fiscal_year', fy.name, 'status', 'closed',
                              'year_end_entry', v_number, 'income', v_income, 'expenses', v_expense,
                              'result', v_income - v_expense);
END $$;

-- Reopen the latest closed fiscal year: takes the year-end entry back.
CREATE OR REPLACE FUNCTION reopen_fiscal_year(p_fiscal_year_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE fy fiscal_years; e journal_entries; v_rev uuid;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('ledger.close_period', 'reopen a fiscal year');
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for reopening the fiscal year'; END IF;
    SELECT * INTO fy FROM fiscal_years WHERE id = p_fiscal_year_id AND church_id = current_church_id() FOR UPDATE;
    IF fy.id IS NULL THEN RAISE EXCEPTION 'Fiscal year not found'; END IF;
    IF fy.status <> 'closed' THEN RAISE EXCEPTION 'Fiscal year % is not closed', fy.name; END IF;
    IF EXISTS (SELECT 1 FROM fiscal_years WHERE church_id = fy.church_id AND status = 'closed'
                  AND start_date > fy.start_date) THEN
        RAISE EXCEPTION 'Only the latest closed fiscal year can be reopened';
    END IF;
    PERFORM set_config('app.year_end', 'on', true);
    IF fy.year_end_entry_id IS NOT NULL THEN
        SELECT * INTO e FROM journal_entries WHERE id = fy.year_end_entry_id;
        INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description, reverses_entry_id)
        VALUES (fy.church_id, fy.end_date, 'year_end', fy.id,
                'Year end ' || fy.name || ' taken back (' || e.entry_number || '): ' || btrim(p_reason), e.id)
        RETURNING id INTO v_rev;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, debit, credit, memo)
        SELECT church_id, v_rev, line_no, account_id, fund_id, credit, debit, memo
        FROM journal_lines WHERE entry_id = e.id;
        UPDATE journal_entries SET status = 'posted' WHERE id = v_rev;
        UPDATE journal_entries SET reversed_by_entry_id = v_rev WHERE id = e.id;
    END IF;
    UPDATE fiscal_years
       SET status = 'open', year_end_entry_id = NULL,
           reopened_by = current_app_user_id(), reopened_at = now(), reopen_reason = btrim(p_reason)
     WHERE id = fy.id;
    PERFORM set_config('app.year_end', 'off', true);
END $$;

-- Budget against actual leaves the year-end entry out, or every closed year
-- would show nothing earned and nothing spent. Replaces part 5's view.
CREATE OR REPLACE VIEW v_budget_vs_actual WITH (security_invoker = true) AS
SELECT b.church_id, b.id AS budget_id, b.name AS budget_name, fy.name AS fiscal_year,
       bl.account_id, a.code AS account_code, a.name AS account_name, a.account_type,
       bl.fund_id, bl.group_id, bl.amount AS budgeted,
       coalesce((SELECT sum(v.amount) FROM v_ledger v
                 WHERE v.church_id = bl.church_id AND v.account_id = bl.account_id
                   AND v.fund_id = bl.fund_id
                   AND v.group_id IS NOT DISTINCT FROM bl.group_id
                   AND v.source_type <> 'year_end'
                   AND v.entry_date BETWEEN fy.start_date AND fy.end_date), 0) AS actual
FROM budgets b
JOIN fiscal_years fy   ON fy.id = b.fiscal_year_id
JOIN budget_lines bl   ON bl.budget_id = b.id
JOIN ledger_accounts a ON a.id = bl.account_id
WHERE b.status = 'approved';


-- =============================================================================
-- 3. CHURCH SETUP THAT ENDS READY FOR THE FIRST RECEIPT (finding 9)
-- =============================================================================
-- The checklist. For the platform admin (any church), the operator, or a user
-- of the church with 'settings.manage' or 'users.manage'.
CREATE OR REPLACE FUNCTION church_setup_status(p_church_id uuid DEFAULT current_church_id()) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v jsonb; v_missing text[] := '{}'; k text;
BEGIN
    IF current_app_user_id() IS NOT NULL AND NOT is_platform_admin()
       AND NOT (p_church_id = current_church_id()
                AND (has_permission('settings.manage') OR has_permission('users.manage'))) THEN
        RAISE EXCEPTION 'You do not have permission to see this church''s setup';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM churches WHERE id = p_church_id) THEN RAISE EXCEPTION 'Church not found'; END IF;
    v := jsonb_build_object(
        'roles',              EXISTS (SELECT 1 FROM roles WHERE church_id = p_church_id),
        'chart_of_accounts',  EXISTS (SELECT 1 FROM ledger_accounts WHERE church_id = p_church_id),
        'funds',              EXISTS (SELECT 1 FROM funds WHERE church_id = p_church_id),
        'giving_categories',  EXISTS (SELECT 1 FROM giving_categories WHERE church_id = p_church_id),
        'fiscal_year_today',  EXISTS (SELECT 1 FROM accounting_periods WHERE church_id = p_church_id
                                         AND church_today(p_church_id) BETWEEN start_date AND end_date),
        'cash_drawer_with_custodian', EXISTS (SELECT 1 FROM money_accounts WHERE church_id = p_church_id
                                         AND is_active AND kind = 'cash_drawer' AND custodian_user_id IS NOT NULL),
        'safe',               EXISTS (SELECT 1 FROM money_accounts WHERE church_id = p_church_id AND is_active AND kind = 'safe'),
        'administrator',      EXISTS (SELECT 1 FROM church_user_roles cur
                                      JOIN roles r ON r.id = cur.role_id AND r.name = 'Administrator'
                                      JOIN church_users cu ON cu.church_id = cur.church_id AND cu.user_id = cur.user_id AND cu.is_active
                                      JOIN users u ON u.id = cur.user_id AND u.is_active
                                      WHERE cur.church_id = p_church_id),
        'platform_subscription', church_has_service(p_church_id, 'platform'));
    FOR k IN SELECT key FROM jsonb_each(v) WHERE value = 'false'::jsonb ORDER BY key LOOP
        v_missing := v_missing || k;
    END LOOP;
    RETURN v || jsonb_build_object(
        'missing', to_jsonb(v_missing),
        'ready_for_first_receipt', cardinality(v_missing) = 0,
        -- good to have, not needed for the first receipt
        'bank_or_mobile_money_account', EXISTS (SELECT 1 FROM money_accounts WHERE church_id = p_church_id
                                                   AND is_active AND kind IN ('bank', 'mobile_money')),
        'sms_subscription',   church_has_service(p_church_id, 'sms'),
        'money_accounts',     (SELECT count(*) FROM money_accounts WHERE church_id = p_church_id AND is_active));
END $$;

-- One call by the platform admin (or the operator) for a new church. Every
-- step is skipped when it is already done, so it can be run again.
--   p_admin_user_id      an existing, active user: becomes a user of the church
--                        with the Administrator role
--   p_fiscal_year_start  first day of the first fiscal year; default 1 January
--                        of the church's current year. Only used when the
--                        church has no fiscal year yet.
--   p_money_accounts     [{"name": "NBC current", "kind": "bank",
--                          "institution_name": "NBC", "account_number": "0123",
--                          "custodian_user_id": "..."}, ...]
--                        kind: cash_drawer, safe, petty_cash, bank, mobile_money.
--                        Without it, and when the church has no money account,
--                        a 'Main safe' and a 'Cash drawer 1' in the first
--                        Administrator's name are created, which is enough to
--                        issue the first receipt; bank and mobile money
--                        accounts need the church's own details.
-- Returns church_setup_status().
CREATE OR REPLACE FUNCTION onboard_church(p_church_id uuid, p_admin_user_id uuid,
                                          p_fiscal_year_start date DEFAULT NULL,
                                          p_money_accounts jsonb DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_start date; v_fy uuid; i int; m jsonb; v_kind money_account_kind_type; v_ledger uuid; v_role uuid;
BEGIN
    IF current_app_user_id() IS NOT NULL THEN PERFORM require_platform_admin(); END IF;
    IF NOT EXISTS (SELECT 1 FROM churches WHERE id = p_church_id) THEN RAISE EXCEPTION 'Church not found'; END IF;
    IF NOT EXISTS (SELECT 1 FROM users WHERE id = p_admin_user_id AND is_active) THEN
        RAISE EXCEPTION 'The first Administrator must be an existing, active user';
    END IF;

    PERFORM setup_church(p_church_id);

    IF NOT EXISTS (SELECT 1 FROM fiscal_years WHERE church_id = p_church_id) THEN
        v_start := coalesce(p_fiscal_year_start, date_trunc('year', church_today(p_church_id))::date);
        INSERT INTO fiscal_years (church_id, name, start_date, end_date)
        VALUES (p_church_id,
                to_char(v_start, 'YYYY') || CASE WHEN extract(month FROM v_start) <> 1 OR extract(day FROM v_start) <> 1
                                                 THEN '/' || to_char(v_start + interval '1 year' - interval '1 day', 'YY') ELSE '' END,
                v_start, (v_start + interval '1 year' - interval '1 day')::date)
        RETURNING id INTO v_fy;
        FOR i IN 1..12 LOOP
            INSERT INTO accounting_periods (church_id, fiscal_year_id, period_no, start_date, end_date)
            VALUES (p_church_id, v_fy, i, (v_start + (i - 1) * interval '1 month')::date,
                    (v_start + i * interval '1 month' - interval '1 day')::date);
        END LOOP;
    END IF;
    PERFORM ensure_fiscal_year(p_church_id, church_today(p_church_id));   -- a first year in the past is carried forward

    INSERT INTO church_users (church_id, user_id) VALUES (p_church_id, p_admin_user_id)
    ON CONFLICT (church_id, user_id) DO UPDATE SET is_active = true, end_date = NULL;
    SELECT id INTO v_role FROM roles WHERE church_id = p_church_id AND name = 'Administrator';
    INSERT INTO church_user_roles (church_id, user_id, role_id, granted_by)
    VALUES (p_church_id, p_admin_user_id, v_role, current_app_user_id())
    ON CONFLICT DO NOTHING;

    IF p_money_accounts IS NULL AND NOT EXISTS (SELECT 1 FROM money_accounts WHERE church_id = p_church_id) THEN
        p_money_accounts := jsonb_build_array(
            jsonb_build_object('name', 'Main safe', 'kind', 'safe'),
            jsonb_build_object('name', 'Cash drawer 1', 'kind', 'cash_drawer', 'custodian_user_id', p_admin_user_id));
    END IF;
    FOR m IN SELECT * FROM jsonb_array_elements(coalesce(p_money_accounts, '[]'::jsonb)) LOOP
        IF nullif(btrim(m ->> 'name'), '') IS NULL OR m ->> 'kind' IS NULL THEN
            RAISE EXCEPTION 'Each money account needs a name and a kind';
        END IF;
        v_kind := (m ->> 'kind')::money_account_kind_type;
        SELECT id INTO v_ledger FROM ledger_accounts
         WHERE church_id = p_church_id
           AND system_tag = CASE v_kind WHEN 'bank' THEN 'bank' WHEN 'mobile_money' THEN 'mobile_money'
                                        WHEN 'petty_cash' THEN 'petty_cash' ELSE 'cash' END;
        IF (m ->> 'custodian_user_id') IS NOT NULL
           AND NOT EXISTS (SELECT 1 FROM church_users WHERE church_id = p_church_id
                              AND user_id = (m ->> 'custodian_user_id')::uuid AND is_active) THEN
            RAISE EXCEPTION 'The custodian of % is not a user of this church', m ->> 'name';
        END IF;
        INSERT INTO money_accounts (church_id, name, kind, ledger_account_id, institution_name, branch,
                                    account_number, custodian_user_id)
        VALUES (p_church_id, btrim(m ->> 'name'), v_kind, v_ledger, m ->> 'institution_name', m ->> 'branch',
                m ->> 'account_number', (m ->> 'custodian_user_id')::uuid)
        ON CONFLICT (church_id, name) DO NOTHING;
    END LOOP;
    RETURN church_setup_status(p_church_id);
END $$;


-- =============================================================================
-- 4. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION ensure_fiscal_year(uuid, date), ensure_next_fiscal_year(uuid), create_due_fiscal_years(),
    close_fiscal_year(uuid, text), reopen_fiscal_year(uuid, text), church_setup_status(uuid),
    onboard_church(uuid, uuid, date, jsonb) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION ensure_fiscal_year(uuid, date), ensure_next_fiscal_year(uuid), create_due_fiscal_years(),
    close_fiscal_year(uuid, text), reopen_fiscal_year(uuid, text), church_setup_status(uuid),
    onboard_church(uuid, uuid, date, jsonb) TO app_user;
