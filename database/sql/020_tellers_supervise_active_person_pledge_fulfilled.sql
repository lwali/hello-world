-- =============================================================================
-- SDA Church Treasury App — Part 20: three recommendations of the process flow
-- review that needed no decision (approved 9 December 2026).
-- Target: PostgreSQL 14+ (tested on 16). Run after 019.
--
-- Finding 5.  A separate permission to supervise tellers: 'tellers.supervise'.
--             Until now 'receipts.void.approve' doubled as the supervisor
--             flag. Closing another teller's day, seeing another teller's
--             closing position, printing other tellers' receipts, and sending
--             or resending another teller's messages now ask for
--             'tellers.supervise'. Approving a receipt void still asks for
--             'receipts.void.approve', so a church can give one without the
--             other. The permission is in part 2's list and the checks are
--             in parts 6, 8 and 16; this part gives it to every role that
--             already had 'receipts.void.approve', so nobody loses anything.
-- Finding 13. One rule for who counts as an active person: people.is_active.
--             Active = not archived, no date of death, and status member or
--             non-member (attender, child, visitor). The people search, the
--             member login, self sign-up and the office's sign-up queue all
--             use it. A membership change is recorded as a membership event,
--             and the event sets the status: baptism, profession of faith,
--             transfer in and reinstatement make a member; transfer out,
--             removal and death set those statuses (death also fills the
--             date of death). The status is no longer typed in directly; a
--             mistake is put right with correct_membership_status(), with a
--             reason.
-- Finding 15. A pledge becomes 'fulfilled' when the receipts against it reach
--             the pledged amount, and goes back to 'active' if a void or a
--             larger pledged amount leaves it short again. (The other half of
--             finding 15, one word per idea on the screens, is a glossary in
--             the README; the database keeps its own words.)
-- =============================================================================


-- =============================================================================
-- 1. SUPERVISE TELLERS (finding 5)
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('tellers.supervise', 'receipts', 'Supervise tellers: close another teller''s day, see their closing position, print and send their receipts'' messages')
ON CONFLICT (code) DO NOTHING;

-- every role that could supervise until now keeps doing so
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT rp.church_id, rp.role_id, 'tellers.supervise'
FROM role_permissions rp WHERE rp.permission_code = 'receipts.void.approve'
ON CONFLICT DO NOTHING;


-- =============================================================================
-- 2. ONE RULE FOR AN ACTIVE PERSON (finding 13)
-- =============================================================================
ALTER TABLE people
    ADD COLUMN is_active boolean GENERATED ALWAYS AS (
        NOT is_archived AND date_of_death IS NULL
        AND membership_status IN ('member'::membership_status_type, 'non_member'::membership_status_type)
    ) STORED;
COMMENT ON COLUMN people.is_active IS
    'The one rule for an active person: not archived, not deceased, status member or non_member';
CREATE INDEX people_church_active_idx ON people (church_id) WHERE is_active;

-- ---- the rule's users, re-created to read people.is_active -------------------
-- Replaces part 1's function (also leaves out a person with a date of death)
CREATE OR REPLACE FUNCTION search_people(
    p_query            text,
    p_limit            int     DEFAULT 10,
    p_include_inactive boolean DEFAULT false
) RETURNS TABLE (
    person_id          uuid,
    member_number      text,
    full_name          text,
    preferred_name     text,
    membership_status  membership_status_type,
    phone_mobile       text,
    birth_year         int,
    household_name     text,
    match_kind         text,      -- member_number | phone | name_start | name_part | similar
    score              real       -- 0..1 closeness of the name to the query
)
LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_church  uuid   := current_church_id();
    v_q       text   := lower(btrim(regexp_replace(coalesce(p_query, ''), '\s+', ' ', 'g')));
    v_tokens  text[];
    v_main    text;           -- longest word, used to hit the trigram index
    v_digits  text;
    v_is_num  boolean;
