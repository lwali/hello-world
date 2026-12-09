-- =============================================================================
-- SDA Church Treasury App — Part 5: Expenses, payment vouchers, remittances to
-- the conference, transfers between money accounts, budgets, fixed assets,
-- bank reconciliation, approval trail.
-- Target: PostgreSQL 14+ (tested on 16). Run after 004.
--
-- Flow
--   expense request (department asks) -> approved -> payment voucher prepared ->
--   approved by a second person -> post_payment() posts the journal entry.
--   A remittance to the conference is a payment of kind 'remittance' whose lines
--   debit the "Due to Conference" accounts.
-- =============================================================================

CREATE TYPE request_status_type  AS ENUM ('draft', 'submitted', 'approved', 'rejected', 'paid', 'cancelled');
CREATE TYPE payment_status_type  AS ENUM ('draft', 'pending_approval', 'approved', 'paid', 'voided');
CREATE TYPE payment_kind_type    AS ENUM ('expense', 'remittance', 'advance', 'refund', 'other');
CREATE TYPE transfer_kind_type   AS ENUM ('bank_deposit', 'bank_withdrawal', 'float_issue',
                                          'teller_close', 'internal');
CREATE TYPE money_transfer_status_type AS ENUM ('pending_approval', 'posted', 'rejected', 'cancelled');
CREATE TYPE budget_status_type   AS ENUM ('draft', 'approved', 'superseded');


-- =============================================================================
-- 1. PAYEES (suppliers, members being reimbursed, the conference)
-- =============================================================================
CREATE TABLE payees (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    name             text NOT NULL,
    kind             text NOT NULL DEFAULT 'supplier'
                     CHECK (kind IN ('supplier', 'person', 'organization', 'employee', 'other')),
    person_id        uuid,                       -- when the payee is in people
    organization_id  uuid REFERENCES organizations(id),   -- the conference
    phone            text,
    email            citext,
    tax_number       text,                       -- TIN
    bank_name        text,
    bank_account     text,
    mobile_money_number text,
    is_active        boolean NOT NULL DEFAULT true,
    UNIQUE (church_id, name),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, person_id) REFERENCES people (church_id, id)
);


-- =============================================================================
-- 2. EXPENSE CATEGORIES AND REQUESTS
-- =============================================================================
CREATE TABLE expense_categories (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL REFERENCES churches(id),
    name              text NOT NULL,
    parent_id         uuid,
    account_id        uuid NOT NULL,            -- expense ledger account
    default_fund_id   uuid,
    is_active         boolean NOT NULL DEFAULT true,
    UNIQUE (church_id, name),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, parent_id)       REFERENCES expense_categories (church_id, id),
    FOREIGN KEY (church_id, account_id)      REFERENCES ledger_accounts (church_id, id),
    FOREIGN KEY (church_id, default_fund_id) REFERENCES funds (church_id, id)
);

CREATE TABLE expense_requests (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    request_number   text,
    request_date     date NOT NULL DEFAULT church_today(),
    needed_by        date,
    group_id         uuid,                       -- requesting department
    fund_id          uuid NOT NULL,              -- which fund pays
    payee_id         uuid,
    description      text NOT NULL,
    total_amount     numeric(14,2) NOT NULL CHECK (total_amount > 0),
    status           request_status_type NOT NULL DEFAULT 'draft',
    board_vote_date  date,                       -- when the church board voted it, if needed
    requested_by     uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    decided_by       uuid REFERENCES users(id),
    decided_at       timestamptz,
    decision_note    text,
    created_at       timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (church_id, request_number),
    CHECK (decided_by IS NULL OR decided_by IS DISTINCT FROM requested_by),
    FOREIGN KEY (church_id, group_id) REFERENCES groups (church_id, id),
    FOREIGN KEY (church_id, fund_id)  REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, payee_id) REFERENCES payees (church_id, id)
);
CREATE INDEX expense_requests_status_idx ON expense_requests (church_id, status);

