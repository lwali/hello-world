<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Database\Write;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Platform;
use App\Livewire\Settings;
use App\Livewire\Users;
use App\Models\User;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\Phase1Data;
use Tests\TestCase;

/**
 * Phase 1: a platform admin brings a church onto the platform, and the church's
 * Administrator sets it up, on screens alone.
 */
class ChurchSetupScreensTest extends TestCase
{
    use Phase1Data;

    public function test_screens_open_by_permission(): void
    {
        $this->signedIn('admin')->get('/users')->assertOk()->assertSee('Tatu Teller')->assertSee('Receiver / Teller');
        $this->get('/users/roles')->assertOk()->assertSee('Record tithes and offerings, issue receipts');
        $this->get('/settings')->assertOk()->assertSee('The church can issue receipts.');
        $this->get('/settings/money-accounts')->assertOk()->assertSee('Main safe')->assertSee('Cash drawer 1');
        $this->get('/platform/churches')->assertForbidden();
        $this->get('/platform/packages')->assertForbidden();

        $this->signedIn('treasurer')->get('/users')->assertForbidden();
        $this->get('/settings')->assertForbidden();
        $this->get('/settings/money-accounts')->assertForbidden();

        $this->signedIn('platform', null)->get('/platform/churches')->assertOk()->assertSee('Mikocheni SDA (demo)')->assertSee('Second Church (demo)');
        $this->get('/platform/churches/'.Demo::CHURCH_A)->assertOk()->assertSee('Amina Administrator')->assertSee('Ready: the church can issue its first receipt.');
        $this->get('/platform/packages')->assertOk()->assertSee('Default package (30 days)');
        $this->get('/users')->assertForbidden();        // not working in a church
    }

    public function test_the_administrator_invites_a_user_who_sets_their_own_password(): void
    {
        Mail::fake();
        $clerkRole = $this->owner()->table('roles')->where('church_id', Demo::CHURCH_A)->where('name', 'Clerk')->value('id');

        $link = $this->onScreen('admin', function () use ($clerkRole) {
            $screen = Livewire::test(Users\Index::class)
                ->call('open', 'new')
                ->set('full_name', 'Halima Hassan')->set('username', 'p1-halima')->set('email', 'halima@example.org')
                ->set('phone', '0712 345 678')->set('roleIds', [$clerkRole])
                ->call('invite')
                ->assertHasNoErrors()
                ->assertSee('Pass this link to')
                ->assertSee('It was also sent to halima@example.org');

            return $screen->get('link')['link'];
        });

        $user = $this->owner()->table('users')->where('username', 'p1-halima')->first();
        $this->assertNull($user->password_hash);
        $this->assertSame('+255712345678', $user->phone);
        $this->assertTrue($this->owner()->table('church_user_roles')->where('user_id', $user->id)->where('role_id', $clerkRole)->exists());
        $this->assertSame(1, $this->owner()->table('user_tokens')->where('user_id', $user->id)->where('purpose', 'invite')->count());

        // the link opens the page where she sets her own password
        auth()->logout();
        $this->flushSession();
        $this->get(parse_url($link, PHP_URL_PATH))->assertOk()->assertSee('Halima Hassan');

        // the same username cannot be invited twice
        $this->onScreen('admin', fn () => Livewire::test(Users\Index::class)
            ->call('open', 'new')->set('full_name', 'Halima Again')->set('username', 'p1-halima')->set('roleIds', [$clerkRole])
            ->call('invite')->assertHasErrors('username'));
    }

