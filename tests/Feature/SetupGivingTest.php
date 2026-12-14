<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Livewire\Collections;
use App\Livewire\Settings;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The giving setup of a church (part 47): its kinds of giving, its funds and
 * how each giving is shared out. The Administrator changes them, the database
 * checks every change, and a receipt already issued keeps the shares of its day.
 */
class SetupGivingTest extends TestCase
{
    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private function today(): string
    {
        return $this->owner()->scalar('select church_today(?)', [Demo::CHURCH_A]);
    }

    private function fund(string $code, string $church = Demo::CHURCH_A): ?object
    {
        return $this->owner()->table('funds')->where('church_id', $church)->where('code', $code)->first();
    }

    private function giving(string $code): ?object
    {
        return $this->owner()->table('giving_categories')->where('church_id', Demo::CHURCH_A)->where('code', $code)->first();
    }

    private function account(string $tag): string
    {
        return (string) $this->owner()->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('system_tag', $tag)->value('id');
    }

    /** The shares of a giving as "CODE percentage from to" lines, oldest first. */
    private function shares(string $giving): array
    {
        return array_map(fn ($row) => trim("{$row->code} ".(float) $row->percentage." {$row->effective_from} {$row->effective_to}"), $this->owner()->select(
            'select f.code, s.percentage, s.effective_from, s.effective_to from giving_category_allocations s join funds f on f.id = s.fund_id
              where s.category_id = ? order by s.effective_from, s.sort_order', [$giving]
        ));
    }

    private function refused(string $user, \Closure $work, string $why, string $church = Demo::CHURCH_A): void
    {
        try {
            $this->asUser($user, $work, $church);
            $this->fail("Not refused: {$why}");
        } catch (\Throwable $e) {
            str_starts_with($why, '/')
                ? $this->assertMatchesRegularExpression($why, $e->getMessage())
                : $this->assertStringContainsString($why, $e->getMessage());
        }
    }

    public function test_the_administrator_keeps_the_giving_setup_and_nobody_else(): void
    {
        // every church's Administrator has the permission, a new church's too; the Treasurer does not
        foreach ([Demo::CHURCH_A, Demo::CHURCH_B] as $church) {
            $roles = $this->owner()->table('role_permissions as p')->join('roles as r', 'r.id', '=', 'p.role_id')
                ->where('p.church_id', $church)->where('p.permission_code', 'giving.setup')->pluck('r.name')->all();
            $this->assertSame(['Administrator'], $roles);
        }

        $this->signedIn('admin')->get('/')->assertSee('Giving setup');
        $this->signedIn('admin')->get('/settings/giving')->assertOk()
            ->assertSee('Kinds of giving and their shares')->assertSee('Combined offering')
            ->assertSee('58% Conference offerings / Sadaka za Konferensi, 42% Local church budget')->assertSee('Building fund');

        // the Treasurer (and the Auditor) may look, with 'giving.view' (part 48), and change nothing
        $viewers = $this->owner()->table('role_permissions as p')->join('roles as r', 'r.id', '=', 'p.role_id')
            ->where('p.church_id', Demo::CHURCH_A)->where('p.permission_code', 'giving.view')->orderBy('r.name')->pluck('r.name')->all();
        $this->assertSame(['Auditor', 'Treasurer'], $viewers);
        $this->signedIn('treasurer')->get('/')->assertSee('Giving setup');
        $this->signedIn('treasurer')->get('/settings/giving')->assertOk()->assertSee('Combined offering')->assertSee('You can look at this setup')
            ->assertDontSee('Add a giving')->assertDontSee('Add a fund')->assertDontSee('Change the shares');
        $this->onScreen('treasurer', fn () => Livewire::test(Settings\Giving::class)->call('openGiving', 'new')->assertForbidden());
        $this->onScreen('treasurer', fn () => Livewire::test(Settings\Giving::class)->call('saveShares')->assertForbidden());

        foreach (['assistant', 'teller1', 'clerk', 'pastor'] as $user) {
            $this->signedIn($user)->get('/')->assertDontSee('Giving setup');
            $this->signedIn($user)->get('/settings/giving')->assertForbidden();
        }

        // the database refuses the Treasurer, whatever a screen shows
        $local = $this->fund('LOCAL');
        $combined = $this->giving('COMBINED');
        $this->refused('treasurer', fn () => DB::connection('staff')->table('funds')->where('id', $local->id)->update(['name' => 'Mine']),
            'You do not have permission to add or change a fund');
        $this->refused('treasurer', fn () => DB::connection('staff')->table('giving_categories')->where('id', $combined->id)->update(['name' => 'Mine']),
            'You do not have permission to add or change a kind of giving');
        $this->refused('treasurer', fn () => DatabaseFunction::call('set_giving_split', [$combined->id, json_encode([['fund_id' => $local->id, 'percentage' => 100]])]),
            'You do not have permission to change how a giving is shared out');

        // the Administrator changes the shares with the step only, and only in their own church
        $this->refused('admin', fn () => DB::connection('staff')->table('giving_category_allocations')->where('category_id', $combined->id)->update(['percentage' => 50]),
            'How a giving is shared out is changed with its step');
        $this->refused('admin-b', fn () => DatabaseFunction::call('set_giving_split', [$combined->id, json_encode([['fund_id' => $local->id, 'percentage' => 100]])]),
            'That giving was not found', Demo::CHURCH_B);

        // nothing is deleted, and a code or a fund's kind never changes
        $this->refused('admin', fn () => DB::connection('staff')->table('funds')->where('id', $local->id)->delete(), 'A fund is not deleted');
        $this->refused('admin', fn () => DB::connection('staff')->table('giving_categories')->where('id', $combined->id)->delete(), 'A giving is not deleted');
        $this->refused('admin', fn () => DB::connection('staff')->table('funds')->where('id', $local->id)->update(['code' => 'OTHER']), 'A fund keeps its code and its kind');
        $this->refused('admin', fn () => DB::connection('staff')->table('funds')->where('id', $local->id)->update(['fund_class' => 'conference']), 'A fund keeps its code and its kind');
        $this->refused('admin', fn () => DB::connection('staff')->table('giving_categories')->where('id', $combined->id)->update(['code' => 'OTHER']), 'A giving keeps its code');

        // a fund a giving in use shares money to stays in use
        $this->refused('admin', fn () => DB::connection('staff')->table('funds')->where('id', $local->id)->update(['is_active' => false]), '/still holds money|change its shares first/');
    }

