<?php

namespace App\Messaging;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The message sender. Runs on the "worker" connection (role notification_worker).
 *
 * It never writes a message: the database fills the outbox and fixes the
 * wording. The sender claims a batch with claim_notifications(), hands each
 * message to the channel's provider, and reports back with mark_notification().
 * Retries and their timing are the database's (attempts, next_attempt_at).
 * Sign-up codes for the member app go the same way through claim_signup_sms()
 * and mark_signup_sms().
 */
class Sender
{
    public function __construct(private ProviderManager $providers) {}

    /** @return array{sent: int, failed: int} */
    public function sendBatch(int $limit = 50): array
    {
        $db = DB::connection('worker');
        $count = ['sent' => 0, 'failed' => 0];

        foreach ($db->select('select * from claim_notifications(?)', [$limit]) as $row) {
            [$provider, $result] = $this->hand(new OutboundMessage(
                id: $row->id,
                channel: $row->channel,
                to: $row->recipient_address,
                body: (string) $row->rendered_body,
                subject: $row->rendered_subject,
                senderId: $row->sms_sender_id,
            ));

            $db->select(
                'select mark_notification(?, ?, ?, ?, ?, ?)',
                [$row->id, $result->ok ? 'true' : 'false', $provider, $result->providerMessageId, $result->error, $result->cost]
            );

            $count[$result->ok ? 'sent' : 'failed']++;
        }

        foreach ($db->select('select * from claim_signup_sms(?)', [$limit]) as $row) {
            [, $result] = $this->hand(new OutboundMessage(
                id: $row->request_id,
                channel: 'sms',
                to: $row->phone,
                body: (string) $row->body,
                senderId: $row->sender_id,
            ));

            $db->select('select mark_signup_sms(?, ?, ?)', [$row->request_id, $result->ok ? 'true' : 'false', $result->providerMessageId]);

            $count[$result->ok ? 'sent' : 'failed']++;
        }

        return $count;
    }

    /** @return array{0: ?string, 1: SendResult} provider name and result */
    private function hand(OutboundMessage $message): array
    {
        $name = null;

        try {
            $provider = $this->providers->forChannel($message->channel);
            $name = $provider->name();

            return [$name, $provider->send($message)];
        } catch (Throwable $e) {
            report($e);

            return [$name, SendResult::failed(mb_substr($e->getMessage(), 0, 500))];
        }
    }
}
