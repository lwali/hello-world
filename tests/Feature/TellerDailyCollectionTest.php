<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Reports\MyCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * The teller's own daily collection (part 58): the receipts a teller issued
 * themselves on a day, without the right to read the books and without
 * anything of another teller's work.
 */
class TellerDailyCollectionTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private function today(): string
    {
        return (string) $this->asUser('teller1', fn () => DB::connection('staff')->scalar('select church_today()'));
    }

    private function lines(string $user, string $from, string $to): array
    {
        return $this->asUser($user, fn () => DB::connection('staff')->select('select * from teller_collection_lines(?, ?)', [$from, $to]));
    }

    public function test_a_teller_gets_their_own_receipts_of_the_day_and_nobody_elses(): void
    {
        $today = $this->today();
        $mine = $this->issueReceipt('teller1', self::GRACE, 12500, 'TITHE');
        $theirs = $this->issueReceipt('teller2', self::GRACE, 7700, 'TITHE');

        $one = $this->lines('teller1', $today, $today);
        $two = $this->lines('teller2', $today, $today);
        $this->assertContains($mine, array_column($one, 'receipt_id'));
        $this->assertNotContains($theirs, array_column($one, 'receipt_id'));
        $this->assertContains($theirs, array_column($two, 'receipt_id'));
        $this->assertNotContains($mine, array_column($two, 'receipt_id'));

        // the giver's name is on the teller's own receipt, though the role does not open the members
        $line = collect($one)->firstWhere('receipt_id', $mine);
        $this->assertSame('Grace Mushi', $line->giver);
        $this->assertEqualsWithDelta(12500, (float) $line->amount, 0.001);
        $this->assertSame('cash', $line->payment_method);

        // the lines add up to the teller's own receipts of the day, as the ledger's tables hold them
        $this->assertEqualsWithDelta(
            (float) $this->owner()->table('receipts')->where('issued_by', $this->userId('teller1'))
                ->where('receipt_date', $today)->where('status', '<>', 'draft')->sum('total_amount'),
            array_sum(array_column($one, 'amount')), 0.001);

        // by the date received: nothing on a day before
        $yesterday = date('Y-m-d', strtotime($today.' -1 day'));
        $this->assertNotContains($mine, array_column($this->lines('teller1', $yesterday, $yesterday), 'receipt_id'));

        // only someone who issues receipts, and a real period
        foreach ([['clerk', [$today, $today], 'You do not have permission to see your own daily collection'],
            ['teller1', [$today, $yesterday], 'Give the period of the report']] as [$user, $arguments, $because]) {
            try {
                $this->asUser($user, fn () => DatabaseFunction::call('teller_collection_lines', $arguments));
                $this->fail("{$user} was allowed");
            } catch (DatabaseRefusal $e) {
                $this->assertStringContainsString($because, $e->getMessage());
            }
        }
    }

    public function test_the_report_opens_on_today_for_the_teller_and_downloads(): void
    {
        $today = $this->today();
        $this->issueReceipt('teller1', self::GRACE, 12500, 'TITHE');
        $this->issueReceipt('teller2', self::GRACE, 7700, 'TITHE');

        // in the menu and in the list of reports, beside Print receipts; the books stay closed
        $this->signedIn('teller1')->get('/reports')->assertOk()->assertSee('My daily collection')
            ->assertSee('Print receipts')->assertDontSee('Collection summary');
        $this->signedIn('teller1')->get('/my-collection')->assertRedirect('/reports/my-collection');
        $this->signedIn('teller1')->get('/reports/daily-collection')->assertForbidden();
        $this->signedIn('clerk')->get('/reports/my-collection')->assertForbidden();
        $this->signedIn('clerk')->get("/reports/my-collection/download/pdf?from={$today}&to={$today}")->assertForbidden();

        // no dates in the address: today, with the teller's own receipts only
        $this->signedIn('teller1')->get('/reports/my-collection')->assertOk()
            ->assertSee('Tatu Teller')->assertSee('How it was paid')->assertSee('By giving')
            ->assertSee('Grace Mushi')->assertSee('12,500.00')->assertDontSee('7,700.00')
            ->assertSee('Download Excel')->assertSee('Download PDF')
            ->assertSee("from={$today}", false);

        // a day without receipts says so
        $this->signedIn('teller1')->get('/reports/my-collection?from=2026-01-05&to=2026-01-05')->assertOk()
            ->assertSee('Nothing in this period.')->assertDontSee('12,500.00');

        // the teller day close leads to it
        $this->signedIn('teller1')->get('/teller-day')->assertOk()->assertSee('My daily collection');

        $this->signedIn('teller1')->get("/reports/my-collection/download/xlsx?from={$today}&to={$today}")->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $pdf = $this->signedIn('teller1')->get("/reports/my-collection/download/pdf?from={$today}&to={$today}")->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
    }

    public function test_a_receipt_of_several_givings_is_one_row_with_its_total(): void
    {
        $today = $this->today();
        $receipt = $this->issueReceipt('teller1', self::GRACE, 12500, 'TITHE');

        // a second receipt, of two givings: 41,234 tithe and 2,345 for the building (amounts no other test leaves in the day)
        $second = (string) Str::uuid();
        $this->asUser('teller1', function () use ($receipt, $second) {
            $db = DB::connection('staff');
            $db->insert(
                "insert into receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, person_id, total_amount)
                 select ?, church_id, receipt_date, batch_id, money_account_id, 'person', person_id, 43579 from receipts where id = ?",
                [$second, $receipt]
            );
            foreach ([[1, 41234, 'TITHE'], [2, 2345, 'BUILDING']] as [$no, $amount, $code]) {
                $db->insert(
                    'insert into receipt_lines (church_id, receipt_id, line_no, category_id, amount)
                     select current_church_id(), ?, ?, id, ? from giving_categories where code = ?',
                    [$second, $no, $amount, $code]
                );
            }
            DatabaseFunction::call('post_receipt', [$second]);
        });
        $number = $this->owner()->table('receipts')->where('id', $second)->value('receipt_number');

        $document = $this->asUser('teller1', fn () => (new MyCollection)->document(DB::connection('staff'), $today, $today));
        $table = collect($document->tables)->firstWhere('heading', 'Receipts');
        $this->assertNotContains('Giving', array_column($table->columns, 'label'));

        // one row for the receipt, holding its whole amount; the givings stay in "By giving"
        $rows = collect($table->rows)->where('cells.0', $number);
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(43579, (float) $rows->first()['cells'][4], 0.001);
        $total = collect($table->rows)->firstWhere('style', 'total');
        $this->assertEqualsWithDelta((float) collect($this->lines('teller1', $today, $today))->where('status', '<>', 'voided')->sum('amount'), (float) $total['cells'][4], 0.001);

        $this->signedIn('teller1')->get('/reports/my-collection')->assertOk()
            ->assertSee('43,579.00')->assertDontSee('41,234.00');
    }

    public function test_a_voided_receipt_is_left_out_of_the_report(): void
    {
        $today = $this->today();
        $stands = $this->issueReceipt('teller1', self::GRACE, 51234, 'TITHE');
        $voided = $this->issueReceipt('teller1', self::GRACE, 67891, 'TITHE');
        $this->asUser('teller1', fn () => DatabaseFunction::call('request_receipt_void', [$voided, 'wrong amount']));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_receipt_void', [$voided]));
        $numbers = $this->owner()->table('receipts')->whereIn('id', [$stands, $voided])->pluck('receipt_number', 'id');

        $document = $this->asUser('teller1', fn () => (new MyCollection)->document(DB::connection('staff'), $today, $today));
        $standing = (float) $this->owner()->table('receipts')->where('issued_by', $this->userId('teller1'))
            ->where('receipt_date', $today)->whereNotIn('status', ['draft', 'voided'])->sum('total_amount');
        foreach ($document->tables as $table) {
            // no Issued, Voided and Standing: one amount, of the receipts that stand
            $labels = array_column($table->columns, 'label');
            $this->assertEmpty(array_intersect(['Voided', 'Standing'], $labels));
            $total = collect($table->rows)->firstWhere('style', 'total');
            $this->assertContainsEquals($standing, array_map(fn ($cell) => is_numeric($cell) ? (float) $cell : $cell, $total['cells']));
        }
        $listed = array_column(array_column(collect($document->tables)->firstWhere('heading', 'Receipts')->rows, 'cells'), 0);
        $this->assertContains($numbers[$stands], $listed);
        $this->assertNotContains($numbers[$voided], $listed);

        $this->signedIn('teller1')->get('/reports/my-collection')->assertOk()
            ->assertSee('51,234.00')->assertDontSee('67,891.00')->assertDontSee($numbers[$voided])
            ->assertSee('Voided receipts are left out of this report.');
    }

    public function test_the_report_is_in_swahili_for_a_teller_who_works_in_swahili(): void
    {
        $this->owner()->update('update users set language = ? where id = ?', ['sw', $this->userId('teller1')]);
        $this->signedIn('teller1')->get('/reports/my-collection')->assertOk()
            ->assertSee('Makusanyo yangu ya siku')->assertSee('Jinsi ilivyolipwa');
    }
}
