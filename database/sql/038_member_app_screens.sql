-- =============================================================================
-- SDA Church Treasury App — Part 38: what the member app's screens need.
-- Target: PostgreSQL 14+ (tested on 16). Run after 037.
--
-- Written with the Phase 7 screens (the member app, a PWA, and the staff
-- screens that answer it). Parts 9, 10, 11, 13 and 14 already hold the member's
-- logins, own records, collections, chat, sign-up, statement and pledges. The
-- screens showed what was still missing:
--
-- 1. CHOOSING A CHURCH TO SIGN UP IN. The member app reads no table, so it
--    could not list the churches. signup_churches() lists the active churches
--    that take sign-ups in the app: code, name and language, nothing else.
--
-- 2. A FORGOTTEN PASSWORD. A member's login has no email address, so the
--    staff's reset link by email cannot reach them. A member now sets a new
--    password with a code sent to their phone:
--      request_member_password_reset(phone)       always answers the same way
--          (a request id), whatever the number is. A code goes by SMS only when
--          the number is the username of an active login that is a member
--          somewhere and is not staff of any church or a platform admin: staff
--          keep the reset link by email.
--      reset_member_password(request, code, hash) checks the code (10 minutes,
--          once, 5 tries) and sets the password hash the sign-in service made.
--    The code waits in member_signup_requests (purpose = 'password_reset'), so
--    it is sent, wiped, limited and counted exactly like a sign-up code and the
--    platform pays for it. The office's sign-up queue shows sign-ups only.
--
-- 3. THE FRAME OF THE MEMBER APP. member_frame() gives, in one row, what every
--    member screen shows: the church (name, currency, time zone, today), the
--    language (the login's own choice, else the church's), the member's name
--    and number, whether the church's subscription lets them send anything,
--    and how many chat messages are unread and gifts still wait for a teller.
--
-- 4. A MEMBER'S OWN CONTACT DETAILS (the plan's open question; built so the
--    church can turn it off). update_my_contact(...) lets a member change the
--    name they like to be called, their email, their other phone, their
--    address and whether they want a paper receipt. It does not change the
--    mobile number: that number is how they sign in and where their codes and
--    receipts go, so the office changes it. Their names, date of birth and
--    membership stay with the Clerk too. Every change is in the audit log, and
--    a line in the member's chat tells the office what was changed.
--    Church setting 'member_portal.edit_contact' = false turns it off.
--
-- 5. THE OFFICE'S LIST OF MEMBER LOGINS. v_member_logins: each member login of
--    the church with the person, the phone it signs in with, its state and
--    when it was last used. Needs 'members.portal', like the steps that give,
--    suspend and revoke a login (part 9).
--
-- 6. v_my_pledges gains the campaign and its giving category, so a gift entered
--    in the app can be put towards a pledge. v_my_groups, which failed for
--    every member (it called a function that reads a table), is put right.
--
-- Not in the database: a push message when the office replies (the plan's
-- other open question). The member app shows the unread count; nothing is
-- sent to the phone. See docs/member-app.md.
-- =============================================================================


