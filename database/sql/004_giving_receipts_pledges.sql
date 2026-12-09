-- =============================================================================
-- SDA Church Treasury App — Part 4: Giving (tithes and offerings), receipts,
-- collection batches, split rules, pledges.
-- Target: PostgreSQL 14+ (tested on 16). Run after 003.
--
-- Flow
--   1. A receiver opens a collection batch for a service (or records a single
--      receipt during the week, e.g. a mobile money payment).
--   2. Each giver gets one receipt with one line per giving category
--      (the old system packed this into a "::3_580::4_420" string).
--   3. post_receipt() numbers the receipt, splits each line across funds using
--      the category's allocation rules (e.g. combined offering 58% conference /
--      42% local), and posts one balanced journal entry.
--   4. Voiding is two-step (request, then approve by a different user) and
--      posts a reversing entry. Nothing is deleted.
--   5. Each receipt is reported on a Sabbath (report_date, see part 3, 4b):
--      the coming Sabbath by default, never a closed one. The treasurer closes
--      each Sabbath's report with close_sabbath(); see section 6.
-- =============================================================================

CREATE TYPE giving_kind_type   AS ENUM ('tithe', 'offering', 'donation', 'pledge_payment', 'other');
CREATE TYPE payment_method_type AS ENUM ('cash', 'cheque', 'bank_transfer', 'mobile_money', 'card', 'other');
CREATE TYPE payer_type          AS ENUM ('person', 'household', 'group', 'anonymous', 'external');
CREATE TYPE receipt_status_type AS ENUM ('draft', 'issued', 'void_requested', 'voided');
CREATE TYPE batch_status_type   AS ENUM ('open', 'counted', 'posted', 'deposited');


-- =============================================================================
-- 1. GIVING CATEGORIES AND THEIR SPLIT RULES
-- =============================================================================
CREATE TABLE giving_categories (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    code             text NOT NULL,            -- 'TITHE', 'COMBINED', 'CAMP'
    name             text NOT NULL,            -- 'Tithe'
    name_local       text,                     -- 'Zaka'
    kind             giving_kind_type NOT NULL,
    group_id         uuid,                     -- department that owns it, e.g. Sabbath School
    requires_giver   boolean NOT NULL DEFAULT false,   -- tithe should name a giver
    sort_order       int NOT NULL DEFAULT 0,
    is_active        boolean NOT NULL DEFAULT true,
    UNIQUE (church_id, code),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, group_id) REFERENCES groups (church_id, id)
);

-- How a category's money is split across funds and ledger accounts.
-- Percentages for one category and date must add up to 100 (checked at commit).
CREATE TABLE giving_category_allocations (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL,
    category_id      uuid NOT NULL,
    fund_id          uuid NOT NULL,
    account_id       uuid NOT NULL,            -- liability (conference) or income (local)
    percentage       numeric(7,4) NOT NULL CHECK (percentage > 0 AND percentage <= 100),
    effective_from   date NOT NULL DEFAULT '2000-01-01',
    effective_to     date,
    sort_order       int NOT NULL DEFAULT 0,
    CHECK (effective_to IS NULL OR effective_to >= effective_from),
    FOREIGN KEY (church_id, category_id) REFERENCES giving_categories (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, fund_id)     REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, account_id)  REFERENCES ledger_accounts (church_id, id)
);
CREATE INDEX giving_category_allocations_cat_idx
    ON giving_category_allocations (church_id, category_id, effective_from);

CREATE OR REPLACE FUNCTION allocations_sum_100() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE r record;
BEGIN
    -- check each distinct start date in force for this category
    FOR r IN
        SELECT d.dt, sum(a.percentage) AS total
        FROM (SELECT DISTINCT effective_from AS dt FROM giving_category_allocations
              WHERE category_id = NEW.category_id) d
        JOIN giving_category_allocations a
          ON a.category_id = NEW.category_id
         AND d.dt >= a.effective_from AND (a.effective_to IS NULL OR d.dt <= a.effective_to)
        GROUP BY d.dt
    LOOP
        IF r.total <> 100 THEN
            RAISE EXCEPTION 'Allocations for category % add up to % %% on %, not 100 %%',
                NEW.category_id, r.total, r.dt;
        END IF;
    END LOOP;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER trg_allocations_sum_100
    AFTER INSERT OR UPDATE ON giving_category_allocations
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION allocations_sum_100();


