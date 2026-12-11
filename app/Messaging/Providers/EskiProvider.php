<?php

namespace App\Messaging\Providers;

use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\SendResult;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Carries SMS through Eski SMS (https://eskisms.com/docs): one POST to
 * /api/v3/sms/send per message, with the account's API key as a Bearer token.
 *
 * Eski answers with {"status": "success" | "error" | "info", "message": ..., "data": {...}}.
 * Only "success" means the message was accepted; "info" on HTTP 200 is a refusal
 * by the network, with the reason in "message". The cost Eski reports is in its
 * own SMS units, and that is what is recorded against the message.
 */
class EskiProvider implements MessageProvider
{
    public function name(): string
    {
        return 'eski';
    }

    public function send(OutboundMessage $message): SendResult
    {
        $token = config('services.eski.token');
        $senderId = $message->senderId ?: config('services.eski.sender_id');

        if (! $token) {
            throw new RuntimeException('The Eski API key is not set (ESKI_API_TOKEN).');
        }

        if (! $senderId) {
            throw new RuntimeException('No SMS sender name: the church has none approved and ESKI_SENDER_ID is not set.');
        }

        // Digits only, so a number can never be read as a comma-separated bulk list.
        $recipient = preg_replace('/\D+/', '', $message->to);

        if (strlen($recipient) < 9 || strlen($recipient) > 15) {
            return SendResult::failed("Not a phone number: {$message->to}");
        }

        $response = Http::baseUrl(rtrim((string) config('services.eski.base_url'), '/'))
            ->withToken($token)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout((int) config('services.eski.timeout', 20))
            ->post('sms/send', [
                'recipient' => $recipient,
                'message' => $message->body,
                'sender_id' => $senderId,
                // "plain" is the GSM alphabet; anything beyond plain letters goes as unicode
                'type' => preg_match('/[^\x20-\x7E\r\n]/', $message->body) ? 'unicode' : 'plain',
            ]);

        $status = $response->json('status');

        if ($response->successful() && $status === 'success') {
            $cost = $response->json('data.cost');

            return SendResult::sent(
                $response->json('data.uid'),
                is_numeric($cost) ? (float) $cost : null,
            );
        }

        $reason = $response->json('message');

        return SendResult::failed(mb_substr(
            'Eski '.$response->status().': '.(is_string($reason) && $reason !== '' ? $reason : 'no reason given'),
            0, 500
        ));
    }
}
