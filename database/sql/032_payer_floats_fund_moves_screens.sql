-- =============================================================================
-- SDA Church Treasury App — Part 32: what the payer float and fund move
-- screens need.
-- Target: PostgreSQL 14+ (tested on 16). Run after 031.
--
-- Written with the screens for payer floats and for moving money between
-- funds (departments). The steps themselves were already in the database
-- (parts 12, 15, 17 and 28). Seven things were still missing.
--
-- 1. A FLOAT GOES TO A PAYER. Nothing tied a float to its accounts. A
--    'float_issue' now leaves a safe, a bank account or a mobile money
--    account for a drawer or petty cash box that has a person in charge (the
--    payer), and a 'float_return' goes back to a safe, a bank account or a
--    mobile money account. request_float(...) is the one step the screen
--    calls to give a float.
--
-- 2. A FLOAT IS THE CHURCH'S OWN MONEY. A transfer takes a share of every
--    fund its source holds, so a float took a share of the tithe and the
--    conference offerings in the safe with it. A float now takes its shares
--    from the church's own funds only: money held for the conference stays
--    where it is until it is remitted. A float for more than the source holds
--    of the church's own money is refused.
--
-- 3. A PAYMENT FROM A FLOAT TAKES THE MONEY OF THE FUND IT IS CHARGED TO.
--    Part 12 let a float be spent across departments by letting a department
--    go below zero inside the payer's drawer. The cash then stayed marked as
--    the wrong funds' money for good: what the float carried of one fund was
--    spent for another, and the account the float came from kept less of the
--    first fund and more of the second than they really had. Over time the
--    check of a fund's cash in the paying account (part 5) would have refused
--    payments the fund could afford. post_payment now settles it at once:
--    when a voucher is paid from a float, the float's own shares for that
--    amount go back to the account the float came from, and the same amount
--    of the charged fund's money comes out of that account. The drawer loses
--    the cash, the fund loses the money, and every other fund's cash is where
--    it was. The payment's own lines are unchanged. Nothing changes for a
--    payment that is not from a float.
--
-- 4. PAYING FROM A FLOAT IS ONE STEP. prepare_float_payment(float, lines, ...)
--    prepares a cash voucher from the float's drawer for approved requests
--    and names the float on it. It refuses at once more than the float has
--    left after the vouchers already waiting on it (float_uncommitted). The
--    voucher is approved by a second person and paid like any other.
--
-- 5. ASKING TO MOVE MONEY BETWEEN FUNDS SAYS NO AT ONCE. request_fund_transfer
--    checked nothing but the fund's balance; the rest came out at approval.
--    It now refuses a date after today, a fund or account that is not in use,
--    and more than the fund holds in that money account after what is already
--    waiting to leave it. reject_fund_transfer asks for a reason and is not
--    for the person who asked (they withdraw it).
--
-- 6. FLOATS AND FUND MOVES WITH THE NAMES THE SCREENS SHOW: v_payer_floats
--    gains the account it came from, who asked and approved, and what vouchers
--    not yet paid will take; v_fund_transfers is new.
--
-- 7. money_account_cash() and money_account_fund_shares(): what an account
--    holds and how an amount is split over the funds it holds, shared by
--    approve_money_transfer and post_payment.
--
-- Nothing changes in who may do what: a float is asked for with
-- 'transfers.create' and approved with 'transfers.approve'; a voucher from a
-- float is prepared with 'payments.create' and approved with
-- 'payments.approve'; a fund move is asked for with 'funds.transfer.request'
-- and approved with 'funds.transfer.approve'. Nobody approves what they asked
-- for themselves.
-- =============================================================================


-- =============================================================================
-- 7. WHAT AN ACCOUNT HOLDS, AND ITS SHARES BY FUND (used by 2 and 3)
-- =============================================================================
-- What a money account holds by the ledger; with p_own_only, leaving out the
-- money held for the conference (tithe, conference offerings).
CREATE OR REPLACE FUNCTION money_account_cash(p_money_account_id uuid, p_own_only boolean DEFAULT false)
RETURNS numeric LANGUAGE sql STABLE AS $$
    SELECT coalesce(sum(c.balance), 0)
    FROM v_fund_cash c
    LEFT JOIN funds f ON f.id = c.fund_id
    WHERE c.money_account_id = p_money_account_id
      AND (NOT p_own_only OR f.fund_class IS DISTINCT FROM 'conference')
