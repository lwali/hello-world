-- =============================================================================
-- SDA Church Treasury App — Part 14: Members make pledges in the member app
-- Target: PostgreSQL 14+ (tested on 16). Run after 013.
--
-- Until now only the office recorded pledges (part 4). Now a member can also
-- pledge to an active campaign of their church, for themselves only, from
-- the member app.
--
-- When a pledge locks
--   A pledge the member entered can be changed (amount, how often, due date)
--   or cancelled by the member until it is locked. It locks at the first of:
--     * the office confirms it        (confirm_pledge, by a teller or treasurer)
--     * a payment is recorded against it (any receipt line issued for it)
--   A pledge the office entered is locked from the start.
--   After the lock the member cannot change or cancel it in the app; they
--   ask the office, for example in the chat (part 10). The office can still
--   correct a pledge as before, and every change is in the audit log.
--
-- The office sees who entered a pledge (pledges.entered_via, entered_by) and
-- which member pledges still wait for confirmation (v_member_app_pledges).
-- =============================================================================

ALTER TABLE pledges
    ADD COLUMN entered_via  text NOT NULL DEFAULT 'office' CHECK (entered_via IN ('office', 'member_app')),
    ADD COLUMN entered_by   uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    ADD COLUMN entered_at   timestamptz NOT NULL DEFAULT now(),
    ADD COLUMN confirmed_by uuid REFERENCES users(id),
    ADD COLUMN confirmed_at timestamptz;

-- one open pledge per member per campaign from the app (they change it instead)
CREATE UNIQUE INDEX pledges_member_app_open_uq ON pledges (church_id, campaign_id, person_id)
    WHERE entered_via = 'member_app' AND status = 'active';

-- Is the pledge locked against changes by the member?
CREATE OR REPLACE FUNCTION pledge_is_locked(p_pledge_id uuid) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT pl.entered_via = 'office'
        OR pl.confirmed_at IS NOT NULL
        OR pl.status <> 'active'
        OR EXISTS (SELECT 1 FROM receipt_lines rl JOIN receipts r ON r.id = rl.receipt_id
                   WHERE rl.pledge_id = pl.id AND r.status <> 'draft')
    FROM pledges pl WHERE pl.id = p_pledge_id AND pl.church_id = current_church_id()
$$;


-- =============================================================================
-- 1. THE MEMBER (member_app)
-- =============================================================================
-- Campaigns the member can pledge to now, with their own open pledge if any
CREATE VIEW v_my_campaigns AS
SELECT pc.id AS campaign_id, pc.name, pc.goal_amount, pc.start_date, pc.end_date,
       gc.name AS category_name, gc.name_local AS category_name_local,
       (SELECT pl.id FROM pledges pl
         WHERE pl.campaign_id = pc.id AND pl.person_id = my_person_id() AND pl.status = 'active'
         ORDER BY pl.pledge_date DESC LIMIT 1) AS my_open_pledge_id
FROM pledge_campaigns pc
JOIN giving_categories gc ON gc.id = pc.category_id
JOIN churches c           ON c.id = pc.church_id
WHERE pc.church_id = current_church_id() AND my_person_id() IS NOT NULL
  AND pc.is_active AND (pc.end_date IS NULL OR pc.end_date >= (now() AT TIME ZONE c.timezone)::date);

CREATE OR REPLACE FUNCTION make_my_pledge(p_campaign_id uuid, p_amount numeric,
                                          p_frequency text DEFAULT 'once', p_due_date date DEFAULT NULL,
                                          p_note text DEFAULT NULL) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_me uuid := my_person_id(); v_id uuid;
BEGIN
    IF v_me IS NULL THEN RAISE EXCEPTION 'You do not have member access in this church'; END IF;
    IF p_amount IS NULL OR p_amount <= 0 OR p_amount <> round(p_amount, 2) THEN
        RAISE EXCEPTION 'The amount must be more than 0 with at most 2 decimals';
    END IF;
    IF p_due_date IS NOT NULL AND p_due_date < church_today() THEN
        RAISE EXCEPTION 'The due date cannot be in the past';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pledge_campaigns WHERE id = p_campaign_id AND church_id = current_church_id()
                   AND is_active AND (end_date IS NULL OR end_date >= church_today())) THEN
        RAISE EXCEPTION 'That campaign is not open for pledges';
    END IF;
    IF EXISTS (SELECT 1 FROM pledges WHERE church_id = current_church_id() AND campaign_id = p_campaign_id
               AND person_id = v_me AND status = 'active') THEN
        RAISE EXCEPTION 'You already have a pledge to this campaign; change it, or ask the office if it is locked';
    END IF;
    INSERT INTO pledges (church_id, campaign_id, person_id, amount, frequency, pledge_date, due_date, notes,
                         entered_via, entered_by)
    VALUES (current_church_id(), p_campaign_id, v_me, p_amount, coalesce(p_frequency, 'once'), church_today(),
            p_due_date, nullif(btrim(p_note), ''), 'member_app', current_app_user_id())
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

