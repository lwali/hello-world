-- =============================================================================
-- SDA Church Treasury App — Part 44: what the fixed assets screens need.
-- Target: PostgreSQL 14+ (tested on 16). Run after 043.
--
-- Part 5 made the register (asset_categories, fixed_assets) and part 2 the
-- permission 'assets.manage', but nothing checked that permission, nothing
-- said what a valid asset is, and anyone in the church could read the table.
-- This part finishes the register so the screens can stand on it.
--
-- 1. WHO. 'assets.manage' (the Treasurer, since part 2) adds and changes
--    assets and their categories and records checks. The new 'assets.view'
--    reads the register: Treasurer, Assistant Treasurer, Pastor / Elder,
--    Auditor and Administrator. Both are checked here, in the tables' guards
--    and in the row-level security of fixed_assets and asset_checks, so a
--    user with neither permission reads no asset at all.
--
-- 2. THE REGISTER IS A LIST, NOT A LEDGER ACCOUNT. A church's books are kept
--    by fund: what is bought is an expense of the fund that paid, on the day
--    it is paid. The register records what the church owns, what it cost,
--    where it is and who looks after it. Nothing here posts to the ledger, no
--    fund balance or report of the treasury changes, and "book value" is a
--    figure of the register only: cost written down in equal monthly parts
--    over the useful life (the asset's own, else its category's). An asset
--    with no useful life (land) keeps its cost. An asset may name the fund
--    that paid and the paid voucher that bought it.
--
-- 3. WHAT AN ASSET IS.
--      * a tag number, given by the database (FA-0001 ...) when none is typed;
--      * a quantity, so "Plastic chairs x 200" is one line with its total cost;
--      * how it came (bought, donated, built, other), its condition;
--      * in use, in repair, lost or disposed of. Lost and disposed of need
--        the date; disposed of needs how (sold, given away, scrapped) and,
--        when sold, may carry what it was sold for. Money from a sale is
--        received at the desk like any other income: this part posts nothing.
--      * an asset is never deleted, except on the day it was entered (a
--        typing mistake). After that it leaves by being disposed of or lost,
--        and stays in the register with its history.
--
-- 4. CHECKING THE ASSETS (asset_checks). Whoever counts the assets records,
--    per asset: the day, found or not found, its condition, where it was and
--    a note. A check is added and never changed. The latest check updates the
--    asset's condition, place and "last checked" date. An asset not found is
--    not marked lost by the check: that is a decision, taken on the asset.
--
-- 5. FOR THE SCREENS.
--      asset_register([as_of])         every asset as it stood on a day, with
--                                      the names it points at and its book value
--      asset_register_totals([as_of])  the same in totals: per category, per
--                                      status, not checked in a year, warranty
--                                      ending soon
--      seed_asset_defaults(church)     the usual categories, with useful lives
--                                      the church can change
-- =============================================================================

-- =============================================================================
-- 1. THE PERMISSION
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('assets.view', 'assets', 'See the fixed asset register')
ON CONFLICT (code) DO NOTHING;

CREATE OR REPLACE FUNCTION administrator_permissions() RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT ARRAY['users.manage', 'settings.manage', 'notifications.templates', 'audit.view',
                 'members.view', 'members.manage', 'members.portal', 'notifications.manage',
                 'receipts.view', 'ledger.view', 'sms.bulk', 'billing.view', 'assets.view']
$$;

