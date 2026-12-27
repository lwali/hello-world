<?php

namespace Tests\Feature;

use App\Auth\Permissions;
use App\Conference\Conferences;
use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Platform;
use App\Tenancy\ChurchContext;
use Closure;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 8: the conference's reports across its churches (part 43). The demo
 * conference has both demo churches and one conference user, who is a user of
 * no church. The figures are the database's; these tests compare them with
 * each church's own ledger and check that nobody else reads them and that no
 * giver or local fund ever shows.
 */
class Phase8ConferenceReportsTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    /** A period that holds today's receipts whatever day the test runs. */
    private function period(): array
    {
        return [date('Y-m-d', strtotime('-20 days')), date('Y-m-d', strtotime('+8 days'))];
    }

    /** Work as a user in a church, or (null) in none, as a conference user does. */
    private function as(string $user, ?string $church, Closure $work): mixed
    {
        app(Permissions::class)->forget();
        app(Conferences::class)->forget();

        return app(ChurchContext::class)->run($church, $this->userId($user), $work);
    }

    private function report(string $call, array $arguments, string $user = 'conference'): array
    {
        return json_decode((string) $this->as($user, null, fn () => DB::connection('staff')->scalar("select {$call}", $arguments)), true);
    }

    private function refused(string $user, ?string $church, string $function, array $arguments, string $because): void
    {
        try {
            $this->as($user, $church, fn () => DatabaseFunction::call($function, $arguments));
            $this->fail("{$user} was allowed {$function}");
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString($because, $e->getMessage());
        }
    }

    private function church(array $report, string $churchId): array
    {
        return collect($report['churches'])->firstWhere('church_id', $churchId);
    }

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

    private function asConference(): static
    {
        app(Conferences::class)->forget();

        return $this->signedIn('conference', null);
    }

    // ---- tests -----------------------------------------------------------------

    public function test_a_conference_user_needs_no_church_and_nobody_else_opens_the_reports(): void
    {
        [$from, $to] = $this->period();

        // a user of no church gets the frame, with the conference's page and nothing of a church
        $this->asConference()->get('/')->assertOk()->assertSee('You are signed in as a conference user')
            ->assertSee('Conference reports')->assertSee('Demo Conference')->assertDontSee('Receipts')->assertDontSee('Churches and subscriptions');
        $this->asConference()->get('/conference')->assertOk()
            ->assertSeeInOrder(['Tithe and offerings by church', 'Remittances by church', 'Goals by church', 'Membership by church'])
            ->assertSee('Mikocheni SDA (demo)')->assertSee('Second Church (demo)');
        $this->asConference()->get('/people')->assertForbidden();
        $this->asConference()->get('/reports')->assertForbidden();
        $this->asConference()->get('/platform/conferences')->assertForbidden();

        // a church's own people do not open them: not the Treasurer, not the platform admin
        app(Conferences::class)->forget();
        $this->signedIn('treasurer')->get('/')->assertOk()->assertDontSee('Conference reports');
        $this->signedIn('treasurer')->get('/conference')->assertForbidden();
        $this->signedIn('treasurer')->get('/conference/giving/download/pdf?org='.Demo::CONFERENCE."&from={$from}&to={$to}")->assertForbidden();
        $this->signedIn('platform', null)->get('/conference')->assertForbidden();
        foreach (['conference_giving_report', 'conference_remittance_report', 'conference_membership_report'] as $function) {
            $this->refused('treasurer', Demo::CHURCH_A, $function, [Demo::CONFERENCE, $from, $to], 'You are not a conference user of this conference');
        }
        $this->refused('platform', null, 'conference_goals_by_church', [Demo::CONFERENCE, $to], 'You are not a conference user of this conference');
        $this->refused('admin', Demo::CHURCH_A, 'conference_frame', [Demo::CONFERENCE], 'You are not a conference user of this conference');
        $this->assertSame([], $this->as('treasurer', Demo::CHURCH_A, fn () => DB::connection('staff')->select('select * from my_organizations()')));

        // the conference user reads through the reports only: a church's own tables show them nothing
        $this->issueReceipt('teller1', self::GRACE, 1000, 'TITHE');
        foreach (['receipts', 'people', 'journal_lines', 'payments', 'conference_goals', 'money_accounts'] as $table) {
            $this->assertSame(0, $this->as('conference', null, fn () => DB::connection('staff')->table($table)->count()), "A conference user read {$table}.");
        }

        // only a platform admin names a conference user, and only through the step
        $this->refused('admin', Demo::CHURCH_A, 'add_organization_user', [Demo::CONFERENCE, $this->userId('admin')], 'Only a platform admin can name a conference');
        $this->refused('conference', null, 'add_organization_user', [Demo::CONFERENCE, $this->userId('teller1')], 'Only a platform admin can name a conference');
        $this->refused('conference', null, 'end_organization_user', [Demo::CONFERENCE, $this->userId('conference')], 'Only a platform admin');
        try {
            $this->as('platform', null, fn () => DB::connection('staff')->table('organization_users')->insert(['organization_id' => Demo::CONFERENCE, 'user_id' => $this->userId('admin')]));
            $this->fail('A conference user was written by hand');
        } catch (QueryException $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }

        // the church sees who looks
        $this->signedIn('admin')->get('/settings')->assertOk()->assertSee('Consolata Conference (Demo Conference)');
    }

    public function test_the_figures_are_each_churchs_own_ledger_and_name_no_giver_and_no_local_fund(): void
    {
        [$from, $to] = $this->period();
        $db = $this->owner();
        $before = $this->report('conference_giving_report(?, ?, ?)', [Demo::CONFERENCE, $from, $to]);
        $tithers = (int) $this->church($this->report('conference_membership_report(?, ?, ?)', [Demo::CONFERENCE, $from, $to]), Demo::CHURCH_A)['tithe_givers'];

        $this->issueReceipt('teller1', self::GRACE, 70000, 'TITHE');
        $this->issueReceipt('teller1', self::GRACE, 25000, 'BUILDING');       // the church's own: never the conference's business

        // tithe and offerings by church
        $giving = $this->report('conference_giving_report(?, ?, ?)', [Demo::CONFERENCE, $from, $to]);
        $a = $this->church($giving, Demo::CHURCH_A);
        $this->assertSame(['Mikocheni SDA (demo)', 'Second Church (demo)'], array_column($giving['churches'], 'name'));
        $this->assertEqualsWithDelta(70000, $a['collected']['TITHE'] - ($this->church($before, Demo::CHURCH_A)['collected']['TITHE'] ?? 0), 0.001);
        $this->assertEqualsWithDelta(70000, $a['total'] - $this->church($before, Demo::CHURCH_A)['total'], 0.001, 'The building fund is not the conference\'s.');
        // the church's own funds are one total, whichever fund the money was for
        $this->assertEqualsWithDelta(25000, $a['local'] - $this->church($before, Demo::CHURCH_A)['local'], 0.001);
        $this->assertEqualsWithDelta(array_sum(array_column($giving['churches'], 'local')), array_sum(array_column($giving['months'], 'local')), 0.001);
        $this->assertSame('TITHE', $giving['funds'][0]['code']);
        $this->assertNotContains('BUILDING', array_column($giving['funds'], 'code'));
        $this->assertNotContains('LOCAL', array_column($giving['funds'], 'code'));
        $this->assertEqualsWithDelta(array_sum(array_column($giving['churches'], 'total')), array_sum(array_column($giving['months'], 'total')), 0.001);
        // the same figure the church itself sees on its Conference goals page
        $year = $db->table('fiscal_years')->where('church_id', Demo::CHURCH_A)->whereRaw('church_today(church_id) between start_date and end_date')->first();
        $own = json_decode((string) $this->as('treasurer', Demo::CHURCH_A, fn () => DB::connection('staff')->scalar('select conference_goals_report(?)', [$year->id])), true);
        $ownTithe = collect($own['funds'])->firstWhere('code', 'TITHE');

        // goals by church: the goal the church typed, against the same collection
        $tithe = $db->table('funds')->where('church_id', Demo::CHURCH_A)->where('code', 'TITHE')->value('id');
        $this->as('treasurer', Demo::CHURCH_A, fn () => DatabaseFunction::call('save_conference_goals', [$year->id, json_encode([['fund_id' => $tithe, 'amount' => 2400000]])]));
        $goals = $this->report('conference_goals_by_church(?)', [Demo::CONFERENCE]);
        $mine = $this->church($goals, Demo::CHURCH_A)['funds']['TITHE'];
        $this->assertEqualsWithDelta(2400000, $mine['goal'], 0.001);
        $this->assertEqualsWithDelta((float) $ownTithe['collected'], $mine['collected'], 0.001);
        $again = json_decode((string) $this->as('treasurer', Demo::CHURCH_A, fn () => DB::connection('staff')->scalar('select conference_goals_report(?)', [$year->id])), true);
        $this->assertEqualsWithDelta((float) collect($again['funds'])->firstWhere('code', 'TITHE')['goal_to_date'], $mine['goal_to_date'], 0.001);
        $this->assertNull($this->church($goals, Demo::CHURCH_B)['funds']['TITHE']['goal'], 'The second church typed no goal.');

        // remittances: what the church's own Remittance page says it owes, and figures that add up
        $remittances = $this->report('conference_remittance_report(?, ?, ?)', [Demo::CONFERENCE, $from, $to]);
        $r = $this->church($remittances, Demo::CHURCH_A);
        $this->assertEqualsWithDelta((float) $db->table('v_remittance_due')->where('church_id', Demo::CHURCH_A)->sum('amount_due'), $r['owed_end'], 0.001);
        $this->assertEqualsWithDelta($r['owed_end'], $r['owed_start'] + $r['collected'] - $r['remitted'] + $r['other'], 0.001);
        $this->assertGreaterThanOrEqual(70000, $r['collected']);

        // membership: numbers only
        $membership = $this->report('conference_membership_report(?, ?, ?)', [Demo::CONFERENCE, $from, $to]);
        $m = $this->church($membership, Demo::CHURCH_A);
        $this->assertSame($db->table('people')->where('church_id', Demo::CHURCH_A)->where('membership_status', 'member')->where('is_archived', false)->count(), $m['members']);
        $this->assertGreaterThanOrEqual(max(1, $tithers), $m['tithe_givers']);
        $this->assertSame($db->table('membership_events')->where('church_id', Demo::CHURCH_A)->where('event_type', 'transfer_out')->whereBetween('event_date', [$from, $to])->count(), $m['transfers_out']);

        // nothing the conference reads names a giver or a fund of the church's own
        $all = json_encode([$giving, $goals, $remittances, $membership, $this->report('conference_frame(?)', [Demo::CONFERENCE])]);
        foreach (['Mushi', 'Grace', 'BUILDING', 'Building', 'LOCAL', 'receipt_number', 'person_id'] as $never) {
            $this->assertStringNotContainsString($never, $all);
        }

        // the period is checked like any report's
        $this->refused('conference', null, 'conference_giving_report', [Demo::CONFERENCE, $to, $from], 'Give the period of the report');
        $this->refused('conference', null, 'conference_membership_report', [Demo::CONFERENCE, '2025-01-01', $to], 'A report covers a year at most');
    }

    public function test_each_report_opens_on_the_screen_and_downloads_as_excel_and_pdf(): void
    {
        [$from, $to] = $this->period();
        $this->issueReceipt('teller1', self::GRACE, 30000, 'TITHE');
        $query = '?org='.Demo::CONFERENCE."&from={$from}&to={$to}";

        foreach (['giving' => ['Tithe and offerings by church', 'own funds'], 'remittances' => ['Remittances by church', 'Owed at the end'],
            'goals' => ['Goals by church', 'Goal to date'], 'membership' => ['Membership by church', 'People who returned tithe']] as $key => [$title, $inside]) {
            // the goals are read as at one day, and a church has them for a fiscal year it has opened:
            // in the last days of a year the end of the period is already in the next one
            $query = '?org='.Demo::CONFERENCE."&from={$from}&to=".($key === 'goals' ? date('Y-m-d') : $to);
            $this->asConference()->get("/conference/{$key}{$query}")->assertOk()
                ->assertSee($title)->assertSee($inside)->assertSee('Demo Conference')->assertSee('Mikocheni SDA (demo)')
                ->assertDontSee('Grace Mushi')->assertDontSee('Building fund');

            $excel = $this->asConference()->get("/conference/{$key}/download/xlsx{$query}")->assertOk();
            $sheet = $this->workbook($excel->baseResponse->getFile()->getPathname());
            $this->assertStringContainsString('Mikocheni SDA (demo)', $sheet);
            $this->assertStringNotContainsString('Mushi', $sheet);

            $pdf = $this->asConference()->get("/conference/{$key}/download/pdf{$query}")->assertOk();
            $this->assertStringStartsWith('%PDF', (string) file_get_contents($pdf->baseResponse->getFile()->getPathname()));
        }

        $this->asConference()->get('/conference/no-such-report')->assertNotFound();
        // another conference's reports are not opened by changing the address
        $other = (string) Str::uuid();
        $this->owner()->insert("insert into organizations (id, level, name) values (?, 'conference', ?)", [$other, 'Other Conference '.Str::random(4)]);
        $this->asConference()->get("/conference/giving/download/xlsx?org={$other}&from={$from}&to={$to}")->assertForbidden();
        $this->refused('conference', null, 'conference_giving_report', [$other, $from, $to], 'You are not a conference user of this conference');
        $this->asConference()->get("/conference/giving?org={$other}")->assertOk()->assertSee('Demo Conference');
    }

    public function test_the_platform_admin_names_conference_users_and_a_pastor_for_his_district(): void
    {
        [$from, $to] = $this->period();
        $db = $this->owner();
        $tag = Str::lower(Str::random(5));
        $pastor = $this->userId('pastor');

        try {
            // an existing login (a pastor who is a user of two churches) is given the conference's reports
            $this->onScreen('platform', fn () => Livewire::test(Platform\Conferences::class)
                ->assertSee('Demo Conference')->assertSee('Consolata Conference')
                ->set('conferenceId', Demo::CONFERENCE)->set('username', 'pastor')
                ->call('addUser')->assertHasNoErrors()->assertSee('already has a login')
                ->call('addUser')->assertHasErrors('username')
                ->set('username', 'pastor')->call('addUser')->assertHasErrors('database')->assertSee('is already a user of Demo Conference'), null);
            app(Conferences::class)->forget();
            $this->signedIn('pastor')->get('/')->assertOk()->assertSee('Conference reports');
            $this->signedIn('pastor')->get('/conference')->assertOk()->assertSee('Mikocheni SDA (demo)')->assertSee('Second Church (demo)');

            // ending it closes the reports at once
            $this->onScreen('platform', fn () => Livewire::test(Platform\Conferences::class)
                ->call('endAccess', Demo::CONFERENCE, $pastor)->assertHasNoErrors()->assertSee('no longer sees'), null);
            app(Conferences::class)->forget();
            $this->signedIn('pastor')->get('/conference')->assertForbidden();
            $this->refused('pastor', Demo::CHURCH_A, 'conference_giving_report', [Demo::CONFERENCE, $from, $to], 'You are not a conference user');

            // a new person gets a login and the link to set their own password
            $this->onScreen('platform', fn () => Livewire::test(Platform\Conferences::class)
                ->set('conferenceId', Demo::CONFERENCE)->set('username', 'conf-'.$tag)
                ->call('addUser')->assertHasErrors('fullName')
                ->set('fullName', 'Tabitha Treasurer-'.$tag)->set('email', "conf-{$tag}@example.org")
                ->call('addUser')->assertHasNoErrors()->assertSee('Pass this link to')->assertSee('/password/set/'), null);
            $new = $db->table('users')->where('username', 'conf-'.$tag)->first();
            $this->assertNull($new->password_hash);
            $this->assertTrue($db->table('organization_users')->where('user_id', $new->id)->where('organization_id', Demo::CONFERENCE)->value('is_active'));

            // a district of the conference with one church: the pastor named for it sees that church only
            $this->onScreen('platform', fn () => Livewire::test(Platform\Conferences::class)
                ->set('newLevel', 'district')->set('newName', 'District '.$tag)
                ->call('addConference')->assertHasErrors('newParent')
                ->set('newParent', Demo::CONFERENCE)->call('addConference')->assertHasNoErrors()->assertSee('The district was added'), null);
            $district = $db->table('organizations')->where('name', 'District '.$tag)->first();
            $this->assertSame(['district', Demo::CONFERENCE], [$district->level, $district->parent_id]);
            $this->onScreen('platform', fn () => Livewire::test(Platform\Conferences::class)
                ->call('putInDistrict', $district->id)->assertHasErrors("churchFor.{$district->id}")
                ->set("churchFor.{$district->id}", Demo::CHURCH_B)->call('putInDistrict', $district->id)->assertHasNoErrors()
                ->assertSee('The church is in the district.')
                ->set('conferenceId', $district->id)->set('username', 'pastor')->call('addUser')->assertHasNoErrors(), null);
            $this->assertSame($district->id, $db->table('churches')->where('id', Demo::CHURCH_B)->value('district_id'));

            app(Conferences::class)->forget();
            // (signed in to the second church, so the frame does not name the first)
            $this->signedIn('pastor', Demo::CHURCH_B)->get('/conference')->assertOk()->assertSee('District '.$tag)
                ->assertSee('Second Church (demo)')->assertDontSee('Mikocheni SDA (demo)');
            $giving = $this->report('conference_giving_report(?, ?, ?)', [$district->id, $from, $to], 'pastor');
            $this->assertSame(['Second Church (demo)'], array_column($giving['churches'], 'name'));
            $this->refused('pastor', null, 'conference_giving_report', [Demo::CONFERENCE, $from, $to], 'You are not a conference user');
            // the conference's own user still sees every church, and may open the district by itself
            $this->assertCount(2, $this->report('conference_giving_report(?, ?, ?)', [Demo::CONFERENCE, $from, $to])['churches']);
            $this->assertCount(1, $this->report('conference_giving_report(?, ?, ?)', [$district->id, $from, $to])['churches']);

            // the steps are the platform admin's, and a district holds churches of its own conference
            $this->refused('admin', Demo::CHURCH_A, 'set_church_district', [Demo::CHURCH_A, $district->id], 'Only a platform admin can put a church in a district');
            $elsewhere = (string) Str::uuid();
            $db->insert("insert into organizations (id, level, name) values (?, 'district', ?)", [$elsewhere, 'Elsewhere '.$tag]);
            $this->refused('platform', null, 'set_church_district', [Demo::CHURCH_A, $elsewhere], 'is a district of another conference');
        } finally {
            $db->update('update churches set district_id = null where id = ?', [Demo::CHURCH_B]);
            $db->delete('delete from organization_users where user_id <> ?', [$this->userId('conference')]);
            app(Conferences::class)->forget();
        }
    }
}
