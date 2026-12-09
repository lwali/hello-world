-- =============================================================================
-- SDA Church Treasury App — Part 19: A member's pledge has an open period
-- Target: PostgreSQL 14+ (tested on 16). Run after 018.
--
-- Decided by the church (9 December 2026): a pledge a member enters in the
-- app is open for a set period, fixed when the pledge is created. After it
-- the member cannot change or cancel the pledge.
--
--   * pledges.open_until is stamped when the member makes the pledge and is
--     never moved by a later change of the settings.
--   * How long: pledge_campaigns.member_edit_days for that campaign; if not
--     set, the church setting 'pledges.member_edit_days'; if not set, 7 days.
--     0 means locked as soon as it is made. The member does not choose it.
--   * As in part 14, the office confirming the pledge or a payment being
--     receipted against it still locks it earlier, and a pledge the office
--     entered is locked from the start.
--   * After the lock the member asks the office (for example in the chat).
--     The office can still correct a pledge, and every change is audited.
-- =============================================================================

ALTER TABLE pledge_campaigns
    ADD COLUMN member_edit_days integer CHECK (member_edit_days BETWEEN 0 AND 365);   -- NULL = the church's setting

ALTER TABLE pledges
    ADD COLUMN open_until timestamptz;        -- member pledges only; NULL for office pledges

-- How long a member's new pledge to this campaign stays open, in days
CREATE OR REPLACE FUNCTION pledge_open_days(p_church_id uuid, p_campaign_id uuid) RETURNS integer
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT least(greatest(coalesce(
               (SELECT member_edit_days FROM pledge_campaigns WHERE id = p_campaign_id AND church_id = p_church_id),
               (church_setting(p_church_id, 'pledges.member_edit_days', '7') #>> '{}')::integer), 0), 365)
$$;

-- Stamp the period when a member pledge is created; it cannot be moved afterwards
CREATE OR REPLACE FUNCTION pledges_open_until() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        NEW.open_until := CASE WHEN NEW.entered_via = 'member_app'
                               THEN now() + make_interval(days => pledge_open_days(NEW.church_id, NEW.campaign_id)) END;
    ELSIF NEW.open_until IS DISTINCT FROM OLD.open_until THEN
        RAISE EXCEPTION 'The open period of a pledge is fixed when the pledge is made';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_pledges_open_until BEFORE INSERT OR UPDATE OF open_until ON pledges
    FOR EACH ROW EXECUTE FUNCTION pledges_open_until();

-- Locked against changes by the member: now also once the open period is over
CREATE OR REPLACE FUNCTION pledge_is_locked(p_pledge_id uuid) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT pl.entered_via = 'office'
        OR pl.open_until IS NULL OR pl.open_until <= now()
        OR pl.confirmed_at IS NOT NULL
        OR pl.status <> 'active'
        OR EXISTS (SELECT 1 FROM receipt_lines rl JOIN receipts r ON r.id = rl.receipt_id
                   WHERE rl.pledge_id = pl.id AND r.status <> 'draft')
    FROM pledges pl WHERE pl.id = p_pledge_id AND pl.church_id = current_church_id()
$$;

-- The campaigns a member can pledge to now also say how long a pledge stays open
CREATE OR REPLACE VIEW v_my_campaigns AS
SELECT pc.id AS campaign_id, pc.name, pc.goal_amount, pc.start_date, pc.end_date,
       gc.name AS category_name, gc.name_local AS category_name_local,
       (SELECT pl.id FROM pledges pl
         WHERE pl.campaign_id = pc.id AND pl.person_id = my_person_id() AND pl.status = 'active'
         ORDER BY pl.pledge_date DESC LIMIT 1) AS my_open_pledge_id,
       pledge_open_days(pc.church_id, pc.id) AS pledge_open_days
FROM pledge_campaigns pc
JOIN giving_categories gc ON gc.id = pc.category_id
JOIN churches c           ON c.id = pc.church_id
WHERE pc.church_id = current_church_id() AND my_person_id() IS NOT NULL
  AND pc.is_active AND (pc.end_date IS NULL OR pc.end_date >= (now() AT TIME ZONE c.timezone)::date);

CREATE OR REPLACE VIEW v_my_pledges AS
SELECT pl.id AS pledge_id, pl.person_id, pc.name AS campaign, pl.amount AS pledged,
       coalesce(paid.amount, 0) AS paid, pl.amount - coalesce(paid.amount, 0) AS outstanding,
       pl.frequency, pl.pledge_date, pl.due_date, pl.status,
       pl.entered_via, pledge_is_locked(pl.id) AS locked, pl.confirmed_at,
       pl.open_until
FROM (SELECT my_person_id() AS person_id) v
JOIN pledges pl          ON pl.church_id = current_church_id() AND pl.person_id = v.person_id
JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
LEFT JOIN LATERAL (
    SELECT sum(rl.amount) AS amount FROM receipt_lines rl
    JOIN receipts r ON r.id = rl.receipt_id AND r.status IN ('issued', 'void_requested')
    WHERE rl.pledge_id = pl.id) paid ON true;

CREATE OR REPLACE VIEW v_member_app_pledges WITH (security_invoker = true) AS
SELECT pl.church_id, pl.id AS pledge_id, pl.person_id, p.member_number,
       trim(p.first_name || ' ' || p.last_name) AS member_name, pc.name AS campaign,
       pl.amount, pl.frequency, pl.pledge_date, pl.due_date, pl.status, pl.notes,
       pl.entered_at, pl.confirmed_at, cu.full_name AS confirmed_by_name,
       pledge_is_locked(pl.id) AS locked,
       (pl.confirmed_at IS NULL AND NOT pledge_is_locked(pl.id)) AS awaiting_confirmation,
       pl.open_until
FROM pledges pl
JOIN people p            ON p.id = pl.person_id
JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
LEFT JOIN users cu       ON cu.id = pl.confirmed_by
WHERE pl.entered_via = 'member_app';

REVOKE EXECUTE ON FUNCTION pledge_open_days(uuid, uuid), pledges_open_until() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION pledge_open_days(uuid, uuid) TO app_user, member_app;
