-- =============================================================================
-- SDA Church Treasury App — Part 12: Moving money between funds (departments),
-- payer floats, voiding one line of a payment, a statement for each fund.
-- Target: PostgreSQL 14+ (tested on 16). Run after 011.
--
-- From the walkthrough of the old system's admin screens:
-- 1. Moving money between funds (Internal Transfers, e.g. Bajeti ya Kanisa to
--    Mabenchi). A fund_transfers document: requested, then approved by a
--    second person, then posted. Money stays in the same money account; only
--    the fund it belongs to changes. Conference money (tithe, conference
--    offerings) cannot be moved this way: it is remitted.
-- 2. Payer floats (vault to Payer 1, returns, "Revoke the granted float").
--    A float is a money_transfers row of kind float_issue. Payments can say
--    which float they were paid from; what is not spent goes back with a
--    float_return transfer (return_float). v_payer_floats shows issued, paid
--    out, returned and outstanding for each float.
--    One float is spent across departments (decided by the church): a payment
--    from a float skips the check of each fund's cash in the payer's drawer
--    (part 5) and is limited instead by what the float has left and by each
--    department's fund balance (section 5). A department can then be below
--    zero inside the payer's drawer while its fund balance stays at or above
--    zero; returning the float moves each fund's share back, negative shares
--    included, so a fully returned float leaves nothing behind per fund.
-- 3. Voiding one line of a paid payment ("Reverse Payment for this Item").
--    void_payment_line posts a reversal for that line only. When every line
--    is voided the payment becomes voided. void_payment (part 5) is replaced
--    here so it voids only the lines still standing.
-- 4. v_fund_statement: every movement of a fund (a department's account in the
--    old system) with the balance before and after it. Derived, never stored.
--
-- 5. No fund (department) balance may go below zero. Decided by the church:
--    the old system let payments overdraw departments. Checked against the
--    fund's balance (v_fund_balances: all its money, in every money account):
--      * early, when a payment is approved and when a fund transfer is asked
--        for or approved, so the user gets a clear message;
--      * finally, at COMMIT of every posted payment, fund transfer and manual
--        journal entry that lowers a fund, under a per-fund lock, so two
--        payments approved at the same moment cannot both pass.
--    Voids and reversals (receipt_void, payment_void, reversal), opening
--    balances and year end are never blocked. There is no switch to turn it
--    off. The older check that a fund holds enough cash in the paying money
--    account itself stays for payments not from a float, and
--    'payments.allow_overdraft' now only switches that drawer check off.
-- Every posting gets its Sabbath report date by the usual rule (part 3, 4b).
-- =============================================================================

ALTER TYPE transfer_kind_type  ADD VALUE IF NOT EXISTS 'float_return';
ALTER TYPE journal_source_type ADD VALUE IF NOT EXISTS 'fund_transfer';

ALTER TABLE approval_actions DROP CONSTRAINT approval_actions_document_type_check;
ALTER TABLE approval_actions ADD CONSTRAINT approval_actions_document_type_check CHECK (document_type IN
    ('expense_request', 'payment', 'money_transfer', 'receipt', 'budget', 'journal_entry', 'fund_transfer'));

-- module 'ledger': the Treasurer and the Administrator get them with the default roles
INSERT INTO permissions (code, module, description) VALUES
    ('funds.transfer.request', 'ledger', 'Ask to move money from one fund (department) to another'),
    ('funds.transfer.approve', 'ledger', 'Approve or reject moving money between funds')
ON CONFLICT DO NOTHING;

-- Overspending switch shared by payments, fund transfers and floats (part 5)
CREATE OR REPLACE FUNCTION overdraft_allowed(p_church_id uuid) RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT coalesce((church_setting(p_church_id, 'payments.allow_overdraft', 'false'))::text::boolean, false)
$$;


