<?php

use App\Billing\Invoices;
use App\Conference\Conferences;
use App\Http\Controllers\WhatsAppWebhook;
use App\Http\Middleware\EnsureChurchChosen;
use App\Livewire\Assets;
use App\Livewire\Audit;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Auth\ChooseChurch;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Banking;
use App\Livewire\Budgets;
use App\Livewire\Campaigns;
use App\Livewire\Collections;
use App\Livewire\Conference;
use App\Livewire\GoLive;
use App\Livewire\Groups;
use App\Livewire\Home;
use App\Livewire\Households;
use App\Livewire\Ledger;
use App\Livewire\MemberApp;
use App\Livewire\Messages;
use App\Livewire\Payments;
use App\Livewire\Payroll;
use App\Livewire\People;
use App\Livewire\Platform;
use App\Livewire\Reports;
use App\Livewire\Settings;
use App\Livewire\Users;
use App\Member\ChatFiles;
use App\Messaging\PhoneList;
use App\People\MemberSheet;
use App\Reports\AssetRegister;
use App\Reports\AuditTrail;
use App\Reports\BudgetAgainstActual;
use App\Reports\CampaignReport;
use App\Reports\Conference\ConferenceReport;
use App\Reports\ConferenceGoals;
use App\Reports\Download;
use App\Reports\MemberStatement;
use App\Reports\Payroll as PayrollPapers;
use App\Reports\Report;
use App\Support\Language;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// English or Swahili, from the sign-in page or the frame. A signed-in user's
// choice is kept by the database (set_my_language, part 29).
Route::post('/language/{code}', function (Request $request, string $code) {
    abort_unless(Language::has($code), 404);
    Language::choose($code, $request->user() !== null);

    return back();
})->name('language');

// Meta's delivery reports for WhatsApp messages (part 41). No sign-in: Meta
// proves itself with the verify token and with its signature on each report.
Route::get('/webhooks/whatsapp', [WhatsAppWebhook::class, 'verify'])->name('webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsAppWebhook::class, 'receive'])->name('webhooks.whatsapp');

// The member app (a PWA under /m) has its own file.
require __DIR__.'/member.php';

Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');
    Route::get('/password/forgot', ForgotPassword::class)->name('password.forgot');
    Route::get('/password/set/{token}', SetPassword::class)->name('password.set');
});

