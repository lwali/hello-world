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
| Message sender | `app/Messaging`, `php artisan notifications:work` | Claims messages with `claim_notifications()`, hands them to the channel's provider, reports with `mark_notification()`. Providers are pluggable (`config/messaging.php`); the stand-in provider writes to `storage/logs/messages.log` and sends nothing. |

Sessions, cache and queues are kept in files or Redis, never in the church database.

## Set up on your computer

You need PHP 8.3 or newer (with the `pdo_pgsql` extension), Composer, Node.js 22 or newer and PostgreSQL 16 or newer.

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
php artisan serve
```

Open http://localhost:8000 and sign in. The demo users are `admin`, `treasurer`, `assistant`, `teller1`, `teller2`, `clerk`, `pastor` (two churches), `admin-b`, `platform` and `nochurch`, all with the password `ghala-demo-2026`.

## Everyday commands

| Command | What it does |
| --- | --- |
| `php artisan migrate` | Installs any new numbered SQL part. |
| `php artisan migrate:status` | Shows which parts are installed. |
| `php artisan schema:rebuild --seed` | Empties the database and installs everything again with the demo data. Refuses to run in production. |
| `php artisan notifications:work` | Runs the message sender. `--once` sends what is waiting and stops. |
| `php artisan users:invite <username>` | Prints a one-week link for a user to set their own password. |
| `php artisan test` | Runs the Laravel tests on PostgreSQL (database `ghala_test`). |
| `bin/smoke-test.sh` | Runs the database's own end-to-end test on a fresh database (needs a PostgreSQL superuser). |

## Adding to the schema

Add the next numbered file to `database/sql` (for example `024_something.sql`) and run `php artisan migrate`. Nothing else is written. An installed part is never edited; a correction is a new part. Parts run statement by statement and are not rolled back, so take a backup before installing parts on a live database.

The schema is written in the project's shared `database` folder first; the copy here is what gets installed.

## Tests

Tests run on PostgreSQL with the real SQL parts installed, never on a stand-in database. They cover, among others: every part is installed in order; each connection has its own role and the staff login cannot change the schema; one church never sees another's rows; the church and user never outlive their transaction; sign-in, lockout and links; menus by role; a teller is refused when approving another teller's void; and a message going through the stand-in provider and being recorded as sent.

GitHub runs the smoke test and the Laravel tests on every pull request (`.github/workflows/tests.yml`).

## Not here yet

- Hosting, the test and live copies, and backups: waiting for the choice of hosting.
- Delivery reports from providers: the schema has `notification_outbox.delivered_at` but no function yet for the sender to set it. It needs a numbered SQL part before a real provider is plugged in (Phase 3).
- Every screen after the frame: see the phases in the project's implementation plan.
