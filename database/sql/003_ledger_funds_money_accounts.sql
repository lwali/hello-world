-- =============================================================================
-- SDA Church Treasury App — Part 3: General ledger (double entry), funds,
-- fiscal periods, money accounts (cash drawers, safes, banks, mobile money).
-- Target: PostgreSQL 14+ (tested on 16). Run after 002.
--
-- Core rules
--   * Every money movement is a balanced journal entry (sum debit = sum credit).
--     Receipts, payments, transfers and remittances (parts 4 and 5) all post here.
--   * Balances are never stored; they are summed from posted journal lines.
--   * A posted entry is never edited or deleted. Mistakes are fixed with a
--     reversing entry (reverse_journal_entry), so history stays complete.
--   * Money is numeric(14,2), never floating point.
--   * Tithe and conference offerings are NOT church income: they are held in
--     trust and credited to "Due to Conference" liability accounts until remitted.
--   * Every posted entry carries a report_date: the Sabbath (Saturday) whose
--     report it belongs to, next to its actual entry_date (section 4b).
-- =============================================================================

CREATE EXTENSION IF NOT EXISTS btree_gist;  -- non-overlapping periods

CREATE TYPE ledger_account_type AS ENUM ('asset', 'liability', 'equity', 'income', 'expense');
CREATE TYPE fund_class_type AS ENUM
    ('conference',        -- belongs to the conference (tithe, conference offerings): remitted
     'local_unrestricted',-- local church budget
     'local_restricted'); -- designated locally: building, welfare, a department's project
CREATE TYPE period_status_type AS ENUM ('open', 'closed');
CREATE TYPE money_account_kind_type AS ENUM ('cash_drawer', 'safe', 'petty_cash', 'bank', 'mobile_money');
CREATE TYPE journal_status_type AS ENUM ('draft', 'posted');
CREATE TYPE journal_source_type AS ENUM
    ('manual', 'opening_balance', 'receipt', 'receipt_void', 'payment', 'payment_void',
     'transfer', 'reversal', 'year_end');


-- =============================================================================
-- 1. FISCAL YEARS AND PERIODS
-- =============================================================================
CREATE TABLE fiscal_years (
    id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id    uuid NOT NULL REFERENCES churches(id),
    name         text NOT NULL,                 -- '2027'
    start_date   date NOT NULL,
    end_date     date NOT NULL,
    status       period_status_type NOT NULL DEFAULT 'open',
    UNIQUE (church_id, name),
    UNIQUE (church_id, id),
    CHECK (end_date > start_date)
);

CREATE TABLE accounting_periods (
    id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id       uuid NOT NULL,
    fiscal_year_id  uuid NOT NULL,
    period_no       smallint NOT NULL CHECK (period_no BETWEEN 1 AND 13),
    start_date      date NOT NULL,
    end_date        date NOT NULL,
    status          period_status_type NOT NULL DEFAULT 'open',
    closed_by       uuid REFERENCES users(id),
    closed_at       timestamptz,
    UNIQUE (church_id, fiscal_year_id, period_no),
    UNIQUE (church_id, id),
    CHECK (end_date >= start_date),
    FOREIGN KEY (church_id, fiscal_year_id) REFERENCES fiscal_years (church_id, id) ON DELETE CASCADE,
    -- periods of one church never overlap
    EXCLUDE USING gist (church_id WITH =, daterange(start_date, end_date, '[]') WITH &&)
);