-- Part 33's function with 'assets.view' for the Assistant Treasurer and the
-- Pastor / Elder. The Treasurer has every permission outside administration
-- and the Auditor every '.view', so both have it already.
CREATE OR REPLACE FUNCTION seed_church_roles(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO roles (church_id, name, description, is_system) VALUES
        (p_church_id, 'Administrator',       'Sets up the church, its users and money accounts; records no money', true),
        (p_church_id, 'Treasurer',           'Runs the treasury', true),
        (p_church_id, 'Assistant Treasurer', 'Records giving, prepares payments, and is a second person on approvals', true),
        (p_church_id, 'Receiver / Teller',   'Records tithes and offerings only', true),
        (p_church_id, 'Clerk',               'Keeps the membership records', true),
        (p_church_id, 'Pastor / Elder',      'Views members and reports; a second person on approvals', true),
        (p_church_id, 'Auditor',             'Read-only access to everything incl. audit log', true)
    ON CONFLICT DO NOTHING;

    INSERT INTO role_permissions (church_id, role_id, permission_code)
    SELECT p_church_id, r.id, p.code
    FROM roles r
    JOIN permissions p ON
        (r.name = 'Administrator'       AND p.code = ANY (administrator_permissions()))
     OR (r.name = 'Treasurer'           AND p.module NOT IN ('admin') )
     OR (r.name = 'Treasurer'           AND p.code = 'audit.view')
     OR (r.name = 'Assistant Treasurer' AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.void.approve',
                                                      'tellers.supervise', 'receipts.print', 'batches.close',
                                                      'members.chat', 'expenses.request', 'payments.create',
                                                      'payments.approve', 'transfers.create', 'transfers.approve',
                                                      'funds.transfer.request', 'funds.transfer.approve',
                                                      'ledger.view', 'pledges.manage', 'assets.view'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage', 'sms.bulk'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view',
                                                      'receipts.void.approve', 'payments.approve',
                                                      'funds.transfer.approve', 'transfers.approve', 'sms.bulk',
                                                      'assets.view'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'assets.view' FROM roles r
 WHERE r.is_system AND r.name IN ('Administrator', 'Treasurer', 'Assistant Treasurer', 'Pastor / Elder', 'Auditor')
ON CONFLICT DO NOTHING;


-- =============================================================================
-- 2. THE TABLES
-- =============================================================================
ALTER TABLE asset_categories
    ADD COLUMN is_active boolean NOT NULL DEFAULT true,
    ADD CONSTRAINT asset_categories_name_check CHECK (btrim(name) <> ''),
    ADD CONSTRAINT asset_categories_life_check CHECK (useful_life_months > 0);

ALTER TABLE fixed_assets
    ADD COLUMN quantity         integer NOT NULL DEFAULT 1 CHECK (quantity > 0),
    ADD COLUMN acquired_how     text NOT NULL DEFAULT 'bought'
                                CHECK (acquired_how IN ('bought', 'donated', 'built', 'other')),
    ADD COLUMN condition        text NOT NULL DEFAULT 'good' CHECK (condition IN ('good', 'fair', 'poor')),
    ADD COLUMN last_checked_on  date,
    ADD COLUMN disposal_method  text CHECK (disposal_method IN ('sold', 'given_away', 'scrapped')),
    ADD COLUMN status_note      text,           -- why it is in repair, how it was lost, who it was sold or given to
    ADD COLUMN created_by       uuid REFERENCES users(id),
    ADD CONSTRAINT fixed_assets_church_id_id_key UNIQUE (church_id, id),
    ADD CONSTRAINT fixed_assets_name_check     CHECK (btrim(name) <> ''),
    ADD CONSTRAINT fixed_assets_cost_check     CHECK (cost >= 0),
    ADD CONSTRAINT fixed_assets_life_check     CHECK (useful_life_months > 0),
    ADD CONSTRAINT fixed_assets_disposal_check CHECK (disposal_value >= 0);
CREATE INDEX fixed_assets_church_idx ON fixed_assets (church_id, status, category_id);

CREATE TABLE asset_checks (
    id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id   uuid NOT NULL REFERENCES churches(id) DEFAULT current_church_id(),
    asset_id    uuid NOT NULL,
    checked_on  date NOT NULL,
    found       boolean NOT NULL DEFAULT true,
    condition   text CHECK (condition IN ('good', 'fair', 'poor')),     -- as found; empty when it was not found
    location    text,                                                   -- where it was found
    notes       text,
    checked_by  uuid NOT NULL REFERENCES users(id),
    created_at  timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (church_id, asset_id) REFERENCES fixed_assets (church_id, id) ON DELETE CASCADE
);
CREATE INDEX asset_checks_asset_idx ON asset_checks (church_id, asset_id, checked_on DESC);


-- =============================================================================
-- 3. THE GUARDS
-- =============================================================================
CREATE TRIGGER trg_permission_guard BEFORE INSERT OR UPDATE OR DELETE ON asset_categories
    FOR EACH ROW EXECUTE FUNCTION permission_guard('assets.manage', 'add or change an asset category');

-- The next free tag of the church: FA-0001, FA-0002 ...
CREATE OR REPLACE FUNCTION next_asset_tag(p_church_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE v_n bigint; v_tag text;
BEGIN
    INSERT INTO document_sequences (church_id, doc_type, year, prefix)
    VALUES (p_church_id, 'fixed_asset', 0, 'FA-')
    ON CONFLICT DO NOTHING;
    LOOP
        UPDATE document_sequences SET next_value = next_value + 1
         WHERE church_id = p_church_id AND doc_type = 'fixed_asset' AND year = 0
        RETURNING next_value - 1 INTO v_n;
        v_tag := 'FA-' || lpad(v_n::text, 4, '0');
        -- a tag typed by hand may already hold this number
        EXIT WHEN NOT EXISTS (SELECT 1 FROM fixed_assets WHERE church_id = p_church_id AND tag_number = v_tag);
    END LOOP;
    RETURN v_tag;
END $$;

CREATE OR REPLACE FUNCTION fixed_assets_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_today date; v_status text;
BEGIN
    IF app_is_acting() THEN
        PERFORM require_permission('assets.manage', 'add or change a fixed asset');
    END IF;

    IF TG_OP = 'DELETE' THEN
        IF app_is_acting()
           AND (OLD.created_at AT TIME ZONE (SELECT timezone FROM churches WHERE id = OLD.church_id))::date
               <> church_today(OLD.church_id) THEN
            RAISE EXCEPTION 'An asset is not deleted after the day it was entered; record that it was disposed of or lost instead';
        END IF;
        RETURN OLD;
    END IF;

    v_today := church_today(NEW.church_id);

    IF TG_OP = 'INSERT' THEN
        NEW.created_by := coalesce(current_app_user_id(), NEW.created_by);
        NEW.tag_number := nullif(btrim(NEW.tag_number), '');
        IF NEW.tag_number IS NULL THEN
            NEW.tag_number := next_asset_tag(NEW.church_id);
        END IF;
    ELSE
        IF app_is_acting() AND (NEW.church_id, NEW.created_at) IS DISTINCT FROM (OLD.church_id, OLD.created_at) THEN
            RAISE EXCEPTION 'An asset stays in the church and on the day it was entered';
        END IF;
        NEW.created_by := OLD.created_by;
        NEW.tag_number := coalesce(nullif(btrim(NEW.tag_number), ''), OLD.tag_number);
    END IF;

    IF NEW.acquired_date > v_today THEN
        RAISE EXCEPTION 'The date the asset was acquired (%) is in the future', NEW.acquired_date;
    END IF;

    IF NEW.payment_id IS NOT NULL AND (TG_OP = 'INSERT' OR NEW.payment_id IS DISTINCT FROM OLD.payment_id) THEN
        SELECT status INTO v_status FROM payments WHERE id = NEW.payment_id AND church_id = NEW.church_id;
        IF v_status IS DISTINCT FROM 'paid' THEN
            RAISE EXCEPTION 'An asset points at a voucher that was paid; this one is not';
        END IF;
    END IF;

    IF NEW.status IN ('lost', 'disposed') THEN
        IF NEW.disposed_date IS NULL THEN
            RAISE EXCEPTION 'Give the date the asset was disposed of or lost';
        END IF;
        IF NEW.disposed_date > v_today THEN
            RAISE EXCEPTION 'The date the asset was disposed of or lost (%) is in the future', NEW.disposed_date;
        END IF;
        IF NEW.disposed_date < NEW.acquired_date THEN
            RAISE EXCEPTION 'The asset was acquired on %; it cannot have left before that', NEW.acquired_date;
        END IF;
        IF NEW.status = 'disposed' AND NEW.disposal_method IS NULL THEN
            RAISE EXCEPTION 'Say how the asset was disposed of: sold, given away or scrapped';
        END IF;
        IF NEW.status = 'lost' THEN
            NEW.disposal_method := NULL;
        END IF;
        IF NEW.disposal_method IS DISTINCT FROM 'sold' THEN
            NEW.disposal_value := NULL;
        END IF;
    ELSE
        NEW.disposed_date := NULL; NEW.disposal_method := NULL; NEW.disposal_value := NULL;
    END IF;

    RETURN NEW;
END $$;

CREATE TRIGGER trg_fixed_assets_guard BEFORE INSERT OR UPDATE OR DELETE ON fixed_assets
    FOR EACH ROW EXECUTE FUNCTION fixed_assets_guard();

-- A check is added, never changed. It carries who made it, and the asset then
-- shows what the latest check found.
CREATE OR REPLACE FUNCTION asset_checks_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE a fixed_assets;
BEGIN
    IF app_is_acting() THEN
        PERFORM require_permission('assets.manage', 'record a check of the assets');
        PERFORM require_church_access();
        NEW.checked_by := current_app_user_id();
    END IF;

    SELECT * INTO a FROM fixed_assets WHERE id = NEW.asset_id AND church_id = NEW.church_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Asset not found';
    END IF;
    IF a.status IN ('lost', 'disposed') THEN
        RAISE EXCEPTION '% is no longer in the register''s count: it was disposed of or lost on %', a.name, a.disposed_date;
    END IF;
    IF NEW.checked_on > church_today(NEW.church_id) THEN
        RAISE EXCEPTION 'The date of the check (%) is in the future', NEW.checked_on;
    END IF;
    IF NEW.checked_on < a.acquired_date THEN
        RAISE EXCEPTION 'The asset was acquired on %; it cannot have been checked before that', a.acquired_date;
    END IF;

    NEW.location := nullif(btrim(NEW.location), '');
    NEW.notes    := nullif(btrim(NEW.notes), '');
    IF NEW.found THEN
        NEW.condition := coalesce(NEW.condition, a.condition);
    ELSE
        NEW.condition := NULL; NEW.location := NULL;
    END IF;
    RETURN NEW;
END $$;

CREATE OR REPLACE FUNCTION asset_checks_applied() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    UPDATE fixed_assets a
       SET last_checked_on = NEW.checked_on,
           condition       = coalesce(NEW.condition, a.condition),
           location        = coalesce(NEW.location, a.location)
     WHERE a.id = NEW.asset_id
       AND (a.last_checked_on IS NULL OR a.last_checked_on <= NEW.checked_on);
    RETURN NULL;
END $$;

CREATE TRIGGER trg_asset_checks_guard BEFORE INSERT ON asset_checks
    FOR EACH ROW EXECUTE FUNCTION asset_checks_guard();
CREATE TRIGGER trg_asset_checks_applied AFTER INSERT ON asset_checks
    FOR EACH ROW EXECUTE FUNCTION asset_checks_applied();


-- =============================================================================
-- 4. WHO READS THE REGISTER
-- =============================================================================
DROP POLICY tenant_isolation ON fixed_assets;
CREATE POLICY tenant_isolation ON fixed_assets
    USING (church_id = current_church_id()
           AND (SELECT has_permission('assets.view') OR has_permission('assets.manage')))
    WITH CHECK (church_id = current_church_id());

ALTER TABLE asset_checks ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON asset_checks
    USING (church_id = current_church_id()
           AND (SELECT has_permission('assets.view') OR has_permission('assets.manage')))
    WITH CHECK (church_id = current_church_id());

SELECT enable_audit('asset_categories', 'asset_checks');


-- =============================================================================
-- 5. BOOK VALUE AND THE REGISTER
-- =============================================================================
-- Whole months from one day to another, never below zero.
CREATE OR REPLACE FUNCTION months_between(p_from date, p_to date) RETURNS integer
LANGUAGE sql IMMUTABLE AS $$
    SELECT greatest(0, (extract(year FROM age(p_to, p_from)) * 12 + extract(month FROM age(p_to, p_from)))::int)
$$;

-- Cost written down in equal monthly parts over the useful life. With no
-- useful life or no date the asset keeps its cost.
CREATE OR REPLACE FUNCTION asset_book_value(p_cost numeric, p_life_months integer, p_acquired date, p_as_of date)
RETURNS numeric LANGUAGE sql IMMUTABLE AS $$
    SELECT CASE WHEN p_cost IS NULL THEN NULL
                WHEN p_life_months IS NULL OR p_acquired IS NULL THEN p_cost
                ELSE round(p_cost * greatest(0, p_life_months - months_between(p_acquired, p_as_of)) / p_life_months, 2)
           END
$$;

-- Every asset as it stood on a day. An asset acquired after the day is left
-- out; one that left after the day is still in use on it. Runs as the caller.
CREATE OR REPLACE FUNCTION asset_register(p_as_of date DEFAULT NULL)
RETURNS TABLE (
    id uuid, tag_number text, name text, quantity integer,
    category_id uuid, category_name text,
    model text, serial_number text, description text, location text,
    group_id uuid, group_name text, custodian_person_id uuid, custodian_name text,
    supplier text, acquired_date date, acquired_how text, cost numeric,
    fund_id uuid, fund_name text, fund_name_local text, payment_id uuid, voucher_number text,
    life_months integer, warranty_expires date,
    status text, condition text, last_checked_on date,
    disposed_date date, disposal_method text, disposal_value numeric, status_note text,
    months_used integer, depreciation numeric, book_value numeric, created_at timestamptz
)
LANGUAGE plpgsql STABLE AS $$
#variable_conflict use_column
DECLARE v_day date := coalesce(p_as_of, church_today());
BEGIN
    IF NOT (has_permission('assets.view') OR has_permission('assets.manage')) THEN
        RAISE EXCEPTION 'You do not have permission to % (%)', 'see the fixed asset register', 'assets.view'
            USING ERRCODE = 'insufficient_privilege';
    END IF;

    RETURN QUERY
    WITH a AS (
        SELECT f.*, c.name AS category_name, coalesce(f.useful_life_months, c.useful_life_months) AS life,
               (f.status IN ('lost', 'disposed') AND f.disposed_date <= v_day) AS gone
        FROM fixed_assets f
        LEFT JOIN asset_categories c ON c.id = f.category_id
        WHERE f.church_id = current_church_id()
          AND (f.acquired_date IS NULL OR f.acquired_date <= v_day)
    )
    SELECT a.id, a.tag_number, a.name, a.quantity,
           a.category_id, a.category_name,
           a.model, a.serial_number, a.description, a.location,
           a.group_id, g.name, a.custodian_person_id,
           nullif(concat_ws(' ', p.first_name, p.last_name), ''),
           a.supplier, a.acquired_date, a.acquired_how, a.cost,
           a.fund_id, fd.name, fd.name_local, a.payment_id, y.voucher_number,
           a.life, a.warranty_expires,
           CASE WHEN a.gone THEN a.status WHEN a.status IN ('lost', 'disposed') THEN 'in_use' ELSE a.status END,
           a.condition, a.last_checked_on,
           CASE WHEN a.gone THEN a.disposed_date END, CASE WHEN a.gone THEN a.disposal_method END,
           CASE WHEN a.gone THEN a.disposal_value END, a.status_note,
           CASE WHEN a.acquired_date IS NOT NULL
                THEN months_between(a.acquired_date, CASE WHEN a.gone THEN a.disposed_date ELSE v_day END) END,
           CASE WHEN a.gone THEN a.cost
                ELSE a.cost - asset_book_value(a.cost, a.life, a.acquired_date, v_day) END,
           CASE WHEN a.gone THEN 0::numeric
                ELSE asset_book_value(a.cost, a.life, a.acquired_date, v_day) END,
           a.created_at
    FROM a
    LEFT JOIN groups g   ON g.id = a.group_id
    LEFT JOIN people p   ON p.id = a.custodian_person_id
    LEFT JOIN funds fd   ON fd.id = a.fund_id
    LEFT JOIN payments y ON y.id = a.payment_id
    ORDER BY a.category_name NULLS LAST, a.name, a.tag_number;
END $$;

-- The register in totals. "held" is what the church still has on the day (in
-- use or in repair); lost and disposed of are counted apart.
CREATE OR REPLACE FUNCTION asset_register_totals(p_as_of date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE v_day date := coalesce(p_as_of, church_today()); v jsonb;
BEGIN
    WITH r AS (SELECT * FROM asset_register(v_day)),
         held AS (SELECT * FROM r WHERE status IN ('in_use', 'in_repair'))
    SELECT jsonb_build_object(
        'as_of', v_day,
        'lines', (SELECT count(*) FROM held),
        'items', coalesce((SELECT sum(quantity) FROM held), 0),
        'cost', coalesce((SELECT sum(cost) FROM held), 0),
        'depreciation', coalesce((SELECT sum(depreciation) FROM held), 0),
        'book_value', coalesce((SELECT sum(book_value) FROM held), 0),
        'no_cost', (SELECT count(*) FROM held WHERE cost IS NULL),
        'in_repair', (SELECT count(*) FROM held WHERE status = 'in_repair'),
        'lost', (SELECT count(*) FROM r WHERE status = 'lost'),
        'disposed', (SELECT count(*) FROM r WHERE status = 'disposed'),
        'sold_for', coalesce((SELECT sum(disposal_value) FROM r WHERE status = 'disposed'), 0),
        'not_checked', (SELECT count(*) FROM held
                         WHERE last_checked_on IS NULL OR last_checked_on < (v_day - interval '1 year')::date),
        'warranty_ending', (SELECT count(*) FROM held
                             WHERE warranty_expires BETWEEN v_day AND v_day + 60),
        'categories', coalesce((SELECT jsonb_agg(jsonb_build_object(
                            'category_id', category_id, 'name', category_name, 'lines', lines, 'items', items,
                            'cost', cost, 'depreciation', depreciation, 'book_value', book_value)
                          ORDER BY category_name NULLS LAST)
                        FROM (SELECT category_id, category_name, count(*) AS lines, sum(quantity) AS items,
                                     coalesce(sum(cost), 0) AS cost, coalesce(sum(depreciation), 0) AS depreciation,
                                     coalesce(sum(book_value), 0) AS book_value
                                FROM held GROUP BY category_id, category_name) c), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 6. THE USUAL CATEGORIES
-- =============================================================================
CREATE OR REPLACE FUNCTION seed_asset_defaults(p_church_id uuid) RETURNS void
LANGUAGE sql AS $$
    INSERT INTO asset_categories (church_id, name, useful_life_months)
    SELECT p_church_id, x.name, x.months
    FROM (VALUES
        ('Land',                           NULL),
        ('Buildings',                      600),
        ('Furniture',                      120),
        ('Musical instruments',            120),
        ('Sound and media equipment',      60),
        ('Computers and office equipment', 48),
        ('Kitchen equipment',              60),
        ('Generators and machinery',       120),
        ('Vehicles',                       60),
        ('Other assets',                   60)
    ) AS x(name, months)
    ON CONFLICT DO NOTHING;
$$;

-- Part 6's function with the asset categories added.
CREATE OR REPLACE FUNCTION setup_church(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM seed_church_defaults(p_church_id);     -- 001: group types and roles
    PERFORM seed_church_roles(p_church_id);        -- 002: user roles and permissions
    PERFORM seed_ledger_defaults(p_church_id);     -- 003: chart of accounts and funds
    PERFORM seed_giving_defaults(p_church_id);     -- 004: giving categories and splits
    PERFORM seed_expense_defaults(p_church_id);    -- 005: expense categories
    PERFORM seed_asset_defaults(p_church_id);      -- 044: asset categories
    INSERT INTO church_settings (church_id, key, value) VALUES
        (p_church_id, 'notifications.guardians_of_minors', 'true'),
        (p_church_id, 'notifications.minor_age',           '18'),
        (p_church_id, 'notifications.send_mode',           '"teller_close"'),
        (p_church_id, 'notifications.auto_release_hours',  '0')
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist
SELECT seed_asset_defaults(id) FROM churches;


-- =============================================================================
-- 7. GRANTS
-- =============================================================================
GRANT SELECT, INSERT ON asset_checks TO app_user;

REVOKE EXECUTE ON FUNCTION next_asset_tag(uuid), fixed_assets_guard(), asset_checks_guard(), asset_checks_applied(),
    asset_register(date), asset_register_totals(date), seed_asset_defaults(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION next_asset_tag(uuid), asset_register(date), asset_register_totals(date) TO app_user;
GRANT EXECUTE ON FUNCTION months_between(date, date), asset_book_value(numeric, integer, date, date) TO app_user;
