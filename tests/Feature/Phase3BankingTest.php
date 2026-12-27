<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Banking;
use App\Livewire\Collections;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 3: money between the safe and the bank under two-person control, and
 * the statement of each money account, on screens. Every step is the
 * database's; these tests drive the screens and then look at what the
 * database recorded.
 *
 * Posted money cannot be deleted, so the tests leave their transfers behind
 * and work from the balances they find.
 */
class Phase3BankingTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private function account(string $name): ?string
    {
        return $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
    }

    private function holds(string $accountId): float
    {
        return (float) $this->owner()->scalar(
            "select coalesce(sum(l.debit - l.credit), 0) from journal_lines l join journal_entries e on e.id = l.entry_id and e.status = 'posted'
              where l.money_account_id = ?", [$accountId]
        );
    }

    private function transfer(string $id): object
    {
        return $this->owner()->table('money_transfers')->where('id', $id)->first();
    }

    private function latestTransfer(string $kind, string $status = 'pending_approval'): object
    {
        return $this->owner()->table('money_transfers')->where('church_id', Demo::CHURCH_A)->where('kind', $kind)
            ->where('status', $status)->orderByDesc('created_at')->first();
    }

    /** The Administrator adds the church's bank account once. */
    private function bank(): string
    {
        if ($id = $this->account('P3 CRDB current')) {
            return $id;
        }

        $this->asUser('admin', fn () => DB::connection('staff')->insert(
            "insert into money_accounts (church_id, name, kind, ledger_account_id, institution_name, account_number)
             select current_church_id(), 'P3 CRDB current', 'bank', id, 'CRDB', '0150-3' from ledger_accounts where system_tag = 'bank'"
        ));

        return $this->account('P3 CRDB current');
    }

    /**
     * A teller takes cash, the batch is counted, and the cash is handed to the
     * safe and received there. Returns the counted batch's id.
     */
    private function cashInTheSafe(float $amount): string
    {
        $receipt = $this->issueReceipt('teller1', self::GRACE, $amount);
        $batch = $this->owner()->table('receipts')->where('id', $receipt)->value('batch_id');
        $safe = $this->account('Main safe');

        $handover = $this->asUser('teller1', function () use ($batch, $amount, $safe) {
            DatabaseFunction::call('close_collection_batch', [$batch, $amount, $this->userId('teller2')]);

            return DatabaseFunction::value('request_cash_handover', [$safe]);
        });
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_money_transfer', [$handover]));

        return $batch;
    }

    public function test_screens_open_by_permission(): void
    {
        $this->bank();

        // the Assistant Treasurer asks; the Treasurer asks and approves
        $this->signedIn('assistant')->get('/transfers')->assertOk()->assertSee('Ask for a transfer')->assertSee('Main safe')->assertSee('P3 CRDB current');
        // on paper the statement carries the church's name: the top bar is not printed
        $this->get('/statements')->assertOk()->assertSee('Held at the start')->assertSee('data-test="print-church">Mikocheni SDA (demo)</p>', false);
        $this->signedIn('treasurer')->get('/transfers')->assertOk()->assertSee('Ask for a transfer');

        // an Elder neither asks nor approves (part 60), and still reads the statements
        $this->signedIn('pastor')->get('/transfers')->assertForbidden();
        $this->get('/statements')->assertOk();

        // the Administrator has no posting rights (part 26): reads the statements only
        $this->signedIn('admin')->get('/transfers')->assertForbidden();
        $this->get('/statements')->assertOk();

        // a teller reads the drawer in their own name and nothing else
        $this->signedIn('teller1')->get('/transfers')->assertForbidden();
        $this->get('/statements?account='.$this->account('Main safe'))->assertOk()->assertSee('Cash drawer 1</option>', false)->assertDontSee('Main safe</option>', false);

        $this->signedIn('clerk')->get('/transfers')->assertForbidden();
        $this->get('/statements')->assertForbidden();
    }

    public function test_a_deposit_is_asked_for_by_one_person_and_approved_by_another_and_its_batch_is_banked(): void
    {
        $bank = $this->bank();
        $safe = $this->account('Main safe');
        $batch = $this->cashInTheSafe(40000);
        $safeHeld = $this->holds($safe);
        $bankHeld = $this->holds($bank);
        $this->assertGreaterThanOrEqual(40000, $safeHeld);

        // the Assistant Treasurer asks; more than the safe holds is refused at once
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->call('ask')->assertHasErrors(['fromId', 'toId', 'amount'])
            ->set('fromId', $safe)->set('toId', $bank)->set('amount', (string) ($safeHeld + 1))
            ->call('ask')->assertHasErrors('database')->assertSee('less than')
            ->set('amount', '40,000')->set('batchIds', [$batch])->set('description', 'Sabbath collection')
            ->call('ask')->assertHasNoErrors()->assertSee('waiting for a second person'));

        $deposit = $this->latestTransfer('bank_deposit');
        $this->assertSame('40000.00', $deposit->amount);
        $this->assertSame($this->userId('assistant'), $deposit->requested_by);
        $this->assertSame($deposit->id, $this->owner()->table('collection_batches')->where('id', $batch)->value('deposit_transfer_id'));

        // what is waiting counts against the next request
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->set('fromId', $safe)->set('toId', $bank)->set('amount', (string) $safeHeld)
            ->call('ask')->assertHasErrors('database')->assertSee('already waiting to leave it'));

        // the Assistant Treasurer, who asked, approves nothing (part 59); the Administrator and a teller cannot either, even by naming the step
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->assertSee('Add the slip number')
            ->call('approve', $deposit->id)->assertHasErrors('database'));
        foreach (['admin', 'teller1'] as $user) {
            try {
                $this->asUser($user, fn () => DatabaseFunction::call('approve_money_transfer', [$deposit->id]));
                $this->fail("{$user} approved a transfer");
            } catch (DatabaseRefusal $e) {
                $this->assertStringContainsString('transfers.approve', $e->getMessage());
            }
        }

        // the Elder approves no transfer (part 60)
        try {
            $this->asUser('pastor', fn () => DatabaseFunction::call('approve_money_transfer', [$deposit->id]));
            $this->fail('The Elder approved a transfer');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('transfers.approve', $e->getMessage());
        }

        // the Treasurer cannot approve before the slip number is there; the one who asked adds it
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Transfers::class)
            ->assertSee('Asha Assistant')->assertSee('40,000.00')
            ->call('approve', $deposit->id)->assertHasErrors('database')->assertSee('needs its reference'));
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->call('show', 'slip', $deposit->id)->set('reason', 'DEP 4401')
            ->call('saveSlip', $deposit->id)->assertHasNoErrors());
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Transfers::class)
            ->call('approve', $deposit->id)->assertHasNoErrors()->assertSee('approved and posted as'));

        $deposit = $this->transfer($deposit->id);
        $this->assertSame('posted', $deposit->status);
        $this->assertSame($this->userId('treasurer'), $deposit->approved_by);
        $this->assertNotNull($deposit->transfer_number);
        $this->assertSame('deposited', $this->owner()->table('collection_batches')->where('id', $batch)->value('status'));
        $this->assertSame($safeHeld - 40000, $this->holds($safe));
        $this->assertSame($bankHeld + 40000, $this->holds($bank));

        // the bank's statement shows it with the slip number and where it came from
        $this->signedIn('treasurer')->get('/statements?account='.$bank)->assertOk()
            ->assertSee($deposit->transfer_number)->assertSee('DEP 4401')->assertSee('From Main safe')->assertSee('Deposit to the bank')
            ->assertSee(number_format($bankHeld + 40000, 2));

        // the Assistant Treasurer asks to reverse it, with a reason; the Treasurer approves; the batch is free again
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->call('show', 'reverse', $deposit->id)
            ->call('askReversal', $deposit->id)->assertHasErrors('database')
            ->set('reason', 'Banked into the wrong account')->call('askReversal', $deposit->id)->assertHasNoErrors()
            ->assertSee('Reversals waiting for approval'));
        $request = $this->owner()->table('void_requests')->where('document_id', $deposit->id)->where('status', 'pending')->value('id');
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->call('approveReversal', $request)->assertHasErrors('database')->assertSee('transfers.approve'));
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Transfers::class)
            ->assertSee('Banked into the wrong account')
            ->call('approveReversal', $request)->assertHasNoErrors()->assertSee('The transfer was reversed'));

        $this->assertSame('reversed', $this->transfer($deposit->id)->status);
        $this->assertSame($safeHeld, $this->holds($safe));
        $this->assertSame($bankHeld, $this->holds($bank));
        $freed = $this->owner()->table('collection_batches')->where('id', $batch)->first();
        $this->assertSame('counted', $freed->status);
        $this->assertNull($freed->deposit_transfer_id);

        // the safe's statement shows the hand-over in, the deposit out and its reversal back in
        $this->signedIn('treasurer')->get('/statements?account='.$safe)->assertOk()
            ->assertSee('Teller hand-over')->assertSee('Deposit to the bank reversed')->assertSee('To P3 CRDB current');
        $this->get('/transfers')->assertOk()->assertSee('Banked into the wrong account');
    }

    public function test_a_transfer_is_refused_with_a_reason_or_withdrawn_by_the_one_who_asked(): void
    {
        $bank = $this->bank();
        $safe = $this->account('Main safe');
        $this->cashInTheSafe(9000);
        $safeHeld = $this->holds($safe);

        $ask = fn (string $amount, string $slip) => $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->set('fromId', $safe)->set('toId', $bank)->set('amount', $amount)->set('reference', $slip)
            ->call('ask')->assertHasNoErrors());

        // refused: a reason is needed, and it is kept with who refused
        $ask('5000', 'DEP 4402');
        $first = $this->latestTransfer('bank_deposit');
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Transfers::class)
            ->call('show', 'refuse', $first->id)
            ->call('refuse', $first->id)->assertHasErrors('database')->assertSee('Say why')
            ->set('reason', 'The slip shows 4,500')->call('refuse', $first->id)->assertHasNoErrors()
            ->assertSee('Refused by Tumaini Treasurer: The slip shows 4,500'));
        $first = $this->transfer($first->id);
        $this->assertSame(['rejected', $this->userId('treasurer'), 'The slip shows 4,500'], [$first->status, $first->decided_by, $first->decision_note]);

        // withdrawn: only by the one who asked
        $ask('4000', 'DEP 4403');
        $second = $this->latestTransfer('bank_deposit');
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Transfers::class)
            ->call('withdraw', $second->id)->assertHasErrors('database'));
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->call('withdraw', $second->id)->assertHasNoErrors()->assertSee('withdrawn'));
        $this->assertSame('cancelled', $this->transfer($second->id)->status);

        // a decided transfer cannot be decided again, and no money moved
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Transfers::class)
            ->call('approve', $first->id)->assertHasErrors('database')
            ->call('approve', $second->id)->assertHasErrors('database'));
        $this->assertSame($safeHeld, $this->holds($safe));
    }

    public function test_a_withdrawal_brings_money_from_the_bank_to_the_safe(): void
    {
        $bank = $this->bank();
        $safe = $this->account('Main safe');
        $this->cashInTheSafe(12000);

        // first there must be money in the bank
        $deposit = $this->asUser('assistant', fn () => DatabaseFunction::value('request_money_transfer',
            ['bank_deposit', $safe, $bank, 12000, 'DEP 4404']));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_money_transfer', [$deposit]));
        $safeHeld = $this->holds($safe);
        $bankHeld = $this->holds($bank);

        // on the screen a withdrawal offers the bank to leave and the safe to arrive; the database holds it to that
        $this->onScreen('assistant', fn () => Livewire::test(Banking\Transfers::class)
            ->set('kind', 'bank_withdrawal')
            ->set('fromId', $safe)->set('toId', $bank)->set('amount', '2000')->set('reference', 'CHQ 000281')
            ->call('ask')->assertHasErrors('database')->assertSee('A withdrawal goes from a bank')
            ->set('fromId', $bank)->set('toId', $safe)
            ->call('ask')->assertHasNoErrors());

        $withdrawal = $this->latestTransfer('bank_withdrawal');
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Transfers::class)
            ->assertSee('Withdrawal from the bank')->assertSee('CHQ 000281')
            ->call('approve', $withdrawal->id)->assertHasNoErrors());

        $this->assertSame('posted', $this->transfer($withdrawal->id)->status);
        $this->assertSame($safeHeld + 2000, $this->holds($safe));
        $this->assertSame($bankHeld - 2000, $this->holds($bank));
    }

    public function test_a_hand_over_is_refused_with_a_reason_or_withdrawn_by_the_teller(): void
    {
        $safe = $this->account('Main safe');
        $this->issueReceipt('teller1', self::GRACE, 2500);

        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->set('handTo', $safe)->call('handOver')->assertHasNoErrors());
        $handover = $this->latestTransfer('teller_close');

        // the Treasurer receives hand-overs; a refusal needs a reason
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Approvals::class)
            ->assertSee('Cash hand-overs to receive')
            ->call('startRefusal', $handover->id)
            ->call('refuseHandover')->assertHasErrors('database')->assertSee('Say why')
            ->set('refuseReason', 'The cash was 500 short')->call('refuseHandover')->assertHasNoErrors()->assertSee('refused'));
        $handover = $this->transfer($handover->id);
        $this->assertSame(['rejected', 'The cash was 500 short', $this->userId('treasurer')], [$handover->status, $handover->decision_note, $handover->decided_by]);

        // the teller asks again and withdraws it
        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->set('handTo', $safe)->call('handOver')->assertHasNoErrors());
        $again = $this->latestTransfer('teller_close');
        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->call('withdrawHandover', $again->id)->assertHasNoErrors()->assertSee('withdrawn'));
        $this->assertSame('cancelled', $this->transfer($again->id)->status);
    }
}