-- =============================================================================
-- 2. COLLECTION BATCHES (one service's collection, or one teller's day)
-- Two counters sign off; the counted total must match the receipts.
-- =============================================================================
CREATE TABLE collection_batches (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL REFERENCES churches(id),
    batch_number       text,
    batch_date         date NOT NULL DEFAULT church_today(),
    label              text,                       -- 'Sabbath divine service'
    money_account_id   uuid NOT NULL,              -- drawer / safe holding the cash
    status             batch_status_type NOT NULL DEFAULT 'open',
    counted_total      numeric(14,2),
    denominations      jsonb,                      -- {"10000": 12, "5000": 3, ...}
    counted_by_1       uuid REFERENCES users(id),
    counted_by_2       uuid REFERENCES users(id),
    counted_at         timestamptz,
    deposit_transfer_id uuid,                      -- set when banked (part 5)
    notes              text,
    created_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at         timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    UNIQUE (church_id, batch_number),
    CHECK (counted_by_1 IS NULL OR counted_by_2 IS NULL OR counted_by_1 <> counted_by_2),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id)
);
CREATE INDEX collection_batches_date_idx ON collection_batches (church_id, batch_date);


-- =============================================================================
-- 3. RECEIPTS
-- =============================================================================
CREATE TABLE receipts (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL REFERENCES churches(id),
    receipt_number       text,                     -- set by post_receipt
    receipt_date         date NOT NULL DEFAULT church_today(),   -- when the money was received
    -- The Sabbath this receipt is reported on (always a Saturday). Leave it
    -- empty: post_receipt sets the coming Sabbath that is still open. A
    -- different, open Sabbath (e.g. a Monday bank deposit of last Sabbath's
    -- offering) needs 'receipts.report_date' (Treasurer only) and report_date_reason.
    report_date          date,
    report_date_reason   text,
    report_date_set_by   uuid REFERENCES users(id),   -- who chose a non-default Sabbath
    batch_id             uuid,
    money_account_id     uuid NOT NULL,            -- where the money went in
    payer_type           payer_type NOT NULL,
    person_id            uuid,                     -- giver (member, child, visitor)
    household_id         uuid,                     -- family giving together
    group_id             uuid,                     -- a department / group giving
    payer_name           text,                     -- external or anonymous label
    payment_method       payment_method_type NOT NULL DEFAULT 'cash',
    -- Reconciliation reference: for every mode other than cash, the number that
    -- the bank or mobile money statement will show for this money (bank deposit
    -- slip number, transfer reference, M-Pesa / Tigo Pesa transaction code,
    -- cheque number). Required before the receipt is issued; matched against
    -- statement_lines.reference later (part 8, v_reference_reconciliation).
    payment_reference    text,
    payment_reference_date date,                   -- date on the slip / SMS, if it differs from receipt_date
    -- the reference as it is compared: upper case, letters and digits only,
    -- so 'qk 12-345' and 'QK12345' are the same reference
    payment_reference_key text GENERATED ALWAYS AS
                         (nullif(upper(regexp_replace(payment_reference, '[^A-Za-z0-9]', '', 'g')), '')) STORED,
    total_amount         numeric(14,2) NOT NULL CHECK (total_amount > 0),
    status               receipt_status_type NOT NULL DEFAULT 'draft',
    journal_entry_id     uuid,
    notes                text,
    created_by           uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at           timestamptz NOT NULL DEFAULT now(),
    issued_by            uuid REFERENCES users(id),
    issued_at            timestamptz,
    void_reason          text,
    void_requested_by    uuid REFERENCES users(id),
    void_requested_at    timestamptz,
    voided_by            uuid REFERENCES users(id),
    voided_at            timestamptz,
    void_entry_id        uuid,
    UNIQUE (church_id, id),
    UNIQUE (church_id, receipt_number),
    CHECK (payer_type <> 'person'    OR person_id    IS NOT NULL),
    CHECK (payer_type <> 'household' OR household_id IS NOT NULL),
    CHECK (payer_type <> 'group'     OR group_id     IS NOT NULL),
    CHECK (payer_type <> 'external'  OR payer_name   IS NOT NULL),
    CONSTRAINT receipts_report_date_sabbath CHECK (extract(isodow FROM report_date) = 6),
    CONSTRAINT receipts_report_date_set     CHECK (status = 'draft' OR report_date IS NOT NULL),
    -- non-cash needs a real reference (not blank, not just punctuation) once issued
    CONSTRAINT receipts_reference_required
        CHECK (payment_method = 'cash' OR payment_reference_key IS NOT NULL OR status = 'draft'),
    FOREIGN KEY (church_id, batch_id)         REFERENCES collection_batches (church_id, id),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id),
    FOREIGN KEY (church_id, person_id)        REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, household_id)     REFERENCES households (church_id, id),
    FOREIGN KEY (church_id, group_id)         REFERENCES groups (church_id, id),
    FOREIGN KEY (church_id, journal_entry_id) REFERENCES journal_entries (church_id, id),
    FOREIGN KEY (church_id, void_entry_id)    REFERENCES journal_entries (church_id, id)
);
CREATE INDEX receipts_person_idx ON receipts (church_id, person_id, receipt_date) WHERE person_id IS NOT NULL;
CREATE INDEX receipts_household_idx ON receipts (church_id, household_id) WHERE household_id IS NOT NULL;
CREATE INDEX receipts_date_idx ON receipts (church_id, receipt_date);
CREATE INDEX receipts_report_date_idx ON receipts (church_id, report_date);
CREATE INDEX receipts_batch_idx ON receipts (church_id, batch_id);
-- the same mobile money / bank reference cannot be receipted twice
-- (compared without spaces, dashes or case)
CREATE UNIQUE INDEX receipts_reference_uq ON receipts (church_id, payment_method, payment_reference_key)
    WHERE payment_reference_key IS NOT NULL AND status <> 'voided';

