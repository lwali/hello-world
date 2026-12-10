-- =============================================================================
-- SDA Church Treasury App — Part 28: what the banking screens need.
-- Target: PostgreSQL 14+ (tested on 16). Run after 027.
--
-- Written with the Phase 3 screens: moving money from the safe to the bank and
-- back under two-person control, and the statement of each drawer, safe and
-- bank account. Asking, approving and reversing a transfer were already
-- database steps (parts 5, 15, 17 and 23). Five things were still missing.
--
-- 1. THE ELDER IS A SECOND PERSON ON TRANSFERS TOO. Part 26 made the Pastor /
--    Elder role a second person for receipt voids, payments and moves between
--    funds, but left out transfers between money accounts. With the
--    Administrator out of posting (part 26), only the Treasurer and the
--    Assistant Treasurer could approve a transfer, so a deposit the Assistant
--    Treasurer asked for waited on the Treasurer alone. The role now holds
--    'transfers.approve'. It does not hold 'transfers.create': an elder
--    approves, refuses and reverses, and does not ask.
--
-- 2. REFUSING AND WITHDRAWING ARE STEPS WITH A RECORD (the rest of finding 4).
--    Until now a waiting transfer was refused or withdrawn by setting its
--    status, with no reason and no record of who did it. Now:
--      * reject_money_transfer(id, reason) needs 'transfers.approve' and a
--        reason; cancel_money_transfer(id [, note]) is for the person who
--        asked;
--      * the transfer keeps decided_by, decided_at and decision_note;
--      * the guard asks for the reason on a direct write as well.
--
-- 3. A DEPOSIT GOES TO THE BANK AND A WITHDRAWAL COMES FROM IT. Nothing tied a
--    transfer's kind to its accounts. A 'bank_deposit' now leaves a drawer,
--    safe or petty cash box for a bank or mobile money account, and a
--    'bank_withdrawal' goes the other way. request_money_transfer(...) is the
--    one step the screen calls: it also refuses, at once, to ask for more
--    than the source holds after what is already waiting to leave it, and
--    names the counted batches a deposit carries.
--
-- 4. A REVERSED DEPOSIT GIVES ITS BATCHES BACK. Part 23 marks a batch
--    deposited when its deposit is approved. When that deposit was reversed
--    the batch stayed deposited and tied to it. It now goes back to counted
--    and free, so it can go on the deposit that is really made.
--
-- 5. THE STATEMENT OF A MONEY ACCOUNT. money_account_statement(account, from,
--    to) lists every movement with what it was (receipt, transfer, payment),
--    its number, its reference, the other account of a transfer, and the
--    balance before and after. money_account_balance_on(account, date) gives
--    the opening and closing figures. Both ask may_see_money_account():
--    'ledger.view', 'transfers.create' or 'transfers.approve', or the account
--    is in the user's name or the Administrator let them see it, so a teller
--    reads their own drawer and nobody else's.
-- =============================================================================


-- =============================================================================
-- 1. THE ELDER APPROVES TRANSFERS
-- =============================================================================
-- New churches (replaces part 27's function; the only change is
-- 'transfers.approve' for Pastor / Elder).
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
                                                      'funds.transfer.approve', 'transfers.approve'))
     OR (r.name = 'Auditor'             AND (p.code LIKE '%.view'))
    WHERE r.church_id = p_church_id
    ON CONFLICT DO NOTHING;
END $$;

-- churches that already exist
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, 'transfers.approve' FROM roles r
 WHERE r.is_system AND r.name = 'Pastor / Elder'
ON CONFLICT DO NOTHING;


-- =============================================================================
-- 2. REFUSING AND WITHDRAWING; 3. KIND AND ACCOUNTS
-- =============================================================================
ALTER TABLE money_transfers
    ADD COLUMN decided_by    uuid REFERENCES users(id),   -- who refused or withdrew it
    ADD COLUMN decided_at    timestamptz,
    ADD COLUMN decision_note text;                        -- why it was refused