-- =============================================================================
-- 1. MOVING MONEY BETWEEN FUNDS
-- Journal: Dr Fund balance (from fund), Cr Fund balance (to fund), and the
-- same amount moved between the two funds' shares of the money account, so
-- v_fund_balances and v_fund_cash both follow.
-- =============================================================================
CREATE TABLE fund_transfers (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL REFERENCES churches(id),
    transfer_number    text,
    transfer_date      date NOT NULL DEFAULT church_today(),
    money_account_id   uuid NOT NULL,              -- where the money sits
    from_fund_id       uuid NOT NULL,
    to_fund_id         uuid NOT NULL,
    amount             numeric(14,2) NOT NULL CHECK (amount > 0),
    reason             text NOT NULL CHECK (btrim(reason) <> ''),
    board_minute       text,                       -- board or business meeting decision, if any
    status             money_transfer_status_type NOT NULL DEFAULT 'pending_approval',
    requested_by       uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    requested_at       timestamptz NOT NULL DEFAULT now(),
    approved_by        uuid REFERENCES users(id),
    approved_at        timestamptz,
    rejection_reason   text,
    journal_entry_id   uuid,
    UNIQUE (church_id, id),
    UNIQUE (church_id, transfer_number),
    CHECK (from_fund_id <> to_fund_id),
    CHECK (approved_by IS NULL OR approved_by IS DISTINCT FROM requested_by),   -- maker-checker
    CHECK (status <> 'posted' OR journal_entry_id IS NOT NULL),
    CHECK (status <> 'rejected' OR nullif(btrim(rejection_reason), '') IS NOT NULL),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id),
    FOREIGN KEY (church_id, from_fund_id)     REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, to_fund_id)       REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, journal_entry_id) REFERENCES journal_entries (church_id, id)
);
CREATE INDEX fund_transfers_status_idx ON fund_transfers (church_id, status);

-- Conference money is never moved; a decided transfer is frozen; no deletes.
-- Replaced in part 15 (015_...sql)
CREATE OR REPLACE FUNCTION fund_transfers_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A fund transfer cannot be deleted; cancel or reject it';
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.status <> 'pending_approval' THEN
        RAISE EXCEPTION 'Fund transfer % is % and cannot be changed', coalesce(OLD.transfer_number, OLD.id::text), OLD.status;
    END IF;
    IF EXISTS (SELECT 1 FROM funds f WHERE f.id IN (NEW.from_fund_id, NEW.to_fund_id) AND f.fund_class = 'conference') THEN
        RAISE EXCEPTION 'Conference money (tithe, conference offerings) cannot be moved to another fund; remit it';
    END IF;
    IF NEW.status = 'posted' AND NOT EXISTS (
           SELECT 1 FROM journal_entries e WHERE e.id = NEW.journal_entry_id
              AND e.source_type = 'fund_transfer' AND e.source_id = NEW.id AND e.status = 'posted') THEN
        RAISE EXCEPTION 'A fund transfer is posted only by approve_fund_transfer';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_fund_transfers_guard BEFORE INSERT OR UPDATE OR DELETE ON fund_transfers
    FOR EACH ROW EXECUTE FUNCTION fund_transfers_guard();

