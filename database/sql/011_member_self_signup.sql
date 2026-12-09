-- =============================================================================
-- SDA Church Treasury App — Part 11: Members sign up themselves in the app
-- Target: PostgreSQL 14+ (tested on 16). Run after 010.
--
-- Part 9 lets the church office link a member's login to their record. This
-- part lets a member do it alone:
--
--   1. In the app the member picks their church and types their phone number.
--      request_member_signup(church_code, phone) always answers the same way
--      (a request id), whatever the number is, so the app never learns
--      whether a number belongs to anyone in the church. A 6-digit code is
--      sent by SMS to that number.
--   2. The member types the code and a password (hashed by the sign-in
--      service). verify_member_signup(...) checks the code. The code is
--      stored only as a bcrypt hash, lasts 10 minutes, works once, and
--      allows 5 tries.
--   3. Once the member has proved they hold the phone:
--        * exactly one person in the church has that number on file
--          (people.phone_mobile / phone_alt, or an SMS contact point that is
--          not opted out), who has no member login yet: the login is linked
--          to that person straight away ('linked');
--        * no person, or more than one (a shared family phone), or the one
--          person cannot be linked automatically: nothing is linked. The
--          request waits for the church office, which picks the right person
--          with complete_member_signup or rejects it ('office_review').
--          The member gets the same answer in both cases.
--      Their login (users) is created on the way. If a login with that number
--      as its username already exists (staff, or a number that changed hands)
--      it is not linked automatically: its password is untouched and the
--      office decides.
--   Office linking (grant_member_login, part 9) keeps working as before.
--
-- The code SMS
--   It is a security message from the platform, not a church message. So it
--   does not need the church's SMS subscription, is not charged to the
--   church's SMS credit (part 7), and does not go through notification_outbox,
--   whose wording is kept forever. It waits in member_signup_requests for
--   the sender process (claim_signup_sms / mark_signup_sms, notification_worker
--   role), goes out under the church's sender ID (the generic one until the
--   church's own is approved), and its text is wiped as soon as it is sent,
--   fails for good, or expires. Count them with v_signup_sms_usage.
--
-- Limits against abuse (each sends an SMS the platform pays for):
--   3 codes per number per hour and 6 per day, and 200 per church per hour.
--   A church can turn self sign-up off: 'member_portal.self_signup' = false.
-- =============================================================================


-- =============================================================================
-- 1. TABLES
-- =============================================================================
ALTER TABLE member_logins
    ADD COLUMN source text NOT NULL DEFAULT 'office' CHECK (source IN ('office', 'self_signup'));

CREATE TABLE member_signup_requests (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL REFERENCES churches(id),
    phone              text NOT NULL CHECK (phone ~ '^\+[1-9][0-9]{7,14}$'),   -- E.164, as the member typed it
    phone_key          text NOT NULL,                  -- last 9 digits, compared with the numbers on file
    status             text NOT NULL DEFAULT 'code_sent' CHECK (status IN (
                           'code_sent',        -- waiting for the member to type the code
                           'linked',           -- verified and linked to the one matching person
                           'already_linked',   -- verified; that person already has a member login
                           'office_review',    -- verified; the office must pick the person
                           'completed',        -- the office linked it
                           'rejected',         -- the office turned it down
                           'expired',          -- code not used in time, or replaced by a newer request
                           'locked')),         -- too many wrong codes
    code_hash          text,                           -- bcrypt; cleared once verified
    code_expires_at    timestamptz NOT NULL DEFAULT now() + interval '10 minutes',
    attempts           smallint NOT NULL DEFAULT 0,
    -- the SMS with the code; sms_body is wiped once sent, failed or expired
    sms_body           text,
    sms_sender_id      text,
    sms_status         text NOT NULL DEFAULT 'queued'
                       CHECK (sms_status IN ('queued', 'sending', 'sent', 'failed', 'expired')),
    sms_attempts       smallint NOT NULL DEFAULT 0,
    sms_provider_ref   text,
    sms_sent_at        timestamptz,
    -- after verification
    verified_at        timestamptz,
    user_id            uuid REFERENCES users(id),
    claimed_name       text,                           -- the name the member typed, to help the office
    person_id          uuid,                           -- linked person
    reviewed_by        uuid REFERENCES users(id),
    reviewed_at        timestamptz,
    review_note        text,
    created_at         timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id)
);
CREATE INDEX member_signup_requests_phone_idx ON member_signup_requests (church_id, phone_key, created_at);
CREATE INDEX member_signup_requests_office_idx ON member_signup_requests (church_id, status) WHERE status = 'office_review';
CREATE INDEX member_signup_requests_sms_idx ON member_signup_requests (created_at) WHERE sms_status = 'queued';