CREATE TABLE receipt_lines (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id     uuid NOT NULL,
    receipt_id    uuid NOT NULL,
    line_no       smallint NOT NULL,
    category_id   uuid NOT NULL,
    amount        numeric(14,2) NOT NULL CHECK (amount > 0),
    pledge_id     uuid,                      -- FK added below
    group_id      uuid,                      -- designate to a department
    memo          text,
    UNIQUE (church_id, id),
    UNIQUE (receipt_id, line_no),
    FOREIGN KEY (church_id, receipt_id)  REFERENCES receipts (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, category_id) REFERENCES giving_categories (church_id, id),
    FOREIGN KEY (church_id, group_id)    REFERENCES groups (church_id, id)
);
CREATE INDEX receipt_lines_category_idx ON receipt_lines (church_id, category_id);

-- Issued receipts are frozen: only the void workflow columns may change, and
-- the report date when the treasurer moves the receipt (section 6c).
-- Replaced in part 15 (015_...sql): status changes need their permission, whoever makes them
CREATE OR REPLACE FUNCTION receipts_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    -- (payment_reference_key is generated: it is NULL in NEW inside a BEFORE
    --  trigger, and it follows payment_reference, which stays frozen)
    v_frozen text[] := ARRAY['void_reason', 'void_requested_by', 'void_requested_at',
                             'voided_by', 'voided_at', 'void_entry_id', 'status', 'notes',
                             'payment_reference_key'];
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'draft' THEN RAISE EXCEPTION 'Only a draft receipt can be deleted'; END IF;
        RETURN OLD;
    END IF;
    IF OLD.status <> 'draft'
       AND (to_jsonb(NEW) - v_frozen - ARRAY['report_date', 'report_date_reason', 'report_date_set_by'])
           <> (to_jsonb(OLD) - v_frozen - ARRAY['report_date', 'report_date_reason', 'report_date_set_by']) THEN
        RAISE EXCEPTION 'Receipt % is issued and cannot be changed; void it instead', OLD.receipt_number;
    END IF;
    IF OLD.status <> 'draft' AND (NEW.report_date, NEW.report_date_reason, NEW.report_date_set_by)
                                 IS DISTINCT FROM (OLD.report_date, OLD.report_date_reason, OLD.report_date_set_by) THEN
        IF OLD.status NOT IN ('issued', 'void_requested') THEN
            RAISE EXCEPTION 'Receipt % is voided; its report date cannot be changed', OLD.receipt_number;
        END IF;
        PERFORM check_report_date_move(OLD.id, OLD.report_date, NEW.report_date);
    END IF;
    IF OLD.status = 'voided' AND NEW.status <> 'voided' THEN
        RAISE EXCEPTION 'A voided receipt cannot be reinstated';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_receipts_guard BEFORE UPDATE OR DELETE ON receipts
    FOR EACH ROW EXECUTE FUNCTION receipts_guard();

CREATE OR REPLACE FUNCTION receipt_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM receipts r
               WHERE r.id = CASE WHEN TG_OP = 'DELETE' THEN OLD.receipt_id ELSE NEW.receipt_id END
                 AND r.status <> 'draft') THEN
        RAISE EXCEPTION 'Lines of an issued receipt cannot be changed';
    END IF;
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
END $$;
CREATE TRIGGER trg_receipt_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON receipt_lines
    FOR EACH ROW EXECUTE FUNCTION receipt_lines_guard();


-- =============================================================================
-- 4. PLEDGES (building campaigns, special projects, Ingathering targets)
-- =============================================================================
CREATE TABLE pledge_campaigns (
    id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id      uuid NOT NULL REFERENCES churches(id),
    name           text NOT NULL,
    category_id    uuid NOT NULL,          -- what pledge payments are recorded as
    goal_amount    numeric(14,2),
    start_date     date NOT NULL,
    end_date       date,
    is_active      boolean NOT NULL DEFAULT true,
    UNIQUE (church_id, name),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, category_id) REFERENCES giving_categories (church_id, id)
);

