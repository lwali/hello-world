-- =============================================================================
-- SDA Church Treasury App — Part 2: Denominational hierarchy, users, roles,
-- permissions, settings, contact points, document numbering, audit log.
-- Target: PostgreSQL 14+ (tested on 16). Run after 001.
--
-- Session variables the app sets per request / transaction:
--     SET LOCAL app.current_church_id = '<church uuid>';   -- from 001
--     SET LOCAL app.current_user_id   = '<user uuid>';     -- new here (audit, created_by)
-- =============================================================================

CREATE OR REPLACE FUNCTION current_app_user_id() RETURNS uuid
LANGUAGE sql STABLE AS $$
    SELECT NULLIF(current_setting('app.current_user_id', true), '')::uuid
$$;


-- =============================================================================
-- 1. ORGANIZATIONS: General Conference > Division > Union > Conference/Field
-- Not tenant data: shared by every church, readable by everyone.
-- Tithe and conference offerings are remitted to the church's conference.
-- =============================================================================
CREATE TYPE organization_level_type AS ENUM
    ('general_conference', 'division', 'union', 'conference', 'field', 'mission', 'district');

CREATE TABLE organizations (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    parent_id        uuid REFERENCES organizations(id),
    level            organization_level_type NOT NULL,
    name             text NOT NULL,                 -- e.g. 'South-East Tanzania Conference'
    short_name       text,                          -- e.g. 'SEC'
    code             text UNIQUE,
    email            citext,
    phone            text,
    address          text,
    country_code     char(2),
    currency_code    char(3),
    is_active        boolean NOT NULL DEFAULT true,
    created_at       timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now(),
    CHECK (parent_id IS NULL OR parent_id <> id)
);
CREATE INDEX organizations_parent_idx ON organizations (parent_id);
CREATE TRIGGER trg_organizations_updated BEFORE UPDATE ON organizations
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

-- conference_id was reserved in 001; district_id groups churches under a pastor's district
ALTER TABLE churches
    ADD CONSTRAINT churches_conference_fk FOREIGN KEY (conference_id) REFERENCES organizations(id),
    ADD COLUMN district_id uuid REFERENCES organizations(id),
    ADD COLUMN default_language text NOT NULL DEFAULT 'en';   -- 'en', 'sw', ... for receipts & SMS


-- =============================================================================
-- 2. USERS (people who log in). Global identity: one login can serve several
-- churches (a district pastor, a conference auditor). Access per church is
-- granted through church_users + roles.
-- =============================================================================
CREATE TABLE users (
    id                     uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    username               citext NOT NULL UNIQUE,
    email                  citext UNIQUE,
    phone                  text,
    full_name              text NOT NULL,
    password_hash          text,                 -- argon2id / bcrypt ONLY, never md5
    must_change_password   boolean NOT NULL DEFAULT true,
    password_changed_at    timestamptz,
    failed_login_count     smallint NOT NULL DEFAULT 0,
    locked_until           timestamptz,
    last_login_at          timestamptz,
    mfa_secret             text,                 -- encrypted at rest by the app
    is_platform_admin      boolean NOT NULL DEFAULT false,   -- SaaS operator, not a church role
    is_active              boolean NOT NULL DEFAULT true,
    created_at             timestamptz NOT NULL DEFAULT now(),
    updated_at             timestamptz NOT NULL DEFAULT now()
);
CREATE TRIGGER trg_users_updated BEFORE UPDATE ON users
    FOR EACH ROW EXECUTE FUNCTION set_updated_at();

-- Only the platform operator (a database superuser / migration role, not the
-- app) can make someone a platform admin.
CREATE OR REPLACE FUNCTION users_platform_admin_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.is_platform_admin IS DISTINCT FROM (CASE WHEN TG_OP = 'UPDATE' THEN OLD.is_platform_admin ELSE false END)
       AND NOT (SELECT rolsuper FROM pg_roles WHERE rolname = current_user)
       AND pg_has_role(current_user, 'app_user', 'MEMBER') THEN
        RAISE EXCEPTION 'is_platform_admin can only be changed by the platform operator';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_users_platform_admin BEFORE INSERT OR UPDATE OF is_platform_admin ON users
    FOR EACH ROW EXECUTE FUNCTION users_platform_admin_guard();

-- Password reset / email verification / invite tokens (store only a hash)
CREATE TABLE user_tokens (
    id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id      uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    purpose      text NOT NULL CHECK (purpose IN ('password_reset', 'email_verify', 'invite')),
    token_hash   text NOT NULL UNIQUE,
    expires_at   timestamptz NOT NULL,
    used_at      timestamptz,
    created_at   timestamptz NOT NULL DEFAULT now()
);

