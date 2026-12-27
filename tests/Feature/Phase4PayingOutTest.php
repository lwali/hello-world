<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Banking;
use App\Livewire\Payments;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 4: paying out. Expense requests, payment vouchers, the two-person
 * void of a payment and the remittance to the conference, on screens. Every
 * step is the database's; these tests drive the screens and then look at what
 * the database recorded.
 *
 * Posted money cannot be deleted, so the tests leave their vouchers behind
 * and work from the balances they find.
 */
class Phase4PayingOutTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private function account(string $name): string
    {
        return $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
    }

    private function fund(string $code): string
    {
        return $this->owner()->table('funds')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
    }

    private function category(string $name): string
    {
        return $this->owner()->table('expense_categories')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
    }

    private function holds(string $accountId): float
    {
        return (float) $this->owner()->scalar(
            "select coalesce(sum(l.debit - l.credit), 0) from journal_lines l join journal_entries e on e.id = l.entry_id and e.status = 'posted'
              where l.money_account_id = ?", [$accountId]
        );
    }

    private function fundHolds(string $code): float
    {
        return (float) $this->owner()->table('v_fund_balances')->where('fund_id', $this->fund($code))->value('balance');
    }

    private function owed(string $code): float
    {
        return (float) $this->owner()->table('v_remittance_due')->where('fund_id', $this->fund($code))->value('amount_due');
    }

    /** A teller takes cash for one kind of giving; the batch is counted and the cash handed to the safe. */
    private function cashInTheSafe(float $amount, string $category): void
    {
        $receipt = $this->issueReceipt('teller1', self::GRACE, $amount, $category);
        $batch = $this->owner()->table('receipts')->where('id', $receipt)->value('batch_id');
        $safe = $this->account('Main safe');

        $handover = $this->asUser('teller1', function () use ($batch, $amount, $safe) {
            DatabaseFunction::call('close_collection_batch', [$batch, $amount, $this->userId('teller2')]);

            return DatabaseFunction::value('request_cash_handover', [$safe]);
        });
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_money_transfer', [$handover]));
    }

    /** Ask for an expense on the screen; returns the request as the database holds it. */
    private function ask(string $user, string $what, array $lines, string $fund = 'LOCAL'): object
    {
        $this->onScreen($user, function () use ($what, $lines, $fund) {
            $screen = Livewire::test(Payments\Requests::class)->set('fundId', $this->fund($fund))->set('description', $what);
            $i = 0;
            foreach ($lines as $category => $amount) {
                if ($i > 0) {
                    $screen->call('addLine');
                }
                $screen->set("lines.{$i}.categoryId", $this->category($category))->set("lines.{$i}.amount", (string) $amount);
                $i++;
            }
            $screen->call('ask')->assertHasNoErrors()->assertSee('is waiting for a second person');
        });

        return $this->owner()->table('expense_requests')->where('church_id', Demo::CHURCH_A)->where('description', $what)
            ->orderByDesc('created_at')->first();
    }

    private function request(string $id): object
    {
        return $this->owner()->table('v_expense_requests')->where('request_id', $id)->first();
    }

    private function payment(string $id): object
    {
        return $this->owner()->table('payments')->where('id', $id)->first();
    }

    private function latestPayment(string $kind = 'expense'): object
    {
        return $this->owner()->table('payments')->where('church_id', Demo::CHURCH_A)->where('kind', $kind)->orderByDesc('created_at')->first();
    }

    private function refused(string $user, string $function, array $arguments, string $because): void
    {
        try {
            $this->asUser($user, fn () => DatabaseFunction::call($function, $arguments));
            $this->fail("{$user} was allowed {$function}");
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString($because, $e->getMessage());
        }
    }

    public function test_screens_open_by_permission(): void
    {
        // the Assistant Treasurer asks for expenses and prepares vouchers and the remittance (part 60), for the Treasurer to approve
        $this->signedIn('assistant')->get('/expenses')->assertOk()->assertSee('Ask for an expense');
        $this->get('/payments')->assertOk()->assertSee('Prepare a voucher');
        $this->get('/remittance')->assertOk()->assertSee('Prepare a remittance');
        $this->get('/payees')->assertOk()->assertSee('Add a payee')->assertDontSee('Add a category');
        $this->get('/funds')->assertOk()->assertSee('Held for the conference');

        // the Treasurer does all of it
        $this->signedIn('treasurer')->get('/expenses')->assertOk()->assertSee('Ask for an expense');
        $this->get('/payments')->assertOk()->assertSee('Prepare a voucher');
        $this->get('/remittance')->assertOk()->assertSee('Prepare a remittance');
        $this->get('/payees')->assertOk()->assertSee('Add a payee')->assertSee('Add a category');

        // an Elder asks for expenses and approves requests; vouchers and the remittance are not the Elder's (part 60)
        $this->signedIn('pastor')->get('/expenses')->assertOk()->assertSee('Ask for an expense');
        $this->get('/payments')->assertForbidden();
        $this->get('/remittance')->assertForbidden();
        $this->get('/payees')->assertForbidden();

        // the Administrator has no posting rights (part 26): sets up the expense categories and reads the balances
        $this->signedIn('admin')->get('/expenses')->assertForbidden();
        $this->get('/payments')->assertForbidden();
        $this->get('/remittance')->assertForbidden();
        $this->get('/payees')->assertOk()->assertSee('Add a category')->assertDontSee('Add a payee');
        $this->get('/funds')->assertOk();

        foreach (['teller1', 'clerk'] as $user) {
            $this->signedIn($user);
            foreach (['/expenses', '/payments', '/remittance', '/payees', '/funds'] as $path) {
                $this->get($path)->assertForbidden();
            }
        }
    }

    public function test_a_request_is_approved_by_someone_else_paid_by_a_voucher_two_people_are_on_and_voided_by_two(): void
    {
        $this->cashInTheSafe(60000, 'BUDGET');
        $safe = $this->account('Main safe');
        $safeHeld = $this->holds($safe);
        $fundHeld = $this->fundHolds('LOCAL');
        $this->assertGreaterThanOrEqual(60000, $fundHeld);

        // the form checks what is typed; conference money cannot be asked for
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Requests::class)
            ->call('ask')->assertHasErrors(['fundId', 'description', 'lines.0.categoryId', 'lines.0.amount'])
            ->set('fundId', $this->fund('TITHE'))->set('description', 'From tithe')
            ->set('lines.0.categoryId', $this->category('Transport'))->set('lines.0.amount', '100')
            ->call('ask')->assertHasErrors('database')->assertSee('remitted and not spent'));

        // the Assistant Treasurer asks: two lines, one total, numbered and waiting
        $asked = $this->ask('assistant', 'P4 youth camp', ['Electricity and water' => '30,000', 'Transport' => 10000]);
        $this->assertSame('submitted', $asked->status);
        $this->assertSame('40000.00', $asked->total_amount);
        $this->assertNotNull($asked->request_number);
        $this->assertSame($this->userId('assistant'), $asked->requested_by);

        // who decides: not the Assistant Treasurer (no permission), not the Administrator, not the one who asked
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Requests::class)
            ->assertSee('P4 youth camp')->assertSee('withdraw')
            ->call('approve', $asked->id)->assertHasErrors('database')->assertSee('expenses.approve'));
        $this->refused('admin', 'approve_expense_request', [$asked->id], 'expenses.approve');
        $own = $this->ask('treasurer', 'P4 own request', ['Transport' => 500]);
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Requests::class)
            ->call('approve', $own->id)->assertHasErrors('database')->assertSee('someone other than the person who asked')
            ->call('cancel', $own->id)->assertHasNoErrors());
        $this->assertSame('cancelled', $this->request($own->id)->status);

        // a refusal needs a reason, and it is kept with who refused
        $refused = $this->ask('assistant', 'P4 refused request', ['Other' => 700]);
        $this->onScreen('pastor', fn () => Livewire::test(Payments\Requests::class)
            ->call('show', 'refuse', $refused->id)
            ->call('refuse', $refused->id)->assertHasErrors('database')
            ->set('reason', 'Not in the budget')->call('refuse', $refused->id)->assertHasNoErrors());
        $this->assertSame('rejected', $this->request($refused->id)->status);
        $this->assertSame('Not in the budget', $this->request($refused->id)->decision_note);
        $this->assertSame('Paulo Pastor', $this->request($refused->id)->decided_by_name);

        // a voucher pays only an approved request
        $this->refused('assistant', 'prepare_payment_voucher', [$safe, 'cash', json_encode([['expense_request_id' => $asked->id, 'amount' => 100]])], 'only an approved request');

        // the Treasurer approves with the board minute
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Requests::class)
            ->call('show', 'approve', $asked->id)->set('reason', 'Board minute 12')
            ->call('approve', $asked->id)->assertHasNoErrors()->assertSee('was approved'));
        $this->assertSame('approved', $this->request($asked->id)->status);
        $this->assertSame('Board minute 12', $this->request($asked->id)->decision_note);

        // the Assistant Treasurer prepares the voucher: not more than the request, and a way of paying that fits the account
        $this->refused('assistant', 'prepare_payment_voucher', [$safe, 'cheque', json_encode([['expense_request_id' => $asked->id, 'amount' => 100]]), null, null, null, 'CHQ 1'], 'paid from a bank account');
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->assertSee('P4 youth camp')
            ->call('prepare')->assertHasErrors(['accountId', 'chosen'])
            ->set('accountId', $safe)->set('chosen', [$asked->id])->set("amounts.{$asked->id}", '50000')
            ->call('prepare')->assertHasErrors('database')->assertSee('is more than that')
            ->set("amounts.{$asked->id}", '')
            ->call('prepare')->assertHasNoErrors()->assertSee('waiting for a second person'));

        $voucher = $this->latestPayment();
        $this->assertSame('pending_approval', $voucher->status);
        $this->assertSame('40000.00', $voucher->total_amount);
        $this->assertSame($this->userId('assistant'), $voucher->prepared_by);
        $lines = $this->owner()->table('payment_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.payment_id', $voucher->id)->orderBy('l.line_no')->get(['l.id', 'a.code', 'l.amount', 'l.expense_request_id', 'l.fund_id']);
        $this->assertSame([['5100', '30000.00'], ['5800', '10000.00']], $lines->map(fn ($l) => [$l->code, $l->amount])->all());
        $this->assertSame($this->fund('LOCAL'), $lines[0]->fund_id);

        // what is on a waiting voucher cannot be put on a second one
        $this->refused('treasurer', 'prepare_payment_voucher', [$safe, 'cash', json_encode([['expense_request_id' => $asked->id, 'amount' => 1]])], 'no other voucher pays or is waiting to pay');

        // nobody approves a voucher they prepared; the Administrator and a teller cannot approve at all
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approve', $voucher->id)->assertHasErrors('database')->assertSee('someone other than the person who prepared it'));
        $this->refused('admin', 'approve_payment', [$voucher->id], 'payments.approve');
        $this->refused('teller1', 'approve_payment', [$voucher->id], 'payments.approve');
        $this->refused('pastor', 'approve_payment', [$voucher->id], 'payments.approve');
        $this->refused('teller1', 'pay_payment_voucher', [$voucher->id], 'must be approved');

        // the Treasurer sends it back with a reason; the one who prepared it sends it again
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->assertSee('Asha Assistant')
            ->call('show', 'back', $voucher->id)
            ->call('sendBack', $voucher->id)->assertHasErrors('database')
            ->set('reason', 'Attach the quotation')->call('sendBack', $voucher->id)->assertHasNoErrors());
        $this->assertSame('draft', $this->payment($voucher->id)->status);
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->assertSee('Attach the quotation')->assertSee('Send again')
            ->call('resend', $voucher->id)->assertHasNoErrors());

        // the Treasurer approves; then it is paid, numbered and in the ledger
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approve', $voucher->id)->assertHasNoErrors()->assertSee('It can now be paid'));
        $this->assertSame($this->userId('treasurer'), $this->payment($voucher->id)->approved_by);
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('pay', $voucher->id)->assertHasNoErrors()->assertSee('was paid and posted to the ledger'));

        $paid = $this->payment($voucher->id);
        $this->assertSame('paid', $paid->status);
        $this->assertNotNull($paid->voucher_number);
        $this->assertSame('paid', $this->request($asked->id)->status);
        $this->assertSame(round($safeHeld - 40000, 2), $this->holds($safe));
        $this->assertSame(round($fundHeld - 40000, 2), $this->fundHolds('LOCAL'));

        // the voucher's own page, the safe's statement and the fund's statement show it
        $this->signedIn('treasurer')->get('/payments/'.$voucher->id)->assertOk()
            ->assertSee($paid->voucher_number)->assertSee('P4 youth camp')->assertSee('Main safe')->assertSee($asked->request_number)
            ->assertSee('Received by (name and signature)')->assertSee('Ask to void the whole voucher');
        $this->get('/statements?account='.$safe)->assertOk()->assertSee($paid->voucher_number);
        $this->get('/funds?fund='.$this->fund('LOCAL'))->assertOk()->assertSee($paid->voucher_number)->assertSee(number_format($fundHeld - 40000, 2));
        $this->get('/payments/'.$this->latestPayment()->id.'x')->assertNotFound();

        // one line is voided: one person asks with a reason, another approves; the request can be paid again for that part
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Voucher::class, ['payment' => $voucher->id])
            ->call('show', $lines[1]->id)
            ->call('askVoid')->assertHasErrors('database')
            ->set('reason', 'The bus was not hired')->call('askVoid')->assertHasNoErrors()->assertSee('A void is waiting for approval'));
        $void = $this->owner()->table('void_requests')->where('payment_id', $voucher->id)->where('status', 'pending')->value('id');
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approveVoid', $void)->assertHasErrors('database'));
        $this->refused('assistant', 'approve_void_request', [$void], 'payments.approve');
        $this->refused('admin', 'approve_void_request', [$void], 'payments.approve');
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approveVoid', $void)->assertHasNoErrors()->assertSee('The void was approved'));

        $this->assertSame('paid', $this->payment($voucher->id)->status);
        $this->assertSame('approved', $this->request($asked->id)->status);
        $this->assertSame('10000.00', $this->request($asked->id)->left_to_pay);
        $this->assertSame($safeHeld - 30000, $this->holds($safe));

        // the whole voucher is voided the same way; a refusal needs a reason and leaves the payment standing
        $askAll = fn (string $why) => $this->onScreen('assistant', fn () => Livewire::test(Payments\Voucher::class, ['payment' => $voucher->id])
            ->call('show', 'all')->set('reason', $why)->call('askVoid')->assertHasNoErrors());
        $pending = fn () => $this->owner()->table('void_requests')->where('payment_id', $voucher->id)->where('status', 'pending')->value('id');

        $askAll('Paid twice');
        $void = $pending();
        $this->refused('pastor', 'approve_void_request', [$void], 'payments.approve');
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('show', 'refuse-void', $voucher->id)
            ->call('refuseVoid', $void)->assertHasErrors('database')
            ->set('reason', 'It was paid once')->call('refuseVoid', $void)->assertHasNoErrors());
        $this->assertSame('paid', $this->payment($voucher->id)->status);

        $askAll('The camp was called off');
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approveVoid', $pending())->assertHasNoErrors());

        $this->assertSame('voided', $this->payment($voucher->id)->status);
        $this->assertSame('40000.00', $this->request($asked->id)->left_to_pay);
        $this->assertSame($safeHeld, $this->holds($safe));
        $this->assertSame($fundHeld, $this->fundHolds('LOCAL'));
        $this->signedIn('treasurer')->get('/payments/'.$voucher->id)->assertOk()->assertSee('The camp was called off')->assertDontSee('Ask to void the whole voucher');
    }

    public function test_a_payment_that_would_take_a_fund_below_zero_is_refused(): void
    {
        $safe = $this->account('Main safe');
        $tooMuch = $this->fundHolds('WELFARE') + 5000;

        $asked = $this->ask('assistant', 'P4 more than the fund holds', ['Welfare and relief' => $tooMuch], 'WELFARE');
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_expense_request', [$asked->id]));
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->set('accountId', $safe)->set('chosen', [$asked->id])->call('prepare')->assertHasNoErrors());
        $voucher = $this->latestPayment();

        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approve', $voucher->id)->assertHasErrors('database')->assertSee('a fund cannot go below zero'));
        $this->assertSame('pending_approval', $this->payment($voucher->id)->status);

        // the one who prepared it discards it; the request is free to be paid again
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('discard', $voucher->id)->assertHasNoErrors());
        $this->assertNull($this->owner()->table('payments')->where('id', $voucher->id)->first());
        $this->asUser('treasurer', fn () => DatabaseFunction::call('cancel_expense_request', [$asked->id, 'Test finished']));
    }

    public function test_what_is_owed_to_the_conference_is_remitted_with_two_people(): void
    {
        $this->cashInTheSafe(50000, 'TITHE');
        $safe = $this->account('Main safe');
        $tithe = $this->fund('TITHE');
        $owed = $this->owed('TITHE');
        $safeHeld = $this->holds($safe);
        $this->assertGreaterThanOrEqual(50000, $owed);

        // the screen offers all that is owed; more than that is refused at once
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Remittance::class)
            ->assertSet("amounts.{$tithe}", number_format($owed, 2, '.', ''))
            ->call('prepare')->assertHasErrors('accountId')
            ->set('accountId', $safe)->set('amounts', [$tithe => (string) ($owed + 1)])
            ->call('prepare')->assertHasErrors('database')->assertSee('less than')
            ->set('amounts', [$tithe => '20,000'])->set('periodStart', '2026-12-01')->set('periodEnd', '2026-12-05')
            ->call('prepare')->assertHasNoErrors()->assertSee('waiting for a second person'));

        $voucher = $this->latestPayment('remittance');
        $this->assertSame('pending_approval', $voucher->status);
        $this->assertSame('20000.00', $voucher->total_amount);
        $this->assertSame('2026-12-01', $voucher->period_start);
        $payee = $this->owner()->table('payees')->where('id', $voucher->payee_id)->first();
        $this->assertSame('Demo Conference', $payee->name);
        $this->assertSame(Demo::CONFERENCE, $payee->organization_id);
        $line = $this->owner()->table('payment_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.payment_id', $voucher->id)->first(['a.system_tag', 'l.fund_id', 'l.amount']);
        $this->assertSame(['due_conference_tithe', $tithe, '20000.00'], [$line->system_tag, $line->fund_id, $line->amount]);

        // what is on a remittance not yet paid counts against the next one
        $this->refused('treasurer', 'prepare_remittance', [$safe, 'cash', '2026-12-01', '2026-12-05', json_encode([['fund_id' => $tithe, 'amount' => $owed]])], 'already on a remittance that is not yet paid');
        // an Elder prepares none (remittances.manage); only a conference fund is remitted
        $this->refused('pastor', 'prepare_remittance', [$safe, 'cash', '2026-12-01', '2026-12-05', json_encode([['fund_id' => $tithe, 'amount' => 1]])], 'remittances.manage');
        $this->refused('treasurer', 'prepare_remittance', [$safe, 'cash', '2026-12-01', '2026-12-05', json_encode([['fund_id' => $this->fund('LOCAL'), 'amount' => 1]])], 'Only a conference fund');

        // the Assistant Treasurer who prepared it cannot approve it, nor an Elder (part 60); the Treasurer does; then it is paid
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->assertSee('Remittance')->assertSee('Demo Conference')
            ->call('approve', $voucher->id)->assertHasErrors('database'));
        $this->refused('pastor', 'approve_payment', [$voucher->id], 'payments.approve');
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approve', $voucher->id)->assertHasNoErrors());
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('pay', $voucher->id)->assertHasNoErrors()->assertSee('was paid and posted'));

        $this->assertSame('paid', $this->payment($voucher->id)->status);
        $this->assertSame($owed - 20000, $this->owed('TITHE'));
        $this->assertSame($safeHeld - 20000, $this->holds($safe));
        $this->signedIn('assistant')->get('/remittance')->assertOk()
            ->assertSee($this->payment($voucher->id)->voucher_number)->assertSee(number_format($owed - 20000, 2));
    }

    public function test_payees_and_expense_categories_are_kept_by_those_the_database_allows(): void
    {
        // the Assistant Treasurer adds a payee; a second one with the same name is refused on the form
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Payees::class)
            ->call('openPayee', 'new')->call('savePayee')->assertHasErrors('name')
            ->set('name', 'P4 Tanesco')->set('phone', '0222 111 222')->call('savePayee')->assertHasNoErrors()->assertSee('The payee was saved'));
        $payee = $this->owner()->table('payees')->where('church_id', Demo::CHURCH_A)->where('name', 'P4 Tanesco')->first();
        $this->assertSame('supplier', $payee->kind);
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Payees::class)
            ->call('openPayee', 'new')->set('name', 'P4 Tanesco')->call('savePayee')->assertHasErrors('name')
            ->call('openPayee', $payee->id)->assertSet('phone', '0222 111 222')->set('is_active', false)->call('savePayee')->assertHasNoErrors()
            // an expense category is not the Assistant Treasurer's to change
            ->call('openCategory', 'new')->set('categoryName', 'P4 not allowed')->set('accountId', $this->owner()->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('code', '5900')->value('id'))
            ->call('saveCategory')->assertHasErrors('database')->assertSee('settings.manage'));
        $this->assertFalse($this->owner()->table('payees')->where('id', $payee->id)->value('is_active'));

        // the Administrator sets up a category and cannot add a payee
        $expense = $this->owner()->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('code', '5900')->value('id');
        $this->onScreen('admin', fn () => Livewire::test(Payments\Payees::class)
            ->call('openCategory', 'new')->set('categoryName', 'P4 Choir robes')->set('accountId', $expense)
            ->call('saveCategory')->assertHasNoErrors()
            ->call('openPayee', 'new')->set('name', 'P4 by the administrator')->call('savePayee')->assertHasErrors('database')->assertSee('payments.create'));
        $this->assertNotNull($this->category('P4 Choir robes'));

        // a category points at an expense account, also by a direct write
        $income = $this->owner()->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('account_type', 'income')->where('is_header', false)->value('id');
        try {
            $this->asUser('treasurer', fn () => DB::connection('staff')->table('expense_categories')
                ->where('name', 'P4 Choir robes')->update(['account_id' => $income]));
            $this->fail('An expense category was pointed at an income account');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('points at an expense account', $e->getMessage());
        }

        // a teller cannot add a line to someone's voucher, nor a payee
        try {
            $this->asUser('teller1', fn () => DB::connection('staff')->insert(
                "insert into payees (church_id, name) values (current_church_id(), 'P4 by a teller')"
            ));
            $this->fail('A teller added a payee');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('payments.create', $e->getMessage());
        }
    }

    public function test_the_paying_out_screens_and_refusals_are_in_swahili_too(): void
    {
        $this->owner()->update("update users set language = 'sw' where id = ?", [$this->userId('treasurer')]);

        $this->signedIn('treasurer')->get('/expenses')->assertOk()->assertSee('Maombi ya matumizi')->assertSee('Omba matumizi')->assertDontSee('Ask for an expense');
        $this->get('/payments')->assertOk()->assertSee('Hati za malipo')->assertSee('Inasubiri idhini')->assertDontSee('Waiting for approval');
        $this->get('/remittance')->assertOk()->assertSee('Zinazodaiwa na Konferensi')->assertSee('Zaka');
        $this->get('/payees')->assertOk()->assertSee('Walipwaji na aina za matumizi')->assertSee('Umeme na maji');
        $this->get('/funds')->assertOk()->assertSee('Salio la mifuko');

        // the database's own words, in Swahili with its values in place
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Requests::class)
            ->set('fundId', $this->fund('TITHE'))->set('description', 'Kutoka zaka')
            ->set('lines.0.categoryId', $this->category('Transport'))->set('lines.0.amount', '100')
            ->call('ask')->assertHasErrors('database')
            ->assertSee('Mfuko TITHE una fedha za Konferensi, ambazo huwasilishwa na hazitumiwi'));
    }

    public function test_fund_balances_and_a_fund_statement(): void
    {
        $this->cashInTheSafe(7000, 'BUILDING');
        $held = $this->fundHolds('BUILDING');

        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Funds::class)
            ->assertSee('Building fund')->assertSee(number_format($held, 2))
            ->set('fund', $this->fund('BUILDING'))
            ->assertSee('Held at the start')->assertSee('Receipt')->assertSee('7,000.00')
            ->assertSeeHtml('data-test="closing">'.number_format($held, 2)));
    }
}
