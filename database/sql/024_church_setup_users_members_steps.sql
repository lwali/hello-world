-- =============================================================================
-- SDA Church Treasury App — Part 24: what the Phase 1 screens need from the
-- database (set up a church and its people).
-- Target: PostgreSQL 14+ (tested on 16). Run after 023.
--
-- Until now the records of Phase 1 (churches, logins, users of a church, roles,
-- settings, money accounts, people, families and groups) could be written by
-- any signed-in staff user of the church, whatever their role: only the money
-- steps checked a permission (part 15). And a platform admin had no way to add
-- a church from the app at all: row-level security lets a church row be
-- written only from inside that church. This part closes both.
--
-- 1. Permissions are checked in the database for these records too, so the
--    screens cannot be gone around:
--      'members.manage'  people, membership events, parents and children,
--                        marriages, households, group types, groups, group
--                        roles, group memberships, contact points
--      'notifications.manage' or 'members.manage'
--                        who is told about a person's giving, and a person's
--                        own message preferences
--      'users.manage'    users of the church, their roles, roles and what
--                        each role may do
--      'settings.manage' church settings, money accounts and who may use
--                        them, and the church's own details
--    The check is on a direct write by the staff app for a signed-in user.
--    It does not apply to a platform admin, to the platform operator (no
--    app.current_user_id: migrations, imports, the seeders) or inside the
--    database's own steps (onboard_church, the member app's functions ...),
--    which carry their own checks.
-- 2. Logins. A church's Administrator ('users.manage') may create a login,
--    and may change the name and contact details of a login that serves only
--    their church; anyone may be unlocked. Nobody but its owner sets a
--    password: an Administrator makes an invitation or reset link, and only
--    for a login that serves their church alone and is not a platform admin.
--    A login is never deleted from the app.
-- 3. A role that comes with the system cannot be renamed or deleted, the
--    Administrator role keeps 'users.manage', and a church always keeps at
--    least one active Administrator.
-- 4. Platform admin steps: save_organization (conferences and the like),
--    save_church (add a church or change one), church_administrators (who
--    runs a church, for sending the invitation again), and sight of every
--    church's SMS sender ID request, which review_sms_sender_id answers.
--    A church's own Administrator may change its name, address, contact
--    details and language; its code, type, conference, currency, time zone
--    and whether it is active are the platform admin's.
--
-- Permission errors raise SQLSTATE 42501 (insufficient_privilege), as in part 15.
-- =============================================================================


