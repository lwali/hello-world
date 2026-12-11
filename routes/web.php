<?php

use App\Http\Middleware\EnsureChurchChosen;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Auth\ChooseChurch;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Banking;
use App\Livewire\Collections;
use App\Livewire\GoLive;
use App\Livewire\Groups;
use App\Livewire\Home;
use App\Livewire\Households;
use App\Livewire\Ledger;
use App\Livewire\Messages;
use App\Livewire\Payments;
use App\Livewire\People;
use App\Livewire\Platform;
use App\Livewire\Reports;
use App\Livewire\Settings;
use App\Livewire\Users;
use App\Messaging\PhoneList;
use App\People\MemberSheet;
use App\Support\Language;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// English or Swahili, from the sign-in page or the frame. A signed-in user's
// choice is kept by the database (set_my_language, part 29).
Route::post('/language/{code}', function (Request $request, string $code) {
    abort_unless(Language::has($code), 404);
    Language::choose($code, $request->user() !== null);

    return back();
})->name('language');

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
        Route::get('/people/load/template', function () {
            $path = tempnam(sys_get_temp_dir(), 'members');
            MemberSheet::write($path);

            return response()->download($path, 'members-template.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend();
        })->middleware('can:members.manage')->name('people.import.template');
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
        Route::get('/receipts/print/{run}', Collections\PrintRun::class)->name('receipts.print');
        Route::get('/receipts/{receipt}', Collections\Receipt::class)->name('receipts.show');
        Route::get('/batches', Collections\Batches::class)->name('batches.index');
        Route::get('/teller-day', Collections\TellerDay::class)->name('teller-day');
        Route::get('/approvals', Collections\Approvals::class)->name('approvals');
        Route::get('/sabbaths', Collections\Sabbaths::class)->name('sabbaths');
        Route::get('/pledges', Collections\Pledges::class)->name('pledges');
        Route::get('/settings/messages', Settings\Messages::class)->name('settings.messages');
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

        // Phase 1: the church's own setup
        Route::get('/users', Users\Index::class)->name('users.index');
        Route::get('/users/roles', Users\Roles::class)->name('roles.index');
        Route::get('/settings', Settings\Church::class)->name('settings.church');
        Route::get('/settings/money-accounts', Settings\MoneyAccounts::class)->name('money-accounts.index');

        // Phase 1: the platform admin
        Route::get('/platform/churches', Platform\Churches::class)->name('platform.churches');
        Route::get('/platform/churches/{church}', Platform\Church::class)->name('platform.churches.show');
        Route::get('/platform/packages', Platform\Packages::class)->name('platform.packages');
    });
});