    public function test_roles_access_and_the_last_administrator(): void
    {
        $owner = $this->owner();
        $teller = $this->userId('teller1');
        $roles = $owner->table('roles')->where('church_id', Demo::CHURCH_A)->pluck('id', 'name');

        $this->onScreen('admin', function () use ($teller, $roles) {
            // the teller also becomes Assistant Treasurer
            Livewire::test(Users\Index::class)->call('open', $teller)
                ->assertSet('full_name', 'Tatu Teller')
                ->set('roleIds', [$roles['Receiver / Teller'], $roles['Assistant Treasurer']])
                ->call('save')->assertHasNoErrors();

            // ending a user's access; the only Administrator cannot end their own
            Livewire::test(Users\Index::class)->call('setAccess', $this->userId('teller2'), false)->assertHasNoErrors();
            Livewire::test(Users\Index::class)->call('setAccess', $this->userId('admin'), false)
                ->assertHasErrors('database')->assertSee('at least one active Administrator');

            // a role of the church's own
            Livewire::test(Users\Roles::class)
                ->set('newName', 'P1 Deacon')->set('newDescription', 'Counts the offering')->call('add')->assertHasNoErrors()
                ->set('codes', ['members.view', 'batches.close'])->call('save')->assertHasNoErrors();

            // the Administrator role keeps the right to manage users
            Livewire::test(Users\Roles::class)->call('choose', $roles['Administrator'])
                ->set('codes', ['members.view'])->call('save')
                ->assertHasErrors('database')->assertSee('keeps the permission to manage users');
        });

        $this->assertSame(2, $owner->table('church_user_roles')->where('user_id', $teller)->count());
        $this->assertFalse((bool) $owner->table('church_users')->where('user_id', $this->userId('teller2'))->value('is_active'));
        $this->assertTrue((bool) $owner->table('church_users')->where('user_id', $this->userId('admin'))->value('is_active'));
        $this->assertSame(['batches.close', 'members.view'], $owner->table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->where('r.name', 'P1 Deacon')->orderBy('permission_code')->pluck('permission_code')->all());
        $this->assertTrue($owner->table('role_permissions')->where('role_id', $roles['Administrator'])->where('permission_code', 'users.manage')->exists());

        // put the teller's roles back for the tests that follow
        $owner->delete('delete from church_user_roles where user_id = ? and role_id = ?', [$teller, $roles['Assistant Treasurer']]);
        $owner->statement('insert into role_permissions (church_id, role_id, permission_code) select ?, ?, unnest(administrator_permissions()) on conflict do nothing', [Demo::CHURCH_A, $roles['Administrator']]);
    }

    public function test_money_accounts_and_settings(): void
    {
        $owner = $this->owner();

        $this->onScreen('admin', function () {
            Livewire::test(Settings\MoneyAccounts::class)->call('open', 'new')
                ->set('name', 'P1 NBC current')->set('kind', 'bank')->set('institution_name', 'NBC')->set('account_number', '0150-1')
                ->call('save')->assertHasNoErrors()->assertSee('P1 NBC current');

            Livewire::test(Settings\MoneyAccounts::class)->call('open', 'new')
                ->set('name', 'P1 Teller 2')->set('kind', 'cash_drawer')->set('custodian', $this->userId('teller2'))
                ->call('save')->assertHasNoErrors();

            Livewire::test(Settings\Church::class)
                ->assertSet('send_mode', 'teller_close')
                ->set('send_mode', 'immediate')->set('low_credit_threshold', '250')->set('receipt_footer', 'Mungu awabariki')
                ->call('saveSettings')->assertHasNoErrors()
                ->set('f.phone', '022 270 0000')->set('default_language', 'en')
                ->call('saveDetails')->assertHasNoErrors()
                ->set('sender_id', 'MIKOCHENI')->call('requestSenderId')->assertHasNoErrors()->assertSee('Waiting for approval')
                ->set('sender_id', 'THIS IS MUCH TOO LONG')->call('requestSenderId')->assertHasErrors('database');
        });

        $this->assertSame('bank', $owner->table('money_accounts')->where('name', 'P1 NBC current')->value('kind'));
        $this->assertSame($this->userId('teller2'), $owner->table('money_accounts')->where('name', 'P1 Teller 2')->value('custodian_user_id'));
        $settings = $owner->table('church_settings')->where('church_id', Demo::CHURCH_A)->pluck('value', 'key');
        $this->assertSame('"immediate"', $settings['notifications.send_mode']);
        $this->assertSame('250', $settings['sms.low_credit_threshold']);
        $this->assertSame('"Mungu awabariki"', $settings['receipt.footer']);
        $this->assertSame('pending', $owner->table('church_sms_sender_ids')->where('church_id', Demo::CHURCH_A)->value('status'));
        $this->assertSame('en', $owner->table('churches')->where('id', Demo::CHURCH_A)->value('default_language'));

        // the treasurer runs the treasury but does not set up money accounts: the screen is closed
        // to them, and so is the table behind it
        try {
            $this->asUser('treasurer', fn () => Write::run(fn () => DB::connection('staff')->insert(
                "insert into money_accounts (church_id, name, kind, ledger_account_id)
                 select current_church_id(), 'P1 Sneaked', 'safe', id from ledger_accounts where system_tag = 'cash'"
            )));
            $this->fail('A treasurer added a money account.');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('You do not have permission to change money accounts', $e->getMessage());
        }
        $this->assertFalse($owner->table('money_accounts')->where('name', 'P1 Sneaked')->exists());

        $owner->update("update churches set default_language = 'sw', phone = null where id = ?", [Demo::CHURCH_A]);
    }