-- Creates a fiscal year with 12 monthly periods for the current church.
CREATE OR REPLACE FUNCTION create_fiscal_year(p_start date, p_name text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_id uuid; i int;
BEGIN
    INSERT INTO fiscal_years (church_id, name, start_date, end_date)
    VALUES (current_church_id(), coalesce(p_name, extract(year FROM p_start)::text),
            p_start, (p_start + interval '1 year' - interval '1 day')::date)
    RETURNING id INTO v_id;
    FOR i IN 1..12 LOOP
        INSERT INTO accounting_periods (church_id, fiscal_year_id, period_no, start_date, end_date)
        VALUES (current_church_id(), v_id, i,
                (p_start + (i - 1) * interval '1 month')::date,
                (p_start + i * interval '1 month' - interval '1 day')::date);
    END LOOP;
    RETURN v_id;
END $$;


-- =============================================================================
-- 2. CHART OF ACCOUNTS (per church, hierarchical; header accounts group leaves)
-- =============================================================================
CREATE TABLE ledger_accounts (
    id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id     uuid NOT NULL REFERENCES churches(id),
    code          text NOT NULL,              -- '2100'
    name          text NOT NULL,              -- 'Due to Conference - Tithe'
    name_local    text,                       -- 'Zaka - deni kwa Konferensi'
    account_type  ledger_account_type NOT NULL,
    parent_id     uuid,
    is_header     boolean NOT NULL DEFAULT false,   -- headers cannot take postings
    system_tag    text,                       -- stable hook for the app: 'cash', 'bank', 'due_conference_tithe' ...
    description   text,
    is_active     boolean NOT NULL DEFAULT true,
    created_at    timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, code),
    UNIQUE (church_id, id),
    UNIQUE (church_id, system_tag),
    CHECK (parent_id IS NULL OR parent_id <> id),
    FOREIGN KEY (church_id, parent_id) REFERENCES ledger_accounts (church_id, id)
);


-- =============================================================================
-- 3. FUNDS: what the money is FOR, independent of where it is kept.
-- Departments (Sabbath School, Youth, Dorcas ...) are groups from part 1;
-- a fund can belong to one (owner_group_id) so a department sees its balance.
-- =============================================================================
CREATE TABLE funds (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id          uuid NOT NULL REFERENCES churches(id),
    code               text NOT NULL,          -- 'TITHE', 'LOCAL', 'BUILDING'
    name               text NOT NULL,
    name_local         text,
    fund_class         fund_class_type NOT NULL,
    owner_group_id     uuid,                   -- department that controls a restricted fund
    remit_to_org_id    uuid REFERENCES organizations(id),   -- conference funds: who receives it
    default_account_id uuid,                   -- liability (conference) or income (local) account
    description        text,
    is_active          boolean NOT NULL DEFAULT true,
    created_at         timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, code),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, owner_group_id)     REFERENCES groups (church_id, id),
    FOREIGN KEY (church_id, default_account_id) REFERENCES ledger_accounts (church_id, id)
);


-- =============================================================================
-- 4. MONEY ACCOUNTS: physical / bank places where money sits.
-- Each points at one asset ledger account. Replaces the dump's vault, teller,
-- payer and bank rows in tbl_accounts.
-- =============================================================================
CREATE TABLE money_accounts (
    id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id            uuid NOT NULL REFERENCES churches(id),
    name                 text NOT NULL,          -- 'Main safe', 'Teller 1', 'NBC Current', 'M-Pesa till'
    kind                 money_account_kind_type NOT NULL,
    ledger_account_id    uuid NOT NULL,
    institution_name     text,                   -- bank or mobile operator
    branch               text,
    account_number       text,                   -- bank a/c, till or paybill number
    currency_code        char(3),
    custodian_user_id    uuid REFERENCES users(id),   -- teller / cashier responsible
    is_active            boolean NOT NULL DEFAULT true,
    created_at           timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id, name),
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, ledger_account_id) REFERENCES ledger_accounts (church_id, id)
);

-- Who may use which money account (replaces tbl_acc cr/dr/view flags)
CREATE TABLE money_account_users (
    church_id          uuid NOT NULL,
    money_account_id   uuid NOT NULL,
    user_id            uuid NOT NULL,
    can_receive        boolean NOT NULL DEFAULT false,   -- record receipts into it
    can_pay            boolean NOT NULL DEFAULT false,   -- pay out of it
    can_view           boolean NOT NULL DEFAULT true,
    PRIMARY KEY (church_id, money_account_id, user_id),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, user_id)          REFERENCES church_users (church_id, user_id) ON DELETE CASCADE
);


