-- =============================================================================
-- SDA Church Treasury App — Part 37: a budget month by month, the conference's
-- goals for tithe and offerings, and Swahili as a new church's language.
-- Target: PostgreSQL 14+ (tested on 16). Run after 036.
--
-- Asked for when the Phase 6 screens were shown (11 December 2026).
--
-- 1. A BUDGET LINE MONTH BY MONTH. A line of a budget may be typed per month of
--    its fiscal year (budget_line_periods, part 5: one row for each month).
--    Where it is not, the year's figure is split into equal monthly portions
--    (the last month takes the cents that do not divide).
--      * save_budget takes "months": [..] on a line: one amount for each month
--        of the year, in order. The line's amount for the year is then their
--        sum. A line without it is split equally.
--      * copy_budget carries the months to the new draft.
--      * v_budget_line_months: every line with its figure for every month,
--        typed or split.
--      * budget_report now compares month by month: "budget to date" is the
--        budget of the months up to and including the month of the day asked
--        for (before: the share of the year's days), each line carries its
--        months, and "months" gives, per month, the income and the expenses
--        budgeted and what was really earned and spent.
--
-- 2. THE CONFERENCE'S GOALS. The conference gives a church goals for tithe
--    and for offerings. That money is not the church's to spend, so it is not
--    in the budget (part 36); the goals are kept beside it:
--      * conference_goals: one goal for a fiscal year and a fund held for the
--        conference, for the year or month by month (the same rule: where
--        months are not given, equal portions).
--      * save_conference_goals(fiscal year, goals): all the goals of a year in
--        one step; needs 'budgets.manage'. A goal is the conference's word, so
--        there is no approval step; who set it and when is recorded.
--      * conference_goals_report(fiscal year [, as of]): per fund the goal,
--        the goal to date, what was collected (receipts less voids, by the
--        actual date like the budget), what is still to collect, and the same
--        month by month. For 'budgets.manage', 'budgets.approve' or
--        'ledger.view'.
--
-- 3. A NEW CHURCH WORKS IN SWAHILI unless it is given another language:
--    churches.default_language now defaults to 'sw' (the set-up step of part
--    24 already did so). Existing churches keep what they have.
-- =============================================================================


-- =============================================================================
-- 1. A BUDGET LINE MONTH BY MONTH
-- =============================================================================
-- One year's figure in n equal portions; the last takes what does not divide.
CREATE OR REPLACE FUNCTION equal_portion(p_amount numeric, p_parts integer, p_part integer) RETURNS numeric
LANGUAGE sql IMMUTABLE AS $$
    SELECT CASE WHEN p_parts IS NULL OR p_parts < 1 THEN NULL
                WHEN p_part < p_parts THEN round(p_amount / p_parts, 2)
                ELSE p_amount - round(p_amount / p_parts, 2) * (p_parts - 1) END
$$;

CREATE VIEW v_budget_line_months WITH (security_invoker = true) AS
SELECT bl.church_id, bl.budget_id, bl.id AS budget_line_id, ap.period_no, ap.start_date, ap.end_date,
       coalesce(blp.amount,
                CASE WHEN typed.n > 0 THEN 0
                     ELSE equal_portion(bl.amount, n.periods::int, ap.period_no::int) END) AS amount,
       typed.n > 0 AS is_typed
FROM budget_lines bl
JOIN budgets b ON b.id = bl.budget_id
JOIN accounting_periods ap ON ap.fiscal_year_id = b.fiscal_year_id
CROSS JOIN LATERAL (SELECT count(*) AS periods FROM accounting_periods x WHERE x.fiscal_year_id = b.fiscal_year_id) n
CROSS JOIN LATERAL (SELECT count(*) AS n FROM budget_line_periods x WHERE x.budget_line_id = bl.id) typed
LEFT JOIN budget_line_periods blp ON blp.budget_line_id = bl.id AND blp.period_no = ap.period_no;

-- Reads "months" off one line or goal: NULL when it is not given, else one
-- amount for each month of the year.
CREATE OR REPLACE FUNCTION months_given(p_months jsonb, p_periods integer) RETURNS numeric[]
LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE v numeric[];
BEGIN
    IF p_months IS NULL OR jsonb_typeof(p_months) = 'null' THEN RETURN NULL; END IF;
    IF jsonb_typeof(p_months) <> 'array' THEN RAISE EXCEPTION 'Give the months as one amount for each month of the year'; END IF;
    IF NOT EXISTS (SELECT 1 FROM jsonb_array_elements(p_months) e
                    WHERE jsonb_typeof(e) <> 'null' AND nullif(btrim(e #>> '{}'), '') IS NOT NULL) THEN
        RETURN NULL;                                             -- every month left empty: not month by month
    END IF;
    IF jsonb_array_length(p_months) <> p_periods THEN
        RAISE EXCEPTION 'Give one amount for each of the % months of the year', p_periods;
    END IF;
    SELECT array_agg(coalesce(nullif(btrim(e #>> '{}'), '')::numeric, 0) ORDER BY i) INTO v
      FROM jsonb_array_elements(p_months) WITH ORDINALITY AS t(e, i);
    IF EXISTS (SELECT 1 FROM unnest(v) x WHERE x < 0) THEN RAISE EXCEPTION 'A month''s amount cannot be below zero'; END IF;
    RETURN (SELECT array_agg(round(x, 2) ORDER BY i) FROM unnest(v) WITH ORDINALITY AS u(x, i));
END $$;

-- Part 36's step, with "months" on a line.
-- p_lines: [{"account_id": ..., "fund_id": ..., "group_id": ... or null, "amount": 1200000, "notes": ...,
--            "months": [100000, 100000, ...] (optional: one amount for each month; the amount is then their sum)}, ...]
CREATE OR REPLACE FUNCTION save_budget(p_budget_id uuid, p_fiscal_year_id uuid, p_name text, p_lines jsonb,
                                       p_notes text DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE c uuid := current_church_id(); b budgets; fy fiscal_years; v_id uuid; v_name text := nullif(btrim(p_name), '');
        ln record; a ledger_accounts; f funds; v_fy uuid; v_periods integer; v_months numeric[]; v_amount numeric; v_line uuid;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('budgets.manage', 'enter a budget');
    IF v_name IS NULL THEN RAISE EXCEPTION 'Give the budget a name'; END IF;
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' THEN RAISE EXCEPTION 'Give the lines of the budget'; END IF;

    IF p_budget_id IS NULL THEN
        SELECT * INTO fy FROM fiscal_years WHERE id = p_fiscal_year_id AND church_id = c;
        IF fy.id IS NULL THEN RAISE EXCEPTION 'Choose the fiscal year of the budget'; END IF;
        IF fy.status = 'closed' THEN RAISE EXCEPTION 'Fiscal year % is closed; a budget cannot be entered for it', fy.name; END IF;
        IF EXISTS (SELECT 1 FROM budgets WHERE church_id = c AND fiscal_year_id = fy.id AND lower(name) = lower(v_name) AND status = 'draft') THEN
            RAISE EXCEPTION 'There is already a draft of % for %; change that one', v_name, fy.name;
        END IF;
        INSERT INTO budgets (church_id, fiscal_year_id, name, version, notes)
        VALUES (c, fy.id, coalesce((SELECT name FROM budgets WHERE church_id = c AND fiscal_year_id = fy.id AND lower(name) = lower(v_name) LIMIT 1), v_name),
                coalesce((SELECT max(version) FROM budgets WHERE church_id = c AND fiscal_year_id = fy.id AND lower(name) = lower(v_name)), 0) + 1,
                nullif(btrim(p_notes), ''))
        RETURNING id INTO v_id;
        v_fy := fy.id;
    ELSE
        SELECT * INTO b FROM budgets WHERE id = p_budget_id AND church_id = c FOR UPDATE;
        IF b.id IS NULL THEN RAISE EXCEPTION 'Budget not found'; END IF;
        IF b.status <> 'draft' THEN
            RAISE EXCEPTION 'Budget % is % and cannot be changed; enter a new version instead', b.name, b.status;
        END IF;
        IF lower(v_name) <> lower(b.name) AND EXISTS (SELECT 1 FROM budgets WHERE church_id = c AND fiscal_year_id = b.fiscal_year_id
                                                        AND lower(name) = lower(v_name) AND id <> b.id) THEN
            RAISE EXCEPTION 'Another budget of the year is already called %', v_name;
        END IF;
        UPDATE budgets SET name = v_name, notes = nullif(btrim(p_notes), '') WHERE id = b.id;
        DELETE FROM budget_lines WHERE budget_id = b.id;          -- their months go with them
        v_id := b.id;
        v_fy := b.fiscal_year_id;
    END IF;
    SELECT count(*) INTO v_periods FROM accounting_periods WHERE fiscal_year_id = v_fy;

    FOR ln IN SELECT * FROM jsonb_to_recordset(p_lines) AS x(account_id uuid, fund_id uuid, group_id uuid, amount numeric, notes text, months jsonb)
    LOOP
        v_months := months_given(ln.months, v_periods);
        v_amount := CASE WHEN v_months IS NULL THEN ln.amount ELSE (SELECT sum(x) FROM unnest(v_months) x) END;
        CONTINUE WHEN v_amount IS NULL OR v_amount = 0;
        IF v_amount < 0 THEN RAISE EXCEPTION 'A budget amount cannot be below zero'; END IF;
        SELECT * INTO a FROM ledger_accounts WHERE id = ln.account_id AND church_id = c;
        IF a.id IS NULL OR a.account_type NOT IN ('income', 'expense') OR a.is_header OR NOT a.is_active THEN
            RAISE EXCEPTION 'A budget line is for an income or expense account that is in use';
        END IF;
        SELECT * INTO f FROM funds WHERE id = ln.fund_id AND church_id = c;
        IF f.id IS NULL OR NOT f.is_active THEN RAISE EXCEPTION 'Choose a fund that is in use for each budget line'; END IF;
        IF f.fund_class = 'conference' THEN
            RAISE EXCEPTION 'A budget is for the church''s own funds; % is held for the conference', f.name;
        END IF;
        IF ln.group_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM groups WHERE id = ln.group_id AND church_id = c) THEN
            RAISE EXCEPTION 'The department of a budget line was not found';
        END IF;
        IF EXISTS (SELECT 1 FROM budget_lines WHERE budget_id = v_id AND account_id = a.id AND fund_id = f.id
                      AND group_id IS NOT DISTINCT FROM ln.group_id) THEN
            RAISE EXCEPTION '% in % is in the budget twice; keep one line', a.name, f.name;
        END IF;
        INSERT INTO budget_lines (church_id, budget_id, account_id, fund_id, group_id, amount, notes)
        VALUES (c, v_id, a.id, f.id, ln.group_id, round(v_amount, 2), nullif(btrim(ln.notes), ''))
        RETURNING id INTO v_line;
        IF v_months IS NOT NULL THEN
            INSERT INTO budget_line_periods (church_id, budget_line_id, period_no, amount)
            SELECT c, v_line, i, x FROM unnest(v_months) WITH ORDINALITY AS u(x, i);
        END IF;
    END LOOP;
    RETURN v_id;
END $$;

-- Part 36's step; the months go to the new draft with the lines. A copy to a
-- year with another number of months keeps the year's figures only.
CREATE OR REPLACE FUNCTION copy_budget(p_budget_id uuid, p_fiscal_year_id uuid DEFAULT NULL, p_name text DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE c uuid := current_church_id(); b budgets; v_id uuid; v_fy uuid; v_same boolean;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('budgets.manage', 'enter a budget');
    SELECT * INTO b FROM budgets WHERE id = p_budget_id AND church_id = c;
    IF b.id IS NULL THEN RAISE EXCEPTION 'Budget not found'; END IF;
    v_fy := coalesce(p_fiscal_year_id, b.fiscal_year_id);
    v_same := (SELECT count(*) FROM accounting_periods WHERE fiscal_year_id = v_fy)
            = (SELECT count(*) FROM accounting_periods WHERE fiscal_year_id = b.fiscal_year_id);

    v_id := save_budget(NULL, v_fy, coalesce(nullif(btrim(p_name), ''), b.name),
                        coalesce((SELECT jsonb_agg(jsonb_build_object(
                                             'account_id', l.account_id, 'fund_id', l.fund_id, 'group_id', l.group_id,
                                             'amount', l.amount, 'notes', l.notes,
                                             'months', CASE WHEN v_same THEN (SELECT jsonb_agg(p.amount ORDER BY p.period_no)
                                                                                FROM budget_line_periods p WHERE p.budget_line_id = l.id) END))
                                    FROM budget_lines l
                                    JOIN ledger_accounts a ON a.id = l.account_id AND a.is_active
                                    JOIN funds f ON f.id = l.fund_id AND f.is_active
                                   WHERE l.budget_id = b.id), '[]'::jsonb),
                        NULL);
    UPDATE budgets SET copied_from_id = b.id WHERE id = v_id;
    RETURN v_id;
END $$;

-- Budget against actual, month by month. Replaces part 36's function: "budget
-- to date" is now the budget of the months up to and including the month of
-- the day asked for.
CREATE OR REPLACE FUNCTION budget_report(p_budget_id uuid, p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); b budgets; fy fiscal_years; d date; v jsonb;
BEGIN
    IF NOT (has_permission('budgets.manage') OR has_permission('budgets.approve') OR has_permission('ledger.view')) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see a budget', 'ledger.view'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    SELECT * INTO b FROM budgets WHERE id = p_budget_id AND church_id = c;
    IF b.id IS NULL THEN RAISE EXCEPTION 'Budget not found'; END IF;
    SELECT * INTO fy FROM fiscal_years WHERE id = b.fiscal_year_id;
    d := least(coalesce(p_as_of, church_today()), fy.end_date);

    WITH entries AS (
        SELECT l.account_id, l.fund_id, l.group_id, a.account_type, e.entry_date,
               CASE WHEN a.account_type = 'expense' THEN l.debit - l.credit ELSE l.credit - l.debit END AS amount
        FROM journal_lines l
        JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.source_type <> 'year_end'
        JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type IN ('income', 'expense')
        JOIN funds f ON f.id = l.fund_id AND f.fund_class <> 'conference'
        WHERE l.church_id = c AND e.entry_date BETWEEN fy.start_date AND d
    ), actual AS (
        SELECT account_id, fund_id, group_id, sum(amount) AS amount FROM entries GROUP BY 1, 2, 3
    ), lines AS (
        SELECT bl.id, bl.account_id, bl.fund_id, bl.group_id, bl.amount AS budgeted, bl.notes,
               coalesce((SELECT sum(x.amount) FROM actual x
                          WHERE x.account_id = bl.account_id AND x.fund_id = bl.fund_id
                            AND CASE WHEN bl.group_id IS NOT NULL THEN x.group_id = bl.group_id
                                     ELSE NOT EXISTS (SELECT 1 FROM budget_lines o
                                                       WHERE o.budget_id = bl.budget_id AND o.account_id = bl.account_id
                                                         AND o.fund_id = bl.fund_id AND o.group_id = x.group_id) END), 0) AS actual,
               (SELECT coalesce(sum(m.amount) FILTER (WHERE m.start_date <= d), 0) FROM v_budget_line_months m WHERE m.budget_line_id = bl.id) AS to_date,
               (SELECT jsonb_agg(m.amount ORDER BY m.period_no) FROM v_budget_line_months m WHERE m.budget_line_id = bl.id) AS months,
               EXISTS (SELECT 1 FROM budget_line_periods p WHERE p.budget_line_id = bl.id) AS by_month
        FROM budget_lines bl WHERE bl.budget_id = b.id
    ), no_line AS (
        SELECT x.account_id, x.fund_id, sum(x.amount) AS actual
        FROM actual x
        WHERE NOT EXISTS (SELECT 1 FROM budget_lines o WHERE o.budget_id = b.id AND o.account_id = x.account_id
                             AND o.fund_id = x.fund_id AND (o.group_id IS NULL OR o.group_id = x.group_id))
        GROUP BY x.account_id, x.fund_id HAVING sum(x.amount) <> 0
    ), months AS (
        SELECT ap.period_no, ap.start_date, ap.end_date, ap.start_date <= d AS reached,
               coalesce((SELECT sum(m.amount) FROM v_budget_line_months m JOIN budget_lines bl ON bl.id = m.budget_line_id
                           JOIN ledger_accounts a ON a.id = bl.account_id AND a.account_type = 'income'
                          WHERE m.budget_id = b.id AND m.period_no = ap.period_no), 0) AS income_budget,
               coalesce((SELECT sum(m.amount) FROM v_budget_line_months m JOIN budget_lines bl ON bl.id = m.budget_line_id
                           JOIN ledger_accounts a ON a.id = bl.account_id AND a.account_type = 'expense'
                          WHERE m.budget_id = b.id AND m.period_no = ap.period_no), 0) AS expense_budget,
               (SELECT coalesce(sum(x.amount), 0) FROM entries x
                 WHERE x.account_type = 'income' AND x.entry_date BETWEEN ap.start_date AND ap.end_date) AS income_actual,
               (SELECT coalesce(sum(x.amount), 0) FROM entries x
                 WHERE x.account_type = 'expense' AND x.entry_date BETWEEN ap.start_date AND ap.end_date) AS expense_actual
        FROM accounting_periods ap WHERE ap.fiscal_year_id = fy.id
    )
    SELECT jsonb_build_object(
        'budget_id', b.id, 'name', b.name, 'version', b.version, 'status', b.status,
        'fiscal_year', fy.name, 'from', fy.start_date, 'to', fy.end_date, 'as_of', d,
        'lines', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'line_id', l.id, 'account_id', a.id, 'account_code', a.code, 'account', a.name, 'account_local', a.name_local,
                        'account_type', a.account_type, 'fund_id', f.id, 'fund', f.name, 'fund_local', f.name_local,
                        'group_id', g.id, 'department', g.name, 'notes', l.notes,
                        'budgeted', l.budgeted, 'budget_to_date', l.to_date, 'by_month', l.by_month, 'months', l.months,
                        'actual', l.actual, 'left', l.budgeted - l.actual,
                        'percent', CASE WHEN l.budgeted > 0 THEN round(l.actual * 100 / l.budgeted, 1) END)
                      ORDER BY a.account_type, a.code, f.name, g.name NULLS FIRST)
                    FROM lines l
                    JOIN ledger_accounts a ON a.id = l.account_id
                    JOIN funds f ON f.id = l.fund_id
                    LEFT JOIN groups g ON g.id = l.group_id), '[]'::jsonb),
        'no_line', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'account_id', a.id, 'account_code', a.code, 'account', a.name, 'account_local', a.name_local,
                        'account_type', a.account_type, 'fund_id', f.id, 'fund', f.name, 'fund_local', f.name_local,
                        'actual', n.actual)
                      ORDER BY a.account_type, a.code, f.name)
                    FROM no_line n
                    JOIN ledger_accounts a ON a.id = n.account_id
                    JOIN funds f ON f.id = n.fund_id), '[]'::jsonb),
        'months', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'period_no', period_no, 'start', start_date, 'end', end_date, 'reached', reached,
                        'income_budget', income_budget, 'income_actual', CASE WHEN reached THEN income_actual END,
                        'expense_budget', expense_budget, 'expense_actual', CASE WHEN reached THEN expense_actual END)
                      ORDER BY period_no) FROM months), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 2. THE CONFERENCE'S GOALS FOR TITHE AND OFFERINGS
