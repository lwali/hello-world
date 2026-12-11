-- =============================================================================
-- SDA Church Treasury App — Part 36: the reports and the budget screens.
-- Target: PostgreSQL 14+ (tested on 16). Run after 035.
--
-- Written with the Phase 6 screens. Every figure a report shows is worked out
-- here; the screens, the Excel file and the PDF only lay it out.
--
-- 1. THE COLLECTION REPORTS go by Sabbath (report_date), like every church
--    report, and a closed Sabbath never changes: a receipt stays on the
--    Sabbath it was reported, and a void is taken off on the Sabbath the void
--    is reported. v_collection_moves holds exactly that: one row for each
--    receipt line, and one more, below zero, for each line of a voided
--    receipt. The reports built on it add up with v_sabbath_reports and with
--    the Treasurer report.
--      collection_summary(from, to)        per giving category and Sabbath
--      cash_collection_summary(from, to)   cash, mobile money, bank ... per
--                                          Sabbath, and per account received in
--      collection_receipts(from, to)       one line per receipt (the old
--                                          "Daily collection"), with the
--                                          payment reference and the void
--      collection_lines(from, to)          one line per receipt line, with the
--                                          giving category ("Detailed
--                                          collections")
--    The two summaries need 'ledger.view'. The two lists name the givers, so
--    they need 'receipts.view' as well.
--
-- 2. THE TREASURER REPORT IN FULL. treasurer_report (part 31) stays as it is.
--    treasurer_report_details(from, to) adds what the old layout never had:
--    the expenses of the period per expense account and fund, and each
--    remittance to the conference (and a remittance voided in the period).
--
-- 3. STEWARDSHIP. stewardship_report(from, to): per month (the Sabbaths that
--    fall in it) how many people returned tithe, how many did so for the first
--    time, how many who did the month before did not, the tithe and the other
--    giving of named givers; and each giver's tithe per month. Needs
--    'ledger.view' and 'receipts.view'.
--
-- 4. DEPARTMENT TOTALS. department_totals(from, to): each of the church's own
--    funds with its department: held at the start, collected, paid out, other
--    and held at the end. The same figures as the Treasurer report.
--
-- 5. BUDGETS. The tables are part 5's and the guards part 15's. Added here:
--      * budgets.created_by / created_at / copied_from_id;
--      * nobody approves a budget they entered themselves (the guard);
--      * save_budget(id, fiscal year, name, lines, notes): a draft and all
--        its lines in one step. A budget is for the church's own funds, on
--        income and expense accounts. A new budget with the name of an
--        earlier one of the same year is its next version;
--      * approve_budget(id, board vote date, business meeting date, notes):
--        by someone else with 'budgets.approve'. The version that was in
--        force is superseded in the same step;
--      * copy_budget(id [, fiscal year, name]): a new draft with the lines of
--        another budget: the next version, or next year's first draft;
--      * delete_budget(id): a draft only;
--      * v_budgets: the list for the screen;
--      * budget_report(id [, as of]): budget against actual by the actual
--        date (decision 6), per line, with what the year's budget comes to up
--        to that day, and what was earned or spent with no budget line.
-- =============================================================================


-- =============================================================================
-- 1. COLLECTIONS BY SABBATH
-- =============================================================================
CREATE OR REPLACE FUNCTION report_period_check(p_from date, p_to date) RETURNS void
LANGUAGE plpgsql IMMUTABLE AS $$
BEGIN
    IF p_from IS NULL OR p_to IS NULL OR p_to < p_from THEN
        RAISE EXCEPTION 'Give the period of the report, from its first day to its last';
    END IF;
    IF p_to - p_from > 370 THEN RAISE EXCEPTION 'A report covers a year at most'; END IF;
END $$;

CREATE VIEW v_collection_moves WITH (security_invoker = true) AS
SELECT r.church_id, r.id AS receipt_id, rl.id AS receipt_line_id, r.report_date, r.receipt_date AS actual_date,
       false AS is_void, rl.category_id, rl.amount, r.payment_method, r.money_account_id, r.issued_by, r.person_id
FROM receipts r
JOIN receipt_lines rl ON rl.receipt_id = r.id
WHERE r.status <> 'draft'
UNION ALL
SELECT r.church_id, r.id, rl.id, e.report_date, e.entry_date,
       true, rl.category_id, -rl.amount, r.payment_method, r.money_account_id, r.issued_by, r.person_id
FROM receipts r
JOIN journal_entries e ON e.id = r.void_entry_id
JOIN receipt_lines rl ON rl.receipt_id = r.id;

-- The Sabbaths of a period, oldest first
CREATE OR REPLACE FUNCTION report_sabbaths(p_from date, p_to date) RETURNS jsonb
LANGUAGE sql IMMUTABLE AS $$
    SELECT coalesce(jsonb_agg(d::date ORDER BY d), '[]'::jsonb)
    FROM generate_series(next_sabbath(p_from)::timestamp, p_to::timestamp, interval '7 days') d
$$;

CREATE OR REPLACE FUNCTION collection_summary(p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE v jsonb;
BEGIN
    PERFORM require_permission('ledger.view', 'see the collection reports');
    PERFORM report_period_check(p_from, p_to);

    WITH m AS (
        SELECT * FROM v_collection_moves WHERE church_id = current_church_id() AND report_date BETWEEN p_from AND p_to
    ), cat AS (
        SELECT gc.id, gc.code, gc.name, gc.name_local, gc.kind, gc.sort_order,
               coalesce(sum(m.amount) FILTER (WHERE NOT m.is_void), 0) AS received,
               coalesce(-sum(m.amount) FILTER (WHERE m.is_void), 0) AS voided,
               sum(m.amount) AS total,
               count(DISTINCT m.receipt_id) FILTER (WHERE NOT m.is_void) AS receipts,
               (SELECT jsonb_object_agg(s.report_date, s.amount)
                  FROM (SELECT x.report_date, sum(x.amount) AS amount FROM m x
                         WHERE x.category_id = gc.id GROUP BY x.report_date) s) AS by_sabbath
        FROM m JOIN giving_categories gc ON gc.id = m.category_id
        GROUP BY gc.id, gc.code, gc.name, gc.name_local, gc.kind, gc.sort_order
    )
    SELECT jsonb_build_object(
        'from', p_from, 'to', p_to,
        'sabbaths', report_sabbaths(p_from, p_to),
        'closed_through', last_closed_sabbath(),
        'receipts', (SELECT count(DISTINCT receipt_id) FROM m WHERE NOT is_void),
        'voids', (SELECT count(DISTINCT receipt_id) FROM m WHERE is_void),
        'categories', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'category_id', id, 'code', code, 'name', name, 'name_local', name_local, 'kind', kind,
                        'by_sabbath', by_sabbath, 'received', received, 'voided', voided, 'total', total,
                        'receipts', receipts) ORDER BY sort_order, name)
                      FROM cat), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;

