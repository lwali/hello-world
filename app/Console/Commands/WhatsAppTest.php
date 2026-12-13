<?php

namespace App\Console\Commands;

use App\Messaging\OutboundMessage;
use App\Messaging\ProviderManager;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one WhatsApp message straight through the configured provider, to check
 * the account, the token and the sending number. It does not touch the outbox
 * or a church's units.
 *
 * With no options it sends "hello_world", the wording every new WhatsApp
 * Business account has approved from the start. To try one of our own wordings
 * once WhatsApp has approved it, name it and give its values in order.
 */
class WhatsAppTest extends Command
{
    protected $signature = 'whatsapp:test
        {number? : The phone to write to, as 2557...; MESSAGING_WHATSAPP_TEST_NUMBER when left out}
        {--template=hello_world : The registered name of an approved wording}
        {--language=en_US : The wording\'s language as WhatsApp writes it}
        {--value=* : The values of the wording, in order}';

    protected $description = 'Send one test WhatsApp message through the configured WhatsApp provider';

    public function handle(ProviderManager $providers): int
    {
        $number = $this->argument('number') ?: config('messaging.whatsapp_test_number');

        if (! $number) {
            $this->error('Give a phone number, or set MESSAGING_WHATSAPP_TEST_NUMBER.');

            return self::FAILURE;
        }

        $values = array_values(array_map('strval', (array) $this->option('value')));

        try {
            $message = new OutboundMessage(
                id: 'test-'.Str::uuid(),
                channel: 'whatsapp',
                to: $number,
                body: 'WhatsApp wording '.$this->option('template').($values ? ': '.implode(' | ', $values) : ''),
                template: ['name' => (string) $this->option('template'), 'language' => (string) $this->option('language'), 'parameters' => $values],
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
            $this->warn('The stand-in sends nothing. To reach a phone, set MESSAGING_WHATSAPP_PROVIDER=meta with the WHATSAPP_ lines and, where an only-to list is set, list this number in it.');
        }

        return self::SUCCESS;
    }
}