-- =============================================================================
CREATE TABLE conference_goals (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL REFERENCES churches(id),
    fiscal_year_id  uuid NOT NULL,
    fund_id         uuid NOT NULL,                  -- a fund held for the conference: tithe, conference offerings ...
    amount          numeric(14,2) NOT NULL CHECK (amount > 0),     -- the goal for the year
    months          numeric(14,2)[],                -- one amount for each month, where the goal is given month by month
    notes           text,
    set_by          uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    set_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, fiscal_year_id, fund_id),
    FOREIGN KEY (church_id, fiscal_year_id) REFERENCES fiscal_years (church_id, id),
    FOREIGN KEY (church_id, fund_id)        REFERENCES funds (church_id, id)
);
ALTER TABLE conference_goals ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON conference_goals
    USING (church_id = current_church_id())
    WITH CHECK (church_id = current_church_id());
CREATE TRIGGER trg_conference_goals_guard BEFORE INSERT OR UPDATE OR DELETE ON conference_goals
    FOR EACH ROW EXECUTE FUNCTION permission_guard('budgets.manage', 'set the conference''s goals');
SELECT enable_audit('conference_goals');

-- All the goals of a year in one step.
-- p_goals: [{"fund_id": ..., "amount": 24000000, "notes": ..., "months": [..] (optional)}, ...]
-- A fund left out, or given no amount, has no goal.
CREATE OR REPLACE FUNCTION save_conference_goals(p_fiscal_year_id uuid, p_goals jsonb) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE c uuid := current_church_id(); fy fiscal_years; g record; f funds; v_periods integer; v_months numeric[]; v_amount numeric; v_n integer := 0;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('budgets.manage', 'set the conference''s goals');
    SELECT * INTO fy FROM fiscal_years WHERE id = p_fiscal_year_id AND church_id = c;
    IF fy.id IS NULL THEN RAISE EXCEPTION 'Choose the fiscal year of the goals'; END IF;
    IF fy.status = 'closed' THEN RAISE EXCEPTION 'Fiscal year % is closed; its goals cannot be changed', fy.name; END IF;
    IF p_goals IS NULL OR jsonb_typeof(p_goals) <> 'array' THEN RAISE EXCEPTION 'Give the goals of the year'; END IF;
    SELECT count(*) INTO v_periods FROM accounting_periods WHERE fiscal_year_id = fy.id;

    DELETE FROM conference_goals WHERE church_id = c AND fiscal_year_id = fy.id;
    FOR g IN SELECT * FROM jsonb_to_recordset(p_goals) AS x(fund_id uuid, amount numeric, notes text, months jsonb)
    LOOP
        v_months := months_given(g.months, v_periods);
        v_amount := CASE WHEN v_months IS NULL THEN g.amount ELSE (SELECT sum(x) FROM unnest(v_months) x) END;
        CONTINUE WHEN v_amount IS NULL OR v_amount = 0;
        IF v_amount < 0 THEN RAISE EXCEPTION 'A goal cannot be below zero'; END IF;
        SELECT * INTO f FROM funds WHERE id = g.fund_id AND church_id = c;
        IF f.id IS NULL THEN RAISE EXCEPTION 'The fund of a goal was not found'; END IF;
        IF f.fund_class <> 'conference' THEN
            RAISE EXCEPTION 'A goal of the conference is for money held for the conference; % is the church''s own and belongs in the budget', f.name;
        END IF;
        IF EXISTS (SELECT 1 FROM conference_goals WHERE church_id = c AND fiscal_year_id = fy.id AND fund_id = f.id) THEN
            RAISE EXCEPTION '% has two goals; keep one', f.name;
        END IF;
        INSERT INTO conference_goals (church_id, fiscal_year_id, fund_id, amount, months, notes)
        VALUES (c, fy.id, f.id, round(v_amount, 2), v_months, nullif(btrim(g.notes), ''));
        v_n := v_n + 1;
    END LOOP;
    RETURN v_n;
