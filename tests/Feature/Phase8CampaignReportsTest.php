<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Collections;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Phase 8: campaign reporting (part 45). How far a pledge campaign has come
 * against its goal, read from the pledges and the receipts already there.
 * Each test gives its campaign a giving of its own, so the receipts other
 * tests leave behind under the Building fund do not move its figures.
 */
class Phase8CampaignReportsTest extends TestCase
{
    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private const BARAKA = '00000000-0000-4000-8000-000000000e02';

    private function today(): string
    {
        return $this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]);
    }

    /** A giving of the campaign's own, posted like the Building fund. Returns its id. */
    private function giving(string $name): string
    {
        $db = $this->owner();
        $id = (string) Str::uuid();
        $building = $db->table('giving_categories')->where('church_id', Demo::CHURCH_A)->where('code', 'BUILDING')->value('id');
        $db->table('giving_categories')->insert([
            'id' => $id, 'church_id' => Demo::CHURCH_A, 'code' => 'C'.strtoupper(Str::random(7)), 'name' => $name, 'kind' => 'donation', 'sort_order' => 90,
        ]);
        $db->insert(
            'insert into giving_category_allocations (church_id, category_id, fund_id, account_id, percentage, effective_from, effective_to, sort_order)
             select church_id, ?, fund_id, account_id, percentage, effective_from, effective_to, sort_order from giving_category_allocations where category_id = ?',
            [$id, $building]
        );

        return $id;
    }

    private function campaign(string $name, string $giving, ?float $goal, array $more = []): string
    {
        $id = (string) Str::uuid();
        $this->asUser('treasurer', fn () => DB::connection('staff')->table('pledge_campaigns')->insert($more + [
            'id' => $id, 'church_id' => Demo::CHURCH_A, 'name' => $name, 'category_id' => $giving, 'goal_amount' => $goal, 'start_date' => $this->today(),
        ]));

        return $id;
    }

    private function pledge(string $campaign, string $person, float $amount, array $more = []): string
    {
        $id = (string) Str::uuid();
        $this->asUser('treasurer', fn () => DB::connection('staff')->table('pledges')->insert($more + [
            'id' => $id, 'church_id' => Demo::CHURCH_A, 'campaign_id' => $campaign, 'person_id' => $person, 'amount' => $amount,
        ]));

        return $id;
    }

    /** A teller receipts a gift under the campaign's giving, against a pledge or with none. */
    private function give(string $giving, string $amount, string $person, ?string $pledge = null): void
    {
        $this->onScreen('teller1', fn () => Livewire::test(Collections\Desk::class)->call('pick', $person)
            ->set('lines.0.category', $giving)->set('lines.0.amount', $amount)->set('lines.0.pledge', (string) $pledge)
            ->call('issue')->assertHasNoErrors());
    }

    private function report(string $user, string $campaign, ?string $day = null): array
    {
        return json_decode((string) $this->asUser($user, fn () => DB::connection('staff')->scalar('select campaign_report(?, ?)', [$campaign, $day])), true);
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

    public function test_a_campaign_is_measured_against_its_goal_from_pledges_and_receipts(): void
    {
        $name = 'Church hall '.Str::random(5);
        $giving = $this->giving($name.' giving');
        $campaign = $this->campaign($name, $giving, 100000);
        $yesterday = Carbon::parse($this->today())->subDay()->toDateString();

        // Grace pledges 40,000 and gives 15,000 of it; Baraka pledges 30,000, due yesterday, and has given nothing
        $grace = $this->pledge($campaign, self::GRACE, 40000);
        $baraka = $this->pledge($campaign, self::BARAKA, 30000, ['due_date' => $yesterday, 'pledge_date' => $yesterday]);
        $this->give($giving, '15000', self::GRACE, $grace);
        // and Baraka gives 5,000 to the campaign's giving without naming his pledge
        $this->give($giving, '5000', self::BARAKA);

        $report = $this->report('treasurer', $campaign);
        $totals = $report['totals'];
        $this->assertEquals(100000, $totals['goal']);
        $this->assertEquals(2, $totals['pledges']);
        $this->assertEquals(70000, $totals['pledged']);
        $this->assertEquals(15000, $totals['on_pledges']);
        $this->assertEquals(5000, $totals['other']);
        $this->assertEquals(20000, $totals['received']);
        $this->assertEquals(55000, $totals['outstanding']);
        $this->assertSame([0, 1, 1], [$totals['paid_in_full'], $totals['part_paid'], $totals['nothing_yet']]);
        $this->assertSame(1, $totals['overdue']);
        $this->assertEquals(30000, $totals['overdue_amount']);
        $this->assertSame(1, $totals['other_receipts']);

        // month by month ends at what was received in all
        $last = end($report['months']);
        $this->assertEquals(20000, $last['running']);
        $this->assertEquals(70000, array_sum(array_column($report['months'], 'pledged')));

        // pledge by pledge, with names, and the giving without a pledge by giver
        $this->assertTrue($report['names']);
        $byPledge = collect($report['pledges'])->keyBy('pledge_id');
        $this->assertSame('Grace Mushi', $byPledge[$grace]['name']);
        $this->assertEquals(25000, $byPledge[$grace]['outstanding']);
        $this->assertSame($this->today(), $byPledge[$grace]['last_gift']);
        $this->assertTrue($byPledge[$baraka]['overdue']);
        $this->assertCount(1, $report['other']);
        $this->assertEquals(5000, $report['other'][0]['amount']);

        // as it stood yesterday: Baraka's pledge only, and no gift yet
        $before = $this->report('treasurer', $campaign, $yesterday)['totals'];
        $this->assertEquals(30000, $before['pledged']);
        $this->assertEquals(0, $before['received']);

        // Grace pays the rest: paid in full. Baraka withdraws: his pledge leaves what is pledged
        $this->give($giving, '25000', self::GRACE, $grace);
        $this->asUser('treasurer', fn () => DB::connection('staff')->table('pledges')->where('id', $baraka)->update(['status' => 'cancelled']));
        $totals = $this->report('assistant', $campaign)['totals'];
        $this->assertEquals(40000, $totals['pledged']);
        $this->assertEquals(45000, $totals['received']);
        $this->assertEquals(0, $totals['outstanding']);
        $this->assertSame([1, 0, 0, 0, 1], [$totals['paid_in_full'], $totals['part_paid'], $totals['nothing_yet'], $totals['overdue'], $totals['withdrawn']]);

        // the screen, for the Treasurer
        $this->signedIn('treasurer')->get("/campaigns/{$campaign}")->assertOk()
            ->assertSee($name)->assertSee('45% of the goal')->assertSee('100,000.00')->assertSee('45,000.00')
            ->assertSee('Pledge by pledge')->assertSee('Grace Mushi')->assertSee('Paid in full')->assertSee('Withdrawn')
            ->assertSee('Given without a pledge')->assertSee('Still to reach the goal')->assertSee('55,000.00')
            ->assertSee('Not yet covered by any pledge');

        // every campaign on one line, linked from the Reports list and the Pledges screen
        $this->signedIn('treasurer')->get('/campaigns')->assertOk()->assertSee('Campaign reports')->assertSee($name)->assertSee('45%');
        $this->signedIn('treasurer')->get('/campaigns?asOf='.Carbon::parse($this->today())->subDays(30)->toDateString())->assertOk()->assertDontSee($name);
        $this->signedIn('treasurer')->get('/reports')->assertSee('Campaign reports');
        $this->signedIn('treasurer')->get('/pledges')->assertSee("/campaigns/{$campaign}", false);
        $this->signedIn('treasurer')->get('/')->assertSee('Campaign reports');

        // the files
        $text = $this->workbook($this->signedIn('treasurer')->get("/campaigns/{$campaign}/download/xlsx")->assertOk()->baseResponse->getFile()->getPathname());
        foreach (['Campaign report', $name, 'Where the campaign stands', 'Month by month', 'Pledge by pledge', 'Grace Mushi', 'Given without a pledge'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $text = $this->workbook($this->signedIn('pastor')->get('/campaigns/download/xlsx')->assertOk()->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString($name, $text);
        $pdf = $this->signedIn('treasurer')->get("/campaigns/{$campaign}/download/pdf?asOf=".$this->today())->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
        $this->signedIn('treasurer')->get('/campaigns/download/pdf?asOf='.Carbon::parse($this->today())->addDays(2)->toDateString())->assertStatus(302);
    }

    public function test_giving_without_a_pledge_counts_only_between_the_campaigns_dates(): void
    {
        $name = 'Ingathering '.Str::random(5);
        $giving = $this->giving($name.' giving');
        $ended = $this->campaign($name.' last year', $giving, 50000, [
            'start_date' => Carbon::parse($this->today())->subYear()->toDateString(),
            'end_date' => Carbon::parse($this->today())->subDays(10)->toDateString(), 'is_active' => false,
        ]);
        $running = $this->campaign($name, $giving, null);

        $this->give($giving, '7000', self::GRACE);

        $this->assertEquals(0, $this->report('treasurer', $ended)['totals']['received']);
        $totals = $this->report('treasurer', $running)['totals'];
        $this->assertEquals(7000, $totals['received']);
        $this->assertNull($totals['goal']);
        $this->signedIn('treasurer')->get("/campaigns/{$running}")->assertOk()->assertSee('No goal set')->assertDontSee('of the goal');

        $overview = collect(json_decode((string) $this->asUser('pastor', fn () => DB::connection('staff')->scalar('select campaigns_overview()')), true)['campaigns'])->keyBy('id');
        $this->assertEquals(7000, $overview[$running]['received']);
        $this->assertNull($overview[$running]['percent']);
        $this->assertEquals(0, $overview[$ended]['percent']);
    }

    public function test_who_reads_the_campaign_reports_and_who_sees_names(): void
    {
        $name = 'School fees fund '.Str::random(5);
        $giving = $this->giving($name.' giving');
        $campaign = $this->campaign($name, $giving, 20000);
        $pledge = $this->pledge($campaign, self::GRACE, 10000);
        $this->give($giving, '4000', self::GRACE, $pledge);

        // those who read the books read the report
        foreach (['treasurer', 'assistant', 'pastor', 'admin'] as $user) {
            $this->signedIn($user)->get("/campaigns/{$campaign}")->assertOk()->assertSee($name)->assertSee('Grace Mushi');
        }

        // a teller and the Clerk do not: no menu entry, no screen, no file, no figure from the database
        foreach (['teller1', 'clerk'] as $user) {
            $this->signedIn($user)->get('/')->assertDontSee('Campaign reports');
            $this->signedIn($user)->get('/campaigns')->assertForbidden();
            $this->signedIn($user)->get("/campaigns/{$campaign}")->assertForbidden();
            $this->signedIn($user)->get("/campaigns/{$campaign}/download/xlsx")->assertForbidden();
            $this->signedIn($user)->get('/campaigns/download/pdf')->assertForbidden();
            foreach (['campaign_report' => [$campaign], 'campaigns_overview' => []] as $function => $arguments) {
                try {
                    $this->asUser($user, fn () => DatabaseFunction::call($function, $arguments));
                    $this->fail("{$user} read {$function}");
                } catch (DatabaseRefusal $e) {
                    $this->assertStringContainsString('You do not have permission to see the campaign reports', $e->getMessage());
                }
            }
            $this->assertSame(0, (int) $this->asUser($user, fn () => DB::connection('staff')->scalar('select count(*) from campaign_gifts(?)', [$campaign])), $user);
        }

        // a role that reads the books but may not see receipts gets the totals and no names
        $role = $this->owner()->table('roles')->where('church_id', Demo::CHURCH_A)->where('name', 'Pastor / Elder')->value('id');
        $this->owner()->table('role_permissions')->where('role_id', $role)->where('permission_code', 'receipts.view')->delete();
        try {
            $report = $this->report('pastor', $campaign);
            $this->assertFalse($report['names']);
            $this->assertNull($report['pledges']);
            $this->assertNull($report['other']);
            $this->assertEquals(4000, $report['totals']['received']);
            $this->assertSame(1, $report['totals']['pledges']);

            $this->signedIn('pastor')->get("/campaigns/{$campaign}")->assertOk()->assertSee($name)->assertSee('4,000.00')
                ->assertDontSee('Grace Mushi')->assertDontSee('Pledge by pledge')->assertSee('The names of pledgers and givers are left out');
            $text = $this->workbook($this->signedIn('pastor')->get("/campaigns/{$campaign}/download/xlsx")->assertOk()->baseResponse->getFile()->getPathname());
            $this->assertStringNotContainsString('Grace Mushi', $text);
        } finally {
            $this->owner()->table('role_permissions')->insert(['church_id' => Demo::CHURCH_A, 'role_id' => $role, 'permission_code' => 'receipts.view']);
        }

        // another church has no such campaign
        $this->signedIn('pastor', Demo::CHURCH_B)->get("/campaigns/{$campaign}")->assertNotFound();
        try {
            $this->asUser('admin-b', fn () => DatabaseFunction::call('campaign_report', [$campaign]), Demo::CHURCH_B);
            $this->fail('Another church read the campaign');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('That campaign is not in this church', $e->getMessage());
        }
    }
}