CREATE OR REPLACE FUNCTION cash_collection_summary(p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE v jsonb;
BEGIN
    PERFORM require_permission('ledger.view', 'see the collection reports');
    PERFORM report_period_check(p_from, p_to);

    WITH m AS (
        SELECT * FROM v_collection_moves WHERE church_id = current_church_id() AND report_date BETWEEN p_from AND p_to
    ), sab AS (
        SELECT s.report_date, sum(s.amount) AS total, jsonb_object_agg(s.payment_method, s.amount) AS methods
        FROM (SELECT report_date, payment_method, sum(amount) AS amount FROM m GROUP BY 1, 2) s
        GROUP BY s.report_date
    ), acc AS (
        SELECT a.money_account_id, sum(a.amount) AS total, sum(a.receipts) AS receipts,
               jsonb_object_agg(a.payment_method, a.amount) AS methods
        FROM (SELECT money_account_id, payment_method, sum(amount) AS amount,
                     count(DISTINCT receipt_id) FILTER (WHERE NOT is_void) AS receipts
                FROM m GROUP BY 1, 2) a
        GROUP BY a.money_account_id
    )
    SELECT jsonb_build_object(
        'from', p_from, 'to', p_to,
        'closed_through', last_closed_sabbath(),
        'methods', coalesce((SELECT jsonb_agg(x.pm ORDER BY x.pm)
                               FROM (SELECT DISTINCT payment_method AS pm FROM m) x), '[]'::jsonb),
        'sabbaths', coalesce((SELECT jsonb_agg(jsonb_build_object('sabbath', report_date, 'methods', methods, 'total', total)
                                               ORDER BY report_date) FROM sab), '[]'::jsonb),
        'accounts', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'money_account_id', ma.id, 'name', ma.name, 'kind', ma.kind, 'methods', acc.methods,
                        'total', acc.total, 'receipts', acc.receipts)
                      ORDER BY array_position(ARRAY['cash_drawer', 'safe', 'petty_cash', 'bank', 'mobile_money'], ma.kind::text), ma.name)
                    FROM acc JOIN money_accounts ma ON ma.id = acc.money_account_id), '[]'::jsonb),
        'total', coalesce((SELECT sum(amount) FROM m), 0))
      INTO v;
    RETURN v;
