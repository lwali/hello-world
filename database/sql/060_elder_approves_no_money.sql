-- =============================================================================
-- SDA Church Treasury App — Part 60: the Elder approves no money.
-- Target: PostgreSQL 14+ (tested on 16). Run after 059.
--
-- Approving what touches the collections and the funds is the Treasurer's
-- alone. Part 59 took it from the Assistant Treasurer; this part takes it from
-- the Pastor / Elder, who had it since parts 26 and 28.
--
-- 1. The role Pastor / Elder loses
--      receipts.void.approve    a receipt void
--      payments.approve         a payment voucher, its void, a remittance
--      transfers.approve        a transfer between money accounts, a teller's
--                               hand-over, a payer float
--      funds.transfer.approve   a move between funds
--    It keeps what is not money moving: expenses.approve (an expense request,
--    which pays nothing until a voucher is approved), budgets.approve and
--    payroll.approve, and it keeps reading.
--
-- 2. Nobody approves what they asked for themselves (parts 15 and 17), and the
--    Treasurer is now the only one who approves. So what is to be approved is
--    asked for or prepared by the Assistant Treasurer (or a teller), and the
--    Treasurer decides. The one step only the Treasurer could prepare was the
--    remittance to the conference, which would have had nobody to approve it:
--    the Assistant Treasurer gains 'remittances.manage' and prepares it.
--
-- These are the starting sets of the roles. A church that wants a second
-- approver ticks the permission for a role under Users and roles.
-- =============================================================================

-- Part 59's function with the Elder's shorter list and the Assistant
-- Treasurer's 'remittances.manage'.
CREATE OR REPLACE FUNCTION seed_church_roles(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO roles (church_id, name, description, is_system) VALUES
        (p_church_id, 'Administrator',       'Sets up the church, its users and money accounts; records no money', true),
        (p_church_id, 'Treasurer',           'Runs the treasury', true),
        (p_church_id, 'Assistant Treasurer', 'Records giving and prepares payments; the Treasurer approves', true),
        (p_church_id, 'Receiver / Teller',   'Records tithes and offerings only', true),
        (p_church_id, 'Clerk',               'Keeps the membership records', true),
        (p_church_id, 'Pastor / Elder',      'Views members and reports; approves expense requests and budgets', true),
        (p_church_id, 'Auditor',             'Read-only access to everything incl. audit log', true)
    ON CONFLICT DO NOTHING;

    INSERT INTO role_permissions (church_id, role_id, permission_code)
    SELECT p_church_id, r.id, p.code
    FROM roles r
    JOIN permissions p ON
        (r.name = 'Administrator'       AND p.code = ANY (administrator_permissions()))
     OR (r.name = 'Treasurer'           AND p.module NOT IN ('admin') )
     OR (r.name = 'Treasurer'           AND p.code = 'audit.view')
     OR (r.name = 'Assistant Treasurer' AND p.code IN ('receipts.view', 'receipts.create',
                                                      'receipts.void.request',
                                                      'tellers.supervise', 'receipts.print', 'batches.close',
                                                      'members.chat', 'expenses.request', 'payments.create',
                                                      'remittances.manage',
                                                      'transfers.create', 'funds.transfer.request',
                                                      'ledger.view', 'pledges.manage',
                                                      'payroll.view', 'payroll.manage'))
     OR (r.name = 'Receiver / Teller'   AND p.code IN ('receipts.view', 'receipts.create',
                                                      'receipts.void.request', 'receipts.print', 'batches.close',
                                                      'members.chat'))
     OR (r.name = 'Clerk'               AND p.code IN ('members.view', 'members.manage', 'members.portal',
                                                      'notifications.manage', 'sms.bulk'))
     OR (r.name = 'Pastor / Elder'      AND p.code IN ('members.view', 'receipts.view', 'expenses.request',
                                                      'expenses.approve', 'budgets.approve', 'ledger.view',
                                                      'sms.bulk',
                                                      'assets.view', 'payroll.view', 'payroll.approve',
                                                      'budgets.view', 'accounts.view'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist
DELETE FROM role_permissions rp
 USING roles r
 WHERE r.id = rp.role_id AND r.church_id = rp.church_id
   AND r.is_system AND r.name = 'Pastor / Elder'
   AND rp.permission_code IN ('receipts.void.approve', 'payments.approve', 'transfers.approve',
                              'funds.transfer.approve');

INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'remittances.manage'
  FROM roles r
 WHERE r.is_system AND r.name = 'Assistant Treasurer'
ON CONFLICT DO NOTHING;

UPDATE roles SET description = 'Views members and reports; approves expense requests and budgets'
 WHERE is_system AND name = 'Pastor / Elder'
   AND description = 'Views members and reports; a second person on approvals';