-- =============================================================================
-- 4b. SABBATH REPORT DATES
-- Collections are closed on each Sabbath (Saturday). Every posted journal
-- entry, and every receipt (part 4), carries a report_date: the Sabbath whose
-- report it belongs to. It sits next to the actual date (entry_date,
-- receipt_date), which still decides the accounting period, the teller's day,
-- statements and reconciliation.
--   * Default: the first Sabbath on or after the actual date. Received on a
--     Sabbath: that Sabbath. Received Sunday to Friday: the coming Sabbath.
--     Dates are the church's own (church_today uses churches.timezone).
--   * Closing: the treasurer closes a Sabbath's report (close_sabbath, part 4).
--     A close is a watermark: that Sabbath and every earlier one take no more
--     postings, so anything recorded afterwards, even dated that same Saturday,
--     goes to the next Sabbath. A church that never closes gets the plain
--     date rule.
--   * Only the most recent close can be reopened (reopen_sabbath, with a
--     reason). Nothing already posted moves; a wrong receipt is voided and
--     issued again.
-- =============================================================================
CREATE TABLE sabbath_closures (
    id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id      uuid NOT NULL REFERENCES churches(id),
    report_date    date NOT NULL CHECK (extract(isodow FROM report_date) = 6),   -- a Saturday
    status         text NOT NULL DEFAULT 'closed' CHECK (status IN ('closed', 'reopened')),
    times_closed   smallint NOT NULL DEFAULT 1,
    closed_by      uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    closed_at      timestamptz NOT NULL DEFAULT now(),
    notes          text,
    reopened_by    uuid REFERENCES users(id),
    reopened_at    timestamptz,
    reopen_reason  text,
    UNIQUE (church_id, id),
    UNIQUE (church_id, report_date),
    CHECK (status = 'closed' OR nullif(btrim(reopen_reason), '') IS NOT NULL)
);

-- Today in the church's own time zone (not the server's)
CREATE OR REPLACE FUNCTION church_today(p_church_id uuid DEFAULT current_church_id())
RETURNS date LANGUAGE sql STABLE AS $$
    SELECT coalesce((SELECT (now() AT TIME ZONE c.timezone)::date FROM churches c WHERE c.id = p_church_id),
                    current_date)
$$;

-- The Sabbath on or after a date (a Saturday returns itself)
CREATE OR REPLACE FUNCTION next_sabbath(p_date date) RETURNS date
LANGUAGE sql IMMUTABLE AS $$
    SELECT p_date + (13 - extract(isodow FROM p_date)::int) % 7
$$;

-- The latest Sabbath that is closed (NULL if none)
CREATE OR REPLACE FUNCTION last_closed_sabbath(p_church_id uuid DEFAULT current_church_id())
RETURNS date LANGUAGE sql STABLE AS $$
    SELECT max(report_date) FROM sabbath_closures WHERE church_id = p_church_id AND status = 'closed'
$$;

CREATE OR REPLACE FUNCTION sabbath_is_closed(p_church_id uuid, p_report_date date)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT p_report_date <= coalesce(last_closed_sabbath(p_church_id), '-infinity'::date)
$$;

-- The report date a posting on p_date gets by default: the coming Sabbath,
-- or the first Sabbath after the last closed one if that is later.
CREATE OR REPLACE FUNCTION default_report_date(p_church_id uuid, p_date date)
RETURNS date LANGUAGE sql STABLE AS $$
    SELECT greatest(next_sabbath(p_date), last_closed_sabbath(p_church_id) + 7)
$$;