$$;

-- An amount split over the funds an account holds, in proportion to what it
-- holds of each; the last fund takes what rounding leaves. A fund below zero
-- in the account has a negative part, which moves the other way. The caller
-- checks first that the account holds the amount (money_account_cash).
CREATE OR REPLACE FUNCTION money_account_fund_shares(p_money_account_id uuid, p_amount numeric,
                                                     p_own_only boolean DEFAULT false)
RETURNS TABLE (fund_id uuid, part numeric) LANGUAGE plpgsql STABLE AS $$
DECLARE v_total numeric; v_cnt int; v_i int := 0; v_left numeric(14,2) := p_amount; f record;
BEGIN
    SELECT coalesce(sum(c.balance), 0), count(*) INTO v_total, v_cnt
    FROM v_fund_cash c
    LEFT JOIN funds x ON x.id = c.fund_id
    WHERE c.money_account_id = p_money_account_id AND c.balance <> 0
      AND (NOT p_own_only OR x.fund_class IS DISTINCT FROM 'conference');
    IF v_total = 0 THEN RETURN; END IF;

    FOR f IN SELECT c.fund_id, c.balance
             FROM v_fund_cash c
             LEFT JOIN funds x ON x.id = c.fund_id
             WHERE c.money_account_id = p_money_account_id AND c.balance <> 0
               AND (NOT p_own_only OR x.fund_class IS DISTINCT FROM 'conference')
             ORDER BY c.balance, c.fund_id
    LOOP
        v_i := v_i + 1;
        fund_id := f.fund_id;
        part := CASE WHEN v_i = v_cnt THEN v_left ELSE round(p_amount * f.balance / v_total, 2) END;
        v_left := v_left - part;
        CONTINUE WHEN part = 0;
        RETURN NEXT;
    END LOOP;
END $$;


-- =============================================================================
-- 1. A FLOAT GOES TO A PAYER
-- =============================================================================
-- Replaces part 28's function. New: the two float kinds.
CREATE OR REPLACE FUNCTION money_transfer_kind_problem(p_kind transfer_kind_type, p_from uuid, p_to uuid)
RETURNS text LANGUAGE plpgsql STABLE AS $$
DECLARE f money_accounts; t money_accounts;
BEGIN
    IF p_kind NOT IN ('bank_deposit', 'bank_withdrawal', 'float_issue', 'float_return') THEN RETURN NULL; END IF;
    SELECT * INTO f FROM money_accounts WHERE id = p_from AND church_id = current_church_id();
    SELECT * INTO t FROM money_accounts WHERE id = p_to   AND church_id = current_church_id();
    IF f.id IS NULL OR t.id IS NULL THEN RETURN NULL; END IF;   -- the foreign keys answer for a missing account
    IF p_kind = 'bank_deposit' AND NOT (f.kind IN ('cash_drawer', 'safe', 'petty_cash') AND t.kind IN ('bank', 'mobile_money')) THEN
        RETURN 'A deposit goes from a drawer, safe or petty cash box to a bank or mobile money account';
    END IF;
    IF p_kind = 'bank_withdrawal' AND NOT (f.kind IN ('bank', 'mobile_money') AND t.kind IN ('cash_drawer', 'safe', 'petty_cash')) THEN
        RETURN 'A withdrawal goes from a bank or mobile money account to a drawer, safe or petty cash box';
    END IF;
    IF p_kind = 'float_issue' THEN
        IF f.kind NOT IN ('safe', 'bank', 'mobile_money') THEN
            RETURN 'A float is given from a safe, a bank account or a mobile money account';
        END IF;
        IF t.kind NOT IN ('cash_drawer', 'petty_cash') OR t.custodian_user_id IS NULL THEN
            RETURN 'A float goes to a drawer or petty cash box that has a person in charge (the payer)';
        END IF;
    END IF;
    IF p_kind = 'float_return' AND t.kind NOT IN ('safe', 'bank', 'mobile_money') THEN
        RETURN 'A float is returned to a safe, a bank account or a mobile money account';
    END IF;
    RETURN NULL;
