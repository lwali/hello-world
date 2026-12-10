-- =============================================================================
-- SDA Church Treasury App — Part 31: what going live and closing the month
-- need. Target: PostgreSQL 14+ (tested on 16). Run after 030.
--
-- Written with the Phase 5 screens: opening balances, the month close, the
-- year end, the Treasurer report and current balances. Closing and reopening a
-- month (part 16) and a year (part 21) were already database steps.
--
-- 1. OPENING BALANCES ARE A DOCUMENT THE TREASURER SIGNS OFF. A church that
--    starts on the system brings its balances from its own books. They are
--    typed as one statement per church: how much of each fund is in each
--    money account on the starting date (save_opening_balances). Nothing is
--    in the ledger while it is a draft. The Treasurer checks the totals per
--    fund and per money account against the books and signs it off
--    (sign_off_opening_balances), which posts ONE opening balance entry:
--      * the money account is debited, for its fund;
--      * a church fund is credited to Opening balance equity (3900);
--      * a conference fund (tithe, conference offerings) is credited to its
--        own Due to Conference account, so what the church held for the
--        conference on the starting date is owed and can be remitted.
--    A fund may start below zero, as the church's books have it (part 12: it
--    then cannot spend until money comes in). A money account may not.
--    A mistake found later is put right by reopening the statement with a
--    reason (reopen_opening_balances): the entry is reversed on its own date
--    and the statement is a draft again.
--    Two new permissions: 'opening_balances.enter' to type the figures and
--    'opening_balances.sign_off' to sign off and to reopen. The Treasurer
--    role holds both; a church can let someone else type under Users and roles.
--    An opening balance entry is posted only this way: journal_posting_check
--    no longer lets one through with 'ledger.post'.
--
-- 2. THE MONTH CLOSE SCREEN. v_accounting_periods gives each month with who
--    closed and reopened it, what stands in the way of closing it
--    (close_blocker: the month has not ended, an earlier month is open, its
--    last Sabbath is not closed) and whether it is the one that can be
--    reopened. accounting_period_open_work(period) counts what is dated in
--    the month and not finished: once the month is closed those cannot be
--    approved or paid on their date. v_fiscal_years does the same for years.
--    The rules stay where they were, in the guards of parts 16 and 21.
--
-- 3. THE TREASURER REPORT (Taarifa ya Mhazini). treasurer_report(from, to):
--    by Sabbath, like every church report. Per fund: what it held at the
--    start, what was collected on each Sabbath of the period (voids taken
--    off on the Sabbath they are reported), what was paid out or remitted,
--    other movements, and what it holds at the end. Needs 'ledger.view'.
--
-- 4. CURRENT BALANCES. current_balances(date): what each fund holds and what
--    is in each money account on a date, by the actual date. 'ledger.view'.
--
-- 5. HOW READY A CHURCH IS TO START. go_live_status(): people on record,
--    staff who have not set a password yet, drawers and the safe, the fiscal
--    year, and the opening balances.
-- =============================================================================


-- =============================================================================
-- 1. OPENING BALANCES
-- =============================================================================
INSERT INTO permissions (code, module, description) VALUES
    ('opening_balances.enter',    'ledger', 'Type the church''s opening balances'),
    ('opening_balances.sign_off', 'ledger', 'Sign off the opening balances, and reopen them')
ON CONFLICT (code) DO NOTHING;

-- New churches: seed_church_roles gives the Treasurer every permission outside
-- administration, so it needs no change. Churches that already exist:
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, p.code
FROM roles r CROSS JOIN (VALUES ('opening_balances.enter'), ('opening_balances.sign_off')) AS p(code)
WHERE r.is_system AND r.name = 'Treasurer'
ON CONFLICT DO NOTHING;

CREATE TABLE opening_balances (
    id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id         uuid NOT NULL REFERENCES churches(id),
    as_of_date        date NOT NULL,                 -- the day the church starts on the system
    status            text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'signed_off')),
    notes             text,
    entered_by        uuid REFERENCES users(id),     -- who typed the figures last
    entered_at        timestamptz,
    signed_off_by     uuid REFERENCES users(id),
    signed_off_at     timestamptz,
    times_signed_off  smallint NOT NULL DEFAULT 0,
    journal_entry_id  uuid,                          -- the entry it posted, while signed off
    reopened_by       uuid REFERENCES users(id),
    reopened_at       timestamptz,
    reopen_reason     text,
    created_at        timestamptz NOT NULL DEFAULT now(),
    UNIQUE (church_id),                              -- one statement per church
    UNIQUE (church_id, id),
    FOREIGN KEY (church_id, journal_entry_id) REFERENCES journal_entries (church_id, id),
    CHECK ((status = 'signed_off') = (journal_entry_id IS NOT NULL))
);

