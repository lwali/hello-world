-- =============================================================================
-- SDA Church Treasury App — Part 47: the giving setup of a church.
-- Target: PostgreSQL 14+ (tested on 16). Run after 046.
--
-- How a receipt is posted is decided by three tables each church has had
-- since parts 3 and 4: its funds, its kinds of giving (giving_categories) and
-- how each giving is shared out between funds (giving_category_allocations:
-- which fund gets what percentage, and on which ledger account). A new church
-- gets the usual ones from seed_ledger_defaults and seed_giving_defaults, and
-- that stays so. Until now nothing said who may change them, and no screen
-- did. This part lets the church change its own, safely.
--
-- 1. WHO. The new permission 'giving.setup' adds and changes funds, kinds of
--    giving and the shares. It belongs to administration, so the church's
--    Administrator has it and the Treasurer does not; a church can give it to
--    another role on Users and roles. It is checked here, in the guards of the
--    three tables, not only on the screen. Everyone in the church still reads
--    the three tables: the desk needs them to issue a receipt.
--
-- 2. FUNDS AND KINDS OF GIVING are plain rows with a guard.
--      * A code is written in capitals, is the church's own and never changes:
--        screens and reports find the standard ones (TITHE, COMBINED, LOCAL)
--        by it.
--      * A fund keeps its kind (held for the conference, church budget, set
--        aside for a purpose): the remittance and the reports stand on it.
--      * A fund's usual account is one the church owes on (liability) for
--        money held for the conference, an income account for its own money.
--        A fund held for the conference must have one, and is remitted to the
--        church's conference.
--      * Neither is deleted. One that is no longer wanted is marked not in
--        use: it leaves the lists and keeps its history. A fund is not put
--        out of use while it holds money or while a giving in use shares
--        money to it.
--
-- 3. THE SHARES ARE DATED, AND WHAT IS POSTED NEVER MOVES. post_receipt
--    (part 4) reads the shares in force on the receipt's date and writes the
--    journal; a later change of the shares touches no posted receipt. So that
--    the record of what was in force stays true, the shares are written only
--    by a step:
--      set_giving_split(giving, lines, [from])
--        lines   [{"fund_id": .., "percentage": 58, "account_id": ..}, ...]
--                in the order they are posted (the last takes the rounding
--                remainder); account_id may be left out: the fund's usual
--                account. They must add up to exactly 100.
--        from    the day the new shares start. They never start on or before
--                the day of the last receipt issued for this giving
--                (giving_split_earliest): the old shares are ended the day
--                before and kept. Left out: today, or the first day allowed
--                if that is later; a giving no receipt was ever issued for
--                has its shares replaced from the start.
--                A day in the future is allowed ("from 1 January").
--      Shares that were to start on or after that day are replaced.
--    add_giving_category(data, fund) adds a giving with all of it going to
--    one fund, so no giving is ever without shares.
-- =============================================================================

-- =============================================================================
-- 1. THE PERMISSION
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('giving.setup', 'admin', 'Change the kinds of giving, the funds and how each giving is shared out')
ON CONFLICT (code) DO NOTHING;

-- seed_church_roles (part 46) gives the Administrator this list. The
-- Treasurer has every permission outside module 'admin', so does not get it.
CREATE OR REPLACE FUNCTION administrator_permissions() RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT ARRAY['users.manage', 'settings.manage', 'notifications.templates', 'audit.view',
                 'members.view', 'members.manage', 'members.portal', 'notifications.manage',
                 'receipts.view', 'ledger.view', 'sms.bulk', 'billing.view', 'assets.view',
                 'giving.setup']
$$;

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'giving.setup' FROM roles r
 WHERE r.is_system AND r.name = 'Administrator'
ON CONFLICT DO NOTHING;


-- =============================================================================
-- 2. GUARDS
-- =============================================================================
CREATE OR REPLACE FUNCTION giving_step() RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT coalesce(current_setting('app.giving_step', true), '') = 'on'
$$;