    public function test_a_fund_and_a_giving_are_added_and_the_shares_are_dated(): void
    {
        $code = 'T'.strtoupper(Str::random(7));
        $today = $this->today();
        $tomorrow = Carbon::parse($today)->addDay()->toDateString();

        // a fund of the church's own, on an income account; a conference account is refused for it
        $this->onScreen('admin', fn () => Livewire::test(Settings\Giving::class)
            ->call('openFund', 'new')->assertSee('Add a fund')
            ->set('f.code', strtolower($code))->set('f.name', "Youth camp {$code}")->set('f.fund_class', 'local_restricted')
            ->set('f.default_account_id', $this->account('due_conference_other'))
            ->call('saveFund')->assertHasErrors('database')->assertSee('is recorded on an income account')
            ->set('f.default_account_id', $this->account('income_departments'))
            ->call('saveFund')->assertHasNoErrors()->assertSee('The fund was saved.')->assertSee("Youth camp {$code}"));
        $fund = $this->fund($code);
        $this->assertNotNull($fund, 'the code is kept in capitals');
        $this->assertSame('local_restricted', $fund->fund_class);

        // a giving that all goes to it, from the start
        $this->onScreen('admin', fn () => Livewire::test(Settings\Giving::class)
            ->call('openGiving', 'new')
            ->set('g.code', $code)->set('g.name', "Youth camp offering {$code}")->set('g.kind', 'offering')
            ->call('saveGiving')->assertHasErrors('g.fund_id')
            ->set('g.fund_id', $fund->id)
            ->call('saveGiving')->assertHasNoErrors()->assertSee('The giving was added.')
            ->call('openGiving', 'new')->set('g.code', $code)->set('g.name', 'Again')->set('g.fund_id', $fund->id)
            ->call('saveGiving')->assertHasErrors('database')->assertSee("Another giving already has the code {$code}"));
        $giving = $this->giving($code);
        $this->assertSame(["{$code} 100 2000-01-01"], $this->shares($giving->id));

        // no receipt yet: the shares are simply replaced. They must add up to 100, each fund once.
        $local = $this->fund('LOCAL');
        $conference = $this->fund('CONF_OFF');
        $this->onScreen('admin', fn () => Livewire::test(Settings\Giving::class)
            ->call('openShares', $giving->id)->assertSee("Shares of Youth camp offering {$code}")->assertSee('No receipt was issued for this giving yet')
            ->assertSet('lines.0.fund', $fund->id)->assertSet('lines.0.percentage', '100')
            ->set('lines.0.percentage', '60')->call('addLine')->set('lines.1.fund', $local->id)->set('lines.1.percentage', '30')
            ->call('saveShares')->assertHasErrors('database')->assertSee('The shares add up to 90 percent')
            ->set('lines.1.fund', $fund->id)->set('lines.1.percentage', '40')
            ->call('saveShares')->assertHasErrors('database')->assertSee('is named twice')
            ->set('lines.1.fund', $conference->id)->set('lines.1.account', $this->account('income_other'))
            ->call('saveShares')->assertHasErrors('database')->assertSee('Money held for the conference')
            ->set('lines.1.fund', $local->id)->assertSet('lines.1.account', '')
            ->call('saveShares')->assertHasNoErrors()->assertSee('The shares were saved.')
            ->assertSee("60% Youth camp {$code}, 40% Local church budget"));
        $this->assertSame(["{$code} 60 2000-01-01", 'LOCAL 40 2000-01-01'], $this->shares($giving->id));

        // a receipt of 10,000 is posted 6,000 and 4,000
        $this->onScreen('teller1', fn () => Livewire::test(Collections\Desk::class)->call('pick', self::GRACE)
            ->set('lines.0.category', $giving->id)->set('lines.0.amount', '10000')->call('issue')->assertHasNoErrors());
        $posted = fn () => array_map(fn ($row) => "{$row->code} ".(float) $row->credit, $this->owner()->select(
            'select f.code, l.credit from receipt_lines rl join receipts r on r.id = rl.receipt_id
               join journal_lines l on l.entry_id = r.journal_entry_id and l.credit > 0 join funds f on f.id = l.fund_id
              where rl.category_id = ? order by l.line_no', [$giving->id]
        ));
        $this->assertSame(["{$code} 6000", 'LOCAL 4000'], $posted());

        // now the shares change: not from today or earlier, because a receipt was issued today
        $this->assertSame($tomorrow, $this->asUser('admin', fn () => DB::connection('staff')->scalar('select giving_split_earliest(?)', [$giving->id])));
        $this->onScreen('admin', fn () => Livewire::test(Settings\Giving::class)
            ->call('openShares', $giving->id)->assertSet('lines.1.percentage', '40')
            ->set('lines.0.percentage', '50')->set('lines.1.percentage', '50')->set('from', $today)
            ->call('saveShares')->assertHasErrors('database')->assertSee('new shares can start on')
            ->set('from', '')
            ->call('saveShares')->assertHasNoErrors()->assertSee('The shares were saved and start on')
            ->assertSee("60% Youth camp {$code}, 40% Local church budget")->assertSee("50% Youth camp {$code}, 50% Local church budget"));
        $this->assertSame([
            "{$code} 60 2000-01-01 {$today}", "LOCAL 40 2000-01-01 {$today}", "{$code} 50 {$tomorrow}", "LOCAL 50 {$tomorrow}",
        ], $this->shares($giving->id));
        $this->assertSame(["{$code} 6000", 'LOCAL 4000'], $posted(), 'what was posted does not move');

        // a later start replaces the shares that were still to come, and the present ones run on until then
        $later = Carbon::parse($today)->addDays(10)->toDateString();
        $before = Carbon::parse($later)->subDay()->toDateString();
        $this->asUser('admin', fn () => DatabaseFunction::call('set_giving_split', [$giving->id, json_encode([['fund_id' => $local->id, 'percentage' => 100]]), $tomorrow]));
        $this->asUser('admin', fn () => DatabaseFunction::call('set_giving_split', [$giving->id, json_encode([['fund_id' => $fund->id, 'percentage' => '33.3333'], ['fund_id' => $local->id, 'percentage' => '66.6667']]), $later]));
        $this->assertSame([
            "{$code} 60 2000-01-01 {$today}", "LOCAL 40 2000-01-01 {$today}", "LOCAL 100 {$tomorrow} {$before}", "{$code} 33.3333 {$later}", "LOCAL 66.6667 {$later}",
        ], $this->shares($giving->id));

        // the fund holds 6,000 and is shared to: it stays in use; the giving can be put out of use and leaves the desk
        $this->onScreen('admin', fn () => Livewire::test(Settings\Giving::class)
            ->call('openFund', $fund->id)->set('f.is_active', false)
            ->call('saveFund')->assertHasErrors('database')->assertSee('still holds money')
            ->call('openGiving', $giving->id)->assertSet('g.name', "Youth camp offering {$code}")->set('g.is_active', false)->set('g.name_local', 'Sadaka ya kambi')
            ->call('saveGiving')->assertHasNoErrors()->assertSee('The giving was saved.')->assertSee('Not in use'));
        $this->assertFalse((bool) $this->giving($code)->is_active);
        $this->onScreen('teller1', fn () => Livewire::test(Collections\Desk::class)->assertDontSee("Youth camp offering {$code}"));

        // every change is in the audit log
        $this->assertGreaterThan(0, $this->owner()->table('audit_log')->where('church_id', Demo::CHURCH_A)->where('table_name', 'giving_category_allocations')->count());
    }