-- =============================================================================
-- 1. CHURCHES THAT TAKE SIGN-UPS
-- =============================================================================
CREATE OR REPLACE FUNCTION signup_churches()
RETURNS TABLE (church_code text, church_name text, language text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT c.code, c.name, c.default_language
    FROM churches c
    WHERE c.is_active
      AND (church_setting(c.id, 'member_portal.self_signup', 'true'))::text::boolean
      AND (church_has_service(c.id, 'platform')
           OR coalesce((SELECT value #>> '{}' FROM platform_settings WHERE key = 'subscriptions.lapsed_access'),
                       'read_only') = 'full')
    ORDER BY c.name
$$;


-- =============================================================================
-- 2. A NEW PASSWORD BY A CODE ON THE PHONE
-- =============================================================================
ALTER TABLE member_signup_requests
    ADD COLUMN purpose text NOT NULL DEFAULT 'signup' CHECK (purpose IN ('signup', 'password_reset'));

ALTER TABLE member_signup_requests DROP CONSTRAINT member_signup_requests_status_check;
ALTER TABLE member_signup_requests ADD CONSTRAINT member_signup_requests_status_check CHECK (status IN (
    'code_sent', 'linked', 'already_linked', 'office_review', 'completed', 'rejected', 'expired', 'locked',
    'password_set'));        -- a password reset whose code was right

-- Step 1. Returns a request id whatever the number is.
CREATE OR REPLACE FUNCTION request_member_password_reset(p_phone text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_phone text := regexp_replace(coalesce(p_phone, ''), '[\s()-]', '', 'g');
    v_key   text;
    v_id    uuid := gen_random_uuid();
    v_code  text;
    u       users;
    c       churches;
BEGIN
    IF v_phone !~ '^\+[1-9][0-9]{7,14}$' THEN
        RAISE EXCEPTION 'Enter the phone number in international form, such as +255712345678';
    END IF;
    v_key  := phone_key(v_phone);
    v_code := lpad((floor(random() * 1000000))::int::text, 6, '0');

    SELECT * INTO u FROM users WHERE username = v_phone AND is_active;
    -- the church the code is sent for: the first where this login is a member
    SELECT ch.* INTO c
    FROM member_logins ml JOIN churches ch ON ch.id = ml.church_id AND ch.is_active
    WHERE ml.user_id = u.id AND ml.status = 'active'
    ORDER BY ml.granted_at LIMIT 1;

    PERFORM pg_advisory_xact_lock(hashtext('member_password_reset:' || v_key));
    IF u.id IS NULL OR c.id IS NULL OR u.is_platform_admin
       OR EXISTS (SELECT 1 FROM church_users cu WHERE cu.user_id = u.id AND cu.is_active)
       -- the same limits as sign-up codes: 3 an hour and 6 a day for one number
       OR (SELECT count(*) FROM member_signup_requests WHERE phone_key = v_key
             AND created_at > now() - interval '1 hour') >= 3
       OR (SELECT count(*) FROM member_signup_requests WHERE phone_key = v_key
             AND created_at > now() - interval '1 day') >= 6 THEN
        PERFORM crypt(v_code, gen_salt('bf', 8));      -- the same work, so the answer takes as long
        RETURN v_id;                                   -- the same answer; nothing is sent
    END IF;

    -- an earlier reset code for this number stops working
    UPDATE member_signup_requests
       SET status = 'expired', code_hash = NULL,
           sms_body = NULL, sms_status = CASE WHEN sms_status IN ('queued', 'sending') THEN 'expired' ELSE sms_status END
     WHERE phone_key = v_key AND status = 'code_sent' AND purpose = 'password_reset';

    INSERT INTO member_signup_requests (id, church_id, phone, phone_key, purpose, user_id, code_hash, sms_body, sms_sender_id)
    VALUES (v_id, c.id, v_phone, v_key, 'password_reset', u.id, crypt(v_code, gen_salt('bf', 8)),
            CASE WHEN c.default_language = 'sw'
                 THEN v_code || ' ni namba yako ya kuweka nenosiri jipya la programu ya ' || c.name
                      || '. Inaisha baada ya dakika 10. Usimpe mtu yeyote.'
                 ELSE v_code || ' is your code to set a new password for the ' || c.name
                      || ' member app. It expires in 10 minutes. Do not share it.' END,
            sms_sender_id_for(c.id));
    RETURN v_id;
END $$;

-- Step 2. outcome: 'password_set', or 'wrong_code', 'expired', 'locked'.
-- Wrong codes are counted (5 tries), so this returns rather than raises.
CREATE OR REPLACE FUNCTION reset_member_password(p_request_id uuid, p_code text, p_password_hash text)
RETURNS TABLE (outcome text, attempts_left int)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE r member_signup_requests;
BEGIN
    IF coalesce(p_password_hash, '') !~ '^\$(argon2id|2[aby])\$' THEN
        RAISE EXCEPTION 'A password hash (argon2id or bcrypt) is needed to set the password';
    END IF;
    SELECT * INTO r FROM member_signup_requests WHERE id = p_request_id FOR UPDATE;
    -- unknown, used, replaced or locked requests all answer 'expired'
    IF r.id IS NULL OR r.status <> 'code_sent' OR r.purpose <> 'password_reset' THEN
        RETURN QUERY SELECT 'expired'::text, 0;
        RETURN;
    END IF;
    IF r.code_expires_at <= now() THEN
        UPDATE member_signup_requests
           SET status = 'expired', code_hash = NULL, sms_body = NULL,
               sms_status = CASE WHEN sms_status IN ('queued', 'sending') THEN 'expired' ELSE sms_status END
         WHERE id = r.id;
        RETURN QUERY SELECT 'expired'::text, 0;
        RETURN;
    END IF;
    IF p_code IS NULL OR crypt(p_code, r.code_hash) <> r.code_hash THEN
        UPDATE member_signup_requests
           SET attempts = attempts + 1,
               status    = CASE WHEN attempts + 1 >= 5 THEN 'locked' ELSE status END,
               code_hash = CASE WHEN attempts + 1 >= 5 THEN NULL ELSE code_hash END
         WHERE id = r.id;
        RETURN QUERY SELECT CASE WHEN r.attempts + 1 >= 5 THEN 'locked' ELSE 'wrong_code' END::text,
                            greatest(4 - r.attempts, 0);
        RETURN;
    END IF;

    UPDATE users
       SET password_hash = p_password_hash, must_change_password = false, password_changed_at = now(),
           failed_login_count = 0, locked_until = NULL
     WHERE id = r.user_id;
    UPDATE member_signup_requests
       SET status = 'password_set', code_hash = NULL, verified_at = now()
     WHERE id = r.id;
    RETURN QUERY SELECT 'password_set'::text, NULL::int;
END $$;

-- A sign-up is checked with verify_member_signup only; a reset code is not a
-- sign-up code. (Part 11's function, with that one check added.)
CREATE OR REPLACE FUNCTION verify_member_signup(p_request_id uuid, p_code text,
                                                p_password_hash text DEFAULT NULL, p_full_name text DEFAULT NULL)
RETURNS TABLE (outcome text, attempts_left int, user_id uuid, church_id uuid, person_name text)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    r        member_signup_requests;
    v_user   uuid;
    v_all    int;
    v_cand   record;
    v_status text;
    v_new    boolean := false;
BEGIN
    SELECT * INTO r FROM member_signup_requests WHERE id = p_request_id FOR UPDATE;
    -- unknown, used, replaced or locked requests all answer 'expired'
    IF r.id IS NULL OR r.status <> 'code_sent' OR r.purpose <> 'signup' THEN
        RETURN QUERY SELECT 'expired'::text, 0, NULL::uuid, NULL::uuid, NULL::text;
        RETURN;
    END IF;
    IF r.code_expires_at <= now() THEN
        UPDATE member_signup_requests
           SET status = 'expired', code_hash = NULL, sms_body = NULL,
               sms_status = CASE WHEN sms_status IN ('queued', 'sending') THEN 'expired' ELSE sms_status END
         WHERE id = r.id;
        RETURN QUERY SELECT 'expired'::text, 0, NULL::uuid, NULL::uuid, NULL::text;
        RETURN;
    END IF;
    IF p_code IS NULL OR crypt(p_code, r.code_hash) <> r.code_hash THEN
        UPDATE member_signup_requests
           SET attempts = attempts + 1,
               status    = CASE WHEN attempts + 1 >= 5 THEN 'locked' ELSE status END,
               code_hash = CASE WHEN attempts + 1 >= 5 THEN NULL ELSE code_hash END
         WHERE id = r.id;
        RETURN QUERY SELECT CASE WHEN r.attempts + 1 >= 5 THEN 'locked' ELSE 'wrong_code' END::text,
                            greatest(4 - r.attempts, 0), NULL::uuid, NULL::uuid, NULL::text;
        RETURN;
    END IF;

    -- the member holds the phone. Their login: create it, or find one whose
    -- username is already this number (its password is not touched; since
    -- numbers get reassigned, such a login is linked only by the office).
    SELECT u.id INTO v_user FROM users u WHERE u.username = r.phone;
    IF v_user IS NULL THEN
        IF coalesce(p_password_hash, '') !~ '^\$(argon2id|2[aby])\$' THEN
            RAISE EXCEPTION 'A password hash (argon2id or bcrypt) is needed to create the login';
        END IF;
        INSERT INTO users (username, phone, full_name, password_hash, must_change_password, password_changed_at)
        VALUES (r.phone, r.phone, coalesce(nullif(btrim(p_full_name), ''), r.phone), p_password_hash, false, now())
        RETURNING id INTO v_user;
        v_new := true;
    END IF;

    SELECT count(*) INTO v_all FROM signup_candidates(r.church_id, r.phone_key);
    SELECT * INTO v_cand FROM signup_candidates(r.church_id, r.phone_key) LIMIT 1;

    IF EXISTS (SELECT 1 FROM member_logins ml WHERE ml.church_id = r.church_id
               AND ml.user_id = v_user AND ml.status <> 'revoked') THEN
        v_status := 'already_linked';                          -- this login is already a member here
    ELSIF v_all = 1 AND v_cand.has_login THEN
        v_status := 'already_linked';                          -- that person already has a login
    ELSIF v_all = 1 AND v_cand.can_link AND v_new THEN
        v_status := 'linked';
    ELSE
        v_status := 'office_review';                           -- none, several (shared phone), not linkable, or an older login
    END IF;

    UPDATE member_signup_requests
       SET status = v_status, code_hash = NULL, verified_at = now(), user_id = v_user,
           claimed_name = nullif(btrim(p_full_name), ''),
           person_id = CASE WHEN v_status = 'linked' THEN v_cand.person_id END
     WHERE id = r.id
    RETURNING * INTO r;
    IF v_status = 'linked' THEN
        PERFORM link_signup(r, v_cand.person_id, NULL);
    END IF;

    RETURN QUERY SELECT v_status, NULL::int, v_user, r.church_id,
                        CASE WHEN v_status = 'linked' THEN v_cand.person_name END;
END $$;

-- The office's queue (part 20's view) shows sign-ups only, never a password reset.
CREATE OR REPLACE VIEW v_member_signup_requests AS
SELECT s.church_id, s.id AS request_id, s.status, s.phone, s.claimed_name, s.created_at, s.verified_at,
       s.user_id, s.person_id, trim(p.first_name || ' ' || p.last_name) AS linked_person_name,
       s.reviewed_by, s.reviewed_at, s.review_note,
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
  AND s.purpose = 'signup'
  AND s.status NOT IN ('code_sent', 'expired', 'locked');


-- =============================================================================
-- 3. THE FRAME OF THE MEMBER APP
-- No row when the login has no member access in the current church.
-- =============================================================================
CREATE OR REPLACE FUNCTION member_frame()
RETURNS TABLE (church_id uuid, church_name text, currency_code text, timezone text, today date,
               language text, access text, person_id uuid, person_name text, member_number text,
               can_edit_contact boolean, unread_messages bigint, pending_collections bigint)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT c.id, c.name, c.currency_code::text, c.timezone, church_today(c.id),
           coalesce((SELECT u.language FROM users u WHERE u.id = current_app_user_id()), c.default_language, 'en'),
           church_access(c.id),
           p.id, trim(coalesce(p.preferred_name, p.first_name) || ' ' || p.last_name), p.member_number,
           (church_setting(c.id, 'member_portal.edit_contact', 'true'))::text::boolean,
           (SELECT count(*) FROM member_conversations mc JOIN member_messages m ON m.conversation_id = mc.id
             WHERE mc.church_id = c.id AND mc.person_id = p.id AND m.sender_kind <> 'member'
               AND m.created_at > coalesce(mc.member_last_read_at, '-infinity')),
           (SELECT count(*) FROM member_collections x
             WHERE x.church_id = c.id AND x.person_id = p.id AND x.status = 'pending')
    FROM (SELECT my_person_id() AS person_id) v
    JOIN people p   ON p.id = v.person_id
    JOIN churches c ON c.id = p.church_id AND c.id = current_church_id()
$$;


-- =============================================================================
-- 4. A MEMBER CHANGES THEIR OWN CONTACT DETAILS
-- Every value is set as given: NULL or '' clears it. The mobile number, the
-- names, the date of birth and the membership are not changed here.
-- =============================================================================
CREATE OR REPLACE FUNCTION update_my_contact(p_preferred_name      text,
                                             p_email               text,
                                             p_phone_alt           text,
                                             p_address_line1       text,
                                             p_address_line2       text,
                                             p_city                text,
                                             p_region              text,
                                             p_postal_code         text,
                                             p_wants_paper_receipt boolean)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_me    uuid := my_person_id();
    p       people;
    n       people;
    v_what  text[] := '{}';
BEGIN
    IF v_me IS NULL THEN RAISE EXCEPTION 'You do not have member access in this church'; END IF;
    IF NOT (church_setting(current_church_id(), 'member_portal.edit_contact', 'true'))::text::boolean THEN
        RAISE EXCEPTION 'This church changes contact details at the office; please ask the church office';
    END IF;
    PERFORM require_church_access();

    SELECT * INTO p FROM people WHERE id = v_me AND church_id = current_church_id() FOR UPDATE;
    n := p;
    n.preferred_name      := nullif(btrim(p_preferred_name), '');
    n.email               := nullif(btrim(p_email), '');
    n.phone_alt           := nullif(btrim(p_phone_alt), '');
    n.address_line1       := nullif(btrim(p_address_line1), '');
    n.address_line2       := nullif(btrim(p_address_line2), '');
    n.city                := nullif(btrim(p_city), '');
    n.region              := nullif(btrim(p_region), '');
    n.postal_code         := nullif(btrim(p_postal_code), '');
    n.wants_paper_receipt := coalesce(p_wants_paper_receipt, p.wants_paper_receipt);

    IF n.email IS NOT NULL AND n.email !~ '^[^@\s]+@[^@\s]+\.[^@\s]+$' THEN
        RAISE EXCEPTION 'That does not look like an email address';
    END IF;
    IF n.phone_alt IS NOT NULL AND length(regexp_replace(n.phone_alt, '[^0-9]', '', 'g')) < 9 THEN
        RAISE EXCEPTION 'The other phone number % is too short', n.phone_alt;
    END IF;
    IF char_length(concat(n.preferred_name, n.email, n.phone_alt, n.address_line1, n.address_line2,
                          n.city, n.region, n.postal_code)) > 800 THEN
        RAISE EXCEPTION 'Those details are too long';
    END IF;

    IF n.preferred_name IS DISTINCT FROM p.preferred_name THEN v_what := v_what || 'the name they are called by'::text; END IF;
    IF n.email IS DISTINCT FROM p.email                   THEN v_what := v_what || 'email'::text; END IF;
    IF n.phone_alt IS DISTINCT FROM p.phone_alt           THEN v_what := v_what || 'other phone'::text; END IF;
    IF (n.address_line1, n.address_line2, n.city, n.region, n.postal_code)
       IS DISTINCT FROM (p.address_line1, p.address_line2, p.city, p.region, p.postal_code)
                                                          THEN v_what := v_what || 'address'::text; END IF;
    IF n.wants_paper_receipt IS DISTINCT FROM p.wants_paper_receipt THEN v_what := v_what || 'paper receipt'::text; END IF;
    IF cardinality(v_what) = 0 THEN RETURN; END IF;

    UPDATE people
       SET preferred_name = n.preferred_name, email = n.email, phone_alt = n.phone_alt,
           address_line1 = n.address_line1, address_line2 = n.address_line2, city = n.city,
           region = n.region, postal_code = n.postal_code, wants_paper_receipt = n.wants_paper_receipt
     WHERE id = v_me;

    -- the office sees it in the member's chat; the old and new values are in the audit log
    PERFORM add_member_message(member_conversation_for(current_church_id(), v_me), 'system',
        'Contact details changed in the member app: ' || array_to_string(v_what, ', ') || '.');
END $$;


-- =============================================================================
-- 5. THE OFFICE'S LIST OF MEMBER LOGINS
-- Owned by the schema owner (it reads the logins' phone and last sign-in), so
-- it filters on the current church and 'members.portal' itself.
-- =============================================================================
CREATE VIEW v_member_logins AS
SELECT ml.church_id, ml.id AS member_login_id, ml.person_id, p.member_number,
       trim(p.first_name || ' ' || p.last_name) AS person_name,
       ml.user_id, u.username, u.last_login_at, ml.status, ml.source, ml.granted_at,
       g.full_name AS granted_by_name, ml.status_reason, ml.status_changed_at
FROM member_logins ml
JOIN people p     ON p.id = ml.person_id
JOIN users u      ON u.id = ml.user_id
LEFT JOIN users g ON g.id = ml.granted_by
WHERE ml.church_id = current_church_id() AND has_permission('members.portal');


-- =============================================================================
-- 6. GIVING TOWARDS A PLEDGE FROM THE MEMBER APP
-- A gift the member enters names a giving category on each line. v_my_pledges
-- (parts 9, 14 and 19) gains the pledge's campaign and the category its gifts
-- are receipted under, so the screen can put a pledge on the right line.
-- =============================================================================
CREATE OR REPLACE VIEW v_my_pledges AS
SELECT pl.id AS pledge_id, pl.person_id, pc.name AS campaign, pl.amount AS pledged,
       coalesce(paid.amount, 0) AS paid, pl.amount - coalesce(paid.amount, 0) AS outstanding,
       pl.frequency, pl.pledge_date, pl.due_date, pl.status,
       pl.entered_via, pledge_is_locked(pl.id) AS locked, pl.confirmed_at, pl.open_until,
       pc.id AS campaign_id, pc.category_id
FROM (SELECT my_person_id() AS person_id) v
JOIN pledges pl          ON pl.church_id = current_church_id() AND pl.person_id = v.person_id
JOIN pledge_campaigns pc ON pc.id = pl.campaign_id
LEFT JOIN LATERAL (
    SELECT sum(rl.amount) AS amount FROM receipt_lines rl
    JOIN receipts r ON r.id = rl.receipt_id AND r.status IN ('issued', 'void_requested')
    WHERE rl.pledge_id = pl.id) paid ON true;


-- v_my_groups (part 15) called church_today(), which runs with the rights of
-- whoever reads the view, and the member app reads no table: the view failed
-- for every member. The church's date is now worked out inside the view.
CREATE OR REPLACE VIEW v_my_groups AS
SELECT gm.person_id, g.id AS group_id, g.name AS group_name, gt.name AS group_type, gr.name AS role_name,
       g.meeting_day, g.meeting_time, g.meeting_place, gm.start_date, gm.end_date
FROM (SELECT my_person_id() AS person_id) v
JOIN group_memberships gm ON gm.church_id = current_church_id() AND gm.person_id = v.person_id
JOIN groups g       ON g.id = gm.group_id
JOIN group_types gt ON gt.id = g.group_type_id
JOIN group_roles gr ON gr.id = gm.role_id
JOIN churches c     ON c.id = gm.church_id
WHERE gm.end_date IS NULL OR gm.end_date >= (now() AT TIME ZONE c.timezone)::date;


-- =============================================================================
-- 7. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION signup_churches(), request_member_password_reset(text),
    reset_member_password(uuid, text, text), member_frame(),
    update_my_contact(text, text, text, text, text, text, text, text, boolean) FROM PUBLIC;

-- the member app: before sign-in
GRANT EXECUTE ON FUNCTION signup_churches(), request_member_password_reset(text),
    reset_member_password(uuid, text, text) TO member_app;
-- the member app: signed in
GRANT EXECUTE ON FUNCTION member_frame(),
    update_my_contact(text, text, text, text, text, text, text, text, boolean) TO member_app;

-- the staff app
GRANT SELECT (purpose) ON member_signup_requests TO app_user;
GRANT SELECT ON v_member_logins TO app_user;