CREATE OR REPLACE FUNCTION funds_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE a record; v_giving text;
BEGIN
    IF NOT app_is_acting() THEN
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    PERFORM require_permission('giving.setup', 'add or change a fund');
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A fund is not deleted; mark it as no longer in use instead';
    END IF;

    NEW.name := btrim(NEW.name);
    IF NEW.name = '' THEN RAISE EXCEPTION 'Give the fund a name'; END IF;

    IF TG_OP = 'INSERT' THEN
        NEW.code := upper(btrim(NEW.code));
        IF NEW.code !~ '^[A-Z0-9_]{2,20}$' THEN
            RAISE EXCEPTION 'A code is 2 to 20 capital letters, digits or _ with no spaces';
        END IF;
        IF EXISTS (SELECT 1 FROM funds WHERE church_id = NEW.church_id AND code = NEW.code) THEN
            RAISE EXCEPTION 'Another fund already has the code %', NEW.code;
        END IF;
        IF NEW.fund_class = 'conference' AND NEW.remit_to_org_id IS NULL THEN
            NEW.remit_to_org_id := (SELECT conference_id FROM churches WHERE id = NEW.church_id);
        END IF;
    ELSE
        IF NEW.code IS DISTINCT FROM OLD.code OR NEW.fund_class IS DISTINCT FROM OLD.fund_class THEN
            RAISE EXCEPTION 'A fund keeps its code and its kind; add a new fund instead';
        END IF;
        IF OLD.is_active AND NOT NEW.is_active THEN
            IF fund_balance(OLD.id) <> 0 THEN
                RAISE EXCEPTION 'The fund % still holds money; it stays in use until its balance is nil', OLD.name;
            END IF;
            SELECT c.name INTO v_giving
              FROM giving_category_allocations g JOIN giving_categories c ON c.id = g.category_id
             WHERE g.fund_id = OLD.id AND c.is_active
               AND (g.effective_to IS NULL OR g.effective_to >= church_today(OLD.church_id))
             ORDER BY c.sort_order LIMIT 1;
            IF v_giving IS NOT NULL THEN
                RAISE EXCEPTION 'The giving "%" shares money to the fund %; change its shares first', v_giving, OLD.name;
            END IF;
        END IF;
    END IF;

    IF NEW.default_account_id IS NULL THEN
        IF NEW.fund_class = 'conference' THEN
            RAISE EXCEPTION 'A fund held for the conference needs the account the church owes it on';
        END IF;
    ELSIF TG_OP = 'INSERT' OR NEW.default_account_id IS DISTINCT FROM OLD.default_account_id THEN
        SELECT * INTO a FROM ledger_accounts WHERE id = NEW.default_account_id AND church_id = NEW.church_id;
        IF a.id IS NULL OR a.is_header OR NOT a.is_active THEN
            RAISE EXCEPTION 'Choose an account that is in use';
        END IF;
        IF NEW.fund_class = 'conference' AND a.account_type <> 'liability' THEN
            RAISE EXCEPTION 'Money held for the conference (%) is recorded on an account of what the church owes, not on %', NEW.name, a.name;
        END IF;
        IF NEW.fund_class <> 'conference' AND a.account_type <> 'income' THEN
            RAISE EXCEPTION 'The church''s own money (%) is recorded on an income account, not on %', NEW.name, a.name;
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_funds_guard BEFORE INSERT OR UPDATE OR DELETE ON funds
    FOR EACH ROW EXECUTE FUNCTION funds_guard();

CREATE OR REPLACE FUNCTION giving_categories_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NOT app_is_acting() THEN
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    PERFORM require_permission('giving.setup', 'add or change a kind of giving');
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A giving is not deleted; mark it as no longer in use instead';
    END IF;

    NEW.name := btrim(NEW.name);
    IF NEW.name = '' THEN RAISE EXCEPTION 'Give the giving a name'; END IF;

    IF TG_OP = 'INSERT' THEN
        NEW.code := upper(btrim(NEW.code));
        IF NEW.code !~ '^[A-Z0-9_]{2,20}$' THEN
            RAISE EXCEPTION 'A code is 2 to 20 capital letters, digits or _ with no spaces';
        END IF;
        IF EXISTS (SELECT 1 FROM giving_categories WHERE church_id = NEW.church_id AND code = NEW.code) THEN
            RAISE EXCEPTION 'Another giving already has the code %', NEW.code;
        END IF;
    ELSIF NEW.code IS DISTINCT FROM OLD.code THEN
        RAISE EXCEPTION 'A giving keeps its code; add a new giving instead';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_giving_categories_guard BEFORE INSERT OR UPDATE OR DELETE ON giving_categories
    FOR EACH ROW EXECUTE FUNCTION giving_categories_guard();

