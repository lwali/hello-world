-- =============================================================================
-- SDA Church Treasury App — Part 43: conference-level reports across churches.
-- Target: PostgreSQL 14+ (tested on 16). Run after 042.
--
-- Until now every figure belonged to one church and was read inside it. The
-- conference a church belongs to (organizations, part 2) was only a name: on
-- the church's page, on a fund's "remit to", on the remittance voucher. This
-- part lets the conference's own people read across its churches.
--
-- 1. CONFERENCE USERS. organization_users names a login as a user of one
--    organization (a conference, a field, a mission; a union or a district
--    works the same way). Only a platform admin names one or ends it
--    (add_organization_user, end_organization_user); a church has no say and
--    a conference user needs no place in any church. The same login may also
--    be a user of a church: the two are separate, so a pastor who is a user
--    of his churches can be given the conference's reports as well. Named for
--    a district (set_church_district puts a church in one), a pastor reads
--    the same reports for the churches of that district only.
--
-- 2. WHAT A CONFERENCE USER READS: totals per church, and nothing else. Every
--    report below is a function owned by the schema owner that first asks
--    require_organization_user(organization) and then reads only the churches
--    of that organization (those whose conference or district is the
--    organization or one under it). No function here gives a giver's name, a
--    receipt, a voucher, a bank or cash account, a department, a budget or an
--    expense. Of a church's own funds the conference reads one figure: the
--    total the church received for them in the period (local offerings and
--    the like, all its own funds together). Row-level security on
--    the churches' tables is untouched: a conference user who opens a church's
--    table directly sees no row of it.
--
--      conference_frame(org)                     the conference, its day, its churches
--      conference_giving_report(org, from, to)   tithe and conference offerings per church,
--                                                the total each church received for its own
--                                                funds, and month by month for the conference
--      conference_remittance_report(org, from, to)  per church: owed at the start, collected,
--                                                remitted, owed at the end, the last remittance
--      conference_goals_by_church(org, as of)    the conference's goals (part 37) against what
--                                                each church collected in its fiscal year so far
--      conference_membership_report(org, from, to)  members today, baptisms, transfers, deaths
--                                                and removals of the period, and how many
--                                                people returned tithe (a number, never names)
--
--    "Collected" is receipts less voids of the money held for the conference,
--    by the actual date, exactly as conference_goals_report counts it inside
--    a church.
--
-- 3. THE CHURCH CAN SEE WHO LOOKS. church_conference_users() gives a church's
--    Administrator the names of the conference users whose reports include it.
--
-- Permission errors raise SQLSTATE 42501 (insufficient_privilege), as in part 15.
-- =============================================================================


-- =============================================================================
-- 1. CONFERENCE USERS
-- =============================================================================
CREATE TABLE organization_users (
    organization_id  uuid NOT NULL REFERENCES organizations(id),
    user_id          uuid NOT NULL REFERENCES users(id),
    is_active        boolean NOT NULL DEFAULT true,
    granted_by       uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    granted_at       timestamptz NOT NULL DEFAULT now(),
    ended_by         uuid REFERENCES users(id),
    ended_at         timestamptz,
    PRIMARY KEY (organization_id, user_id)
);
CREATE INDEX organization_users_user_idx ON organization_users (user_id);

-- one's own rows, or all of them for a platform admin; written by the steps only
ALTER TABLE organization_users ENABLE ROW LEVEL SECURITY;
CREATE POLICY own_or_platform_admin ON organization_users FOR SELECT
    USING (user_id = current_app_user_id() OR is_platform_admin());
SELECT enable_audit('organization_users');

-- An organization and every organization under it.
CREATE OR REPLACE FUNCTION organization_scope(p_organization_id uuid) RETURNS SETOF uuid
LANGUAGE sql STABLE AS $$
    WITH RECURSIVE s AS (
        SELECT id FROM organizations WHERE id = p_organization_id
        UNION
        SELECT o.id FROM organizations o JOIN s ON o.parent_id = s.id
    )
    SELECT id FROM s
$$;

