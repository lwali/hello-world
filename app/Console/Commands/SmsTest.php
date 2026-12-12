<?php

namespace App\Console\Commands;

use App\Messaging\OutboundMessage;
use App\Messaging\ProviderManager;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one SMS straight through the configured provider, to check the account,
 * the key and the sender name. It does not touch the outbox or a church's credit.
 */
class SmsTest extends Command
{
    protected $signature = 'sms:test
        {number? : The phone to text, as 2557...; MESSAGING_SMS_TEST_NUMBER when left out}
        {--message= : The wording to send}
        {--sender= : The sender name to send under}';

    protected $description = 'Send one test SMS through the configured SMS provider';

    public function handle(ProviderManager $providers): int
    {
        $number = $this->argument('number') ?: config('messaging.sms_test_number');

        if (! $number) {
            $this->error('Give a phone number, or set MESSAGING_SMS_TEST_NUMBER.');

            return self::FAILURE;
        }

        try {
            $message = new OutboundMessage(
                id: 'test-'.Str::uuid(),
                channel: 'sms',
                to: $number,
                body: $this->option('message') ?: 'Ghala: test message. Ujumbe wa majaribio.',
                senderId: $this->option('sender'),
            );
            $provider = $providers->forMessage($message);
            $result = $provider->send($message);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $result->ok) {
            $this->error("{$provider->name()} refused the message: {$result->error}");

            return self::FAILURE;
        }

        $this->info("Handed to {$provider->name()} for {$number}".($result->providerMessageId ? " (reference {$result->providerMessageId})" : '').'.');

        if ($provider->name() === 'standin') {
            $this->warn('The stand-in sends nothing. To reach a phone, set MESSAGING_SMS_PROVIDER to a real provider and, where MESSAGING_SMS_ONLY_TO is set, list this number in it.');
        }

        return self::SUCCESS;
    }
}