-- How much of one fund is in one money account on the starting date
CREATE TABLE opening_balance_lines (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    church_id           uuid NOT NULL,
    opening_balance_id  uuid NOT NULL,
    fund_id             uuid NOT NULL,
    money_account_id    uuid NOT NULL,
    amount              numeric(14,2) NOT NULL CHECK (amount <> 0),
    UNIQUE (opening_balance_id, fund_id, money_account_id),
    FOREIGN KEY (church_id, opening_balance_id) REFERENCES opening_balances (church_id, id) ON DELETE CASCADE,
    FOREIGN KEY (church_id, fund_id)            REFERENCES funds (church_id, id),
    FOREIGN KEY (church_id, money_account_id)   REFERENCES money_accounts (church_id, id)
);

DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['opening_balances', 'opening_balance_lines'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON %I
                 USING (church_id = current_church_id())
                 WITH CHECK (church_id = current_church_id())', t);
    END LOOP;
END $$;
SELECT enable_audit('opening_balances', 'opening_balance_lines');
-- The app reads them; every change goes through the three steps below.
GRANT SELECT ON opening_balances, opening_balance_lines TO app_user;

-- Type the figures: the starting date and how much of each fund is in each
-- money account. Replaces what was typed before. Nothing reaches the ledger.
--   p_lines  [{"fund_id": "...", "money_account_id": "...", "amount": 250000}, ...]
CREATE OR REPLACE FUNCTION save_opening_balances(p_as_of_date date, p_lines jsonb, p_notes text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c uuid := current_church_id(); ob opening_balances; x record; v_status period_status_type; v_found boolean;
BEGIN
    PERFORM require_church_access();
    IF NOT has_permission('opening_balances.sign_off') THEN
        PERFORM require_permission('opening_balances.enter', 'type the opening balances');
    END IF;
    IF p_as_of_date IS NULL THEN RAISE EXCEPTION 'Give the date the opening balances are for'; END IF;
    IF p_lines IS NULL OR jsonb_typeof(p_lines) <> 'array' THEN
        RAISE EXCEPTION 'Write how much of each fund is in each money account';
    END IF;

    SELECT * INTO ob FROM opening_balances WHERE church_id = c FOR UPDATE;
    IF ob.status = 'signed_off' THEN
        RAISE EXCEPTION 'The opening balances are signed off; reopen them with a reason to change a figure';
    END IF;

    SELECT status INTO v_status FROM accounting_periods
     WHERE church_id = c AND p_as_of_date BETWEEN start_date AND end_date;
    v_found := FOUND;
    IF NOT v_found AND ensure_fiscal_year(c, p_as_of_date) IS NULL THEN
        RAISE EXCEPTION 'No accounting period covers %; create the fiscal year first', p_as_of_date;
    END IF;
    IF v_status = 'closed' THEN
        RAISE EXCEPTION 'Accounting period for % is closed', p_as_of_date;
    END IF;

    IF ob.id IS NULL THEN
        INSERT INTO opening_balances (church_id, as_of_date, notes, entered_by, entered_at)
        VALUES (c, p_as_of_date, nullif(btrim(p_notes), ''), current_app_user_id(), now())
        RETURNING * INTO ob;
    ELSE
        UPDATE opening_balances
           SET as_of_date = p_as_of_date, notes = nullif(btrim(p_notes), ''),
               entered_by = current_app_user_id(), entered_at = now()
         WHERE id = ob.id;
    END IF;

    DELETE FROM opening_balance_lines WHERE opening_balance_id = ob.id;
    FOR x IN SELECT (t.line ->> 'fund_id')::uuid AS fund_id, (t.line ->> 'money_account_id')::uuid AS money_account_id,
                    sum((t.line ->> 'amount')::numeric) AS amount
             FROM jsonb_array_elements(p_lines) AS t(line) GROUP BY 1, 2 LOOP
        CONTINUE WHEN x.amount IS NULL OR x.amount = 0;
        IF NOT EXISTS (SELECT 1 FROM funds WHERE id = x.fund_id AND church_id = c) THEN
            RAISE EXCEPTION 'Fund not found';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM money_accounts WHERE id = x.money_account_id AND church_id = c) THEN
            RAISE EXCEPTION 'Money account not found';
        END IF;
        IF x.amount <> round(x.amount, 2) THEN
            RAISE EXCEPTION 'An amount has at most two decimal places';
        END IF;
        INSERT INTO opening_balance_lines (church_id, opening_balance_id, fund_id, money_account_id, amount)
        VALUES (c, ob.id, x.fund_id, x.money_account_id, x.amount);
    END LOOP;
    RETURN ob.id;
END $$;

-- Sign off: posts the one opening balance entry. Returns its number.
CREATE OR REPLACE FUNCTION sign_off_opening_balances() RETURNS text
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c uuid := current_church_id(); ob opening_balances; v_entry uuid; v_equity uuid; v_number text;
        v_name text; v_amount numeric;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('opening_balances.sign_off', 'sign off the opening balances');
    SELECT * INTO ob FROM opening_balances WHERE church_id = c FOR UPDATE;
    IF ob.id IS NULL OR NOT EXISTS (SELECT 1 FROM opening_balance_lines WHERE opening_balance_id = ob.id) THEN
        RAISE EXCEPTION 'Type the opening balances first; there is nothing to sign off';
    END IF;
    IF ob.status = 'signed_off' THEN RAISE EXCEPTION 'The opening balances are already signed off'; END IF;

    SELECT m.name, sum(l.amount) INTO v_name, v_amount
      FROM opening_balance_lines l JOIN money_accounts m ON m.id = l.money_account_id
     WHERE l.opening_balance_id = ob.id GROUP BY m.name HAVING sum(l.amount) < 0 ORDER BY m.name LIMIT 1;
    IF v_name IS NOT NULL THEN
        RAISE EXCEPTION 'Money account % would start below zero (%); a drawer, safe or bank account cannot hold less than nothing',
            v_name, to_char(v_amount, 'FM999,999,999,990.00');
    END IF;
    SELECT f.code INTO v_name
      FROM opening_balance_lines l JOIN funds f ON f.id = l.fund_id
     WHERE l.opening_balance_id = ob.id AND f.fund_class = 'conference' AND f.default_account_id IS NULL LIMIT 1;
    IF v_name IS NOT NULL THEN RAISE EXCEPTION 'Fund % has no Due to Conference account', v_name; END IF;
    SELECT id INTO v_equity FROM ledger_accounts
     WHERE church_id = c AND system_tag = 'opening_balance' AND NOT is_header;
    IF v_equity IS NULL THEN
        RAISE EXCEPTION 'The chart of accounts has no opening balance account (system tag opening_balance)';
    END IF;

    INSERT INTO journal_entries (church_id, entry_date, source_type, source_id, description)
    VALUES (c, ob.as_of_date, 'opening_balance', ob.id,
            'Opening balances as at ' || to_char(ob.as_of_date, 'DD Mon YYYY'))
    RETURNING id INTO v_entry;
    INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit, memo)
    SELECT c, v_entry, row_number() OVER (ORDER BY x.fund_name, x.account_name, x.side),
           x.account_id, x.fund_id, x.money_account_id, x.debit, x.credit, 'Opening balance'
    FROM (SELECT f.name AS fund_name, m.name AS account_name, 1 AS side, m.ledger_account_id AS account_id,
                 l.fund_id, l.money_account_id, greatest(l.amount, 0) AS debit, greatest(-l.amount, 0) AS credit
            FROM opening_balance_lines l JOIN funds f ON f.id = l.fund_id JOIN money_accounts m ON m.id = l.money_account_id
           WHERE l.opening_balance_id = ob.id
          UNION ALL
          SELECT f.name, m.name, 2, CASE WHEN f.fund_class = 'conference' THEN f.default_account_id ELSE v_equity END,
                 l.fund_id, NULL, greatest(-l.amount, 0), greatest(l.amount, 0)
            FROM opening_balance_lines l JOIN funds f ON f.id = l.fund_id JOIN money_accounts m ON m.id = l.money_account_id
           WHERE l.opening_balance_id = ob.id) x;
    UPDATE journal_entries SET status = 'posted' WHERE id = v_entry RETURNING entry_number INTO v_number;

    UPDATE opening_balances
       SET status = 'signed_off', journal_entry_id = v_entry, signed_off_by = current_app_user_id(), signed_off_at = now(),
           times_signed_off = times_signed_off + 1, reopened_by = NULL, reopened_at = NULL, reopen_reason = NULL
     WHERE id = ob.id;
    RETURN v_number;