Route::middleware('auth')->group(function () {
    Route::get('/church', ChooseChurch::class)->name('church.choose');
    Route::get('/password/change', ChangePassword::class)->name('password.change');

    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');

    // The staff frame. Every staff screen is in this group.
    Route::middleware(EnsureChurchChosen::class)->group(function () {
        Route::get('/', Home::class)->name('home');

        // Phase 1: the church's people. Each screen asks the database for its
        // permission on every request, and the database checks each write again.
        Route::get('/people', People\Index::class)->name('people.index');
        Route::get('/people/new', People\Form::class)->name('people.create');
        Route::get('/people/load', People\Import::class)->name('people.import');
        Route::get('/people/receipt-sms', People\ReceiptSms::class)->name('people.receipt-sms');
        Route::get('/people/load/template', function () {
            $path = tempnam(sys_get_temp_dir(), 'members');
            MemberSheet::write($path);

            return response()->download($path, 'members-template.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend();
        })->middleware('can:members.manage')->name('people.import.template');
        // Phase 8: a member moves to or from another church on the platform (part 42).
        Route::get('/member-transfers', People\Transfers::class)->name('member-transfers');
        Route::get('/people/{person}', People\Show::class)->name('people.show');
        Route::get('/people/{person}/change', People\Form::class)->name('people.edit');
        Route::get('/households', Households\Index::class)->name('households.index');
        Route::get('/households/{household}', Households\Show::class)->name('households.show');
        Route::get('/groups', Groups\Index::class)->name('groups.index');
        Route::get('/groups/{group}', Groups\Show::class)->name('groups.show');

        // Phase 2: collections, from the teller's desk to the Sabbath close.
        // Every money step on these screens is a database function.
        Route::get('/receipts', Collections\Receipts::class)->name('receipts.index');
        Route::get('/receipts/new', Collections\Desk::class)->name('receipts.create');
        // the same desk laid out for the everyday cases: tithe, offerings, or one amount halved between them
        Route::get('/receipts/quick', Collections\QuickDesk::class)->name('receipts.quick');
        Route::get('/receipts/print/{run}', Collections\PrintRun::class)->name('receipts.print');
        Route::get('/receipts/{receipt}', Collections\Receipt::class)->name('receipts.show');
        Route::get('/batches', Collections\Batches::class)->name('batches.index');
        Route::get('/teller-day', Collections\TellerDay::class)->name('teller-day');
        Route::get('/approvals', Collections\Approvals::class)->name('approvals');
        Route::get('/sabbaths', Collections\Sabbaths::class)->name('sabbaths');
        Route::get('/pledges', Collections\Pledges::class)->name('pledges');
        Route::get('/settings/messages', Settings\Messages::class)->name('settings.messages');
        Route::get('/receipt-messages', Messages\ReceiptMessages::class)->name('receipt-messages');
        Route::get('/bulk-sms', Messages\BulkSms::class)->name('bulk-sms');
        Route::get('/bulk-sms/template', function () {
            $path = tempnam(sys_get_temp_dir(), 'phones');
            PhoneList::writeTemplate($path);

            return response()->download($path, 'sms-list-template.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend();
        })->middleware('can:sms.bulk')->name('bulk-sms.template');

        // Phase 3: money between the safe and the bank under two-person control,
        // and the statement of each money account.
        Route::get('/transfers', Banking\Transfers::class)->name('transfers');
        Route::get('/statements', Banking\Statement::class)->name('statements');

        // Loading a bank or M-Pesa statement and matching it to what is recorded
        // (part 34). The screen reads the file; the database does the rest.
        Route::get('/reconciliation', Banking\Reconciliation::class)->name('reconciliation');

        Route::get('/funds', Banking\Funds::class)->name('funds');

        // Payer floats and moves between funds: asked for by one person and
        // approved by another, each step a database function (part 32).
        Route::get('/floats', Banking\Floats::class)->name('floats');
        Route::get('/fund-moves', Banking\FundMoves::class)->name('fund-moves');

        // Phase 4: paying out. Requests, vouchers, voids and the remittance are
        // database steps; two different people are on every payment.
        Route::get('/expenses', Payments\Requests::class)->name('expenses.index');
        Route::get('/payments', Payments\Vouchers::class)->name('payments.index');
        Route::get('/payments/{payment}', Payments\Voucher::class)->name('payments.show');
        Route::get('/remittance', Payments\Remittance::class)->name('remittance');
        Route::get('/payees', Payments\Payees::class)->name('payees');

        // Phase 5: going live and closing the month. Opening balances, the month
        // close and the year end are database steps; the two reports are read
        // from the ledger by database functions.
        Route::get('/go-live', GoLive::class)->name('go-live');
        Route::get('/opening-balances', Ledger\OpeningBalances::class)->name('opening-balances');
        Route::get('/month-close', Ledger\MonthClose::class)->name('month-close');
        Route::get('/reports/treasurer', Reports\TreasurerReport::class)->name('reports.treasurer');
        Route::get('/reports/balances', Reports\CurrentBalances::class)->name('reports.balances');

        // Phase 6: the reports and the budgets. Every figure comes from a database
        // function that checks the permission itself (parts 31 and 36); a report is
        // the same tables on the screen, in the Excel file and in the PDF.
        Route::get('/reports', Reports\Index::class)->name('reports.index');
        Route::get('/reports/receipts', Reports\PrintReceipts::class)->name('reports.receipts');
        Route::get('/reports/{report}', Reports\Show::class)->name('reports.show');
        // The teller's own daily collection (part 58), for the menu: a report like the others.
        Route::redirect('/my-collection', '/reports/my-collection')->name('my-collection');
        Route::get('/reports/{report}/download/{format}', function (Request $request, string $report, string $format) {
            $class = Report::ALL[$report] ?? abort(404);
            abort_unless(collect($class::PERMISSIONS)->every(fn ($code) => $request->user()->can($code)), 403);
            $dates = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);
            $from = $dates['from'] ?? $dates['to'];
            $db = DB::connection('staff');

            return Download::respond(
                (new $class)->document($db, $from, $dates['to']),
                $format,
                $report.'-'.($class::RANGE ? $from.'-to-' : '').$dates['to'],
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('reports.download');

        Route::get('/people/{person}/statement', People\Statement::class)->name('people.statement');
        Route::get('/people/{person}/statement/download/{format}', function (Request $request, string $person, string $format) {
            abort_unless($request->user()->can('receipts.view') && $request->user()->can('members.view'), 403);
            $asked = $request->validate([
                'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'basis' => 'nullable|in:sabbath,actual',
            ]);
            $db = DB::connection('staff');
            abort_unless(Str::isUuid($person) && $db->table('people')->where('id', $person)->exists(), 404);

            // a statement is for the giver: it is written in the church's language, not the user's
            $mine = app()->getLocale();
            app()->setLocale(Language::ofChurch());
            try {
                $data = MemberStatement::figures($db, $person, $asked['from'], $asked['to'], ($asked['basis'] ?? 'sabbath') === 'actual');

                return Download::respond(
                    MemberStatement::document($data),
                    $format,
                    'statement-'.($data['header']['member_number'] ?: $data['header']['name']).'-'.$asked['from'].'-to-'.$asked['to'],
                    (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
                );
            } finally {
                app()->setLocale($mine);
            }
        })->name('people.statement.download');

        Route::get('/budgets', Budgets\Index::class)->name('budgets.index');
        // The conference's goals for tithe and offerings, kept beside the budget (part 37).
        Route::get('/budgets/goals', Budgets\Goals::class)->name('budgets.goals');
        Route::get('/budgets/goals/download/{format}', function (Request $request, string $format) {
            abort_unless($request->user()->can('budgets.manage') || $request->user()->can('budgets.approve') || $request->user()->can('budgets.view'), 403);
            $asked = $request->validate(['year' => 'required|uuid', 'asOf' => 'nullable|date_format:Y-m-d']);
            $db = DB::connection('staff');
            abort_unless($db->table('fiscal_years')->where('id', $asked['year'])->exists(), 404);
            $data = ConferenceGoals::figures($db, $asked['year'], $asked['asOf'] ?? null);

            return Download::respond(
                ConferenceGoals::document($db, $data),
                $format,
                'conference-goals-'.$data['fiscal_year'].'-'.$data['as_of'],
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('budgets.goals.download');
        Route::get('/budgets/{budget}', Budgets\Show::class)->name('budgets.show');
        Route::get('/budgets/{budget}/download/{format}', function (Request $request, string $budget, string $format) {
            abort_unless($request->user()->can('budgets.manage') || $request->user()->can('budgets.approve') || $request->user()->can('budgets.view'), 403);
            $asked = $request->validate(['asOf' => 'nullable|date_format:Y-m-d']);
            $db = DB::connection('staff');
            abort_unless(Str::isUuid($budget) && $db->table('budgets')->where('id', $budget)->exists(), 404);
            $data = BudgetAgainstActual::figures($db, $budget, $asked['asOf'] ?? null);

            return Download::respond(
                BudgetAgainstActual::document($db, $data),
                $format,
                'budget-'.$data['name'].'-'.$data['fiscal_year'].'-v'.$data['version'].'-'.$data['as_of'],
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('budgets.download');

        // Phase 7: the staff side of the member app. Members' gifts wait for a teller,
        // the treasury office answers the chat, and the office links the sign-ups the
        // database could not link by itself. Every step is a database function.
        Route::get('/member-gifts', MemberApp\Gifts::class)->name('member-gifts');
        Route::get('/member-chat', MemberApp\Inbox::class)->name('member-chat');
        Route::get('/member-signups', MemberApp\SignUps::class)->name('member-signups');
        Route::get('/member-chat/file/{attachment}', function (string $attachment) {
            abort_unless(Str::isUuid($attachment), 404);
            // row-level security shows the file's record only to this church's users with 'members.chat'
            $file = DB::connection('staff')->table('member_message_attachments')->where('id', $attachment)->first();
            abort_if($file === null, 404);

            return ChatFiles::respond($file->storage_key, $file->file_name, $file->content_type);
        })->name('member-chat.file');

        // Phase 8: the fixed asset register (part 44). A list beside the books: the
        // database decides who reads it ('assets.view') and who changes it
        // ('assets.manage'), and nothing here posts to the ledger.
        Route::get('/assets', Assets\Index::class)->name('assets.index');
        Route::get('/assets/new', Assets\Form::class)->name('assets.create');
        Route::get('/assets/download/{format}', function (Request $request, string $format) {
            abort_unless($request->user()->can('assets.view') || $request->user()->can('assets.manage'), 403);
            $asked = $request->validate(['asOf' => 'nullable|date_format:Y-m-d|before_or_equal:today']);
            $db = DB::connection('staff');
            $day = $asked['asOf'] ?? (string) $db->scalar('select church_today()');

            return Download::respond(
                AssetRegister::document($db, $day),
                $format,
                'fixed-assets-'.$day,
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('assets.download');
        Route::get('/assets/{asset}', Assets\Show::class)->name('assets.show');
        Route::get('/assets/{asset}/change', Assets\Form::class)->name('assets.edit');

        // Phase 8: campaign reporting (part 45). How far each pledge campaign has
        // come against its goal. Every figure is a database function's, which
        // checks who asks and leaves givers' names out where they may not be seen.
        Route::get('/campaigns', Campaigns\Index::class)->name('campaigns.index');
        Route::get('/campaigns/download/{format}', function (Request $request, string $format) {
            abort_unless($request->user()->can('ledger.view') || $request->user()->can('pledges.manage'), 403);
            $asked = $request->validate(['asOf' => 'nullable|date_format:Y-m-d|before_or_equal:today']);
            $db = DB::connection('staff');
            $day = $asked['asOf'] ?? (string) $db->scalar('select church_today()');

            return Download::respond(
                CampaignReport::overview($db, $day),
                $format,
                'campaigns-'.$day,
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('campaigns.download');
        Route::get('/campaigns/{campaign}', Campaigns\Show::class)->name('campaigns.show');
        Route::get('/campaigns/{campaign}/download/{format}', function (Request $request, string $campaign, string $format) {
            abort_unless($request->user()->can('ledger.view') || $request->user()->can('pledges.manage'), 403);
            abort_unless(Str::isUuid($campaign), 404);
            $asked = $request->validate(['asOf' => 'nullable|date_format:Y-m-d|before_or_equal:today']);
            $db = DB::connection('staff');
            $name = $db->table('pledge_campaigns')->where('id', $campaign)->value('name') ?? abort(404);
            $day = $asked['asOf'] ?? (string) $db->scalar('select church_today()');

            return Download::respond(
                CampaignReport::document($db, $campaign, $day),
                $format,
                'campaign-'.$name.'-'.$day,
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('campaigns.report');

        // Phase 8: payroll (part 46). The workers the church pays itself, the month's
        // pay run prepared by one person and approved by another, and its papers.
        // Every step is a database function, and the database keeps pay from those
        // who hold none of the payroll permissions.
        Route::get('/payroll', Payroll\Index::class)->name('payroll.index');
        Route::get('/payroll/workers', Payroll\Workers::class)->name('payroll.workers');
        Route::get('/payroll/summary', Payroll\Summary::class)->name('payroll.summary');
        Route::get('/payroll/summary/download/{format}', function (Request $request, string $format) {
            abort_unless(collect(['payroll.view', 'payroll.manage', 'payroll.approve'])->contains(fn ($code) => $request->user()->can($code)), 403);
            $asked = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
            $db = DB::connection('staff');

            return Download::respond(
                PayrollPapers::summary($db, $asked['from'], $asked['to']),
                $format,
                'payroll-'.substr($asked['from'], 0, 7).'-to-'.substr($asked['to'], 0, 7),
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('payroll.summary.download');
        Route::get('/payroll/runs/{run}', Payroll\Run::class)->name('payroll.run');
        Route::get('/payroll/runs/{run}/download/{format}', function (Request $request, string $run, string $format) {
            abort_unless(collect(['payroll.view', 'payroll.manage', 'payroll.approve'])->contains(fn ($code) => $request->user()->can($code)), 403);
            abort_unless(Str::isUuid($run), 404);
            $db = DB::connection('staff');
            $row = $db->table('payroll_runs')->where('id', $run)->first() ?? abort(404);

            return Download::respond(
                PayrollPapers::sheet($db, $run),
                $format,
                'pay-sheet-'.substr($row->period_month, 0, 7).'-'.$row->run_number,
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('payroll.sheet');
        Route::get('/payroll/runs/{run}/payslip/{line}', function (Request $request, string $run, string $line) {
            abort_unless(collect(['payroll.view', 'payroll.manage', 'payroll.approve'])->contains(fn ($code) => $request->user()->can($code)), 403);
            abort_unless(Str::isUuid($run) && Str::isUuid($line), 404);
            $db = DB::connection('staff');
            $row = $db->table('payroll_runs')->where('id', $run)->first() ?? abort(404);
            $worker = $db->table('payroll_run_lines')->where('id', $line)->where('run_id', $run)->value('worker_name') ?? abort(404);

            return Download::respond(
                PayrollPapers::payslip($db, $run, $line) ?? abort(404),
                'pdf',
                'payslip-'.substr($row->period_month, 0, 7).'-'.$worker,
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('payroll.payslip');

        // The audit log: who added, changed or deleted what, and when. Read through
        // audit_trail (part 39), which asks for 'audit.view'.
        Route::get('/audit', Audit\Index::class)->name('audit');
        Route::get('/audit/download/{format}', function (Request $request, string $format) {
            abort_unless($request->user()->can('audit.view'), 403);
            $asked = $request->validate([
                'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from',
                'table' => 'nullable|string|max:63', 'user' => 'nullable|uuid', 'action' => 'nullable|in:INSERT,UPDATE,DELETE', 'search' => 'nullable|string|max:100',
            ]);
            $db = DB::connection('staff');

            return Download::respond(
                AuditTrail::document($db, $asked['from'], $asked['to'], $asked['table'] ?? null, $asked['user'] ?? null, $asked['action'] ?? null, $asked['search'] ?? null),
                $format,
                'audit-log-'.$asked['from'].'-to-'.$asked['to'],
                (string) $db->table('churches')->where('id', session('church_id'))->value('timezone'),
            );
        })->name('audit.download');

        // Phase 8: the conference's reports across its churches (part 43). For the
        // users a platform admin named for a conference; they need no church. Each
        // report is a database function that checks who asks and gives totals per
        // church only.
        Route::get('/conference', Conference\Index::class)->name('conference.index');
        Route::get('/conference/{report}', Conference\Show::class)->name('conference.show');
        Route::get('/conference/{report}/download/{format}', function (Request $request, Conferences $conferences, string $report, string $format) {
            $class = ConferenceReport::ALL[$report] ?? abort(404);
            $asked = $request->validate(['org' => 'required|uuid', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);
            abort_unless(isset($conferences->mine()[$asked['org']]), 403);
            $from = $asked['from'] ?? $asked['to'];
            $frame = $conferences->frame($asked['org']);

            return Download::respond(
                (new $class)->document(DB::connection('staff'), $asked['org'], $from, $asked['to']),
                $format,
                'conference-'.$report.'-'.($frame['short_name'] ?: $frame['name']).'-'.($class::RANGE ? $from.'-to-' : '').$asked['to'],
                (string) $frame['timezone'],
            );
        })->name('conference.download');

        // Phase 1: the church's own setup
        Route::get('/users', Users\Index::class)->name('users.index');
        Route::get('/users/roles', Users\Roles::class)->name('roles.index');
        Route::get('/settings', Settings\Church::class)->name('settings.church');
        Route::get('/settings/money-accounts', Settings\MoneyAccounts::class)->name('money-accounts.index');
        Route::get('/settings/giving', Settings\Giving::class)->name('giving-setup');
        Route::get('/settings/accounts', Settings\Accounts::class)->name('ledger-accounts');

        // Phase 1: the platform admin
        Route::get('/platform/churches', Platform\Churches::class)->name('platform.churches');
        Route::get('/platform/churches/{church}', Platform\Church::class)->name('platform.churches.show');
        Route::get('/platform/packages', Platform\Packages::class)->name('platform.packages');
        // The conferences, and the people named to read each one's reports (part 43).
        Route::get('/platform/conferences', Platform\Conferences::class)->name('platform.conferences');

        // Phase 8: platform billing (part 40). A church reads its own invoices with
        // 'billing.view'; the database gives the PDF's invoice to nobody else.
        Route::get('/platform/invoices', Platform\Invoices::class)->name('platform.invoices');
        Route::get('/platform/invoices/{invoice}', Platform\Invoice::class)->name('platform.invoices.show');
        Route::get('/platform/server', Platform\Server::class)->name('platform.server');
        // The platform's WhatsApp wordings, where each stands with WhatsApp, and the units a message uses (part 41).
        Route::get('/platform/whatsapp', Platform\WhatsApp::class)->name('platform.whatsapp');
        Route::get('/billing', Settings\Billing::class)->name('billing');
        Route::get('/invoices/{invoice}/pdf', function (string $invoice) {
            abort_unless(Str::isUuid($invoice), 404);
            $db = DB::connection('staff');
            $row = Invoices::find($db, $invoice);
            abort_if($row === null, 404);

            return Download::respond(Invoices::document($db, $row), 'pdf', $row->invoice_number,
                (string) $db->table('churches')->where('id', $row->church_id)->value('timezone'));
        })->name('invoices.pdf');
    });
});
