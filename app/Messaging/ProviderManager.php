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
