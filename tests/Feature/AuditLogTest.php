<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Audit;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * The audit log screen: who added, changed or deleted what. The log is the
 * database's own (part 2); reading it needs 'audit.view', which the database
 * asks for on the table and in audit_trail (part 39).
 */
class AuditLogTest extends TestCase
{
    /** A draft budget entered, renamed and deleted: one line of each kind in the log. */
    private function makeHistory(string $first, string $second): string
    {
        $year = $this->owner()->table('fiscal_years')->where('church_id', Demo::CHURCH_A)->whereRaw('church_today(church_id) between start_date and end_date')->value('id');
        $id = $this->asUser('treasurer', fn () => DatabaseFunction::value('save_budget', [null, $year, $first, '[]']));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('save_budget', [$id, null, $second, '[]', 'For the audit test']));
        $this->asUser('treasurer', fn () => DatabaseFunction::call('delete_budget', [$id]));

        return $id;
    }

    public function test_only_those_who_may_view_the_audit_log_read_it(): void
    {
        $today = date('Y-m-d');
        $this->makeHistory('Audit a '.uniqid(), 'Audit b '.uniqid());

        foreach (['teller1', 'clerk', 'assistant', 'pastor'] as $user) {
            $this->signedIn($user)->get('/audit')->assertForbidden();
            $this->signedIn($user)->get("/audit/download/xlsx?from={$today}&to={$today}")->assertForbidden();
            // the table itself is closed to them, not only the screen
            $this->assertSame(0, (int) $this->asUser($user, fn () => DB::connection('staff')->table('audit_log')->count()), $user);
            try {
                $this->asUser($user, fn () => DatabaseFunction::call('audit_trail', [$today, $today]));
                $this->fail("{$user} read the audit log");
            } catch (DatabaseRefusal $e) {
                $this->assertStringContainsString('You do not have permission to see the audit log', $e->getMessage());
            }
        }
        foreach (['treasurer', 'admin'] as $user) {
            $this->signedIn($user)->get('/audit')->assertOk()->assertSee('Audit log');
            $this->assertGreaterThan(0, (int) $this->asUser($user, fn () => DB::connection('staff')->table('audit_log')->count()), $user);
        }
        // one church never reads another's log
        $this->assertSame(0, (int) $this->asUser('admin-b', fn () => DB::connection('staff')->table('audit_log')->where('church_id', Demo::CHURCH_A)->count(), Demo::CHURCH_B));
    }

    public function test_the_log_shows_who_did_what_and_what_a_change_was(): void
    {
        $first = 'Audit one '.uniqid();
        $second = 'Audit two '.uniqid();
        $id = $this->makeHistory($first, $second);
        $from = date('Y-m-d', strtotime('-1 day'));
        $to = date('Y-m-d', strtotime('+1 day'));

        $lines = collect($this->asUser('treasurer', fn () => DB::connection('staff')
            ->select('select * from audit_trail(?, ?, ?, null, null, ?)', [$from, $to, 'budgets', $id])));
        $this->assertSame(['DELETE', 'UPDATE', 'INSERT'], $lines->pluck('action')->all(), 'Newest first.');
        $this->assertSame(['Tumaini Treasurer'], $lines->pluck('user_name')->unique()->values()->all());
        $changed = json_decode($lines[1]->changed, true);
        $this->assertEquals(['old' => $first, 'new' => $second], $changed['name']);
        $this->assertEquals(['old' => null, 'new' => 'For the audit test'], $changed['notes']);
        $this->assertArrayNotHasKey('created_at', $changed, 'Only what changed, and no time stamps.');
        $this->assertNull($lines[0]->changed);

        // a password or a secret is never given, only that it changed
        $masked = json_decode((string) $this->owner()->scalar("select audit_changed('{\"password_hash\": \"a\", \"full_name\": \"A\"}', '{\"password_hash\": \"b\", \"full_name\": \"A\"}')"), true);
        $this->assertEquals(['password_hash' => ['old' => '***', 'new' => '***']], $masked);
        $this->assertSame('***', json_decode((string) $this->owner()->scalar("select audit_shown('{\"mfa_secret\": \"abc\", \"name\": \"N\"}')"), true)['mfa_secret']);

        try {
            $this->asUser('treasurer', fn () => DatabaseFunction::call('audit_trail', ['2024-01-01', $to]));
            $this->fail('More than a year of the log was given.');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('The audit log is shown for a year at most', $e->getMessage());
        }

        $this->onScreen('treasurer', function () use ($first, $second, $from, $to, $lines) {
            Livewire::test(Audit\Index::class)
                ->set('from', $from)->set('to', $to)
                ->set('table', 'budgets')->set('search', $second)
                ->assertSee('Tumaini Treasurer')->assertSee('Budget')->assertSee('Changed')->assertSee('Deleted')
                ->assertSee("name: {$first} → {$second}")
                ->assertDontSee('Before')
                ->call('toggle', $lines[1]->id)->assertSee('Before')->assertSee('After')->assertSee('For the audit test')
                ->call('toggle', $lines[1]->id)->assertDontSee('Before')
                ->set('action', 'INSERT')->assertDontSee("name: {$first}")
                ->set('search', 'nothing of this name anywhere')->assertSee('Nothing in the log for this choice.')
                ->set('user', 'not-a-user')->assertSet('user', '');
        });

        // the list is paged: older lines come when asked for
        $this->onScreen('treasurer', function () use ($to) {
            $screen = Livewire::test(Audit\Index::class)->set('from', date('Y-m-d', strtotime('-300 days')))->set('to', $to);
            if (substr_count($screen->html(), 'data-test="line"') === Audit\Index::STEP) {
                $screen->assertSee('Show older lines')->call('older')->assertSet('shown', 2 * Audit\Index::STEP);
                $this->assertGreaterThan(Audit\Index::STEP, substr_count($screen->html(), 'data-test="line"'));
            }
        });

        // the same lines as a file
        $excel = $this->signedIn('treasurer')->get("/audit/download/xlsx?from={$from}&to={$to}&table=budgets&search=".urlencode($second))->assertOk();
        $reader = new Reader;
        $reader->open($excel->baseResponse->getFile()->getPathname());
        $text = '';
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $text .= implode(' | ', array_map(fn ($v) => (string) $v, $row->toArray()))."\n";
            }
        }
        $reader->close();
        $this->assertStringContainsString('Tumaini Treasurer | Budget | '.$second, $text);
        $this->assertStringContainsString("name: {$first} → {$second}", $text);
        $pdf = $this->signedIn('treasurer')->get("/audit/download/pdf?from={$from}&to={$to}&table=budgets")->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
    }
}
