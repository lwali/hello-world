<?php

namespace App\Messaging;

use DateTimeInterface;

final readonly class DeliveryReport
{
    private function __construct(
        public bool $delivered,
        public ?DateTimeInterface $at = null,
        public ?string $detail = null,
    ) {}

    public static function delivered(?DateTimeInterface $at = null): self
    {
        return new self(true, $at);
    }

    public static function notDelivered(string $detail): self
    {
        return new self(false, null, $detail);
    }
}