BEGIN
    IF v_church IS NULL OR length(v_q) < 2 THEN
        RETURN;
    END IF;

    -- escape LIKE wildcards the user may type
    SELECT array_agg(replace(replace(replace(t, '\', '\\'), '%', '\%'), '_', '\_'))
      INTO v_tokens
      FROM unnest(string_to_array(v_q, ' ')) AS t;
    SELECT t INTO v_main FROM unnest(v_tokens) AS t ORDER BY length(t) DESC LIMIT 1;

    -- A query made of digits, spaces, + and - is treated as a phone number too.
    -- A leading 0 is dropped so '0712...' matches '+255712...'.
    v_is_num := v_q ~ '^[0-9 +\-]+$';
    v_digits := regexp_replace(regexp_replace(v_q, '[^0-9]', '', 'g'), '^0', '');

    RETURN QUERY
    SELECT p.id,
           p.member_number,
           concat_ws(' ', p.first_name, nullif(btrim(p.middle_name), ''), p.last_name),
           p.preferred_name,
           p.membership_status,
           p.phone_mobile,
           extract(year FROM p.date_of_birth)::int,
           hh.name,
           m.kind,
           m.sim
    FROM people p
    CROSS JOIN LATERAL (
        SELECT NOT EXISTS (SELECT 1 FROM unnest(v_tokens) t
                            WHERE p.search_text NOT LIKE '%' || t || '%')        AS all_parts,
               NOT EXISTS (SELECT 1 FROM unnest(v_tokens) t
                            WHERE ' ' || p.search_text NOT LIKE '% ' || t || '%') AS all_starts,
               (v_is_num AND length(v_digits) >= 3
                         AND p.phone_digits LIKE '%' || v_digits || '%')         AS phone_hit,
               word_similarity(v_q, p.search_text)                              AS sim,
               -- the words typed start the person's own names, in the order typed
               -- (so 'jum mwa' puts Juma Mwakalinga ahead of Rehema Juma Kileo,
               -- whose maiden name is Mwakyusa)
               ' ' || n.main LIKE '% ' || array_to_string(v_tokens, '% ') || '%'  AS in_order,
               NOT EXISTS (SELECT 1 FROM unnest(v_tokens) t
                            WHERE ' ' || n.main NOT LIKE '% ' || t || '%')        AS main_starts,
               word_similarity(v_q, n.main)                                     AS name_sim
        FROM (SELECT lower(concat_ws(' ', p.preferred_name, p.first_name,
                                     p.middle_name, p.last_name)) AS main) n
    ) x
    CROSS JOIN LATERAL (
        SELECT CASE
                 WHEN lower(p.member_number) = v_q THEN 'member_number'
                 WHEN x.phone_hit                  THEN 'phone'
                 WHEN x.all_starts                 THEN 'name_start'
                 WHEN x.all_parts                  THEN 'name_part'
                 ELSE 'similar'
               END AS kind,
               x.sim
    ) m
    LEFT JOIN LATERAL (
        SELECT h.name
        FROM household_members hm
        JOIN households h ON h.church_id = hm.church_id AND h.id = hm.household_id
        WHERE hm.church_id = p.church_id AND hm.person_id = p.id
          AND hm.is_primary AND hm.end_date IS NULL
        LIMIT 1
    ) hh ON true
    WHERE p.church_id = v_church
      AND (p_include_inactive
           OR p.is_active)
      AND (    p.search_text LIKE '%' || v_main || '%'                         -- trigram index
           OR  v_q <% p.search_text                                            -- trigram index (fuzzy)
           OR (v_is_num AND length(v_digits) >= 3
                        AND p.phone_digits LIKE '%' || v_digits || '%'))       -- trigram index
      AND (x.all_parts OR x.phone_hit OR x.sim >= 0.6)
    ORDER BY CASE m.kind WHEN 'member_number' THEN 0 WHEN 'phone' THEN 1
                         WHEN 'name_start' THEN 2 WHEN 'name_part' THEN 3 ELSE 4 END,
             p.is_active DESC,
             x.in_order DESC,
             x.main_starts DESC,
             x.name_sim DESC,
             m.sim DESC,
             p.last_name, p.first_name
    LIMIT greatest(coalesce(p_limit, 10), 1);
END $$;

-- Replaces part 9's function
CREATE OR REPLACE FUNCTION grant_member_login(p_person_id uuid, p_user_id uuid) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE v_id uuid; p people;
BEGIN
    IF NOT has_permission('members.portal') THEN
        RAISE EXCEPTION 'You do not have permission to give members a login';
    END IF;
    SELECT * INTO p FROM people WHERE id = p_person_id AND church_id = current_church_id();
    IF p.id IS NULL THEN RAISE EXCEPTION 'Person % is not in this church', p_person_id; END IF;
    IF NOT p.is_active THEN
        RAISE EXCEPTION 'This person is archived, deceased, transferred out or removed';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM users WHERE id = p_user_id AND is_active) THEN
        RAISE EXCEPTION 'Login % does not exist or is not active', p_user_id;
    END IF;
    IF EXISTS (SELECT 1 FROM member_logins WHERE church_id = current_church_id()
               AND person_id = p_person_id AND status <> 'revoked') THEN
        RAISE EXCEPTION 'This person already has a member login; revoke it first';
    END IF;
    IF EXISTS (SELECT 1 FROM member_logins WHERE church_id = current_church_id()
               AND user_id = p_user_id AND status <> 'revoked') THEN
        RAISE EXCEPTION 'This login is already linked to another person in this church';
    END IF;
    INSERT INTO member_logins (church_id, user_id, person_id, granted_by)
    VALUES (current_church_id(), p_user_id, p_person_id, current_app_user_id())
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

-- Replace part 15's functions
CREATE OR REPLACE FUNCTION my_person_id() RETURNS uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT ml.person_id
    FROM member_logins ml
    JOIN users    u ON u.id = ml.user_id
    JOIN churches c ON c.id = ml.church_id
    JOIN people   p ON p.id = ml.person_id
    WHERE ml.church_id = current_church_id()
      AND ml.user_id   = current_app_user_id()
      AND ml.status = 'active' AND u.is_active AND c.is_active
      AND p.is_active
$$;

CREATE OR REPLACE FUNCTION member_churches()
RETURNS TABLE (church_id uuid, church_name text, person_id uuid, person_name text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT c.id, c.name, p.id, trim(coalesce(p.preferred_name, p.first_name) || ' ' || p.last_name)
    FROM member_logins ml
    JOIN users    u ON u.id = ml.user_id
    JOIN churches c ON c.id = ml.church_id
    JOIN people   p ON p.id = ml.person_id
    WHERE ml.user_id = current_app_user_id() AND ml.status = 'active'
      AND u.is_active AND c.is_active AND p.is_active
    ORDER BY c.name
$$;

-- Replace part 11's functions and view (the office's queue now lists active people only)
CREATE OR REPLACE FUNCTION signup_candidates(p_church_id uuid, p_phone_key text)
RETURNS TABLE (person_id uuid, person_name text, member_number text, can_link boolean, has_login boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT p.id, trim(p.first_name || ' ' || p.last_name), p.member_number,
           p.is_active,
           EXISTS (SELECT 1 FROM member_logins ml WHERE ml.church_id = p.church_id
                   AND ml.person_id = p.id AND ml.status <> 'revoked')
    FROM people p
    WHERE p.church_id = p_church_id
      AND length(p_phone_key) = 9
      AND (   (p.phone_digits LIKE '%' || p_phone_key || '%'              -- trigram index, then exact
               AND p_phone_key IN (phone_key(p.phone_mobile), phone_key(p.phone_alt)))
           OR EXISTS (SELECT 1 FROM contact_points cp
                      WHERE cp.church_id = p.church_id AND cp.person_id = p.id AND cp.channel = 'sms'
                        AND cp.opted_out_at IS NULL AND phone_key(cp.address) = p_phone_key))
$$;

CREATE OR REPLACE FUNCTION complete_member_signup(p_request_id uuid, p_person_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE r member_signup_requests; p people;
BEGIN
    IF NOT has_permission('members.portal') THEN
        RAISE EXCEPTION 'You do not have permission to complete member sign-ups';
    END IF;
    SELECT * INTO r FROM member_signup_requests
     WHERE id = p_request_id AND church_id = current_church_id() FOR UPDATE;
    IF r.id IS NULL OR r.status <> 'office_review' THEN
        RAISE EXCEPTION 'No sign-up waiting for the office with that id';
    END IF;
    SELECT * INTO p FROM people WHERE id = p_person_id AND church_id = current_church_id();
    IF p.id IS NULL OR NOT p.is_active THEN
        RAISE EXCEPTION 'Person % cannot be given a member login', p_person_id;
    END IF;
    IF EXISTS (SELECT 1 FROM member_logins WHERE church_id = r.church_id AND person_id = p_person_id
               AND status <> 'revoked') THEN
        RAISE EXCEPTION 'This person already has a member login; revoke it first';
    END IF;
    PERFORM link_signup(r, p_person_id, current_app_user_id());
    UPDATE member_signup_requests
       SET status = 'completed', person_id = p_person_id,
           reviewed_by = current_app_user_id(), reviewed_at = now()
     WHERE id = r.id;
END $$;

CREATE OR REPLACE VIEW v_member_signup_requests AS
SELECT s.church_id, s.id AS request_id, s.status, s.phone, s.claimed_name, s.created_at, s.verified_at,
       s.user_id, s.person_id, trim(p.first_name || ' ' || p.last_name) AS linked_person_name,
       s.reviewed_by, s.reviewed_at, s.review_note,
       -- the same match as signup_candidates(), written out because app_user may not run that function
       (SELECT jsonb_agg(jsonb_build_object('person_id', c.id, 'name', trim(c.first_name || ' ' || c.last_name),
                                            'member_number', c.member_number,
                                            'has_login', EXISTS (SELECT 1 FROM member_logins ml
                                                                 WHERE ml.church_id = c.church_id
                                                                   AND ml.person_id = c.id AND ml.status <> 'revoked'))
                         ORDER BY c.first_name, c.last_name)
          FROM people c
         WHERE c.church_id = s.church_id AND c.is_active
           AND (   (c.phone_digits LIKE '%' || s.phone_key || '%'
                    AND s.phone_key IN (phone_key(c.phone_mobile), phone_key(c.phone_alt)))
                OR EXISTS (SELECT 1 FROM contact_points cp
                           WHERE cp.church_id = c.church_id AND cp.person_id = c.id AND cp.channel = 'sms'
                             AND cp.opted_out_at IS NULL AND phone_key(cp.address) = s.phone_key))) AS phone_matches
FROM member_signup_requests s
LEFT JOIN people p ON p.id = s.person_id
WHERE s.church_id = current_church_id() AND has_permission('members.portal')
  AND s.status NOT IN ('code_sent', 'expired', 'locked');

-- ---- a membership event sets the status --------------------------------------
-- The latest event by date decides; an older event entered late (history
-- being typed in) does not change the status.
CREATE OR REPLACE FUNCTION membership_events_set_status() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_status membership_status_type;
BEGIN
    IF EXISTS (SELECT 1 FROM membership_events e
               WHERE e.church_id = NEW.church_id AND e.person_id = NEW.person_id
                 AND e.id <> NEW.id AND e.event_date > NEW.event_date) THEN
        RETURN NEW;
    END IF;
    v_status := CASE NEW.event_type
                    WHEN 'transfer_out' THEN 'transferred_out'
                    WHEN 'removal'      THEN 'removed'
                    WHEN 'death'        THEN 'deceased'
                    ELSE 'member' END;      -- baptism, profession of faith, transfer in, reinstatement
    PERFORM set_config('app.membership_event', 'on', true);
    UPDATE people
       SET membership_status = v_status,
           date_of_death = CASE WHEN NEW.event_type = 'death' THEN coalesce(date_of_death, NEW.event_date)
                                ELSE date_of_death END
     WHERE church_id = NEW.church_id AND id = NEW.person_id
       AND (membership_status <> v_status OR (NEW.event_type = 'death' AND date_of_death IS NULL));
    PERFORM set_config('app.membership_event', 'off', true);
    RETURN NEW;
END $$;
CREATE TRIGGER trg_membership_events_set_status AFTER INSERT ON membership_events
    FOR EACH ROW EXECUTE FUNCTION membership_events_set_status();

ALTER TABLE membership_events ALTER COLUMN recorded_by SET DEFAULT current_app_user_id();

-- The status of an existing person changes only through an event or the
-- correction step. A new person is entered with the status they have (for
-- example when the members' list is loaded), and the platform operator with
-- no user set (migrations, imports) is not held to this.
CREATE OR REPLACE FUNCTION people_status_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.membership_status IS DISTINCT FROM OLD.membership_status
       AND current_app_user_id() IS NOT NULL
       AND coalesce(current_setting('app.membership_event', true), '') <> 'on' THEN
        RAISE EXCEPTION 'A membership status changes by recording a membership event (baptism, profession of faith, transfer, removal, reinstatement, death); to put right a mistake use correct_membership_status()';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_people_status_guard BEFORE UPDATE OF membership_status ON people
    FOR EACH ROW EXECUTE FUNCTION people_status_guard();

-- Put right a status entered by mistake (no event took place). Needs
-- 'members.manage' and a reason; the change is in the audit log with it.
CREATE OR REPLACE FUNCTION correct_membership_status(p_person_id uuid, p_status membership_status_type,
                                                     p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_old membership_status_type;
BEGIN
    PERFORM require_permission('members.manage', 'correct a membership status');
    IF nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason for correcting the membership status';
    END IF;
    SELECT membership_status INTO v_old FROM people
     WHERE id = p_person_id AND church_id = current_church_id() FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Person % is not in this church', p_person_id; END IF;
    IF v_old = p_status THEN RETURN; END IF;
    PERFORM set_config('app.membership_event', 'on', true);
    UPDATE people SET membership_status = p_status,
                      notes = concat_ws(E'\n', notes, format('Status corrected from %s to %s on %s: %s',
                                                             v_old, p_status, church_today(), btrim(p_reason)))
     WHERE id = p_person_id AND church_id = current_church_id();
    PERFORM set_config('app.membership_event', 'off', true);
END $$;


-- =============================================================================
-- 3. A PLEDGE IS FULFILLED WHEN IT IS PAID IN FULL (finding 15)
-- =============================================================================
-- Paid = the lines of issued receipts (and receipts whose void is only
-- requested) that name the pledge, as in v_pledge_progress.
CREATE OR REPLACE FUNCTION pledge_refresh_status(p_pledge_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE pl pledges; v_paid numeric;
BEGIN
    SELECT * INTO pl FROM pledges WHERE id = p_pledge_id FOR UPDATE;
    IF pl.id IS NULL OR pl.status = 'cancelled' THEN RETURN; END IF;
    SELECT coalesce(sum(rl.amount), 0) INTO v_paid
    FROM receipt_lines rl JOIN receipts r ON r.id = rl.receipt_id
    WHERE rl.pledge_id = pl.id AND r.status IN ('issued', 'void_requested');
    IF (pl.status = 'active' AND v_paid >= pl.amount) OR (pl.status = 'fulfilled' AND v_paid < pl.amount) THEN
        PERFORM set_config('app.pledge_refresh', 'on', true);
        UPDATE pledges SET status = CASE WHEN v_paid >= pl.amount THEN 'fulfilled' ELSE 'active' END
         WHERE id = pl.id;
        PERFORM set_config('app.pledge_refresh', 'off', true);
    END IF;
END $$;
REVOKE EXECUTE ON FUNCTION pledge_refresh_status(uuid) FROM PUBLIC;

-- a receipt is issued or voided: look again at the pledges on its lines
CREATE OR REPLACE FUNCTION receipts_refresh_pledges() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM pledge_refresh_status(x.pledge_id)
    FROM (SELECT DISTINCT pledge_id FROM receipt_lines
          WHERE receipt_id = NEW.id AND pledge_id IS NOT NULL ORDER BY pledge_id) x;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_receipts_refresh_pledges AFTER UPDATE OF status ON receipts
    FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
    EXECUTE FUNCTION receipts_refresh_pledges();

-- the pledged amount is changed: look again. Nobody sets 'fulfilled' by hand.
CREATE OR REPLACE FUNCTION pledges_fulfilled_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF coalesce(current_setting('app.pledge_refresh', true), '') = 'on' THEN RETURN NEW; END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status = 'fulfilled' THEN
            RAISE EXCEPTION 'A pledge becomes fulfilled by itself when it is paid in full';
        END IF;
    ELSIF NEW.status IS DISTINCT FROM OLD.status AND 'fulfilled' IN (NEW.status, OLD.status)
          AND NOT (OLD.status = 'fulfilled' AND NEW.status = 'cancelled') THEN
        RAISE EXCEPTION 'A pledge becomes fulfilled by itself when it is paid in full, and active again if a receipt is voided';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_pledges_fulfilled_guard BEFORE INSERT OR UPDATE ON pledges
    FOR EACH ROW EXECUTE FUNCTION pledges_fulfilled_guard();

CREATE OR REPLACE FUNCTION pledges_amount_refresh() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    PERFORM pledge_refresh_status(NEW.id);
    RETURN NULL;
END $$;
CREATE TRIGGER trg_pledges_amount_refresh AFTER UPDATE OF amount ON pledges
    FOR EACH ROW WHEN (OLD.amount IS DISTINCT FROM NEW.amount)
    EXECUTE FUNCTION pledges_amount_refresh();

-- The subscription lock on pledges (part 14) lets this one change through, so
-- a void decided in the 14 days after a lapse (part 18) still sets the pledge back.
CREATE OR REPLACE FUNCTION pledges_subscription_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF coalesce(current_setting('app.pledge_refresh', true), '') = 'on'
       AND church_access(NEW.church_id) = 'finish_only' THEN
        RETURN NEW;
    END IF;
    IF church_access(NEW.church_id) <> 'full' THEN
        RAISE EXCEPTION 'This church has no active platform subscription; it can only read its records';
    END IF;
    RETURN NEW;
END $$;
DROP TRIGGER trg_subscription_guard ON pledges;
CREATE TRIGGER trg_subscription_guard BEFORE INSERT OR UPDATE ON pledges
    FOR EACH ROW EXECUTE FUNCTION pledges_subscription_guard();

-- pledges already paid in full when this part is installed
DO $$ DECLARE r record; BEGIN
    FOR r IN SELECT id FROM pledges WHERE status = 'active' LOOP
        PERFORM pledge_refresh_status(r.id);
    END LOOP;
END $$;


-- =============================================================================
-- 4. GRANTS
-- =============================================================================
GRANT EXECUTE ON FUNCTION correct_membership_status(uuid, membership_status_type, text) TO app_user;