-- What is wrong with this kind between these two accounts (NULL: nothing).
-- Only deposits and withdrawals are tied down here; a hand-over is checked by
-- part 16 and floats by part 12.
CREATE OR REPLACE FUNCTION money_transfer_kind_problem(p_kind transfer_kind_type, p_from uuid, p_to uuid)
RETURNS text LANGUAGE plpgsql STABLE AS $$
DECLARE v_from money_account_kind_type; v_to money_account_kind_type;
BEGIN
    IF p_kind NOT IN ('bank_deposit', 'bank_withdrawal') THEN RETURN NULL; END IF;
    SELECT kind INTO v_from FROM money_accounts WHERE id = p_from AND church_id = current_church_id();
    SELECT kind INTO v_to   FROM money_accounts WHERE id = p_to   AND church_id = current_church_id();
    IF v_from IS NULL OR v_to IS NULL THEN RETURN NULL; END IF;   -- the foreign keys answer for a missing account
    IF p_kind = 'bank_deposit' AND NOT (v_from IN ('cash_drawer', 'safe', 'petty_cash') AND v_to IN ('bank', 'mobile_money')) THEN
        RETURN 'A deposit goes from a drawer, safe or petty cash box to a bank or mobile money account';
    END IF;
    IF p_kind = 'bank_withdrawal' AND NOT (v_from IN ('bank', 'mobile_money') AND v_to IN ('cash_drawer', 'safe', 'petty_cash')) THEN
        RETURN 'A withdrawal goes from a bank or mobile money account to a drawer, safe or petty cash box';
    END IF;
    RETURN NULL;
END $$;

-- Replaces part 15's guard. New: the kind fits its accounts while a transfer
-- is asked for or changed; refusing needs a reason; refusing and withdrawing
-- record who and when.
CREATE OR REPLACE FUNCTION money_transfers_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id(); v_step text[]; v_problem text;
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'pending_approval' THEN
            RAISE EXCEPTION 'Transfer % is % and cannot be deleted', coalesce(OLD.transfer_number, OLD.id::text), OLD.status;
        END IF;
        PERFORM money_transfer_request_check(OLD, 'withdraw a transfer between money accounts');
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        PERFORM money_transfer_request_check(NEW, 'move money between money accounts');
        IF NEW.status <> 'pending_approval' THEN
            RAISE EXCEPTION 'A transfer starts as waiting for approval and is posted with approve_money_transfer';
        END IF;
        v_problem := money_transfer_kind_problem(NEW.kind, NEW.from_money_account_id, NEW.to_money_account_id);
        IF v_problem IS NOT NULL THEN RAISE EXCEPTION '%', v_problem; END IF;
        NEW.requested_by := v_me;
        NEW.approved_by := NULL;  NEW.approved_at := NULL;  NEW.journal_entry_id := NULL;
        NEW.decided_by := NULL;   NEW.decided_at := NULL;   NEW.decision_note := NULL;
        RETURN NEW;
    END IF;

    IF OLD.status <> 'pending_approval' THEN
        IF decided_transfer_change_allowed(to_jsonb(OLD), to_jsonb(NEW)) THEN RETURN NEW; END IF;
        RAISE EXCEPTION 'Transfer % is % and cannot be changed', coalesce(OLD.transfer_number, OLD.id::text), OLD.status;
    END IF;
    IF NEW.status = 'pending_approval' THEN
        PERFORM money_transfer_request_check(OLD, 'change a transfer between money accounts');
        PERFORM money_transfer_request_check(NEW, 'change a transfer between money accounts');
        v_problem := money_transfer_kind_problem(NEW.kind, NEW.from_money_account_id, NEW.to_money_account_id);
        IF v_problem IS NOT NULL THEN RAISE EXCEPTION '%', v_problem; END IF;
        v_step := ARRAY['transfer_date', 'kind', 'from_money_account_id', 'to_money_account_id', 'amount',
                        'reference', 'description', 'float_transfer_id'];
    ELSIF NEW.status = 'posted' THEN
        PERFORM require_permission('transfers.approve', 'approve a transfer between money accounts');
        IF OLD.requested_by IS NOT DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'A transfer must be approved by someone other than the requester';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM journal_entries e WHERE e.id = NEW.journal_entry_id AND e.status = 'posted'
                          AND e.source_type = 'transfer' AND e.source_id = OLD.id) THEN
            RAISE EXCEPTION 'A transfer is posted only by approve_money_transfer';
        END IF;
        NEW.approved_by := v_me;  NEW.approved_at := now();
        v_step := ARRAY['status', 'approved_by', 'approved_at', 'journal_entry_id', 'transfer_number'];
    ELSIF NEW.status = 'rejected' THEN
        PERFORM require_permission('transfers.approve', 'reject a transfer between money accounts');
        IF nullif(btrim(NEW.decision_note), '') IS NULL THEN
            RAISE EXCEPTION 'Say why the transfer is refused (reject_money_transfer)';
        END IF;
        NEW.decision_note := btrim(NEW.decision_note);
        NEW.decided_by := v_me;  NEW.decided_at := now();
        v_step := ARRAY['status', 'decided_by', 'decided_at', 'decision_note'];
    ELSIF NEW.status = 'cancelled' THEN
        IF OLD.requested_by IS DISTINCT FROM v_me THEN
            RAISE EXCEPTION 'Only the person who asked for it can cancel a transfer';
        END IF;
        NEW.decision_note := nullif(btrim(NEW.decision_note), '');
        NEW.decided_by := v_me;  NEW.decided_at := now();
        v_step := ARRAY['status', 'decided_by', 'decided_at', 'decision_note'];
    ELSE
        RAISE EXCEPTION 'Transfer % cannot go from % to %', coalesce(OLD.transfer_number, OLD.id::text), OLD.status, NEW.status;
    END IF;
    IF (to_jsonb(NEW) - v_step) <> (to_jsonb(OLD) - v_step) THEN
        RAISE EXCEPTION 'That step cannot change the rest of transfer %', coalesce(OLD.transfer_number, OLD.id::text);
    END IF;
    RETURN NEW;
