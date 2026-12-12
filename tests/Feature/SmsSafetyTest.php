<?php

namespace Tests\Feature;

use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\ProviderManager;
use App\Messaging\SendResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class SmsSafetyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RecordingProvider::$sent = [];
        config(['messaging.providers.recording' => RecordingProvider::class, 'messaging.channels.sms' => 'recording']);
    }

    private function sms(string $to): OutboundMessage
    {
        return new OutboundMessage(id: 'x', channel: 'sms', to: $to, body: 'Hello');
    }

    public function test_with_no_list_every_sms_goes_to_the_real_provider(): void
    {
        config(['messaging.sms_only_to' => []]);

        $this->assertSame('recording', app(ProviderManager::class)->forMessage($this->sms('255700000001'))->name());
    }

    public function test_on_a_test_copy_only_the_listed_phones_get_a_real_sms(): void
    {
        config(['messaging.sms_only_to' => ['255700000001']]);
        $providers = app(ProviderManager::class);

        $this->assertSame('recording', $providers->forMessage($this->sms('255700000001'))->name());
        $this->assertSame('recording', $providers->forMessage($this->sms('+255 700 000 001'))->name());
        $this->assertSame('standin', $providers->forMessage($this->sms('255700000002'))->name());

        // email is not held back by the SMS list
        config(['messaging.channels.email' => 'recording']);
        $this->assertSame('recording', $providers->forMessage(new OutboundMessage('y', 'email', 'a@example.org', 'Hi'))->name());
    }

    public function test_the_test_command_sends_one_sms_to_the_test_number(): void
    {
        config(['messaging.sms_only_to' => [], 'messaging.sms_test_number' => '255700000001']);

        $this->artisan('sms:test')->expectsOutputToContain('Handed to recording for 255700000001')->assertSuccessful();

        $this->assertSame(['255700000001'], RecordingProvider::$sent);
    }

    public function test_the_test_command_does_not_reach_a_phone_off_the_list(): void
    {
        config(['messaging.sms_only_to' => ['255700000001']]);
        Log::shouldReceive('channel')->with('messages')->once()->andReturnSelf();
        Log::shouldReceive('info')->once();

        $this->artisan('sms:test', ['number' => '255700000002'])->expectsOutputToContain('The stand-in sends nothing')->assertSuccessful();

        $this->assertSame([], RecordingProvider::$sent);
    }

    public function test_the_test_command_needs_a_number(): void
    {
        config(['messaging.sms_test_number' => null]);

        $this->artisan('sms:test')->assertFailed();
    }

    public function test_a_test_cannot_reach_an_outside_service(): void
    {
        $this->expectException(RuntimeException::class);

        Http::get('https://example.org/send');
    }
}

class RecordingProvider implements MessageProvider
{
    /** @var list<string> */
    public static array $sent = [];

    public function name(): string
    {
        return 'recording';
    }

    public function send(OutboundMessage $message): SendResult
    {
        self::$sent[] = $message->to;

        return SendResult::sent('rec-1');
    }
}
