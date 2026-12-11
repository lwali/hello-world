<?php

namespace App\Messaging\Providers;

use App\Messaging\DeliveryReport;
use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\ReportsDelivery;
use App\Messaging\SendResult;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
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
class EskiProvider implements MessageProvider, ReportsDelivery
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

        $response = $this->http($token)
            ->asJson()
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

    /**
     * GET /sms/{uid}: "queued", "submitted" and "enroute" are still on their way;
     * "delivered" is the phone's receipt; anything else is the network's refusal.
     */
    public function delivery(string $providerMessageId): ?DeliveryReport
    {
        $response = $this->http($this->token())->get('sms/'.rawurlencode($providerMessageId));

        if (! $response->successful() || $response->json('status') !== 'success') {
            return null;
        }

        $status = strtolower((string) $response->json('data.status'));

        if ($status === 'delivered') {
            return DeliveryReport::delivered($this->receiptTime($response->json('data.receipt.done_at')));
        }

        if (in_array($status, ['rejected', 'undelivered', 'failed', 'expired', 'deleted'], true)) {
            $verdict = $response->json('data.receipt.verdict');

            return DeliveryReport::notDelivered('Eski: '.$status.(is_string($verdict) && $verdict !== '' ? " ({$verdict})" : ''));
        }

        return null;
    }

    /**
     * GET /balance: what is left on the platform's Eski account, as Eski writes it.
     *
     * @return array{balance: string, expires: ?string}
     */
    public function balance(): array
    {
        $response = $this->http($this->token())->get('balance');

        if (! $response->successful() || $response->json('status') !== 'success') {
            $reason = $response->json('message');

            throw new RuntimeException('Eski '.$response->status().': '.(is_string($reason) && $reason !== '' ? $reason : 'no reason given'));
        }

        return [
            'balance' => (string) $response->json('data.remaining_balance'),
            'expires' => $response->json('data.expired_on') ?: null,
        ];
    }

    /**
     * Eski writes the network's time as "2026-12-11T09:40:00Z", but it is the clock
     * time of the account's time zone, not UTC (seen against its own sent_at). A time
     * that cannot be read, or that would be in the future, is left out.
     */
    private function receiptTime(mixed $at): ?Carbon
    {
        if (! is_string($at) || ! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?/', $at, $m)) {
            return null;
        }

        $time = Carbon::parse($m[0], (string) config('services.eski.timezone', 'Africa/Dar_es_Salaam'));

        return $time->isAfter(now()->addMinutes(5)) ? null : $time;
    }

    private function token(): string
    {
        return (string) (config('services.eski.token') ?: throw new RuntimeException('The Eski API key is not set (ESKI_API_TOKEN).'));
    }

    private function http(string $token): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.eski.base_url'), '/'))
            ->withToken($token)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout((int) config('services.eski.timeout', 20));
    }
}