CREATE TABLE pledges (
    id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id      uuid NOT NULL,
    campaign_id    uuid NOT NULL,
    person_id      uuid,
    household_id   uuid,
    group_id       uuid,
    amount         numeric(14,2) NOT NULL CHECK (amount > 0),
    frequency      text NOT NULL DEFAULT 'once'
                   CHECK (frequency IN ('once', 'weekly', 'monthly', 'quarterly', 'yearly')),
    pledge_date    date NOT NULL DEFAULT church_today(),
    due_date       date,
    status         text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'fulfilled', 'cancelled')),
    notes          text,
    UNIQUE (church_id, id),
    CHECK (num_nonnulls(person_id, household_id, group_id) = 1),
    FOREIGN KEY (church_id, campaign_id)  REFERENCES pledge_campaigns (church_id, id),
    FOREIGN KEY (church_id, person_id)    REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, household_id) REFERENCES households (church_id, id),
    FOREIGN KEY (church_id, group_id)     REFERENCES groups (church_id, id)
);

ALTER TABLE receipt_lines
    ADD CONSTRAINT receipt_lines_pledge_fk FOREIGN KEY (church_id, pledge_id) REFERENCES pledges (church_id, id);


-- =============================================================================
-- 5. POSTING AND VOIDING
-- =============================================================================
CREATE OR REPLACE FUNCTION post_receipt(p_receipt_id uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE
    r        receipts;
    v_cash   uuid;
    v_sum    numeric(14,2);
    v_entry  uuid;
    v_line   int := 0;
    l        record;
    a        record;
    v_left   numeric(14,2);
    v_part   numeric(14,2);
    v_n      int;
    v_i      int;
    v_report date;
    v_moved  boolean := false;
BEGIN
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Receipt % not found', p_receipt_id; END IF;
    IF r.status <> 'draft' THEN RAISE EXCEPTION 'Receipt is already %', r.status; END IF;

    SELECT coalesce(sum(amount), 0) INTO v_sum FROM receipt_lines WHERE receipt_id = r.id;
    IF v_sum <> r.total_amount THEN
        RAISE EXCEPTION 'Receipt lines (%) do not match the total (%)', v_sum, r.total_amount;
    END IF;
    IF EXISTS (SELECT 1 FROM receipt_lines rl JOIN giving_categories c ON c.id = rl.category_id
               WHERE rl.receipt_id = r.id AND c.requires_giver AND r.payer_type = 'anonymous') THEN
        RAISE EXCEPTION 'This receipt has a category (e.g. tithe) that must name the giver';
    END IF;
    IF EXISTS (SELECT 1 FROM collection_batches b WHERE b.id = r.batch_id AND b.status <> 'open') THEN
        RAISE EXCEPTION 'The collection batch is already closed';
    END IF;

    -- The Sabbath it is reported on: the coming open Sabbath, unless someone
    -- allowed to chose another open one and said why.
    v_report := default_report_date(r.church_id, r.receipt_date);
    IF r.report_date IS NOT NULL AND r.report_date <> v_report THEN
        IF NOT has_permission('receipts.report_date') THEN
            RAISE EXCEPTION 'Only the treasurer can report a receipt on a Sabbath other than %', v_report;
        END IF;
        IF nullif(btrim(r.report_date_reason), '') IS NULL THEN
            RAISE EXCEPTION 'Give a reason for reporting this receipt on Sabbath % instead of %', r.report_date, v_report;
        END IF;
        IF sabbath_is_closed(r.church_id, r.report_date) THEN
            RAISE EXCEPTION 'The report for Sabbath % is closed', r.report_date;
        END IF;
        v_report := r.report_date;
        v_moved  := true;
    END IF;

    SELECT ledger_account_id INTO v_cash FROM money_accounts WHERE id = r.money_account_id;

    INSERT INTO journal_entries (church_id, entry_date, report_date, source_type, source_id, description)
    VALUES (r.church_id, r.receipt_date, v_report, 'receipt', r.id,
            'Receipt ' || coalesce(r.payer_name, ''))
    RETURNING id INTO v_entry;

    FOR l IN SELECT * FROM receipt_lines WHERE receipt_id = r.id ORDER BY line_no LOOP
        v_left := l.amount;
        SELECT count(*) INTO v_n FROM giving_category_allocations
        WHERE category_id = l.category_id AND r.receipt_date >= effective_from
          AND (effective_to IS NULL OR r.receipt_date <= effective_to);
        IF v_n = 0 THEN
            RAISE EXCEPTION 'Giving category % has no allocation rule for %', l.category_id, r.receipt_date;
        END IF;
        v_i := 0;
        FOR a IN SELECT * FROM giving_category_allocations
                 WHERE category_id = l.category_id AND r.receipt_date >= effective_from
                   AND (effective_to IS NULL OR r.receipt_date <= effective_to)
                 ORDER BY sort_order, percentage DESC, id
        LOOP
            v_i := v_i + 1;
            -- last allocation takes the rounding remainder
            v_part := CASE WHEN v_i = v_n THEN v_left ELSE round(l.amount * a.percentage / 100, 2) END;
            v_left := v_left - v_part;
            CONTINUE WHEN v_part = 0;
            v_line := v_line + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id, person_id,
                                       money_account_id, debit, memo)
            VALUES (r.church_id, v_entry, v_line, v_cash, a.fund_id, l.group_id, r.person_id,
                    r.money_account_id, v_part, l.memo);
            v_line := v_line + 1;
            INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id, person_id, credit, memo)
            VALUES (r.church_id, v_entry, v_line, a.account_id, a.fund_id, l.group_id, r.person_id, v_part, l.memo);
        END LOOP;
    END LOOP;

    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry;

    UPDATE receipts
       SET receipt_number   = next_document_number('receipt', r.receipt_date),
           status           = 'issued',
           report_date      = v_report,
           report_date_reason = CASE WHEN v_moved THEN btrim(r.report_date_reason) END,
           report_date_set_by = CASE WHEN v_moved THEN current_app_user_id() END,
           journal_entry_id = v_entry,
           issued_by        = current_app_user_id(),
           issued_at        = now()
     WHERE id = r.id
    RETURNING receipt_number INTO r.receipt_number;
    RETURN r.receipt_number;