-- The churches of an organization: those whose conference or district is the
-- organization or one under it. A closed church is left out.
CREATE OR REPLACE FUNCTION organization_churches(p_organization_id uuid) RETURNS SETOF uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT c.id FROM churches c
    WHERE c.is_active
      AND (c.conference_id IN (SELECT organization_scope(p_organization_id))
        OR c.district_id   IN (SELECT organization_scope(p_organization_id)))
$$;

-- Is the current user a user of this organization, or of one above it?
CREATE OR REPLACE FUNCTION is_organization_user(p_organization_id uuid) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT current_app_user_id() IS NOT NULL AND p_organization_id IS NOT NULL AND EXISTS (
        SELECT 1
        FROM organization_users ou
        JOIN users u         ON u.id = ou.user_id AND u.is_active
        JOIN organizations o ON o.id = ou.organization_id AND o.is_active
        WHERE ou.user_id = current_app_user_id() AND ou.is_active
          AND p_organization_id IN (SELECT organization_scope(ou.organization_id)))
$$;

CREATE OR REPLACE FUNCTION require_organization_user(p_organization_id uuid) RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT is_organization_user(p_organization_id) THEN
        RAISE EXCEPTION 'You are not a conference user of this conference'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
END $$;

-- The organizations whose reports the current user may open: the ones they are
-- named for, and the ones under those that have churches of their own.
CREATE OR REPLACE FUNCTION my_organizations()
RETURNS TABLE (organization_id uuid, name text, short_name text, level organization_level_type, churches integer)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    WITH named AS (
        SELECT ou.organization_id
        FROM organization_users ou
        JOIN users u         ON u.id = ou.user_id AND u.is_active
        JOIN organizations o ON o.id = ou.organization_id AND o.is_active
        WHERE ou.user_id = current_app_user_id() AND ou.is_active
    ), seen AS (
        SELECT DISTINCT s.id, s.id IN (SELECT n2.organization_id FROM named n2) AS is_named
        FROM named n CROSS JOIN LATERAL organization_scope(n.organization_id) AS s(id)
    )
    SELECT o.id, o.name, o.short_name, o.level, x.n
    FROM seen
    JOIN organizations o ON o.id = seen.id AND o.is_active
    CROSS JOIN LATERAL (SELECT count(*)::int AS n FROM organization_churches(o.id)) x
    WHERE seen.is_named OR x.n > 0
    ORDER BY o.name
$$;

CREATE OR REPLACE FUNCTION require_platform_admin_for(p_action text) RETURNS void
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF current_app_user_id() IS NOT NULL AND NOT is_platform_admin() THEN
        RAISE EXCEPTION 'Only a platform admin can %', p_action USING ERRCODE = 'insufficient_privilege';
    END IF;
END $$;