CREATE OR REPLACE FUNCTION giving_category_allocations_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF app_is_acting() AND NOT giving_step() THEN
        RAISE EXCEPTION 'How a giving is shared out is changed with its step (set_giving_split), not by hand';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_giving_category_allocations_guard BEFORE INSERT OR UPDATE OR DELETE ON giving_category_allocations
    FOR EACH ROW EXECUTE FUNCTION giving_category_allocations_guard();


-- =============================================================================
-- 3. THE SHARES
-- =============================================================================
-- The first day new shares of a giving may start: the day after its last
-- issued receipt (voided ones too: they were posted under the shares of their
-- day). NULL when no receipt was ever issued for it. Reads the receipts
-- whatever the caller may see of them, so it runs as the owner.
CREATE OR REPLACE FUNCTION giving_split_earliest(p_category_id uuid) RETURNS date
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT max(r.receipt_date) + 1
      FROM receipt_lines rl JOIN receipts r ON r.id = rl.receipt_id
     WHERE rl.category_id = p_category_id AND r.church_id = current_church_id() AND r.status <> 'draft'
$$;

CREATE OR REPLACE FUNCTION set_giving_split(p_category_id uuid, p_lines jsonb, p_from date DEFAULT NULL)
RETURNS date LANGUAGE plpgsql AS $$
DECLARE c record; f record; a record; x record;
        v_first date; v_from date; v_total numeric := 0; v_account uuid;
        v_seen uuid[] := '{}'; v_accounts uuid[] := '{}';
BEGIN
    PERFORM require_permission('giving.setup', 'change how a giving is shared out');
    SELECT * INTO c FROM giving_categories WHERE id = p_category_id AND church_id = current_church_id();
    IF c.id IS NULL THEN RAISE EXCEPTION 'That giving was not found'; END IF;
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' OR jsonb_array_length(p_lines) = 0 THEN
        RAISE EXCEPTION 'Name at least one fund that receives this giving';
    END IF;

    v_first := giving_split_earliest(c.id);
    v_from  := coalesce(p_from,
                        CASE WHEN v_first IS NULL
                             THEN (SELECT min(effective_from) FROM giving_category_allocations WHERE category_id = c.id) END,
                        greatest(church_today(), v_first));
    IF v_first IS NOT NULL AND v_from < v_first THEN
        RAISE EXCEPTION 'Receipts for "%" were issued up to %; new shares can start on % or later', c.name, v_first - 1, v_first;
    END IF;

    FOR x IN SELECT nullif(e.value ->> 'fund_id', '')::uuid AS fund_id, nullif(e.value ->> 'account_id', '')::uuid AS account_id,
                    nullif(e.value ->> 'percentage', '')::numeric AS pct
               FROM jsonb_array_elements(p_lines) WITH ORDINALITY e ORDER BY e.ordinality
    LOOP
        IF x.pct IS NULL OR x.pct <= 0 OR x.pct > 100 OR round(x.pct, 4) <> x.pct THEN
            RAISE EXCEPTION 'Each share is more than 0 and at most 100 percent, with up to four decimal places';
        END IF;
        SELECT * INTO f FROM funds WHERE id = x.fund_id AND church_id = current_church_id();
        IF f.id IS NULL OR NOT f.is_active THEN RAISE EXCEPTION 'Choose a fund that is in use for each share'; END IF;
        IF f.id = ANY (v_seen) THEN RAISE EXCEPTION 'The fund % is named twice; give it one share', f.name; END IF;
        v_seen := v_seen || f.id;

        v_account := coalesce(x.account_id, f.default_account_id);
        IF v_account IS NULL THEN
            RAISE EXCEPTION 'The fund % has no usual account; choose the account its share is recorded on', f.name;
        END IF;
        SELECT * INTO a FROM ledger_accounts WHERE id = v_account AND church_id = current_church_id();
        IF a.id IS NULL OR a.is_header OR NOT a.is_active THEN RAISE EXCEPTION 'Choose an account that is in use'; END IF;
        IF f.fund_class = 'conference' AND a.account_type <> 'liability' THEN
            RAISE EXCEPTION 'Money held for the conference (%) is recorded on an account of what the church owes, not on %', f.name, a.name;
        END IF;
        IF f.fund_class <> 'conference' AND a.account_type <> 'income' THEN
            RAISE EXCEPTION 'The church''s own money (%) is recorded on an income account, not on %', f.name, a.name;
        END IF;
        v_accounts := v_accounts || v_account;
        v_total := v_total + x.pct;
    END LOOP;
    IF v_total <> 100 THEN
        RAISE EXCEPTION 'The shares add up to % percent; they must add up to exactly 100', trim_scale(v_total);
    END IF;

    PERFORM set_config('app.giving_step', 'on', true);
    DELETE FROM giving_category_allocations WHERE category_id = c.id AND effective_from >= v_from;
    UPDATE giving_category_allocations SET effective_to = v_from - 1
     WHERE category_id = c.id AND (effective_to IS NULL OR effective_to >= v_from);
    INSERT INTO giving_category_allocations (church_id, category_id, fund_id, account_id, percentage, effective_from, sort_order)
    SELECT c.church_id, c.id, nullif(e.value ->> 'fund_id', '')::uuid, v_accounts[e.ordinality::int],
           (e.value ->> 'percentage')::numeric, v_from, e.ordinality::int
      FROM jsonb_array_elements(p_lines) WITH ORDINALITY e;
    PERFORM set_config('app.giving_step', 'off', true);
    RETURN v_from;