CREATE OR REPLACE FUNCTION request_fund_transfer(
    p_money_account_id uuid, p_from_fund_id uuid, p_to_fund_id uuid, p_amount numeric,
    p_reason text, p_transfer_date date DEFAULT church_today(), p_board_minute text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid;
BEGIN
    IF NOT has_permission('funds.transfer.request') THEN
        RAISE EXCEPTION 'You do not have permission to move money between funds';
    END IF;
    INSERT INTO fund_transfers (church_id, transfer_date, money_account_id, from_fund_id, to_fund_id,
                                amount, reason, board_minute)
    VALUES (current_church_id(), p_transfer_date, p_money_account_id, p_from_fund_id, p_to_fund_id,
            p_amount, p_reason, p_board_minute)
    RETURNING id INTO v_id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (current_church_id(), 'fund_transfer', v_id, 'submitted', p_reason);
    RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION approve_fund_transfer(p_transfer_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE t fund_transfers; v_cash uuid; v_equity uuid; v_entry uuid; v_have numeric; v_from text; v_to text;
BEGIN
    IF NOT has_permission('funds.transfer.approve') THEN
        RAISE EXCEPTION 'You do not have permission to approve moving money between funds';
    END IF;
    SELECT * INTO t FROM fund_transfers WHERE id = p_transfer_id FOR UPDATE;
    IF t.id IS NULL THEN RAISE EXCEPTION 'Fund transfer not found'; END IF;
    IF t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Fund transfer is already %', t.status; END IF;
    IF t.requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'A fund transfer must be approved by someone other than the requester';
    END IF;
    SELECT code INTO v_from FROM funds WHERE id = t.from_fund_id;
    SELECT code INTO v_to   FROM funds WHERE id = t.to_fund_id;

    IF NOT overdraft_allowed(t.church_id) THEN
        SELECT coalesce(sum(balance), 0) INTO v_have FROM v_fund_cash
         WHERE money_account_id = t.money_account_id AND fund_id = t.from_fund_id;
        IF v_have < t.amount THEN
            RAISE EXCEPTION 'Fund % holds % in this account but the transfer is %', v_from, v_have, t.amount;
        END IF;
    END IF;

    SELECT ledger_account_id INTO v_cash FROM money_accounts WHERE id = t.money_account_id;
    SELECT id INTO v_equity FROM ledger_accounts WHERE church_id = t.church_id AND system_tag = 'fund_balance';
    IF v_equity IS NULL THEN RAISE EXCEPTION 'The church has no Fund balance account (system tag fund_balance)'; END IF;

    INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description)
    VALUES (t.church_id, t.transfer_date, 'fund_transfer', t.id,
            'Move ' || v_from || ' to ' || v_to || ': ' || t.reason)
    RETURNING id INTO v_entry;
    INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit, memo) VALUES
        (t.church_id, v_entry, 1, v_equity, t.from_fund_id, NULL,               t.amount, 0, t.reason),
        (t.church_id, v_entry, 2, v_equity, t.to_fund_id,   NULL,               0, t.amount, t.reason),
        (t.church_id, v_entry, 3, v_cash,   t.to_fund_id,   t.money_account_id, t.amount, 0, t.reason),
        (t.church_id, v_entry, 4, v_cash,   t.from_fund_id, t.money_account_id, 0, t.amount, t.reason);
    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry;

    UPDATE fund_transfers
       SET status = 'posted', approved_by = current_app_user_id(), approved_at = now(),
           journal_entry_id = v_entry,
           transfer_number = coalesce(transfer_number, next_document_number('fund_transfer', t.transfer_date))
     WHERE id = t.id
    RETURNING transfer_number INTO t.transfer_number;
    INSERT INTO approval_actions (church_id, document_type, document_id, action)
    VALUES (t.church_id, 'fund_transfer', t.id, 'approved');
    RETURN t.transfer_number;
END $$;