-- Name a login as a user of a conference. Naming one again brings back an
-- access that was ended.
CREATE OR REPLACE FUNCTION add_organization_user(p_organization_id uuid, p_user_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE o organizations; u users;
BEGIN
    PERFORM require_platform_admin_for('name a conference''s users');
    SELECT * INTO o FROM organizations WHERE id = p_organization_id;
    IF o.id IS NULL THEN RAISE EXCEPTION 'Organization not found'; END IF;
    IF NOT o.is_active THEN RAISE EXCEPTION '% is closed; it takes no new users', o.name; END IF;
    SELECT * INTO u FROM users WHERE id = p_user_id;
    IF u.id IS NULL THEN RAISE EXCEPTION 'That login was not found'; END IF;
    IF NOT u.is_active THEN RAISE EXCEPTION 'The login of % is closed', u.full_name; END IF;
    IF EXISTS (SELECT 1 FROM organization_users WHERE organization_id = o.id AND user_id = u.id AND is_active) THEN
        RAISE EXCEPTION '% is already a user of %', u.full_name, o.name;
    END IF;
    INSERT INTO organization_users (organization_id, user_id)
    VALUES (o.id, u.id)
    ON CONFLICT (organization_id, user_id) DO UPDATE
        SET is_active = true, granted_by = current_app_user_id(), granted_at = now(), ended_by = NULL, ended_at = NULL;
END $$;

CREATE OR REPLACE FUNCTION end_organization_user(p_organization_id uuid, p_user_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM require_platform_admin_for('name a conference''s users');
    UPDATE organization_users
       SET is_active = false, ended_by = current_app_user_id(), ended_at = now()
     WHERE organization_id = p_organization_id AND user_id = p_user_id AND is_active;
    IF NOT FOUND THEN RAISE EXCEPTION 'That person is not a user of this conference'; END IF;
END $$;

-- A pastor's district: an organization of level 'district' under the
-- conference, with the churches the pastor looks after. A user named for the
-- district reads the same reports for those churches only.
CREATE OR REPLACE FUNCTION set_church_district(p_church_id uuid, p_district_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c churches; d organizations;
BEGIN
    PERFORM require_platform_admin_for('put a church in a district');
    SELECT * INTO c FROM churches WHERE id = p_church_id FOR UPDATE;
    IF c.id IS NULL THEN RAISE EXCEPTION 'Church not found'; END IF;
    IF p_district_id IS NOT NULL THEN
        SELECT * INTO d FROM organizations WHERE id = p_district_id;
        IF d.id IS NULL OR d.level <> 'district' THEN RAISE EXCEPTION 'Choose a district'; END IF;
        IF d.parent_id IS DISTINCT FROM c.conference_id THEN
            RAISE EXCEPTION '% is a district of another conference than the one % belongs to', d.name, c.name;
        END IF;
    END IF;
    UPDATE churches SET district_id = p_district_id WHERE id = c.id;
END $$;

-- For a church: who at the conference reads its totals.
CREATE OR REPLACE FUNCTION church_conference_users()
RETURNS TABLE (full_name text, organization_name text, since timestamptz)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT u.full_name, o.name, ou.granted_at
    FROM organization_users ou
    JOIN users u         ON u.id = ou.user_id AND u.is_active
    JOIN organizations o ON o.id = ou.organization_id AND o.is_active
    WHERE ou.is_active
      AND (has_permission('settings.manage') OR has_permission('users.manage') OR has_permission('audit.view'))
      AND current_church_id() IN (SELECT organization_churches(ou.organization_id))
    ORDER BY o.name, u.full_name
$$;


-- =============================================================================
-- 2. THE CONFERENCE, ITS DAY AND ITS CHURCHES
-- =============================================================================
-- A conference has no time zone or currency of its own: it takes the ones most
-- of its churches have.
CREATE OR REPLACE FUNCTION organization_timezone(p_organization_id uuid) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT coalesce((SELECT c.timezone FROM churches c
                      WHERE c.id IN (SELECT organization_churches(p_organization_id))
                      GROUP BY c.timezone ORDER BY count(*) DESC, c.timezone LIMIT 1), 'UTC')
$$;

CREATE OR REPLACE FUNCTION organization_today(p_organization_id uuid) RETURNS date
LANGUAGE sql STABLE AS $$
    SELECT (now() AT TIME ZONE organization_timezone(p_organization_id))::date
$$;

CREATE OR REPLACE FUNCTION organization_currency(p_organization_id uuid) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT (SELECT btrim(c.currency_code) FROM churches c
             WHERE c.id IN (SELECT organization_churches(p_organization_id))
             GROUP BY c.currency_code ORDER BY count(*) DESC, c.currency_code LIMIT 1)
$$;

-- The last day of the latest month a church has closed (months close in order, part 16).
CREATE OR REPLACE FUNCTION church_months_closed_through(p_church_id uuid) RETURNS date
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT max(ap.end_date) FROM accounting_periods ap
    WHERE ap.church_id = p_church_id AND ap.status = 'closed'
$$;

CREATE OR REPLACE FUNCTION conference_frame(p_organization_id uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE o organizations;
BEGIN
    PERFORM require_organization_user(p_organization_id);
    SELECT * INTO o FROM organizations WHERE id = p_organization_id;
    RETURN jsonb_build_object(
        'organization_id', o.id, 'name', o.name, 'short_name', o.short_name, 'level', o.level,
        'timezone', organization_timezone(o.id), 'today', organization_today(o.id),
        'currency', organization_currency(o.id),
        'churches', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'church_id', c.id, 'name', c.name, 'church_type', c.church_type,
                        'place', nullif(concat_ws(', ', c.city, c.region), ''),
                        'currency', btrim(c.currency_code),
                        'closed_through', church_months_closed_through(c.id),
                        'last_receipt_on', (SELECT max(r.receipt_date) FROM receipts r
                                             WHERE r.church_id = c.id AND r.status IN ('issued', 'void_requested')))
                      ORDER BY c.name)
                    FROM churches c WHERE c.id IN (SELECT organization_churches(o.id))), '[]'::jsonb));
