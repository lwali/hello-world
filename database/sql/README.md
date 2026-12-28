# SDA Church Treasury — database

PostgreSQL 14+ (tested on 16). Multi-tenant: each church is a tenant and manages its own affairs.

Extensions used (all standard contrib, available on RDS, Azure, Cloud SQL and Supabase): `pgcrypto`, `citext`, `pg_trgm`, `btree_gin`.

| File | What it adds |
|---|---|
| `001_members_families_groups.sql` | Churches (tenants), people, membership history and transfers, family tree, households, groups, type-ahead people search |
| `002_organizations_users_access.sql` | Conference hierarchy, users, roles and permissions, church settings, contact points, document numbering, audit log |
| `003_ledger_funds_money_accounts.sql` | Fiscal years and periods, chart of accounts, funds, money accounts (cash drawers, safes, banks, mobile money), double-entry journal, the Sabbath report date on every journal entry |
| `004_giving_receipts_pledges.sql` | Giving categories and split rules, collection batches, receipts, voids, pledges, closing each Sabbath's report |
| `005_expenses_payments_budgets_assets.sql` | Payees, expense requests, payment vouchers, remittances to the conference, transfers between money accounts, budgets, fixed assets, bank reconciliation |
| `006_notifications.sql` | SMS / email / WhatsApp notifications, including telling a parent or guardian when a child gives |
| `007_subscriptions.sql` | Services the platform sells (the platform itself, SMS, WhatsApp, more later), optional plans and prices, which church is subscribed to what, for what period and in what status, and each church's SMS credit |
| `008_teller_desk_printing_reconciliation.sql` | The teller's statement with a running balance and closing position, bulk printing of paper receipts, and matching non-cash receipts to bank and mobile money statements by reference |
| `009_member_access_collections.sql` | Getting ready for the member app (PWA / mobile): member logins tied to a person's own record, a separate `member_app` database role that sees only that member's own data, and collections a member starts that stay pending until a teller verifies them |
| `010_member_chat.sql` | Chat between members and the treasury office: one conversation per member, text plus photos or PDFs (stored outside the database), a shared office inbox, and receipts recorded from what a member sent |
| `011_member_self_signup.sql` | Members sign up in the app themselves: a code by SMS to the phone number the church has on file, automatic linking when exactly one person has that number, and the office completing the rest |
| `012_fund_transfers_floats_payment_lines.sql` | Moving money between funds (departments) with approval, payer floats and the return of what is unspent, voiding one line of a payment, a running statement for each fund, and the rule that no fund balance goes below zero |
| `013_member_statement.sql` | The individual (member) giving statement for any period: line by line with receipt numbers, totals per giving category and pledges; voided receipts left out. The member sees it in the app, and the treasury office prints it for any member |
| `014_member_pledges.sql` | Members make pledges in the member app; a member's pledge locks once the office confirms it or a payment is recorded against it |
| `015_process_flow_defects.sql` | The seven defects of the process flow review: reversing an entry only through its document, a permission check on every money step (in the tables' guards, so a direct write is checked too), finished records frozen, a reason and a record for a rejected void, the church's own date instead of the server's, member logins that stop when the person leaves, and a cash receipt held to its batch's drawer |
| `016_closes_in_order_cash_count_handover.sql` | Each close needs the one before (teller's day, then the Sabbath, then the month, with a reopen rule for the month), the cash count at the teller's day close, and a teller's own hand-over request |
| `017_two_person_voids_reversals.sql` | One rule for undoing money: a payment voucher, one payment line, a move between funds and a transfer between money accounts are undone by a request with a reason that a different person approves |
| `018_lapse_grace_finish_open_work.sql` | For 14 days after its platform subscription ends a church can still finish what is open (count a batch, close a teller's day, decide voids, close a Sabbath), and start nothing new |
| `019_pledge_open_period.sql` | A member's pledge is open for a period fixed when it is made (per campaign, or the church's setting, 7 days by default); after it the member cannot change or cancel it |
| `020_tellers_supervise_active_person_pledge_fulfilled.sql` | A separate permission to supervise tellers; one rule for an active person (`people.is_active`) used by search, logins and sign-up, with membership events setting the status; a pledge becomes fulfilled when it is paid in full |
| `021_fiscal_year_rollover_year_end_church_setup.sql` | The next fiscal year is created automatically; the year-end step (`close_fiscal_year`, `reopen_fiscal_year`); `onboard_church` and `church_setup_status`, so a new church can issue a receipt on day one |
| `022_expense_request_steps.sql` | Submit, approve, reject and cancel steps for expense requests; a voucher pays only an approved request and never more than it; voiding the payment sets the request back |
| `023_reconcile_deposits_payments_charges.sql` | Bank deposits and payments by bank or mobile money carry a reference and are matched to the statement like receipts; bank charges are recorded from the statement; a batch is marked deposited when its deposit is approved |
| `024_church_setup_users_members_steps.sql` | What the Phase 1 screens need: a permission check in the database on members, users, roles, settings and money accounts; guarded logins and invitation links; a church always keeps an Administrator; `save_church`, `save_organization` and `church_administrators` for the platform admin |
| `025_teller_adds_giver.sql` | A teller adds a new giver at the desk (`add_giver`); the person is a visitor marked `is_provisional` until the Clerk confirms them (`confirm_person`, `v_people_to_confirm`) |
| `026_administrator_no_posting_rights.sql` | The Administrator role keeps administration, people and reading, and loses every right that records, approves, moves or closes money; the Assistant Treasurer and the Pastor / Elder become the second person on approvals; a new church's first cash drawer waits for a teller |
| `027_collections_desk_checks.sql` | What the Phase 2 screens (the teller's desk to the Sabbath close) need: a receipt goes only into a money account its teller may receive into (`may_receive_into`), and pledge campaigns and pledges get a permission check (`pledges.manage`) |
| `028_bank_transfers_statement.sql` | What the Phase 3 screens (safe to bank and back) need: the Pastor / Elder role approves transfers; refusing a transfer needs a reason and refusing and withdrawing are recorded; a deposit goes to a bank account and a withdrawal comes from one; a reversed deposit frees its batches; the statement of each money account with its running balance, for those who may see the account |
| `029_user_language.sql` | The language each user works in (`users.language`, `set_my_language`, `my_language`), English and Swahili as the languages a church or a user can have, the built-in email wording in Swahili, and Swahili names for the standard giving and funds of a Swahili church |
| `030_paying_out_screens.sql` | What the paying-out screens need: asking for an expense in one step (`request_expense`), preparing a voucher for approved requests (`prepare_payment_voucher`), sending a voucher back, sending it again, discarding and paying it, preparing a remittance (`prepare_remittance`, `v_remittance_owed`), `v_payments`, and a permission on payees, expense categories and voucher lines |
| `031_opening_balances_month_close_reports.sql` | What going live and closing the month need: opening balances typed as one statement and signed off by the Treasurer (`save_opening_balances`, `sign_off_opening_balances`, `reopen_opening_balances`), the month close and year end as the screen shows them (`v_accounting_periods`, `accounting_period_open_work`, `v_fiscal_years`), the Treasurer report (`treasurer_report`), current balances (`current_balances`) and how ready a church is to start (`go_live_status`) |
| `032_payer_floats_fund_moves_screens.sql` | What the payer float and fund move screens need: a float goes from a safe or bank to a payer's drawer and is the church's own money only (`request_float`); a payment from a float takes the money of the fund it is charged to (`post_payment`); paying from a float in one step (`prepare_float_payment`, `float_uncommitted`); asking to move money between funds refuses at once what the approval would refuse; `v_payer_floats` with names, `v_fund_transfers`, and `v_payments` with the float |
| `033_bulk_sms_delivery_reports.sql` | An SMS to many people and whether a message reached the phone: `send_bulk_sms` sends one wording to the people of chosen groups and to a list of names and phones, each phone once, with `{{name}}` filled in; `bulk_sms_preview` says beforehand who gets it, who is left out and why, and the SMS units it needs; a message the church cannot afford is refused; `cancel_bulk_sms` stops what has not gone out; `claim_bulk_sms` / `mark_bulk_sms` for the sender; the new permission `sms.bulk`; delivery reports for receipt messages and bulk recipients (`claim_delivery_checks`, `mark_delivery`); `v_bulk_sms`, `sms_phone` |
| `034_statement_loading_matching.sql` | Loading a bank or mobile money statement and matching it: `load_statement` takes the lines the screen read from the file, refuses a statement of another account or one that does not add up, loads each line once and matches what it can; each load is in `statement_imports` and can be taken back (`remove_statement_load`); a statement line cannot be changed and needs `bank.reconcile` on the table itself; `match_statement_references` also matches a close reference (leading zeros, one written inside the other); `statement_line_candidates`, `match_statement_line`, `unmatch_statement_line`; setting lines aside and bringing them back; `statement_reconciliation` compares the bank with the books; `v_statement_lines`, `v_statement_imports`, `v_bank_records` |
| `035_statement_layouts.sql` | A statement from any bank: the user says which column of the file is which, and the church keeps that for the account in `statement_layouts` (`save_statement_layout`, `forget_statement_layout`); the lines go through `load_statement` with the format `mapped` |
| `036_reports_budgets.sql` | The reports and the budget screens: collections by Sabbath with voids on the Sabbath they are reported (`v_collection_moves`, `collection_summary`, `cash_collection_summary`, `collection_receipts`, `collection_lines`), the expenses and remittances of the Treasurer report (`treasurer_report_details`), `stewardship_report`, `department_totals`; a budget entered as one step and approved by someone else, with versions (`save_budget`, `approve_budget`, `copy_budget`, `delete_budget`, `v_budgets`) and budget against actual for any version (`budget_report`) |
| `037_monthly_budgets_conference_goals.sql` | A budget line month by month (`save_budget` takes `months`; where they are not given the year's figure is split into equal monthly portions: `v_budget_line_months`), `budget_report` month by month; the conference's goals for tithe and offerings kept beside the budget (`conference_goals`, `save_conference_goals`, `conference_goals_report`); a new church's language defaults to Swahili |
| `038_member_app_screens.sql` | What the member app's screens need: the churches that take sign-ups (`signup_churches`), a new password by a code on the phone (`request_member_password_reset`, `reset_member_password`; `member_signup_requests.purpose`), the frame of the app (`member_frame`), a member's own contact details (`update_my_contact`, church setting `member_portal.edit_contact`), the office's list of member logins (`v_member_logins`); `v_my_pledges` gains the campaign and its giving category, and `v_my_groups` is put right |
| `039_audit_log_screen.sql` | The audit log for the screen: reading `audit_log` now needs `audit.view` (the table's own policy asks for it), and `audit_trail(from, to [, table, user, action, row, search, before, limit])` lists who added, changed or deleted what, with only the fields a change changed and never a password or a secret; `audit_trail_tables`, `audit_trail_users` |
| `040_platform_billing.sql` | Platform billing: invoices to a church (`issue_invoice`, `cancel_invoice`; lines for a service period, SMS units or anything in words), what the church paid (`record_invoice_payment`, `reverse_invoice_payment`), a paid invoice renewing the subscription and adding the SMS units in the same step, the daily renewal run (`billing_issue_renewals`, `issue_renewal_invoices`, `church_subscriptions.auto_renew`), billing settings (`set_billing_settings`, `billing_details`), the church's own view with the new permission `billing.view` (`v_platform_invoices`, `v_platform_invoice_lines`, `v_platform_payments`, `billing_status`) |
| `041_whatsapp_messages.sql` | WhatsApp messages: the platform's wordings and where each stands with WhatsApp, a WhatsApp message written from the approved wording, how a person's receipt messages come (SMS, WhatsApp, email) set by the office or by the member, WhatsApp units as a balance of their own apart from SMS (topped up by hand or by an invoice line), and delivery reports the provider sends by itself |
| `042_member_transfers.sql` | A member transfers to another church on the platform: one church asks, the sending church grants the letter, the receiving church accepts; on acceptance the person's details, baptism dates, family links, household and member app login go to the receiving church, while receipts, statements and pledges stay with the sending church |
| `043_conference_reports.sql` | Conference-level reports across churches: `organization_users` names a login as a user of a conference or of a pastor's district (`add_organization_user`, `end_organization_user`, `set_church_district`, by a platform admin only); `my_organizations`, `conference_frame`; four reports that give totals per church and never a giver's name: `conference_giving_report`, `conference_remittance_report`, `conference_goals_by_church`, `conference_membership_report`; `church_conference_users` tells a church who at the conference reads its totals |
| `044_fixed_assets_screens.sql` | What the fixed assets screens need: `assets.view` beside `assets.manage`, both checked in the tables' guards and in the row-level security of `fixed_assets` and `asset_checks`; a tag number given by the database; quantity, how it came, condition; lost and disposed of with their rules; no delete after the day of entry; checks of the assets (`asset_checks`, added and never changed); `asset_register([as_of])` and `asset_register_totals([as_of])` with a straight-line book value; the usual categories for every church (`seed_asset_defaults`). The register posts nothing to the ledger |
| `045_campaign_reports.sql` | Campaign reporting, with no table changed and nothing posted: `campaign_gifts` (the receipt lines that count for a campaign), `campaigns_overview` (every campaign on one line) and `campaign_report` (one campaign: totals against the goal, month by month, pledge by pledge, giving without a pledge). `ledger.view` or `pledges.manage` reads them; names are given only with `receipts.view` or `pledges.manage` |
| `046_payroll.sql` | Payroll and church workers' allowances: `payroll_workers`, `payroll_items`, `payroll_worker_items`, the month's pay run (`payroll_runs`, `payroll_run_lines`, `payroll_run_line_items`) written only by its steps (`prepare_payroll_run`, `set_payroll_line`, `add_`/`remove_payroll_line`, `refresh_`, `submit_`, `return_`, `approve_`, `cancel_payroll_run`), approved by someone other than who prepared or sent it. Approving makes approved expense requests (`expense_requests.payroll_run_id`) that payment vouchers pay; the run posts nothing itself. Permissions `payroll.view`, `payroll.manage`, `payroll.approve`; the tables' row-level security hides pay from everyone else. `payroll_run_sheet`, `payroll_summary`, `seed_payroll_defaults` |
| `047_giving_setup.sql` | The giving setup of a church, changed by the church itself: permission `giving.setup` (administration: the Administrator), guards on `funds` and `giving_categories` (codes and a fund's kind never change, nothing is deleted, a fund in use or holding money is not put out of use), and `giving_category_allocations` written only by `set_giving_split` (dated: new shares never start on or before the day of the last receipt issued, the old ones are ended and kept). `add_giving_category`, `giving_split_earliest` |
| `048_chart_of_accounts_giving_view.sql` | The chart of accounts as the church's own setup: permission `accounts.manage` (administration: the Administrator) and a guard on `ledger_accounts` (an account keeps its type and whether it is a heading, a code changes only while nothing was recorded on it, the system's own accounts stay in use, nothing is deleted, an account with a balance or pointed at by a fund, a share, a money account or an expense category stays in use). Permission `giving.view` to look at the giving setup without changing it (Treasurer, Auditor) |
| `049_automatic_collection_batch.sql` | The collection batch chosen by itself: one open batch for each reporting Sabbath and drawer (`collection_batches.report_date`), named `SAB-2026-12-19 Cash drawer 1` (then `(2)`, `(3)` once the earlier ones are counted). `automatic_batch` says which batch a receipt would go into, `open_automatic_batch` opens it if needed in the receipt's own transaction. A batch opened by hand is still possible and never picked by these steps |
| `050_opening_balances_nil.sql` | A church that starts with no balances: `sign_off_nil_opening_balances(date, notes)` signs the opening balances off with `nil_balances` set and posts nothing; refused while figures are typed, and undone by `reopen_opening_balances` |
| `051_receipt_line_shares.sql` | `v_receipt_line_shares`: each share of each line of an issued receipt (giving, percentage, fund, amount), worked out as `post_receipt` posts it, so the paper receipt shows a split offering share by share |
| `052_receipt_sms_for_many.sql` | Receipt messages by SMS switched on or off for many people at once: `set_receipt_sms_for_many(on, who, groups, include_switched_off)` for everyone, the members or some groups; `receipt_sms_preview` says beforehand how many change, who stays as they are and why, and how many share a phone with someone else. Someone for whom it was switched off before stays off unless asked for; WhatsApp and email choices are not touched |
| `053_teller_without_members.sql` | The role Receiver / Teller loses `members.view`, in new churches and in those that exist: people, households, groups and membership transfers are no longer the teller's to open. Finding a giver (`search_people`) and adding one (`add_giver`) never asked for it. A church gives it back to the role under Users and roles |
| `054_non_cash_receipts_out_of_the_drawer.sql` | Only cash goes into a cash drawer, safe or petty cash box: `may_receive_into` refuses any other payment method there, so a mobile money, bank, cheque or card receipt goes into a bank or mobile money account. Such a receipt joins no automatic batch (`automatic_batch` answers for cash only). Receipts already issued are not touched |
| `055_receipt_messages_screen.sql` | The list of receipt messages, for answering a giver who says no SMS came: `v_receipt_messages` gives each message one clear state (held, waiting, sending, sent, delivered, not delivered, failed, cancelled); `messages_to_send_now()` names a church's waiting messages and `claim_notification(id)` lets the sender's login take one at once, so the screen can send them when the message sender is not running |
| `056_received_into_matches_paid_by.sql` | The account follows how the gift was paid: `may_receive_into` lets a mobile money receipt into a mobile money account only, and a bank transfer, deposit or cheque into a bank account only. Card and other ways keep either. Receipts already issued are not touched |
| `057_no_receipt_dated_into_a_closed_day.sql` | The date received cannot go back into what is closed: `receipt_date_refusal` and the receipts guard refuse a receipt dated on or before the last closed Sabbath, or on an earlier day the person recording it has already closed. Today stays open after a close. `earliest_receipt_date` gives the screens the first day allowed. Receipts already issued are not touched |
| `058_teller_daily_collection.sql` | The teller's own daily collection: `teller_collection_lines(from, to)` gives one line per receipt line of the receipts the person asking issued themselves, by the date received, for `receipts.create`. Nothing of another teller's work, no fund and no balance; the collection reports of part 36 stay with those who read the books |
| `059_assistant_treasurer_below_the_treasurer.sql` | The Assistant Treasurer is below the Treasurer: the role loses every approval (`receipts.void.approve`, `payments.approve`, `transfers.approve`, `funds.transfer.approve`), the members (`members.view`) and the fixed assets (`assets.view`), in new churches and in those that exist. Reading the budgets and the chart of accounts gets permissions of its own, `budgets.view` and `accounts.view`, held by every role that reads the books except the Assistant Treasurer, who keeps the reports and the fund balances |
| `060_elder_approves_no_money.sql` | Every money approval is the Treasurer's alone: the Pastor / Elder role loses `receipts.void.approve`, `payments.approve`, `transfers.approve` and `funds.transfer.approve`, in new churches and in those that exist, and keeps `expenses.approve`, `budgets.approve` and `payroll.approve`. The Assistant Treasurer gains `remittances.manage`, so a remittance is prepared by one person and approved by the Treasurer |
| `061_teller_sabbath_close.sql` | The teller closes a Sabbath, not a day: one close a week for whoever collects. `close_teller_sabbath` starts it (cash count, hand-over, every receipt of theirs not in a close yet) and it waits; `approve_teller_close` / `reject_teller_close` are for `teller_closes.approve` (Treasurer, Assistant Treasurer), never the teller or whoever started it. The receipts guard refuses a new receipt while a person's close waits and once a Sabbath has passed (midnight, the church's time) with receipts of theirs in no close (`teller_block_reason`). What is recorded after a close is reported on the following Sabbath (`receipt_report_date`). Held messages go out at the approval. `teller_closure_receipts` keeps the receipts of each close. `close_teller_day` and `teller_closing_position` are dropped; `teller_sabbath_position` and `teller_sabbath_totals` are the closing screen. See *The teller's Sabbath close*. |
| `tests/smoke_test.sql` | End-to-end test: two churches, people search, receipts, voids, deposit, remittance, expense, budget, notifications held until the teller's Sabbath close is approved (part 61: started, sent back, approved by a second person, no recording while it waits or after a Sabbath that passed without one), subscriptions and the SMS rule, SMS credit, teller position, bulk printing, reconciliation by reference, member logins, member collections, the members' chat and self sign-up, Sabbath report dates and closing a Sabbath, fund transfers, payer floats, voiding one payment line, the fund statement, no negative fund balances, the member statement, member pledges and their lock, the process flow defects and decisions of parts 15 to 18 (permissions on every money step, closes in order, the cash count, the teller's hand-over, two-person voids and reversals, the grace after a lapse), the review's other recommendations of parts 20 to 23 (supervising tellers, the active person rule, fulfilled pledges, the fiscal year roll-over and year end, church setup, expense request steps, reconciliation of deposits, payments and charges), where a receipt's money may go and who may record pledges (part 27), deposits and withdrawals with a second person, refusals on record, a reversed deposit and account statements (part 28), each user's language and the Swahili names of a Swahili church (part 29), asking for an expense, preparing, sending back and paying a voucher, the remittance and who may keep payees and expense categories (part 30), opening balances typed, signed off and reopened, the month close and year end as the screen sees them, the Treasurer report and current balances (part 31), a statement loaded as one step, matched by a close reference, set aside and compared with the books (part 34), the columns of another bank's statement kept for the account (part 35), platform invoices paid in parts, reversed and paid again, and the daily renewal run (part 40), a conference user and a district pastor reading totals across churches and nothing else (part 43), and the checks that must fail |

Run the files in order on an empty database. They create three database roles without login: `app_user` (the staff web app), `notification_worker` (the message sender) and `member_app` (the future member app). Give each deployed login role membership in the one it needs. Then, for each new church:

```sql
INSERT INTO churches (name, code, conference_id, currency_code, default_language)
VALUES ('Temeke SDA Church', 'temeke', '<conference id>', 'TZS', 'sw') RETURNING id;
-- the church is subscribed to the 30-day default platform package automatically
-- one call by a platform admin (part 21): group types, roles, chart of accounts, funds, giving and
-- expense categories, settings (setup_church), the first fiscal year, a safe and a first cash drawer
-- (which waits for the teller the Administrator names: part 26), and the church's first Administrator. It returns the checklist church_setup_status() also gives.
SELECT onboard_church('<that id>', '<user id of the first Administrator>', '2027-01-01');
-- bank and mobile money accounts need the church's own details:
SELECT onboard_church('<that id>', '<user id>', NULL,
       '[{"name": "NBC current", "kind": "bank", "institution_name": "NBC", "account_number": "..."}]');
```

From the app a platform admin does the same without writing to a table (part 24): `SELECT save_church('{"name": "Temeke SDA Church", "code": "temeke", "conference_id": "..."}')` returns the new church's id, and `onboard_church` follows.

Later fiscal years are created automatically (part 21); nobody has to remember it before 1 January.

## How it hangs together

```mermaid
erDiagram
    organizations ||--o{ churches : "conference of"
    churches ||--o{ people : ""
    users ||--o{ church_users : ""
    church_users ||--o{ church_user_roles : ""
    roles ||--o{ role_permissions : ""
    people ||--o{ receipts : "gives"
    collection_batches ||--o{ receipts : ""
    receipts ||--o{ receipt_lines : ""
    giving_categories ||--o{ receipt_lines : ""
    giving_categories ||--o{ giving_category_allocations : "split rules"
    funds ||--o{ giving_category_allocations : ""
    receipts ||--|| journal_entries : "posts"
    payments ||--|| journal_entries : "posts"
    money_transfers ||--|| journal_entries : "posts"
    fund_transfers ||--|| journal_entries : "posts"
    money_transfers |o--o{ payments : "float paid from"
    payment_lines ||--o| payment_line_voids : "voided by"
    journal_entries ||--o{ journal_lines : ""
    ledger_accounts ||--o{ journal_lines : ""
    funds ||--o{ journal_lines : ""
    money_accounts ||--o{ journal_lines : ""
    expense_requests ||--o{ payment_lines : "paid by"
    payments ||--o{ payment_lines : ""
    budgets ||--o{ budget_lines : ""
    people ||--o{ notification_contacts : "child"
    receipts ||--o{ notification_outbox : "queues"
    users ||--o{ teller_day_closures : "closes day"
    users ||--o{ member_logins : "member app"
    people ||--o| member_logins : ""
    people ||--o{ member_collections : "starts"
    member_collections ||--o{ member_collection_lines : ""
    member_collections |o--o| receipts : "verified as"
    people ||--o| member_conversations : "chats"
    member_conversations ||--o{ member_messages : ""
    member_messages ||--o{ member_message_attachments : ""
    member_messages |o--o{ receipts : "recorded from"
```

**Tenancy.** Every church-owned table has `church_id`, composite foreign keys `(church_id, id)` stop rows from linking two churches, and row-level security limits every query to `app.current_church_id`. The app connects as a role in `app_user` and also sets `app.current_user_id`, which feeds the audit log, `created_by` columns and permission checks (`has_permission('receipts.create')`). Shared, non-tenant tables are `organizations`, `permissions`, `users`, the built-in notification templates, `platform_settings`, `platform_services` and `service_plans`. The future member app connects as a different role, `member_app`, which reads only the signed-in member's own records (see *Member app* below).

**One ledger.** Every money movement becomes a balanced double-entry journal entry: receipts, payments, remittances, transfers and voids. Balances are never stored; they are summed from posted lines (`v_trial_balance`, `v_fund_balances`, `v_money_account_balances`, `v_fund_cash`). A posted entry cannot be edited or deleted, and corrections are reversing entries. Money is `numeric(14,2)`.

**Funds vs. money accounts vs. ledger accounts.** These are three separate questions:
- A **fund** says what the money is for: Tithe, Conference offerings, Local budget, Building, Welfare, or a department's own fund.
- A **money account** says where the money physically sits: Teller 1, the main safe, the NBC account, or an M-Pesa till.
- A **ledger account** gives the accounting classification.

Tithe and conference offerings are credited to *Due to Conference* liability accounts, not to income, because the church holds them in trust until it remits them.

**Splits.** Each giving category has allocation rules that add up to 100% and have effective dates. The seed reproduces the old system's combined-offering split of 58% to the conference and 42% to the local budget. Change it per church or per date without touching old receipts.

**Maker-checker.** A different user must approve each of these: a receipt void, a payment voucher, a transfer between money accounts, a move between funds, an expense request decision, and (part 17) the void of a payment voucher or of one of its lines and the reversal of a fund move or of a transfer. From part 15 the database itself checks the permission for every one of these steps and records who did it; see *Process flow review* below.

**Fund protection.** Two checks:
- **No fund goes below zero** (part 12, decided by the church; the old system let departments go negative). The balance checked is the fund's own balance, `v_fund_balances`: everything the fund (department) holds, in every money account. It is checked early, when a payment is approved and when a fund transfer is asked for or approved, and finally at COMMIT of every posted payment, fund transfer and manual journal entry that lowers a fund. The final check locks each fund it lowers, so two payments approved at the same moment cannot both pass: the second waits for the first and then sees it (needs the default READ COMMITTED isolation). Voids and reversals, opening balances and year end are never blocked. There is no switch to turn it off.
- **The fund's cash in the paying account.** `post_payment` also refuses to spend more of a fund than that fund holds in the paying drawer or bank. This stops tithe from paying the electricity bill. Payments from a payer float skip this check: the charged fund's money is brought from the account the float came from instead (part 32; see *What the payer float and fund move screens need*). The church setting `payments.allow_overdraft` turns off only this drawer check, never the first.

## Main flows (database functions)

| Step | Function |
|---|---|
| Find a person (type-ahead) | `search_people(text)`; see *People search* below |
| Record giving | insert `receipts` + `receipt_lines` (draft) → `post_receipt(id)` numbers it, splits by fund, posts the journal. Anything but cash needs `payment_reference` (see *Payment reference*) |
| Void a receipt | `request_receipt_void(id, reason)` → `approve_receipt_void(id)` by another user with `receipts.void.approve` (or `reject_receipt_void(id, reason)`); each step is written to `approval_actions` |
| Close a service collection | `close_collection_batch(batch, counted_cash, second_counter)`; the cash count must equal the cash receipts |
| Close a Sabbath's report | `close_sabbath(date)` by the treasurer, once every batch is counted and every teller's day up to that Sabbath is closed (`v_sabbath_close_blockers` shows what is in the way); `reopen_sabbath(date, reason)`; `v_sabbath_reports`. See *Sabbath report date* |
| Close the year | `close_fiscal_year([year], notes)` after the year's last month is closed; `reopen_fiscal_year(year, reason)` for the latest closed year. See *Year end* |
| Start from the church's own books | `save_opening_balances(date, lines)` types how much of each fund is in each money account → `sign_off_opening_balances()` by the Treasurer posts them; `reopen_opening_balances(reason)` to correct a figure. See *Going live and closing the month* |
| Close a month | `close_accounting_period([period], notes)` in order, after the month's last Sabbath is closed; it returns warnings for anything not reconciled. `reopen_accounting_period(period, reason)` for the latest closed month only |
| See what the teller holds | `teller_closing_position(date)`, `v_money_account_statement`, `v_teller_day_totals`; see *Teller statement* |
| End the teller's day | `close_teller_day(date, p_counted_cash => ..., p_difference_note => ..., p_money_transfer_id => ..., p_denominations => ...)`; records the cash counted against the cash expected, releases that teller's held receipt messages in bulk (see *Notifications*) and records the day's total, cash and non-cash |
| Hand a teller's cash to the safe | `request_cash_handover(to_account [, amount, from_drawer])` by the teller, from their own drawer → `approve_money_transfer(id)` by the Assistant Treasurer, Treasurer or Administrator |
| Print paper receipts | `create_receipt_print_run(...)` by date range or teller closure, `print_receipt(id)` at the desk; see *Printing receipts* |
| Reconcile a statement | `load_statement(money_account, lines, format, ...)` loads the lines and matches at once (see *Loading and matching a statement*) → `match_statement_references(money_account)` marks receipts, deposits and other transfers, and vouchers paid by bank or mobile money; `v_reference_reconciliation` (receipts), `v_document_reconciliation` (transfers and vouchers), `v_statement_lines_unmatched`; `record_bank_charge(statement_line [, fund, description])` for a charge the bank took. See *Reconciliation beyond receipts* |
| Send one receipt's messages now | `release_held_notifications(receipt_id)`; by the issuing teller or a supervisor |
| Resend a message | `resend_notification(outbox_id, new_address)`; for a message that was sent or failed for good |
| Bank the money / move a teller's cash | insert `money_transfers` (a bank or mobile money transfer needs its `reference`) → `approve_money_transfer(id)` by another user; each fund's share moves with it. `link_batches_to_deposit(transfer, batches)` names the batches it carries; they become `deposited` when it is approved (`v_batch_deposits`) |
| Ask for an expense | `request_expense(fund, description, lines [, department, payee, needed by])` writes the request and its lines and submits it (part 30; a draft can still be written by hand and sent with `submit_expense_request(id)`) → `approve_expense_request(id [, note, board_vote_date])` by another user with `expenses.approve`, or `reject_expense_request(id, reason)`; `cancel_expense_request(id [, reason])`; `v_expense_requests` shows what is paid and what is left |
| Pay an expense | `prepare_payment_voucher(account, method, lines [, payee, note, date, cheque number, reference])` for approved requests (part 30) → `approve_payment(id)` by another user, or `return_payment_voucher(id, reason)` → `pay_payment_voucher(id [, reference, cheque number])`, which posts it with `post_payment`. To void what is still standing: `request_payment_void(id, reason)` → `approve_void_request(request)` by another user |
| Void one line of a payment | `request_payment_line_void(line_id, reason)` → `approve_void_request(request)` by another user; the rest of the payment stands, and the payment becomes voided when its last line is voided. `v_payment_lines` shows each line's state |
| Move money between funds (departments) | `request_fund_transfer(money_account, from_fund, to_fund, amount, reason, date, board_minute)` → `approve_fund_transfer(id)` by another user (or `reject_fund_transfer(id, reason)`; the requester can `cancel_fund_transfer(id)`). A posted move is undone with `request_fund_transfer_reversal(id, reason)` → `approve_void_request(request)`. See *Moving money between funds* |
| Undo a transfer between money accounts | `request_money_transfer_reversal(id, reason)` → `approve_void_request(request)` by another user. `reject_void_request(request, reason)` and `cancel_void_request(request)` work for every kind of request; `v_void_requests` lists them |
| Reverse a manual journal entry | `reverse_manual_entry(entry, reason)`, with `ledger.post` |
| Give a payer a float | `request_float(from_account, payer_account, amount [, note, date, reference])` (part 32) → `approve_money_transfer(id)` by another user; a voucher is paid from it with `prepare_float_payment(float, lines [, payee, note, date])` → `approve_payment` by another user → `pay_payment_voucher`; `return_float(float_id [, amount])` → `approve_money_transfer`; `v_payer_floats`. See *Payer floats* |
| A department's statement | `v_fund_statement`: every movement of a fund with the balance before and after |
| Remit to conference | `v_remittance_owed` shows what is owed and what is already waiting → `prepare_remittance(account, method, period start, period end, lines ...)` (part 30): a `payments` row of kind `remittance` whose lines clear the *Due to Conference* accounts → `approve_payment` by another user → `pay_payment_voucher` |
| Budget | `save_budget(id, fiscal year, name, lines [, notes])` → `approve_budget(id [, board vote date, business meeting date, notes])` by another user; a change is a new version (`copy_budget`), which supersedes the one in force when it is approved; `v_budgets`; `budget_report(id [, as of])` for budget against actual (part 36). The tables are `budgets` / `budget_lines` (optional monthly `budget_line_periods`); `v_budget_vs_actual` is part 5's view of approved budgets |
| Statements | `v_giving`, `v_giving_statement` (per person, per year, per category), `v_pledge_progress` |
| Give a member a login to the member app | `grant_member_login(person_id, user_id)`; `set_member_login_status(id, 'suspended' / 'active' / 'revoked', reason)` |
| Members' chat | `v_member_inbox`, `v_member_messages`; `reply_to_member(conversation, text, attachments, receipt)`, `open_member_conversation(person)`, `set_member_conversation(id, 'open' / 'resolved', assigned_to)`, `mark_member_conversation_read(id)`. A receipt recorded from a member's message carries `member_message_id` |
| Collection a member started in the app | `v_member_collections` (the teller's queue) → `verify_member_collection(id, money_account)` issues the receipt (pass `p_lines` and `p_correction_reason` when the amount received differs), or `reject_member_collection(id, reason)` |

## People search (type-ahead for tellers)

The search box calls `search_people(query)` after 2 or 3 letters and gets back up to 10 people, best first. Each row has the person's id, member number, full name, preferred name, status, mobile, birth year and household name, so a teller can tell two people with the same name apart.

- **Any part of any name, in any order.** `jum mwa` and `mwa jum` both find Juma Hassan Mwakalinga. First, middle, last, preferred and maiden names are all searched, and so is the member number.
- **Small spelling slips.** `mwakalnga` still finds Mwakalinga.
- **Phone numbers.** `0713 555` finds `+255 713 555 444`. Both `phone_mobile` and `phone_alt` are searched; numbers kept only in `contact_points` are not.
- **Member number.** An exact member number comes first.
- **Order.** Exact member number, then phone, then names that start with the typed words, then names that contain them, then close spellings. Within each, people whose own names start with the words in the order typed come first, then the closest matches.
- **Who is returned.** By default, active people: current members and non-members (children, visitors) who are not archived and have no date of death (`people.is_active`, part 20). `search_people('mwita', 10, true)` also finds people who transferred out, were removed, died or were archived.
- **Tenancy.** It runs as the caller, so row-level security applies, and it also filters on `current_church_id()`. With no church set it returns nothing.

How it is fast: `people` has two generated columns, `search_text` (all names and the member number, lower-cased) and `phone_digits`. Each has a trigram index with `church_id` as the leading key. On a test database of 208,000 people across 52 churches (4,000 per church), each search took 13 to 35 ms.

## Notifications (parent or guardian when a child gives)

A trigger checks every receipt when it is issued or voided and writes messages to `notification_outbox`:

1. **The giver** gets a message on each channel they opted into in `notification_preferences`. The choice is set with `set_receipt_messages` by the office or `set_my_receipt_messages` by the member (part 41).
2. **Explicit contacts** in `notification_contacts` are notified for that giver. A contact can be a parent, guardian, spouse or sponsor, either a person in the church or an outside name with a phone number or email. The table also records the channel, which events to send, a `valid_until` date such as the child's 18th birthday, and when consent was given.
3. **The default for minors** applies when a giver under `notifications.minor_age` (18) has no explicit contacts. Their current parents or guardians from the family tree get an SMS, or an email if they have no phone. Turn this off with `notifications.guardians_of_minors = false`.

### When messages go out: at the teller's day close

By default (`notifications.send_mode = "teller_close"`) receipt messages are written to the outbox as `held`, and the sender process never sees them. They go out when the teller who issued the receipts ends the day:

1. The teller issues receipts through the day. Each one adds `held` messages.
2. A wrong receipt is voided (request, then approval by another user). Its held messages become `cancelled` with a reason, and no cancellation message is sent, because nobody was told about it.
3. The teller issues the corrected receipt. It gets its own held messages.
4. The teller calls `close_teller_day('2026-11-28', p_counted_cash => 13500)`. Every held message for receipts that teller issued on or before that date is set to `queued`, and the sender picks them up. The call records the closure in `teller_day_closures` (receipts count and total, messages released, optional link to the `teller_close` money transfer) and returns how many messages it released.

So givers and guardians only ever receive the final, correct receipt. Other details:

- A receipt with a void request still open at closure stays held. If the void is approved, the message is cancelled. If it is rejected, the message goes out straight away, because that day is already closed.
- A teller can close again later the same day. That releases anything issued since, and `times_closed` goes up.
- Once the day is over, a closed day takes no more receipts: the teller cannot date a receipt on an earlier day they have closed (part 57). A day they never closed stays open to them until its Sabbath is closed.
- Closing another teller's day needs the `tellers.supervise` permission (a treasurer or supervisor; part 20).
- A void after the message went out (status `sending`, `sent` or `delivered`) still sends the existing "receipt cancelled" message to people who opted into that event. A message that was released but not yet sent, or that failed, is cancelled instead.
- Safety net: set `notifications.auto_release_hours` to a number above 0 and held messages older than that are released by the sender even if the teller forgets to close. The default is `0` (never).
- Set `notifications.send_mode = "immediate"` for a church that wants messages sent the moment a receipt is issued.

### Message wording cannot be edited

- The final text of every message is written into `rendered_subject` and `rendered_body` the moment the message is created, from the template and the receipt's own values. Anything else a caller passes is ignored.
- After that, nobody can change what a message says, who it goes to or which receipt it is about. A trigger (`trg_outbox_guard`) refuses it, even for the database owner. Only the delivery columns change: status, attempts, provider reply, sent and delivered times. Messages cannot be deleted.
- App users can read the outbox but cannot insert, update or delete rows directly. Messages come only from the receipt trigger and from `close_teller_day`, `release_held_notifications` and `resend_notification`.
- A resend copies the original wording word for word. Only the address can change.

**Templates.** Built-in templates exist in English and Swahili, and nobody can change them from the app. A church can add its own wording, which is used in place of the built-in one, but only church admins can add, change or remove it. That needs the `notifications.templates` permission, which only the Administrator role has. A template change affects new messages only. Messages already held, queued or sent keep the wording they were created with. Lookup order: the church's own template, then the built-in one, in the giver's language, then English. WhatsApp does not use these: its wordings are the platform's (part 41, below).

### SMS sender ID per church

- **Generic sender ID.** One value for the whole platform, in `platform_settings` under `sms.default_sender_id`. A platform admin sets it with `set_default_sms_sender_id('...')`. Until it is set, SMS go out under the SMS provider account's default.
- **A church's own sender ID.** A church admin (`settings.manage`, the Administrator role) asks for it with `request_sms_sender_id('TEMEKE SDA')`. That's at most 11 letters, digits, spaces, dots or dashes. Pass NULL to remove it. Providers must register a sender ID before it can be used, so the request starts as `pending`. A platform admin records the provider's answer with `review_sms_sender_id(church_id, approved, provider, note)`. A church's own ID is used only once it is `approved`. Until then, and after any change, which goes back to `pending`, the church's SMS use the generic ID.
- App users can only read `church_sms_sender_ids` and `platform_settings`. Every change goes through these functions, and every change is in the audit log. `sms_sender_id_for(church_id)` shows which ID a church sends under right now.
- **Recorded on each message.** Each SMS stores the sender ID in `notification_outbox.sms_sender_id` when it is created, and it is locked like the wording. The worker sends under that value. A resend uses the church's current sender ID, so a church that has just been approved sends resends under its own name.
- Only the platform operator, meaning the database owner or migration role, can make a user a platform admin. A trigger stops the app from setting `users.is_platform_admin`.

### Sending in bulk, one by one, and resending

- **In bulk:** `close_teller_day(date)` sends everything the teller holds, as above.
- **One by one:** `release_held_notifications(receipt_id)` sends one receipt's held messages now, without closing the day, for example for a giver who wants the SMS before leaving. Only the teller who issued the receipt, or a supervisor with `tellers.supervise`, may do this. It refuses a receipt that is voided or has an open void request.
- **Resend:** `resend_notification(outbox_id, new_address)` queues a fresh copy of a message that was `sent` or `delivered`, or that `failed` after the sender's 5 attempts. Pass a new address to fix a wrong phone number or email, or leave it out to use the same one. The copy goes straight to the sender, points back at the original through `resend_of`, and records who asked in `requested_by`. The original row is not changed. Allowed for the issuing teller, or anyone with `tellers.supervise` or `notifications.manage`. It refuses a message about a receipt that is voided or has an open void request, and a message that is still being retried. If the receipt is voided later, a resend that has not gone out yet is cancelled like any other message.

Addresses come from `contact_points` first (several phones and emails per person, with opt-out), then from `people.phone_mobile` and `people.email`. A separate sender process runs as `notification_worker`. It calls `claim_notifications()`, sends `rendered_subject` / `rendered_body` exactly as stored (SMS under `sms_sender_id`), and then reports back with `mark_notification()`, which handles retries with backoff. The same message never goes to one address twice for the same receipt, except through a deliberate `resend_notification`.

## Subscriptions (services a church pays the platform for)

Subscriptions are the platform's relationship with a church, not the church's own money, so they never touch the church's ledger.

| Table | Holds |
|---|---|
| `platform_services` | What can be subscribed to. Seeded with `platform` (the treasury app), `sms` and `whatsapp`. A messaging service names the notification channel it pays for. Email has no service, so it needs no subscription. |
| `service_plans` | The packages for each service: billing period, price, currency, included units (such as 1,000 SMS a month), a length in days, and which platform package new churches get. |
| `church_subscriptions` | One row per church and service: package, status, `starts_on`, `ends_on` (last day covered, or open-ended), and the terms agreed with that church. The package's terms are copied in, so a later price change does not alter existing subscriptions, and a church can have a special price. |

**Seeded packages.**
- `platform` / `default`: the **default package**, free, 30 days. Every new church is subscribed to it automatically when its `churches` row is created. Churches that already exist when part 7 is installed get it too.
- `platform` / `free`, `sms` / `free`, `whatsapp` / `free`: the **free package**, price 0 with no fixed length. A platform admin assigns it by hand for a free trial and chooses the end date, for example `subscribe_church(church_id, 'sms', 'free', current_date, current_date + 29, 'trial')`.

Paid packages are added with `save_service_plan`. Passing `p_is_default => true` makes a different platform package the one new churches get.

**Statuses.** `trial`, `active`, `past_due` (grace while payment is chased), `suspended`, `cancelled` (final) and `expired`. A church has a service on a date when the status is trial, active or past_due and the date is between `starts_on` and `ends_on`. So when the default package's 30 days run out, the church loses the platform with no job needing to run. `church_has_service(church_id, 'sms')` answers the question. A church has at most one open subscription per service. A renewal moves `ends_on` forward on the same row, and subscribing again after a cancellation is a new row. The audit log keeps the history.

**Who can do what.** A church can read its own subscriptions but cannot change them. Platform admins can read every church's subscriptions and the church list, and they make every change through these functions:

| Step | Function |
|---|---|
| Add or change a service | `save_platform_service(code, name, description, channel, is_active)` |
| Add or change a package | `save_service_plan(service, code, name, period, price, currency, included_units, duration_days, is_default)` |
| Subscribe a church | `subscribe_church(church_id, service, plan_code, starts_on, ends_on, 'trial' or 'active', special_price)`; with no end date, the package's length sets it |
| Renew | `renew_church_subscription(id, new_ends_on)`; it also makes a suspended, past-due or expired subscription active again |
| Past due, suspend, resume, cancel, expire | `set_church_subscription_status(id, status, reason)`; suspending and cancelling need a reason |
| See them | `v_church_subscriptions`, with `effective_status` (shows `lapsed` once `ends_on` has passed and `scheduled` before `starts_on`), `in_service_today` and `days_left` |

### No platform subscription, no use

A church without a current `platform` subscription is locked. What it can still do is the platform setting `subscriptions.lapsed_access`, which a platform admin changes with `set_lapsed_access(...)`:
- `read_only` (the default): users can sign in and read everything, such as members, receipts and reports, but nothing can be added, changed or deleted. That covers receipts, payments, transfers, member edits and closing the teller's day.
- `full`: no lock. Subscriptions are only recorded.

There is deliberately no full lockout: a church can always sign in and read its own records.

Platform admins are never locked out, and neither is the platform operator running migrations or `setup_church`. `church_access()` returns `full`, `finish_only` or `read_only` for the current church, so the app can show a banner at sign-in.

**Fourteen days to finish (part 18).** For 14 days after the end date the church is `finish_only`: it reads everything and can finish what is already open, which means counting an open batch, closing a teller's day (which sends the held messages), sending or resending a receipt's messages, deciding open voids and reversals, and closing a Sabbath. It cannot start anything new: no receipts, payments, transfers, void requests, member changes, Sabbath reopening or month close. After the 14 days it is read-only as above. A platform admin changes the number of days with `set_lapse_grace_days(n)`; 0 switches the grace off. A subscription that was suspended or cancelled gets no grace.

How it is enforced: every church table (every table with a `tenant_isolation` policy) gets restrictive row-level security policies, so the rule holds for every query the app runs. A few part 6 functions write as the table owner and skip row-level security. Triggers on the tables they write apply the same rule. A church table added in a later part needs `SELECT enable_subscription_lock('new_table');`.

### SMS needs an SMS subscription

An SMS or WhatsApp message from a church that does not have that service on the day the message is created is not sent. It is created as `cancelled` with the reason `no active sms subscription`, so the church can see why. This is the platform setting `subscriptions.messaging_rule`, which is `block` by default. `set_messaging_subscription_rule('send')` lets such messages go out instead. The rule is checked when a message is created, so a receipt message created while the church was subscribed still goes out at the teller's day close. `v_messaging_usage` counts messages per church, month and channel, including how many were blocked and how many went out without a subscription.

### SMS credit and the low-balance alert

Each church has an SMS credit balance in units. It is the sum of `sms_credit_ledger`, never a stored number.

- **Using units.** When the sender reports an SMS sent, a trigger writes a `usage` row for that message: one unit per SMS part. A part is 160 characters, or 153 each once a message needs more than one. A text with characters outside the GSM alphabet uses 70, or 67 each. `sms_parts(text)` does the count. A message is charged only once, and a resend is a new message.
- **Adding units.** A platform admin calls `add_sms_credit(church_id, units, 'top_up', reference)` when a church buys units. A `refund` adds units back. An `adjustment` (plus or minus) needs a note, for example the opening balance carried over from the old system. Rows cannot be changed or deleted; a mistake is corrected with another adjustment. App users can read their own church's rows but cannot write them.
- **The alert.** The church is alerted only once its balance is at or below its threshold. `sms_credit_status()` returns `balance`, `threshold`, `is_low` and `used_this_month` for the current church, and the app shows the "SMS credit is low, please top up" banner only when `is_low` is true. The threshold is the church setting `sms.low_credit_threshold` if set, otherwise the platform setting of the same name, seeded at 100 units. A church without the SMS service never sees the banner. `v_sms_credit` shows every church to a platform admin.
- Running out does not stop messages. The balance goes below zero and the banner stays until the church tops up.

**Not built yet.** Invoices, recording what a church paid, payment gateways, automatic renewal, adding a package's included units automatically, and stopping SMS when the credit runs out.

## Payment reference (bank and mobile money receipts)

Every receipt that is not cash must carry the reference that the bank or mobile money statement will show for the same money: the deposit slip number, transfer reference, M-Pesa or Tigo Pesa transaction code, or cheque number. It goes in `receipts.payment_reference`.

- **Required.** `post_receipt` refuses a non-cash receipt without one. A reference that is blank or only spaces and dashes does not count.
- **Compared as letters and digits.** `payment_reference_key` is the reference in upper case with spaces and punctuation removed, so `qk 12-345` and `QK12345` are the same. The same reference cannot be receipted twice for the same payment method unless the first receipt is voided.
- **Date on the slip.** `payment_reference_date` is optional, for when the deposit was made on a different day from the receipt.
- **Matching.** Statement lines loaded into `statement_lines` get the same `reference_key`. `v_reference_reconciliation` shows each non-cash receipt as `reconciled`, `matched` (same reference and amount, not yet marked), `amount_differs` or `not_on_statement`. `match_statement_references(money_account_id, from, to)` marks every exact match in one go; it needs the `bank.reconcile` permission (Treasurer, Administrator). `v_statement_lines_without_receipt` lists money that came in with no receipt claiming it.

## Teller statement and closing position

Balances are still derived, never stored.

- `v_money_account_statement` lists every movement of a drawer, safe, bank or mobile money account, oldest first, with `money_in`, `money_out`, `balance_before` and `balance_after`. A receipt split across funds is one row. Receipts show their number, giver and reference.
- `v_teller_day_totals` shows what each teller collected per day, money account and payment method. Receipts with an open void request count as collected, and their amount is also shown separately. Voided receipts are counted apart.
- `teller_closing_position(date)` is the teller's closing screen in one row. It shows how much they collected that day, split into cash and non-cash, and how much since their last close that day. It also shows how much is waiting on a void decision and the balance of the cash drawers they are custodian of. A supervisor (`tellers.supervise`) can pass another teller's id.
- `close_teller_day` now also records `cash_total` and `non_cash_total` on `teller_day_closures`, next to the count and total it already kept.

## Sabbath report date

Collections are closed on each Sabbath, so every receipt and every posted journal entry carries a `report_date`: the Sabbath (Saturday) whose report it belongs to. It is separate from the actual date (`receipt_date`, `entry_date`), which still decides the accounting period, the teller's day close, statements, printing and reconciliation.

- **The rule.** Money received on a Sabbath is reported on that Sabbath. Money received Sunday to Friday is reported on the coming Sabbath. The database sets it when the receipt is issued (`post_receipt`) or the entry is posted, so a teller cannot forget it. Dates are the church's own: `church_today()` uses `churches.timezone`, and `receipt_date` and `batch_date` default to it.
- **Closing a Sabbath.** The treasurer closes a Sabbath's report with `close_sabbath('2026-12-05')`, or `close_sabbath()` for the latest Sabbath up to today. From then on nothing is posted to that Sabbath or any earlier one. Anything recorded afterwards goes to the next Sabbath, and from part 57 a receipt can no longer be dated on or before the closed Sabbath: an envelope found late is dated the day it is recorded. Every collection batch holding receipts for that Sabbath must be counted first, and a Sabbath cannot be closed before it comes. A church that never closes simply gets the date rule.
- **Reopening.** `reopen_sabbath(date, reason)` reopens the most recent closed Sabbath only, for example to report a forgotten envelope on it. Close it again with `close_sabbath`; `times_closed` goes up. Closures cannot be deleted. Both need the new `sabbath.close` permission (Treasurer, Administrator), and both are in the audit log.
- **Choosing another Sabbath.** For a Monday bank deposit of last Sabbath's offering, set `report_date` and `report_date_reason` on the draft receipt. `post_receipt` accepts it only from someone with the `receipts.report_date` permission, which only the Treasurer role holds (not even the Administrator), only with a reason, and only for a Sabbath that is still open. The receipt keeps `report_date_set_by`. `verify_member_collection` takes the same two values as `p_report_date` and `p_report_date_reason`.
- **Moving an issued receipt.** The Treasurer can move an issued receipt to another Sabbath with `move_receipt_report_date(receipt, new_sabbath, reason)`. It needs `receipts.report_date` and a reason. The Sabbath it leaves and the one it joins must both be open, so a closed Sabbath's report only changes after it is reopened. The receipt's journal entry moves with it, so the receipt and the ledger always agree. Each move is kept in `receipt_report_date_moves` (who, when, old and new date, why), which cannot be changed or deleted. A voided receipt cannot be moved, and nothing else on an issued receipt can change. A direct update of the report date, without the recorded move, is refused.
- **Voids and other postings.** A void (and any reversal) is reported on the Sabbath of the day it is approved, by the same rule. So a closed Sabbath's report never changes: the receipt stays in it, and the void shows in a later one. Payments, remittances, transfers and manual entries get a report date by the same rule too, so the whole ledger can be grouped by Sabbath.
- **Across months and years.** A gift on Wednesday 30 December is in December's accounting period and fiscal year, and is reported on Sabbath 2 January.
- **Reports.** `v_sabbath_reports` has one row per Sabbath: open or closed, receipts issued and their total (cash and non-cash), voids reported that Sabbath, the net, and who closed or reopened it. `v_giving` and `v_ledger` have `report_date` for totals by category or fund. `v_receipt_print_items` and the member app's `v_my_receipts` show it too.

## Printing receipts (bulk, for envelopes)

Givers get a paper receipt unless they ask not to. After the day is closed, receipts are printed in one run on a thermal printer, cut and put into envelopes.

- **Who gets one.** By default every giver (`not_opted_out`): every receipt with a named giver, except people who asked to stop paper receipts (`people.wants_paper_receipt = false`; it is `true` for everyone to begin with). Anonymous plate offerings are left out. A run can also print every named receipt, opted out or not (`named`), or every receipt (`all`).
- **What a run selects.** `create_receipt_print_run` takes either a teller's closure (`p_closure_id`), meaning the receipts that teller issued that day up to the close, or a date range with an optional teller. It takes only `issued` receipts, so none with a void pending and none voided. By default it takes only days the teller has already closed, so a receipt is not put in an envelope and then voided. It also leaves out receipts that were already printed unless asked to include them. Receipts come in envelope order: member number, then name.
- **Recorded.** Every copy is a row in `receipt_prints`, with its run, position and copy number. Copy 1 is the original; copy 2 and later are reprints, need a reason, and should print as COPY / NAKALA. `print_receipt(id, reason)` prints one receipt at the desk the same way. `v_receipt_print_status` shows how many times each receipt was printed and flags a receipt voided after it was printed. Print records cannot be changed or deleted.
- **The printer's data.** `v_receipt_print_items` gives one row per receipt in a run: the system's receipt number, the journal entry number it posted, date, giver, member number, the lines as text, total, the bank or mobile money reference and its date for non-cash receipts, teller and copy number. The receipt number leads to its receipt lines and its ledger entry; the bank or mobile money reference leads to the statement line. `v_receipt_line_shares` (part 51) gives the same receipt's lines share by share: an offering of 10,000 split 58/42 is two rows, 5,800 and 4,200, as posted to the ledger; a giving that goes to one fund is one row. The paper receipt prints these.
- **Who.** The new `receipts.print` permission (Teller, Assistant Treasurer, Treasurer, Administrator) lets a teller print their own receipts. Printing other tellers' receipts or all tellers' receipts needs `tellers.supervise`. `receipts_for_printing(...)` previews a selection without printing.

## Member app (getting the database ready)

Today only staff use the platform, through the web screens. Later, church members will use a PWA or mobile app to see their own records and to start a collection that a teller then verifies. Part 9 sets the database up for that now, so the app can be added without a redesign.

**What is built now**

- **Member logins.** A member signs in with an ordinary `users` login, the same kind staff use, so password rules, lockout and reset tokens are shared, and one person can be staff in one church and a member in another. `member_logins` ties that login to the person's own record in one church. It gives no role and no permission. Only staff with the new `members.portal` permission (Clerk, Treasurer, Administrator) can give one, with `grant_member_login(person_id, user_id)`, or suspend, reactivate or revoke one, with `set_member_login_status(...)`. Suspending or revoking needs a reason. A person has at most one live login per church. A login stops working by itself when the person is archived or has died, or when the user or church is made inactive.
- **A separate database role.** The member app connects as a role in `member_app`, never as `app_user`. That role has no table privileges. It can read only the `v_my_*` views and call only the member functions: `member_churches()`, `submit_my_collection(...)`, `cancel_my_collection(id)`, the chat functions (part 10), the sign-up functions (part 11), `my_statement` (part 13) and the pledge functions (part 14). The app sets `app.current_church_id` and `app.current_user_id` as the staff app does. A member who is also a treasurer gets no treasurer powers through the member app. To make that hold, part 9 closes every `SECURITY DEFINER` function to `PUBLIC` and grants it back only to the roles that already used it. **A definer function added in a later part must also `REVOKE EXECUTE ... FROM PUBLIC`.**
- **What a member sees.** `v_my_profile` (their own details, without staff notes), `v_my_groups`, `v_my_receipts` and `v_my_receipt_lines`, `v_my_giving_statement` (per year and category), `v_my_pledges` (pledged, paid, outstanding), `v_my_collections` (their submissions, with the receipt number or the rejection reason) and `v_my_giving_categories` (what they can choose when giving). Each view shows only the current church and the person `my_person_id()` returns, never anyone else. A receipt with a void request still open shows as issued until the void is approved.
- **Only their own records, for everyone.** This is a platform rule, not a church setting. A spouse does not see household giving, and a parent does not see or give for their children in the app. A child gives through their own member login, so the habit is theirs. Nothing stops a child having a login. Parents are still told when a child gives, through the notifications in part 6.
- **Collections a member starts.** `submit_my_collection(lines, payment_method, reference, reference_date, note)` records what the member says they are giving: amounts per giving category, optionally against one of their pledges, the payment mode, and for anything but cash the bank slip or mobile money reference. It is checked the same way as a receipt: the reference is required, compared without spaces, dashes or case, and refused if it is already on a receipt or already waiting. A church can keep a category for the teller's desk only with `giving_categories.member_can_select = false`. The collection stays `pending` and creates no receipt, journal entry or message.
- **The teller decides.** `v_member_collections` is the teller's queue. It shows the giver, the lines, the reference, `on_statement` when a loaded bank or mobile money statement already shows the same reference and amount (with its money account), and `already_receipted`. `verify_member_collection(id, money_account, batch, receipt_date)` runs as the teller. It creates the receipt from what the member stated and posts it with `post_receipt`. From there it is an ordinary receipt: fund splits, journal, held messages released at `close_teller_day`, the teller's totals, printing and reconciliation by reference all work as usual. **If the money received differs** (for example the envelope held 400, not 500), the teller passes the corrected lines and a reason: `verify_member_collection(id, money_account, p_lines => ..., p_correction_reason => '...')`. The receipt is for what was received. The member's own entry stays unchanged next to it, together with who verified it and why it was corrected. The member sees both in `v_my_collections` (`corrected`, `received_amount`, `received_lines`, `correction_reason`) and gets a chat message with the receipt number. The giver, payment mode and reference cannot be corrected; if those are wrong, the teller rejects it. `reject_member_collection(id, reason)` needs a reason, and the member sees it. Both need `receipts.create`, and the teller cannot be the member who submitted it. The member can cancel while it is pending.
- **Enforced by the database.** What the member stated cannot be changed or deleted, by staff or anyone else. A decision is made once. A collection can only be marked verified with an issued receipt recorded after it was submitted, for the same giver, payment mode and reference. The categories and amounts must match exactly unless the teller gave a reason for correcting them. Staff can read member collections but cannot insert them. Row-level security, the audit log and the platform subscription lock apply. A lapsed church's members can still read their records but cannot submit.

**Left room for, not built**

- Sign-in itself (password check, lockout, reset and invite tokens) uses `users` and `user_tokens` like staff sign-in. Run it in the sign-in service, never under `member_app`.
- Members editing their own contact details, which would also go through a pending change that staff approve.
- Expiring collections left pending too long.

## Members' chat with the treasury office (part 10)

Some members will not enter a collection themselves. They will forward the M-Pesa or bank SMS, or send a photo of a paper slip. Part 10 gives each member one running conversation with the treasury office in the member app.

- **Tables.** `member_conversations` holds one conversation per member per church. `member_messages` holds text from the member, from staff or from the system. `member_message_attachments` lists photos and PDFs: JPEG, PNG, WebP, HEIC or PDF, up to 10 MB each and 5 per message. Messages and attachments can never be changed or deleted.
- **Files live outside the database.** The app uploads the file to object storage (S3, Azure Blob, GCS) and passes its key. The database keeps the key, name, type, size and an optional SHA-256. The key must start with the church's id (`<church_id>/...`), so files stay filed under their own church. The app serves a file through a short-lived signed URL after checking the member or staff user can see the message.
- **A shared inbox.** Staff see `v_member_inbox`: member, unread count, last message, how many of the member's own collections are pending, and status. A conversation can be assigned to one person, but the whole office sees it, and there is one read marker for the office. Replies show to the member as from "Treasury office", not a named person. A new message from the member reopens a resolved conversation.
- **Who.** Reading and replying need the new `members.chat` permission (Teller, Assistant Treasurer, Treasurer, Administrator). It is enforced by row-level security as well as in the functions. A Clerk or Elder with `members.view` does not see the chat, because it holds financial details. A member sees only their own conversation (`v_my_messages`, `v_my_conversation`) and writes with `send_my_message(text, attachments, collection)`.
- **Recording giving from the chat.** The teller records an ordinary receipt and sets `member_message_id` to the member's message it came from. Only a message the member sent is accepted. When the receipt is issued, a system message with the receipt number goes into the chat. `v_member_messages.receipts_recorded_from_it` shows which receipts came from each message. The teller can point a reply at a receipt too.
- **Outcomes of a member's own collections.** When a collection from part 9 is verified or rejected, a system message goes into the member's chat with the receipt number, the corrected amount and reason if the teller corrected it, or the rejection reason. So a mismatch can be sorted out by replying there.
- **Tenancy and lock.** The usual row-level security, audit on conversations, and the subscription lock apply. A lapsed church can still read its chat but cannot send.

**Not built.** Push notifications or SMS telling the member a reply is waiting, reading text out of a photo automatically, and system messages in Swahili (they are in English for now).

## Members sign up themselves (part 11)

A member can link their own login without the office, by proving they hold the phone number the church has on file. Office linking (`grant_member_login`) still works.

1. In the app the member picks their church and types their number in international form. `request_member_signup(church_code, phone)` returns a request id. **It answers the same way whether or not the number is on file**, so the app never learns who is a member. A 6-digit code goes by SMS to that number, in the church's language (English or Swahili).
2. The member types the code and a password. The sign-in service hashes the password (argon2id or bcrypt) and calls `verify_member_signup(request_id, code, password_hash, name)`.
3. With the right code:
   - **Exactly one person** in the church has that number in `phone_mobile`, `phone_alt` or an SMS contact point that is not opted out, and can be linked: the login is created and linked straight away (`linked`). Numbers are compared on their last 9 digits, so `0713 555 444` on file matches `+255713555444`.
   - **No person, or several** (a shared family phone, or a child whose record carries a parent's number), a person who already has a login, or a number that is already some login's username: nothing is linked automatically (`office_review` or `already_linked`). The answer is the same for none and several. The office sees the request in `v_member_signup_requests` with the people whose number matches and the name the member typed. It links the right person with `complete_member_signup(request, person)` or turns it down with `reject_member_signup(request, reason)`. Both need `members.portal`.

**The code.** It is stored only as a bcrypt hash, lasts 10 minutes and works once. After 5 wrong tries the request is locked. A new request for the same number cancels the older code. A wrong, used, replaced or unknown request all answer the same way.

**Limits.** 3 codes per number per hour and 6 per day, and 200 per church per hour. A church can turn self sign-up off with the setting `member_portal.self_signup = false`. A church without a current platform subscription takes no new sign-ups.

**Who pays for the SMS.** The code is a security message from the platform, not a church message. So it does not need the church's SMS subscription, is not charged to the church's SMS credit, and does not go into `notification_outbox`, which keeps message text forever. It waits in `member_signup_requests` for the sender process: `claim_signup_sms()` and `mark_signup_sms(id, ok, provider_ref)`, for the `notification_worker` role. It goes out under the church's sender ID, or the generic one until the church's own is approved. Its text is wiped once it is sent, fails 3 times, or expires. `v_signup_sms_usage` counts these messages per church and month for the platform's own costs. Staff cannot read the code hash or the SMS text, and the table is kept out of the audit log for the same reason. The link itself is audited in `member_logins`, with `source = 'self_signup'`.

## Moving money between funds (part 12)

The old Internal Transfers screen moved money between department accounts (for example Bajeti ya Kanisa to Mabenchi). Now a `fund_transfers` row is asked for with a reason (and the board minute, if any), approved by a second person with `funds.transfer.approve`, and then posted. The money stays in the same money account; the journal moves it from one fund to the other in both `v_fund_balances` and `v_fund_cash`. Conference money (tithe, conference offerings, camp offering) cannot be moved; it is remitted. A posted transfer is never edited; a mistake is fixed by a transfer back or by a reversal that one person asks for and another approves (`request_fund_transfer_reversal`, part 17). Permissions `funds.transfer.request` and `funds.transfer.approve` come with the Treasurer and Administrator roles.

## Payer floats (part 12)

A float is money given to a payer's drawer (Payer 1) to pay out: a `money_transfers` row of kind `float_issue`, approved by another user. Each payment from that drawer can name the float it was paid from (`payments.float_transfer_id`); it must be paid from the drawer the float went to and for no more than the float has left.

**Changed in part 32:** a float takes shares of the church's own funds only, and a payment from it no longer leaves a department below zero inside the payer's drawer; see *What the payer float and fund move screens need*. The rest of this paragraph is how part 12 left it.

**One float is spent across departments** (decided by the church). A float takes a share of each fund the vault holds, but a payment from it may be charged to any department, beyond that department's share. The drawer check (a fund's cash in the paying drawer) is skipped for float payments. Two limits apply instead: the float's outstanding amount, and the department's fund balance, which may not go below zero (see *Fund protection*). So a department can show below zero *inside the payer's drawer* while its fund balance stays at or above zero. When the float is returned, each fund's share moves back, negative shares included, so a fully returned float leaves nothing behind per fund in the drawer. What is not spent goes back with `return_float(float_id)` (all of it, which is the old "Revoke the granted float") or `return_float(float_id, amount)`, approved like any transfer. `v_payer_floats` shows per float: issued, paid out (voided lines left out), returned, return waiting for approval, outstanding, and open / settled / overspent.

## Member statement (part 13)

A person's giving statement for any period. The member gets it in the app with `my_statement(from, to)`. The treasury office gets the same statement for any person with `member_statement(person_id, from, to)`, to print or hand over. That needs `receipts.view` (Teller, Assistant Treasurer, Treasurer, Pastor / Elder, Auditor, Administrator). Both return the same JSON document from one function, so the member and the office always see the same figures.

- **Period.** By Sabbath (`report_date`) by default, like every church report, so a statement adds up with the Sabbath reports. A gift on Wednesday 30 December is on the statement that covers Sabbath 2 January. Each line also shows the actual date. Pass `p_by_actual_date => true` for a statement by actual date, for example a calendar-year statement for tax.
- **What is on it.** `header` (church, currency, name, member number, period, basis, when it was produced). `receipts`, oldest first, each with its number, actual date, Sabbath, payment mode and reference, lines (category, amount, pledge) and total. `by_category`, the total per giving category. `total`, the amount and the number of receipts. `pledges` open during the period: pledged, paid in the period, paid up to the end of the period, and outstanding at the end of the period. Voided receipts are not on the statement at all (decided by the church). A receipt with a void request still open counts until the void is approved.
- **Only the person's own giving.** Household and group giving are left out, as decided for the member app.
- `v_my_giving_statement` (totals per year and category) stays for a quick summary in the app.

## Members make pledges in the app (part 14)

Pledges are kept in `pledge_campaigns` (what people pledge towards, with its giving category, goal and dates) and `pledges` (one promise: amount, how often, pledge date, due date, status) since part 4. Payments are linked to a pledge on the receipt line, and paid and outstanding are always summed from receipts. Until now only the office recorded pledges. Now a member can pledge in the app too.

- **What a member can do.** See the campaigns open now in `v_my_campaigns` (active and not ended), and pledge to one for themselves with `make_my_pledge(campaign, amount, frequency, due_date, note)`. A member has one open pledge per campaign. `v_my_pledges` shows pledged, paid, outstanding, who entered the pledge and whether it is locked.
- **When it locks** (decided by the church on 9 December 2026; part 19). Each member pledge has an open period, stamped in `pledges.open_until` when the pledge is made. While it is open the member can change the amount, frequency and due date, or cancel it, with `change_my_pledge(id, ..., p_cancel)`. After it they cannot, and ask the office, for example in the chat.
  - **How long.** `pledge_campaigns.member_edit_days` for that campaign. If that is empty, the church setting `pledges.member_edit_days`. If that is not set either, 7 days. `0` locks a pledge as soon as it is made. The member does not choose the period; `v_my_campaigns.pledge_open_days` shows it before they pledge.
  - **Fixed at creation.** Nobody can move `open_until` afterwards, and changing the setting only affects pledges made later.
  - **Earlier locks (confirmed by the church).** The office confirming the pledge (`confirm_pledge(id)`, needs `receipts.create`) or a payment being receipted against it locks it before the period ends. A pledge the office entered is locked from the start.
- **The office** sees every pledge members entered in `v_member_app_pledges`, with `awaiting_confirmation` and `locked`. `pledges.entered_via` (`office` or `member_app`), `entered_by`, `confirmed_by` and `confirmed_at` record who did what. The office can still correct any pledge, and every change is in the audit log.

## Process flow review: defects and decisions (parts 15 to 18)

The review of the key process flows (9 December 2026) listed seven defects and eight decisions. Parts 15 to 18 hold the fixes and the decisions that were answered with a change.

**The seven defects (part 15).**
1. *Reversing an entry.* `reverse_journal_entry` can no longer be called by the app. An entry is undone only through its own document: `approve_receipt_void`, `approve_void_request` (part 17) or, for a manual entry, `reverse_manual_entry(entry, reason)` with `ledger.post`. Every posting is tied to its document and its state, and one document posts one entry.
2. *Permissions on every money step.* The checks sit in the tables' guard triggers, so they hold for the functions and for a direct write alike: receipts (issue `receipts.create`, ask for a void `receipts.void.request`, decide it `receipts.void.approve`), batches (`batches.close`), payment vouchers (prepare `payments.create` or `remittances.manage`, approve and void `payments.approve`, pay with either), transfers (`transfers.create`, `transfers.approve`), fund moves, expense requests (`expenses.request`, `expenses.approve`), budgets (`budgets.manage`, `budgets.approve`), accounting periods (`ledger.close_period`) and manual journal entries (`ledger.post`). The guard fills in who did it from the signed-in user. Posting a manual entry or an opening balance therefore needs a signed-in user with `ledger.post`.
3. *Finished records are frozen:* a posted, rejected or cancelled transfer, a counted batch, an approved voucher (withdraw the approval to change it), an approved budget and its lines, a decided expense request, a closed period.
4. *A rejected void* needs `receipts.void.approve` and a reason (`reject_receipt_void(id, reason)`), and requests, approvals and rejections are written to `approval_actions`.
5. *The church's own date.* `church_today()` replaces the server's date in every default and function a church uses. Only the platform's own `church_subscriptions.starts_on` default still uses the server date.
6. *Member logins stop when the person leaves.* `my_person_id()` and `member_churches()` answer only for a person whose status is member or attender, and a login cannot be granted to anyone else.
7. *Batch and drawer.* A cash receipt in a collection batch must go into the batch's own drawer, and the batch must be open. A bank or mobile money gift may be put by hand in a batch opened by hand, with its own account; it joins no batch by itself (part 54).

**The decisions.**

| # | Decision | Answer | Where |
|---|---|---|---|
| 1 | Each close needs the one before | Yes | Part 16. A Sabbath closes only when every teller's day up to it is closed and every batch is counted. A month closes only in order, after it has ended and its last Sabbath is closed. Receipts not yet matched to a statement are a warning in the result, not a block. Reopening a month: the latest closed month only, with the permission and a reason, and it is recorded (`times_closed`, `reopened_by`, `reopen_reason`). A Sabbath inside a closed month cannot be reopened until the month is |
| 2 | Cash count at the teller's day close | Yes | Part 16. `close_teller_day` takes the cash counted; `teller_day_closures` keeps `counted_cash`, `expected_cash` (what the ledger says the teller's drawers hold), `cash_difference`, `difference_note` and `denominations`. A difference needs a note. A teller who takes cash must be the custodian of a cash drawer. The hand-over to the safe is linked with `p_money_transfer_id`. A cash receipt does not need a batch |
| 3 | A teller asks for the hand-over | Yes | Part 16. `request_cash_handover` lets a teller ask, from their own drawer only. The Assistant Treasurer (who now has `transfers.approve`), the Treasurer or the Administrator approves, never the person who asked |
| 4 | One rule for undoing money | Yes | Part 17. `void_requests`: ask with a reason, a different person with the approve permission decides, and both are recorded. `void_payment` and `void_payment_line` are gone |
| 5 | Receipt date of a verified member collection | No change | The receipt date stays the date it is posted or verified |
| 6 | Budget against actual by which date | By the actual date | No change needed: `v_budget_vs_actual` already goes by `entry_date` |
| 7 | What a lapsed church can still do | Yes, for 14 days | Part 18; see *No platform subscription, no use* |
| 8 | Details move with a membership transfer | Yes, only when the destination church is on the platform | Not built yet; it belongs with the membership work in a later phase |

**What changed for the app.** `reject_receipt_void` takes a reason. `close_teller_day` has new arguments (the old four-argument form is gone). `void_payment`, `void_payment_line` and a direct call of `reverse_journal_entry` are replaced by the request functions and `approve_void_request`. Money transfers have a new status, `reversed`.

## The review's other recommendations (parts 20 to 23)

Seven findings of the process flow review needed no decision and were approved together on 9 December 2026. Finding 14 (details move with a membership transfer) follows decision 8 and is built in part 42.

### Supervising tellers (finding 5, part 20)

`tellers.supervise` is its own permission. It lets a user close another teller's day, see another teller's closing position, print other tellers' receipts, and send or resend another teller's messages. `receipts.void.approve` is now only for deciding receipt voids, so a church can make a head teller who supervises without approving voids, or the other way round. The Treasurer and Administrator have both, and every existing role that had `receipts.void.approve` was given `tellers.supervise`.

### One rule for an active person (finding 13, part 20)

`people.is_active` is true when the person is not archived, has no date of death, and has the status member or non-member. The people search, giving a member login, the member's own access, self sign-up and the office's sign-up queue all read this one column.

A membership change is recorded as a row in `membership_events`, and the event sets the status: baptism, profession of faith, transfer in and reinstatement make the person a member; transfer out, removal and death set those statuses, and death also fills the date of death. The latest event by date decides, so history typed in late does not change today's status. The status of an existing person can no longer be typed in directly. A mistake is put right with `correct_membership_status(person, status, reason)`, which needs `members.manage`. New people are still entered with the status they have, which is how the members' list is loaded from a spreadsheet.

### A pledge is fulfilled when paid in full (finding 15, part 20)

A pledge's status becomes `fulfilled` by itself when the receipts against it reach the pledged amount. It goes back to `active` if a receipt is voided or the pledged amount is raised above what was paid. Nobody sets `fulfilled` by hand.

The other half of finding 15 is one word per idea on the screens. The database keeps its own words; the screens use these:

| On the screens | Means | In the database |
|---|---|---|
| Draft | Being prepared; nothing has happened to money yet | `draft` (receipts, vouchers, requests, budgets) |
| Waiting for approval | Asked for; a second person has to decide | `submitted` (expense requests), `pending_approval` (transfers, fund moves), `void_requested` (receipts), `pending` (void requests) |
| Approved | A second person agreed | `approved` |
| Done | The money has moved and is in the ledger | `issued` (receipts), `paid` (vouchers, expense requests), `posted` (transfers, fund moves, journal entries) |
| Voided | Undone after it was done, with a reversing entry | `voided` (receipts, vouchers), `reversed` (transfers, fund moves) |
| Refused | The second person said no | `rejected` |
| Withdrawn | The person who asked took it back | `cancelled` |
| Counted | A collection batch whose cash was counted by two people | `counted` (the step is `close_collection_batch`) |
| Banked | A counted batch whose deposit is approved | `deposited` |
| Closed / Reopened | A teller's day, a Sabbath, a month or a year that takes no more postings, or takes them again | `closed`, `reopened`, `open` |
| Fulfilled | A pledge paid in full | `fulfilled` |

### Year end (finding 8, part 21)

- **The next fiscal year is created automatically.** Posting anything dated after the church's last fiscal year creates the following year on the spot, so a receipt on 1 January always works. It is also created ahead of time when a month is closed, and by `create_due_fiscal_years()` for a daily job, once the last year has 92 days or fewer left (church setting `fiscal_year.create_ahead_days`; from 1 October for a calendar year). `ensure_next_fiscal_year()` does the same for the current church and can be called at sign-in. The first year is still chosen by hand, in `onboard_church` or `create_fiscal_year`.
- **`close_fiscal_year([year], notes)`** needs `ledger.close_period`, the year to have ended, every month of it closed and every earlier year closed. It posts one `year_end` journal entry dated the year's last day that moves each fund's income and expenses into that fund's fund balance account (3100), so the new year starts with income and expenses at zero. Fund balances do not change. It returns the year's income, expenses and result.
- **`reopen_fiscal_year(year, reason)`** reopens the latest closed year only and takes the year-end entry back. Then the year's last month can be reopened as usual.
- A fiscal year's status changes only through these two steps. `v_budget_vs_actual` leaves the year-end entry out.

### Church setup (finding 9, part 21)

`onboard_church(church, first_admin_user, fiscal_year_start, money_accounts)` is one call by a platform admin. It runs `setup_church`, creates the first fiscal year (1 January of the current year unless a start is given), makes the named user the church's first Administrator, and creates the money accounts given. With none given it creates a *Main safe* and a *Cash drawer 1* in the Administrator's name, which is enough to issue a first receipt. It can be run again; steps already done are skipped.

`church_setup_status([church])` is the checklist: roles, chart of accounts, funds, giving categories, a fiscal year covering today, a cash drawer with a custodian, a safe, an Administrator and a platform subscription, with `missing` and `ready_for_first_receipt`. A platform admin sees any church; a church's own Administrator sees their own.

### Expense requests (finding 12, part 22)

- **Steps.** `submit_expense_request` numbers the request (EXP-...), `approve_expense_request` and `reject_expense_request` are for a different person with `expenses.approve`, and `cancel_expense_request` is for the requester or an approver. The rules sit in the table's guard, so they also hold for a direct write.
- **Tied to its vouchers.** A voucher line names its request in `payment_lines.expense_request_id`. When the voucher is approved, and again when it is paid, the request must be approved, and the voucher plus what was already paid may not be more than the request.
- **Paid means paid in full.** A request can be paid by several vouchers. It becomes `paid` when the paid lines reach its amount. Voiding a voucher or one line sets it back to `approved`. A partly paid request cannot be cancelled.

### Reconciliation beyond receipts (finding 11, part 23)

- **The reference rule.** A transfer into or out of a bank or mobile money account needs its `reference` (slip or transaction number) before it is approved. A voucher not paid in cash needs its `reference` or `cheque_number` before it is paid; either can be filled in once on an approved or paid voucher that has none. The same reference cannot be used twice between the same two accounts, or for two vouchers from the same account.
- **Matching.** `match_statement_references(account)` marks statement lines that match a receipt, a posted transfer or a paid voucher by reference and amount. `v_document_reconciliation` shows each transfer and voucher as `reconciled`, `matched`, `amount_differs` or `not_on_statement`. `v_statement_lines_unmatched` lists what is left on the statement, in and out, and says which kind of record carries the same reference.
- **Bank charges.** `record_bank_charge(statement_line [, fund, description, entry_date])` posts a charge from its statement line to *Bank and mobile money charges*, against the local church budget unless a fund is given, and marks the line reconciled. It needs `bank.reconcile` and `ledger.post`.
- **Batches.** `link_batches_to_deposit(transfer, batches)` names the counted batches a deposit carries. They become `deposited` when the transfer is approved, and are set free if it is rejected, cancelled or deleted. `v_batch_deposits` shows each counted batch and where its money went.

## Setting up a church and its people (part 24)

Part 24 was written with the Phase 1 screens (church setup, users and members). It adds no new record; it makes the database the judge of who may change the records those screens keep, and gives the platform admin the steps that were missing.

### Permissions on the Phase 1 records

Until part 24 only the money steps checked a permission (part 15); any signed-in staff user of a church could change its people, users, roles, settings and money accounts with a direct write. Now each of these tables has a guard (`permission_guard`) that asks `has_permission` on every insert, update and delete:

| Permission | Tables |
|---|---|
| `members.manage` | `people`, `membership_events`, `parent_child`, `marriages`, `households`, `household_members`, `group_types`, `groups`, `group_roles`, `group_memberships`, `contact_points` |
| `notifications.manage` or `members.manage` | `notification_contacts`, `notification_preferences` |
| `users.manage` | `church_users`, `church_user_roles`, `roles`, `role_permissions` |
| `settings.manage` | `church_settings`, `money_accounts`, `money_account_users`, and the church's own row in `churches` |

The check applies to a direct write by the staff app for a signed-in user (`app_is_acting()`). It does not apply to a platform admin, to the platform operator (no `app.current_user_id`: migrations, imports, seeders), or inside the database's own `SECURITY DEFINER` steps such as `onboard_church` and the member app's functions, which carry their own checks. A refusal raises SQLSTATE 42501 with the wording of part 15: *You do not have permission to add or change people (members.manage)*.

Two things follow. Money accounts are set up by a user with `settings.manage` (the Administrator), no longer by the Treasurer. And a teller cannot add or change a person with a direct write; part 25 gives tellers one step for a new giver at the desk.

### Logins and invitation links

- **Creating a login** (`users` insert) needs `users.manage`, and a new login has no password.
- **Another user's login.** A user with `users.manage` may change the name, username, email and phone of a login that is a user of their church and of no other church, and may unlock any login of their church (`failed_login_count`, `locked_until`). Nothing else: nobody but its owner sets a password. One's own login is free. A login is never deleted from the app.
- **Links** (`user_tokens`). Anyone may ask for their own link (the sign-in page runs with no user set). A user with `users.manage` may make an invitation or reset link for a login of their church that serves no other church and is not a platform admin. So an Administrator of one church cannot take over a login that also serves another church or the platform; that login's owner uses *Forgot your password* instead.
- **Platform admins** are exempt from these checks, as everywhere.

### Roles

A role that comes with the system (`is_system`) cannot be renamed or deleted, and what it may do can still be adjusted, except that the Administrator role keeps `users.manage`. A church always keeps at least one active Administrator: removing the role from the last one, or ending that user's access, is refused.

### The platform admin's steps

- **`save_organization(name [, level, short_name, parent, country, id])`** adds a conference, field or other organization above the churches, or changes one.
- **`save_church(details jsonb [, church])`** adds a church or changes one. `details` holds only what is given or changed: `name`, `code`, `church_type`, `conference_id`, `email`, `phone`, `address_line1`, `address_line2`, `city`, `region`, `country_code`, `currency_code`, `timezone`, `default_language`, `is_active`. A new church needs a name and a code (2 to 40 small letters, digits and hyphens), and defaults to TZS, Africa/Dar_es_Salaam and Swahili. It gets the default platform package by itself (part 7); `onboard_church` then makes it ready for work. The currency cannot change once the church has posted to its ledger.
- **The church's own Administrator** (`settings.manage`) changes its name, address, contact details and language with a plain update of `churches`. Its code, type, conference, currency, time zone and active state are the platform admin's.
- **`church_administrators(church)`** lists who runs a church, whether each has set a password and when they last signed in, so the invitation can be sent again.
- A platform admin can read every church's row in `church_sms_sender_ids`, to answer requests with `review_sms_sender_id`.


## A teller adds a new giver at the desk (part 25)

Decided 10 December 2026: a teller can issue a receipt to someone who is not on record yet, and anyone a teller adds is noted as a visitor until the Clerk has looked at them.

- **`add_giver(first_name, last_name [, phone_mobile, gender, note])`** needs `receipts.create` (or `members.manage`) and returns the new person's id, ready for the receipt. The person has the status `non_member` and `people.is_provisional` is true, with `provisional_by` and `provisional_at` saying who added them and when. They are active, so `search_people` finds them and receipts and messages work as for anyone. Nothing else about people is opened to tellers.
- **No doubles at the desk.** A mobile phone number that an active person already has is refused, and the message names that person, so the teller chooses them instead.
- **`confirm_person(person)`** is the Clerk's step (`members.manage`): after checking and completing the details it clears the mark. Who added the person stays on record. If the visitor was already on record under another entry, the Clerk archives the new entry; a receipt already issued stays as it is.
- **`v_people_to_confirm`** is the Clerk's list: each person waiting, who added them, and how many receipts they have had since.
- The mark is set only by `add_giver`; it cannot be set by a direct write.


## The Administrator has no posting rights (part 26)

Decided 10 December 2026: money accounts are set up by the Administrator only, and the Administrator has no posting rights. Until part 26 the Administrator role held every permission but one, so whoever created users, roles and money accounts could also issue receipts, approve payments and post to the ledger.

| Role | From part 26 |
|---|---|
| Administrator | Keeps `users.manage`, `settings.manage`, `notifications.templates`, `audit.view`, `members.view`, `members.manage`, `members.portal`, `notifications.manage`, and reading with `receipts.view` and `ledger.view` (the list is `administrator_permissions()`). Loses everything else: receipts, voids, batches, teller supervision, Sabbath, month and year closes, expense requests, vouchers, transfers, moves between funds, reconciliation, remittances, budgets, journal entries, assets. |
| Assistant Treasurer | Gains `receipts.void.approve`, `payments.approve`, `funds.transfer.request`, `funds.transfer.approve` and `tellers.supervise`. |
| Pastor / Elder | Gains `receipts.void.approve`, `payments.approve` and `funds.transfer.approve`, beside `expenses.approve` and `budgets.approve`, which it already had. |
| Others | Unchanged. |

**Why two roles gain.** For approving a receipt void, a payment and its void, and a move between funds, and for supervising tellers, the Administrator was the only second person besides the Treasurer. Nobody approves what they asked for themselves (parts 15 and 17), so without a second holder those steps could not be finished. Both the Assistant Treasurer and the Elder are now a second person (decided 10 December 2026), so a church is not stuck when one of them is away or is the one who asked. Pastor and Elder are one role in the database; a church that wants only its elders to approve gives the pastor another role or makes a role of its own.

The change is made in every existing church's system roles when the part is installed, and in `seed_church_roles` for new churches.

**Church setup.** `onboard_church` no longer puts the default *Cash drawer 1* in the first Administrator's name. It is created with nobody responsible, and `church_setup_status` shows `cash_drawer_with_custodian` as missing until the Administrator has added a teller and named them for the drawer; only then is the church ready for its first receipt. A drawer already in an Administrator's name when the part is installed is left as it is; the Administrator should hand it to a teller.


## What the collections screens need (part 27)

Part 27 was written with the Phase 2 screens: issuing receipts at the teller's desk, voids, batch counts, the teller's day close with its hand-over, printing, the Sabbath close, pledges and the church's message wording. Every step those screens take was already a database step. Two things were still decided by the screen alone.

### Where a receipt's money goes

`money_account_users.can_receive` ("record receipts into it") and a drawer's custodian were kept since part 3 but never checked: any teller could record cash into another teller's drawer, or straight into the safe. Now, for a signed-in staff user:

- **Cash** goes into a cash drawer, safe or petty cash box, never into a bank or mobile money account.
- **A drawer, safe or petty cash box** takes cash only (part 54), and only from the person responsible for it (its custodian) or from a user the Administrator allowed to receive into it under Money accounts.
- **A bank or mobile money account** takes a receipt that is not cash from anyone who may issue receipts. The money is already there, and its reference is matched to the statement. A gift paid by mobile money goes into a mobile money account only, and one paid by bank transfer, deposit or cheque into a bank account only (part 56).

The check is in the receipts guard (`receipts_entry_guard`), so it holds for a direct write, for a draft moved to another account, and for `verify_member_collection`. `may_receive_into(money_account [, payment_method])` returns NULL when the signed-in user may, and otherwise the reason in words; the receipt screen uses it to offer only the accounts that will pass. A refusal raises SQLSTATE 42501: *You may not receive money into Teller 1: it is not in your name. The Administrator can allow it under Money accounts*.

### Pledge campaigns and pledges

Until part 27 any staff user of a church could change its pledge campaigns and pledges with a direct write.

| Permission | What it allows |
|---|---|
| `pledges.manage` (new; Treasurer and Assistant Treasurer) | Add, change and remove pledge campaigns |
| `pledges.manage` or `receipts.create` | Record, change and withdraw a pledge. `receipts.create` is what `confirm_pledge` already asks for, so a teller can write down a pledge made at the desk |

The member app's own steps (part 14) and the database marking a pledge fulfilled (part 20) are not affected. A church can give `pledges.manage` to another role under Users and roles.

### What the screens call, step by step

| On the screen | In the database |
|---|---|
| Issue a receipt | insert `receipts` and `receipt_lines` as a draft and `post_receipt` in one transaction, so no draft is ever left behind |
| Systematic giving | the screen writes two lines, half to `TITHE` and half to `COMBINED` |
| Add a giver who is not on record | `add_giver` (part 25) |
| Ask for, approve, refuse a void | `request_receipt_void`, `approve_receipt_void`, `reject_receipt_void` |
| Open and count a batch | insert `collection_batches`; `close_collection_batch` |
| Hand the cash to the safe | `request_cash_handover`; `approve_money_transfer` by someone else; `reject_money_transfer` with a reason, or `cancel_money_transfer` by the teller (part 28) |
| Close the teller's day | `teller_closing_position`, `close_teller_day` |
| Send a message early, send it again | `release_held_notifications`, `resend_notification` |
| Print | `print_receipt`, `create_receipt_print_run`, `v_receipt_print_items`, `v_receipt_line_shares` |
| Move a receipt to another Sabbath | `move_receipt_report_date` |
| Close and reopen a Sabbath | `v_sabbath_reports`, `v_sabbath_close_blockers`, `open_teller_days`, `close_sabbath`, `reopen_sabbath` |
| The church's message wording | `notification_templates` rows of the church, guarded by `notifications.templates` |


## What the banking screens need (part 28)

Part 28 was written with the Phase 3 screens: money between the safe and the bank under two-person control, and the statement of each money account. Asking, approving and reversing a transfer were already database steps (parts 5, 15, 17 and 23).

- **The Elder approves transfers too.** Part 26 made the Pastor / Elder role a second person for receipt voids, payments and moves between funds, but not for transfers between money accounts. The role now holds `transfers.approve`, so the Treasurer, the Assistant Treasurer and the Elder can each be the second person. It does not hold `transfers.create`: an elder approves, refuses and reverses, and does not ask. The same permission lets an elder receive a teller's hand-over. The Administrator still holds neither.
- **Refusing and withdrawing are on record.** `reject_money_transfer(id, reason)` needs `transfers.approve` and a reason, and is not for the person who asked. `cancel_money_transfer(id [, note])` is for the person who asked. The transfer keeps `decided_by`, `decided_at` and `decision_note`; the guard asks for the reason on a direct write as well.
- **A deposit goes to the bank and a withdrawal comes from it.** A `bank_deposit` leaves a drawer, safe or petty cash box for a bank or mobile money account; a `bank_withdrawal` goes the other way. The guard checks it.
- **`request_money_transfer(kind, from, to, amount [, reference, description, date, batches])`** is the step the screen calls. It refuses at once to ask for more than the source holds after what is already waiting to leave it (`money_account_waiting_out`), and names the counted batches a deposit carries. `set_money_transfer_reference(id, reference)` adds the slip number later; a bank or mobile money transfer cannot be approved without it (part 23).
- **A reversed deposit gives its batches back.** A batch is marked deposited when its deposit is approved (part 23). When that deposit is reversed, the batch goes back to counted and is free for the deposit that is really made.
- **The statement of a money account.** `money_account_statement(account [, from, to])` lists every movement, oldest first: what it was, its receipt, transfer or voucher number, the reference, the other account of a transfer, money in, money out and the balance before and after. `money_account_balance_on(account, date)` gives the opening and closing figures. Both ask `may_see_money_account(account)`: `ledger.view`, `transfers.create` or `transfers.approve`, or the account is in the user's name, or the Administrator let the user see it. A teller therefore reads their own drawer and no other account.
- **`v_money_transfers`** lists transfers with account names, who asked, approved, refused or withdrew, and the latest reversal request.

| On the screen | In the database |
|---|---|
| Ask for a deposit or a withdrawal | `request_money_transfer` |
| Add the slip number | `set_money_transfer_reference` |
| Approve, refuse, withdraw | `approve_money_transfer`, `reject_money_transfer`, `cancel_money_transfer` |
| Ask to reverse; approve, refuse, withdraw the reversal | `request_money_transfer_reversal`; `approve_void_request`, `reject_void_request`, `cancel_void_request` |
| What each account holds | `money_account_balance`, `money_account_waiting_out` |
| Account statement | `money_account_statement`, `money_account_balance_on`, `may_see_money_account` |


## English and Swahili (part 29)

The screens are in English and Swahili. The wording of the screens is the app's (`lang/sw.json`, see `docs/languages.md`); what the database keeps is who reads which language, and the names and wording that reach a giver.

- **The church's language** is `churches.default_language` (part 2), now held to `en` or `sw`. It is the language of the church's messages (part 6), of its paper receipts, and of the screens of a user who has not chosen. The Administrator changes it under Church settings; the platform admin with `save_church`.
- **A user's own language** is `users.language`; NULL follows the church. `set_my_language('sw' | 'en' | NULL)` sets one's own, and `my_language()` answers what the app should show: the user's choice, else the current church's language, else English. Nobody sets it for someone else (`users_guard`, part 24).
- **A giver's language for messages** is still `notification_preferences.language` (part 6), which overrides the church's.
- **Swahili email wording** is built in now. Part 6 had Swahili for SMS only, so a Swahili church's emails went out in English. `render_notification` prefers the asked language over the church's own wording in another language, so a Swahili church words its Swahili messages.
- **Swahili names of the standard giving and funds.** Messages and paper receipts print `coalesce(name_local, name)` (parts 6 and 8). `standard_local_name(language, 'giving' | 'fund', code)` holds the Swahili of the names `setup_church` gives every church (Zaka, Sadaka ya pamoja, Sadaka za Konferensi ...). They are filled in for a church that is set up as a Swahili church, and for one whose language is changed to Swahili (`fill_local_names`). A name the church wrote itself is never replaced, and an English church's are left empty.
- The messages the database raises stay in English in the SQL. The app shows them in Swahili from `lang/sw/refusals.php`, which lists each message as the part writes it; a part that adds a message adds its Swahili there.

| On the screen | In the database |
|---|---|
| The English / Kiswahili switch | `set_my_language`, `my_language` |
| Church settings: language of the church | `churches.default_language`; `fill_local_names` runs by itself |


## What the paying-out screens need (part 30)

Written with the Phase 4 screens (expense requests, payment vouchers, the void of a payment, the remittance). The steps were in parts 5, 12, 15, 17, 22 and 23; this part adds what the screens still lacked. Nothing changes in who may do what: preparing a voucher needs `payments.create` (`remittances.manage` for a remittance), approving and voiding need `payments.approve`, deciding an expense request needs `expenses.approve`, and nobody approves what they prepared or asked for. The Administrator holds none of these (part 26).

- **Payees, expense categories and voucher lines ask for a permission.** Until now any user of the church could write them. A payee is added or changed with `payments.create` or `remittances.manage`; an expense category with `settings.manage` or `ledger.post` (the Administrator, who sets the church up, or the Treasurer), and it must point at an expense account that is not a heading; a voucher line with what preparing the voucher itself needs.
- **Asking for an expense is one step.** `request_expense` writes the request with its lines (`[{"category_id", "amount", "description"}]`), makes the total the sum of the lines and submits it, so it is numbered and waits for a second person. A request names a church fund: conference money (tithe, conference offerings) is remitted, not spent.
- **Preparing a voucher is one step.** `prepare_payment_voucher` takes the approved requests it pays and how much of each (`[{"expense_request_id", "amount"}]`). It writes the voucher's lines on the ledger accounts of each request's own categories, in the request's order, and leaves the voucher waiting for approval (`pending_approval`). It refuses at once a request that is not approved and an amount above `expense_request_uncommitted(request)`: what is left of the request after every standing voucher, **waiting ones included**, so two vouchers cannot be prepared for the same money. The rule that a paid amount never passes the request (part 22) still holds at approval and at payment.
- **The way of paying fits the account** (`payment_method_problem`): cash from a drawer, safe or petty cash box; a cheque or bank transfer from a bank account; mobile money from a mobile money account. A cheque carries its number when it is prepared.
- **A voucher can be sent back.** `return_payment_voucher(id, reason)` sends a waiting voucher back to its preparer (status `draft`), and `withdraw_payment_approval(id, reason)` does the same to an approved one that is not yet paid; both are written in `approval_actions` as `returned`. The guard lets someone with `payments.approve` do the first without the permission to prepare. The preparer sends it again with `resend_payment_voucher(id)` or discards it with `discard_payment_voucher(id)`; a voucher that is approved or paid is never discarded.
- **Paying.** `pay_payment_voucher(id [, reference, cheque number])` records the slip, transaction or cheque number if the voucher has none yet and calls `post_payment`, with all its checks: the fund's balance may not go below zero, the fund must hold the money in the paying account, and a payment not in cash needs its reference (part 23).
- **The remittance.** `v_remittance_owed` gives per conference fund what is owed (`v_remittance_due`), the conference it goes to and what is already on a remittance that is not yet paid. `prepare_remittance` takes the funds and amounts (`[{"fund_id", "amount"}]`) and the period covered, refuses more than is owed after what is waiting, clears each fund's own *Due to Conference* account (`funds.default_account_id`), names the conference as the payee (adding it to `payees` the first time) and leaves the voucher waiting. From there it is a voucher like any other.
- **`v_payments`** is a voucher with the names the screens show: the account, the payee, who prepared, approved and paid it, the requests it pays, what still stands after voids, why it came back while it is with its preparer, and the void request that is waiting, if any.

| On the screen | In the database |
|---|---|
| Ask for an expense | `request_expense` |
| Approve, refuse, withdraw or cancel a request | `approve_expense_request`, `reject_expense_request`, `cancel_expense_request` |
| Prepare a voucher | `prepare_payment_voucher`, `expense_request_uncommitted` |
| Approve, send back, withdraw the approval | `approve_payment`, `return_payment_voucher`, `withdraw_payment_approval` |
| Send again, discard | `resend_payment_voucher`, `discard_payment_voucher` |
| Pay | `pay_payment_voucher` |
| Ask to void a voucher or one line; approve, refuse, withdraw the void | `request_payment_void`, `request_payment_line_void`; `approve_void_request`, `reject_void_request`, `cancel_void_request` |
| What is owed to the conference; prepare a remittance | `v_remittance_owed`, `prepare_remittance` |
| Fund balances and a fund's statement | `v_fund_balances`, `v_fund_statement` |
| Payees and expense categories | the tables themselves, guarded by `permission_guard` |


## Going live and closing the month (part 31)

Written with the Phase 5 screens: opening balances, the month close, the year end, the Treasurer report and current balances. Closing and reopening a month (part 16) and a year (part 21) were already database steps, and stay as they were.

### Opening balances

A church that starts on the system brings its balances from its own books. Nothing is migrated: the figures are typed and the Treasurer signs them off.

- **One statement per church** (`opening_balances`, with its `opening_balance_lines`): how much of each fund is in each money account on the starting date. The app can read the two tables and cannot write them; every change is one of the three steps below.
- **`save_opening_balances(as_of_date, lines [, notes])`** types the figures (`[{"fund_id", "money_account_id", "amount"}]`) and replaces what was typed before. It needs `opening_balances.enter` (or `opening_balances.sign_off`). The date must be in an open month. Nothing reaches the ledger while the statement is a draft.
- **`sign_off_opening_balances()`** needs `opening_balances.sign_off` and posts one `opening_balance` journal entry dated the starting date. Each line debits its money account for its fund. A church fund is credited to *Opening balance equity* (3900). A conference fund (tithe, conference offerings) is credited to its own *Due to Conference* account, so what the church held for the conference on the starting date shows in `v_remittance_owed` and can be remitted.
- **A fund may start below zero**, as the church's books have it (it then cannot spend until money comes in; see *Fund protection*). **A money account may not**: the sign-off refuses a drawer, safe or bank account whose total is below zero.
- **`reopen_opening_balances(reason)`** needs `opening_balances.sign_off` and a reason. It reverses the entry on its own date and makes the statement a draft again, so a wrong figure is corrected and signed off again. `times_signed_off`, who reopened it and why are kept; the audit log has every version.
- **A church that starts with nothing** (part 50): `sign_off_nil_opening_balances(as_of_date [, notes])` needs `opening_balances.sign_off`, sets `nil_balances` and posts no entry. It refuses while figures are typed. `sign_off_opening_balances()` still asks for at least one figure.
- **Only this way.** `journal_posting_check` no longer lets an `opening_balance` entry through with `ledger.post`: it is posted only by the sign-off and reversed only by the reopening (`reverse_manual_entry` refuses it).
- **Permissions.** `opening_balances.enter` and `opening_balances.sign_off` are new. The Treasurer role holds both; a church lets someone else type the figures under Users and roles. The same person may type and sign off: the figures come from books the Treasurer answers for, and who typed them last and who signed are both recorded.
- **`v_opening_balances`** is the statement with names, the entry number and its total.

### The month close and the year end, for the screen

- **`v_accounting_periods`** gives each month with its fiscal year, who closed and reopened it, the month's last Sabbath, `close_blocker` (`not_ended`, `earlier_month`, `sabbath_open` or NULL: the checks of part 16's guard, in its order) and `can_reopen` (the latest closed month of an open year).
- **`accounting_period_open_work(period)`** counts what is dated in the month and not finished: transfers and moves between funds waiting for approval, vouchers not paid, batches not counted, receipts waiting for a void decision. A transfer is posted on its own date when it is approved and a voucher on its own date when it is paid, so once the month is closed they cannot be finished as they stand. The screen shows them before the close; they do not stop it.
- **`v_fiscal_years`** gives each year with who closed and reopened it, the year-end entry, `open_months`, `close_blocker` (`not_ended`, `earlier_year`, `months_open`) and `can_reopen`.
- The app's daily job calls `create_due_fiscal_years()` (part 21), and the month close screen calls `ensure_next_fiscal_year()`, so the next year is there to be seen before 1 January. A posting dated in a new year still creates it by itself.

### The Treasurer report and current balances

- **`treasurer_report(from, to)`** needs `ledger.view`. It goes by Sabbath (`report_date`), like every church report, and returns the Sabbaths of the period and, per fund: `held_at_start`, `by_sabbath` (what was collected on each Sabbath, with voids taken off on the Sabbath they are reported), `collected`, `paid_out` (payments and remittances, less their voids), `other` (moves between funds, entries made by hand) and `held_at_end`. Held at the start plus collected, less paid out, plus other, is held at the end, and for a period that reaches today the end is the fund's balance. Opening balances signed off inside the period count as held at the start, so a church's first report starts from its own books. `closed_through` is the last closed Sabbath, so the screen can mark the Sabbaths that may still change.
- **`current_balances([date])`** needs `ledger.view`. It gives what each fund holds and what is in each money account at the end of a day (today by default), by the actual date. The two totals are the same money; `other_assets` is anything held outside the money accounts.
- **`go_live_status()`** is the list of what a church needs before its first real day: people on record, staff who have no password or no role yet, drawers with a teller, the safe, bank accounts, the fiscal year, the subscription and the opening balances. For `settings.manage`, `users.manage` and the two opening balance permissions.

| On the screen | In the database |
|---|---|
| Type the opening balances; sign off; reopen | `save_opening_balances`; `sign_off_opening_balances`; `reopen_opening_balances`; `v_opening_balances` |
| Month close: the list, what stands in the way, what is unfinished | `v_accounting_periods`, `accounting_period_open_work` |
| Close and reopen a month | `close_accounting_period`, `reopen_accounting_period` (part 16) |
| Close and reopen a year | `v_fiscal_years`, `close_fiscal_year`, `reopen_fiscal_year` (part 21) |
| Treasurer report | `treasurer_report` |
| Current balances | `current_balances` |
| Ready to start | `go_live_status` |


## What the payer float and fund move screens need (part 32)

Giving a float, paying from it, taking back what is left, and moving money between funds were already database steps (parts 12, 15, 17 and 28). Part 32 adds what the screens showed was missing. Nothing changes in who may do what.

### A float goes to a payer, and is the church's own money

- **Its accounts.** `money_transfer_kind_problem` now also ties the two float kinds down: a `float_issue` leaves a safe, a bank account or a mobile money account for a drawer or petty cash box that has a person in charge (`custodian_user_id`: the payer), and a `float_return` goes back to a safe, a bank account or a mobile money account. The Administrator names the payer under Money accounts.
- **`request_float(from, payer account, amount [, note, date, reference])`** is the one step the screen calls. It needs `transfers.create` and is approved by someone else with `approve_money_transfer` (`transfers.approve`).
- **Never the conference's money.** A transfer takes a share of every fund its source holds, so until now a float took a share of the tithe and the conference offerings in the safe with it. A float now takes its shares from the church's own funds only (`money_account_fund_shares(account, amount, own only)`), and one for more than the source holds of the church's own money (`money_account_cash(account, true)`) is refused, when it is asked for and again when it is approved. Money held for the conference stays where it is until it is remitted.

### A payment from a float takes the money of the fund it is charged to

Part 12 let one float be spent across departments by letting a department go below zero inside the payer's drawer. The cash then stayed marked as the wrong funds' money for good: what the float carried of fund A was spent for fund B, the drawer kept A's share with B below zero beside it, and the account the float came from kept less of A and more of B than they really had. With every float the marks drifted further from the truth, and the check of a fund's cash in the paying account (*Fund protection*) would in time have refused payments a fund could afford.

`post_payment` now settles a payment from a float in the same journal entry:

1. the float's own shares for the amount paid go back to the account the float came from (in proportion to what the drawer holds per fund);
2. the same amount of each charged fund's money comes out of that account into the drawer;
3. the payment's own lines spend it there, as before.

The drawer loses the cash, the charged fund loses the money, the account the float came from keeps its total, and every other fund's cash is where it was. What is left in the drawer is still split as the float came, so `return_float` sends it back as it came. The limits are unchanged: what the float has left, and the charged fund's own balance (no fund goes below zero). `post_payment` also refuses a voucher for more than the drawer holds. A payment that is not from a float posts exactly as before.

A voided line of a float payment puts the cash back in the drawer as the charged fund's money, and the float has that much more left; it goes back with the rest.

### Paying from a float

- **`prepare_float_payment(float, lines [, payee, note, date])`** prepares a cash voucher from the float's drawer for approved expense requests (the same lines as `prepare_payment_voucher`) and names the float on it. It needs `payments.create`. The voucher is approved by a second person and paid like any other.
- **`float_uncommitted(float [, except])`** is what is left of a float after the vouchers already waiting on it (draft, waiting for approval, approved). `prepare_float_payment` refuses more than that at once; the final limit is still checked when the voucher is paid.
- **`v_payer_floats`** gains, at the end: the account the float came from, its note, who asked and who approved, `vouchers_waiting`, and `free_to_use` (outstanding less returns and vouchers that are waiting). **`v_payments`** gains `float_transfer_id` and `float_number`.

### Moving money between funds

- **`request_fund_transfer`** (same parameters) now refuses at once what used to come out only at the approval: a date after today, the same fund twice, a fund or money account that is not in use, a missing reason, and more than the fund holds in that money account after what is already waiting to leave it (`fund_transfer_waiting_out`).
- **`reject_fund_transfer`** asks for a reason and is not for the person who asked, who withdraws the request instead (`cancel_fund_transfer`).
- **`v_fund_transfers`** is the list for the screen: the funds and the account by name, who asked and approved, who refused and why (from the approval trail), and the reversal request that is waiting or was approved.

| On the screen | In the database |
|---|---|
| Give a float; approve, refuse, withdraw | `request_float`; `approve_money_transfer`, `reject_money_transfer`, `cancel_money_transfer` |
| Pay a voucher from a float | `prepare_float_payment` → `approve_payment` → `pay_payment_voucher` |
| Take back what is left | `return_float` → `approve_money_transfer` |
| Floats, their vouchers and returns | `v_payer_floats`, `v_payments` (by `float_transfer_id`), `v_money_transfers` |
| Ask to move money between funds; approve, refuse, withdraw | `request_fund_transfer`; `approve_fund_transfer`, `reject_fund_transfer`, `cancel_fund_transfer` |
| Reverse a posted move | `request_fund_transfer_reversal` → `approve_void_request` (part 17) |
| The moves | `v_fund_transfers` |

## Loading and matching a statement (part 34)

Part 34 was written with the Reconciliation screen and the first two real layouts: a bank's Excel statement and the M-Pesa statement of a till. Statement lines, matching by reference and the bank charge were already there (parts 5, 8 and 23).

- **The database does not know any bank's file.** The screen reads the file (`app/Banking/Statements`, one class per layout) and hands over, for each line, `date`, `value_date`, `description`, `reference`, `amount` (+ in, - out) and `balance`. A new bank or operator is a new class there and nothing here.
- **`load_statement(money_account, lines, format [, file_name, account_number, period_from, period_to, opening_balance, closing_balance])`** needs `bank.reconcile` and a bank or mobile money account. A statement that names another account number than `money_accounts.account_number` is refused (both must be digits; a masked number is not compared). When the opening and closing balance are given, the lines must add up to them. A line dated after today or with no amount is refused. A line already loaded (same account, date, reference as letters and digits, amount and `occurrence`) is left alone, so statements may overlap; two lines of one day with the same reference and amount are occurrence 1 and 2. It then runs `match_statement_references` and returns `{"import_id", "lines", "new_lines", "already_loaded", "matched"}`.
- **`statement_imports`** records each load: who, when, the file, the period, the balances, how many lines were new and matched. `v_statement_imports` adds how its lines stand now. `remove_statement_load(import)` takes a load back while none of its lines is matched: for a statement loaded into the wrong account.
- **A statement line is the bank's word.** A trigger keeps its date, description, reference, amount and balance from changing and a matched line from being deleted, and inserting or changing lines needs `bank.reconcile` on the table itself.
- **Matching.** `match_statement_references(account)` works in three passes, always with the same amount: a receipt with the same reference; a transfer or voucher with the same reference; then a *close* reference (`reference_close`): the same number with or without leading zeros, what was typed found inside the bank's reference or description, or the bank's reference inside what was typed (six characters or more). The third pass marks a line only when exactly one record fits it and it is the only line that fits the record. `statement_lines.matched_how` says how: `reference`, `close_reference`, `confirmed` or `charge`.
- **By hand.** `statement_line_candidates(line [, days])` lists up to ten records of the same amount on the account that are not on a statement yet: a close reference first, then those dated within ten days. `match_statement_line(line, journal_entry)` is the user saying which it is; the amounts must be the same. `unmatch_statement_line(line, reason)` undoes a match and keeps the reason in `note`; a line recorded as a charge keeps its match.
- **Set aside.** `set_statement_line_aside(line, reason)`, `restore_statement_line(line)` and `set_statement_lines_aside(account, before, reason)` for everything unmatched before a date: the months of a statement from before the church's opening balances. A line set aside is not matched and takes no charge.
- **Bank charges.** `record_bank_charge` is as in part 23, and now refuses in plain words a fund that does not hold the charge. A line may share its reference with a transfer that is already matched to its own line: M-Pesa gives a settlement to the bank and its charge the same code.
- **Does the bank agree with the books.** `statement_reconciliation(account [, as_of])` returns the statement's balance and the ledger's on the date, their difference, the statement lines not matched (`not_in_books`, and of those `set_aside`), the ledger entries on the account that no line is matched to (`not_on_statement`; `ledger_not_on_statement(account, from, to)` lists them), the difference there already was before the first line (`start_difference`) and what is left (`unexplained`, zero when everything is accounted for). `v_bank_records` lists what a statement is matched to (receipts paid into the account, transfers, vouchers) with `on_statement`; `v_statement_lines` lists the lines with what each is matched to.

| On the Reconciliation screen | The database |
|---|---|
| Load a statement | `load_statement` |
| The lines, and what each is matched to | `v_statement_lines`, `statement_line_candidates` |
| "This is it", undo a match | `match_statement_line`, `unmatch_statement_line` |
| Record as a charge | `record_bank_charge` |
| Set aside, bring back | `set_statement_line_aside`, `set_statement_lines_aside`, `restore_statement_line` |
| Match again | `match_statement_references` |
| Does the bank agree with the books | `statement_reconciliation`, `ledger_not_on_statement` |
| Statements loaded, remove one | `v_statement_imports`, `remove_statement_load` |
| Which column is which, for a bank Ghala does not know | `statement_layouts`, `save_statement_layout`, `forget_statement_layout` (part 35) |

### A statement from any other bank (part 35)

The screen knows two layouts by itself. For any other bank or operator the Treasurer says, once, which heading of the file is which column, and the lines then go through the same `load_statement` with the format `mapped`. The database keeps only that choice:

- **`statement_layouts`**: one row for each bank or mobile money account, `columns` being what Ghala calls a column and its heading in the file, for example `{"date": "Txn Date", "money_in": "Deposits", "money_out": "Withdrawals", "reference": "Cheque No", "balance": "Running Bal"}`.
- **`save_statement_layout(account, columns)`** needs `bank.reconcile`. The date must be there, and the amounts: `money_in` and `money_out`, or one `amount` column (with `dr_cr` beside it where the file has one). `value_date`, `description`, `reference` and `balance` may be there. An empty choice is left out and an unknown column is refused. Saving again replaces the choice.
- **`forget_statement_layout(account)`** removes it, and the next statement asks again.

## The reports and the budgets (part 36)

Written with the Phase 6 screens. Every figure of a report is worked out by a database function that checks the permission itself; the screen, the Excel file and the PDF only lay it out (`app/Reports`).

### Collections, by Sabbath

- **`v_collection_moves`** is what every collection report adds up: one row for each line of each receipt that was issued, on the Sabbath it is reported, and one more row, below zero, for each line of a voided receipt, on the Sabbath its void is reported. So a closed Sabbath never changes, and the reports agree with `v_sabbath_reports` and `treasurer_report`.
- **`collection_summary(from, to)`**: per giving category, what was collected on each Sabbath of the period (`by_sabbath`), `received`, `voided`, `total` and the number of receipts. Needs `ledger.view`.
- **`cash_collection_summary(from, to)`**: per Sabbath and per drawer or account that received the money, the amount per way of paying (cash, mobile money, bank, cheque ...). Needs `ledger.view`.
- **`collection_receipts(from, to)`** returns one row per receipt reported in the period: number, actual date, Sabbath, member number and giver, amount, way of paying and its reference, the account that received it, the teller, the status, and for a voided receipt the Sabbath its void is reported on. **`collection_lines(from, to)`** returns one row per receipt line, with the giving category and the pledge. Both name the givers, so they need `ledger.view` and `receipts.view`.
- A period is a year at most (`report_period_check`).

### The Treasurer report in full, stewardship, departments

- **`treasurer_report_details(from, to)`** adds to part 31's `treasurer_report`: `expenses` (what the period's entries put on each expense account, per fund; the year-end entry is left out) and `remittances` (each remittance voucher posted in the period, and one voided in it, with the amount per fund). What is still owed to the conference is `held_at_end` of the conference funds in `treasurer_report`.
- **`stewardship_report(from, to)`** needs `ledger.view` and `receipts.view`. A month is the Sabbaths that fall in it. Per month: `tithe_payers`, `new_tithe_payers` (their first tithe ever), `lapsed_tithe_payers` (returned tithe the month before and not this month), `tithe`, `other` giving and `givers`. Per person: tithe per month, tithe, other giving. `members` is the active members on the roll and `members_with_tithe` those of them who returned tithe in the period. Only giving in a person's own name is counted, and a voided receipt not at all.
- **`department_totals(from, to)`**: each of the church's own funds with its department (`funds.owner_group_id`): held at the start, collected, paid out, other, held at the end. The figures are `treasurer_report`'s.

### Budgets

- **Who entered it.** `budgets` gains `created_by`, `created_at` and `copied_from_id`. The guard of part 15 now also refuses an approval by the person who entered the budget (*You entered this budget yourself; someone else approves it*), on the table as well as in the step.
- **`save_budget(id, fiscal year, name, lines [, notes])`** needs `budgets.manage`. With no id it starts a draft: version 1, or the next version when the year already has a budget of that name; only one draft of a name at a time. With an id it replaces the name, the notes and all the lines of that draft. A line is `{"account_id", "fund_id", "group_id" or null, "amount", "notes"}`: an income or expense account that is in use (not a heading), one of the church's own funds (money held for the conference is not budgeted), an amount above zero (a line of zero is left out), and no account, fund and department twice.
- **`approve_budget(id [, board vote date, business meeting date, notes])`** needs `budgets.approve` and someone other than the person who entered it. The budget must have lines, and a vote cannot be dated after today. The version of the same name that was in force becomes `superseded` in the same step.
- **`copy_budget(id [, fiscal year, name])`** starts a new draft with the lines of any budget: the next version of the same budget, or with another year the first draft of that year. Lines on an account or fund no longer in use are left out. **`delete_budget(id)`** deletes a draft.
- **`v_budgets`**: each budget with its year, who entered and approved it, the number of lines, the income and expenses budgeted, and `is_latest`.
- **`budget_report(id [, as of])`** is budget against actual for any version, a draft too, by the actual date (decision 6), from the first day of the year to `as of` (today, or the year's last day when that is earlier). Per line: `budgeted`, `budget_to_date` (the share of the year that has passed), `actual`, `left` and `percent`. A line with no department counts everything on its account and fund that a line with a department does not count. `no_line` is what was earned or spent on the church's own funds with no budget line. The year-end entry is left out. For `budgets.manage`, `budgets.approve` or `ledger.view`.

### Month by month, and the conference's goals (part 37)

Asked for when the Phase 6 screens were shown.

- **A budget line month by month.** A line of `save_budget` may carry `"months": [..]`, one amount for each month of the fiscal year in order; the line's amount for the year is then their sum and the months are kept in `budget_line_periods`. A line without months is one amount for the year, split into equal monthly portions (`equal_portion`; the last month takes the cents that do not divide). `v_budget_line_months` gives every line's figure for every month, typed or split. `copy_budget` carries the months.
- **`budget_report`** compares month by month. `budget_to_date` is the budget of the months up to and including the month of the day asked for (part 36 took the share of the year's days). Each line has `by_month` and `months`; `months` at the top gives, per month, `income_budget`, `income_actual`, `expense_budget` and `expense_actual` (no actual for a month not reached yet). The actual of a month counts everything earned or spent on the church's own funds, with or without a budget line.
- **The conference's goals.** The conference gives a church goals for tithe and for offerings. That money is held for the conference and sent on, so it is not budgeted; the goals are kept beside the budget in `conference_goals`: one for a fiscal year and a conference fund, for the year or month by month (the same rule). `save_conference_goals(fiscal year, goals)` replaces all the goals of the year in one step and needs `budgets.manage`; a fund left out or given no amount has no goal. There is no approval: a goal is the conference's word, and who set it and when is recorded. The table itself asks for the same permission.
- **`conference_goals_report(fiscal year [, as of])`**, for `budgets.manage`, `budgets.approve` or `ledger.view`: per conference fund the `goal`, `goal_to_date`, `collected` (receipts less voids posted to the fund, by the actual date like the budget), `left`, `percent`, and `months` with the goal and what was collected in each.
- **A new church works in Swahili**: `churches.default_language` defaults to `sw`. Existing churches keep their language.

| On the screen | In the database |
|---|---|
| Reports 1, 2: collection summary, cash collection summary | `collection_summary`, `cash_collection_summary` |
| Reports 3, 7: daily collection, detailed collections | `collection_receipts`, `collection_lines` |
| Report 4: Treasurer report | `treasurer_report` (part 31), `treasurer_report_details` |
| Report 5: stewardship report | `stewardship_report` |
| Report 6: department totals | `department_totals` |
| Report 8: print receipts for a period | `create_receipt_print_run` (part 8) |
| Report 9: current balances | `current_balances` (part 31) |
| Report 10: a member's giving statement | `member_statement` (part 13) |
| Budgets: enter, approve, new version, delete | `save_budget`, `approve_budget`, `copy_budget`, `delete_budget`, `v_budgets` |
| Budget against actual, month by month | `budget_report`, `v_budget_line_months` |
| Conference goals: set them, compare with what was collected | `save_conference_goals`, `conference_goals_report` |

## What the member app's screens need (part 38)

Written with the Phase 7 screens: the member app (a PWA under `/m`, `docs/member-app.md` in the repository) and the staff screens that answer it. Parts 9, 10, 11, 13 and 14 already held the member's own records and steps; this part adds what the screens showed was missing. Everything here for the member is granted to `member_app` only.

- **`signup_churches()`** lists the active churches that take sign-ups in the app (code, name, language), for the member to choose from before they are signed in. A church with `member_portal.self_signup` = false, or with no platform subscription, is not listed.
- **A forgotten password.** A member's login has no email, so they set a new password with a code on their phone. `request_member_password_reset(phone)` always returns a request id. A code is made only when the number is the username of an active login that is a member somewhere and is not staff of any church or a platform admin (staff use the reset link by email), within the limits of sign-up codes (3 an hour, 6 a day for a number). `reset_member_password(request, code, password hash)` answers `password_set`, `wrong_code` (5 tries), `expired` or `locked`, and on success sets the hash and clears the lock. The code is a row of `member_signup_requests` with `purpose = 'password_reset'`, so `claim_signup_sms` sends it, its text is wiped once sent, and the platform pays. `verify_member_signup` does not take a reset code, and `v_member_signup_requests` shows sign-ups only.
- **`member_frame()`** returns one row for the signed-in member in the current church, or none: the church's name, currency, time zone and today's date, the language (the login's own, else the church's), `access` (`church_access`), the member's name and number, `can_edit_contact`, `unread_messages` and `pending_collections`.
- **`update_my_contact(preferred name, email, other phone, address line 1, address line 2, city, region, postal code, wants a paper receipt)`** sets each value as given (empty clears it) on the member's own record. It never changes `phone_mobile`, the names, the date of birth or the membership. It is refused when the church's setting `member_portal.edit_contact` is false, and while the church's subscription has lapsed. When something changed, a system message in the member's chat names what (*Contact details changed in the member app: email, other phone.*), so the office sees it in its inbox; the audit log has the old and new values under the member's login.
- **`v_member_logins`** is the office's list: each member login with the person, the username it signs in with, when it was last used, its status and source, and who gave it. It shows rows only to a user with `members.portal` in the current church.
- **`v_my_pledges`** gains `campaign_id` and `category_id`, so a gift entered in the app can be put towards a pledge on a line of the right giving category.
- **`v_my_groups`** called `church_today()`, which runs with the reader's rights and reads `churches`; the member app reads no table, so the view failed for every member. The church's date is now worked out inside the view.

| On the screen | In the database |
|---|---|
| Member app: join | `signup_churches`, `request_member_signup`, `verify_member_signup` (part 11) |
| Member app: forgotten password | `request_member_password_reset`, `reset_member_password` |
| Member app: every screen's frame, home | `member_frame`, `my_statement` (part 13), `v_my_receipts`, `v_my_pledges` |
| Member app: give | `v_my_giving_categories`, `submit_my_collection`, `cancel_my_collection`, `v_my_collections` (part 9) |
| Member app: my giving and its PDF | `my_statement` (part 13) |
| Member app: pledges | `v_my_campaigns`, `make_my_pledge`, `change_my_pledge` (parts 14 and 19) |
| Member app: chat | `v_my_messages`, `send_my_message`, `mark_my_conversation_read` (part 10) |
| Member app: own details | `v_my_profile`, `v_my_groups`, `update_my_contact` |
| Staff: gifts sent by members | `v_member_collections`, `verify_member_collection`, `reject_member_collection` (part 9), `may_receive_into` (part 27) |
| Staff: chat with members | `v_member_inbox`, `v_member_messages`, `open_member_conversation`, `reply_to_member`, `set_member_conversation`, `mark_member_conversation_read` (part 10); a receipt from a message: `receipts.member_message_id` |
| Staff: member app sign-ups | `v_member_signup_requests`, `complete_member_signup`, `reject_member_signup` (part 11), `v_member_logins`, `set_member_login_status` (part 9) |

Not in the database: a message to the member's phone when the office replies. The app shows the unread count; see `docs/member-app.md` for the two ways to add it.

## The audit log (part 39)

`audit_log` has held every insert, change and delete of an audited table since part 2: the row before and after, who did it (`app.current_user_id`), when, and from which address. Part 39 is what the Audit log screen needs.

- **Who reads it.** The table's policy now asks for `audit.view` as well as the church, so a staff login without it reads no row, whatever it queries. The Administrator, Treasurer and Auditor roles hold the permission.
- **`audit_trail(from, to [, table, user, action, row, search, before, limit])`** returns the lines of a period (370 days at most, by the church's own days), newest first: `user_name`, `table_name`, `row_id`, `action` (`INSERT`, `UPDATE`, `DELETE`), and for a change `changed`: only the fields that changed, each as `{"old": ..., "new": ...}`, without the fields every write touches (`updated_at` and the like). `old_data` and `new_data` are the whole row. `search` looks for a text anywhere in the row; `before` pages back from a line's id; `limit` is 100 unless given, 5,000 at most.
- **Never a secret.** A field whose name says it is a password, hash, token or secret is given as `***` in `changed`, `old_data` and `new_data` (`audit_secret_field`, `audit_shown`, `audit_changed`).
- **`audit_trail_tables(from, to)`** and **`audit_trail_users(from, to)`** give the tables and the people with lines in a period, with how many, for the screen's lists.

## Platform billing (part 40)

Part 7 recorded which church has which service and until when. Part 40 adds the money side: the platform's invoices to a church and what the church paid. It is the platform's own business, so nothing here touches a church's ledger; a church records the payment of its invoice in its own books like any other expense.

- **An invoice** (`platform_invoices`, `platform_invoice_lines`) is numbered `INV-<year>-<number>` across the platform. `issue_invoice(church, lines [, due_on, notes, currency])` takes a list of lines: `{"kind": "subscription", "service_code": "platform", "plan_code": "yearly"}` (the package left out means the terms the church has now; the period left out continues from the day after the subscription ends, for one billing period; the amount left out is the package's price or the agreed price), `{"kind": "sms_units", "units": 1000, "amount": 25000}`, or `{"kind": "other", "description": "...", "amount": ...}`. A service is not invoiced twice for the same days while the first invoice is unpaid. `cancel_invoice(invoice, reason)` cancels one with no payment on it.
- **A payment** (`platform_payments`) is recorded against one invoice with `record_invoice_payment(invoice, amount [, received_on, method, reference, note])`: by bank, mobile money, cash, cheque or another way. An invoice can be paid in parts, never by more than is left. A payment does not change or disappear: `reverse_invoice_payment(payment, reason)` marks it reversed and the invoice is owed again. The table already has `provider` and `provider_reference` for a payment gateway, which is not built yet.
- **Paid in full, the invoice does its work in the same step.** A subscription line makes the church's open subscription to that service active and moves its end to the line's last day (a church with none is subscribed from the line's first day); the subscription takes the package and price of the line when the package changed, and keeps its agreed price otherwise. An SMS package's included units, and an SMS units line, are added to the church's SMS credit with the invoice number as the reference. Each line is applied once (`applied_at`), so reversing a payment and recording it again gives nothing twice; a reversal takes nothing back by itself.
- **Automatic renewal.** `billing_issue_renewals()` is run every day by the operator (`php artisan billing:run`): for each subscription that is still running, ends within `billing.invoice_days_before` days (14), has a price and is billed by the month, quarter or year, it issues the invoice for the next period at the price agreed with that church, due on the subscription's last day. A church on the free default package or a trial is invoiced for the package named in `billing.plan_after_trial`, when one is named. A period is invoiced once: a cancelled renewal invoice is not issued again. Renewal is switched off for everything with `billing.auto_renew` or for one subscription with `set_subscription_auto_renew(subscription, false)`. A platform admin can ask for the same run from the screen (`issue_renewal_invoices()`). An unpaid invoice changes nothing by itself: the subscription ends on its date and parts 7 and 18 decide what the church can still do.
- **Settings** (`set_billing_settings(jsonb)`, kept in `platform_settings` as `billing.*`): `seller_name`, `seller_address`, `seller_tax_id`, `payment_instructions`, `due_days`, `invoice_days_before`, `auto_renew`, `plan_after_trial`. `billing_details()` gives any signed-in user who invoices are from and how to pay them.
- **Who sees what.** The three tables have row-level security: a platform admin reads every church's, a church user reads their own church's with `billing.view` (Administrator, Treasurer, Auditor). `v_platform_invoices` adds what was paid, what is left, `effective_status` (`issued`, `part_paid`, `paid`, `cancelled`) and `is_overdue`; `billing_status()` is one row for the frame's banner when the church owes something. Only platform admins change anything, through the functions; the app's role has no write on the tables, and nobody deletes an invoice or a payment.

## WhatsApp messages (part 41)

Parts 6 and 7 made WhatsApp a channel and a service. Part 41 adds what a real WhatsApp sender needs, beside SMS.

- **The wordings are the platform's** (`whatsapp_templates`, one per event, audience and language). WhatsApp lets a business start a message only with a wording it approved beforehand, registered in the account of the sending number, and every church sends from the platform's one number. A wording uses the same names as the SMS wordings (`{{giver_name}}`, `{{total}}` ...); `whatsapp_template_numbered(body)` gives it as it is registered (`{{1}}`, `{{2}}` ...) and `whatsapp_template_fields(body)` the names in that order. A platform admin writes one with `save_whatsapp_template(event, audience, language, template_name, language_code, body)`, which refuses a wording that starts or ends with a value (WhatsApp does) or uses a name the database does not fill in, and records WhatsApp's answer with `set_whatsapp_template_status(id, status [, note])`: `draft`, `submitted`, `approved`, `rejected`. Changing the text, the name or the language of a wording makes it a draft again. Every church can read the table; only the functions write it.
- **A WhatsApp message is written from the approved wording.** `outbox_render` takes the approved wording in the message's language, else in English, fills it in, and keeps in `notification_outbox.whatsapp_template` what the sender hands to WhatsApp: `{"name", "language", "parameters": [...]}`, the values in WhatsApp's order and each on one line. It is fixed with the wording (the outbox guard covers it) and a resend copies it. With no approved wording the message is `cancelled` with `no approved WhatsApp wording for <event> / <audience>`. A church without the WhatsApp service still gets `no active whatsapp subscription` (part 7).
- **How a person's receipt messages come.** `receipt_message_choices(person)` lists SMS, WhatsApp and email with whether each is chosen, the phone or email it would go to, and whether the church sends on it today. `set_receipt_messages(person, channels)` sets the whole choice for `receipt_issued` and `receipt_voided`; it runs as the caller, so the guard of `notification_preferences` asks for `notifications.manage` or `members.manage`. A channel newly chosen is refused when the person has no phone or email for it or the church does not have the service. The member app uses `my_receipt_messages()` and `set_my_receipt_messages(channels)`, which also leaves a line in the member's chat for the office.
- **WhatsApp units, apart from SMS units.** WhatsApp and SMS are priced differently, so each has its own balance and neither is used for the other. `whatsapp_credit_ledger` has the shape of `sms_credit_ledger`: a WhatsApp message that goes out uses one unit (`trg_outbox_charge_whatsapp_credit`), a platform admin adds units with `add_whatsapp_credit(church, units [, entry_type, reference, note])`, and nothing in it changes or is deleted. `v_whatsapp_credit` and `whatsapp_credit_status()` give the balance, the threshold (`whatsapp.low_credit_threshold`, church setting then platform setting, 100) and `is_low` for a church that has the service. An invoice (part 40) takes a new line kind, `{"kind": "whatsapp_units", "units": 1000, "amount": 12000}`, and the included units of a WhatsApp package on a subscription line; both are added when the invoice is paid in full. Running out does not stop messages, as with SMS.
- **Delivery.** WhatsApp is not asked for a report as an SMS provider is; it sends one. The web site hands it to `mark_provider_delivery(provider, provider_message_id, delivered [, at, detail])`, run as the message sender: `delivered` closes the message, a failure leaves it `sent` with `delivery_status = 'not_delivered'` and the reason, as part 33 does for SMS.

Not built, and noted for a future version: a WhatsApp message to many people (it would need its own approved wordings), reading replies, a number per church, and falling back to SMS when WhatsApp cannot deliver.

## A member transfers to another church (part 42)

Decision 8: a member's details move when the church they transfer to is on the platform. A transfer is a row of `membership_transfers` (part 1), which both churches read and neither writes by hand; each church takes its own steps, and every step needs `members.manage` in the church that takes it.

| Step | Taken by | What it does |
|---|---|---|
| `request_transfer_in(from_church, name [, phone, date_of_birth, notes])` | the receiving church | Asks the other church for the letter. It cannot see that church's people, so it names the person in words. |
| `request_transfer_out(person, to_church [, notes])` | the sending church | Starts the transfer for one of its own active people. |
| `grant_transfer_letter(transfer [, person, board_vote_date, church_vote_date, notes])` | the sending church | Grants the letter (`letter_sent`). For a request that came in words it says which of its people this is. One transfer under way per person. |
| `accept_transfer(transfer [, church_vote_date, existing_person, member_number])` | the receiving church | Accepts: the member moves (below). Returns the person's id in the receiving church. |
| `decline_transfer(transfer, reason)` | the church whose turn it is | The sending church says no to a request, or the receiving church to a letter (`rejected`). |
| `cancel_transfer(transfer, reason)` | the church that asked, or granted | A request is taken back by the church that made it, a letter by the church that granted it (`cancelled`). |

Until the transfer is accepted the person is a full member of the sending church and nothing has changed anywhere. On acceptance, in one step:

- **The record.** The receiving church gets its own `people` row with the person's names, date of birth, gender, marital status, phones, email, address, occupation and paper-receipt choice, their `contact_points` and their `notification_preferences`. With `existing_person` the Clerk points at a row the church already has (a visitor who gave, or a member coming back, whose old row is `transferred_out`); only its empty fields are filled. The member number is the receiving church's own.
- **Membership.** For a baptised member the baptism and profession-of-faith events are copied, then a `transfer_in` event is recorded there and a `transfer_out` event in the sending church, each naming the other church and the transfer, with the vote dates given. A person who was not a baptised member (a child moving with the family) is a non-member in the new church.
- **Family.** Parents, children and spouses who already moved between the same two churches are linked again (`parent_child`, `marriages`), and the person joins the household those relatives are in, or a new household with the old one's name and address. So a family is moved one person after another, in any order.
- **The member app.** The person's login gets a `member_logins` row in the receiving church. The old one stops by itself, as for anyone transferred out (part 15).
- **The sending church.** The person's open group memberships end that day. The old row stays, as `transferred_out`.

What does not move: receipts, statements and pledges. They are the sending church's books and stay under the person's old record; the sending church still prints the giving statement. An open pledge is not cancelled, and `v_membership_transfers` shows it to the sending church before the letter is granted.

`v_membership_transfers` is each church's list (`direction` in or out, `our_turn`, the other church, the dates, the reason of a refusal, `moved` = what the acceptance carried over, and for the sending church `open_pledges` and `open_pledge_amount`). `transfer_churches()` lists the other active churches on the platform (name, place, conference) and `transfers_waiting()` counts the transfers that wait for this church. A transfer to or from a church that is not on the platform is still a `transfer_in` or `transfer_out` membership event with the church's name.

Not built: telling the member by SMS when the transfer is accepted, and a member asking for a transfer in the member app.

## Conference-level reports (part 43)

The conference a church belongs to was only a name until this part. Now the conference's own people read across its churches, through functions that give totals per church and nothing else.

- **Who.** `organization_users` names a login as a user of one organization. Only a platform admin names one or ends it: `add_organization_user(organization, user)`, `end_organization_user(organization, user)`. The table is written by those steps only; a user reads their own rows and a platform admin all of them. It is a privilege given to a login, separate from the church roles: a conference officer who is a user of no church, or a pastor who is also a user of his churches.
- **A pastor's district.** An organization of level `district` under the conference (`save_organization` with the conference as parent), with churches put in it by `set_church_district(church, district)` (platform admin; the district must be of the church's own conference). A user named for the district reads the same reports for its churches only. A user named for a conference may open each district under it as well.
- **Which churches.** `organization_churches(organization)`: the active churches whose `conference_id` or `district_id` is the organization or one under it (`organization_scope`). `my_organizations()` lists what the current user may open; `is_organization_user` / `require_organization_user` are the check every report starts with. A platform admin is not a conference user unless named as one.
- **What they read.** Each report is owned by the schema owner, checks the user, and then reads only those churches. Row-level security on the churches' tables is untouched, so a conference user who opens a church's table directly sees no row.

| Function | What it gives, per church |
|---|---|
| `conference_frame(organization)` | The conference, its day, time zone and currency (those most of its churches have), and its churches with the last month each has closed and the date of its last receipt |
| `conference_giving_report(organization, from, to)` | Receipts less voids for each fund held for the conference (Tithe, Conference offerings ..., one column per fund code), and `local`: one total for all the church's own funds together. The same month by month for the whole conference |
| `conference_remittance_report(organization, from, to)` | Owed at the start, collected, remitted (remittance vouchers paid, less voids), other entries, owed at the end, the date of the last remittance, and what is on remittance vouchers not yet paid |
| `conference_goals_by_church(organization [, as_of])` | For the fiscal year of each church that the day falls in: per conference fund the goal the church typed (part 37), the goal to date and what was collected |
| `conference_membership_report(organization, from, to)` | Members on the roll today; baptisms and professions of faith, transfers in and out, deaths and removals recorded in the period; and how many people returned tithe (a count) |

"Collected" is counted exactly as `conference_goals_report` counts it inside a church: by the actual date, not by Sabbath. No function here returns a giver's name, a receipt, a voucher, a money account, a department, a budget or an expense; of a church's own funds the conference reads the one total received.

`church_conference_users()` gives a church (for `settings.manage`, `users.manage` or `audit.view`) the names of the conference and district users whose reports include it.

Not built: the conference typing its goals for each church itself (each church still types what it was given), reports for a union across conferences with different currencies (a church in another currency is named with it and left out of the totals), and expenses, budgets or balances of a church's own funds at conference level.

## The fixed asset register (part 44)

Part 5 made `asset_categories` and `fixed_assets` and part 2 the permission `assets.manage`; this part makes them safe to put screens on.

- **A list beside the books.** A church's books are kept by fund: what is bought is an expense of the fund that paid, on the day it is paid. The register says what the church owns, what it cost, where it is and who looks after it. Nothing in this part posts to the ledger, and no report of the treasury reads it. An asset may name the fund that paid and the paid voucher that bought it (`fund_id`, `payment_id`; the guard refuses a voucher that is not paid).
- **Who.** `assets.manage` (the Treasurer) adds and changes assets and categories and records checks. `assets.view` reads: Treasurer, Assistant Treasurer, Pastor / Elder, Auditor, Administrator. The row-level security of `fixed_assets` and `asset_checks` asks for one of the two, so a user with neither reads no row; `fixed_assets_guard`, `asset_checks_guard` and `permission_guard` on `asset_categories` ask for `assets.manage` on every write.
- **An asset.** `tag_number` is given by the database when none is typed (`next_asset_tag`: FA-0001, FA-0002 ...). `quantity` lets like items be one line with their total `cost`. `acquired_how` is bought, donated, built or other; `condition` good, fair or poor. `acquired_date` is never in the future.
- **Leaving the register.** `status` is `in_use`, `in_repair`, `lost` or `disposed`. Lost and disposed need `disposed_date` (not in the future, not before the asset was acquired); disposed needs `disposal_method` (sold, given away, scrapped) and, when sold, may carry `disposal_value`. `status_note` says what happened. Money from a sale is received at the desk like any other income. Back to `in_use` clears the date, the method and the value. An asset is deleted only on the day it was entered; after that it leaves by being disposed of or lost and stays with its history (and every change is in the audit log).
- **Checks.** `asset_checks` holds one row each time someone looks: the day, found or not, the condition and place found, a note, and who (set by the guard). The application may only insert. The latest check sets the asset's `condition`, `location` and `last_checked_on`. "Not found" changes nothing else: recording the asset as lost is a decision of its own.
- **Book value.** `asset_book_value(cost, life in months, acquired, as of)`: the cost written down in equal monthly parts over the useful life, whole months only, never below zero. The life is the asset's own `useful_life_months`, else its category's. With no life (land) or no date the asset keeps its cost.

| Function | What it gives |
|---|---|
| `asset_register([as_of])` | Every asset as it stood on a day (today by default): the names of its category, department, keeper, fund and voucher, `life_months`, `months_used`, `depreciation`, `book_value`. An asset acquired after the day is left out; one that left after the day is `in_use` on it; one that has left has book value 0 |
| `asset_register_totals([as_of])` | For what the church holds (in use or in repair): lines, items, cost, depreciation, book value, per category too; how many are in repair, lost, disposed of and what they were sold for; how many were not checked in the last year; how many warranties end within 60 days |

`seed_asset_defaults(church)` gives a church the usual categories (Land with no useful life, Buildings 50 years, Furniture 10, Musical instruments 10, Sound and media equipment 5, Computers and office equipment 4, Kitchen equipment 5, Generators and machinery 10, Vehicles 5, Other assets 5); `setup_church` now calls it, and the churches that exist got them. A church changes the lives and adds its own.

Not built, and noted for a future version (`docs/fixed-assets.md`): posting assets or depreciation to the ledger (account 1500 stays unused), photos or documents of an asset, printing tag labels, counting many assets on one page, and loading a register from a spreadsheet.

## Campaign reports (part 45)

Part 4 made `pledge_campaigns` and `pledges`; this part reads them. It changes no table and posts nothing.

- **What counts as received for a campaign.** A receipt line that names one of the campaign's pledges, whenever it was given ("on pledges"); and a receipt line under the campaign's giving (`category_id`) with no pledge named, received from the campaign's `start_date` to its `end_date`, or to the day asked when it has no end ("without a pledge"). Only issued receipts count. Dates are the day a gift was received (`receipts.receipt_date`), not the Sabbath it is reported on, so a gift shows the day it is receipted. Two campaigns that share one giving and overlap in time both count its giving without a pledge: give a campaign its own giving to keep them apart.
- **Pledges.** A pledge counts from its `pledge_date`. A withdrawn pledge is left out of what is pledged; what was given against it stays in what was received. "Still expected" (`outstanding`) is what is left on pledges not yet paid in full; a pledge paid over its amount adds nothing negative. "Overdue" is a pledge whose `due_date` has passed and that is not paid in full.
- **Who.** `ledger.view` or `pledges.manage` reads the reports. The lists that name people (`pledges`, `other`) are filled only for a user with `receipts.view` or `pledges.manage`; for anyone else they are null and `names` is false, and the totals and counts stay.

| Function | What it gives |
|---|---|
| `campaign_gifts(campaign [, as_of])` | The receipt lines that count: receipt, `gift_date`, the pledge named (or null), amount, and the giver. No row for a user who may not read the reports |
| `campaigns_overview([as_of])` | `as_of` and `campaigns`: each campaign that had started by the day with its giving, goal, dates, `pledges`, `pledged`, `on_pledges`, `other`, `received`, `outstanding` and `percent` of the goal (null with no goal) |
| `campaign_report(campaign [, as_of])` | `campaign`; `totals` (goal, pledges, pledged, on_pledges, other, received, outstanding, paid_in_full, part_paid, nothing_yet, overdue, overdue_amount, withdrawn, withdrawn_given, other_receipts, other_givers, last_gift); `months` (pledged, on_pledges, other, received, running), from the campaign's start or its first pledge or gift, sixty months at most; `pledges` (one line per pledge with the name, what was given, what is left, the last gift, withdrawn, overdue); `other` (the giving without a pledge by giver; unnamed givers as one line) |

Not built, and noted for a future version (`docs/campaign-reports.md`): a target per member or per group set by the church, reminders to pledgers, and a campaign's spending beside what it raised.

## Payroll (part 46)

For the workers a local church pays itself (a guard, a cleaner, a secretary, a Bible worker) and helpers on an allowance. Pastors are paid by the conference and are not on a church's payroll.

- **Who.** `payroll.manage` keeps the workers and pay items, prepares the month's run and sends it (Treasurer, Assistant Treasurer). `payroll.approve` approves a run, never one the same person prepared or sent (Treasurer, Pastor / Elder). `payroll.view` reads (those roles and the Auditor). The row-level security of all six payroll tables asks for one of the three, so the Administrator, the Clerk and tellers read no worker and no pay.
- **Workers.** `payroll_workers`: a person on record or a name, the job, `kind` (`employee`, or `allowance` for a helper), first and last day of work, `basic_pay` for a month, the church fund and department that pay (never a conference fund), how the worker is paid, TIN and pension fund number. A worker who has been in a run is not deleted.
- **Pay items.** `payroll_items`: an `allowance` (added to the pay), a `deduction` (taken from it) or `employer` (paid by the church on top, not taken from the worker). `calc` is `fixed`, `percent_basic` or `percent_gross` (an allowance is never a percentage of the gross), with a usual `rate`. A deduction or contribution names its `payee_id`, or a deduction is `kept_by_church` (an advance repaid). `payroll_worker_items` are the items a worker gets every month, with the worker's own `value` when it differs. Nothing works out income tax from tax bands: PAYE is a fixed deduction typed for the month.
- **What a month comes to.** Allowances first; gross = basic + allowances; deductions and the church's contributions on the basic or the gross; net = gross less deductions, never below zero (`payroll_worker_pay`, `payroll_worker_items_for`).
- **The pay run.** One a month (`payroll_runs_month_uq`, cancelled runs aside), numbered `PAY-2026-000001`. `prepare_payroll_run(month, pay date, notes)` makes a draft with a line for each worker at work in the month. In a draft: `set_payroll_line(line, basic, items, note)` for this month's amounts, `add_payroll_line`, `remove_payroll_line`, `refresh_payroll_run` (worked out again from the workers). `submit_payroll_run` sends it; every deduction and contribution must then say where its money goes. `return_payroll_run` sends it back (an approver, with a reason) or takes it back (who sent it). `approve_payroll_run` fixes it. `cancel_payroll_run`: a draft or sent run by whoever prepares or approves; an approved run by an approver, with a reason, while no voucher has paid or is waiting to pay its requests. The three run tables are written by these steps only (`payroll_run_tables_guard`).
- **Paying.** Approval makes expense requests that are already approved, asked by who sent the run and decided by who approved it, per fund and department: one for the workers' net pay (no payee), and one for each payee the run owes (what was taken from pay for it and what the church adds). A deduction the church keeps makes none. Their lines use the three expense categories marked `payroll_use` (`pay`, `allowance`, `employer`), which `seed_payroll_defaults` points at the new ledger account "Workers' pay and allowances" (`system_tag` `payroll`, code 5050 where free). From there `prepare_payment_voucher`, `approve_payment` and `pay_payment_voucher` pay them as any request: two people, a fund never below zero, one voucher for all or one each. Pay is an expense of the fund on the day it is paid; the run posts nothing. `expense_requests_guard` and `expense_request_lines_guard` are redefined: a request with `payroll_run_id` is made, and cancelled, only by its run's steps.

| Function or view | What it gives |
|---|---|
| `v_payroll_workers` | Workers with the names of fund and department, how many approved runs they were in and the last month paid |
| `v_payroll_runs` | Runs with who prepared, sent and approved, the totals (workers, basic, allowances, gross, deductions, employer, net, `cost` = gross + employer), the requests made, what vouchers have paid, and `state` (draft, submitted, approved, part_paid, paid, cancelled) |
| `payroll_run_sheet(run)` | `run`, the `items` the run uses (the pay sheet's columns, with totals and payee), `lines` (each worker with amounts per item and how they are paid) and `requests` (with what is paid) |
| `payroll_summary(from, to)` | Approved runs of up to three years: `months`, `workers` (totals and per item) and `items` (what each came to, and who it was paid to) |

Not built, and noted for a future version (`docs/payroll.md`): income tax worked out from tax bands, more than one run a month, pay for part of a month worked out by days, payslips sent by SMS, WhatsApp or the member app, leave and loans, and the returns the tax office and pension funds ask for.

## The giving setup (part 47)

What decides how a receipt is posted is each church's own: its funds, its kinds of giving and how each giving is shared out between funds (`funds`, `giving_categories`, `giving_category_allocations`, parts 3 and 4). A new church still gets the usual ones from `seed_ledger_defaults` and `seed_giving_defaults`; this part says who may change them and how.

- **Who.** `giving.setup`, a permission of administration: the Administrator has it, the Treasurer does not, and a church can tick it for another role. The three tables' guards check it. Everyone in the church still reads them (the desk needs them).
- **Funds and kinds of giving** are plain rows. A code is put in capitals and never changes (screens and reports find TITHE, COMBINED and LOCAL by it); a fund keeps its kind; a fund's usual account is a liability account for money held for the conference (required, and the fund is remitted to the church's conference) and an income account for the church's own money. Nothing is deleted: a row is marked not in use. A fund stays in use while it holds money or while a giving in use shares money to it.
- **The shares are dated.** `post_receipt` reads the shares in force on the receipt's date, and a posted journal never moves. `set_giving_split(giving, lines, from)` is the only way to write them: the lines (fund, percentage, optionally the account; otherwise the fund's usual account) must add up to exactly 100, each fund once, conference money on a liability account and the church's own on an income account. New shares never start on or before the day of the last receipt issued for the giving (`giving_split_earliest`): the old shares are ended the day before and kept, so the record says what was in force on any day. A giving never receipted has its shares replaced from the start. A start in the future is allowed and replaces shares that were still to come.
- **A new giving** is added with `add_giving_category(data, fund)`: all of it goes to one fund from the start, so no giving is without shares.

The screen is **Giving setup** (`app/Livewire/Settings/Giving.php`, `/settings/giving`, under Setup in the menu). `giving.view` (part 48: Treasurer, Auditor) opens it to look only. Not built: changing the order of the list.

## The chart of accounts (part 48)

`ledger_accounts` (part 3) is each church's own, seeded by `seed_ledger_defaults`. `accounts.manage`, a permission of administration, adds and changes accounts; `ledger.view` reads them, as before. The guard: a code is 2 to 10 digits or capital letters and changes only while nothing was recorded on the account; the type and "is a heading" never change; an account sits under a heading of its own type; an account with a `system_tag` (the ones the system posts to itself) is renamed but never put out of use, and no tag is made or changed by hand; nothing is deleted. An account is marked not in use only when its balance is nil and no fund, share of a giving, money account or expense category in use points at it; a heading only when no account in use sits under it.

The screen is **Chart of accounts** (`app/Livewire/Settings/Accounts.php`, `/settings/accounts`, under Setup).

## Money is approved by the Treasurer alone (parts 59 and 60)

The Treasurer is above the Assistant Treasurer, so what the Assistant Treasurer asks for or prepares goes up to the Treasurer, and the Assistant Treasurer decides nothing (part 59). The Pastor / Elder approves nothing that touches the collections or the funds either (part 60). This replaces what parts 16, 26 and 28 gave the two roles.

| The Assistant Treasurer | Permissions |
|---|---|
| Keeps | `receipts.view`, `receipts.create`, `receipts.void.request`, `receipts.print`, `batches.close`, `tellers.supervise`, `members.chat`, `pledges.manage`, `expenses.request`, `payments.create`, `transfers.create`, `funds.transfer.request`, `payroll.view`, `payroll.manage`, `ledger.view`; gains `remittances.manage` (part 60) |
| Loses | `receipts.void.approve`, `payments.approve`, `transfers.approve`, `funds.transfer.approve`, `members.view`, `assets.view` |

- **Who approves now.** A receipt void, a payment voucher and its void, a remittance, a transfer between money accounts, a teller's hand-over, a payer float and a move between funds are decided by the Treasurer. The Pastor / Elder lost `receipts.void.approve`, `payments.approve`, `transfers.approve` and `funds.transfer.approve` and keeps `expenses.approve` (a request pays nothing until a voucher is approved), `budgets.approve` and `payroll.approve`.
- **The Treasurer does not ask.** Nobody approves what they asked for themselves (parts 15 and 17), and nobody else approves. So a void, a voucher, a transfer, a float, a fund move or a reversal is asked for or prepared by the Assistant Treasurer (or a teller), and the Treasurer decides. What the Treasurer asks for personally has nobody to approve it, unless the church ticks the approval for a second role under Users and roles.
- **The remittance** was prepared by the Treasurer only. The Assistant Treasurer now holds `remittances.manage` and prepares it, so that the Treasurer can approve it.
- **Supervising tellers is not approving money.** With `tellers.supervise` the Assistant Treasurer still sees the tellers' closes and starts one for a teller. From part 61 the Assistant Treasurer also approves a teller's Sabbath close (`teller_closes.approve`), which moves no money.
- **Budgets and the chart of accounts.** They were read with `ledger.view`, which also opens the reports and the fund balances. `budget_report` and `conference_goals_report` now ask for `budgets.manage`, `budgets.approve` or the new `budgets.view`; the chart of accounts screen asks for `accounts.manage` or the new `accounts.view`. Every role that holds `ledger.view` got both, a church's own roles too, except the Assistant Treasurer.
- **A church decides otherwise** by ticking a permission for the role again under Users and roles.

## The teller's Sabbath close (part 61)

Part 61 replaces the teller's day close of parts 6, 8 and 16. Where an earlier section of this file says `close_teller_day`, `teller_closing_position` or "the teller's day", read it with this section: those two functions no longer exist.

- **One window a week.** The week ends on the Sabbath at midnight, in the church's time zone. A receipt keeps the date it was received and is reported on that week's Sabbath, as before.
- **The teller starts the close** with `close_teller_sabbath(p_counted_cash => ...)`: the cash counted against what the ledger says the drawers hold (a difference needs a note), the hand-over if one was asked for, and every receipt the teller issued that is in no close yet. The close is for the earliest Sabbath those receipts are reported on. It may be started before the Sabbath ends, and once for a Sabbath: after it, the next close waits for its own week. A supervisor (`tellers.supervise`) may start it for a teller.
- **It waits for approval.** `approve_teller_close(id)` and `reject_teller_close(id, reason)` ask for `teller_closes.approve`, which the Treasurer and the Assistant Treasurer hold. Nobody approves a close that is their own or that they started. Approving moves no money, which is why the Assistant Treasurer may do it: the hand-over of the cash is still received by the Treasurer alone (part 60). A close sent back lets its receipts go, and the teller starts it again.
- **No recording meanwhile.** `teller_block_reason()` says why a person may not record: their close waits for approval, or a Sabbath has passed and receipts they issued before it ended are in no close. The receipts guard raises it, so it holds on Issue a receipt, Quick receipt, and for a member's gift the office checks, for a teller, the Assistant Treasurer and the Treasurer alike. Members are never stopped from sending a gift. A teller who collected nothing has nothing to close and is not held back.
- **After the close.** What the teller records after closing a Sabbath is reported on the following one (`receipt_report_date`, which `post_receipt` and the automatic batch use), and is closed with it. A receipt is not dated back into a week the teller has closed, except today.
- **Messages.** Held receipt messages go to the sender when the close is approved. One receipt's messages can still be sent by hand with `release_held_notifications` ("Send now" on the receipt), and `notifications.auto_release_hours` still lets them out after a number of hours.
- **The Treasurer's Sabbath close** (`close_sabbath`) asks that every receipt reported on that Sabbath is in an approved close; `open_teller_days(sabbath)` lists the tellers and Sabbaths in the way.
- **The tables.** `teller_day_closures` keeps its name; a new row's `business_date` is the Sabbath, and it has `status` (`pending_approval`, `approved`, `rejected`), `decided_by`, `decided_at` and `decision_note`. `teller_closure_receipts` holds the receipts of each close; both are written by these steps only. Closes made before part 61 count as approved and keep the receipts they covered.

## The reports of the old system, and where each is now

The old application offers reports 1 to 9, all as date-range downloads; 10 is new. All ten are built (parts 31 and 36, see above): each is on the Reports screen for a period and downloads as Excel or PDF. They go by Sabbath (`report_date`), not by the actual date. The monthly Treasurer report covers the Sabbaths that fall in the month, so a gift on Wednesday 30 December, which stays in December's accounting period, is reported with Sabbath 2 January in the next year's figures. Reports that need the actual dates will be built as custom reports:

What the old reports contain (read from Temeke's copies on 9 December 2026; not all of them are finished in the old app):

| # | Old report | State in the old app | What it shows | Built on |
|---|---|---|---|---|
| 1 | Collection summary | Fails (server error) | Not readable | `v_giving` by category and Sabbath |
| 2 | Cash collection summary | Link goes nowhere | Not built | `v_teller_day_totals` (cash vs non-cash) |
| 3 | Daily collection | Works (Excel) | Totals per channel (drawer or bank), then one line per collection: number, member number and name, amount, channel, paper receipt, description, user, date, church | `v_teller_day_totals`, `v_giving`; add the payment reference and the void status, which the old one leaves out |
| 4 | Treasurer report (Taarifa ya Mhazini) | Layout only; every figure is 0 | One column per week of the range; rows: conference money (A) per category (Zaka, Sadaka SEC, Sadaka Kambi), church money (B) per category (Bajeti ya Kanisa, Majengo, Wahitaji), and A + B. The old weeks start on 1 January, not on a Sabbath | `v_sabbath_reports` / `v_giving` by `report_date` and fund class; add expenses, remitted and still owed to the conference (`v_remittance_due`). Built in part 31 as `treasurer_report`, by Sabbath and by fund, with what was paid out or remitted and what each fund holds |
| 5 | Stewardship report (Ripoti ya uwakili) | Link goes nowhere | Not built | `v_giving_statement` (tithe payers per month, new and lapsed tithe payers) |
| 6 | Department totals | Link goes nowhere (listed twice) | Not built | `v_fund_balances`, `v_fund_statement` by `owner_group_id` |
| 7 | Detailed collections | Same file as Daily collection | As 3 | As 3 |
| 8 | Print receipts | Works (PDF) | One thermal receipt per collection: church, conference, receipt number, member number and name, amount, method, date and time, the split lines and total. A reversed collection is left out | `create_receipt_print_run`, `v_receipt_print_items` (see *Printing receipts*) |
| 9 | Current balances | Works (Excel, no date range) | Every account: number, department, name, nature (asset / liability, typed inconsistently), balance; departments can be negative | `v_fund_balances` (departments), `v_money_account_balances` (drawers, vault, banks). Built in part 31 as `current_balances`, for any date |
| 10 | Individual (member) statement | Not in the old app; asked for on 9 December 2026 | One member's giving for a period, line by line, with totals per category and pledges | Built now: `member_statement` / `my_statement` (see *Member statement*); the reporting stage only adds the printed layout |

## From the uploaded dump (`ltechcot_cisidevbed`, MySQL, 2018)

**Kept, in a better shape**

| Old | New | Why |
|---|---|---|
| `tbl_member` | `people` (part 1) | Already richer; adds family tree and households |
| `tbl_department` | `groups` of type Department (part 1), plus `funds.owner_group_id` | Departments are groups, and each can own a fund |
| `tbl_accounts` (vault, teller, payer, bank rows) | `money_accounts` + `ledger_accounts` | The old table mixed cash locations, funds and ledger accounts, and stored a running `amount` |
| `tbl_accounts` (ZAKA, SADAKA SEC, department funds) | `funds` + `giving_categories` | Tithe and offerings are funds; the old rows also marked them as liabilities, and that idea is kept |
| `tbl_mcollection` with `payString` `::3_580::4_420` | `receipts` + `receipt_lines` | One row per category instead of a packed string; the 58/42 split becomes a rule |
| `tbl_transaction` (CR/DR pairs) | `journal_entries` + `journal_lines` | Enforced balance, no copied account names, `numeric` not `double` |
| `tbl_transfer` (teller day closure, vault to payer) | `money_transfers` | Same idea, with an approver who must differ from the requester |
| `tbl_expense`, `tbl_expensecategory` | `expense_requests` (+ lines), `expense_categories` | Adds approval and links each request to a fund and a ledger account |
| `tbl_payment`, `tbl_paymentcomment` | `payments` (+ lines), `approval_actions` | One trail for every document type |
| `tbl_budget` | `budgets` + `budget_lines` | Per account, fund and department, with versions and budget-vs-actual |
| `tbl_asset`, `tbl_assetcategory` | `fixed_assets`, `asset_categories` | Adds cost, fund, disposal and custodian |
| `tbl_users`, `tbl_profiles`, `tbl_pwdpolicy` | `users` (+ `user_tokens`) | One login can serve several churches; adds lockout and must-change-password |
| `tbl_acc` (per-user account rights) | roles and permissions + `money_account_users` | Rights by role, plus who may receive into or pay from each drawer |
| `tbl_settings` | `church_settings` (JSON values) | Per church |
| `tbl_phone`, `tbl_email` | `contact_points` | Several per person, with opt-out; used by notifications |
| `tbl_audit`, `tbl_reversallog`, `tbl_activationlog`, `tbl_locationlog` | `audit_log` (automatic) + `membership_events` | Row-level before and after data instead of free-text sentences |

**Dropped**
- `tbl_region`, `tbl_district`, `tbl_constituency`, `tbl_ward`. Each church keeps its own address text, and areas or zones a church uses to organise members become groups of their own type.
- `tbl_liability`, `tbl_liabilitylog`. A liability is a ledger account; its log is the journal.
- `tbl_profiles_fields` (a Yii framework UI table) and `test`.
- Stored balances (`tbl_accounts.amount`, `tbl_payment.total`), because they drift; the views compute them.

**Worth knowing about the dump.** Passwords are unsalted MD5 hashes, which can be cracked. Do not migrate them: invite users to set new passwords, stored as argon2id or bcrypt. The file also holds real members' names and phone numbers, so keep it out of shared places. Migrating its data means mapping `tbl_member` to `people`, unpacking each `payString` into receipt lines, and posting opening balances. That can be a separate script if you want it.

## Next parts to consider

The additions to payroll listed under part 46 and to campaign reporting under part 45, the reports listed above, the WhatsApp additions listed under part 41 (a message to many people, reading replies, a number per church, falling back to SMS), and a data import from the old system.

Decided to handle outside the database: *systematic giving* (one amount split half to tithe and half to combined offering) is done by the entry screen, which writes the two receipt lines. SACCOS is out of scope.

Decided: *no fund (department) balance may go below zero* (see *Fund protection*). The old system has departments in the negative (Temeke: Majengo -60,000, SS Maendeleo -30,000, Mawasiliano -10,000, Effort-TMI -10,000). Opening balances are never blocked, so a migration carries them over as they are; such a fund then cannot spend until money comes in or is moved to it.
