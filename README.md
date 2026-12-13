# Ghala

Ghala (Swahili for *storehouse*) is the working name of the SDA church treasury platform: one system in which each church runs its own membership roll and treasury. The name is set in one place, `APP_NAME` in `.env`.

This repository is the Laravel application. It began as the `hello-world` practice repository.

## Two ground rules

1. **The database is the source of truth.** The schema is the numbered SQL files in [`database/sql`](database/sql) (its own [README](database/sql/README.md) explains every part). They define every table, view, rule and money step. The application never defines a table, never repeats a rule in PHP as the only check, and never goes around a database step: issuing, voiding, posting, closing and approving are done by calling the database function for it.
2. **The application is Laravel** (13, with Livewire 4 for the staff screens) on PostgreSQL 16.

## How Laravel sits on the database

| Piece | Where | What it does |
| --- | --- | --- |
| Installing the schema | `app/Database/SqlPart*.php` | `php artisan migrate` runs each numbered SQL file not yet installed, as it stands, statement by statement as `psql` would, and records it in `laravel.migrations`. There are no PHP migration files. |
| Four connections | `config/database.php` | `staff` logs in as a member of `app_user`, `member` of `member_app`, `worker` of `notification_worker`. `owner` installs the SQL parts and is never used by a web request. |
| Church and user on every request | `app/Http/Middleware/SetDatabaseContext.php`, `app/Tenancy/ChurchContext.php` | Each signed-in request runs in one transaction with `app.current_church_id`, `app.current_user_id` and `app.client_ip` set for that transaction only, so nothing is left on a reused connection. Jobs and commands use `ChurchContext::run()`. |
| Money steps | `app/Database/DatabaseFunction.php` | Calls a database function inside a savepoint and turns a refusal into the database's own message for the screen. |
| Permissions | `app/Auth/Permissions.php` | Menus and buttons ask the database's `has_permission()`. `$user->can('receipts.create')` works; there is no roles package. |
| Sign-in | `app/Auth`, `app/Livewire/Auth` | On the schema's `users` and `user_tokens` tables: argon2id or bcrypt only, lock after 5 wrong tries for 15 minutes, invitation and password-reset links, forced first password change, and choosing a church. |
| Staff frame | `resources/views/layouts/app.blade.php`, `config/menu.php` | Menu by permission, the banner when a subscription has lapsed, the low SMS credit banner. |
| Plain records | `app/Database/Write.php`, `app/Livewire/Concerns/StaffScreen.php` | People, groups, users of a church and settings are written to their tables where the database allows it, inside a savepoint; a refusal (no permission, a broken rule) is shown in the database's own words. Each screen names the permission that opens it and asks the database on every request. |
| Message sender | `app/Messaging`, `php artisan notifications:work` | Claims messages with `claim_notifications()`, hands them to the channel's provider, reports with `mark_notification()`. Providers are pluggable (`config/messaging.php`); the stand-in provider writes to `storage/logs/messages.log` and sends nothing, and `eski` sends SMS through [Eski SMS](https://eskisms.com/docs) once `MESSAGING_SMS_PROVIDER=eski`, `ESKI_API_TOKEN` and `ESKI_SENDER_ID` are set in `.env`; it also reads delivery reports back, and the platform admin (nobody else) sees the balance of the Eski account on Churches and subscriptions. `meta` sends WhatsApp through Meta's WhatsApp Cloud API once the `WHATSAPP_` lines are set (docs/whatsapp.md); Meta posts its delivery reports to `/webhooks/whatsapp`. |

Sessions, cache and queues are kept in files or Redis, never in the church database.

## What is built

Phase 0 is the frame: sign-in, choosing a church, the menu by permission and the message sender. Phase 1 sets up a church and its people:

