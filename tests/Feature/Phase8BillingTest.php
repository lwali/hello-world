<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Platform;
use App\Support\ServerCheck;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase 8: platform billing (part 40). The platform invoices a church, records
 * what it paid, and a paid invoice renews the subscription and adds the SMS
 * units by itself; renewal invoices are issued by the daily run. Also the
 * server check that goes with go-live.
 */
class Phase8BillingTest extends TestCase
{
    /** A church of its own for the test: on the free default package, like every new church. */
    private function church(string $name): string
    {
        $code = 'p8-'.uniqid();
        $this->owner()->insert("insert into churches (name, code, currency_code, timezone) values (?, ?, 'TZS', 'Africa/Dar_es_Salaam')", [$name.' '.$code, $code]);

        return $this->owner()->table('churches')->where('code', $code)->value('id');
    }

    private function asPlatform(string $function, array $arguments = []): mixed
    {
        return $this->asUser('platform', fn () => DatabaseFunction::value($function, $arguments));
    }

    private function refused(string $expected, callable $work): void
    {
        try {
            $work();
            $this->fail("Not refused: {$expected}");
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
    }

    private function plan(string $code, float $price, string $service = 'platform', ?int $units = null): void
    {
        $this->asPlatform('save_service_plan', [$service, $code, 'P8 '.$code, 'year', $price, 'TZS', $units]);
    }

    public function test_an_invoice_paid_in_full_renews_the_subscription_and_adds_the_sms_units(): void
    {
        $owner = $this->owner();
        $church = $this->church('Billing');
        $this->plan('p8-yearly', 120000);
        $trial = $owner->table('church_subscriptions')->where('church_id', $church)->where('service_code', 'platform')->first();

        // only a platform admin issues an invoice: the database refuses a church's own Administrator
        $lines = json_encode([
            ['kind' => 'subscription', 'service_code' => 'platform', 'plan_code' => 'p8-yearly'],
            ['kind' => 'sms_units', 'units' => 500, 'amount' => 15000],
        ]);
        $this->refused('Only a platform admin', fn () => $this->asUser('admin', fn () => DatabaseFunction::call('issue_invoice', [$church, $lines])));
        $this->refused('An invoice needs at least one line', fn () => $this->asPlatform('issue_invoice', [$church, '[]']));
        $this->refused('Say in words what the line is for', fn () => $this->asPlatform('issue_invoice', [$church, json_encode([['kind' => 'other', 'amount' => 5]])]));

        $id = $this->asPlatform('issue_invoice', [$church, $lines]);
        $invoice = $owner->table('platform_invoices')->where('id', $id)->first();
        $this->assertMatchesRegularExpression('/^INV-\d{4}-\d{5}$/', $invoice->invoice_number);
        $this->assertEquals(135000, $invoice->total);
        $this->assertSame('issued', $invoice->status);
        $this->assertSame('TZS', $invoice->currency_code);

        // the service line continues from the day after the free package ends, for one year
        $line = $owner->table('platform_invoice_lines')->where('invoice_id', $id)->where('kind', 'subscription')->first();
        $from = date('Y-m-d', strtotime($trial->ends_on.' +1 day'));
        $this->assertSame($from, $line->period_from);
        $this->assertSame(date('Y-m-d', strtotime($from.' +1 year -1 day')), $line->period_to);

        // the same service and period is not invoiced twice while the first is unpaid
        $this->refused('already has an unpaid invoice for platform', fn () => $this->asPlatform('issue_invoice', [$church, json_encode([['kind' => 'subscription', 'service_code' => 'platform', 'plan_code' => 'p8-yearly']])]));

        // part of it paid: nothing is given yet
        $first = $this->asPlatform('record_invoice_payment', [$id, 100000, null, 'bank', 'NBC 7781']);
        $this->assertSame('issued', $owner->table('platform_invoices')->where('id', $id)->value('status'));
        $this->assertEquals(35000, $owner->table('v_platform_invoices')->where('id', $id)->value('balance'));
        $this->assertSame('part_paid', $owner->table('v_platform_invoices')->where('id', $id)->value('effective_status'));
        $this->assertSame($trial->ends_on, $owner->table('church_subscriptions')->where('id', $trial->id)->value('ends_on'));

        $this->refused('more than what is left to pay', fn () => $this->asPlatform('record_invoice_payment', [$id, 35001]));
        $this->refused('cannot be dated in the future', fn () => $this->asPlatform('record_invoice_payment', [$id, 35000, date('Y-m-d', strtotime('+3 days'))]));
        $this->refused('has payments recorded', fn () => $this->asPlatform('cancel_invoice', [$id, 'mistake']));

        // the rest paid: the subscription runs to the line's last day on the paid package, and the units are added
        $this->asPlatform('record_invoice_payment', [$id, 35000, null, 'mobile_money', 'MP-55']);
        $this->assertSame('paid', $owner->table('platform_invoices')->where('id', $id)->value('status'));
        $subscription = $owner->table('church_subscriptions')->where('id', $trial->id)->first();
        $this->assertSame($line->period_to, $subscription->ends_on);
        $this->assertSame('active', $subscription->status);
        $this->assertEquals(120000, $subscription->price);
        $this->assertSame('year', $subscription->billing_period);
        $this->assertSame('paid: '.$invoice->invoice_number, $subscription->status_reason);
        $this->assertSame(500, (int) $owner->table('sms_credit_ledger')->where('church_id', $church)->where('reference', $invoice->invoice_number)->sum('units'));
        $this->assertSame(0, $owner->table('platform_invoice_lines')->where('invoice_id', $id)->whereNull('applied_at')->count());
        $this->refused('already paid in full', fn () => $this->asPlatform('record_invoice_payment', [$id, 1]));

        // a payment recorded wrongly is reversed: the invoice is owed again, what it gave stays, and paying again gives nothing twice
        $this->refused('Give a reason', fn () => $this->asPlatform('reverse_invoice_payment', [$first, ' ']));
        $this->asPlatform('reverse_invoice_payment', [$first, 'Wrong church']);
        $this->assertSame('issued', $owner->table('platform_invoices')->where('id', $id)->value('status'));
        $this->assertEquals(100000, $owner->table('v_platform_invoices')->where('id', $id)->value('balance'));
        $this->asPlatform('record_invoice_payment', [$id, 100000]);
        $this->assertSame($line->period_to, $owner->table('church_subscriptions')->where('id', $trial->id)->value('ends_on'));
        $this->assertSame(500, (int) $owner->table('sms_credit_ledger')->where('church_id', $church)->sum('units'));

        // invoices and payments are a permanent record, even for the owner of the tables
        try {
            $owner->delete('delete from platform_payments where invoice_id = ?', [$id]);
            $this->fail('A payment was deleted');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('permanent record', $e->getMessage());
        }
    }

    public function test_the_daily_run_issues_each_renewal_invoice_once(): void
    {
        $owner = $this->owner();
        $paying = $this->church('Renewing');
        $new = $this->church('New');
        $quiet = $this->church('Quiet');
        $this->plan('p8-renew', 90000);
        $mine = [$paying, $new, $quiet];

        // every other church is left out of this run, and put back afterwards
        $others = $owner->table('church_subscriptions')->whereNotIn('church_id', $mine)->where('auto_renew', true)->pluck('id')->all();
        $owner->table('church_subscriptions')->whereIn('id', $others)->update(['auto_renew' => false]);

        try {
            // a paid yearly subscription with ten days left; one the same with renewal switched off; a new church on the free package with five days left
            foreach ([$paying, $quiet] as $church) {
                $owner->update("update church_subscriptions set status = 'cancelled', status_reason = 'test' where church_id = ?", [$church]);
                $this->asPlatform('subscribe_church', ['p_church_id' => $church, 'p_service_code' => 'platform', 'p_plan_code' => 'p8-renew',
                    'p_starts_on' => date('Y-m-d', strtotime('-355 days')), 'p_ends_on' => date('Y-m-d', strtotime('+10 days')), 'p_price' => 80000]);
            }
            $this->asPlatform('set_subscription_auto_renew', [$owner->table('church_subscriptions')->where('church_id', $quiet)->where('status', 'active')->value('id'), 'false']);
            $owner->update('update church_subscriptions set ends_on = current_date + 5 where church_id = ?', [$new]);

            // nothing is named for after the free period: only the paid one is invoiced, at the price agreed with that church
            $this->assertSame(1, (int) $owner->scalar('select billing_issue_renewals()'));
            $invoice = $owner->table('platform_invoices')->where('church_id', $paying)->first();
            $this->assertSame('renewal', $invoice->source);
            $this->assertEquals(80000, $invoice->total);
            $this->assertSame(date('Y-m-d', strtotime('+10 days')), $invoice->due_on);
            $line = $owner->table('platform_invoice_lines')->where('invoice_id', $invoice->id)->first();
            $this->assertSame(date('Y-m-d', strtotime('+11 days')), $line->period_from);
            $this->assertSame(date('Y-m-d', strtotime('+11 days +1 year -1 day')), $line->period_to);
            $this->assertSame(0, $owner->table('platform_invoices')->whereIn('church_id', [$new, $quiet])->count());

            // run again: nothing twice
            $this->assertSame(0, (int) $owner->scalar('select billing_issue_renewals()'));

            // paying it renews the subscription for the year, at the agreed price
            $this->asPlatform('record_invoice_payment', [$invoice->id, 80000]);
            $renewed = $owner->table('church_subscriptions')->where('church_id', $paying)->where('status', 'active')->first();
            $this->assertSame($line->period_to, $renewed->ends_on);
            $this->assertEquals(80000, $renewed->price);

            // with a package named for after the free period, the new church is invoiced for it
            $this->refused('must be a platform package on offer', fn () => $this->asPlatform('set_billing_settings', [json_encode(['plan_after_trial' => 'free'])]));
            $this->asPlatform('set_billing_settings', [json_encode(['plan_after_trial' => 'p8-renew'])]);
            $this->assertSame(1, (int) $this->asPlatform('issue_renewal_invoices'));
            $second = $owner->table('platform_invoices')->where('church_id', $new)->first();
            $this->assertEquals(90000, $second->total);

            // a renewal invoice that was cancelled is not issued again
            $this->asPlatform('cancel_invoice', [$second->id, 'The church is leaving']);
            $this->assertSame(0, (int) $owner->scalar('select billing_issue_renewals()'));

            // switched off for the platform: nothing at all
            $this->asPlatform('set_subscription_auto_renew', [$owner->table('church_subscriptions')->where('church_id', $quiet)->where('status', 'active')->value('id'), 'true']);
            $this->asPlatform('set_billing_settings', [json_encode(['auto_renew' => 'false'])]);
            $this->assertSame(0, (int) $owner->scalar('select billing_issue_renewals()'));
            $this->asPlatform('set_billing_settings', [json_encode(['auto_renew' => 'true'])]);
            $this->assertSame(1, (int) $owner->scalar('select billing_issue_renewals()'));
            $this->assertSame(1, $owner->table('platform_invoices')->where('church_id', $quiet)->count());
        } finally {
            $owner->table('church_subscriptions')->whereIn('id', $others)->update(['auto_renew' => true]);
            $owner->update("update platform_settings set value = '\"\"' where key = 'billing.plan_after_trial'");
            $owner->update("update platform_settings set value = 'true' where key = 'billing.auto_renew'");
        }

        $this->artisan('billing:run')->assertSuccessful();
    }

    public function test_the_platform_invoices_a_church_on_the_screens_and_the_church_sees_it(): void
    {
        $owner = $this->owner();
        $id = null;

        try {
            // the billing settings, then an invoice for something in words
            $this->onScreen('platform', fn () => Livewire::test(Platform\Invoices::class)
                ->set('s.seller_name', 'Ghala Systems')->set('s.payment_instructions', 'NBC 0111-222, Ghala Systems')
                ->call('saveSettings')->assertHasNoErrors()->assertSee('The billing settings were saved.')
                ->set('issuing', true)->call('issue')->assertHasErrors('toChurch')
                ->set('toChurch', Demo::CHURCH_A)->call('issue')->assertSee('Fill in at least one line of the invoice.')
                ->set('otherText', 'Training day for tellers')->set('otherAmount', '50000')
                ->call('issue')->assertHasNoErrors()->assertRedirect());

            $invoice = $owner->table('platform_invoices')->where('church_id', Demo::CHURCH_A)->orderByDesc('created_at')->first();
            $id = $invoice->id;
            $this->assertEquals(50000, $invoice->total);

            $this->signedIn('platform', null)->get('/platform/invoices')->assertOk()->assertSee($invoice->invoice_number)->assertSee('Mikocheni SDA (demo)');
            $this->get('/platform/invoices/'.$id)->assertOk()->assertSee('Training day for tellers')->assertSee('Record a payment');
            $this->get('/platform/churches/'.Demo::CHURCH_A)->assertOk()->assertSee('50,000 left to pay');

            // part of it recorded on the screen
            $this->onScreen('platform', fn () => Livewire::test(Platform\Invoice::class, ['invoice' => $id])
                ->assertSet('amount', '50000')
                ->set('amount', '20000')->set('method', 'mobile_money')->set('reference', 'MP-TEST-1')
                ->call('pay')->assertHasNoErrors()->assertSee('30,000.00 is left to pay.'));

            // the church: its Treasurer and Administrator see the invoice, the banner and how to pay
            foreach (['treasurer', 'admin'] as $user) {
                $this->signedIn($user)->get('/billing')->assertOk()->assertSee($invoice->invoice_number)->assertSee('Paid in part')
                    ->assertSee('NBC 0111-222, Ghala Systems')->assertSee('An invoice from the platform is waiting: TZS 30,000');
            }
            $pdf = $this->signedIn('treasurer')->get("/invoices/{$id}/pdf");
            $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', file_get_contents($pdf->baseResponse->getFile()->getPathname()));

            // nobody else: not the teller of the same church, not another church's Administrator
            $this->signedIn('teller1')->get('/billing')->assertForbidden();
            $this->signedIn('teller1')->get('/home')->assertDontSee('An invoice from the platform');
            $this->signedIn('teller1')->get("/invoices/{$id}/pdf")->assertNotFound();
            $this->assertSame(0, (int) $this->asUser('teller1', fn () => DB::connection('staff')->table('platform_invoices')->count()));
            $this->assertSame(0, (int) $this->asUser('admin-b', fn () => DB::connection('staff')->table('platform_invoices')->where('church_id', Demo::CHURCH_A)->count(), Demo::CHURCH_B));
            $this->signedIn('admin-b', Demo::CHURCH_B)->get("/invoices/{$id}/pdf")->assertNotFound();
            $this->assertNull($this->asUser('teller1', fn () => DB::connection('staff')->selectOne('select * from billing_status()')));
            $this->signedIn('treasurer')->get('/platform/invoices')->assertForbidden();
            $this->signedIn('treasurer')->get('/platform/server')->assertForbidden();

            // the payment reversed and the invoice cancelled on the screen
            $payment = $owner->table('platform_payments')->where('invoice_id', $id)->value('id');
            $this->onScreen('platform', fn () => Livewire::test(Platform\Invoice::class, ['invoice' => $id])
                ->call('openReverse', $payment)->call('reverse')->assertHasErrors('reason')
                ->set('reason', 'Recorded on the wrong invoice')->call('reverse')->assertHasNoErrors()
                ->set('cancelling', true)->set('cancelReason', 'Issued for the test')->call('cancel')->assertHasNoErrors()
                ->assertSee('The invoice was cancelled.'));
            $this->assertSame('cancelled', $owner->table('platform_invoices')->where('id', $id)->value('status'));
            $id = null;
            $this->signedIn('treasurer')->get('/home')->assertDontSee('An invoice from the platform');
        } finally {
            if ($id !== null) {
                $owner->update("update platform_payments set reversed_at = now(), reversal_reason = 'test' where invoice_id = ? and reversed_at is null", [$id]);
                $owner->update("update platform_invoices set status = 'cancelled', cancelled_reason = 'test', cancelled_at = now() where id = ?", [$id]);
            }
            $owner->delete("delete from platform_settings where key in ('billing.seller_name', 'billing.payment_instructions')");
        }
    }

    public function test_the_server_check_says_what_is_not_ready(): void
    {
        $this->assertSame(12 * 1024 * 1024, ServerCheck::bytes('12M'));
        $this->assertSame(PHP_INT_MAX, ServerCheck::bytes('0'));

        $checks = collect(ServerCheck::run(false))->keyBy('check');
        $this->assertFalse($checks['HTTPS']['ok'], 'A page that came over plain HTTP is not ready.');
        $this->assertFalse($checks['Live settings']['ok'], 'The test environment is not production.');
        $this->assertTrue($checks['Database parts']['ok'], $checks['Database parts']['found']);
        $this->assertTrue($checks['Storage folders']['ok']);

        $this->signedIn('platform', null)->get('/platform/server')->assertOk()->assertSee('Server check')->assertSee('Not ready');
        $this->artisan('go-live:check')->assertFailed();

        // the first platform admin of a new server is made from the command line
        $username = 'p8-'.uniqid();
        $this->artisan('platform:admin', ['username' => $username])->assertFailed();
        $this->artisan('platform:admin', ['username' => $username, '--name' => 'Petro Platform'])->assertSuccessful();
        $this->assertTrue((bool) $this->owner()->table('users')->where('username', $username)->value('is_platform_admin'));
        $this->artisan('platform:admin', ['username' => $username, '--remove' => true])->assertSuccessful();
        $this->assertFalse((bool) $this->owner()->table('users')->where('username', $username)->value('is_platform_admin'));
    }
}
