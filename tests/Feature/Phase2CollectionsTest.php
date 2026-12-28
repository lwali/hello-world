<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Collections;
use App\Livewire\Settings;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase 2: collections from the teller's desk to the Sabbath close, on screens.
 * Every money step is the database's; these tests drive the screens and then
 * look at what the database recorded.
 *
 * Posted money cannot be deleted, so the tests leave their receipts behind and
 * never count on an empty church. (The file's name keeps it after the Phase 1
 * tests, which put the demo people back as the seeder left them.)
 */
class Phase2CollectionsTest extends TestCase
{
    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private const BARAKA = '00000000-0000-4000-8000-000000000e02';

    private function category(string $code): string
    {
        return $this->owner()->table('giving_categories')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
    }

    private function account(string $name): string
    {
        return $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
    }

    private function receipt(string $id): object
    {
        return $this->owner()->table('receipts')->where('id', $id)->first();
    }

    private function today(): string
    {
        return $this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]);
    }

    /** What the ledger says the teller's first drawer holds. */
    private function drawerBalance(string $drawer = 'Cash drawer 1'): float
    {
        return (float) $this->owner()->scalar(
            "select coalesce(sum(l.debit - l.credit), 0) from journal_lines l join journal_entries e on e.id = l.entry_id and e.status = 'posted'
              where l.money_account_id = ?", [$this->account($drawer)]
        );
    }

    /** The Administrator gives the second teller a drawer of their own, if they have none yet. */
    private function drawerOfTellerTwo(): string
    {
        $name = 'Drawer of teller2';
        if ($this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('custodian_user_id', $this->userId('teller2'))->doesntExist()) {
            $this->asUser('admin', fn () => DB::connection('staff')->insert(
                "insert into money_accounts (church_id, name, kind, ledger_account_id, custodian_user_id)
                 select current_church_id(), ?, 'cash_drawer', id, ? from ledger_accounts where system_tag = 'cash'",
                [$name, $this->userId('teller2')]
            ));
        }

        return $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('custodian_user_id', $this->userId('teller2'))->value('name');
    }

    /** A teller issues a receipt at the desk, as on the screen. Returns its id. */
    private function issue(string $user = 'teller1', array $lines = [['TITHE', '3000']], string $person = self::GRACE, array $set = []): string
    {
        return $this->onScreen($user, function () use ($lines, $person, $set) {
            $desk = Livewire::test(Collections\Desk::class);

            foreach ($set as $name => $value) {
                $desk->set($name, $value);
            }

            $desk->call('pick', $person);

            foreach ($lines as $i => [$code, $amount]) {
                if ($i > 0) {
                    $desk->call('addLine');
                }
                $desk->set("lines.$i.category", $this->category($code))->set("lines.$i.amount", $amount);
            }

            $desk->call('issue')->assertHasNoErrors();

            return $desk->get('last')['id'];
        });
    }

    /** The child's aunt is told by email when he gives (email needs no SMS subscription). */
    private function auntIsTold(): void
    {
        $this->owner()->delete('delete from notification_contacts where subject_person_id = ?', [self::BARAKA]);
        $this->asUser('clerk', fn () => DB::connection('staff')->insert(
            "insert into notification_contacts (church_id, subject_person_id, recipient_name, relationship, channel, address, events)
             values (current_church_id(), ?, 'Aunt Rehema', 'guardian', 'email', 'rehema@example.org', '{receipt_issued}')",
            [self::BARAKA]
        ));
    }

    /** Two people count the batch a receipt went into, against its cash receipts. */
    private function countBatchOf(string $receiptId): void
    {
        $batch = $this->receipt($receiptId)->batch_id;
        $cash = $this->owner()->table('receipts')->where('batch_id', $batch)->whereIn('status', ['issued', 'void_requested'])->where('payment_method', 'cash')->sum('total_amount');

        $this->onScreen('teller1', fn () => Livewire::test(Collections\Batches::class)->call('count', $batch)
            ->set('counted', (string) $cash)->set('counter2', $this->userId('teller2'))->call('close')->assertHasNoErrors());
    }

    public function test_screens_open_by_permission(): void
    {
        $this->signedIn('teller1')->get('/receipts/new')->assertOk()->assertSee('Issue the receipt')->assertSee('Cash drawer 1');
        $this->get('/receipts')->assertOk();
        $this->get('/batches')->assertOk()->assertSee('Open a batch');
        $this->get('/teller-day')->assertOk()->assertSee('Count the drawer and start the Sabbath close');
        $this->get('/pledges')->assertOk()->assertDontSee('Add a campaign');
        $this->get('/sabbaths')->assertForbidden();
        $this->get('/approvals')->assertForbidden();
        $this->get('/settings/messages')->assertForbidden();

        $this->signedIn('treasurer')->get('/sabbaths')->assertOk()->assertSee('What each fund holds now');
        $this->get('/approvals')->assertOk()->assertSee('Cash hand-overs to receive')->assertSee('Receipt voids to decide');
        $this->get('/pledges')->assertOk()->assertSee('Add a campaign');
        $this->get('/settings/messages')->assertForbidden();

        // the Administrator has no posting rights (part 26): reads, and words the messages
        $this->signedIn('admin')->get('/receipts')->assertOk()->assertDontSee('Issue a receipt');
        $this->get('/receipts/new')->assertForbidden();
        $this->get('/batches')->assertForbidden();
        $this->get('/teller-day')->assertForbidden();
        $this->get('/approvals')->assertForbidden();
        $this->get('/pledges')->assertForbidden();
        $this->get('/sabbaths')->assertForbidden();
        $this->get('/settings/messages')->assertOk()->assertSee('Built-in');

        // an Elder decides no void and receives no hand-over (part 60), and has nothing at the desk
        $this->signedIn('pastor')->get('/approvals')->assertForbidden();
        $this->get('/receipts/new')->assertForbidden();

        $this->signedIn('clerk')->get('/receipts')->assertForbidden();
    }

    public function test_a_teller_issues_a_receipt_at_the_desk(): void
    {
        $id = $this->issue('teller1', [['TITHE', '5,000'], ['BUILDING', '2500.50']]);
        $receipt = $this->receipt($id);

        $this->assertSame('issued', $receipt->status);
        $this->assertNotNull($receipt->receipt_number);
        $this->assertSame('7500.50', $receipt->total_amount);
        $this->assertSame($this->userId('teller1'), $receipt->issued_by);
        $this->assertSame($this->account('Cash drawer 1'), $receipt->money_account_id);
        $this->assertSame($this->today(), $receipt->receipt_date);
        $this->assertSame('6', date('N', strtotime($receipt->report_date)));      // reported on a Sabbath
        $this->assertSame('posted', $this->owner()->table('journal_entries')->where('id', $receipt->journal_entry_id)->value('status'));
        $this->assertSame(2, $this->owner()->table('receipt_lines')->where('receipt_id', $id)->count());

        // the desk lists the teller's last receipts, five at most, and they alone
        $this->onScreen('teller1', function () use ($id) {
            $recent = Livewire::test(Collections\Desk::class)->assertSee('Your last receipts')->viewData('recent');
            $this->assertSame($id, $recent[0]->id);
            $this->assertLessThanOrEqual(5, count($recent));
        });
        $this->onScreen('treasurer', fn () => $this->assertNotContains($id, array_column(Livewire::test(Collections\Desk::class)->viewData('recent'), 'id')));

        // it is on the list and opens
        $this->signedIn('teller1')->get('/receipts')->assertOk()->assertSee($receipt->receipt_number)->assertSee('Grace Mushi');
        $this->get('/receipts/'.$id)->assertOk()->assertSee($receipt->receipt_number)->assertSee('7,500.50')->assertSee('Ask for a void');
        $this->get('/receipts/00000000-0000-4000-8000-00000000dead')->assertNotFound();

        // nothing is issued without a giver or an amount, and no draft is left behind
        $drafts = fn () => $this->owner()->table('receipts')->where('status', 'draft')->count();
        $this->onScreen('teller1', function () {
            Livewire::test(Collections\Desk::class)->call('issue')->assertHasErrors(['pickedId', 'lines.0.category', 'lines.0.amount']);
            // tithe must name its giver: the database's own refusal is shown
            Livewire::test(Collections\Desk::class)->set('payerType', 'anonymous')
                ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '1000')
                ->call('issue')->assertHasErrors('database')->assertSee('must name the giver');
            // a loose offering needs no name
            Livewire::test(Collections\Desk::class)->set('payerType', 'anonymous')->set('payerName', 'Sabbath School plate')
                ->set('lines.0.category', $this->category('SS'))->set('lines.0.amount', '12000')
                ->call('issue')->assertHasNoErrors()->assertSee('was issued to Sabbath School plate');
        });
        $this->assertSame(0, $drafts());
    }

    public function test_systematic_giving_is_split_half_to_tithe_and_half_to_the_combined_offering(): void
    {
        $id = $this->onScreen('teller1', function () {
            $desk = Livewire::test(Collections\Desk::class)->call('pick', self::GRACE)
                ->set('systematic', '10,001')->call('split')
                ->assertSet('lines.0.amount', '5000.5')->assertSet('lines.1.amount', '5000.5')
                ->call('issue')->assertHasNoErrors();

            return $desk->get('last')['id'];
        });

        $lines = $this->owner()->table('receipt_lines as l')->join('giving_categories as c', 'c.id', '=', 'l.category_id')
            ->where('l.receipt_id', $id)->orderBy('l.line_no')->pluck('l.amount', 'c.code')->all();

        $this->assertSame(['TITHE' => '5000.50', 'COMBINED' => '5000.50'], $lines);
        $this->assertSame('10001.00', $this->receipt($id)->total_amount);
    }

    public function test_a_teller_adds_a_giver_who_is_not_on_record_and_issues_to_them(): void
    {
        $id = $this->onScreen('teller1', function () {
            $desk = Livewire::test(Collections\Desk::class)
                ->set('find', 'Mgeni Mpya')->assertSee('Add them as a new giver')
                ->call('startAdding')->assertSet('g_first', 'Mgeni')->assertSet('g_last', 'Mpya')
                ->set('g_phone', '0755 123 456')
                ->call('addGiver')->assertHasNoErrors()
                ->assertSee('Mgeni Mpya')->assertSee('Visitor, to confirm')
                ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '2000')
                ->call('issue')->assertHasNoErrors();

            // the same phone again: the database names the person already on record
            Livewire::test(Collections\Desk::class)->set('adding', true)
                ->set('g_first', 'Mgeni')->set('g_last', 'Tena')->set('g_phone', '+255 755 123 456')
                ->call('addGiver')->assertHasErrors('database')->assertSee('already on record');

            return $desk->get('last')['id'];
        });

        $visitor = $this->owner()->table('people')->where('id', $this->receipt($id)->person_id)->first();
        $this->assertSame('Mpya', $visitor->last_name);
        $this->assertSame('+255755123456', $visitor->phone_mobile);
        $this->assertSame('non_member', $visitor->membership_status);
        $this->assertTrue($visitor->is_provisional);
        $this->assertSame($this->userId('teller1'), $visitor->provisional_by);

        // the Clerk finds them waiting
        $this->signedIn('clerk')->get('/people?desk=1')->assertOk()->assertSee('Mgeni')->assertSee('Visitor, to confirm');
    }

    public function test_money_goes_only_into_an_account_the_teller_may_receive_into(): void
    {
        // the Assistant Treasurer may issue receipts but has no drawer: cash has nowhere to go
        $this->onScreen('assistant', function () {
            Livewire::test(Collections\Desk::class)->assertSet('accountId', '')->assertSee('You have no cash drawer in your name')
                ->call('pick', self::GRACE)->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '1000')
                ->call('issue')->assertHasErrors('accountId');

            // and naming another teller's drawer by hand is refused by the database
            Livewire::test(Collections\Desk::class)->call('pick', self::GRACE)
                ->set('accountId', $this->account('Cash drawer 1'))
                ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '1000')
                ->call('issue')->assertHasErrors('database')->assertSee('You may not receive money into Cash drawer 1');

            Livewire::test(Collections\Desk::class)->call('pick', self::GRACE)
                ->set('accountId', $this->account('Main safe'))
                ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '1000')
                ->call('issue')->assertHasErrors('database')->assertSee('You may not receive money into Main safe');
        });

        // mobile money: into the church's till, with the transaction code
        $this->asUser('admin', fn () => DB::connection('staff')->insert(
            "insert into money_accounts (church_id, name, kind, ledger_account_id, institution_name, account_number)
             select current_church_id(), 'P2 M-Pesa till', 'mobile_money', id, 'Vodacom', '555111' from ledger_accounts where system_tag = 'mobile_money'
             on conflict do nothing"
        ));
        $code = 'QK'.random_int(10000000, 99999999);

        $this->onScreen('assistant', function () use ($code) {
            $fill = fn () => Livewire::test(Collections\Desk::class)->set('method', 'mobile_money')
                ->assertSet('accountId', $this->account('P2 M-Pesa till'))
                ->call('pick', self::GRACE)->set('lines.0.category', $this->category('BUILDING'))->set('lines.0.amount', '40000');

            $fill()->call('issue')->assertHasErrors('database');                         // no reference: refused
            $fill()->set('reference', $code)->call('issue')->assertHasNoErrors();
            $fill()->set('reference', strtolower(substr($code, 0, 2)).' '.substr($code, 2))->call('issue')->assertHasErrors('database');   // the same code again
        });

        $receipt = $this->owner()->table('receipts')->where('payment_reference', $code)->first();
        $this->assertSame('issued', $receipt->status);
        $this->assertSame('mobile_money', $receipt->payment_method);
        $this->assertSame(1, $this->owner()->table('receipts')->where('payment_reference_key', $code)->where('status', 'issued')->count());
    }

    public function test_mobile_money_and_bank_receipts_stay_out_of_the_tellers_drawer(): void
    {
        $this->asUser('admin', function () {
            foreach (['P54 M-Pesa till' => 'mobile_money', 'P54 Bank' => 'bank'] as $name => $kind) {
                DB::connection('staff')->insert(
                    'insert into money_accounts (church_id, name, kind, ledger_account_id, institution_name, account_number)
                     select current_church_id(), ?, ?::money_account_kind_type, id, ?, ? from ledger_accounts where system_tag = ? on conflict do nothing',
                    [$name, $kind, 'P54', 'P54'.$kind, $kind]
                );
            }
        });
        $kindOf = fn (string $id) => $this->owner()->table('money_accounts')->where('id', $id)->value('kind');
        $before = $this->drawerBalance();

        foreach (['mobile_money' => 'mobile_money', 'bank_transfer' => 'bank'] as $method => $kind) {
            $code = 'P54'.strtoupper(uniqid());
            $this->onScreen('teller1', function () use ($method, $kind, $kindOf, $code) {
                // the teller has a drawer, and only changes how it was paid
                $screen = Livewire::test(Collections\Desk::class)->assertSet('accountId', $this->account('Cash drawer 1'))->set('method', $method);
                $this->assertSame($kind, $kindOf($screen->get('accountId')));
                $this->assertNotContains($this->account('Cash drawer 1'), array_column($screen->viewData('accounts'), 'id'));
                // mobile money is offered the mobile money accounts only, and the bank the bank accounts only (part 56)
                $this->assertSame([$kind], array_values(array_unique(array_column($screen->viewData('accounts'), 'kind'))));

                $screen->call('pick', self::GRACE)->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '2500')
                    ->set('reference', $code)->call('issue')->assertHasNoErrors();

                // the drawer named by hand is refused by the database
                $screen->call('pick', self::GRACE)->set('accountId', $this->account('Cash drawer 1'))->set('reference', $code.'X')
                    ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '2500')
                    ->call('issue')->assertHasErrors('database')->assertSee('Only cash is received into Cash drawer 1');

                // nor the other kind of account: the database refuses it too
                $other = $this->account($kind === 'bank' ? 'P54 M-Pesa till' : 'P54 Bank');
                $screen->call('pick', self::GRACE)->set('accountId', $other)->set('reference', $code.'Y')
                    ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '2500')
                    ->call('issue')->assertHasErrors('database')
                    ->assertSee($kind === 'bank' ? 'is received into a bank account, not into P54 M-Pesa till' : 'is received into a mobile money account, not into P54 Bank');

                // and back to cash, back to the drawer
                $screen->set('method', 'cash')->assertSet('accountId', $this->account('Cash drawer 1'));
            });
            $receipt = $this->owner()->table('receipts')->where('payment_reference', $code)->first();
            $this->assertSame($kind, $kindOf($receipt->money_account_id));
            $this->assertNull($receipt->batch_id);
        }

        $this->assertEquals($before, $this->drawerBalance());

        // paid by is cash, mobile money or bank: a cheque, a card or another way is not offered, and not taken
        $this->onScreen('teller1', function () {
            foreach (['cheque', 'card', 'other'] as $gone) {
                Livewire::test(Collections\Desk::class)->assertDontSeeHtml('<option value="'.$gone.'"')
                    ->set('method', $gone)->call('pick', self::GRACE)->set('lines.0.category', $this->category('TITHE'))
                    ->set('lines.0.amount', '2500')->set('reference', 'P56'.strtoupper(uniqid()))->call('issue')->assertHasErrors('method');
            }
        });
    }

    public function test_a_void_is_asked_for_by_one_person_and_decided_by_another(): void
    {
        $wrong = $this->issue('teller1', [['TITHE', '9000']]);
        $kept = $this->issue('teller1', [['TITHE', '800']]);

        $this->onScreen('teller1', function () use ($wrong, $kept) {
            Livewire::test(Collections\Receipt::class, ['receipt' => $wrong])
                ->call('requestVoid')->assertHasErrors('voidReason')
                ->set('voidReason', 'Typed 9,000 instead of 900')->call('requestVoid')->assertHasNoErrors()
                ->assertSee('Waiting for approval')->assertSee('You asked for this void')->assertDontSee('Approve the void')
                ->call('approveVoid')->assertHasErrors('database');      // the database: not one's own, and not a teller's to approve

            Livewire::test(Collections\Receipt::class, ['receipt' => $kept])
                ->set('voidReason', 'Wrong giver')->call('requestVoid')->assertHasNoErrors();
        });
        $this->assertSame('void_requested', $this->receipt($wrong)->status);

        // an Elder decides no void (part 60): the list tells the Treasurer, who approves
        $this->onScreen('pastor', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $wrong])
            ->assertDontSee('Approve the void')->call('approveVoid')->assertHasErrors('database'));
        $this->signedIn('treasurer')->get('/receipts')->assertOk()->assertSee('waiting for a second person to decide a void');
        $this->get('/approvals')->assertOk()->assertSee($this->receipt($wrong)->receipt_number)->assertSee('Typed 9,000 instead of 900');

        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $wrong])
            ->assertSee('Approve the void')->call('approveVoid')->assertHasNoErrors()->assertSee('Voided'));

        $voided = $this->receipt($wrong);
        $this->assertSame('voided', $voided->status);
        $this->assertSame($this->userId('treasurer'), $voided->voided_by);
        $this->assertNotNull($voided->void_entry_id);

        // the Assistant Treasurer decides no void (part 59); the Treasurer refuses the other, with a reason
        $this->onScreen('assistant', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $kept])
            ->assertDontSee('Approve the void')->assertSee('Waiting for the Treasurer to decide.')
            ->set('rejectReason', 'Not mine to decide')->call('rejectVoid')->assertHasErrors('database'));
        $this->assertSame('void_requested', $this->receipt($kept)->status);
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $kept])
            ->call('rejectVoid')->assertHasErrors('rejectReason')
            ->set('rejectReason', 'The giver is right')->call('rejectVoid')->assertHasNoErrors());

        $this->assertSame('issued', $this->receipt($kept)->status);
        $this->assertSame('The giver is right', $this->receipt($kept)->void_rejection_reason);

        // the corrected receipt starts from what the voided one said
        $this->signedIn('teller1')->get('/receipts/'.$wrong)->assertOk()->assertSee('Issue the corrected receipt');
        $this->onScreen('teller1', function () use ($wrong) {
            Livewire::withQueryParams(['from' => $wrong])->test(Collections\Desk::class)
                ->assertSet('pickedId', self::GRACE)->assertSet('lines.0.amount', '9000')
                ->set('lines.0.amount', '900')->call('issue')->assertHasNoErrors();
        });
    }

    public function test_a_batch_is_counted_by_two_people_against_its_cash_receipts(): void
    {
        $batch = $this->onScreen('teller1', function () {
            Livewire::test(Collections\Batches::class)->call('open')->assertHasErrors('label')
                ->set('label', 'P2 divine service')->call('open')->assertHasNoErrors()->assertSee('P2 divine service');

            return DB::connection('staff')->table('collection_batches')->where('label', 'P2 divine service')->where('status', 'open')->value('id');
        });

        $this->issue('teller1', [['TITHE', '6000']], self::GRACE, ['batchId' => $batch]);
        $this->issue('teller1', [['COMBINED', '4000']], self::BARAKA, ['batchId' => $batch]);

        $this->onScreen('teller1', function () use ($batch) {
            Livewire::test(Collections\Batches::class)->assertSee('10,000.00')
                ->call('count', $batch)
                ->set('counted', '9000')->set('counter2', $this->userId('teller2'))
                ->call('close')->assertHasErrors('database')->assertSee('does not match')        // the count must equal the cash receipts
                ->set('counted', '10,000')->set('counter2', '')
                ->call('close')->assertHasErrors('counter2')                                     // two people
                ->set('counter2', $this->userId('teller2'))
                ->call('close')->assertHasNoErrors()->assertSee('Counted');
        });

        $row = $this->owner()->table('collection_batches')->where('id', $batch)->first();
        $this->assertSame('counted', $row->status);
        $this->assertSame('10000.00', $row->counted_total);
        $this->assertSame($this->userId('teller1'), $row->counted_by_1);
        $this->assertSame($this->userId('teller2'), $row->counted_by_2);
        $this->assertNotNull($row->batch_number);

        // a counted batch is no longer offered at the desk, and the database refuses it
        $this->onScreen('teller1', fn () => Livewire::test(Collections\Desk::class)->assertDontSee('P2 divine service')
            ->call('pick', self::GRACE)->set('batchId', $batch)
            ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '500')
            ->call('issue')->assertHasErrors('database')->assertSee('already closed'));
    }

    public function test_the_batch_is_chosen_by_the_reporting_sabbath_and_named_by_the_database(): void
    {
        $batchOf = fn (string $receipt) => $this->owner()->table('collection_batches')->where('id', $this->receipt($receipt)->batch_id)->first();

        // the teller enters no batch: the receipt joins the one of its Sabbath and drawer, and the next receipt the same one
        $first = $this->issue('teller1', [['TITHE', '700']]);
        $sabbath = $this->receipt($first)->report_date;
        $batch = $batchOf($first);
        $this->assertStringStartsWith("SAB-{$sabbath} Cash drawer 1", $batch->label);
        $this->assertSame($sabbath, $batch->report_date);
        $this->assertSame($batch->id, $this->receipt($this->issue('teller1', [['COMBINED', '300']]))->batch_id);
        $this->onScreen('teller1', function () use ($batch) {
            Livewire::test(Collections\Desk::class)->assertSee($batch->label);
            Livewire::test(Collections\QuickDesk::class)->assertSee($batch->label);
        });

        // money that is not cash is not in the drawer, so it joins no batch of the drawer (part 54)
        $mobile = $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->whereIn('kind', ['mobile_money', 'bank'])->where('is_active', true)->exists();
        if ($mobile) {
            $sent = $this->issue('teller1', [['TITHE', '900']], self::GRACE, ['method' => 'mobile_money', 'reference' => 'P49'.strtoupper(uniqid())]);
            $this->assertNull($this->receipt($sent)->batch_id);
        }

        // a refused receipt opens nothing, and once a batch is counted the next receipt opens a new one, numbered
        $this->countBatchOf($first);
        $this->onScreen('teller1', function () {
            Livewire::test(Collections\Desk::class)->set('payerType', 'anonymous')
                ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '1000')->call('issue')->assertHasErrors('database');
        });
        $open = fn () => $this->owner()->table('collection_batches')->where('money_account_id', $batch->money_account_id)->where('report_date', $sabbath)->where('status', 'open')->count();
        $this->assertSame(0, $open());
        $next = $batchOf($this->issue('teller1', [['TITHE', '100']]));
        $this->assertNotSame($batch->id, $next->id);
        $this->assertMatchesRegularExpression('/^SAB-'.$sabbath.' Cash drawer 1 \(\d+\)$/', $next->label);
        $this->assertSame(1, $open());
    }

    public function test_the_teller_hands_over_the_cash_and_starts_the_sabbath_close_and_its_approval_sends_the_messages(): void
    {
        $this->auntIsTold();
        $receipt = $this->issue('teller1', [['COMBINED', '1500']], self::BARAKA);
        $this->assertSame('held', $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->value('status'));

        $held = $this->drawerBalance();
        $this->assertGreaterThan(0, $held);

        // the closing position, and a hand-over of everything to the safe
        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->assertSee(number_format($held, 2))->assertSee('Your close for Sabbath')
            ->call('close')->assertHasErrors('database')->assertSee('Count the cash')              // no count: refused
            ->set('counted', (string) ($held - 500))->call('close')->assertHasErrors('database')   // a difference needs a note
            ->call('handOver')->assertHasErrors('handTo')
            ->set('handTo', $this->account('Main safe'))->call('handOver')->assertHasNoErrors()
            ->assertSee('Waiting for approval'));

        $handover = $this->owner()->table('money_transfers')->where('kind', 'teller_close')->where('status', 'pending_approval')
            ->where('requested_by', $this->userId('teller1'))->first();
        $this->assertSame(number_format($held, 2, '.', ''), $handover->amount);

        // the close is started with the cash counted; it waits for approval and the message stays held
        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->set('counted', number_format($held, 2))->call('close')->assertHasNoErrors()->assertSee('The Sabbath close was started')
            ->assertSee('waits for approval by the Treasurer or the Assistant Treasurer')
            ->assertDontSee('Start the Sabbath close'));

        $closure = $this->owner()->table('teller_day_closures')->where('teller_user_id', $this->userId('teller1'))
            ->where('status', 'pending_approval')->first();
        $this->assertSame('6', date('N', strtotime($closure->business_date)));                    // a close is for a Sabbath
        $this->assertSame($this->receipt($receipt)->report_date <= $closure->business_date, true);
        $this->assertSame(number_format($held, 2, '.', ''), $closure->counted_cash);
        $this->assertSame('0.00', $closure->cash_difference);
        $this->assertSame($handover->id, $closure->money_transfer_id);
        $this->assertSame('held', $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->value('status'));

        // until it is approved the teller records nothing: the desk says why, and the database refuses
        $count = $this->owner()->table('receipts')->count();
        $this->onScreen('teller1', function () {
            Livewire::test(Collections\Desk::class)->assertSee('waits for approval; you can record again once')
                ->call('pick', self::GRACE)->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '400')
                ->call('issue')->assertHasErrors('database');
            Livewire::test(Collections\QuickDesk::class)->assertSee('waits for approval; you can record again once')
                ->call('pick', self::GRACE)->set('tithe', '400')->call('issue')->assertHasErrors('database');
        });
        $this->assertSame($count, $this->owner()->table('receipts')->count());

        // the Treasurer or the Assistant Treasurer decides it, never the teller; sent back, it needs a reason
        $this->signedIn('teller1')->get('/approvals')->assertForbidden();
        try {
            $this->asUser('teller1', fn () => DatabaseFunction::call('approve_teller_close', [$closure->id]));
            $this->fail('A teller approved their own Sabbath close.');
        } catch (DatabaseRefusal|QueryException $e) {
            $this->assertStringContainsString('You do not have permission', $e->getMessage());
        }
        $this->onScreen('assistant', fn () => Livewire::test(Collections\Approvals::class)
            ->assertSee('Sabbath closes to approve')->assertSee('Tatu Teller')->assertSee(number_format($held, 2))
            ->call('startSendBack', $closure->id)
            ->call('sendBackClose')->assertHasErrors('database')->assertSee('Give a reason')
            ->set('sendBackReason', 'Count it again with the deacon')->call('sendBackClose')->assertHasNoErrors()->assertSee('sent back'));
        $this->assertSame('rejected', $this->owner()->table('teller_day_closures')->where('id', $closure->id)->value('status'));

        // the teller sees why, starts it again, and the Assistant Treasurer approves it: the held message goes to the sender
        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->assertSee('Count it again with the deacon')
            ->set('counted', number_format($held, 2))->call('close')->assertHasNoErrors());
        $this->onScreen('assistant', fn () => Livewire::test(Collections\Approvals::class)
            ->call('approveClose', $closure->id)->assertHasNoErrors()->assertSee('The Sabbath close is approved')
            ->assertSee('1 message was handed to the sender')->assertSee('No Sabbath close is waiting'));

        $closure = $this->owner()->table('teller_day_closures')->where('id', $closure->id)->first();
        $this->assertSame(['approved', $this->userId('assistant'), 2], [$closure->status, $closure->decided_by, $closure->times_closed]);
        $this->assertSame('queued', $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->value('status'));

        // the teller records again, and what they record now is reported on the following Sabbath
        $this->signedIn('teller1')->get('/receipts/new')->assertOk()->assertDontSee('waits for approval');
        $after = $this->receipt($this->issue('teller1', [['TITHE', '400']]));
        $this->assertSame(date('Y-m-d', strtotime($closure->business_date.' +7 days')), $after->report_date);
        $this->assertSame($this->today(), $after->receipt_date);
        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->assertSee('Approved')->assertSee('Asha Assistant')
            // one close for a Sabbath: the next one waits for its own week
            ->assertSee('can be started from')->assertDontSee('Start the Sabbath close')
            ->set('counted', number_format($this->drawerBalance(), 2, '.', ''))->call('close')->assertHasErrors('database')
            ->assertSee('is already closed for this teller'));

        // the teller cannot receive their own hand-over, nor the Assistant Treasurer (part 59); the Treasurer does
        $this->signedIn('teller1')->get('/approvals')->assertForbidden();
        $this->onScreen('assistant', fn () => Livewire::test(Collections\Approvals::class)
            ->call('approveHandover', $handover->id)->assertHasErrors('database'));
        $this->assertSame('pending_approval', $this->owner()->table('money_transfers')->where('id', $handover->id)->value('status'));
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Approvals::class)
            ->assertSee('Tatu Teller')->assertSee(number_format($held, 2))
            ->call('approveHandover', $handover->id)->assertHasNoErrors()->assertSee('received and posted'));

        $this->assertSame('posted', $this->owner()->table('money_transfers')->where('id', $handover->id)->value('status'));
        $this->assertSame(400.0, $this->drawerBalance());      // what was received after the hand-over was asked for

        // the paper receipts of the close, in one run
        $url = $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->call('printDay', $closure->id)->assertHasNoErrors()->get('printUrl'));
        $this->assertNotNull($url);
        $number = $this->receipt($receipt)->receipt_number;
        $this->signedIn('teller1')->get($url)->assertOk()->assertSee($number)->assertSee('MIKOCHENI SDA (DEMO)')->assertDontSee('NAKALA');
        $this->signedIn('teller2')->get($url)->assertForbidden();           // another teller's run

        // a second copy at the desk needs a reason and says COPY
        $copy = $this->onScreen('teller1', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $receipt])
            ->call('printCopy')->assertHasErrors('database')
            ->set('printReason', 'Lost on the way home')->call('printCopy')->assertHasNoErrors()->get('printUrl'));
        $this->signedIn('teller1')->get($copy)->assertOk()->assertSee('NAKALA 2')->assertSee('RISITI #');     // the slip is in the church's language (Swahili)
    }

    public function test_a_paper_receipt_has_the_logo_and_each_share_of_a_split_offering(): void
    {
        $print = fn (string $receipt) => $this->signedIn('teller1')->get($this->onScreen('teller1', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $receipt])
            ->call('printCopy')->assertHasNoErrors()->get('printUrl')))->assertOk();

        // 58% of the offering to the conference, 42% to the church: two lines, not one. Tithe goes to one fund whole.
        $offering = $this->issue(lines: [['COMBINED', '10000'], ['TITHE', '10000']]);
        $print($offering)->assertSee('images/sda-logo.svg')->assertSee('SEVENTH-DAY ADVENTIST CHURCH')
            ->assertSeeInOrder([' 58%', '5,800/-', ' 42%', '4,200/-', 'ZAKA', '10,000/-', 'JUMLA', '20,000/-'])->assertDontSee('ZAKA 100%');
        $this->assertFileExists(public_path('images/sda-logo.svg'));

        // the shares are exactly what the ledger holds (the rounding of cents is in the database's smoke test)
        $owner = $this->owner();
        $this->assertSame(
            $owner->table('journal_lines')->where('entry_id', $this->receipt($offering)->journal_entry_id)->where('credit', '>', 0)->orderBy('line_no')->pluck('credit', 'fund_id')->all(),
            $owner->table('v_receipt_line_shares')->where('receipt_id', $offering)->orderBy('line_no')->orderBy('share_no')->pluck('amount', 'fund_id')->all());
    }

    public function test_a_message_is_sent_early_and_resent_to_a_corrected_address(): void
    {
        $this->auntIsTold();

        $receipt = $this->onScreen('teller1', function () {
            $desk = Livewire::test(Collections\Desk::class)->call('pick', self::BARAKA)
                ->set('lines.0.category', $this->category('COMBINED'))->set('lines.0.amount', '700')
                ->call('issue')->assertHasNoErrors()->assertSee('1 message is held until your Sabbath close is approved')
                ->call('sendNow')->assertHasNoErrors()->assertSee('1 message was handed to the sender');

            return $desk->get('last')['id'];
        });

        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();
        $message = $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->first();
        $this->assertSame('sent', $message->status);

        // another teller cannot resend it; the one who issued it can, to a corrected address
        $this->onScreen('teller2', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $receipt])
            ->assertDontSee('Send again')
            ->set('resending', $message->id)->set('resendAddress', 'x@example.org')->call('resend')->assertHasErrors('database'));

        $this->onScreen('teller1', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $receipt])
            ->assertSee('Aunt Rehema')->assertSee('Sent')
            ->call('startResend', $message->id)->assertSet('resendAddress', 'rehema@example.org')
            ->set('resendAddress', 'rehema.new@example.org')->call('resend')->assertHasNoErrors());

        $copy = $this->owner()->table('notification_outbox')->where('resend_of', $message->id)->first();
        $this->assertSame('rehema.new@example.org', $copy->recipient_address);
        $this->assertSame($message->rendered_body, $copy->rendered_body);
        $this->assertSame('queued', $copy->status);
    }

    public function test_a_receipt_is_not_dated_on_an_earlier_day_of_a_week_the_teller_has_closed(): void
    {
        $yesterday = date('Y-m-d', strtotime($this->today().' -1 day'));
        if ($this->owner()->scalar('select sabbath_is_closed(?, ?::date)', [Demo::CHURCH_A, $yesterday])) {
            $this->markTestSkipped('Yesterday is in a closed Sabbath\'s week in this test database.');
        }

        // the teller closes their Sabbath and it is approved
        $this->issue('teller1', [['TITHE', '600']]);
        $close = $this->closeSabbathOf('teller1');
        $sabbath = $this->owner()->table('teller_day_closures')->where('id', $close)->value('business_date');
        $this->assertGreaterThanOrEqual($this->today(), $sabbath);

        $this->onScreen('teller1', function () use ($yesterday) {
            $before = $this->owner()->table('receipts')->count();
            Livewire::test(Collections\Desk::class)
                ->set('receiptDate', $yesterday)->assertHasErrors('receiptDate')->assertSee('you have already closed Sabbath')
                ->call('pick', self::GRACE)
                ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '400')
                ->call('issue')->assertHasErrors('receiptDate');
            Livewire::test(Collections\QuickDesk::class)
                ->set('receiptDate', $yesterday)->assertHasErrors('receiptDate')
                ->call('pick', self::GRACE)->set('tithe', '400')
                ->call('issue')->assertHasErrors('receiptDate');
            $this->assertSame($before, $this->owner()->table('receipts')->count());

            // a day after today is refused as well
            Livewire::test(Collections\Desk::class)
                ->set('receiptDate', date('Y-m-d', strtotime($this->today().' +1 day')))->assertHasErrors('receiptDate');
        });

        // the database refuses it when the screen is gone around
        try {
            $this->asUser('teller1', fn () => DB::connection('staff')->insert(
                "insert into receipts (church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
                 values (current_church_id(), ?, ?, 'person', ?, 400)",
                [$yesterday, $this->account('Cash drawer 1'), self::GRACE]
            ));
            $this->fail('A receipt was dated in a week the teller had closed.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('you have already closed Sabbath '.$sabbath, $e->getMessage());
        }

        // today stays open after the close: the teller receives again, for the following Sabbath
        $again = $this->receipt($this->issue('teller1', [['TITHE', '500']]));
        $this->assertSame($this->today(), $again->receipt_date);
        $this->assertSame(date('Y-m-d', strtotime($sabbath.' +7 days')), $again->report_date);
    }

    public function test_a_teller_records_nothing_once_the_sabbath_has_passed_without_a_close(): void
    {
        $receipt = $this->issue('teller1', [['TITHE', '900']]);

        // the Sabbath passes at midnight: played by moving the time the receipt was issued back to last week
        $move = fn (string $by) => $this->owner()->transaction(function () use ($receipt, $by) {
            $this->owner()->statement('alter table receipts disable trigger user');
            $this->owner()->update("update receipts set issued_at = issued_at {$by} interval '7 days' where id = ?", [$receipt]);
            $this->owner()->statement('alter table receipts enable trigger user');
        });
        $move('-');

        $count = $this->owner()->table('receipts')->count();
        $this->onScreen('teller1', function () {
            Livewire::test(Collections\Desk::class)->assertSee('has passed and your collections are not closed')
                ->call('pick', self::GRACE)->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '400')
                ->call('issue')->assertHasErrors('database');
            Livewire::test(Collections\TellerDay::class)->assertSee('has passed and your collections are not closed')
                ->assertSee('Start the Sabbath close');
        });
        $this->assertSame($count, $this->owner()->table('receipts')->count());

        // another teller is not held back by it
        $this->assertNull($this->asUser('teller2', fn () => DB::connection('staff')->scalar('select teller_block_reason()')));

        // starting the close is not enough; once it is approved the teller records again
        $this->onScreen('teller1', fn () => Livewire::test(Collections\TellerDay::class)
            ->set('counted', number_format($this->drawerBalance(), 2, '.', ''))->call('close')->assertHasNoErrors());
        $this->signedIn('teller1')->get('/receipts/new')->assertOk()->assertSee('waits for approval');
        $close = $this->owner()->table('teller_day_closures')->where('teller_user_id', $this->userId('teller1'))->where('status', 'pending_approval')->value('id');
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Approvals::class)->call('approveClose', $close)->assertHasNoErrors());
        $move('+');
        $this->signedIn('teller1')->get('/receipts/new')->assertOk()->assertDontSee('your collections are not closed')->assertDontSee('waits for approval');
        $this->issue('teller1', [['TITHE', '300']]);
    }

    public function test_the_treasurer_closes_a_sabbath_once_the_batches_are_counted_and_the_tellers_closes_approved(): void
    {
        // the latest Sabbath that has come; today's receipts belong to the coming one
        $sabbath = $this->owner()->scalar('select coalesce(last_closed_sabbath(?) + 7, last_sabbath_on_or_before(church_today(?)))', [Demo::CHURCH_A, Demo::CHURCH_A]);
        if ($sabbath > $this->today()) {
            $this->markTestSkipped('The latest Sabbath is already closed in this test database.');
        }
        if ($sabbath === $this->today()) {
            // run on a Sabbath, the receipts the other tests issued today are reported today, and their open batches are in the way
            $this->markTestSkipped('Today is the Sabbath being closed: the other tests\' receipts of today are in the way.');
        }

        // the second teller has closed nothing yet, so a receipt of theirs can still be dated that Sabbath
        $drawer = $this->drawerOfTellerTwo();
        if ($this->owner()->table('teller_day_closures')->where('teller_user_id', $this->userId('teller2'))->where('business_date', '>=', $sabbath)->exists()) {
            $this->markTestSkipped('The second teller has already closed that Sabbath in this test database.');
        }
        $receipt = $this->issue('teller2', [['TITHE', '2000']], self::GRACE, ['receiptDate' => $sabbath]);
        $this->assertSame($sabbath, $this->receipt($receipt)->report_date);

        // its batch was opened by itself and is counted by two people first
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Sabbaths::class)
            ->call('close', $sabbath)->assertHasErrors('database')->assertSee('is not counted yet'));
        $this->countBatchOf($receipt);

        // a teller's Sabbath close is not done: the Sabbath shows what is in the way and cannot be closed
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Sabbaths::class)
            ->call('show', $sabbath)->assertSee("Thomas Teller's close for Sabbath")->assertSee('In the way of closing')
            ->call('close', $sabbath)->assertHasErrors('database')->assertSee('is not done and approved'));

        // the supervisor starts the close for the teller (the cash is counted as the ledger has it). Started is not
        // approved: the Sabbath stays open, and the Treasurer who started it is not the one to approve it
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\TellerDay::class)
            ->set('teller', $this->userId('teller2'))
            ->assertSee("Thomas Teller's close for Sabbath")
            ->set('counted', number_format($this->drawerBalance($drawer), 2, '.', ''))
            ->call('close')->assertHasNoErrors());
        $close = $this->owner()->table('teller_day_closures')->where('teller_user_id', $this->userId('teller2'))->where('status', 'pending_approval')->first();
        $this->assertSame($sabbath, $close->business_date);
        $this->onScreen('treasurer', function () use ($sabbath, $close) {
            Livewire::test(Collections\Sabbaths::class)->call('close', $sabbath)->assertHasErrors('database');
            Livewire::test(Collections\Approvals::class)->assertSee('started by Tumaini Treasurer')->assertSee('Yours; someone else approves it')
                ->call('approveClose', $close->id)->assertHasErrors('database')->assertSee('Nobody approves a Sabbath close');
        });
        $this->onScreen('assistant', fn () => Livewire::test(Collections\Approvals::class)->call('approveClose', $close->id)->assertHasNoErrors());

        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Sabbaths::class)
            ->call('show', $sabbath)->assertDontSee('In the way of closing')
            ->set('closeNotes', 'Agrees with the count')->call('close', $sabbath)->assertHasNoErrors()->assertSee('Closed'));

        $closure = $this->owner()->table('sabbath_closures')->where('church_id', Demo::CHURCH_A)->where('report_date', $sabbath)->first();
        $this->assertSame('closed', $closure->status);
        $this->assertSame($this->userId('treasurer'), $closure->closed_by);

        // nothing is dated on or before the closed Sabbath any more (part 57): the screen says so at the date...
        $this->onScreen('teller1', function () use ($sabbath) {
            $before = $this->owner()->table('receipts')->count();
            $desk = Livewire::test(Collections\Desk::class)
                ->assertSeeHtml('min="'.date('Y-m-d', strtotime($sabbath.' +1 day')).'"')
                ->set('receiptDate', $sabbath)->assertHasErrors('receiptDate')->assertSee('is closed. Date it after that Sabbath')
                ->call('pick', self::GRACE)
                ->set('lines.0.category', $this->category('TITHE'))->set('lines.0.amount', '300')
                ->call('issue')->assertHasErrors('receiptDate');
            $this->assertSame($before, $this->owner()->table('receipts')->count());

            // ... a day earlier in that week is refused the same way, and a later day is not
            $desk->set('receiptDate', date('Y-m-d', strtotime($sabbath.' -3 days')))->assertHasErrors('receiptDate')
                ->set('receiptDate', $this->today())->assertHasNoErrors();
        });

        // ... and the database refuses it when the screen is gone around
        try {
            $this->asUser('teller1', fn () => DB::connection('staff')->insert(
                "insert into receipts (church_id, receipt_date, money_account_id, payer_type, person_id, total_amount)
                 values (current_church_id(), ?, ?, 'person', ?, 300)",
                [$sabbath, $this->account('Cash drawer 1'), self::GRACE]
            ));
            $this->fail('A receipt was dated on a closed Sabbath.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('A receipt cannot be dated '.$sabbath, $e->getMessage());
        }

        // the late envelope is dated the day it is recorded, and goes to the coming open Sabbath
        $late = $this->issue('teller2', [['TITHE', '300']], self::GRACE);
        $next = date('Y-m-d', strtotime($sabbath.' +7 days'));
        $this->assertSame($this->today(), $this->receipt($late)->receipt_date);
        $this->assertSame($next, $this->receipt($late)->report_date);

        // reopen (with a reason), move the forgotten envelope onto it, and close again
        $this->onScreen('treasurer', function () use ($sabbath, $late) {
            Livewire::test(Collections\Receipt::class, ['receipt' => $late])
                ->set('newSabbath', $sabbath)->set('moveReason', 'Envelope found on Sunday')
                ->call('move')->assertHasErrors('database');                                   // that Sabbath is closed

            Livewire::test(Collections\Sabbaths::class)->call('show', $sabbath)
                ->call('reopen', $sabbath)->assertHasErrors('reopenReason')
                ->set('reopenReason', 'A forgotten envelope')->call('reopen', $sabbath)->assertHasNoErrors()->assertSee('Reopened');

            Livewire::test(Collections\Receipt::class, ['receipt' => $late])
                ->set('newSabbath', $sabbath)->set('moveReason', 'Envelope found on Sunday')
                ->call('move')->assertHasNoErrors()->assertSee('Envelope found on Sunday');
        });
        $this->assertSame($sabbath, $this->receipt($late)->report_date);
        $this->countBatchOf($late);        // it stays in the batch it was received in, so that one is counted too

        $this->onScreen('treasurer', function () use ($sabbath) {
            // the envelope is in no close yet, so the Sabbath does not close again before the teller's next close
            Livewire::test(Collections\Sabbaths::class)->call('close', $sabbath)->assertHasErrors('database');
        });
        $this->closeSabbathOf('teller2');
        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Sabbaths::class)->call('close', $sabbath)->assertHasNoErrors());

        $this->assertSame(2, $this->owner()->table('sabbath_closures')->where('church_id', Demo::CHURCH_A)->where('report_date', $sabbath)->value('times_closed'));

        // a teller may not move a receipt
        $this->onScreen('teller1', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $receipt])
            ->assertDontSee('Move to another Sabbath')
            ->set('newSabbath', $next)->set('moveReason', 'x')->call('move')->assertHasErrors('database'));
    }

    public function test_pledges_are_set_up_by_the_office_and_paid_through_receipts(): void
    {
        $name = 'P2 roof '.random_int(1000, 9999);

        // a teller writes down pledges but sets up no campaign: the database refuses
        $this->onScreen('teller1', fn () => Livewire::test(Collections\Pledges::class)
            ->set('editing', 'new')->set('c_name', $name)->set('c_category', $this->category('BUILDING'))->set('c_start', $this->today())
            ->call('saveCampaign')->assertHasErrors('database')->assertSee('pledges.manage'));

        $this->onScreen('treasurer', fn () => Livewire::test(Collections\Pledges::class)
            ->call('edit', 'new')->set('c_name', $name)->set('c_category', $this->category('BUILDING'))->set('c_goal', '5,000,000')
            ->call('saveCampaign')->assertHasNoErrors()->assertSee($name));

        $campaign = $this->owner()->table('pledge_campaigns')->where('name', $name)->first();
        $this->assertSame('5000000.00', $campaign->goal_amount);

        $this->onScreen('teller1', fn () => Livewire::test(Collections\Pledges::class)
            ->call('startPledge')->call('savePledge')->assertHasErrors(['pickedId', 'p_campaign', 'p_amount'])
            ->call('pick', self::GRACE)->set('p_campaign', $campaign->id)->set('p_amount', '10000')->set('p_frequency', 'monthly')
            ->call('savePledge')->assertHasNoErrors()->assertSee('Grace Mushi'));

        $pledge = $this->owner()->table('pledges')->where('campaign_id', $campaign->id)->first();
        $this->assertSame('office', $pledge->entered_via);
        $this->assertSame($this->userId('teller1'), $pledge->entered_by);

        // the desk offers the pledge on a line of the campaign's giving; paying it in full fulfils it
        $this->onScreen('teller1', fn () => Livewire::test(Collections\Desk::class)->call('pick', self::GRACE)
            ->set('lines.0.category', $this->category('BUILDING'))->assertSee($name)
            ->set('lines.0.amount', '4000')->set('lines.0.pledge', $pledge->id)
            ->call('issue')->assertHasNoErrors());
        $this->assertSame('active', $this->owner()->table('pledges')->where('id', $pledge->id)->value('status'));
        $this->assertSame('6000.00', $this->owner()->table('v_pledge_progress')->where('pledge_id', $pledge->id)->value('outstanding'));

        $this->onScreen('teller1', fn () => Livewire::test(Collections\Desk::class)->call('pick', self::GRACE)
            ->set('lines.0.category', $this->category('BUILDING'))->set('lines.0.amount', '6000')->set('lines.0.pledge', $pledge->id)
            ->call('issue')->assertHasNoErrors());
        $this->assertSame('fulfilled', $this->owner()->table('pledges')->where('id', $pledge->id)->value('status'));

        // the Clerk has neither permission
        $this->signedIn('clerk')->get('/pledges')->assertForbidden();
    }

    public function test_the_administrator_words_the_churchs_messages(): void
    {
        // Mikocheni is a Swahili church, so its Swahili wording is the one its messages use
        $key = 'receipt_issued|email|sw|contact';
        $this->owner()->delete('delete from notification_templates where church_id = ?', [Demo::CHURCH_A]);

        try {
            $this->onScreen('admin', fn () => Livewire::test(Settings\Messages::class)
                ->call('edit', $key)->assertSet('subject', '{{giver_name}} ametoa {{church_name}}')
                ->set('body', 'Shalom {{recipient_name}}, {{giver_nam}} gave {{total}}.')
                ->call('save')->assertHasErrors('body')                                     // a name the database does not fill in
                ->set('body', "Shalom {{recipient_name}},\n{{giver_name}} gave {{currency}} {{total}}. Receipt {{receipt_number}}.")
                ->assertSee('Shalom Juma Mushi')
                ->call('save')->assertHasNoErrors()->assertSee("The church's own"));

            // the church's wording is used for the next receipt's message
            $this->auntIsTold();
            $receipt = $this->issue('teller1', [['COMBINED', '250']], self::BARAKA);
            $body = $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->value('rendered_body');
            $this->assertStringStartsWith("Shalom Aunt Rehema,\nBaraka Mushi gave TZS 250.00. Receipt ", $body);

            // and the built-in wording comes back when the church's own is removed
            $this->onScreen('admin', fn () => Livewire::test(Settings\Messages::class)->call('remove', $key)->assertHasNoErrors()->assertSee('The built-in wording is used again'));
            $this->assertSame(0, $this->owner()->table('notification_templates')->where('church_id', Demo::CHURCH_A)->count());
        } finally {
            $this->owner()->delete('delete from notification_templates where church_id = ?', [Demo::CHURCH_A]);
        }
    }
}