END $$;

-- One line per receipt reported in the period. A receipt voided later stays in
-- the list, marked, with the Sabbath its void is reported on.
CREATE OR REPLACE FUNCTION collection_receipts(p_from date, p_to date)
RETURNS TABLE (receipt_id uuid, receipt_number text, receipt_date date, report_date date, issued_at timestamptz,
               payer_type payer_type, person_id uuid, member_number text, giver text,
               payment_method payment_method_type, payment_reference text,
               money_account text, money_account_kind money_account_kind_type,
               total_amount numeric, status receipt_status_type, void_report_date date, void_reason text,
               teller text, notes text)
LANGUAGE plpgsql STABLE AS $$
BEGIN
    PERFORM require_permission('ledger.view', 'see the collection reports');
    PERFORM require_permission('receipts.view', 'see the collection reports');
    PERFORM report_period_check(p_from, p_to);

    RETURN QUERY
    SELECT r.id, r.receipt_number, r.receipt_date, r.report_date, r.issued_at,
           r.payer_type, r.person_id, p.member_number,
           coalesce(nullif(trim(concat_ws(' ', p.first_name, p.middle_name, p.last_name)), ''),
                    r.payer_name, h.name, g.name),
           r.payment_method, r.payment_reference, ma.name, ma.kind,
           r.total_amount, r.status, e.report_date, r.void_reason, u.full_name, r.notes
    FROM receipts r
    JOIN money_accounts ma ON ma.id = r.money_account_id
    LEFT JOIN people p ON p.id = r.person_id
    LEFT JOIN households h ON h.id = r.household_id
    LEFT JOIN groups g ON g.id = r.group_id
    LEFT JOIN users u ON u.id = r.issued_by
    LEFT JOIN journal_entries e ON e.id = r.void_entry_id
    WHERE r.church_id = current_church_id() AND r.status <> 'draft' AND r.report_date BETWEEN p_from AND p_to
    ORDER BY r.report_date, r.receipt_date, r.issued_at, r.receipt_number;
END $$;

-- One line per receipt line: what was given for what
CREATE OR REPLACE FUNCTION collection_lines(p_from date, p_to date)
RETURNS TABLE (receipt_id uuid, receipt_number text, receipt_date date, report_date date,
               payer_type payer_type, member_number text, giver text,
               category_code text, category text, category_local text, amount numeric,
               pledge text, memo text,
               payment_method payment_method_type, payment_reference text, money_account text,
               status receipt_status_type, void_report_date date, teller text)
LANGUAGE plpgsql STABLE AS $$
BEGIN
    PERFORM require_permission('ledger.view', 'see the collection reports');
    PERFORM require_permission('receipts.view', 'see the collection reports');
    PERFORM report_period_check(p_from, p_to);

    RETURN QUERY
    SELECT r.id, r.receipt_number, r.receipt_date, r.report_date,
           r.payer_type, p.member_number,
           coalesce(nullif(trim(concat_ws(' ', p.first_name, p.middle_name, p.last_name)), ''),
                    r.payer_name, h.name, g.name),
           gc.code, gc.name, gc.name_local, rl.amount, pc.name, rl.memo,
           r.payment_method, r.payment_reference, ma.name, r.status, e.report_date, u.full_name
    FROM receipts r
    JOIN receipt_lines rl ON rl.receipt_id = r.id
    JOIN giving_categories gc ON gc.id = rl.category_id
    JOIN money_accounts ma ON ma.id = r.money_account_id
    LEFT JOIN pledges pl ON pl.id = rl.pledge_id
    LEFT JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
    LEFT JOIN people p ON p.id = r.person_id
    LEFT JOIN households h ON h.id = r.household_id
    LEFT JOIN groups g ON g.id = r.group_id
    LEFT JOIN users u ON u.id = r.issued_by
    LEFT JOIN journal_entries e ON e.id = r.void_entry_id
    WHERE r.church_id = current_church_id() AND r.status <> 'draft' AND r.report_date BETWEEN p_from AND p_to
    ORDER BY r.report_date, r.receipt_date, r.issued_at, r.receipt_number, rl.line_no;
