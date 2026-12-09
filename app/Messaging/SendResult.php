<?php

namespace App\Messaging;

final readonly class SendResult
{
    private function __construct(
        public bool $ok,
        public ?string $providerMessageId = null,
        public ?string $error = null,
        public ?float $cost = null,
    ) {}

    public static function sent(?string $providerMessageId = null, ?float $cost = null): self
    {
        return new self(true, $providerMessageId, null, $cost);
    }

    public static function failed(string $error): self
    {
        return new self(false, null, $error);
    }
}
