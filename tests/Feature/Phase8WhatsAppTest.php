<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Member;
use App\Livewire\People;
use App\Livewire\Platform;
use App\Livewire\Settings;
use App\Member\MemberSession;
use App\Messaging\OutboundMessage;
use App\Messaging\ProviderManager;
use App\Messaging\Providers\WhatsAppCloudProvider;
use App\Models\User;
use Closure;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 8: WhatsApp messages (part 41). The wording, who is written to, what
 * it costs and whether it arrived are the database's; these tests drive the
 * screens, the message sender and Meta's delivery reports and then look at
 * what the database kept. Meta is never reached: every answer here is made up.
 */
class Phase8WhatsAppTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private const GRACE_PHONE = '+255712000001';

    private const SEND = 'https://graph.facebook.com/v27.0/1234567890/messages';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'messaging.channels.whatsapp' => 'meta',
            'messaging.whatsapp_only_to' => [],
            'services.whatsapp.base_url' => 'https://graph.facebook.com',
            'services.whatsapp.version' => 'v27.0',
            'services.whatsapp.token' => 'test-token',
            'services.whatsapp.phone_number_id' => '1234567890',
            'services.whatsapp.app_secret' => 'app-secret',
            'services.whatsapp.verify_token' => 'our-verify-word',
            'services.whatsapp.webhook_retry_ms' => 0,
        ]);

        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();

        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------------

    /** Nothing of these tests is left waiting for the sender in another test, and Grace starts with no choice. */
    private function clean(): void
    {
        $this->owner()->update("update notification_outbox set status = 'cancelled' where status in ('queued', 'held', 'failed', 'sending')");
        $this->owner()->delete('delete from notification_preferences where person_id = ?', [self::GRACE]);
        $this->owner()->update("update whatsapp_templates set status = 'draft', status_note = null");
    }

    private function approveWordings(): void
    {
        $this->owner()->update("update whatsapp_templates set status = 'approved'");
    }

    /** The demo church has the WhatsApp service, or has it no longer. */
    private function whatsappService(bool $on = true): void
    {
        $this->asUser('platform', function () use ($on) {
            $db = DB::connection('staff');
            $has = (bool) $db->scalar("select church_has_service(?, 'whatsapp')", [Demo::CHURCH_A]);

            if ($on && ! $has) {
                DatabaseFunction::call('subscribe_church', [Demo::CHURCH_A, 'whatsapp', 'free', now()->subDay()->toDateString(), now()->addDays(60)->toDateString(), 'trial']);
            } elseif (! $on && $has) {
                $id = $db->table('church_subscriptions')->where('church_id', Demo::CHURCH_A)->where('service_code', 'whatsapp')
                    ->whereIn('status', ['trial', 'active', 'past_due', 'suspended'])->value('id');
                DatabaseFunction::call('set_church_subscription_status', [$id, 'cancelled', 'Ended for a test']);
            }
        });
    }

    /** The church's WhatsApp units, a balance of their own. */
    private function balance(): int
    {
        return (int) $this->owner()->table('whatsapp_credit_ledger')->where('church_id', Demo::CHURCH_A)->sum('units');
    }

    private function smsBalance(): int
    {
        return (int) $this->owner()->table('sms_credit_ledger')->where('church_id', Demo::CHURCH_A)->sum('units');
    }

    /** Grace asks for her receipt messages on these channels; the Clerk records it. */
    private function graceChooses(string ...$channels): void
    {
        $this->asUser('clerk', fn () => DatabaseFunction::call('set_receipt_messages', [self::GRACE, '{'.implode(',', $channels).'}']));
    }

    /** A receipt for Grace whose messages the teller lets out at once. Returns the receipt id. */
    private function receiptForGrace(): string
    {
        $receipt = $this->issueReceipt('teller1', self::GRACE);
        $this->asUser('teller1', fn () => DatabaseFunction::call('release_held_notifications', [$receipt]));

        return $receipt;
    }

    private function message(string $receipt): ?object
    {
        return $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->where('channel', 'whatsapp')->first();
    }

    /** Meta's report about one message, signed as Meta signs it. */
    private function report(array $status, string $secret = 'app-secret')
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [[
            'field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'statuses' => [$status]],
        ]]]]]);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
    }

    private function memberLogin(): string
    {
        $user = $this->owner()->table('users')->where('username', self::GRACE_PHONE)->value('id');

        if (! $user) {
            $user = (string) Str::uuid();
            $this->owner()->insert(
                'insert into users (id, username, phone, full_name, password_hash, must_change_password) values (?, ?, ?, ?, ?, false)',
                [$user, self::GRACE_PHONE, self::GRACE_PHONE, 'Member Grace', self::demoHash()]
            );
        }

        if (! $this->owner()->table('member_logins')->where('person_id', self::GRACE)->where('status', '<>', 'revoked')->exists()) {
            $this->asUser('clerk', fn () => DB::connection('staff')->select('select grant_member_login(?, ?)', [self::GRACE, $user]));
        }
        $this->owner()->update("update member_logins set status = 'active', status_reason = null where person_id = ? and status = 'suspended'", [self::GRACE]);

        return $user;
    }

    private function onMemberScreen(string $userId, Closure $work)
    {
        $this->actingAs(User::findOrFail($userId));
        $this->withSession([MemberSession::CHURCH => Demo::CHURCH_A]);
        $db = DB::connection('member');

        return $db->transaction(function () use ($db, $userId, $work) {
            $db->select("select set_config('app.current_church_id', ?, true), set_config('app.current_user_id', ?, true)", [Demo::CHURCH_A, $userId]);

            return $work($db);
        });
    }

    // ---- the provider ------------------------------------------------------------

    public function test_a_message_is_posted_to_meta_as_the_approved_wording_with_its_values(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.ABC']]])]);

        $result = app(ProviderManager::class)->forMessage($message = new OutboundMessage(
            id: 'x', channel: 'whatsapp', to: self::GRACE_PHONE, body: 'Asante Grace.',
            template: ['name' => 'ghala_receipt_issued_giver', 'language' => 'sw', 'parameters' => ['Grace', 'TZS']],
        ))->send($message);

        $this->assertTrue($result->ok);
        $this->assertSame('wamid.ABC', $result->providerMessageId);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::SEND
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request->data() === [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => '255712000001', 'type' => 'template',
                'template' => ['name' => 'ghala_receipt_issued_giver', 'language' => ['code' => 'sw'], 'components' => [[
                    'type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Grace'], ['type' => 'text', 'text' => 'TZS']],
                ]]],
            ]);
    }

    public function test_a_refusal_is_a_failure_with_metas_reason_and_nothing_goes_without_a_wording_or_a_key(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => '(#132001) Template name does not exist in the translation', 'code' => 132001,
                'error_data' => ['details' => 'template name (ghala_x) does not exist in sw']]], 404)
            ->push('<html>Bad gateway</html>', 502)]);

        $provider = app(WhatsAppCloudProvider::class);
        $message = new OutboundMessage('x', 'whatsapp', self::GRACE_PHONE, 'Hi', template: ['name' => 'ghala_x', 'language' => 'sw', 'parameters' => []]);

        $this->assertSame('WhatsApp 404: (132001) (#132001) Template name does not exist in the translation. template name (ghala_x) does not exist in sw', $provider->send($message)->error);
        $this->assertSame('WhatsApp 502: no reason given', $provider->send($message)->error);
        Http::assertSentCount(2);

        // free text is not sent, nor anything to what is not a phone
        $this->assertFalse($provider->send(new OutboundMessage('y', 'whatsapp', self::GRACE_PHONE, 'Free text'))->ok);
        $this->assertFalse($provider->send(new OutboundMessage('z', 'whatsapp', '0712', 'Hi', template: $message->template))->ok);

        config(['services.whatsapp.token' => null]);
        try {
            $provider->send($message);
            $this->fail('Sent with no access token.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('WHATSAPP_TOKEN', $e->getMessage());
        }

        Http::assertSentCount(2);
    }

    public function test_on_a_test_copy_only_the_listed_phones_get_a_real_whatsapp_message(): void
    {
        config(['messaging.whatsapp_only_to' => ['255712000001']]);
        $providers = app(ProviderManager::class);

        $this->assertSame('meta', $providers->forMessage(new OutboundMessage('a', 'whatsapp', self::GRACE_PHONE, 'Hi'))->name());
        $this->assertSame('standin', $providers->forMessage(new OutboundMessage('b', 'whatsapp', '255712000002', 'Hi'))->name());

        Log::shouldReceive('channel')->with('messages')->once()->andReturnSelf();
        Log::shouldReceive('info')->once();
        $this->artisan('whatsapp:test', ['number' => '255712000002'])->expectsOutputToContain('The stand-in sends nothing')->assertSuccessful();

        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.T']]])]);
        $this->artisan('whatsapp:test', ['number' => '255712000001'])->expectsOutputToContain('Handed to meta for 255712000001 (reference wamid.T)')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request['template'] === ['name' => 'hello_world', 'language' => ['code' => 'en_US']]);
    }

    // ---- the platform's wordings -----------------------------------------------------

    public function test_the_platform_admin_keeps_the_wordings_and_only_an_approved_one_is_used(): void
    {
        $id = $this->owner()->table('whatsapp_templates')->where(['event_type' => 'receipt_issued', 'audience' => 'giver', 'language' => 'sw'])->value('id');

        $this->onScreen('platform', function () use ($id) {
            Livewire::test(Platform\WhatsApp::class)
                ->assertSee('ghala_receipt_issued_giver')
                // as it is typed into WhatsApp Manager, and which value is which
                ->assertSee('Asante {{1}}. {{2}} limepokea matoleo yako. Risiti {{3}} ya tarehe {{4}}: {{5}}. Jumla {{6}} {{7}}. Mungu akubariki.', false)
                ->assertSee('giver_name')
                ->call('mark', $id)->set('status', 'approved')->set('note', 'Approved 13 Dec')->call('setStatus')->assertHasNoErrors()
                ->assertSee('The state of the wording was recorded.')
                // a wording WhatsApp would refuse, and a name the database does not fill in
                ->call('edit', $id)->set('body', '{{giver_name}}, asante.')->call('save')->assertHasErrors('database')
                ->set('body', 'Asante {{giver_name}}, {{recipient_name}} ameona.')->call('save')->assertHasErrors('database')
                ->set('templateName', 'Ghala Receipt')->set('body', 'Asante {{giver_name}} kwa matoleo.')->call('save')->assertHasErrors('database');
        }, null);

        $row = $this->owner()->table('whatsapp_templates')->where('id', $id)->first();
        $this->assertSame('approved', $row->status);
        $this->assertSame('Approved 13 Dec', $row->status_note);

        // changing the text of an approved wording makes it a draft again: WhatsApp must approve the new text
        $this->onScreen('platform', function () use ($id) {
            Livewire::test(Platform\WhatsApp::class)
                ->call('edit', $id)->set('body', 'Asante {{giver_name}}. Risiti {{receipt_number}} imetolewa.')->call('save')->assertHasNoErrors();
        }, null);
        $this->assertSame('draft', $this->owner()->table('whatsapp_templates')->where('id', $id)->value('status'));

        // a church's own Administrator does not open the screen or change a wording
        $this->signedIn('admin')->get('/platform/whatsapp')->assertForbidden();
        try {
            $this->asUser('admin', fn () => DatabaseFunction::call('set_whatsapp_template_status', [$id, 'approved']));
            $this->fail('A church admin approved a WhatsApp wording.');
        } catch (DatabaseRefusal) {
        }

        // put the seeded wording back for the tests that follow
        $this->asUser('platform', fn () => DatabaseFunction::call('save_whatsapp_template', ['receipt_issued', 'giver', 'sw', 'ghala_receipt_issued_giver', 'sw',
            'Asante {{giver_name}}. {{church_name}} limepokea matoleo yako. Risiti {{receipt_number}} ya tarehe {{date}}: {{lines}}. Jumla {{currency}} {{total}}. Mungu akubariki.']));
    }

    // ---- a person's choice, the message, its units and its delivery ---------------------

    public function test_the_office_records_how_a_persons_receipt_messages_come(): void
    {
        $this->whatsappService(false);

        // the church has no WhatsApp service: the database refuses that channel, in plain words
        $this->onScreen('clerk', function () {
            Livewire::test(People\Show::class, ['person' => self::GRACE])
                ->assertDontSee('Grace gets no message when a receipt is issued.')        // SMS is on for everyone with a phone (part 61)
                ->call('show', 'messages')->assertSet('receiptBy.sms', true)->assertSet('receiptBy.whatsapp', false)
                ->set('receiptBy.whatsapp', true)->call('saveMessages')
                ->assertHasErrors('database')->assertSee('This church does not send WhatsApp messages at present');
        });
        $this->assertSame(0, $this->owner()->table('notification_preferences')->where('person_id', self::GRACE)->count());

        $this->whatsappService();

        $this->onScreen('clerk', function () {
            Livewire::test(People\Show::class, ['person' => self::GRACE])
                ->call('show', 'messages')->set('receiptBy.whatsapp', true)->set('receiptBy.email', true)->call('saveMessages')
                ->assertHasNoErrors()->assertSee('Saved. It holds for receipts issued from now on.');
        });

        // the choice covers the receipt and its cancellation
        $chosen = $this->owner()->table('notification_preferences')->where('person_id', self::GRACE)->where('enabled', true)
            ->orderBy('channel')->orderBy('event_type')->get()->map(fn ($row) => "{$row->channel}:{$row->event_type}")->all();
        $this->assertSame(['sms:receipt_issued', 'sms:receipt_voided', 'email:receipt_issued', 'email:receipt_voided', 'whatsapp:receipt_issued', 'whatsapp:receipt_voided'], $chosen);

        // unticking switches it off; a teller, who does not keep the membership record, cannot set it
        $this->graceChooses('email');
        $this->assertFalse((bool) $this->owner()->table('notification_preferences')->where('person_id', self::GRACE)->where('channel', 'whatsapp')->where('enabled', true)->exists());
        // and SMS, left out, is written down as a "no"
        $this->assertTrue($this->owner()->table('notification_preferences')->where(['person_id' => self::GRACE, 'channel' => 'sms', 'event_type' => 'receipt_issued', 'enabled' => false])->exists());

        try {
            $this->asUser('teller1', fn () => DatabaseFunction::call('set_receipt_messages', [self::GRACE, '{}']));
            $this->fail('A teller changed how a person is written to.');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('You do not have permission', $e->getMessage());
        }

        // someone with no phone cannot be written to on a phone
        try {
            $this->asUser('clerk', fn () => DatabaseFunction::call('set_receipt_messages', ['00000000-0000-4000-8000-000000000e02', '{whatsapp}']));
            $this->fail('WhatsApp was chosen for a person with no phone.');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('no mobile phone number on record', $e->getMessage());
        }
    }

    public function test_a_receipt_goes_out_on_whatsapp_uses_units_and_metas_report_closes_it(): void
    {
        $this->whatsappService();
        $this->approveWordings();
        $this->graceChooses('whatsapp');

        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.RECEIPT1']]])]);

        $receipt = $this->receiptForGrace();
        $row = $this->message($receipt);

        // written in the church's language from the approved wording, the values in WhatsApp's order
        $this->assertSame('queued', $row->status);
        $template = json_decode($row->whatsapp_template, true);
        $this->assertSame('ghala_receipt_issued_giver', $template['name']);
        $this->assertSame('sw', $template['language']);
        $this->assertCount(7, $template['parameters']);
        $this->assertSame('Grace Mushi', $template['parameters'][0]);
        $this->assertStringStartsWith('Asante Grace Mushi. ', $row->rendered_body);
        $this->assertStringNotContainsString('{{', $row->rendered_body);

        $before = $this->balance();
        $sms = $this->smsBalance();
        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();

        $row = $this->message($receipt);
        $this->assertSame('sent', $row->status);
        $this->assertSame('meta', $row->provider);
        $this->assertSame('wamid.RECEIPT1', $row->provider_message_id);
        // one WhatsApp unit, from the WhatsApp units; the SMS credit is not touched
        $this->assertSame($before - 1, $this->balance());
        $this->assertSame($sms, $this->smsBalance());

        Http::assertSent(fn (Request $request) => $request->url() === self::SEND && $request['to'] === '255712000001'
            && $request['template']['name'] === 'ghala_receipt_issued_giver'
            && array_column($request['template']['components'][0]['parameters'], 'text') === $template['parameters']);

        // Meta says it was sent (nothing new), then delivered, then read
        $this->report(['id' => 'wamid.RECEIPT1', 'status' => 'sent', 'timestamp' => (string) now()->timestamp])->assertOk();
        $this->assertSame('sent', $this->message($receipt)->status);

        $this->report(['id' => 'wamid.RECEIPT1', 'status' => 'delivered', 'timestamp' => (string) now()->subSeconds(5)->timestamp])->assertOk();
        $row = $this->message($receipt);
        $this->assertSame('delivered', $row->status);
        $this->assertSame('delivered', $row->delivery_status);
        $this->assertNotNull($row->delivered_at);

        $this->report(['id' => 'wamid.RECEIPT1', 'status' => 'read', 'timestamp' => (string) now()->timestamp])->assertOk();
        $this->assertSame('delivered', $this->message($receipt)->status);
        $this->assertSame($before - 1, $this->balance());

        // the receipt's page shows it
        $this->signedIn('treasurer')->get("/receipts/{$receipt}")->assertOk()->assertSee('WhatsApp')->assertSee('Asante Grace Mushi.');
    }

    public function test_a_message_whatsapp_could_not_deliver_keeps_metas_reason(): void
    {
        $this->whatsappService();
        $this->approveWordings();
        $this->graceChooses('whatsapp');

        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.LOST']]])]);

        $receipt = $this->receiptForGrace();
        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();

        $this->report(['id' => 'wamid.LOST', 'status' => 'failed', 'timestamp' => (string) now()->timestamp, 'errors' => [[
            'code' => 131026, 'title' => 'Message undeliverable', 'message' => 'Message undeliverable',
            'error_data' => ['details' => 'The recipient phone number is not a WhatsApp phone number'],
        ]]])->assertOk();

        $row = $this->message($receipt);
        $this->assertSame('sent', $row->status);
        $this->assertSame('not_delivered', $row->delivery_status);
        $this->assertSame('WhatsApp: (131026) Message undeliverable. The recipient phone number is not a WhatsApp phone number', $row->last_error);

        // a report about a message that is not ours is taken and changes nothing
        $this->report(['id' => 'wamid.UNKNOWN', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp])->assertOk();
    }

    public function test_with_no_approved_wording_or_no_service_the_message_is_cancelled_and_says_why(): void
    {
        $this->whatsappService();
        $this->graceChooses('whatsapp');
        Http::fake();

        // the wordings are still drafts
        $row = $this->message($this->receiptForGrace());
        $this->assertSame('cancelled', $row->status);
        $this->assertSame('no approved WhatsApp wording for receipt_issued / giver', $row->cancelled_reason);

        // only the English wording is approved: a Swahili church's message goes out in English
        $this->owner()->update("update whatsapp_templates set status = 'approved' where language = 'en'");
        $row = $this->message($this->receiptForGrace());
        $this->assertSame('queued', $row->status);
        $this->assertStringStartsWith('Thank you Grace Mushi. ', $row->rendered_body);
        $this->owner()->update("update notification_outbox set status = 'cancelled' where id = ?", [$row->id]);

        // the church's WhatsApp service has ended: Grace's choice stays, the message is not written to be sent
        $this->approveWordings();
        $this->whatsappService(false);
        $row = $this->message($this->receiptForGrace());
        $this->assertSame('cancelled', $row->status);
        $this->assertSame('no active whatsapp subscription', $row->cancelled_reason);

        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();
        Http::assertNothingSent();
    }

    // ---- WhatsApp units, apart from SMS units ---------------------------------------------

    public function test_whatsapp_units_are_a_balance_of_their_own_topped_up_by_hand_or_by_a_paid_invoice(): void
    {
        $this->whatsappService();
        $before = $this->balance();
        $sms = $this->smsBalance();

        // by hand, on the church's page
        $this->onScreen('platform', function () {
            Livewire::test(Platform\Church::class, ['church' => Demo::CHURCH_A])
                ->assertSee('WhatsApp units')
                ->set('waUnits', '300')->set('waReference', 'MP-300')->call('addWhatsAppCredit')->assertHasNoErrors()
                ->assertSee('WhatsApp units recorded.')
                // a correction needs a note
                ->set('waUnits', '-50')->set('waCreditType', 'adjustment')->call('addWhatsAppCredit')->assertHasErrors('database')
                ->set('waCreditNote', 'Counted twice')->call('addWhatsAppCredit')->assertHasNoErrors();
        }, null);
        $this->assertSame($before + 250, $this->balance());

        // on an invoice: the units are added when it is paid in full, and not before
        $invoice = $this->asUser('platform', fn () => DatabaseFunction::value('issue_invoice', [Demo::CHURCH_A, json_encode([
            ['kind' => 'whatsapp_units', 'units' => 1000, 'amount' => 12000],
        ])]));
        $this->assertSame($before + 250, $this->balance());
        $this->asUser('platform', fn () => DatabaseFunction::call('record_invoice_payment', [$invoice, 12000, null, 'mobile_money', 'MP-1000']));
        $this->assertSame($before + 1250, $this->balance());
        $this->assertSame($sms, $this->smsBalance());

        $number = $this->owner()->table('platform_invoices')->where('id', $invoice)->value('invoice_number');
        $this->assertSame(1000, (int) $this->owner()->table('whatsapp_credit_ledger')->where('reference', $number)->sum('units'));

        // the church sees its WhatsApp units beside its SMS credit; a church user cannot add any
        $this->signedIn('treasurer')->get('/billing')->assertOk()->assertSee('WhatsApp units');
        try {
            $this->asUser('treasurer', fn () => DatabaseFunction::call('add_whatsapp_credit', [Demo::CHURCH_A, 5000]));
            $this->fail('A church user added WhatsApp units.');
        } catch (DatabaseRefusal) {
        }
        $this->assertSame($before + 1250, $this->balance());

        // low units show in the frame of a church that has the service
        $this->asUser('platform', fn () => DatabaseFunction::call('add_whatsapp_credit', [Demo::CHURCH_A, 40 - $this->balance(), 'adjustment', null, 'Set for a test']));
        $this->signedIn('treasurer')->get('/billing')->assertOk()->assertSee('WhatsApp units are low: 40 left.');
        $this->asUser('platform', fn () => DatabaseFunction::call('add_whatsapp_credit', [Demo::CHURCH_A, 1000, 'adjustment', null, 'Set for a test']));
        $this->signedIn('treasurer')->get('/billing')->assertOk()->assertDontSee('WhatsApp units are low');

        // the church sets its own figure for the warning (Church settings); empty goes back to the platform's 100
        $now = $this->balance();
        $this->onScreen('admin', function () use ($now) {
            Livewire::test(Settings\Church::class)
                ->assertSee('Warn when WhatsApp units fall to')->assertSet('whatsapp_low_threshold', '')
                ->set('whatsapp_low_threshold', '-1')->call('saveSettings')->assertHasErrors('whatsapp_low_threshold')
                ->set('whatsapp_low_threshold', (string) ($now + 5))->call('saveSettings')->assertHasNoErrors();
        });
        $this->assertSame((string) ($now + 5), $this->owner()->table('church_settings')->where('church_id', Demo::CHURCH_A)->where('key', 'whatsapp.low_credit_threshold')->value('value'));
        $this->signedIn('treasurer')->get('/billing')->assertOk()->assertSee('WhatsApp units are low');
        // the SMS warning keeps its own figure
        $this->assertNotSame($now + 5, (int) $this->owner()->scalar('select threshold from v_sms_credit where church_id = ?', [Demo::CHURCH_A]));

        $this->onScreen('admin', fn () => Livewire::test(Settings\Church::class)->set('whatsapp_low_threshold', '')->call('saveSettings')->assertHasNoErrors());
        $this->assertFalse($this->owner()->table('church_settings')->where('church_id', Demo::CHURCH_A)->where('key', 'whatsapp.low_credit_threshold')->exists());
        $this->signedIn('treasurer')->get('/billing')->assertOk()->assertDontSee('WhatsApp units are low');

        // a teller, who does not set the church up, cannot change the figure
        try {
            $this->asUser('teller1', fn () => DB::connection('staff')->insert("insert into church_settings (church_id, key, value) values (current_church_id(), 'whatsapp.low_credit_threshold', '5')"));
            $this->fail('A teller changed a church setting.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('You do not have permission', $e->getMessage());
        }
    }

    // ---- Meta's reports ----------------------------------------------------------------

    public function test_meta_proves_itself_before_a_report_is_taken(): void
    {
        // setting the webhook up: our own word comes back with Meta's challenge
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=our-verify-word&hub.challenge=1158201444')
            ->assertOk()->assertSee('1158201444');
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=a-guess&hub.challenge=1')->assertForbidden();

        // a report that Meta did not sign is turned away
        $this->report(['id' => 'wamid.X', 'status' => 'delivered'], 'someone-elses-secret')->assertForbidden();
        $this->post('/webhooks/whatsapp', ['entry' => []])->assertForbidden();

        // and so is every report while the app secret is not set
        config(['services.whatsapp.app_secret' => null]);
        $this->report(['id' => 'wamid.X', 'status' => 'delivered'], '')->assertForbidden();
    }

    // ---- the member app ------------------------------------------------------------------

    public function test_a_member_chooses_whatsapp_in_the_member_app_and_the_office_sees_it(): void
    {
        $this->whatsappService();
        $grace = $this->memberLogin();

        $this->onMemberScreen($grace, function () {
            Livewire::test(Member\Me::class)
                ->assertSee('My receipt messages')->assertSee('WhatsApp')->assertSet('receiptBy.whatsapp', false)
                ->set('receiptBy.whatsapp', true)->call('saveMessages')->assertHasNoErrors()
                ->assertSee('Saved. It holds for receipts issued from now on.');
        });

        $this->assertTrue($this->owner()->table('notification_preferences')->where(['person_id' => self::GRACE, 'channel' => 'whatsapp', 'event_type' => 'receipt_issued', 'enabled' => true])->exists());
        $this->assertTrue($this->owner()->table('member_messages')->where('sender_kind', 'system')->where('body', 'Receipt messages changed in the member app: sms, whatsapp.')->exists());

        // a member cannot set anyone else's, and the office's step is not theirs to call
        try {
            $this->onMemberScreen($grace, fn ($db) => $db->select("select set_receipt_messages('00000000-0000-4000-8000-000000000e02', '{email}')"));
            $this->fail('The member app called the office\'s step.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }

        // a church without the service does not offer WhatsApp to a member who has not chosen it
        $this->owner()->delete('delete from notification_preferences where person_id = ?', [self::GRACE]);
        $this->whatsappService(false);
        $this->onMemberScreen($grace, fn () => Livewire::test(Member\Me::class)->assertSee('My receipt messages')->assertDontSee('WhatsApp'));
    }
}