END $$;

CREATE OR REPLACE FUNCTION request_receipt_void(p_receipt_id uuid, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    UPDATE receipts
       SET status = 'void_requested', void_reason = p_reason,
           void_requested_by = current_app_user_id(), void_requested_at = now()
     WHERE id = p_receipt_id AND status = 'issued';
    IF NOT FOUND THEN RAISE EXCEPTION 'Only an issued receipt can be put up for voiding'; END IF;
END $$;

-- Approver must differ from the requester (maker-checker).
-- Replaced in part 15 (015_...sql)
CREATE OR REPLACE FUNCTION approve_receipt_void(p_receipt_id uuid) RETURNS uuid
LANGUAGE plpgsql AS $$
DECLARE r receipts; v_rev uuid;
BEGIN
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id FOR UPDATE;
    IF r.status <> 'void_requested' THEN RAISE EXCEPTION 'No void request on this receipt'; END IF;
    IF r.void_requested_by IS NOT DISTINCT FROM current_app_user_id() THEN
        RAISE EXCEPTION 'A void must be approved by someone other than the requester';
    END IF;
    v_rev := reverse_journal_entry(r.journal_entry_id, 'void receipt ' || r.receipt_number || ': ' || r.void_reason,
                                   church_today(r.church_id), 'receipt_void');
    UPDATE receipts SET status = 'voided', voided_by = current_app_user_id(), voided_at = now(),
                        void_entry_id = v_rev
     WHERE id = r.id;
    RETURN v_rev;
END $$;

-- Replaced in part 15 (015_...sql) by reject_receipt_void(receipt, reason)
CREATE OR REPLACE FUNCTION reject_receipt_void(p_receipt_id uuid) RETURNS void
LANGUAGE sql AS $$
    UPDATE receipts SET status = 'issued' WHERE id = p_receipt_id AND status = 'void_requested';
$$;

-- Close a batch after counting; counted total must equal issued receipts.
CREATE OR REPLACE FUNCTION close_collection_batch(p_batch_id uuid, p_counted numeric,
                                                  p_counter_2 uuid, p_denominations jsonb DEFAULT NULL)
RETURNS void LANGUAGE plpgsql AS $$
DECLARE v_sum numeric(14,2);
BEGIN
    IF EXISTS (SELECT 1 FROM receipts WHERE batch_id = p_batch_id AND status = 'draft') THEN
        RAISE EXCEPTION 'Batch still has draft receipts';
    END IF;
    SELECT coalesce(sum(total_amount), 0) INTO v_sum
    FROM receipts WHERE batch_id = p_batch_id AND status IN ('issued', 'void_requested')
      AND payment_method = 'cash';
    IF v_sum <> p_counted THEN
        RAISE EXCEPTION 'Counted cash % does not match receipted cash %', p_counted, v_sum;
    END IF;
    UPDATE collection_batches
       SET status = 'counted', counted_total = p_counted, denominations = p_denominations,
           counted_by_1 = current_app_user_id(), counted_by_2 = p_counter_2, counted_at = now(),
           batch_number = coalesce(batch_number, next_document_number('batch', batch_date))
     WHERE id = p_batch_id AND status = 'open';
    IF NOT FOUND THEN RAISE EXCEPTION 'Batch is not open'; END IF;
END $$;


-- =============================================================================
-- 6. VIEWS
-- =============================================================================
-- Every receipted amount by giver, category and month (voided excluded)
CREATE VIEW v_giving WITH (security_invoker = true) AS
SELECT r.church_id, r.id AS receipt_id, r.receipt_number, r.receipt_date, r.report_date,
       date_trunc('month', r.receipt_date)::date AS month,
       r.payer_type, r.person_id, r.household_id, r.group_id AS payer_group_id,
       rl.category_id, c.code AS category_code, c.name AS category_name, c.kind,
       rl.amount, rl.pledge_id, r.payment_method
FROM receipts r
JOIN receipt_lines rl ON rl.receipt_id = r.id
JOIN giving_categories c ON c.id = rl.category_id
WHERE r.status IN ('issued', 'void_requested');

-- Annual giving statement per person
CREATE VIEW v_giving_statement WITH (security_invoker = true) AS
SELECT church_id, person_id, extract(year FROM receipt_date)::int AS year,
       category_name, sum(amount) AS total, count(DISTINCT receipt_id) AS receipts
FROM v_giving
WHERE person_id IS NOT NULL
GROUP BY church_id, person_id, extract(year FROM receipt_date), category_name;

CREATE VIEW v_pledge_progress WITH (security_invoker = true) AS
SELECT p.church_id, p.id AS pledge_id, p.campaign_id, p.person_id, p.household_id, p.group_id,
       p.amount AS pledged, coalesce(sum(g.amount), 0) AS paid,
       p.amount - coalesce(sum(g.amount), 0) AS outstanding
FROM pledges p
LEFT JOIN v_giving g ON g.pledge_id = p.id
GROUP BY p.church_id, p.id;


-- =============================================================================
-- 6b. CLOSING A SABBATH'S REPORT
-- -----------------------------------------------------------------------------
-- close_sabbath(date): the treasurer closes the report for a Sabbath (default:
-- the latest Sabbath up to today, in the church's time zone). From then on
-- nothing is posted to that Sabbath or any earlier one: a receipt dated that
-- Saturday or before goes to the next Sabbath. Every collection batch holding
-- receipts for it must be counted first. Needs 'sabbath.close'.
-- reopen_sabbath(date, reason): reopens the latest closed Sabbath only, for
-- example to let a forgotten envelope be reported on it. Close it again with
-- close_sabbath. Both are kept in sabbath_closures and the audit log.
-- =============================================================================
-- Replaced in part 16 (016_...sql): every teller's day up to the Sabbath must be closed first
CREATE OR REPLACE FUNCTION close_sabbath(p_report_date date DEFAULT NULL, p_notes text DEFAULT NULL)
RETURNS date LANGUAGE plpgsql AS $$
DECLARE
    v_today date := church_today();
    v_date  date := coalesce(p_report_date, next_sabbath(church_today() - 6));   -- latest Sabbath up to today
    v_batch text;
BEGIN
    IF NOT has_permission('sabbath.close') THEN
        RAISE EXCEPTION 'You do not have permission to close a Sabbath''s report';
    END IF;
    IF extract(isodow FROM v_date) <> 6 THEN
        RAISE EXCEPTION '% is not a Sabbath (Saturday)', v_date;
    END IF;
    IF v_date > v_today THEN
        RAISE EXCEPTION 'Sabbath % has not come yet; it cannot be closed', v_date;
    END IF;
    IF sabbath_is_closed(current_church_id(), v_date) THEN
        RAISE EXCEPTION 'The report for Sabbath % is already closed', v_date;
    END IF;
    SELECT coalesce(b.batch_number, b.label, b.id::text) INTO v_batch
    FROM collection_batches b
    WHERE b.church_id = current_church_id() AND b.status = 'open'
      AND EXISTS (SELECT 1 FROM receipts r WHERE r.batch_id = b.id AND r.status <> 'draft'
                                             AND r.report_date <= v_date)
    ORDER BY b.batch_date LIMIT 1;
    IF v_batch IS NOT NULL THEN
        RAISE EXCEPTION 'Collection batch % is not counted yet; close it before closing Sabbath %', v_batch, v_date;
    END IF;

    INSERT INTO sabbath_closures (church_id, report_date, notes)
    VALUES (current_church_id(), v_date, p_notes)
    ON CONFLICT (church_id, report_date) DO UPDATE
       SET status = 'closed', times_closed = sabbath_closures.times_closed + 1,
           closed_by = current_app_user_id(), closed_at = now(),
           notes = coalesce(EXCLUDED.notes, sabbath_closures.notes);
    RETURN v_date;
END $$;

CREATE OR REPLACE FUNCTION reopen_sabbath(p_report_date date, p_reason text) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF NOT has_permission('sabbath.close') THEN
        RAISE EXCEPTION 'You do not have permission to reopen a Sabbath''s report';
    END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason for reopening Sabbath %', p_report_date;
    END IF;
    IF p_report_date IS DISTINCT FROM last_closed_sabbath(current_church_id()) THEN
        RAISE EXCEPTION 'Only the latest closed Sabbath (%) can be reopened', last_closed_sabbath(current_church_id());
    END IF;
    UPDATE sabbath_closures
       SET status = 'reopened', reopened_by = current_app_user_id(), reopened_at = now(),
           reopen_reason = btrim(p_reason)
     WHERE church_id = current_church_id() AND report_date = p_report_date;
END $$;

-- -----------------------------------------------------------------------------
-- 6c. MOVING AN ISSUED RECEIPT TO ANOTHER SABBATH (Treasurer only)
-- move_receipt_report_date(receipt, new Sabbath, reason) moves an issued
-- receipt and its journal entry together, so receipt and ledger never
-- disagree. Needs 'receipts.report_date' (the Treasurer role only) and a
-- reason. The Sabbath it leaves and the one it joins must both be open, so a
-- closed Sabbath's report never changes unless it is reopened first. Every
-- move is kept in receipt_report_date_moves (who, when, old and new date,
-- why), which cannot be changed or deleted. Nothing else on the receipt can
-- change. A voided receipt cannot be moved.
-- -----------------------------------------------------------------------------
CREATE TABLE receipt_report_date_moves (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id        uuid NOT NULL REFERENCES churches(id),
    receipt_id       uuid NOT NULL,
    old_report_date  date NOT NULL,
    new_report_date  date NOT NULL CHECK (extract(isodow FROM new_report_date) = 6),
    reason           text NOT NULL CHECK (nullif(btrim(reason), '') IS NOT NULL),
    moved_by         uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    moved_at         timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, id),
    CHECK (new_report_date <> old_report_date),
    FOREIGN KEY (church_id, receipt_id) REFERENCES receipts (church_id, id)
);
CREATE INDEX receipt_report_date_moves_receipt_idx ON receipt_report_date_moves (church_id, receipt_id);

CREATE OR REPLACE FUNCTION receipt_report_date_moves_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'A record of a report date move cannot be changed or deleted';
END $$;
CREATE TRIGGER trg_receipt_report_date_moves_guard BEFORE UPDATE OR DELETE ON receipt_report_date_moves
    FOR EACH ROW EXECUTE FUNCTION receipt_report_date_moves_guard();

-- Used by the receipt and journal guards: a posted report date may change only
-- as a recorded move, made now by this user, who holds the permission, between
-- two open Sabbaths.
CREATE OR REPLACE FUNCTION check_report_date_move(p_receipt_id uuid, p_old date, p_new date)
RETURNS void LANGUAGE plpgsql AS $$
DECLARE v_church uuid := (SELECT church_id FROM receipts WHERE id = p_receipt_id);
BEGIN
    IF NOT has_permission('receipts.report_date') THEN
        RAISE EXCEPTION 'Only the treasurer can move a receipt to another Sabbath';
    END IF;
    IF sabbath_is_closed(v_church, p_old) THEN
        RAISE EXCEPTION 'The report for Sabbath % is closed; reopen it before moving a receipt out of it', p_old;
    END IF;
    IF sabbath_is_closed(v_church, p_new) THEN
        RAISE EXCEPTION 'The report for Sabbath % is closed; reopen it before moving a receipt into it', p_new;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM receipt_report_date_moves m
                   WHERE m.receipt_id = p_receipt_id AND m.old_report_date = p_old
                     AND m.new_report_date = p_new AND m.moved_at = now()
                     AND m.moved_by IS NOT DISTINCT FROM current_app_user_id()) THEN
        RAISE EXCEPTION 'Move a receipt''s report date with move_receipt_report_date(), which records it';
    END IF;
