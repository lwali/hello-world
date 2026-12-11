<?php

namespace Tests\Feature;

use App\Banking\Statements\MappedStatement;
use App\Banking\Statements\StatementReader;
use App\Banking\Statements\XlsReader;
use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Banking;
use App\Livewire\Users;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\Support\StatementFiles;
use Tests\TestCase;

/**
 * Loading a bank or M-Pesa statement and matching it to what is recorded
 * (part 34). The statements are invented, in the layouts the bank and M-Pesa
 * give out; the tests drive the Reconciliation screen and then look at what
 * the database recorded.
 *
 * Posted money cannot be deleted, so the tests leave their receipts and
 * transfers behind, each in money accounts of its own.
 */
class StatementReconciliationTest extends TestCase
{
    use IssuesReceipts, StatementFiles;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    protected function tearDown(): void
    {
        $this->tearDownStatementFiles();
        parent::tearDown();
    }

    private function today(): string
    {
        return (string) $this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]);
    }

    private function account(string $name): ?string
    {
        return $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
    }

    /** The Administrator adds a bank or mobile money account once. */
    private function moneyAccount(string $name, string $kind, string $number): string
    {
        if ($id = $this->account($name)) {
            return $id;
        }

        $this->asUser('admin', fn () => DB::connection('staff')->insert(
            'insert into money_accounts (church_id, name, kind, ledger_account_id, institution_name, account_number)
             select current_church_id(), ?, ?, id, ?, ? from ledger_accounts where system_tag = ?',
            [$name, $kind, $kind === 'bank' ? 'NBC' : 'Vodacom', $number, $kind]
        ));

        return $this->account($name);
    }

    private function holds(string $accountId): float
    {
        return (float) $this->owner()->scalar(
            "select coalesce(sum(l.debit - l.credit), 0) from journal_lines l join journal_entries e on e.id = l.entry_id and e.status = 'posted'
              where l.money_account_id = ?", [$accountId]
        );
    }

    /** A receipt for money paid straight into the bank or M-Pesa. Returns its ledger entry. */
    private function paidIn(string $account, float $amount, string $reference, string $method = 'bank_transfer', string $category = 'TITHE'): string
    {
        return $this->asUser('teller1', function () use ($account, $amount, $reference, $method, $category) {
            $db = DB::connection('staff');
            $receipt = (string) Str::uuid();

            $db->insert(
                "insert into receipts (id, church_id, receipt_date, money_account_id, payer_type, person_id, total_amount, payment_method, payment_reference)
                 values (?, current_church_id(), church_today(), ?, 'person', ?, ?, ?, ?)",
                [$receipt, $account, self::GRACE, $amount, $method, $reference]
            );
            $db->insert(
                'insert into receipt_lines (church_id, receipt_id, line_no, category_id, amount)
                 select current_church_id(), ?, 1, id, ? from giving_categories where code = ?',
                [$receipt, $amount, $category]
            );
            DatabaseFunction::call('post_receipt', [$receipt]);

            return (string) $db->table('receipts')->where('id', $receipt)->value('journal_entry_id');
        });
    }

    /** Cash is collected, handed to the safe and banked with a slip number. */
    private function deposited(string $bank, float $amount, string $slip): void
    {
        $receipt = $this->issueReceipt('teller1', self::GRACE, $amount);
        $batch = $this->owner()->table('receipts')->where('id', $receipt)->value('batch_id');
        $safe = $this->account('Main safe');

        $handover = $this->asUser('teller1', function () use ($batch, $amount, $safe) {
            DatabaseFunction::call('close_collection_batch', [$batch, $amount, $this->userId('teller2')]);

            return DatabaseFunction::value('request_cash_handover', [$safe]);
        });
        $this->asUser('assistant', fn () => DatabaseFunction::call('approve_money_transfer', [$handover]));

        $deposit = $this->asUser('assistant', fn () => DatabaseFunction::value('request_money_transfer', ['bank_deposit', $safe, $bank, $amount, $slip]));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_money_transfer', [$deposit]));
    }

    private function upload(string $path, string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, file_get_contents($path));
    }

    private function line(string $account, string $reference): object
    {
        return $this->owner()->table('statement_lines')->where('money_account_id', $account)->where('reference', $reference)->first();
    }

    public function test_the_banks_excel_statement_is_read_and_a_changed_file_is_refused(): void
    {
        $lines = [
            ['2026-11-02', '600200000001|DEPOSITS|MTOAJI WA MFANO|CB26110200', 'CB2611020000001', 100000.00],
            ['2026-11-02', 'CHQ000321 PD TO FUNDI WA MFANO', '000000000321', -275000.00],
            ['2026-11-03', 'CASH WITHDRAWAL OVER THE COUNTER CORP', '170002026110300010001', -7500.00],
            ['2026-11-05', 'MONTHLY LEVY', null, -1250.50],
        ];

        $statement = StatementReader::read($this->nbcFile($lines, 500000));

        $this->assertNull($statement->problem);
        $this->assertSame('nbc', $statement->format);
        $this->assertSame('0111000222333', $statement->accountNumber);
        $this->assertSame(['2026-11-02', '2026-11-05'], [$statement->periodFrom, $statement->periodTo]);
        $this->assertSame([500000.0, 316249.5], [$statement->openingBalance, $statement->closingBalance]);
        $this->assertCount(4, $statement->lines);                    // the opening balance row and the totals are not lines
        $this->assertSame(
            ['date' => '2026-11-02', 'value_date' => '2026-11-02', 'description' => 'CHQ000321 PD TO FUNDI WA MFANO', 'reference' => '000000000321', 'amount' => -275000.0, 'balance' => 325000.0],
            $statement->lines[1]
        );
        $this->assertNull($statement->lines[3]['reference']);
        $this->assertSame([100000.0, 283750.5], [$statement->moneyIn(), $statement->moneyOut()]);

        // a row taken out of the file: the balances no longer follow each other
        $tampered = StatementReader::read($this->nbcFile($lines, 500000, leaveOut: [1]));
        $this->assertStringContainsString('does not follow from the line before it', $tampered->problem);

        // a file that is not a statement
        $other = StatementReader::read($this->xlsx([['Name', 'Phone'], ['Mgeni', '0755000001']]));
        $this->assertStringContainsString('does not know the layout', $other->problem);
        $this->assertTrue($other->needsColumns);
    }

    public function test_the_mpesa_statement_is_read_from_an_old_excel_workbook(): void
    {
        // a settlement to the bank and its charge share a moment and a code, and stand the wrong way round in the file
        $rows = $this->mpesaRows([
            ['2026-11-02 09:15:00', 'Real Time settlement charge to MM SP', 'BK21AAAAAA1', -3000.50, 1999.50],
            ['2026-11-02 09:15:00', 'Real Time Settlement to 900001 - Benki ya Mfano Acc. 000', 'BK21AAAAAA1', -600000.00, 5000.00],
            ['2026-11-05 10:20:30', 'Merchant Payment from 255750000001 - MTOAJI WA KWANZA', 'BK50BBBBBB2', 18000.00, 19999.50],
            ['2026-11-06 16:05:45', 'Business Buy Goods by 255650000002 - MTOAJI WA PILI Ñ', 'BK64CCCCCC3', 120500.00, 140499.50],
        ]);

        $path = $this->xls($rows);
        $sheet = XlsReader::sheets($path)[0];
        $this->assertSame('START_DATE', $sheet[0][0]);
        $this->assertSame(-0.0 + 3000.5, $sheet[1][5]);                                  // a number kept in full
        $this->assertSame(600000, $sheet[2][5]);                                         // a whole number kept packed
        $this->assertSame('Business Buy Goods by 255650000002 - MTOAJI WA PILI Ñ', $sheet[4][6]);   // text kept two bytes a letter
        $this->assertSame(10022, $sheet[4][11]);

        foreach ([$path, $this->xlsx($rows)] as $file) {
            $statement = StatementReader::read($file);

            $this->assertNull($statement->problem);
            $this->assertSame('mpesa', $statement->format);
            $this->assertSame('5550123', $statement->accountNumber);
            $this->assertSame(['2026-11-02', '2026-11-06'], [$statement->periodFrom, $statement->periodTo]);
            $this->assertCount(4, $statement->lines);
            // the settlement first, then its charge: the order in which the balances follow
            $this->assertSame([-600000.0, -3000.5, 18000.0, 120500.0], array_column($statement->lines, 'amount'));
            $this->assertSame([605000.0, 140499.5], [$statement->openingBalance, $statement->closingBalance]);
            $this->assertSame('BK50BBBBBB2', $statement->lines[2]['reference']);
            $this->assertSame('Merchant Payment from 255750000001 - MTOAJI WA KWANZA', $statement->lines[2]['description']);
        }

        // a row changed by hand
        $rows[3][4] = 25000;
        $this->assertStringContainsString('does not follow from the line before it', StatementReader::read($this->xlsx($rows))->problem);
    }

    public function test_the_screen_opens_only_for_those_who_may_reconcile(): void
    {
        $this->moneyAccount('S34 NBC current', 'bank', '0111000222333');

        $this->signedIn('treasurer')->get('/reconciliation')->assertOk()->assertSee('The statement file')->assertSee('S34 NBC current');
        foreach (['assistant', 'admin', 'teller1', 'clerk', 'pastor'] as $user) {
            $this->signedIn($user)->get('/reconciliation')->assertForbidden();
        }
    }

    public function test_a_bank_statement_is_loaded_matched_and_compared_with_the_books(): void
    {
        $bank = $this->moneyAccount('S34 NBC current', 'bank', '0111000222333');
        $today = $this->today();

        // what the church recorded: three receipts paid into the bank and a deposit of cash
        $this->paidIn($bank, 100000, 'CB2612020000001', category: 'BUDGET');    // the reference as the bank writes it; for the local church budget
        $this->paidIn($bank, 150000, 'TPSL263360011');               // the teller typed it without the bank's 001 in front
        $wrong = $this->paidIn($bank, 72500, 'TPSL-TYPED-WRONG');    // a reference the statement does not have
        $this->deposited($bank, 45000, '4471');                      // the slip number, which the bank fills with zeros
        $this->assertSame(367500.0, $this->holds($bank));

        $lines = [
            [$today, '600200000001|DEPOSITS|MTOAJI WA MFANO|CB26120200', 'CB2612020000001', 100000.00],
            [$today, '001TPSL263360011-MTOAJI WA PILI', '001TPSL263360011', 150000.00],
            [$today, '001TPSL263360099-MTOAJI WA TATU', '001TPSL263360099', 72500.00],
            [$today, 'CASH BY MHAZINI', '000000004471', 45000.00],
            [$today, 'CASH WITHDRAWAL OVER THE COUNTER CORP', '170002026120200010001', -7500.00],
            [$today, 'MONTHLY LEVY', null, -500.00],
            [$today, 'MONTHLY LEVY', null, -500.00],
            [$today, '001TPSL263360123-MTU ASIYEJULIKANA', '001TPSL263360123', 25000.00],
        ];

        // a statement of another account is refused by the database, whatever the screen shows
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->call('load')->assertHasErrors('file')
            ->set('file', $this->upload($this->nbcFile($lines, accountNumber: '0999000111222'), 'another account.xlsx'))
            ->assertSee('NBC bank statement')
            ->call('load')->assertHasErrors('database')->assertSee('This statement is for account 0999000111222'));
        $this->assertSame(0, $this->owner()->table('statement_lines')->where('money_account_id', $bank)->count());

        // a file that was changed is refused before it reaches the database
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->set('file', $this->upload($this->nbcFile($lines, leaveOut: [2]), 'changed.xlsx'))
            ->assertHasErrors('file')->assertSee('does not follow from the line before it')->assertDontSee('Load into'));

        $file = $this->nbcFile($lines);
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->set('file', $this->upload($file, 'december.xlsx'))
            ->assertHasNoErrors()->assertSee('NBC bank statement')->assertSee('8 lines')->assertSee('Opens with 0.00 and closes with 384,000.00')
            ->call('load')->assertHasNoErrors()
            ->assertSee('New lines loaded: 8. Matched at once: 3.')
            // what is left is listed, with the receipt of the same amount offered for the line whose reference was typed wrongly
            ->assertSee('001TPSL263360099')->assertSee('TPSL-TYPED-WRONG')->assertSee('This is it')
            ->assertSee('Record as a charge')->assertSee('Nothing recorded for this amount')
            ->assertDontSee('CASH BY MHAZINI'));

        $by = fn (string $reference) => $this->line($bank, $reference);
        $this->assertSame('reference', $by('CB2612020000001')->matched_how);
        $this->assertSame('close_reference', $by('001TPSL263360011')->matched_how);
        $this->assertSame('close_reference', $by('000000004471')->matched_how);       // slip 4471
        $this->assertNull($by('001TPSL263360099')->matched_entry_id);
        $this->assertSame($this->userId('treasurer'), $by('000000004471')->reconciled_by);
        // the two levies of the same day and amount are both kept
        $this->assertSame([1, 2], $this->owner()->table('statement_lines')->where('money_account_id', $bank)->whereNull('reference')->orderBy('occurrence')->pluck('occurrence')->all());

        $load = $this->owner()->table('statement_imports')->where('money_account_id', $bank)->first();
        $this->assertSame(['nbc', 'december.xlsx', 8, 8, 3], [$load->format, $load->file_name, $load->line_count, $load->new_line_count, $load->matched_count]);
        $this->assertSame($this->userId('treasurer'), $load->loaded_by);

        // the same file again adds nothing
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)->set('file', $this->upload($file, 'december again.xlsx'))
            ->call('load')->assertHasNoErrors()->assertSee('Every line of this statement was loaded before'));
        $this->assertSame(8, $this->owner()->table('statement_lines')->where('money_account_id', $bank)->count());
        $this->assertSame(1, $this->owner()->table('statement_imports')->where('money_account_id', $bank)->count());

        // the Treasurer says which receipt the third line is, records the bank's charge, and sets the stranger's money aside
        $typedWrong = $by('001TPSL263360099')->id;
        $charge = $by('170002026120200010001')->id;
        $stranger = $by('001TPSL263360123')->id;

        $empty = $this->asUser('admin', function () {
            $id = (string) Str::uuid();
            DB::connection('staff')->insert("insert into funds (id, church_id, code, name, fund_class) values (?, current_church_id(), 'S34EMPTY', 'S34 empty fund', 'local_restricted')", [$id]);

            return $id;
        });

        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->call('match', $stranger, $wrong)->assertHasErrors('database')->assertSee('The amounts differ')
            ->call('match', $typedWrong, $wrong)->assertHasNoErrors()->assertSee('The line is matched.')
            // a fund that does not hold the charge cannot bear it
            ->set('chargeFund', $empty)->call('charge', $charge)->assertHasErrors('database')->assertSee('choose another fund to bear it')
            ->set('chargeFund', '')->call('charge', $charge)->assertHasNoErrors()->assertSee('The charge is recorded')
            ->call('form', 'aside', $stranger)
            ->call('setAside', $stranger)->assertHasErrors('database')->assertSee('Give a reason for setting the line aside')
            ->set('reason', 'Not the church\'s money; the bank was told')
            ->call('setAside', $stranger)->assertHasNoErrors()
            ->set('show', 'set_aside')->assertSee('Not the church\'s money; the bank was told')->assertSee('bring it back')
            ->set('show', 'matched')->assertSee('chosen by hand')->assertSee('recorded as a charge')->assertSee('by a close reference')->assertSee('CASH BY MHAZINI'));

        $this->assertSame('confirmed', $by('001TPSL263360099')->matched_how);
        $this->assertSame($wrong, $by('001TPSL263360099')->matched_entry_id);
        $this->assertSame('charge', $by('170002026120200010001')->matched_how);
        $this->assertSame(360000.0, $this->holds($bank));                         // the charge left the books' bank balance too
        $chargeEntry = $this->owner()->table('journal_entries')->where('id', $by('170002026120200010001')->matched_entry_id)->first();
        $this->assertSame(['posted', 'manual'], [$chargeEntry->status, $chargeEntry->source_type]);

        // does the bank agree with the books: the two levies and the money set aside explain the difference
        $summary = $this->asUser('treasurer', fn () => json_decode(DatabaseFunction::value('statement_reconciliation', [$bank])));
        $this->assertEquals([384000, 360000, 24000], [$summary->statement_balance, $summary->book_balance, $summary->difference]);
        $this->assertEquals([3, 25000, 1000], [$summary->not_in_books->count, $summary->not_in_books->money_in, $summary->not_in_books->money_out]);
        $this->assertEquals([1, 25000], [$summary->set_aside->count, $summary->set_aside->net]);
        $this->assertEquals([0, 0, 0], [$summary->not_on_statement->count, $summary->start_difference, $summary->unexplained]);

        $this->signedIn('treasurer')->get('/reconciliation?account='.$bank)->assertOk()
            ->assertSee('384,000.00')->assertSee('360,000.00')->assertSee('24,000.00')
            ->assertSee('Everything recorded for this account in the period is on the statement.')
            ->assertSee('december.xlsx');

        // a match can be undone with a reason, a charge cannot; a statement with matched lines is not removed
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->call('undo', $charge)->assertHasErrors('database')
            ->call('undo', $typedWrong)->assertHasErrors('database')->assertSee('Give a reason for undoing the match')
            ->set('reason', 'It was the other receipt')
            ->call('undo', $typedWrong)->assertHasNoErrors()->assertSee('The match is undone.')
            ->assertSee('A match was undone: It was the other receipt')
            ->call('restore', $stranger)->assertHasNoErrors()
            ->call('removeLoad', $load->id)->assertHasErrors('database')->assertSee('undo those matches before removing the statement')
            ->call('matchAgain')->assertHasNoErrors()->assertSee('No more lines could be matched.'));
        $this->assertNull($by('001TPSL263360099')->matched_entry_id);
        $this->assertNull($by('001TPSL263360123')->set_aside_at);

        // the receipt is now in the books and not on the statement
        $this->signedIn('treasurer')->get('/reconciliation?account='.$bank)->assertOk()->assertSee('TPSL-TYPED-WRONG');

        // lines from before a date are set aside in one go
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->call('setAsideBefore')->assertHasErrors(['asideBefore', 'asideReason'])
            ->set('asideBefore', date('Y-m-d', strtotime($today.' +1 day')))->set('asideReason', 'Before the church started here')
            ->call('setAsideBefore')->assertHasNoErrors()->assertSee('4 lines were set aside.'));
    }

    public function test_the_database_refuses_when_the_screen_is_gone_around(): void
    {
        $bank = $this->moneyAccount('S34 Second bank', 'bank', '0222000333444');
        $today = $this->today();
        $lines = json_encode([['date' => $today, 'description' => 'DEPOSIT', 'reference' => 'S34-1', 'amount' => 1000, 'balance' => 1000]]);

        $refused = function (string $user, \Closure $work, string $says): void {
            try {
                $this->asUser($user, $work);
                $this->fail("{$user} was not refused: {$says}");
            } catch (DatabaseRefusal|QueryException $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        };

        // only those who may reconcile load a statement, by the step or by hand
        foreach (['teller1', 'assistant', 'admin', 'pastor'] as $user) {
            $refused($user, fn () => DatabaseFunction::call('load_statement', [$bank, $lines, 'nbc']), 'bank.reconcile');
            $refused($user, fn () => DB::connection('staff')->insert(
                'insert into statement_lines (church_id, money_account_id, statement_date, reference, amount) values (current_church_id(), ?, ?, ?, 5)',
                [$bank, $today, 'S34-HAND']
            ), 'bank.reconcile');
        }

        // not into a drawer or a safe; not with lines after today, with no amount, or that do not add up
        $refused('treasurer', fn () => DatabaseFunction::call('load_statement', [$this->account('Main safe'), $lines, 'nbc']), 'bank or mobile money account');
        $refused('treasurer', fn () => DatabaseFunction::call('load_statement', [$bank, '[]', 'nbc']), 'has no lines');
        $refused('treasurer', fn () => DatabaseFunction::call('load_statement', [$bank, json_encode([['date' => date('Y-m-d', strtotime($today.' +2 days')), 'amount' => 5]]), 'nbc']), 'after today');
        $refused('treasurer', fn () => DatabaseFunction::call('load_statement', [$bank, json_encode([['date' => $today, 'amount' => 0]]), 'nbc']), 'not zero');
        $refused('treasurer', fn () => DatabaseFunction::call('load_statement', [
            'p_money_account_id' => $bank, 'p_lines' => $lines, 'p_format' => 'nbc', 'p_opening_balance' => 0, 'p_closing_balance' => 999,
        ]), 'does not add up');

        $result = json_decode($this->asUser('treasurer', fn () => DatabaseFunction::value('load_statement', [$bank, $lines, 'nbc', 'one line.xlsx'])));
        $this->assertSame([1, 1, 0], [$result->lines, $result->new_lines, $result->matched]);
        $line = $this->line($bank, 'S34-1');

        // the bank's own word is not changed, by anyone; other churches do not see it
        $refused('treasurer', fn () => DB::connection('staff')->update('update statement_lines set amount = 2000 where id = ?', [$line->id]), 'cannot be changed');
        $refused('teller1', fn () => DatabaseFunction::call('set_statement_line_aside', [$line->id, 'mine']), 'bank.reconcile');
        $refused('teller1', fn () => DatabaseFunction::call('statement_line_candidates', [$line->id]), 'bank.reconcile');
        $this->assertSame(0, $this->asUser('admin-b', fn () => DB::connection('staff')->table('statement_lines')->count(), Demo::CHURCH_B));

        // a load that went to the wrong account is taken back
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)->assertSee('one line.xlsx')
            ->call('removeLoad', $result->import_id)->assertHasNoErrors()->assertSee('The statement was removed, with its 1 line.')
            ->assertSee('No statement is loaded for this account yet.'));
        $this->assertSame(0, $this->owner()->table('statement_lines')->where('money_account_id', $bank)->count());
    }

    public function test_an_mpesa_statement_is_loaded_and_a_settlement_and_its_charge_share_a_code(): void
    {
        $till = $this->moneyAccount('S34 M-Pesa till', 'mobile_money', '5550123');
        $today = $this->today();

        $gift = $this->paidIn($till, 18000, 'BK50BBBBBB2', 'mobile_money', 'BUDGET');

        $rows = $this->mpesaRows([
            [$today.' 07:30:10', 'Merchant Payment from 255750000001 - MTOAJI WA KWANZA', 'BK50BBBBBB2', 18000.00, 18000.00],
            [$today.' 09:00:00', 'Real Time settlement charge to MM SP', 'BK21AAAAAA1', -150.00, 2850.00],
            [$today.' 09:00:00', 'Real Time Settlement to 900001 - Benki ya Mfano Acc. 000', 'BK21AAAAAA1', -15000.00, 3000.00],
        ]);

        // the statement of another till is refused
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $till)
            ->set('file', $this->upload($this->xls($this->mpesaRows([[$today.' 08:00:00', 'Merchant Payment', 'BK00ZZZZZZ9', 10.00, 10.00]], '7770999')), 'another till.xls'))
            ->assertSee('M-Pesa statement (till or paybill)')
            ->call('load')->assertHasErrors('database')->assertSee('This statement is for account 7770999'));

        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $till)
            ->set('file', $this->upload($this->xls($rows), 'Mpesa statement.xls'))
            ->assertHasNoErrors()->assertSee('M-Pesa statement (till or paybill)')->assertSee('3 lines')
            ->call('load')->assertHasNoErrors()->assertSee('New lines loaded: 3. Matched at once: 1.'));

        $this->assertSame($gift, $this->line($till, 'BK50BBBBBB2')->matched_entry_id);
        $this->assertSame('mpesa', $this->owner()->table('statement_imports')->where('money_account_id', $till)->value('format'));

        // the settlement and its charge carry the same code and are two lines, in the order the money moved
        $pair = $this->owner()->table('statement_lines')->where('money_account_id', $till)->where('reference', 'BK21AAAAAA1')->orderBy('line_no')->get();
        $this->assertSame(['-15000.00', '-150.00'], $pair->pluck('amount')->all());
        $this->assertSame(['3000.00', '2850.00'], $pair->pluck('balance_after')->all());

        // the settlement is recorded as a transfer to the bank with M-Pesa's code, and matches; the charge is then recorded
        $bank = $this->moneyAccount('S34 NBC current', 'bank', '0111000222333');
        $settlement = $this->asUser('assistant', fn () => DatabaseFunction::value('request_money_transfer', ['internal', $till, $bank, 15000, 'BK21AAAAAA1']));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_money_transfer', [$settlement]));

        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $till)
            ->call('matchAgain')->assertHasNoErrors()->assertSee('1 more line was matched.')
            ->call('charge', $pair[1]->id)->assertHasNoErrors()->assertSee('The charge is recorded')
            ->assertSee('Every line is matched or set aside.'));

        $summary = $this->asUser('treasurer', fn () => json_decode(DatabaseFunction::value('statement_reconciliation', [$till])));
        $this->assertEquals([2850, 2850, 0, 0], [$summary->statement_balance, $summary->book_balance, $summary->difference, $summary->unexplained]);
    }

    public function test_a_statement_of_any_other_bank_is_read_by_the_columns_the_user_chose(): void
    {
        $rows = $this->otherBankRows([
            ['2026-11-01', 'CASH DEP MHAZINI', '000123', 100000.00],
            ['2026-11-02', 'INWARD TRF MTOAJI WA MFANO', 'FT26306001', 50000.00],
            ['2026-11-03', 'ATM FEE', '', -1500.00],
        ]);
        $path = $this->csv($rows);

        // Ghala does not know it by itself, and guesses where the headings are and which is which
        $unknown = StatementReader::read($path);
        $this->assertTrue($unknown->needsColumns);
        $this->assertStringContainsString('Say which column is which', $unknown->problem);

        $read = StatementReader::rows($path);
        $this->assertSame(2, MappedStatement::guessHeadingRow($read));
        $headings = MappedStatement::headingsOf($read, 2);
        $this->assertSame(['Txn Date', 'Narrative', 'Cheque No', 'Withdrawals', 'Deposits', 'Running Bal'], $headings);
        $columns = MappedStatement::suggest($headings);
        $this->assertEquals(['date' => 'Txn Date', 'description' => 'Narrative', 'reference' => 'Cheque No', 'money_out' => 'Withdrawals', 'money_in' => 'Deposits', 'balance' => 'Running Bal'], $columns);

        // read by those columns: turned round to oldest first, commas and day-first dates understood
        $statement = StatementReader::read($path, $columns);
        $this->assertNull($statement->problem);
        $this->assertSame('mapped', $statement->format);
        $this->assertSame([100000.0, 50000.0, -1500.0], array_column($statement->lines, 'amount'));
        $this->assertSame(['2026-11-01', '2026-11-03'], [$statement->periodFrom, $statement->periodTo]);
        $this->assertSame([0.0, 148500.0], [$statement->openingBalance, $statement->closingBalance]);
        $this->assertSame(['date' => '2026-11-02', 'value_date' => null, 'description' => 'INWARD TRF MTOAJI WA MFANO', 'reference' => 'FT26306001', 'amount' => 50000.0, 'balance' => 150000.0], $statement->lines[1]);

        // money in and money out the wrong way round: the balances do not follow
        $swapped = StatementReader::read($path, ['money_in' => 'Withdrawals', 'money_out' => 'Deposits'] + $columns);
        $this->assertStringContainsString('Check the columns chosen', $swapped->problem);

        // not enough chosen, or a heading the file does not have
        $this->assertStringContainsString('holds the date', StatementReader::read($path, ['money_in' => 'Deposits', 'money_out' => 'Withdrawals'])->problem);
        $this->assertStringContainsString('the one column that holds the amount', StatementReader::read($path, ['date' => 'Txn Date', 'money_in' => 'Deposits'])->problem);
        $this->assertStringContainsString('does not have the headings', StatementReader::read($path, ['date' => 'Posting Day', 'amount' => 'Deposits'])->problem);

        // one amount column with Dr or Cr beside it, and no balance
        $single = StatementReader::read($this->xlsx([
            ['Posted', 'What', 'Number', 'Value', 'Side'],
            ['01-Nov-2026', 'CASH DEP', 'A1', 100000, 'CR'],
            ['02-Nov-2026', 'CHEQUE PAID', 'A2', 30000, 'DR'],
            ['03-Nov-2026', 'REVERSAL', 'A3', '(2,500.00)', ''],
        ]), ['date' => 'Posted', 'description' => 'What', 'reference' => 'Number', 'amount' => 'Value', 'dr_cr' => 'Side']);
        $this->assertNull($single->problem);
        $this->assertSame([100000.0, -30000.0, -2500.0], array_column($single->lines, 'amount'));
        $this->assertNull($single->closingBalance);
    }

    public function test_the_user_maps_the_columns_once_and_the_church_keeps_them_for_the_account(): void
    {
        $bank = $this->moneyAccount('S35 Other bank', 'bank', '0333000444555');
        $today = $this->today();
        $gift = $this->paidIn($bank, 50000, 'FT26306001');

        $first = $this->csv($this->otherBankRows([
            [$today, 'CASH DEP MHAZINI', '000123', 100000.00],
            [$today, 'INWARD TRF MTOAJI WA MFANO', 'FT26306001', 50000.00],
            [$today, 'ATM FEE', '', -1500.00],
        ]));

        // the headings are found and guessed; the user sees how the first lines read, and loads
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->set('file', $this->upload($first, 'benki ya mfano.csv'))
            ->assertSee('Which column is which?')->assertSet('headingRow', '3')
            ->assertSet('columns.date', 'Txn Date')->assertSet('columns.money_in', 'Deposits')->assertSet('columns.balance', 'Running Bal')
            ->assertHasNoErrors()->assertSee('The first lines, as Ghala reads them')->assertSee('closes with 148,500.00')
            // a wrong choice is caught by the balances, and nothing can be loaded until it is put right
            ->set('columns.money_in', 'Withdrawals')->assertHasErrors('file')->assertSee('The same column is chosen twice')
            ->set('columns.money_out', 'Deposits')->assertHasErrors('file')->assertSee('Check the columns chosen')->assertDontSee('Load into')
            ->set('columns.money_in', 'Deposits')->set('columns.money_out', 'Withdrawals')->assertHasNoErrors()
            ->call('load')->assertHasNoErrors()->assertSee('New lines loaded: 3. Matched at once: 1.'));

        $this->assertSame($gift, $this->line($bank, 'FT26306001')->matched_entry_id);
        $this->assertSame('mapped', $this->owner()->table('statement_imports')->where('money_account_id', $bank)->value('format'));
        $kept = $this->owner()->table('statement_layouts')->where('money_account_id', $bank)->first();
        $this->assertEquals(['date' => 'Txn Date', 'description' => 'Narrative', 'reference' => 'Cheque No', 'money_out' => 'Withdrawals', 'money_in' => 'Deposits', 'balance' => 'Running Bal'], json_decode($kept->columns, true));
        $this->assertSame($this->userId('treasurer'), $kept->saved_by);

        // the next statement of the account is read by the columns kept, without asking for the row
        $second = $this->csv($this->otherBankRows([
            [$today, 'ATM FEE', '', -1500.00],
            [$today, 'INWARD TRF MTOAJI MWINGINE', 'FT26306002', 20000.00],
        ], 150000));
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->set('file', $this->upload($second, 'benki ya mfano 2.csv'))
            ->assertHasNoErrors()->assertSet('headingRow', '')->assertSet('columns.reference', 'Cheque No')->assertSee('closes with 168,500.00')
            ->call('load')->assertHasNoErrors()->assertSee('New lines loaded: 1. Matched at once: 0.')->assertSee('Loaded before and left as they are: 1.'));

        // headings Ghala cannot guess: the user chooses each one
        $odd = $this->xlsx([['Siku', 'Habari', 'Hati', 'Thamani'], [$today, 'MALIPO YA MFANO', 'H-1', -700], [$today, 'ZAWADI YA MFANO', 'H-2', 900]]);
        $this->onScreen('treasurer', fn () => Livewire::test(Banking\Reconciliation::class)
            ->set('account', $bank)
            ->set('file', $this->upload($odd, 'nyingine.xlsx'))
            ->assertSee('Which column is which?')->assertHasErrors('file')->assertSee('Choose the column that holds the date.')
            ->set('columns.date', 'Siku')->assertSee('or the one column that holds the amount')
            ->set('columns.amount', 'Thamani')->set('columns.reference', 'Hati')->assertHasNoErrors()->assertSee('Money in')->assertSee('900.00')
            ->call('removeFile')
            ->call('forgetColumns')->assertHasNoErrors()->assertSee('The next statement asks again.'));
        $this->assertSame(0, $this->owner()->table('statement_layouts')->where('money_account_id', $bank)->count());

        // the database keeps a choice only from those who may reconcile, and only a whole one
        foreach ([['teller1', ['date' => 'Txn Date', 'amount' => 'Amount'], 'bank.reconcile'], ['treasurer', ['amount' => 'Amount'], 'which column holds the date'],
            ['treasurer', ['date' => 'D', 'money_in' => 'In'], 'money in and the money out'], ['treasurer', ['date' => 'D', 'amount' => 'A', 'colour' => 'C'], 'no column called colour']] as [$user, $columns, $says]) {
            try {
                $this->asUser($user, fn () => DatabaseFunction::call('save_statement_layout', [$bank, json_encode($columns)]));
                $this->fail("{$user} was not refused: {$says}");
            } catch (DatabaseRefusal $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
    }

    public function test_reconciling_is_a_privilege_the_administrator_can_give_to_another_role_and_another_mobile_money_providers_statement_is_mapped_the_same_way(): void
    {
        $wallet = $this->moneyAccount('S35 Other wallet', 'mobile_money', '880077');
        $today = $this->today();
        $gift = $this->paidIn($wallet, 12000, 'MP261211.0915.A00001', 'mobile_money', 'BUDGET');
        $role = $this->owner()->table('roles')->where('church_id', Demo::CHURCH_A)->where('name', 'Assistant Treasurer')->value('id');

        // another operator's statement: its own headings, one amount column with the kind of movement beside it
        $file = $this->xlsx([
            ['MFANO MONEY', '', '', '', '', ''],
            ['Transaction ID', 'Transaction Date', 'Type', 'Counterparty', 'Amount', 'Balance After'],
            ['MP261211.0915.A00001', $today.' 09:15:22', 'Credit', '255680000001 MTOAJI WA MFANO', 12000, 12000],
            ['MP261211.1002.A00002', $today.' 10:02:41', 'Debit', 'Service fee', 120, 11880],
            ['MP261211.1140.A00003', $today.' 11:40:05', 'Credit', '255680000002 MTOAJI WA PILI', 5000, 16880],
        ]);

        $this->signedIn('assistant')->get('/reconciliation')->assertForbidden();

        try {
            // the Administrator ticks "reconcile" for the Assistant Treasurer under Users and roles
            $this->onScreen('admin', fn () => Livewire::test(Users\Roles::class)
                ->call('choose', $role)
                ->set('codes', [...$this->owner()->table('role_permissions')->where('role_id', $role)->pluck('permission_code')->all(), 'bank.reconcile'])
                ->call('save')->assertHasNoErrors());

            $this->signedIn('assistant')->get('/reconciliation')->assertOk()->assertSee('The statement file');

            // on a mobile money account the columns are chosen the same way as for a bank
            $this->onScreen('assistant', fn () => Livewire::test(Banking\Reconciliation::class)
                ->set('account', $wallet)
                ->set('file', $this->upload($file, 'mfano money.xlsx'))
                ->assertSee('Which column is which?')->assertSet('headingRow', '2')
                ->assertSet('columns.date', 'Transaction Date')->assertSet('columns.reference', 'Transaction ID')
                ->assertSet('columns.amount', 'Amount')->assertSet('columns.dr_cr', 'Type')
                ->set('columns.balance', 'Balance After')->set('columns.description', 'Counterparty')
                ->assertHasNoErrors()->assertSee('3 lines')->assertSee('closes with 16,880.00')
                ->call('load')->assertHasNoErrors()->assertSee('New lines loaded: 3. Matched at once: 1.')
                // the Assistant Treasurer may not post to the ledger, so is not offered the charge
                ->assertDontSee('Record as a charge'));

            // ... and the database refuses it; setting a line aside is theirs to do
            $this->onScreen('assistant', fn () => Livewire::test(Banking\Reconciliation::class)
                ->set('account', $wallet)
                ->call('charge', $this->line($wallet, 'MP261211.1002.A00002')->id)->assertHasErrors('database')->assertSee('ledger.post')
                ->call('form', 'aside', $this->line($wallet, 'MP261211.1140.A00003')->id)->set('reason', 'Asked the giver whose it is')
                ->call('setAside', $this->line($wallet, 'MP261211.1140.A00003')->id)->assertHasNoErrors());

            $this->assertSame($gift, $this->line($wallet, 'MP261211.0915.A00001')->matched_entry_id);
            $this->assertSame('-120.00', $this->line($wallet, 'MP261211.1002.A00002')->amount);
            $this->assertSame($this->userId('assistant'), $this->owner()->table('statement_imports')->where('money_account_id', $wallet)->value('loaded_by'));
            $this->assertSame('Transaction ID', json_decode($this->owner()->table('statement_layouts')->where('money_account_id', $wallet)->value('columns'))->reference);
        } finally {
            $this->owner()->table('role_permissions')->where('role_id', $role)->where('permission_code', 'bank.reconcile')->delete();
        }

        $this->signedIn('assistant')->get('/reconciliation')->assertForbidden();
    }
}
