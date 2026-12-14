-- =============================================================================
-- SDA Church Treasury App — Part 48: the chart of accounts as the church's own
-- setup, and reading the giving setup without changing it.
-- Target: PostgreSQL 14+ (tested on 16). Run after 047.
--
-- 1. READING THE GIVING SETUP. Part 47 gave the Administrator 'giving.setup'.
--    The new 'giving.view' opens the same screen to look only: the Treasurer
--    has it (and the Auditor, who reads everything). It allows no write: the
--    guards of part 47 still ask for 'giving.setup'.
--
-- 2. THE CHART OF ACCOUNTS (ledger_accounts, part 3). A new church gets the
--    usual accounts from seed_ledger_defaults, and that stays so. Until now
--    nothing said who may add or change one. The new 'accounts.manage'
--    (administration: the Administrator) does, and the table's guard checks
--    it. Reading the chart is 'ledger.view', as it has been since part 2.
--      * A code is the church's own, 2 to 10 capital letters or digits.
--      * An account keeps its type (asset, liability, fund balance, income,
--        expense) and whether it is a heading: the books stand on both. A
--        code changes only while nothing was ever recorded on the account.
--      * An account sits under a heading of its own type; a heading takes no
--        entries.
--      * The accounts the system itself posts to (cash, bank, due to the
--        conference, fund balance ...: those with a system_tag) are renamed
--        but never put out of use, and no screen makes or changes a tag.
--      * Nothing is deleted. An account is marked not in use, and only when
--        its balance is nil and no fund, share of a giving, money account or
--        expense category in use points at it; a heading only when no account
--        in use sits under it.
-- =============================================================================

-- =============================================================================
-- 1. THE PERMISSIONS
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('giving.view',     'giving', 'See the kinds of giving, the funds and how each giving is shared out'),
    ('accounts.manage', 'admin',  'Add and change the accounts of the chart of accounts')
ON CONFLICT (code) DO NOTHING;

-- seed_church_roles (part 46) gives the Administrator this list, the
-- Treasurer every permission outside module 'admin' (so 'giving.view') and
-- the Auditor every '.view'.
CREATE OR REPLACE FUNCTION administrator_permissions() RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT ARRAY['users.manage', 'settings.manage', 'notifications.templates', 'audit.view',
                 'members.view', 'members.manage', 'members.portal', 'notifications.manage',
                 'receipts.view', 'ledger.view', 'sms.bulk', 'billing.view', 'assets.view',
                 'giving.setup', 'accounts.manage']
$$;

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, x.code
  FROM roles r JOIN (VALUES ('Administrator', 'accounts.manage'), ('Treasurer', 'giving.view'), ('Auditor', 'giving.view')) AS x(role, code)
    ON x.role = r.name
 WHERE r.is_system
ON CONFLICT DO NOTHING;


