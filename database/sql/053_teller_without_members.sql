-- =============================================================================
-- SDA Church Treasury App — Part 53: the teller no longer opens the members.
-- Target: PostgreSQL 14+ (tested on 16). Run after 052.
--
-- The role Receiver / Teller loses 'members.view': people, households, groups,
-- membership transfers and a member's statement are not the teller's to browse.
-- Issuing a receipt is as it was: finding a giver (search_people) and adding a
-- new one (add_giver) ask for 'receipts.create', or for nothing more than the
-- church, and never for 'members.view'.
--
-- It is the starting set of the role. A church that wants its tellers to see
-- the members ticks the permission for the role again under Users and roles.
-- =============================================================================

-- Part 46's function, with 'members.view' taken out of Receiver / Teller.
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
                                                      'ledger.view', 'pledges.manage', 'assets.view',
                                                      'payroll.view', 'payroll.manage'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage', 'sms.bulk'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view',
                                                      'receipts.void.approve', 'payments.approve',
                                                      'funds.transfer.approve', 'transfers.approve', 'sms.bulk',
                                                      'assets.view', 'payroll.view', 'payroll.approve'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist
DELETE FROM role_permissions rp
 USING roles r
 WHERE r.id = rp.role_id AND r.church_id = rp.church_id
   AND r.is_system AND r.name = 'Receiver / Teller'
   AND rp.permission_code = 'members.view';