END $$;

-- A new giving, all of it going to one fund (on the fund's usual account)
-- from the start; its shares are changed afterwards with set_giving_split.
-- p_data: code, name, name_local, kind, group_id, requires_giver,
-- member_can_select.
CREATE OR REPLACE FUNCTION add_giving_category(p_data jsonb, p_fund_id uuid) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE v_id uuid;
BEGIN
    PERFORM require_permission('giving.setup', 'add or change a kind of giving');
    IF p_fund_id IS NULL THEN RAISE EXCEPTION 'Choose the fund this giving goes to'; END IF;
    IF nullif(p_data ->> 'kind', '') IS NULL THEN RAISE EXCEPTION 'Choose what kind of giving this is'; END IF;

    INSERT INTO giving_categories (church_id, code, name, name_local, kind, group_id, requires_giver, member_can_select, sort_order)
    VALUES (current_church_id(), coalesce(p_data ->> 'code', ''), coalesce(p_data ->> 'name', ''),
            nullif(btrim(p_data ->> 'name_local'), ''), (p_data ->> 'kind')::giving_kind_type,
            nullif(p_data ->> 'group_id', '')::uuid,
            coalesce((p_data ->> 'requires_giver')::boolean, false),
            coalesce((p_data ->> 'member_can_select')::boolean, true),
            (SELECT coalesce(max(sort_order), 0) + 1 FROM giving_categories WHERE church_id = current_church_id()))
    RETURNING id INTO v_id;

    PERFORM set_giving_split(v_id, jsonb_build_array(jsonb_build_object('fund_id', p_fund_id, 'percentage', 100)), DATE '2000-01-01');
    RETURN v_id;
END $$;


-- =============================================================================
-- 4. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION giving_step(), funds_guard(), giving_categories_guard(), giving_category_allocations_guard(),
    giving_split_earliest(uuid), set_giving_split(uuid, jsonb, date), add_giving_category(jsonb, uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION giving_step(), giving_split_earliest(uuid), set_giving_split(uuid, jsonb, date),
    add_giving_category(jsonb, uuid) TO app_user;