-- A user's access to one church. person_id optionally links the login to the
-- member record (so a treasurer is also a person in the family tree).
CREATE TABLE church_users (
    church_id    uuid NOT NULL REFERENCES churches(id),
    user_id      uuid NOT NULL REFERENCES users(id),
    person_id    uuid,
    is_active    boolean NOT NULL DEFAULT true,
    start_date   date NOT NULL DEFAULT current_date,
    end_date     date,
    created_at   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (church_id, user_id),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id)
);
CREATE INDEX church_users_user_idx ON church_users (user_id);

-- Fill the "recorded_by" placeholder from 001
ALTER TABLE membership_events
    ADD CONSTRAINT membership_events_recorded_by_fk FOREIGN KEY (recorded_by) REFERENCES users(id);


-- =============================================================================
-- 3. ROLES & PERMISSIONS
-- permissions      : fixed catalogue owned by the application (global)
-- roles            : per church, seeded with SDA treasury roles, editable
-- role_permissions : which permissions a role has
-- church_user_roles: which roles a user holds in a church
-- =============================================================================
CREATE TABLE permissions (
    code         text PRIMARY KEY,           -- 'receipts.create'
    module       text NOT NULL,              -- 'receipts'
    description  text NOT NULL
);

INSERT INTO permissions (code, module, description) VALUES
    ('members.view',          'members',   'View people, families and groups'),
    ('members.manage',        'members',   'Create and edit people, families and groups'),
    ('members.portal',        'members',   'Give a member a login to the member app; suspend or revoke it (part 9)'),
    ('members.chat',          'members',   'Read and answer members'' messages to the treasury office (part 10)'),
    ('receipts.view',         'receipts',  'View receipts and giving history'),
    ('receipts.create',       'receipts',  'Record tithes and offerings, issue receipts'),
    ('receipts.void.request', 'receipts',  'Request a receipt void'),
    ('receipts.void.approve', 'receipts',  'Approve a receipt void'),
    ('tellers.supervise',     'receipts',  'Supervise tellers: close another teller''s day, see their closing position, print and send their receipts'' messages (part 20)'),
    ('receipts.print',        'receipts',  'Print paper receipts, one by one or in bulk (own receipts; a supervisor any)'),
    ('batches.close',         'receipts',  'Count and close a collection batch'),
    ('sabbath.close',         'receipts',  'Close and reopen a Sabbath''s collection report'),
    ('receipts.report_date',  'receipts',  'Report a receipt on a Sabbath other than its default, or move an issued one to another open Sabbath (Treasurer only)'),
    ('expenses.request',      'expenses',  'Create expense requests'),
    ('expenses.approve',      'expenses',  'Approve or reject expense requests'),
    ('payments.create',       'expenses',  'Prepare payment vouchers'),
    ('payments.approve',      'expenses',  'Approve and release payments'),
    ('transfers.create',      'cash',      'Move money between cash, bank and mobile money accounts'),
    ('transfers.approve',     'cash',      'Approve transfers between money accounts'),
    ('bank.reconcile',        'cash',      'Import bank / mobile money statements and match them to receipts'),
    ('remittances.manage',    'remittance','Prepare and record remittances to the conference'),
    ('budgets.manage',        'budgets',   'Create and edit budgets'),
    ('budgets.approve',       'budgets',   'Approve budgets'),
    ('ledger.view',           'ledger',    'View chart of accounts, journals and reports'),
    ('ledger.post',           'ledger',    'Post manual journal entries'),
    ('ledger.close_period',   'ledger',    'Close and reopen accounting periods'),
    ('assets.manage',         'assets',    'Manage the fixed asset register'),
    ('notifications.manage',  'notify',    'Manage notification contacts and preferences'),
    ('notifications.templates','admin',    'Change the church''s own message wording (templates)'),
    ('settings.manage',       'admin',     'Change church settings'),
    ('users.manage',          'admin',     'Invite users and assign roles'),
    ('audit.view',            'admin',     'View the audit log');

CREATE TABLE roles (
    id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id    uuid NOT NULL REFERENCES churches(id),
    name         text NOT NULL,
    description  text,
    is_system    boolean NOT NULL DEFAULT false,   -- seeded; app may forbid deleting
    UNIQUE (church_id, name),
    UNIQUE (church_id, id)
);

CREATE TABLE role_permissions (
    church_id        uuid NOT NULL,
    role_id          uuid NOT NULL,
    permission_code  text NOT NULL REFERENCES permissions(code),
    PRIMARY KEY (church_id, role_id, permission_code),
    FOREIGN KEY (church_id, role_id) REFERENCES roles (church_id, id) ON DELETE CASCADE
);

CREATE TABLE church_user_roles (
    church_id   uuid NOT NULL,
    user_id     uuid NOT NULL,
    role_id     uuid NOT NULL,
    granted_by  uuid REFERENCES users(id),
    granted_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (church_id, user_id, role_id),
    FOREIGN KEY (church_id, user_id) REFERENCES church_users (church_id, user_id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, role_id) REFERENCES roles (church_id, id) ON DELETE CASCADE
);