    public function test_the_platform_admin_brings_a_church_onto_the_platform(): void
    {
        Mail::fake();
        $owner = $this->owner();

        $this->onScreen('platform', fn () => Livewire::test(Platform\Churches::class)
            ->set('adding', true)->set('name', 'Kinondoni SDA')->set('code', 'kinondoni-p1')
            ->set('newConference', 'South-East Tanzania Conference')->set('city', 'Dar es Salaam')
            ->call('create')->assertHasNoErrors()->assertRedirect(), null);

        $church = $owner->table('churches')->where('code', 'kinondoni-p1')->first();
        $this->assertNotNull($church);
        $this->assertSame('TZS', $church->currency_code);
        $this->assertNotNull($church->conference_id);

        // it is there, with the default package, but not yet set up
        $this->signedIn('platform', null)->get('/platform/churches/'.$church->id)->assertOk()
            ->assertSee('Not ready for its first receipt yet.')->assertSee('Default package (30 days)');

        $this->onScreen('platform', function () use ($church) {
            $screen = Livewire::test(Platform\Church::class, ['church' => $church->id]);

            // setup: a new login for the first Administrator, a bank account besides the safe and the first drawer
            $screen->set('adminUsername', 'p1-msimamizi')->call('setUp')->assertHasErrors('adminName');
            $screen->set('adminName', 'Mariamu Msimamizi')->set('adminEmail', 'mariamu@example.org')
                ->set('bankName', 'CRDB current')->set('bankInstitution', 'CRDB')->set('bankNumber', '0150-9')
                ->call('setUp')->assertHasNoErrors()
                ->assertSee('Not ready for its first receipt yet.')     // the first drawer waits for a teller (part 26)
                ->assertSee('Pass this link to')
                ->assertSee('Mariamu Msimamizi');

            // SMS: a free trial, some credit, and the sender ID is still not asked for
            $screen->set('service', 'sms')->set('plan', 'free')->set('subStatus', 'trial')->set('endsOn', now()->addDays(60)->toDateString())
                ->call('subscribe')->assertHasNoErrors()->assertSee('SMS messages');
            $screen->set('units', '500')->set('reference', 'INV-1')->call('addCredit')->assertHasNoErrors()->assertSee('The balance is now 500.');
            $screen->set('units', '-20')->set('creditType', 'adjustment')->call('addCredit')->assertHasErrors('database');   // a correction needs a note

            // the church moves to another town
            $screen->set('f.city', 'Kinondoni')->call('saveDetails')->assertHasNoErrors();
        }, null);

        $status = json_decode($owner->scalar('select church_setup_status(?)', [$church->id]), true);
        $this->assertSame(['cash_drawer_with_custodian'], $status['missing']);
        $this->assertTrue($status['bank_or_mobile_money_account']);
        $this->assertTrue($status['sms_subscription']);
        $this->assertSame(3, $status['money_accounts']);
        $this->assertSame('Kinondoni', $owner->table('churches')->where('id', $church->id)->value('city'));

        $admin = $owner->table('users')->where('username', 'p1-msimamizi')->first();
        $this->assertNull($admin->password_hash);
        $this->assertSame(1, $owner->table('user_tokens')->where('user_id', $admin->id)->count());
        $this->assertNull($owner->table('money_accounts')->where('church_id', $church->id)->where('kind', 'cash_drawer')->value('custodian_user_id'));

        // the platform subscription: renewed for a year, then suspended and resumed
        $subscription = $owner->table('church_subscriptions')->where('church_id', $church->id)->where('service_code', 'platform')->value('id');

        $this->onScreen('platform', function () use ($church, $subscription) {
            $screen = Livewire::test(Platform\Church::class, ['church' => $church->id]);
            $screen->call('openSub', $subscription, 'renew')->set('renewTo', now()->addYear()->toDateString())->set('reason', 'Paid, ref 77')
                ->call('renew')->assertHasNoErrors();
            $screen->call('openSub', $subscription, 'suspended')->call('setStatus', 'suspended')->assertHasErrors('database');   // a reason is needed
            $screen->set('reason', 'Payment bounced')->call('setStatus', 'suspended')->assertHasNoErrors()->assertSee('Suspended');
            $screen->call('resume', $subscription)->assertHasNoErrors();
        }, null);

        $row = $owner->table('church_subscriptions')->where('id', $subscription)->first();
        $this->assertSame('active', $row->status);
        $this->assertSame(now()->addYear()->toDateString(), $row->ends_on);

        // the new Administrator's own view of the church they now run, once she has set her password
        // (she reads English here; left to itself her screen would follow the new church's language, Swahili)
        $owner->update('update users set password_hash = ?, must_change_password = false, language = ? where id = ?', [self::demoHash(), 'en', $admin->id]);
        $this->actingAs(User::findOrFail($admin->id))->withSession(['church_id' => $church->id])
            ->get('/settings')->assertOk()->assertSee('The church cannot issue receipts yet.');
        $this->get('/settings/money-accounts')->assertOk()->assertSee('Teller 1')->assertSee('Nobody yet');
        $this->get('/users')->assertOk()->assertSee('Mariamu Msimamizi');

        // clean up the logins this test made in the new church
        $owner->unprepared("delete from user_tokens where user_id = '{$admin->id}'; update money_accounts set custodian_user_id = null where custodian_user_id = '{$admin->id}';");
    }

