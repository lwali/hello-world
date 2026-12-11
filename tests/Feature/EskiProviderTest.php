<?php

namespace Tests\Feature;

use App\Messaging\OutboundMessage;
use App\Messaging\ProviderManager;
use App\Messaging\Providers\EskiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Eski is never reached from a test: every answer here is a made-up one. */
class EskiProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'messaging.channels.sms' => 'eski',
            'messaging.sms_only_to' => [],
            'services.eski.base_url' => 'https://eskisms.com/api/v3',
            'services.eski.token' => 'test-token',
            'services.eski.sender_id' => 'GHALA',
        ]);
    }

    private function sms(string $body = 'Umepokea risiti', ?string $senderId = 'MIKOCHENI', string $to = '+255 700 000 001'): OutboundMessage
    {
        return new OutboundMessage(id: 'x', channel: 'sms', to: $to, body: $body, senderId: $senderId);
    }

    private function accepted(): array
    {
        return ['status' => 'success', 'message' => 'Message accepted for delivery',
            'data' => ['uid' => 'abc123', 'status' => 'queued', 'sms_count' => 2, 'cost' => '2']];
    }

    public function test_eski_is_the_provider_listed_for_sms(): void
    {
        $this->assertInstanceOf(EskiProvider::class, app(ProviderManager::class)->forMessage($this->sms()));
    }

    public function test_a_message_is_posted_with_the_key_and_the_church_sender_name(): void
    {
        Http::fake(['eskisms.com/*' => Http::response($this->accepted())]);

        $result = app(EskiProvider::class)->send($this->sms());

        $this->assertTrue($result->ok);
        $this->assertSame('abc123', $result->providerMessageId);
        $this->assertSame(2.0, $result->cost);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://eskisms.com/api/v3/sms/send'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request->data() === ['recipient' => '255700000001', 'message' => 'Umepokea risiti', 'sender_id' => 'MIKOCHENI', 'type' => 'plain']);
    }

    public function test_the_account_sender_name_is_used_when_the_church_has_none(): void
    {
        Http::fake(['eskisms.com/*' => Http::response($this->accepted())]);

        app(EskiProvider::class)->send($this->sms(senderId: null));

        Http::assertSent(fn (Request $request) => $request['sender_id'] === 'GHALA');
    }

    public function test_wording_beyond_plain_letters_goes_as_unicode(): void
    {
        Http::fake(['eskisms.com/*' => Http::response($this->accepted())]);

        app(EskiProvider::class)->send($this->sms('Asante — Mungu akubariki'));

        Http::assertSent(fn (Request $request) => $request['type'] === 'unicode');
    }

    public function test_a_refusal_is_a_failure_with_eskis_reason(): void
    {
        Http::fake(['eskisms.com/*' => Http::sequence()
            ->push(['status' => 'error', 'message' => 'Sender ID "MIKOCHENI" is not authorized to send this message.'], 403)
            ->push(['status' => 'info', 'message' => 'The network refused the message'], 200)
            ->push(['message' => 'Unauthenticated.'], 401)
            ->push('<html>Server error</html>', 500)]);

        $provider = app(EskiProvider::class);

        $this->assertSame('Eski 403: Sender ID "MIKOCHENI" is not authorized to send this message.', $provider->send($this->sms())->error);
        $this->assertSame('Eski 200: The network refused the message', $provider->send($this->sms())->error);
        $this->assertSame('Eski 401: Unauthenticated.', $provider->send($this->sms())->error);

        $last = $provider->send($this->sms());
        $this->assertFalse($last->ok);
        $this->assertSame('Eski 500: no reason given', $last->error);
    }

    public function test_something_that_is_not_a_phone_number_is_not_sent(): void
    {
        Http::fake();

        $result = app(EskiProvider::class)->send($this->sms(to: '0700'));

        $this->assertFalse($result->ok);
        Http::assertNothingSent();
    }

    public function test_nothing_is_sent_without_a_key_or_a_sender_name(): void
    {
        Http::fake();

        config(['services.eski.sender_id' => null]);
        try {
            app(EskiProvider::class)->send($this->sms(senderId: null));
            $this->fail('Sent with no sender name.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ESKI_SENDER_ID', $e->getMessage());
        }

        config(['services.eski.token' => null]);
        try {
            app(EskiProvider::class)->send($this->sms());
            $this->fail('Sent with no key.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ESKI_API_TOKEN', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_the_test_command_reports_a_line_that_is_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('Could not reach eskisms.com'));

        $this->artisan('sms:test', ['number' => '255700000001'])
            ->expectsOutputToContain('Could not reach eskisms.com')
            ->assertFailed();
    }
}