END $$;

-- Reopen: reverses the entry on its own date; the statement is a draft again.
CREATE OR REPLACE FUNCTION reopen_opening_balances(p_reason text) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c uuid := current_church_id(); ob opening_balances;
BEGIN
    PERFORM require_church_access();
    PERFORM require_permission('opening_balances.sign_off', 'reopen the opening balances');
    IF nullif(btrim(p_reason), '') IS NULL THEN RAISE EXCEPTION 'Give a reason for reopening the opening balances'; END IF;
    SELECT * INTO ob FROM opening_balances WHERE church_id = c FOR UPDATE;
    IF ob.id IS NULL OR ob.status <> 'signed_off' THEN RAISE EXCEPTION 'The opening balances are not signed off'; END IF;

    PERFORM set_config('app.opening_balances_step', 'on', true);
    PERFORM reverse_journal_entry(ob.journal_entry_id, btrim(p_reason), ob.as_of_date, 'reversal');
    PERFORM set_config('app.opening_balances_step', 'off', true);
    UPDATE opening_balances
       SET status = 'draft', journal_entry_id = NULL,
           reopened_by = current_app_user_id(), reopened_at = now(), reopen_reason = btrim(p_reason)
     WHERE id = ob.id;
END $$;

-- Replaces part 17's check. The only change: an opening balance entry is
-- posted by signing off the opening balances, and reversed by reopening them.
CREATE OR REPLACE FUNCTION journal_posting_check(e journal_entries) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_me uuid := current_app_user_id(); o journal_entries;
BEGIN
    CASE e.source_type::text
    WHEN 'manual', 'year_end' THEN
        PERFORM require_permission('ledger.post', 'post a journal entry');
    WHEN 'opening_balance' THEN
        PERFORM require_permission('opening_balances.sign_off', 'sign off the opening balances');
        IF NOT EXISTS (SELECT 1 FROM opening_balances b WHERE b.id = e.source_id AND b.church_id = e.church_id
                       AND b.status = 'draft') THEN
            RAISE EXCEPTION 'An opening balance entry is posted only by signing off the opening balances';
        END IF;
    WHEN 'reversal' THEN
        SELECT * INTO o FROM journal_entries x WHERE x.id = e.reverses_entry_id AND x.church_id = e.church_id;
        IF o.id IS NULL OR o.status <> 'posted' OR o.reversed_by_entry_id IS NOT NULL THEN
            RAISE EXCEPTION 'A reversal names a posted entry that is not reversed yet';
        END IF;
        IF o.source_type = 'manual' THEN
            PERFORM require_permission('ledger.post', 'reverse a journal entry');
        ELSIF o.source_type = 'opening_balance' THEN
            PERFORM require_permission('opening_balances.sign_off', 'reopen the opening balances');
            IF coalesce(current_setting('app.opening_balances_step', true), '') <> 'on' THEN
                RAISE EXCEPTION 'The opening balance entry is taken back only by reopening the opening balances';
            END IF;
        ELSIF o.source_type = 'fund_transfer' THEN
            PERFORM require_permission('funds.transfer.approve', 'reverse a move between funds');
            IF NOT void_request_waiting(ARRAY['fund_transfer'], o.source_id) THEN
                RAISE EXCEPTION 'A fund transfer is reversed only by approving a reversal request from someone else';
            END IF;
        ELSIF o.source_type = 'transfer' THEN
            PERFORM require_permission('transfers.approve', 'reverse a transfer between money accounts');
            IF NOT void_request_waiting(ARRAY['money_transfer'], o.source_id) THEN
                RAISE EXCEPTION 'A transfer is reversed only by approving a reversal request from someone else';
            END IF;
        ELSE
            RAISE EXCEPTION 'A receipt or payment is voided through its own step, not reversed';
        END IF;
    WHEN 'receipt' THEN
        PERFORM require_permission('receipts.create', 'issue a receipt');
        IF NOT EXISTS (SELECT 1 FROM receipts r WHERE r.id = e.source_id AND r.church_id = e.church_id
                       AND r.status = 'draft') THEN
            RAISE EXCEPTION 'A receipt entry is posted only by issuing a draft receipt (post_receipt)';
        END IF;
    WHEN 'receipt_void' THEN
        PERFORM require_permission('receipts.void.approve', 'approve a receipt void');
        IF NOT EXISTS (SELECT 1 FROM receipts r WHERE r.id = e.source_id AND r.church_id = e.church_id
                       AND r.status = 'void_requested' AND r.journal_entry_id = e.reverses_entry_id
                       AND r.void_requested_by IS DISTINCT FROM v_me) THEN
            RAISE EXCEPTION 'A receipt is voided only by approving its void request, by someone other than the requester';
        END IF;
    WHEN 'payment' THEN
        IF NOT (has_permission('payments.create') OR has_permission('payments.approve')) THEN
            PERFORM require_permission('payments.create', 'pay a voucher');
        END IF;
        IF NOT EXISTS (SELECT 1 FROM payments p WHERE p.id = e.source_id AND p.church_id = e.church_id
                       AND p.status = 'approved') THEN
            RAISE EXCEPTION 'A payment entry is posted only by paying an approved voucher (post_payment)';
        END IF;
    WHEN 'payment_void' THEN
        PERFORM require_permission('payments.approve', 'void a payment');
        IF NOT EXISTS (SELECT 1 FROM payments p WHERE p.id = e.source_id AND p.church_id = e.church_id
                       AND p.status = 'paid')
           OR NOT void_request_waiting(ARRAY['payment', 'payment_line'], NULL, e.source_id) THEN
            RAISE EXCEPTION 'A paid voucher is voided only by approving a void request from someone else';
        END IF;
    WHEN 'transfer' THEN
        PERFORM require_permission('transfers.approve', 'approve a transfer between money accounts');
        IF NOT EXISTS (SELECT 1 FROM money_transfers t WHERE t.id = e.source_id AND t.church_id = e.church_id
                       AND t.status = 'pending_approval' AND t.requested_by IS DISTINCT FROM v_me) THEN
            RAISE EXCEPTION 'A transfer is posted only by approving it, by someone other than the requester';
        END IF;
    WHEN 'fund_transfer' THEN
        PERFORM require_permission('funds.transfer.approve', 'approve moving money between funds');
        IF NOT EXISTS (SELECT 1 FROM fund_transfers t WHERE t.id = e.source_id AND t.church_id = e.church_id
                       AND t.status = 'pending_approval' AND t.requested_by IS DISTINCT FROM v_me) THEN
            RAISE EXCEPTION 'A fund transfer is posted only by approving it, by someone other than the requester';
        END IF;
    ELSE
        RAISE EXCEPTION 'Journal source % has no posting step', e.source_type;
    END CASE;