-- Closures are written by close_sabbath / reopen_sabbath (part 4). This guard
-- holds the same rules for any direct write: 'sabbath.close' permission, no
-- deletes, no closing a Sabbath that has not come, closes in date order, and
-- only the latest close can be reopened.
-- Replaced in part 16 (016_...sql): a Sabbath in a closed month cannot be reopened
CREATE OR REPLACE FUNCTION sabbath_closures_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_last date;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A Sabbath closure cannot be deleted; reopen it instead';
    END IF;
    IF NOT has_permission('sabbath.close') THEN
        RAISE EXCEPTION 'You do not have permission to close or reopen a Sabbath''s report';
    END IF;
    IF TG_OP = 'UPDATE' AND (NEW.church_id, NEW.report_date) IS DISTINCT FROM (OLD.church_id, OLD.report_date) THEN
        RAISE EXCEPTION 'A closure''s church and Sabbath cannot be changed';
    END IF;
    SELECT max(report_date) INTO v_last FROM sabbath_closures
     WHERE church_id = NEW.church_id AND status = 'closed' AND id <> NEW.id;
    IF NEW.status = 'closed' AND (TG_OP = 'INSERT' OR OLD.status = 'reopened') THEN
        IF NEW.report_date > church_today(NEW.church_id) THEN
            RAISE EXCEPTION 'Sabbath % has not come yet; it cannot be closed', NEW.report_date;
        END IF;
        IF NEW.report_date <= v_last THEN
            RAISE EXCEPTION 'Sabbath % is already closed (the report for % is closed)', NEW.report_date, v_last;
        END IF;
    ELSIF TG_OP = 'UPDATE' AND NEW.status = 'reopened' AND OLD.status = 'closed' THEN
        IF NEW.report_date < v_last THEN
            RAISE EXCEPTION 'Only the latest closed Sabbath (%) can be reopened', v_last;
        END IF;
    ELSIF TG_OP = 'UPDATE' AND NEW.status = OLD.status AND NEW.status = 'closed'
          AND (to_jsonb(NEW) - 'notes') <> (to_jsonb(OLD) - 'notes') THEN
        RAISE EXCEPTION 'A closed Sabbath can only be reopened';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_sabbath_closures_guard BEFORE INSERT OR UPDATE OR DELETE ON sabbath_closures
    FOR EACH ROW EXECUTE FUNCTION sabbath_closures_guard();


-- =============================================================================
-- 5. JOURNAL (the single source of truth for money)
-- =============================================================================
CREATE TABLE journal_entries (
    id                    uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id             uuid NOT NULL REFERENCES churches(id),
    entry_number          text,                          -- set on posting
    entry_date            date NOT NULL,
    period_id             uuid,                          -- set by trigger from entry_date
    -- the Sabbath report it belongs to (section 4b); set on posting if not given
    report_date           date CHECK (extract(isodow FROM report_date) = 6),
    source_type           journal_source_type NOT NULL DEFAULT 'manual',
    source_id             uuid,                          -- receipt / payment / transfer id
    description           text NOT NULL,
    status                journal_status_type NOT NULL DEFAULT 'draft',
    reverses_entry_id     uuid,
    reversed_by_entry_id  uuid,
    created_by            uuid REFERENCES users(id) DEFAULT current_app_user_id(),
    created_at            timestamptz NOT NULL DEFAULT now(),
    posted_by             uuid REFERENCES users(id),
    posted_at             timestamptz,
    UNIQUE (church_id, id),
    UNIQUE (church_id, entry_number),
    CONSTRAINT journal_entries_report_date_set CHECK (status = 'draft' OR report_date IS NOT NULL),
    FOREIGN KEY (church_id, period_id)            REFERENCES accounting_periods (church_id, id),
    FOREIGN KEY (church_id, reverses_entry_id)    REFERENCES journal_entries (church_id, id),
    FOREIGN KEY (church_id, reversed_by_entry_id) REFERENCES journal_entries (church_id, id)
);
CREATE INDEX journal_entries_date_idx   ON journal_entries (church_id, entry_date);
CREATE INDEX journal_entries_source_idx ON journal_entries (church_id, source_type, source_id);
CREATE INDEX journal_entries_report_idx ON journal_entries (church_id, report_date);

CREATE TABLE journal_lines (
    id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id      uuid NOT NULL,
    entry_id       uuid NOT NULL,
    line_no        smallint NOT NULL,
    account_id     uuid NOT NULL,
    fund_id        uuid,                 -- required on income / expense / liability / equity (see trigger)
    group_id       uuid,                 -- department dimension, optional
    person_id      uuid,                 -- giver or member payee, optional
    money_account_id uuid,               -- which drawer / bank / till, on cash lines
    debit          numeric(14,2) NOT NULL DEFAULT 0 CHECK (debit  >= 0),
    credit         numeric(14,2) NOT NULL DEFAULT 0 CHECK (credit >= 0),
    memo           text,
    UNIQUE (church_id, id),
    UNIQUE (entry_id, line_no),
    CHECK ((debit > 0) <> (credit > 0)),           -- exactly one side
    FOREIGN KEY (church_id, entry_id)   REFERENCES journal_entries (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, account_id) REFERENCES ledger_accounts (church_id, id),
    FOREIGN KEY (church_id, fund_id)    REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, group_id)   REFERENCES groups (church_id, id),
    FOREIGN KEY (church_id, person_id)  REFERENCES people (church_id, id),
    FOREIGN KEY (church_id, money_account_id) REFERENCES money_accounts (church_id, id)
);
CREATE INDEX journal_lines_account_idx ON journal_lines (church_id, account_id);
CREATE INDEX journal_lines_fund_idx    ON journal_lines (church_id, fund_id);
CREATE INDEX journal_lines_money_idx   ON journal_lines (church_id, money_account_id) WHERE money_account_id IS NOT NULL;
CREATE INDEX journal_lines_person_idx  ON journal_lines (church_id, person_id) WHERE person_id IS NOT NULL;


