<?php

namespace App\Messaging;

/** One message as the database wrote it. The wording is final; providers only carry it. */
final readonly class OutboundMessage
{
    public function __construct(
        public string $id,
        public string $channel,          // sms, email, whatsapp
        public string $to,
        public string $body,
        public ?string $subject = null,
        public ?string $senderId = null, // SMS sender name
    ) {}
}