END $$;


-- =============================================================================
-- 3. THE REPORTS
-- =============================================================================
-- What was received for the conference (receipts less voids, on the day they
-- were posted), per church, fund and day. Not for the app: the reports below
-- read it after they have checked who asks.
CREATE OR REPLACE FUNCTION conference_collected(p_organization_id uuid, p_from date, p_to date)
RETURNS TABLE (church_id uuid, fund_id uuid, code text, entry_date date, amount numeric)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT l.church_id, f.id, f.code, e.entry_date, sum(l.credit - l.debit)
    FROM journal_lines l
    JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.source_type IN ('receipt', 'receipt_void')
    JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
    JOIN funds f ON f.id = l.fund_id AND f.fund_class = 'conference'
    WHERE l.church_id IN (SELECT organization_churches(p_organization_id))
      AND e.entry_date BETWEEN p_from AND p_to
    GROUP BY l.church_id, f.id, f.code, e.entry_date
$$;

-- The funds held for the conference across its churches, one line per code
-- (each church has its own copy of Tithe, Conference offerings ...). Tithe first.
CREATE OR REPLACE FUNCTION conference_fund_names(p_organization_id uuid)
RETURNS TABLE (code text, name text, name_local text, sort integer)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT f.code, min(f.name), (array_agg(f.name_local ORDER BY f.created_at) FILTER (WHERE f.name_local IS NOT NULL))[1],
           CASE f.code WHEN 'TITHE' THEN 1 WHEN 'CONF_OFF' THEN 2 ELSE 3 END
    FROM funds f
    WHERE f.church_id IN (SELECT organization_churches(p_organization_id)) AND f.fund_class = 'conference'
      AND (f.is_active OR EXISTS (SELECT 1 FROM journal_lines l WHERE l.fund_id = f.id))
    GROUP BY f.code
$$;

-- What a church received for its own funds (receipts less voids), as one total
-- per church and day: the conference reads the total, never which fund.
CREATE OR REPLACE FUNCTION conference_local_collected(p_organization_id uuid, p_from date, p_to date)
RETURNS TABLE (church_id uuid, entry_date date, amount numeric)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT l.church_id, e.entry_date, sum(l.credit - l.debit)
    FROM journal_lines l
    JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.source_type IN ('receipt', 'receipt_void')
    JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
    JOIN funds f ON f.id = l.fund_id AND f.fund_class <> 'conference'
    WHERE l.church_id IN (SELECT organization_churches(p_organization_id))
      AND e.entry_date BETWEEN p_from AND p_to
    GROUP BY l.church_id, e.entry_date
$$;