END $$;

-- The statement with the names and totals the screen shows
CREATE VIEW v_opening_balances WITH (security_invoker = true) AS
SELECT b.church_id, b.id, b.as_of_date, b.status, b.notes, b.times_signed_off,
       b.entered_by, eu.full_name AS entered_by_name, b.entered_at,
       b.signed_off_by, su.full_name AS signed_off_by_name, b.signed_off_at,
       b.journal_entry_id, e.entry_number,
       b.reopened_by, ru.full_name AS reopened_by_name, b.reopened_at, b.reopen_reason,
       (SELECT coalesce(sum(l.amount), 0) FROM opening_balance_lines l WHERE l.opening_balance_id = b.id) AS total_amount,
       (SELECT count(*) FROM opening_balance_lines l WHERE l.opening_balance_id = b.id) AS lines_count
FROM opening_balances b
LEFT JOIN users eu ON eu.id = b.entered_by
LEFT JOIN users su ON su.id = b.signed_off_by
LEFT JOIN users ru ON ru.id = b.reopened_by
LEFT JOIN journal_entries e ON e.id = b.journal_entry_id;


-- =============================================================================
-- 2. THE MONTH CLOSE AND THE YEAR END, FOR THE SCREEN
-- =============================================================================
CREATE VIEW v_accounting_periods WITH (security_invoker = true) AS
SELECT p.church_id, p.id, p.fiscal_year_id, y.name AS fiscal_year, y.status AS fiscal_year_status,
       p.period_no, p.start_date, p.end_date, p.status,
       p.closed_by, cu.full_name AS closed_by_name, p.closed_at, p.times_closed, p.close_notes,
       p.reopened_by, ru.full_name AS reopened_by_name, p.reopened_at, p.reopen_reason,
       s.last_sabbath,
       -- what stands in the way of closing it, in the order the guard of part 16 asks
       CASE WHEN p.status = 'closed' THEN NULL
            WHEN church_today(p.church_id) <= p.end_date THEN 'not_ended'
            WHEN EXISTS (SELECT 1 FROM accounting_periods x WHERE x.church_id = p.church_id AND x.status = 'open'
                            AND x.end_date < p.start_date) THEN 'earlier_month'
            WHEN s.last_sabbath >= p.start_date AND NOT sabbath_is_closed(p.church_id, s.last_sabbath) THEN 'sabbath_open'
       END AS close_blocker,
       (p.status = 'closed' AND y.status = 'open'
        AND NOT EXISTS (SELECT 1 FROM accounting_periods x WHERE x.church_id = p.church_id AND x.status = 'closed'
                           AND x.start_date > p.end_date)) AS can_reopen