    public function test_the_platform_admin_answers_a_sender_id_and_keeps_the_packages(): void
    {
        $owner = $this->owner();

        $this->onScreen('admin', fn () => Livewire::test(Settings\Church::class)->set('sender_id', 'MIKOCHENI')->call('requestSenderId')->assertHasNoErrors());

        $this->signedIn('platform', null)->get('/platform/churches')->assertOk()->assertSee('SMS sender IDs waiting for an answer')->assertSee('MIKOCHENI');

        $this->onScreen('platform', function () {
            Livewire::test(Platform\Church::class, ['church' => Demo::CHURCH_A])
                ->set('provider', 'Test provider')->call('reviewSenderId', true)->assertHasNoErrors()->assertSee('Approved');

            Livewire::test(Platform\Packages::class)->call('edit')
                ->set('service_code', 'platform')->set('code', 'p1-yearly')->set('name', 'P1 yearly')
                ->set('billing_period', 'year')->set('price', '600000')->set('duration_days', '365')
                ->call('save')->assertHasNoErrors()->assertSee('P1 yearly')
                ->set('graceDays', '10')->call('saveSettings')->assertHasNoErrors();
        }, null);

        $this->assertSame('approved', $owner->table('church_sms_sender_ids')->where('church_id', Demo::CHURCH_A)->value('status'));
        $this->assertEquals(600000, $owner->table('service_plans')->where('code', 'p1-yearly')->value('price'));
        $this->assertSame('10', $owner->table('platform_settings')->where('key', 'subscriptions.lapse_grace_days')->value('value'));

        // a church Administrator is not a platform admin: the database refuses the step itself
        $this->onScreen('admin', fn () => $this->assertNull(
            rescue(fn () => DatabaseFunction::call('save_church', ['{"name": "X", "code": "xx"}']), null, false)
        ));

        $owner->unprepared("update platform_settings set value = '14' where key = 'subscriptions.lapse_grace_days'; update service_plans set is_active = false where code = 'p1-yearly';");
    }