CREATE TABLE expense_request_lines (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL,
    request_id      uuid NOT NULL,
    line_no         smallint NOT NULL,
    category_id     uuid NOT NULL,
    description     text,
    quantity        numeric(12,3) NOT NULL DEFAULT 1 CHECK (quantity > 0),
    unit_amount     numeric(14,2) NOT NULL CHECK (unit_amount >= 0),
    amount          numeric(14,2) GENERATED ALWAYS AS (round(quantity * unit_amount, 2)) STORED,
    UNIQUE (request_id, line_no),
    FOREIGN KEY (church_id, request_id)  REFERENCES expense_requests (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, category_id) REFERENCES expense_categories (church_id, id)
);


-- =============================================================================
-- 3. PAYMENT VOUCHERS (expenses, remittances, advances)
-- =============================================================================
CREATE TABLE payments (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id           uuid NOT NULL REFERENCES churches(id),
    voucher_number      text,
    payment_date        date NOT NULL DEFAULT church_today(),
    kind                payment_kind_type NOT NULL DEFAULT 'expense',
    money_account_id    uuid NOT NULL,               -- paid from
    payee_id            uuid,
    method              payment_method_type NOT NULL DEFAULT 'cash',
    cheque_number       text,
    reference           text,                        -- bank / mobile money ref
    total_amount        numeric(14,2) NOT NULL CHECK (total_amount > 0),
    period_start        date,                        -- remittances: period covered
    period_end          date,
    description         text NOT NULL,
    status              payment_status_type NOT NULL DEFAULT 'draft',
    prepared_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    approved_by         uuid REFERENCES users(id),
    approved_at         timestamptz,
    paid_by             uuid REFERENCES users(id),
    paid_at             timestamptz,
    journal_entry_id    uuid,
    void_reason         text,
    void_entry_id       uuid,
    created_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (church_id, voucher_number),
    CHECK (approved_by IS NULL OR approved_by IS DISTINCT FROM prepared_by),   -- maker-checker
    CHECK (method <> 'cheque' OR cheque_number IS NOT NULL OR status = 'draft'),
    CHECK (kind <> 'remittance' OR (period_start IS NOT NULL AND period_end IS NOT NULL)),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id),
    FOREIGN KEY (church_id, payee_id)         REFERENCES payees (church_id, id),
    FOREIGN KEY (church_id, journal_entry_id) REFERENCES journal_entries (church_id, id),
    FOREIGN KEY (church_id, void_entry_id)    REFERENCES journal_entries (church_id, id)
);
CREATE INDEX payments_date_idx ON payments (church_id, payment_date);

CREATE TABLE payment_lines (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL,
    payment_id         uuid NOT NULL,
    line_no            smallint NOT NULL,
    account_id         uuid NOT NULL,          -- expense, or Due-to-Conference for remittances
    fund_id            uuid NOT NULL,
    group_id           uuid,
    expense_request_id uuid,
    amount             numeric(14,2) NOT NULL CHECK (amount > 0),
    description        text,
    UNIQUE (payment_id, line_no),
    FOREIGN KEY (church_id, payment_id)         REFERENCES payments (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, account_id)         REFERENCES ledger_accounts (church_id, id),
    FOREIGN KEY (church_id, fund_id)            REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, group_id)           REFERENCES groups (church_id, id),
    FOREIGN KEY (church_id, expense_request_id) REFERENCES expense_requests (church_id, id)
);
CREATE INDEX payment_lines_request_idx ON payment_lines (church_id, expense_request_id);

-- Replaced in part 15 (015_...sql): preparing, approving and paying need their permissions
CREATE OR REPLACE FUNCTION payments_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_open text[] := ARRAY['status', 'void_reason', 'void_entry_id'];
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status NOT IN ('draft', 'pending_approval') THEN
            RAISE EXCEPTION 'Only a draft payment can be deleted';
        END IF;
        RETURN OLD;
    END IF;
    IF OLD.status IN ('paid', 'voided') AND (to_jsonb(NEW) - v_open) <> (to_jsonb(OLD) - v_open) THEN
        RAISE EXCEPTION 'Payment % is paid and cannot be changed; void it instead', OLD.voucher_number;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payments_guard BEFORE UPDATE OR DELETE ON payments
    FOR EACH ROW EXECUTE FUNCTION payments_guard();