FROM accounting_periods p
JOIN fiscal_years y ON y.id = p.fiscal_year_id
CROSS JOIN LATERAL (SELECT last_sabbath_on_or_before(p.end_date) AS last_sabbath) s
LEFT JOIN users cu ON cu.id = p.closed_by
LEFT JOIN users ru ON ru.id = p.reopened_by;

-- What is dated in the month and not finished. A transfer is posted on its
-- own date when it is approved and a voucher on its own date when it is
-- paid, so once the month is closed these cannot be finished as they stand.
CREATE OR REPLACE FUNCTION accounting_period_open_work(p_period_id uuid) RETURNS jsonb
LANGUAGE sql STABLE AS $$
    SELECT jsonb_build_object(
        'transfers_waiting', (SELECT count(*) FROM money_transfers t WHERE t.church_id = p.church_id
                                 AND t.status = 'pending_approval' AND t.transfer_date BETWEEN p.start_date AND p.end_date),
        'vouchers_not_paid', (SELECT count(*) FROM payments v WHERE v.church_id = p.church_id
                                 AND v.status IN ('draft', 'pending_approval', 'approved')
                                 AND v.payment_date BETWEEN p.start_date AND p.end_date),
        'fund_moves_waiting', (SELECT count(*) FROM fund_transfers t WHERE t.church_id = p.church_id
                                 AND t.status = 'pending_approval' AND t.transfer_date BETWEEN p.start_date AND p.end_date),
        'batches_open', (SELECT count(*) FROM collection_batches b WHERE b.church_id = p.church_id
                                 AND b.status = 'open' AND b.batch_date BETWEEN p.start_date AND p.end_date),
        'voids_waiting', (SELECT count(*) FROM receipts r WHERE r.church_id = p.church_id
                                 AND r.status = 'void_requested' AND r.receipt_date BETWEEN p.start_date AND p.end_date))
    FROM accounting_periods p WHERE p.id = p_period_id AND p.church_id = current_church_id()
