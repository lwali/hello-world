<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Payroll;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 8: payroll and church workers' allowances (part 46). The workers and
 * their pay, the month's pay run prepared by one person and approved by
 * another, and its amounts paid through the church's own expense requests and
 * payment vouchers.
 */
class Phase8PayrollTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private function month(): string
    {
        return Carbon::parse($this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]))->startOfMonth()->toDateString();
    }

    private function fund(string $code): string
    {
        return $this->owner()->table('funds')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
    }

    private function item(string $name): string
    {
        return $this->owner()->table('payroll_items')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
    }

    private function payee(string $name): string
    {
        $id = $this->owner()->table('payees')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
        if ($id === null) {
            $id = (string) Str::uuid();
            $this->asUser('treasurer', fn () => DB::connection('staff')->table('payees')->insert([
                'id' => $id, 'church_id' => Demo::CHURCH_A, 'name' => $name, 'kind' => 'organization',
            ]));
        }

        return $id;
    }

    /** A worker with the items they get every month: [item name => own amount or percentage, or null for the usual one]. */
    private function worker(string $name, float $basic, array $items = [], array $more = []): string
    {
        $id = (string) Str::uuid();
        $this->asUser('treasurer', function () use ($id, $name, $basic, $items, $more) {
            $db = DB::connection('staff');
            $db->table('payroll_workers')->insert($more + [
                'id' => $id, 'church_id' => Demo::CHURCH_A, 'name' => $name, 'basic_pay' => $basic, 'fund_id' => $this->fund('LOCAL'),
                'start_date' => '2026-01-01',
            ]);
            foreach ($items as $item => $value) {
                $db->table('payroll_worker_items')->insert(['church_id' => Demo::CHURCH_A, 'worker_id' => $id, 'item_id' => $this->item($item), 'value' => $value]);
            }
        });

        return $id;
    }

    /** The demo church starts each test with no worker at work and no run in the month (an approved one of an earlier test is moved to a month long ago). */
    private function clear(): void
    {
        $this->owner()->table('payroll_workers')->where('church_id', Demo::CHURCH_A)->update(['is_active' => false]);
        $this->owner()->table('payroll_runs')->where('church_id', Demo::CHURCH_A)->whereIn('status', ['draft', 'submitted'])->update(['status' => 'cancelled']);
        $this->owner()->statement(
            "update payroll_runs set period_month = ((select least(min(period_month), date '2010-01-01') from payroll_runs where church_id = ?) - interval '1 month')::date
              where church_id = ? and status = 'approved' and period_month >= date '2020-01-01'",
            [Demo::CHURCH_A, Demo::CHURCH_A]
        );
    }

    private function refused(string $user, string $function, array $arguments, string $because, string $church = Demo::CHURCH_A): void
    {
        try {
            $this->asUser($user, fn () => DatabaseFunction::call($function, $arguments), $church);
            $this->fail("{$user} was allowed {$function}");
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString($because, $e->getMessage());
        }
    }

    private function sheet(string $user, string $run): array
    {
        return json_decode((string) $this->asUser($user, fn () => DB::connection('staff')->scalar('select payroll_run_sheet(?)', [$run])), true);
    }

    public function test_a_months_pay_is_worked_out_approved_by_someone_else_and_paid_by_voucher(): void
    {
        $this->clear();
        $pension = $this->payee('Pension fund '.Str::random(4));
        $tax = $this->payee('Tax office '.Str::random(4));
        $this->asUser('treasurer', function () use ($pension, $tax) {
            $db = DB::connection('staff');
            $db->table('payroll_items')->whereIn('name', ['Pension fund, worker\'s share', 'Pension fund, church\'s share'])->update(['payee_id' => $pension]);
            $db->table('payroll_items')->where('name', 'PAYE (income tax)')->update(['payee_id' => $tax]);
        });

        // a guard on 300,000 with transport and the pension fund; a Bible worker on an allowance of 100,000
        $guard = $this->worker('Juma Mlinzi', 300000, [
            'Transport allowance' => 50000, 'Pension fund, worker\'s share' => null, 'Pension fund, church\'s share' => null,
        ], ['job_title' => 'Guard']);
        $helper = $this->worker('Rehema Msaidizi', 100000, [], ['kind' => 'allowance', 'job_title' => 'Bible worker']);

        $pay = json_decode((string) $this->asUser('assistant', fn () => DB::connection('staff')->scalar('select payroll_worker_pay(?)', [$guard])), true);
        $this->assertEquals([300000, 50000, 350000, 35000, 35000, 315000], [$pay['basic'], $pay['allowances'], $pay['gross'], $pay['deductions'], $pay['employer'], $pay['net']]);

        // the Assistant Treasurer prepares the month; a second run for the month is refused
        $run = $this->asUser('assistant', fn () => DatabaseFunction::value('prepare_payroll_run', [$this->month()]));
        $this->refused('treasurer', 'prepare_payroll_run', [$this->month()], 'a month has one');
        $sheet = $this->sheet('assistant', $run);
        $this->assertSame('draft', $sheet['run']['status']);
        $this->assertSame(2, $sheet['run']['workers']);
        $this->assertEquals(415000, $sheet['run']['net']);
        $lines = collect($sheet['lines'])->keyBy('worker_id');

        // this month the guard has PAYE of 9,000 typed in; more deductions than pay is refused
        $items = collect($lines[$guard]['items'])->map(fn ($amount, $id) => ['item_id' => $id, 'amount' => $amount])->values()->all();
        $this->refused('assistant', 'set_payroll_line', [$lines[$guard]['line_id'], 300000, json_encode([['item_id' => $this->item('PAYE (income tax)'), 'amount' => 400000]])], 'are more than the pay');
        $this->asUser('assistant', fn () => DatabaseFunction::call('set_payroll_line', [
            $lines[$guard]['line_id'], 300000, json_encode([...$items, ['item_id' => $this->item('PAYE (income tax)'), 'amount' => 9000]]), 'PAYE as worked out by the Treasurer',
        ]));
        $line = collect($this->sheet('assistant', $run)['lines'])->keyBy('worker_id')[$guard];
        $this->assertEquals([350000, 44000, 35000, 306000], [$line['gross'], $line['deductions'], $line['employer'], $line['net']]);

        // the run's tables are written by the steps only
        try {
            $this->asUser('assistant', fn () => DB::connection('staff')->table('payroll_run_lines')->where('id', $line['line_id'])->update(['net' => 1]));
            $this->fail('A pay line was changed by hand');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('A pay run is changed by its steps', $e->getMessage());
        }

        // sent for approval: not approved by who prepared or sent it, nor by someone without the permission
        $this->refused('pastor', 'approve_payroll_run', [$run], 'not waiting for approval');
        $this->asUser('assistant', fn () => DatabaseFunction::call('submit_payroll_run', [$run]));
        $this->refused('assistant', 'approve_payroll_run', [$run], 'payroll.approve');
        $this->refused('assistant', 'set_payroll_line', [$line['line_id'], 1, '[]'], 'waiting for approval');
        $this->refused('pastor', 'return_payroll_run', [$run], 'Say why');

        // sent back with a reason, sent again by the Treasurer, who then cannot approve it
        $this->asUser('pastor', fn () => DatabaseFunction::call('return_payroll_run', [$run, 'Check the transport allowance']));
        $this->assertSame('Check the transport allowance', $this->sheet('assistant', $run)['run']['decision_note']);
        $this->asUser('treasurer', fn () => DatabaseFunction::call('submit_payroll_run', [$run]));
        $this->refused('treasurer', 'approve_payroll_run', [$run], 'someone other than the person who prepared or sent it');

        $ledger = $this->owner()->table('journal_lines')->count();
        $made = $this->asUser('pastor', fn () => DatabaseFunction::value('approve_payroll_run', [$run]));
        $this->assertSame(3, $made);
        $this->assertSame($ledger, $this->owner()->table('journal_lines')->count(), 'approving a pay run posts nothing');

        // the requests: net pay 406,000 (306,000 pay and 100,000 allowances), the pension fund 70,000, the tax office 9,000
        $sheet = $this->sheet('pastor', $run);
        $this->assertSame('approved', $sheet['run']['state']);
        $requests = collect($sheet['requests']);
        $this->assertEquals(485000, $requests->sum('total'));
        $this->assertEquals(485000, $sheet['run']['cost']);
        $net = $requests->firstWhere('payee', null);
        $this->assertEquals(406000, $net['total']);
        $this->assertStringContainsString('2 workers', $net['description']);
        $this->assertEquals(70000, $requests->firstWhere('payee', $this->owner()->table('payees')->where('id', $pension)->value('name'))['total']);
        $request = $this->owner()->table('expense_requests')->where('id', $net['request_id'])->first();
        $this->assertSame('approved', $request->status);
        $this->assertSame($this->userId('treasurer'), $request->requested_by);
        $this->assertSame($this->userId('pastor'), $request->decided_by);
        $this->assertEquals([306000, 100000], $this->owner()->table('expense_request_lines')->where('request_id', $request->id)->orderBy('line_no')->pluck('unit_amount')->map(fn ($v) => (float) $v)->all());

        // a request of a pay run is not cancelled or made by hand
        $this->refused('treasurer', 'cancel_expense_request', [$request->id, 'by hand'], 'cancel the pay run instead');
        try {
            $this->asUser('treasurer', fn () => DB::connection('staff')->table('expense_requests')->insert([
                'church_id' => Demo::CHURCH_A, 'fund_id' => $this->fund('LOCAL'), 'description' => 'By hand', 'total_amount' => 5, 'payroll_run_id' => $run,
            ]));
            $this->fail('A request of a pay run was made by hand');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('is made by approving the run', $e->getMessage());
        }

        // the net pay leaves by a voucher: prepared by one, approved by another, paid from the safe
        $this->issueReceipt('teller1', self::GRACE, 600000, 'BUDGET');
        $receipt = $this->owner()->table('receipts')->where('church_id', Demo::CHURCH_A)->orderByDesc('created_at')->first();
        $safe = $this->owner()->table('money_accounts')->where('church_id', Demo::CHURCH_A)->where('name', 'Main safe')->value('id');
        $handover = $this->asUser('teller1', function () use ($receipt, $safe) {
            DatabaseFunction::call('close_collection_batch', [$receipt->batch_id, 600000, $this->userId('teller2')]);

            return DatabaseFunction::value('request_cash_handover', [$safe]);
        });
        $this->asUser('assistant', fn () => DatabaseFunction::call('approve_money_transfer', [$handover]));

        $voucher = $this->asUser('assistant', fn () => DatabaseFunction::value('prepare_payment_voucher', [
            $safe, 'cash', json_encode([['expense_request_id' => $request->id, 'amount' => 406000]]),
        ]));
        // while a voucher is waiting, the run cannot be cancelled
        $this->refused('pastor', 'cancel_payroll_run', [$run, 'Changed our mind'], 'is being paid');
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_payment', [$voucher]));
        $this->asUser('assistant', fn () => DatabaseFunction::call('pay_payment_voucher', [$voucher]));

        $sheet = $this->sheet('treasurer', $run);
        $this->assertSame('part_paid', $sheet['run']['state']);
        $this->assertEquals(406000, $sheet['run']['paid']);
        $this->assertSame('paid', collect($sheet['requests'])->firstWhere('request_id', $request->id)['status']);
        // the pay is an expense of the fund, on the pay account
        $account = $this->owner()->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('system_tag', 'payroll')->value('id');
        $this->assertEquals(406000, $this->owner()->table('payment_lines')->where('payment_id', $voucher)->where('account_id', $account)->sum('amount'));

        // the summary of the period
        $summary = json_decode((string) $this->asUser('pastor', fn () => DB::connection('staff')->scalar('select payroll_summary(?, ?)', [$this->month(), $this->month()])), true);
        $this->assertCount(1, $summary['months']);
        $this->assertEquals(450000, $summary['months'][0]['gross']);
        $byWorker = collect($summary['workers'])->keyBy('worker_id');
        $this->assertEquals(306000, $byWorker[$guard]['net']);
        $this->assertEquals(9000, $byWorker[$guard]['items'][$this->item('PAYE (income tax)')]);
        $this->assertEquals(100000, $byWorker[$helper]['net']);

        // a worker who has been in a run is not deleted
        try {
            $this->asUser('treasurer', fn () => DB::connection('staff')->table('payroll_workers')->where('id', $guard)->delete());
            $this->fail('A paid worker was deleted');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('has been in a pay run and is not deleted', $e->getMessage());
        }
    }

    public function test_a_run_needs_payees_and_an_approved_run_is_cancelled_with_its_requests(): void
    {
        $this->clear();
        $this->owner()->table('payroll_items')->where('church_id', Demo::CHURCH_A)->update(['payee_id' => null]);
        $cleaner = $this->worker('Mama Usafi', 200000, ['Pension fund, worker\'s share' => 5, 'Advance repaid' => 20000]);

        $this->refused('pastor', 'prepare_payroll_run', [$this->month()], 'payroll.manage');
        $this->refused('treasurer', 'prepare_payroll_run', [Carbon::parse($this->month())->addMonths(3)->toDateString()], 'this month or the next');
        $run = $this->asUser('treasurer', fn () => DatabaseFunction::value('prepare_payroll_run', [$this->month()]));
        $line = $this->sheet('treasurer', $run)['lines'][0];
        // 5% of 200,000 for the pension fund and 20,000 of an advance repaid, which the church keeps
        $this->assertEquals([30000, 170000], [$line['deductions'], $line['net']]);

        // the pension fund's share has nobody to be paid to yet
        $this->refused('treasurer', 'submit_payroll_run', [$run], 'Say who is paid');
        $pension = $this->payee('Pension fund '.Str::random(4));
        $this->asUser('treasurer', fn () => DB::connection('staff')->table('payroll_items')->where('name', 'Pension fund, worker\'s share')->update(['payee_id' => $pension]));
        $this->assertSame(1, $this->asUser('treasurer', fn () => DatabaseFunction::value('refresh_payroll_run', [$run])));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('submit_payroll_run', [$run]));
        $this->assertSame(2, $this->asUser('pastor', fn () => DatabaseFunction::value('approve_payroll_run', [$run, 'Agreed by the board'])));

        // net pay 170,000 and 10,000 for the pension fund; the advance repaid makes no request
        $requests = collect($this->sheet('pastor', $run)['requests']);
        $this->assertEquals([10000, 170000], $requests->pluck('total')->map(fn ($v) => (float) $v)->sort()->values()->all());

        // cancelled by an approver with a reason; the requests go with it and the month is free again
        $this->refused('assistant', 'cancel_payroll_run', [$run, 'Not mine to cancel'], 'payroll.approve');
        $this->refused('pastor', 'cancel_payroll_run', [$run], 'Say why');
        $this->asUser('pastor', fn () => DatabaseFunction::call('cancel_payroll_run', [$run, 'Wrong month']));
        $this->assertSame(['cancelled'], $this->owner()->table('expense_requests')->where('payroll_run_id', $run)->distinct()->pluck('status')->all());
        $again = $this->asUser('assistant', fn () => DatabaseFunction::value('prepare_payroll_run', [$this->month()]));
        $this->assertNotSame($run, $again);

        // a worker is added to and left out of a draft
        $late = $this->worker('Late Joiner', 50000, [], ['start_date' => Carbon::parse($this->month())->addMonths(2)->toDateString()]);
        $this->assertCount(1, $this->sheet('assistant', $again)['lines']);
        $added = $this->asUser('assistant', fn () => DatabaseFunction::value('add_payroll_line', [$again, $late]));
        $this->refused('assistant', 'add_payroll_line', [$again, $late], 'already in this pay run');
        $this->assertEquals(220000, $this->sheet('assistant', $again)['run']['net']);
        $this->asUser('assistant', fn () => DatabaseFunction::call('remove_payroll_line', [$added]));
        $this->asUser('assistant', fn () => DatabaseFunction::call('cancel_payroll_run', [$again]));
        $this->assertSame('cancelled', $this->owner()->table('payroll_runs')->where('id', $again)->value('status'));

        // a worker is not paid from conference money
        try {
            $this->worker('Paid from tithe', 1000, [], ['fund_id' => $this->fund('TITHE')]);
            $this->fail('A worker was set to be paid from tithe');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('holds conference money', $e->getMessage());
        }
        $this->assertNotNull($cleaner);
    }

    public function test_workers_with_no_statutory_deductions_make_one_request_for_their_pay(): void
    {
        $this->clear();
        // most churches' workers earn too little for PAYE or a pension fund: nothing is ticked, nothing is deducted
        $this->worker('Plain Guard', 150000);
        $this->worker('Plain Cleaner', 90000, ['Transport allowance' => 10000]);

        $run = $this->asUser('assistant', fn () => DatabaseFunction::value('prepare_payroll_run', [$this->month()]));
        $this->asUser('assistant', fn () => DatabaseFunction::call('submit_payroll_run', [$run]));
        $this->assertSame(1, $this->asUser('pastor', fn () => DatabaseFunction::value('approve_payroll_run', [$run])));

        $sheet = $this->sheet('pastor', $run);
        $this->assertEquals([250000, 0, 0, 250000, 250000], [$sheet['run']['gross'], $sheet['run']['deductions'], $sheet['run']['employer'], $sheet['run']['net'], $sheet['run']['cost']]);
        $this->assertCount(1, $sheet['requests']);
        $this->assertNull($sheet['requests'][0]['payee']);
        $this->assertEquals(250000, $sheet['requests'][0]['total']);
    }

    public function test_pay_is_private(): void
    {
        $this->clear();
        $worker = $this->worker('Private Pay', 123456);
        $run = $this->asUser('treasurer', fn () => DatabaseFunction::value('prepare_payroll_run', [$this->month()]));

        // the Administrator, the Clerk and a teller read no worker, no run and no pay
        foreach (['admin', 'clerk', 'teller1'] as $user) {
            foreach (['payroll_workers', 'payroll_runs', 'payroll_run_lines', 'payroll_items', 'v_payroll_workers', 'v_payroll_runs'] as $table) {
                $this->assertSame(0, (int) $this->asUser($user, fn () => DB::connection('staff')->table($table)->count()), "{$user} reads {$table}");
            }
            $this->refused($user, 'payroll_run_sheet', [$run], 'You do not have permission to see the payroll');
            $this->refused($user, 'payroll_worker_pay', [$worker], 'You do not have permission to see the payroll');
            $this->refused($user, 'payroll_summary', [$this->month(), $this->month()], 'You do not have permission to see the payroll');
            try {
                $this->asUser($user, fn () => DB::connection('staff')->table('payroll_workers')->insert([
                    'church_id' => Demo::CHURCH_A, 'name' => 'By '.$user, 'fund_id' => $this->fund('LOCAL'),
                ]));
                $this->fail("{$user} added a worker");
            } catch (\Throwable $e) {
                $this->assertStringContainsString('add or change a worker on the payroll', $e->getMessage());
            }
        }

        // the Pastor reads but does not keep; another church sees nothing
        $this->assertGreaterThan(0, (int) $this->asUser('pastor', fn () => DB::connection('staff')->table('payroll_workers')->count()));
        try {
            $this->asUser('pastor', fn () => DB::connection('staff')->table('payroll_workers')->where('id', $worker)->update(['basic_pay' => 1]));
            $this->fail('The Pastor changed a worker');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('add or change a worker on the payroll', $e->getMessage());
        }
        $this->assertSame(0, (int) $this->asUser('admin-b', fn () => DB::connection('staff')->table('payroll_workers')->count(), Demo::CHURCH_B));
        $this->refused('pastor', 'payroll_run_sheet', [$run], 'Pay run not found', Demo::CHURCH_B);
    }

    /** The cells of every sheet of a downloaded workbook, as text. */
    private function workbook(string $path): string
    {
        $reader = new Reader;
        $reader->open($path);
        $text = '';
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $text .= implode(' | ', array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (string) $v, $row->toArray()))."\n";
            }
        }
        $reader->close();

        return $text;
    }

    public function test_the_payroll_on_the_screens_from_a_worker_to_the_payslip(): void
    {
        $this->clear();
        $name = 'Screen Worker '.Str::random(5);
        $item = 'Risk allowance '.Str::random(4);
        $pension = $this->payee('Pension fund '.Str::random(4));
        $this->owner()->table('payroll_items')->where('church_id', Demo::CHURCH_A)->whereIn('name', ['Pension fund, worker\'s share', 'Pension fund, church\'s share'])->update(['payee_id' => $pension]);

        // who opens the payroll: those who keep, approve or read it; not the Administrator, the Clerk or a teller
        foreach (['treasurer', 'assistant', 'pastor'] as $user) {
            $this->signedIn($user)->get('/')->assertSee('Payroll');
            $this->signedIn($user)->get('/payroll')->assertOk()->assertSee('Payroll');
            $this->signedIn($user)->get('/payroll/workers')->assertOk()->assertSee('Workers and pay items');
            $this->signedIn($user)->get('/payroll/summary')->assertOk()->assertSee('Payroll summary');
        }
        $this->signedIn('pastor')->get('/payroll/workers')->assertDontSee('Add a worker');
        foreach (['admin', 'clerk', 'teller1'] as $user) {
            $this->signedIn($user)->get('/')->assertDontSee('Payroll');
            foreach (['/payroll', '/payroll/workers', '/payroll/summary', '/payroll/summary/download/xlsx?from=2026-01-01&to=2026-12-01'] as $page) {
                $this->signedIn($user)->get($page)->assertForbidden();
            }
        }

        // the Treasurer adds a pay item and a worker who gets it and the pension fund
        $this->onScreen('treasurer', fn () => Livewire::test(Payroll\Workers::class)
            ->call('openItem', 'new')->call('saveItem')->assertHasErrors('itemName')
            ->set('itemName', $item)->set('itemKind', 'allowance')->set('itemCalc', 'percent_gross')
            ->call('saveItem')->assertHasErrors('itemCalc')
            ->set('itemCalc', 'percent_basic')->set('itemRate', '10')->call('saveItem')->assertHasNoErrors()->assertSee($item));
        $itemId = $this->item($item);

        $this->onScreen('treasurer', fn () => Livewire::test(Payroll\Workers::class)
            ->call('openWorker', 'new')->call('saveWorker')->assertHasErrors(['name', 'basicPay'])
            ->set('name', $name)->set('jobTitle', 'Secretary')->set('basicPay', '400,000')->set('payMethod', 'mobile_money')->set('payAccount', '0712 000 111')
            ->set("gets.{$itemId}.on", true)
            ->set('gets.'.$this->item('Pension fund, worker\'s share').'.on', true)
            ->set('gets.'.$this->item('Pension fund, church\'s share').'.on', true)
            ->call('saveWorker')->assertHasNoErrors()->assertSee('The worker was saved.')
            // 400,000 and 10% risk allowance is 440,000 gross; 10% to the pension fund leaves 396,000
            ->assertSee($name)->assertSee('44,000.00')->assertSee('396,000.00'));
        $worker = $this->owner()->table('payroll_workers')->where('name', $name)->first();
        $this->assertSame($this->userId('treasurer'), $worker->created_by);

        // the Pastor may not keep workers: the screen refuses, and so would the database
        $this->onScreen('pastor', fn () => Livewire::test(Payroll\Workers::class)->call('openWorker', $worker->id)->assertForbidden());

        // the Assistant prepares this month's run on the screen and is taken to it
        $this->onScreen('assistant', fn () => Livewire::test(Payroll\Index::class)
            ->assertSee('Prepare the pay run')->set('month', $this->month())->call('prepare')->assertHasNoErrors()->assertRedirect());
        $run = $this->owner()->table('payroll_runs')->where('church_id', Demo::CHURCH_A)->where('period_month', $this->month())->where('status', 'draft')->first();
        $this->assertNotNull($run);
        $line = $this->owner()->table('payroll_run_lines')->where('run_id', $run->id)->first();

        // this month's PAYE is typed on the line; then the run is sent
        $paye = $this->item('PAYE (income tax)');
        $this->owner()->table('payroll_items')->where('id', $paye)->update(['payee_id' => $pension]);
        $this->onScreen('assistant', fn () => Livewire::test(Payroll\Run::class, ['run' => $run->id])
            ->assertSee($name)->assertSee('Draft')->assertSee('Send for approval')->assertDontSee('Payslip')
            ->call('openLine', $line->id)->assertSet('basic', '400000')->assertSet("amounts.{$itemId}", '40000')
            ->set("amounts.{$paye}", '12,000')->set('lineNote', 'PAYE from the tax table')
            ->call('saveLine')->assertHasNoErrors()->assertSee('The line was saved.')->assertSee('384,000.00')
            ->call('send')->assertHasNoErrors()->assertSee('Waiting for approval')->assertSee('Take it back to change it')->assertDontSee('Approve the pay run'));

        // the Treasurer prepared nothing here, so may approve; the Pastor sends it back first
        $this->onScreen('pastor', fn () => Livewire::test(Payroll\Run::class, ['run' => $run->id])
            ->call('show', 'back')->call('sendBack')->assertHasErrors('database')
            ->set('reason', 'Add the pay date')->call('sendBack')->assertHasNoErrors()->assertSee('Add the pay date'));
        $this->onScreen('assistant', fn () => Livewire::test(Payroll\Run::class, ['run' => $run->id])
            ->assertSee('Sent back:')->set('payDate', Carbon::parse($this->month())->endOfMonth()->toDateString())->call('send')->assertHasNoErrors());
        $this->onScreen('assistant', fn () => Livewire::test(Payroll\Run::class, ['run' => $run->id])
            ->call('approve')->assertHasErrors('database'));
        $this->onScreen('pastor', fn () => Livewire::test(Payroll\Run::class, ['run' => $run->id])
            ->call('show', 'approve')->set('reason', 'Board vote 12')->call('approve')->assertHasNoErrors()
            ->assertSee('The pay run was approved.')->assertSee('Approved, to be paid')->assertSee('Paying it')->assertSee('Payslip')->assertSee('Net pay, '));
        $this->assertSame('approved', $this->owner()->table('payroll_runs')->where('id', $run->id)->value('status'));

        // the papers: the pay sheet as Excel and PDF, the payslip, the summary
        $this->signedIn('pastor')->get('/payroll')->assertSee($run->run_number)->assertSee('Approved, to be paid');
        $text = $this->workbook($this->signedIn('assistant')->get("/payroll/runs/{$run->id}/download/xlsx")->assertOk()->baseResponse->getFile()->getPathname());
        foreach (['Pay sheet', $name, 'Secretary', $item, 'PAYE (income tax)', 'Where the money goes', 'Cost to the church', 'Signature'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        foreach (["/payroll/runs/{$run->id}/download/pdf", "/payroll/runs/{$run->id}/payslip/{$line->id}", '/payroll/summary/download/pdf?from='.$this->month().'&to='.$this->month()] as $file) {
            $pdf = $this->signedIn('pastor')->get($file)->assertOk();
            $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
        }
        $this->signedIn('treasurer')->get('/payroll/summary?from='.$this->month().'&to='.$this->month())->assertOk()
            ->assertSee($name)->assertSee('By pay item')->assertSee('12,000.00');
        $this->signedIn('admin')->get("/payroll/runs/{$run->id}")->assertForbidden();
        $this->signedIn('admin')->get("/payroll/runs/{$run->id}/payslip/{$line->id}")->assertForbidden();
        $this->signedIn('pastor', Demo::CHURCH_B)->get("/payroll/runs/{$run->id}")->assertNotFound();

        // cancelled by the Pastor with a reason, while nothing is paid
        $this->onScreen('pastor', fn () => Livewire::test(Payroll\Run::class, ['run' => $run->id])
            ->call('show', 'cancel')->call('cancel')->assertHasErrors('database')
            ->set('reason', 'Prepared for the wrong month')->call('cancel')->assertHasNoErrors()->assertSee('Cancelled'));
    }
}