END $$;

CREATE OR REPLACE FUNCTION move_receipt_report_date(p_receipt_id uuid, p_new_report_date date, p_reason text)
RETURNS void LANGUAGE plpgsql AS $$
DECLARE r receipts;
BEGIN
    IF NOT has_permission('receipts.report_date') THEN
        RAISE EXCEPTION 'Only the treasurer can move a receipt to another Sabbath';
    END IF;
    SELECT * INTO r FROM receipts WHERE id = p_receipt_id FOR UPDATE;
    IF r.id IS NULL THEN RAISE EXCEPTION 'Receipt % not found', p_receipt_id; END IF;
    IF r.status NOT IN ('issued', 'void_requested') THEN
        RAISE EXCEPTION 'Only an issued receipt can be moved to another Sabbath (this one is %)', r.status;
    END IF;
    IF extract(isodow FROM p_new_report_date) <> 6 THEN
        RAISE EXCEPTION '% is not a Sabbath (Saturday)', p_new_report_date;
    END IF;
    IF p_new_report_date = r.report_date THEN
        RAISE EXCEPTION 'Receipt % is already reported on Sabbath %', r.receipt_number, r.report_date;
    END IF;
    IF nullif(btrim(p_reason), '') IS NULL THEN
        RAISE EXCEPTION 'Give a reason for moving receipt % to Sabbath %', r.receipt_number, p_new_report_date;
    END IF;
    INSERT INTO receipt_report_date_moves (church_id, receipt_id, old_report_date, new_report_date, reason)
    VALUES (r.church_id, r.id, r.report_date, p_new_report_date, btrim(p_reason));
    UPDATE receipts
       SET report_date = p_new_report_date, report_date_reason = btrim(p_reason),
           report_date_set_by = current_app_user_id()
     WHERE id = r.id;
    UPDATE journal_entries SET report_date = p_new_report_date WHERE id = r.journal_entry_id;