-- ---- Journal integrity triggers --------------------------------------------

-- Assign period, block closed periods, set the Sabbath report date (refusing a
-- closed Sabbath), number on posting.
-- Replaced in part 15 (015_...sql): posting checks the permission and the document behind the entry
CREATE OR REPLACE FUNCTION journal_entries_before() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_status period_status_type;
BEGIN
    IF TG_OP = 'UPDATE' AND OLD.status = 'posted' THEN
        -- only the reversal link may change on a posted entry, and the report
        -- date of a receipt's entry when the treasurer moves that receipt to
        -- another Sabbath (move_receipt_report_date, part 4)
        IF (to_jsonb(NEW) - ARRAY['reversed_by_entry_id', 'report_date'])
           <> (to_jsonb(OLD) - ARRAY['reversed_by_entry_id', 'report_date']) THEN
            RAISE EXCEPTION 'Journal entry % is posted and cannot be changed; reverse it instead', OLD.entry_number;
        END IF;
        IF NEW.report_date IS DISTINCT FROM OLD.report_date THEN
            IF OLD.source_type <> 'receipt' THEN
                RAISE EXCEPTION 'Journal entry % is posted; its report date cannot be changed', OLD.entry_number;
            END IF;
            PERFORM check_report_date_move(OLD.source_id, OLD.report_date, NEW.report_date);
        END IF;
        RETURN NEW;
    END IF;

    SELECT id, status INTO NEW.period_id, v_status
    FROM accounting_periods
    WHERE church_id = NEW.church_id AND NEW.entry_date BETWEEN start_date AND end_date;

    IF NEW.status = 'posted' THEN
        IF NEW.period_id IS NULL THEN
            RAISE EXCEPTION 'No accounting period covers %; create the fiscal year first', NEW.entry_date;
        ELSIF v_status = 'closed' THEN
            RAISE EXCEPTION 'Accounting period for % is closed', NEW.entry_date;
        END IF;
        NEW.report_date := coalesce(NEW.report_date, default_report_date(NEW.church_id, NEW.entry_date));
        IF sabbath_is_closed(NEW.church_id, NEW.report_date) THEN
            RAISE EXCEPTION 'The report for Sabbath % is closed; post to a later Sabbath or reopen it', NEW.report_date;
        END IF;
        NEW.entry_number := coalesce(NEW.entry_number, next_document_number('journal', NEW.entry_date));
        NEW.posted_at    := coalesce(NEW.posted_at, now());
        NEW.posted_by    := coalesce(NEW.posted_by, current_app_user_id());
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_journal_entries_before BEFORE INSERT OR UPDATE ON journal_entries
    FOR EACH ROW EXECUTE FUNCTION journal_entries_before();

CREATE OR REPLACE FUNCTION journal_entries_no_delete() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.status = 'posted' THEN
        RAISE EXCEPTION 'Posted journal entry % cannot be deleted; reverse it instead', OLD.entry_number;
    END IF;
    RETURN OLD;
END $$;
CREATE TRIGGER trg_journal_entries_no_delete BEFORE DELETE ON journal_entries
    FOR EACH ROW EXECUTE FUNCTION journal_entries_no_delete();