END $$;

-- The goals beside what was collected, by the actual date, for the year up to a day.
CREATE OR REPLACE FUNCTION conference_goals_report(p_fiscal_year_id uuid, p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); fy fiscal_years; d date; v_periods integer; v jsonb;
BEGIN
    IF NOT (has_permission('budgets.manage') OR has_permission('budgets.approve') OR has_permission('ledger.view')) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see the conference''s goals', 'ledger.view'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    SELECT * INTO fy FROM fiscal_years WHERE id = p_fiscal_year_id AND church_id = c;
    IF fy.id IS NULL THEN RAISE EXCEPTION 'Choose the fiscal year of the goals'; END IF;
    d := least(coalesce(p_as_of, church_today()), fy.end_date);
    SELECT count(*) INTO v_periods FROM accounting_periods WHERE fiscal_year_id = fy.id;

    WITH collected AS (      -- receipts less voids, on the day they were posted
        SELECT l.fund_id, e.entry_date, sum(l.credit - l.debit) AS amount
        FROM journal_lines l
        JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.source_type IN ('receipt', 'receipt_void')
        JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
        JOIN funds f ON f.id = l.fund_id AND f.fund_class = 'conference'
        WHERE l.church_id = c AND e.entry_date BETWEEN fy.start_date AND d
        GROUP BY l.fund_id, e.entry_date
    ), per_fund AS (
        SELECT f.id, f.code, f.name, f.name_local, g.id AS goal_id, g.amount AS goal, g.notes, g.months IS NOT NULL AS by_month,
               u.full_name AS set_by_name, g.set_at,
               coalesce((SELECT sum(x.amount) FROM collected x WHERE x.fund_id = f.id), 0) AS collected,
               (SELECT jsonb_agg(jsonb_build_object(
                           'period_no', ap.period_no, 'start', ap.start_date, 'reached', ap.start_date <= d,
                           'goal', CASE WHEN g.id IS NULL THEN NULL
                                        ELSE coalesce(g.months[ap.period_no], equal_portion(g.amount, v_periods, ap.period_no::int)) END,
                           'collected', CASE WHEN ap.start_date <= d THEN
                                             coalesce((SELECT sum(x.amount) FROM collected x
                                                        WHERE x.fund_id = f.id AND x.entry_date BETWEEN ap.start_date AND ap.end_date), 0) END)
                         ORDER BY ap.period_no)
                  FROM accounting_periods ap WHERE ap.fiscal_year_id = fy.id) AS months
        FROM funds f
        LEFT JOIN conference_goals g ON g.fund_id = f.id AND g.fiscal_year_id = fy.id
        LEFT JOIN users u ON u.id = g.set_by
        WHERE f.church_id = c AND f.fund_class = 'conference' AND (f.is_active OR g.id IS NOT NULL)
    )
    SELECT jsonb_build_object(
        'fiscal_year_id', fy.id, 'fiscal_year', fy.name, 'from', fy.start_date, 'to', fy.end_date, 'as_of', d,
        'closed', fy.status = 'closed',
        'funds', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'fund_id', id, 'code', code, 'name', name, 'name_local', name_local,
                        'goal', goal, 'by_month', by_month, 'notes', notes, 'set_by_name', set_by_name, 'set_at', set_at,
                        'goal_to_date', (SELECT sum((m ->> 'goal')::numeric) FROM jsonb_array_elements(months) m WHERE (m ->> 'reached')::boolean),
                        'collected', collected, 'left', goal - collected,
                        'percent', CASE WHEN goal > 0 THEN round(collected * 100 / goal, 1) END,
                        'months', months)
                      ORDER BY name) FROM per_fund), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 3. A NEW CHURCH WORKS IN SWAHILI
-- =============================================================================
ALTER TABLE churches ALTER COLUMN default_language SET DEFAULT 'sw';


-- =============================================================================
-- 4. GRANTS
-- =============================================================================
GRANT SELECT ON v_budget_line_months TO app_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON conference_goals TO app_user;
REVOKE EXECUTE ON FUNCTION equal_portion(numeric, integer, integer), months_given(jsonb, integer),
    save_conference_goals(uuid, jsonb), conference_goals_report(uuid, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION equal_portion(numeric, integer, integer), months_given(jsonb, integer),
    save_conference_goals(uuid, jsonb), conference_goals_report(uuid, date) TO app_user;
