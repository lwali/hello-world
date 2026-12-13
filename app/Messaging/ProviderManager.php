<?php

namespace App\Messaging;

use InvalidArgumentException;

/** Picks the provider configured for a channel (config/messaging.php). */
class ProviderManager
{
    /** @var array<string, MessageProvider> */
    private array $resolved = [];

    public function forChannel(string $channel): MessageProvider
    {
        $name = config("messaging.channels.{$channel}");

        if (! $name) {
            throw new InvalidArgumentException("No message provider is configured for the {$channel} channel.");
        }

        return $this->named($name);
    }

    /**
     * The provider that carries this message. On a test copy MESSAGING_SMS_ONLY_TO
     * lists the only phones a real SMS may reach: any other SMS goes to the
     * stand-in, which logs it and sends nothing. The same holds for WhatsApp
     * (MESSAGING_WHATSAPP_ONLY_TO, or the SMS list when that is not given).
     */
    public function forMessage(OutboundMessage $message): MessageProvider
    {
        // WhatsApp goes to a phone too, and has its own list (the SMS list unless another is given)
        $allowed = match ($message->channel) {
            'sms' => config('messaging.sms_only_to', []),
            'whatsapp' => config('messaging.whatsapp_only_to', []),
            default => [],
        };

        if ($allowed !== []
            && ! in_array(self::digits($message->to), array_map(self::digits(...), $allowed), true)) {
            return $this->named('standin');
        }

        return $this->forChannel($message->channel);
    }

    private static function digits(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone);
    }

    /**
     * The names of the listed providers that can be asked for delivery reports.
     *
     * @return list<string>
     */
    public function reportingDelivery(): array
    {
        return array_keys(array_filter(
            (array) config('messaging.providers'),
            fn ($class) => is_subclass_of($class, ReportsDelivery::class)
        ));
    }

    public function named(string $name): MessageProvider
    {
        return $this->resolved[$name] ??= $this->make($name);
    }

    private function make(string $name): MessageProvider
    {
        $class = config("messaging.providers.{$name}");

        if (! $class || ! is_subclass_of($class, MessageProvider::class)) {
            throw new InvalidArgumentException("Message provider [{$name}] is not listed in config/messaging.php.");
        }

        return app($class);
    }
}