END $$;


-- =============================================================================
-- 2. THE TREASURER REPORT IN FULL: expenses and remittances
-- =============================================================================
CREATE OR REPLACE FUNCTION treasurer_report_details(p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); v jsonb;
BEGIN
    PERFORM require_permission('ledger.view', 'see the Treasurer report');
    PERFORM report_period_check(p_from, p_to);

    SELECT jsonb_build_object(
        'from', p_from, 'to', p_to,
        'expenses', coalesce((
            SELECT jsonb_agg(jsonb_build_object(
                       'account_id', x.account_id, 'account_code', x.code, 'account', x.name, 'account_local', x.name_local,
                       'fund_id', x.fund_id, 'fund', x.fund, 'fund_local', x.fund_local, 'fund_class', x.fund_class,
                       'department', x.department, 'amount', x.amount)
                   ORDER BY x.code, x.fund)
            FROM (SELECT a.id AS account_id, a.code, a.name, a.name_local, f.id AS fund_id, f.name AS fund,
                         f.name_local AS fund_local, f.fund_class, g.name AS department,
                         sum(l.debit - l.credit) AS amount
                  FROM journal_lines l
                  JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.source_type <> 'year_end'
                  JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type = 'expense'
                  LEFT JOIN funds f ON f.id = l.fund_id
                  LEFT JOIN groups g ON g.id = f.owner_group_id
                  WHERE l.church_id = c AND e.report_date BETWEEN p_from AND p_to
                  GROUP BY a.id, a.code, a.name, a.name_local, f.id, f.name, f.name_local, f.fund_class, g.name
                  HAVING sum(l.debit - l.credit) <> 0) x), '[]'::jsonb),
        'remittances', coalesce((
            SELECT jsonb_agg(jsonb_build_object(
                       'payment_id', x.payment_id, 'voucher_number', x.voucher_number, 'date', x.entry_date,
                       'sabbath', x.report_date, 'is_void', x.is_void, 'reference', x.reference,
                       'period_start', x.period_start, 'period_end', x.period_end,
                       'amount', x.amount, 'funds', x.funds)
                   ORDER BY x.entry_date, x.voucher_number, x.is_void)
            FROM (SELECT p.id AS payment_id, p.voucher_number, e.entry_date, e.report_date,
                         e.source_type = 'payment_void' AS is_void, coalesce(p.reference, p.cheque_number) AS reference,
                         p.period_start, p.period_end, sum(fl.amount) AS amount,
                         jsonb_object_agg(fl.fund_id, fl.amount) AS funds
                  FROM journal_entries e
                  JOIN payments p ON p.id = e.source_id AND p.kind = 'remittance'
                  JOIN LATERAL (SELECT l.fund_id, sum(l.debit - l.credit) AS amount
                                  FROM journal_lines l
                                  JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
                                 WHERE l.entry_id = e.id AND l.fund_id IS NOT NULL
                                 GROUP BY l.fund_id) fl ON true
                  WHERE e.church_id = c AND e.status = 'posted' AND e.source_type IN ('payment', 'payment_void')
                    AND e.report_date BETWEEN p_from AND p_to
                  GROUP BY p.id, p.voucher_number, e.id, e.entry_date, e.report_date, e.source_type,
                           p.reference, p.cheque_number, p.period_start, p.period_end) x), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 3. STEWARDSHIP
-- =============================================================================
-- A month is the Sabbaths that fall in it. A voided receipt is not counted at
-- all: the report is about people, not about the cash of a Sabbath.
CREATE OR REPLACE FUNCTION stewardship_report(p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); v jsonb;
        m_from date := date_trunc('month', p_from)::date;
        m_to   date := date_trunc('month', p_to)::date;
BEGIN
    PERFORM require_permission('ledger.view', 'see the stewardship report');
    PERFORM require_permission('receipts.view', 'see the stewardship report');
    PERFORM report_period_check(p_from, p_to);

    WITH g AS (   -- named givers, all time up to the end of the period
        SELECT r.person_id, date_trunc('month', r.report_date)::date AS month, r.report_date,
               gc.kind = 'tithe' AS is_tithe, rl.amount
        FROM receipts r
        JOIN receipt_lines rl ON rl.receipt_id = r.id
        JOIN giving_categories gc ON gc.id = rl.category_id
        WHERE r.church_id = c AND r.person_id IS NOT NULL
          AND r.status IN ('issued', 'void_requested') AND r.report_date <= p_to
    ), tm AS (    -- a person's months with tithe
        SELECT person_id, month, sum(amount) AS tithe FROM g WHERE is_tithe GROUP BY 1, 2
    ), first_tithe AS (
        SELECT person_id, min(month) AS month FROM tm GROUP BY 1
    ), months AS (
        SELECT d::date AS month FROM generate_series(m_from::timestamp, m_to::timestamp, interval '1 month') d
    ), in_period AS (
        SELECT * FROM g WHERE report_date BETWEEN p_from AND p_to
    ), per_month AS (
        SELECT mo.month,
               (SELECT count(*) FROM tm WHERE tm.month = mo.month
                   AND EXISTS (SELECT 1 FROM in_period i WHERE i.person_id = tm.person_id AND i.month = mo.month AND i.is_tithe)) AS tithe_payers,
               (SELECT count(*) FROM first_tithe ft WHERE ft.month = mo.month
                   AND EXISTS (SELECT 1 FROM in_period i WHERE i.person_id = ft.person_id AND i.month = mo.month AND i.is_tithe)) AS new_tithe_payers,
               (SELECT count(*) FROM tm prev WHERE prev.month = (mo.month - interval '1 month')::date
                   AND NOT EXISTS (SELECT 1 FROM tm cur WHERE cur.person_id = prev.person_id AND cur.month = mo.month)) AS lapsed_tithe_payers,
               (SELECT coalesce(sum(i.amount), 0) FROM in_period i WHERE i.month = mo.month AND i.is_tithe) AS tithe,
               (SELECT coalesce(sum(i.amount), 0) FROM in_period i WHERE i.month = mo.month AND NOT i.is_tithe) AS other,
               (SELECT count(DISTINCT i.person_id) FROM in_period i WHERE i.month = mo.month) AS givers
        FROM months mo
    ), per_person AS (
        SELECT i.person_id,
               coalesce(sum(i.amount) FILTER (WHERE i.is_tithe), 0) AS tithe,
               coalesce(sum(i.amount) FILTER (WHERE NOT i.is_tithe), 0) AS other,
               count(DISTINCT i.month) FILTER (WHERE i.is_tithe) AS months_with_tithe,
               (SELECT jsonb_object_agg(s.month, s.tithe)
                  FROM (SELECT x.month, sum(x.amount) AS tithe FROM in_period x
                         WHERE x.person_id = i.person_id AND x.is_tithe GROUP BY x.month) s) AS tithe_by_month
        FROM in_period i GROUP BY i.person_id
    )
    SELECT jsonb_build_object(
        'from', p_from, 'to', p_to,
        'months', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'month', month, 'tithe_payers', tithe_payers, 'new_tithe_payers', new_tithe_payers,
                        'lapsed_tithe_payers', lapsed_tithe_payers, 'tithe', tithe, 'other', other, 'givers', givers)
                      ORDER BY month) FROM per_month), '[]'::jsonb),
        'people', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'person_id', p.id, 'member_number', p.member_number,
                        'name', trim(concat_ws(' ', p.first_name, p.middle_name, p.last_name)),
                        'membership_status', p.membership_status,
                        'tithe_by_month', coalesce(pp.tithe_by_month, '{}'::jsonb), 'tithe', pp.tithe, 'other', pp.other,
                        'months_with_tithe', pp.months_with_tithe)
                      ORDER BY p.last_name, p.first_name, p.middle_name)
                    FROM per_person pp JOIN people p ON p.id = pp.person_id), '[]'::jsonb),
        'members', (SELECT count(*) FROM people p WHERE p.church_id = c AND p.is_active AND p.membership_status = 'member'),
        'members_with_tithe', (SELECT count(*) FROM per_person pp JOIN people p ON p.id = pp.person_id
                                WHERE pp.tithe > 0 AND p.is_active AND p.membership_status = 'member'),
        'tithe_payers', (SELECT count(*) FROM per_person WHERE tithe > 0),
        'givers', (SELECT count(*) FROM per_person))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 4. DEPARTMENT TOTALS
