-- =============================================================================
-- SDA Church Treasury App — Part 26: the Administrator has no posting rights.
-- Target: PostgreSQL 14+ (tested on 16). Run after 025.
--
-- Decided 10 December 2026: money accounts are set up by the Administrator
-- only, and the Administrator should not have any posting rights. Until now
-- the Administrator role held every permission but one, so the person who
-- creates users, roles and money accounts could also issue receipts, approve
-- payments and post to the ledger.
--
-- 1. The Administrator role keeps:
--      administration  users.manage, settings.manage, notifications.templates,
--                      audit.view
--      people          members.view, members.manage, members.portal,
--                      notifications.manage
--      reading         receipts.view, ledger.view
--    and loses every permission that records, approves, moves or closes
--    money: receipts, voids, batches, teller supervision, Sabbath and month
--    closes, expense requests, vouchers, transfers, moves between funds,
--    reconciliation, remittances, budgets, journal entries and assets.
-- 2. The Administrator was the only second person, besides the Treasurer, for
--    approving a receipt void, a payment and its void, and a move between
--    funds, and for supervising tellers. Both the Assistant Treasurer and the
--    Elder take that place (decided the same day), so there is always a
--    second person (nobody approves what they asked for themselves: parts 15
--    and 17):
--      Assistant Treasurer gains receipts.void.approve, payments.approve,
--                          funds.transfer.request, funds.transfer.approve and
--                          tellers.supervise
--      Pastor / Elder      (who already approves expense requests and
--                          budgets) gains receipts.void.approve,
--                          payments.approve and funds.transfer.approve
-- 3. Both changes are made in every existing church's system roles and in
--    seed_church_roles for new churches. A church can still adjust its roles
--    (role_permissions, with 'users.manage').
-- 4. onboard_church no longer puts the first cash drawer in the first
--    Administrator's name, since they cannot take cash. Without money accounts
--    given it creates a 'Main safe' and a 'Cash drawer 1' with nobody
--    responsible; the Administrator then names a teller for the drawer, and
--    church_setup_status shows 'cash_drawer_with_custodian' as missing until
--    they do. A drawer already in an Administrator's name is left as it is.
-- =============================================================================