CREATE OR REPLACE FUNCTION payment_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM payments p
               WHERE p.id = CASE WHEN TG_OP = 'DELETE' THEN OLD.payment_id ELSE NEW.payment_id END
                 AND p.status IN ('approved', 'paid', 'voided')) THEN
        RAISE EXCEPTION 'Lines of an approved payment cannot be changed';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_payment_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON payment_lines
    FOR EACH ROW EXECUTE FUNCTION payment_lines_guard();

CREATE OR REPLACE FUNCTION approve_payment(p_payment_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_sum numeric(14,2); p payments;
BEGIN
    SELECT * INTO p FROM payments WHERE id = p_payment_id FOR UPDATE;
    IF p.status NOT IN ('draft', 'pending_approval') THEN RAISE EXCEPTION 'Payment is already %', p.status; END IF;
    IF p.prepared_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'A payment must be approved by someone other than the person who prepared it';
    END IF;
    SELECT coalesce(sum(amount), 0) INTO v_sum FROM payment_lines WHERE payment_id = p.id;
    IF v_sum <> p.total_amount THEN
        RAISE EXCEPTION 'Payment lines (%) do not match the total (%)', v_sum, p.total_amount;
    END IF;
    UPDATE payments SET status = 'approved', approved_by = current_app_user_id(), approved_at = now()
     WHERE id = p.id;
END $$;

-- Post an approved payment: Dr each line, Cr the money account (per fund).
CREATE OR REPLACE FUNCTION post_payment(p_payment_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE p payments; v_cash uuid; v_entry uuid; v_n int := 0; l record;
BEGIN
    SELECT * INTO p FROM payments WHERE id = p_payment_id FOR UPDATE;
    IF p.status <> 'approved' THEN RAISE EXCEPTION 'Payment must be approved before it is paid'; END IF;
    SELECT ledger_account_id INTO v_cash FROM money_accounts WHERE id = p.money_account_id;

    -- Fund accounting: each fund can only spend the cash it holds in this account
    -- (stops tithe from paying the electricity bill). Church setting
    -- 'payments.allow_overdraft' = true switches this off. A payment from a
    -- payer float (part 12) skips it: one float is spent across departments,
    -- and is limited by what the float has left and by each fund's balance.
    IF NOT (church_setting(p.church_id, 'payments.allow_overdraft', 'false'))::text::boolean
       AND (to_jsonb(p) ->> 'float_transfer_id') IS NULL THEN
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

-- Replaced in part 12 (012_...sql) so it voids only lines not already voided
-- one by one (void_payment_line). Change it there.
CREATE OR REPLACE FUNCTION void_payment(p_payment_id uuid, p_reason text) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE p payments; v_rev uuid;
BEGIN
    SELECT * INTO p FROM payments WHERE id = p_payment_id FOR UPDATE;
    IF p.status <> 'paid' THEN RAISE EXCEPTION 'Only a paid voucher can be voided'; END IF;
    v_rev := reverse_journal_entry(p.journal_entry_id, p_reason, church_today(p.church_id), 'payment_void');
    UPDATE payments SET status = 'voided', void_reason = p_reason, void_entry_id = v_rev WHERE id = p.id;
    RETURN v_rev;
END $$;


-- =============================================================================
-- 4. APPROVAL TRAIL / COMMENTS on any document (replaces tbl_paymentcomment)
-- =============================================================================
CREATE TABLE approval_actions (
    id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    church_id       uuid NOT NULL REFERENCES churches(id),
    document_type   text NOT NULL CHECK (document_type IN
                    ('expense_request', 'payment', 'money_transfer', 'receipt', 'budget', 'journal_entry')),
    document_id     uuid NOT NULL,
    action          text NOT NULL CHECK (action IN
                    ('submitted', 'approved', 'rejected', 'returned', 'commented', 'paid', 'voided')),
    comment         text,
    user_id         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    acted_at        timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX approval_actions_doc_idx ON approval_actions (church_id, document_type, document_id);


-- =============================================================================
-- 5. MONEY TRANSFERS (bank deposits, teller close-out to safe, float issue)
-- =============================================================================
CREATE TABLE money_transfers (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL REFERENCES churches(id),
    transfer_number      text,
    transfer_date        date NOT NULL DEFAULT church_today(),
    kind                 transfer_kind_type NOT NULL,
    from_money_account_id uuid NOT NULL,
    to_money_account_id   uuid NOT NULL,
    amount               numeric(14,2) NOT NULL CHECK (amount > 0),
    reference            text,                  -- deposit slip number
    description          text,
    status               money_transfer_status_type NOT NULL DEFAULT 'pending_approval',
    requested_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    approved_by          uuid REFERENCES users(id),
    approved_at          timestamptz,
    journal_entry_id     uuid,
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (church_id, transfer_number),
    CHECK (from_money_account_id <> to_money_account_id),
    CHECK (approved_by IS NULL OR approved_by IS DISTINCT FROM requested_by),
    FOREIGN KEY (church_id, from_money_account_id) REFERENCES money_accounts (church_id, id),
    FOREIGN KEY (church_id, to_money_account_id)   REFERENCES money_accounts (church_id, id),
    FOREIGN KEY (church_id, journal_entry_id)      REFERENCES journal_entries (church_id, id)
);

ALTER TABLE collection_batches
    ADD CONSTRAINT collection_batches_deposit_fk
    FOREIGN KEY (church_id, deposit_transfer_id) REFERENCES money_transfers (church_id, id);

-- Approve and post a transfer. Money keeps its fund: the transfer moves each
-- fund's share in proportion to what the source account holds per fund.
-- A fund can be below zero in one drawer (a payer float spent on a department
-- beyond its share, part 12); its share is then negative and moves the other
-- way, so returning a whole float leaves every fund at zero in that drawer.
CREATE OR REPLACE FUNCTION approve_money_transfer(p_transfer_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE
    t money_transfers; v_from uuid; v_to uuid; v_entry uuid; v_total numeric; v_left numeric(14,2);
    v_part numeric(14,2); v_n int := 0; f record; v_cnt int; v_i int := 0;
BEGIN
    SELECT * INTO t FROM money_transfers WHERE id = p_transfer_id FOR UPDATE;
    IF t.status <> 'pending_approval' THEN RAISE EXCEPTION 'Transfer is already %', t.status; END IF;
    IF t.requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'A transfer must be approved by someone other than the requester';
    END IF;
    SELECT ledger_account_id INTO v_from FROM money_accounts WHERE id = t.from_money_account_id;
    SELECT ledger_account_id INTO v_to   FROM money_accounts WHERE id = t.to_money_account_id;

    SELECT coalesce(sum(balance), 0), count(*) FILTER (WHERE balance <> 0) INTO v_total, v_cnt
    FROM v_fund_cash WHERE money_account_id = t.from_money_account_id;
    IF v_total < t.amount THEN
        RAISE EXCEPTION 'Source account holds % but the transfer is %', v_total, t.amount;
    END IF;

    INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description)
    VALUES (t.church_id, t.transfer_date, 'transfer', t.id, coalesce(t.description, t.kind::text))
    RETURNING id INTO v_entry;

    v_left := t.amount;
    FOR f IN SELECT fund_id, balance FROM v_fund_cash
             WHERE money_account_id = t.from_money_account_id AND balance <> 0
             ORDER BY balance, fund_id
    LOOP
        v_i := v_i + 1;
        v_part := CASE WHEN v_i = v_cnt THEN v_left ELSE round(t.amount * f.balance / v_total, 2) END;
        v_left := v_left - v_part;
        CONTINUE WHEN v_part = 0;
        -- a positive share moves from -> to; a negative one moves to -> from
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
        VALUES (t.church_id, v_entry, v_n, v_to, f.fund_id, t.to_money_account_id,
                greatest(v_part, 0), greatest(-v_part, 0));
        v_n := v_n + 1;
        INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
        VALUES (t.church_id, v_entry, v_n, v_from, f.fund_id, t.from_money_account_id,
                greatest(-v_part, 0), greatest(v_part, 0));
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
-- 6. BUDGETS (annual, per account / fund / department; optional monthly phasing)
-- =============================================================================
CREATE TABLE budgets (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    fiscal_year_id   uuid NOT NULL,
    name             text NOT NULL,              -- 'Church budget 2027', 'Youth 2027'
    version          smallint NOT NULL DEFAULT 1,
    status           budget_status_type NOT NULL DEFAULT 'draft',
    board_vote_date  date,
    business_vote_date date,
    approved_by      uuid REFERENCES users(id),
    approved_at      timestamptz,
    notes            text,
    UNIQUE (church_id, fiscal_year_id, name, version),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, fiscal_year_id) REFERENCES fiscal_years (church_id, id)
);

CREATE TABLE budget_lines (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id     uuid NOT NULL,
    budget_id     uuid NOT NULL,
    account_id    uuid NOT NULL,               -- income or expense account
    fund_id       uuid NOT NULL,
    group_id      uuid,                        -- department
    amount        numeric(14,2) NOT NULL CHECK (amount >= 0),
    notes         text,
    UNIQUE (church_id, id),
    UNIQUE NULLS NOT DISTINCT (budget_id, account_id, fund_id, group_id),
    FOREIGN KEY (church_id, budget_id)  REFERENCES budgets (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, account_id) REFERENCES ledger_accounts (church_id, id),
    FOREIGN KEY (church_id, fund_id)    REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, group_id)   REFERENCES groups (church_id, id)
);

CREATE TABLE budget_line_periods (
    church_id       uuid NOT NULL,
    budget_line_id  uuid NOT NULL,
    period_no       smallint NOT NULL CHECK (period_no BETWEEN 1 AND 13),
    amount          numeric(14,2) NOT NULL CHECK (amount >= 0),
    PRIMARY KEY (church_id, budget_line_id, period_no),
    FOREIGN KEY (church_id, budget_line_id) REFERENCES budget_lines (church_id, id) ON DELETE CASCADE
);

-- Approved budget vs actual postings in the same fiscal year
-- Replaced in part 21 (021_...sql): leaves the year-end entry out
CREATE VIEW v_budget_vs_actual WITH (security_invoker = true) AS
SELECT b.church_id, b.id AS budget_id, b.name AS budget_name, fy.name AS fiscal_year,
       bl.account_id, a.code AS account_code, a.name AS account_name, a.account_type,
       bl.fund_id, bl.group_id, bl.amount AS budgeted,
       coalesce((SELECT sum(v.amount) FROM v_ledger v
                 WHERE v.church_id = bl.church_id AND v.account_id = bl.account_id
                   AND v.fund_id = bl.fund_id
                   AND v.group_id IS NOT DISTINCT FROM bl.group_id
                   AND v.entry_date BETWEEN fy.start_date AND fy.end_date), 0) AS actual
FROM budgets b
JOIN fiscal_years fy   ON fy.id = b.fiscal_year_id
JOIN budget_lines bl   ON bl.budget_id = b.id
JOIN ledger_accounts a ON a.id = bl.account_id
WHERE b.status = 'approved';

-- What is owed to the conference right now, per fund
CREATE VIEW v_remittance_due WITH (security_invoker = true) AS
SELECT f.church_id, f.id AS fund_id, f.code, f.name, f.remit_to_org_id,
       coalesce(sum(v.amount), 0) AS amount_due
FROM funds f
LEFT JOIN v_ledger v ON v.fund_id = f.id AND v.account_type = 'liability'
WHERE f.fund_class = 'conference'
GROUP BY f.church_id, f.id, f.code, f.name, f.remit_to_org_id;


-- =============================================================================
-- 7. FIXED ASSET REGISTER (replaces tbl_asset / tbl_assetcategory)
-- =============================================================================
CREATE TABLE asset_categories (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id           uuid NOT NULL REFERENCES churches(id),
    name                text NOT NULL,          -- 'Musical instruments', 'Furniture', 'Electronics'
    useful_life_months  int,
    UNIQUE (church_id, name),
    UNIQUE (church_id, id)
);

CREATE TABLE fixed_assets (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL REFERENCES churches(id),
    tag_number           text,
    name                 text NOT NULL,
    category_id          uuid,
    model                text,
    serial_number        text,
    description          text,
    location             text,                   -- building / room
    group_id             uuid,                   -- department using it
    custodian_person_id  uuid,
    supplier             text,
    acquired_date        date,
    cost                 numeric(14,2),
    fund_id              uuid,                   -- which fund paid
    payment_id           uuid,                   -- voucher that bought it
    useful_life_months   int,
    warranty_expires     date,
    status               text NOT NULL DEFAULT 'in_use'
                         CHECK (status IN ('in_use', 'in_repair', 'lost', 'disposed')),
    disposed_date        date,
    disposal_value       numeric(14,2),
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, tag_number),
    FOREIGN KEY (church_id, category_id)         REFERENCES asset_categories (church_id, id),
    FOREIGN KEY (church_id, group_id)            REFERENCES groups (church_id, id),
    FOREIGN KEY (church_id, custodian_person_id) REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, fund_id)             REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, payment_id)          REFERENCES payments (church_id, id)
);


