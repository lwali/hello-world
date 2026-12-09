-- =============================================================================
-- SDA Church Treasury App — Part 13: Individual (member) giving statement
-- Target: PostgreSQL 14+ (tested on 16). Run after 012.
--
-- One statement, two ways in:
--   my_statement(from, to)                 : the member, in the member app
--   member_statement(person, from, to)     : the treasury office, for any
--                                            person, to print or hand over
--                                            (needs 'receipts.view')
-- Both return the same JSON document, built by one function, so what the
-- member sees and what the office prints can never differ.
--
-- The period goes by Sabbath (receipts.report_date), like every church report
-- (README, "Reports to build"), so a member's statement adds up with the
-- Sabbath reports. A gift on Wednesday 30 December is on the statement that
-- covers Sabbath 2 January. Each line also shows the actual date. Pass
-- p_by_actual_date => true for a statement by the actual date instead
-- (for example a calendar-year statement for tax purposes).
--
-- The statement holds:
--   header       : church, currency, person, member number, period, basis,
--                  when it was produced
--   receipts     : every receipt of the person in the period, oldest first,
--                  with its number, actual and Sabbath date, payment mode and
--                  reference, its lines (category, amount, pledge) and total.
--                  A receipt with a void request still open counts; a voided
--                  one is not on the statement at all
--   by_category  : total per giving category for the period
--   total        : grand total and number of receipts
--   pledges      : the person's pledges that were open during the period:
--                  pledged, paid in the period, paid up to the end of the
--                  period, and outstanding at the end of the period
-- Only the person's own receipts (payer = that person) are on it: not
-- household or group giving, which stays private as decided in part 9.
-- =============================================================================

CREATE OR REPLACE FUNCTION giving_statement(p_church_id uuid, p_person_id uuid, p_from date, p_to date,
                                            p_by_actual_date boolean DEFAULT false)
RETURNS jsonb LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
DECLARE
    c        churches;
    p        people;
    v_doc    jsonb;