-- Lines of a posted entry are frozen; postings go to leaf accounts only;
-- non-asset lines must say which fund they belong to.
CREATE OR REPLACE FUNCTION journal_lines_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_row journal_lines; v_hdr boolean; v_type ledger_account_type;
BEGIN
    v_row := CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    IF EXISTS (SELECT 1 FROM journal_entries e
               WHERE e.id = v_row.entry_id AND e.status = 'posted')
       OR (TG_OP = 'UPDATE' AND EXISTS (SELECT 1 FROM journal_entries e
               WHERE e.id = OLD.entry_id AND e.status = 'posted')) THEN
        RAISE EXCEPTION 'Lines of a posted journal entry cannot be changed';
    END IF;
    IF TG_OP <> 'DELETE' THEN
        SELECT is_header, account_type INTO v_hdr, v_type
        FROM ledger_accounts WHERE id = NEW.account_id;
        IF v_hdr THEN
            RAISE EXCEPTION 'Account % is a header account and cannot take postings', NEW.account_id;
        END IF;
        IF v_type <> 'asset' AND NEW.fund_id IS NULL THEN
            RAISE EXCEPTION 'A % line needs a fund', v_type;
        END IF;
        IF NEW.money_account_id IS NOT NULL AND NOT EXISTS (
               SELECT 1 FROM money_accounts m
               WHERE m.id = NEW.money_account_id AND m.ledger_account_id = NEW.account_id) THEN
            RAISE EXCEPTION 'Money account line must post to that money account''s ledger account';
        END IF;
    END IF;
    RETURN v_row;
END $$;
CREATE TRIGGER trg_journal_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON journal_lines
    FOR EACH ROW EXECUTE FUNCTION journal_lines_guard();

-- At COMMIT: every posted entry must have 2+ lines and balance.
CREATE OR REPLACE FUNCTION journal_check_balanced() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_entry uuid; v_dr numeric; v_cr numeric; v_n int; v_status journal_status_type;
BEGIN
    IF TG_TABLE_NAME = 'journal_entries' THEN
        v_entry := NEW.id;
    ELSE
        v_entry := NEW.entry_id;
    END IF;
    SELECT status INTO v_status FROM journal_entries WHERE id = v_entry;
    IF v_status = 'posted' THEN
        SELECT coalesce(sum(debit), 0), coalesce(sum(credit), 0), count(*)
          INTO v_dr, v_cr, v_n
        FROM journal_lines WHERE entry_id = v_entry;
        IF v_n < 2 OR v_dr <> v_cr OR v_dr = 0 THEN
            RAISE EXCEPTION 'Journal entry % is not balanced (debit %, credit %, % lines)',
                v_entry, v_dr, v_cr, v_n;
        END IF;
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER trg_journal_entries_balanced
    AFTER INSERT OR UPDATE ON journal_entries
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION journal_check_balanced();
CREATE CONSTRAINT TRIGGER trg_journal_lines_balanced
    AFTER INSERT OR UPDATE ON journal_lines
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION journal_check_balanced();


-- Reverse a posted entry: creates and posts a mirror entry, links both ways.
-- The reversal is reported on the Sabbath its own date falls in (the usual
-- rule), so a Sabbath report that is already closed never changes.
-- From part 15 on this is internal: app_user can no longer call it. Reversals go through the document's own step (part 17) or reverse_manual_entry (part 15)
CREATE OR REPLACE FUNCTION reverse_journal_entry(
    p_entry_id uuid, p_reason text, p_date date DEFAULT church_today(),
    p_source journal_source_type DEFAULT 'reversal')
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE v_old journal_entries; v_new uuid;
BEGIN
    SELECT * INTO v_old FROM journal_entries WHERE id = p_entry_id FOR UPDATE;
    IF v_old.id IS NULL OR v_old.status <> 'posted' THEN
        RAISE EXCEPTION 'Only a posted entry can be reversed';
    END IF;
    IF v_old.reversed_by_entry_id IS NOT NULL THEN
        RAISE EXCEPTION 'Entry % is already reversed', v_old.entry_number;
    END IF;

    INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description,
                                 reverses_entry_id, status)
    VALUES (v_old.church_id, p_date, p_source, v_old.source_id,
            'Reversal of ' || v_old.entry_number || ': ' || p_reason, v_old.id, 'draft')
    RETURNING id INTO v_new;

    INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, group_id,
                               person_id, money_account_id, debit, credit, memo)
    SELECT church_id, v_new, line_no, account_id, fund_id, group_id, person_id, money_account_id,
           credit, debit, memo
    FROM journal_lines WHERE entry_id = p_entry_id;

    UPDATE journal_entries SET status = 'posted' WHERE id = v_new;
    UPDATE journal_entries SET reversed_by_entry_id = v_new WHERE id = p_entry_id;
    RETURN v_new;