$$;

CREATE VIEW v_fiscal_years WITH (security_invoker = true) AS
SELECT y.church_id, y.id, y.name, y.start_date, y.end_date, y.status,
       y.closed_by, cu.full_name AS closed_by_name, y.closed_at, y.times_closed, y.close_notes,
       y.reopened_by, ru.full_name AS reopened_by_name, y.reopened_at, y.reopen_reason,
       e.entry_number AS year_end_entry,
       m.open_months,
       -- in the order close_fiscal_year (part 21) asks
       CASE WHEN y.status = 'closed' THEN NULL
            WHEN y.end_date >= church_today(y.church_id) THEN 'not_ended'
            WHEN EXISTS (SELECT 1 FROM fiscal_years x WHERE x.church_id = y.church_id AND x.status = 'open'
                            AND x.start_date < y.start_date) THEN 'earlier_year'
            WHEN m.open_months > 0 THEN 'months_open'
       END AS close_blocker,
       (y.status = 'closed'
        AND NOT EXISTS (SELECT 1 FROM fiscal_years x WHERE x.church_id = y.church_id AND x.status = 'closed'
                           AND x.start_date > y.start_date)) AS can_reopen
FROM fiscal_years y
CROSS JOIN LATERAL (SELECT count(*) FILTER (WHERE p.status = 'open') AS open_months
                      FROM accounting_periods p WHERE p.fiscal_year_id = y.id) m
LEFT JOIN users cu ON cu.id = y.closed_by
LEFT JOIN users ru ON ru.id = y.reopened_by
LEFT JOIN journal_entries e ON e.id = y.year_end_entry_id;