BEGIN
    IF p_from IS NULL OR p_to IS NULL OR p_from > p_to THEN
        RAISE EXCEPTION 'Give a period with a start date on or before the end date';
    END IF;
    SELECT * INTO c FROM churches WHERE id = p_church_id;
    SELECT * INTO p FROM people WHERE id = p_person_id AND church_id = p_church_id;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Person % is not in this church', p_person_id; END IF;

    WITH rc AS (
        SELECT r.*, CASE WHEN p_by_actual_date THEN r.receipt_date ELSE r.report_date END AS period_date
        FROM receipts r
        WHERE r.church_id = p_church_id AND r.person_id = p_person_id
          AND r.status IN ('issued', 'void_requested')            -- voided receipts are not on a statement
          AND CASE WHEN p_by_actual_date THEN r.receipt_date ELSE r.report_date END BETWEEN p_from AND p_to
    ),
    counted AS (SELECT * FROM rc),
    lines AS (
        SELECT rl.receipt_id, rl.line_no, gc.code, gc.name, gc.name_local, gc.sort_order, rl.amount,
               rl.pledge_id, pc.name AS pledge_campaign, rl.memo
        FROM counted r
        JOIN receipt_lines rl     ON rl.receipt_id = r.id
        JOIN giving_categories gc ON gc.id = rl.category_id
        LEFT JOIN pledges pl          ON pl.id = rl.pledge_id
        LEFT JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
    )
    SELECT jsonb_build_object(
        'header', jsonb_build_object(
            'church', c.name, 'currency', c.currency_code,
            'person_id', p.id, 'member_number', p.member_number,
            'name', trim(concat_ws(' ', p.title, p.first_name, p.middle_name, p.last_name)),
            'period_from', p_from, 'period_to', p_to,
            'basis', CASE WHEN p_by_actual_date THEN 'actual_date' ELSE 'sabbath' END,
            'produced_at', now()),
        'receipts', coalesce((
            SELECT jsonb_agg(jsonb_build_object(
                       'receipt_number', r.receipt_number, 'receipt_date', r.receipt_date,
                       'sabbath', r.report_date, 'payment_method', r.payment_method,
                       'payment_reference', r.payment_reference, 'total', r.total_amount,
                       'void_pending', r.status = 'void_requested',
                       'lines', (SELECT jsonb_agg(jsonb_build_object(
                                            'category_code', l.code, 'category', l.name,
                                            'category_local', l.name_local, 'amount', l.amount,
                                            'pledge', l.pledge_campaign, 'memo', l.memo) ORDER BY l.line_no)
                                   FROM lines l WHERE l.receipt_id = r.id))
                   ORDER BY r.period_date, r.receipt_date, r.receipt_number)
            FROM counted r), '[]'),
        'by_category', coalesce((
            SELECT jsonb_agg(jsonb_build_object('category_code', x.code, 'category', x.name,
                                                'category_local', x.name_local, 'total', x.total,
                                                'receipts', x.receipts) ORDER BY x.sort_order, x.name)
            FROM (SELECT code, name, name_local, sort_order, sum(amount) AS total,
                         count(DISTINCT receipt_id) AS receipts
                  FROM lines GROUP BY code, name, name_local, sort_order) x), '[]'),
        'total', jsonb_build_object(
            'amount',   (SELECT coalesce(sum(total_amount), 0) FROM counted),
            'receipts', (SELECT count(*) FROM counted)),
        'pledges', coalesce((
            SELECT jsonb_agg(jsonb_build_object(
                       'campaign', pc.name, 'pledged', pl.amount, 'pledge_date', pl.pledge_date,
                       'due_date', pl.due_date, 'status', pl.status,
                       'paid_in_period', pp.in_period, 'paid_to_period_end', pp.to_end,
                       'outstanding_at_period_end', pl.amount - pp.to_end) ORDER BY pl.pledge_date, pc.name)
            FROM pledges pl
            JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
            CROSS JOIN LATERAL (
                SELECT coalesce(sum(rl.amount) FILTER (WHERE x.d BETWEEN p_from AND p_to), 0) AS in_period,
                       coalesce(sum(rl.amount) FILTER (WHERE x.d <= p_to), 0)                AS to_end
                FROM receipt_lines rl
                JOIN receipts r ON r.id = rl.receipt_id AND r.status IN ('issued', 'void_requested')
                CROSS JOIN LATERAL (SELECT CASE WHEN p_by_actual_date THEN r.receipt_date
                                                ELSE r.report_date END AS d) x
                WHERE rl.pledge_id = pl.id) pp
            WHERE pl.church_id = p_church_id AND pl.person_id = p_person_id
              AND pl.pledge_date <= p_to
              AND (pl.status = 'active' OR pp.in_period > 0)), '[]')
    ) INTO v_doc;
    RETURN v_doc;
END $$;

-- The member, in the member app: their own statement
CREATE OR REPLACE FUNCTION my_statement(p_from date, p_to date, p_by_actual_date boolean DEFAULT false)
RETURNS jsonb LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
DECLARE v_me uuid := my_person_id();
BEGIN
    IF v_me IS NULL THEN RAISE EXCEPTION 'You do not have member access in this church'; END IF;
    RETURN giving_statement(current_church_id(), v_me, p_from, p_to, p_by_actual_date);
END $$;

-- The treasury office: any person's statement, to print or hand over
CREATE OR REPLACE FUNCTION member_statement(p_person_id uuid, p_from date, p_to date,
                                            p_by_actual_date boolean DEFAULT false)
RETURNS jsonb LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT has_permission('receipts.view') THEN
        RAISE EXCEPTION 'You do not have permission to see giving statements';
    END IF;
    RETURN giving_statement(current_church_id(), p_person_id, p_from, p_to, p_by_actual_date);
END $$;

REVOKE EXECUTE ON FUNCTION giving_statement(uuid, uuid, date, date, boolean),
    my_statement(date, date, boolean), member_statement(uuid, date, date, boolean) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION my_statement(date, date, boolean) TO member_app;
GRANT EXECUTE ON FUNCTION member_statement(uuid, date, date, boolean) TO app_user;
