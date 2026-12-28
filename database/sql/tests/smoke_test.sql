-- Smoke test: run on a fresh database after all the numbered parts as a superuser.
-- Sabbath report dates are tested at the end; that part expects to run after Saturday 5 December 2026.
-- Creates roles "tester", "worker" and "member_tester". Lines marked must ERROR are expected to fail.
\set ON_ERROR_STOP 1
\pset footer off
-- The test plays earlier days (28 November, 5 and 6 December 2026) one after another. Where a step
-- needs one of them to be today (a teller receiving again after closing the day, part 57), the check
-- of the date received alone is told so: ALTER FUNCTION receipt_date_refusal ... SET smoke.today.
-- Everywhere else, and for every other rule, today is the real day. Only this test has that setting.
CREATE OR REPLACE FUNCTION church_today(p_church_id uuid DEFAULT current_church_id())
RETURNS date LANGUAGE sql STABLE AS $$
    SELECT coalesce(nullif(current_setting('smoke.today', true), '')::date,
                    (SELECT (now() AT TIME ZONE c.timezone)::date FROM churches c WHERE c.id = p_church_id),
                    current_date)
$$;
-- A teller's Sabbath close (part 61) takes two people: the teller starts it and the Treasurer or the
-- Assistant Treasurer approves it. Where the test only needs a close done, this does both steps:
-- the current user starts the close, church admin C (Assistant Treasurer) approves it, or the
-- Treasurer when C is the teller. Returns the messages released, as the approval does.
CREATE FUNCTION smoke_close(p_counted_cash numeric DEFAULT NULL, p_difference_note text DEFAULT NULL,
                            p_money_transfer_id uuid DEFAULT NULL) RETURNS int
LANGUAGE plpgsql AS $$
DECLARE
    v_me text := current_setting('app.current_user_id');
    v_id uuid;
    v_n  int;
BEGIN
    v_id := close_teller_sabbath(p_money_transfer_id => p_money_transfer_id, p_counted_cash => p_counted_cash,
                                 p_difference_note => p_difference_note);
    PERFORM set_config('app.current_user_id',
                       CASE WHEN v_me = '00000000-0000-0000-0000-0000000000a3'
                            THEN '00000000-0000-0000-0000-0000000000a1' ELSE '00000000-0000-0000-0000-0000000000a3' END, false);
    v_n := approve_teller_close(v_id);
    PERFORM set_config('app.current_user_id', v_me, false);
    RETURN v_n;
END $$;
-- ---------- platform setup (superuser) ----------
INSERT INTO organizations (id, level, name, short_name) VALUES
 ('00000000-0000-0000-0000-0000000000c1', 'conference', 'South-East Conference', 'SEC');
INSERT INTO churches (id, name, code, conference_id, currency_code, default_language) VALUES
 ('00000000-0000-0000-0000-00000000aaaa', 'Temeke SDA', 'temeke', '00000000-0000-0000-0000-0000000000c1', 'TZS', 'sw'),
 ('00000000-0000-0000-0000-00000000bbbb', 'Other SDA',  'other',  '00000000-0000-0000-0000-0000000000c1', 'TZS', 'en');
SELECT setup_church('00000000-0000-0000-0000-00000000aaaa');
SELECT setup_church('00000000-0000-0000-0000-00000000bbbb');
INSERT INTO users (id, username, full_name) VALUES
 ('00000000-0000-0000-0000-0000000000a1', 'treasurer', 'Treasurer A'),
 ('00000000-0000-0000-0000-0000000000a2', 'elder',     'Elder B'),
 ('00000000-0000-0000-0000-0000000000a3', 'admin',     'Church admin C');
INSERT INTO users (id, username, full_name, is_platform_admin) VALUES
 ('00000000-0000-0000-0000-0000000000a4', 'platform',  'Platform operator', true);
-- the platform's generic SMS sender ID
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_default_sms_sender_id('SDA CHURCH');
-- both churches got the 30-day default platform package when they were created (part 7);
-- Temeke also needs an SMS subscription to send SMS: a free trial, assigned by hand
SELECT subscribe_church('00000000-0000-0000-0000-00000000aaaa', 'sms', 'free',
                        current_date - 8, current_date + 22, 'trial') AS sub_a_sms \gset
RESET app.current_user_id;
INSERT INTO church_users (church_id, user_id) VALUES
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000a1'),
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000a2'),
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000a3');
-- The Administrator role has no posting rights (part 26). In this small church, church admin C is
-- also its Assistant Treasurer and an elder.
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-0000000000a3', id FROM roles
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND name IN ('Administrator', 'Assistant Treasurer', 'Pastor / Elder');
-- By default every money approval is the Treasurer's alone (parts 59 and 60). This church has ticked the
-- four approvals for its Pastor / Elder role again, as a church may under Users and roles, so that this
-- test has a second approver for what its Treasurer asks for. The other church keeps the defaults,
-- and they are checked at the end.
INSERT INTO role_permissions (church_id, role_id, permission_code)
SELECT r.church_id, r.id, x.code FROM roles r
 CROSS JOIN (VALUES ('receipts.void.approve'), ('payments.approve'), ('transfers.approve'), ('funds.transfer.approve')) AS x(code)
 WHERE r.church_id = '00000000-0000-0000-0000-00000000aaaa' AND r.name = 'Pastor / Elder';
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-0000000000a1', id FROM roles
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND name = 'Treasurer';
CREATE ROLE tester LOGIN IN ROLE app_user;
CREATE ROLE worker LOGIN IN ROLE notification_worker;

-- ---------- church work as app_user (RLS on) ----------
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT has_permission('receipts.create') AS treasurer_can_receipt, has_permission('users.manage') AS treasurer_can_manage_users;
SELECT create_fiscal_year('2026-01-01') IS NOT NULL AS fy_created;

-- Money accounts are set up by the church's Administrator ('settings.manage', part 24).
-- Teller 1 is the treasurer's drawer: a teller who takes cash must be the custodian of a drawer (part 16)
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO money_accounts (id, church_id, name, kind, ledger_account_id, custodian_user_id)
SELECT '00000000-0000-0000-0000-0000000000d1', current_church_id(), 'Teller 1', 'cash_drawer', id, '00000000-0000-0000-0000-0000000000a1' FROM ledger_accounts WHERE system_tag='cash';
INSERT INTO money_accounts (id, church_id, name, kind, ledger_account_id)
SELECT '00000000-0000-0000-0000-0000000000d2', current_church_id(), 'Main safe', 'safe', id FROM ledger_accounts WHERE system_tag='cash';
INSERT INTO money_accounts (id, church_id, name, kind, ledger_account_id, institution_name)
SELECT '00000000-0000-0000-0000-0000000000d3', current_church_id(), 'NBC current', 'bank', id, 'NBC' FROM ledger_accounts WHERE system_tag='bank';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';

INSERT INTO people (id, church_id, first_name, last_name, date_of_birth, phone_mobile, email, membership_status) VALUES
 ('00000000-0000-0000-0000-000000000e01', current_church_id(), 'Grace',  'Otieno', '1985-03-01', '+255712000001', NULL, 'member'),
 ('00000000-0000-0000-0000-000000000e02', current_church_id(), 'Baraka', 'Otieno', '2015-06-10', NULL, NULL, 'non_member'),
 ('00000000-0000-0000-0000-000000000e03', current_church_id(), 'John',   'Mushi',  '1970-01-01', '+255712000003', 'john@example.org', 'member'),
 ('00000000-0000-0000-0000-000000000e04', current_church_id(), 'Neema',  'Mushi',  '2012-02-02', NULL, NULL, 'member');
INSERT INTO parent_child (church_id, parent_id, child_id) VALUES
 (current_church_id(), '00000000-0000-0000-0000-000000000e01', '00000000-0000-0000-0000-000000000e02'),
 (current_church_id(), '00000000-0000-0000-0000-000000000e03', '00000000-0000-0000-0000-000000000e04');

\echo '--- type-ahead people search (search_people)'
INSERT INTO people (id, church_id, member_number, first_name, middle_name, last_name, maiden_name, phone_mobile, membership_status) VALUES
 ('00000000-0000-0000-0000-000000000e05', current_church_id(), 'T-0123', 'Juma',   'Hassan', 'Mwakalinga', NULL,       '0754 111 222',     'member'),
 ('00000000-0000-0000-0000-000000000e06', current_church_id(), 'T-0124', 'Rehema', 'Juma',   'Kileo',      'Mwakyusa', '+255 713 555 444', 'member'),
 ('00000000-0000-0000-0000-000000000e07', current_church_id(), NULL,     'Julius', NULL,     'Mwita',      NULL,       NULL,               'removed');
-- expect: Juma Mwakalinga first (name_start), then Rehema Kileo (maiden name Mwakyusa)
SELECT full_name, match_kind FROM search_people('jum mwa');
-- expect one row each: name_part, similar (misspelt), phone (0713... vs +255 713...), member_number
SELECT 'akali' AS q, full_name, match_kind FROM search_people('akali')
UNION ALL SELECT 'mwakalnga', full_name, match_kind FROM search_people('mwakalnga')
UNION ALL SELECT '0713555',   full_name, match_kind FROM search_people('0713555')
UNION ALL SELECT 't-0123',    full_name, match_kind FROM search_people('t-0123') WHERE match_kind = 'member_number';
-- expect 0 then 1: removed people are hidden unless asked for
SELECT (SELECT count(*) FROM search_people('mwita')) AS mwita_default,
       (SELECT count(*) FROM search_people('mwita', 10, true)) AS mwita_incl_inactive;

-- John wants SMS + email receipts for himself
INSERT INTO notification_preferences (church_id, person_id, event_type, channel) VALUES
 (current_church_id(), '00000000-0000-0000-0000-000000000e03', 'receipt_issued', 'sms'),
 (current_church_id(), '00000000-0000-0000-0000-000000000e03', 'receipt_issued', 'email');
-- Neema's giving goes to an aunt outside the church by email (explicit contact overrides default)
INSERT INTO notification_contacts (church_id, subject_person_id, recipient_name, relationship, channel, address, events)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e04', 'Aunt Rehema', 'guardian', 'email',
        'rehema@example.org', '{receipt_issued,receipt_voided}');

-- Sabbath batch in Teller 1
INSERT INTO collection_batches (id, church_id, batch_date, label, money_account_id)
VALUES ('00000000-0000-0000-0000-0000000000b1', current_church_id(), '2026-11-28', 'Sabbath divine service', '00000000-0000-0000-0000-0000000000d1');


-- Receipt 1: child Baraka, tithe 1,000 + combined offering 2,000
INSERT INTO receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, person_id, total_amount)
VALUES ('00000000-0000-0000-0000-000000000f01', current_church_id(), '2026-11-28', '00000000-0000-0000-0000-0000000000b1',
        '00000000-0000-0000-0000-0000000000d1', 'person', '00000000-0000-0000-0000-000000000e02', 3000);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f01', x.n, c.id, x.amt
FROM (VALUES (1,'TITHE',1000.00),(2,'COMBINED',2000.00)) x(n,code,amt) JOIN giving_categories c ON c.code=x.code;
SELECT post_receipt('00000000-0000-0000-0000-000000000f01') AS receipt_1;

-- Receipt 2: John, combined 1,000.01 (rounding check), by M-Pesa
INSERT INTO receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, person_id, total_amount, payment_method, payment_reference)
VALUES ('00000000-0000-0000-0000-000000000f02', current_church_id(), '2026-11-28', '00000000-0000-0000-0000-0000000000b1',
        '00000000-0000-0000-0000-0000000000d3', 'person', '00000000-0000-0000-0000-000000000e03', 1000.01, 'bank_transfer', 'QWE123');
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f02', 1, id, 1000.01 FROM giving_categories WHERE code='COMBINED';
SELECT post_receipt('00000000-0000-0000-0000-000000000f02') AS receipt_2;

-- Receipt 3: Neema, Sabbath School 500
INSERT INTO receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, person_id, total_amount)
VALUES ('00000000-0000-0000-0000-000000000f03', current_church_id(), '2026-11-28', '00000000-0000-0000-0000-0000000000b1',
        '00000000-0000-0000-0000-0000000000d1', 'person', '00000000-0000-0000-0000-000000000e04', 500);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f03', 1, id, 500 FROM giving_categories WHERE code='SS';
SELECT post_receipt('00000000-0000-0000-0000-000000000f03') AS receipt_3;

-- Loose plate offering, anonymous
INSERT INTO receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, payer_name, total_amount)
VALUES ('00000000-0000-0000-0000-000000000f04', current_church_id(), '2026-11-28', '00000000-0000-0000-0000-0000000000b1',
        '00000000-0000-0000-0000-0000000000d1', 'anonymous', 'Loose offering', 10000);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f04', 1, id, 10000 FROM giving_categories WHERE code='COMBINED';
SELECT post_receipt('00000000-0000-0000-0000-000000000f04') AS receipt_4;

\echo '--- received on Sabbath 28 Nov: reported on that Sabbath, receipt and journal entry alike'
SELECT r.receipt_number, r.receipt_date, r.report_date, e.report_date AS entry_report_date
FROM receipts r JOIN journal_entries e ON e.id = r.journal_entry_id ORDER BY r.receipt_number;

\echo '--- journal lines for receipt 2 (58/42 split of 1000.01)'
SELECT account_code, (SELECT code FROM funds WHERE id=fund_id) fund, debit, credit FROM v_ledger
 WHERE source_id='00000000-0000-0000-0000-000000000f02' ORDER BY line_no;

\echo '--- notification outbox: all held until the teller closes the day'
SELECT reason, channel, audience, recipient_name, recipient_address, language, status, sms_sender_id, payload->>'lines' AS lines
FROM notification_outbox ORDER BY created_at, recipient_address;
-- the worker gets nothing while the day is open
RESET ROLE;
SET ROLE worker;
SELECT count(*) AS claimed_before_close FROM claim_notifications(10);   -- expect 0
RESET ROLE;
SET ROLE tester;

-- Void receipt 3: requested by treasurer, self-approval must fail
SELECT request_receipt_void('00000000-0000-0000-0000-000000000f03', 'wrong category');
\set ON_ERROR_STOP 0
SELECT approve_receipt_void('00000000-0000-0000-0000-000000000f03');
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_receipt_void('00000000-0000-0000-0000-000000000f03') IS NOT NULL AS voided_by_admin;
SELECT receipt_number, status FROM receipts ORDER BY receipt_number;
-- voided before the day closed: the held message is cancelled and no void notice is sent
SELECT count(*) AS void_notifications FROM notification_outbox WHERE event_type='receipt_voided';   -- expect 0
SELECT recipient_address, status, cancelled_reason FROM notification_outbox
 WHERE receipt_id = '00000000-0000-0000-0000-000000000f03';

-- Receipt 5 replaces receipt 3: Neema, combined offering 500, cash, issued by the teller
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, person_id, total_amount, notes)
VALUES ('00000000-0000-0000-0000-000000000f05', current_church_id(), '2026-11-28', '00000000-0000-0000-0000-0000000000b1',
        '00000000-0000-0000-0000-0000000000d1', 'person', '00000000-0000-0000-0000-000000000e04', 500, 'replaces receipt 3');
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f05', 1, id, 500 FROM giving_categories WHERE code='COMBINED';
SELECT post_receipt('00000000-0000-0000-0000-000000000f05') AS receipt_5;

\echo '--- one by one: send receipt 5 now, before the day closes'
\set ON_ERROR_STOP 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a2';
SELECT release_held_notifications('00000000-0000-0000-0000-000000000f05');   -- elder did not issue it: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT release_held_notifications('00000000-0000-0000-0000-000000000f03');   -- voided receipt: must ERROR
\set ON_ERROR_STOP 1
SELECT release_held_notifications('00000000-0000-0000-0000-000000000f05') AS released_one;   -- expect 1

\echo '--- teller closes the Sabbath (part 61): the close waits for approval, and approving it releases the held messages'
\set ON_ERROR_STOP 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a2';
SELECT close_teller_sabbath('00000000-0000-0000-0000-0000000000a1');             -- elder is not a supervisor: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT teller_open_sabbath() AS sabbath_to_close, teller_block_reason() AS blocked;   -- 2026-11-28, and not blocked: these were all recorded this week
\set ON_ERROR_STOP 0
SELECT close_teller_sabbath();                                                   -- cash in the drawer but no count: must ERROR
SELECT close_teller_sabbath(p_counted_cash => 13000);                            -- 500 short and no note: must ERROR
INSERT INTO teller_day_closures (church_id, teller_user_id, business_date, status)
VALUES (current_church_id(), current_app_user_id(), '2026-11-28', 'approved');   -- not through its step: must ERROR
\set ON_ERROR_STOP 1
SELECT close_teller_sabbath(p_counted_cash => 13500) AS closure_a1 \gset
-- expect pending_approval, counted 13500, expected 13500, difference 0, nothing released yet
SELECT business_date, status, times_closed, receipts_count, receipts_total, notifications_released,
       counted_cash, expected_cash, cash_difference FROM teller_day_closures;
SELECT state, sabbath, receipts_count, blocked_reason FROM teller_sabbath_position();   -- pending_approval, 2026-11-28
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, receipt_date, money_account_id, payer_type, total_amount)
VALUES (current_church_id(), church_today(), '00000000-0000-0000-0000-0000000000d1', 'anonymous', 100);   -- the close waits for approval: must ERROR
SELECT close_teller_sabbath(p_counted_cash => 13500);                            -- already waiting: must ERROR
SELECT approve_teller_close(:'closure_a1');                                      -- their own close: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_teller_close(:'closure_a1');                                      -- the elder may not approve a close: must ERROR
\set ON_ERROR_STOP 1
-- sent back with a reason: the receipts are open again; started again and approved by the Assistant Treasurer
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
\set ON_ERROR_STOP 0
SELECT reject_teller_close(:'closure_a1', ' ');                                  -- no reason: must ERROR
\set ON_ERROR_STOP 1
SELECT reject_teller_close(:'closure_a1', 'Count it again with the deacon');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT state, sabbath, receipts_count FROM teller_sabbath_position();            -- open again, 2026-11-28
SELECT close_teller_sabbath(p_counted_cash => 13500) = :'closure_a1' AS same_close_started_again;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_teller_close(:'closure_a1') AS released;                          -- expect 3 (receipt 5 already out)
\set ON_ERROR_STOP 0
SELECT approve_teller_close(:'closure_a1');                                      -- not waiting any more: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT business_date, status, times_closed, receipts_count, receipts_total, notifications_released,
       counted_cash, expected_cash, cash_difference FROM teller_day_closures;
-- what this teller records from now on is reported on the following Sabbath
SELECT receipt_report_date(current_church_id(), '2026-11-28') AS after_the_close;     -- 2026-12-05
SELECT r.notes, o.recipient_address, o.status, o.payload->>'lines' AS lines
FROM notification_outbox o JOIN receipts r ON r.id = o.receipt_id ORDER BY r.receipt_number, o.recipient_address;

\echo '--- message wording is fixed when the message is created'
SELECT recipient_address, rendered_subject, rendered_body FROM notification_outbox
 WHERE receipt_id = '00000000-0000-0000-0000-000000000f02' ORDER BY channel;
-- only a church admin can set the church's own wording; the treasurer cannot
\set ON_ERROR_STOP 0
INSERT INTO notification_templates (church_id, event_type, channel, language, audience, body)
VALUES (current_church_id(), 'receipt_issued', 'sms', 'sw', 'giver', 'NEW WORDING {{receipt_number}}');   -- treasurer: must ERROR
\set ON_ERROR_STOP 1
WITH u AS (UPDATE notification_templates SET body = 'x' WHERE church_id IS NULL RETURNING 1)
SELECT count(*) AS builtins_changed_by_treasurer FROM u;               -- expect 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO notification_templates (church_id, event_type, channel, language, audience, body)
VALUES (current_church_id(), 'receipt_issued', 'sms', 'sw', 'giver', 'NEW WORDING {{receipt_number}}');   -- admin: allowed
WITH u AS (UPDATE notification_templates SET body = 'x' WHERE church_id IS NULL RETURNING 1)
SELECT count(*) AS builtins_changed_by_admin FROM u;               -- expect 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
-- the new wording only affects new messages
SELECT rendered_body LIKE 'Temeke SDA: Asante%' AS old_message_unchanged FROM notification_outbox
 WHERE recipient_address = '+255712000003';
\set ON_ERROR_STOP 0
UPDATE notification_outbox SET rendered_body = 'edited' WHERE recipient_address = '+255712000003';   -- must ERROR
DELETE FROM notification_outbox WHERE recipient_address = '+255712000003';                         -- must ERROR
INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason, recipient_address, payload)
VALUES (current_church_id(), 'general', 'sms', 'giver', 'manual', '+255700000000', '{}');            -- must ERROR
RESET ROLE;
UPDATE notification_outbox SET payload = payload || '{"total":"1.00"}' WHERE recipient_address = '+255712000003';   -- even the owner: must ERROR
SET ROLE tester;
\set ON_ERROR_STOP 1

-- Close batch: cash receipts = 3000 + 10000 + 500 (receipt 3 voided, receipt 2 was paid at the bank)
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT close_collection_batch('00000000-0000-0000-0000-0000000000b1', 13500, '00000000-0000-0000-0000-0000000000a2');

-- Teller -> bank deposit, approved by the church admin
INSERT INTO money_transfers (id, church_id, transfer_date, kind, from_money_account_id, to_money_account_id, amount, reference)
VALUES ('00000000-0000-0000-0000-0000000000a9', current_church_id(), '2026-11-29', 'bank_deposit',
        '00000000-0000-0000-0000-0000000000d1', '00000000-0000-0000-0000-0000000000d3', 13500, 'SLIP-1');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_money_transfer('00000000-0000-0000-0000-0000000000a9') AS transfer_no;

\echo '--- money account balances'
SELECT name, balance FROM v_money_account_balances ORDER BY name;
\echo '--- remittance due before paying'
SELECT code, amount_due FROM v_remittance_due ORDER BY code;

-- Remit tithe + conference offerings for November from the bank
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO payees (id, church_id, name, kind, organization_id)
VALUES ('00000000-0000-0000-0000-0000000000ab', current_church_id(), 'South-East Conference', 'organization', '00000000-0000-0000-0000-0000000000c1');
INSERT INTO payments (id, church_id, payment_date, kind, money_account_id, payee_id, method, reference, total_amount, period_start, period_end, description)
SELECT '00000000-0000-0000-0000-0000000000ac', current_church_id(), '2026-11-30', 'remittance', '00000000-0000-0000-0000-0000000000d3',
       '00000000-0000-0000-0000-0000000000ab', 'bank_transfer', 'TT-9', sum(amount_due), '2026-11-01', '2026-11-30', 'November remittance'
FROM v_remittance_due WHERE amount_due > 0;
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-0000000000ac', row_number() over (order by d.code), f.default_account_id, f.id, d.amount_due
FROM v_remittance_due d JOIN funds f ON f.id = d.fund_id WHERE d.amount_due > 0;
\set ON_ERROR_STOP 0
SELECT approve_payment('00000000-0000-0000-0000-0000000000ac');   -- self-approval: CHECK must fail
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-0000000000ac');
SELECT post_payment('00000000-0000-0000-0000-0000000000ac') AS voucher;
\echo '--- remittance due after paying'
SELECT code, amount_due FROM v_remittance_due ORDER BY code;
\echo '--- fund balances'
SELECT code, balance FROM v_fund_balances WHERE balance <> 0 ORDER BY code;
\echo '--- trial balance must net to 0'
SELECT sum(total_debit) dr, sum(total_credit) cr FROM v_trial_balance;

\echo '--- negative tests (each should ERROR)'
\set ON_ERROR_STOP 0
UPDATE journal_lines SET debit = 1 WHERE line_no = 1;
DELETE FROM journal_entries;
UPDATE receipts SET total_amount = 1 WHERE id = '00000000-0000-0000-0000-000000000f01';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';   -- the Treasurer may post; the entry still has to balance
BEGIN;
INSERT INTO journal_entries (id, church_id, entry_date, description, status)
VALUES ('00000000-0000-0000-0000-0000000000ee', current_church_id(), '2026-11-30', 'unbalanced', 'draft');
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, debit)
SELECT current_church_id(), '00000000-0000-0000-0000-0000000000ee', 1, id, 5 FROM ledger_accounts WHERE code='1100';
UPDATE journal_entries SET status='posted' WHERE id='00000000-0000-0000-0000-0000000000ee';
COMMIT;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
BEGIN;
UPDATE giving_category_allocations SET percentage = 50 WHERE percentage = 58;
COMMIT;
INSERT INTO people (church_id, first_name, last_name) VALUES ('00000000-0000-0000-0000-00000000bbbb', 'X', 'Y');
\set ON_ERROR_STOP 1

\echo '--- tenant isolation: other church sees none of this'
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT (SELECT count(*) FROM receipts) receipts, (SELECT count(*) FROM people) people,
       (SELECT count(*) FROM journal_lines) jl, (SELECT count(*) FROM notification_outbox) outbox,
       (SELECT count(*) FROM ledger_accounts) own_accounts, (SELECT count(*) FROM audit_log) audit_rows;
SELECT count(*) AS search_finds_other_church FROM search_people('juma', 10, true);   -- expect 0
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SELECT count(*) AS audit_rows_church_a FROM audit_log;
INSERT INTO approval_actions (church_id, document_type, document_id, action, comment)
VALUES (current_church_id(), 'payment', '00000000-0000-0000-0000-0000000000ac', 'commented', 'Remitted via TT');
SELECT * FROM user_churches('00000000-0000-0000-0000-0000000000a1');
RESET ROLE;

\echo '--- worker claims and marks'
SET ROLE worker;
WITH c AS (SELECT * FROM claim_notifications(10))
SELECT count(*) AS claimed, count(mark_notification(id, recipient_address <> 'rehema@example.org', 'test', 'm1', 'bounce')) FROM c;
RESET ROLE;
SELECT status, count(*) FROM notification_outbox GROUP BY status ORDER BY status;

\echo '--- resend: the SMS for John to a new number; the bounced email is still retrying so it cannot be resent yet'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
-- the church's own sender ID: the treasurer cannot set it, the admin asks, the platform approves
\set ON_ERROR_STOP 0
SELECT request_sms_sender_id('TEMEKE SDA');                                    -- treasurer: must ERROR
UPDATE users SET is_platform_admin = true WHERE id = current_app_user_id();     -- self-promotion: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT request_sms_sender_id('TEMEKE SDA CHURCH');                             -- over 11 characters: must ERROR
INSERT INTO church_sms_sender_ids (church_id, sender_id, status)
VALUES (current_church_id(), 'TEMEKE', 'approved');                            -- direct write: must ERROR
\set ON_ERROR_STOP 1
SELECT request_sms_sender_id('TEMEKE SDA');
SELECT sms_sender_id_for(current_church_id()) AS while_pending;                -- expect SDA CHURCH
\set ON_ERROR_STOP 0
SELECT review_sms_sender_id(current_church_id(), true);                        -- church admin: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT review_sms_sender_id(current_church_id(), true, 'africastalking');
SELECT sms_sender_id_for(current_church_id()) AS after_approval,               -- expect TEMEKE SDA
       sms_sender_id_for('00000000-0000-0000-0000-00000000bbbb') AS other_church;   -- expect SDA CHURCH
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT resend_notification(id, '+255712999003') IS NOT NULL AS resent
FROM notification_outbox WHERE recipient_address = '+255712000003' AND status = 'sent';
\set ON_ERROR_STOP 0
SELECT resend_notification(id) FROM notification_outbox WHERE recipient_address = 'rehema@example.org' AND status = 'failed';   -- must ERROR
\set ON_ERROR_STOP 1
SELECT o.recipient_address, o.status, o.sms_sender_id, orig.sms_sender_id AS original_sender,
       orig.recipient_address AS resend_of, o.rendered_body = orig.rendered_body AS same_wording
FROM notification_outbox o JOIN notification_outbox orig ON orig.id = o.resend_of;

\echo '--- void after the message went out: the cancellation is sent'
INSERT INTO notification_preferences (church_id, person_id, event_type, channel) VALUES
 (current_church_id(), '00000000-0000-0000-0000-000000000e03', 'receipt_voided', 'sms');
SELECT request_receipt_void('00000000-0000-0000-0000-000000000f02', 'duplicate M-Pesa entry');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_receipt_void('00000000-0000-0000-0000-000000000f02') IS NOT NULL AS voided;
SELECT event_type, channel, recipient_address, status FROM notification_outbox
 WHERE receipt_id = '00000000-0000-0000-0000-000000000f02' ORDER BY event_type, channel, status;   -- 2 sent, the unsent resend cancelled, 1 queued void
RESET ROLE;
\echo '--- expense + budget vs actual'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO budgets (id, church_id, fiscal_year_id, name, status)
SELECT '00000000-0000-0000-0000-0000000000bd', current_church_id(), id, 'Church budget 2026', 'draft' FROM fiscal_years;
INSERT INTO budget_lines (church_id, budget_id, account_id, fund_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-0000000000bd', a.id, f.id, 50000
FROM ledger_accounts a, funds f WHERE a.code='5100' AND f.code='LOCAL';
\set ON_ERROR_STOP 0
UPDATE budgets SET status = 'approved' WHERE id = '00000000-0000-0000-0000-0000000000bd';   -- entered it (part 36): must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';                            -- someone else approves it
UPDATE budgets SET status = 'approved' WHERE id = '00000000-0000-0000-0000-0000000000bd';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO expense_requests (id, church_id, fund_id, description, total_amount, status)
SELECT '00000000-0000-0000-0000-0000000000e9', current_church_id(), id, 'Electricity Nov', 3000, 'submitted' FROM funds WHERE code='LOCAL';
INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, quantity, unit_amount)
SELECT current_church_id(), '00000000-0000-0000-0000-0000000000e9', 1, id, 1, 3000 FROM expense_categories WHERE name='Electricity and water';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
UPDATE expense_requests SET status='approved', decided_by=current_app_user_id(), decided_at=now() WHERE id='00000000-0000-0000-0000-0000000000e9';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO payments (id, church_id, payment_date, money_account_id, method, total_amount, description)
VALUES ('00000000-0000-0000-0000-0000000000e8', current_church_id(), '2026-11-30', '00000000-0000-0000-0000-0000000000d1', 'cash', 3000, 'TANESCO Nov');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, expense_request_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-0000000000e8', 1, c.account_id, c.default_fund_id, '00000000-0000-0000-0000-0000000000e9', 3000
FROM expense_categories c WHERE name='Electricity and water';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-0000000000e8');
\set ON_ERROR_STOP 0
SELECT post_payment('00000000-0000-0000-0000-0000000000e8');   -- teller 1 is empty: must ERROR
\set ON_ERROR_STOP 1
-- the approval is withdrawn, the voucher corrected, and approved again
UPDATE payments SET status = 'draft' WHERE id = '00000000-0000-0000-0000-0000000000e8';
UPDATE payments SET money_account_id = '00000000-0000-0000-0000-0000000000d3' WHERE id = '00000000-0000-0000-0000-0000000000e8';
SELECT approve_payment('00000000-0000-0000-0000-0000000000e8');
SELECT post_payment('00000000-0000-0000-0000-0000000000e8') AS paid_from_bank;
SELECT budget_name, account_code, budgeted, actual FROM v_budget_vs_actual;
SELECT status FROM expense_requests;
SELECT name, balance FROM v_money_account_balances ORDER BY name;

-- =============================================================================
-- Part 7: service subscriptions
-- =============================================================================
\echo '--- subscriptions: every new church has the 30-day default package; only a platform admin can change anything'
RESET ROLE;
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';   -- church admin
\set ON_ERROR_STOP 0
SELECT subscribe_church(current_church_id(), 'whatsapp', 'free');                -- church admin: must ERROR
INSERT INTO church_subscriptions (church_id, service_code) VALUES (current_church_id(), 'whatsapp');   -- direct write: must ERROR
SELECT set_messaging_subscription_rule('send');                                  -- church admin: must ERROR
SELECT set_lapsed_access('full');                                                -- church admin: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';            -- platform admin
SELECT save_service_plan('sms', 'sms-1000', '1,000 SMS a month', 'month', 25000, 'TZS', 1000) IS NOT NULL AS plan_sms;
SELECT id AS sub_b_platform FROM church_subscriptions
 WHERE church_id = '00000000-0000-0000-0000-00000000bbbb' AND service_code = 'platform' \gset
\set ON_ERROR_STOP 0
SELECT subscribe_church('00000000-0000-0000-0000-00000000aaaa', 'platform', 'free');   -- already has one open: must ERROR
SELECT subscribe_church('00000000-0000-0000-0000-00000000aaaa', 'whatsapp', 'no-such'); -- unknown plan: must ERROR
SELECT set_church_subscription_status(:'sub_b_platform', 'suspended');                  -- no reason: must ERROR
SELECT save_service_plan('sms', 'sms-1000', '1,000 SMS a month', 'month', 25000, 'TZS', 1000, NULL, true);   -- SMS default: must ERROR
\set ON_ERROR_STOP 1
\echo '--- platform admin sees every church: both on the default package for 30 days, Temeke on a free SMS trial'
SELECT church_name, service_code, plan_code, status, effective_status, in_service_today,
       ends_on - starts_on + 1 AS days_covered, price
FROM v_church_subscriptions ORDER BY church_name, service_code;
\echo '--- the church sees only its own and the changes in its audit log'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT church_name, service_code, effective_status FROM v_church_subscriptions ORDER BY service_code;   -- 2 rows
SELECT count(*) AS subscription_audit_rows FROM audit_log WHERE table_name = 'church_subscriptions';   -- expect 2 (default package, SMS trial)
SELECT church_has_service(current_church_id(), 'sms')      AS a_has_sms,                             -- expect t
       church_has_service(current_church_id(), 'whatsapp') AS a_has_whatsapp,                        -- expect f
       church_access()                                     AS a_access;                              -- expect full

\echo '--- SMS needs an SMS subscription: blocked while suspended, sent after renewal; rule send lets it through'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_church_subscription_status(:'sub_a_sms', 'suspended', 'trial ended early');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT resend_notification(id) AS resend_suspended FROM notification_outbox
 WHERE recipient_address = '+255712000001' AND status = 'sent' AND resend_of IS NULL \gset
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_messaging_subscription_rule('send');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT resend_notification(id) AS resend_send_rule FROM notification_outbox
 WHERE recipient_address = '+255712000001' AND status = 'sent' AND resend_of IS NULL \gset
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_messaging_subscription_rule('block');
SELECT renew_church_subscription(:'sub_a_sms', current_date + 52, 'paid');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT resend_notification(id) AS resend_after_renewal FROM notification_outbox
 WHERE recipient_address = '+255712000001' AND status = 'sent' AND resend_of IS NULL \gset
-- expect: cancelled 'no active sms subscription', queued, queued
SELECT CASE id WHEN :'resend_suspended' THEN '1 suspended, rule block'
               WHEN :'resend_send_rule' THEN '2 suspended, rule send'
               ELSE '3 renewed, rule block' END AS step, status, cancelled_reason
FROM notification_outbox WHERE id IN (:'resend_suspended', :'resend_send_rule', :'resend_after_renewal') ORDER BY 1;
SELECT channel, service_code, messages, sent, blocked_no_subscription FROM v_messaging_usage ORDER BY channel;

\echo '--- no platform subscription: the church can read but not record anything'
RESET ROLE;
INSERT INTO church_users (church_id, user_id) VALUES ('00000000-0000-0000-0000-00000000bbbb', '00000000-0000-0000-0000-0000000000a1');
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-0000000000a1', id FROM roles
 WHERE church_id = '00000000-0000-0000-0000-00000000bbbb' AND name = 'Clerk';   -- Treasurer A also keeps Other SDA's roll
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
INSERT INTO people (church_id, first_name, last_name) VALUES (current_church_id(), 'Amani', 'Juma');   -- allowed while subscribed
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_church_subscription_status(:'sub_b_platform', 'expired', 'default package used up');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT church_access() AS b_access, (SELECT count(*) FROM people) AS b_people_readable;   -- expect read_only, 1
\set ON_ERROR_STOP 0
INSERT INTO people (church_id, first_name, last_name) VALUES (current_church_id(), 'Neema', 'Juma');   -- locked: must ERROR
UPDATE people SET last_name = 'X' RETURNING id;                                  -- locked: no row is updated (RLS hides it from UPDATE)
SELECT create_fiscal_year('2026-01-01');                                         -- locked: must ERROR
SELECT close_teller_sabbath();                                                   -- locked: must ERROR
\set ON_ERROR_STOP 1
\echo '--- platform admins are never locked out'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
INSERT INTO people (church_id, first_name, last_name) VALUES (current_church_id(), 'Support', 'Fix') RETURNING last_name;
\set ON_ERROR_STOP 0
SELECT set_lapsed_access('none');                                                -- no full lockout: must ERROR
\set ON_ERROR_STOP 1
SELECT renew_church_subscription(:'sub_b_platform', current_date + 365, 'paid for a year');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO people (church_id, first_name, last_name) VALUES (current_church_id(), 'Neema', 'Juma') RETURNING 'unlocked' AS after_renewal;

\echo '--- a church created now gets the default package automatically'
RESET ROLE;
INSERT INTO churches (id, name, code, conference_id, currency_code) VALUES
 ('00000000-0000-0000-0000-00000000cccc', 'New SDA', 'new', '00000000-0000-0000-0000-0000000000c1', 'TZS');
SELECT s.service_code, p.code AS plan, s.status, s.starts_on = current_date AS starts_today, s.ends_on - s.starts_on + 1 AS days
FROM church_subscriptions s JOIN service_plans p ON p.id = s.plan_id
WHERE s.church_id = '00000000-0000-0000-0000-00000000cccc';

\echo '--- SMS credit: units used by SMS that went out, top-up by the platform admin, alert only when low'
RESET ROLE;
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT entry_type, count(*) AS entries, sum(units) AS units FROM sms_credit_ledger GROUP BY entry_type;   -- usage from the SMS sent above
SELECT balance, threshold, is_low FROM sms_credit_status();                       -- below zero: low
\set ON_ERROR_STOP 0
SELECT add_sms_credit(current_church_id(), 500);                                  -- treasurer: must ERROR
INSERT INTO sms_credit_ledger (church_id, entry_type, units, note)
VALUES (current_church_id(), 'adjustment', 1000, 'free units');                   -- direct write: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT add_sms_credit('00000000-0000-0000-0000-00000000aaaa', 150, 'top_up', 'INV-2026-001') AS balance_after_top_up;
\set ON_ERROR_STOP 0
SELECT add_sms_credit('00000000-0000-0000-0000-00000000aaaa', -5, 'adjustment');  -- adjustment without a note: must ERROR
UPDATE sms_credit_ledger SET units = 1;                                           -- even the platform admin: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT balance, threshold, is_low FROM sms_credit_status();                       -- above 100: no alert
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO church_settings (church_id, key, value) VALUES (current_church_id(), 'sms.low_credit_threshold', '200');
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT balance, threshold, is_low FROM sms_credit_status();                       -- church's own threshold 200: alert
-- the queued messages go out: each SMS uses its units
RESET ROLE;
SET ROLE worker;
WITH c AS (SELECT * FROM claim_notifications(10))
SELECT count(*) FILTER (WHERE c.channel = 'sms') AS sms_sent_now             -- expect 3, using 3 units
FROM c, LATERAL (SELECT mark_notification(c.id, true, 'test', 'm2')) m;
RESET ROLE;
SET ROLE tester;
SELECT balance, used_this_month FROM sms_credit_status();
SELECT sms_parts(repeat('a', 160)) AS p160, sms_parts(repeat('a', 161)) AS p161,
       sms_parts(repeat('€', 80)) AS euro80, sms_parts(repeat('ŵ', 70)) AS ucs70, sms_parts(repeat('ŵ', 71)) AS ucs71;
                                                                                  -- expect 1, 2, 1, 1, 2

-- =============================================================================
-- Part 8: teller desk, bulk receipt printing, reconciliation by reference
-- =============================================================================
\echo '--- a teller (not a supervisor) with their own drawer, and an M-Pesa till'
RESET ROLE;
INSERT INTO users (id, username, full_name) VALUES ('00000000-0000-0000-0000-0000000000a5', 'teller2', 'Teller Two');
INSERT INTO church_users (church_id, user_id) VALUES ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000a5');
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-0000000000a5', id FROM roles
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND name = 'Receiver / Teller';
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO money_accounts (id, church_id, name, kind, ledger_account_id, custodian_user_id)
SELECT '00000000-0000-0000-0000-0000000000d5', current_church_id(), 'Teller 2', 'cash_drawer', id, '00000000-0000-0000-0000-0000000000a5'
FROM ledger_accounts WHERE system_tag = 'cash';
-- the Treasurer also takes cash into Teller 2 in this test: the Administrator allows it (part 27)
INSERT INTO money_account_users (church_id, money_account_id, user_id, can_receive)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d5', '00000000-0000-0000-0000-0000000000a1', true);
INSERT INTO money_accounts (id, church_id, name, kind, ledger_account_id, institution_name, account_number)
SELECT '00000000-0000-0000-0000-0000000000d6', current_church_id(), 'M-Pesa till', 'mobile_money', id, 'Vodacom', '555111'
FROM ledger_accounts WHERE system_tag = 'mobile_money';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
UPDATE people SET wants_paper_receipt = false WHERE id = '00000000-0000-0000-0000-000000000e03';  -- John asked to stop paper receipts

SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT has_permission('receipts.print') AS teller_can_print, has_permission('receipts.void.approve') AS teller_is_supervisor;
-- R6 Grace, cash tithe 2,000; R7 John, cash offering 1,000; R8 John, M-Pesa 5,000 with code 'qk 12-345'
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount, payment_method, payment_reference) VALUES
 ('00000000-0000-0000-0000-000000000f06', current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', 2000, 'cash', NULL),
 ('00000000-0000-0000-0000-000000000f07', current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e03', 1000, 'cash', NULL),
 ('00000000-0000-0000-0000-000000000f08', current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d6', 'person', '00000000-0000-0000-0000-000000000e03', 5000, 'mobile_money', 'qk 12-345');
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), x.r::uuid, 1, c.id, x.amt
FROM (VALUES ('00000000-0000-0000-0000-000000000f06', 'TITHE', 2000),
             ('00000000-0000-0000-0000-000000000f07', 'COMBINED', 1000),
             ('00000000-0000-0000-0000-000000000f08', 'TITHE', 5000)) x(r, code, amt)
JOIN giving_categories c ON c.code = x.code;
SELECT post_receipt('00000000-0000-0000-0000-000000000f06') AS r6, post_receipt('00000000-0000-0000-0000-000000000f07') AS r7,
       post_receipt('00000000-0000-0000-0000-000000000f08') AS r8, payment_reference_key FROM receipts WHERE id = '00000000-0000-0000-0000-000000000f08';

\echo '--- the reference is required for anything but cash, and cannot be used twice'
\set ON_ERROR_STOP 0
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount, payment_method, payment_reference)
VALUES ('00000000-0000-0000-0000-000000000f09', current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d6', 'person', '00000000-0000-0000-0000-000000000e03', 700, 'mobile_money', ' - ');
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f09', 1, id, 700 FROM giving_categories WHERE code = 'TITHE';
SELECT post_receipt('00000000-0000-0000-0000-000000000f09');                      -- blank reference: must ERROR
INSERT INTO receipts (church_id, receipt_date, money_account_id, payer_type, person_id, total_amount, payment_method, payment_reference)
VALUES (current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d6', 'person', '00000000-0000-0000-0000-000000000e01', 5000, 'mobile_money', 'QK12345');   -- same code: must ERROR
\set ON_ERROR_STOP 1
DELETE FROM receipts WHERE id = '00000000-0000-0000-0000-000000000f09';           -- the draft is thrown away

\echo '--- teller statement: running balance of Teller 2'
SELECT receipt_number, description, money_in, money_out, balance_before, balance_after
FROM v_money_account_statement WHERE money_account_id = '00000000-0000-0000-0000-0000000000d5'
ORDER BY entry_date, posted_at;
\echo '--- the teller before closing: collected 8,000 (cash 3,000, M-Pesa 5,000), drawer holds 3,000'
SELECT state, sabbath, receipts_count, collected, cash_collected, non_cash_collected, drawer_balance, pending_closure_id
FROM teller_sabbath_position();                                                   -- open, 2026-12-05
SELECT money_account_name, payment_method, receipts_count, collected FROM teller_sabbath_totals();
\set ON_ERROR_STOP 0
SELECT * FROM teller_sabbath_position('00000000-0000-0000-0000-0000000000a1');   -- someone else's: must ERROR
SELECT * FROM teller_sabbath_totals('00000000-0000-0000-0000-0000000000a1');     -- the same: must ERROR
SELECT create_receipt_print_run('2026-12-05', '2026-12-05');                     -- Sabbath not closed yet: must ERROR (nothing to print)
\set ON_ERROR_STOP 1

\echo '--- part 61: the Sabbath passed with receipts not closed, so the teller records nothing until the close is approved'
-- the test plays it by moving the time these receipts were issued back to last week
SELECT current_user AS smoke_role \gset
RESET ROLE;
SET session_replication_role = replica;
UPDATE receipts SET issued_at = issued_at - interval '8 days' WHERE issued_by = '00000000-0000-0000-0000-0000000000a5';
SET session_replication_role = DEFAULT;
SET ROLE :"smoke_role";
SELECT state, blocked_reason LIKE 'Sabbath % has passed and your collections are not closed;%' AS says_why FROM teller_sabbath_position();   -- overdue, t
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, receipt_date, money_account_id, payer_type, total_amount)
VALUES (current_church_id(), church_today(), '00000000-0000-0000-0000-0000000000d5', 'anonymous', 100);   -- past the Sabbath, not closed: must ERROR
\set ON_ERROR_STOP 1
SELECT close_teller_sabbath(p_counted_cash => 3000) AS closure_late \gset
SELECT teller_block_reason() LIKE 'Your Sabbath close for % waits for approval;%' AS still_blocked_until_approved;   -- t
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT reject_teller_close(:'closure_late', 'Shown to the wrong person');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT teller_block_reason() LIKE 'Sabbath % has passed%' AS blocked_again_when_sent_back;                 -- t
\echo '--- the teller closes the Sabbath; the closure keeps cash and non-cash apart'
SELECT smoke_close(3000) AS released;                                            -- counted what the drawer should hold
SELECT teller_block_reason() IS NULL AS records_again_once_approved;             -- t
RESET ROLE;
SET session_replication_role = replica;
UPDATE receipts SET issued_at = issued_at + interval '8 days' WHERE issued_by = '00000000-0000-0000-0000-0000000000a5';
SET session_replication_role = DEFAULT;
SET ROLE :"smoke_role";
SELECT id AS closure_t2 FROM teller_day_closures WHERE teller_user_id = current_app_user_id() \gset
SELECT business_date, status, receipts_count, receipts_total, cash_total, non_cash_total FROM teller_day_closures WHERE id = :'closure_t2';
-- R11: Grace gives again after the close (500 cash): it is not in the close, and it is reported on
-- the following Sabbath. Still the same day, so it may be dated today (parts 57 and 61).
SELECT current_user AS smoke_role \gset
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) SET smoke.today = '2026-12-05';
SET ROLE :"smoke_role";
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
VALUES ('00000000-0000-0000-0000-000000000f11', current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', 500);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f11', 1, id, 500 FROM giving_categories WHERE code = 'COMBINED';
SELECT post_receipt('00000000-0000-0000-0000-000000000f11') AS r11;
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) RESET smoke.today;
SET ROLE :"smoke_role";
SELECT report_date AS r11_reported_on FROM receipts WHERE id = '00000000-0000-0000-0000-000000000f11';   -- 2026-12-12
\echo '--- parts 57 and 61: on a later day the teller cannot date a receipt in the week already closed'
SELECT receipt_date_refusal('2026-12-05') AS refused_on_a_later_day;            -- A receipt cannot be dated 2026-12-05: you have already closed Sabbath 2026-12-05 ...
DO $$ BEGIN
    IF receipt_date_refusal('2026-12-05') IS NULL OR receipt_date_refusal('2026-12-04') IS NULL
       OR receipt_date_refusal('2026-12-06') IS NOT NULL OR receipt_date_refusal(church_today()) IS NOT NULL THEN
        RAISE EXCEPTION 'part 61: a day in a closed week must be refused, and a later day and today allowed';
    END IF;
END $$;
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
VALUES (current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', 100);   -- closed Sabbath: must ERROR
\set ON_ERROR_STOP 1
SELECT state, sabbath, receipts_count, collected
FROM teller_sabbath_position();                                                   -- open / 2026-12-12 / 1 / 500

\echo '--- bulk print by the teller''s closure: everyone but John (opted out); R11 came after the close'
SELECT create_receipt_print_run(p_closure_id => :'closure_t2', p_printer_name => 'Front desk thermal') AS run_1 \gset
SELECT run_number, selection, receipts_count FROM receipt_print_runs WHERE id = :'run_1';
SELECT seq, copy_number, is_reprint, receipt_number, journal_entry_number, member_number, giver_name, lines, total_amount
FROM v_receipt_print_items WHERE run_id = :'run_1' ORDER BY seq;
\echo '--- a receipt share by share: R11, a combined offering of 500, prints as its 58% and its 42% (290 and 210)'
SELECT line_no, share_no, shares_count, category_code, fund_code, trim_scale(percentage) AS pct, amount, line_amount
FROM v_receipt_line_shares WHERE receipt_id = '00000000-0000-0000-0000-000000000f11' ORDER BY line_no, share_no;
DO $$ BEGIN                                                                       -- every issued receipt's shares are what the ledger holds
    IF EXISTS (
        SELECT 1 FROM receipts r WHERE r.status <> 'draft'
           AND (SELECT jsonb_agg(jsonb_build_array(s.fund_id, s.amount) ORDER BY s.line_no, s.share_no)
                  FROM v_receipt_line_shares s WHERE s.receipt_id = r.id)
               IS DISTINCT FROM
               (SELECT jsonb_agg(jsonb_build_array(l.fund_id, l.credit) ORDER BY l.line_no)
                  FROM journal_lines l WHERE l.entry_id = r.journal_entry_id AND l.credit > 0)
    ) THEN RAISE EXCEPTION 'the shares on a receipt differ from what was posted'; END IF;
END $$;
\set ON_ERROR_STOP 0
SELECT create_receipt_print_run(p_closure_id => :'closure_t2');                  -- already printed: must ERROR
SELECT create_receipt_print_run(p_closure_id => :'closure_t2', p_include_printed => true);   -- reprint without reason: must ERROR
SELECT create_receipt_print_run('2026-11-28', '2026-12-05', p_teller_user_id => '00000000-0000-0000-0000-0000000000a1');   -- other teller: must ERROR
INSERT INTO receipt_prints (church_id, receipt_id, run_id, seq, copy_number)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000f07', :'run_1', 9, 1);   -- direct write: must ERROR
\set ON_ERROR_STOP 1
SELECT create_receipt_print_run(p_closure_id => :'closure_t2', p_include_printed => true,
                                p_reprint_reason => 'paper jammed') AS run_2 \gset
SELECT seq, copy_number, is_reprint, receipt_number FROM v_receipt_print_items WHERE run_id = :'run_2';   -- copy 2 of Grace's
-- at the desk: R11 printed once, then a reprint needs a reason
SELECT print_receipt('00000000-0000-0000-0000-000000000f11') AS desk_copy;        -- 1
\set ON_ERROR_STOP 0
SELECT print_receipt('00000000-0000-0000-0000-000000000f11');                     -- reprint without reason: must ERROR
\set ON_ERROR_STOP 1
SELECT print_receipt('00000000-0000-0000-0000-000000000f11', 'giver lost it') AS desk_reprint;   -- 2

\echo '--- the treasurer prints every named receipt (opted out too) for 28 Nov - 5 Dec, all tellers, closed days only'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT create_receipt_print_run('2026-11-28', '2026-12-05', p_which => 'named') AS run_3 \gset
SELECT seq, receipt_number, journal_entry_number, giver_name, payment_method, payment_reference, total_amount
FROM v_receipt_print_items WHERE run_id = :'run_3' ORDER BY seq;
                                                                                  -- not: anonymous R4, voided R2/R3, printed R6/R11
SELECT receipt_number, times_printed, was_reprinted FROM v_receipt_print_status WHERE times_printed > 0 ORDER BY receipt_number;

\echo '--- reconciliation by reference: the M-Pesa statement is loaded and matched'
-- R12: a bank deposit slip SLIP-77 for 20,000 (the statement will show 2,000: typed wrong)
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount, payment_method, payment_reference, payment_reference_date)
VALUES ('00000000-0000-0000-0000-000000000f12', current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d3', 'person', '00000000-0000-0000-0000-000000000e01', 20000, 'bank_transfer', 'SLIP-77', '2026-12-04');
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f12', 1, id, 20000 FROM giving_categories WHERE code = 'TITHE';
SELECT post_receipt('00000000-0000-0000-0000-000000000f12') AS r12;
INSERT INTO statement_lines (church_id, money_account_id, statement_date, description, reference, amount) VALUES
 (current_church_id(), '00000000-0000-0000-0000-0000000000d6', '2026-12-05', 'Payment from JOHN MUSHI', 'QK12345', 5000),
 (current_church_id(), '00000000-0000-0000-0000-0000000000d6', '2026-12-05', 'Payment from 0713xxxxxx', 'ZZ999',   7000),
 (current_church_id(), '00000000-0000-0000-0000-0000000000d3', '2026-12-04', 'Cash deposit', 'slip 77', 2000);
SELECT receipt_number, payment_reference, total_amount, statement_reference, statement_amount, match_status
FROM v_reference_reconciliation ORDER BY receipt_number;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
SELECT match_statement_references('00000000-0000-0000-0000-0000000000d6');         -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT match_statement_references('00000000-0000-0000-0000-0000000000d6') AS matched;   -- 1
SELECT receipt_number, match_status FROM v_reference_reconciliation ORDER BY receipt_number;   -- R8 reconciled, R12 amount_differs
SELECT reference, amount FROM v_statement_lines_without_receipt;                  -- ZZ999 7,000
\echo '--- other church sees none of the new records'
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT (SELECT count(*) FROM receipt_print_runs) runs, (SELECT count(*) FROM receipt_prints) prints,
       (SELECT count(*) FROM sms_credit_ledger) sms_credit, (SELECT count(*) FROM v_money_account_statement) statement;
RESET ROLE;

-- =============================================================================
-- Part 9: member logins, what a member sees, collections a member starts
-- =============================================================================
\echo '--- part 9: logins for Grace and John; a separate database role for the member app'
INSERT INTO users (id, username, phone, full_name) VALUES
 ('00000000-0000-0000-0000-0000000000a6', '+255712000001', '+255712000001', 'Grace Otieno'),
 ('00000000-0000-0000-0000-0000000000a7', '+255712000003', '+255712000003', 'John Mushi');
CREATE ROLE member_tester LOGIN IN ROLE member_app;
-- the member app can run only these definer functions, and reads no table
SELECT p.oid::regprocedure AS member_app_can_run FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = 'public' AND p.prosecdef AND has_function_privilege('member_app', p.oid, 'EXECUTE') ORDER BY 1;
SELECT count(*) AS member_app_table_grants FROM information_schema.role_table_grants
WHERE grantee = 'member_app' AND table_name NOT LIKE 'v\_my\_%';                     -- 0
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';                  -- a teller
\set ON_ERROR_STOP 0
SELECT grant_member_login('00000000-0000-0000-0000-000000000e01', '00000000-0000-0000-0000-0000000000a6');   -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';                  -- the church admin
SELECT grant_member_login('00000000-0000-0000-0000-000000000e01', '00000000-0000-0000-0000-0000000000a6') AS grace_login \gset
SELECT grant_member_login('00000000-0000-0000-0000-000000000e03', '00000000-0000-0000-0000-0000000000a7') AS john_login \gset
\set ON_ERROR_STOP 0
SELECT grant_member_login('00000000-0000-0000-0000-000000000e01', '00000000-0000-0000-0000-0000000000a7');   -- Grace has one: must ERROR
INSERT INTO member_logins (church_id, user_id, person_id)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000a2', '00000000-0000-0000-0000-000000000e05');   -- direct write: must ERROR
\set ON_ERROR_STOP 1
-- a building pledge for Grace, and a teller-only category
INSERT INTO pledge_campaigns (id, church_id, name, category_id, goal_amount, start_date)
SELECT '00000000-0000-0000-0000-00000000c0a1', current_church_id(), 'New roof 2027', id, 5000000, '2026-12-01'
FROM giving_categories WHERE code = 'BUILDING';
INSERT INTO pledges (id, church_id, campaign_id, person_id, amount)
VALUES ('00000000-0000-0000-0000-00000000c0b1', current_church_id(), '00000000-0000-0000-0000-00000000c0a1',
        '00000000-0000-0000-0000-000000000e01', 100000);
UPDATE giving_categories SET member_can_select = false WHERE code = 'CAMP';
SELECT id AS camp_id FROM giving_categories WHERE code = 'CAMP' \gset
-- Grace wants an SMS for her receipts
INSERT INTO notification_preferences (church_id, person_id, event_type, channel)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e01', 'receipt_issued', 'sms');
SELECT count(*) AS journal_entries_before FROM journal_entries \gset

\echo '--- Grace in the member app: only her own records'
RESET ROLE;
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a6';
SELECT church_name, person_name FROM member_churches();
SELECT first_name, last_name, membership_status, phone_mobile FROM v_my_profile;   -- Grace only, not her son Baraka
SELECT count(*) AS my_receipts, sum(total_amount) FILTER (WHERE status = 'issued') AS my_issued_total FROM v_my_receipts;
SELECT year, category_name, total FROM v_my_giving_statement ORDER BY category_name;
SELECT campaign, pledged, paid, outstanding FROM v_my_pledges;
SELECT code FROM v_my_giving_categories ORDER BY sort_order;                         -- no CAMP
\set ON_ERROR_STOP 0
SELECT count(*) FROM receipts;                                                       -- must ERROR
SELECT count(*) FROM people;                                                         -- must ERROR
SELECT close_teller_sabbath();                                                       -- staff function: must ERROR
SELECT post_receipt('00000000-0000-0000-0000-000000000f11');                         -- must ERROR
\set ON_ERROR_STOP 1

\echo '--- Grace submits: M-Pesa ZZ999 (tithe 5,000 + combined 2,000), cash for Sabbath School, a bank slip'
SELECT submit_my_collection(
    jsonb_build_array(
        jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'TITHE'), 'amount', 5000),
        jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'COMBINED'), 'amount', 2000)),
    'mobile_money', 'zz-999', '2026-12-05', 'Paid from my phone') AS mc_mpesa \gset
SELECT submit_my_collection(
    jsonb_build_array(jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'SS'), 'amount', 1000)),
    'cash') AS mc_cash \gset
SELECT submit_my_collection(
    jsonb_build_array(jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'BUILDING'),
                                         'amount', 3000, 'pledge_id', '00000000-0000-0000-0000-00000000c0b1')),
    'bank_transfer', 'SLIP-90', '2026-12-06') AS mc_bank \gset
\set ON_ERROR_STOP 0
SELECT submit_my_collection(jsonb_build_array(jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'TITHE'), 'amount', 100)),
    'mobile_money');                                                                 -- no reference: must ERROR
SELECT submit_my_collection(jsonb_build_array(jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'TITHE'), 'amount', 100)),
    'mobile_money', 'QK12345');                                                      -- already receipted (R8): must ERROR
SELECT submit_my_collection(jsonb_build_array(jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'TITHE'), 'amount', 100)),
    'mobile_money', 'ZZ 999');                                                       -- already waiting: must ERROR
SELECT submit_my_collection(jsonb_build_array(jsonb_build_object('category_id', :'camp_id', 'amount', 100)),
    'cash');                                                                         -- CAMP is teller-only: must ERROR
\set ON_ERROR_STOP 1
SELECT cancel_my_collection(:'mc_cash');                                             -- changed her mind
SELECT payment_method, payment_reference, total_amount, status FROM v_my_collections ORDER BY submitted_at;
\echo '--- another church: Grace has no member access there'
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT (SELECT count(*) FROM v_my_profile) profile, (SELECT count(*) FROM v_my_receipts) receipts,
       (SELECT count(*) FROM v_my_giving_categories) categories;                    -- 0 0 0
\set ON_ERROR_STOP 0
SELECT submit_my_collection('[]', 'cash');                                           -- must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;

\echo '--- nothing reached the ledger or the receipts while pending'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT (SELECT count(*) FROM journal_entries) - :journal_entries_before AS new_journal_entries,   -- 0
       (SELECT count(*) FROM receipts WHERE payment_reference_key IN ('ZZ999', 'SLIP90')) AS receipts_with_those_refs;   -- 0
\echo '--- the teller''s queue: ZZ999 is already on the M-Pesa statement, SLIP-90 is not'
SELECT giver_name, payment_method, payment_reference, total_amount, lines, on_statement,
       statement_money_account_id IS NOT NULL AS statement_account_known, already_receipted
FROM v_member_collections WHERE status = 'pending' ORDER BY submitted_at;
\set ON_ERROR_STOP 0
UPDATE member_collections SET status = 'verified', receipt_id = '00000000-0000-0000-0000-000000000f08'
 WHERE id = :'mc_mpesa';                                                             -- someone else's receipt: must ERROR
UPDATE member_collections SET total_amount = 70000 WHERE id = :'mc_mpesa';          -- must ERROR
INSERT INTO member_collections (church_id, person_id, submitted_by, submitted_by_person_id, payment_method, total_amount)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e01', '00000000-0000-0000-0000-0000000000a5',
        '00000000-0000-0000-0000-000000000e01', 'cash', 10);                         -- must ERROR
SELECT reject_member_collection(:'mc_bank', ' ');                                    -- no reason: must ERROR
SELECT verify_member_collection(:'mc_cash', '00000000-0000-0000-0000-0000000000d5');   -- cancelled: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';                  -- the elder cannot verify
\set ON_ERROR_STOP 0
SELECT verify_member_collection(:'mc_mpesa', '00000000-0000-0000-0000-0000000000d6', p_receipt_date => '2026-12-06');   -- must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT verify_member_collection(:'mc_mpesa', '00000000-0000-0000-0000-0000000000d6', p_receipt_date => '2026-12-06') AS mpesa_receipt;
SELECT reject_member_collection(:'mc_bank', 'SLIP-90 is not on our NBC statement; please check the slip number');
\set ON_ERROR_STOP 0
SELECT verify_member_collection(:'mc_mpesa', '00000000-0000-0000-0000-0000000000d6');   -- already verified: must ERROR
\set ON_ERROR_STOP 1
\echo '--- the verified collection is a normal receipt: split, journal, held messages, teller day, reconciliation'
SELECT r.receipt_number, r.status, r.payment_reference, r.total_amount, r.issued_by = current_app_user_id() AS issued_by_teller,
       (SELECT count(*) FROM journal_lines jl WHERE jl.entry_id = r.journal_entry_id) AS journal_lines,
       (SELECT count(*) FROM notification_outbox o WHERE o.receipt_id = r.id AND o.status = 'held') AS held_messages
FROM receipts r WHERE r.payment_reference_key = 'ZZ999';
SELECT sabbath, receipts_count, collected, cash_collected, non_cash_collected FROM teller_sabbath_position();   -- 2026-12-12 / 2 / 7,500 / 500 / 7,000 (with R11)
-- the teller's close for 12 December comes later; Grace's SMS is sent by hand meanwhile (part 6)
SELECT release_held_notifications(r.id) AS released FROM receipts r WHERE r.payment_reference_key = 'ZZ999';
SELECT reference, amount FROM v_statement_lines_without_receipt;                    -- none: ZZ999 is claimed now
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT match_statement_references('00000000-0000-0000-0000-0000000000d6') AS matched;   -- 1
SELECT receipt_number, payment_reference, match_status FROM v_reference_reconciliation WHERE payment_reference = 'zz-999';
SELECT status, giver_name, total_amount, receipt_number IS NOT NULL AS has_receipt, rejection_reason
FROM v_member_collections ORDER BY submitted_at;
RESET ROLE;

\echo '--- Grace sees the outcome'
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a6';
SELECT payment_reference, total_amount, status, receipt_number IS NOT NULL AS has_receipt, rejection_reason
FROM v_my_collections ORDER BY submitted_at;
SELECT l.category_name, l.amount FROM v_my_receipts r JOIN v_my_receipt_lines l USING (receipt_id)
WHERE r.payment_reference = 'zz-999' ORDER BY l.line_no;
RESET ROLE;

\echo '--- children give through their own login; parents do not see their giving in the app'
INSERT INTO users (id, username, full_name) VALUES ('00000000-0000-0000-0000-0000000000a8', 'baraka.otieno', 'Baraka Otieno');
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
SELECT grant_member_login('00000000-0000-0000-0000-000000000e02', '00000000-0000-0000-0000-0000000000a8') IS NOT NULL AS baraka_login;   -- aged 11
RESET ROLE;
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a8';
SELECT first_name, last_name FROM v_my_profile;                                      -- Baraka
SELECT count(*) AS baraka_receipts FROM v_my_receipts;                               -- his receipt 1
SELECT submit_my_collection(jsonb_build_array(
        jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'TITHE'), 'amount', 200),
        jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'SS'),    'amount', 300)),
    'cash', p_note => 'Envelope at the desk') AS mc_baraka \gset
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a6';                  -- his mother Grace
SELECT (SELECT count(*) FROM v_my_profile) grace_profiles,
       (SELECT count(*) FROM v_my_collections WHERE collection_id = :'mc_baraka') grace_sees_baraka;   -- 1 0
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a7';                  -- John sees only himself, not Neema
SELECT first_name FROM v_my_profile;
SELECT count(*) AS john_sees_grace_collections FROM v_my_collections;               -- 0
RESET ROLE;

\echo '--- the envelope held 400, not 500: the teller corrects it while verifying'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
SELECT verify_member_collection(:'mc_baraka', '00000000-0000-0000-0000-0000000000d5', p_receipt_date => '2026-12-06',
    p_lines => jsonb_build_array(jsonb_build_object('category_id', (SELECT id FROM giving_categories WHERE code = 'TITHE'), 'amount', 400)));   -- no reason: must ERROR
UPDATE member_collections SET status = 'verified', receipt_id = '00000000-0000-0000-0000-000000000f01',
       correction_reason = 'x' WHERE id = :'mc_baraka';                              -- Baraka's receipt 1 from before, not this cash: must ERROR
\set ON_ERROR_STOP 1
SELECT current_user AS smoke_role \gset
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) SET smoke.today = '2026-12-06';   -- still 6 December, the day the teller closed above
SET ROLE :"smoke_role";
SELECT verify_member_collection(:'mc_baraka', '00000000-0000-0000-0000-0000000000d5', p_receipt_date => '2026-12-06',
    p_lines => jsonb_build_array(
        jsonb_build_object('category_id', (SELECT id FROM giving_categories WHERE code = 'TITHE'), 'amount', 200),
        jsonb_build_object('category_id', (SELECT id FROM giving_categories WHERE code = 'SS'),    'amount', 200)),
    p_correction_reason => 'The envelope held 400, not 500') AS baraka_receipt;
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) RESET smoke.today;
SET ROLE :"smoke_role";
SELECT giver_name, total_amount AS entered, received_amount, correction_reason, receipt_number IS NOT NULL AS has_receipt
FROM v_member_collections WHERE collection_id = :'mc_baraka';
RESET ROLE;
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a8';
SELECT total_amount AS entered, status, corrected, received_amount, correction_reason,
       lines -> 1 ->> 'amount' AS entered_ss, received_lines -> 1 ->> 'amount' AS received_ss
FROM v_my_collections WHERE collection_id = :'mc_baraka';
SELECT body FROM v_my_messages ORDER BY created_at;                                  -- the outcome in his chat
RESET ROLE;

\echo '--- a suspended login sees nothing; a lapsed platform subscription leaves members read-only'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
\set ON_ERROR_STOP 0
SELECT set_member_login_status(:'grace_login', 'suspended');                         -- no reason: must ERROR
\set ON_ERROR_STOP 1
SELECT set_member_login_status(:'grace_login', 'suspended', 'phone reported lost');
RESET ROLE;
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a6';
SELECT (SELECT count(*) FROM v_my_profile) profile, (SELECT count(*) FROM v_my_receipts) receipts,
       (SELECT count(*) FROM member_churches()) churches;                            -- 0 0 0
\set ON_ERROR_STOP 0
SELECT cancel_my_collection(:'mc_mpesa');                                            -- suspended: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
SELECT id AS sub_a_platform FROM church_subscriptions
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND service_code = 'platform' \gset
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_church_subscription_status(:'sub_a_platform', 'expired', 'test: lapsed');
RESET app.current_user_id;
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a7';
SELECT church_access() AS john_access, (SELECT count(*) > 0 FROM v_my_profile) AS john_can_read;   -- read_only, t
\set ON_ERROR_STOP 0
SELECT submit_my_collection(jsonb_build_array(jsonb_build_object('category_id', (SELECT category_id FROM v_my_giving_categories WHERE code = 'TITHE'), 'amount', 100)),
    'cash');                                                                         -- read-only: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT renew_church_subscription(:'sub_a_platform', current_date + 365, 'paid');
RESET app.current_user_id;
\echo '--- other church staff see none of the member records'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT (SELECT count(*) FROM member_logins) logins, (SELECT count(*) FROM member_collections) collections,
       (SELECT count(*) FROM member_collection_lines) lines;                        -- 0 0 0
RESET ROLE;

-- =============================================================================
-- Part 10: chat between members and the treasury office
-- =============================================================================
\echo '--- part 10: John cannot post his M-Pesa tithe himself, so he sends the SMS and a photo'
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a7';
SELECT send_my_message('Nimetuma zaka kwa M-Pesa. QL55ABC Confirmed. Tsh15,000.00 sent to SDA TEMEKE 555111',
    '[{"storage_key": "00000000-0000-0000-0000-00000000aaaa/chat/2026/12/ql55abc.jpg", "file_name": "mpesa.jpg",
       "content_type": "image/jpeg", "size_bytes": 245000}]') AS john_msg \gset
\set ON_ERROR_STOP 0
SELECT send_my_message('  ');                                                        -- empty: must ERROR
SELECT send_my_message('see file', '[{"storage_key": "00000000-0000-0000-0000-00000000aaaa/chat/x.exe", "file_name": "x.exe",
       "content_type": "application/x-msdownload", "size_bytes": 1000}]');          -- not an image or PDF: must ERROR
SELECT send_my_message('see file', '[{"storage_key": "00000000-0000-0000-0000-00000000bbbb/chat/x.jpg", "file_name": "x.jpg",
       "content_type": "image/jpeg", "size_bytes": 1000}]');                        -- another church's storage: must ERROR
SELECT send_my_message('hi', '[]', :'mc_mpesa');                                     -- Grace's collection: must ERROR
SELECT count(*) FROM member_messages;                                                -- no table access: must ERROR
\set ON_ERROR_STOP 1
SELECT sender_name, from_me, body IS NOT NULL AS has_text, jsonb_array_length(attachments) AS files FROM v_my_messages;
RESET ROLE;

\echo '--- the treasury office inbox: the elder cannot read it, the teller can'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT (SELECT count(*) FROM v_member_inbox) inbox, (SELECT count(*) FROM member_messages) messages;   -- 0 0
\set ON_ERROR_STOP 0
SELECT reply_to_member((SELECT id FROM member_conversations LIMIT 1), 'hello');     -- must ERROR (finds none, and no permission)
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
-- Grace's conversation already has the outcomes of her own collections (part 9) as system messages
SELECT member_name, status, last_message_from, unread, pending_collections, last_message_preview
FROM v_member_inbox ORDER BY member_name;
SELECT conversation_id AS john_conv FROM v_member_inbox WHERE member_name = 'John Mushi' \gset
SELECT sender_kind, body FROM v_member_messages m JOIN v_member_inbox i USING (conversation_id)
WHERE i.member_name = 'Grace Otieno' ORDER BY m.created_at;
\echo '--- the teller records the receipt from John''s message; the chat gets the receipt number'
SELECT current_user AS smoke_role \gset
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) SET smoke.today = '2026-12-06';
SET ROLE :"smoke_role";
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount,
                      payment_method, payment_reference, member_message_id)
VALUES ('00000000-0000-0000-0000-000000000f20', current_church_id(), '2026-12-06', '00000000-0000-0000-0000-0000000000d6',
        'person', '00000000-0000-0000-0000-000000000e03', 15000, 'mobile_money', 'QL55ABC', :'john_msg');
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000000f20', 1, id, 15000 FROM giving_categories WHERE code = 'TITHE';
SELECT post_receipt('00000000-0000-0000-0000-000000000f20') AS john_receipt;
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) RESET smoke.today;
SET ROLE :"smoke_role";
SELECT reply_to_member(:'john_conv', 'Asante John, tumepokea zaka yako.', p_receipt_id => '00000000-0000-0000-0000-000000000f20') IS NOT NULL AS replied;
SELECT mark_member_conversation_read(:'john_conv');
SELECT set_member_conversation(:'john_conv', 'resolved');
SELECT sender_kind, left(body, 60) AS body, receipt_number, receipts_recorded_from_it, jsonb_array_length(attachments) AS files
FROM v_member_messages WHERE conversation_id = :'john_conv' ORDER BY created_at;
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, money_account_id, payer_type, person_id, total_amount, member_message_id)
SELECT current_church_id(), '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e03', 10, id
FROM member_messages WHERE conversation_id = :'john_conv' AND sender_kind = 'staff';  -- from a staff message: must ERROR
INSERT INTO member_messages (church_id, conversation_id, sender_kind, sender_user_id, body)
VALUES (current_church_id(), :'john_conv', 'staff', current_app_user_id(), 'x');       -- direct write: must ERROR
SELECT open_member_conversation('00000000-0000-0000-0000-000000000e05');             -- no member login: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
\set ON_ERROR_STOP 0
UPDATE member_messages SET body = 'changed' WHERE id = :'john_msg';                  -- even the owner: must ERROR
\set ON_ERROR_STOP 1

\echo '--- John reads the replies'
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a7';
SELECT status, unread FROM v_my_conversation;                                        -- resolved, 2
SELECT sender_name, from_me, left(body, 50) AS body, receipt_number FROM v_my_messages ORDER BY created_at;
SELECT mark_my_conversation_read();
SELECT unread FROM v_my_conversation;                                                -- 0
SELECT receipt_number, total_amount FROM v_my_receipts WHERE payment_reference = 'QL55ABC';
RESET ROLE;
\echo '--- other church sees none of the chat'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT (SELECT count(*) FROM member_conversations) conversations, (SELECT count(*) FROM member_messages) messages,
       (SELECT count(*) FROM member_message_attachments) files;                     -- 0 0 0
RESET ROLE;

-- =============================================================================
-- Part 11: members sign up themselves with a code sent by SMS
-- =============================================================================
\echo '--- part 11: a shared family phone for two new people'
INSERT INTO people (id, church_id, first_name, last_name, phone_mobile, membership_status) VALUES
 ('00000000-0000-0000-0000-000000000e21', '00000000-0000-0000-0000-00000000aaaa', 'Amani',  'Mwita', '+255 700 100 200', 'member'),
 ('00000000-0000-0000-0000-000000000e22', '00000000-0000-0000-0000-00000000aaaa', 'Upendo', 'Mwita', '0700 100 200',     'member');
SET ROLE member_tester;
RESET app.current_church_id;
RESET app.current_user_id;
\echo '--- every request answers the same way: an id, whether or not the number is on file'
SELECT request_member_signup('temeke', '+255 713 555 444') AS r1a \gset
SELECT request_member_signup('temeke', '+255713555444')    AS r1b \gset
SELECT request_member_signup('temeke', '+255713555444')    AS r1  \gset
SELECT request_member_signup('temeke', '+255700100200')    AS r_shared \gset
SELECT request_member_signup('temeke', '+255799999999')    AS r_none \gset
SELECT request_member_signup('temeke', '+255788000111')    AS r_lock \gset
SELECT :'r1' <> :'r1b' AS new_id_each_time;
\set ON_ERROR_STOP 0
SELECT request_member_signup('temeke', '+255713555444');                             -- 4th code in an hour: must ERROR
SELECT request_member_signup('temeke', '0713555444');                                -- not international form: must ERROR
SELECT request_member_signup('nowhere', '+255713555444');                            -- unknown church: must ERROR
SELECT count(*) FROM member_signup_requests;                                         -- must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;

\echo '--- the sender sends only the newest code per number; the text is wiped once sent'
SET ROLE worker;
CREATE TEMP TABLE codes AS SELECT * FROM claim_signup_sms();
SELECT phone, sender_id, regexp_replace(body, '^[0-9]{6}', '######') AS body FROM codes ORDER BY phone;
SELECT count(*) AS marked FROM codes, mark_signup_sms(request_id, true, 'prov-' || left(request_id::text, 4));
RESET ROLE;
SELECT left(body, 6) AS code_r1 FROM codes WHERE request_id = :'r1' \gset
SELECT left(body, 6) AS code_shared FROM codes WHERE request_id = :'r_shared' \gset
SELECT left(body, 6) AS code_none FROM codes WHERE request_id = :'r_none' \gset
SELECT left(body, 6) AS code_lock FROM codes WHERE request_id = :'r_lock' \gset
SELECT lpad(((left(body, 6)::int + 1) % 1000000)::text, 6, '0') AS wrong_r1 FROM codes WHERE request_id = :'r1' \gset
SELECT lpad(((left(body, 6)::int + 1) % 1000000)::text, 6, '0') AS wrong_lock FROM codes WHERE request_id = :'r_lock' \gset
SELECT status, sms_status, count(*) AS requests, count(sms_body) AS texts_kept, count(code_hash) AS hashes,
       bool_and(code_hash IS NULL OR code_hash LIKE '$2a$%') AS hashed_with_bcrypt
FROM member_signup_requests GROUP BY status, sms_status ORDER BY status, sms_status;   -- 2 replaced (expired, not sent); no text kept

\echo '--- Rehema: one match, linked straight away'
SET ROLE member_tester;
SELECT outcome, attempts_left FROM verify_member_signup(:'r1', :'wrong_r1');         -- wrong_code, 4 left
SELECT outcome, person_name, user_id AS rehema_user FROM verify_member_signup(:'r1', :'code_r1',
    '$argon2id$v=19$m=65536,t=3,p=4$c2FsdHNhbHQ$aGFzaGhhc2g', 'Rehema Kileo') \gset
SELECT :'outcome' AS outcome, :'person_name' AS person_name;                         -- linked, Rehema Kileo
SELECT outcome FROM verify_member_signup(:'r1', :'code_r1', NULL);                   -- used once already: expired
SELECT outcome FROM verify_member_signup(:'r1a', '123456', NULL);                    -- replaced: expired
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = :'rehema_user';
SELECT first_name, last_name, member_number FROM v_my_profile;
RESET app.current_church_id;
RESET app.current_user_id;
\echo '--- no match and a shared phone: the same answer, the office decides'
\set ON_ERROR_STOP 0
SELECT * FROM verify_member_signup(:'r_none', :'code_none');                         -- new login needs a password hash: must ERROR
\set ON_ERROR_STOP 1
SELECT outcome, person_name FROM verify_member_signup(:'r_none', :'code_none',
    '$2b$12$abcdefghijklmnopqrstuuJ0s5S1C0mVb2rZJ3uQZ9rJ9t1Q4m6Gm', 'Mgeni Mpya');      -- office_review
SELECT outcome, coalesce(person_name, '-') AS person_name, user_id AS upendo_user FROM verify_member_signup(:'r_shared', :'code_shared',
    '$2b$12$abcdefghijklmnopqrstuuJ0s5S1C0mVb2rZJ3uQZ9rJ9t1Q4m6Gm', 'Upendo Mwita') \gset
SELECT :'outcome' AS outcome, :'person_name' AS person_name;                         -- office_review, - (no name given)
\echo '--- 5 wrong codes lock the request; the right code no longer works'
SELECT outcome, attempts_left FROM verify_member_signup(:'r_lock', :'wrong_lock');   -- wrong_code, 4
SELECT outcome, attempts_left FROM verify_member_signup(:'r_lock', :'wrong_lock');   -- 3
SELECT outcome, attempts_left FROM verify_member_signup(:'r_lock', :'wrong_lock');   -- 2
SELECT outcome, attempts_left FROM verify_member_signup(:'r_lock', :'wrong_lock');   -- 1
SELECT outcome, attempts_left FROM verify_member_signup(:'r_lock', :'wrong_lock');   -- locked, 0
SELECT outcome FROM verify_member_signup(:'r_lock', :'code_lock', '$2b$12$x');      -- expired (locked)
RESET ROLE;

\echo '--- the church office: a teller cannot see the queue; the admin completes one and rejects one'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT count(*) AS teller_sees FROM v_member_signup_requests;                       -- 0
\set ON_ERROR_STOP 0
SELECT complete_member_signup(:'r_shared', '00000000-0000-0000-0000-000000000e22');  -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
SELECT status, phone, claimed_name, jsonb_array_length(phone_matches) AS matches, linked_person_name
FROM v_member_signup_requests ORDER BY created_at;
\set ON_ERROR_STOP 0
SELECT sms_body FROM member_signup_requests;                                         -- the code text: must ERROR
SELECT code_hash FROM member_signup_requests;                                        -- must ERROR
SELECT complete_member_signup(:'r_shared', '00000000-0000-0000-0000-000000000e01');  -- Grace has a login already: must ERROR
\set ON_ERROR_STOP 1
SELECT complete_member_signup(:'r_shared', '00000000-0000-0000-0000-000000000e22');  -- it is Upendo's phone too
SELECT reject_member_signup(:'r_none', 'Nobody by that name in the church; ask them to visit the office');
\set ON_ERROR_STOP 0
SELECT complete_member_signup(:'r_none', '00000000-0000-0000-0000-000000000e05');    -- already rejected: must ERROR
\set ON_ERROR_STOP 1
SELECT status, claimed_name, linked_person_name, review_note FROM v_member_signup_requests ORDER BY created_at;
SELECT p.first_name, ml.source, ml.granted_by IS NULL AS no_office_user
FROM member_logins ml JOIN people p ON p.id = ml.person_id WHERE ml.source = 'self_signup' ORDER BY p.first_name;
SELECT month IS NOT NULL AS has_month, sent, failed, not_sent_expired, members_linked FROM v_signup_sms_usage;   -- 4 sent, 2 linked
\echo '--- a church can turn self sign-up off'
INSERT INTO church_settings (church_id, key, value) VALUES (current_church_id(), 'member_portal.self_signup', 'false');
RESET ROLE;
SET ROLE member_tester;
RESET app.current_church_id;
RESET app.current_user_id;
\set ON_ERROR_STOP 0
SELECT request_member_signup('temeke', '+255766000001');                             -- turned off: must ERROR
\set ON_ERROR_STOP 1
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = :'upendo_user';
SELECT first_name, last_name FROM v_my_profile;                                      -- Upendo, after the office completed it
RESET ROLE;
\echo '--- other church sees none of the sign-ups'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT (SELECT count(*) FROM v_member_signup_requests) requests;                     -- 0
RESET ROLE;

-- =============================================================================
-- Sabbath report dates (parts 3 and 4): every receipt and journal entry is
-- reported on a Sabbath; the treasurer closes each Sabbath's report
-- =============================================================================
\echo '--- the rule: a Sabbath reports on itself, Sunday to Friday on the coming Sabbath'
SELECT d AS day, to_char(d, 'Dy') AS dow, next_sabbath(d) AS report_on
FROM unnest(ARRAY['2026-11-28', '2026-11-29', '2026-12-02', '2026-12-04', '2026-12-30']::date[]) d;
-- the church's own date, not the server's
UPDATE churches SET timezone = 'Africa/Dar_es_Salaam' WHERE id = '00000000-0000-0000-0000-00000000aaaa';
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT church_today() = (now() AT TIME ZONE 'Africa/Dar_es_Salaam')::date AS church_today_is_dar_es_salaam;
\echo '--- the bank deposit (Sun 29 Nov) and the remittance (Mon 30 Nov) went to the Sabbath of 5 Dec'
SELECT source_type, entry_date, report_date FROM journal_entries
 WHERE source_type IN ('transfer', 'payment') ORDER BY entry_date LIMIT 2;
\echo '--- the Sabbath reports before closing (all open)'
SELECT report_date, status, receipts_count, receipts_total, cash_total, non_cash_total, voids_count, voids_total, net_total
FROM v_sabbath_reports WHERE report_date <= '2026-12-05' ORDER BY report_date;

\echo '--- a batch for 5 Dec is still open, so that Sabbath cannot be closed yet'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';   -- teller
INSERT INTO collection_batches (id, church_id, batch_date, label, money_account_id)
VALUES ('00000000-0000-0000-0000-0000000000b9', current_church_id(), '2026-12-05', 'Sabbath 5 Dec, afternoon', '00000000-0000-0000-0000-0000000000d5');
SELECT current_user AS smoke_role \gset
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) SET smoke.today = '2026-12-05';   -- the afternoon of that Sabbath
SET ROLE :"smoke_role";
-- Teller Two has closed this Sabbath, so what they record now goes to 12 December (part 61);
-- the Treasurer, who has not closed it yet, takes the afternoon plate into the teller's drawer.
SELECT receipt_report_date(current_church_id(), '2026-12-05') AS teller_two_would_report_on;   -- 2026-12-12
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, payer_name, total_amount)
VALUES ('00000000-0000-0000-0000-000000005a01', current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000b9',
        '00000000-0000-0000-0000-0000000000d5', 'anonymous', 'Afternoon plate', 3000);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000005a01', 1, id, 3000 FROM giving_categories WHERE code = 'COMBINED';
SELECT post_receipt('00000000-0000-0000-0000-000000005a01') IS NOT NULL AS afternoon_plate;
RESET ROLE;
ALTER FUNCTION receipt_date_refusal(date, uuid) RESET smoke.today;
SET ROLE :"smoke_role";
SELECT report_date FROM receipts WHERE id = '00000000-0000-0000-0000-000000005a01';   -- 2026-12-05
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
SELECT close_sabbath('2026-12-05');                                                   -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';                     -- treasurer
SELECT close_sabbath('2026-12-05');                                                   -- batch not counted: must ERROR
SELECT close_sabbath('2026-12-06');                                                   -- not a Saturday: must ERROR
SELECT close_sabbath(next_sabbath(church_today() + 1));                               -- has not come yet: must ERROR
\set ON_ERROR_STOP 1
SELECT close_collection_batch('00000000-0000-0000-0000-0000000000b9', 3000, '00000000-0000-0000-0000-0000000000a5');
\echo '--- each close needs the one before (parts 16 and 61): the Treasurer''s own receipts for this Sabbath are in no approved close'
SELECT batches_not_counted, teller_days_not_closed FROM v_sabbath_close_blockers WHERE report_date = '2026-12-05';   -- 0, 1
SELECT teller_name, business_date, receipts_not_closed FROM open_teller_days('2026-12-05');
\set ON_ERROR_STOP 0
SELECT close_sabbath('2026-12-05');                                                   -- a Sabbath close is open: must ERROR
\set ON_ERROR_STOP 1
SELECT close_teller_sabbath(p_counted_cash => money_account_balance('00000000-0000-0000-0000-0000000000d1')) AS closure_a1b \gset
\set ON_ERROR_STOP 0
SELECT close_sabbath('2026-12-05');                                                   -- started but not approved: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_teller_close(:'closure_a1b') AS released;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT teller_days_not_closed AS teller_days_left FROM v_sabbath_close_blockers WHERE report_date = '2026-12-05';   -- expect 0
SELECT close_sabbath('2026-12-05', 'Counted and banked') AS closed_sabbath;
\set ON_ERROR_STOP 0
SELECT close_sabbath('2026-12-05');                                                   -- already closed: must ERROR
SELECT close_sabbath('2026-11-28');                                                   -- earlier, closed with it: must ERROR
\set ON_ERROR_STOP 1
SELECT last_closed_sabbath() AS last_closed, sabbath_is_closed(current_church_id(), '2026-11-28') AS nov_28_closed;

\echo '--- after the close: nothing is dated on or before the closed Sabbath (part 57)'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT earliest_receipt_date() AS earliest_date, receipt_date_refusal('2026-12-02') AS a_wednesday_before;   -- 2026-12-06, A receipt cannot be dated 2026-12-02: the report for Sabbath 2026-12-05 is closed ...
DO $$ BEGIN
    IF earliest_receipt_date() <> '2026-12-06' OR receipt_date_refusal('2026-12-05') IS NULL
       OR receipt_date_refusal('2026-12-02') IS NULL OR receipt_date_refusal('2026-11-20') IS NULL
       OR receipt_date_refusal('2026-12-09') IS NOT NULL THEN
        RAISE EXCEPTION 'part 57: a date on or before the closed Sabbath must be refused, and a later one allowed';
    END IF;
END $$;
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
VALUES (current_church_id(), '2026-12-05', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', 700);   -- the closed Sabbath: must ERROR
INSERT INTO receipts (church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
VALUES (current_church_id(), '2026-12-02', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e03', 800);   -- the Wednesday before it: must ERROR
\set ON_ERROR_STOP 1
\echo '--- a late envelope recorded on Tuesday 8 Dec, and a Wednesday 9 Dec gift, both go to 12 Dec'
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount) VALUES
 ('00000000-0000-0000-0000-000000005a02', current_church_id(), '2026-12-08', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', 700),
 ('00000000-0000-0000-0000-000000005a03', current_church_id(), '2026-12-09', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e03', 800);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), x.r::uuid, 1, c.id, x.amt
FROM (VALUES ('00000000-0000-0000-0000-000000005a02', 'TITHE', 700),
             ('00000000-0000-0000-0000-000000005a03', 'COMBINED', 800)) x(r, code, amt)
JOIN giving_categories c ON c.code = x.code;
SELECT post_receipt('00000000-0000-0000-0000-000000005a02') IS NOT NULL AS late_envelope,
       post_receipt('00000000-0000-0000-0000-000000005a03') IS NOT NULL AS wednesday_gift;
SELECT r.receipt_date, r.report_date, e.entry_date, e.report_date AS entry_report_date
FROM receipts r JOIN journal_entries e ON e.id = r.journal_entry_id
WHERE r.id IN ('00000000-0000-0000-0000-000000005a02', '00000000-0000-0000-0000-000000005a03') ORDER BY r.receipt_date DESC;

\echo '--- nothing can be posted to a closed Sabbath, and a report date is always a Saturday'
\set ON_ERROR_STOP 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';   -- the treasurer may post manual entries, but not here
BEGIN;
INSERT INTO journal_entries (id, church_id, entry_date, report_date, description)
VALUES ('00000000-0000-0000-0000-000000005e01', current_church_id(), '2026-12-03', '2026-12-05', 'into a closed Sabbath');
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
SELECT current_church_id(), '00000000-0000-0000-0000-000000005e01', n, a.id, f.id,
       CASE WHEN n = 1 THEN '00000000-0000-0000-0000-0000000000d5'::uuid END, CASE WHEN n = 1 THEN 10 ELSE 0 END, CASE WHEN n = 2 THEN 10 ELSE 0 END
FROM (VALUES (1, '1100'), (2, '4900')) x(n, code) JOIN ledger_accounts a ON a.code = x.code JOIN funds f ON f.code = 'LOCAL';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000005e01';   -- closed Sabbath: must ERROR
ROLLBACK;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
INSERT INTO receipts (church_id, receipt_date, report_date, money_account_id, payer_type, payer_name, total_amount)
VALUES (current_church_id(), '2026-12-07', '2026-12-10', '00000000-0000-0000-0000-0000000000d5', 'anonymous', 'x', 1);   -- Thursday: must ERROR
INSERT INTO journal_entries (church_id, entry_date, report_date, description)
VALUES (current_church_id(), '2026-12-03', '2026-12-10', 'a Thursday');               -- not a Saturday: must ERROR
INSERT INTO sabbath_closures (church_id, report_date) VALUES (current_church_id(), '2026-11-21');   -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
DELETE FROM sabbath_closures;                                                         -- treasurer, still: must ERROR
\set ON_ERROR_STOP 1

\echo '--- reopening: only the latest closed Sabbath, with a reason'
\set ON_ERROR_STOP 0
SELECT reopen_sabbath('2026-12-05', ' ');                                             -- no reason: must ERROR
SELECT reopen_sabbath('2026-11-28', 'wrong week');                                    -- not the latest: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT reopen_sabbath('2026-12-05', 'teller wants it');                               -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT reopen_sabbath('2026-12-05', 'Monday bank deposit of the Sabbath offering');

\echo '--- choosing another Sabbath: Monday 7 Dec bank deposit of last Sabbath''s offering'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
INSERT INTO receipts (id, church_id, receipt_date, report_date, money_account_id, payer_type, payer_name, total_amount,
                      payment_method, payment_reference)
VALUES ('00000000-0000-0000-0000-000000005a04', current_church_id(), '2026-12-07', '2026-12-05', '00000000-0000-0000-0000-0000000000d3',
        'external', 'Youth group, Sabbath 5 Dec', 4000, 'bank_transfer', 'DEP-5512');
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000005a04', 1, id, 4000 FROM giving_categories WHERE code = 'COMBINED';
\set ON_ERROR_STOP 0
SELECT post_receipt('00000000-0000-0000-0000-000000005a04');                          -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT post_receipt('00000000-0000-0000-0000-000000005a04');                          -- administrator, not treasurer: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT post_receipt('00000000-0000-0000-0000-000000005a04');                          -- no reason: must ERROR
\set ON_ERROR_STOP 1
UPDATE receipts SET report_date_reason = 'Deposited Monday; part of the Sabbath 5 Dec offering'
 WHERE id = '00000000-0000-0000-0000-000000005a04';
SELECT post_receipt('00000000-0000-0000-0000-000000005a04') IS NOT NULL AS deposit_receipt;
SELECT r.receipt_date, r.report_date, e.report_date AS entry_report_date, r.report_date_reason,
       u.username AS report_date_set_by
FROM receipts r JOIN journal_entries e ON e.id = r.journal_entry_id JOIN users u ON u.id = r.report_date_set_by
WHERE r.id = '00000000-0000-0000-0000-000000005a04';
-- the treasurer issued that receipt, so the treasurer's own close comes first (parts 16 and 61)
SELECT smoke_close(money_account_balance('00000000-0000-0000-0000-0000000000d1')) AS released;
SELECT close_sabbath('2026-12-05') AS closed_again;
SELECT report_date, status, times_closed, reopen_reason, notes FROM sabbath_closures;

\echo '--- a void after the close is reported on a later Sabbath; the closed report does not change'
SELECT receipts_total AS dec_5_before FROM v_sabbath_reports WHERE report_date = '2026-12-05';
SELECT request_receipt_void('00000000-0000-0000-0000-000000005a01', 'counted twice');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_receipt_void('00000000-0000-0000-0000-000000005a01') IS NOT NULL AS voided;
SELECT e.entry_date = church_today() AS void_dated_today,
       e.report_date = default_report_date(current_church_id(), church_today()) AS void_on_coming_open_sabbath,
       e.report_date > '2026-12-05' AS void_after_closed_sabbath
FROM receipts r JOIN journal_entries e ON e.id = r.void_entry_id WHERE r.id = '00000000-0000-0000-0000-000000005a01';
SELECT report_date, status, receipts_count, receipts_total, voids_total, net_total
FROM v_sabbath_reports WHERE report_date <= '2026-12-05' ORDER BY report_date;

\echo '--- a Wednesday 30 Dec gift: December''s accounting period, Sabbath 2 Jan 2027'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
VALUES ('00000000-0000-0000-0000-000000005a05', current_church_id(), '2026-12-30', '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', 900);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000005a05', 1, id, 900 FROM giving_categories WHERE code = 'TITHE';
SELECT post_receipt('00000000-0000-0000-0000-000000005a05') IS NOT NULL AS dec_30_gift;
SELECT r.receipt_date, r.report_date, fy.name AS fiscal_year, ap.period_no
FROM receipts r JOIN journal_entries e ON e.id = r.journal_entry_id
JOIN accounting_periods ap ON ap.id = e.period_id JOIN fiscal_years fy ON fy.id = ap.fiscal_year_id
WHERE r.id = '00000000-0000-0000-0000-000000005a05';
\echo '--- giving per Sabbath and category (v_giving by report_date)'
SELECT report_date, category_code, sum(amount) AS total FROM v_giving
WHERE report_date BETWEEN '2026-11-28' AND '2026-12-05' GROUP BY 1, 2 ORDER BY 1, 2;

\echo '--- the treasurer moves an issued receipt to another open Sabbath; receipt and journal move together'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a03', '2026-12-19', 'pledge week');   -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a03', '2026-12-19', 'pledge week');   -- administrator: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a03', '2026-12-19', ' ');             -- no reason: must ERROR
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a03', '2026-12-17', 'pledge week');   -- Thursday: must ERROR
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a03', '2026-12-05', 'last week');     -- into a closed Sabbath: must ERROR
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a04', '2026-12-12', 'next week');     -- out of a closed Sabbath: must ERROR
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a01', '2026-12-19', 'next week');     -- voided: must ERROR
UPDATE receipts SET report_date = '2026-12-19' WHERE id = '00000000-0000-0000-0000-000000005a03';       -- not recorded: must ERROR
UPDATE receipts SET total_amount = 1, report_date = '2026-12-19' WHERE id = '00000000-0000-0000-0000-000000005a03';   -- must ERROR
UPDATE journal_entries SET report_date = '2026-12-19'
 WHERE id = (SELECT journal_entry_id FROM receipts WHERE id = '00000000-0000-0000-0000-000000005a03');   -- not recorded: must ERROR
UPDATE journal_entries SET report_date = '2026-12-19' WHERE source_type = 'transfer';                  -- not a receipt: must ERROR
\set ON_ERROR_STOP 1
SELECT move_receipt_report_date('00000000-0000-0000-0000-000000005a03', '2026-12-19', 'Gift for the 19 Dec pledge drive');
SELECT r.receipt_date, r.report_date, e.report_date AS entry_report_date, r.report_date_reason, u.username AS set_by
FROM receipts r JOIN journal_entries e ON e.id = r.journal_entry_id JOIN users u ON u.id = r.report_date_set_by
WHERE r.id = '00000000-0000-0000-0000-000000005a03';
SELECT old_report_date, new_report_date, reason, u.username AS moved_by, moved_at IS NOT NULL AS has_time
FROM receipt_report_date_moves m JOIN users u ON u.id = m.moved_by;
\set ON_ERROR_STOP 0
DELETE FROM receipt_report_date_moves;                                                -- must ERROR
UPDATE receipt_report_date_moves SET reason = 'x';                                    -- must ERROR
\set ON_ERROR_STOP 1

\echo '--- other church sees none of the closures'
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT (SELECT count(*) FROM sabbath_closures) closures, (SELECT count(*) FROM v_sabbath_reports) reports,
       last_closed_sabbath() AS last_closed;                                          -- 0 0 null
RESET ROLE;

-- =============================================================================
-- Part 12: moving money between funds, payer floats, voiding one payment line,
-- fund statement, no negative fund balances
-- =============================================================================
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
\echo '--- two department funds, a second vault holding only their money, and a payer drawer'
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';   -- funds are the Administrator's to add (part 47)
INSERT INTO funds (id, church_id, code, name, fund_class, default_account_id)
SELECT x.id::uuid, current_church_id(), x.code, x.name, 'local_restricted', a.id
FROM (VALUES ('00000000-0000-0000-0000-000000001201', 'MAJENGO',  'Majengo (building)'),
             ('00000000-0000-0000-0000-000000001202', 'MABENCHI', 'Mabenchi (benches)')) x(id, code, name)
CROSS JOIN ledger_accounts a WHERE a.system_tag = 'income_departments';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO money_accounts (id, church_id, name, kind, ledger_account_id)
SELECT '00000000-0000-0000-0000-000000001207', current_church_id(), 'Vault 2', 'safe', id FROM ledger_accounts WHERE system_tag = 'cash';
INSERT INTO money_accounts (id, church_id, name, kind, ledger_account_id, custodian_user_id)
SELECT '00000000-0000-0000-0000-000000001206', current_church_id(), 'Payer 1', 'petty_cash', id, '00000000-0000-0000-0000-0000000000a1'
FROM ledger_accounts WHERE system_tag = 'cash';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
-- 100,000 given to Majengo, kept in Vault 2 (a manual entry that raises a fund is never blocked)
INSERT INTO journal_entries (id, church_id, entry_date, source_type, description)
VALUES ('00000000-0000-0000-0000-000000001210', current_church_id(), church_today(), 'manual', 'Majengo harambee');
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001210', 1, ledger_account_id, '00000000-0000-0000-0000-000000001201', id, 100000, 0
FROM money_accounts WHERE id = '00000000-0000-0000-0000-000000001207';
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, debit, credit)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001210', 2, id, '00000000-0000-0000-0000-000000001201', 0, 100000
FROM ledger_accounts WHERE system_tag = 'income_departments';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000001210';

\echo '--- move 15,000 from Majengo to Mabenchi: asked by the treasurer, approved by the administrator'
SELECT request_fund_transfer('00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-000000001201',
       '00000000-0000-0000-0000-000000001202', 15000, 'Benches for the new hall', church_today(), 'Board 2026/14') AS ft1 \gset
\set ON_ERROR_STOP 0
SELECT approve_fund_transfer(:'ft1');                                                   -- own request: must ERROR
SELECT request_fund_transfer('00000000-0000-0000-0000-000000001207', id, '00000000-0000-0000-0000-000000001202', 100, 'x')
FROM funds WHERE code = 'TITHE';                                                        -- tithe: must ERROR
SELECT request_fund_transfer('00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-000000001201',
       '00000000-0000-0000-0000-000000001202', 500000, 'too much');                     -- more than Majengo has: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT approve_fund_transfer(:'ft1');                                                   -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_fund_transfer(:'ft1') AS fund_transfer_no;
SELECT code, balance FROM v_fund_balances WHERE code IN ('MAJENGO', 'MABENCHI') ORDER BY code;   -- 85000, 15000
SELECT f.code, c.balance FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
WHERE c.money_account_id = '00000000-0000-0000-0000-000000001207' ORDER BY f.code;              -- same, in Vault 2
\set ON_ERROR_STOP 0
UPDATE fund_transfers SET amount = 1 WHERE id = :'ft1';                                 -- posted: must ERROR
DELETE FROM fund_transfers WHERE id = :'ft1';                                           -- must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT request_fund_transfer('00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-000000001201',
       '00000000-0000-0000-0000-000000001202', 1000, 'Not voted yet') AS ft2 \gset
SELECT request_fund_transfer('00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-000000001201',
       '00000000-0000-0000-0000-000000001202', 2000, 'Typed by mistake') AS ft3 \gset
SELECT cancel_fund_transfer(:'ft3');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT reject_fund_transfer(:'ft2', 'Needs a board vote');
SELECT amount, status, rejection_reason FROM fund_transfers ORDER BY requested_at;
SELECT action, comment FROM approval_actions WHERE document_type = 'fund_transfer' ORDER BY id;

\echo '--- payer floats: 50,000 and 10,000 from Vault 2 to Payer 1'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO money_transfers (id, church_id, transfer_date, kind, from_money_account_id, to_money_account_id, amount, description) VALUES
 ('00000000-0000-0000-0000-000000001221', current_church_id(), church_today(), 'float_issue', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-000000001206', 50000, 'Float A'),
 ('00000000-0000-0000-0000-000000001222', current_church_id(), church_today(), 'float_issue', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-000000001206', 10000, 'Float B');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_money_transfer('00000000-0000-0000-0000-000000001221') IS NOT NULL AS float_a,
       approve_money_transfer('00000000-0000-0000-0000-000000001222') IS NOT NULL AS float_b;

\echo '--- one payment batch from float A across two departments (Majengo 44,000, Mabenchi 5,000)'
-- float A carried only 42,500 of Majengo's money into Payer 1; a float is spent across departments,
-- so Majengo can take more of it, as long as Majengo's fund balance stays at or above zero
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO payments (id, church_id, payment_date, money_account_id, method, total_amount, description, float_transfer_id)
VALUES ('00000000-0000-0000-0000-000000001231', current_church_id(), church_today(), '00000000-0000-0000-0000-000000001206', 'cash', 49000, 'Hall works', '00000000-0000-0000-0000-000000001221');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount, description)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001231', x.n, a.id, x.f::uuid, x.amt, x.d
FROM (VALUES (1, '00000000-0000-0000-0000-000000001201', 44000, 'Cement'),
             (2, '00000000-0000-0000-0000-000000001202', 5000,  'Bench timber')) x(n, f, amt, d)
CROSS JOIN ledger_accounts a WHERE a.code = '5400';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-000000001231');
SELECT post_payment('00000000-0000-0000-0000-000000001231') IS NOT NULL AS paid_from_float;
SELECT transfer_number IS NOT NULL AS numbered, payer_money_account, payer_name, issued, paid_out, returned, outstanding, float_status
FROM v_payer_floats ORDER BY issued DESC;                                               -- A: 49000 out, 1000 left
SELECT f.code, c.balance FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
WHERE c.money_account_id = '00000000-0000-0000-0000-000000001206' ORDER BY f.code;      -- 11,000 left in the drawer (floats A and B), still split as the floats came: Majengo 9350, Mabenchi 1650 (part 32)
SELECT code, balance FROM v_fund_balances WHERE code IN ('MAJENGO', 'MABENCHI') ORDER BY code;   -- 41000, 10000: both at or above zero

\echo '--- float limits'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
INSERT INTO payments (church_id, payment_date, money_account_id, method, total_amount, description, float_transfer_id)
VALUES (current_church_id(), church_today(), '00000000-0000-0000-0000-000000001207', 'cash', 100, 'Wrong drawer', '00000000-0000-0000-0000-000000001221');   -- must ERROR
\set ON_ERROR_STOP 1
INSERT INTO payments (id, church_id, payment_date, money_account_id, method, total_amount, description, float_transfer_id)
VALUES ('00000000-0000-0000-0000-000000001232', current_church_id(), church_today(), '00000000-0000-0000-0000-000000001206', 'cash', 12000, 'Sand', '00000000-0000-0000-0000-000000001222');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001232', 1, id, '00000000-0000-0000-0000-000000001201', 12000 FROM ledger_accounts WHERE code = '5400';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-000000001232');
\set ON_ERROR_STOP 0
SELECT post_payment('00000000-0000-0000-0000-000000001232');                            -- float B has 10,000: must ERROR
\set ON_ERROR_STOP 1
UPDATE payments SET status = 'draft', approved_by = NULL WHERE id = '00000000-0000-0000-0000-000000001232';
DELETE FROM payments WHERE id = '00000000-0000-0000-0000-000000001232';
-- a float with money left still cannot pay for a department whose fund is empty
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';     -- funds are the Administrator's to add (part 47)
INSERT INTO funds (id, church_id, code, name, fund_class, default_account_id)
SELECT '00000000-0000-0000-0000-000000001203', current_church_id(), 'WAHITAJI', 'Wahitaji (the needy)', 'local_restricted', id
FROM ledger_accounts WHERE system_tag = 'income_welfare';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO payments (id, church_id, payment_date, money_account_id, method, total_amount, description, float_transfer_id)
VALUES ('00000000-0000-0000-0000-000000001234', current_church_id(), church_today(), '00000000-0000-0000-0000-000000001206', 'cash', 1000, 'Food parcel', '00000000-0000-0000-0000-000000001222');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001234', 1, id, '00000000-0000-0000-0000-000000001203', 1000 FROM ledger_accounts WHERE code = '5500';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
\set ON_ERROR_STOP 0
SELECT approve_payment('00000000-0000-0000-0000-000000001234');                         -- Wahitaji has 0: must ERROR
\set ON_ERROR_STOP 1
DELETE FROM payments WHERE id = '00000000-0000-0000-0000-000000001234';

\echo '--- void one line of the batch (the bench timber), then the rest: one person asks, another approves (part 17)'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
SELECT request_payment_line_void(id, 'Not delivered') FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2;   -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT request_payment_line_void(id, ' ') FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2;              -- no reason: must ERROR
SELECT void_payment_line(id, 'x') FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2;                     -- the one-person function is gone: must ERROR
\set ON_ERROR_STOP 1
SELECT request_payment_line_void(id, 'Timber not delivered') AS vr_line
FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2 \gset
SELECT document_type, document_number, payment_line_no, amount, status, requested_by_name FROM v_void_requests WHERE request_id = :'vr_line';
\set ON_ERROR_STOP 0
SELECT approve_void_request(:'vr_line');                                                -- the requester: must ERROR
SELECT request_payment_void('00000000-0000-0000-0000-000000001231', 'second request');  -- one is already waiting: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT approve_void_request(:'vr_line');                                                -- teller, no permission: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT reject_void_request(:'vr_line', ' ');                                            -- refusal without a reason: must ERROR
\set ON_ERROR_STOP 1
SELECT reject_void_request(:'vr_line', 'Check with the supplier first');
SELECT status, decision_note, decided_by_name FROM v_void_requests WHERE request_id = :'vr_line';   -- rejected
SELECT is_voided FROM v_payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2;   -- f: nothing moved
-- asked again, withdrawn by the requester, asked a third time and approved
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT request_payment_line_void(id, 'Timber not delivered') AS vr_line
FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2 \gset
SELECT cancel_void_request(:'vr_line');
SELECT request_payment_line_void(id, 'Timber not delivered, supplier confirmed') AS vr_line
FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2 \gset
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_void_request(:'vr_line') IS NOT NULL AS line_voided;
SELECT status, count(*) FROM void_requests GROUP BY status ORDER BY status;             -- approved 1, cancelled 1, rejected 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT request_payment_line_void(id, 'again') FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 2;          -- already: must ERROR
INSERT INTO payment_line_voids (church_id, payment_id, payment_line_id, amount, reason, void_entry_id)
SELECT church_id, payment_id, id, amount, 'forged', '00000000-0000-0000-0000-000000001210'
FROM payment_lines WHERE payment_id = '00000000-0000-0000-0000-000000001231' AND line_no = 1;                                                -- direct write: must ERROR
UPDATE void_requests SET status = 'approved' WHERE status = 'rejected';                 -- direct write: must ERROR
\set ON_ERROR_STOP 1
SELECT p.status, l.line_no, l.amount, l.is_voided, l.amount_standing
FROM v_payment_lines l JOIN payments p ON p.id = l.payment_id
WHERE l.payment_id = '00000000-0000-0000-0000-000000001231' ORDER BY l.line_no;          -- paid; line 2 voided
SELECT code, balance FROM v_fund_balances WHERE code IN ('MAJENGO', 'MABENCHI') ORDER BY code;   -- 41000, 15000
SELECT paid_out, outstanding FROM v_payer_floats WHERE float_id = '00000000-0000-0000-0000-000000001221';   -- 44000, 6000
SELECT request_payment_void('00000000-0000-0000-0000-000000001231', 'Contractor cancelled') AS vr_pay \gset
\set ON_ERROR_STOP 0
UPDATE payments SET status = 'voided' WHERE id = '00000000-0000-0000-0000-000000001231';   -- direct write: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_void_request(:'vr_pay') IS NOT NULL AS rest_voided;
SELECT p.status, (SELECT count(*) FROM payment_line_voids v WHERE v.payment_id = p.id) AS voided_lines,
       (SELECT sum(l.debit - l.credit) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
         WHERE e.source_id = p.id AND l.money_account_id IS NOT NULL) AS net_cash_effect          -- 0
FROM payments p WHERE p.id = '00000000-0000-0000-0000-000000001231';
SELECT action, count(*) FROM approval_actions WHERE document_id = '00000000-0000-0000-0000-000000001231'
 GROUP BY action ORDER BY action;                                                       -- the trail of asks and decisions
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT request_payment_void('00000000-0000-0000-0000-000000001231', 'again');           -- already voided: must ERROR
\set ON_ERROR_STOP 1

\echo '--- return what is left of float A'
\set ON_ERROR_STOP 0
SELECT return_float('00000000-0000-0000-0000-000000001221', 60000);                    -- more than left: must ERROR
\set ON_ERROR_STOP 1
SELECT return_float('00000000-0000-0000-0000-000000001221') AS ret \gset
\set ON_ERROR_STOP 0
SELECT return_float('00000000-0000-0000-0000-000000001221', 1);                        -- all of it already asked back: must ERROR
\set ON_ERROR_STOP 1
SELECT outstanding, return_pending FROM v_payer_floats WHERE float_id = '00000000-0000-0000-0000-000000001221';   -- 50000 pending
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_money_transfer(:'ret') IS NOT NULL AS returned;
\echo '--- a partial return while Majengo is below zero in the drawer, then the rest: nothing left per fund'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO payments (id, church_id, payment_date, money_account_id, method, total_amount, description, float_transfer_id)
VALUES ('00000000-0000-0000-0000-000000001235', current_church_id(), church_today(), '00000000-0000-0000-0000-000000001206', 'cash', 9000, 'Nails', '00000000-0000-0000-0000-000000001222');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001235', 1, id, '00000000-0000-0000-0000-000000001201', 9000 FROM ledger_accounts WHERE code = '5400';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-000000001235');
SELECT post_payment('00000000-0000-0000-0000-000000001235') IS NOT NULL AS paid_from_float_b;
SELECT f.code, c.balance FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
WHERE c.money_account_id = '00000000-0000-0000-0000-000000001206' ORDER BY f.code;      -- 1,000 left of float B, split as the float came: Majengo 889.17, Mabenchi 110.83; nothing below zero (part 32)
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT return_float('00000000-0000-0000-0000-000000001222', 400) AS ret_b1 \gset
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_money_transfer(:'ret_b1') IS NOT NULL AS part_returned;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT return_float('00000000-0000-0000-0000-000000001222') AS ret_b2 \gset
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_money_transfer(:'ret_b2') IS NOT NULL AS rest_returned;
SELECT count(*) AS funds_left_in_drawer FROM v_fund_cash
WHERE money_account_id = '00000000-0000-0000-0000-000000001206' AND balance <> 0;       -- 0
SELECT payer_money_account, issued, paid_out, returned, outstanding, float_status
FROM v_payer_floats ORDER BY issued DESC;                                               -- both settled

\echo '--- no fund may go below zero'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO payments (id, church_id, payment_date, money_account_id, method, total_amount, description)
VALUES ('00000000-0000-0000-0000-000000001233', current_church_id(), church_today(), '00000000-0000-0000-0000-000000001207', 'cash', 20000, 'Benches');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001233', 1, id, '00000000-0000-0000-0000-000000001202', 20000 FROM ledger_accounts WHERE code = '5400';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
-- the drawer check is switched off, but the fund balance still holds
INSERT INTO church_settings (church_id, key, value) VALUES (current_church_id(), 'payments.allow_overdraft', 'true');
\set ON_ERROR_STOP 0
SELECT approve_payment('00000000-0000-0000-0000-000000001233');                         -- Mabenchi has 15,000: must ERROR
-- posted straight to the journal (by the Treasurer, who may post), the check at COMMIT still stops it
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
BEGIN;
INSERT INTO journal_entries (id, church_id, entry_date, source_type, description)
VALUES ('00000000-0000-0000-0000-000000001211', current_church_id(), church_today(), 'manual', 'Overspend');
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001211', 1, ledger_account_id, '00000000-0000-0000-0000-000000001202', id, 0, 20000
FROM money_accounts WHERE id = '00000000-0000-0000-0000-000000001207';
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, debit, credit)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001211', 2, id, '00000000-0000-0000-0000-000000001202', 20000, 0
FROM ledger_accounts WHERE code = '5400';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000001211';
COMMIT;                                                                                 -- must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
\set ON_ERROR_STOP 1
UPDATE payment_lines SET amount = 10000 WHERE payment_id = '00000000-0000-0000-0000-000000001233';
UPDATE payments SET total_amount = 10000 WHERE id = '00000000-0000-0000-0000-000000001233';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-000000001233');
SELECT post_payment('00000000-0000-0000-0000-000000001233') IS NOT NULL AS paid_within_balance;
\echo '--- a reversal is never blocked, even when it leaves a fund negative'
\set ON_ERROR_STOP 0
SELECT reverse_journal_entry(journal_entry_id, 'Board vote withdrawn') FROM fund_transfers WHERE id = :'ft1';   -- no longer callable: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT request_fund_transfer_reversal(:'ft1', 'Board vote withdrawn') AS vr_ft \gset
\set ON_ERROR_STOP 0
SELECT approve_void_request(:'vr_ft');                                                  -- the requester: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_void_request(:'vr_ft') IS NOT NULL AS transfer_reversed;
SELECT status, reversal_entry_id IS NOT NULL AS has_reversal FROM fund_transfers WHERE id = :'ft1';   -- reversed, t
SELECT code, balance FROM v_fund_balances WHERE code IN ('MAJENGO', 'MABENCHI') ORDER BY code;   -- 100000, -10000
DELETE FROM church_settings WHERE key = 'payments.allow_overdraft';

\echo '--- Majengo statement with running balance'
SELECT entry_number IS NOT NULL AS has_no, source_type, document_number IS NOT NULL AS has_doc,
       money_in, money_out, balance_before, balance_after
FROM v_fund_statement WHERE fund_code = 'MAJENGO' ORDER BY balance_after IS NULL, entry_date, posted_at, entry_number;
\echo '--- other church sees none of it'
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT (SELECT count(*) FROM fund_transfers) ft, (SELECT count(*) FROM v_payer_floats) floats,
       (SELECT count(*) FROM payment_line_voids) voids, (SELECT count(*) FROM v_fund_statement) statement_rows;   -- 0 0 0 0
RESET ROLE;

-- =============================================================================
-- Part 13: individual (member) giving statement for a period
-- =============================================================================
\echo '--- part 13: John''s statement in the member app, by Sabbath (1 Nov - 12 Dec)'
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a7';
SELECT my_statement('2026-11-01', '2026-12-12') AS st \gset
SELECT :'st'::jsonb #>> '{header,name}' AS name, :'st'::jsonb #>> '{header,basis}' AS basis,
       :'st'::jsonb #>> '{total,amount}' AS total, :'st'::jsonb #>> '{total,receipts}' AS receipts;   -- 21000.00, 3 (R16 is reported on 19 Dec)
SELECT r ->> 'receipt_number' AS receipt, r ->> 'receipt_date' AS actual, r ->> 'sabbath' AS sabbath,
       r ->> 'payment_method' AS method, r ->> 'payment_reference' AS reference, r ->> 'total' AS total,
       jsonb_array_length(r -> 'lines') AS lines
FROM jsonb_array_elements(:'st'::jsonb -> 'receipts') r;
SELECT c ->> 'category' AS category, c ->> 'total' AS total, c ->> 'receipts' AS receipts
FROM jsonb_array_elements(:'st'::jsonb -> 'by_category') c;
SELECT :'st'::jsonb ? 'voided' AS has_voided_section, :'st'::text LIKE '%REC-2026-000002%' AS mentions_voided_r2;   -- f, f
\echo '--- the same period by actual date includes R16 (paid 2 Dec) and leaves out R13 (paid 6 Dec)'
SELECT (my_statement('2026-11-01', '2026-12-05', p_by_actual_date => true)) #>> '{total,amount}' AS total_by_actual_date;   -- 6800.00
\set ON_ERROR_STOP 0
SELECT my_statement('2026-12-31', '2026-01-01');                                     -- period backwards: must ERROR
SELECT member_statement('00000000-0000-0000-0000-000000000e01', '2026-01-01', '2026-12-31');   -- someone else's: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a6';                  -- Grace's login is suspended
\set ON_ERROR_STOP 0
SELECT my_statement('2026-01-01', '2026-12-31');                                     -- must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;

\echo '--- the treasury office prints Grace''s statement for the year, with her pledge'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';                  -- a teller
SELECT member_statement('00000000-0000-0000-0000-000000000e01', '2026-01-01', '2026-12-31') AS gs \gset
SELECT :'gs'::jsonb #>> '{header,name}' AS name, :'gs'::jsonb #>> '{total,amount}' AS total,
       :'gs'::jsonb #>> '{total,receipts}' AS receipts;
SELECT pl ->> 'campaign' AS campaign, pl ->> 'pledged' AS pledged, pl ->> 'paid_in_period' AS paid_in_period,
       pl ->> 'outstanding_at_period_end' AS outstanding
FROM jsonb_array_elements(:'gs'::jsonb -> 'pledges') pl;
-- the member and the office get the same figures
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';                  -- the treasurer
SELECT member_statement('00000000-0000-0000-0000-000000000e03', '2026-11-01', '2026-12-12') -> 'total' AS john_total_office;   -- as John saw it
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';                  -- the elder has no role in this test
\set ON_ERROR_STOP 0
SELECT member_statement('00000000-0000-0000-0000-000000000e03', '2026-11-01', '2026-12-12');   -- must ERROR
\set ON_ERROR_STOP 1
\set ON_ERROR_STOP 0
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT member_statement('00000000-0000-0000-0000-000000000e01', '2026-01-01', '2026-12-31');   -- from the other church: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;

-- =============================================================================
-- Part 14: members make pledges in the app; a pledge locks once confirmed or paid
-- =============================================================================
\echo '--- part 14: two open campaigns and one that has ended'
INSERT INTO pledge_campaigns (id, church_id, name, category_id, goal_amount, start_date, end_date)
SELECT '00000000-0000-0000-0000-00000000c0a2', church_id, 'Camp meeting 2027', id, 2000000, '2026-12-01', '2027-07-31'
FROM giving_categories WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND code = 'CAMP';
INSERT INTO pledge_campaigns (id, church_id, name, category_id, start_date, end_date)
SELECT '00000000-0000-0000-0000-00000000c0a3', church_id, 'Ingathering 2025', id, '2025-01-01', '2025-12-31'
FROM giving_categories WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND code = 'BUILDING';
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a7';                  -- John
SELECT name, category_name, my_open_pledge_id IS NOT NULL AS pledged FROM v_my_campaigns ORDER BY name;   -- not Ingathering 2025
SELECT make_my_pledge('00000000-0000-0000-0000-00000000c0a1', 50000, 'monthly', '2027-06-30', 'Paa la kanisa') AS john_roof \gset
SELECT make_my_pledge('00000000-0000-0000-0000-00000000c0a2', 20000) AS john_camp \gset
\set ON_ERROR_STOP 0
SELECT make_my_pledge('00000000-0000-0000-0000-00000000c0a1', 1000);                -- second pledge to the same campaign: must ERROR
SELECT make_my_pledge('00000000-0000-0000-0000-00000000c0a3', 1000);                -- campaign ended: must ERROR
SELECT make_my_pledge('00000000-0000-0000-0000-00000000c0a2', 0);                   -- amount 0: must ERROR
SELECT change_my_pledge('00000000-0000-0000-0000-00000000c0b1', 1);                 -- Grace's pledge: must ERROR
\set ON_ERROR_STOP 1
SELECT change_my_pledge(:'john_roof', 60000);                                        -- not locked yet: he can change it
SELECT campaign, pledged, frequency, due_date, entered_via, locked FROM v_my_pledges ORDER BY campaign;
RESET ROLE;

\echo '--- the office sees member pledges; a teller confirms the roof pledge'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';                  -- no role
\set ON_ERROR_STOP 0
SELECT confirm_pledge(:'john_roof');                                                 -- must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';                  -- a teller
SELECT member_name, campaign, amount, notes, awaiting_confirmation, locked FROM v_member_app_pledges ORDER BY campaign;
SELECT confirm_pledge(:'john_roof');
\echo '--- John pays towards the camp pledge at the desk: that locks it too'
INSERT INTO receipts (id, church_id, money_account_id, payer_type, person_id, total_amount)
VALUES ('00000000-0000-0000-0000-000000001401', current_church_id(), '00000000-0000-0000-0000-0000000000d5',
        'person', '00000000-0000-0000-0000-000000000e03', 5000);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount, pledge_id)
SELECT current_church_id(), '00000000-0000-0000-0000-000000001401', 1, id, 5000, :'john_camp'
FROM giving_categories WHERE code = 'CAMP';
SELECT post_receipt('00000000-0000-0000-0000-000000001401') IS NOT NULL AS camp_payment;
SELECT campaign, awaiting_confirmation, locked FROM v_member_app_pledges ORDER BY campaign;   -- camp: still unconfirmed, but locked
-- an office pledge is locked from the start
SELECT entered_via, pledge_is_locked(id) AS locked FROM pledges WHERE id = '00000000-0000-0000-0000-00000000c0b1';
RESET ROLE;

\echo '--- once locked, John cannot change or cancel either pledge in the app'
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a7';
\set ON_ERROR_STOP 0
SELECT change_my_pledge(:'john_roof', 1000);                                         -- confirmed: must ERROR
SELECT change_my_pledge(:'john_camp', p_cancel => true);                             -- paid towards: must ERROR
SELECT count(*) FROM pledges;                                                        -- no table access: must ERROR
\set ON_ERROR_STOP 1
SELECT campaign, pledged, paid, outstanding, locked, confirmed_at IS NOT NULL AS confirmed FROM v_my_pledges ORDER BY campaign;
RESET ROLE;

-- =============================================================================
-- Parts 15 to 18: the process flow review's defects and answered decisions
-- =============================================================================
\echo '=== parts 15-18: process flow defects and decisions'
INSERT INTO users (id, username, full_name) VALUES
 ('00000000-0000-0000-0000-0000000000b8', 'asst',    'Assistant Treasurer H'),
 ('00000000-0000-0000-0000-0000000000b9', 'teller3', 'Teller Three');
INSERT INTO church_users (church_id, user_id) VALUES
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000b8'),
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000b9');
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, x.u::uuid, id FROM roles
JOIN (VALUES ('00000000-0000-0000-0000-0000000000b8', 'Assistant Treasurer'),
             ('00000000-0000-0000-0000-0000000000b9', 'Receiver / Teller')) x(u, role) ON x.role = roles.name
WHERE church_id = '00000000-0000-0000-0000-00000000aaaa';
\echo '--- dates default to the church''s own day: only the platform''s subscription start still uses the server date'
SELECT table_name, column_name FROM information_schema.columns
 WHERE table_schema = 'public' AND column_default ILIKE '%current_date%' ORDER BY 1, 2;   -- church_subscriptions.starts_on only

SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';

\echo '--- defect 1: a void is decided only by someone with the approve permission, and a refusal is recorded'
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
VALUES ('00000000-0000-0000-0000-000000007a01', current_church_id(), church_today(), '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', 900);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000007a01', 1, id, 900 FROM giving_categories WHERE code = 'TITHE';
SELECT post_receipt('00000000-0000-0000-0000-000000007a01') IS NOT NULL AS r_900;
SELECT request_receipt_void('00000000-0000-0000-0000-000000007a01', 'giver changed her mind');
\set ON_ERROR_STOP 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b9';
SELECT approve_receipt_void('00000000-0000-0000-0000-000000007a01');                  -- another teller: must ERROR
SELECT reject_receipt_void('00000000-0000-0000-0000-000000007a01', 'no');             -- another teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_receipt_void('00000000-0000-0000-0000-000000007a01');                  -- a user with no role: must ERROR
UPDATE receipts SET status = 'voided' WHERE id = '00000000-0000-0000-0000-000000007a01';   -- direct write: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
UPDATE receipts SET status = 'voided' WHERE id = '00000000-0000-0000-0000-000000007a01';   -- treasurer, direct write without the void entry: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT reject_receipt_void('00000000-0000-0000-0000-000000007a01', ' ');              -- refusal without a reason: must ERROR
\set ON_ERROR_STOP 1
SELECT reject_receipt_void('00000000-0000-0000-0000-000000007a01', 'She gave the tithe after all');
SELECT r.status, r.void_rejection_reason, u.username AS rejected_by FROM receipts r JOIN users u ON u.id = r.void_rejected_by
 WHERE r.id = '00000000-0000-0000-0000-000000007a01';                                  -- issued again
SELECT a.action, u.username, a.comment FROM approval_actions a JOIN users u ON u.id = a.user_id
 WHERE a.document_id = '00000000-0000-0000-0000-000000007a01' ORDER BY a.id;           -- submitted by teller2, rejected by admin

\echo '--- defect 2: a posted entry is reversed only through its document; a manual entry through reverse_manual_entry'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO journal_entries (id, church_id, entry_date, description)
VALUES ('00000000-0000-0000-0000-000000007e01', current_church_id(), church_today(), 'Sundry income, entered by hand');
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
SELECT current_church_id(), '00000000-0000-0000-0000-000000007e01', n, a.id, f.id,
       CASE WHEN n = 1 THEN '00000000-0000-0000-0000-0000000000d2'::uuid END, CASE WHEN n = 1 THEN 10 ELSE 0 END, CASE WHEN n = 2 THEN 10 ELSE 0 END
FROM (VALUES (1, '1100'), (2, '4900')) x(n, code) JOIN ledger_accounts a ON a.code = x.code JOIN funds f ON f.code = 'LOCAL';
\set ON_ERROR_STOP 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000007e01';   -- teller cannot post to the ledger: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000007e01';
\set ON_ERROR_STOP 0
SELECT reverse_journal_entry('00000000-0000-0000-0000-000000007e01', 'direct');        -- not callable any more: must ERROR
SELECT reverse_manual_entry(journal_entry_id, 'undo a receipt behind its back') FROM receipts
 WHERE id = '00000000-0000-0000-0000-000000007a01';                                    -- a receipt's entry: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT reverse_manual_entry('00000000-0000-0000-0000-000000007e01', 'teller');         -- no permission: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT reverse_manual_entry('00000000-0000-0000-0000-000000007e01', 'Entered twice') IS NOT NULL AS manual_entry_reversed;

\echo '--- defect 3: decided documents cannot be changed by a direct write'
\set ON_ERROR_STOP 0
UPDATE money_transfers SET amount = 1 WHERE status = 'posted';                         -- posted transfer: must ERROR
DELETE FROM money_transfers WHERE status = 'posted';                                   -- must ERROR
UPDATE collection_batches SET status = 'open' WHERE id = '00000000-0000-0000-0000-0000000000b9';   -- counted batch: must ERROR
UPDATE budget_lines SET amount = 1 WHERE budget_id = '00000000-0000-0000-0000-0000000000bd';       -- approved budget: must ERROR
UPDATE expense_requests SET total_amount = 1 WHERE id = '00000000-0000-0000-0000-0000000000e9';    -- decided request: must ERROR
INSERT INTO expense_requests (id, church_id, fund_id, description, total_amount, status)
SELECT '00000000-0000-0000-0000-000000007e09', current_church_id(), id, 'Cleaning', 100, 'submitted' FROM funds WHERE code = 'LOCAL';
\set ON_ERROR_STOP 1
SELECT count(*) AS request_made FROM expense_requests WHERE id = '00000000-0000-0000-0000-000000007e09';   -- 1
\set ON_ERROR_STOP 0
UPDATE expense_requests SET status = 'approved' WHERE id = '00000000-0000-0000-0000-000000007e09';   -- the requester: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
UPDATE expense_requests SET status = 'approved' WHERE id = '00000000-0000-0000-0000-000000007e09';   -- teller, no permission: must ERROR
UPDATE accounting_periods SET status = 'closed' WHERE period_no = 1;                   -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
UPDATE expense_requests SET status = 'rejected', decision_note = 'Not this month' WHERE id = '00000000-0000-0000-0000-000000007e09';
SELECT e.status, u.username AS decided_by FROM expense_requests e JOIN users u ON u.id = e.decided_by
 WHERE e.id = '00000000-0000-0000-0000-000000007e09';                                  -- rejected, admin (filled in by the guard)

\echo '--- defect 7: a cash receipt in a batch sits in the batch''s drawer'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
BEGIN;
INSERT INTO collection_batches (id, church_id, batch_date, label, money_account_id)
VALUES ('00000000-0000-0000-0000-0000000070b1', current_church_id(), church_today(), 'Prayer meeting', '00000000-0000-0000-0000-0000000000d5');
INSERT INTO receipts (church_id, receipt_date, batch_id, money_account_id, payer_type, payer_name, total_amount)
VALUES (current_church_id(), church_today(), '00000000-0000-0000-0000-0000000070b1', '00000000-0000-0000-0000-0000000000d1', 'anonymous', 'Plate', 100);   -- another drawer: must ERROR
ROLLBACK;
\set ON_ERROR_STOP 1

\echo '--- defect 4: the member login stops when the person is transferred out'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
BEGIN;
INSERT INTO membership_events (church_id, person_id, event_type, event_date, other_church_name)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e03', 'transfer_out', church_today(), 'Arusha Central');   -- the event sets the status (part 20)
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a7';
SELECT my_person_id() IS NULL AS john_login_stopped, (SELECT count(*) FROM member_churches()) AS john_churches;   -- t, 0
ROLLBACK;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a7';
SELECT my_person_id() IS NOT NULL AS john_login_works;                                 -- t

\echo '--- decision 3: a teller hands over from their own drawer only; someone else approves'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT money_account_balance('00000000-0000-0000-0000-0000000000d5') AS teller2_drawer \gset
\set ON_ERROR_STOP 0
INSERT INTO money_transfers (church_id, kind, from_money_account_id, to_money_account_id, amount)
VALUES (current_church_id(), 'teller_close', '00000000-0000-0000-0000-0000000000d1', '00000000-0000-0000-0000-0000000000d2', 100);   -- someone else's drawer: must ERROR
INSERT INTO money_transfers (church_id, kind, from_money_account_id, to_money_account_id, amount)
VALUES (current_church_id(), 'bank_deposit', '00000000-0000-0000-0000-0000000000d5', '00000000-0000-0000-0000-0000000000d3', 100);   -- a teller only hands over: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b9';
SELECT request_cash_handover('00000000-0000-0000-0000-0000000000d2');                  -- Teller Three has no drawer: must ERROR
SELECT request_cash_handover('00000000-0000-0000-0000-0000000000d2', 100, '00000000-0000-0000-0000-0000000000d5');   -- not their drawer: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT request_cash_handover('00000000-0000-0000-0000-0000000000d2') AS handover \gset
SELECT kind, amount = :teller2_drawer AS whole_drawer, status FROM money_transfers WHERE id = :'handover';
\set ON_ERROR_STOP 0
SELECT approve_money_transfer(:'handover');                                            -- the teller who asked: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b9';
SELECT approve_money_transfer(:'handover');                                            -- another teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b8';
SELECT approve_money_transfer(:'handover');                                            -- the Assistant Treasurer approves nothing (part 59): must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT approve_money_transfer(:'handover') IS NOT NULL AS approved_by_treasurer;

\echo '--- decision 2: the Sabbath close carries the cash count; a difference needs a note and is recorded'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
SELECT close_teller_sabbath(p_money_transfer_id => :'handover');                       -- took cash, no count: must ERROR
SELECT close_teller_sabbath(p_money_transfer_id => :'handover', p_counted_cash => 50); -- 50 over, no note: must ERROR
\set ON_ERROR_STOP 1
SELECT close_teller_sabbath(p_money_transfer_id => :'handover', p_counted_cash => 50,
                            p_difference_note => 'A 50 coin left in the drawer', p_denominations => '{"50": 1}') AS closure_t2b \gset
SELECT status, counted_cash, expected_cash, cash_difference, difference_note, denominations, money_transfer_id = :'handover' AS handover_linked
FROM teller_day_closures WHERE id = :'closure_t2b';                                    -- pending_approval, 50, 0, 50
-- the Assistant Treasurer approves no money (part 59) but does approve a teller's close (part 61)
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b8';
SELECT approve_teller_close(:'closure_t2b', 'Counted with the teller') >= 0 AS approved_by_assistant_treasurer;
SELECT c.status, u.username AS decided_by, c.decision_note FROM teller_day_closures c JOIN users u ON u.id = c.decided_by WHERE c.id = :'closure_t2b';

\echo '--- decision 4: a transfer between money accounts is reversed by request and a second person'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT request_money_transfer_reversal(:'handover', 'Went to the wrong safe') AS vr_mt \gset
\set ON_ERROR_STOP 0
SELECT approve_void_request(:'vr_mt');                                                 -- the requester: must ERROR
UPDATE money_transfers SET status = 'reversed' WHERE id = :'handover';                 -- direct write: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT approve_void_request(:'vr_mt');                                                 -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b8';
SELECT approve_void_request(:'vr_mt');                                                 -- the Assistant Treasurer: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';                     -- church admin C, as an elder
SELECT approve_void_request(:'vr_mt') IS NOT NULL AS reversed_by_elder;
SELECT status, reversal_entry_id IS NOT NULL AS has_reversal,
       money_account_balance('00000000-0000-0000-0000-0000000000d5') = :teller2_drawer AS cash_back_in_drawer
FROM money_transfers WHERE id = :'handover';                                           -- reversed, t, t
SELECT document_type, status, requested_by_name, decided_by_name FROM v_void_requests ORDER BY requested_at;

\echo '--- decision 1: a month closes in order, after its last Sabbath; reopening is the latest month only, with a reason'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT id AS p_oct FROM accounting_periods WHERE start_date = '2026-10-01' \gset
SELECT id AS p_nov FROM accounting_periods WHERE start_date = '2026-11-01' \gset
SELECT id AS p_dec FROM accounting_periods WHERE start_date = '2026-12-01' \gset
\set ON_ERROR_STOP 0
SELECT close_accounting_period(:'p_nov');                                              -- October is still open: must ERROR
SELECT close_accounting_period(:'p_dec');                                              -- December has not ended: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT close_accounting_period(:'p_oct');                                              -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
DO $$ DECLARE r record; BEGIN
    FOR r IN SELECT id FROM accounting_periods WHERE end_date < '2026-11-01' ORDER BY start_date LOOP
        PERFORM close_accounting_period(r.id);
    END LOOP;
END $$;
-- November's last Sabbath (28 Nov) is closed, so the month closes; what is not reconciled is a warning, not a block
SELECT close_accounting_period(:'p_nov', 'November books') AS november_close;
SELECT count(*) FILTER (WHERE status = 'closed') AS closed_months, count(*) FILTER (WHERE status = 'open') AS open_months
FROM accounting_periods;                                                               -- 11, 1
\set ON_ERROR_STOP 0
SELECT reopen_accounting_period(:'p_oct', 'wrong month');                              -- not the latest: must ERROR
SELECT reopen_accounting_period(:'p_nov', ' ');                                        -- no reason: must ERROR
UPDATE accounting_periods SET status = 'open' WHERE id = :'p_nov';                     -- direct write without a reason: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT reopen_accounting_period(:'p_nov', 'teller wants it');                          -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT reopen_accounting_period(:'p_nov', 'A late November invoice');
SELECT status, times_closed, reopen_reason FROM accounting_periods WHERE id = :'p_nov';   -- open, 1
SELECT close_accounting_period(:'p_nov') ->> 'status' AS closed_again;
SELECT status, times_closed, reopen_reason FROM accounting_periods WHERE id = :'p_nov';   -- closed, 2, cleared

\echo '--- decision 7: 14 days after a lapse the church can finish what is open, and start nothing new'
-- open work before the lapse: a held message, a void waiting, a payment void waiting, an uncounted batch, a reopened Sabbath
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
INSERT INTO collection_batches (id, church_id, batch_date, label, money_account_id)
VALUES ('00000000-0000-0000-0000-0000000070b2', current_church_id(), church_today(), 'Midweek meeting', '00000000-0000-0000-0000-0000000000d5');
INSERT INTO receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, person_id, payer_name, total_amount) VALUES
 ('00000000-0000-0000-0000-000000007a02', current_church_id(), church_today(), NULL, '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e01', NULL, 400),
 ('00000000-0000-0000-0000-000000007a03', current_church_id(), church_today(), NULL, '00000000-0000-0000-0000-0000000000d5', 'person', '00000000-0000-0000-0000-000000000e03', NULL, 300),
 ('00000000-0000-0000-0000-000000007a04', current_church_id(), church_today(), '00000000-0000-0000-0000-0000000070b2', '00000000-0000-0000-0000-0000000000d5', 'anonymous', NULL, 'Plate', 600);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), r.id, 1, c.id, r.total_amount FROM receipts r, giving_categories c
 WHERE r.id IN ('00000000-0000-0000-0000-000000007a02', '00000000-0000-0000-0000-000000007a03', '00000000-0000-0000-0000-000000007a04') AND c.code = 'COMBINED';
SELECT count(post_receipt(id)) AS posted FROM receipts
 WHERE id IN ('00000000-0000-0000-0000-000000007a02', '00000000-0000-0000-0000-000000007a03', '00000000-0000-0000-0000-000000007a04');
SELECT request_receipt_void('00000000-0000-0000-0000-000000007a03', 'wrong amount');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT request_payment_void('00000000-0000-0000-0000-000000001233', 'Paid twice') AS vr_lapse \gset
SELECT reopen_sabbath('2026-12-05', 'One more deposit expected');
RESET ROLE;
UPDATE church_subscriptions SET starts_on = church_today(church_id) - 40, ends_on = church_today(church_id) - 3
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND service_code = 'platform';
SET ROLE tester;
SELECT church_access() AS three_days_after_the_end;                                    -- finish_only
\set ON_ERROR_STOP 0
INSERT INTO people (church_id, first_name, last_name) VALUES (current_church_id(), 'New', 'Person');   -- new work: must ERROR
SELECT request_payment_void('00000000-0000-0000-0000-0000000000e8', 'new request');     -- new work: must ERROR
SELECT close_accounting_period(:'p_dec');                                              -- not a finishing step: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
INSERT INTO receipts (church_id, receipt_date, money_account_id, payer_type, payer_name, total_amount)
VALUES (current_church_id(), church_today(), '00000000-0000-0000-0000-0000000000d5', 'anonymous', 'x', 1);   -- new receipt: must ERROR
INSERT INTO collection_batches (church_id, batch_date, label, money_account_id)
VALUES (current_church_id(), church_today(), 'New batch', '00000000-0000-0000-0000-0000000000d5');           -- new batch: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_receipt_void('00000000-0000-0000-0000-000000007a03') IS NOT NULL AS open_void_decided;
SELECT reject_void_request(:'vr_lapse', 'Decide after renewal');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT close_collection_batch('00000000-0000-0000-0000-0000000070b2', 600, '00000000-0000-0000-0000-0000000000a5') IS NOT NULL AS batch_counted;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT smoke_close(money_account_balance('00000000-0000-0000-0000-0000000000d5')) > 0 AS held_messages_sent;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT close_sabbath('2026-12-05') IS NOT NULL AS sabbath_closed_in_grace;
\set ON_ERROR_STOP 0
SELECT reopen_sabbath('2026-12-05', 'again');                                          -- reopening is not finishing: must ERROR
\set ON_ERROR_STOP 1
\echo '--- after the grace (here: grace set to 0 days) the church is read-only as before'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_lapse_grace_days(0);
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT church_access() AS after_the_grace, (SELECT count(*) > 0 FROM receipts) AS can_still_read;   -- read_only, t
\set ON_ERROR_STOP 0
SELECT close_teller_sabbath(p_counted_cash => money_account_balance('00000000-0000-0000-0000-0000000000d5'));   -- read-only: must ERROR
SELECT set_lapse_grace_days(14);                                                       -- not a platform admin: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT set_lapse_grace_days(14);
RESET ROLE;
UPDATE church_subscriptions SET starts_on = church_today(church_id) - 20, ends_on = church_today(church_id) - 15
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND service_code = 'platform';
SET ROLE tester;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT church_access() AS fifteen_days_after_the_end;                                  -- read_only
RESET ROLE;
UPDATE church_subscriptions SET ends_on = church_today(church_id) + 20
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND service_code = 'platform';
SET ROLE tester;
SELECT church_access() AS renewed;                                                     -- full
RESET ROLE;
-- =============================================================================
-- Part 19: a member's pledge is open for a period fixed when it is made
-- =============================================================================
\echo '--- part 19: the church sets 3 days; one campaign allows no changes at all (0 days)'
INSERT INTO pledge_campaigns (id, church_id, name, category_id, start_date, member_edit_days)
SELECT '00000000-0000-0000-0000-00000000c0a4', church_id, 'Harvest 2027', id, '2026-12-01', 0
FROM giving_categories WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND code = 'BUILDING';
INSERT INTO pledge_campaigns (id, church_id, name, category_id, start_date)
SELECT '00000000-0000-0000-0000-00000000c0a5', church_id, 'Church bus', id, '2026-12-01'
FROM giving_categories WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND code = 'BUILDING';
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO church_settings (church_id, key, value) VALUES (current_church_id(), 'pledges.member_edit_days', '3');
RESET ROLE;
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a8';                  -- Baraka
SELECT name, pledge_open_days FROM v_my_campaigns ORDER BY name;                     -- Church bus 3, Harvest 0, the others 3
SELECT make_my_pledge('00000000-0000-0000-0000-00000000c0a5', 3000) AS baraka_bus \gset
SELECT make_my_pledge('00000000-0000-0000-0000-00000000c0a4', 2000) AS baraka_harvest \gset
SELECT campaign, pledged, locked, round(extract(epoch FROM open_until - now()) / 86400) AS days_open
FROM v_my_pledges ORDER BY campaign;                                                 -- bus: open 3 days; harvest: locked at once
SELECT change_my_pledge(:'baraka_bus', 3500);                                        -- inside the period
\set ON_ERROR_STOP 0
SELECT change_my_pledge(:'baraka_harvest', 2500);                                    -- period over: must ERROR
SELECT change_my_pledge(:'baraka_harvest', p_cancel => true);                        -- must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
\echo '--- the period is fixed when the pledge is made: nobody moves it, and a new setting only affects new pledges'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
\set ON_ERROR_STOP 0
UPDATE pledges SET open_until = now() + interval '30 days' WHERE id = :'baraka_harvest';   -- must ERROR
\set ON_ERROR_STOP 1
UPDATE church_settings SET value = '10' WHERE key = 'pledges.member_edit_days';
SELECT campaign, amount, locked, awaiting_confirmation, round(extract(epoch FROM open_until - now()) / 86400) AS days_open
FROM v_member_app_pledges WHERE member_name = 'Baraka Otieno' ORDER BY campaign;     -- bus still 3 days
-- an office pledge has no open period and stays locked
SELECT entered_via, open_until IS NULL AS no_period, pledge_is_locked(id) AS locked FROM pledges
WHERE id = '00000000-0000-0000-0000-00000000c0b1';
RESET ROLE;

-- =============================================================================
-- Parts 20 to 23: the review's recommendations that needed no decision
-- =============================================================================
\echo '=== parts 20-23: supervise tellers, active person, pledge fulfilled, year end, church setup, expense requests, reconciliation'
-- two small roles, to show the two permissions apart
INSERT INTO roles (id, church_id, name) VALUES
 ('00000000-0000-0000-0000-000000008001', '00000000-0000-0000-0000-00000000aaaa', 'Head teller'),
 ('00000000-0000-0000-0000-000000008002', '00000000-0000-0000-0000-00000000aaaa', 'Void approver');
INSERT INTO role_permissions (church_id, role_id, permission_code) VALUES
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-000000008001', 'tellers.supervise'),
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-000000008002', 'receipts.void.approve');
INSERT INTO church_user_roles (church_id, user_id, role_id) VALUES
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000b9', '00000000-0000-0000-0000-000000008001'),
 ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000a2', '00000000-0000-0000-0000-000000008002');
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';

\echo '--- finding 5: supervising tellers and approving voids are two permissions'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT has_permission('tellers.supervise') AS treasurer_supervises, has_permission('receipts.void.approve') AS treasurer_approves_voids;   -- t, t
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b9';   -- Teller Three, now also Head teller
SELECT has_permission('tellers.supervise') AS head_teller_supervises, has_permission('receipts.void.approve') AS head_teller_approves_voids;   -- t, f
SELECT receipts_count >= 0 AS sees_teller_two_position
FROM teller_sabbath_position('00000000-0000-0000-0000-0000000000a5');
\set ON_ERROR_STOP 0
SELECT approve_receipt_void('00000000-0000-0000-0000-000000007a01');                  -- supervises, but may not approve voids: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a2';   -- the elder, now Void approver
SELECT * FROM teller_sabbath_position('00000000-0000-0000-0000-0000000000a5');        -- approves voids, but does not supervise: must ERROR
SELECT close_teller_sabbath('00000000-0000-0000-0000-0000000000a5', p_counted_cash => 0);   -- the same: must ERROR
\set ON_ERROR_STOP 1

\echo '--- finding 13: one rule for an active person, and a membership event sets the status'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
UPDATE people SET membership_status = 'removed' WHERE id = '00000000-0000-0000-0000-000000000e05';   -- typed in directly: must ERROR
\set ON_ERROR_STOP 1
INSERT INTO membership_events (church_id, person_id, event_type, event_date, reason)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e05', 'removal', church_today() - 1, 'At his own request');
SELECT membership_status, is_active FROM people WHERE id = '00000000-0000-0000-0000-000000000e05';   -- removed, f
SELECT (SELECT count(*) FROM search_people('mwakalinga')) AS found_by_default,
       (SELECT count(*) FROM search_people('mwakalinga', 10, true)) AS found_with_inactive;           -- 0, 1
\set ON_ERROR_STOP 0
SELECT grant_member_login('00000000-0000-0000-0000-000000000e05', '00000000-0000-0000-0000-0000000000a7');   -- not active: must ERROR
\set ON_ERROR_STOP 1
INSERT INTO membership_events (church_id, person_id, event_type, event_date)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e05', 'reinstatement', church_today());
-- an older event typed in late does not move the status
INSERT INTO membership_events (church_id, person_id, event_type, event_date, place)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e05', 'baptism', '2001-08-12', 'Temeke');
SELECT membership_status, is_active, (SELECT count(*) FROM membership_events e WHERE e.person_id = p.id) AS events
FROM people p WHERE id = '00000000-0000-0000-0000-000000000e05';                       -- member, t, 3
INSERT INTO membership_events (church_id, person_id, event_type, event_date)
VALUES (current_church_id(), '00000000-0000-0000-0000-000000000e06', 'death', church_today() - 2);
SELECT membership_status, date_of_death = church_today() - 2 AS date_of_death_filled, is_active
FROM people WHERE id = '00000000-0000-0000-0000-000000000e06';                         -- deceased, t, f
-- a date of death alone (status not changed yet) already makes a person inactive
UPDATE people SET date_of_death = church_today() WHERE id = '00000000-0000-0000-0000-000000000e22';
SELECT membership_status, is_active FROM people WHERE id = '00000000-0000-0000-0000-000000000e22';   -- member, f
UPDATE people SET date_of_death = NULL WHERE id = '00000000-0000-0000-0000-000000000e22';
\set ON_ERROR_STOP 0
SELECT correct_membership_status('00000000-0000-0000-0000-000000000e02', 'member', ' ');   -- no reason: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT correct_membership_status('00000000-0000-0000-0000-000000000e02', 'member', 'x');   -- teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT correct_membership_status('00000000-0000-0000-0000-000000000e02', 'member', 'Entered as an attender by mistake');
SELECT membership_status FROM people WHERE id = '00000000-0000-0000-0000-000000000e02';   -- member
SELECT correct_membership_status('00000000-0000-0000-0000-000000000e02', 'non_member', 'He is a child, not baptized yet');

\echo '--- finding 15: a pledge is fulfilled when paid in full, and active again after a void'
INSERT INTO pledges (id, church_id, campaign_id, person_id, amount)
VALUES ('00000000-0000-0000-0000-0000000080c1', current_church_id(), '00000000-0000-0000-0000-00000000c0a5',
        '00000000-0000-0000-0000-000000000e02', 1000);
INSERT INTO receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount) VALUES
 ('00000000-0000-0000-0000-000000008a01', current_church_id(), church_today(), '00000000-0000-0000-0000-0000000000d1', 'person', '00000000-0000-0000-0000-000000000e02', 600),
 ('00000000-0000-0000-0000-000000008a02', current_church_id(), church_today(), '00000000-0000-0000-0000-0000000000d1', 'person', '00000000-0000-0000-0000-000000000e02', 400);
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount, pledge_id)
SELECT r.church_id, r.id, 1, c.category_id, r.total_amount, '00000000-0000-0000-0000-0000000080c1'
FROM receipts r, pledge_campaigns c
WHERE r.id IN ('00000000-0000-0000-0000-000000008a01', '00000000-0000-0000-0000-000000008a02')
  AND c.id = '00000000-0000-0000-0000-00000000c0a5';
SELECT post_receipt('00000000-0000-0000-0000-000000008a01') IS NOT NULL AS first_600;
SELECT pl.status, pp.paid, pp.outstanding FROM pledges pl JOIN v_pledge_progress pp ON pp.pledge_id = pl.id
 WHERE pl.id = '00000000-0000-0000-0000-0000000080c1';                                 -- active, 600, 400
\set ON_ERROR_STOP 0
UPDATE pledges SET status = 'fulfilled' WHERE id = '00000000-0000-0000-0000-0000000080c1';   -- by hand: must ERROR
\set ON_ERROR_STOP 1
SELECT post_receipt('00000000-0000-0000-0000-000000008a02') IS NOT NULL AS then_400;
SELECT status FROM pledges WHERE id = '00000000-0000-0000-0000-0000000080c1';           -- fulfilled
SELECT request_receipt_void('00000000-0000-0000-0000-000000008a02', 'Entered twice');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_receipt_void('00000000-0000-0000-0000-000000008a02') IS NOT NULL AS voided;
SELECT status FROM pledges WHERE id = '00000000-0000-0000-0000-0000000080c1';           -- active again
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
UPDATE pledges SET amount = 600 WHERE id = '00000000-0000-0000-0000-0000000080c1';     -- the pledge is lowered to what was paid
SELECT status FROM pledges WHERE id = '00000000-0000-0000-0000-0000000080c1';           -- fulfilled

\echo '--- finding 12: expense request steps; a voucher pays only an approved request, and not more than it'
INSERT INTO expense_requests (id, church_id, fund_id, description, total_amount)
SELECT '00000000-0000-0000-0000-000000008e01', current_church_id(), id, 'Generator fuel', 1000 FROM funds WHERE code = 'LOCAL';
INSERT INTO expense_request_lines (church_id, request_id, line_no, category_id, quantity, unit_amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000008e01', 1, id, 2, 500 FROM expense_categories WHERE name = 'Electricity and water';
SELECT submit_expense_request('00000000-0000-0000-0000-000000008e01') IS NOT NULL AS numbered;
-- voucher 1 pays 600 of it, voucher 2 would pay 500 more
INSERT INTO payments (id, church_id, money_account_id, method, total_amount, description) VALUES
 ('00000000-0000-0000-0000-000000008f01', current_church_id(), '00000000-0000-0000-0000-0000000000d5', 'cash', 600, 'Fuel, first drum'),
 ('00000000-0000-0000-0000-000000008f02', current_church_id(), '00000000-0000-0000-0000-0000000000d5', 'cash', 500, 'Fuel, second drum');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount, expense_request_id)
SELECT p.church_id, p.id, 1, a.id, f.id, p.total_amount, '00000000-0000-0000-0000-000000008e01'
FROM payments p, ledger_accounts a, funds f
WHERE p.id IN ('00000000-0000-0000-0000-000000008f01', '00000000-0000-0000-0000-000000008f02') AND a.code = '5100' AND f.code = 'LOCAL';
\set ON_ERROR_STOP 0
SELECT approve_expense_request('00000000-0000-0000-0000-000000008e01');                 -- the requester: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT approve_expense_request('00000000-0000-0000-0000-000000008e01');                 -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-000000008f01');                         -- the request is not approved yet: must ERROR
SELECT reject_expense_request('00000000-0000-0000-0000-000000008e01', ' ');             -- no reason: must ERROR
\set ON_ERROR_STOP 1
SELECT approve_expense_request('00000000-0000-0000-0000-000000008e01', 'Board minute 14') IS NOT NULL AS approved;
SELECT approve_payment('00000000-0000-0000-0000-000000008f01');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT post_payment('00000000-0000-0000-0000-000000008f01') IS NOT NULL AS first_voucher_paid;
SELECT status, paid, left_to_pay, decided_by_name FROM v_expense_requests WHERE request_id = '00000000-0000-0000-0000-000000008e01';   -- approved, 600, 400
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
\set ON_ERROR_STOP 0
SELECT approve_payment('00000000-0000-0000-0000-000000008f02');                         -- 600 + 500 is more than 1,000: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
UPDATE payment_lines SET amount = 400 WHERE payment_id = '00000000-0000-0000-0000-000000008f02';
UPDATE payments SET total_amount = 400 WHERE id = '00000000-0000-0000-0000-000000008f02';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-000000008f02');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT post_payment('00000000-0000-0000-0000-000000008f02') IS NOT NULL AS second_voucher_paid;
SELECT status, paid, left_to_pay FROM v_expense_requests WHERE request_id = '00000000-0000-0000-0000-000000008e01';   -- paid, 1000, 0
-- the second voucher is voided: the request is approved again, with 400 left
SELECT request_payment_void('00000000-0000-0000-0000-000000008f02', 'Second drum not delivered') AS vr_fuel \gset
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_void_request(:'vr_fuel') IS NOT NULL AS second_voucher_voided;
SELECT status, paid, left_to_pay FROM v_expense_requests WHERE request_id = '00000000-0000-0000-0000-000000008e01';   -- approved, 600, 400
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT cancel_expense_request('00000000-0000-0000-0000-000000008e01', 'no longer needed');   -- partly paid: must ERROR
UPDATE expense_requests SET status = 'paid' WHERE id = '00000000-0000-0000-0000-000000008e01' RETURNING status;   -- stays approved: not paid in full
\set ON_ERROR_STOP 1
-- a request that is refused
INSERT INTO expense_requests (id, church_id, fund_id, description, total_amount)
SELECT '00000000-0000-0000-0000-000000008e02', current_church_id(), id, 'New curtains', 900 FROM funds WHERE code = 'LOCAL';
SELECT submit_expense_request('00000000-0000-0000-0000-000000008e02') IS NOT NULL AS submitted;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT reject_expense_request('00000000-0000-0000-0000-000000008e02', 'Not in this year''s budget');
SELECT a.action, u.username, a.comment FROM approval_actions a JOIN users u ON u.id = a.user_id
 WHERE a.document_id = '00000000-0000-0000-0000-000000008e02' ORDER BY a.id;             -- submitted by treasurer, rejected by admin

\echo '--- finding 11: deposits and non-cash payments carry a reference and are matched; bank charges; batch deposited'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
INSERT INTO money_transfers (id, church_id, kind, from_money_account_id, to_money_account_id, amount, description) VALUES
 ('00000000-0000-0000-0000-000000008d01', current_church_id(), 'bank_deposit', '00000000-0000-0000-0000-0000000000d5', '00000000-0000-0000-0000-0000000000d3', 2000, 'Banking the afternoon plate'),
 ('00000000-0000-0000-0000-000000008d02', current_church_id(), 'bank_deposit', '00000000-0000-0000-0000-0000000000d5', '00000000-0000-0000-0000-0000000000d3', 600,  'Banking the midweek meeting');
SELECT link_batches_to_deposit('00000000-0000-0000-0000-000000008d01', ARRAY['00000000-0000-0000-0000-0000000000b9'::uuid]) AS linked_1,
       link_batches_to_deposit('00000000-0000-0000-0000-000000008d02', ARRAY['00000000-0000-0000-0000-0000000070b2'::uuid]) AS linked_2;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';                     -- church admin C, as an elder
\set ON_ERROR_STOP 0
SELECT approve_money_transfer('00000000-0000-0000-0000-000000008d01');                  -- a bank deposit without its slip number: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
UPDATE money_transfers SET reference = 'DEP 44-01' WHERE id = '00000000-0000-0000-0000-000000008d01';
\set ON_ERROR_STOP 0
UPDATE money_transfers SET reference = 'dep4401' WHERE id = '00000000-0000-0000-0000-000000008d02';   -- the same slip twice: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_money_transfer('00000000-0000-0000-0000-000000008d01') IS NOT NULL AS deposit_approved;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
UPDATE money_transfers SET status = 'cancelled' WHERE id = '00000000-0000-0000-0000-000000008d02';   -- the second deposit is not made after all
SELECT label, batch_status, transfer_number IS NOT NULL AS has_deposit, transfer_status, deposit_reference, deposited_to_name
FROM v_batch_deposits ORDER BY batch_date, label;                                       -- afternoon: deposited; midweek: counted, set free
-- a voucher paid by bank transfer needs its reference before it is paid
INSERT INTO payments (id, church_id, money_account_id, method, total_amount, description)
VALUES ('00000000-0000-0000-0000-000000008f03', current_church_id(), '00000000-0000-0000-0000-0000000000d3', 'bank_transfer', 700, 'Water bill');
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000008f03', 1, a.id, f.id, 700 FROM ledger_accounts a, funds f WHERE a.code = '5100' AND f.code = 'LOCAL';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment('00000000-0000-0000-0000-000000008f03');
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT post_payment('00000000-0000-0000-0000-000000008f03');                            -- no reference: must ERROR
UPDATE payments SET total_amount = 800 WHERE id = '00000000-0000-0000-0000-000000008f03';   -- an approved voucher is still frozen: must ERROR
\set ON_ERROR_STOP 1
UPDATE payments SET reference = 'FT-9001' WHERE id = '00000000-0000-0000-0000-000000008f03';   -- filled in once
\set ON_ERROR_STOP 0
UPDATE payments SET reference = 'FT-9002' WHERE id = '00000000-0000-0000-0000-000000008f03';   -- not a second time: must ERROR
\set ON_ERROR_STOP 1
SELECT post_payment('00000000-0000-0000-0000-000000008f03') IS NOT NULL AS paid_by_bank;
-- the bank statement: the deposit, the payment and a charge
INSERT INTO statement_lines (id, church_id, money_account_id, statement_date, description, reference, amount) VALUES
 ('00000000-0000-0000-0000-000000008c01', current_church_id(), '00000000-0000-0000-0000-0000000000d3', church_today(), 'Cash deposit',  'DEP4401', 2000),
 ('00000000-0000-0000-0000-000000008c02', current_church_id(), '00000000-0000-0000-0000-0000000000d3', church_today(), 'Transfer out',  'ft 9001', -700),
 ('00000000-0000-0000-0000-000000008c03', current_church_id(), '00000000-0000-0000-0000-0000000000d3', church_today(), 'Monthly fee',   'CHG-12',  -15);
SELECT document_type, reference, amount, statement_amount, match_status FROM v_document_reconciliation
 WHERE document_id IN ('00000000-0000-0000-0000-000000008d01', '00000000-0000-0000-0000-000000008f03') ORDER BY document_type;   -- both matched
SELECT match_statement_references('00000000-0000-0000-0000-0000000000d3') AS marked;    -- 2
SELECT document_type, match_status FROM v_document_reconciliation
 WHERE document_id IN ('00000000-0000-0000-0000-000000008d01', '00000000-0000-0000-0000-000000008f03') ORDER BY document_type;   -- both reconciled
SELECT reference, amount, direction, same_reference_on FROM v_statement_lines_unmatched
 WHERE money_account_id = '00000000-0000-0000-0000-0000000000d3' ORDER BY amount;       -- the fee, and the old slip 77 (a receipt, amount differs)
SELECT money_account_balance('00000000-0000-0000-0000-0000000000d3') AS bank_before_charge \gset
\set ON_ERROR_STOP 0
SELECT record_bank_charge('00000000-0000-0000-0000-000000008c02');                      -- already reconciled: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000b8';
SELECT record_bank_charge('00000000-0000-0000-0000-000000008c03');                      -- may not reconcile: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT record_bank_charge('00000000-0000-0000-0000-000000008c03') IS NOT NULL AS charge_recorded;
SELECT :bank_before_charge - money_account_balance('00000000-0000-0000-0000-0000000000d3') AS taken_from_bank,
       (SELECT matched_entry_id IS NOT NULL FROM statement_lines WHERE id = '00000000-0000-0000-0000-000000008c03') AS line_reconciled;   -- 15, t

\echo '--- finding 8: the next fiscal year is there before it is needed'
SELECT name, status, (SELECT count(*) FROM accounting_periods p WHERE p.fiscal_year_id = f.id) AS months
FROM fiscal_years f ORDER BY start_date;                                               -- 2026 and 2027 (made when a month was closed)
SELECT ensure_next_fiscal_year() AS made_another;                                      -- f: 2027 is enough for now
-- nobody made the new year: the first posting dated in it makes it
DELETE FROM fiscal_years WHERE name = '2027';
INSERT INTO journal_entries (id, church_id, entry_date, description)
VALUES ('00000000-0000-0000-0000-000000008e11', current_church_id(), '2027-01-02', 'First entry of the new year');
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
SELECT current_church_id(), '00000000-0000-0000-0000-000000008e11', n, a.id, f.id,
       CASE WHEN n = 1 THEN '00000000-0000-0000-0000-0000000000d2'::uuid END, CASE WHEN n = 1 THEN 10 ELSE 0 END, CASE WHEN n = 2 THEN 10 ELSE 0 END
FROM (VALUES (1, '1100'), (2, '4900')) x(n, code) JOIN ledger_accounts a ON a.code = x.code JOIN funds f ON f.code = 'LOCAL';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000008e11';
SELECT fy.name AS posted_in_year FROM journal_entries e JOIN accounting_periods p ON p.id = e.period_id
JOIN fiscal_years fy ON fy.id = p.fiscal_year_id WHERE e.id = '00000000-0000-0000-0000-000000008e11';   -- 2027
\set ON_ERROR_STOP 0
INSERT INTO journal_entries (church_id, entry_date, description, status)
VALUES (current_church_id(), '2029-03-01', 'far ahead', 'posted');                     -- beyond the window, no year is made: must ERROR
SELECT close_fiscal_year();                                                            -- no year has ended yet: must ERROR
SELECT create_due_fiscal_years();                                                      -- platform admin only: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT create_due_fiscal_years() AS churches_given_a_year;                             -- 0: nothing is due
RESET ROLE;

\echo '--- finding 9: a new church is set up ready for its first receipt'
INSERT INTO churches (id, name, code, conference_id, currency_code, default_language) VALUES
 ('00000000-0000-0000-0000-00000000eeee', 'Mikocheni SDA', 'mikocheni', '00000000-0000-0000-0000-0000000000c1', 'TZS', 'sw');
INSERT INTO users (id, username, full_name) VALUES ('00000000-0000-0000-0000-0000000000ad', 'mikocheni.admin', 'Mikocheni Administrator'),
 ('00000000-0000-0000-0000-0000000000ae', 'mikocheni.treasurer', 'Mikocheni Treasurer');
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000eeee';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a4';
SELECT s ->> 'ready_for_first_receipt' AS ready, jsonb_array_length(s -> 'missing') AS things_missing
FROM church_setup_status('00000000-0000-0000-0000-00000000eeee') s;                     -- false, 8 (only the subscription is there)
\set ON_ERROR_STOP 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT onboard_church('00000000-0000-0000-0000-00000000eeee', '00000000-0000-0000-0000-0000000000ad');   -- not a platform admin: must ERROR
SELECT church_setup_status('00000000-0000-0000-0000-00000000eeee');                     -- not their church: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
-- the first fiscal year is 2025 here, so that a year end can be shown below
SELECT s ->> 'ready_for_first_receipt' AS ready, s -> 'missing' AS missing, s ->> 'money_accounts' AS money_accounts
FROM onboard_church('00000000-0000-0000-0000-00000000eeee', '00000000-0000-0000-0000-0000000000ad', '2025-01-01') s;   -- false, ["cash_drawer_with_custodian"], 2 (part 26)
-- running it again changes nothing; a bank account is added with the church's details
SELECT s ->> 'money_accounts' AS money_accounts, s ->> 'bank_or_mobile_money_account' AS has_bank
FROM onboard_church('00000000-0000-0000-0000-00000000eeee', '00000000-0000-0000-0000-0000000000ad', NULL,
       '[{"name": "CRDB current", "kind": "bank", "institution_name": "CRDB", "account_number": "0150-1"}]') s;      -- 3, true
SET app.current_user_id = '00000000-0000-0000-0000-0000000000ad';
SELECT has_permission('users.manage') AS first_administrator, has_permission('receipts.create') AS administrator_takes_money,
       church_setup_status() ->> 'ready_for_first_receipt' AS ready;                      -- t, f, false: the drawer has nobody yet
-- the Administrator adds the church's Treasurer and puts the first drawer in their name (part 26)
INSERT INTO church_users (church_id, user_id) VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000ae');
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-0000000000ae', id FROM roles WHERE name = 'Treasurer';
UPDATE money_accounts SET custodian_user_id = '00000000-0000-0000-0000-0000000000ae' WHERE name = 'Cash drawer 1';
SELECT church_setup_status() ->> 'ready_for_first_receipt' AS ready;                      -- true
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, money_account_id, payer_type, payer_name, total_amount)
SELECT current_church_id(), id, 'anonymous', 'By the Administrator', 100 FROM money_accounts WHERE name = 'Cash drawer 1';   -- no posting rights: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000ae';
SELECT name, kind, custodian_user_id = current_app_user_id() AS in_treasurers_name FROM money_accounts ORDER BY name;
SELECT name, status FROM fiscal_years ORDER BY start_date;                             -- 2025 and 2026: carried forward to today
INSERT INTO receipts (id, church_id, money_account_id, payer_type, payer_name, total_amount)
SELECT '00000000-0000-0000-0000-000000008a11', current_church_id(), id, 'anonymous', 'First offering', 5000
FROM money_accounts WHERE name = 'Cash drawer 1';
INSERT INTO receipt_lines (church_id, receipt_id, line_no, category_id, amount)
SELECT current_church_id(), '00000000-0000-0000-0000-000000008a11', 1, id, 5000 FROM giving_categories WHERE code = 'COMBINED';
SELECT post_receipt('00000000-0000-0000-0000-000000008a11') IS NOT NULL AS first_receipt_on_day_one;

\echo '--- finding 8: the year-end step (Mikocheni''s year 2025)'
INSERT INTO journal_entries (id, church_id, entry_date, description) VALUES
 ('00000000-0000-0000-0000-000000008e21', current_church_id(), '2025-06-15', 'Offerings 2025'),
 ('00000000-0000-0000-0000-000000008e22', current_church_id(), '2025-09-01', 'Electricity 2025');
INSERT INTO journal_lines (church_id, entry_id, line_no, account_id, fund_id, money_account_id, debit, credit)
SELECT current_church_id(), x.e::uuid, x.n, a.id, f.id, CASE WHEN a.code = '1100' THEN m.id END, x.dr, x.cr
FROM (VALUES ('00000000-0000-0000-0000-000000008e21', 1, '1100', 10000, 0),
             ('00000000-0000-0000-0000-000000008e21', 2, '4100', 0, 10000),
             ('00000000-0000-0000-0000-000000008e22', 1, '5100', 3000, 0),
             ('00000000-0000-0000-0000-000000008e22', 2, '1100', 0, 3000)) x(e, n, code, dr, cr)
JOIN ledger_accounts a ON a.code = x.code JOIN funds f ON f.code = 'LOCAL' JOIN money_accounts m ON m.name = 'Cash drawer 1';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000008e21';
UPDATE journal_entries SET status = 'posted' WHERE id = '00000000-0000-0000-0000-000000008e22';
SELECT id AS fy25 FROM fiscal_years WHERE name = '2025' \gset
\set ON_ERROR_STOP 0
SELECT close_fiscal_year(:'fy25');                                                     -- its months are still open: must ERROR
\set ON_ERROR_STOP 1
SELECT close_sabbath('2025-12-27') IS NOT NULL AS sabbaths_of_2025_closed;
DO $$ DECLARE r record; BEGIN
    FOR r IN SELECT id FROM accounting_periods WHERE end_date <= '2025-12-31' ORDER BY start_date LOOP
        PERFORM close_accounting_period(r.id);
    END LOOP;
END $$;
SELECT balance AS local_fund_before FROM v_fund_balances WHERE code = 'LOCAL';         -- 9100 (7,000 from 2025 and 2,100 of today's offering)
SELECT c ->> 'fiscal_year' AS year, c ->> 'income' AS income, c ->> 'expenses' AS expenses, c ->> 'result' AS result,
       c ->> 'year_end_entry' IS NOT NULL AS entry_posted
FROM close_fiscal_year() c;                                                            -- 2025, 10000, 3000, 7000, t
SELECT account_code, account_name, balance FROM v_trial_balance WHERE account_code IN ('3100', '4100', '5100') ORDER BY 1;   -- 7000, 2100 (this year's), 0
SELECT balance AS local_fund_after FROM v_fund_balances WHERE code = 'LOCAL';          -- 9100: unchanged
SELECT name, status, times_closed, year_end_entry_id IS NOT NULL AS has_entry FROM fiscal_years ORDER BY start_date;   -- 2025 closed; 2026 and 2027 open
\set ON_ERROR_STOP 0
UPDATE fiscal_years SET status = 'open' WHERE id = :'fy25';                            -- only through the step: must ERROR
INSERT INTO journal_entries (church_id, entry_date, source_type, description, status)
VALUES (current_church_id(), '2025-12-31', 'year_end', 'by hand', 'posted');           -- only through the step: must ERROR
SELECT reopen_accounting_period(id, 'late invoice') FROM accounting_periods WHERE end_date = '2025-12-31';   -- the year is closed: must ERROR
SELECT reopen_fiscal_year(:'fy25', ' ');                                               -- no reason: must ERROR
\set ON_ERROR_STOP 1
SELECT reopen_fiscal_year(:'fy25', 'A December invoice was missed');
SELECT account_code, balance FROM v_trial_balance WHERE account_code IN ('3100', '4100', '5100') ORDER BY 1;   -- 0, 12100, 3000
SELECT close_fiscal_year(:'fy25', 'Closed again') ->> 'result' AS result_again;        -- 7000
SELECT status, times_closed, reopen_reason IS NULL AS reopen_cleared FROM fiscal_years WHERE id = :'fy25';   -- closed, 2, t
RESET ROLE;

\echo '--- part 24: the records of Phase 1 check their permission in the database'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';     -- a teller: may view members, nothing more
\set ON_ERROR_STOP 0
INSERT INTO people (church_id, first_name, last_name) VALUES (current_church_id(), 'Not', 'Allowed');   -- must ERROR
UPDATE people SET notes = 'x' WHERE id = '00000000-0000-0000-0000-000000000e01';                       -- must ERROR
INSERT INTO groups (church_id, group_type_id, name) SELECT church_id, id, 'Not allowed' FROM group_types LIMIT 1;   -- must ERROR
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, current_app_user_id(), id FROM roles WHERE name = 'Administrator';                   -- gives oneself a role: must ERROR
UPDATE church_settings SET value = '"immediate"' WHERE key = 'notifications.send_mode';                 -- must ERROR
UPDATE users SET password_hash = 'x' WHERE id = '00000000-0000-0000-0000-0000000000a3';                 -- another's password: must ERROR
INSERT INTO user_tokens (user_id, purpose, token_hash, expires_at)
VALUES ('00000000-0000-0000-0000-0000000000a3', 'password_reset', 'stolen', now() + interval '1 hour'); -- a link for another login: must ERROR
DELETE FROM users WHERE id = '00000000-0000-0000-0000-0000000000a3';                                    -- must ERROR
\set ON_ERROR_STOP 1
UPDATE users SET phone = '+255700000005' WHERE id = current_app_user_id() RETURNING 'own login' AS teller_may_change;
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';     -- the treasurer keeps members but not money accounts or users
INSERT INTO people (church_id, first_name, last_name) VALUES (current_church_id(), 'Zawadi', 'Mrema') RETURNING 'added' AS treasurer_adds_a_person;
\set ON_ERROR_STOP 0
INSERT INTO money_accounts (church_id, name, kind, ledger_account_id)
SELECT current_church_id(), 'Vault 3', 'safe', id FROM ledger_accounts WHERE system_tag = 'cash';       -- must ERROR
INSERT INTO users (username, full_name) VALUES ('by-treasurer', 'Not Allowed');                         -- must ERROR
\set ON_ERROR_STOP 1

\echo '--- the Administrator invites a user; nobody sets another''s password'
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO users (id, username, full_name) VALUES ('00000000-0000-0000-0000-000000002401', 'clerk24', 'New Clerk');
INSERT INTO church_users (church_id, user_id) VALUES (current_church_id(), '00000000-0000-0000-0000-000000002401');
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-000000002401', id FROM roles WHERE name = 'Clerk';
INSERT INTO user_tokens (user_id, purpose, token_hash, expires_at)
VALUES ('00000000-0000-0000-0000-000000002401', 'invite', 'hash-of-the-link', now() + interval '7 days');
UPDATE users SET full_name = 'New Clerk Mushi' WHERE id = '00000000-0000-0000-0000-000000002401' RETURNING full_name;
UPDATE churches SET phone = '+255 22 000 0000' RETURNING phone AS church_phone_by_its_admin;
\set ON_ERROR_STOP 0
INSERT INTO users (username, full_name, password_hash) VALUES ('with-password', 'Not Allowed', 'x');    -- a new login has no password: must ERROR
UPDATE users SET password_hash = 'x' WHERE id = '00000000-0000-0000-0000-000000002401';                 -- must ERROR
UPDATE users SET full_name = 'Taken over' WHERE id = '00000000-0000-0000-0000-0000000000a4';            -- not a user of this church: must ERROR
INSERT INTO user_tokens (user_id, purpose, token_hash, expires_at)
VALUES ('00000000-0000-0000-0000-0000000000a4', 'password_reset', 'x', now() + interval '1 hour');      -- the platform admin's login: must ERROR
DELETE FROM roles WHERE name = 'Clerk';                                                                 -- a system role: must ERROR
DELETE FROM role_permissions rp USING roles r
 WHERE r.id = rp.role_id AND r.name = 'Administrator' AND rp.permission_code = 'users.manage';          -- must ERROR
UPDATE church_users SET is_active = false WHERE user_id = current_app_user_id();                        -- the only Administrator: must ERROR
UPDATE churches SET currency_code = 'USD';                                                              -- the platform admin's: must ERROR
SELECT save_church('{"name": "Sneaked in", "code": "sneaked"}');                                        -- not a platform admin: must ERROR
SELECT * FROM church_administrators(current_church_id());                                               -- not a platform admin: must ERROR
\set ON_ERROR_STOP 1
SELECT (SELECT count(*) FROM church_user_roles cur JOIN roles r ON r.id = cur.role_id AND r.name = 'Administrator') AS administrators,
       (SELECT is_active FROM church_users WHERE user_id = current_app_user_id()) AS still_active;      -- 1, t

\echo '--- the platform admin adds a conference and a church from the app'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT save_organization('Northern Field', 'field', 'NF') IS NOT NULL AS organization_added;
SELECT save_church('{"name": "Kinondoni SDA", "code": "Kinondoni", "city": "Dar es Salaam"}') AS kin \gset
SELECT name, code, currency_code, timezone, default_language, church_has_service(id, 'platform') AS default_package
FROM churches WHERE id = :'kin';                                        -- kinondoni, TZS, Africa/Dar_es_Salaam, sw, t
SELECT save_church('{"phone": "+255 700 000 024", "default_language": "en"}', :'kin') = :'kin' AS changed;
SELECT name, phone, default_language, city FROM churches WHERE id = :'kin';   -- the name and city stay
\set ON_ERROR_STOP 0
SELECT save_church('{"name": "Second Kinondoni", "code": "kinondoni"}');                  -- the code is taken: must ERROR
SELECT save_church('{"timezone": "Mars/Base"}', :'kin');                                  -- must ERROR
SELECT save_church('{"currency_code": "USD"}', '00000000-0000-0000-0000-00000000aaaa');   -- Temeke has posted in TZS: must ERROR
\set ON_ERROR_STOP 1
SELECT username, has_password, is_active FROM church_administrators('00000000-0000-0000-0000-00000000aaaa');
SELECT count(*) > 0 AS sees_sender_id_requests FROM church_sms_sender_ids;
RESET ROLE;

\echo '--- part 25: a teller adds a new giver at the desk, marked as a visitor for the Clerk to confirm'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';     -- the teller
SELECT add_giver('Mgeni', 'Mpya', '0755 123 456') AS visitor \gset
SELECT first_name, membership_status, is_active, is_provisional, provisional_by = current_app_user_id() AS by_the_teller
FROM people WHERE id = :'visitor';                                      -- Mgeni, non_member, t, t, t
SELECT full_name, match_kind FROM search_people('mgeni');               -- found at once, for the receipt
\set ON_ERROR_STOP 0
SELECT add_giver('Mgeni', 'Tena', '+255 755 123 456');                  -- that phone is on record: must ERROR
SELECT add_giver(' ', 'Mpya');                                          -- no first name: must ERROR
UPDATE people SET last_name = 'Changed' WHERE id = :'visitor';          -- a teller changes nobody: must ERROR
SELECT confirm_person(:'visitor');                                      -- the Clerk's step: must ERROR
INSERT INTO people (church_id, first_name, last_name, is_provisional)
VALUES (current_church_id(), 'By', 'Hand', true);                       -- must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';     -- the elder has no role in this church
SELECT add_giver('Not', 'Allowed');                                     -- must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';     -- holds members.manage
SELECT first_name, last_name, added_by_name, receipts FROM v_people_to_confirm;   -- Mgeni Mpya, by the teller, 0
UPDATE people SET middle_name = 'J', date_of_birth = '1992-04-04' WHERE id = :'visitor';
SELECT confirm_person(:'visitor');
SELECT is_provisional, provisional_by IS NOT NULL AS still_says_who FROM people WHERE id = :'visitor';   -- f, t
\set ON_ERROR_STOP 0
SELECT confirm_person(:'visitor');                                      -- not waiting any more: must ERROR
UPDATE people SET is_provisional = true WHERE id = :'visitor';          -- only add_giver marks: must ERROR
\set ON_ERROR_STOP 1
SELECT count(*) AS waiting FROM v_people_to_confirm;                    -- 0
RESET ROLE;

\echo '--- part 27: a receipt goes only into a money account its teller may receive into; pledges need a permission'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';     -- the teller, custodian of Teller 2
SELECT may_receive_into('00000000-0000-0000-0000-0000000000d5') IS NULL AS own_drawer,
       may_receive_into('00000000-0000-0000-0000-0000000000d1') AS another_tellers_drawer,
       may_receive_into('00000000-0000-0000-0000-0000000000d3', 'cash') AS cash_into_the_bank,
       may_receive_into('00000000-0000-0000-0000-0000000000d3', 'bank_transfer') IS NULL AS transfer_into_the_bank;
INSERT INTO receipts (id, church_id, money_account_id, payer_type, payer_name, total_amount)
VALUES ('00000000-0000-0000-0000-000000002701', current_church_id(), '00000000-0000-0000-0000-0000000000d5', 'anonymous', 'Plate', 100);
\set ON_ERROR_STOP 0
UPDATE receipts SET money_account_id = '00000000-0000-0000-0000-0000000000d1'
 WHERE id = '00000000-0000-0000-0000-000000002701';                     -- a draft moved to another teller's drawer: must ERROR
INSERT INTO receipts (church_id, money_account_id, payer_type, payer_name, total_amount)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d1', 'anonymous', 'Plate', 100);   -- another teller's drawer: must ERROR
INSERT INTO receipts (church_id, money_account_id, payer_type, payer_name, total_amount)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d2', 'anonymous', 'Plate', 100);   -- straight into the safe: must ERROR
INSERT INTO receipts (church_id, money_account_id, payer_type, payer_name, total_amount)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d3', 'anonymous', 'Plate', 100);   -- cash into the bank: must ERROR
INSERT INTO pledge_campaigns (church_id, name, category_id, start_date)
SELECT current_church_id(), 'Teller''s own campaign', id, church_today() FROM giving_categories WHERE code = 'BUILDING';   -- must ERROR
\set ON_ERROR_STOP 1
SELECT money_account_id = '00000000-0000-0000-0000-0000000000d5' AS draft_stayed_in_own_drawer
FROM receipts WHERE id = '00000000-0000-0000-0000-000000002701';        -- t
DELETE FROM receipts WHERE id = '00000000-0000-0000-0000-000000002701';
-- the Administrator allows the teller to receive into Teller 1 as well
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO money_account_users (church_id, money_account_id, user_id, can_receive)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d1', '00000000-0000-0000-0000-0000000000a5', true);
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT may_receive_into('00000000-0000-0000-0000-0000000000d1') IS NULL AS allowed_now;   -- t
-- pledges: the Treasurer and Assistant Treasurer set up campaigns; a teller writes down a pledge
SELECT has_permission('pledges.manage') AS teller_manages_pledges;      -- f
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT has_permission('pledges.manage') AS treasurer_manages_pledges;   -- t
INSERT INTO pledge_campaigns (id, church_id, name, category_id, start_date)
SELECT '00000000-0000-0000-0000-000000002711', current_church_id(), 'Church van', id, church_today()
FROM giving_categories WHERE code = 'BUILDING';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
INSERT INTO pledges (id, church_id, campaign_id, person_id, amount)
VALUES ('00000000-0000-0000-0000-000000002712', current_church_id(), '00000000-0000-0000-0000-000000002711',
        '00000000-0000-0000-0000-000000000e03', 5000);
SELECT entered_via, entered_by = current_app_user_id() AS by_the_teller FROM pledges
 WHERE id = '00000000-0000-0000-0000-000000002712';                     -- office, t
\set ON_ERROR_STOP 0
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';     -- the elder has no role in this church
UPDATE pledges SET amount = 1 WHERE id = '00000000-0000-0000-0000-000000002712';           -- must ERROR
DELETE FROM pledge_campaigns WHERE id = '00000000-0000-0000-0000-000000002711';            -- must ERROR
\set ON_ERROR_STOP 1
SELECT amount FROM pledges WHERE id = '00000000-0000-0000-0000-000000002712';              -- 5000.00
RESET ROLE;
\echo '--- part 28: deposits and withdrawals with a second person, refusing and withdrawing on record, a reversed deposit frees its batch, account statements'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
-- the elder gets the system Pastor / Elder role: a second person on transfers, who does not ask
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-0000000000a2', id FROM roles
 WHERE church_id = current_church_id() AND name = 'Pastor / Elder';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT has_permission('transfers.approve') AS elder_approves, has_permission('transfers.create') AS elder_asks;   -- t, f
-- the Assistant Treasurer asks to bank 20,000 from Vault 2, carrying the counted midweek batch
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000b8';
SELECT money_account_balance('00000000-0000-0000-0000-000000001207') AS vault_before,
       money_account_balance('00000000-0000-0000-0000-0000000000d3') AS bank_before \gset
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d3',
                              20000, NULL, 'Banking the week', NULL,
                              ARRAY['00000000-0000-0000-0000-0000000070b2'::uuid]) AS dep \gset
SELECT status, requested_by = current_app_user_id() AS by_the_assistant, batches FROM v_money_transfers WHERE id = :'dep';   -- pending_approval, t, 1
\set ON_ERROR_STOP 0
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d3',
                              :vault_before - 19999);                   -- with what is waiting, more than the vault holds: must ERROR
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-0000000000d3', '00000000-0000-0000-0000-000000001207', 100);   -- a deposit out of the bank: must ERROR
SELECT request_money_transfer('bank_withdrawal', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d2', 100);   -- a withdrawal from a safe: must ERROR
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d3', 0);     -- nothing: must ERROR
SELECT request_money_transfer('bank_withdrawal', '00000000-0000-0000-0000-0000000000d3', '00000000-0000-0000-0000-0000000000d2',
                              100, 'CHQ 1', NULL, NULL, ARRAY['00000000-0000-0000-0000-0000000000b1'::uuid]);   -- a withdrawal carries no batch: must ERROR
SELECT approve_money_transfer(:'dep');                                  -- own request: must ERROR
SELECT reject_money_transfer(:'dep', 'Changed my mind');                -- own request is withdrawn, not refused: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';     -- church admin C: only the Administrator role counts below
DELETE FROM church_user_roles WHERE user_id = '00000000-0000-0000-0000-0000000000a3'
   AND role_id IN (SELECT id FROM roles WHERE name IN ('Assistant Treasurer', 'Pastor / Elder'));
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d3', 100);   -- the Administrator does not ask: must ERROR
SELECT approve_money_transfer(:'dep');                                  -- nor approve: must ERROR
SELECT reject_money_transfer(:'dep', 'No');                             -- nor refuse: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';     -- the elder
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d3', 100);   -- an elder does not ask: must ERROR
SELECT approve_money_transfer(:'dep');                                  -- no slip number yet: must ERROR
SELECT reject_money_transfer(:'dep', '  ');                             -- no reason: must ERROR
UPDATE money_transfers SET status = 'rejected' WHERE id = :'dep';       -- nor by a direct write: must ERROR
SELECT set_money_transfer_reference(:'dep', 'SLIP 28-1');               -- only who may ask fills it in: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000b8';
SELECT set_money_transfer_reference(:'dep', 'SLIP 28-1');
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_money_transfer(:'dep') IS NOT NULL AS approved_by_the_elder;                 -- t
SELECT status, approved_by_name FROM v_money_transfers WHERE id = :'dep';                   -- posted, Elder B
SELECT status FROM collection_batches WHERE id = '00000000-0000-0000-0000-0000000070b2';    -- deposited
SELECT money_account_balance('00000000-0000-0000-0000-000000001207') = :vault_before - 20000 AS vault_down,
       money_account_balance('00000000-0000-0000-0000-0000000000d3') = :bank_before + 20000 AS bank_up;   -- t, t

-- a second deposit is refused with a reason; a third is withdrawn by the one who asked
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000b8';
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d3',
                              5000, 'SLIP 28-2') AS dep2 \gset
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d3',
                              700, 'SLIP 28-3') AS dep3 \gset
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT reject_money_transfer(:'dep2', 'The slip shows 4,500');
\set ON_ERROR_STOP 0
SELECT cancel_money_transfer(:'dep3');                                  -- only the one who asked: must ERROR
SELECT approve_money_transfer(:'dep2');                                 -- already refused: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000b8';
SELECT cancel_money_transfer(:'dep3', 'Entered twice');
SELECT status, decided_by_name, decision_note FROM v_money_transfers WHERE id IN (:'dep2', :'dep3') ORDER BY amount DESC;
                                                                        -- rejected, Treasurer A, the slip ...; cancelled, the assistant, Entered twice
SELECT action, comment FROM approval_actions WHERE document_type = 'money_transfer' AND document_id = :'dep2';   -- rejected, with the reason
SELECT money_account_waiting_out('00000000-0000-0000-0000-000000001207') AS nothing_waiting;   -- 0

-- the Treasurer withdraws 3,000 from the bank to the main safe; the elder approves (the Assistant Treasurer cannot: part 59)
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT request_money_transfer('bank_withdrawal', '00000000-0000-0000-0000-0000000000d3', '00000000-0000-0000-0000-0000000000d2',
                              3000, 'CHQ 000281', 'Cash for the week') AS wd \gset
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000b8';
\set ON_ERROR_STOP 0
SELECT approve_money_transfer(:'wd');                                   -- the Assistant Treasurer: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_money_transfer(:'wd') IS NOT NULL AS withdrawn;          -- t

-- the first deposit was a mistake: the Treasurer asks to reverse it and the elder approves; its batch is free again
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT request_money_transfer_reversal(:'dep', 'Banked into the wrong account') AS rev \gset
SELECT reversal_status, reversal_requested_by_name FROM v_money_transfers WHERE id = :'dep';   -- pending, Treasurer A
\set ON_ERROR_STOP 0
SELECT approve_void_request(:'rev');                                    -- own request: must ERROR
UPDATE collection_batches SET status = 'counted', deposit_transfer_id = NULL
 WHERE id = '00000000-0000-0000-0000-0000000070b2';                     -- its deposit still stands: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_void_request(:'rev') IS NOT NULL AS reversed_by_the_elder;                   -- t
SELECT status, reversal_status FROM v_money_transfers WHERE id = :'dep';                    -- reversed, approved
SELECT status, deposit_transfer_id IS NULL AS free FROM collection_batches
 WHERE id = '00000000-0000-0000-0000-0000000070b2';                     -- counted, t
SELECT money_account_balance('00000000-0000-0000-0000-000000001207') = :vault_before AS vault_back;   -- t
-- the batch goes on the deposit that is really made
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000b8';
SELECT request_money_transfer('bank_deposit', '00000000-0000-0000-0000-000000001207', '00000000-0000-0000-0000-0000000000d6',
                              20000, 'MP28XYZ', 'Banking the week', NULL,
                              ARRAY['00000000-0000-0000-0000-0000000070b2'::uuid]) AS dep4 \gset
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT approve_money_transfer(:'dep4') IS NOT NULL AS banked_again;     -- t
SELECT batch_status, deposited_to_name FROM v_batch_deposits WHERE batch_id = '00000000-0000-0000-0000-0000000070b2';   -- deposited, M-Pesa till

-- the vault's statement for today: out 20,000, back in 20,000, out 20,000, with the other account and the slip
SELECT what, document_number IS NOT NULL AS numbered, reference, other_account, money_in, money_out,
       balance_after = :vault_before - CASE WHEN money_in IS NULL THEN 20000 ELSE 0 END AS balance_right
FROM money_account_statement('00000000-0000-0000-0000-000000001207', church_today(), church_today())
ORDER BY posted_at DESC, entry_number DESC LIMIT 3;
SELECT money_account_balance_on('00000000-0000-0000-0000-000000001207', church_today()) = :vault_before - 20000 AS closing,
       money_account_balance_on('00000000-0000-0000-0000-000000001207', DATE '2020-01-01') AS before_anything;   -- t, 0
-- a teller reads their own drawer and no other account
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT may_see_money_account('00000000-0000-0000-0000-0000000000d5') AS own_drawer,
       may_see_money_account('00000000-0000-0000-0000-000000001207') AS the_vault;          -- t, f
SELECT count(*) > 0 AS own_statement FROM money_account_statement('00000000-0000-0000-0000-0000000000d5');   -- t
\set ON_ERROR_STOP 0
SELECT * FROM money_account_statement('00000000-0000-0000-0000-000000001207');              -- must ERROR
SELECT money_account_balance_on('00000000-0000-0000-0000-0000000000d3', church_today());    -- must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;

\echo '--- part 29: each user''s own language, the church''s language, Swahili names for the standard giving and funds'
-- the churches that were Swahili when the part was installed got the names; the English one did not
SELECT c.code, c.default_language,
       (SELECT name_local FROM giving_categories g WHERE g.church_id = c.id AND g.code = 'TITHE') AS tithe,
       (SELECT name_local FROM funds f WHERE f.church_id = c.id AND f.code = 'CONF_OFF') AS conference_fund
FROM churches c WHERE c.code IN ('temeke', 'other') ORDER BY c.code;      -- other: en, NULL, NULL; temeke: sw, Zaka, Sadaka za Konferensi
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
-- a teller follows the church until they choose
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT my_language() AS follows_the_church;                              -- sw
SELECT set_my_language('en');
SELECT my_language() AS own_choice;                                      -- en
SELECT set_my_language(' SW ');
SELECT my_language() AS own_choice, (SELECT language FROM users WHERE id = current_app_user_id()) AS kept;   -- sw, sw
\set ON_ERROR_STOP 0
SELECT set_my_language('fr');                                            -- the screens have no French: must ERROR
UPDATE users SET language = 'fr' WHERE id = current_app_user_id();       -- nor by a direct write: must ERROR
UPDATE users SET language = 'en' WHERE id = '00000000-0000-0000-0000-0000000000a1';   -- someone else's: must ERROR
\set ON_ERROR_STOP 1
SELECT set_my_language(NULL);
SELECT my_language() AS follows_the_church_again;                        -- sw
-- the church's Administrator changes the church's language; a user who has not chosen follows it
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
UPDATE churches SET default_language = 'en' RETURNING default_language;
SELECT my_language() AS administrator_follows;                           -- en
SELECT name_local AS a_name_once_given_stays FROM giving_categories WHERE code = 'TITHE';   -- Zaka
UPDATE churches SET default_language = 'sw' RETURNING default_language;
\set ON_ERROR_STOP 0
UPDATE churches SET default_language = 'fr';                             -- must ERROR
\set ON_ERROR_STOP 1
-- the platform admin makes the English church a Swahili one: its standard giving and funds get their Swahili names,
-- and a name the church wrote itself is left alone
RESET ROLE;
UPDATE funds SET name_local = 'Mfuko wa jengo jipya' WHERE church_id = '00000000-0000-0000-0000-00000000bbbb' AND code = 'BUILDING';
SET ROLE tester;
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a4';
SELECT save_church('{"default_language": "sw"}', '00000000-0000-0000-0000-00000000bbbb') IS NOT NULL AS made_swahili;
RESET ROLE;
SELECT (SELECT string_agg(code || '=' || name_local, ', ' ORDER BY code) FROM giving_categories
         WHERE church_id = '00000000-0000-0000-0000-00000000bbbb') AS giving,
       (SELECT name_local FROM funds WHERE church_id = '00000000-0000-0000-0000-00000000bbbb' AND code = 'BUILDING') AS own_name_kept;
-- a giving category added to a Swahili church later gets its name too, when it is a standard one
INSERT INTO giving_categories (church_id, code, name, kind)
VALUES ('00000000-0000-0000-0000-00000000eeee', 'CAMP2', 'Second camp meeting offering', 'offering') RETURNING name_local;   -- NULL: not a standard code
SELECT name_local FROM giving_categories WHERE church_id = '00000000-0000-0000-0000-00000000eeee' AND code = 'TITHE';       -- Zaka (set up as a Swahili church)
-- Swahili email wording is built in now
SELECT subject FROM render_notification('00000000-0000-0000-0000-00000000aaaa', 'receipt_issued', 'email', 'sw', 'giver',
       '{"receipt_number": "R-1", "church_name": "Temeke SDA"}'::jsonb);   -- Risiti yako R-1 kutoka Temeke SDA
\echo '--- part 30: asking for an expense in one step, preparing a voucher, sending it back, paying it; the remittance; permissions on payees, categories and voucher lines'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
-- a teller keeps no payees or expense categories and asks for no expense
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
INSERT INTO payees (church_id, name) VALUES (current_church_id(), 'By a teller');                          -- must ERROR
UPDATE expense_categories SET name = 'Changed by a teller' WHERE name = 'Transport';                       -- must ERROR
SELECT request_expense((SELECT id FROM funds WHERE code = 'LOCAL'), 'By a teller',
                       (SELECT jsonb_build_array(jsonb_build_object('category_id', id, 'amount', 10)) FROM expense_categories WHERE name = 'Transport'));   -- must ERROR
\set ON_ERROR_STOP 1
-- the Treasurer: a category points at an expense account; conference money is not asked for; a request has lines
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
UPDATE expense_categories SET account_id = (SELECT id FROM ledger_accounts WHERE code = '2100') WHERE name = 'Transport';   -- must ERROR
SELECT request_expense((SELECT id FROM funds WHERE code = 'TITHE'), 'From tithe',
                       (SELECT jsonb_build_array(jsonb_build_object('category_id', id, 'amount', 10)) FROM expense_categories WHERE name = 'Transport'));   -- must ERROR
SELECT request_expense((SELECT id FROM funds WHERE code = 'LOCAL'), 'No lines', '[]');                     -- must ERROR
SELECT request_expense((SELECT id FROM funds WHERE code = 'LOCAL'), ' ', '[{"amount": 5}]');               -- must ERROR
\set ON_ERROR_STOP 1
SELECT request_expense((SELECT id FROM funds WHERE code = 'LOCAL'), 'Choir trip to Morogoro',
                       (SELECT jsonb_agg(jsonb_build_object('category_id', id, 'amount', CASE name WHEN 'Transport' THEN 150 ELSE 50 END,
                                                            'description', lower(name)) ORDER BY name DESC)
                          FROM expense_categories WHERE name IN ('Transport', 'Stationery and printing'))) AS req30 \gset
SELECT status, total_amount, request_number IS NOT NULL AS numbered,
       (SELECT count(*) FROM expense_request_lines WHERE request_id = :'req30') AS lines
FROM expense_requests WHERE id = :'req30';                                                                  -- submitted, 200.00, t, 2
\set ON_ERROR_STOP 0
SELECT prepare_payment_voucher('00000000-0000-0000-0000-0000000000d2', 'cash',
                               jsonb_build_array(jsonb_build_object('expense_request_id', :'req30', 'amount', 200)));   -- not approved yet: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_expense_request(:'req30', 'Board minute 30') IS NOT NULL AS approved;
SELECT expense_request_uncommitted(:'req30') AS free_before;                                                -- 200.00
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT prepare_payment_voucher('00000000-0000-0000-0000-0000000000d2', 'cheque',
                               jsonb_build_array(jsonb_build_object('expense_request_id', :'req30', 'amount', 200)),
                               p_cheque_number => 'CHQ 30');                                                -- a cheque from the safe: must ERROR
SELECT prepare_payment_voucher('00000000-0000-0000-0000-0000000000d3', 'cheque',
                               jsonb_build_array(jsonb_build_object('expense_request_id', :'req30', 'amount', 200)));   -- a cheque with no number: must ERROR
SELECT prepare_payment_voucher('00000000-0000-0000-0000-0000000000d2', 'cash',
                               jsonb_build_array(jsonb_build_object('expense_request_id', :'req30', 'amount', 201)));   -- more than the request: must ERROR
\set ON_ERROR_STOP 1
SELECT prepare_payment_voucher('00000000-0000-0000-0000-0000000000d2', 'cash',
                               jsonb_build_array(jsonb_build_object('expense_request_id', :'req30', 'amount', 200))) AS pay30 \gset
-- the voucher waits; its lines are on the ledger accounts of the request's own categories, in the request's order
SELECT status, total_amount, description FROM payments WHERE id = :'pay30';                                 -- pending_approval, 200.00
SELECT l.line_no, a.code, l.amount, f.code AS fund FROM payment_lines l JOIN ledger_accounts a ON a.id = l.account_id
  JOIN funds f ON f.id = l.fund_id WHERE l.payment_id = :'pay30' ORDER BY l.line_no;                        -- 5800 150, 5600 50, LOCAL
SELECT expense_request_uncommitted(:'req30') AS free_while_waiting;                                         -- 0.00
\set ON_ERROR_STOP 0
SELECT prepare_payment_voucher('00000000-0000-0000-0000-0000000000d2', 'cash',
                               jsonb_build_array(jsonb_build_object('expense_request_id', :'req30', 'amount', 1)));     -- already on a waiting voucher: must ERROR
SELECT approve_payment(:'pay30');                                                                           -- the preparer: must ERROR
SELECT return_payment_voucher(:'pay30', 'I prepared it');                                                   -- the preparer: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT return_payment_voucher(:'pay30', 'A teller');                                                        -- no permission: must ERROR
INSERT INTO payment_lines (church_id, payment_id, line_no, account_id, fund_id, amount)
SELECT current_church_id(), :'pay30', 9, a.id, f.id, 1 FROM ledger_accounts a, funds f WHERE a.code = '5800' AND f.code = 'LOCAL';   -- a teller adds a line: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_payment(:'pay30');                                                                           -- the Administrator has no posting rights: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT return_payment_voucher(:'pay30', ' ');                                                               -- no reason: must ERROR
\set ON_ERROR_STOP 1
-- an Elder, who approves and does not prepare, sends it back; the preparer sends it again; approved; the approval is withdrawn; sent and approved again
SELECT return_payment_voucher(:'pay30', 'Attach the quotation');
SELECT status, returned_note, returned_by_name FROM v_payments WHERE id = :'pay30';                         -- draft, Attach the quotation, Elder B
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT resend_payment_voucher(:'pay30');
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_payment(:'pay30');
SELECT withdraw_payment_approval(:'pay30', 'Wrong date');
SELECT status, approved_by, returned_note FROM v_payments WHERE id = :'pay30';                              -- draft, NULL, Approval withdrawn: Wrong date
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT resend_payment_voucher(:'pay30');
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_payment(:'pay30');
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT pay_payment_voucher(:'pay30') IS NOT NULL AS paid_and_numbered;
SELECT p.status, p.request_numbers IS NOT NULL AS names_its_request, r.status AS request, r.left_to_pay
FROM v_payments p, v_expense_requests r WHERE p.id = :'pay30' AND r.request_id = :'req30';                  -- paid, t, paid, 0.00
SELECT action, comment FROM approval_actions WHERE document_type = 'payment' AND document_id = :'pay30' ORDER BY id;   -- submitted, returned, submitted, returned, submitted
\set ON_ERROR_STOP 0
SELECT discard_payment_voucher(:'pay30');                                                                   -- paid: must ERROR
\set ON_ERROR_STOP 1

-- the remittance: what is owed, less what is already waiting; from the fund's own money in the paying account
SELECT code, conference, amount_due, waiting FROM v_remittance_owed ORDER BY code;
\set ON_ERROR_STOP 0
SELECT prepare_remittance('00000000-0000-0000-0000-0000000000d3', 'bank_transfer', '2026-12-01', '2026-12-05',
                          (SELECT jsonb_build_array(jsonb_build_object('fund_id', id, 'amount', 1)) FROM funds WHERE code = 'LOCAL'));        -- not a conference fund: must ERROR
SELECT prepare_remittance('00000000-0000-0000-0000-0000000000d3', 'bank_transfer', '2026-12-01', '2026-12-05',
                          (SELECT jsonb_build_array(jsonb_build_object('fund_id', id, 'amount', 999999)) FROM funds WHERE code = 'TITHE'));   -- more than is owed: must ERROR
SELECT prepare_remittance('00000000-0000-0000-0000-0000000000d3', 'bank_transfer', '2026-12-05', '2026-12-01',
                          (SELECT jsonb_build_array(jsonb_build_object('fund_id', id, 'amount', 1)) FROM funds WHERE code = 'TITHE'));        -- the period ends before it starts: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT prepare_remittance('00000000-0000-0000-0000-0000000000d3', 'bank_transfer', '2026-12-01', '2026-12-05',
                          (SELECT jsonb_build_array(jsonb_build_object('fund_id', id, 'amount', 1)) FROM funds WHERE code = 'TITHE'));        -- a teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT prepare_remittance('00000000-0000-0000-0000-0000000000d3', 'bank_transfer', '2026-12-01', '2026-12-05',
                          (SELECT jsonb_agg(jsonb_build_object('fund_id', id, 'amount', CASE code WHEN 'TITHE' THEN 10000 ELSE 1000 END) ORDER BY code DESC)
                             FROM funds WHERE code IN ('TITHE', 'CONF_OFF'))) AS rem30 \gset
SELECT p.kind, p.status, p.total_amount, p.payee_name, p.period_start, p.period_end, p.description FROM v_payments p WHERE p.id = :'rem30';   -- remittance, pending_approval, 11000.00, South-East Conference
SELECT l.line_no, a.code, f.code AS fund, l.amount FROM payment_lines l JOIN ledger_accounts a ON a.id = l.account_id
  JOIN funds f ON f.id = l.fund_id WHERE l.payment_id = :'rem30' ORDER BY l.line_no;                        -- 2100 TITHE 10000, 2110 CONF_OFF 1000
SELECT code, amount_due, waiting FROM v_remittance_owed WHERE waiting > 0 ORDER BY code;                    -- CONF_OFF 1000, TITHE 10000
SELECT count(*) AS conference_is_one_payee FROM payees WHERE organization_id IS NOT NULL;                   -- 1
\set ON_ERROR_STOP 0
SELECT prepare_remittance('00000000-0000-0000-0000-0000000000d3', 'bank_transfer', '2026-12-01', '2026-12-05',
                          (SELECT jsonb_build_array(jsonb_build_object('fund_id', id, 'amount', 45000)) FROM funds WHERE code = 'TITHE'));    -- owed less what is waiting: must ERROR
SELECT approve_payment(:'rem30');                                                                           -- the preparer: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_payment(:'rem30');
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT pay_payment_voucher(:'rem30');                                                                       -- by bank with no reference: must ERROR
\set ON_ERROR_STOP 1
SELECT pay_payment_voucher(:'rem30', 'TT-30') IS NOT NULL AS remitted;
SELECT reference, status FROM payments WHERE id = :'rem30';                                                 -- TT-30, paid
SELECT code, amount_due, waiting FROM v_remittance_owed ORDER BY code;                                      -- tithe and conference offerings are down by what was remitted; nothing waits
-- a voucher that is not approved is discarded by someone who may prepare one
SELECT prepare_remittance('00000000-0000-0000-0000-0000000000d3', 'bank_transfer', '2026-12-06', '2026-12-10',
                          (SELECT jsonb_build_array(jsonb_build_object('fund_id', id, 'amount', 5)) FROM funds WHERE code = 'TITHE')) AS rem31 \gset
\set ON_ERROR_STOP 0
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT discard_payment_voucher(:'rem31');                                                                   -- a teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT discard_payment_voucher(:'rem31');
SELECT count(*) AS discarded FROM payments WHERE id = :'rem31';                                             -- 0
\echo '--- part 31: opening balances are typed, signed off by the Treasurer and reopened with a reason'
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT balance AS local_before FROM v_fund_balances WHERE code = 'LOCAL' \gset
SELECT balance AS building_before FROM v_fund_balances WHERE code = 'BUILDING' \gset
SELECT amount_due AS tithe_before FROM v_remittance_due WHERE code = 'TITHE' \gset
SELECT balance AS safe_before FROM v_money_account_balances WHERE money_account_id = '00000000-0000-0000-0000-0000000000d2' \gset
\set ON_ERROR_STOP 0
SELECT sign_off_opening_balances();                                                                         -- nothing typed: must ERROR
INSERT INTO opening_balances (church_id, as_of_date) VALUES (current_church_id(), church_today());          -- not through the step: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT save_opening_balances(church_today(), '[]');                                                         -- a teller: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT save_opening_balances('2026-11-30', '[]');                                                           -- November is closed: must ERROR
\set ON_ERROR_STOP 1
-- typed wrong first: the building fund would take the safe below zero
SELECT save_opening_balances(church_today(),
       (SELECT jsonb_agg(jsonb_build_object('fund_id', f.id, 'money_account_id', x.acc, 'amount', x.amount))
          FROM (VALUES ('LOCAL', '00000000-0000-0000-0000-0000000000d2'::uuid, 50000),
                       ('BUILDING', '00000000-0000-0000-0000-0000000000d2'::uuid, -9000000)) AS x(code, acc, amount)
          JOIN funds f ON f.code = x.code)) IS NOT NULL AS typed;
SELECT status, lines_count, total_amount FROM v_opening_balances;                                           -- draft, 2
SELECT balance = :'local_before' AS a_draft_is_not_in_the_ledger FROM v_fund_balances WHERE code = 'LOCAL'; -- t
\set ON_ERROR_STOP 0
SELECT sign_off_opening_balances();                                                                         -- the safe below zero: must ERROR
\set ON_ERROR_STOP 1
-- typed again; a fund may start below zero as the church's books have it, a money account may not
SELECT save_opening_balances(church_today(),
       (SELECT jsonb_agg(jsonb_build_object('fund_id', f.id, 'money_account_id', x.acc, 'amount', x.amount))
          FROM (VALUES ('LOCAL', '00000000-0000-0000-0000-0000000000d2'::uuid, 50000),
                       ('BUILDING', '00000000-0000-0000-0000-0000000000d2'::uuid, -7000),
                       ('TITHE', '00000000-0000-0000-0000-0000000000d3'::uuid, 20000.50)) AS x(code, acc, amount)
          JOIN funds f ON f.code = x.code), 'From the 2026 cash book') IS NOT NULL AS typed_again;
\set ON_ERROR_STOP 0
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a3';
SELECT sign_off_opening_balances();                                                                         -- the Assistant Treasurer: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT sign_off_opening_balances() IS NOT NULL AS signed_off;
SELECT status, times_signed_off, signed_off_by_name, entry_number IS NOT NULL AS posted, total_amount FROM v_opening_balances;   -- signed_off, 1, Treasurer A, t, 63000.50
SELECT a.code, f.code AS fund, m.name AS account, l.debit, l.credit
FROM journal_lines l JOIN opening_balances b ON b.journal_entry_id = l.entry_id
JOIN ledger_accounts a ON a.id = l.account_id JOIN funds f ON f.id = l.fund_id
LEFT JOIN money_accounts m ON m.id = l.money_account_id ORDER BY l.line_no;        -- building out of the safe and 3900; local into the safe and 3900; tithe into the bank and 2100
SELECT (SELECT balance FROM v_fund_balances WHERE code = 'LOCAL') - :'local_before' AS local_up,
       (SELECT balance FROM v_fund_balances WHERE code = 'BUILDING') - :'building_before' AS building_down,
       (SELECT amount_due FROM v_remittance_due WHERE code = 'TITHE') - :'tithe_before' AS tithe_owed_up,
       (SELECT balance FROM v_money_account_balances WHERE money_account_id = '00000000-0000-0000-0000-0000000000d2') - :'safe_before' AS safe_up;   -- 50000, -7000, 20000.50, 43000
SELECT journal_entry_id AS ob_entry FROM opening_balances \gset
\set ON_ERROR_STOP 0
SELECT save_opening_balances(church_today(), '[]');                                                         -- signed off: must ERROR
SELECT sign_off_opening_balances();                                                                         -- already signed off: must ERROR
SELECT reverse_manual_entry(:'ob_entry', 'not this way');                                                   -- only by reopening: must ERROR
SELECT reopen_opening_balances(' ');                                                                        -- no reason: must ERROR
INSERT INTO journal_entries (church_id, entry_date, source_type, description, status)
VALUES (current_church_id(), church_today(), 'opening_balance', 'By hand', 'posted');                       -- not through the sign-off: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT reopen_opening_balances('teller wants it');                                                          -- a teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT reopen_opening_balances('The tithe figure was last month''s');
SELECT status, reopen_reason, entry_number IS NULL AS no_entry FROM v_opening_balances;                     -- draft, the reason, t
SELECT (SELECT balance FROM v_fund_balances WHERE code = 'LOCAL') = :'local_before' AS local_back,
       (SELECT amount_due FROM v_remittance_due WHERE code = 'TITHE') = :'tithe_before' AS tithe_back;      -- t, t
SELECT sign_off_opening_balances() IS NOT NULL AS signed_again;
SELECT status, times_signed_off FROM v_opening_balances;                                                    -- signed_off, 2

\echo '--- part 31: the month close and year end as the screen sees them, the Treasurer report, current balances'
SELECT period_no, status, close_blocker, can_reopen FROM v_accounting_periods
 WHERE start_date BETWEEN '2026-10-01' AND '2026-12-01' ORDER BY start_date;                                -- 10 closed f; 11 closed t; 12 open not_ended f
SELECT accounting_period_open_work(id) FROM accounting_periods WHERE start_date = '2026-12-01';
SELECT name, status, open_months, close_blocker, can_reopen FROM v_fiscal_years ORDER BY start_date;        -- 2026 open 1 not_ended f (and the next year once it is near)
SELECT r ->> 'from' AS from_date, jsonb_array_length(r -> 'sabbaths') AS sabbaths, jsonb_array_length(r -> 'funds') > 0 AS has_funds
FROM treasurer_report('2026-12-01', '2026-12-31') r;                                                        -- 2026-12-01, 4, t
-- each fund: held at the start + collected - paid out + other = held at the end, and the end is the fund's balance
SELECT bool_and((f ->> 'held_at_start')::numeric + (f ->> 'collected')::numeric - (f ->> 'paid_out')::numeric + (f ->> 'other')::numeric
                = (f ->> 'held_at_end')::numeric) AS report_adds_up,
       bool_and((f ->> 'held_at_end')::numeric = b.balance) AS ends_at_the_fund_balance
FROM jsonb_array_elements(treasurer_report('2026-11-01', church_today() + 28) -> 'funds') f
JOIN v_fund_balances b ON b.fund_id = (f ->> 'fund_id')::uuid;                                              -- t, t
SELECT (SELECT sum((f ->> 'balance')::numeric) FROM jsonb_array_elements(b -> 'funds') f)
     = (SELECT sum((a ->> 'balance')::numeric) FROM jsonb_array_elements(b -> 'accounts') a) + (b ->> 'other_assets')::numeric AS funds_equal_money
FROM current_balances() b;                                                                                  -- t
SELECT s -> 'opening_balances' ->> 'status' AS opening, (s ->> 'people')::int > 0 AS has_people, s ->> 'fiscal_year' AS fiscal_year
FROM go_live_status() s;                                                                                    -- signed_off, t, 2026
\set ON_ERROR_STOP 0
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT treasurer_report('2026-12-01', '2026-12-31');                                                        -- a teller: must ERROR
SELECT current_balances();                                                                                  -- a teller: must ERROR
SELECT go_live_status();                                                                                    -- a teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
\echo '--- part 32: a float is the church''s own money and goes to a payer; a payment from it takes the charged fund''s money; what is left comes back'
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT money_account_cash('00000000-0000-0000-0000-0000000000d2') AS safe_holds, money_account_cash('00000000-0000-0000-0000-0000000000d2', true) AS own_money,
       money_account_cash('00000000-0000-0000-0000-0000000000d2', true) + 1 AS too_much \gset
SELECT coalesce(sum(c.balance), 0) AS conference_in_safe FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
 WHERE c.money_account_id = '00000000-0000-0000-0000-0000000000d2' AND f.fund_class = 'conference' \gset
SELECT coalesce(sum(c.balance), 0) AS local_in_safe FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
 WHERE c.money_account_id = '00000000-0000-0000-0000-0000000000d2' AND f.code = 'LOCAL' \gset
SELECT money_account_cash('00000000-0000-0000-0000-000000001206') AS payer_before \gset
\set ON_ERROR_STOP 0
SELECT request_float('00000000-0000-0000-0000-0000000000d2', '00000000-0000-0000-0000-000000001207', 100);                                                               -- a safe is not a payer: must ERROR
SELECT request_float('00000000-0000-0000-0000-000000001206', '00000000-0000-0000-0000-0000000000d1', 100);                                                             -- not from a petty cash box: must ERROR
SELECT request_float('00000000-0000-0000-0000-0000000000d2', '00000000-0000-0000-0000-000000001206', :'too_much');                                                        -- more than the church's own money in the safe: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT request_float('00000000-0000-0000-0000-0000000000d2', '00000000-0000-0000-0000-000000001206', 100);                                                                -- a teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT request_float('00000000-0000-0000-0000-0000000000d2', '00000000-0000-0000-0000-000000001206', 300, 'Float for the youth week') AS fl32 \gset
\set ON_ERROR_STOP 0
SELECT approve_money_transfer(:'fl32');                                                                     -- the one who asked: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_money_transfer(:'fl32') IS NOT NULL AS float_given;
SELECT (SELECT coalesce(sum(c.balance), 0) FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
         WHERE c.money_account_id = '00000000-0000-0000-0000-0000000000d2' AND f.fund_class = 'conference') = :'conference_in_safe' AS conference_money_stayed,
       (SELECT count(*) FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
         WHERE c.money_account_id = '00000000-0000-0000-0000-000000001206' AND f.fund_class = 'conference' AND c.balance <> 0) AS conference_funds_in_the_drawer,
       money_account_cash('00000000-0000-0000-0000-000000001206') - :'payer_before' AS drawer_up;                                          -- t, 0, 300.00

-- two approved requests on the local budget; the first is paid from the float
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT request_expense((SELECT id FROM funds WHERE code = 'LOCAL'), 'Bus to the youth week',
                       (SELECT jsonb_build_array(jsonb_build_object('category_id', id, 'amount', 120)) FROM expense_categories WHERE name = 'Transport')) AS req32 \gset
SELECT request_expense((SELECT id FROM funds WHERE code = 'LOCAL'), 'Hall for the youth week',
                       (SELECT jsonb_build_array(jsonb_build_object('category_id', id, 'amount', 250)) FROM expense_categories WHERE name = 'Transport')) AS req33 \gset
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_expense_request(:'req32') IS NOT NULL AS approved_1, approve_expense_request(:'req33') IS NOT NULL AS approved_2;
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT prepare_float_payment(:'fl32', jsonb_build_array(jsonb_build_object('expense_request_id', :'req32', 'amount', 120))) AS pay32 \gset
SELECT p.status, p.method, p.account_name, p.float_number IS NOT NULL AS names_its_float, f.vouchers_waiting, f.free_to_use
FROM v_payments p JOIN v_payer_floats f ON f.float_id = p.float_transfer_id WHERE p.id = :'pay32';          -- pending_approval, cash, Payer 1, t, 120.00, 180.00
\set ON_ERROR_STOP 0
SELECT prepare_float_payment(:'fl32', jsonb_build_array(jsonb_build_object('expense_request_id', :'req33', 'amount', 250)));   -- 180 left after the waiting voucher: must ERROR
SELECT prepare_float_payment(:'req32', '[]');                                                               -- not a float: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT prepare_float_payment(:'fl32', jsonb_build_array(jsonb_build_object('expense_request_id', :'req33', 'amount', 10)));    -- a teller: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_payment(:'pay32');
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT pay_payment_voucher(:'pay32') IS NOT NULL AS paid_from_the_float;
-- the drawer lost the cash; the safe's total did not move, its conference money did not move, and the local
-- budget's 120 came out of the safe, where its money was (seen below, once the rest of the float is back)
SELECT issued, paid_out, outstanding, vouchers_waiting, free_to_use, float_status FROM v_payer_floats WHERE float_id = :'fl32';   -- 300, 120, 180, 0, 180, open
SELECT money_account_cash('00000000-0000-0000-0000-000000001206') - :'payer_before' AS drawer_holds_of_the_float,
       money_account_cash('00000000-0000-0000-0000-0000000000d2') - :'safe_holds' AS safe_moved,
       (SELECT coalesce(sum(c.balance), 0) FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
         WHERE c.money_account_id = '00000000-0000-0000-0000-0000000000d2' AND f.fund_class = 'conference') = :'conference_in_safe' AS conference_money_stayed;   -- 180.00, -300.00, t
SELECT what, money_in, money_out FROM money_account_statement('00000000-0000-0000-0000-0000000000d2') WHERE source_id = :'pay32';          -- no row: the safe's total did not change

-- what is left goes back to the safe; the float is settled
SELECT return_float(:'fl32') AS ret32 \gset
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_money_transfer(:'ret32') IS NOT NULL AS returned;
SELECT returned, outstanding, float_status, issued_from_money_account, requested_by_name, approved_by_name
FROM v_payer_floats WHERE float_id = :'fl32';                                                               -- 180, 0, settled, Main safe, Treasurer A, Elder B
SELECT money_account_cash('00000000-0000-0000-0000-000000001206') = :'payer_before' AS drawer_as_before,
       money_account_cash('00000000-0000-0000-0000-0000000000d2') - :'safe_holds' AS safe_down_by_what_was_paid,
       (SELECT coalesce(sum(c.balance), 0) FROM v_fund_cash c JOIN funds f ON f.id = c.fund_id
         WHERE c.money_account_id = '00000000-0000-0000-0000-0000000000d2' AND f.code = 'LOCAL') - :'local_in_safe' AS local_budget_in_the_safe;   -- t, -120.00, -120.00

\echo '--- part 32: asking to move money between funds says no at once; refusing needs a reason and is not for the one who asked'
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT request_fund_transfer('00000000-0000-0000-0000-0000000000d2', (SELECT id FROM funds WHERE code = 'LOCAL'), (SELECT id FROM funds WHERE code = 'BUILDING'),
                             10, 'Dated tomorrow', church_today() + 1);                                     -- after today: must ERROR
SELECT request_fund_transfer('00000000-0000-0000-0000-0000000000d2', (SELECT id FROM funds WHERE code = 'LOCAL'), (SELECT id FROM funds WHERE code = 'LOCAL'), 10, 'Same fund');   -- must ERROR
SELECT request_fund_transfer('00000000-0000-0000-0000-0000000000d2', (SELECT id FROM funds WHERE code = 'LOCAL'), (SELECT id FROM funds WHERE code = 'BUILDING'), 10, ' ');        -- no reason: must ERROR
SELECT request_fund_transfer('00000000-0000-0000-0000-000000001207', (SELECT id FROM funds WHERE code = 'LOCAL'), (SELECT id FROM funds WHERE code = 'BUILDING'),
                             10, 'Not in that vault');                                                      -- the fund holds nothing in Vault 2: must ERROR
\set ON_ERROR_STOP 1
SELECT request_fund_transfer('00000000-0000-0000-0000-0000000000d2', (SELECT id FROM funds WHERE code = 'LOCAL'), (SELECT id FROM funds WHERE code = 'BUILDING'),
                             10, 'Pews', church_today(), 'Board 2026/32') AS ft32 \gset
SELECT fund_transfer_waiting_out('00000000-0000-0000-0000-0000000000d2', (SELECT id FROM funds WHERE code = 'LOCAL')) AS waiting_to_leave;  -- 10.00
\set ON_ERROR_STOP 0
SELECT reject_fund_transfer(:'ft32', 'My own request');                                                     -- the one who asked: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT reject_fund_transfer(:'ft32', ' ');                                                                  -- no reason: must ERROR
\set ON_ERROR_STOP 1
SELECT approve_fund_transfer(:'ft32') IS NOT NULL AS moved;
SELECT status, from_code, to_code, account_name, board_minute, requested_by_name, approved_by_name
FROM v_fund_transfers WHERE id = :'ft32';                                                                   -- posted, LOCAL, BUILDING, Main safe, Board 2026/32, Treasurer A, Elder B
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT request_fund_transfer('00000000-0000-0000-0000-0000000000d2', (SELECT id FROM funds WHERE code = 'LOCAL'), (SELECT id FROM funds WHERE code = 'BUILDING'), 5, 'Not voted') AS ft33 \gset
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a2';
SELECT reject_fund_transfer(:'ft33', 'Needs a board vote');
SELECT status, rejection_reason, refused_by_name FROM v_fund_transfers WHERE id = :'ft33';                  -- rejected, Needs a board vote, Elder B
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
\echo '--- part 33: an SMS to many people (groups and a list), its units, stopping it; delivery reports'
SELECT sms_phone('0712 000 001') AS local_number, sms_phone('+255 712-000-001') AS international, sms_phone('712000001') AS without_zero,
       sms_phone('12345') IS NULL AS too_short, sms_phone('0712000001', 'KE') AS kenya;                     -- 255712000001 x3, t, 254712000001
INSERT INTO people (id, church_id, first_name, last_name, phone_mobile) VALUES
 ('00000000-0000-0000-0000-000000003301', current_church_id(), 'Bulk', 'One',      '0755 330 001'),
 ('00000000-0000-0000-0000-000000003302', current_church_id(), 'Bulk', 'Two',      '+255755330002'),
 ('00000000-0000-0000-0000-000000003303', current_church_id(), 'Bulk', 'Nophone',  NULL),
 ('00000000-0000-0000-0000-000000003304', current_church_id(), 'Bulk', 'Badphone', '12345');
INSERT INTO groups (id, church_id, group_type_id, name)
SELECT '00000000-0000-0000-0000-000000003310', current_church_id(), id, 'Bulk choir' FROM group_types WHERE name = 'Department';
INSERT INTO group_memberships (church_id, group_id, person_id, role_id)
SELECT current_church_id(), '00000000-0000-0000-0000-000000003310', p.id, (SELECT id FROM group_roles WHERE name = 'Member')
FROM people p WHERE p.first_name = 'Bulk';
\set list33 '[{"name": "Guest Three", "phone": "0755330003"}, {"name": "Same As One", "phone": "255755330001"}, {"phone": "0755330004"}]'
SELECT recipients, units, enough, has_sms_service, no_phone, bad_phone, no_name, duplicates
FROM bulk_sms_preview('Habari {{name}}, mkutano ni kesho saa nne.', ARRAY['00000000-0000-0000-0000-000000003310']::uuid[], :'list33');   -- 3, 3, t, t, 1, 1, 1, 1
SELECT has_permission('sms.bulk') AS treasurer_may_send;                                                    -- t
\set ON_ERROR_STOP 0
SELECT send_bulk_sms(' ', ARRAY['00000000-0000-0000-0000-000000003310']::uuid[]);                           -- no wording: must ERROR
SELECT send_bulk_sms('Habari');                                                                             -- nobody chosen: must ERROR
SELECT send_bulk_sms(repeat('a', 155), ARRAY['00000000-0000-0000-0000-000000003310']::uuid[]);              -- more than 154 characters: must ERROR
SELECT send_bulk_sms('{{name}} ' || repeat('a', 145), '{}', '[{"name": "Bartholomayonikodemu Juma", "phone": "0755330005"}]');   -- 154 as typed, two SMS with a long name filled in: must ERROR
SELECT send_bulk_sms('Mkutano ni kesho — saa nne asubuhi kanisani, karibuni nyote na familia zenu wote.', ARRAY['00000000-0000-0000-0000-000000003310']::uuid[]);   -- a long dash is outside the SMS alphabet, so over 70 characters is two SMS: must ERROR
SELECT send_bulk_sms('Habari', ARRAY['00000000-0000-0000-0000-0000000000d1']::uuid[]);                      -- not a group: must ERROR
SELECT send_bulk_sms('Habari', '{}', (SELECT jsonb_agg(jsonb_build_object('phone', '07553' || lpad(n::text, 5, '0'))) FROM generate_series(1, 2000) n));   -- more units than the church has: must ERROR
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT send_bulk_sms('Habari', ARRAY['00000000-0000-0000-0000-000000003310']::uuid[]);                      -- a teller: must ERROR
SELECT * FROM bulk_sms_preview('Habari', ARRAY['00000000-0000-0000-0000-000000003310']::uuid[]);            -- a teller: must ERROR
\set ON_ERROR_STOP 1
SELECT count(*) AS a_teller_sees FROM bulk_sms;                                                             -- 0
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT coalesce(sum(units), 0) AS units33 FROM sms_credit_ledger \gset
SELECT send_bulk_sms('Habari {{name}}, mkutano ni kesho saa nne.', ARRAY['00000000-0000-0000-0000-000000003310']::uuid[], :'list33', 'wageni.xlsx') AS bulk33 \gset
SELECT audience, recipient_count, units, left_out, waiting, sms_sender_id, requested_by_name FROM v_bulk_sms WHERE id = :'bulk33';   -- Bulk choir; list wageni.xlsx, 3, 3, one of each reason, 3
SELECT name, phone, body FROM bulk_sms_recipients WHERE bulk_sms_id = :'bulk33' ORDER BY phone;             -- One, Two, Guest Three with their first names in the wording
SELECT bulk_sms_units_waiting() AS units_waiting;                                                           -- 3
RESET ROLE;
SET ROLE worker;
SELECT recipient_id AS r33a FROM claim_bulk_sms(1) \gset
SELECT recipient_id AS r33b FROM claim_bulk_sms(1) \gset
SELECT recipient_id AS r33c FROM claim_bulk_sms(1) \gset
SELECT count(*) AS nothing_left_to_claim FROM claim_bulk_sms(10);                                           -- 0
SELECT mark_bulk_sms(:'r33a', true, 'eski', 'eski-33a', NULL, 1);
SELECT mark_bulk_sms(:'r33b', true, 'eski', 'eski-33b', NULL, 1);
SELECT mark_bulk_sms(:'r33b', true, 'eski', 'eski-33b', NULL, 1);                                           -- reported twice: charged once
SELECT mark_bulk_sms(:'r33c', false, 'eski', NULL, 'Eski 500: no reason given');
SELECT count(*) AS too_soon_to_ask FROM claim_delivery_checks(ARRAY['eski']);                               -- 0: asked a minute after sending
RESET ROLE;
UPDATE bulk_sms_recipients SET sent_at = now() - interval '2 minutes' WHERE bulk_sms_id = :'bulk33' AND status = 'sent';
SET ROLE worker;
SELECT kind, count(*) FROM claim_delivery_checks(ARRAY['eski']) GROUP BY kind;                              -- bulk, 2
SELECT count(*) AS not_asked_again_at_once FROM claim_delivery_checks(ARRAY['eski']);                       -- 0
SELECT mark_delivery('bulk', :'r33a', true, now());
SELECT mark_delivery('bulk', :'r33b', false, NULL, 'EXPIRED');
RESET ROLE;
-- a receipt message that was sent gets its delivery report the same way, and is not charged again
SELECT id AS out33 FROM notification_outbox WHERE channel = 'sms' AND status = 'sent' ORDER BY created_at LIMIT 1 \gset
UPDATE notification_outbox SET provider = 'eski', provider_message_id = 'eski-out33', sent_at = now() - interval '2 minutes' WHERE id = :'out33';
SELECT count(*) AS charged33 FROM sms_credit_ledger WHERE outbox_id = :'out33' \gset
SET ROLE worker;
SELECT kind, provider_message_id FROM claim_delivery_checks(ARRAY['eski']);                                 -- notification, eski-out33
SELECT mark_delivery('notification', :'out33', true, now() - interval '1 minute');
RESET ROLE;
SELECT status, delivery_status, delivered_at < now() AS has_the_time, delivery_checks,
       (SELECT count(*) FROM sms_credit_ledger WHERE outbox_id = :'out33') = :'charged33' AS not_charged_again
FROM notification_outbox WHERE id = :'out33';                                                               -- delivered, delivered, t, 1, t
SET ROLE tester;
SELECT sent, delivered, not_delivered, waiting, failed, units_used FROM v_bulk_sms WHERE id = :'bulk33';    -- 2, 1, 1, 1, 0, 2
SELECT coalesce(sum(units), 0) - :'units33' AS units_used_by_the_two_sent FROM sms_credit_ledger;           -- -2
SELECT cancel_bulk_sms(:'bulk33') AS stopped;                                                               -- 1: the one that failed and was waiting for another try
SELECT waiting, cancelled, cancelled_by_name FROM v_bulk_sms WHERE id = :'bulk33';                          -- 0, 1, Treasurer A
\set ON_ERROR_STOP 0
SELECT cancel_bulk_sms(:'bulk33');                                                                          -- nothing left to stop: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
\echo '--- part 34: a statement is loaded as one step, matched by a close reference, set aside, and compared with the books'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set lines34 '[{"date":"2026-12-04","description":"BRANCH DEPOSIT SLIP-77 MIKOCHENI","reference":"99120477","amount":20000,"balance":120000},{"date":"2026-12-04","description":"LEVY","amount":-25,"balance":119975},{"date":"2026-12-04","description":"LEVY","amount":-25,"balance":119950},{"date":"2026-12-05","description":"INWARD TRANSFER","reference":"IN-5501","amount":4500,"balance":124450}]'
\set ON_ERROR_STOP 0
SELECT load_statement('00000000-0000-0000-0000-0000000000d3', :'lines34'::jsonb, 'nbc', 'december.xlsx');       -- teller: must ERROR
INSERT INTO statement_lines (church_id, money_account_id, statement_date, reference, amount)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d3', '2026-12-04', 'T-1', 1);               -- nor by hand: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT load_statement('00000000-0000-0000-0000-0000000000d1', :'lines34'::jsonb, 'nbc');                       -- a drawer has no statement: must ERROR
SELECT load_statement('00000000-0000-0000-0000-0000000000d3', :'lines34'::jsonb, 'nbc', 'december.xlsx', NULL, NULL, NULL, 100000, 999);   -- does not add up: must ERROR
SELECT load_statement('00000000-0000-0000-0000-0000000000d3', '[{"date":"2026-12-04","amount":0}]'::jsonb, 'nbc');  -- an amount of zero: must ERROR
\set ON_ERROR_STOP 1
SELECT load_statement('00000000-0000-0000-0000-0000000000d3', :'lines34'::jsonb, 'nbc', 'december.xlsx', NULL, NULL, NULL, 100000, 124450) AS loaded34 \gset
SELECT :'loaded34'::jsonb - 'import_id' AS loaded;                    -- 4 lines, 4 new, 0 already loaded, 1 matched (SLIP-77 is in the description)
SELECT (:'loaded34'::jsonb ->> 'import_id') AS import34 \gset
SELECT load_statement('00000000-0000-0000-0000-0000000000d3', :'lines34'::jsonb, 'nbc', 'december again.xlsx') - 'import_id' AS loaded_again;   -- 0 new, 4 already loaded
SELECT l.description, l.amount, s.occurrence, l.status, l.matched_how, l.matched_number FROM v_statement_lines l
  JOIN statement_lines s USING (id) WHERE l.import_id = :'import34' ORDER BY l.line_no;   -- the deposit matched by a close reference; the two levies are occurrence 1 and 2
SELECT id AS dep34 FROM statement_lines WHERE import_id = :'import34' AND line_no = 1 \gset
SELECT id AS levy34 FROM statement_lines WHERE import_id = :'import34' AND line_no = 2 \gset
SELECT id AS in34 FROM statement_lines WHERE import_id = :'import34' AND line_no = 4 \gset
\set ON_ERROR_STOP 0
UPDATE statement_lines SET amount = 1 WHERE id = :'in34';                                   -- the bank's word: must ERROR
DELETE FROM statement_lines WHERE id = :'dep34';                                            -- matched: must ERROR
SELECT remove_statement_load(:'import34');                                                  -- a line is matched: must ERROR
SELECT unmatch_statement_line(:'dep34', ' ');                                               -- no reason: must ERROR
SELECT set_statement_line_aside(:'dep34', 'not ours');                                      -- matched: must ERROR
SELECT set_statement_line_aside(:'in34', '');                                               -- no reason: must ERROR
\set ON_ERROR_STOP 1
SELECT set_statement_line_aside(:'in34', 'Paid in by mistake; the bank will take it back');
SELECT status, set_aside_reason FROM v_statement_lines WHERE id = :'in34';                  -- set_aside
\set ON_ERROR_STOP 0
SELECT record_bank_charge(:'in34');                                                         -- set aside: must ERROR
\set ON_ERROR_STOP 1
SELECT restore_statement_line(:'in34');
SELECT set_statement_lines_aside('00000000-0000-0000-0000-0000000000d3', '2026-12-05', 'Before the church started here') AS set_aside;   -- the unmatched lines before 5 December
SELECT record_type, record_number, same_reference FROM statement_line_candidates(:'in34');  -- none: nothing of 4,500 is recorded
SELECT unmatch_statement_line(:'dep34', 'Matched to the wrong slip');
SELECT record_type, same_reference FROM statement_line_candidates(:'dep34');                -- receipt, t
SELECT journal_entry_id AS entry34 FROM statement_line_candidates(:'dep34') LIMIT 1 \gset
\set ON_ERROR_STOP 0
SELECT match_statement_line(:'in34', :'entry34');                                           -- 4,500 is not 20,000: must ERROR
\set ON_ERROR_STOP 1
SELECT match_statement_line(:'dep34', :'entry34');
SELECT status, matched_how, note FROM v_statement_lines WHERE id = :'dep34';                -- matched, confirmed, Matched to the wrong slip
SELECT r ->> 'statement_balance' AS statement, (r -> 'not_in_books' ->> 'count') AS lines_not_in_books,
       (r -> 'set_aside' ->> 'count') AS set_aside, r ->> 'unexplained' AS unexplained
FROM statement_reconciliation('00000000-0000-0000-0000-0000000000d3') AS r;               -- 124450.00 ...
SELECT record_type, record_number, on_statement FROM v_bank_records
 WHERE money_account_id = '00000000-0000-0000-0000-0000000000d3' AND journal_entry_id = :'entry34';   -- receipt, t
SELECT file_name, line_count, new_line_count, matched_count, matched_now, unmatched_now FROM v_statement_imports;   -- december.xlsx 4, 4, 1, 1, 1
RESET ROLE;
\echo '--- part 35: the columns of another bank''s statement are kept for the account'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
\set ON_ERROR_STOP 0
SELECT save_statement_layout('00000000-0000-0000-0000-0000000000d3', '{"date":"Txn Date","amount":"Amount"}');     -- teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT save_statement_layout('00000000-0000-0000-0000-0000000000d3', '{"amount":"Amount"}');                        -- no date: must ERROR
SELECT save_statement_layout('00000000-0000-0000-0000-0000000000d3', '{"date":"Txn Date","money_in":"Deposits"}');  -- money in without money out: must ERROR
SELECT save_statement_layout('00000000-0000-0000-0000-0000000000d3', '{"date":"D","amount":"A","colour":"C"}');     -- not a column of a statement: must ERROR
SELECT save_statement_layout('00000000-0000-0000-0000-0000000000d1', '{"date":"D","amount":"A"}');                  -- a drawer has no statement: must ERROR
\set ON_ERROR_STOP 1
SELECT save_statement_layout('00000000-0000-0000-0000-0000000000d3', '{"date":"Txn Date","amount":"Amount","dr_cr":"Type"}');
SELECT save_statement_layout('00000000-0000-0000-0000-0000000000d3',
       '{"date":"Txn Date","money_in":"Deposits","money_out":"Withdrawals","reference":" ","balance":"Running Bal"}');
SELECT count(*) AS layouts, min(columns::text) AS columns FROM statement_layouts;        -- 1: the second choice, without the empty reference
SELECT forget_statement_layout('00000000-0000-0000-0000-0000000000d3');
SELECT count(*) AS layouts_left FROM statement_layouts;                                   -- 0
RESET ROLE;
\echo '--- part 36: the collection reports add up with the Sabbath reports and the Treasurer report; expenses and remittances; stewardship; departments'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT church_today() - 370 AS from36, church_today() AS to36 \gset
-- per giving, per way of paying, per fund and per Sabbath: the same money
SELECT (SELECT sum((c ->> 'total')::numeric) FROM jsonb_array_elements(collection_summary(:'from36', :'to36') -> 'categories') c)
     = (cash_collection_summary(:'from36', :'to36') ->> 'total')::numeric AS giving_equals_ways_of_paying,
       (cash_collection_summary(:'from36', :'to36') ->> 'total')::numeric
     = (SELECT sum((f ->> 'collected')::numeric) FROM jsonb_array_elements(treasurer_report(:'from36', :'to36') -> 'funds') f) AS equals_the_treasurer_report,
       (cash_collection_summary(:'from36', :'to36') ->> 'total')::numeric
     = (SELECT sum(net_total) FROM v_sabbath_reports WHERE report_date BETWEEN :'from36' AND :'to36') AS equals_the_sabbath_reports;   -- t, t, t
SELECT (SELECT count(*) FROM collection_receipts(:'from36', :'to36')) AS receipts,
       (SELECT sum(total_amount) FROM collection_receipts(:'from36', :'to36')) = (SELECT sum(amount) FROM collection_lines(:'from36', :'to36')) AS lines_add_up,
       (SELECT count(*) FROM collection_receipts(:'from36', :'to36') WHERE status = 'voided' AND void_report_date IS NULL) AS voids_without_a_sabbath;   -- some, t, 0
-- the expenses of the Treasurer report are what the ledger holds on the expense accounts
SELECT (SELECT coalesce(sum((x ->> 'amount')::numeric), 0) FROM jsonb_array_elements(d -> 'expenses') x)
     = (SELECT coalesce(sum(amount), 0) FROM v_ledger WHERE account_type = 'expense' AND source_type <> 'year_end' AND report_date BETWEEN :'from36' AND :'to36') AS expenses_are_the_ledgers,
       jsonb_array_length(d -> 'remittances') AS remittance_entries
FROM treasurer_report_details(:'from36', :'to36') d;                                                          -- t
SELECT (s ->> 'tithe_payers')::int <= (s ->> 'givers')::int AS payers_are_givers,
       (SELECT sum((m ->> 'tithe')::numeric) FROM jsonb_array_elements(s -> 'months') m)
     = (SELECT coalesce(sum((p ->> 'tithe')::numeric), 0) FROM jsonb_array_elements(s -> 'people') p) AS months_equal_people
FROM stewardship_report(:'from36', :'to36') s;                                                                -- t, t
SELECT bool_and(f ->> 'fund_class' <> 'conference') AS church_funds_only, count(*) > 0 AS has_funds
FROM jsonb_array_elements(department_totals(:'from36', :'to36') -> 'funds') f;                                -- t, t
\set ON_ERROR_STOP 0
SELECT collection_summary('2026-12-31', '2026-12-01');                                                        -- the wrong way round: must ERROR
SELECT collection_summary('2024-01-01', '2026-12-01');                                                        -- more than a year: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT collection_summary(:'from36', :'to36');                                                                -- a teller: must ERROR
SELECT count(*) FROM collection_receipts(:'from36', :'to36');                                                 -- a teller: must ERROR
SELECT stewardship_report(:'from36', :'to36');                                                                -- a teller: must ERROR
SELECT department_totals(:'from36', :'to36');                                                                 -- a teller: must ERROR
\set ON_ERROR_STOP 1

\echo '--- part 36: a budget is entered, approved by someone else, replaced by a new version, and compared with actual'
-- church admin C is an elder for this part, whatever the parts above left them with
RESET ROLE;
RESET app.current_user_id;
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT church_id, '00000000-0000-0000-0000-0000000000a3', id FROM roles
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND name = 'Pastor / Elder'
ON CONFLICT DO NOTHING;
SET ROLE tester;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT id AS fy36 FROM fiscal_years WHERE church_today() BETWEEN start_date AND end_date \gset
SELECT id AS inc36 FROM ledger_accounts WHERE code = '4100' \gset
SELECT id AS exp36 FROM ledger_accounts WHERE code = '5100' \gset
SELECT id AS local36 FROM funds WHERE code = 'LOCAL' \gset
SELECT id AS tithe36 FROM funds WHERE code = 'TITHE' \gset
\set ON_ERROR_STOP 0
SELECT save_budget(NULL, :'fy36', ' ', '[]');                                                                 -- no name: must ERROR
SELECT save_budget(NULL, :'fy36', 'Smoke budget', jsonb_build_array(jsonb_build_object('account_id', :'inc36', 'fund_id', :'tithe36', 'amount', 5)));   -- conference money: must ERROR
SELECT save_budget(NULL, :'fy36', 'Smoke budget', jsonb_build_array(jsonb_build_object('account_id', :'local36', 'fund_id', :'local36', 'amount', 5))); -- not an account: must ERROR
SELECT save_budget(NULL, :'fy36', 'Smoke budget', jsonb_build_array(
    jsonb_build_object('account_id', :'inc36', 'fund_id', :'local36', 'amount', 5),
    jsonb_build_object('account_id', :'inc36', 'fund_id', :'local36', 'amount', 6)));                         -- the same line twice: must ERROR
\set ON_ERROR_STOP 1
SELECT save_budget(NULL, :'fy36', 'Smoke budget', jsonb_build_array(
    jsonb_build_object('account_id', :'inc36', 'fund_id', :'local36', 'amount', 1000000),
    jsonb_build_object('account_id', :'exp36', 'fund_id', :'local36', 'amount', 250000, 'notes', 'Water and power'),
    jsonb_build_object('account_id', :'exp36', 'fund_id', :'local36', 'amount', 0))) AS b36 \gset
SELECT name, version, status, lines, income, expenses, created_by_name, is_latest FROM v_budgets WHERE id = :'b36';   -- Smoke budget 1 draft 2 1000000 250000 Treasurer A t
\set ON_ERROR_STOP 0
SELECT save_budget(NULL, :'fy36', 'smoke BUDGET', '[]');                                                      -- a draft of it is there: must ERROR
SELECT approve_budget(:'b36');                                                                                -- entered it: must ERROR
UPDATE budgets SET status = 'approved' WHERE id = :'b36';                                                     -- nor on the table: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT approve_budget(:'b36');                                                                                -- a teller: must ERROR
SELECT budget_report(:'b36');                                                                                 -- a teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_budget(:'b36', church_today() + 1);                                                            -- a vote tomorrow: must ERROR
\set ON_ERROR_STOP 1
SELECT approve_budget(:'b36', church_today(), NULL, 'Board minute 12');
SELECT status, approved_by_name, board_vote_date = church_today() AS voted_today, notes FROM v_budgets WHERE id = :'b36';   -- approved, Church admin C, t
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
\set ON_ERROR_STOP 0
SELECT save_budget(:'b36', NULL, 'Smoke budget', '[]');                                                       -- approved: must ERROR
UPDATE budget_lines SET amount = 1 WHERE budget_id = :'b36';                                                  -- frozen: must ERROR
SELECT delete_budget(:'b36');                                                                                 -- not a draft: must ERROR
\set ON_ERROR_STOP 1
-- against actual: what the ledger holds on the account and fund in the year
SELECT l ->> 'account_code' AS account, (l ->> 'budgeted')::numeric AS budgeted,
       (l ->> 'actual')::numeric = (SELECT coalesce(sum(v.amount), 0) FROM v_ledger v JOIN fiscal_years y ON y.id = :'fy36'
                                     WHERE v.account_id = (l ->> 'account_id')::uuid AND v.fund_id = :'local36' AND v.source_type <> 'year_end'
                                       AND v.entry_date BETWEEN y.start_date AND church_today()) AS actual_is_the_ledgers,
       (l ->> 'budgeted')::numeric - (l ->> 'actual')::numeric = (l ->> 'left')::numeric AS left_adds_up
FROM jsonb_array_elements(budget_report(:'b36') -> 'lines') l ORDER BY 1;                                     -- 4100 1000000 t t; 5100 250000 t t
SELECT copy_budget(:'b36') AS b36v2 \gset
SELECT version, status, lines, copied_from_id = :'b36' AS copied FROM v_budgets WHERE id = :'b36v2';          -- 2 draft 2 t
SELECT status FROM budgets WHERE id = :'b36';                                                                 -- approved: in force until the new one is
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SELECT approve_budget(:'b36v2');
SELECT version, status, is_latest FROM v_budgets WHERE name = 'Smoke budget' ORDER BY version;                -- 1 superseded f; 2 approved t
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT copy_budget(:'b36v2') AS b36v3 \gset
SELECT delete_budget(:'b36v3');
SELECT count(*) AS versions FROM budgets WHERE name = 'Smoke budget';                                         -- 2
RESET ROLE;
\echo '--- part 37: a budget line month by month or in equal portions; the conference''s goals beside the budget; a new church works in Swahili'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT equal_portion(1000, 12, 1) AS first_month, equal_portion(1000, 12, 12) AS last_month;                  -- 83.33, 83.37
SELECT id AS fy37 FROM fiscal_years WHERE church_today() BETWEEN start_date AND end_date \gset
SELECT start_date + 40 AS feb37 FROM fiscal_years WHERE id = :'fy37' \gset
SELECT id AS exp37 FROM ledger_accounts WHERE code = '5200' \gset
SELECT id AS evg37 FROM ledger_accounts WHERE code = '5300' \gset
SELECT id AS local37 FROM funds WHERE code = 'LOCAL' \gset
SELECT id AS tithe37 FROM funds WHERE code = 'TITHE' \gset
\set ON_ERROR_STOP 0
SELECT save_budget(NULL, :'fy37', 'Months', jsonb_build_array(jsonb_build_object('account_id', :'exp37', 'fund_id', :'local37', 'months', '[1,2,3]'::jsonb)));        -- three months of twelve: must ERROR
SELECT save_budget(NULL, :'fy37', 'Months', jsonb_build_array(jsonb_build_object('account_id', :'exp37', 'fund_id', :'local37', 'months', '[1,-2,3,4,5,6,7,8,9,10,11,12]'::jsonb)));   -- below zero: must ERROR
\set ON_ERROR_STOP 1
SELECT save_budget(NULL, :'fy37', 'Months', jsonb_build_array(
    jsonb_build_object('account_id', :'exp37', 'fund_id', :'local37', 'amount', 1000),
    jsonb_build_object('account_id', :'evg37', 'fund_id', :'local37', 'amount', 5, 'months', '[40000,null,10000,10000,10000,10000,10000,10000,10000,10000,10000,10000]'::jsonb))) AS b37 \gset
SELECT a.code, l.amount, (SELECT count(*) FROM budget_line_periods p WHERE p.budget_line_id = l.id) AS typed_months,
       (SELECT string_agg(m.amount::text, ' ' ORDER BY m.period_no) FROM v_budget_line_months m WHERE m.budget_line_id = l.id AND m.period_no IN (1, 2, 12)) AS months_1_2_12
FROM budget_lines l JOIN ledger_accounts a ON a.id = l.account_id WHERE l.budget_id = :'b37' ORDER BY a.code;   -- 5200 1000.00 0 "83.33 83.33 83.37"; 5300 140000.00 12 "40000.00 0.00 10000.00"
SELECT l ->> 'account_code' AS account, l ->> 'budget_to_date' AS to_date, l ->> 'by_month' AS by_month
FROM jsonb_array_elements(budget_report(:'b37', :'feb37') -> 'lines') l ORDER BY 1;                           -- 5200 166.66 false; 5300 40000.00 true
SELECT jsonb_array_length(r -> 'months') AS months,
       (SELECT sum((m ->> 'expense_budget')::numeric) FROM jsonb_array_elements(r -> 'months') m) AS expenses_budgeted,
       (r -> 'months' -> 11 ->> 'expense_actual') IS NULL OR (r -> 'months' -> 11 ->> 'reached')::boolean AS a_month_not_reached_has_no_actual
FROM budget_report(:'b37', :'feb37') r;                                                                       -- 12, 141000.00, t
SELECT copy_budget(:'b37', NULL, 'Months again') AS b37c \gset
SELECT count(*) AS months_copied FROM budget_line_periods p JOIN budget_lines l ON l.id = p.budget_line_id WHERE l.budget_id = :'b37c';   -- 12
SELECT delete_budget(:'b37c');
SELECT delete_budget(:'b37');

\set ON_ERROR_STOP 0
SELECT save_conference_goals(:'fy37', jsonb_build_array(jsonb_build_object('fund_id', :'local37', 'amount', 5)));    -- the church's own fund: must ERROR
SELECT save_conference_goals(:'fy37', jsonb_build_array(jsonb_build_object('fund_id', :'tithe37', 'amount', 5),
                                                         jsonb_build_object('fund_id', :'tithe37', 'amount', 6)));   -- two goals for one fund: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT save_conference_goals(:'fy37', '[]');                                                                  -- a teller: must ERROR
SELECT conference_goals_report(:'fy37');                                                                      -- a teller: must ERROR
INSERT INTO conference_goals (church_id, fiscal_year_id, fund_id, amount) VALUES (current_church_id(), :'fy37', :'tithe37', 1);   -- nor on the table: must ERROR
\set ON_ERROR_STOP 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT save_conference_goals(:'fy37', jsonb_build_array(
    jsonb_build_object('fund_id', :'tithe37', 'amount', 24000000, 'notes', 'Letter of January'),
    jsonb_build_object('fund_id', (SELECT id FROM funds WHERE code = 'CONF_OFF'), 'months', '[100000,100000,100000,100000,100000,100000,100000,100000,100000,100000,100000,400000]'::jsonb),
    jsonb_build_object('fund_id', (SELECT id FROM funds WHERE code = 'CAMP'), 'amount', 0))) AS goals_saved;  -- 2
SELECT f ->> 'code' AS fund, f ->> 'goal' AS goal, f ->> 'goal_to_date' AS to_date, f ->> 'by_month' AS by_month, f -> 'months' -> 11 ->> 'goal' AS december
FROM jsonb_array_elements(conference_goals_report(:'fy37', :'feb37') -> 'funds') f ORDER BY 1;               -- CAMP no goal; CONF_OFF 1500000.00 200000.00 true 400000.00; TITHE 24000000.00 4000000.00 false 2000000.00
-- collected is what the ledger holds for the fund from receipts and their voids in the year
SELECT bool_and((f ->> 'collected')::numeric = coalesce((SELECT sum(v.amount) FROM v_ledger v JOIN fiscal_years y ON y.id = :'fy37'
                   WHERE v.fund_id = (f ->> 'fund_id')::uuid AND v.account_type <> 'asset' AND v.source_type IN ('receipt', 'receipt_void')
                     AND v.entry_date BETWEEN y.start_date AND church_today()), 0)) AS collected_is_the_ledgers
FROM jsonb_array_elements(conference_goals_report(:'fy37') -> 'funds') f;                                     -- t
SELECT save_conference_goals(:'fy37', '[]') AS goals_left;                                                    -- 0: the goals are taken back
RESET ROLE;
SELECT column_default FROM information_schema.columns WHERE table_name = 'churches' AND column_name = 'default_language';   -- 'sw'::text

-- =============================================================================
-- Part 38: what the member app's screens need
-- =============================================================================
\echo '--- part 38: churches to sign up in; a new password by a code on the phone'
RESET ROLE;
RESET app.current_church_id;
RESET app.current_user_id;
-- the codes asked for earlier in this test do not count against the limits here
UPDATE member_signup_requests SET created_at = created_at - interval '2 days';
SET ROLE member_tester;
SELECT church_code, church_name, language FROM signup_churches() ORDER BY 1;
SELECT request_member_password_reset('+255713555444') AS pr \gset
SELECT request_member_password_reset('+255799000000') AS pr_none \gset
\set ON_ERROR_STOP 0
SELECT request_member_password_reset('0713555444');                                  -- not international form: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
SELECT purpose, status, sms_status, count(*) AS requests FROM member_signup_requests
WHERE created_at > now() - interval '1 hour' GROUP BY 1, 2, 3;                       -- password_reset code_sent queued 1: only Rehema's
SET ROLE worker;
CREATE TEMP TABLE reset_codes AS SELECT * FROM claim_signup_sms();
SELECT phone, regexp_replace(body, '^[0-9]{6}', '######') AS body FROM reset_codes;
SELECT count(*) AS marked FROM reset_codes, mark_signup_sms(request_id, true, 'prov-reset');
RESET ROLE;
SELECT left(body, 6) AS code_pr FROM reset_codes WHERE request_id = :'pr' \gset
SELECT lpad(((left(body, 6)::int + 1) % 1000000)::text, 6, '0') AS wrong_pr FROM reset_codes WHERE request_id = :'pr' \gset
SET ROLE member_tester;
SELECT outcome FROM verify_member_signup(:'pr', :'code_pr', NULL);                   -- a reset code is not a sign-up code: expired
SELECT outcome, attempts_left FROM reset_member_password(:'pr', :'wrong_pr', '$2b$12$newhashnewhashnewhashnewhashnewhashnewhashnewhashne');   -- wrong_code, 4
\set ON_ERROR_STOP 0
SELECT * FROM reset_member_password(:'pr', :'code_pr', 'plain text');                -- not a hash: must ERROR
\set ON_ERROR_STOP 1
SELECT outcome FROM reset_member_password(:'pr', :'code_pr', '$2b$12$newhashnewhashnewhashnewhashnewhashnewhashnewhashne');   -- password_set
SELECT outcome FROM reset_member_password(:'pr', :'code_pr', '$2b$12$newhashnewhashnewhashnewhashnewhashnewhashnewhashne');   -- used once: expired
SELECT outcome FROM reset_member_password(:'pr_none', '123456', '$2b$12$newhashnewhashnewhashnewhashnewhashnewhashnewhashne'); -- never existed: expired
RESET ROLE;
SELECT password_hash LIKE '$2b$12$newhash%' AS password_changed, failed_login_count, locked_until IS NULL AS not_locked
FROM users WHERE id = :'rehema_user';                                                -- t 0 t

\echo '--- part 38: the frame of the member app; a member changes their own contact details'
-- a member of this part's own, whatever the parts above left the others with
INSERT INTO people (id, church_id, first_name, last_name, phone_mobile, membership_status)
VALUES ('00000000-0000-0000-0000-000000000e37', '00000000-0000-0000-0000-00000000aaaa', 'Saida', 'Mosi', '+255713700037', 'member');
INSERT INTO users (id, username, phone, full_name, password_hash, must_change_password)
VALUES ('00000000-0000-0000-0000-0000000000b7', '+255713700037', '+255713700037', 'Saida Mosi', '$2b$12$abcdefghijklmnopqrstuuJ0s5S1C0mVb2rZJ3uQZ9rJ9t1Q4m6Gm', false);
INSERT INTO member_logins (church_id, user_id, person_id)
VALUES ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-0000000000b7', '00000000-0000-0000-0000-000000000e37');
SELECT church_access('00000000-0000-0000-0000-00000000aaaa') AS church_access;         -- full
SET ROLE member_tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000b7';
SELECT church_name, currency_code, language, access, person_name, member_number, can_edit_contact, pending_collections FROM member_frame();
SELECT update_my_contact('Sai', 'saida@example.org', '0754 000 111', 'Plot 12', NULL, 'Dar es Salaam', NULL, NULL, true);
SELECT preferred_name, email, phone_alt, city, wants_paper_receipt, phone_mobile FROM v_my_profile;   -- the mobile number is as it was
SELECT sender_kind, body FROM v_my_messages ORDER BY created_at DESC LIMIT 1;        -- system: Contact details changed ...
SELECT unread_messages FROM member_frame();                                          -- 1 or more
SELECT update_my_contact('Sai', 'saida@example.org', '0754 000 111', 'Plot 12', NULL, 'Dar es Salaam', NULL, NULL, true);   -- nothing changed: no second line
SELECT count(*) AS contact_lines FROM v_my_messages WHERE body LIKE 'Contact details changed%';      -- 1
SELECT count(*) AS my_groups FROM v_my_groups;                                       -- readable by a member (it was not before this part)
SELECT count(*) AS pledges_without_category FROM v_my_pledges WHERE campaign_id IS NULL OR category_id IS NULL;   -- 0
\set ON_ERROR_STOP 0
SELECT update_my_contact(NULL, 'not-an-email', NULL, NULL, NULL, NULL, NULL, NULL, NULL);   -- must ERROR
SELECT update_my_contact(NULL, NULL, '123', NULL, NULL, NULL, NULL, NULL, NULL);            -- too short: must ERROR
SELECT * FROM v_member_logins;                                                       -- the office's list: must ERROR
SELECT phone_mobile FROM people;                                                     -- no table: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
INSERT INTO church_settings (church_id, key, value) VALUES ('00000000-0000-0000-0000-00000000aaaa', 'member_portal.edit_contact', 'false')
ON CONFLICT (church_id, key) DO UPDATE SET value = excluded.value;
SET ROLE member_tester;
SELECT can_edit_contact FROM member_frame();                                         -- f
\set ON_ERROR_STOP 0
SELECT update_my_contact('Saida', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL);  -- the church keeps these at the office: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
DELETE FROM church_settings WHERE key = 'member_portal.edit_contact';
SELECT count(*) AS audited FROM audit_log WHERE table_name = 'people' AND user_id = '00000000-0000-0000-0000-0000000000b7';   -- 1: who changed what

\echo '--- part 38: the office lists the member logins; a teller does not; a reset is not in the sign-up queue'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a1';
SELECT person_name, username, status, source FROM v_member_logins ORDER BY person_name, granted_at;
SELECT count(*) AS resets_in_the_queue FROM v_member_signup_requests WHERE status = 'password_set';   -- 0
SET app.current_user_id   = '00000000-0000-0000-0000-0000000000a5';
SELECT count(*) AS teller_sees FROM v_member_logins;                                 -- 0
RESET ROLE;
\echo '--- part 39: the audit log is read only with audit.view; a change shows what changed; a secret is never shown'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT count(*) AS rows_a_teller_sees FROM audit_log;                                                         -- 0: the table itself is closed
\set ON_ERROR_STOP 0
SELECT count(*) FROM audit_trail(church_today() - 30, church_today());                                        -- a teller: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT count(*) FROM audit_trail(church_today(), church_today() - 1);                                         -- the wrong way round: must ERROR
SELECT count(*) FROM audit_trail(church_today() - 500, church_today());                                       -- more than a year: must ERROR
SELECT count(*) FROM audit_trail(church_today() - 30, church_today(), NULL, NULL, 'TRUNCATE');                -- not an action: must ERROR
\set ON_ERROR_STOP 1
SELECT count(*) > 0 AS the_treasurer_reads_it FROM audit_log;                                                 -- t
SELECT id AS fy39 FROM fiscal_years WHERE church_today() BETWEEN start_date AND end_date \gset
SELECT save_budget(NULL, :'fy39', 'Audit one', '[]') AS b39 \gset
SELECT save_budget(:'b39', NULL, 'Audit two', '[]', 'A note') IS NOT NULL AS renamed;
SELECT delete_budget(:'b39');
SELECT action, user_name, changed -> 'name' AS name_changed, changed ? 'created_at' AS has_time_stamp
FROM audit_trail(church_today() - 1, church_today() + 1, 'budgets', NULL, NULL, :'b39') ORDER BY id;          -- INSERT; UPDATE {"new": "Audit two", "old": "Audit one"} f; DELETE
SELECT count(*) AS found_by_search FROM audit_trail(church_today() - 1, church_today() + 1, 'budgets', NULL, NULL, NULL, 'audit TWO');   -- 2: the change and the delete
SELECT (SELECT count(*) FROM audit_trail(church_today() - 1, church_today() + 1, NULL, NULL, NULL, NULL, NULL, NULL, 3)) AS limited,
       (SELECT count(*) > 0 FROM audit_trail_tables(church_today() - 1, church_today() + 1) WHERE table_name = 'budgets') AS budgets_listed,
       (SELECT count(*) > 0 FROM audit_trail_users(church_today() - 1, church_today() + 1) WHERE user_name = 'Treasurer A') AS treasurer_listed;   -- 3, t, t
SELECT audit_changed('{"password_hash": "a", "full_name": "A", "updated_at": "1"}', '{"password_hash": "b", "full_name": "A", "updated_at": "2"}') AS masked,
       audit_shown('{"mfa_secret": "abc", "name": "N"}') AS shown;                                           -- the hash as ***, no time stamp; the secret as ***
RESET ROLE;
\echo '--- part 40: the platform invoices a church; paid in full the subscription is renewed and the SMS units added; the daily run'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';                                             -- the platform admin
SELECT trim(currency_code) AS cur40 FROM churches WHERE id = '00000000-0000-0000-0000-00000000aaaa' \gset
SELECT save_service_plan('platform', 'yearly-40', 'Yearly (part 40)', 'year', 120000, :'cur40') IS NOT NULL AS plan_saved;
SELECT coalesce(sum(units), 0) AS units_before FROM sms_credit_ledger WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' \gset
SELECT issue_invoice('00000000-0000-0000-0000-00000000aaaa',
    '[{"kind": "subscription", "service_code": "platform", "plan_code": "yearly-40", "period_from": "2031-01-01"},
      {"kind": "sms_units", "units": 500, "amount": 15000}]') AS inv40 \gset
SELECT invoice_number ~ '^INV-\d{4}-\d{5}$' AS numbered, total, effective_status, is_overdue FROM v_platform_invoices WHERE id = :'inv40';   -- t, 135000.00, issued, f
SELECT kind, period_from, period_to, units, amount FROM v_platform_invoice_lines WHERE invoice_id = :'inv40' ORDER BY line_no;   -- 2031-01-01 to 2031-12-31
SELECT record_invoice_payment(:'inv40', 100000, NULL, 'bank', 'NBC 7781') AS pay40 \gset
SELECT effective_status, paid, balance FROM v_platform_invoices WHERE id = :'inv40';                          -- part_paid, 100000.00, 35000.00
SELECT count(*) AS given_yet FROM platform_invoice_lines WHERE invoice_id = :'inv40' AND applied_at IS NOT NULL;   -- 0
\set ON_ERROR_STOP 0
SELECT record_invoice_payment(:'inv40', 35001);                                                               -- more than is left: must ERROR
SELECT cancel_invoice(:'inv40', 'mistake');                                                                   -- it has a payment: must ERROR
SELECT issue_invoice('00000000-0000-0000-0000-00000000aaaa',
    '[{"kind": "subscription", "service_code": "platform", "plan_code": "yearly-40", "period_from": "2031-06-01"}]');   -- same service and period unpaid: must ERROR
SELECT issue_invoice('00000000-0000-0000-0000-00000000aaaa', '[{"kind": "other", "amount": 10}]');            -- no words: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT issue_invoice('00000000-0000-0000-0000-00000000aaaa', '[{"kind": "other", "description": "x", "amount": 10}]');   -- the Treasurer is not a platform admin: must ERROR
SELECT record_invoice_payment(:'inv40', 35000);                                                               -- must ERROR
\set ON_ERROR_STOP 1
SELECT open_invoices, amount_due, overdue FROM billing_status();                                              -- the Treasurer sees it: 1, 35000.00, f
SELECT count(*) AS treasurer_sees FROM platform_invoices;                                                     -- 1
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT count(*) AS teller_sees FROM platform_invoices;                                                        -- 0
SELECT count(*) AS teller_banner FROM billing_status();                                                       -- 0
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT record_invoice_payment(:'inv40', 35000, NULL, 'mobile_money', 'MP-55') IS NOT NULL AS paid_the_rest;
SELECT status, paid_at IS NOT NULL AS has_paid_at FROM platform_invoices WHERE id = :'inv40';                 -- paid, t
SELECT status, ends_on, price, billing_period, status_reason LIKE 'paid: INV-%' AS says_why
FROM church_subscriptions WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND service_code = 'platform'
  AND status IN ('trial', 'active', 'past_due', 'suspended');                                                 -- active, 2031-12-31 (or no end if it had none), 120000.00, year, t
SELECT coalesce(sum(units), 0) - :units_before AS units_added FROM sms_credit_ledger WHERE church_id = '00000000-0000-0000-0000-00000000aaaa';   -- 500
SELECT reverse_invoice_payment(:'pay40', 'Wrong church');
SELECT status, (SELECT balance FROM v_platform_invoices WHERE id = :'inv40') AS owed_again FROM platform_invoices WHERE id = :'inv40';   -- issued, 100000.00
SELECT record_invoice_payment(:'inv40', 100000) IS NOT NULL AS paid_again;
SELECT coalesce(sum(units), 0) - :units_before AS units_not_twice FROM sms_credit_ledger WHERE church_id = '00000000-0000-0000-0000-00000000aaaa';   -- 500
\set ON_ERROR_STOP 0
DELETE FROM platform_payments;                                                                                -- no right on the table: must ERROR
SELECT billing_issue_renewals();                                                                              -- the operator's job, not the app's: must ERROR
SELECT set_billing_settings('{"plan_after_trial": "free"}');                                                  -- not a paid package: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
-- the daily run, as the operator: a paid subscription with ten days left is invoiced once, due on its last day
RESET app.current_user_id;
UPDATE church_subscriptions SET auto_renew = false;
UPDATE church_subscriptions SET auto_renew = true, ends_on = church_today(church_id) + 10
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND service_code = 'platform' AND status = 'active';
SELECT billing_issue_renewals() AS issued, (SELECT billing_issue_renewals()) AS issued_again;                 -- 1, 0
SELECT source, total, due_on - issued_on AS due_in_days,
       (SELECT period_from - church_today(church_id) FROM platform_invoice_lines l WHERE l.invoice_id = i.id) AS starts_in_days
FROM platform_invoices i WHERE source = 'renewal';                                                            -- renewal, 120000.00, 10, 11
UPDATE church_subscriptions SET auto_renew = true;
\set ON_ERROR_STOP 0
DELETE FROM platform_invoices;                                                                                -- a permanent record, for the operator too: must ERROR
\set ON_ERROR_STOP 1
\echo '--- part 41: WhatsApp wordings, how a person''s receipt messages come, a message written from the approved wording, its units and its delivery report'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';                                             -- the platform admin
SELECT whatsapp_template_numbered('Asante {{giver_name}}. Jumla {{currency}} {{total}}, {{giver_name}}.') AS numbered,
       whatsapp_template_fields('Asante {{giver_name}}. Jumla {{currency}} {{total}}, {{giver_name}}.') AS fields;   -- Asante {{1}}. Jumla {{2}} {{3}}, {{1}}. and {giver_name,currency,total}
SELECT count(*) AS wordings, count(*) FILTER (WHERE status = 'approved') AS approved FROM whatsapp_templates;   -- 8, 0
\set ON_ERROR_STOP 0
SELECT save_whatsapp_template('receipt_issued', 'giver', 'sw', 'ghala_receipt_issued_giver', 'sw', '{{giver_name}}, asante.');   -- starts with a value: must ERROR
SELECT save_whatsapp_template('receipt_issued', 'giver', 'sw', 'ghala_receipt_issued_giver', 'sw', 'Asante {{giver_name}}, {{recipient_name}} ameona.');   -- a name the giver's wording does not have: must ERROR
SELECT save_whatsapp_template('receipt_issued', 'giver', 'sw', 'Ghala Receipt', 'sw', 'Asante {{giver_name}} kwa matoleo.');   -- not a registered name: must ERROR
\set ON_ERROR_STOP 1
SELECT count(set_whatsapp_template_status(id, 'approved', 'Approved by WhatsApp')) AS marked FROM whatsapp_templates WHERE language = 'sw';   -- 4
SELECT save_whatsapp_template('receipt_voided', 'giver', 'sw', 'ghala_receipt_voided_giver', 'sw',
    'Ndugu {{giver_name}}, risiti {{receipt_number}} imefutwa kabisa.') IS NOT NULL AS saved;
SELECT status FROM whatsapp_templates WHERE event_type = 'receipt_voided' AND audience = 'giver' AND language = 'sw';   -- draft: the text changed
SELECT CASE WHEN church_has_service('00000000-0000-0000-0000-00000000aaaa', 'whatsapp') THEN true
            ELSE subscribe_church('00000000-0000-0000-0000-00000000aaaa', 'whatsapp', 'free', current_date - 1, current_date + 30, 'trial') IS NOT NULL END AS has_whatsapp;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';                                             -- the Treasurer
SELECT channel, enabled, address IS NOT NULL AS has_address, available FROM receipt_message_choices('00000000-0000-0000-0000-000000000e01');   -- whatsapp: f, t, t
SELECT set_receipt_messages('00000000-0000-0000-0000-000000000e01', '{whatsapp}');
SELECT channel, event_type, enabled FROM notification_preferences
 WHERE person_id = '00000000-0000-0000-0000-000000000e01' AND channel = 'whatsapp' ORDER BY 2;                -- the receipt and its cancellation, t
\set ON_ERROR_STOP 0
SELECT set_receipt_messages('00000000-0000-0000-0000-000000000e02', '{whatsapp}');                             -- no phone on record: must ERROR
SELECT set_receipt_messages('00000000-0000-0000-0000-000000000e01', '{fax}');                                  -- must ERROR
SELECT set_whatsapp_template_status((SELECT id FROM whatsapp_templates LIMIT 1), 'approved');                 -- the Treasurer is not a platform admin: must ERROR
UPDATE whatsapp_templates SET status = 'approved';                                                            -- no right on the table: must ERROR
SELECT mark_provider_delivery('meta', 'wamid.41', true);                                                      -- the message sender's, not the app's: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
-- a message written by the operator shows what the receipt trigger gets: the approved wording filled in, and the values in WhatsApp's order
RESET app.current_user_id;
INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason, recipient_person_id, recipient_name, recipient_address, language, payload)
VALUES ('00000000-0000-0000-0000-00000000aaaa', 'receipt_issued', 'whatsapp', 'giver', 'manual', '00000000-0000-0000-0000-000000000e01',
        'Grace Otieno', '+255712000001', 'sw',
        '{"giver_name": "Grace  Otieno", "receipt_number": "R-41", "date": "13/12/2026", "total": "5,000.00", "currency": "TZS", "church_name": "Temeke SDA", "lines": "Zaka 5,000.00"}')
RETURNING id AS wa41 \gset
SELECT status, rendered_body, whatsapp_template ->> 'name' AS name, whatsapp_template ->> 'language' AS lang,
       whatsapp_template -> 'parameters' ->> 0 AS first_value, jsonb_array_length(whatsapp_template -> 'parameters') AS "values"
FROM notification_outbox WHERE id = :'wa41';                                                                  -- queued, Asante Grace Otieno. Temeke SDA limepokea ..., ghala_receipt_issued_giver, sw, Grace Otieno, 7
INSERT INTO notification_outbox (church_id, event_type, channel, audience, reason, recipient_name, recipient_address, language, payload)
VALUES ('00000000-0000-0000-0000-00000000aaaa', 'receipt_voided', 'whatsapp', 'giver', 'manual', 'Grace Otieno', '+255712000001', 'sw', '{"giver_name": "Grace Otieno"}')
RETURNING status, cancelled_reason;                                                                           -- cancelled, no approved WhatsApp wording for receipt_voided / giver
-- WhatsApp units are a balance of their own: a hand top-up and an invoice line add to them, a message uses one, and SMS credit is not touched
SET ROLE tester;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT coalesce(sum(units), 0) AS wau41 FROM whatsapp_credit_ledger WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' \gset
SELECT coalesce(sum(units), 0) AS sms41 FROM sms_credit_ledger WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' \gset
SELECT add_whatsapp_credit('00000000-0000-0000-0000-00000000aaaa', 200, 'top_up', 'MP-41') - :wau41 AS topped_up;   -- 200
SELECT issue_invoice('00000000-0000-0000-0000-00000000aaaa', '[{"kind": "whatsapp_units", "units": 1000, "amount": 12000}]') AS inv41 \gset
SELECT record_invoice_payment(:'inv41', 12000, NULL, 'mobile_money', 'MP-41b') IS NOT NULL AS paid;
SELECT balance - :wau41 AS added, has_service FROM whatsapp_credit_status('00000000-0000-0000-0000-00000000aaaa');   -- 1200, t
\set ON_ERROR_STOP 0
SELECT add_whatsapp_credit('00000000-0000-0000-0000-00000000aaaa', -5, 'adjustment');                         -- a correction needs a note: must ERROR
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT add_whatsapp_credit('00000000-0000-0000-0000-00000000aaaa', 500);                                      -- the Treasurer is not a platform admin: must ERROR
DELETE FROM whatsapp_credit_ledger;                                                                           -- no right on the table: must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
SET ROLE worker;
SELECT count(*) > 0 AS claimed FROM claim_notifications(500);
SELECT mark_notification(:'wa41', true, 'meta', 'wamid.41');
SELECT mark_provider_delivery('meta', 'wamid.41', true, now()) AS found, mark_provider_delivery('meta', 'wamid.none', true) AS unknown;   -- t, f
RESET ROLE;
SELECT status, delivery_status, delivered_at IS NOT NULL AS has_time FROM notification_outbox WHERE id = :'wa41';   -- delivered, delivered, t
SELECT (SELECT coalesce(sum(units), 0) FROM whatsapp_credit_ledger WHERE church_id = '00000000-0000-0000-0000-00000000aaaa') - :wau41 AS whatsapp_units,
       (SELECT coalesce(sum(units), 0) FROM sms_credit_ledger WHERE church_id = '00000000-0000-0000-0000-00000000aaaa') - :sms41 AS sms_units;   -- 1199 (1200 added, one used), 0
\set ON_ERROR_STOP 0
DELETE FROM whatsapp_credit_ledger;                                                                           -- a permanent record, for the operator too: must ERROR
\set ON_ERROR_STOP 1
\echo '=== part 42: a member transfers between two churches on the platform'
-- Treasurer A (a1) keeps the roll in both churches here, so one login takes each church's part in turn
INSERT INTO people (id, church_id, first_name, last_name, phone_mobile, membership_status)
VALUES ('00000000-0000-0000-0000-000000004201', '00000000-0000-0000-0000-00000000aaaa', 'Musa', 'Mover', '+255742000042', 'member'),
       ('00000000-0000-0000-0000-000000004202', '00000000-0000-0000-0000-00000000aaaa', 'Mary', 'Mover', NULL, 'non_member');
INSERT INTO parent_child (church_id, parent_id, child_id)
VALUES ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-000000004201', '00000000-0000-0000-0000-000000004202');
INSERT INTO membership_events (church_id, person_id, event_type, event_date, place)
VALUES ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-000000004201', 'baptism', '2005-08-13', 'Morogoro');
SET ROLE tester;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT church_name FROM transfer_churches();                                                                  -- the other churches, never itself
SELECT request_transfer_in('00000000-0000-0000-0000-00000000aaaa', 'Musa Mover', '0742 000 042') AS tr42 \gset
SELECT direction, status, our_turn, person_id IS NULL AS not_named_yet FROM v_membership_transfers WHERE transfer_id = :'tr42';   -- in, requested, f, t
\set ON_ERROR_STOP 0
SELECT accept_transfer(:'tr42');                                                                              -- no letter yet: must ERROR
SELECT grant_transfer_letter(:'tr42', '00000000-0000-0000-0000-000000004201');                                -- the receiving church grants no letter: must ERROR
INSERT INTO membership_transfers (from_church_id, to_church_id, person_name) VALUES ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-00000000bbbb', 'By hand');    -- written by the steps only: must ERROR
\set ON_ERROR_STOP 1
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
\set ON_ERROR_STOP 0
SELECT grant_transfer_letter(:'tr42');                                                                        -- which of our people is it: must ERROR
SELECT cancel_transfer(:'tr42', 'Not ours to take back');                                                     -- the other church asked: must ERROR
\set ON_ERROR_STOP 1
SELECT grant_transfer_letter(:'tr42', '00000000-0000-0000-0000-000000004201', '2026-11-29', '2026-12-05');
SELECT request_transfer_out('00000000-0000-0000-0000-000000004202', '00000000-0000-0000-0000-00000000bbbb', 'With her father') AS tr42b \gset
SELECT grant_transfer_letter(:'tr42b');
\set ON_ERROR_STOP 0
SELECT request_transfer_out('00000000-0000-0000-0000-000000004201', '00000000-0000-0000-0000-00000000bbbb');                                     -- already under way: must ERROR
SELECT accept_transfer(:'tr42');                                                                              -- the sending church does not accept: must ERROR
\set ON_ERROR_STOP 1
SELECT membership_status FROM people WHERE id = '00000000-0000-0000-0000-000000004201';                       -- member: nothing moves before the acceptance
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT transfers_waiting() AS waiting;                                                                        -- 2
SELECT accept_transfer(:'tr42', '2026-12-12', NULL, 'B-042') AS musa42 \gset
SELECT accept_transfer(:'tr42b') AS mary42 \gset
SELECT status, moved ->> 'family_links' AS links, moved ->> 'was_member' AS was_member FROM v_membership_transfers
 WHERE transfer_id IN (:'tr42', :'tr42b') ORDER BY person_name;                                               -- accepted 1 false (Mary); accepted 0 true (Musa)
RESET ROLE;
SELECT church_id = '00000000-0000-0000-0000-00000000bbbb' AS in_b, membership_status, member_number, phone_mobile FROM people WHERE id = :'musa42';   -- t, member, B-042, +255742000042
SELECT membership_status FROM people WHERE id = :'mary42';                                                    -- non_member
SELECT string_agg(event_type::text, ', ' ORDER BY event_date) FROM membership_events WHERE person_id = :'musa42';  -- baptism, transfer_in
SELECT p.membership_status, e.event_type, e.other_church_id = '00000000-0000-0000-0000-00000000bbbb' AS names_b, e.business_vote_date
FROM people p JOIN membership_events e ON e.person_id = p.id AND e.transfer_id = :'tr42'
WHERE p.id = '00000000-0000-0000-0000-000000004201';                                                          -- transferred_out, transfer_out, t, 2026-12-05
SELECT count(*) AS linked_again FROM parent_child WHERE church_id = '00000000-0000-0000-0000-00000000bbbb' AND parent_id = :'musa42' AND child_id = :'mary42';   -- 1
\echo '=== part 43: conference-level reports across churches'
-- a conference officer who is a user of no church, a district of the conference with the Other church in it, and its pastor
INSERT INTO users (id, username, full_name) VALUES
 ('00000000-0000-0000-0000-000000004301', 'conf-officer', 'Conference Officer'),
 ('00000000-0000-0000-0000-000000004302', 'district-pastor', 'District Pastor');
SET ROLE tester;
SET app.current_church_id = '';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT add_organization_user('00000000-0000-0000-0000-0000000000c1', '00000000-0000-0000-0000-000000004301');
SELECT save_organization('Coast District', 'district', NULL, '00000000-0000-0000-0000-0000000000c1') AS district43 \gset
SELECT set_church_district('00000000-0000-0000-0000-00000000bbbb', :'district43');
SELECT add_organization_user(:'district43', '00000000-0000-0000-0000-000000004302');
\set ON_ERROR_STOP 0
SELECT add_organization_user('00000000-0000-0000-0000-0000000000c1', '00000000-0000-0000-0000-000000004301');   -- already a user: must ERROR
SELECT conference_frame('00000000-0000-0000-0000-0000000000c1');                                              -- a platform admin is not a conference user: must ERROR
INSERT INTO organization_users (organization_id, user_id) VALUES ('00000000-0000-0000-0000-0000000000c1', '00000000-0000-0000-0000-0000000000a4');   -- written by the steps only: must ERROR
\set ON_ERROR_STOP 1
-- the Treasurer of a church is not a conference user, and names none
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
\set ON_ERROR_STOP 0
SELECT conference_giving_report('00000000-0000-0000-0000-0000000000c1', current_date - 30, current_date + 8);  -- must ERROR
SELECT add_organization_user('00000000-0000-0000-0000-0000000000c1', '00000000-0000-0000-0000-0000000000a1');  -- only a platform admin: must ERROR
SELECT set_church_district('00000000-0000-0000-0000-00000000aaaa', :'district43');                             -- only a platform admin: must ERROR
\set ON_ERROR_STOP 1
SELECT full_name, organization_name FROM church_conference_users();                                           -- Conference Officer, South-East Conference
-- the conference officer: no church, every church of the conference in every report, no row of any church's own tables
SET app.current_church_id = '';
SET app.current_user_id = '00000000-0000-0000-0000-000000004301';
SELECT name, churches FROM my_organizations() ORDER BY churches DESC;                                         -- South-East Conference 4, Coast District 1
SELECT jsonb_array_length(conference_frame('00000000-0000-0000-0000-0000000000c1') -> 'churches') AS churches;  -- 4
SELECT c ->> 'name' AS church, (c ->> 'total')::numeric > 0 AS for_conference, c ? 'local' AS own_funds_as_one_total
FROM jsonb_array_elements(conference_giving_report('00000000-0000-0000-0000-0000000000c1', current_date - 300, current_date + 8) -> 'churches') c;   -- the four churches of the conference
SELECT c ->> 'name' AS church,
       (c ->> 'owed_end')::numeric = (c ->> 'owed_start')::numeric + (c ->> 'collected')::numeric - (c ->> 'remitted')::numeric + (c ->> 'other')::numeric AS adds_up
FROM jsonb_array_elements(conference_remittance_report('00000000-0000-0000-0000-0000000000c1', current_date - 300, current_date + 8) -> 'churches') c;   -- t for each church
SELECT (SELECT (c ->> 'owed_end')::numeric FROM jsonb_array_elements(conference_remittance_report('00000000-0000-0000-0000-0000000000c1', current_date - 300, current_date + 8) -> 'churches') c
         WHERE c ->> 'name' = 'Temeke SDA') AS owed_by_temeke;
SELECT jsonb_array_length(conference_goals_by_church('00000000-0000-0000-0000-0000000000c1') -> 'churches') AS churches_with_goals_or_not;   -- 4
SELECT c ->> 'name' AS church, c ->> 'members' AS members, c ->> 'tithe_givers' AS returned_tithe
FROM jsonb_array_elements(conference_membership_report('00000000-0000-0000-0000-0000000000c1', current_date - 300, current_date + 8) -> 'churches') c;
SELECT (SELECT count(*) FROM receipts) AS receipts, (SELECT count(*) FROM people) AS people, (SELECT count(*) FROM journal_lines) AS journal_lines;   -- 0, 0, 0
\set ON_ERROR_STOP 0
SELECT conference_giving_report('00000000-0000-0000-0000-0000000000c1', current_date, current_date - 1);       -- the period backwards: must ERROR
\set ON_ERROR_STOP 1
-- the district pastor: the churches of his district only
SET app.current_user_id = '00000000-0000-0000-0000-000000004302';
SELECT string_agg(c ->> 'name', ', ') AS churches FROM jsonb_array_elements(conference_frame(:'district43') -> 'churches') c;   -- Other SDA
\set ON_ERROR_STOP 0
SELECT conference_frame('00000000-0000-0000-0000-0000000000c1');                                              -- the conference above his district: must ERROR
\set ON_ERROR_STOP 1
-- ended by the platform admin, the reports close at once
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT end_organization_user(:'district43', '00000000-0000-0000-0000-000000004302');
SET app.current_user_id = '00000000-0000-0000-0000-000000004302';
SELECT count(*) AS conferences FROM my_organizations();                                                       -- 0
\set ON_ERROR_STOP 0
SELECT conference_frame(:'district43');                                                                       -- must ERROR
\set ON_ERROR_STOP 1
\echo '=== part 44: the fixed asset register, its checks and its book values'
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SELECT count(*) AS categories FROM asset_categories;                                                          -- 10
SELECT id AS furniture44 FROM asset_categories WHERE name = 'Furniture' \gset
SELECT id AS land44 FROM asset_categories WHERE name = 'Land' \gset
-- the Treasurer enters three assets; a tag is given when none is typed
INSERT INTO fixed_assets (church_id, name, category_id, quantity, cost, acquired_date)
VALUES (current_church_id(), 'Plastic chairs', :'furniture44', 200, 2400000, (current_date - interval '2 years')::date)
RETURNING id AS chairs44, tag_number \gset
SELECT :'tag_number' AS first_tag;                                                                            -- FA-0001
INSERT INTO fixed_assets (church_id, name, category_id, cost, acquired_date, tag_number)
VALUES (current_church_id(), 'Church plot', :'land44', 50000000, '2001-05-01', 'PLOT-1') RETURNING id AS plot44 \gset
INSERT INTO fixed_assets (church_id, name, acquired_how, acquired_date, useful_life_months, cost)
VALUES (current_church_id(), 'Keyboard', 'donated', (current_date - interval '14 months')::date, 28, 1400000) RETURNING id AS keys44 \gset
SELECT name, quantity, life_months, months_used, cost, depreciation, book_value FROM asset_register() ORDER BY name;
-- Church plot: no life, keeps 50,000,000. Keyboard: 14 of 28 months, 700,000. Plastic chairs: 24 of 120 months, 1,920,000
SELECT t ->> 'lines' AS lines, t ->> 'items' AS items, t ->> 'cost' AS cost, t ->> 'book_value' AS book_value, t ->> 'not_checked' AS not_checked
FROM asset_register_totals() t;                                                                               -- 3, 202, 53800000.00, 52620000.00, 3
SELECT count(*) AS on_the_register_three_years_ago FROM asset_register((current_date - interval '3 years')::date);   -- 1 (the plot)
\set ON_ERROR_STOP 0
INSERT INTO fixed_assets (church_id, name, acquired_date) VALUES (current_church_id(), 'From tomorrow', current_date + 2);                  -- in the future: must ERROR
UPDATE fixed_assets SET status = 'disposed' WHERE id = :'keys44';                                                                           -- no date: must ERROR
UPDATE fixed_assets SET status = 'disposed', disposed_date = current_date WHERE id = :'keys44';                                             -- not said how: must ERROR
UPDATE fixed_assets SET status = 'lost', disposed_date = '2000-01-01' WHERE id = :'plot44';                                                 -- before it was acquired: must ERROR
\set ON_ERROR_STOP 1
-- a check: found, in fair condition, in another room; the asset then shows it
INSERT INTO asset_checks (asset_id, checked_on, found, condition, location) VALUES (:'chairs44', current_date, true, 'fair', 'Main hall');
SELECT condition, location, last_checked_on = current_date AS checked_today FROM fixed_assets WHERE id = :'chairs44';   -- fair, Main hall, t
\set ON_ERROR_STOP 0
UPDATE asset_checks SET found = false WHERE asset_id = :'chairs44';                                           -- a check is never changed: must ERROR
INSERT INTO asset_checks (asset_id, checked_on) VALUES (:'chairs44', current_date + 3);                       -- in the future: must ERROR
\set ON_ERROR_STOP 1
-- sold: it leaves the count and keeps its history; a sale posts nothing to the ledger
SELECT count(*) AS journal_lines44 FROM journal_lines \gset
UPDATE fixed_assets SET status = 'disposed', disposed_date = current_date, disposal_method = 'sold', disposal_value = 500000, status_note = 'Sold to a member'
 WHERE id = :'keys44';
SELECT status, book_value, disposal_value FROM asset_register() WHERE id = :'keys44';                          -- disposed, 0, 500000.00
SELECT t ->> 'lines' AS lines, t ->> 'disposed' AS disposed, t ->> 'sold_for' AS sold_for FROM asset_register_totals() t;   -- 2, 1, 500000.00
SELECT status FROM asset_register(current_date - 1) WHERE id = :'keys44';                                     -- in_use: it had not left yet
SELECT count(*) = :journal_lines44 AS ledger_untouched FROM journal_lines;                                    -- t
\set ON_ERROR_STOP 0
INSERT INTO asset_checks (asset_id, checked_on) VALUES (:'keys44', current_date);                             -- it has left: must ERROR
\set ON_ERROR_STOP 1
-- deleted only on the day it was entered
INSERT INTO fixed_assets (church_id, name) VALUES (current_church_id(), 'Typed twice') RETURNING id AS twice44 \gset
DELETE FROM fixed_assets WHERE id = :'twice44';
RESET ROLE;
UPDATE fixed_assets SET created_at = created_at - interval '3 days' WHERE id = :'chairs44';
SET ROLE tester;
\set ON_ERROR_STOP 0
DELETE FROM fixed_assets WHERE id = :'chairs44';                                                              -- entered days ago: must ERROR
\set ON_ERROR_STOP 1
-- a teller holds neither permission: reads no asset and writes none
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT count(*) AS assets_a_teller_reads FROM fixed_assets;                                                   -- 0
SELECT count(*) AS checks_a_teller_reads FROM asset_checks;                                                   -- 0
\set ON_ERROR_STOP 0
SELECT * FROM asset_register();                                                                               -- must ERROR
INSERT INTO fixed_assets (church_id, name) VALUES (current_church_id(), 'By a teller');                       -- must ERROR
INSERT INTO asset_categories (church_id, name) VALUES (current_church_id(), 'By a teller');                   -- must ERROR
\set ON_ERROR_STOP 1
-- another church sees none of it
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT count(*) AS assets_of_another_church FROM fixed_assets;                                                -- 0
RESET ROLE;
\echo '=== part 45: campaign reports, read from the pledges and the receipts'
SET ROLE tester;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
\set ON_ERROR_STOP 1
-- every campaign on one line; what was received on pledges is what the pledges' progress says was paid
SELECT c ->> 'name' AS campaign, c ->> 'goal' AS goal, c ->> 'pledges' AS pledges, c ->> 'pledged' AS pledged,
       c ->> 'on_pledges' AS on_pledges, c ->> 'other' AS other, c ->> 'received' AS received, c ->> 'outstanding' AS outstanding, c ->> 'percent' AS percent
FROM jsonb_array_elements(campaigns_overview() -> 'campaigns') c ORDER BY 1;
SELECT bool_and((c ->> 'on_pledges')::numeric = (SELECT coalesce(sum(v.paid), 0) FROM v_pledge_progress v WHERE v.campaign_id = (c ->> 'id')::uuid)) AS on_pledges_agree
FROM jsonb_array_elements(campaigns_overview() -> 'campaigns') c;                                              -- t
-- one campaign: Grace's building pledge, with her name for the Treasurer
SELECT campaign_id AS campaign45 FROM pledges WHERE id = '00000000-0000-0000-0000-00000000c0b1' \gset
SELECT r -> 'totals' ->> 'pledged' AS pledged, r -> 'totals' ->> 'received' AS received,
       (r -> 'totals' ->> 'received')::numeric = (r -> 'totals' ->> 'on_pledges')::numeric + (r -> 'totals' ->> 'other')::numeric AS adds_up,
       (SELECT (m ->> 'running')::numeric FROM jsonb_array_elements(r -> 'months') m ORDER BY m ->> 'month' DESC LIMIT 1)
           = (r -> 'totals' ->> 'received')::numeric AS months_end_at_received,
       r ->> 'names' AS names, jsonb_array_length(r -> 'pledges') AS pledges_listed
FROM campaign_report(:'campaign45') r;
-- before the campaign's first day nothing is pledged or received
SELECT r -> 'totals' ->> 'pledges' AS pledges, r -> 'totals' ->> 'received' AS received
FROM campaign_report(:'campaign45', '2020-01-01') r;                                                           -- 0, 0
-- a teller reads neither report and no gift through campaign_gifts
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT count(*) AS gifts_a_teller_reads FROM campaign_gifts(:'campaign45');                                   -- 0
\set ON_ERROR_STOP 0
SELECT campaigns_overview();                                                                                  -- must ERROR
SELECT campaign_report(:'campaign45');                                                                        -- must ERROR
\set ON_ERROR_STOP 1
-- another church has no such campaign
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SET app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
\set ON_ERROR_STOP 0
SELECT campaign_report(:'campaign45');                                                                        -- must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
\echo '=== part 46: payroll: workers, the month''s pay run, approval by someone else, its expense requests'
-- the Treasurer (a1) keeps the payroll and the Elder (a2) approves, whatever earlier sections left them with
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT r.church_id, x.user_id, r.id
FROM roles r JOIN (VALUES ('Treasurer', '00000000-0000-0000-0000-0000000000a1'::uuid),
                          ('Pastor / Elder', '00000000-0000-0000-0000-0000000000a2'::uuid)) AS x(role, user_id) ON x.role = r.name
WHERE r.church_id = '00000000-0000-0000-0000-00000000aaaa'
ON CONFLICT DO NOTHING;
UPDATE church_users SET is_active = true WHERE church_id = '00000000-0000-0000-0000-00000000aaaa'
   AND user_id IN ('00000000-0000-0000-0000-0000000000a1', '00000000-0000-0000-0000-0000000000a2');
SET ROLE tester;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
\set ON_ERROR_STOP 1
-- what setup_church gave: the pay account, three expense categories, seven pay items
SELECT (SELECT count(*) FROM ledger_accounts WHERE system_tag = 'payroll') AS pay_accounts,
       (SELECT count(*) FROM expense_categories WHERE payroll_use IS NOT NULL) AS pay_categories,
       (SELECT count(*) FROM payroll_items) AS pay_items;                                                     -- 1, 3, 7
-- a pension fund to pay, and a guard on 300,000 with transport and the pension fund's two shares
INSERT INTO payees (church_id, name, kind) VALUES (current_church_id(), 'Pension fund 46', 'organization') RETURNING id AS pension46 \gset
UPDATE payroll_items SET payee_id = :'pension46' WHERE name LIKE 'Pension fund%';
INSERT INTO payroll_workers (church_id, name, job_title, basic_pay, fund_id, start_date)
SELECT current_church_id(), 'Juma Mlinzi', 'Guard', 300000, id, '2026-01-01' FROM funds WHERE code = 'LOCAL' RETURNING id AS guard46 \gset
INSERT INTO payroll_worker_items (church_id, worker_id, item_id, value)
SELECT current_church_id(), :'guard46', id, CASE WHEN name = 'Transport allowance' THEN 50000 END
FROM payroll_items WHERE name IN ('Transport allowance', 'Pension fund, worker''s share', 'Pension fund, church''s share');
SELECT p ->> 'gross' AS gross, p ->> 'deductions' AS deductions, p ->> 'employer' AS employer, p ->> 'net' AS net
FROM payroll_worker_pay(:'guard46') p;                                                    -- 350000.00, 35000.00, 35000.00, 315000.00
\set ON_ERROR_STOP 0
INSERT INTO payroll_workers (church_id, name, basic_pay, fund_id)
SELECT current_church_id(), 'Paid from tithe', 1000, id FROM funds WHERE code = 'TITHE';                      -- conference money: must ERROR
\set ON_ERROR_STOP 1
-- the month's run: prepared, PAYE typed for this month, sent
SELECT prepare_payroll_run(date_trunc('month', church_today())::date) AS run46 \gset
SELECT id AS line46 FROM payroll_run_lines WHERE run_id = :'run46' \gset
SELECT set_payroll_line(:'line46', 300000,
       (SELECT jsonb_agg(jsonb_build_object('item_id', i.item_id, 'amount', i.amount)) FROM payroll_run_line_items i WHERE i.line_id = :'line46')
       || jsonb_build_array(jsonb_build_object('item_id', (SELECT id FROM payroll_items WHERE name = 'Advance repaid'), 'amount', 15000)));
SELECT gross, deductions, employer, net FROM payroll_run_lines WHERE id = :'line46';      -- 350000.00, 50000.00, 35000.00, 300000.00
\set ON_ERROR_STOP 0
UPDATE payroll_run_lines SET net = 1 WHERE id = :'line46';                                                    -- by hand: must ERROR
SELECT prepare_payroll_run(date_trunc('month', church_today())::date);                                        -- a month has one: must ERROR
SELECT approve_payroll_run(:'run46');                                                                         -- not sent yet: must ERROR
\set ON_ERROR_STOP 1
SELECT submit_payroll_run(:'run46');
\set ON_ERROR_STOP 0
SELECT approve_payroll_run(:'run46');                                                                         -- by who sent it: must ERROR
SELECT set_payroll_line(:'line46', 1, '[]');                                                                  -- no longer a draft: must ERROR
\set ON_ERROR_STOP 1
-- the Elder approves: net pay 300,000 and 70,000 for the pension fund; the advance repaid stays with the church
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a2';
SELECT approve_payroll_run(:'run46', 'Board minute 46') AS requests_made;                                     -- 2
SELECT q ->> 'payee' AS payee, q ->> 'total' AS total, q ->> 'status' AS status
FROM jsonb_array_elements(payroll_run_sheet(:'run46') -> 'requests') q ORDER BY 2;
SELECT state, workers, gross, net, cost, requests, requested, paid FROM v_payroll_runs WHERE id = :'run46';   -- approved, 1, 350000, 300000, 385000, 2, 370000, 0
SELECT count(*) AS requests_asked_by_the_treasurer FROM expense_requests
 WHERE payroll_run_id = :'run46' AND requested_by = '00000000-0000-0000-0000-0000000000a1'
   AND decided_by = '00000000-0000-0000-0000-0000000000a2' AND status = 'approved';                           -- 2
\set ON_ERROR_STOP 0
SELECT cancel_expense_request(id, 'by hand') FROM expense_requests WHERE payroll_run_id = :'run46' LIMIT 1;   -- follows its run: must ERROR
DELETE FROM payroll_workers WHERE id = :'guard46';                                                            -- has been in a run: must ERROR
\set ON_ERROR_STOP 1
SELECT jsonb_array_length(s -> 'months') AS months, s -> 'workers' -> 0 ->> 'net' AS net
FROM payroll_summary(church_today(), church_today()) s;                                                       -- 1, 300000.00
-- cancelled with a reason while nothing is paid: its requests go with it
SELECT cancel_payroll_run(:'run46', 'Smoke test over');
SELECT status, (SELECT count(*) FROM expense_requests WHERE payroll_run_id = :'run46' AND status = 'cancelled') AS requests_cancelled
FROM payroll_runs WHERE id = :'run46';                                                                        -- cancelled, 2
-- pay is private: a teller reads no worker and no run, and prepares nothing
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT (SELECT count(*) FROM payroll_workers) AS workers_a_teller_reads, (SELECT count(*) FROM payroll_runs) AS runs_a_teller_reads,
       (SELECT count(*) FROM payroll_run_lines) AS lines_a_teller_reads;                                      -- 0, 0, 0
\set ON_ERROR_STOP 0
SELECT payroll_run_sheet(:'run46');                                                                           -- must ERROR
SELECT prepare_payroll_run(church_today());                                                                   -- must ERROR
\set ON_ERROR_STOP 1
RESET ROLE;
\echo '=== part 47: the giving setup: the Administrator changes it, shares are dated, the step is the only way'
INSERT INTO church_user_roles (church_id, user_id, role_id)
SELECT r.church_id, '00000000-0000-0000-0000-0000000000a3'::uuid, r.id FROM roles r
WHERE r.church_id = '00000000-0000-0000-0000-00000000aaaa' AND r.name = 'Administrator'
ON CONFLICT DO NOTHING;
UPDATE church_users SET is_active = true WHERE church_id = '00000000-0000-0000-0000-00000000aaaa'
   AND user_id = '00000000-0000-0000-0000-0000000000a3';
SET ROLE tester;
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
\set ON_ERROR_STOP 1
-- the Administrator holds it in every church; the Treasurer role does not
SELECT has_permission('giving.setup') AS administrator_may,
       (SELECT count(*) FROM role_permissions p JOIN roles r ON r.id = p.role_id
         WHERE p.permission_code = 'giving.setup' AND r.name <> 'Administrator') AS other_roles;              -- t, 0
-- a fund of the church's own (its code goes to capitals) and a giving that all goes to it
INSERT INTO funds (church_id, code, name, fund_class, default_account_id)
SELECT current_church_id(), 'youth47', 'Youth camp', 'local_restricted', id FROM ledger_accounts WHERE system_tag = 'income_departments';
SELECT id AS fund47 FROM funds WHERE code = 'YOUTH47' \gset
SELECT id AS local47 FROM funds WHERE code = 'LOCAL' \gset
SELECT add_giving_category('{"code": "youth47", "name": "Youth camp offering", "kind": "offering"}', :'fund47') AS giving47 \gset
-- never receipted: the shares are replaced from the start; then new shares from a day to come
SELECT set_giving_split(:'giving47', jsonb_build_array(jsonb_build_object('fund_id', :'fund47', 'percentage', 60),
                                                       jsonb_build_object('fund_id', :'local47', 'percentage', 40))) AS from_the_start;   -- 2000-01-01
SELECT set_giving_split(:'giving47', jsonb_build_array(jsonb_build_object('fund_id', :'fund47', 'percentage', 50),
                                                       jsonb_build_object('fund_id', :'local47', 'percentage', 50)),
                        church_today() + 30) = church_today() + 30 AS starts_in_30_days;                      -- t
SELECT count(*) AS share_rows, count(*) FILTER (WHERE effective_to = church_today() + 29) AS ended_the_day_before,
       count(*) FILTER (WHERE effective_from = church_today() + 30 AND effective_to IS NULL) AS to_come
FROM giving_category_allocations WHERE category_id = :'giving47';                                             -- 4, 2, 2
\set ON_ERROR_STOP 0
SELECT set_giving_split(:'giving47', jsonb_build_array(jsonb_build_object('fund_id', :'fund47', 'percentage', 90)));    -- must ERROR: 90 percent
SELECT set_giving_split(:'giving47', jsonb_build_array(jsonb_build_object('fund_id', :'fund47', 'percentage', 50),
                                                       jsonb_build_object('fund_id', :'fund47', 'percentage', 50)));    -- must ERROR: named twice
UPDATE giving_category_allocations SET percentage = 10 WHERE category_id = :'giving47';                       -- must ERROR: by its step only
UPDATE giving_categories SET code = 'OTHER47' WHERE id = :'giving47';                                         -- must ERROR: keeps its code
UPDATE funds SET fund_class = 'conference' WHERE id = :'fund47';                                              -- must ERROR: keeps its kind
UPDATE funds SET is_active = false WHERE id = :'fund47';                                                      -- must ERROR: a giving shares to it
DELETE FROM funds WHERE id = :'fund47';                                                                       -- must ERROR: not deleted
-- a teller changes none of it
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
UPDATE funds SET name = 'Mine' WHERE id = :'fund47';                                                          -- must ERROR
UPDATE giving_categories SET name = 'Mine' WHERE id = :'giving47';                                            -- must ERROR
SELECT set_giving_split(:'giving47', jsonb_build_array(jsonb_build_object('fund_id', :'fund47', 'percentage', 100)));   -- must ERROR
\set ON_ERROR_STOP 1
SELECT count(*) AS still_four FROM giving_category_allocations WHERE category_id = :'giving47';               -- 4
RESET ROLE;
\echo '=== part 48: the chart of accounts is the Administrator''s; the Treasurer may look at the giving setup'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
\set ON_ERROR_STOP 1
SELECT has_permission('accounts.manage') AS administrator_keeps_accounts,
       (SELECT string_agg(DISTINCT r.name, ', ' ORDER BY r.name) FROM role_permissions p JOIN roles r ON r.id = p.role_id
         WHERE p.permission_code = 'giving.view') AS who_looks_at_the_giving_setup;                           -- t, Auditor, Treasurer
INSERT INTO ledger_accounts (church_id, code, name, account_type, parent_id)
SELECT current_church_id(), 'y4600', 'Youth camp income', 'income', id FROM ledger_accounts WHERE code = '4000';
SELECT id AS account48 FROM ledger_accounts WHERE code = 'Y4600' \gset
UPDATE funds SET default_account_id = :'account48' WHERE id = :'fund47';
\set ON_ERROR_STOP 0
UPDATE ledger_accounts SET is_active = false WHERE id = :'account48';                                         -- must ERROR: the usual account of a fund
UPDATE ledger_accounts SET account_type = 'expense' WHERE id = :'account48';                                  -- must ERROR: keeps its type
UPDATE ledger_accounts SET is_active = false WHERE system_tag = 'cash';                                       -- must ERROR: the system's own
UPDATE ledger_accounts SET code = '1101' WHERE system_tag = 'cash';                                           -- must ERROR: entries recorded on it
UPDATE ledger_accounts SET is_active = false WHERE code = '4000';                                             -- must ERROR: accounts in use under the heading
INSERT INTO ledger_accounts (church_id, code, name, account_type) VALUES (current_church_id(), 'Y4600', 'Again', 'income');   -- must ERROR: the code is taken
DELETE FROM ledger_accounts WHERE id = :'account48';                                                          -- must ERROR: not deleted
-- the Treasurer reads the giving setup and the chart, and changes neither
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
UPDATE ledger_accounts SET name = 'Mine' WHERE id = :'account48';                                             -- must ERROR
UPDATE funds SET name = 'Mine' WHERE id = :'fund47';                                                          -- must ERROR
\set ON_ERROR_STOP 1
SELECT has_permission('giving.view') AS treasurer_looks, has_permission('giving.setup') AS treasurer_changes,
       (SELECT name FROM ledger_accounts WHERE id = :'account48') AS still_named;                             -- t, f, Youth camp income
RESET ROLE;
\echo '=== part 49: the collection batch is chosen by the reporting Sabbath and the drawer'
-- (Teller Two has closed this week's Sabbath above, so their reporting Sabbath is the one after: part 61)
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
BEGIN;
SELECT batch_id IS NULL AS not_open_yet, label AS name49, report_date = receipt_report_date(current_church_id(), church_today()) AS coming_sabbath
FROM automatic_batch('00000000-0000-0000-0000-0000000000d5', 'cash');                                         -- t, SAB-<date> <drawer>, t
SELECT open_automatic_batch('00000000-0000-0000-0000-0000000000d5', 'cash') AS batch49 \gset
SELECT open_automatic_batch('00000000-0000-0000-0000-0000000000d5', 'cash') = :'batch49' AS same_batch_again; -- t
SELECT close_collection_batch(:'batch49', 0, '00000000-0000-0000-0000-0000000000a1');
SELECT batch_id IS NULL AS a_new_one, label LIKE 'SAB-% (2)' AS numbered_two
FROM automatic_batch('00000000-0000-0000-0000-0000000000d5', 'cash');                                         -- t, t
ROLLBACK;
RESET ROLE;
\echo '=== part 50: a church that starts with no balances'
SET ROLE tester;
SET app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
BEGIN;
SELECT reopen_opening_balances('Starts with nothing');
\set ON_ERROR_STOP 0
SAVEPOINT s50;
SELECT sign_off_nil_opening_balances(church_today());                                                         -- figures are typed: must ERROR
ROLLBACK TO s50;
\set ON_ERROR_STOP 1
SELECT save_opening_balances(church_today(), '[]') IS NOT NULL AS cleared;
SELECT count(*) AS entries50 FROM journal_entries \gset
\set ON_ERROR_STOP 0
SET app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT sign_off_nil_opening_balances(church_today());                                                         -- a teller: must ERROR
ROLLBACK TO s50;
\set ON_ERROR_STOP 1
SELECT save_opening_balances(church_today(), '[]') IS NOT NULL AS cleared;
SELECT sign_off_nil_opening_balances(church_today(), 'A new church');
SELECT status, nil_balances, lines_count, entry_number IS NULL AS no_entry FROM v_opening_balances;           -- signed_off, t, 0, t
SELECT count(*) = :entries50 AS nothing_posted FROM journal_entries;                                          -- t
SELECT go_live_status() -> 'opening_balances' ->> 'status' AS opening;                                        -- signed_off
SELECT reopen_opening_balances('There was cash after all');
SELECT status, nil_balances FROM v_opening_balances;                                                          -- draft, f
SELECT count(*) = :entries50 AS nothing_reversed FROM journal_entries;                                        -- t
ROLLBACK;
RESET ROLE;
\echo '=== part 52: receipt messages by SMS switched on or off for many people at once'
BEGIN;
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a4';
SELECT church_has_service('00000000-0000-0000-0000-00000000aaaa', 'sms') AS sms_today;
INSERT INTO people (id, church_id, first_name, last_name, phone_mobile) VALUES
 ('00000000-0000-0000-0000-000000005201', '00000000-0000-0000-0000-00000000aaaa', 'Many', 'One',   '0755520001'),
 ('00000000-0000-0000-0000-000000005202', '00000000-0000-0000-0000-00000000aaaa', 'Many', 'Two',   '+255755520001'),
 ('00000000-0000-0000-0000-000000005203', '00000000-0000-0000-0000-00000000aaaa', 'Many', 'Three', '0755520003'),
 ('00000000-0000-0000-0000-000000005204', '00000000-0000-0000-0000-00000000aaaa', 'Many', 'Nophone', NULL),
 ('00000000-0000-0000-0000-000000005205', '00000000-0000-0000-0000-00000000aaaa', 'Many', 'Badphone', '12345'),
 ('00000000-0000-0000-0000-000000005206', '00000000-0000-0000-0000-00000000aaaa', 'Many', 'Nosms', '0755520006'),
 ('00000000-0000-0000-0000-000000005207', '00000000-0000-0000-0000-00000000aaaa', 'Many', 'Off',   '0755520007');
INSERT INTO contact_points (church_id, person_id, channel, address, opted_out_at)
VALUES ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-000000005206', 'sms', '+255755520006', now());
INSERT INTO notification_preferences (church_id, person_id, event_type, channel, enabled)
VALUES ('00000000-0000-0000-0000-00000000aaaa', '00000000-0000-0000-0000-000000005207', 'receipt_issued', 'sms', false);
INSERT INTO groups (id, church_id, group_type_id, name)
SELECT '00000000-0000-0000-0000-000000005210', church_id, id, 'Part 52 group' FROM group_types
 WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND name = 'Department';
INSERT INTO group_memberships (church_id, group_id, person_id, role_id)
SELECT p.church_id, '00000000-0000-0000-0000-000000005210', p.id,
       (SELECT id FROM group_roles WHERE church_id = p.church_id AND name = 'Member')
FROM people p WHERE p.first_name = 'Many' AND p.church_id = '00000000-0000-0000-0000-00000000aaaa';
SET LOCAL ROLE tester;
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT * FROM receipt_sms_preview(true, 'groups', ARRAY['00000000-0000-0000-0000-000000005210']::uuid[]);     -- 7 chosen, 3 change, 0, 1, 1, 1, 1 switched off, 2 share a phone
SELECT set_receipt_sms_for_many(true, 'groups', ARRAY['00000000-0000-0000-0000-000000005210']::uuid[]) AS switched_on;   -- 3
SELECT set_receipt_sms_for_many(true, 'groups', ARRAY['00000000-0000-0000-0000-000000005210']::uuid[], true) AS one_more; -- 1: switched off before, now asked for
SELECT count(*) AS rows_on FROM notification_preferences np JOIN people p ON p.id = np.person_id
 WHERE p.first_name = 'Many' AND np.channel = 'sms' AND np.enabled;                                           -- 8: issued and voided for each of 4
SELECT set_receipt_sms_for_many(false, 'groups', ARRAY['00000000-0000-0000-0000-000000005210']::uuid[]) AS switched_off;  -- 4
SAVEPOINT s52;
\set ON_ERROR_STOP 0
SELECT set_receipt_sms_for_many(true, 'groups');                                                              -- no group: must ERROR
ROLLBACK TO s52;
SELECT set_receipt_sms_for_many(true, 'nobody');                                                              -- unknown choice: must ERROR
ROLLBACK TO s52;
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT set_receipt_sms_for_many(true, 'everyone');                                                            -- a teller: must ERROR
ROLLBACK TO s52;
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT * FROM receipt_sms_preview(true, 'everyone');                                                          -- a teller: must ERROR
ROLLBACK TO s52;
\set ON_ERROR_STOP 1
ROLLBACK;
RESET ROLE;
\echo '=== part 53: the teller does not open the members, and still finds and adds a giver'
BEGIN;
SELECT count(*) AS tellers_with_members FROM role_permissions rp JOIN roles r ON r.id = rp.role_id AND r.church_id = rp.church_id
 WHERE r.is_system AND r.name = 'Receiver / Teller' AND rp.permission_code = 'members.view';                       -- 0
SET LOCAL ROLE tester;
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT has_permission('members.view') AS opens_members, has_permission('receipts.create') AS issues_receipts;   -- f, t
SELECT add_giver('Part', 'Fiftythree', '+255755530001') IS NOT NULL AS added;                                  -- t
SELECT count(*) AS found FROM search_people('fiftythree', 8);                                                  -- 1
ROLLBACK;
RESET ROLE;
\echo '=== part 54: only cash goes into a cash drawer'
BEGIN;
SET LOCAL ROLE tester;
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT may_receive_into('00000000-0000-0000-0000-0000000000d5', 'cash') IS NULL AS cash_in_own_drawer,
       may_receive_into('00000000-0000-0000-0000-0000000000d5', 'mobile_money') AS mobile_money_in_it,
       may_receive_into('00000000-0000-0000-0000-0000000000d5', 'bank_transfer') IS NOT NULL AS nor_a_transfer,
       may_receive_into('00000000-0000-0000-0000-0000000000d6', 'mobile_money') IS NULL AS into_the_till;      -- t, Only cash ..., t, t
SELECT open_automatic_batch('00000000-0000-0000-0000-0000000000d6', 'mobile_money') IS NULL AS no_drawer_batch; -- t
SAVEPOINT s54;
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, money_account_id, payer_type, payer_name, total_amount, payment_method, payment_reference)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d5', 'anonymous', 'Plate', 100, 'mobile_money', 'P54-1');   -- must ERROR
ROLLBACK TO s54;
\set ON_ERROR_STOP 1
ROLLBACK;
RESET ROLE;
\echo '=== part 55: the list of receipt messages, and sending one church''s waiting messages'
BEGIN;
UPDATE notification_outbox SET status = 'cancelled', cancelled_reason = 'set aside for this test' WHERE status IN ('held', 'queued', 'failed', 'sending');
SELECT id AS out55 FROM notification_outbox WHERE church_id = '00000000-0000-0000-0000-00000000aaaa' AND receipt_id IS NOT NULL AND channel = 'sms' ORDER BY created_at LIMIT 1 \gset
UPDATE notification_outbox SET status = 'failed', attempts = 2, next_attempt_at = now() + interval '1 hour', delivery_status = NULL, cancelled_reason = NULL WHERE id = :'out55';
SET LOCAL ROLE tester;
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a1';
SELECT state, receipt_number IS NOT NULL AS has_receipt, attempts FROM v_receipt_messages WHERE id = :'out55';   -- waiting, t, 2
SELECT count(*) = 1 AND bool_and(x = :'out55') AS only_that_one FROM messages_to_send_now() x;                 -- t
SAVEPOINT s55;
\set ON_ERROR_STOP 0
SELECT count(*) FROM claim_notification(:'out55');                                                            -- not for the staff login: must ERROR
ROLLBACK TO s55;
\set ON_ERROR_STOP 1
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000bbbb';
SELECT count(*) AS other_church_sees FROM v_receipt_messages WHERE id = :'out55';                             -- 0
SET LOCAL ROLE worker;
SELECT status, attempts FROM claim_notification(:'out55');                                                    -- sending, 3: before its next turn
SELECT count(*) AS not_twice FROM claim_notification(:'out55');                                               -- 0
SELECT mark_notification(:'out55', false, 'eski', NULL, 'Eski 500: no reason given');
SELECT count(*) AS again FROM claim_notification(:'out55');                                                   -- 1 (4th try)
SELECT mark_notification(:'out55', false, 'eski', NULL, 'Eski 500: no reason given');
SELECT count(*) AS last_try FROM claim_notification(:'out55');                                                -- 1 (5th try)
SELECT mark_notification(:'out55', false, 'eski', NULL, 'Eski 500: no reason given');
SELECT count(*) AS given_up FROM claim_notification(:'out55');                                                -- 0
SET LOCAL ROLE tester;
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SELECT state, last_error FROM v_receipt_messages WHERE id = :'out55';                                         -- failed, Eski 500 ...
ROLLBACK;
RESET ROLE;
\echo '=== part 56: mobile money into a mobile money account, a bank payment into a bank account'
BEGIN;
SET LOCAL ROLE tester;
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a5';
SELECT may_receive_into('00000000-0000-0000-0000-0000000000d6', 'mobile_money') IS NULL AS mobile_money_into_the_till,
       may_receive_into('00000000-0000-0000-0000-0000000000d3', 'mobile_money') AS mobile_money_into_the_bank,
       may_receive_into('00000000-0000-0000-0000-0000000000d3', 'bank_transfer') IS NULL AS a_transfer_into_the_bank,
       may_receive_into('00000000-0000-0000-0000-0000000000d3', 'cheque') IS NULL AS a_cheque_too,
       may_receive_into('00000000-0000-0000-0000-0000000000d6', 'bank_transfer') AS a_transfer_into_the_till;   -- t, A gift paid by mobile money ..., t, t, A gift paid through the bank ...
SAVEPOINT s56;
\set ON_ERROR_STOP 0
INSERT INTO receipts (church_id, money_account_id, payer_type, payer_name, total_amount, payment_method, payment_reference)
VALUES (current_church_id(), '00000000-0000-0000-0000-0000000000d3', 'anonymous', 'Plate', 100, 'mobile_money', 'P56-1');   -- must ERROR
ROLLBACK TO s56;
\set ON_ERROR_STOP 1
ROLLBACK;
RESET ROLE;
\echo '=== part 58: the teller''s own daily collection'
BEGIN;
SET LOCAL ROLE tester;
SET LOCAL app.current_church_id = '00000000-0000-0000-0000-00000000aaaa';
DO $$
DECLARE
    u record;
    v_lines numeric;
    v_receipts numeric;
    v_checked int := 0;
BEGIN
    -- everyone who ever issued a receipt gets exactly their own, by the date received
    FOR u IN SELECT DISTINCT issued_by FROM receipts WHERE church_id = current_church_id() AND issued_by IS NOT NULL LOOP
        PERFORM set_config('app.current_user_id', u.issued_by::text, true);
        CONTINUE WHEN NOT has_permission('receipts.create');
        SELECT coalesce(sum(amount), 0) INTO v_lines FROM teller_collection_lines('2026-06-01', '2027-05-31');
        SELECT coalesce(sum(total_amount), 0) INTO v_receipts FROM receipts
         WHERE church_id = current_church_id() AND issued_by = u.issued_by AND status <> 'draft'
           AND receipt_date BETWEEN '2026-06-01' AND '2027-05-31';
        IF v_lines <> v_receipts THEN
            RAISE EXCEPTION 'part 58: the daily collection of % is %, the receipts are %', u.issued_by, v_lines, v_receipts;
        END IF;
        v_checked := v_checked + 1;
    END LOOP;
    IF v_checked = 0 THEN RAISE EXCEPTION 'part 58: no teller to check'; END IF;
END $$;
SET LOCAL app.current_user_id = '00000000-0000-0000-0000-0000000000a3';
SAVEPOINT s58;
\set ON_ERROR_STOP 0
SELECT count(*) FROM teller_collection_lines('2026-12-01', '2026-12-31');                                     -- the Administrator issues no receipts: must ERROR
ROLLBACK TO s58;
\set ON_ERROR_STOP 1
ROLLBACK;
RESET ROLE;

\echo '=== parts 59-60: every money approval is the Treasurer''s alone, in a church that keeps the defaults'
DO $$
DECLARE v_church uuid := '00000000-0000-0000-0000-00000000bbbb'; v text;
BEGIN
    -- only the Treasurer holds the four approvals
    SELECT string_agg(DISTINCT r.name, ', ' ORDER BY r.name) INTO v
      FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
     WHERE rp.church_id = v_church
       AND rp.permission_code IN ('receipts.void.approve', 'payments.approve', 'transfers.approve', 'funds.transfer.approve');
    IF v IS DISTINCT FROM 'Treasurer' THEN RAISE EXCEPTION 'parts 59-60: money is approved by %', v; END IF;

    -- the Assistant Treasurer: no approval of money, no members, assets, budgets or chart; prepares the remittance.
    -- The one thing they approve is a teller's Sabbath close (part 61), which moves no money.
    SELECT string_agg(rp.permission_code, ', ' ORDER BY rp.permission_code) INTO v
      FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
     WHERE rp.church_id = v_church AND r.name = 'Assistant Treasurer'
       AND (rp.permission_code LIKE '%approve' OR rp.permission_code IN ('members.view', 'assets.view', 'budgets.view', 'accounts.view'));
    IF v IS DISTINCT FROM 'teller_closes.approve' THEN RAISE EXCEPTION 'parts 59 and 61: the Assistant Treasurer holds %', v; END IF;
    IF NOT EXISTS (SELECT 1 FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
                    WHERE rp.church_id = v_church AND r.name = 'Assistant Treasurer' AND rp.permission_code = 'remittances.manage') THEN
        RAISE EXCEPTION 'part 60: the Assistant Treasurer cannot prepare a remittance, so nobody could approve one';
    END IF;

    -- the Elder keeps what moves no money; those who read the books read budgets and the chart
    SELECT string_agg(rp.permission_code, ', ' ORDER BY rp.permission_code) INTO v
      FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
     WHERE rp.church_id = v_church AND r.name = 'Pastor / Elder' AND rp.permission_code LIKE '%approve';
    IF v IS DISTINCT FROM 'budgets.approve, expenses.approve, payroll.approve' THEN RAISE EXCEPTION 'part 60: the Elder approves %', v; END IF;
    SELECT string_agg(r.name, ', ' ORDER BY r.name) INTO v
      FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
     WHERE rp.church_id = v_church AND rp.permission_code = 'budgets.view';
    IF v IS DISTINCT FROM 'Administrator, Auditor, Pastor / Elder, Treasurer' THEN RAISE EXCEPTION 'part 59: budgets are read by %', v; END IF;
END $$;
\echo '=== smoke test finished'