CREATE OR REPLACE FUNCTION reject_fund_transfer(p_transfer_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE t fund_transfers;
BEGIN
    IF NOT has_permission('funds.transfer.approve') THEN
        RAISE EXCEPTION 'You do not have permission to reject moving money between funds';
    END IF;
    SELECT * INTO t FROM fund_transfers WHERE id = p_transfer_id FOR UPDATE;
    IF t.id IS NULL OR t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Only a pending fund transfer can be rejected'; END IF;
    UPDATE fund_transfers SET status = 'rejected', rejection_reason = p_reason WHERE id = t.id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (t.church_id, 'fund_transfer', t.id, 'rejected', p_reason);
END $$;

-- The requester withdraws a request that is still pending
CREATE OR REPLACE FUNCTION cancel_fund_transfer(p_transfer_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE t fund_transfers;
BEGIN
    SELECT * INTO t FROM fund_transfers WHERE id = p_transfer_id FOR UPDATE;
    IF t.id IS NULL OR t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Only a pending fund transfer can be cancelled'; END IF;
    IF t.requested_by IS DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'Only the person who asked for it can cancel a fund transfer';
    END IF;
    UPDATE fund_transfers SET status = 'cancelled' WHERE id = t.id;
END $$;


-- =============================================================================
-- 2. PAYER FLOATS
-- Issue: a money_transfers row of kind 'float_issue' (vault to the payer's
-- drawer), approved as usual with approve_money_transfer.
-- Spend: payments from the payer's drawer name the float (float_transfer_id).
-- Return: return_float() asks for a 'float_return' transfer of what is left
-- (or part of it), approved with approve_money_transfer. Taking a float back
-- in full (the old "Revoke the granted float") is return_float with no amount.
-- =============================================================================
ALTER TABLE money_transfers ADD COLUMN float_transfer_id uuid;   -- a return: the float it returns
ALTER TABLE money_transfers
    ADD CONSTRAINT money_transfers_float_fk FOREIGN KEY (church_id, float_transfer_id)
        REFERENCES money_transfers (church_id, id),
    ADD CONSTRAINT money_transfers_float_return_check
        CHECK ((kind = 'float_return') = (float_transfer_id IS NOT NULL));
CREATE INDEX money_transfers_float_idx ON money_transfers (church_id, float_transfer_id) WHERE float_transfer_id IS NOT NULL;

ALTER TABLE payments ADD COLUMN float_transfer_id uuid;          -- paid out of this float
ALTER TABLE payments
    ADD CONSTRAINT payments_float_fk FOREIGN KEY (church_id, float_transfer_id)
        REFERENCES money_transfers (church_id, id);
CREATE INDEX payments_float_idx ON payments (church_id, float_transfer_id) WHERE float_transfer_id IS NOT NULL;


-- =============================================================================
-- 3. VOIDING ONE LINE OF A PAYMENT
-- =============================================================================
ALTER TABLE payment_lines ADD CONSTRAINT payment_lines_church_id_key UNIQUE (church_id, id);

CREATE TABLE payment_line_voids (
    id               bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    church_id        uuid NOT NULL REFERENCES churches(id),
    payment_id       uuid NOT NULL,
    payment_line_id  uuid NOT NULL UNIQUE,
    amount           numeric(14,2) NOT NULL CHECK (amount > 0),
    reason           text NOT NULL CHECK (btrim(reason) <> ''),
    void_entry_id    uuid NOT NULL,
    voided_by        uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    voided_at        timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (church_id, payment_id)      REFERENCES payments (church_id, id),
    FOREIGN KEY (church_id, payment_line_id) REFERENCES payment_lines (church_id, id),
    FOREIGN KEY (church_id, void_entry_id)   REFERENCES journal_entries (church_id, id)
);
CREATE INDEX payment_line_voids_payment_idx ON payment_line_voids (church_id, payment_id);

CREATE OR REPLACE FUNCTION payment_line_voids_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'A voided payment line is permanent; it cannot be changed or removed';
END $$;
CREATE TRIGGER trg_payment_line_voids_guard BEFORE UPDATE OR DELETE ON payment_line_voids
    FOR EACH ROW EXECUTE FUNCTION payment_line_voids_guard();

-- Payment lines with what is left of each after voids
CREATE VIEW v_payment_lines WITH (security_invoker = true) AS
SELECT l.church_id, l.payment_id, p.voucher_number, p.payment_date, p.status AS payment_status,
       p.money_account_id, p.float_transfer_id, l.id AS payment_line_id, l.line_no, l.account_id,
       l.fund_id, l.group_id, l.description, l.amount,
       v.id IS NOT NULL AS is_voided, v.reason AS void_reason, v.voided_at,
       CASE WHEN p.status = 'paid' AND v.id IS NULL THEN l.amount ELSE 0 END AS amount_standing
FROM payment_lines l
JOIN payments p ON p.id = l.payment_id
LEFT JOIN payment_line_voids v ON v.payment_line_id = l.id;

-- Post a reversal of some lines of a paid payment (inside the void functions)
CREATE OR REPLACE FUNCTION post_payment_line_reversal(p_payment payments, p_line_ids uuid[], p_reason text)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_cash uuid; v_entry uuid; v_n int := 0; l record;
BEGIN
    SELECT ledger_account_id INTO v_cash FROM money_accounts WHERE id = p_payment.money_account_id;
    INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description, reverses_entry_id)
    VALUES (p_payment.church_id, church_today(p_payment.church_id), 'payment_void', p_payment.id,
            'Void of ' || p_payment.voucher_number
              || CASE WHEN cardinality(p_line_ids) = 1
                      THEN ' line ' || (SELECT line_no FROM payment_lines WHERE id = p_line_ids[1]) ELSE '' END
              || ': ' || p_reason,
            p_payment.journal_entry_id)
    RETURNING id INTO v_entry;
    FOR l IN SELECT * FROM payment_lines WHERE id = ANY (p_line_ids) ORDER BY line_no LOOP
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id,
                                   money_account_id, debit, memo)
        VALUES (l.church_id, v_entry, v_n, v_cash, l.fund_id, l.group_id, p_payment.money_account_id,
                l.amount, l.description);
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id, credit, memo)
        VALUES (l.church_id, v_entry, v_n, l.account_id, l.fund_id, l.group_id, l.amount, l.description);
        INSERT INTO payment_line_voids (church_id, payment_id, payment_line_id, amount, reason, void_entry_id)
        VALUES (l.church_id, l.payment_id, l.id, l.amount, p_reason, v_entry);
    END LOOP;
    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry;
    RETURN v_entry;
END $$;