CREATE TRIGGER trg_member_signup_requests_no_delete BEFORE DELETE ON member_signup_requests
    FOR EACH ROW EXECUTE FUNCTION member_chat_append_only();


-- =============================================================================
-- 2. HELPERS
-- =============================================================================
CREATE OR REPLACE FUNCTION phone_key(p_phone text) RETURNS text
LANGUAGE sql IMMUTABLE AS $$
    SELECT nullif(right(regexp_replace(coalesce(p_phone, ''), '[^0-9]', '', 'g'), 9), '')
$$;

-- People in a church whose number on file ends in the same 9 digits, and
-- whether each could be linked automatically.
-- Replaced in part 20 (020_...sql): reads people.is_active
CREATE OR REPLACE FUNCTION signup_candidates(p_church_id uuid, p_phone_key text)
RETURNS TABLE (person_id uuid, person_name text, member_number text, can_link boolean, has_login boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT p.id, trim(p.first_name || ' ' || p.last_name), p.member_number,
           (NOT p.is_archived AND p.date_of_death IS NULL
            AND p.membership_status NOT IN ('transferred_out', 'removed', 'deceased')),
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

-- Create the member's member_logins row on their own sign-up or the office's completion
CREATE OR REPLACE FUNCTION link_signup(r member_signup_requests, p_person_id uuid, p_granted_by uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    INSERT INTO member_logins (church_id, user_id, person_id, granted_by, source)
    VALUES (r.church_id, r.user_id, p_person_id, p_granted_by, 'self_signup');
END $$;


-- =============================================================================
-- 3. THE MEMBER'S STEPS (member_app, before they are signed in)
-- =============================================================================
-- Step 1. Returns a request id whatever the number is.
CREATE OR REPLACE FUNCTION request_member_signup(p_church_code text, p_phone text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    c       churches;
    v_phone text := regexp_replace(coalesce(p_phone, ''), '[\s()-]', '', 'g');
    v_key   text;
    v_code  text;
    v_id    uuid;
BEGIN
    SELECT * INTO c FROM churches WHERE code = p_church_code AND is_active;
    IF c.id IS NULL THEN RAISE EXCEPTION 'Church % not found', p_church_code; END IF;
    IF NOT (church_setting(c.id, 'member_portal.self_signup', 'true'))::text::boolean THEN
        RAISE EXCEPTION 'This church does not take sign-ups in the app; please ask the church office';
    END IF;
    -- no new sign-ups while the church has no platform subscription (part 7)
    IF NOT church_has_service(c.id, 'platform')
       AND coalesce((SELECT value #>> '{}' FROM platform_settings WHERE key = 'subscriptions.lapsed_access'),
                    'read_only') <> 'full' THEN
        RAISE EXCEPTION 'Sign-up is not available for this church right now; please ask the church office';
    END IF;
    IF v_phone !~ '^\+[1-9][0-9]{7,14}$' THEN
        RAISE EXCEPTION 'Enter the phone number in international form, such as +255712345678';
    END IF;
    v_key := phone_key(v_phone);

    -- limits, per number and per church (they say nothing about membership)
    PERFORM pg_advisory_xact_lock(hashtext('member_signup:' || c.id || ':' || v_key));
    IF (SELECT count(*) FROM member_signup_requests WHERE church_id = c.id AND phone_key = v_key
          AND created_at > now() - interval '1 hour') >= 3
       OR (SELECT count(*) FROM member_signup_requests WHERE church_id = c.id AND phone_key = v_key
          AND created_at > now() - interval '1 day') >= 6
       OR (SELECT count(*) FROM member_signup_requests WHERE church_id = c.id
          AND created_at > now() - interval '1 hour') >= 200 THEN
        RAISE EXCEPTION 'Too many codes requested; please try again later';
    END IF;

    -- an earlier code for this number stops working
    UPDATE member_signup_requests
       SET status = 'expired', code_hash = NULL,
           sms_body = NULL, sms_status = CASE WHEN sms_status IN ('queued', 'sending') THEN 'expired' ELSE sms_status END
     WHERE church_id = c.id AND phone_key = v_key AND status = 'code_sent';

    v_code := lpad((floor(random() * 1000000))::int::text, 6, '0');
    -- (random() is fine here: each code is 1 in a million, lasts 10 minutes and allows 5 tries)
    INSERT INTO member_signup_requests (church_id, phone, phone_key, code_hash, sms_body, sms_sender_id)
    VALUES (c.id, v_phone, v_key, crypt(v_code, gen_salt('bf', 8)),
            CASE WHEN c.default_language = 'sw'
                 THEN v_code || ' ni namba yako ya kujiunga na programu ya ' || c.name
                      || '. Inaisha baada ya dakika 10. Usimpe mtu yeyote.'
                 ELSE v_code || ' is your code for the ' || c.name
                      || ' member app. It expires in 10 minutes. Do not share it.' END,
            sms_sender_id_for(c.id))
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;

-- Step 2. Check the code; create or reuse the login; link if exactly one
-- person matches. p_password_hash is made by the sign-in service (argon2id
-- or bcrypt); it is used only when a new login is created.
-- outcome: 'linked', 'already_linked', 'office_review' (all three mean the
-- code was right), or 'wrong_code', 'expired', 'locked'.
-- Wrong codes are counted (5 tries), so this returns rather than raises.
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
    IF r.id IS NULL OR r.status <> 'code_sent' THEN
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


-- =============================================================================
-- 4. THE CHURCH OFFICE (app_user, needs 'members.portal')
-- =============================================================================
-- Sign-ups waiting for the office, with the people whose number matches
-- (none, or several for a shared phone). The office may also pick someone
-- else, for example a child whose record carries a parent's number.
-- Owned by the schema owner (it looks up phone matches past row-level
-- security), so it filters on the current church and 'members.portal' itself.
-- Replaced in part 20 (020_...sql): lists active people only
CREATE VIEW v_member_signup_requests AS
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
         WHERE c.church_id = s.church_id AND NOT c.is_archived AND c.date_of_death IS NULL
           AND (   (c.phone_digits LIKE '%' || s.phone_key || '%'
                    AND s.phone_key IN (phone_key(c.phone_mobile), phone_key(c.phone_alt)))
                OR EXISTS (SELECT 1 FROM contact_points cp
                           WHERE cp.church_id = c.church_id AND cp.person_id = c.id AND cp.channel = 'sms'
                             AND cp.opted_out_at IS NULL AND phone_key(cp.address) = s.phone_key))) AS phone_matches
FROM member_signup_requests s
LEFT JOIN people p ON p.id = s.person_id
WHERE s.church_id = current_church_id() AND has_permission('members.portal')
  AND s.status NOT IN ('code_sent', 'expired', 'locked');

-- Replaced in part 20 (020_...sql): reads people.is_active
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
    IF p.id IS NULL OR p.is_archived OR p.date_of_death IS NOT NULL
       OR p.membership_status NOT IN ('member', 'non_member') THEN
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

CREATE OR REPLACE FUNCTION reject_member_signup(p_request_id uuid, p_note text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    IF NOT has_permission('members.portal') THEN
        RAISE EXCEPTION 'You do not have permission to reject member sign-ups';
    END IF;
    IF nullif(btrim(p_note), '') IS NULL THEN RAISE EXCEPTION 'Give a reason'; END IF;
    UPDATE member_signup_requests
       SET status = 'rejected', review_note = p_note,
           reviewed_by = current_app_user_id(), reviewed_at = now()
     WHERE id = p_request_id AND church_id = current_church_id() AND status = 'office_review';
    IF NOT FOUND THEN RAISE EXCEPTION 'No sign-up waiting for the office with that id'; END IF;
END $$;


-- =============================================================================
-- 5. SENDING THE CODE (sender process, notification_worker role)
-- =============================================================================
CREATE OR REPLACE FUNCTION claim_signup_sms(p_limit int DEFAULT 50)
RETURNS TABLE (request_id uuid, phone text, sender_id text, body text)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    -- a code nobody can use any more is not sent, and its text is wiped
    UPDATE member_signup_requests
       SET sms_status = 'expired', sms_body = NULL
     WHERE sms_status IN ('queued', 'sending')
       AND (code_expires_at <= now() OR status <> 'code_sent');
    RETURN QUERY
    UPDATE member_signup_requests s
       SET sms_status = 'sending', sms_attempts = s.sms_attempts + 1
     WHERE s.id IN (SELECT q.id FROM member_signup_requests q
                    WHERE q.sms_status = 'queued' ORDER BY q.created_at
                    LIMIT p_limit FOR UPDATE SKIP LOCKED)
    RETURNING s.id, s.phone, s.sms_sender_id, s.sms_body;
END $$;

-- Report back: sent, or failed (3 tries, then given up). The text is wiped
-- once it is sent or given up.
CREATE OR REPLACE FUNCTION mark_signup_sms(p_request_id uuid, p_ok boolean, p_provider_ref text DEFAULT NULL)
RETURNS void LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$
    UPDATE member_signup_requests
       SET sms_status = CASE WHEN p_ok THEN 'sent' WHEN sms_attempts >= 3 THEN 'failed' ELSE 'queued' END,
           sms_body   = CASE WHEN p_ok OR sms_attempts >= 3 THEN NULL ELSE sms_body END,
           sms_sent_at = CASE WHEN p_ok THEN now() END,
           sms_provider_ref = p_provider_ref
     WHERE id = p_request_id AND sms_status = 'sending';
$$;

-- Code SMS per church and month, for the platform's own costs (platform
-- admins see every church; a church sees its own)
CREATE VIEW v_signup_sms_usage AS
SELECT s.church_id, c.name AS church_name, date_trunc('month', s.created_at)::date AS month,
       count(*) FILTER (WHERE s.sms_status = 'sent')    AS sent,
       count(*) FILTER (WHERE s.sms_status = 'failed')  AS failed,
       count(*) FILTER (WHERE s.sms_status = 'expired') AS not_sent_expired,
       count(*) FILTER (WHERE s.status IN ('linked', 'completed')) AS members_linked
FROM member_signup_requests s
JOIN churches c ON c.id = s.church_id
WHERE is_platform_admin() OR s.church_id = current_church_id()
GROUP BY s.church_id, c.name, date_trunc('month', s.created_at);


-- =============================================================================
-- 6. RLS, grants
-- No audit trigger on member_signup_requests: the audit log keeps whole rows
-- forever, and these rows briefly hold the code. The link itself is audited
-- in member_logins (source = 'self_signup').
-- =============================================================================
ALTER TABLE member_signup_requests ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON member_signup_requests
    USING (church_id = current_church_id()) WITH CHECK (church_id = current_church_id());
CREATE POLICY signup_permission ON member_signup_requests AS RESTRICTIVE FOR SELECT
    USING (has_permission('members.portal'));
SELECT enable_subscription_lock('member_signup_requests');

REVOKE EXECUTE ON FUNCTION signup_candidates(uuid, text), link_signup(member_signup_requests, uuid, uuid),
    request_member_signup(text, text), verify_member_signup(uuid, text, text, text),
    complete_member_signup(uuid, uuid), reject_member_signup(uuid, text),
    claim_signup_sms(int), mark_signup_sms(uuid, boolean, text) FROM PUBLIC;

-- staff app: the office queue, without the code hash or the SMS text
REVOKE ALL ON member_signup_requests FROM app_user;
GRANT SELECT (church_id, id, phone, phone_key, status, code_expires_at, attempts, sms_status, sms_attempts,
              sms_sent_at, verified_at, user_id, claimed_name, person_id, reviewed_by, reviewed_at,
              review_note, created_at)
    ON member_signup_requests TO app_user;
GRANT SELECT ON v_member_signup_requests, v_signup_sms_usage TO app_user;
GRANT EXECUTE ON FUNCTION complete_member_signup(uuid, uuid),
    reject_member_signup(uuid, text) TO app_user;

-- member app, before sign-in
GRANT EXECUTE ON FUNCTION request_member_signup(text, text), verify_member_signup(uuid, text, text, text) TO member_app;

-- sender process
GRANT EXECUTE ON FUNCTION claim_signup_sms(int), mark_signup_sms(uuid, boolean, text) TO notification_worker;