END $$;

-- Give a payer a float. Needs 'transfers.create' (the guard); approved by
-- someone else with approve_money_transfer. Returns the transfer's id.
CREATE OR REPLACE FUNCTION request_float(p_from_money_account_id uuid, p_payer_money_account_id uuid, p_amount numeric,
                                         p_description text DEFAULT NULL, p_transfer_date date DEFAULT NULL,
                                         p_reference text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid; v_own numeric; v_name text;
BEGIN
    v_id := request_money_transfer('float_issue', p_from_money_account_id, p_payer_money_account_id, p_amount,
                                   p_reference, p_description, p_transfer_date);
    -- after the guard, so someone without the permission learns nothing about the balance
    v_own := money_account_cash(p_from_money_account_id, true);
    IF v_own < p_amount THEN
        SELECT name INTO v_name FROM money_accounts WHERE id = p_from_money_account_id;
        RAISE EXCEPTION '% holds % of the church''s own money; the rest is held for the conference and is not given out as a float',
            v_name, to_char(v_own, 'FM999,999,999,990.00');
    END IF;
    RETURN v_id;
END $$;


-- =============================================================================
-- 2. A FLOAT IS THE CHURCH'S OWN MONEY
-- =============================================================================
-- Replaces part 5's function. Money keeps its fund: the transfer moves each
-- fund's share in proportion to what the source account holds per fund
-- (money_account_fund_shares). New: a float takes its shares from the
-- church's own funds only.
CREATE OR REPLACE FUNCTION approve_money_transfer(p_transfer_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE
    t money_transfers; v_from uuid; v_to uuid; v_entry uuid; v_total numeric; v_n int := 0; f record;
    v_own boolean;
BEGIN
    SELECT * INTO t FROM money_transfers WHERE id = p_transfer_id FOR UPDATE;
    IF t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Transfer is already %', t.status; END IF;
    IF t.requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'A transfer must be approved by someone other than the requester';
    END IF;
    SELECT ledger_account_id INTO v_from FROM money_accounts WHERE id = t.from_money_account_id;
    SELECT ledger_account_id INTO v_to   FROM money_accounts WHERE id = t.to_money_account_id;

    v_own   := t.kind = 'float_issue';
    v_total := money_account_cash(t.from_money_account_id, v_own);
    IF v_total < t.amount THEN
        IF v_own THEN
            RAISE EXCEPTION 'The account holds % of the church''s own money but the float is %; money held for the conference is not given out as a float',
                v_total, t.amount;
        END IF;
        RAISE EXCEPTION 'Source account holds % but the transfer is %', v_total, t.amount;
    END IF;

    INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description)
    VALUES (t.church_id, t.transfer_date, 'transfer', t.id, coalesce(t.description, t.kind::text))
    RETURNING id INTO v_entry;

    FOR f IN SELECT * FROM money_account_fund_shares(t.from_money_account_id, t.amount, v_own) LOOP
        -- a positive share moves from -> to; a negative one moves to -> from
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
        VALUES (t.church_id, v_entry, v_n, v_to, f.fund_id, t.to_money_account_id,
                greatest(f.part, 0), greatest(-f.part, 0));
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
        VALUES (t.church_id, v_entry, v_n, v_from, f.fund_id, t.from_money_account_id,
                greatest(-f.part, 0), greatest(f.part, 0));
    END LOOP;
    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry;

    UPDATE money_transfers
       SET status = 'posted', approved_by = current_app_user_id(), approved_at = now(),
           journal_entry_id = v_entry,
           transfer_number = coalesce(transfer_number, next_document_number('transfer', t.transfer_date))
     WHERE id = t.id
    RETURNING transfer_number INTO t.transfer_number;
    RETURN t.transfer_number;
END $$;


-- =============================================================================
-- 3. A PAYMENT FROM A FLOAT TAKES THE MONEY OF THE FUND IT IS CHARGED TO
-- =============================================================================
-- Replaces part 5's function. Post an approved payment: Dr each line, Cr the
-- money account (per fund). New: the lines that settle a payment from a float
-- with the account the float came from.
CREATE OR REPLACE FUNCTION post_payment(p_payment_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE
    p payments; v_cash uuid; v_entry uuid; v_n int := 0; l record;
    fl money_transfers; v_source_cash uuid; v_holds numeric; v_name text;
BEGIN
    SELECT * INTO p FROM payments WHERE id = p_payment_id FOR UPDATE;
    IF p.status <> 'approved' THEN RAISE EXCEPTION 'Payment must be approved before it is paid'; END IF;
    SELECT ledger_account_id, name INTO v_cash, v_name FROM money_accounts WHERE id = p.money_account_id;

    -- Fund accounting: each fund can only spend the cash it holds in this account
    -- (stops tithe from paying the electricity bill). Church setting
    -- 'payments.allow_overdraft' = true switches this off. A payment from a
    -- payer float (part 12) skips it: one float is spent across departments,
    -- and is limited by what the float has left and by each fund's balance.
    IF NOT (church_setting(p.church_id, 'payments.allow_overdraft', 'false'))::text::boolean
       AND p.float_transfer_id IS NULL THEN
        FOR l IN
            SELECT pl.fund_id, f.code, sum(pl.amount) AS need,
                   coalesce((SELECT sum(c.balance) FROM v_fund_cash c
                             WHERE c.money_account_id = p.money_account_id AND c.fund_id = pl.fund_id), 0) AS have
            FROM payment_lines pl JOIN funds f ON f.id = pl.fund_id
            WHERE pl.payment_id = p.id
            GROUP BY pl.fund_id, f.code
        LOOP
            IF l.have < l.need THEN
                RAISE EXCEPTION 'Fund % holds % in this account but the payment needs %', l.code, l.have, l.need;
            END IF;
        END LOOP;
    END IF;

    INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description)
    VALUES (p.church_id, p.payment_date, 'payment', p.id, p.description)
    RETURNING id INTO v_entry;

    -- From a float: the float's own shares for this amount go back to the
    -- account the float came from, and the same amount of each charged fund's
    -- money comes out of that account into the drawer, where the payment's own
    -- lines below then spend it.
    IF p.float_transfer_id IS NOT NULL THEN
        SELECT * INTO fl FROM money_transfers WHERE id = p.float_transfer_id;
        SELECT ledger_account_id INTO v_source_cash FROM money_accounts WHERE id = fl.from_money_account_id;
        v_holds := float_outstanding(fl.id, p.id);
        IF p.total_amount > v_holds THEN      -- the same answer payments_float_check gives, before anything is written
            RAISE EXCEPTION 'Float % has % left but the payment is %', fl.transfer_number, v_holds, p.total_amount;
        END IF;
        v_holds := money_account_cash(p.money_account_id);
        IF v_holds < p.total_amount THEN
            RAISE EXCEPTION '% holds %, less than the % this voucher pays', v_name,
                to_char(v_holds, 'FM999,999,999,990.00'), to_char(p.total_amount, 'FM999,999,999,990.00');
        END IF;
        FOR l IN SELECT * FROM money_account_fund_shares(p.money_account_id, p.total_amount) LOOP
            v_n := v_n + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit, memo)
            VALUES (p.church_id, v_entry, v_n, v_source_cash, l.fund_id, fl.from_money_account_id,
                    greatest(l.part, 0), greatest(-l.part, 0), 'Float ' || fl.transfer_number);
            v_n := v_n + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit, memo)
            VALUES (p.church_id, v_entry, v_n, v_cash, l.fund_id, p.money_account_id,
                    greatest(-l.part, 0), greatest(l.part, 0), 'Float ' || fl.transfer_number);
        END LOOP;
        FOR l IN SELECT pl.fund_id, sum(pl.amount) AS amount FROM payment_lines pl
                 WHERE pl.payment_id = p.id GROUP BY pl.fund_id ORDER BY pl.fund_id LOOP
            v_n := v_n + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, memo)
            VALUES (p.church_id, v_entry, v_n, v_cash, l.fund_id, p.money_account_id, l.amount, 'Float ' || fl.transfer_number);
            v_n := v_n + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, credit, memo)
            VALUES (p.church_id, v_entry, v_n, v_source_cash, l.fund_id, fl.from_money_account_id, l.amount, 'Float ' || fl.transfer_number);
        END LOOP;
    END IF;

    FOR l IN SELECT * FROM payment_lines WHERE payment_id = p.id ORDER BY line_no LOOP
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id, debit, memo)
        VALUES (p.church_id, v_entry, v_n, l.account_id, l.fund_id, l.group_id, l.amount, l.description);
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id,
                                   money_account_id, credit, memo)
        VALUES (p.church_id, v_entry, v_n, v_cash, l.fund_id, l.group_id, p.money_account_id,
                l.amount, l.description);
    END LOOP;
    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry;

    UPDATE payments
       SET status = 'paid', paid_by = current_app_user_id(), paid_at = now(), journal_entry_id = v_entry,
           voucher_number = coalesce(voucher_number, next_document_number('payment', p.payment_date))
     WHERE id = p.id
    RETURNING voucher_number INTO p.voucher_number;

    UPDATE expense_requests SET status = 'paid'
     WHERE id IN (SELECT expense_request_id FROM payment_lines WHERE payment_id = p.id)
       AND status = 'approved';
    RETURN p.voucher_number;