END $$;

-- One row per Sabbath that has postings or a closure. status 'closed' covers a
-- Sabbath closed itself or one before the latest close. receipts_* count every
-- receipt issued on it (later voids included, so a closed report never
-- changes); voids_* are voids reported on this Sabbath, whatever Sabbath the
-- receipt was on. For category and fund totals group v_giving or v_ledger by
-- report_date.
CREATE VIEW v_sabbath_reports WITH (security_invoker = true) AS
WITH d AS (
    SELECT church_id, report_date FROM receipts WHERE status <> 'draft'
    UNION
    SELECT church_id, report_date FROM journal_entries WHERE status = 'posted'
    UNION
    SELECT church_id, report_date FROM sabbath_closures
)
SELECT d.church_id, d.report_date,
       CASE WHEN sabbath_is_closed(d.church_id, d.report_date) THEN 'closed' ELSE 'open' END AS status,
       r.receipts_count, r.receipts_total, r.cash_total, r.receipts_total - r.cash_total AS non_cash_total,
       r.void_pending_count,
       v.voids_count, v.voids_total,
       r.receipts_total - v.voids_total AS net_total,
       sc.times_closed, sc.closed_by, sc.closed_at, sc.notes,
       sc.reopened_by, sc.reopened_at, sc.reopen_reason