-- =============================================================================
-- 3. THE TREASURER REPORT (Taarifa ya Mhazini)
-- =============================================================================
-- By Sabbath (report_date). The opening balances a church signed off inside
-- the period count as held at the start, so its first report starts from its
-- own books.
CREATE OR REPLACE FUNCTION treasurer_report(p_from date, p_to date) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); v jsonb;
BEGIN
    PERFORM require_permission('ledger.view', 'see the Treasurer report');
    IF p_from IS NULL OR p_to IS NULL OR p_to < p_from THEN
        RAISE EXCEPTION 'Give the period of the report, from its first day to its last';
    END IF;
    IF p_to - p_from > 370 THEN RAISE EXCEPTION 'The Treasurer report covers a year at most'; END IF;

    WITH moves AS (
        SELECT l.fund_id, e.report_date,
               CASE WHEN e.source_type IN ('receipt', 'receipt_void') THEN 'collected'
                    WHEN e.source_type IN ('payment', 'payment_void') THEN 'paid'
                    WHEN e.source_type = 'opening_balance' OR o.source_type = 'opening_balance' THEN 'opening'
                    ELSE 'other' END AS kind,
               sum(l.credit - l.debit) AS amount
        FROM journal_lines l
        JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
        JOIN ledger_accounts a ON a.id = l.account_id AND a.account_type <> 'asset'
        LEFT JOIN journal_entries o ON o.id = e.reverses_entry_id
        WHERE l.church_id = c AND l.fund_id IS NOT NULL AND e.report_date <= p_to
        GROUP BY 1, 2, 3
    ), per_fund AS (
        SELECT f.id, f.code, f.name, f.name_local, f.fund_class,
               coalesce(sum(m.amount) FILTER (WHERE m.report_date < p_from OR m.kind = 'opening'), 0) AS held_at_start,
               coalesce(sum(m.amount) FILTER (WHERE m.report_date >= p_from AND m.kind = 'collected'), 0) AS collected,
               coalesce(-sum(m.amount) FILTER (WHERE m.report_date >= p_from AND m.kind = 'paid'), 0) AS paid_out,
               coalesce(sum(m.amount) FILTER (WHERE m.report_date >= p_from AND m.kind = 'other'), 0) AS other,
               coalesce(sum(m.amount), 0) AS held_at_end,
               coalesce((SELECT jsonb_object_agg(s.report_date, s.amount)
                           FROM (SELECT x.report_date, sum(x.amount) AS amount FROM moves x
                                  WHERE x.fund_id = f.id AND x.report_date >= p_from AND x.kind = 'collected'
                                  GROUP BY x.report_date) s), '{}'::jsonb) AS by_sabbath,
               count(m.fund_id) AS moves
        FROM funds f LEFT JOIN moves m ON m.fund_id = f.id
        WHERE f.church_id = c
        GROUP BY f.id, f.code, f.name, f.name_local, f.fund_class, f.is_active
        HAVING f.is_active OR count(m.fund_id) > 0
    )
    SELECT jsonb_build_object(
        'from', p_from, 'to', p_to,
        'sabbaths', coalesce((SELECT jsonb_agg(d::date ORDER BY d)
                                FROM generate_series(next_sabbath(p_from)::timestamp, p_to::timestamp, interval '7 days') d), '[]'::jsonb),
        'closed_through', last_closed_sabbath(c),
        'funds', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'fund_id', id, 'code', code, 'name', name, 'name_local', name_local, 'fund_class', fund_class,
                        'held_at_start', held_at_start, 'by_sabbath', by_sabbath, 'collected', collected,
                        'paid_out', paid_out, 'other', other, 'held_at_end', held_at_end)
                      ORDER BY CASE fund_class WHEN 'conference' THEN 1 WHEN 'local_unrestricted' THEN 2 ELSE 3 END, name)
                    FROM per_fund), '[]'::jsonb))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 4. CURRENT BALANCES
-- =============================================================================
-- What each fund holds and what is in each money account at the end of a day
-- (today when none is given), by the actual date. The two totals agree unless
-- the church holds something outside its money accounts (other_assets).
CREATE OR REPLACE FUNCTION current_balances(p_date date DEFAULT NULL) RETURNS jsonb
LANGUAGE plpgsql STABLE AS $$
DECLARE c uuid := current_church_id(); d date := coalesce(p_date, church_today()); v jsonb;
BEGIN
    PERFORM require_permission('ledger.view', 'see the current balances');
    WITH lines AS (
        SELECT l.fund_id, l.money_account_id, a.account_type, l.debit, l.credit
        FROM journal_lines l
        JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted' AND e.entry_date <= d
        JOIN ledger_accounts a ON a.id = l.account_id
        WHERE l.church_id = c
    )
    SELECT jsonb_build_object(
        'date', d,
        'funds', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'fund_id', f.id, 'code', f.code, 'name', f.name, 'name_local', f.name_local,
                        'fund_class', f.fund_class, 'department', g.name, 'balance', coalesce(b.balance, 0))
                      ORDER BY CASE f.fund_class WHEN 'conference' THEN 1 WHEN 'local_unrestricted' THEN 2 ELSE 3 END, f.name)
                    FROM funds f
                    LEFT JOIN groups g ON g.id = f.owner_group_id
                    LEFT JOIN (SELECT fund_id, sum(credit - debit) AS balance FROM lines
                                WHERE account_type <> 'asset' AND fund_id IS NOT NULL GROUP BY fund_id) b ON b.fund_id = f.id
                    WHERE f.church_id = c AND (f.is_active OR coalesce(b.balance, 0) <> 0)), '[]'::jsonb),
        'accounts', coalesce((SELECT jsonb_agg(jsonb_build_object(
                        'money_account_id', m.id, 'name', m.name, 'kind', m.kind, 'balance', coalesce(b.balance, 0))
                      ORDER BY array_position(ARRAY['cash_drawer', 'safe', 'petty_cash', 'bank', 'mobile_money'], m.kind::text), m.name)
                    FROM money_accounts m
                    LEFT JOIN (SELECT money_account_id, sum(debit - credit) AS balance FROM lines
                                WHERE money_account_id IS NOT NULL GROUP BY money_account_id) b ON b.money_account_id = m.id
                    WHERE m.church_id = c AND (m.is_active OR coalesce(b.balance, 0) <> 0)), '[]'::jsonb),
        'other_assets', coalesce((SELECT sum(debit - credit) FROM lines
                                   WHERE account_type = 'asset' AND money_account_id IS NULL), 0))
      INTO v;
    RETURN v;