END $$;


-- =============================================================================
-- 4. PAYING FROM A FLOAT
-- =============================================================================
-- What is left of a float that no voucher has paid or is waiting to pay.
-- p_except leaves one voucher out.
CREATE OR REPLACE FUNCTION float_uncommitted(p_float_id uuid, p_except uuid DEFAULT NULL) RETURNS numeric
LANGUAGE sql STABLE AS $$
    SELECT float_outstanding(p_float_id)
         - coalesce((SELECT sum(v.total_amount) FROM payments v
                     WHERE v.float_transfer_id = p_float_id AND v.church_id = current_church_id()
                       AND v.status IN ('draft', 'pending_approval', 'approved')
                       AND v.id IS DISTINCT FROM p_except), 0)
$$;

--   p_lines  [{"expense_request_id": "...", "amount": 45000}, ...]
-- A cash voucher from the float's drawer, with the float named on it. Returns
-- the voucher's id; it waits for someone else with 'payments.approve'.
CREATE OR REPLACE FUNCTION prepare_float_payment(p_float_id uuid, p_lines jsonb,
                                                 p_payee_id uuid DEFAULT NULL, p_description text DEFAULT NULL,
                                                 p_payment_date date DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE f money_transfers; v_id uuid; v_total numeric; v_free numeric;
BEGIN
    PERFORM payments_prepare_permission('expense');
    SELECT * INTO f FROM money_transfers
     WHERE id = p_float_id AND church_id = current_church_id() AND kind = 'float_issue' AND status = 'posted';
    IF f.id IS NULL THEN RAISE EXCEPTION 'Float not found'; END IF;

    v_id := prepare_payment_voucher(f.to_money_account_id, 'cash', p_lines, p_payee_id, p_description, p_payment_date);
    UPDATE payments SET float_transfer_id = f.id WHERE id = v_id RETURNING total_amount INTO v_total;

    v_free := float_uncommitted(f.id, v_id);
    IF v_total > v_free THEN
        RAISE EXCEPTION 'Float % has % left after the vouchers already waiting on it; this voucher is for %',
            f.transfer_number, to_char(v_free, 'FM999,999,999,990.00'), to_char(v_total, 'FM999,999,999,990.00');
    END IF;
    RETURN v_id;
END $$;


-- =============================================================================
-- 5. ASKING TO MOVE MONEY BETWEEN FUNDS
-- =============================================================================
-- What is waiting to leave a fund in one money account: moves asked for, not decided.
CREATE OR REPLACE FUNCTION fund_transfer_waiting_out(p_money_account_id uuid, p_fund_id uuid, p_except uuid DEFAULT NULL)
RETURNS numeric LANGUAGE sql STABLE AS $$
    SELECT coalesce(sum(t.amount), 0) FROM fund_transfers t
     WHERE t.church_id = current_church_id() AND t.money_account_id = p_money_account_id
       AND t.from_fund_id = p_fund_id AND t.status = 'pending_approval' AND t.id IS DISTINCT FROM p_except
$$;

-- Replaces part 12's function (same parameters). New: the checks that used
-- to wait for the approval. The guard asks for 'funds.transfer.request'.
CREATE OR REPLACE FUNCTION request_fund_transfer(
    p_money_account_id uuid, p_from_fund_id uuid, p_to_fund_id uuid, p_amount numeric,
    p_reason text, p_transfer_date date DEFAULT church_today(), p_board_minute text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid; v_account text; v_from text; v_have numeric; v_waiting numeric;
BEGIN
    IF NOT has_permission('funds.transfer.request') THEN
        RAISE EXCEPTION 'You do not have permission to move money between funds';
    END IF;
    IF p_amount IS NULL OR p_amount <= 0 THEN RAISE EXCEPTION 'The amount must be more than zero'; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Say why the money is moved'; END IF;
    IF p_transfer_date > church_today() THEN RAISE EXCEPTION 'A move between funds cannot be dated after today'; END IF;
    IF p_from_fund_id = p_to_fund_id THEN RAISE EXCEPTION 'Choose two different funds'; END IF;
    SELECT name INTO v_account FROM money_accounts
     WHERE id = p_money_account_id AND church_id = current_church_id() AND is_active;
    IF v_account IS NULL THEN RAISE EXCEPTION 'The money account was not found or is no longer in use'; END IF;
    SELECT code INTO v_from FROM funds WHERE id = p_from_fund_id AND church_id = current_church_id() AND is_active;
    IF v_from IS NULL
       OR NOT EXISTS (SELECT 1 FROM funds WHERE id = p_to_fund_id AND church_id = current_church_id() AND is_active) THEN
        RAISE EXCEPTION 'The fund was not found or is no longer in use';
    END IF;

    INSERT INTO fund_transfers (church_id, transfer_date, money_account_id, from_fund_id, to_fund_id,
                                amount, reason, board_minute)
    VALUES (current_church_id(), coalesce(p_transfer_date, church_today()), p_money_account_id, p_from_fund_id, p_to_fund_id,
            p_amount, btrim(p_reason), nullif(btrim(p_board_minute), ''))
    RETURNING id INTO v_id;

    IF NOT overdraft_allowed(current_church_id()) THEN
        SELECT coalesce(sum(balance), 0) INTO v_have FROM v_fund_cash
         WHERE money_account_id = p_money_account_id AND fund_id = p_from_fund_id;
        v_waiting := fund_transfer_waiting_out(p_money_account_id, p_from_fund_id, v_id);
        IF v_have - v_waiting < p_amount THEN
            IF v_waiting > 0 THEN
                RAISE EXCEPTION 'Fund % holds % in % and % is already waiting to be moved, so % cannot be moved',
                    v_from, to_char(v_have, 'FM999,999,999,990.00'), v_account,
                    to_char(v_waiting, 'FM999,999,999,990.00'), to_char(p_amount, 'FM999,999,999,990.00');
            END IF;
            RAISE EXCEPTION 'Fund % holds % in %, less than the % to move',
                v_from, to_char(v_have, 'FM999,999,999,990.00'), v_account, to_char(p_amount, 'FM999,999,999,990.00');
        END IF;
    END IF;

    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (current_church_id(), 'fund_transfer', v_id, 'submitted', btrim(p_reason));
    RETURN v_id;
END $$;

-- Replaces part 12's function. New: a reason is asked for in words the user
-- sees, and the person who asked withdraws instead.
CREATE OR REPLACE FUNCTION reject_fund_transfer(p_transfer_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE t fund_transfers;
BEGIN
    IF NOT has_permission('funds.transfer.approve') THEN
        RAISE EXCEPTION 'You do not have permission to reject moving money between funds';
    END IF;
    SELECT * INTO t FROM fund_transfers WHERE id = p_transfer_id AND church_id = current_church_id() FOR UPDATE;
    IF t.id IS NULL OR t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Only a pending fund transfer can be rejected'; END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Say why the move is refused'; END IF;
    IF t.requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'You asked for this move; withdraw it instead';
    END IF;
    UPDATE fund_transfers SET status = 'rejected', rejection_reason = btrim(p_reason) WHERE id = t.id;
    INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
    VALUES (t.church_id, 'fund_transfer', t.id, 'rejected', btrim(p_reason));
END $$;


-- =============================================================================
-- 6. FLOATS AND FUND MOVES WITH THE NAMES THE SCREENS SHOW
-- =============================================================================
-- Part 12's view with columns added at the end: the account the float came
-- from, its note, who asked and approved, what vouchers not yet paid will
-- take, and what is then left to use.
CREATE OR REPLACE VIEW v_payer_floats WITH (security_invoker = true) AS
WITH spent AS (
    SELECT float_transfer_id, sum(amount_standing) AS paid_out
    FROM v_payment_lines WHERE float_transfer_id IS NOT NULL GROUP BY float_transfer_id
), back AS (
    SELECT float_transfer_id,
           sum(amount) FILTER (WHERE status = 'posted')           AS returned,
           sum(amount) FILTER (WHERE status = 'pending_approval') AS return_pending
    FROM money_transfers WHERE kind = 'float_return' GROUP BY float_transfer_id
), held AS (
    SELECT float_transfer_id, sum(total_amount) AS vouchers_waiting
    FROM payments WHERE float_transfer_id IS NOT NULL AND status IN ('draft', 'pending_approval', 'approved')
    GROUP BY float_transfer_id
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
            ELSE 'overspent' END AS float_status,
       fa.name AS issued_from_money_account, t.description,
       t.requested_by, ru.full_name AS requested_by_name,
       t.approved_by,  au.full_name AS approved_by_name, t.approved_at,
       coalesce(h.vouchers_waiting, 0) AS vouchers_waiting,
       t.amount - coalesce(s.paid_out, 0) - coalesce(b.returned, 0) - coalesce(b.return_pending, 0)
           - coalesce(h.vouchers_waiting, 0) AS free_to_use
FROM money_transfers t
JOIN money_accounts pa ON pa.id = t.to_money_account_id
JOIN money_accounts fa ON fa.id = t.from_money_account_id
LEFT JOIN users u  ON u.id  = pa.custodian_user_id
LEFT JOIN users ru ON ru.id = t.requested_by
LEFT JOIN users au ON au.id = t.approved_by
LEFT JOIN spent s ON s.float_transfer_id = t.id
LEFT JOIN back  b ON b.float_transfer_id = t.id
LEFT JOIN held  h ON h.float_transfer_id = t.id
WHERE t.kind = 'float_issue' AND t.status = 'posted';

-- Part 30's view with two columns added at the end: the float a voucher is paid from
CREATE OR REPLACE VIEW v_payments WITH (security_invoker = true) AS
SELECT p.church_id, p.id, p.voucher_number, p.payment_date, p.kind, p.method, p.cheque_number, p.reference,
       p.total_amount, payment_standing_amount(p.id) AS standing_amount,
       p.period_start, p.period_end, p.description, p.status, p.created_at,
       p.money_account_id, m.name AS account_name, m.kind AS account_kind,
       p.payee_id, y.name AS payee_name,
       p.prepared_by, pu.full_name AS prepared_by_name,
       p.approved_by, au.full_name AS approved_by_name, p.approved_at,
       p.paid_by,     du.full_name AS paid_by_name,     p.paid_at,
       p.void_reason,
       (SELECT string_agg(DISTINCT r.request_number, ', ')
          FROM payment_lines l JOIN expense_requests r ON r.id = l.expense_request_id
         WHERE l.payment_id = p.id) AS request_numbers,
       -- why it came back, while it is back with its preparer
       b.comment AS returned_note, bu.full_name AS returned_by_name, b.acted_at AS returned_at,
       -- the void request that is waiting, if any (one per voucher, part 17)
       q.id AS void_request_id, q.document_type AS void_document_type, q.document_id AS void_document_id,
       q.reason AS void_request_reason, q.requested_by AS void_requested_by, qu.full_name AS void_requested_by_name,
       q.requested_at AS void_requested_at, ql.line_no AS void_line_no, ql.amount AS void_line_amount,
       p.float_transfer_id, fl.transfer_number AS float_number
FROM payments p
JOIN money_accounts m ON m.id = p.money_account_id
LEFT JOIN payees y ON y.id = p.payee_id
LEFT JOIN users pu ON pu.id = p.prepared_by
LEFT JOIN users au ON au.id = p.approved_by
LEFT JOIN users du ON du.id = p.paid_by
LEFT JOIN LATERAL (SELECT a.comment, a.user_id, a.acted_at FROM approval_actions a
                    WHERE a.document_type = 'payment' AND a.document_id = p.id AND a.action = 'returned'
                    ORDER BY a.acted_at DESC, a.id DESC LIMIT 1) b ON p.status = 'draft'
LEFT JOIN users bu ON bu.id = b.user_id
LEFT JOIN void_requests q ON q.payment_id = p.id AND q.status = 'pending'
LEFT JOIN payment_lines ql ON q.document_type = 'payment_line' AND ql.id = q.document_id
LEFT JOIN users qu ON qu.id = q.requested_by
LEFT JOIN money_transfers fl ON fl.id = p.float_transfer_id;

-- Moves between funds with the names the screens show
CREATE VIEW v_fund_transfers WITH (security_invoker = true) AS
SELECT t.church_id, t.id, t.transfer_number, t.transfer_date, t.amount, t.reason, t.board_minute, t.status,
       t.money_account_id, m.name AS account_name,
       t.from_fund_id, ff.code AS from_code, ff.name AS from_name, ff.name_local AS from_name_local,
       t.to_fund_id,   tf.code AS to_code,   tf.name AS to_name,   tf.name_local AS to_name_local,
       t.requested_by, ru.full_name AS requested_by_name, t.requested_at,
       t.approved_by,  au.full_name AS approved_by_name,  t.approved_at,
       t.rejection_reason, d.user_id AS refused_by, du.full_name AS refused_by_name, d.acted_at AS refused_at,
       q.id AS reversal_request_id, q.status AS reversal_status, q.reason AS reversal_reason,
       q.requested_by AS reversal_requested_by, qu.full_name AS reversal_requested_by_name,
       qd.full_name AS reversal_decided_by_name, q.decided_at AS reversal_decided_at
FROM fund_transfers t
JOIN money_accounts m ON m.id = t.money_account_id
JOIN funds ff ON ff.id = t.from_fund_id
JOIN funds tf ON tf.id = t.to_fund_id
LEFT JOIN users ru ON ru.id = t.requested_by
LEFT JOIN users au ON au.id = t.approved_by
LEFT JOIN LATERAL (SELECT a.user_id, a.acted_at FROM approval_actions a
                    WHERE a.document_type = 'fund_transfer' AND a.document_id = t.id AND a.action = 'rejected'
                    ORDER BY a.acted_at DESC, a.id DESC LIMIT 1) d ON t.status = 'rejected'
LEFT JOIN users du ON du.id = d.user_id
-- the latest reversal request that is waiting or was approved
LEFT JOIN LATERAL (SELECT * FROM void_requests v
                    WHERE v.document_type = 'fund_transfer' AND v.document_id = t.id
                      AND v.status IN ('pending', 'approved')
                    ORDER BY v.requested_at DESC LIMIT 1) q ON true
LEFT JOIN users qu ON qu.id = q.requested_by
LEFT JOIN users qd ON qd.id = q.decided_by;


-- =============================================================================
-- 8. GRANTS
-- =============================================================================
GRANT SELECT ON v_payer_floats, v_fund_transfers TO app_user;
REVOKE EXECUTE ON FUNCTION money_account_cash(uuid, boolean), money_account_fund_shares(uuid, numeric, boolean),
    request_float(uuid, uuid, numeric, text, date, text), float_uncommitted(uuid, uuid),
    prepare_float_payment(uuid, jsonb, uuid, text, date), fund_transfer_waiting_out(uuid, uuid, uuid)
    FROM PUBLIC;
GRANT EXECUTE ON FUNCTION money_account_cash(uuid, boolean), money_account_fund_shares(uuid, numeric, boolean),
    request_float(uuid, uuid, numeric, text, date, text), float_uncommitted(uuid, uuid),
    prepare_float_payment(uuid, jsonb, uuid, text, date), fund_transfer_waiting_out(uuid, uuid, uuid)
    TO app_user;