-- =============================================================================
CREATE OR REPLACE FUNCTION department_totals(p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE v jsonb;
BEGIN
    PERFORM report_period_check(p_from, p_to);
    -- treasurer_report asks for 'ledger.view'
    SELECT jsonb_build_object(
        'from', p_from, 'to', p_to,
        'funds', coalesce(jsonb_agg((t.f - 'by_sabbath') || jsonb_build_object('department', g.name, 'group_id', g.id)
                                    ORDER BY (g.name IS NULL) DESC, g.name, fu.name), '[]'::jsonb))
      INTO v
    FROM jsonb_array_elements(treasurer_report(p_from, p_to)->'funds') AS t(f)
    JOIN funds fu ON fu.id = (t.f->>'fund_id')::uuid AND fu.fund_class <> 'conference'
    LEFT JOIN groups g ON g.id = fu.owner_group_id;
    RETURN v;
END $$;


-- =============================================================================
-- 5. BUDGETS
-- =============================================================================
ALTER TABLE budgets
    ADD COLUMN created_by     uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    ADD COLUMN created_at     timestamptz NOT NULL DEFAULT now(),
    ADD COLUMN copied_from_id uuid;

-- Part 15's guard, with two things more: who entered a budget is recorded by
-- entering it, and nobody approves a budget they entered themselves.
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
        NEW.created_by := current_app_user_id();  NEW.created_at := now();
        RETURN NEW;
    END IF;
    IF OLD.status = 'draft' AND NEW.status = 'draft' THEN
        PERFORM require_permission('budgets.manage', 'change a budget');
        IF (NEW.approved_by, NEW.approved_at) IS DISTINCT FROM (OLD.approved_by, OLD.approved_at) THEN
            RAISE EXCEPTION 'Who approved a budget is recorded by approving it';
        END IF;
        IF (NEW.created_by, NEW.created_at) IS DISTINCT FROM (OLD.created_by, OLD.created_at) THEN
            RAISE EXCEPTION 'Who entered a budget is recorded by entering it';
        END IF;
        RETURN NEW;
    ELSIF OLD.status = 'draft' AND NEW.status = 'approved' THEN
        PERFORM require_permission('budgets.approve', 'approve a budget');
        IF OLD.created_by IS NOT NULL AND OLD.created_by = current_app_user_id() THEN
            RAISE EXCEPTION 'You entered this budget yourself; someone else approves it';
        END IF;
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

-- A draft and all its lines in one step.
-- p_lines: [{"account_id": ..., "fund_id": ..., "group_id": ... or null, "amount": 1200000, "notes": ...}, ...]
CREATE OR REPLACE FUNCTION save_budget(p_budget_id uuid, p_fiscal_year_id uuid, p_name text, p_lines jsonb,
                                       p_notes text DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE c uuid := current_church_id(); b budgets; fy fiscal_years; v_id uuid; v_name text := nullif(btrim(p_name), '');
        ln record; a ledger_accounts; f funds; v_n integer := 0;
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
        DELETE FROM budget_lines WHERE budget_id = b.id;
        v_id := b.id;
    END IF;

    FOR ln IN SELECT * FROM jsonb_to_recordset(p_lines) AS x(account_id uuid, fund_id uuid, group_id uuid, amount numeric, notes text)
    LOOP
        CONTINUE WHEN ln.amount IS NULL OR ln.amount = 0;
        IF ln.amount < 0 THEN RAISE EXCEPTION 'A budget amount cannot be below zero'; END IF;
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
        VALUES (c, v_id, a.id, f.id, ln.group_id, round(ln.amount, 2), nullif(btrim(ln.notes), ''));
        v_n := v_n + 1;
    END LOOP;
    RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION approve_budget(p_budget_id uuid, p_board_vote_date date DEFAULT NULL,
                                          p_business_vote_date date DEFAULT NULL, p_notes text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE c uuid := current_church_id(); b budgets;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('budgets.approve', 'approve a budget');
    SELECT * INTO b FROM budgets WHERE id = p_budget_id AND church_id = c FOR UPDATE;
    IF b.id IS NULL THEN RAISE EXCEPTION 'Budget not found'; END IF;
    IF b.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft budget can be approved'; END IF;
    IF b.created_by IS NOT NULL AND b.created_by = current_app_user_id() THEN
        RAISE EXCEPTION 'You entered this budget yourself; someone else approves it';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM budget_lines WHERE budget_id = b.id) THEN
        RAISE EXCEPTION 'This budget has no lines yet';
    END IF;
    IF coalesce(p_board_vote_date, p_business_vote_date) > church_today()
       OR greatest(p_board_vote_date, p_business_vote_date) > church_today() THEN
        RAISE EXCEPTION 'The date of a vote cannot be after today';
    END IF;

    -- the version in force until now
    UPDATE budgets SET status = 'superseded'
     WHERE church_id = c AND fiscal_year_id = b.fiscal_year_id AND lower(name) = lower(b.name) AND status = 'approved';

    UPDATE budgets
       SET status = 'approved', board_vote_date = p_board_vote_date, business_vote_date = p_business_vote_date,
           notes = coalesce(nullif(btrim(p_notes), ''), notes)
     WHERE id = b.id;
END $$;

-- A new draft with the lines of another budget: its next version, or (with
-- another fiscal year) the first draft of that year.
CREATE OR REPLACE FUNCTION copy_budget(p_budget_id uuid, p_fiscal_year_id uuid DEFAULT NULL, p_name text DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE c uuid := current_church_id(); b budgets; v_id uuid;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('budgets.manage', 'enter a budget');
    SELECT * INTO b FROM budgets WHERE id = p_budget_id AND church_id = c;
    IF b.id IS NULL THEN RAISE EXCEPTION 'Budget not found'; END IF;

    v_id := save_budget(NULL, coalesce(p_fiscal_year_id, b.fiscal_year_id), coalesce(nullif(btrim(p_name), ''), b.name),
                        coalesce((SELECT jsonb_agg(jsonb_build_object('account_id', l.account_id, 'fund_id', l.fund_id,
                                                                     'group_id', l.group_id, 'amount', l.amount, 'notes', l.notes))
                                    FROM budget_lines l
                                    JOIN ledger_accounts a ON a.id = l.account_id AND a.is_active
                                    JOIN funds f ON f.id = l.fund_id AND f.is_active
                                   WHERE l.budget_id = b.id), '[]'::jsonb),
                        NULL);
    UPDATE budgets SET copied_from_id = b.id WHERE id = v_id;
    RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION delete_budget(p_budget_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE b budgets;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('budgets.manage', 'delete a budget');
    SELECT * INTO b FROM budgets WHERE id = p_budget_id AND church_id = current_church_id();
    IF b.id IS NULL THEN RAISE EXCEPTION 'Budget not found'; END IF;
    IF b.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft budget can be deleted'; END IF;
    DELETE FROM budgets WHERE id = b.id;
END $$;

CREATE VIEW v_budgets WITH (security_invoker = true) AS
SELECT b.church_id, b.id, b.fiscal_year_id, fy.name AS fiscal_year, fy.start_date, fy.end_date, fy.status AS fiscal_year_status,
       b.name, b.version, b.status, b.board_vote_date, b.business_vote_date, b.notes,
       b.created_by, cu.full_name AS created_by_name, b.created_at,
       b.approved_by, au.full_name AS approved_by_name, b.approved_at, b.copied_from_id,
       coalesce(t.lines, 0) AS lines, coalesce(t.income, 0) AS income, coalesce(t.expenses, 0) AS expenses,
       b.version = (SELECT max(x.version) FROM budgets x
                     WHERE x.church_id = b.church_id AND x.fiscal_year_id = b.fiscal_year_id AND lower(x.name) = lower(b.name)) AS is_latest
FROM budgets b
JOIN fiscal_years fy ON fy.id = b.fiscal_year_id
LEFT JOIN users cu ON cu.id = b.created_by
LEFT JOIN users au ON au.id = b.approved_by
LEFT JOIN LATERAL (SELECT count(*) AS lines,
                          sum(l.amount) FILTER (WHERE a.account_type = 'income') AS income,
                          sum(l.amount) FILTER (WHERE a.account_type = 'expense') AS expenses
                     FROM budget_lines l JOIN ledger_accounts a ON a.id = l.account_id
                    WHERE l.budget_id = b.id) t ON true;

-- Budget against actual, by the actual date (decision 6), for any version.
-- A line with no department counts everything on its account and fund that a
-- line with a department does not already count.
CREATE OR REPLACE FUNCTION budget_report(p_budget_id uuid, p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); b budgets; fy fiscal_years; d date; v_share numeric; v jsonb;
BEGIN
    IF NOT (has_permission('budgets.manage') OR has_permission('budgets.approve') OR has_permission('ledger.view')) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see a budget', 'ledger.view'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    SELECT * INTO b FROM budgets WHERE id = p_budget_id AND church_id = c;
    IF b.id IS NULL THEN RAISE EXCEPTION 'Budget not found'; END IF;
    SELECT * INTO fy FROM fiscal_years WHERE id = b.fiscal_year_id;
    d := least(coalesce(p_as_of, church_today()), fy.end_date);
    v_share := CASE WHEN d < fy.start_date THEN 0
                    ELSE (d - fy.start_date + 1)::numeric / (fy.end_date - fy.start_date + 1) END;

    WITH actual AS (
        SELECT l.account_id, l.fund_id, l.group_id,
               sum(CASE WHEN a.account_type = 'expense' THEN l.debit - l.credit ELSE l.credit - l.debit END) AS amount
        FROM journal_lines l
        JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.source_type <> 'year_end'
        JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type IN ('income', 'expense')
        JOIN funds f ON f.id = l.fund_id AND f.fund_class <> 'conference'
        WHERE l.church_id = c AND e.entry_date BETWEEN fy.start_date AND d
        GROUP BY l.account_id, l.fund_id, l.group_id
    ), lines AS (
        SELECT bl.id, bl.account_id, bl.fund_id, bl.group_id, bl.amount AS budgeted, bl.notes,
               coalesce((SELECT sum(x.amount) FROM actual x
                          WHERE x.account_id = bl.account_id AND x.fund_id = bl.fund_id
                            AND CASE WHEN bl.group_id IS NOT NULL THEN x.group_id = bl.group_id
                                     ELSE NOT EXISTS (SELECT 1 FROM budget_lines o
                                                       WHERE o.budget_id = bl.budget_id AND o.account_id = bl.account_id
                                                         AND o.fund_id = bl.fund_id AND o.group_id = x.group_id) END), 0) AS actual
        FROM budget_lines bl WHERE bl.budget_id = b.id
    ), no_line AS (
        SELECT x.account_id, x.fund_id, sum(x.amount) AS actual
        FROM actual x
        WHERE NOT EXISTS (SELECT 1 FROM budget_lines o WHERE o.budget_id = b.id AND o.account_id = x.account_id
                             AND o.fund_id = x.fund_id AND (o.group_id IS NULL OR o.group_id = x.group_id))
        GROUP BY x.account_id, x.fund_id HAVING sum(x.amount) <> 0
    )
    SELECT jsonb_build_object(
        'budget_id', b.id, 'name', b.name, 'version', b.version, 'status', b.status,
        'fiscal_year', fy.name, 'from', fy.start_date, 'to', fy.end_date, 'as_of', d,
        'share_of_year', round(v_share, 4),
        'lines', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'line_id', l.id, 'account_id', a.id, 'account_code', a.code, 'account', a.name, 'account_local', a.name_local,
                        'account_type', a.account_type, 'fund_id', f.id, 'fund', f.name, 'fund_local', f.name_local,
                        'group_id', g.id, 'department', g.name, 'notes', l.notes,
                        'budgeted', l.budgeted, 'budget_to_date', round(l.budgeted * v_share, 2),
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
                    JOIN funds f ON f.id = n.fund_id), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 6. GRANTS
-- =============================================================================
GRANT SELECT ON v_collection_moves, v_budgets TO app_user;
REVOKE EXECUTE ON FUNCTION report_period_check(date, date), report_sabbaths(date, date),
    collection_summary(date, date), cash_collection_summary(date, date), collection_receipts(date, date),
    collection_lines(date, date), treasurer_report_details(date, date), stewardship_report(date, date),
    department_totals(date, date), save_budget(uuid, uuid, text, jsonb, text),
    approve_budget(uuid, date, date, text), copy_budget(uuid, uuid, text), delete_budget(uuid),
    budget_report(uuid, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION report_period_check(date, date), report_sabbaths(date, date),
    collection_summary(date, date), cash_collection_summary(date, date), collection_receipts(date, date),
    collection_lines(date, date), treasurer_report_details(date, date), stewardship_report(date, date),
    department_totals(date, date), save_budget(uuid, uuid, text, jsonb, text),
    approve_budget(uuid, date, date, text), copy_budget(uuid, uuid, text), delete_budget(uuid),
    budget_report(uuid, date) TO app_user;