-- =============================================================================
-- 8. BANK / MOBILE MONEY STATEMENT LINES for reconciliation
-- =============================================================================
CREATE TABLE statement_lines (
    id                    uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id             uuid NOT NULL,
    money_account_id      uuid NOT NULL,
    statement_date        date NOT NULL,
    description           text,
    reference             text,                       -- slip number / transaction code as the statement shows it
    -- compared the same way as receipts.payment_reference_key
    reference_key         text GENERATED ALWAYS AS
                          (nullif(upper(regexp_replace(reference, '[^A-Za-z0-9]', '', 'g')), '')) STORED,
    amount                numeric(14,2) NOT NULL,     -- + money in, - money out
    import_batch          text,                       -- file name / upload id
    matched_entry_id      uuid,
    reconciled_by         uuid REFERENCES users(id),
    reconciled_at         timestamptz,
    UNIQUE (church_id, money_account_id, statement_date, reference, amount),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id),
    FOREIGN KEY (church_id, matched_entry_id) REFERENCES journal_entries (church_id, id)
);
CREATE INDEX statement_lines_reference_idx ON statement_lines (church_id, money_account_id, reference_key)
    WHERE reference_key IS NOT NULL;


-- =============================================================================
-- 9. DEFAULT EXPENSE CATEGORIES (run after seed_ledger_defaults)
-- =============================================================================
CREATE OR REPLACE FUNCTION seed_expense_defaults(p_church_id uuid) RETURNS void
LANGUAGE sql AS $$
    INSERT INTO expense_categories (church_id, name, account_id, default_fund_id)
    SELECT p_church_id, x.name, a.id, f.id
    FROM (VALUES
        ('Electricity and water',  '5100'),
        ('Repairs and maintenance','5200'),
        ('Evangelism campaigns',   '5300'),
        ('Department programmes',  '5400'),
        ('Welfare and relief',     '5500'),
        ('Stationery and printing','5600'),
        ('Bank charges',           '5700'),
        ('Transport',              '5800'),
        ('Other',                  '5900')
    ) AS x(name, code)
    JOIN ledger_accounts a ON a.church_id = p_church_id AND a.code = x.code
    JOIN funds f           ON f.church_id = p_church_id AND f.code = 'LOCAL'
    ON CONFLICT DO NOTHING;
$$;


-- =============================================================================
-- 10. RLS, audit, grants
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY[
        'payees', 'expense_categories', 'expense_requests', 'expense_request_lines',
        'payments', 'payment_lines', 'approval_actions', 'money_transfers',
        'budgets', 'budget_lines', 'budget_line_periods',
        'asset_categories', 'fixed_assets', 'statement_lines'
    ] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;

SELECT enable_audit('payees', 'expense_categories', 'expense_requests', 'expense_request_lines',
                    'payments', 'payment_lines', 'money_transfers', 'budgets', 'budget_lines',
                    'fixed_assets', 'statement_lines');

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO app_user;
REVOKE INSERT, UPDATE, DELETE ON organizations, permissions FROM app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON audit_log FROM app_user;
REVOKE UPDATE, DELETE ON approval_actions FROM app_user;   -- append-only trail
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO app_user;
