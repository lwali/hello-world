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
 * Payer floats and moves between funds, on screens (part 32). Every step is
 * the database's; these tests drive the screens and then look at what the
 * database recorded.
 *
 * Posted money cannot be deleted, so the tests leave their floats and moves
 * behind and work from the balances they find.
 */
class Phase4bFloatsFundMovesTest extends TestCase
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

    /** The Administrator names a payer: a petty cash box in the Assistant Treasurer's name. */
    private function payerBox(): string
    {
        if ($this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('name', 'P4b payer box')->exists()) {
            return $this->account('P4b payer box');
        }

        $this->asUser('admin', fn () => DB::connection('staff')->insert(
            "insert into money_accounts (church_id, name, kind, ledger_account_id, custodian_user_id)
             select current_church_id(), 'P4b payer box', 'petty_cash', id, ? from ledger_accounts where system_tag = 'petty_cash'",
            [$this->userId('assistant')]
        ));

        return $this->account('P4b payer box');
    }

    /** A petty cash box nobody is in charge of: not a payer. */
    private function spareBox(): string
    {
        if (! $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('name', 'P4b spare box')->exists()) {
            $this->asUser('admin', fn () => DB::connection('staff')->insert(
                "insert into money_accounts (church_id, name, kind, ledger_account_id)
                 select current_church_id(), 'P4b spare box', 'petty_cash', id from ledger_accounts where system_tag = 'petty_cash'"
            ));
        }

        return $this->account('P4b spare box');
    }

    private function holds(string $accountId): float
    {
        return (float) $this->owner()->scalar(
            "select coalesce(sum(l.debit - l.credit), 0) from journal_lines l join journal_entries e on e.id = l.entry_id and e.status = 'posted'
              where l.money_account_id = ?", [$accountId]
        );
    }

    /** What an account holds of one fund, by the ledger. */
    private function share(string $accountId, string $fund): float
    {
        return (float) $this->owner()->table('v_fund_cash')->where('money_account_id', $accountId)->where('fund_id', $this->fund($fund))->sum('balance');
    }

    private function fundHolds(string $code): float
    {
        return (float) $this->owner()->table('v_fund_balances')->where('fund_id', $this->fund($code))->value('balance');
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

    /** An expense request for the local budget, asked for by the Assistant Treasurer and approved by the Treasurer. */
    private function approvedRequest(string $what, float $amount): string
    {
        $category = $this->owner()->table('expense_categories')->where('church_id', Demo::CHURCH_A)->where('name', 'Transport')->value('id');
        $id = $this->asUser('assistant', fn () => DatabaseFunction::value('request_expense', [
            $this->fund('LOCAL'), $what, json_encode([['category_id' => $category, 'amount' => $amount]]),
        ]));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_expense_request', [$id]));

        return $id;
    }

    private function latest(string $table, array $where = []): object
    {
        return $this->owner()->table($table)->where('church_id', Demo::CHURCH_A)->where($where)->orderByDesc('created_at')->first();
    }

    private function float(string $id): object
    {
        return $this->owner()->table('v_payer_floats')->where('float_id', $id)->first();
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
        $this->payerBox();

        // the Treasurer and the Assistant Treasurer give floats and move money between funds
        foreach (['treasurer', 'assistant'] as $user) {
            $this->signedIn($user)->get('/floats')->assertOk()->assertSee('Give a float')->assertSee('P4b payer box');
            $this->get('/fund-moves')->assertOk()->assertSee('Ask to move money');
            $this->get('/')->assertOk()->assertSee(route('floats'))->assertSee(route('fund-moves'));
        }

        // an Elder is a second person on both: approves, and does not ask
        $this->signedIn('pastor')->get('/floats')->assertOk()->assertSee('Floats with money left')->assertDontSee('Give a float');
        $this->get('/fund-moves')->assertOk()->assertSee('Waiting for approval')->assertDontSee('Ask to move money');

        // the Administrator has no posting rights (part 26); tellers and the Clerk have no business here
        foreach (['admin', 'teller1', 'clerk'] as $user) {
            $this->signedIn($user)->get('/floats')->assertForbidden();
            $this->get('/fund-moves')->assertForbidden();
            $this->get('/')->assertOk()->assertDontSee(route('floats'))->assertDontSee(route('fund-moves'));
        }
    }

    public function test_a_float_is_given_by_two_people_paid_from_and_what_is_left_comes_back(): void
    {
        $this->cashInTheSafe(90000, 'BUDGET');
        $this->cashInTheSafe(50000, 'TITHE');
        $safe = $this->account('Main safe');
        $box = $this->payerBox();
        $safeHeld = $this->holds($safe);
        $boxHeld = $this->holds($box);
        $titheInSafe = $this->share($safe, 'TITHE');
        $localInSafe = $this->share($safe, 'LOCAL');
        $localInBox = $this->share($box, 'LOCAL');
        $own = (float) $this->asUser('treasurer', fn () => DatabaseFunction::value('money_account_cash', [$safe, true]));
        $this->assertGreaterThanOrEqual(50000, $titheInSafe);
        $this->assertSame($safeHeld, $own + (float) $this->owner()->table('v_fund_cash as c')->join('funds as f', 'f.id', '=', 'c.fund_id')
            ->where('c.money_account_id', $safe)->where('f.fund_class', 'conference')->sum('c.balance'));

        // a float goes to a payer, and is never the money held for the conference
        $this->refused('treasurer', 'request_float', [$safe, $this->spareBox(), 1000], 'person in charge');
        $this->refused('treasurer', 'request_float', [$box, $box, 1000], 'given from a safe');
        $this->refused('teller1', 'request_float', [$safe, $box, 1000], 'transfers.create');
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Floats::class)
            ->call('give')->assertHasErrors(['fromId', 'payerId', 'amount'])
            ->set('fromId', $safe)->set('payerId', $box)->set('amount', (string) ($own + 1))
            ->call('give')->assertHasErrors('database')->assertSee('own money')
            ->set('amount', '30,000')->set('description', 'P4b youth week')
            ->call('give')->assertHasNoErrors()->assertSee('waiting for a second person'));

        $float = $this->latest('money_transfers', ['kind' => 'float_issue']);
        $this->assertSame('pending_approval', $float->status);
        $this->assertSame('30000.00', $float->amount);

        // nobody approves a float they asked for; a refusal needs a reason; the Assistant Treasurer approves none (part 59), an Elder does
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Floats::class)
            ->assertSee('P4b youth week')->assertSee('withdraw')
            ->call('approve', $float->id)->assertHasErrors('database')->assertSee('someone other than the requester'));
        $this->refused('admin', 'approve_money_transfer', [$float->id], 'transfers.approve');
        $this->refused('assistant', 'approve_money_transfer', [$float->id], 'transfers.approve');
        $this->onScreen('pastor', fn () => Livewire::test(Banking\Floats::class)
            ->call('show', 'refuse', $float->id)->call('refuse', $float->id)->assertHasErrors('database')
            ->call('approve', $float->id)->assertHasNoErrors()->assertSee('Approved and posted as'));

        // the safe gave the church's own money; the tithe in it did not move
        $this->assertSame($safeHeld - 30000, $this->holds($safe));
        $this->assertSame($boxHeld + 30000, $this->holds($box));
        $this->assertSame($titheInSafe, $this->share($safe, 'TITHE'));
        $this->assertSame(0.0, $this->share($box, 'TITHE'));
        $this->assertSame('30000.00', $this->float($float->id)->outstanding);
        $number = $this->float($float->id)->transfer_number;

        // a voucher is paid from the float: cash, from the payer's box, with the float named on it
        $bill = $this->approvedRequest('P4b bus to the youth week', 12000);
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->assertSee('From a payer\'s float')
            ->set('floatId', $float->id)->assertSet('accountId', $box)->assertSet('method', 'cash')->assertSee('P4b payer box, in cash')
            ->set('chosen', [$bill])
            ->call('prepare')->assertHasNoErrors()->assertSee('waiting for a second person'));
        $voucher = $this->latest('payments');
        $this->assertSame($float->id, $voucher->float_transfer_id);
        $this->assertSame($box, $voucher->money_account_id);
        $this->assertSame('cash', $voucher->method);
        $this->assertSame('12000.00', $voucher->total_amount);
        $this->assertSame('12000.00', $this->float($float->id)->vouchers_waiting);
        $this->assertSame('18000.00', $this->float($float->id)->free_to_use);

        // no more than the float has left after the vouchers already waiting on it
        $big = $this->approvedRequest('P4b hall for the youth week', 25000);
        $this->refused('assistant', 'prepare_float_payment', [$float->id, json_encode([['expense_request_id' => $big, 'amount' => 25000]])], 'after the vouchers already waiting on it');
        $this->asUser('assistant', fn () => DatabaseFunction::call('cancel_expense_request', [$big]));

        // two people are on the voucher as on any other; then it is paid
        $localHeld = $this->fundHolds('LOCAL');
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('approve', $voucher->id)->assertHasErrors('database'));
        $this->onScreen('treasurer', fn () => Livewire::test(Payments\Vouchers::class)
            ->assertSee('Float '.$number.'.')
            ->call('approve', $voucher->id)->assertHasNoErrors());
        $this->onScreen('assistant', fn () => Livewire::test(Payments\Vouchers::class)
            ->call('pay', $voucher->id)->assertHasNoErrors()->assertSee('was paid and posted to the ledger'));

        // the box lost the cash and the fund lost the money; the safe holds what it held, and every fund's
        // cash is where it really is: nothing below zero in the box, the tithe untouched, the local budget
        // 12,000 lighter in the safe, where its money was
        $this->assertSame($boxHeld + 18000, $this->holds($box));
        $this->assertSame($safeHeld - 30000, $this->holds($safe));
        $this->assertSame($localHeld - 12000, $this->fundHolds('LOCAL'));
        $this->assertSame($titheInSafe, $this->share($safe, 'TITHE'));
        $this->assertSame(0, $this->owner()->table('v_fund_cash')->where('money_account_id', $box)->where('balance', '<', 0)->count());
        $this->assertSame($localInSafe + $localInBox - 12000, $this->share($safe, 'LOCAL') + $this->share($box, 'LOCAL'));
        $this->assertSame('12000.00', $this->float($float->id)->paid_out);
        $this->assertSame('18000.00', $this->float($float->id)->outstanding);

        // the float's own row shows it, with its voucher
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Floats::class)
            ->assertSee($number)->assertSee('Asha Assistant')->assertSeeHtml('data-test="left-'.$number.'">18,000.00')
            ->call('details', $float->id)->assertSee('P4b bus to the youth week')->assertSee('12,000.00'));
        $this->signedIn('treasurer')->get('/payments/'.$voucher->id)->assertOk()->assertSee('Float '.$number);

        // what is left comes back: asked for by one person, approved by another, to the safe it came from
        $this->refused('assistant', 'return_float', [$float->id, 18001], 'left');
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Floats::class)
            ->call('show', 'back', $float->id)->set('backAmount', 'all')
            ->call('takeBack', $float->id)->assertHasErrors('backAmount')
            ->set('backAmount', '')->call('takeBack', $float->id)->assertHasNoErrors()->assertSee('The return is waiting'));
        $return = $this->latest('money_transfers', ['kind' => 'float_return']);
        $this->assertSame('18000.00', $return->amount);
        $this->assertSame($safe, $return->to_money_account_id);
        $this->assertSame($float->id, $return->float_transfer_id);
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Floats::class)
            ->call('approve', $return->id)->assertHasErrors('database'));
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Floats::class)
            ->assertSee('Float returned')
            ->call('approve', $return->id)->assertHasNoErrors());

        $this->assertSame('settled', $this->float($float->id)->float_status);
        $this->assertSame($boxHeld, $this->holds($box));
        $this->assertSame($safeHeld - 12000, $this->holds($safe));
        $this->assertSame($titheInSafe, $this->share($safe, 'TITHE'));
        $this->assertSame($localInSafe - 12000, $this->share($safe, 'LOCAL'));
        $this->signedIn('treasurer')->get('/floats')->assertOk()->assertSee('Floats used up or returned in the last 90 days')->assertSee($number);
    }

    public function test_money_moves_between_funds_by_two_people_and_is_reversed_by_two(): void
    {
        $this->cashInTheSafe(40000, 'BUDGET');
        $safe = $this->account('Main safe');
        $local = $this->fund('LOCAL');
        $building = $this->fund('BUILDING');
        $localHeld = $this->fundHolds('LOCAL');
        $buildingHeld = $this->fundHolds('BUILDING');
        $inSafe = $this->share($safe, 'LOCAL');
        $safeHeld = $this->holds($safe);

        // conference money is never moved; a fund gives no more than it holds in that account
        $this->refused('treasurer', 'request_fund_transfer', [$safe, $this->fund('TITHE'), $building, 100, 'From tithe'], 'cannot be moved to another fund');
        $this->refused('treasurer', 'request_fund_transfer', [$safe, $local, $building, $inSafe + 1, 'Too much'], 'Fund LOCAL h');
        $this->refused('pastor', 'request_fund_transfer', [$safe, $local, $building, 100, 'An elder asks'], 'permission');

        // the Treasurer asks: the form checks what is typed, and offers the account that holds the fund
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\FundMoves::class)
            ->assertDontSee('Tithe (')
            ->call('ask')->assertHasErrors(['fromFund', 'toFund', 'accountId', 'amount', 'why'])
            ->set('fromFund', $local)->assertSee('of this fund')
            ->set('toFund', $local)->set('accountId', $safe)->set('amount', '5000')->set('why', 'P4b pews')
            ->call('ask')->assertHasErrors('toFund')
            ->set('toFund', $building)->set('boardMinute', 'Board 2026/31')
            ->call('ask')->assertHasNoErrors()->assertSee('waiting for a second person'));

        $move = $this->owner()->table('fund_transfers')->where('church_id', Demo::CHURCH_A)->where('reason', 'P4b pews')->orderByDesc('requested_at')->first();
        $this->assertSame('pending_approval', $move->status);
        $this->assertSame('Board 2026/31', $move->board_minute);

        // what is already waiting to leave the fund in that account counts
        $this->refused('assistant', 'request_fund_transfer', [$safe, $local, $building, $inSafe - 4999, 'Too much with the first'], 'already waiting to be moved');

        // nobody approves their own; the Administrator cannot; an Elder approves
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\FundMoves::class)
            ->assertSee('P4b pews')->assertSee('Board minute Board 2026/31')
            ->call('approve', $move->id)->assertHasErrors('database')->assertSee('someone other than the requester'));
        $this->refused('admin', 'approve_fund_transfer', [$move->id], 'permission');
        $this->onScreen('pastor', fn () => Livewire::test(Banking\FundMoves::class)
            ->call('approve', $move->id)->assertHasNoErrors()->assertSee('was approved and posted as'));

        $posted = $this->owner()->table('v_fund_transfers')->where('id', $move->id)->first();
        $this->assertSame('posted', $posted->status);
        $this->assertSame('Paulo Pastor', $posted->approved_by_name);
        $this->assertNotNull($posted->transfer_number);
        $this->assertSame($localHeld - 5000, $this->fundHolds('LOCAL'));
        $this->assertSame($buildingHeld + 5000, $this->fundHolds('BUILDING'));
        $this->assertSame($inSafe - 5000, $this->share($safe, 'LOCAL'));
        $this->assertSame($safeHeld, $this->holds($safe));          // the money stayed where it was
        $this->signedIn('treasurer')->get('/funds?fund='.$building)->assertOk()->assertSee($posted->transfer_number)->assertSee('Move between funds');

        // a refusal needs a reason and is kept with who refused; the one who asked withdraws instead
        $ask = fn (string $why) => $this->asUser('assistant', fn () => DatabaseFunction::value('request_fund_transfer', [$safe, $local, $building, 700, $why]));
        $second = $ask('P4b not voted');
        $this->refused('assistant', 'reject_fund_transfer', [$second, 'My own'], 'You do not have permission to reject moving money between funds');
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\FundMoves::class)
            ->call('show', 'refuse', $second)->call('refuse', $second)->assertHasErrors('database')
            ->set('reason', 'Needs a board vote')->call('refuse', $second)->assertHasNoErrors());
        $refused = $this->owner()->table('v_fund_transfers')->where('id', $second)->first();
        $this->assertSame(['rejected', 'Needs a board vote', 'Tumaini Treasurer'], [$refused->status, $refused->rejection_reason, $refused->refused_by_name]);
        $third = $ask('P4b typed by mistake');
        $this->refused('treasurer', 'cancel_fund_transfer', [$third], 'Only the person who asked');
        $this->onScreen('assistant', fn () => Livewire::test(Banking\FundMoves::class)
            ->call('withdraw', $third)->assertHasNoErrors());
        $this->assertSame('cancelled', $this->owner()->table('fund_transfers')->where('id', $third)->value('status'));
        $this->assertSame($localHeld - 5000, $this->fundHolds('LOCAL'));

        // the posted move is undone by a reversal: asked for with a reason by one person, approved by another
        $this->onScreen('assistant', fn () => Livewire::test(Banking\FundMoves::class)
            ->call('show', 'reverse', $move->id)->call('askReversal', $move->id)->assertHasErrors('database')
            ->set('reason', 'The board changed its mind')->call('askReversal', $move->id)->assertHasNoErrors());
        $request = $this->owner()->table('v_fund_transfers')->where('id', $move->id)->value('reversal_request_id');
        $this->onScreen('assistant', fn () => Livewire::test(Banking\FundMoves::class)
            ->assertSee('Reversals waiting for approval')
            ->call('approveReversal', $request)->assertHasErrors('database'));
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\FundMoves::class)
            ->call('approveReversal', $request)->assertHasNoErrors()->assertSee('was reversed'));

        $this->assertSame('reversed', $this->owner()->table('fund_transfers')->where('id', $move->id)->value('status'));
        $this->assertSame($localHeld, $this->fundHolds('LOCAL'));
        $this->assertSame($buildingHeld, $this->fundHolds('BUILDING'));
        $this->assertSame($inSafe, $this->share($safe, 'LOCAL'));
    }

    public function test_the_refusals_of_floats_and_fund_moves_read_in_swahili(): void
    {
        $safe = $this->account('Main safe');
        $box = $this->spareBox();

        $this->onScreen('treasurer', function () use ($safe, $box) {
            app()->setLocale('sw');

            Livewire::test(Banking\Floats::class)
                ->assertSee('Masurufu ya walipaji')
                ->set('fromId', $safe)->set('payerId', $box)->set('amount', '100')
                ->call('give')->assertHasErrors('database')->assertSee('lenye mhusika (mlipaji)');
            Livewire::test(Banking\FundMoves::class)
                ->assertSee('Uhamisho kati ya mifuko')
                ->set('fromFund', $this->fund('TITHE'))->set('toFund', $this->fund('BUILDING'))->set('accountId', $safe)
                ->set('amount', '100')->set('why', 'Zaka')
                ->call('ask')->assertHasErrors('database')->assertSee('haziwezi kuhamishiwa mfuko mwingine');
        });
        app()->setLocale('en');
    }
}