-- Does the current user hold a permission in the current church?
CREATE OR REPLACE FUNCTION has_permission(p_code text) RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT EXISTS (
        SELECT 1
        FROM church_users cu
        JOIN church_user_roles cur ON cur.church_id = cu.church_id AND cur.user_id = cu.user_id
        JOIN role_permissions rp   ON rp.church_id = cur.church_id AND rp.role_id = cur.role_id
        WHERE cu.church_id = current_church_id()
          AND cu.user_id   = current_app_user_id()
          AND cu.is_active
          AND rp.permission_code = p_code
    )
$$;

-- Churches a user can switch into (used at login, before app.current_church_id
-- is set, so it bypasses RLS on purpose and returns only that user's rows).
CREATE OR REPLACE FUNCTION user_churches(p_user_id uuid)
RETURNS TABLE (church_id uuid, church_name text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
    SELECT c.id, c.name
    FROM church_users cu JOIN churches c ON c.id = cu.church_id
    WHERE cu.user_id = p_user_id AND cu.is_active AND c.is_active
$$;


-- =============================================================================
-- 4. CHURCH SETTINGS (typed key/value; replaces tbl_settings)
-- =============================================================================
CREATE TABLE church_settings (
    church_id    uuid NOT NULL REFERENCES churches(id),
    key          text NOT NULL,            -- 'receipt.footer', 'fiscal_year.start_month'
    value        jsonb NOT NULL,
    updated_by   uuid REFERENCES users(id),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (church_id, key)
);


CREATE OR REPLACE FUNCTION church_setting(p_church_id uuid, p_key text, p_default jsonb)
RETURNS jsonb LANGUAGE sql STABLE AS $$
    SELECT coalesce((SELECT value FROM church_settings WHERE church_id = p_church_id AND key = p_key), p_default)
$$;


-- =============================================================================
-- 5. CONTACT POINTS: several phones / emails per person (replaces tbl_phone and
-- tbl_email). people.phone_mobile / people.email stay as the quick primary.
-- Used by notifications (part 6) to pick where a message goes.
-- =============================================================================
CREATE TYPE contact_channel_type AS ENUM ('sms', 'email', 'whatsapp');

CREATE TABLE contact_points (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id     uuid NOT NULL,
    person_id     uuid NOT NULL,
    channel       contact_channel_type NOT NULL,
    address       text NOT NULL,             -- E.164 phone (+2557...) or email
    label         text,                      -- 'personal', 'work', 'home'
    is_primary    boolean NOT NULL DEFAULT false,
    verified_at   timestamptz,
    opted_out_at  timestamptz,               -- replied STOP / unsubscribed
    created_at    timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (church_id, person_id, channel, address),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX contact_points_one_primary
    ON contact_points (church_id, person_id, channel) WHERE is_primary;


-- =============================================================================
-- 6. DOCUMENT NUMBERING: gap-free per church, per document type, per year.
-- Receipt numbers, voucher numbers, journal numbers.
-- =============================================================================
CREATE TABLE document_sequences (
    church_id    uuid NOT NULL REFERENCES churches(id),
    doc_type     text NOT NULL,         -- 'receipt', 'payment', 'journal', 'expense_request', 'transfer'
    year         smallint NOT NULL,
    prefix       text NOT NULL DEFAULT '',
    next_value   bigint NOT NULL DEFAULT 1,
    PRIMARY KEY (church_id, doc_type, year)
);

-- Locks the row, so numbers stay gap-free inside the calling transaction.
-- Replaced in part 15 (015_...sql): the date defaults to the church's own day
CREATE OR REPLACE FUNCTION next_document_number(p_doc_type text, p_date date DEFAULT current_date)
RETURNS text LANGUAGE plpgsql AS $$
DECLARE
    v_year  smallint := extract(year FROM p_date);
    v_n     bigint;
    v_pref  text;
BEGIN
    INSERT INTO document_sequences (church_id, doc_type, year, prefix)
    VALUES (current_church_id(), p_doc_type, v_year,
            upper(left(p_doc_type, 3)) || '-' || v_year || '-')
    ON CONFLICT DO NOTHING;

    UPDATE document_sequences
       SET next_value = next_value + 1
     WHERE church_id = current_church_id() AND doc_type = p_doc_type AND year = v_year
    RETURNING next_value - 1, prefix INTO v_n, v_pref;

    RETURN v_pref || lpad(v_n::text, 6, '0');
END $$;


-- =============================================================================
-- 7. AUDIT LOG: automatic, row-level, append-only. Replaces tbl_audit,
-- tbl_activationlog, tbl_locationlog and tbl_reversallog (which recorded
-- free-text sentences). Triggers are attached to tables in later parts.
-- =============================================================================
CREATE TABLE audit_log (
    id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    church_id     uuid,                       -- NULL for global tables
    user_id       uuid,
    table_name    text NOT NULL,
    row_id        text,
    action        text NOT NULL CHECK (action IN ('INSERT', 'UPDATE', 'DELETE')),
    old_data      jsonb,
    new_data      jsonb,
    occurred_at   timestamptz NOT NULL DEFAULT now(),
    client_ip     inet,
    txid          bigint NOT NULL DEFAULT txid_current()
);
CREATE INDEX audit_log_church_time_idx ON audit_log (church_id, occurred_at DESC);
CREATE INDEX audit_log_row_idx ON audit_log (table_name, row_id);

CREATE OR REPLACE FUNCTION audit_row() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
    v_old jsonb := CASE WHEN TG_OP IN ('UPDATE', 'DELETE') THEN to_jsonb(OLD) END;
    v_new jsonb := CASE WHEN TG_OP IN ('INSERT', 'UPDATE') THEN to_jsonb(NEW) END;
    v_row jsonb := coalesce(v_new, v_old);
BEGIN
    IF TG_OP = 'UPDATE' AND v_old = v_new THEN
        RETURN NULL;
    END IF;
    INSERT INTO audit_log (church_id, user_id, table_name, row_id, action, old_data, new_data, client_ip)
    VALUES (
        (v_row ->> 'church_id')::uuid,
        current_app_user_id(),
        TG_TABLE_NAME,
        coalesce(v_row ->> 'id', v_row ->> 'person_id', v_row ->> 'user_id', v_row ->> 'key'),
        TG_OP, v_old, v_new,
        NULLIF(current_setting('app.client_ip', true), '')::inet
    );
    RETURN NULL;
END $$;

-- Helper for later parts: attach the audit trigger to a list of tables
CREATE OR REPLACE FUNCTION enable_audit(VARIADIC p_tables text[]) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY p_tables LOOP
        EXECUTE format('CREATE OR REPLACE TRIGGER trg_audit AFTER INSERT OR UPDATE OR DELETE ON %I
                        FOR EACH ROW EXECUTE FUNCTION audit_row()', t);
    END LOOP;
END $$;

SELECT enable_audit('people', 'membership_events', 'parent_child', 'marriages',
                    'households', 'household_members', 'group_memberships',
                    'church_users', 'church_user_roles', 'role_permissions', 'church_settings');


-- =============================================================================
-- 8. SEED DEFAULT ROLES (extends seed_church_defaults from 001)
-- =============================================================================
CREATE OR REPLACE FUNCTION seed_church_roles(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO roles (church_id, name, description, is_system) VALUES
        (p_church_id, 'Administrator',       'Full access to this church', true),
        (p_church_id, 'Treasurer',           'Runs the treasury', true),
        (p_church_id, 'Assistant Treasurer', 'Records giving and prepares payments', true),
        (p_church_id, 'Receiver / Teller',   'Records tithes and offerings only', true),
        (p_church_id, 'Clerk',               'Keeps the membership records', true),
        (p_church_id, 'Pastor / Elder',      'Views members and reports, approves expenses', true),
        (p_church_id, 'Auditor',             'Read-only access to everything incl. audit log', true)
    ON CONFLICT DO NOTHING;

    INSERT INTO role_permissions (church_id, role_id, permission_code)
    SELECT p_church_id, r.id, p.code
    FROM roles r
    JOIN permissions p ON
        -- choosing a receipt's Sabbath is the Treasurer's alone, not the Administrator's
        (r.name = 'Administrator'       AND p.code <> 'receipts.report_date')
     OR (r.name = 'Treasurer'           AND p.module NOT IN ('admin') )
     OR (r.name = 'Treasurer'           AND p.code = 'audit.view')
     OR (r.name = 'Assistant Treasurer' AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat', 'expenses.request', 'payments.create',
                                                      'transfers.create', 'transfers.approve', 'ledger.view'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;


-- =============================================================================
-- 9. ROW-LEVEL SECURITY
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY[
        'church_users', 'roles', 'role_permissions', 'church_user_roles',
        'church_settings', 'contact_points', 'document_sequences'
    ] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;

-- Audit log: a church reads its own rows; nobody can change them
ALTER TABLE audit_log ENABLE ROW LEVEL SECURITY;
CREATE POLICY audit_read ON audit_log FOR SELECT USING (church_id = current_church_id());

-- organizations, permissions: shared reference data, readable by all.
-- users: global identity; the app reads/updates its own row at login.
GRANT USAGE ON SCHEMA public TO app_user;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO app_user;
REVOKE INSERT, UPDATE, DELETE ON organizations, permissions FROM app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON audit_log FROM app_user;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO app_user;
