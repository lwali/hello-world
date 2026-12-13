<?php

namespace App\Messaging\Providers;

use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\SendResult;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Carries WhatsApp messages through Meta's WhatsApp Cloud API: one POST to
 * /{version}/{phone-number-id}/messages per message, with the platform's
 * access token as a Bearer token.
 *
 * A business may start a conversation only with a wording WhatsApp approved
 * beforehand, so every message goes as a "template": its registered name, its
 * language and the values in order, as the database fixed them when it wrote
 * the message (part 41). A message without one is not sent.
 *
 * Meta answers {"messages": [{"id": "wamid..."}]} when it accepts the message,
 * or {"error": {"message": ..., "code": ..., "error_data": {"details": ...}}}.
 * Accepted is not delivered: Meta posts the delivery report to
 * /webhooks/whatsapp afterwards (App\Http\Controllers\WhatsAppWebhook).
 */
class WhatsAppCloudProvider implements MessageProvider
{
    public function name(): string
    {
        return 'meta';
    }

    public static function configured(): bool
    {
        return (bool) config('services.whatsapp.token') && (bool) config('services.whatsapp.phone_number_id');
    }

    public function send(OutboundMessage $message): SendResult
    {
        $token = config('services.whatsapp.token');
        $phoneNumberId = config('services.whatsapp.phone_number_id');

        if (! $token) {
            throw new RuntimeException('The WhatsApp access token is not set (WHATSAPP_TOKEN).');
        }

        if (! $phoneNumberId) {
            throw new RuntimeException('The id of the WhatsApp sending number is not set (WHATSAPP_PHONE_NUMBER_ID).');
        }

        if ($message->template === null) {
            return SendResult::failed('WhatsApp carries approved wordings only, and this message has none.');
        }

        // Digits only, the international way: 255712000001.
        $recipient = preg_replace('/\D+/', '', $message->to);

        if (strlen($recipient) < 9 || strlen($recipient) > 15) {
            return SendResult::failed("Not a phone number: {$message->to}");
        }

        $template = ['name' => $message->template['name'], 'language' => ['code' => $message->template['language']]];

        if ($message->template['parameters'] !== []) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn (string $value) => ['type' => 'text', 'text' => $value], $message->template['parameters']),
            ]];
        }

        $response = Http::baseUrl(rtrim((string) config('services.whatsapp.base_url'), '/').'/'.trim((string) config('services.whatsapp.version'), '/'))
            ->withToken($token)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout((int) config('services.whatsapp.timeout', 20))
            ->post(rawurlencode((string) $phoneNumberId).'/messages', [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $recipient,
                'type' => 'template',
                'template' => $template,
            ]);

        $id = $response->json('messages.0.id');

        if ($response->successful() && is_string($id) && $id !== '') {
            return SendResult::sent($id);
        }

        return SendResult::failed(self::reason($response->status(), $response->json('error')));
    }

    /** Meta's refusal in one line: "WhatsApp 400: (131026) Message undeliverable. The number is not on WhatsApp". */
    public static function reason(?int $status, mixed $error): string
    {
        $parts = [];

        if (is_array($error)) {
            $message = $error['message'] ?? null;
            $details = $error['error_data']['details'] ?? null;
            $code = $error['code'] ?? null;
            $parts[] = (is_scalar($code) ? "({$code}) " : '').(is_string($message) && $message !== '' ? $message : 'no reason given');

            if (is_string($details) && $details !== '' && $details !== $message) {
                $parts[] = $details;
            }
        }

        return mb_substr('WhatsApp'.($status === null ? '' : " {$status}").': '.($parts === [] ? 'no reason given' : implode('. ', $parts)), 0, 500);
    }
}