    public function test_the_administrator_keeps_the_chart_of_accounts(): void
    {
        $code = 'T'.strtoupper(Str::random(6));
        $account = fn () => $this->owner()->table('ledger_accounts')->where('church_id', Demo::CHURCH_A)->where('code', $code)->first();

        // the Administrator changes it; whoever reads the books may look; a teller and the Clerk see none of it
        $this->signedIn('admin')->get('/')->assertSee('Chart of accounts');
        $this->signedIn('admin')->get('/settings/accounts')->assertOk()->assertSee('Add an account')->assertSee('Church budget offerings')->assertSee('Used by the system');
        $this->signedIn('treasurer')->get('/settings/accounts')->assertOk()->assertSee('Church budget offerings')->assertDontSee('Add an account');
        $this->onScreen('treasurer', fn () => Livewire::test(Settings\Accounts::class)->call('open', 'new')->assertForbidden());
        foreach (['teller1', 'clerk'] as $user) {
            $this->signedIn($user)->get('/')->assertDontSee('Chart of accounts');
            $this->signedIn($user)->get('/settings/accounts')->assertForbidden();
        }

        // an income account, placed under the Income heading by itself, its code in capitals and its own
        $this->onScreen('admin', fn () => Livewire::test(Settings\Accounts::class)
            ->call('open', 'new')->set('a.account_type', 'income')
            ->set('a.code', strtolower($code))->set('a.name', "Youth camp income {$code}")
            ->call('save')->assertHasNoErrors()->assertSee('The account was saved.')->assertSee("Youth camp income {$code}")
            ->call('open', 'new')->set('a.code', $code)->set('a.name', 'Again')
            ->call('save')->assertHasErrors('database')->assertSee("Another account already has the code {$code}"));
        $row = $account();
        $this->assertSame('income', $row->account_type);
        $this->assertSame('4000', $this->owner()->table('ledger_accounts')->where('id', $row->parent_id)->value('code'));

        // the database decides: not the Treasurer, no delete, no change of type, and the system's accounts stay in use
        $cash = $this->account('cash');
        $this->refused('treasurer', fn () => DB::connection('staff')->table('ledger_accounts')->where('id', $row->id)->update(['name' => 'Mine']),
            'You do not have permission to add or change an account');
        $this->refused('admin', fn () => DB::connection('staff')->table('ledger_accounts')->where('id', $row->id)->delete(), 'An account is not deleted');
        $this->refused('admin', fn () => DB::connection('staff')->table('ledger_accounts')->where('id', $row->id)->update(['account_type' => 'expense']), 'An account keeps its type');
        $this->refused('admin', fn () => DB::connection('staff')->table('ledger_accounts')->where('id', $row->id)->update(['system_tag' => 'mine']), 'not changed by hand');
        $this->refused('admin', fn () => DB::connection('staff')->table('ledger_accounts')->where('id', $row->id)->update(['parent_id' => $cash]), 'An account sits under a heading of its own type');
        $this->refused('admin', fn () => DB::connection('staff')->table('ledger_accounts')->where('id', $cash)->update(['is_active' => false]), 'it stays in use');
        $this->refused('admin', fn () => DB::connection('staff')->table('ledger_accounts')->where('id', $cash)->update(['code' => '1101']), 'keeps its code');

        // a fund can now use the new account, and while it does the account stays in use
        $this->onScreen('admin', fn () => Livewire::test(Settings\Giving::class)
            ->call('openFund', 'new')->set('f.code', $code)->set('f.name', "Youth camp {$code}")->set('f.default_account_id', $row->id)
            ->call('saveFund')->assertHasNoErrors());
        $fund = $this->fund($code);
        $this->onScreen('admin', fn () => Livewire::test(Settings\Accounts::class)
            ->call('open', $row->id)->assertSet('a.name', "Youth camp income {$code}")->set('a.is_active', false)
            ->call('save')->assertHasErrors('database')->assertSee('is the usual account of the fund'));
        $this->asUser('admin', fn () => DB::connection('staff')->table('funds')->where('id', $fund->id)->update(['is_active' => false]));
        $this->onScreen('admin', fn () => Livewire::test(Settings\Accounts::class)
            ->call('open', $row->id)->set('a.is_active', false)->set('a.name', "Old youth camp income {$code}")
            ->call('save')->assertHasNoErrors()->assertSee('Not in use'));
        $this->assertFalse((bool) $account()->is_active);
    }
}
