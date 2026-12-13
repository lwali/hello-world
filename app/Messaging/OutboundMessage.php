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
        /**
         * WhatsApp only: the approved wording the message was written from, as the
         * database fixed it (part 41). The body above is the same wording filled in.
         *
         * @var array{name: string, language: string, parameters: list<string>}|null
         */
        public ?array $template = null,
    ) {}

    /** The database's whatsapp_template column (JSON text, or nothing) as the array above. */
    public static function template(mixed $json): ?array
    {
        $template = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($template) || ! is_string($template['name'] ?? null) || ! is_string($template['language'] ?? null)) {
            return null;
        }

        return [
            'name' => $template['name'],
            'language' => $template['language'],
            'parameters' => array_values(array_map('strval', (array) ($template['parameters'] ?? []))),
        ];
    }
}