END $$;


-- =============================================================================
-- 6. REPORTING VIEWS (security_invoker so RLS applies)
-- =============================================================================
-- Posted lines with account info and a signed amount in the account's natural direction
CREATE VIEW v_ledger AS
SELECT l.church_id, e.entry_date, e.report_date, e.period_id, e.entry_number, e.source_type, e.source_id,
       e.description, l.entry_id, l.line_no, l.account_id, a.code AS account_code,
       a.name AS account_name, a.account_type, l.fund_id, l.group_id, l.person_id, l.money_account_id,
       l.debit, l.credit,
       CASE WHEN a.account_type IN ('asset', 'expense') THEN l.debit - l.credit
            ELSE l.credit - l.debit END AS amount
FROM journal_lines l
JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
JOIN ledger_accounts a ON a.id = l.account_id;
ALTER VIEW v_ledger SET (security_invoker = true);

CREATE VIEW v_trial_balance WITH (security_invoker = true) AS
SELECT church_id, account_id, account_code, account_name, account_type,
       sum(debit) AS total_debit, sum(credit) AS total_credit, sum(amount) AS balance
FROM v_ledger
GROUP BY church_id, account_id, account_code, account_name, account_type;

-- Fund balance = what the fund owns/owes: everything except asset lines
CREATE VIEW v_fund_balances WITH (security_invoker = true) AS
SELECT f.church_id, f.id AS fund_id, f.code, f.name, f.fund_class,
       coalesce(sum(CASE WHEN v.account_type = 'expense' THEN -v.amount ELSE v.amount END), 0) AS balance
FROM funds f
LEFT JOIN v_ledger v ON v.fund_id = f.id AND v.account_type <> 'asset'
GROUP BY f.church_id, f.id, f.code, f.name, f.fund_class;

CREATE VIEW v_money_account_balances WITH (security_invoker = true) AS
SELECT m.church_id, m.id AS money_account_id, m.name, m.kind,
       coalesce(sum(v.amount), 0) AS balance
FROM money_accounts m
LEFT JOIN v_ledger v ON v.money_account_id = m.id
GROUP BY m.church_id, m.id, m.name, m.kind;

-- Cash per fund: how much of the money on hand belongs to each fund
CREATE VIEW v_fund_cash WITH (security_invoker = true) AS
SELECT church_id, fund_id, money_account_id, sum(amount) AS balance
FROM v_ledger
WHERE money_account_id IS NOT NULL
GROUP BY church_id, fund_id, money_account_id;