-- Change or cancel (p_cancel => true) the member's own pledge while it is not locked
CREATE OR REPLACE FUNCTION change_my_pledge(p_pledge_id uuid, p_amount numeric DEFAULT NULL,
                                            p_frequency text DEFAULT NULL, p_due_date date DEFAULT NULL,
                                            p_cancel boolean DEFAULT false) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_me uuid := my_person_id(); pl pledges;
BEGIN
    IF v_me IS NULL THEN RAISE EXCEPTION 'You do not have member access in this church'; END IF;
    SELECT * INTO pl FROM pledges WHERE id = p_pledge_id AND church_id = current_church_id()
       AND person_id = v_me FOR UPDATE;
    IF pl.id IS NULL THEN RAISE EXCEPTION 'No pledge of yours with that id'; END IF;
    IF pledge_is_locked(pl.id) THEN
        RAISE EXCEPTION 'This pledge is locked; ask the church office to change it';
    END IF;
    IF p_amount IS NOT NULL AND (p_amount <= 0 OR p_amount <> round(p_amount, 2)) THEN
        RAISE EXCEPTION 'The amount must be more than 0 with at most 2 decimals';
    END IF;
    IF p_due_date IS NOT NULL AND p_due_date < church_today() THEN
        RAISE EXCEPTION 'The due date cannot be in the past';
    END IF;
    UPDATE pledges
       SET amount    = coalesce(p_amount, amount),
           frequency = coalesce(p_frequency, frequency),
           due_date  = coalesce(p_due_date, due_date),
           status    = CASE WHEN p_cancel THEN 'cancelled' ELSE status END
     WHERE id = pl.id;
END $$;

-- v_my_pledges (part 9) gains who entered it and whether it is locked
CREATE OR REPLACE VIEW v_my_pledges AS
SELECT pl.id AS pledge_id, pl.person_id, pc.name AS campaign, pl.amount AS pledged,
       coalesce(paid.amount, 0) AS paid, pl.amount - coalesce(paid.amount, 0) AS outstanding,
       pl.frequency, pl.pledge_date, pl.due_date, pl.status,
       pl.entered_via, pledge_is_locked(pl.id) AS locked, pl.confirmed_at
FROM (SELECT my_person_id() AS person_id) v
JOIN pledges pl          ON pl.church_id = current_church_id() AND pl.person_id = v.person_id
JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
LEFT JOIN LATERAL (
    SELECT sum(rl.amount) AS amount FROM receipt_lines rl
    JOIN receipts r ON r.id = rl.receipt_id AND r.status IN ('issued', 'void_requested')
    WHERE rl.pledge_id = pl.id) paid ON true;


-- =============================================================================
-- 2. THE OFFICE (app_user)
-- =============================================================================
-- Confirm a pledge a member entered: it locks. Needs 'receipts.create'.
CREATE OR REPLACE FUNCTION confirm_pledge(p_pledge_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF NOT has_permission('receipts.create') THEN
        RAISE EXCEPTION 'You do not have permission to confirm pledges';
    END IF;
    UPDATE pledges SET confirmed_by = current_app_user_id(), confirmed_at = now()
     WHERE id = p_pledge_id AND entered_via = 'member_app' AND confirmed_at IS NULL AND status = 'active';
    IF NOT FOUND THEN RAISE EXCEPTION 'No unconfirmed member pledge with that id'; END IF;
END $$;

-- Pledges members entered in the app, newest first in the app
CREATE VIEW v_member_app_pledges WITH (security_invoker = true) AS
SELECT pl.church_id, pl.id AS pledge_id, pl.person_id, p.member_number,
       trim(p.first_name || ' ' || p.last_name) AS member_name, pc.name AS campaign,
       pl.amount, pl.frequency, pl.pledge_date, pl.due_date, pl.status, pl.notes,
       pl.entered_at, pl.confirmed_at, cu.full_name AS confirmed_by_name,
       pledge_is_locked(pl.id) AS locked,
       (pl.confirmed_at IS NULL AND NOT pledge_is_locked(pl.id)) AS awaiting_confirmation
FROM pledges pl
JOIN people p            ON p.id = pl.person_id
JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
LEFT JOIN users cu       ON cu.id = pl.confirmed_by
WHERE pl.entered_via = 'member_app';


-- =============================================================================
-- 3. Subscription lock, grants
-- =============================================================================
-- the member functions write as the table owner and skip row-level security
CREATE TRIGGER trg_subscription_guard BEFORE INSERT OR UPDATE ON pledges
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();

REVOKE EXECUTE ON FUNCTION pledge_is_locked(uuid),
    make_my_pledge(uuid, numeric, text, date, text),
    change_my_pledge(uuid, numeric, text, date, boolean) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION pledge_is_locked(uuid), confirm_pledge(uuid) TO app_user;
GRANT SELECT ON v_member_app_pledges TO app_user;
GRANT SELECT ON v_my_campaigns TO member_app;
GRANT EXECUTE ON FUNCTION pledge_is_locked(uuid), make_my_pledge(uuid, numeric, text, date, text),
    change_my_pledge(uuid, numeric, text, date, boolean) TO member_app;
