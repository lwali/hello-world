<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Budgets;
use App\Livewire\People;
use App\Livewire\Reports;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 6: the reports and the budgets. Reports 1 to 9 on the screen and as
 * Excel and PDF, the member statement, and a budget entered, approved by
 * someone else, replaced by a new version and compared with what was really
 * earned. Every figure is the database's (parts 31 and 36); these tests drive
 * the screens and the downloads and compare them with the ledger.
 *
 * Posted money cannot be deleted, so the tests work from what they find.
 */
class Phase6ReportsBudgetsTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    /** A period that holds today's receipts whatever day the test runs: they are reported on the coming Sabbath. */
    private function period(): array
    {
        return [date('Y-m-d', strtotime('-20 days')), date('Y-m-d', strtotime('+8 days'))];
    }

    private function report(string $user, string $call, array $arguments): array
    {
        return json_decode((string) $this->asUser($user, fn () => DB::connection('staff')->scalar("select {$call}", $arguments)), true);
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

    /** The cells of every sheet of a downloaded workbook, as text. */
    private function workbook(string $path): string
    {
        $reader = new Reader;
        $reader->open($path);
        $text = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $text[] = '['.$sheet->getName().']';
            foreach ($sheet->getRowIterator() as $row) {
                $text[] = implode(' | ', array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (string) $v, $row->toArray()));
            }
        }
        $reader->close();

        return implode("\n", $text);
    }

    public function test_the_collection_reports_add_up_with_the_ledger_and_open_only_for_those_who_may_see_them(): void
    {
        [$from, $to] = $this->period();
        $this->issueReceipt('teller1', self::GRACE, 40000, 'TITHE');
        $this->issueReceipt('teller1', self::GRACE, 15000, 'BUILDING');

        // the summary per giving, the summary per way of paying and the Treasurer report are the same money
        $summary = $this->report('treasurer', 'collection_summary(?, ?)', [$from, $to]);
        $cash = $this->report('treasurer', 'cash_collection_summary(?, ?)', [$from, $to]);
        $treasurer = $this->report('treasurer', 'treasurer_report(?, ?)', [$from, $to]);
        $collected = array_sum(array_column($summary['categories'], 'total'));
        $this->assertGreaterThanOrEqual(55000, $collected);
        $this->assertEqualsWithDelta($collected, (float) $cash['total'], 0.001);
        $this->assertEqualsWithDelta($collected, array_sum(array_column($treasurer['funds'], 'collected')), 0.001);
        $this->assertEqualsWithDelta($collected, (float) $this->owner()->table('v_sabbath_reports')->where('church_id', Demo::CHURCH_A)
            ->whereBetween('report_date', [$from, $to])->sum('net_total'), 0.001);

        // one line per receipt, and one per receipt line
        $receipts = $this->asUser('treasurer', fn () => DB::connection('staff')->select('select * from collection_receipts(?, ?)', [$from, $to]));
        $lines = $this->asUser('treasurer', fn () => DB::connection('staff')->select('select * from collection_lines(?, ?)', [$from, $to]));
        $this->assertGreaterThanOrEqual(2, count($receipts));
        $this->assertEqualsWithDelta(array_sum(array_column($receipts, 'total_amount')), array_sum(array_column($lines, 'amount')), 0.001);
        $this->assertContains('Grace Mushi', array_column($receipts, 'giver'));

        // who may see what: the database says it, and the screens follow
        $this->refused('clerk', 'collection_summary', [$from, $to], 'You do not have permission to see the collection reports');
        $this->refused('teller1', 'collection_receipts', [$from, $to], 'You do not have permission to see the collection reports');
        $this->refused('treasurer', 'collection_summary', [$to, $from], 'Give the period of the report');
        $this->refused('treasurer', 'collection_summary', ['2025-01-01', $to], 'A report covers a year at most');

        $this->signedIn('clerk')->get('/reports')->assertForbidden();
        $this->signedIn('teller1')->get('/reports')->assertOk()->assertSee('Print receipts')->assertDontSee('Collection summary');
        $this->signedIn('teller1')->get('/reports/collection-summary')->assertForbidden();
        $this->signedIn('teller1')->get("/reports/daily-collection/download/pdf?from={$from}&to={$to}")->assertForbidden();
        $this->signedIn('treasurer')->get('/reports/no-such-report')->assertNotFound();
        $this->signedIn('treasurer')->get('/reports')->assertOk()
            ->assertSeeInOrder(['Collection summary', 'Cash collection summary', 'Daily collection', 'Treasurer report', 'Stewardship report',
                'Department totals', 'Detailed collections', 'Print receipts', 'Current balances', 'Member statement', 'Budget against actual']);

        // each report opens on the screen for the period asked
        foreach (['collection-summary' => 'Tithe', 'cash-collection' => 'By the drawer or account that received it', 'daily-collection' => 'Grace Mushi',
            'stewardship' => 'Returned tithe', 'departments' => 'Building fund', 'detailed-collections' => 'Building fund'] as $key => $shows) {
            $this->signedIn('treasurer')->get("/reports/{$key}?from={$from}&to={$to}")->assertOk()->assertSee($shows)
                ->assertSee('Download Excel')->assertSee('Download PDF');
        }

        // the screen's month list sets the two dates
        $this->onScreen('treasurer', function () {
            Livewire::test(Reports\Show::class, ['report' => 'collection-summary'])
                ->set('month', '2026-03-01')->assertSet('from', '2026-03-01')->assertSet('to', '2026-03-31')
                ->set('from', 'rubbish')->assertSet('month', '')->assertHasNoErrors();
        });
    }

    public function test_every_report_downloads_as_excel_and_as_pdf(): void
    {
        [$from, $to] = $this->period();
        $this->issueReceipt('teller1', self::GRACE, 21000, 'TITHE');

        foreach (['collection-summary', 'cash-collection', 'daily-collection', 'treasurer', 'stewardship', 'departments', 'detailed-collections', 'balances'] as $key) {
            $excel = $this->signedIn('treasurer')->get("/reports/{$key}/download/xlsx?from={$from}&to={$to}")->assertOk()
                ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $this->assertStringContainsString($key, (string) $excel->headers->get('content-disposition'));
            $text = $this->workbook($excel->baseResponse->getFile()->getPathname());
            $this->assertStringContainsString('Mikocheni SDA (demo)', $text, $key);

            $pdf = $this->signedIn('treasurer')->get("/reports/{$key}/download/pdf?from={$from}&to={$to}")->assertOk()
                ->assertHeader('content-type', 'application/pdf');
            $bytes = file_get_contents($pdf->baseResponse->getFile()->getPathname());
            $this->assertStringStartsWith('%PDF-1.4', $bytes, $key);
            $this->assertStringEndsWith("%%EOF\n", $bytes, $key);
            $this->assertGreaterThan(900, strlen($bytes), $key);
        }

        // the Excel file holds the figures as numbers, the same as the database gives
        $summary = $this->report('treasurer', 'collection_summary(?, ?)', [$from, $to]);
        $tithe = collect($summary['categories'])->firstWhere('code', 'TITHE');
        $excel = $this->signedIn('treasurer')->get("/reports/collection-summary/download/xlsx?from={$from}&to={$to}");
        $text = $this->workbook($excel->baseResponse->getFile()->getPathname());
        $this->assertMatchesRegularExpression('/Tithe[^\n]*\| '.preg_quote((string) (float) $tithe['total'], '/').' \|/', $text);

        // the Treasurer report in full: expenses, remittances and what is owed
        $text = $this->workbook($this->signedIn('treasurer')->get("/reports/treasurer/download/xlsx?from={$from}&to={$to}")->baseResponse->getFile()->getPathname());
        foreach (['[Funds]', '[Expenses]', '[Remittances to the conference]', '[Owed to the conference at the e', 'A. Held for the conference', 'Total A + B'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->signedIn('treasurer')->get("/reports/treasurer?from={$from}&to={$to}")->assertOk()
            ->assertSee('Remittances to the conference')->assertSee('Owed to the conference at the end')->assertSee('Download PDF');
        $this->signedIn('treasurer')->get('/reports/balances')->assertOk()->assertSee('Download Excel');

        // a format that is not offered, and dates that are not dates
        $this->signedIn('treasurer')->get("/reports/balances/download/docx?to={$to}")->assertNotFound();
        $this->signedIn('treasurer')->get('/reports/balances/download/pdf?to=tomorrow')->assertStatus(302);
    }

    public function test_the_stewardship_report_counts_who_returned_tithe(): void
    {
        [$from, $to] = $this->period();
        $this->issueReceipt('teller1', self::GRACE, 30000, 'TITHE');

        $report = $this->report('treasurer', 'stewardship_report(?, ?)', [$from, $to]);
        $grace = collect($report['people'])->firstWhere('person_id', self::GRACE);
        $this->assertNotNull($grace);
        $this->assertGreaterThanOrEqual(30000, (float) $grace['tithe']);
        $this->assertGreaterThanOrEqual(1, $report['tithe_payers']);
        $this->assertGreaterThanOrEqual($report['members_with_tithe'], $report['members']);
        $this->assertEqualsWithDelta(array_sum(array_column($report['people'], 'tithe')), array_sum(array_column($report['months'], 'tithe')), 0.001);
        // everyone who returned tithe in a month did so for the first time in some month, never more people than returned it
        foreach ($report['months'] as $month) {
            $this->assertLessThanOrEqual($month['tithe_payers'], $month['new_tithe_payers']);
        }

        $this->refused('teller1', 'stewardship_report', [$from, $to], 'You do not have permission to see the stewardship report');
    }

    public function test_a_members_giving_statement_is_shown_and_downloaded(): void
    {
        $receipt = $this->issueReceipt('teller1', self::GRACE, 12500, 'TITHE');
        $number = $this->owner()->table('receipts')->where('id', $receipt)->value('receipt_number');
        $year = date('Y');
        $range = 'from='.$year.'-01-01&to='.($year + 1).'-01-10';      // today's receipt may be reported on a Sabbath of next January

        // the clerk keeps the members but does not see giving
        $this->signedIn('clerk')->get('/people/'.self::GRACE.'/statement')->assertForbidden();
        $this->signedIn('clerk')->get('/people/'.self::GRACE."/statement/download/pdf?{$range}")->assertForbidden();
        $this->signedIn('clerk')->get('/people/'.self::GRACE)->assertOk()->assertDontSee('Giving statement');
        $this->signedIn('treasurer')->get('/people/'.self::GRACE)->assertOk()->assertSee('Giving statement');

        $this->signedIn('treasurer')->get('/people/'.self::GRACE."/statement?{$range}")->assertOk()
            ->assertSee('Giving statement')->assertSee($number)->assertSee('Totals per giving')->assertSee('Grace Mushi');

        $this->onScreen('treasurer', function () use ($year) {
            Livewire::test(People\Statement::class, ['person' => self::GRACE])
                ->assertSet('from', $year.'-01-01')->assertSet('to', $year.'-12-31')
                ->set('year', (string) ($year - 1))->assertSet('from', ($year - 1).'-01-01')->assertSee('0.00')
                ->set('basis', 'actual')->assertSee('By the actual date of each receipt.');
        });

        $pdf = $this->signedIn('treasurer')->get('/people/'.self::GRACE."/statement/download/pdf?{$range}")->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
        $excel = $this->signedIn('treasurer')->get('/people/'.self::GRACE."/statement/download/xlsx?{$range}")->assertOk();
        $text = $this->workbook($excel->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString($number, $text);
        $this->assertStringContainsString('Grace Mushi', $text);

        $this->signedIn('treasurer')->get('/people/00000000-0000-4000-8000-00000000dead/statement')->assertNotFound();
    }

    public function test_paper_receipts_of_a_period_are_prepared_for_printing(): void
    {
        $this->issueReceipt('teller1', self::GRACE, 5000, 'TITHE');
        $today = (string) $this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]);

        $this->signedIn('clerk')->get('/reports/receipts')->assertForbidden();

        $this->onScreen('treasurer', function () use ($today) {
            Livewire::test(Reports\PrintReceipts::class)
                ->assertSet('from', $today)
                ->set('includePrinted', true)->call('prepare')->assertHasErrors('reason')
                ->set('includePrinted', false)->set('closedDaysOnly', false)->set('which', 'all')
                ->call('prepare')->assertHasNoErrors()->assertSee('Open the paper receipts to print')
                // nothing is left to print a first time
                ->call('prepare')->assertSee('No receipts to print for that selection')->assertDontSee('Open the paper receipts to print');
        });
        $this->assertGreaterThanOrEqual(1, (int) $this->owner()->table('receipt_print_runs')->where('church_id', Demo::CHURCH_A)
            ->where('selection', 'date_range')->where('date_from', $today)->max('receipts_count'));
    }

    public function test_a_budget_is_entered_approved_by_someone_else_replaced_by_a_new_version_and_compared_with_actual(): void
    {
        $db = $this->owner();
        $name = 'Church budget '.substr(md5((string) microtime(true)), 0, 6);
        $year = $db->table('fiscal_years')->where('church_id', Demo::CHURCH_A)->whereRaw('church_today(church_id) between start_date and end_date')->first();
        $fund = fn (string $code) => $db->table('funds')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
        $account = fn (string $code) => $db->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
        $budget = fn (int $version) => $db->table('v_budgets')->where('church_id', Demo::CHURCH_A)->where('name', $name)->where('version', $version)->first();

        // who opens the screens
        $this->signedIn('teller1')->get('/budgets')->assertForbidden();
        $this->signedIn('pastor')->get('/budgets')->assertOk()->assertDontSee('Enter a budget');
        $this->signedIn('treasurer')->get('/budgets')->assertOk()->assertSee('Enter a budget');

        // the Treasurer starts a draft and types its lines
        $this->onScreen('treasurer', function () use ($name, $year) {
            Livewire::test(Budgets\Index::class)
                ->call('create')->assertHasErrors(['fiscalYearId', 'name'])
                ->set('fiscalYearId', $year->id)->set('name', $name)
                ->call('create')->assertHasNoErrors()->assertRedirect();
        });
        $draft = $budget(1);
        $this->assertSame('draft', $draft->status);
        $this->assertSame('Tumaini Treasurer', $draft->created_by_name);

        $this->onScreen('treasurer', function () use ($draft, $fund, $account) {
            Livewire::test(Budgets\Show::class, ['budget' => $draft->id])
                ->assertSee('The lines of the budget')
                ->set('lines.0.accountId', $account('4100'))->set('lines.0.fundId', $fund('LOCAL'))->set('lines.0.amount', 'plenty')
                ->call('save')->assertHasErrors('lines.0.amount')
                // tithe is the conference's: it is not budgeted
                ->set('lines.0.amount', '1,200,000')->set('lines.0.fundId', $fund('TITHE'))
                ->call('save')->assertSee('is held for the conference')
                ->set('lines.0.fundId', $fund('LOCAL'))
                ->call('addLine')
                ->set('lines.1.accountId', $account('5100'))->set('lines.1.fundId', $fund('LOCAL'))->set('lines.1.amount', '300000')->set('lines.1.notes', 'Water and power')
                ->call('addLine')      // left empty: not a line
                ->call('save')->assertHasNoErrors()->assertSee('The draft is saved.')
                ->assertSet('lines.0.amount', '1,200,000.00')
                // the same account and fund twice is one line too many
                ->call('addLine')
                ->set('lines.2.accountId', $account('5100'))->set('lines.2.fundId', $fund('LOCAL'))->set('lines.2.amount', '5')
                ->call('save')->assertSee('is in the budget twice')
                // the one who entered it does not approve it
                ->assertSee('You entered this budget yourself; someone else approves it.')->assertDontSee('Approve the budget');
        });
        $draft = $budget(1);
        $this->assertSame(2, (int) $draft->lines);
        $this->assertEqualsWithDelta(1200000, (float) $draft->income, 0.001);
        $this->assertEqualsWithDelta(300000, (float) $draft->expenses, 0.001);
        $this->refused('treasurer', 'approve_budget', [$draft->id], 'You entered this budget yourself; someone else approves it');
        $this->refused('assistant', 'approve_budget', [$draft->id], 'You do not have permission to approve a budget');
        $this->refused('pastor', 'save_budget', [$draft->id, null, $name, '[]'], 'You do not have permission to enter a budget');

        // the Pastor / Elder approves it, with the date of the board's vote
        $this->onScreen('pastor', function () use ($draft) {
            Livewire::test(Budgets\Show::class, ['budget' => $draft->id])
                ->assertDontSee('The lines of the budget')->assertSee('Approve this budget')
                ->set('boardVoteDate', date('Y-m-d', strtotime('+3 days')))
                ->call('approve')->assertSee('The date of a vote cannot be after today')
                ->set('boardVoteDate', date('Y-m-d', strtotime('-3 days')))
                ->call('approve')->assertHasNoErrors()->assertSee('The budget is approved and in force.')->assertSee('Approved, in force')
                ->assertDontSee('Approve this budget');
        });
        $approved = $budget(1);
        $this->assertSame('approved', $approved->status);
        $this->assertSame('Paulo Pastor', $approved->approved_by_name);

        // approved: nothing about it changes, by the step or on the table
        $this->refused('treasurer', 'save_budget', [$approved->id, null, $name, '[]'], 'cannot be changed; enter a new version instead');
        $this->refused('treasurer', 'delete_budget', [$approved->id], 'Only a draft budget can be deleted');
        try {
            $this->asUser('treasurer', fn () => DB::connection('staff')->table('budget_lines')->where('budget_id', $approved->id)->update(['amount' => 1]));
            $this->fail('The lines of an approved budget were changed.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('cannot be changed', $e->getMessage());
        }

        // budget against actual: money given to the church budget shows as earned
        $before = $this->report('treasurer', 'budget_report(?)', [$approved->id]);
        $this->issueReceipt('teller1', self::GRACE, 50000, 'BUDGET');
        $after = $this->report('treasurer', 'budget_report(?)', [$approved->id]);
        $income = fn (array $r) => collect($r['lines'])->firstWhere('account_code', '4100');
        $this->assertEqualsWithDelta(50000, $income($after)['actual'] - $income($before)['actual'], 0.001);
        $this->assertEqualsWithDelta(1200000 - $income($after)['actual'], (float) $income($after)['left'], 0.001);
        $this->assertEqualsWithDelta(1200000, (float) $income($after)['budgeted'], 0.001);
        // what the ledger holds on that account and fund this year is what the report says
        $this->assertEqualsWithDelta((float) $db->table('v_ledger')->where('church_id', Demo::CHURCH_A)->where('account_code', '4100')
            ->where('fund_id', $fund('LOCAL'))->whereBetween('entry_date', [$year->start_date, $year->end_date])->sum('amount'), (float) $income($after)['actual'], 0.001);

        $this->signedIn('pastor')->get('/budgets/'.$approved->id)->assertOk()->assertSee('Budget against actual')->assertSee('Still to earn')->assertSee('Left to spend');
        $excel = $this->signedIn('treasurer')->get('/budgets/'.$approved->id.'/download/xlsx')->assertOk();
        $this->assertStringContainsString('4100 Church budget offerings', $this->workbook($excel->baseResponse->getFile()->getPathname()));
        $pdf = $this->signedIn('treasurer')->get('/budgets/'.$approved->id.'/download/pdf')->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
        $this->signedIn('teller1')->get('/budgets/'.$approved->id.'/download/pdf')->assertForbidden();

        // a change is a new version: the old one stays in force until the new one is approved
        $this->onScreen('treasurer', function () use ($approved) {
            Livewire::test(Budgets\Show::class, ['budget' => $approved->id])
                ->assertSee('Enter a new version')->call('newVersion')->assertRedirect();
        });
        $second = $budget(2);
        $this->assertSame('draft', $second->status);
        $this->assertSame(2, (int) $second->lines);
        $this->assertSame($approved->id, $second->copied_from_id);
        $this->assertSame('approved', $budget(1)->status);
        $this->refused('treasurer', 'copy_budget', [$approved->id], 'There is already a draft of');

        $this->onScreen('treasurer', function () use ($second) {
            Livewire::test(Budgets\Show::class, ['budget' => $second->id])
                ->set('lines.0.amount', '1500000')->call('save')->assertHasNoErrors();
        });
        $this->onScreen('pastor', fn () => Livewire::test(Budgets\Show::class, ['budget' => $second->id])->call('approve')->assertHasNoErrors());
        $this->assertSame('approved', $budget(2)->status);
        $this->assertSame('superseded', $budget(1)->status);
        $this->assertEqualsWithDelta(1500000, (float) $budget(2)->income, 0.001);

        $this->signedIn('treasurer')->get('/budgets')->assertOk()->assertSee($name)->assertSee('Replaced by a later version')->assertSee('Approved, in force');
        $this->signedIn('treasurer')->get('/budgets/'.$budget(1)->id)->assertOk()->assertSee('A later version has taken this one')->assertDontSee('Enter a new version');

        // a draft nobody wants is deleted
        $third = $this->asUser('treasurer', fn () => DatabaseFunction::value('copy_budget', [$budget(2)->id]));
        $this->onScreen('treasurer', fn () => Livewire::test(Budgets\Show::class, ['budget' => $third])->call('delete')->assertRedirect());
        $this->assertNull($budget(3));
    }

    public function test_a_budget_line_is_typed_month_by_month_or_split_into_equal_portions(): void
    {
        $db = $this->owner();
        $name = 'Monthly budget '.substr(md5((string) microtime(true)), 0, 6);
        $year = $db->table('fiscal_years')->where('church_id', Demo::CHURCH_A)->whereRaw('church_today(church_id) between start_date and end_date')->first();
        $fund = $db->table('funds')->where('church_id', Demo::CHURCH_A)->where('code', 'LOCAL')->value('id');
        $account = fn (string $code) => $db->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
        $id = $this->asUser('treasurer', fn () => DatabaseFunction::value('save_budget', [null, $year->id, $name, '[]']));

        $this->onScreen('treasurer', function () use ($id, $fund, $account) {
            $screen = Livewire::test(Budgets\Show::class, ['budget' => $id])
                // one amount for the year
                ->set('lines.0.accountId', $account('5200'))->set('lines.0.fundId', $fund)->set('lines.0.amount', '1000')
                // month by month: opening the months starts from equal portions of what is typed
                ->call('addLine')
                ->set('lines.1.accountId', $account('5300'))->set('lines.1.fundId', $fund)->set('lines.1.amount', '120000')
                ->call('byMonth', 1)->assertSet('lines.1.byMonth', true)->assertSet('lines.1.months.0', '10,000.00')->assertSet('lines.1.months.11', '10,000.00')
                ->set('lines.1.months.0', 'much')->call('save')->assertHasErrors('lines.1.months.0')
                ->set('lines.1.months.0', '40000')->set('lines.1.months.1', '')
                ->call('save')->assertHasNoErrors()->assertSee('The draft is saved.');
            // the year's amount is what the months add up to: 40,000 + 0 + ten months of 10,000
            $lines = collect($screen->get('lines'))->keyBy('accountId');
            $this->assertSame('140,000.00', $lines[$account('5300')]['amount']);
            $this->assertTrue($lines[$account('5300')]['byMonth']);
            $this->assertSame('0.00', $lines[$account('5300')]['months'][1]);
            $this->assertFalse($lines[$account('5200')]['byMonth']);
        });

        $months = fn (string $code) => $db->table('v_budget_line_months as m')->join('budget_lines as l', 'l.id', '=', 'm.budget_line_id')
            ->where('l.budget_id', $id)->where('l.account_id', $account($code))->orderBy('m.period_no')->pluck('m.amount')->map(fn ($a) => (float) $a)->all();
        $this->assertSame([40000.0, 0.0, 10000.0, 10000.0, 10000.0, 10000.0, 10000.0, 10000.0, 10000.0, 10000.0, 10000.0, 10000.0], $months('5300'));
        // 1,000 does not divide by twelve: the last month takes the cents
        $this->assertSame([83.33, 83.33, 83.33, 83.33, 83.33, 83.33, 83.33, 83.33, 83.33, 83.33, 83.33, 83.37], $months('5200'));

        // budget to date is the budget of the months up to and including the month asked for
        $march = substr($year->start_date, 0, 4).'-03-15';
        $report = $this->report('treasurer', 'budget_report(?, ?)', [$id, $march]);
        $line = fn (string $code) => collect($report['lines'])->firstWhere('account_code', $code);
        $this->assertEqualsWithDelta(50000, (float) $line('5300')['budget_to_date'], 0.001);
        $this->assertEqualsWithDelta(249.99, (float) $line('5200')['budget_to_date'], 0.001);
        $this->assertTrue($line('5300')['by_month']);
        $this->assertCount(12, $report['months']);
        $this->assertEqualsWithDelta(141000, array_sum(array_column($report['months'], 'expense_budget')), 0.001);
        $this->assertEqualsWithDelta(40083.33, (float) $report['months'][0]['expense_budget'], 0.001);
        $this->assertNull($report['months'][11]['expense_actual'], 'A month not reached yet has no actual.');

        // a new version carries the months; the wrong number of months is refused
        $this->asUser('pastor', fn () => DatabaseFunction::call('approve_budget', [$id]));
        $copy = $this->asUser('treasurer', fn () => DatabaseFunction::value('copy_budget', [$id]));
        $this->assertSame(12, $db->table('budget_line_periods as p')->join('budget_lines as l', 'l.id', '=', 'p.budget_line_id')->where('l.budget_id', $copy)->count());
        $this->refused('treasurer', 'save_budget', [$copy, null, $name, json_encode([['account_id' => $account('5300'), 'fund_id' => $fund, 'months' => [1, 2, 3]]])],
            'Give one amount for each of the 12 months of the year');

        $this->signedIn('treasurer')->get('/budgets/'.$id)->assertOk()->assertSee('Month by month')->assertSee('Expenses budgeted');
        $excel = $this->signedIn('treasurer')->get('/budgets/'.$id.'/download/xlsx')->assertOk();
        $this->assertStringContainsString('[Month by month]', $this->workbook($excel->baseResponse->getFile()->getPathname()));
    }

    public function test_the_conferences_goals_for_tithe_and_offerings_are_kept_beside_the_budget(): void
    {
        $db = $this->owner();
        $year = $db->table('fiscal_years')->where('church_id', Demo::CHURCH_A)->whereRaw('church_today(church_id) between start_date and end_date')->first();
        $fund = fn (string $code) => $db->table('funds')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
        $tithe = $fund('TITHE');
        $offerings = $fund('CONF_OFF');
        $collected = fn () => (float) collect($this->report('treasurer', 'conference_goals_report(?)', [$year->id])['funds'])->firstWhere('code', 'TITHE')['collected'];

        // who opens the page and who sets a goal
        $this->signedIn('teller1')->get('/budgets/goals')->assertForbidden();
        $this->signedIn('pastor')->get('/budgets/goals')->assertOk()->assertSee('Conference goals')->assertDontSee('Save the goals');
        $this->signedIn('treasurer')->get('/budgets')->assertOk()->assertSee('Conference goals');
        $this->refused('pastor', 'save_conference_goals', [$year->id, '[]'], 'You do not have permission to set the conference');
        $this->refused('treasurer', 'save_conference_goals', [$year->id, json_encode([['fund_id' => $fund('LOCAL'), 'amount' => 5]])], 'belongs in the budget');

        $before = $collected();
        $this->issueReceipt('teller1', self::GRACE, 60000, 'TITHE');
        $this->assertEqualsWithDelta(60000, $collected() - $before, 0.001, 'Tithe received counts toward the goal.');

        $this->onScreen('treasurer', function () use ($tithe, $offerings) {
            $screen = Livewire::test(Budgets\Goals::class)
                ->assertSee('Save the goals')
                ->set("goals.{$tithe}.amount", 'a lot')->call('save')->assertHasErrors("goals.{$tithe}.amount")
                ->set("goals.{$tithe}.amount", '24,000,000')->set("goals.{$tithe}.notes", 'Letter of January')
                ->set("goals.{$offerings}.amount", '1200000')
                ->call('byMonth', $offerings)->assertSet("goals.{$offerings}.months.0", '100,000.00')
                ->set("goals.{$offerings}.months.11", '400000')
                ->call('save')->assertHasNoErrors()->assertSee('The goals are saved.')->assertSee('Set by Tumaini Treasurer');
            $this->assertSame('1,500,000.00', $screen->get("goals.{$offerings}.amount"));
            $this->assertSame('24,000,000.00', $screen->get("goals.{$tithe}.amount"));
        });

        $report = $this->report('treasurer', 'conference_goals_report(?, ?)', [$year->id, substr($year->start_date, 0, 4).'-02-10']);
        $funds = collect($report['funds'])->keyBy('code');
        $this->assertEqualsWithDelta(24000000, (float) $funds['TITHE']['goal'], 0.001);
        $this->assertEqualsWithDelta(4000000, (float) $funds['TITHE']['goal_to_date'], 0.001, 'Two months of equal portions.');
        $this->assertFalse($funds['TITHE']['by_month']);
        $this->assertEqualsWithDelta(1500000, (float) $funds['CONF_OFF']['goal'], 0.001);
        $this->assertEqualsWithDelta(200000, (float) $funds['CONF_OFF']['goal_to_date'], 0.001);
        $this->assertEqualsWithDelta(400000, (float) $funds['CONF_OFF']['months'][11]['goal'], 0.001);
        $this->assertNull($funds['CAMP']['goal'], 'A fund the conference gave no goal for.');

        // what was collected is what the ledger holds for the fund from receipts and their voids, this year
        $now = collect($this->report('treasurer', 'conference_goals_report(?)', [$year->id])['funds'])->firstWhere('code', 'TITHE');
        $ledger = (float) $db->table('v_ledger')->where('church_id', Demo::CHURCH_A)->where('fund_id', $tithe)->where('account_type', '<>', 'asset')
            ->whereIn('source_type', ['receipt', 'receipt_void'])->whereBetween('entry_date', [$year->start_date, $year->end_date])->sum('amount');
        $this->assertEqualsWithDelta($ledger, (float) $now['collected'], 0.001);
        $this->assertEqualsWithDelta(24000000 - $ledger, (float) $now['left'], 0.001);

        $this->signedIn('pastor')->get('/budgets/goals')->assertOk()->assertSee('Goals and what was collected')->assertSee('24,000,000.00');
        $excel = $this->signedIn('treasurer')->get('/budgets/goals/download/xlsx?year='.$year->id)->assertOk();
        $text = $this->workbook($excel->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('[Goals and what was collected]', $text);
        $this->assertStringContainsString('Tithe / Zaka | 24000000', $text);
        $pdf = $this->signedIn('treasurer')->get('/budgets/goals/download/pdf?year='.$year->id)->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
        $this->signedIn('teller1')->get('/budgets/goals/download/pdf?year='.$year->id)->assertForbidden();

        // a goal the conference took back: left empty, it is gone
        $this->onScreen('treasurer', fn () => Livewire::test(Budgets\Goals::class)->set("goals.{$offerings}.months", array_fill(0, 12, ''))->set("goals.{$offerings}.amount", '')
            ->call('save')->assertHasNoErrors());
        $this->assertSame(1, $db->table('conference_goals')->where('church_id', Demo::CHURCH_A)->where('fiscal_year_id', $year->id)->count());
    }

    public function test_a_new_church_works_in_swahili_unless_it_is_given_another_language(): void
    {
        $this->assertStringContainsString("'sw'", (string) $this->owner()->table('information_schema.columns')
            ->where('table_name', 'churches')->where('column_name', 'default_language')->value('column_default'));
    }
}