FROM d
LEFT JOIN sabbath_closures sc ON sc.church_id = d.church_id AND sc.report_date = d.report_date
CROSS JOIN LATERAL (
    SELECT count(*) AS receipts_count, coalesce(sum(x.total_amount), 0) AS receipts_total,
           coalesce(sum(x.total_amount) FILTER (WHERE x.payment_method = 'cash'), 0) AS cash_total,
           count(*) FILTER (WHERE x.status = 'void_requested') AS void_pending_count
    FROM receipts x
    WHERE x.church_id = d.church_id AND x.report_date = d.report_date AND x.status <> 'draft') r
CROSS JOIN LATERAL (
    SELECT count(*) AS voids_count, coalesce(sum(x.total_amount), 0) AS voids_total
    FROM receipts x JOIN journal_entries e ON e.id = x.void_entry_id
    WHERE x.church_id = d.church_id AND e.report_date = d.report_date) v;


-- =============================================================================
-- 7. DEFAULT GIVING CATEGORIES (run after seed_ledger_defaults)
-- Edit the percentages to match your conference's policy.
-- =============================================================================
CREATE OR REPLACE FUNCTION seed_giving_defaults(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO giving_categories (church_id, code, name, kind, requires_giver, sort_order) VALUES
        (p_church_id, 'TITHE',    'Tithe',                       'tithe',    true,  1),
        (p_church_id, 'COMBINED', 'Combined offering',           'offering', false, 2),
        (p_church_id, 'BUDGET',   'Church budget offering',      'offering', false, 3),
        (p_church_id, 'SS',       'Sabbath School offering',     'offering', false, 4),
        (p_church_id, 'CAMP',     'Camp meeting offering',       'offering', false, 5),
        (p_church_id, 'BUILDING', 'Building fund',               'donation', false, 6),
        (p_church_id, 'WELFARE',  'Welfare / Dorcas',            'donation', false, 7)
    ON CONFLICT DO NOTHING;

    INSERT INTO giving_category_allocations (church_id, category_id, fund_id, account_id, percentage, sort_order)
    SELECT p_church_id, c.id, f.id, f.default_account_id, x.pct, x.ord
    FROM (VALUES
        ('TITHE',    'TITHE',    100.0, 1),
        ('COMBINED', 'CONF_OFF',  58.0, 1),   -- conference share (as in the old system)
        ('COMBINED', 'LOCAL',     42.0, 2),   -- local church budget share
        ('BUDGET',   'LOCAL',    100.0, 1),
        ('SS',       'CONF_OFF', 100.0, 1),
        ('CAMP',     'CAMP',     100.0, 1),
        ('BUILDING', 'BUILDING', 100.0, 1),
        ('WELFARE',  'WELFARE',  100.0, 1)
    ) AS x(cat, fund, pct, ord)
    JOIN giving_categories c ON c.church_id = p_church_id AND c.code = x.cat
    JOIN funds f             ON f.church_id = p_church_id AND f.code = x.fund
    WHERE NOT EXISTS (SELECT 1 FROM giving_category_allocations g WHERE g.category_id = c.id);
END $$;


-- =============================================================================
-- 8. RLS, audit, grants
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY[
        'giving_categories', 'giving_category_allocations', 'collection_batches',
        'receipts', 'receipt_lines', 'pledge_campaigns', 'pledges', 'receipt_report_date_moves'
    ] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;

SELECT enable_audit('giving_categories', 'giving_category_allocations', 'collection_batches',
                    'receipts', 'receipt_lines', 'pledge_campaigns', 'pledges', 'receipt_report_date_moves');

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO app_user;
REVOKE INSERT, UPDATE, DELETE ON organizations, permissions FROM app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON audit_log FROM app_user;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO app_user;