-- Void one line of a paid payment. The rest of the payment stands. When the
-- last standing line is voided the payment itself becomes voided.
-- Dropped in part 17 (017_...sql): use request_payment_line_void and approve_void_request
CREATE OR REPLACE FUNCTION void_payment_line(p_line_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE l payment_lines; p payments; v_entry uuid;
BEGIN
    IF NOT has_permission('payments.approve') THEN
        RAISE EXCEPTION 'You do not have permission to void a payment';
    END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for voiding the line'; END IF;
    SELECT * INTO l FROM payment_lines WHERE id = p_line_id AND church_id = current_church_id();
    IF l.id IS NULL THEN RAISE EXCEPTION 'Payment line not found'; END IF;
    SELECT * INTO p FROM payments WHERE id = l.payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.status <> 'paid' THEN RAISE EXCEPTION 'Only a line of a paid payment can be voided (this one is %)', p.status; END IF;
    IF EXISTS (SELECT 1 FROM payment_line_voids WHERE payment_line_id = l.id) THEN
        RAISE EXCEPTION 'Line % of % is already voided', l.line_no, p.voucher_number;
    END IF;

    v_entry := post_payment_line_reversal(p, ARRAY[l.id], p_reason);
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (p.church_id, 'payment', p.id, 'voided', 'Line ' || l.line_no || ': ' || p_reason);

    IF NOT EXISTS (SELECT 1 FROM payment_lines x WHERE x.payment_id = p.id
                     AND NOT EXISTS (SELECT 1 FROM payment_line_voids v WHERE v.payment_line_id = x.id)) THEN
        UPDATE payments SET status = 'voided', void_reason = p_reason, void_entry_id = v_entry WHERE id = p.id;
    END IF;
    RETURN v_entry;
END $$;

-- Replaces part 5's void_payment: voids the lines still standing, so a payment
-- with some lines already voided is never reversed twice.
-- Dropped in part 17 (017_...sql): use request_payment_void and approve_void_request
CREATE OR REPLACE FUNCTION void_payment(p_payment_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE p payments; v_rev uuid; v_lines uuid[];
BEGIN
    IF NOT has_permission('payments.approve') THEN
        RAISE EXCEPTION 'You do not have permission to void a payment';
    END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for voiding the payment'; END IF;
    SELECT * INTO p FROM payments WHERE id = p_payment_id AND church_id = current_church_id() FOR UPDATE;
    IF p.id IS NULL THEN RAISE EXCEPTION 'Payment not found'; END IF;
    IF p.status <> 'paid' THEN RAISE EXCEPTION 'Only a paid voucher can be voided'; END IF;
    SELECT array_agg(x.id ORDER BY x.line_no) INTO v_lines FROM payment_lines x
     WHERE x.payment_id = p.id
       AND NOT EXISTS (SELECT 1 FROM payment_line_voids v WHERE v.payment_line_id = x.id);
    v_rev := post_payment_line_reversal(p, v_lines, p_reason);
    UPDATE payments SET status = 'voided', void_reason = p_reason, void_entry_id = v_rev WHERE id = p.id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (p.church_id, 'payment', p.id, 'voided', p_reason);
    RETURN v_rev;
END $$;


-- =============================================================================
-- 2 (continued). FLOAT BALANCES AND CHECKS (need the voided lines above)
-- =============================================================================
CREATE VIEW v_payer_floats WITH (security_invoker = true) AS
WITH spent AS (
    SELECT float_transfer_id, sum(amount_standing) AS paid_out
    FROM v_payment_lines WHERE float_transfer_id IS NOT NULL GROUP BY float_transfer_id
), back AS (
    SELECT float_transfer_id,
           sum(amount) FILTER (WHERE status = 'posted')           AS returned,
           sum(amount) FILTER (WHERE status = 'pending_approval') AS return_pending
    FROM money_transfers WHERE kind = 'float_return' GROUP BY float_transfer_id
)
SELECT t.church_id, t.id AS float_id, t.transfer_number, t.transfer_date,
       t.to_money_account_id   AS payer_money_account_id, pa.name AS payer_money_account,
       pa.custodian_user_id    AS payer_user_id, u.full_name AS payer_name,
       t.from_money_account_id AS issued_from_money_account_id,
       t.amount                          AS issued,
       coalesce(s.paid_out, 0)           AS paid_out,
       coalesce(b.returned, 0)           AS returned,
       coalesce(b.return_pending, 0)     AS return_pending,
       t.amount - coalesce(s.paid_out, 0) - coalesce(b.returned, 0) AS outstanding,
       CASE WHEN t.amount - coalesce(s.paid_out, 0) - coalesce(b.returned, 0) > 0 THEN 'open'
            WHEN t.amount - coalesce(s.paid_out, 0) - coalesce(b.returned, 0) = 0 THEN 'settled'
            ELSE 'overspent' END AS float_status
FROM money_transfers t
JOIN money_accounts pa ON pa.id = t.to_money_account_id
LEFT JOIN users u ON u.id = pa.custodian_user_id
LEFT JOIN spent s ON s.float_transfer_id = t.id
LEFT JOIN back  b ON b.float_transfer_id = t.id
WHERE t.kind = 'float_issue' AND t.status = 'posted';

-- What is left of a float, leaving out one payment or transfer being checked
CREATE OR REPLACE FUNCTION float_outstanding(p_float_id uuid, p_skip_id uuid DEFAULT NULL)
RETURNS numeric LANGUAGE sql STABLE AS $$
    SELECT t.amount
         - coalesce((SELECT sum(l.amount_standing) FROM v_payment_lines l
                     WHERE l.float_transfer_id = t.id AND l.payment_id IS DISTINCT FROM p_skip_id), 0)
         - coalesce((SELECT sum(r.amount) FROM money_transfers r
                     WHERE r.float_transfer_id = t.id AND r.status IN ('posted', 'pending_approval')
                       AND r.id IS DISTINCT FROM p_skip_id), 0)
    FROM money_transfers t WHERE t.id = p_float_id
$$;

-- A return goes back from the payer's drawer, for no more than is left.
CREATE OR REPLACE FUNCTION money_transfers_float_check() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE f money_transfers; v_left numeric;
BEGIN
    IF NEW.kind <> 'float_return' OR NEW.status NOT IN ('pending_approval', 'posted') THEN RETURN NEW; END IF;
    IF TG_OP = 'UPDATE' AND OLD.status = 'posted' THEN RETURN NEW; END IF;
    SELECT * INTO f FROM money_transfers WHERE id = NEW.float_transfer_id;
    IF f.kind <> 'float_issue' OR f.status <> 'posted' THEN
        RAISE EXCEPTION 'A float return must name a float that was issued and approved';
    END IF;
    IF NEW.from_money_account_id <> f.to_money_account_id THEN
        RAISE EXCEPTION 'A float is returned from the drawer it was issued to';
    END IF;
    v_left := float_outstanding(f.id, NEW.id);
    IF NEW.amount > v_left THEN
        RAISE EXCEPTION 'Float % has % left (after other returns waiting for approval) but the return is %',
            f.transfer_number, v_left, NEW.amount;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_money_transfers_float_check BEFORE INSERT OR UPDATE ON money_transfers
    FOR EACH ROW EXECUTE FUNCTION money_transfers_float_check();

-- A payment from a float is paid from the payer's drawer the float went to,
-- and for no more than the float has left. Which departments it is charged to
-- is free; each one's fund balance is checked in section 5.
CREATE OR REPLACE FUNCTION payments_float_check() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE f money_transfers; v_left numeric;
BEGIN
    IF NEW.float_transfer_id IS NULL OR NEW.status = 'voided' THEN RETURN NEW; END IF;
    IF TG_OP = 'UPDATE' AND OLD.status = 'paid' THEN RETURN NEW; END IF;
    SELECT * INTO f FROM money_transfers WHERE id = NEW.float_transfer_id;
    IF f.kind <> 'float_issue' OR f.status <> 'posted' THEN
        RAISE EXCEPTION 'A payment can only be linked to a float that was issued and approved';
    END IF;
    IF NEW.money_account_id <> f.to_money_account_id THEN
        RAISE EXCEPTION 'A payment from a float is paid from the drawer the float was issued to';
    END IF;
    IF NEW.status = 'paid' THEN
        v_left := float_outstanding(f.id, NEW.id);
        IF NEW.total_amount > v_left THEN
            RAISE EXCEPTION 'Float % has % left but the payment is %', f.transfer_number, v_left, NEW.total_amount;
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payments_float_check BEFORE INSERT OR UPDATE ON payments
    FOR EACH ROW EXECUTE FUNCTION payments_float_check();

-- Ask to return what is left of a float (or part of it). Approved like any
-- transfer, by someone else, with approve_money_transfer.
CREATE OR REPLACE FUNCTION return_float(
    p_float_id uuid, p_amount numeric DEFAULT NULL, p_to_money_account_id uuid DEFAULT NULL,
    p_description text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE f money_transfers; v_amount numeric; v_id uuid;
BEGIN
    IF NOT has_permission('transfers.create') THEN
        RAISE EXCEPTION 'You do not have permission to move money between accounts';
    END IF;
    SELECT * INTO f FROM money_transfers WHERE id = p_float_id AND kind = 'float_issue' AND status = 'posted';
    IF f.id IS NULL THEN RAISE EXCEPTION 'Float not found'; END IF;
    v_amount := coalesce(p_amount, float_outstanding(f.id));
    IF v_amount <= 0 THEN RAISE EXCEPTION 'Float % has nothing left to return', f.transfer_number; END IF;
    INSERT INTO money_transfers (church_id, transfer_date, kind, from_money_account_id, to_money_account_id,
                                 amount, description, float_transfer_id)
    VALUES (f.church_id, church_today(f.church_id), 'float_return', f.to_money_account_id,
            coalesce(p_to_money_account_id, f.from_money_account_id), v_amount,
            coalesce(p_description, 'Return of float ' || f.transfer_number), f.id)
    RETURNING id INTO v_id;
    RETURN v_id;
END $$;


-- =============================================================================
-- 4. FUND (DEPARTMENT) STATEMENT
-- One row per posted journal entry that changed a fund's balance, oldest
-- first, with the balance before and after. Same sign as v_fund_balances:
-- money in (gifts, transfers in) is positive, spending is negative.
-- =============================================================================
CREATE VIEW v_fund_statement WITH (security_invoker = true) AS
WITH moves AS (
    SELECT l.church_id, l.fund_id, l.entry_id,
           e.entry_number, e.entry_date, e.report_date, e.posted_at, e.source_type, e.source_id, e.description,
           sum(l.credit - l.debit) AS amount
    FROM journal_lines l
    JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
    WHERE l.fund_id IS NOT NULL
    GROUP BY l.church_id, l.fund_id, l.entry_id,
             e.entry_number, e.entry_date, e.report_date, e.posted_at, e.source_type, e.source_id, e.description
    HAVING sum(l.credit - l.debit) <> 0
)
SELECT m.church_id, m.fund_id, f.code AS fund_code, f.name AS fund_name, f.fund_class,
       f.owner_group_id, g.name AS department,
       m.entry_date, m.report_date, m.posted_at, m.entry_number, m.source_type, m.source_id,
       coalesce(r.receipt_number, p.voucher_number, ft.transfer_number) AS document_number,
       m.description,
       CASE WHEN m.amount > 0 THEN m.amount END  AS money_in,
       CASE WHEN m.amount < 0 THEN -m.amount END AS money_out,
       sum(m.amount) OVER w - m.amount           AS balance_before,
       sum(m.amount) OVER w                      AS balance_after
FROM moves m
JOIN funds f ON f.id = m.fund_id
LEFT JOIN groups g ON g.id = f.owner_group_id
-- source_id names the receipt, payment or fund transfer, also on its voids and reversals
LEFT JOIN receipts r        ON r.id  = m.source_id
LEFT JOIN payments p        ON p.id  = m.source_id
LEFT JOIN fund_transfers ft ON ft.id = m.source_id
WINDOW w AS (PARTITION BY m.church_id, m.fund_id
             ORDER BY m.entry_date, m.posted_at, m.entry_number
             ROWS UNBOUNDED PRECEDING);


-- =============================================================================
-- 5. NO NEGATIVE FUND (DEPARTMENT) BALANCES
-- =============================================================================
-- A fund's balance, same sign as v_fund_balances (credit minus debit on every
-- non-asset line). Runs as the caller, so row-level security applies.
CREATE OR REPLACE FUNCTION fund_balance(p_fund_id uuid) RETURNS numeric
LANGUAGE sql STABLE AS $$
    SELECT coalesce(sum(l.credit - l.debit), 0)
    FROM journal_lines l
    JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
    JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
    WHERE l.fund_id = p_fund_id
$$;

-- Early check when a payment is approved (the final one is at posting)
CREATE OR REPLACE FUNCTION payments_fund_balance_check() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE r record;
BEGIN
    IF NEW.status <> 'approved' OR OLD.status = 'approved' THEN RETURN NEW; END IF;
    FOR r IN SELECT f.code, pl.fund_id, sum(pl.amount) AS need
             FROM payment_lines pl JOIN funds f ON f.id = pl.fund_id
             WHERE pl.payment_id = NEW.id GROUP BY f.code, pl.fund_id
    LOOP
        IF fund_balance(r.fund_id) < r.need THEN
            RAISE EXCEPTION 'Fund % has a balance of % but this payment needs %; a fund cannot go below zero',
                r.code, fund_balance(r.fund_id), r.need;
        END IF;
    END LOOP;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payments_fund_balance_check BEFORE UPDATE ON payments
    FOR EACH ROW EXECUTE FUNCTION payments_fund_balance_check();

-- Early check when a fund transfer is asked for or approved
CREATE OR REPLACE FUNCTION fund_transfers_balance_check() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_bal numeric;
BEGIN
    IF NEW.status NOT IN ('pending_approval', 'posted') THEN RETURN NEW; END IF;
    IF TG_OP = 'UPDATE' AND NEW.status = 'posted' THEN RETURN NEW; END IF;   -- the commit check covers posting
    v_bal := fund_balance(NEW.from_fund_id);
    IF v_bal < NEW.amount THEN
        RAISE EXCEPTION 'Fund % has a balance of % but the transfer is %; a fund cannot go below zero',
            (SELECT code FROM funds WHERE id = NEW.from_fund_id), v_bal, NEW.amount;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_fund_transfers_balance_check BEFORE INSERT OR UPDATE ON fund_transfers
    FOR EACH ROW EXECUTE FUNCTION fund_transfers_balance_check();

-- The final check, at COMMIT, for every posted entry that spends or moves
-- fund money. Each fund it lowers is locked (in a fixed order, so two
-- postings cannot deadlock) and its balance read again after the lock: a
-- second payment waits for the first to commit, then sees it. Needs the
-- default READ COMMITTED isolation (a newer snapshot per statement).
CREATE OR REPLACE FUNCTION journal_fund_balance_check() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE r record; v_bal numeric;
BEGIN
    IF NEW.status <> 'posted' OR NEW.source_type NOT IN ('payment', 'fund_transfer', 'manual') THEN
        RETURN NULL;
    END IF;
    FOR r IN SELECT l.fund_id, f.code
             FROM journal_lines l
             JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
             JOIN funds f ON f.id = l.fund_id
             WHERE l.entry_id = NEW.id
             GROUP BY l.fund_id, f.code
             HAVING sum(l.credit - l.debit) < 0
             ORDER BY l.fund_id
    LOOP
        PERFORM pg_advisory_xact_lock(hashtext('fund_balance'), hashtext(r.fund_id::text));
        SELECT coalesce(sum(l.credit - l.debit), 0) INTO v_bal
        FROM journal_lines l
        JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
        JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
        WHERE l.fund_id = r.fund_id AND l.church_id = NEW.church_id;
        IF v_bal < 0 THEN
            RAISE EXCEPTION 'Fund % would go below zero (balance after this posting: %); a fund cannot be overspent',
                r.code, v_bal;
        END IF;
    END LOOP;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER trg_journal_fund_balance_check
    AFTER INSERT OR UPDATE OF status ON journal_entries
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION journal_fund_balance_check();


-- =============================================================================
-- 6. RLS, subscription lock, audit, grants
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['fund_transfers', 'payment_line_voids'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;
SELECT enable_subscription_lock('fund_transfers', 'payment_line_voids');
-- the void functions write as the table owner and skip row-level security
CREATE TRIGGER trg_subscription_guard BEFORE INSERT ON payment_line_voids
    FOR EACH ROW EXECUTE FUNCTION subscription_write_guard();

SELECT enable_audit('fund_transfers', 'payment_line_voids');

GRANT SELECT, INSERT, UPDATE ON fund_transfers TO app_user;
GRANT SELECT ON payment_line_voids, v_payment_lines, v_payer_floats, v_fund_statement TO app_user;
-- voided lines come only from void_payment_line / void_payment
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON payment_line_voids FROM app_user;
GRANT EXECUTE ON FUNCTION request_fund_transfer(uuid, uuid, uuid, numeric, text, date, text),
    approve_fund_transfer(uuid), reject_fund_transfer(uuid, text), cancel_fund_transfer(uuid),
    return_float(uuid, numeric, uuid, text), float_outstanding(uuid, uuid), overdraft_allowed(uuid),
    void_payment_line(uuid, text), void_payment(uuid, text), fund_balance(uuid) TO app_user;
REVOKE EXECUTE ON FUNCTION journal_fund_balance_check() FROM PUBLIC;
REVOKE EXECUTE ON FUNCTION post_payment_line_reversal(payments, uuid[], text) FROM PUBLIC, app_user;
