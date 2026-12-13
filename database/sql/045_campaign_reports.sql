-- =============================================================================
-- SDA Church Treasury App — Part 45: campaign reporting.
-- Target: PostgreSQL 14+ (tested on 16). Run after 044.
--
-- Part 4 made pledge campaigns and pledges (a building project, Ingathering,
-- a special project), and the Pledges screen shows a campaign's pledges. What
-- was missing is the report a church board asks for: how far a campaign has
-- come against its goal. This part adds it. No table changes and nothing is
-- posted: every figure is read from the campaigns, the pledges and the
-- receipts that are already there.
--
-- 1. WHAT COUNTS AS RECEIVED FOR A CAMPAIGN.
--      * a receipt line that names one of the campaign's pledges, whenever it
--        was given ("on pledges");
--      * a receipt line under the campaign's giving, with no pledge named,
--        received from the campaign's start date to its end date ("without a
--        pledge"). A campaign with no end date takes them to the day asked.
--    Only issued receipts count; a voided receipt is left out. Dates are the
--    day a gift was received (the receipt's date), not the Sabbath it is
--    reported on, so a gift shows in the campaign the day it is receipted.
--    Two campaigns that share one giving and overlap in time would both count
--    the giving without a pledge: give a campaign its own giving to keep them
--    apart.
--
-- 2. WHO.
--      * 'ledger.view' or 'pledges.manage' reads the totals;
--      * names (the pledgers, and those who gave without a pledge) are given
--        only to a user with 'receipts.view' or 'pledges.manage', who sees
--        them on the Receipts and Pledges screens already. Anyone else gets
--        the totals and the counts, and no list of people.
--
-- 3. FOR THE SCREENS.
--      campaign_gifts(campaign [, as of])    the receipt lines that count
--      campaigns_overview([as of])           every campaign on one line: goal,
--                                            pledged, received, still expected
--      campaign_report(campaign [, as of])   one campaign: the totals, month by
--                                            month, each pledge with what was
--                                            given against it, and the giving
--                                            without a pledge by giver
--    A pledge counts from its pledge date. A withdrawn pledge is left out of
--    what is pledged; what was given against it stays in what was received.
--    "Still expected" is what is left on pledges not yet paid in full.
--    "Overdue" is a pledge with a date to be completed by that has passed.
-- =============================================================================


-- =============================================================================
-- 1. WHO MAY READ
-- =============================================================================
CREATE OR REPLACE FUNCTION require_campaign_reports() RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT (has_permission('ledger.view') OR has_permission('pledges.manage')) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see the campaign reports', 'ledger.view'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
END $$;

CREATE OR REPLACE FUNCTION campaign_names_allowed() RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT has_permission('receipts.view') OR has_permission('pledges.manage')
$$;


-- =============================================================================
-- 2. THE RECEIPT LINES THAT COUNT FOR A CAMPAIGN
-- =============================================================================
CREATE OR REPLACE FUNCTION campaign_gifts(p_campaign_id uuid, p_as_of date DEFAULT NULL)
RETURNS TABLE (
    receipt_id uuid, gift_date date, pledge_id uuid, amount numeric,
    person_id uuid, household_id uuid, payer_group_id uuid
)
LANGUAGE sql STABLE AS $$
    SELECT r.id, r.receipt_date, rl.pledge_id, rl.amount, r.person_id, r.household_id, r.group_id
    FROM pledge_campaigns c
    JOIN receipts r ON r.church_id = c.church_id
    JOIN receipt_lines rl ON rl.receipt_id = r.id
    WHERE c.id = p_campaign_id AND c.church_id = current_church_id()
      AND (has_permission('ledger.view') OR has_permission('pledges.manage'))
      AND r.status IN ('issued', 'void_requested')
      AND r.receipt_date <= coalesce(p_as_of, church_today())
      AND (   rl.pledge_id IN (SELECT p.id FROM pledges p WHERE p.campaign_id = c.id)
           OR (    rl.pledge_id IS NULL AND rl.category_id = c.category_id
               AND r.receipt_date >= c.start_date
               AND (c.end_date IS NULL OR r.receipt_date <= c.end_date)))
$$;


-- =============================================================================
-- 3. EVERY CAMPAIGN ON ONE LINE
-- =============================================================================
CREATE OR REPLACE FUNCTION campaigns_overview(p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE v_day date := coalesce(p_as_of, church_today()); v jsonb;
BEGIN
    PERFORM require_campaign_reports();

    SELECT coalesce(jsonb_agg(to_jsonb(x) ORDER BY x.is_active DESC, x.start_date DESC, x.name), '[]'::jsonb) INTO v
    FROM (
        SELECT c.id, c.name, gc.name AS category, gc.name_local AS category_local,
               c.goal_amount AS goal, c.start_date, c.end_date, c.is_active,
               pl.pledges, pl.pledged, g.on_pledges, g.other, g.on_pledges + g.other AS received,
               pl.outstanding,
               CASE WHEN c.goal_amount > 0 THEN round((g.on_pledges + g.other) * 100 / c.goal_amount, 1) END AS percent
        FROM pledge_campaigns c
        JOIN giving_categories gc ON gc.id = c.category_id
        CROSS JOIN LATERAL (
            SELECT coalesce(sum(cg.amount) FILTER (WHERE cg.pledge_id IS NOT NULL), 0) AS on_pledges,
                   coalesce(sum(cg.amount) FILTER (WHERE cg.pledge_id IS NULL), 0) AS other
            FROM campaign_gifts(c.id, v_day) cg
        ) g
        CROSS JOIN LATERAL (
            SELECT count(*) AS pledges, coalesce(sum(p.amount), 0) AS pledged,
                   coalesce(sum(greatest(p.amount - coalesce(
                       (SELECT sum(cg.amount) FROM campaign_gifts(c.id, v_day) cg WHERE cg.pledge_id = p.id), 0), 0)), 0) AS outstanding
            FROM pledges p
            WHERE p.campaign_id = c.id AND p.status <> 'cancelled' AND p.pledge_date <= v_day
        ) pl
        WHERE c.church_id = current_church_id() AND c.start_date <= v_day
    ) x;

    RETURN jsonb_build_object('as_of', v_day, 'campaigns', v);
END $$;


-- =============================================================================
-- 4. ONE CAMPAIGN
-- =============================================================================
CREATE OR REPLACE FUNCTION campaign_report(p_campaign_id uuid, p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_day    date := coalesce(p_as_of, church_today());
    v_names  boolean := campaign_names_allowed();
    c        record;
    v_first  date;
    v_totals jsonb; v_months jsonb; v_pledges jsonb; v_other jsonb;
BEGIN
    PERFORM require_campaign_reports();

    SELECT pc.*, gc.name AS category, gc.name_local AS category_local INTO c
    FROM pledge_campaigns pc JOIN giving_categories gc ON gc.id = pc.category_id
    WHERE pc.id = p_campaign_id AND pc.church_id = current_church_id();
    IF NOT FOUND THEN RAISE EXCEPTION 'That campaign is not in this church'; END IF;

    -- the pledges as they stood on the day, each with what was given against it
    WITH g AS (
        SELECT * FROM campaign_gifts(p_campaign_id, v_day)
    ), pl AS (
        SELECT p.id, p.person_id, p.household_id, p.group_id, p.amount, p.frequency, p.pledge_date, p.due_date,
               p.status, p.entered_via,
               coalesce((SELECT sum(g.amount) FROM g WHERE g.pledge_id = p.id), 0) AS paid,
               (SELECT max(g.gift_date) FROM g WHERE g.pledge_id = p.id) AS last_gift
        FROM pledges p
        WHERE p.campaign_id = p_campaign_id AND p.pledge_date <= v_day
    ), live AS (
        SELECT * FROM pl WHERE status <> 'cancelled'
    )
    SELECT jsonb_build_object(
        'goal', c.goal_amount,
        'pledges', (SELECT count(*) FROM live),
        'pledged', (SELECT coalesce(sum(amount), 0) FROM live),
        'on_pledges', (SELECT coalesce(sum(amount), 0) FROM g WHERE pledge_id IS NOT NULL),
        'other', (SELECT coalesce(sum(amount), 0) FROM g WHERE pledge_id IS NULL),
        'received', (SELECT coalesce(sum(amount), 0) FROM g),
        'outstanding', (SELECT coalesce(sum(greatest(amount - paid, 0)), 0) FROM live),
        'paid_in_full', (SELECT count(*) FROM live WHERE paid >= amount),
        'part_paid', (SELECT count(*) FROM live WHERE paid > 0 AND paid < amount),
        'nothing_yet', (SELECT count(*) FROM live WHERE paid <= 0),
        'overdue', (SELECT count(*) FROM live WHERE due_date < v_day AND paid < amount),
        'overdue_amount', (SELECT coalesce(sum(amount - paid), 0) FROM live WHERE due_date < v_day AND paid < amount),
        'withdrawn', (SELECT count(*) FROM pl WHERE status = 'cancelled'),
        'withdrawn_given', (SELECT coalesce(sum(paid), 0) FROM pl WHERE status = 'cancelled'),
        'other_receipts', (SELECT count(DISTINCT receipt_id) FROM g WHERE pledge_id IS NULL),
        'other_givers', (SELECT count(DISTINCT coalesce(person_id, household_id, payer_group_id)) FROM g WHERE pledge_id IS NULL),
        'first_gift', (SELECT min(gift_date) FROM g),
        'last_gift', (SELECT max(gift_date) FROM g)
    ) INTO v_totals;

    -- month by month, from the campaign's start (or its first pledge or gift, if earlier)
    SELECT least(c.start_date,
                 (SELECT min(p.pledge_date) FROM pledges p WHERE p.campaign_id = p_campaign_id),
                 (v_totals ->> 'first_gift')::date) INTO v_first;
    v_first := greatest(date_trunc('month', v_first)::date, (date_trunc('month', v_day) - interval '59 months')::date);

    WITH g AS (
        SELECT * FROM campaign_gifts(p_campaign_id, v_day)
    ), mo AS (
        SELECT d::date AS month
        FROM generate_series(v_first::timestamp, date_trunc('month', v_day), interval '1 month') d
    ), per AS (
        SELECT mo.month,
               (SELECT coalesce(sum(p.amount), 0) FROM pledges p
                 WHERE p.campaign_id = p_campaign_id AND p.status <> 'cancelled' AND p.pledge_date <= v_day
                   AND greatest(date_trunc('month', p.pledge_date)::date, v_first) = mo.month) AS pledged,
               (SELECT coalesce(sum(g.amount), 0) FROM g
                 WHERE g.pledge_id IS NOT NULL AND greatest(date_trunc('month', g.gift_date)::date, v_first) = mo.month) AS on_pledges,
               (SELECT coalesce(sum(g.amount), 0) FROM g
                 WHERE g.pledge_id IS NULL AND greatest(date_trunc('month', g.gift_date)::date, v_first) = mo.month) AS other
        FROM mo
    ), run AS (
        SELECT per.*, sum(on_pledges + other) OVER (ORDER BY month) AS running FROM per
    )
    SELECT coalesce(jsonb_agg(jsonb_build_object(
               'month', month, 'pledged', pledged, 'on_pledges', on_pledges, 'other', other,
               'received', on_pledges + other, 'running', running) ORDER BY month), '[]'::jsonb)
    INTO v_months FROM run;

    IF v_names THEN
        WITH g AS (
            SELECT * FROM campaign_gifts(p_campaign_id, v_day)
        )
        SELECT coalesce(jsonb_agg(jsonb_build_object(
                   'pledge_id', p.id,
                   'kind', CASE WHEN p.person_id IS NOT NULL THEN 'person' WHEN p.household_id IS NOT NULL THEN 'household' ELSE 'group' END,
                   'name', coalesce(trim(pe.first_name || ' ' || pe.last_name), h.name, gr.name),
                   'member_number', pe.member_number,
                   'pledged', p.amount, 'frequency', p.frequency, 'pledge_date', p.pledge_date, 'due_date', p.due_date,
                   'paid', x.paid, 'outstanding', greatest(p.amount - x.paid, 0), 'last_gift', x.last_gift,
                   'withdrawn', p.status = 'cancelled',
                   'overdue', p.status <> 'cancelled' AND p.due_date < v_day AND x.paid < p.amount,
                   'entered_via', p.entered_via)
                 ORDER BY (p.status = 'cancelled'), pe.last_name, pe.first_name, h.name, gr.name, p.pledge_date), '[]'::jsonb)
        INTO v_pledges
        FROM pledges p
        CROSS JOIN LATERAL (
            SELECT coalesce(sum(g.amount), 0) AS paid, max(g.gift_date) AS last_gift FROM g WHERE g.pledge_id = p.id
        ) x
        LEFT JOIN people pe ON pe.id = p.person_id
        LEFT JOIN households h ON h.id = p.household_id
        LEFT JOIN groups gr ON gr.id = p.group_id
        WHERE p.campaign_id = p_campaign_id AND p.pledge_date <= v_day;

        SELECT coalesce(jsonb_agg(to_jsonb(y) ORDER BY y.named DESC, y.amount DESC, y.name), '[]'::jsonb) INTO v_other
        FROM (
            SELECT (g.person_id IS NOT NULL OR g.household_id IS NOT NULL OR g.payer_group_id IS NOT NULL) AS named,
                   coalesce(trim(pe.first_name || ' ' || pe.last_name), h.name, gr.name) AS name,
                   pe.member_number, sum(g.amount) AS amount, count(DISTINCT g.receipt_id) AS receipts,
                   max(g.gift_date) AS last_gift
            FROM campaign_gifts(p_campaign_id, v_day) g
            LEFT JOIN people pe ON pe.id = g.person_id
            LEFT JOIN households h ON h.id = g.household_id
            LEFT JOIN groups gr ON gr.id = g.payer_group_id
            WHERE g.pledge_id IS NULL
            GROUP BY g.person_id, g.household_id, g.payer_group_id, pe.first_name, pe.last_name, pe.member_number, h.name, gr.name
        ) y;
    END IF;

    RETURN jsonb_build_object(
        'as_of', v_day,
        'campaign', jsonb_build_object('id', c.id, 'name', c.name, 'category', c.category, 'category_local', c.category_local,
                                       'goal', c.goal_amount, 'start_date', c.start_date, 'end_date', c.end_date, 'is_active', c.is_active),
        'names', v_names,
        'totals', v_totals - 'first_gift',
        'months', v_months,
        'pledges', v_pledges,
        'other', v_other);
END $$;


-- =============================================================================
-- 5. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION require_campaign_reports(), campaign_names_allowed(), campaign_gifts(uuid, date),
    campaigns_overview(date), campaign_report(uuid, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION require_campaign_reports(), campaign_names_allowed(), campaign_gifts(uuid, date),
    campaigns_overview(date), campaign_report(uuid, date) TO app_user;
