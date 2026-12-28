<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Auth\ChooseChurch;
use App\Tenancy\ChurchStatus;
use Database\Seeders\DatabaseSeeder as Demo;
use Livewire\Livewire;
use Tests\TestCase;

class ChurchAndFrameTest extends TestCase
{
    public function test_a_user_with_one_church_goes_straight_into_it(): void
    {
        $this->signedIn('teller1', null)->get('/')->assertRedirect('/');
        $this->get('/')->assertOk()->assertSee('Mikocheni SDA (demo)')->assertSee('Receiver / Teller');
    }

    public function test_a_user_with_several_churches_chooses_one(): void
    {
        $this->signedIn('pastor', null)->get('/')->assertRedirect(route('church.choose'));
        $this->get('/church')->assertOk()->assertSee('Mikocheni SDA (demo)')->assertSee('Second Church (demo)');

        Livewire::actingAs($this->user('pastor'))->test(ChooseChurch::class)
            ->call('choose', Demo::CHURCH_B)
            ->assertRedirect(route('home'));

        $this->assertSame(Demo::CHURCH_B, session('church_id'));
        $this->get('/')->assertOk()->assertSee('Second Church (demo)');
    }

    public function test_a_user_cannot_enter_a_church_they_do_not_belong_to(): void
    {
        Livewire::actingAs($this->user('teller1'))->test(ChooseChurch::class)
            ->call('choose', Demo::CHURCH_B)
            ->assertForbidden();

        // a forged session is dropped too: the database is asked on every request
        $this->signedIn('teller1', Demo::CHURCH_B)->get('/')->assertRedirect('/');
        $this->assertSame(Demo::CHURCH_A, session('church_id'));
    }

    public function test_a_user_with_no_church_is_told_so(): void
    {
        $this->signedIn('nochurch', null)->get('/')->assertRedirect(route('church.choose'));
        $this->get('/church')->assertOk()->assertSee('not linked to any church');
    }

    public function test_a_platform_admin_gets_the_frame_without_a_church(): void
    {
        $this->signedIn('platform', null)->get('/')->assertOk()
            ->assertSee('Churches and subscriptions')
            ->assertDontSee('Issue a receipt');
    }

    public function test_the_menu_shows_only_what_the_role_allows(): void
    {
        $this->signedIn('teller1')->get('/')->assertOk()
            ->assertSee('Issue a receipt')
            ->assertSee('Teller Sabbath close')
            ->assertDontSee('Users and roles')
            ->assertDontSee('/sabbaths"', false)          // the Treasurer's close of the Sabbath report
            ->assertDontSee('Payment vouchers')
            ->assertDontSee('Churches and subscriptions');

        $this->signedIn('clerk')->get('/')->assertOk()
            ->assertSee('People')
            ->assertDontSee('Issue a receipt')
            ->assertDontSee('Users and roles');

        $this->signedIn('admin')->get('/')->assertOk()
            ->assertSee('Users and roles')
            ->assertSee('Church settings');

        $this->signedIn('treasurer')->get('/')->assertOk()
            ->assertSee('Sabbath close')
            ->assertDontSee('Users and roles');
    }

    public function test_the_menu_groups_related_links_under_headings(): void
    {
        // every entry but Home has a heading, and the entries of one heading are kept together
        $groups = array_map(fn (array $item) => $item['group'] ?? '', config('menu'));
        $this->assertSame('', $groups[0]);
        $this->assertNotContains('', array_slice($groups, 1));
        $runs = array_values(array_filter($groups, fn ($group, $i) => $i === 0 || $groups[$i - 1] !== $group, ARRAY_FILTER_USE_BOTH));
        $this->assertSame(array_values(array_unique($runs)), $runs);

        // a heading shows only when the user sees a link under it
        $this->signedIn('treasurer')->get('/')->assertOk()
            ->assertSeeInOrder(['Collections', 'Issue a receipt', 'Payments', 'Payment vouchers', 'Bank and funds', 'Fund balances', 'Books and budgets', 'Month close'])
            ->assertDontSee('Platform');

        $this->signedIn('clerk')->get('/')->assertOk()
            ->assertSeeInOrder(['Members', 'People', 'Households'])
            ->assertDontSee('Collections')
            ->assertDontSee('Books and budgets');

        $this->signedIn('platform')->get('/')->assertOk()
            ->assertSeeInOrder(['Platform', 'Churches and subscriptions', 'Server check']);
    }