-- =============================================================================
-- 7. DEFAULT CHART OF ACCOUNTS AND FUNDS for a new church
-- (Names are English; churches can fill name_local, e.g. in Swahili.)
-- =============================================================================
CREATE OR REPLACE FUNCTION seed_ledger_defaults(p_church_id uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO ledger_accounts (church_id, code, name, account_type, is_header, system_tag) VALUES
        (p_church_id, '1000', 'Assets',                         'asset',     true,  NULL),
        (p_church_id, '1100', 'Cash on hand',                   'asset',     false, 'cash'),
        (p_church_id, '1110', 'Petty cash',                     'asset',     false, 'petty_cash'),
        (p_church_id, '1200', 'Bank accounts',                  'asset',     false, 'bank'),
        (p_church_id, '1250', 'Mobile money',                   'asset',     false, 'mobile_money'),
        (p_church_id, '1300', 'Receivables and advances',       'asset',     false, 'receivables'),
        (p_church_id, '1500', 'Fixed assets',                   'asset',     false, 'fixed_assets'),
        (p_church_id, '2000', 'Liabilities',                    'liability', true,  NULL),
        (p_church_id, '2100', 'Due to Conference - Tithe',      'liability', false, 'due_conference_tithe'),
        (p_church_id, '2110', 'Due to Conference - Offerings',  'liability', false, 'due_conference_offerings'),
        (p_church_id, '2120', 'Due to Conference - Other',      'liability', false, 'due_conference_other'),
        (p_church_id, '2200', 'Accounts payable',               'liability', false, 'payables'),
        (p_church_id, '3000', 'Fund balances',                  'equity',    true,  NULL),
        (p_church_id, '3100', 'Fund balance',                   'equity',    false, 'fund_balance'),
        (p_church_id, '3900', 'Opening balance equity',         'equity',    false, 'opening_balance'),
        (p_church_id, '4000', 'Income',                         'income',    true,  NULL),
        (p_church_id, '4100', 'Church budget offerings',        'income',    false, 'income_church_budget'),
        (p_church_id, '4200', 'Sabbath School offerings (local)','income',   false, 'income_sabbath_school'),
        (p_church_id, '4300', 'Building fund donations',        'income',    false, 'income_building'),
        (p_church_id, '4400', 'Department income',              'income',    false, 'income_departments'),
        (p_church_id, '4500', 'Welfare / Dorcas donations',     'income',    false, 'income_welfare'),
        (p_church_id, '4900', 'Other income',                   'income',    false, 'income_other'),
        (p_church_id, '5000', 'Expenses',                       'expense',   true,  NULL),
        (p_church_id, '5100', 'Utilities',                      'expense',   false, NULL),
        (p_church_id, '5200', 'Maintenance and repairs',        'expense',   false, NULL),
        (p_church_id, '5300', 'Evangelism',                     'expense',   false, NULL),
        (p_church_id, '5400', 'Department activities',          'expense',   false, NULL),
        (p_church_id, '5500', 'Welfare and community services', 'expense',   false, NULL),
        (p_church_id, '5600', 'Office, printing and supplies',  'expense',   false, NULL),
        (p_church_id, '5700', 'Bank and mobile money charges',  'expense',   false, 'bank_charges'),
        (p_church_id, '5800', 'Transport and travel',           'expense',   false, NULL),
        (p_church_id, '5900', 'Other expenses',                 'expense',   false, NULL)
    ON CONFLICT DO NOTHING;

    -- link leaves to their header by first digit
    UPDATE ledger_accounts c SET parent_id = h.id
    FROM ledger_accounts h
    WHERE c.church_id = p_church_id AND h.church_id = p_church_id
      AND h.is_header AND NOT c.is_header AND c.parent_id IS NULL
      AND left(h.code, 1) = left(c.code, 1);

    INSERT INTO funds (church_id, code, name, fund_class, default_account_id, remit_to_org_id)
    SELECT p_church_id, f.code, f.name, f.cls::fund_class_type,
           (SELECT id FROM ledger_accounts WHERE church_id = p_church_id AND system_tag = f.tag),
           CASE WHEN f.cls = 'conference'
                THEN (SELECT conference_id FROM churches WHERE id = p_church_id) END
    FROM (VALUES
        ('TITHE',      'Tithe',                        'conference',         'due_conference_tithe'),
        ('CONF_OFF',   'Conference offerings',         'conference',         'due_conference_offerings'),
        ('CAMP',       'Camp meeting offering',        'conference',         'due_conference_other'),
        ('LOCAL',      'Local church budget',          'local_unrestricted', 'income_church_budget'),
        ('SS_LOCAL',   'Sabbath School (local)',       'local_restricted',   'income_sabbath_school'),
        ('BUILDING',   'Building fund',                'local_restricted',   'income_building'),
        ('WELFARE',    'Welfare / Dorcas',             'local_restricted',   'income_welfare')
    ) AS f(code, name, cls, tag)
    ON CONFLICT DO NOTHING;
END $$;


-- =============================================================================
-- 8. RLS, audit, grants
-- =============================================================================
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY[
        'fiscal_years', 'accounting_periods', 'ledger_accounts', 'funds',
        'money_accounts', 'money_account_users', 'journal_entries', 'journal_lines',
        'sabbath_closures'
    ] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;

SELECT enable_audit('fiscal_years', 'accounting_periods', 'ledger_accounts', 'funds',
                    'money_accounts', 'money_account_users', 'journal_entries', 'sabbath_closures');

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO app_user;
REVOKE INSERT, UPDATE, DELETE ON organizations, permissions FROM app_user;
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON audit_log FROM app_user;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO app_user;