-- =============================================================================
-- 1. WHAT EACH ROLE MAY DO, FOR NEW CHURCHES (replaces part 2's function)
-- =============================================================================
-- The permissions the Administrator role keeps.
CREATE OR REPLACE FUNCTION administrator_permissions() RETURNS text[]
LANGUAGE sql IMMUTABLE AS $$
    SELECT ARRAY['users.manage', 'settings.manage', 'notifications.templates', 'audit.view',
                 'members.view', 'members.manage', 'members.portal', 'notifications.manage',
                 'receipts.view', 'ledger.view']
$$;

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
                                                      'ledger.view'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('members.view', 'receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view',
                                                      'receipts.void.approve', 'payments.approve',
                                                      'funds.transfer.approve'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;


-- =============================================================================
-- 2. THE SAME FOR CHURCHES THAT ALREADY EXIST
-- =============================================================================
DELETE FROM role_permissions rp
USING roles r
WHERE r.church_id = rp.church_id AND r.id = rp.role_id
  AND r.name = 'Administrator' AND r.is_system
  AND NOT rp.permission_code = ANY (administrator_permissions());

INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, c.code
FROM roles r
JOIN (VALUES ('Assistant Treasurer', 'receipts.void.approve'), ('Assistant Treasurer', 'payments.approve'),
             ('Assistant Treasurer', 'funds.transfer.request'), ('Assistant Treasurer', 'funds.transfer.approve'),
             ('Assistant Treasurer', 'tellers.supervise'),
             ('Pastor / Elder', 'receipts.void.approve'), ('Pastor / Elder', 'payments.approve'),
             ('Pastor / Elder', 'funds.transfer.approve')) AS c(role_name, code) ON c.role_name = r.name
WHERE r.is_system
ON CONFLICT DO NOTHING;

UPDATE roles SET description = 'Sets up the church, its users and money accounts; records no money'
 WHERE name = 'Administrator' AND is_system;
UPDATE roles SET description = 'Records giving, prepares payments, and is a second person on approvals'
 WHERE name = 'Assistant Treasurer' AND is_system;
UPDATE roles SET description = 'Views members and reports; a second person on approvals'
 WHERE name = 'Pastor / Elder' AND is_system;


-- =============================================================================
-- 3. CHURCH SETUP: THE FIRST DRAWER WAITS FOR A TELLER (replaces part 21's function)
-- =============================================================================
-- As in part 21, except that the default 'Cash drawer 1' has nobody
-- responsible: the Administrator names a teller for it.
CREATE OR REPLACE FUNCTION onboard_church(p_church_id uuid, p_admin_user_id uuid,
                                          p_fiscal_year_start date DEFAULT NULL,
                                          p_money_accounts jsonb DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_start date; v_fy uuid; i int; m jsonb; v_kind money_account_kind_type; v_ledger uuid; v_role uuid;
BEGIN
    IF current_app_user_id() IS NOT NULL THEN PERFORM require_platform_admin(); END IF;
    IF NOT EXISTS (SELECT 1 FROM churches WHERE id = p_church_id) THEN RAISE EXCEPTION 'Church not found'; END IF;
    IF NOT EXISTS (SELECT 1 FROM users WHERE id = p_admin_user_id AND is_active) THEN
        RAISE EXCEPTION 'The first Administrator must be an existing, active user';
    END IF;

    PERFORM setup_church(p_church_id);

    IF NOT EXISTS (SELECT 1 FROM fiscal_years WHERE church_id = p_church_id) THEN
        v_start := coalesce(p_fiscal_year_start, date_trunc('year', church_today(p_church_id))::date);
        INSERT INTO fiscal_years (church_id, name, start_date, end_date)
        VALUES (p_church_id,
                to_char(v_start, 'YYYY') || CASE WHEN extract(month FROM v_start) <> 1 OR extract(day FROM v_start) <> 1
                                                 THEN '/' || to_char(v_start + interval '1 year' - interval '1 day', 'YY') ELSE '' END,
                v_start, (v_start + interval '1 year' - interval '1 day')::date)
        RETURNING id INTO v_fy;
        FOR i IN 1..12 LOOP
            INSERT INTO accounting_periods (church_id, fiscal_year_id, period_no, start_date, end_date)
            VALUES (p_church_id, v_fy, i, (v_start + (i - 1) * interval '1 month')::date,
                    (v_start + i * interval '1 month' - interval '1 day')::date);
        END LOOP;
    END IF;
    PERFORM ensure_fiscal_year(p_church_id, church_today(p_church_id));   -- a first year in the past is carried forward

    INSERT INTO church_users (church_id, user_id) VALUES (p_church_id, p_admin_user_id)
    ON CONFLICT (church_id, user_id) DO UPDATE SET is_active = true, end_date = NULL;
    SELECT id INTO v_role FROM roles WHERE church_id = p_church_id AND name = 'Administrator';
    INSERT INTO church_user_roles (church_id, user_id, role_id, granted_by)
    VALUES (p_church_id, p_admin_user_id, v_role, current_app_user_id())
    ON CONFLICT DO NOTHING;

    IF p_money_accounts IS NULL AND NOT EXISTS (SELECT 1 FROM money_accounts WHERE church_id = p_church_id) THEN
        p_money_accounts := jsonb_build_array(
            jsonb_build_object('name', 'Main safe', 'kind', 'safe'),
            jsonb_build_object('name', 'Cash drawer 1', 'kind', 'cash_drawer'));
    END IF;
    FOR m IN SELECT * FROM jsonb_array_elements(coalesce(p_money_accounts, '[]'::jsonb)) LOOP
        IF nullif(btrim(m ->> 'name'), '') IS NULL OR m ->> 'kind' IS NULL THEN
            RAISE EXCEPTION 'Each money account needs a name and a kind';
        END IF;
        v_kind := (m ->> 'kind')::money_account_kind_type;
        SELECT id INTO v_ledger FROM ledger_accounts
         WHERE church_id = p_church_id
           AND system_tag = CASE v_kind WHEN 'bank' THEN 'bank' WHEN 'mobile_money' THEN 'mobile_money'
                                        WHEN 'petty_cash' THEN 'petty_cash' ELSE 'cash' END;
        IF (m ->> 'custodian_user_id') IS NOT NULL
           AND NOT EXISTS (SELECT 1 FROM church_users WHERE church_id = p_church_id
                              AND user_id = (m ->> 'custodian_user_id')::uuid AND is_active) THEN
            RAISE EXCEPTION 'The custodian of % is not a user of this church', m ->> 'name';
        END IF;
        INSERT INTO money_accounts (church_id, name, kind, ledger_account_id, institution_name, branch,
                                    account_number, custodian_user_id)
        VALUES (p_church_id, btrim(m ->> 'name'), v_kind, v_ledger, m ->> 'institution_name', m ->> 'branch',
                m ->> 'account_number', (m ->> 'custodian_user_id')::uuid)
        ON CONFLICT (church_id, name) DO NOTHING;
    END LOOP;
    RETURN church_setup_status(p_church_id);
END $$;

REVOKE EXECUTE ON FUNCTION administrator_permissions() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION administrator_permissions() TO app_user;
