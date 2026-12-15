<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\GoLive;
use App\Livewire\Ledger;
use App\Livewire\Reports;
use Database\Seeders\DatabaseSeeder as Demo;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 5: going live and closing the month. Opening balances typed and signed
 * off by the Treasurer, the month close and the year end, the Treasurer report,
 * current balances, and the list of what a church needs before it starts.
 * Every step is the database's (part 31, and parts 16 and 21); these tests
 * drive the screens and then look at what the database recorded.
 *
 * Posted money cannot be deleted, so the tests work from the balances they find.
 */
class Phase5GoLiveTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private function account(string $name, string $church = Demo::CHURCH_A): string
    {
        return $this->owner()->table('money_accounts')->where('church_id', $church)->where('name', $name)->value('id');
    }

    private function fund(string $code, string $church = Demo::CHURCH_A): string
    {
        return $this->owner()->table('funds')->where('church_id', $church)->where('code', $code)->value('id');
    }

    private function fundHolds(string $code): float
    {
        return (float) $this->owner()->table('v_fund_balances')->where('fund_id', $this->fund($code))->value('balance');
    }

    private function accountHolds(string $name): float
    {
        return (float) $this->owner()->table('v_money_account_balances')->where('money_account_id', $this->account($name))->value('balance');
    }

    private function owed(string $code): float
    {
        return (float) $this->owner()->table('v_remittance_due')->where('fund_id', $this->fund($code))->value('amount_due');
    }

    private function statement(string $church = Demo::CHURCH_A): ?object
    {
        return $this->owner()->table('v_opening_balances')->where('church_id', $church)->first();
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

    public function test_the_treasurer_types_the_opening_balances_signs_them_off_and_reopens_them(): void
    {
        $safe = $this->account('Main safe');
        $drawer = $this->account('Cash drawer 1');
        $local = $this->fund('LOCAL');
        $building = $this->fund('BUILDING');
        $tithe = $this->fund('TITHE');
        $before = ['local' => $this->fundHolds('LOCAL'), 'building' => $this->fundHolds('BUILDING'), 'tithe' => $this->owed('TITHE'),
            'safe' => $this->accountHolds('Main safe'), 'drawer' => $this->accountHolds('Cash drawer 1')];

        // only those who type or sign off the opening balances open the screen; the database says the same
        $this->signedIn('teller1')->get('/opening-balances')->assertForbidden();
        $this->signedIn('assistant')->get('/opening-balances')->assertForbidden();
        $this->signedIn('admin')->get('/opening-balances')->assertForbidden();
        $this->refused('assistant', 'save_opening_balances', [date('Y-m-d'), '[]'], 'You do not have permission to type the opening balances');
        $this->signedIn('treasurer')->get('/opening-balances')->assertOk()->assertSee('Opening balances')->assertSee('Not typed yet');

        // typed wrong first: the building fund would take the safe below zero
        $this->onScreen('treasurer', function () use ($safe, $local, $building) {
            Livewire::test(Ledger\OpeningBalances::class)
                ->set("amounts.{$local}.{$safe}", '400,000')
                ->set("amounts.{$building}.{$safe}", 'lots')
                ->call('save')->assertHasErrors("amounts.{$building}.{$safe}")
                ->set("amounts.{$building}.{$safe}", '-900000')
                ->call('save')->assertHasNoErrors()->assertSee('saved as a draft')->assertSee('Draft')
                ->call('signOff')->assertSee('Main safe would start below zero');
        });
        $this->assertSame('draft', $this->statement()->status);
        $this->assertSame($before['local'], $this->fundHolds('LOCAL'), 'A draft is not in the ledger.');

        // typed right, and signed off in one go: what is on the screen is what goes into the ledger
        $this->onScreen('treasurer', function () use ($safe, $drawer, $local, $building, $tithe) {
            Livewire::test(Ledger\OpeningBalances::class)
                ->assertSet("amounts.{$building}.{$safe}", '-900,000.00')
                ->set("amounts.{$building}.{$safe}", '-25000')
                ->set("amounts.{$tithe}.{$safe}", '150000.50')
                ->set("amounts.{$local}.{$drawer}", '10000')
                ->set('notes', 'From the 2026 cash book')
                ->call('signOff')->assertHasNoErrors()->assertSee('signed off and in the ledger as entry')->assertSee('Signed off')
                ->assertDontSee('Save as a draft')->assertSee('Reopen the opening balances');
        });

        $statement = $this->statement();
        $this->assertSame('signed_off', $statement->status);
        $this->assertSame('Tumaini Treasurer', $statement->signed_off_by_name);
        $this->assertEqualsWithDelta(535000.50, (float) $statement->total_amount, 0.001);
        $this->assertEqualsWithDelta($before['local'] + 410000, $this->fundHolds('LOCAL'), 0.001);
        $this->assertEqualsWithDelta($before['building'] - 25000, $this->fundHolds('BUILDING'), 0.001, 'A fund may start below zero.');
        $this->assertEqualsWithDelta($before['tithe'] + 150000.50, $this->owed('TITHE'), 0.001, 'Tithe held at the start is owed to the conference.');
        $this->assertEqualsWithDelta($before['safe'] + 525000.50, $this->accountHolds('Main safe'), 0.001);
        $this->assertEqualsWithDelta($before['drawer'] + 10000, $this->accountHolds('Cash drawer 1'), 0.001);
        $entry = $this->owner()->table('journal_entries')->where('id', $statement->journal_entry_id)->first();
        $this->assertSame('opening_balance', $entry->source_type);
        $this->assertSame('posted', $entry->status);

        // signed off: no figure changes, and the entry is not reversed like a journal entry made by hand
        $this->refused('treasurer', 'save_opening_balances', [date('Y-m-d'), '[]'], 'The opening balances are signed off');
        $this->refused('treasurer', 'reverse_manual_entry', [$statement->journal_entry_id, 'not this way'], 'only by reopening the opening balances');

        // reopened with a reason: the entry is taken back and the figures can be corrected
        $this->onScreen('treasurer', function () use ($safe, $tithe) {
            Livewire::test(Ledger\OpeningBalances::class)
                ->call('reopen')->assertHasErrors('reopenReason')
                ->set('reopenReason', 'The tithe figure was last month\'s')
                ->call('reopen')->assertHasNoErrors()->assertSee('open again')->assertSee('Draft')
                ->assertSee('The tithe figure was last month')
                ->set("amounts.{$tithe}.{$safe}", '120000')
                ->call('signOff')->assertHasNoErrors()->assertSee('Signed off');
        });
        $statement = $this->statement();
        $this->assertSame('signed_off', $statement->status);
        $this->assertSame(2, (int) $statement->times_signed_off);
        $this->assertEqualsWithDelta($before['tithe'] + 120000, $this->owed('TITHE'), 0.001);
        $this->assertEqualsWithDelta($before['safe'] + 495000, $this->accountHolds('Main safe'), 0.001);
    }

    public function test_a_month_closes_after_its_last_sabbath_and_reopens_with_a_reason(): void
    {
        // The second demo church has no Treasurer. Its elder is given the role for this test.
        $church = Demo::CHURCH_B;
        $pastor = $this->userId('pastor');
        $role = $this->owner()->table('roles')->where('church_id', $church)->where('name', 'Treasurer')->value('id');

        $this->signedIn('pastor', $church)->get('/month-close')->assertForbidden();
        $this->owner()->insert('insert into church_user_roles (church_id, user_id, role_id) values (?, ?, ?)', [$church, $pastor, $role]);

        try {
            $year = $this->owner()->table('fiscal_years')->where('church_id', $church)->orderBy('start_date')->first();
            $months = $this->owner()->table('accounting_periods')->where('fiscal_year_id', $year->id)->orderBy('start_date')->get();
            [$first, $second] = [$months[0], $months[1]];
            $sabbath = date('Y-m-d', strtotime('last saturday', strtotime($first->end_date.' +1 day')));

            // the first month has ended, but its last Sabbath is not closed
            $this->signedIn('pastor', $church)->get('/month-close')->assertOk()->assertSee('Month close')
                ->assertSee('is not closed yet')->assertSee('Fiscal years');
            $this->onScreen('pastor', function () use ($first) {
                Livewire::test(Ledger\MonthClose::class)->call('close', $first->id)->assertSee('a month closes only after its last Sabbath is closed');
            }, $church);
            $this->assertSame('open', $this->owner()->table('accounting_periods')->where('id', $first->id)->value('status'));

            $this->asUser('pastor', fn () => DatabaseFunction::call('close_sabbath', [$sabbath]), $church);

            $this->onScreen('pastor', function () use ($first, $second, $year) {
                Livewire::test(Ledger\MonthClose::class)
                    ->set('closeNotes', 'Books agreed with the bank')
                    ->call('close', $first->id)->assertHasNoErrors()->assertSee('is closed. Nothing more is posted into it.')
                    ->assertSee('Books agreed with the bank')
                    // months close in order, and each after its own last Sabbath
                    ->call('close', $second->id)->assertSee('a month closes only after its last Sabbath is closed')
                    // a year closes once it has ended and every month of it is closed
                    ->call('closeYear', $year->id)->assertSee('has not ended yet')
                    // only with a reason
                    ->call('reopen', $first->id)->assertHasErrors('reopenReason');
            }, $church);

            $closed = $this->owner()->table('v_accounting_periods')->where('id', $first->id)->first();
            $this->assertSame('closed', $closed->status);
            $this->assertSame('Paulo Pastor', $closed->closed_by_name);
            $this->assertTrue((bool) $closed->can_reopen);
            $this->assertSame('sabbath_open', $this->owner()->table('v_accounting_periods')->where('id', $second->id)->value('close_blocker'));

            // nothing is posted into a closed month
            $this->refused('pastor', 'save_opening_balances', [$first->start_date, '[]'], 'is closed', $church);

            $this->onScreen('pastor', function () use ($first) {
                Livewire::test(Ledger\MonthClose::class)
                    ->set('reopenReason', 'A late invoice')
                    ->call('reopen', $first->id)->assertHasNoErrors()->assertSee('The month is open again')->assertSee('A late invoice')
                    ->call('close', $first->id)->assertSee('is closed. Nothing more is posted into it.');
            }, $church);

            $again = $this->owner()->table('accounting_periods')->where('id', $first->id)->first();
            $this->assertSame('closed', $again->status);
            $this->assertSame(2, (int) $again->times_closed);
        } finally {
            $this->owner()->delete('delete from church_user_roles where church_id = ? and user_id = ? and role_id = ?', [$church, $pastor, $role]);
        }
    }

    public function test_the_next_fiscal_year_is_in_place_before_the_first_of_january(): void
    {
        $this->artisan('fiscal-years:ensure')->assertSuccessful();

        $last = $this->owner()->table('fiscal_years')->where('church_id', Demo::CHURCH_A)->max('end_date');
        $today = (string) $this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]);
        $this->assertGreaterThan(date('Y-m-d', strtotime($today.' +92 days')), date('Y-m-d', strtotime($last.' +1 day')),
            'A church always has a fiscal year for the next three months.');

        // the month close screen lists the years, the coming one included when it is near
        $this->signedIn('treasurer')->get('/month-close')->assertOk()->assertSee('Fiscal years')
            ->assertSee($this->owner()->table('fiscal_years')->where('church_id', Demo::CHURCH_A)->orderBy('start_date')->value('name'));
    }

    public function test_the_treasurer_report_and_current_balances_agree_with_the_ledger(): void
    {
        $collectedBefore = $this->collectedThisPeriod('TITHE');
        $this->issueReceipt('teller1', self::GRACE, 40000, 'TITHE');

        $this->signedIn('teller1')->get('/reports/treasurer')->assertForbidden();
        $this->signedIn('teller1')->get('/reports/balances')->assertForbidden();
        $this->refused('teller1', 'treasurer_report', [date('Y-m-01'), date('Y-m-t')], 'You do not have permission to see the Treasurer report');

        // a period wide enough for the Sabbath this receipt is reported on
        [$from, $to] = $this->period();
        $funds = $this->owner()->table('v_fund_balances as b')->join('funds as f', 'f.id', '=', 'b.fund_id')
            ->where('b.church_id', Demo::CHURCH_A)->get(['f.code', 'f.fund_class', 'b.balance']);

        $this->onScreen('treasurer', function () use ($from, $to, $funds, $collectedBefore) {
            Livewire::withQueryParams(['from' => $from, 'to' => $to])->test(Reports\TreasurerReport::class)
                ->assertSee('A. Held for the conference')->assertSee('Total A + B')
                ->assertViewHas('all', fn ($all) => abs($all['held_at_end'] - $funds->sum('balance')) < 0.005
                    && abs($all['held_at_start'] + $all['collected'] - $all['paid_out'] + $all['other'] - $all['held_at_end']) < 0.005)
                ->assertViewHas('sections', function ($sections) use ($funds, $collectedBefore) {
                    $tithe = $sections[0]['funds']->firstWhere('code', 'TITHE');

                    return abs($sections[0]['total']['held_at_end'] - $funds->where('fund_class', 'conference')->sum('balance')) < 0.005
                        && abs($tithe['collected'] - $collectedBefore - 40000) < 0.005
                        && abs(array_sum($tithe['by_sabbath']) - $tithe['collected']) < 0.005;
                });
        });

        $this->onScreen('treasurer', function () use ($funds) {
            Livewire::test(Reports\CurrentBalances::class)
                ->assertSee('What each fund holds')->assertSee('Where the money is')->assertDontSee('differ by')
                ->assertViewHas('fundsTotal', fn ($total) => abs($total - $funds->sum('balance')) < 0.005)
                ->assertViewHas('accountsTotal', fn ($total) => abs($total - $funds->sum('balance')) < 0.005)
                // a day before the church had anything
                ->set('date', '2026-01-01')
                ->assertViewHas('fundsTotal', fn ($total) => abs($total) < 0.005);
        });

        $this->signedIn('treasurer')->get('/reports/treasurer')->assertOk()->assertSee('Treasurer report');
        $this->signedIn('pastor')->get('/reports/balances')->assertOk()->assertSee('Current balances');
    }

    /** From the first day of this month to four weeks from now: the Sabbaths that today's postings are reported on. */
    private function period(): array
    {
        $today = (string) $this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]);

        return [substr($today, 0, 8).'01', date('Y-m-d', strtotime($today.' +28 days'))];
    }

    private function collectedThisPeriod(string $code): float
    {
        [$from, $to] = $this->period();

        return (float) $this->owner()->scalar(
            "select coalesce(sum(l.credit - l.debit), 0) from journal_lines l
               join journal_entries e on e.id = l.entry_id and e.status = 'posted' and e.source_type in ('receipt', 'receipt_void')
               join ledger_accounts a on a.id = l.account_id and a.account_type <> 'asset'
              where l.fund_id = ? and e.report_date between ? and ?", [$this->fund($code), $from, $to]
        );
    }

    public function test_the_ready_to_start_list_shows_what_is_still_open(): void
    {
        $this->signedIn('teller1')->get('/go-live')->assertForbidden();
        $this->refused('teller1', 'go_live_status', [], 'You do not have permission to see how ready the church is to start');

        // a user who has not set a password yet is named
        $this->owner()->update('update users set password_hash = null where id = ?', [$this->userId('clerk')]);

        $this->onScreen('admin', function () {
            Livewire::test(GoLive::class)
                ->assertSee('Ready to start')->assertSee('No password yet: Kelvin Clerk.')
                ->assertSee('Some lines are still open.')
                ->assertViewHas('status', fn ($status) => $status['people'] > 0 && $status['fiscal_year'] !== null && $status['safes'] === 1)
                ->assertViewHas('ready', false);
        });

        // the second church has typed no opening balances
        $this->signedIn('admin-b', Demo::CHURCH_B)->get('/go-live')->assertOk()->assertSee('Not typed yet.');
    }

    public function test_a_church_that_starts_with_nothing_is_signed_off_with_no_balances(): void
    {
        $church = Demo::CHURCH_B;
        $pastor = $this->userId('pastor');
        $role = $this->owner()->table('roles')->where('church_id', $church)->where('name', 'Treasurer')->value('id');
        $safe = $this->account('Main safe', $church);
        $local = $this->fund('LOCAL', $church);
        $entries = fn () => $this->owner()->table('journal_entries')->where('church_id', $church)->count();
        $before = $entries();

        $this->refused('pastor', 'sign_off_nil_opening_balances', [date('Y-m-d')], 'You do not have permission to sign off the opening balances', $church);
        $this->owner()->insert('insert into church_user_roles (church_id, user_id, role_id) values (?, ?, ?)', [$church, $pastor, $role]);

        try {
            $this->onScreen('pastor', function () use ($local, $safe) {
                Livewire::test(Ledger\OpeningBalances::class)
                    ->assertSee('The church starts with no balances')
                    // with a figure on the screen the choice is not offered, and the step refuses it
                    ->set("amounts.{$local}.{$safe}", '5000')->assertDontSee('The church starts with no balances')
                    ->call('signOffNil')->assertSee('Figures are typed in the opening balances')
                    ->set("amounts.{$local}.{$safe}", '')
                    ->call('signOffNil')->assertHasNoErrors()->assertSee('the church starts with no balances.')
                    ->assertSee('Reopen the opening balances')->assertDontSee('as entry');
            }, $church);

            $statement = $this->statement($church);
            $this->assertSame('signed_off', $statement->status);
            $this->assertTrue((bool) $statement->nil_balances);
            $this->assertSame($before, $entries(), 'Nothing is posted.');
            $this->signedIn('admin-b', $church)->get('/go-live')->assertOk()->assertSee('The church starts with no balances as at');

            // reopened, figures can be typed after all
            $this->onScreen('pastor', function () {
                Livewire::test(Ledger\OpeningBalances::class)
                    ->set('reopenReason', 'There was cash after all')->call('reopen')->assertHasNoErrors()
                    ->assertSee('Type the figures, or sign off again.')->assertSee('Draft');
            }, $church);
            $this->assertFalse((bool) $this->statement($church)->nil_balances);
            $this->assertSame($before, $entries(), 'There was nothing to take back.');
        } finally {
            $this->owner()->delete('delete from church_user_roles where church_id = ? and user_id = ? and role_id = ?', [$church, $pastor, $role]);
        }
    }

    public function test_the_menu_leads_to_the_phase_5_screens(): void
    {
        $this->signedIn('treasurer')->get('/')->assertOk()
            ->assertSee(route('opening-balances'))->assertSee(route('month-close'))
            ->assertSee(route('reports.treasurer'))->assertSee(route('reports.balances'))->assertSee(route('go-live'));
        $this->signedIn('teller1')->get('/')->assertOk()
            ->assertDontSee(route('opening-balances'))->assertDontSee(route('month-close'))->assertDontSee(route('go-live'));
        $this->signedIn('admin')->get('/')->assertOk()
            ->assertSee(route('go-live'))->assertDontSee(route('opening-balances'))->assertDontSee(route('month-close'));
    }
}
