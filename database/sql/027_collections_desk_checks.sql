-- =============================================================================
-- SDA Church Treasury App — Part 27: what the collections screens need.
-- Target: PostgreSQL 14+ (tested on 16). Run after 026.
--
-- Written with the Phase 2 screens (the teller's desk to the Sabbath close).
-- Every step those screens take was already a database step. Two things were
-- still decided by the screen alone, and the database is the judge:
--
-- 1. WHERE A RECEIPT'S MONEY GOES. money_account_users.can_receive ("record
--    receipts into it", part 3) and the drawer's custodian were kept but never
--    checked: any teller could record cash into another teller's drawer, or
--    straight into the safe. Now, for a signed-in staff user:
--      * cash goes into a cash drawer, safe or petty cash box, never into a
--        bank or mobile money account;
--      * a drawer, safe or petty cash box takes a receipt only from the person
--        responsible for it (its custodian) or from a user the Administrator
--        allowed to receive into it;
--      * a bank or mobile money account takes a receipt that is not cash from
--        anyone who may issue receipts: the money is already there, and the
--        reference is matched to the statement (part 8).
--    The check is in the receipts guard, so it holds for a direct write and
--    for verify_member_collection alike. may_receive_into() gives the same
--    answer to the screen, which offers only the accounts that will pass.
--
-- 2. PLEDGE CAMPAIGNS AND PLEDGES had no permission check on a direct write
--    (parts 15 and 24 covered money steps and the Phase 1 records). Now:
--      * 'pledges.manage' (new; the Treasurer and Assistant Treasurer roles)
--        sets up, changes and removes pledge campaigns;
--      * a pledge is recorded or changed by the office with 'pledges.manage'
--        or 'receipts.create', the permission confirm_pledge already asks for,
--        so a teller can write down a pledge made at the desk.
--    The member app's own steps (part 14) and the database marking a pledge
--    fulfilled (part 20) are not affected.
-- =============================================================================


-- =============================================================================
-- 1. WHERE A RECEIPT'S MONEY GOES
-- =============================================================================
-- NULL when the signed-in user may record a receipt of this payment method
-- into the money account; otherwise the reason, in words for the screen.
CREATE OR REPLACE FUNCTION may_receive_into(p_money_account_id uuid,
                                            p_method payment_method_type DEFAULT 'cash')
RETURNS text LANGUAGE plpgsql STABLE AS $$
DECLARE m money_accounts;
BEGIN
    SELECT * INTO m FROM money_accounts
     WHERE id = p_money_account_id AND church_id = current_church_id();
    IF m.id IS NULL THEN
        RETURN 'That money account is not in this church';
    END IF;
    IF NOT m.is_active THEN
        RETURN format('%s is not in use', m.name);
    END IF;
    IF m.kind IN ('bank', 'mobile_money') THEN
        IF p_method = 'cash' THEN
            RETURN format('Cash is received into a cash drawer, not into %s', m.name);
        END IF;
        RETURN NULL;
    END IF;
    IF m.custodian_user_id IS NOT DISTINCT FROM current_app_user_id()
       OR EXISTS (SELECT 1 FROM money_account_users u
                  WHERE u.money_account_id = m.id AND u.user_id = current_app_user_id() AND u.can_receive) THEN
        RETURN NULL;
    END IF;
    RETURN format('You may not receive money into %s: it is not in your name. The Administrator can allow it under Money accounts',
                  m.name);
END $$;

-- Replaces part 15's function: the same checks, and the one above.
CREATE OR REPLACE FUNCTION receipts_entry_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE b collection_batches; v_why text;
BEGIN
    IF TG_OP = 'INSERT' THEN
        PERFORM require_permission('receipts.create', 'record a receipt');
        IF NEW.status <> 'draft' THEN
            RAISE EXCEPTION 'A receipt is entered as a draft and issued with post_receipt';
        END IF;
    END IF;
    IF NEW.status IN ('draft', 'issued') AND (TG_OP = 'INSERT' OR OLD.status = 'draft') THEN
        IF NEW.batch_id IS NOT NULL THEN
            SELECT * INTO b FROM collection_batches WHERE id = NEW.batch_id;
            IF b.status <> 'open' THEN
                RAISE EXCEPTION 'The collection batch is already closed';
            END IF;
            IF NEW.payment_method = 'cash' AND NEW.money_account_id <> b.money_account_id THEN
                RAISE EXCEPTION 'A cash receipt in batch % must go into the batch''s own drawer (%)',
                    coalesce(b.batch_number, b.label, b.id::text),
                    (SELECT name FROM money_accounts WHERE id = b.money_account_id);
            END IF;
        END IF;
        IF app_is_acting() THEN
            v_why := may_receive_into(NEW.money_account_id, NEW.payment_method);
            IF v_why IS NOT NULL THEN
                RAISE EXCEPTION '%', v_why USING ERRCODE = 'insufficient_privilege';
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END $$;


-- =============================================================================
-- 2. PLEDGE CAMPAIGNS AND PLEDGES
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('pledges.manage', 'receipts', 'Set up pledge campaigns, and record and correct pledges')
ON CONFLICT (code) DO NOTHING;

-- New churches (replaces part 26's function; the only change is 'pledges.manage'
-- for the Assistant Treasurer. The Treasurer has every permission outside administration.)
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
                                                      'ledger.view', 'pledges.manage'))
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

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'pledges.manage' FROM roles r
 WHERE r.is_system AND r.name IN ('Treasurer', 'Assistant Treasurer')
ON CONFLICT DO NOTHING;

CREATE TRIGGER trg_pledge_campaigns_permission BEFORE INSERT OR UPDATE OR DELETE ON pledge_campaigns
    FOR EACH ROW EXECUTE FUNCTION permission_guard('pledges.manage', 'set up pledge campaigns');

-- A pledge: the office with either permission. The database's own refresh of
-- the status (fulfilled when paid in full, part 20) is not a person's change.
CREATE OR REPLACE FUNCTION pledges_permission_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF app_is_acting()
       AND coalesce(current_setting('app.pledge_refresh', true), '') <> 'on'
       AND NOT (has_permission('pledges.manage') OR has_permission('receipts.create')) THEN
        RAISE EXCEPTION 'You do not have permission to record or change pledges (pledges.manage)'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_pledges_permission BEFORE INSERT OR UPDATE OR DELETE ON pledges
    FOR EACH ROW EXECUTE FUNCTION pledges_permission_guard();


REVOKE EXECUTE ON FUNCTION may_receive_into(uuid, payment_method_type), pledges_permission_guard() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION may_receive_into(uuid, payment_method_type) TO app_user;