-- Tithe and conference offerings, and the total for the church's own funds,
-- church by church and month by month.
CREATE OR REPLACE FUNCTION conference_giving_report(p_organization_id uuid, p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE o organizations; v jsonb;
BEGIN
    PERFORM require_organization_user(p_organization_id);
    PERFORM report_period_check(p_from, p_to);
    SELECT * INTO o FROM organizations WHERE id = p_organization_id;

    WITH moves AS MATERIALIZED (
        SELECT * FROM conference_collected(o.id, p_from, p_to)
    ), own AS MATERIALIZED (
        SELECT * FROM conference_local_collected(o.id, p_from, p_to)
    ), main AS (       -- the month by month totals are of the churches that keep the conference's currency
        SELECT c.id FROM churches c WHERE c.id IN (SELECT organization_churches(o.id))
           AND btrim(c.currency_code) = organization_currency(o.id)
    ), per_church AS (
        SELECT m.church_id, m.code, sum(m.amount) AS amount FROM moves m GROUP BY 1, 2
    ), per_month AS (
        SELECT date_trunc('month', m.entry_date)::date AS month, m.code, sum(m.amount) AS amount
        FROM moves m WHERE m.church_id IN (SELECT id FROM main) GROUP BY 1, 2
    ), own_month AS (
        SELECT date_trunc('month', w.entry_date)::date AS month, sum(w.amount) AS amount
        FROM own w WHERE w.church_id IN (SELECT id FROM main) GROUP BY 1
    ), months AS (
        SELECT generate_series(date_trunc('month', p_from), date_trunc('month', p_to), interval '1 month')::date AS month
    )
    SELECT jsonb_build_object(
        'organization', o.name, 'from', p_from, 'to', p_to, 'currency', organization_currency(o.id),
        'funds', coalesce((SELECT jsonb_agg(jsonb_build_object('code', n.code, 'name', n.name, 'name_local', n.name_local)
                                            ORDER BY n.sort, n.code)
                             FROM conference_fund_names(o.id) n), '[]'::jsonb),
        'churches', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'church_id', c.id, 'name', c.name, 'place', nullif(concat_ws(', ', c.city, c.region), ''),
                        'currency', btrim(c.currency_code),
                        'closed_through', church_months_closed_through(c.id),
                        'collected', coalesce((SELECT jsonb_object_agg(p.code, p.amount) FROM per_church p WHERE p.church_id = c.id), '{}'::jsonb),
                        'total', coalesce((SELECT sum(p.amount) FROM per_church p WHERE p.church_id = c.id), 0),
                        'local', coalesce((SELECT sum(w.amount) FROM own w WHERE w.church_id = c.id), 0))
                      ORDER BY c.name)
                    FROM churches c WHERE c.id IN (SELECT organization_churches(o.id))), '[]'::jsonb),
        'months', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'month', mo.month,
                        'collected', coalesce((SELECT jsonb_object_agg(p.code, p.amount) FROM per_month p WHERE p.month = mo.month), '{}'::jsonb),
                        'total', coalesce((SELECT sum(p.amount) FROM per_month p WHERE p.month = mo.month), 0),
                        'local', coalesce((SELECT w.amount FROM own_month w WHERE w.month = mo.month), 0))
                      ORDER BY mo.month)
                    FROM months mo), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;

-- What each church holds for the conference and what it has sent on.
--   owed at the start + collected - remitted + other = owed at the end
-- "Other" is anything else posted to the money held for the conference:
-- opening balances and corrections by journal.
CREATE OR REPLACE FUNCTION conference_remittance_report(p_organization_id uuid, p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE o organizations; v jsonb;
BEGIN
    PERFORM require_organization_user(p_organization_id);
    PERFORM report_period_check(p_from, p_to);
    SELECT * INTO o FROM organizations WHERE id = p_organization_id;

    WITH moves AS MATERIALIZED (
        SELECT l.church_id,
               CASE WHEN e.entry_date < p_from THEN 'before'
                    WHEN e.source_type IN ('receipt', 'receipt_void') THEN 'collected'
                    WHEN e.source_type IN ('payment', 'payment_void') THEN 'remitted'
                    ELSE 'other' END AS kind,
               sum(l.credit - l.debit) AS amount
        FROM journal_lines l
        JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
        JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type = 'liability'
        JOIN funds f ON f.id = l.fund_id AND f.fund_class = 'conference'
        WHERE l.church_id IN (SELECT organization_churches(o.id)) AND e.entry_date <= p_to
        GROUP BY 1, 2
    )
    SELECT jsonb_build_object(
        'organization', o.name, 'from', p_from, 'to', p_to, 'currency', organization_currency(o.id),
        'churches', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'church_id', c.id, 'name', c.name, 'place', nullif(concat_ws(', ', c.city, c.region), ''),
                        'currency', btrim(c.currency_code),
                        'owed_start', x.before, 'collected', x.collected, 'remitted', x.remitted, 'other', x.other,
                        'owed_end', x.before + x.collected - x.remitted + x.other,
                        'last_remitted_on', (SELECT max(p.payment_date) FROM payments p
                                              WHERE p.church_id = c.id AND p.kind = 'remittance' AND p.status = 'paid'
                                                AND p.payment_date <= p_to),
                        'waiting', (SELECT coalesce(sum(p.total_amount), 0) FROM payments p
                                     WHERE p.church_id = c.id AND p.kind = 'remittance'
                                       AND p.status IN ('draft', 'pending_approval', 'approved')))
                      ORDER BY c.name)
                    FROM churches c
                    CROSS JOIN LATERAL (
                        SELECT coalesce(sum(m.amount) FILTER (WHERE m.kind = 'before'), 0)    AS before,
                               coalesce(sum(m.amount) FILTER (WHERE m.kind = 'collected'), 0) AS collected,
                               coalesce(-sum(m.amount) FILTER (WHERE m.kind = 'remitted'), 0) AS remitted,
                               coalesce(sum(m.amount) FILTER (WHERE m.kind = 'other'), 0)     AS other
                        FROM moves m WHERE m.church_id = c.id) x
                    WHERE c.id IN (SELECT organization_churches(o.id))), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;