END $$;


-- =============================================================================
-- 5. HOW READY A CHURCH IS TO START
-- =============================================================================
CREATE OR REPLACE FUNCTION go_live_status() RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE c uuid := current_church_id(); d date;
BEGIN
    IF c IS NULL THEN RAISE EXCEPTION 'Not your church'; END IF;
    IF NOT (is_platform_admin() OR has_permission('settings.manage') OR has_permission('users.manage')
            OR has_permission('opening_balances.enter') OR has_permission('opening_balances.sign_off')) THEN
        PERFORM require_permission('settings.manage', 'see how ready the church is to start');
    END IF;
    d := church_today(c);
    RETURN jsonb_build_object(
        'today', d,
        'people', (SELECT count(*) FROM people WHERE church_id = c AND is_active),
        'members', (SELECT count(*) FROM people WHERE church_id = c AND is_active AND membership_status = 'member'),
        'people_to_confirm', (SELECT count(*) FROM people WHERE church_id = c AND is_active AND is_provisional),
        'staff', (SELECT count(*) FROM church_users cu JOIN users u ON u.id = cu.user_id
                   WHERE cu.church_id = c AND cu.is_active AND u.is_active),
        'staff_without_password', coalesce((SELECT jsonb_agg(u.full_name ORDER BY u.full_name)
                   FROM church_users cu JOIN users u ON u.id = cu.user_id
                  WHERE cu.church_id = c AND cu.is_active AND u.is_active AND u.password_hash IS NULL), '[]'::jsonb),
        'staff_without_role', coalesce((SELECT jsonb_agg(u.full_name ORDER BY u.full_name)
                   FROM church_users cu JOIN users u ON u.id = cu.user_id
                  WHERE cu.church_id = c AND cu.is_active AND u.is_active
                    AND NOT EXISTS (SELECT 1 FROM church_user_roles r WHERE r.church_id = c AND r.user_id = cu.user_id)), '[]'::jsonb),
        'drawers_with_teller', (SELECT count(*) FROM money_accounts WHERE church_id = c AND is_active
                                   AND kind = 'cash_drawer' AND custodian_user_id IS NOT NULL),
        'safes', (SELECT count(*) FROM money_accounts WHERE church_id = c AND is_active AND kind = 'safe'),
        'bank_accounts', (SELECT count(*) FROM money_accounts WHERE church_id = c AND is_active AND kind IN ('bank', 'mobile_money')),
        'fiscal_year', (SELECT name FROM fiscal_years WHERE church_id = c AND d BETWEEN start_date AND end_date),
        'last_fiscal_year_ends', (SELECT max(end_date) FROM fiscal_years WHERE church_id = c),
        'platform_subscription', church_access() = 'full',
        'opening_balances', coalesce((SELECT jsonb_build_object('status', b.status, 'as_of_date', b.as_of_date,
                                               'total', b.total_amount, 'signed_off_by', b.signed_off_by_name,
                                               'signed_off_at', b.signed_off_at)
                                        FROM v_opening_balances b WHERE b.church_id = c), jsonb_build_object('status', 'none')),
        'first_receipt_date', (SELECT min(receipt_date) FROM receipts WHERE church_id = c AND status <> 'draft'));
END $$;


-- =============================================================================
-- 6. GRANTS
-- =============================================================================
GRANT SELECT ON v_opening_balances, v_accounting_periods, v_fiscal_years TO app_user;
REVOKE EXECUTE ON FUNCTION save_opening_balances(date, jsonb, text), sign_off_opening_balances(),
    reopen_opening_balances(text), accounting_period_open_work(uuid), treasurer_report(date, date),
    current_balances(date), go_live_status() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION save_opening_balances(date, jsonb, text), sign_off_opening_balances(),
    reopen_opening_balances(text), accounting_period_open_work(uuid), treasurer_report(date, date),
    current_balances(date), go_live_status() TO app_user;