END $$;

-- What is waiting to leave a money account: transfers asked for, not decided.
CREATE OR REPLACE FUNCTION money_account_waiting_out(p_money_account_id uuid, p_except uuid DEFAULT NULL)
RETURNS numeric LANGUAGE sql STABLE AS $$
    SELECT coalesce(sum(t.amount), 0) FROM money_transfers t
     WHERE t.church_id = current_church_id() AND t.from_money_account_id = p_money_account_id
       AND t.status = 'pending_approval' AND t.id IS DISTINCT FROM p_except
$$;

-- Ask to move money between two money accounts. The guard checks the
-- permission ('transfers.create') and that the kind fits the accounts.
--   p_batch_ids  the counted batches a deposit carries; they become deposited
--                when it is approved (part 23)
-- The reference (slip or transaction number) may be given now or later, with
-- set_money_transfer_reference; a bank or mobile money transfer needs it
-- before it is approved (part 23). Returns the transfer's id.
CREATE OR REPLACE FUNCTION request_money_transfer(p_kind transfer_kind_type,
                                                  p_from_money_account_id uuid, p_to_money_account_id uuid,
                                                  p_amount numeric,
                                                  p_reference text DEFAULT NULL, p_description text DEFAULT NULL,
                                                  p_transfer_date date DEFAULT NULL, p_batch_ids uuid[] DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid; v_holds numeric; v_waiting numeric; v_name text;
BEGIN
    IF p_amount IS NULL OR p_amount <= 0 THEN RAISE EXCEPTION 'The amount must be more than zero'; END IF;
    IF p_transfer_date > church_today() THEN RAISE EXCEPTION 'A transfer cannot be dated after today'; END IF;
    SELECT name INTO v_name FROM money_accounts
     WHERE id = p_from_money_account_id AND church_id = current_church_id() AND is_active;
    IF v_name IS NULL THEN RAISE EXCEPTION 'The account the money leaves was not found or is no longer in use'; END IF;
    IF NOT EXISTS (SELECT 1 FROM money_accounts
                    WHERE id = p_to_money_account_id AND church_id = current_church_id() AND is_active) THEN
        RAISE EXCEPTION 'The account the money goes to was not found or is no longer in use';
    END IF;

    INSERT INTO money_transfers (church_id, transfer_date, kind, from_money_account_id, to_money_account_id,
                                 amount, reference, description)
    VALUES (current_church_id(), coalesce(p_transfer_date, church_today()), p_kind,
            p_from_money_account_id, p_to_money_account_id, p_amount,
            nullif(btrim(p_reference), ''), nullif(btrim(p_description), ''))
    RETURNING id INTO v_id;

    -- after the guard, so someone without the permission learns nothing about the balance
    v_holds   := money_account_balance(p_from_money_account_id);
    v_waiting := money_account_waiting_out(p_from_money_account_id, v_id);
    IF v_holds - v_waiting < p_amount THEN
        IF v_waiting > 0 THEN
            RAISE EXCEPTION '% holds % and % is already waiting to leave it, so % cannot be moved',
                v_name, to_char(v_holds, 'FM999,999,999,990.00'), to_char(v_waiting, 'FM999,999,999,990.00'),
                to_char(p_amount, 'FM999,999,999,990.00');
        END IF;
        RAISE EXCEPTION '% holds %, less than the % asked for',
            v_name, to_char(v_holds, 'FM999,999,999,990.00'), to_char(p_amount, 'FM999,999,999,990.00');
    END IF;

    IF coalesce(cardinality(p_batch_ids), 0) > 0 THEN
        IF p_kind <> 'bank_deposit' THEN RAISE EXCEPTION 'Only a deposit carries collection batches'; END IF;
        PERFORM link_batches_to_deposit(v_id, p_batch_ids);
    END IF;
    RETURN v_id;
END $$;

-- Fill in or correct the slip or transaction number of a waiting transfer.
CREATE OR REPLACE FUNCTION set_money_transfer_reference(p_transfer_id uuid, p_reference text) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF nullif(btrim(p_reference), '') IS NULL THEN RAISE EXCEPTION 'Write the slip or transaction number'; END IF;
    UPDATE money_transfers SET reference = btrim(p_reference)
     WHERE id = p_transfer_id AND church_id = current_church_id() AND status = 'pending_approval';
    IF NOT FOUND THEN RAISE EXCEPTION 'Only a transfer that is waiting for approval can be changed'; END IF;
END $$;

-- Refuse a waiting transfer. Needs 'transfers.approve' (the guard) and a reason.
CREATE OR REPLACE FUNCTION reject_money_transfer(p_transfer_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE t money_transfers;
BEGIN
    SELECT * INTO t FROM money_transfers WHERE id = p_transfer_id AND church_id = current_church_id() FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'Transfer not found'; END IF;
    IF t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Transfer is already %', t.status; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Say why the transfer is refused'; END IF;
    IF t.requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'You asked for this transfer; withdraw it instead (cancel_money_transfer)';
    END IF;
    UPDATE money_transfers SET status = 'rejected', decision_note = p_reason WHERE id = t.id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (t.church_id, 'money_transfer', t.id, 'rejected', btrim(p_reason));
END $$;

-- Withdraw a waiting transfer. Only the person who asked (the guard).
CREATE OR REPLACE FUNCTION cancel_money_transfer(p_transfer_id uuid, p_note text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE t money_transfers;
BEGIN
    SELECT * INTO t FROM money_transfers WHERE id = p_transfer_id AND church_id = current_church_id() FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'Transfer not found'; END IF;
    IF t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Transfer is already %', t.status; END IF;
    UPDATE money_transfers SET status = 'cancelled', decision_note = p_note WHERE id = t.id;
END $$;


-- =============================================================================
-- 4. A REVERSED DEPOSIT GIVES ITS BATCHES BACK
-- =============================================================================
-- Replaces part 15's guard. New: a deposited batch goes back to counted when
-- the deposit it is tied to has been reversed, and only then.
CREATE OR REPLACE FUNCTION collection_batches_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_sum numeric(14,2);
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'open' THEN RAISE EXCEPTION 'A counted batch cannot be deleted'; END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NOT (has_permission('receipts.create') OR has_permission('batches.close')) THEN
            PERFORM require_permission('receipts.create', 'open a collection batch');
        END IF;
        IF NEW.status <> 'open' THEN RAISE EXCEPTION 'A collection batch starts open and is counted with close_collection_batch'; END IF;
        RETURN NEW;
    END IF;

    IF OLD.status = 'open' AND NEW.status = 'open' THEN
        IF NEW.money_account_id <> OLD.money_account_id
           AND EXISTS (SELECT 1 FROM receipts r WHERE r.batch_id = OLD.id AND r.payment_method = 'cash') THEN
            RAISE EXCEPTION 'This batch already holds cash receipts; its drawer cannot be changed';
        END IF;
        RETURN NEW;
    ELSIF OLD.status = 'open' AND NEW.status = 'counted' THEN
        PERFORM require_permission('batches.close', 'count and close a collection batch');
        IF NEW.counted_by_2 IS NULL THEN
            RAISE EXCEPTION 'A batch is counted by two people; name the second counter';
        END IF;
        IF EXISTS (SELECT 1 FROM receipts WHERE batch_id = OLD.id AND status = 'draft') THEN
            RAISE EXCEPTION 'Batch still has draft receipts';
        END IF;
        SELECT coalesce(sum(total_amount), 0) INTO v_sum
        FROM receipts WHERE batch_id = OLD.id AND status IN ('issued', 'void_requested') AND payment_method = 'cash';
        IF NEW.counted_total IS DISTINCT FROM v_sum THEN
            RAISE EXCEPTION 'Counted cash % does not match receipted cash %', NEW.counted_total, v_sum;
        END IF;
        NEW.counted_by_1 := current_app_user_id();
        NEW.counted_at   := now();
        IF NEW.counted_by_2 = NEW.counted_by_1 THEN
            RAISE EXCEPTION 'The second counter must be someone else';
        END IF;
        IF (to_jsonb(NEW) - ARRAY['status', 'counted_total', 'denominations', 'counted_by_1', 'counted_by_2',
                                  'counted_at', 'batch_number', 'notes'])
           <> (to_jsonb(OLD) - ARRAY['status', 'counted_total', 'denominations', 'counted_by_1', 'counted_by_2',
                                     'counted_at', 'batch_number', 'notes']) THEN
            RAISE EXCEPTION 'Only the count can be recorded when a batch is closed';
        END IF;
        RETURN NEW;
    ELSIF OLD.status <> 'open'
          AND (NEW.status = OLD.status
               OR (OLD.status, NEW.status) IN (('counted', 'posted'), ('counted', 'deposited'), ('posted', 'deposited'))
               OR (OLD.status = 'deposited' AND NEW.status = 'counted'
                   AND EXISTS (SELECT 1 FROM money_transfers t
                                WHERE t.id = OLD.deposit_transfer_id AND t.status = 'reversed'))) THEN
        -- after the count only the banking status, its transfer and the notes move on
        IF (to_jsonb(NEW) - ARRAY['status', 'deposit_transfer_id', 'notes'])
           <> (to_jsonb(OLD) - ARRAY['status', 'deposit_transfer_id', 'notes']) THEN
            RAISE EXCEPTION 'Batch % is counted and cannot be changed', coalesce(OLD.batch_number, OLD.id::text);
        END IF;
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Batch % cannot go from % to %', coalesce(OLD.batch_number, OLD.id::text), OLD.status, NEW.status;
END $$;

-- Replaces part 23's trigger function. New: the 'reversed' branch.
CREATE OR REPLACE FUNCTION money_transfers_mark_batches() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.status = 'posted' THEN
        UPDATE collection_batches SET status = 'deposited'
         WHERE church_id = NEW.church_id AND deposit_transfer_id = NEW.id AND status IN ('counted', 'posted');
    ELSIF NEW.status IN ('rejected', 'cancelled') THEN
        UPDATE collection_batches SET deposit_transfer_id = NULL
         WHERE church_id = NEW.church_id AND deposit_transfer_id = NEW.id AND status <> 'deposited';
    ELSIF NEW.status = 'reversed' THEN
        UPDATE collection_batches SET status = 'counted', deposit_transfer_id = NULL
         WHERE church_id = NEW.church_id AND deposit_transfer_id = NEW.id AND status = 'deposited';
    END IF;
    RETURN NULL;
END $$;


-- =============================================================================
-- 5. THE STATEMENT OF A MONEY ACCOUNT
-- =============================================================================
-- May the signed-in user read this money account's movements and balance?
CREATE OR REPLACE FUNCTION may_see_money_account(p_money_account_id uuid) RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT has_permission('ledger.view') OR has_permission('transfers.create') OR has_permission('transfers.approve')
        OR EXISTS (SELECT 1 FROM money_accounts m
                    WHERE m.id = p_money_account_id AND m.church_id = current_church_id()
                      AND m.custodian_user_id = current_app_user_id())
        OR EXISTS (SELECT 1 FROM money_account_users u
                    WHERE u.money_account_id = p_money_account_id AND u.church_id = current_church_id()
                      AND u.user_id = current_app_user_id() AND u.can_view)
$$;

-- What the account held at the end of a day, by the ledger.
CREATE OR REPLACE FUNCTION money_account_balance_on(p_money_account_id uuid, p_date date) RETURNS numeric
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT may_see_money_account(p_money_account_id) THEN
        RAISE EXCEPTION 'You may not see this money account' USING ERRCODE = 'insufficient_privilege';
    END IF;
    RETURN (SELECT coalesce(sum(l.debit - l.credit), 0)
              FROM journal_lines l
              JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
             WHERE l.money_account_id = p_money_account_id AND l.church_id = current_church_id()
               AND e.entry_date <= p_date);
END $$;

-- Every movement of one money account between two dates, oldest first.
--   what             receipt, receipt_void, transfer, reversal, payment ... (the ledger's source)
--   document_number  the receipt, transfer or voucher number
--   detail           the giver of a receipt, the payee of a voucher, or the entry's own description
--   reference        the slip or transaction number, when it has one
--   other_account    for a transfer and its reversal: where the money went to or came from
CREATE OR REPLACE FUNCTION money_account_statement(p_money_account_id uuid, p_from date DEFAULT NULL, p_to date DEFAULT NULL)
RETURNS TABLE (entry_date date, posted_at timestamptz, entry_number text, what text, source_id uuid,
               document_number text, transfer_kind text, detail text, reference text, other_account text,
               money_in numeric, money_out numeric, balance_before numeric, balance_after numeric)
LANGUAGE plpgsql STABLE AS $$
BEGIN
    IF NOT may_see_money_account(p_money_account_id) THEN
        RAISE EXCEPTION 'You may not see this money account' USING ERRCODE = 'insufficient_privilege';
    END IF;
    RETURN QUERY
    SELECT s.entry_date, s.posted_at, s.entry_number, s.source_type::text, s.source_id,
           coalesce(s.receipt_number, rv.receipt_number, t.transfer_number, p.voucher_number),
           t.kind::text,
           CASE WHEN t.id IS NOT NULL AND s.source_type = 'transfer' THEN t.description
                ELSE s.description END,
           coalesce(s.payment_reference, t.reference, p.reference, p.cheque_number),
           CASE WHEN t.id IS NULL THEN NULL
                WHEN t.from_money_account_id = s.money_account_id THEN mt.name ELSE mf.name END,
           s.money_in, s.money_out, s.balance_before, s.balance_after
    FROM v_money_account_statement s
    LEFT JOIN money_transfers t ON s.source_type IN ('transfer', 'reversal') AND t.id = s.source_id
    LEFT JOIN money_accounts mf ON mf.id = t.from_money_account_id
    LEFT JOIN money_accounts mt ON mt.id = t.to_money_account_id
    LEFT JOIN receipts rv ON s.source_type = 'receipt_void' AND rv.id = s.source_id
    LEFT JOIN payments p ON s.source_type IN ('payment', 'payment_void') AND p.id = s.source_id
    WHERE s.money_account_id = p_money_account_id AND s.church_id = current_church_id()
      AND (p_from IS NULL OR s.entry_date >= p_from)
      AND (p_to   IS NULL OR s.entry_date <= p_to)
    ORDER BY s.entry_date, s.posted_at, s.entry_number;
END $$;

-- Transfers with the names the screens show
CREATE VIEW v_money_transfers WITH (security_invoker = true) AS
SELECT t.church_id, t.id, t.transfer_number, t.transfer_date, t.kind, t.amount, t.reference, t.description, t.status,
       t.from_money_account_id, mf.name AS from_name, mf.kind AS from_kind,
       t.to_money_account_id,   mt.name AS to_name,   mt.kind AS to_kind,
       t.requested_by, ru.full_name AS requested_by_name, t.created_at,
       t.approved_by,  au.full_name AS approved_by_name,  t.approved_at,
       t.decided_by,   du.full_name AS decided_by_name,   t.decided_at, t.decision_note,
       q.id AS reversal_request_id, q.status AS reversal_status, q.reason AS reversal_reason,
       q.requested_by AS reversal_requested_by, qu.full_name AS reversal_requested_by_name,
       qd.full_name AS reversal_decided_by_name, q.decided_at AS reversal_decided_at,
       (SELECT count(*) FROM collection_batches b WHERE b.deposit_transfer_id = t.id) AS batches
FROM money_transfers t
JOIN money_accounts mf ON mf.id = t.from_money_account_id
JOIN money_accounts mt ON mt.id = t.to_money_account_id
LEFT JOIN users ru ON ru.id = t.requested_by
LEFT JOIN users au ON au.id = t.approved_by
LEFT JOIN users du ON du.id = t.decided_by
-- the latest reversal request that is waiting or was approved
LEFT JOIN LATERAL (SELECT * FROM void_requests v
                    WHERE v.document_type = 'money_transfer' AND v.document_id = t.id
                      AND v.status IN ('pending', 'approved')
                    ORDER BY v.requested_at DESC LIMIT 1) q ON true
LEFT JOIN users qu ON qu.id = q.requested_by
LEFT JOIN users qd ON qd.id = q.decided_by;


-- =============================================================================
-- 6. GRANTS
-- =============================================================================
GRANT SELECT ON v_money_transfers TO app_user;
REVOKE EXECUTE ON FUNCTION money_transfer_kind_problem(transfer_kind_type, uuid, uuid),
    money_account_waiting_out(uuid, uuid),
    request_money_transfer(transfer_kind_type, uuid, uuid, numeric, text, text, date, uuid[]),
    set_money_transfer_reference(uuid, text), reject_money_transfer(uuid, text), cancel_money_transfer(uuid, text),
    may_see_money_account(uuid), money_account_balance_on(uuid, date), money_account_statement(uuid, date, date)
    FROM PUBLIC;
GRANT EXECUTE ON FUNCTION money_transfer_kind_problem(transfer_kind_type, uuid, uuid),
    money_account_waiting_out(uuid, uuid),
    request_money_transfer(transfer_kind_type, uuid, uuid, numeric, text, text, date, uuid[]),
    set_money_transfer_reference(uuid, text), reject_money_transfer(uuid, text), cancel_money_transfer(uuid, text),
    may_see_money_account(uuid), money_account_balance_on(uuid, date), money_account_statement(uuid, date, date)
    TO app_user;