-- The conference's goals (part 37) against what each church collected, for the
-- fiscal year of each church that the day falls in, up to that day.
CREATE OR REPLACE FUNCTION conference_goals_by_church(p_organization_id uuid, p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE o organizations; d date; v jsonb;
BEGIN
    PERFORM require_organization_user(p_organization_id);
    SELECT * INTO o FROM organizations WHERE id = p_organization_id;
    d := coalesce(p_as_of, organization_today(o.id));

    WITH years AS (
        SELECT fy.church_id, fy.id, fy.name, fy.start_date, fy.end_date,
               (SELECT count(*)::int FROM accounting_periods ap WHERE ap.fiscal_year_id = fy.id) AS periods
        FROM fiscal_years fy
        WHERE fy.church_id IN (SELECT organization_churches(o.id)) AND d BETWEEN fy.start_date AND fy.end_date
    ), per_fund AS (
        SELECT y.church_id, f.code, g.amount AS goal,
               CASE WHEN g.id IS NOT NULL THEN
                    (SELECT coalesce(sum(coalesce(g.months[ap.period_no], equal_portion(g.amount, y.periods, ap.period_no::int))), 0)
                       FROM accounting_periods ap WHERE ap.fiscal_year_id = y.id AND ap.start_date <= d) END AS goal_to_date,
               coalesce((SELECT sum(l.credit - l.debit)
                           FROM journal_lines l
                           JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.source_type IN ('receipt', 'receipt_void')
                           JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
                          WHERE l.church_id = y.church_id AND l.fund_id = f.id
                            AND e.entry_date BETWEEN y.start_date AND d), 0) AS collected
        FROM years y
        JOIN funds f ON f.church_id = y.church_id AND f.fund_class = 'conference'
        LEFT JOIN conference_goals g ON g.fund_id = f.id AND g.fiscal_year_id = y.id
    )
    SELECT jsonb_build_object(
        'organization', o.name, 'as_of', d, 'currency', organization_currency(o.id),
        'funds', coalesce((SELECT jsonb_agg(jsonb_build_object('code', n.code, 'name', n.name, 'name_local', n.name_local)
                                            ORDER BY n.sort, n.code)
                             FROM conference_fund_names(o.id) n), '[]'::jsonb),
        'churches', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'church_id', c.id, 'name', c.name, 'place', nullif(concat_ws(', ', c.city, c.region), ''),
                        'currency', btrim(c.currency_code),
                        'fiscal_year', y.name, 'from', y.start_date,
                        'funds', coalesce((SELECT jsonb_object_agg(p.code, jsonb_build_object(
                                                'goal', p.goal, 'goal_to_date', p.goal_to_date, 'collected', p.collected))
                                             FROM per_fund p WHERE p.church_id = c.id), '{}'::jsonb))
                      ORDER BY c.name)
                    FROM churches c
                    LEFT JOIN years y ON y.church_id = c.id
                    WHERE c.id IN (SELECT organization_churches(o.id))), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;