    public function test_the_assistant_treasurer_has_no_members_books_or_setup_and_approves_nothing(): void
    {
        // part 59: the menu keeps the desk, paying out, the bank and the reports
        $home = $this->signedIn('assistant')->get('/')->assertOk();
        foreach (['Collections', 'Payments', 'Bank and funds', 'Reports'] as $group) {
            $home->assertSee('data-group="'.$group.'"', false);
        }
        foreach (['Members', 'Books and budgets', 'Setup'] as $group) {
            $home->assertDontSee('data-group="'.$group.'"', false);
        }
        $home->assertSee('Issue a receipt')->assertSee('Payment vouchers')->assertSee('Treasurer report')->assertSee('Fund balances')
            ->assertSee('Remittance');

        // the screens behind those headings are closed too, not only left off the menu
        foreach (['/people', '/households', '/groups', '/member-transfers', '/budgets', '/budgets/goals', '/assets',
            '/month-close', '/opening-balances', '/settings/accounts', '/settings/giving', '/settings', '/users'] as $path) {
            $this->get($path)->assertForbidden();
        }
        foreach (['/receipts', '/expenses', '/payments', '/transfers', '/funds', '/reports', '/reports/treasurer', '/approvals'] as $path) {
            $this->get($path)->assertOk();
        }

        // the others who read the books still open the budgets and the chart of accounts
        foreach (['treasurer', 'pastor', 'admin'] as $user) {
            $this->signedIn($user)->get('/budgets')->assertOk();
            $this->get('/settings/accounts')->assertOk();
        }

        // and the database refuses a budget to the Assistant Treasurer, whatever the screen shows
        try {
            $this->asUser('assistant', fn () => DatabaseFunction::value('conference_goals_report', [null]));
            $this->fail('The Assistant Treasurer read the conference goals');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('budgets.view', $e->getMessage());
        }
    }

    public function test_the_gate_asks_the_database(): void
    {
        $this->asUser('teller1', function () {
            $this->assertTrue($this->user('teller1')->can('receipts.create'));
            $this->assertFalse($this->user('teller1')->can('receipts.void.approve'));
        });
    }

    public function test_a_lapsed_subscription_shows_the_banner(): void
    {
        $this->signedIn('teller1')->get('/')->assertOk()
            ->assertDontSee('data-test="banner-read-only"', false)
            ->assertDontSee('data-test="banner-finish-only"', false);

        $this->owner()->beginTransaction();   // undone at the end of the test

        try {
            // ended 5 days ago: inside the 14 days of grace
            $this->owner()->update("update church_subscriptions set starts_on = current_date - 40, ends_on = current_date - 5 where church_id = ? and service_code = 'platform'", [Demo::CHURCH_A]);
            $this->owner()->commit();
            $this->signedIn('teller1')->get('/')->assertOk()->assertSee('data-test="banner-finish-only"', false);

            // ended 60 days ago: read only
            $this->owner()->update("update church_subscriptions set starts_on = current_date - 90, ends_on = current_date - 60 where church_id = ? and service_code = 'platform'", [Demo::CHURCH_A]);
            $this->signedIn('teller1')->get('/')->assertOk()->assertSee('data-test="banner-read-only"', false);
        } finally {
            $this->owner()->update("update church_subscriptions set starts_on = current_date, ends_on = current_date + 30 where church_id = ? and service_code = 'platform'", [Demo::CHURCH_A]);
        }
    }

    public function test_notices_sit_behind_the_bell_and_not_across_the_page(): void
    {
        // every staff screen has the bell; the old strips across the page are gone
        $this->signedIn('teller1')->get('/')->assertOk()
            ->assertSee('data-test="notice-bell"', false)
            ->assertDontSee('data-test="banner-sms-low"', false)
            ->assertDontSee('data-test="banner-invoice"', false);

        // with nothing to tell, the list says so and the bell carries no count
        $this->app->bind(ChurchStatus::class, fn () => new class extends ChurchStatus
        {
            public static bool $low = false;

            public function smsCredit(): ?object
            {
                return (object) ['balance' => 12, 'threshold' => 50, 'is_low' => self::$low, 'used_this_month' => 0];
            }

            public function whatsappCredit(): ?object
            {
                return (object) ['balance' => 10, 'threshold' => 100, 'is_low' => self::$low, 'used_this_month' => 0, 'has_service' => true];
            }

            public function billing(): ?object
            {
                return null;
            }

            public function transfersWaiting(): int
            {
                return self::$low ? 2 : 0;
            }
        });
        $status = $this->app->make(ChurchStatus::class);

        $this->signedIn('treasurer')->get('/')->assertOk()
            ->assertSee('data-test="notice-none"', false)
            ->assertDontSee('data-test="notice-count"', false);

        // each notice is one line in the list, and the bell counts them
        $status::$low = true;
        $this->signedIn('treasurer')->get('/')->assertOk()
            ->assertSee('data-test="notice-count">3<', false)
            ->assertSee('SMS credit is low: 12 left.')
            ->assertSee('WhatsApp units are low: 10 left.')
            ->assertSee('2 membership transfers are waiting for this church.')
            ->assertDontSee('data-test="notice-none"', false);
    }
}