    public function test_the_administrator_sets_things_up_and_records_no_money(): void
    {
        // part 26: users, settings and money accounts, but no posting rights
        $this->asUser('admin', function () {
            $admin = $this->user('admin');
            foreach (['users.manage', 'settings.manage', 'members.manage', 'audit.view', 'receipts.view', 'ledger.view'] as $kept) {
                $this->assertTrue($admin->can($kept), $kept);
            }
            foreach (['receipts.create', 'receipts.void.approve', 'batches.close', 'sabbath.close', 'payments.create', 'payments.approve',
                'transfers.approve', 'funds.transfer.approve', 'expenses.approve', 'ledger.post', 'ledger.close_period', 'bank.reconcile'] as $gone) {
                $this->assertFalse($admin->can($gone), $gone);
            }
        });

        // The Assistant Treasurer is below the Treasurer (part 59): asks and prepares, the remittance too (part 60),
        // supervises tellers, and approves nothing
        $this->asUser('assistant', function () {
            foreach (['receipts.create', 'receipts.void.request', 'payments.create', 'transfers.create', 'funds.transfer.request',
                'expenses.request', 'remittances.manage', 'tellers.supervise', 'ledger.view', 'payroll.manage'] as $kept) {
                $this->assertTrue($this->user('assistant')->can($kept), $kept);
            }
            foreach (['receipts.void.approve', 'payments.approve', 'transfers.approve', 'funds.transfer.approve', 'expenses.approve',
                'budgets.approve', 'payroll.approve', 'members.view', 'assets.view', 'budgets.view', 'accounts.view', 'settings.manage'] as $gone) {
                $this->assertFalse($this->user('assistant')->can($gone), $gone);
            }
        });
        $this->asUser('pastor', function () {
            // the Elder approves no money (part 60): expense requests, budgets and the payroll only
            foreach (['expenses.approve', 'budgets.approve', 'payroll.approve', 'ledger.view', 'members.view'] as $held) {
                $this->assertTrue($this->user('pastor')->can($held), $held);
            }
            foreach (['receipts.void.approve', 'payments.approve', 'transfers.approve', 'funds.transfer.approve', 'receipts.create'] as $gone) {
                $this->assertFalse($this->user('pastor')->can($gone), $gone);
            }
        });
        // so every money approval is the Treasurer's alone
        $this->asUser('treasurer', function () {
            foreach (['receipts.void.approve', 'payments.approve', 'transfers.approve', 'funds.transfer.approve'] as $held) {
                $this->assertTrue($this->user('treasurer')->can($held), $held);
            }
        });

        $this->signedIn('admin')->get('/')->assertOk()
            ->assertSee('Money accounts')->assertSee('Users and roles')
            ->assertDontSee('Issue a receipt')->assertDontSee('Sabbath close')->assertDontSee('Payment vouchers')->assertDontSee('Month close');

        // and the database refuses the Administrator a receipt, whatever the screen shows
        try {
            $this->asUser('admin', fn () => Write::run(fn () => DB::connection('staff')->insert(
                "insert into receipts (church_id, money_account_id, payer_type, payer_name, total_amount)
                 select current_church_id(), id, 'anonymous', 'By the Administrator', 100 from money_accounts where name = 'Cash drawer 1'"
            )));
            $this->fail('The Administrator recorded a receipt.');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('receipts.create', $e->getMessage());
        }
    }
}