-- Membership church by church: who is on the roll today, what the Clerks
-- recorded in the period, and how many people returned tithe in it.
CREATE OR REPLACE FUNCTION conference_membership_report(p_organization_id uuid, p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE o organizations; v jsonb;
BEGIN
    PERFORM require_organization_user(p_organization_id);
    PERFORM report_period_check(p_from, p_to);
    SELECT * INTO o FROM organizations WHERE id = p_organization_id;

    SELECT jsonb_build_object(
        'organization', o.name, 'from', p_from, 'to', p_to, 'today', organization_today(o.id),
        'churches', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'church_id', c.id, 'name', c.name, 'place', nullif(concat_ws(', ', c.city, c.region), ''),
                        'members', (SELECT count(*) FROM people p
                                     WHERE p.church_id = c.id AND p.membership_status = 'member' AND NOT p.is_archived),
                        'joined', ev.joined, 'transfers_in', ev.transfers_in, 'transfers_out', ev.transfers_out,
                        'deaths', ev.deaths, 'removals', ev.removals,
                        'tithe_givers', (SELECT count(DISTINCT r.person_id)
                                           FROM receipts r
                                           JOIN journal_lines l ON l.entry_id = r.journal_entry_id AND l.credit > 0
                                           JOIN funds f ON f.id = l.fund_id AND f.code = 'TITHE' AND f.fund_class = 'conference'
                                          WHERE r.church_id = c.id AND r.status IN ('issued', 'void_requested')
                                            AND r.person_id IS NOT NULL AND r.receipt_date BETWEEN p_from AND p_to))
                      ORDER BY c.name)
                    FROM churches c
                    CROSS JOIN LATERAL (
                        SELECT count(*) FILTER (WHERE e.event_type IN ('baptism', 'profession_of_faith', 'reinstatement')) AS joined,
                               count(*) FILTER (WHERE e.event_type = 'transfer_in')  AS transfers_in,
                               count(*) FILTER (WHERE e.event_type = 'transfer_out') AS transfers_out,
                               count(*) FILTER (WHERE e.event_type = 'death')        AS deaths,
                               count(*) FILTER (WHERE e.event_type = 'removal')      AS removals
                        FROM membership_events e
                        WHERE e.church_id = c.id AND e.event_date BETWEEN p_from AND p_to) ev
                    WHERE c.id IN (SELECT organization_churches(o.id))), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 4. GRANTS
-- =============================================================================
GRANT SELECT ON organization_users TO app_user;

REVOKE EXECUTE ON FUNCTION organization_scope(uuid), organization_churches(uuid), is_organization_user(uuid),
    require_organization_user(uuid), my_organizations(), require_platform_admin_for(text),
    add_organization_user(uuid, uuid), end_organization_user(uuid, uuid), set_church_district(uuid, uuid), church_conference_users(),
    organization_timezone(uuid), organization_today(uuid), organization_currency(uuid),
    church_months_closed_through(uuid), conference_frame(uuid),
    conference_collected(uuid, date, date), conference_local_collected(uuid, date, date), conference_fund_names(uuid),
    conference_giving_report(uuid, date, date), conference_remittance_report(uuid, date, date),
    conference_goals_by_church(uuid, date), conference_membership_report(uuid, date, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION organization_scope(uuid), is_organization_user(uuid),
    require_organization_user(uuid), my_organizations(), require_platform_admin_for(text),
    add_organization_user(uuid, uuid), end_organization_user(uuid, uuid), set_church_district(uuid, uuid), church_conference_users(),
    conference_frame(uuid),
    conference_giving_report(uuid, date, date), conference_remittance_report(uuid, date, date),
    conference_goals_by_church(uuid, date), conference_membership_report(uuid, date, date) TO app_user;