-- =============================================================================
-- 2. THE GUARD OF THE CHART OF ACCOUNTS
-- =============================================================================
CREATE OR REPLACE FUNCTION ledger_accounts_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE p record; v_what text; v_balance numeric;
BEGIN
    IF NOT app_is_acting() THEN
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    PERFORM require_permission('accounts.manage', 'add or change an account');
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'An account is not deleted; mark it as no longer in use instead';
    END IF;

    NEW.name := btrim(NEW.name);
    IF NEW.name = '' THEN RAISE EXCEPTION 'Give the account a name'; END IF;
    NEW.code := upper(btrim(NEW.code));

    IF TG_OP = 'INSERT' THEN
        IF NEW.system_tag IS NOT NULL THEN
            RAISE EXCEPTION 'The accounts the system posts to are made when the church is set up, not by hand';
        END IF;
    ELSE
        IF NEW.system_tag IS DISTINCT FROM OLD.system_tag THEN
            RAISE EXCEPTION 'What the system uses an account for is not changed by hand';
        END IF;
        IF NEW.account_type IS DISTINCT FROM OLD.account_type OR NEW.is_header IS DISTINCT FROM OLD.is_header THEN
            RAISE EXCEPTION 'An account keeps its type, and a heading stays a heading; add a new account instead';
        END IF;
        IF NEW.code IS DISTINCT FROM OLD.code AND EXISTS (SELECT 1 FROM journal_lines WHERE account_id = OLD.id) THEN
            RAISE EXCEPTION 'Account % has entries recorded on it and keeps its code', OLD.code;
        END IF;
    END IF;

    IF TG_OP = 'INSERT' OR NEW.code IS DISTINCT FROM OLD.code THEN
        IF NEW.code !~ '^[A-Z0-9]{2,10}$' THEN
            RAISE EXCEPTION 'An account code is 2 to 10 digits or capital letters with no spaces';
        END IF;
        IF EXISTS (SELECT 1 FROM ledger_accounts WHERE church_id = NEW.church_id AND code = NEW.code AND id <> NEW.id) THEN
            RAISE EXCEPTION 'Another account already has the code %', NEW.code;
        END IF;
    END IF;

    IF NEW.parent_id IS NOT NULL AND (TG_OP = 'INSERT' OR NEW.parent_id IS DISTINCT FROM OLD.parent_id) THEN
        SELECT * INTO p FROM ledger_accounts WHERE id = NEW.parent_id AND church_id = NEW.church_id;
        IF p.id IS NULL OR NOT p.is_header OR p.account_type <> NEW.account_type OR p.id = NEW.id THEN
            RAISE EXCEPTION 'An account sits under a heading of its own type';
        END IF;
    END IF;

    IF TG_OP = 'UPDATE' AND OLD.is_active AND NOT NEW.is_active THEN
        IF OLD.system_tag IS NOT NULL THEN
            RAISE EXCEPTION 'The system records on account % (%) itself; it stays in use', OLD.code, OLD.name;
        END IF;
        IF OLD.is_header THEN
            IF EXISTS (SELECT 1 FROM ledger_accounts WHERE parent_id = OLD.id AND is_active) THEN
                RAISE EXCEPTION 'Accounts in use sit under the heading %; move them or put them out of use first', OLD.name;
            END IF;
        ELSE
            SELECT coalesce(sum(l.debit - l.credit), 0) INTO v_balance
              FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
             WHERE l.account_id = OLD.id;
            IF v_balance <> 0 THEN
                RAISE EXCEPTION 'Account % (%) still has a balance; it stays in use until the balance is nil', OLD.code, OLD.name;
            END IF;
            SELECT f.name INTO v_what FROM funds f WHERE f.default_account_id = OLD.id AND f.is_active LIMIT 1;
            IF v_what IS NOT NULL THEN
                RAISE EXCEPTION 'Account % (%) is the usual account of the fund %; change the fund first', OLD.code, OLD.name, v_what;
            END IF;
            SELECT c.name INTO v_what FROM giving_category_allocations g JOIN giving_categories c ON c.id = g.category_id
             WHERE g.account_id = OLD.id AND c.is_active
               AND (g.effective_to IS NULL OR g.effective_to >= church_today(OLD.church_id)) LIMIT 1;
            IF v_what IS NOT NULL THEN
                RAISE EXCEPTION 'A share of the giving "%" is recorded on account % (%); change its shares first', v_what, OLD.code, OLD.name;
            END IF;
            SELECT m.name INTO v_what FROM money_accounts m WHERE m.ledger_account_id = OLD.id AND m.is_active LIMIT 1;
            IF v_what IS NOT NULL THEN
                RAISE EXCEPTION 'The money account % is kept on account % (%); it stays in use', v_what, OLD.code, OLD.name;
            END IF;
            SELECT x.name INTO v_what FROM expense_categories x WHERE x.account_id = OLD.id AND x.is_active LIMIT 1;
            IF v_what IS NOT NULL THEN
                RAISE EXCEPTION 'The expense category % is recorded on account % (%); change the category first', v_what, OLD.code, OLD.name;
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_ledger_accounts_guard BEFORE INSERT OR UPDATE OR DELETE ON ledger_accounts
    FOR EACH ROW EXECUTE FUNCTION ledger_accounts_guard();


-- =============================================================================
-- 3. GRANTS
-- =============================================================================
REVOKE EXECUTE ON FUNCTION ledger_accounts_guard() FROM PUBLIC;
