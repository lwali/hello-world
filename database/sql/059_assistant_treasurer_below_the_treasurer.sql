-- =============================================================================
-- SDA Church Treasury App — Part 59: the Assistant Treasurer below the Treasurer.
-- Target: PostgreSQL 14+ (tested on 16). Run after 058.
--
-- The Treasurer is above the Assistant Treasurer, so what the Assistant
-- Treasurer prepares or asks for goes up to the Treasurer (or an Elder) to be
-- decided, and the Assistant Treasurer decides nothing.
--
-- 1. No approvals. The role Assistant Treasurer loses
--      receipts.void.approve    a receipt void
--      payments.approve         a payment voucher, its void, a remittance
--      transfers.approve        a transfer between money accounts, a teller's
--                               hand-over, a payer float
--      funds.transfer.approve   a move between funds
--    It keeps asking and preparing (receipts.void.request, payments.create,
--    transfers.create, funds.transfer.request, expenses.request,
--    payroll.manage) and supervising tellers (tellers.supervise: closing a
--    teller's day for them is not an approval).
--
-- 2. No members: 'members.view' goes. Issuing a receipt and keeping pledges
--    find a giver without it, as the teller does since part 53.
--
-- 3. No books and budgets, no setup. 'assets.view' goes. A budget and the chart
--    of accounts were read with 'ledger.view', which also opens the reports and
--    the fund balances, and those stay with the Assistant Treasurer. So reading
--    each gets a permission of its own:
--      * 'budgets.view'  see the budgets and the conference's goals
--                        (budget_report, conference_goals_report);
--      * 'accounts.view' see the chart of accounts on its setup screen.
--    Every role that holds 'ledger.view' today gets both, except the
--    Assistant Treasurer, so nobody else sees a change.
--
-- These are the starting set of the role. A church that wants its Assistant
-- Treasurer to hold one of them again ticks it under Users and roles.
-- =============================================================================

INSERT INTO permissions (code, module, description) VALUES
    ('budgets.view',  'budgets', 'See the budgets and the conference''s goals'),
    ('accounts.view', 'ledger',  'See the chart of accounts')
ON CONFLICT (code) DO NOTHING;

-- Part 48's list with the two reading permissions (the Administrator reads the books).
CREATE OR REPLACE FUNCTION administrator_permissions() RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT ARRAY['users.manage', 'settings.manage', 'notifications.templates', 'audit.view',
                 'members.view', 'members.manage', 'members.portal', 'notifications.manage',
                 'receipts.view', 'ledger.view', 'sms.bulk', 'billing.view', 'assets.view',
                 'giving.setup', 'accounts.manage', 'budgets.view', 'accounts.view']
$$;

-- Part 53's function with the Assistant Treasurer's shorter list, and
-- 'budgets.view' and 'accounts.view' for the Pastor / Elder. (The Treasurer has
-- every permission outside administration and the Auditor every '.view'.)
CREATE OR REPLACE FUNCTION seed_church_roles(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO roles (church_id, name, description, is_system) VALUES
        (p_church_id, 'Administrator',       'Sets up the church, its users and money accounts; records no money', true),
        (p_church_id, 'Treasurer',           'Runs the treasury', true),
        (p_church_id, 'Assistant Treasurer', 'Records giving and prepares payments; the Treasurer approves', true),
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
     OR (r.name = 'Assistant Treasurer' AND p.code IN ('receipts.view', 'receipts.create',
                                                      'receipts.void.request',
                                                      'tellers.supervise', 'receipts.print', 'batches.close',
                                                      'members.chat', 'expenses.request', 'payments.create',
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
                                                      'receipts.void.approve', 'payments.approve',
                                                      'funds.transfer.approve', 'transfers.approve', 'sms.bulk',
                                                      'assets.view', 'payroll.view', 'payroll.approve',
                                                      'budgets.view', 'accounts.view'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;

-- ---------------------------------------------------------------------------
-- Churches that already exist.
-- ---------------------------------------------------------------------------

-- every role that reads the books keeps reading budgets and the chart,
-- except the Assistant Treasurer
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT rp.church_id, rp.role_id, x.code
  FROM role_permissions rp
  JOIN roles r ON r.id = rp.role_id AND r.church_id = rp.church_id
 CROSS JOIN (VALUES ('budgets.view'), ('accounts.view')) AS x(code)
 WHERE rp.permission_code = 'ledger.view'
   AND NOT (r.is_system AND r.name = 'Assistant Treasurer')
ON CONFLICT DO NOTHING;

DELETE FROM role_permissions rp
 USING roles r
 WHERE r.id = rp.role_id AND r.church_id = rp.church_id
   AND r.is_system AND r.name = 'Assistant Treasurer'
   AND rp.permission_code IN ('receipts.void.approve', 'payments.approve', 'transfers.approve',
                              'funds.transfer.approve', 'members.view', 'assets.view');

UPDATE roles SET description = 'Records giving and prepares payments; the Treasurer approves'
 WHERE is_system AND name = 'Assistant Treasurer'
   AND description = 'Records giving, prepares payments, and is a second person on approvals';

-- ---------------------------------------------------------------------------
-- Reading a budget and the conference's goals asks for 'budgets.view' where it
-- asked for 'ledger.view'. Both functions are part 37's, with that one change.
-- ---------------------------------------------------------------------------

CREATE OR REPLACE FUNCTION budget_report(p_budget_id uuid, p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); b budgets; fy fiscal_years; d date; v jsonb;
BEGIN
    IF NOT (has_permission('budgets.manage') OR has_permission('budgets.approve') OR has_permission('budgets.view')) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see a budget', 'budgets.view'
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

CREATE OR REPLACE FUNCTION conference_goals_report(p_fiscal_year_id uuid, p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); fy fiscal_years; d date; v_periods integer; v jsonb;
BEGIN
    IF NOT (has_permission('budgets.manage') OR has_permission('budgets.approve') OR has_permission('budgets.view')) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see the conference''s goals', 'budgets.view'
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