-- =============================================================================
-- 1. WHO IS WRITING
-- =============================================================================
-- True for a direct write by the staff app on behalf of a signed-in user who
-- is not a platform admin. False for the operator, for a platform admin, and
-- inside a SECURITY DEFINER step (there current_user is the step's owner).
CREATE OR REPLACE FUNCTION app_is_acting() RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT current_app_user_id() IS NOT NULL
       AND pg_has_role(current_user, 'app_user', 'MEMBER')
       AND NOT (SELECT rolsuper FROM pg_roles WHERE rolname = current_user)
       AND NOT is_platform_admin()
$$;

-- CREATE TRIGGER ... EXECUTE FUNCTION permission_guard('code|other.code', 'do what')
-- Any one of the codes is enough.
CREATE OR REPLACE FUNCTION permission_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_codes text[] := string_to_array(TG_ARGV[0], '|'); c text;
BEGIN
    IF app_is_acting() THEN
        FOREACH c IN ARRAY v_codes LOOP
            IF has_permission(c) THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END IF;
        END LOOP;
        RAISE EXCEPTION 'You do not have permission to % (%)', TG_ARGV[1], v_codes[1]
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;

DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT * FROM (VALUES
        ('people',                   'members.manage', 'add or change people'),
        ('membership_events',        'members.manage', 'record membership events'),
        ('parent_child',             'members.manage', 'change who is whose parent or child'),
        ('marriages',                'members.manage', 'change marriages'),
        ('households',               'members.manage', 'change households'),
        ('household_members',        'members.manage', 'change who is in a household'),
        ('group_types',              'members.manage', 'change the kinds of group'),
        ('groups',                   'members.manage', 'change groups'),
        ('group_roles',              'members.manage', 'change the roles people hold in groups'),
        ('group_memberships',        'members.manage', 'change who is in a group'),
        ('contact_points',           'members.manage', 'change a person''s phones and emails'),
        ('notification_contacts',    'notifications.manage|members.manage', 'change who is told about a person''s giving'),
        ('notification_preferences', 'notifications.manage|members.manage', 'change a person''s message preferences'),
        ('church_users',             'users.manage',   'change the users of this church'),
        ('church_user_roles',        'users.manage',   'change a user''s roles'),
        ('roles',                    'users.manage',   'change roles'),
        ('role_permissions',         'users.manage',   'change what a role may do'),
        ('church_settings',          'settings.manage', 'change church settings'),
        ('money_accounts',           'settings.manage', 'change money accounts'),
        ('money_account_users',      'settings.manage', 'change who may use a money account')
    ) AS t(tbl, codes, action) LOOP
        EXECUTE format('CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON %I
                        FOR EACH ROW EXECUTE FUNCTION permission_guard(%L, %L)', r.tbl, r.codes, r.action);
    END LOOP;
END $$;


-- =============================================================================
-- 2. LOGINS
-- =============================================================================
-- In how many churches a login is a user (row-level security would hide the
-- other churches from the caller).
CREATE OR REPLACE FUNCTION user_church_count(p_user_id uuid) RETURNS integer
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT count(*)::int FROM church_users WHERE user_id = p_user_id
$$;

CREATE OR REPLACE FUNCTION users_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE k text[] := ARRAY['full_name', 'phone', 'email', 'username'];
        v_lock text[] := ARRAY['failed_login_count', 'locked_until', 'updated_at'];
BEGIN
    IF NOT app_is_acting() THEN
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A login is not deleted; end the user''s access to the church instead';
    END IF;
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('users.manage', 'create a login');
        IF NEW.password_hash IS NOT NULL THEN
            RAISE EXCEPTION 'A new login has no password; its owner sets one through the invitation link';
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.id = current_app_user_id() THEN
        RETURN NEW;                                  -- one's own login: name, password ...
    END IF;
    PERFORM require_permission('users.manage', 'change another user''s login');
    IF NOT EXISTS (SELECT 1 FROM church_users WHERE church_id = current_church_id() AND user_id = OLD.id) THEN
        RAISE EXCEPTION 'This login is not a user of your church' USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF (to_jsonb(NEW) - k - v_lock) <> (to_jsonb(OLD) - k - v_lock) THEN
        RAISE EXCEPTION 'Only the name, the contact details and the lock of another user''s login can be changed; a password is set by its owner through an invitation or reset link';
    END IF;
    IF jsonb_only(to_jsonb(NEW), k) <> jsonb_only(to_jsonb(OLD), k)
       AND (OLD.is_platform_admin OR user_church_count(OLD.id) > 1) THEN
        RAISE EXCEPTION 'This login also serves another church or the platform; only its owner or a platform admin changes its details';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_users_guard BEFORE INSERT OR UPDATE OR DELETE ON users
    FOR EACH ROW EXECUTE FUNCTION users_guard();

-- Invitation and reset links. One's own are free (asked for from the sign-in
-- page, where no user is set, or for oneself); for another login see above.
CREATE OR REPLACE FUNCTION user_tokens_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_user uuid := CASE WHEN TG_OP = 'DELETE' THEN OLD.user_id ELSE NEW.user_id END;
BEGIN
    IF NOT app_is_acting() OR v_user = current_app_user_id() THEN
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    PERFORM require_permission('users.manage', 'make an invitation or reset link for another user');
    IF NOT EXISTS (SELECT 1 FROM church_users WHERE church_id = current_church_id() AND user_id = v_user) THEN
        RAISE EXCEPTION 'This login is not a user of your church' USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF user_church_count(v_user) > 1 OR EXISTS (SELECT 1 FROM users WHERE id = v_user AND is_platform_admin) THEN
        RAISE EXCEPTION 'This login also serves another church or the platform; its owner sets a new password from the sign-in page';
    END IF;
    IF TG_OP = 'UPDATE' AND NEW.user_id IS DISTINCT FROM OLD.user_id THEN
        RAISE EXCEPTION 'A link cannot be moved to another login';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_user_tokens_guard BEFORE INSERT OR UPDATE OR DELETE ON user_tokens
    FOR EACH ROW EXECUTE FUNCTION user_tokens_guard();


-- =============================================================================
-- 3. ROLES: THE SYSTEM'S OWN, AND ALWAYS AN ADMINISTRATOR
-- =============================================================================
CREATE OR REPLACE FUNCTION roles_system_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF app_is_acting() AND OLD.is_system
       AND (TG_OP = 'DELETE' OR NEW.name <> OLD.name OR NOT NEW.is_system) THEN
        RAISE EXCEPTION 'The role % comes with the system; it cannot be renamed or deleted', OLD.name;
    END IF;
    IF app_is_acting() AND TG_OP = 'UPDATE' AND NEW.is_system AND NOT OLD.is_system THEN
        RAISE EXCEPTION 'A church''s own role cannot be made a system role';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_roles_system_guard BEFORE UPDATE OR DELETE ON roles
    FOR EACH ROW EXECUTE FUNCTION roles_system_guard();

CREATE OR REPLACE FUNCTION role_permissions_admin_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF app_is_acting() AND OLD.permission_code = 'users.manage'
       AND EXISTS (SELECT 1 FROM roles WHERE church_id = OLD.church_id AND id = OLD.role_id
                      AND name = 'Administrator' AND is_system) THEN
        RAISE EXCEPTION 'The Administrator role keeps the permission to manage users and roles';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_role_permissions_admin_guard BEFORE UPDATE OR DELETE ON role_permissions
    FOR EACH ROW EXECUTE FUNCTION role_permissions_admin_guard();

-- After a user loses the Administrator role or their access to the church:
-- someone must still be able to manage users.
CREATE OR REPLACE FUNCTION keep_an_administrator() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NOT app_is_acting() THEN RETURN NULL; END IF;
    IF NOT EXISTS (
        SELECT 1
        FROM church_user_roles cur
        JOIN roles r         ON r.church_id = cur.church_id AND r.id = cur.role_id AND r.name = 'Administrator'
        JOIN church_users cu ON cu.church_id = cur.church_id AND cu.user_id = cur.user_id AND cu.is_active
        JOIN users u         ON u.id = cur.user_id AND u.is_active
        WHERE cur.church_id = OLD.church_id) THEN
        RAISE EXCEPTION 'A church keeps at least one active Administrator; give the role to someone else first';
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trg_keep_administrator AFTER DELETE ON church_user_roles
    FOR EACH ROW EXECUTE FUNCTION keep_an_administrator();
CREATE TRIGGER trg_keep_administrator AFTER DELETE OR UPDATE OF is_active ON church_users
    FOR EACH ROW EXECUTE FUNCTION keep_an_administrator();


-- =============================================================================
-- 4. PLATFORM ADMIN: CONFERENCES AND CHURCHES
-- =============================================================================
-- Add an organization above the churches (conference, field, union ...) or,
-- with p_id, change it.
CREATE OR REPLACE FUNCTION save_organization(p_name text,
                                             p_level organization_level_type DEFAULT 'conference',
                                             p_short_name text DEFAULT NULL,
                                             p_parent_id uuid DEFAULT NULL,
                                             p_country_code char(2) DEFAULT NULL,
                                             p_id uuid DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_id uuid;
BEGIN
    IF current_app_user_id() IS NOT NULL THEN PERFORM require_platform_admin(); END IF;
    IF nullif(btrim(p_name), '') IS NULL THEN RAISE EXCEPTION 'Give the organization a name'; END IF;
    IF p_id IS NULL THEN
        INSERT INTO organizations (name, level, short_name, parent_id, country_code)
        VALUES (btrim(p_name), p_level, nullif(btrim(p_short_name), ''), p_parent_id, upper(p_country_code))
        RETURNING id INTO v_id;
    ELSE
        UPDATE organizations
           SET name = btrim(p_name), level = p_level, short_name = nullif(btrim(p_short_name), ''),
               parent_id = p_parent_id, country_code = upper(p_country_code)
         WHERE id = p_id RETURNING id INTO v_id;
        IF v_id IS NULL THEN RAISE EXCEPTION 'Organization not found'; END IF;
    END IF;
    RETURN v_id;
END $$;

-- Add a church (p_church_id NULL) or change one. p_details holds only what is
-- given or changed:
--   name, code, church_type, conference_id, email, phone, address_line1,
--   address_line2, city, region, country_code, currency_code, timezone,
--   default_language, is_active
-- A new church needs a name and a code, and gets the default platform package
-- by itself (part 7). Follow with onboard_church() to make it ready for work.
-- The currency cannot change once the church has posted to its ledger.
CREATE OR REPLACE FUNCTION save_church(p_details jsonb, p_church_id uuid DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE d jsonb := coalesce(p_details, '{}'::jsonb); c churches; v_id uuid; v_code text; v_tz text;
BEGIN
    IF current_app_user_id() IS NOT NULL THEN PERFORM require_platform_admin(); END IF;
    IF p_church_id IS NOT NULL THEN
        SELECT * INTO c FROM churches WHERE id = p_church_id FOR UPDATE;
        IF c.id IS NULL THEN RAISE EXCEPTION 'Church not found'; END IF;
    END IF;

    IF d ? 'name' OR p_church_id IS NULL THEN
        IF nullif(btrim(d ->> 'name'), '') IS NULL THEN RAISE EXCEPTION 'Give the church a name'; END IF;
    END IF;
    IF d ? 'code' OR p_church_id IS NULL THEN
        v_code := lower(btrim(coalesce(d ->> 'code', '')));
        IF v_code !~ '^[a-z0-9][a-z0-9-]{1,39}$' THEN
            RAISE EXCEPTION 'The church''s code is 2 to 40 small letters, digits and hyphens, such as mikocheni';
        END IF;
        IF EXISTS (SELECT 1 FROM churches WHERE code = v_code AND id IS DISTINCT FROM p_church_id) THEN
            RAISE EXCEPTION 'Another church already has the code %', v_code;
        END IF;
    END IF;
    IF d ? 'timezone' THEN
        v_tz := btrim(d ->> 'timezone');
        IF NOT EXISTS (SELECT 1 FROM pg_timezone_names WHERE name = v_tz) THEN
            RAISE EXCEPTION 'Unknown time zone %; use a name such as Africa/Dar_es_Salaam', v_tz;
        END IF;
    END IF;
    IF d ? 'currency_code' AND upper(btrim(d ->> 'currency_code')) !~ '^[A-Z]{3}$' THEN
        RAISE EXCEPTION 'The currency is a three-letter code such as TZS';
    END IF;
    IF d ? 'conference_id' AND nullif(d ->> 'conference_id', '') IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM organizations WHERE id = (d ->> 'conference_id')::uuid) THEN
        RAISE EXCEPTION 'Conference not found';
    END IF;

    IF p_church_id IS NULL THEN
        INSERT INTO churches (name, code, church_type, conference_id, email, phone, address_line1, address_line2,
                              city, region, country_code, currency_code, timezone, default_language, is_active)
        VALUES (btrim(d ->> 'name'), v_code, coalesce(nullif(d ->> 'church_type', ''), 'church'),
                nullif(d ->> 'conference_id', '')::uuid, nullif(btrim(d ->> 'email'), ''),
                nullif(btrim(d ->> 'phone'), ''), nullif(btrim(d ->> 'address_line1'), ''),
                nullif(btrim(d ->> 'address_line2'), ''), nullif(btrim(d ->> 'city'), ''),
                nullif(btrim(d ->> 'region'), ''), upper(nullif(btrim(d ->> 'country_code'), '')),
                coalesce(upper(nullif(btrim(d ->> 'currency_code'), '')), 'TZS'),
                coalesce(v_tz, 'Africa/Dar_es_Salaam'),
                coalesce(nullif(btrim(d ->> 'default_language'), ''), 'sw'),
                coalesce((d ->> 'is_active')::boolean, true))
        RETURNING id INTO v_id;
        RETURN v_id;
    END IF;

    IF d ? 'currency_code' AND upper(btrim(d ->> 'currency_code')) <> c.currency_code
       AND EXISTS (SELECT 1 FROM journal_entries WHERE church_id = c.id AND status = 'posted') THEN
        RAISE EXCEPTION 'This church has already posted to its ledger in %; its currency cannot change', c.currency_code;
    END IF;
    UPDATE churches SET
        name             = CASE WHEN d ? 'name' THEN btrim(d ->> 'name') ELSE name END,
        code             = CASE WHEN d ? 'code' THEN v_code ELSE code END,
        church_type      = CASE WHEN d ? 'church_type' THEN d ->> 'church_type' ELSE church_type END,
        conference_id    = CASE WHEN d ? 'conference_id' THEN nullif(d ->> 'conference_id', '')::uuid ELSE conference_id END,
        email            = CASE WHEN d ? 'email' THEN nullif(btrim(d ->> 'email'), '') ELSE email END,
        phone            = CASE WHEN d ? 'phone' THEN nullif(btrim(d ->> 'phone'), '') ELSE phone END,
        address_line1    = CASE WHEN d ? 'address_line1' THEN nullif(btrim(d ->> 'address_line1'), '') ELSE address_line1 END,
        address_line2    = CASE WHEN d ? 'address_line2' THEN nullif(btrim(d ->> 'address_line2'), '') ELSE address_line2 END,
        city             = CASE WHEN d ? 'city' THEN nullif(btrim(d ->> 'city'), '') ELSE city END,
        region           = CASE WHEN d ? 'region' THEN nullif(btrim(d ->> 'region'), '') ELSE region END,
        country_code     = CASE WHEN d ? 'country_code' THEN upper(nullif(btrim(d ->> 'country_code'), '')) ELSE country_code END,
        currency_code    = CASE WHEN d ? 'currency_code' THEN upper(btrim(d ->> 'currency_code')) ELSE currency_code END,
        timezone         = CASE WHEN d ? 'timezone' THEN v_tz ELSE timezone END,
        default_language = CASE WHEN d ? 'default_language' THEN btrim(d ->> 'default_language') ELSE default_language END,
        is_active        = CASE WHEN d ? 'is_active' THEN (d ->> 'is_active')::boolean ELSE is_active END
    WHERE id = c.id;
    RETURN c.id;
END $$;

-- The church's own Administrator changes its name, address, contact details
-- and language with a plain UPDATE; the rest is the platform admin's.
CREATE OR REPLACE FUNCTION churches_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE k text[] := ARRAY['code', 'church_type', 'conference_id', 'district_id', 'parent_church_id',
                          'currency_code', 'timezone', 'is_active'];
BEGIN
    IF NOT app_is_acting() THEN
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    IF TG_OP <> 'UPDATE' THEN
        RAISE EXCEPTION 'Only a platform admin can add or remove a church' USING ERRCODE = 'insufficient_privilege';
    END IF;
    PERFORM require_permission('settings.manage', 'change the church''s details');
    IF jsonb_only(to_jsonb(NEW), k) <> jsonb_only(to_jsonb(OLD), k) THEN
        RAISE EXCEPTION 'A church''s code, type, conference, currency, time zone and active state are changed by the platform admin';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_churches_guard BEFORE INSERT OR UPDATE OR DELETE ON churches
    FOR EACH ROW EXECUTE FUNCTION churches_guard();

-- Who runs a church, for the platform admin's church page (to see that the
-- first Administrator has signed in, or to send the invitation again).
CREATE OR REPLACE FUNCTION church_administrators(p_church_id uuid)
RETURNS TABLE (user_id uuid, username text, full_name text, email text, phone text,
               has_password boolean, last_login_at timestamptz, is_active boolean)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    IF current_app_user_id() IS NOT NULL THEN PERFORM require_platform_admin(); END IF;
    RETURN QUERY
    SELECT u.id, u.username::text, u.full_name, u.email::text, u.phone, u.password_hash IS NOT NULL,
           u.last_login_at, (u.is_active AND cu.is_active)
    FROM church_user_roles cur
    JOIN roles r         ON r.church_id = cur.church_id AND r.id = cur.role_id AND r.name = 'Administrator'
    JOIN church_users cu ON cu.church_id = cur.church_id AND cu.user_id = cur.user_id
    JOIN users u         ON u.id = cur.user_id
    WHERE cur.church_id = p_church_id
    ORDER BY u.full_name;
END $$;

-- The platform admin sees every church's sender ID request (to answer it with
-- review_sms_sender_id); read only.
CREATE POLICY platform_admin_read ON church_sms_sender_ids FOR SELECT USING (is_platform_admin());


-- =============================================================================
-- 5. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION permission_guard(), users_guard(), user_tokens_guard(), roles_system_guard(),
    role_permissions_admin_guard(), keep_an_administrator(), churches_guard() FROM PUBLIC;
REVOKE EXECUTE ON FUNCTION app_is_acting(), user_church_count(uuid),
    save_organization(text, organization_level_type, text, uuid, char, uuid),
    save_church(jsonb, uuid), church_administrators(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION app_is_acting(), user_church_count(uuid),
    save_organization(text, organization_level_type, text, uuid, char, uuid),
    save_church(jsonb, uuid), church_administrators(uuid) TO app_user;