| Who | Screens | Where |
| --- | --- | --- |
| Platform admin | Churches and subscriptions: add a church, set it up (first Administrator, fiscal year, money accounts; the church is ready for its first receipt once that Administrator has named a teller for the first drawer), subscribe it, renew, suspend or cancel, add SMS credit, answer its SMS sender ID. Service packages and platform settings. **Invoices to churches** (Phase 8, part 40): issue an invoice for a service period, SMS units or anything in words; record what the church paid, in parts if need be; a paid invoice renews the subscription and adds the SMS units by itself; renewal invoices go out by themselves before a subscription ends; billing settings; each invoice as a PDF. **WhatsApp wordings** (part 41): the platform's wordings for WhatsApp, each as it is registered with WhatsApp and where it stands there, and whether the server is connected; a church's WhatsApp units, a balance apart from its SMS credit, are added on the church's page or by a WhatsApp units line on an invoice. **Server check**: whether the server is ready for live churches. | `app/Livewire/Platform` |
| Church Administrator (sets up, records no money: part 26) | Users and roles: invite staff (each sets their own password through a link), give roles, end access, change what a role may do, add roles. Money accounts and who may use each. Church settings: details, when receipt messages go out, SMS sender ID, the setup checklist. | `app/Livewire/Users`, `app/Livewire/Settings` |
| Clerk | People: add and change, parents, children, marriages, households, groups, membership events (baptism, transfer, death and so on), who is told when a child gives. Households and groups. Loading members from a spreadsheet. | `app/Livewire/People`, `Households`, `Groups` |
| Anyone with "view members" | Find a person by part of a name, a phone number or a member number (the database's `search_people`). | `app/Livewire/People/Index.php` |

Phase 2 is collections, from the teller's desk to the Sabbath close. Every money step on these screens is a database function; the screens are in `app/Livewire/Collections`:

| Who | Screens |
| --- | --- |
| Teller | Issue a receipt: find the giver or add one who is not on record (saved as "Visitor, to confirm"), cash or a bank or mobile money reference, systematic giving split half to tithe and half to the combined offering, a line towards a pledge, a loose offering with no name. Collection batches: open one, and count it with a second person. Teller day close: the closing position, the hand-over to the safe, the cash count and the close, which sends the held messages; then the day's paper receipts in envelope order. |
| Teller and a second person | A void is asked for on the receipt with a reason; the Treasurer, the Assistant Treasurer or an Elder approves or refuses it; the corrected receipt starts from the voided one. |
| Treasurer, Assistant Treasurer | Tellers and approvals: hand-overs to receive, voids to decide, tellers' days not closed, batches not counted, cash in each drawer. They can close a teller's day for them. |
| Treasurer | Sabbath close: each Sabbath's totals, what stands in the way of closing it, the close and the reopen; moving a receipt to another Sabbath; what each fund and each money account holds. |
| Treasurer, Assistant Treasurer, tellers | Pledges: campaigns (Treasurer and Assistant Treasurer) and the pledges people make to them. |
| Administrator | Message wording: the church's own wording for receipt messages, with a preview and the SMS units it costs. |
| Administrator, Treasurer, Clerk, Pastor / Elder ("send an SMS to many people") | SMS to many people: one message to everyone in chosen groups, to a list of names and phones loaded from an Excel or CSV file, or both, each phone once, with `{{name}}` for the first name. The screen shows beforehand who gets it, who is left out and why, and the SMS units it needs; a message the church cannot afford is refused. Afterwards: how many were sent, delivered and not delivered, each person's state, and stopping what has not gone out (`app/Livewire/Messages`, part 33). |
| Anyone with "view receipts" | Receipts: by day, by Sabbath, by teller or by status, with totals; each receipt with its messages, paper copies and history. |

Phase 3 so far is money between the safe and the bank, in `app/Livewire/Banking`: **Transfers and banking** (the Treasurer or Assistant Treasurer asks for a deposit or a withdrawal; the Treasurer, the Assistant Treasurer or an Elder approves or refuses it, never the person who asked; a posted transfer is undone by a reversal that a second person approves; a batch is marked banked when its deposit is approved) and **Account statements** (each drawer, safe and bank account with its running balance; a teller sees only their own drawer). The database side is part 28.

**Reconciliation** (`app/Livewire/Banking/Reconciliation.php`, for those with `bank.reconcile`: the Treasurer, and any other role the Administrator gives it to under Users and roles; recording a bank charge also needs `ledger.post`) loads the statement a bank or M-Pesa gave and matches it to what is recorded. The Treasurer chooses the account and the file; Ghala shows what it read (the layout, the period, the lines, the balances) and loads it. Lines are matched at once to receipts paid straight into the account, deposits and other transfers, and vouchers paid from it: by the same reference, or by a close one (cheque 321 is 000000000321 at the bank). For a line left over, the screen offers the records of the same amount to choose from, records it as a charge the bank took, or sets it aside with a reason. The screen also says whether the bank agrees with the books, and lists what is in the books and not on the statement. Loading the same statement twice, or statements that overlap, adds each line once. The database side is part 34.

The layouts Ghala reads are in `app/Banking/Statements`: NBC's Excel statement (`NbcStatement`) and the M-Pesa statement of a till or paybill number (`MpesaStatement`, an old-style `.xls` that `XlsReader` reads without any outside library). A file whose balances do not follow each other from the first line to the last is refused, so a statement with a row removed or changed is not loaded. **Any other bank.** A file in neither layout is not turned away: the screen asks which column is which (`MappedStatement`). It finds the row of headings and guesses the usual ones (Date, Narration, Debit, Credit, Balance and the like, in English or Swahili); the Treasurer chooses the date, the money in and money out (or one amount column, with a Dr/Cr column beside it where the bank has one) and, where the file has them, the description, the reference, the value date and the balance, sees the first lines as Ghala reads them, and loads. Excel and CSV files are read, newest line first or oldest first. When a balance column is chosen the same check applies, which also catches a column chosen wrongly. The church keeps the choice for that account (part 35), so the next statement is read without asking. A bank many churches use can still be given a layout of its own: write a class like `NbcStatement` (the headings it has, and how a row becomes a line) and name it in `StatementReader::FORMATS`; the database and the screen stay as they are. Tests make their own invented statements in both layouts (`tests/Support/StatementFiles.php`); no real statement is kept in the repository.

Phase 4 is paying out, in `app/Livewire/Payments`; two different people are on every payment. **Expense requests** (a department or anyone with `expenses.request` asks, from a church fund, with one line per kind of expense; the Treasurer or an Elder approves or refuses, never the person who asked). **Payment vouchers** (the Assistant Treasurer or the Treasurer prepares a voucher for approved requests; a second person approves it or sends it back with a reason; it is then paid, in cash from a safe or drawer, or by cheque, bank transfer or mobile money with its number; a payment that would take a fund below zero is refused). **One voucher** opens on its own page, prints as the paper voucher the payee signs, and is voided, whole or one line, by a request that a second person approves. **Remittance** (what is owed to the conference per fund; the Treasurer prepares the remittance and a second person approves it as a voucher). **Payees and expense categories**, and **Fund balances** with each fund's statement (`app/Livewire/Banking/Funds.php`). The Administrator has no part in asking, approving or paying. Payer floats and moves between department funds follow in January. The database side is part 30.

Phase 6 is the reports and the budgets. **Reports** (`app/Livewire/Reports`, for those with "view the ledger and reports") lists the ten reports the church asked for; each is shown for a month or any two dates and downloads as Excel or PDF: 1 Collection summary, 2 Cash collection summary, 3 Daily collection, 4 Treasurer report (now with the expenses, the remittances and what is owed to the conference), 5 Stewardship report, 6 Department totals, 7 Detailed collections, 8 Print receipts (the paper receipts of a period on the page the browser prints), 9 Current balances, and 10 the **Giving statement** of one person, opened from the person's page (`app/Livewire/People/Statement.php`, for "view receipts") and written in the church's language. The reports that name givers (3, 5 and 7) also need "view receipts". A report is one set of tables (`app/Reports`: one class per report) laid out three ways: on the screen, in an Excel workbook with the amounts as numbers (`ExcelFile`), and in a PDF written without any package (`PdfFile`: A4, on its side when the table is wide, headings repeated on every page). The figures are the database's (parts 31 and 36) and go by Sabbath. **Budgets** (`app/Livewire/Budgets`): someone with "create and edit budgets" enters a budget for a fiscal year as lines of account, fund, optional department and amount; someone else with "approve budgets" approves it, with the dates of the board's and the business meeting's votes; an approved budget is never changed, a change is a new version that takes its place when it is approved; and each budget is compared with what was really earned and spent up to any day of its year and month by month, on the screen and as Excel or PDF. A line is one amount for the year, split into equal monthly portions, or typed month by month. **Conference goals** (`app/Livewire/Budgets/Goals.php`) keeps the goals the conference gives for tithe and offerings beside the budget, per fiscal year, for the year or month by month, with what was collected against them (part 37).

**Subscription and invoices** (`app/Livewire/Settings/Billing.php`, for "see the church's billing": Administrator, Treasurer, Auditor): the church's subscriptions, the invoices the platform sent it with what is left to pay, the payments the platform recorded, how to pay, and each invoice as a PDF. A banner tells those users when an invoice is waiting or overdue. The church changes nothing here (part 40).

**Audit log** (`app/Livewire/Audit/Index.php`, for "view the audit log": Administrator, Treasurer, Auditor): every record added, changed or deleted in the church, newest first, with who did it, when and from which address; for a change, each field that changed with its value before and after, and the whole record on request. It is filtered by period, kind of record, person, what was done and a text to find, and downloads as Excel or PDF. The database keeps the log itself and nobody can change it; reading it is checked by the database (part 39), and a password or secret is never shown.

A receipt goes only into a money account its teller may receive into: their own drawer, one the Administrator allowed them under Money accounts, or a bank or mobile money account for a gift that is not cash (part 27). Paper receipts print from the browser on an 80 mm roll (`resources/views/layouts/print.blade.php`).

**English and Swahili.** Every screen is in both languages. A user changes theirs with the switch at the top of any screen (the database remembers it: part 29), and a user who has not chosen follows the church's language, set under Church settings. Paper receipts and messages are for the giver, so they are in the church's language whatever the teller works in. The Swahili wording is in `lang/sw.json` (the screens), `lang/sw/refusals.php` (the database's refusals) and `lang/sw/validation.php`; [docs/languages.md](docs/languages.md) says how to correct it and what a new screen has to do.

**The members spreadsheet.** One template serves every church (People > Load from a spreadsheet > Download the template; the columns are in `app/People/MemberSheet.php`). One row is one person; a household name, and the father, mother and husband or wife named by member number or full name, make the families; groups are listed by name. The file is checked first and nothing is loaded unless every row is right. A person already on record is left as they are, so a sheet can be loaded again after adding rows.

**Test members.** `php artisan members:sample --church=mikocheni-demo` loads about 190 made-up people in families, households and departments into the demo church, through the same path as the spreadsheet. `php artisan members:sample --file=members.xlsx` writes them as a spreadsheet instead, to load on the screen of a test church on another system.

## Set up on your computer

You need PHP 8.3 or newer (with the `pdo_pgsql` and `zip` extensions), Composer, Node.js 22 or newer and PostgreSQL 16 or newer.

In Visual Studio Code, open the folder and accept the recommended extensions. The common commands are under Terminal > Run Task (they start with "Ghala:").

```sh
composer install
cp .env.example .env            # Windows: copy .env.example .env
php artisan key:generate
npm install
npm run build

# once per database server, as the PostgreSQL superuser:
psql -U postgres -v pw=secret -v db=ghala      -f database/setup/logins.sql
psql -U postgres -v pw=secret -v db=ghala_test -f database/setup/logins.sql

php artisan migrate             # installs the numbered SQL parts
php artisan db:seed             # demo churches and users (never on a live system)
php artisan members:sample --church=mikocheni-demo   # made-up members for the demo church
php artisan serve
```

Open http://localhost:8000 and sign in. The demo users are `admin`, `treasurer`, `assistant`, `teller1`, `teller2`, `clerk`, `pastor` (two churches), `admin-b`, `platform` and `nochurch`, all with the password `ghala-demo-2026`.

## Everyday commands

| Command | What it does |
| --- | --- |
| `php artisan migrate` | Installs any new numbered SQL part. |
| `php artisan migrate:status` | Shows which parts are installed. |
| `php artisan schema:rebuild --seed` | Empties the database and installs everything again with the demo data. Refuses to run in production. |
| `php artisan notifications:work` | Runs the message sender: receipt messages, sign-up codes and SMS to many people, then asks the provider whether the SMS sent earlier reached the phone. `--once` does one round and stops. |
| `php artisan sms:test [number]` | Sends one test SMS straight through the configured SMS provider, to `MESSAGING_SMS_TEST_NUMBER` when no number is given. On a test copy set `MESSAGING_SMS_ONLY_TO` to the only phones a real SMS may reach; every other SMS goes to the stand-in. Tests cannot reach any outside service. |
| `php artisan whatsapp:test [number]` | Sends one test WhatsApp message straight through the configured WhatsApp provider: Meta's own `hello_world` wording, or an approved wording named with `--template`, `--language` and `--value`. `MESSAGING_WHATSAPP_ONLY_TO` holds real messages back on a test copy as the SMS list does. |
| `php artisan users:invite <username>` | Prints a one-week link for a user to set their own password. |
| `php artisan members:sample --church=<code>` | Loads made-up members, families and groups into a test church. `--file=<path>` writes them as a spreadsheet instead. |
| `php artisan fiscal-years:ensure` | Creates the next fiscal year for each church whose last year is about to end. The scheduler runs it every day (`php artisan schedule:run` each minute on the server); the database also creates the year on the first posting dated in it. |
| `php artisan billing:run` | Issues the renewal invoice of each subscription that ends soon (part 40). The scheduler runs it every day; a period is never invoiced twice. |
| `php artisan go-live:check` | Says whether this server is ready for live churches: HTTPS, live settings, upload limit, database parts, scheduler, message sender, SMS, email, storage, backup. The platform admin's Server check screen shows the same for the web site. |
| `php artisan platform:admin <username> --name="..."` | Makes a login a platform admin, creating it if need be: the first one on a new server. `--remove` takes the right away. |
| `php artisan language:check` | Lists screen wording that has no Swahili yet. `--add` puts it in `lang/sw.json`, empty, to be filled in. |
| `php artisan test` | Runs the Laravel tests on PostgreSQL (database `ghala_test`). |
| `bin/smoke-test.sh` | Runs the database's own end-to-end test on a fresh database (needs a PostgreSQL superuser). |

## Adding to the schema

Add the next numbered file to `database/sql` (for example `024_something.sql`) and run `php artisan migrate`. Nothing else is written. An installed part is never edited; a correction is a new part. Parts run statement by statement and are not rolled back, so take a backup before installing parts on a live database.

The schema is written in the project's shared `database` folder first; the copy here is what gets installed.

## Tests

Tests run on PostgreSQL with the real SQL parts installed, never on a stand-in database. They cover, among others: every part is installed in order; each connection has its own role and the staff login cannot change the schema; one church never sees another's rows; the church and user never outlive their transaction; sign-in, lockout and links; menus by role; a teller is refused when approving another teller's void; a message going through the stand-in provider and being recorded as sent; every Phase 1 screen opening only for the permission it needs; a teller being refused by the database when the screen is gone around; the members spreadsheet loading whole or not at all; a platform admin bringing a church from nothing to ready for its first receipt on screens alone; and Phase 2 on screens (`tests/Feature/Phase2CollectionsTest.php`): receipts, systematic giving, a giver added at the desk, where money may be received, voids by two people, the batch count, the hand-over and the teller's day close with its messages and paper receipts, the Sabbath close and reopen, pledges paid through receipts, and the church's message wording; Phase 4 on screens (`tests/Feature/Phase4PayingOutTest.php`): an expense request decided by someone else, a voucher prepared by one person and approved by another, sent back and sent again, paid, and voided by two people, a payment that would take a fund below zero refused, the remittance to the conference, and who may keep payees and expense categories; Phase 5 on screens (`tests/Feature/Phase5GoLiveTest.php`): opening balances typed, refused when a money account would start below zero, signed off by the Treasurer and reopened with a reason, a month closing only after its last Sabbath and reopening with a reason, the next fiscal year in place, the Treasurer report and current balances agreeing with the ledger, and the list of what a church needs before it starts; payer floats and moves between funds on screens (`tests/Feature/Phase4bFloatsFundMovesTest.php`): a float given by two people from the church's own money only, a voucher paid from it with every fund's cash left where it really is, what is left coming back, and money moved between funds, refused, withdrawn and reversed by two people; an SMS to many people (`tests/Feature/SmsBulkTest.php`): who may send, a group and a list each phone once, the units used, a message the church cannot afford refused, stopping the rest, delivery reports, and the database refusing when the screen is gone around; Eski answered for by made-up replies, never reached (`tests/Feature/EskiProviderTest.php`); the reports and budgets (`tests/Feature/Phase6ReportsBudgetsTest.php`): the collection reports adding up with the Sabbath reports and the Treasurer report, who may open which report, every report downloaded as Excel and as PDF, the stewardship report, a member's giving statement, paper receipts for a period, and a budget entered, refused to the person who entered it, approved by someone else, frozen, replaced by a new version and compared with what the ledger holds, a budget line typed month by month or split into equal portions, and the conference's goals for tithe and offerings set and compared with what was collected; the audit log (`tests/Feature/AuditLogTest.php`): closed, table and screen, to everyone without the permission, a record added, renamed and deleted shown with who did it and what changed, a secret never given, and the same lines as Excel and PDF; WhatsApp (`tests/Feature/Phase8WhatsAppTest.php`): a message posted to Meta as the approved wording with its values, Meta's refusals, the platform admin keeping the wordings, the office and the member choosing how receipt messages come, a receipt going out on WhatsApp, using one WhatsApp unit and no SMS credit and being closed by Meta's signed report, WhatsApp units topped up by hand and by a paid invoice, a report that is not signed turned away, and a message cancelled when there is no approved wording or no service; and the two languages (`tests/Feature/SwahiliTest.php`): the switch, a user's choice kept by the database, a user following the church, every sentence of the screens having Swahili, the database's refusals in Swahili, and a paper receipt in the church's language.

Livewire's test helper skips the web middleware, so a screen test runs inside `onScreen('clerk', fn () => ...)` (`tests/TestCase.php`), which sets the church and user on the database as the middleware does for a real request.

GitHub runs the smoke test and the Laravel tests on every pull request (`.github/workflows/tests.yml`).

## Not here yet

- The server itself: the choice of hosting is still open. Everything a server needs is prepared in [deploy/](deploy/README.md) (Nginx with HTTPS, PHP's upload limit, the message sender, cron, the nightly backup, the update script), and what must be done before a live church starts is listed in [docs/go-live.md](docs/go-live.md).
- A payment gateway for platform invoices: a church pays by bank or mobile money and a platform admin records it. `platform_payments` already has the fields for a gateway.
- Delivery reports from providers: the schema has `notification_outbox.delivered_at` but no function yet for the sender to set it. It needs a numbered SQL part before a real provider is plugged in (Phase 3).
- Receipts in the name of a household or a group, a cash count by denomination, and the queue of gifts members start in the member app (Phase 7): the database holds them, the screens do not yet.
- Moving a member's details to another church on a transfer (Phase 8), and the member app's logins for members (Phase 7).
- Statements given only as PDF (Excel and CSV are read).
