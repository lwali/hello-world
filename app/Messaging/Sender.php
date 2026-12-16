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
 * and mark_signup_sms(), and an SMS to many people through claim_bulk_sms() and
 * mark_bulk_sms() (part 33).
 *
 * checkDeliveries() asks the provider afterwards whether each sent SMS reached
 * the phone: claim_delivery_checks() says which to ask about and when, and
 * mark_delivery() records the answer.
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
            $result = $this->sendNotification($row);
            $count[$result->ok ? 'sent' : 'failed']++;
        }

        foreach ($this->sendSignupCodes($limit) as $outcome => $n) {
            $count[$outcome] += $n;
        }

        foreach ($db->select('select * from claim_bulk_sms(?)', [$limit]) as $row) {
            [$provider, $result] = $this->hand(new OutboundMessage(
                id: $row->recipient_id,
                channel: 'sms',
                to: $row->phone,
                body: (string) $row->body,
                senderId: $row->sender_id,
            ));

            $db->select(
                'select mark_bulk_sms(?, ?, ?, ?, ?, ?)',
                [$row->recipient_id, $result->ok ? 'true' : 'false', $provider, $result->providerMessageId, $result->error, $result->cost]
            );

            $count[$result->ok ? 'sent' : 'failed']++;
        }

        return $count;
    }

    /**
     * Send the messages named, one at a time, for a person waiting at a screen: it
     * stops after $seconds so the page always answers, and takes a message only
     * when it is about to send it, so none is left half done. The ids come from
     * messages_to_send_now() (part 55), which names one church's messages only.
     *
     * @param  list<string>  $ids
     * @return array{sent: int, failed: int, left: int} left: not reached in the time
     */
    public function sendThese(array $ids, float $seconds = 15): array
    {
        $db = DB::connection('worker');
        $count = ['sent' => 0, 'failed' => 0, 'left' => count($ids)];
        $until = microtime(true) + $seconds;
        set_time_limit((int) $seconds + 60);

        foreach ($ids as $id) {
            if (microtime(true) >= $until) {
                break;
            }

            $count['left']--;

            foreach ($db->select('select * from claim_notification(?)', [$id]) as $row) {
                $count[$this->sendNotification($row)->ok ? 'sent' : 'failed']++;
            }
        }

        return $count;
    }

    /** Hand over one claimed row of notification_outbox and report back. */
    private function sendNotification(object $row): SendResult
    {
        [$provider, $result] = $this->hand(new OutboundMessage(
            id: $row->id,
            channel: $row->channel,
            to: $row->recipient_address,
            body: (string) $row->rendered_body,
            subject: $row->rendered_subject,
            senderId: $row->sms_sender_id,
            template: OutboundMessage::template($row->whatsapp_template ?? null),
        ));

        DB::connection('worker')->select(
            'select mark_notification(?, ?, ?, ?, ?, ?)',
            [$row->id, $result->ok ? 'true' : 'false', $provider, $result->providerMessageId, $result->error, $result->cost]
        );

        return $result;
    }

    /**
     * Ask the providers that keep delivery reports about the SMS the database hands out.
     *
     * @return array{delivered: int, not_delivered: int, waiting: int}
     */
    public function checkDeliveries(int $limit = 50): array
    {
        $count = ['delivered' => 0, 'not_delivered' => 0, 'waiting' => 0];
        $names = $this->providers->reportingDelivery();

        if ($names === []) {
            return $count;
        }

        $db = DB::connection('worker');
        $rows = $db->select('select * from claim_delivery_checks(?::text[], ?)', ['{'.implode(',', $names).'}', $limit]);

        foreach ($rows as $row) {
            try {
                $report = $this->providers->named($row->provider)->delivery($row->provider_message_id);
            } catch (Throwable $e) {
                report($e);
                $report = null;      // asked again later
            }

            if ($report === null) {
                $count['waiting']++;

                continue;
            }

            $db->select('select mark_delivery(?, ?, ?, ?, ?)', [
                $row->kind, $row->id, $report->delivered ? 'true' : 'false',
                $report->at?->format('Y-m-d H:i:sP'), $report->detail,
            ]);

            $count[$report->delivered ? 'delivered' : 'not_delivered']++;
        }

        return $count;
    }

    /**
     * The codes for the member app (sign-up, a new password) that are waiting.
     * The member app calls this straight after asking for a code, so the member
     * is not kept waiting for the sender's next round.
     *
     * @return array{sent: int, failed: int}
     */
    public function sendSignupCodes(int $limit = 50): array
    {
        $db = DB::connection('worker');
        $count = ['sent' => 0, 'failed' => 0];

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
            $provider = $this->providers->forMessage($message);
            $name = $provider->name();

            return [$name, $provider->send($message)];
        } catch (Throwable $e) {
            report($e);

            return [$name, SendResult::failed(mb_substr($e->getMessage(), 0, 500))];
        }
    }
}
