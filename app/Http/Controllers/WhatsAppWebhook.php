<?php

namespace App\Http\Controllers;

use App\Messaging\Providers\WhatsAppCloudProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where Meta tells the platform what became of a WhatsApp message.
 *
 * GET  /webhooks/whatsapp : Meta checks the address once, when the webhook is
 *      set up: it sends our own verify token and a challenge to give back.
 * POST /webhooks/whatsapp : the reports. Each is signed with the app secret
 *      (X-Hub-Signature-256 over the body as it came); one that is not signed
 *      so is turned away. A "delivered" or "read" report closes the message, a
 *      "failed" one records Meta's reason; the database finds the message by
 *      Meta's reference (mark_provider_delivery, part 41).
 *
 * What people write back to the number is not read here.
 */
class WhatsAppWebhook extends Controller
{
    public function verify(Request $request): Response
    {
        $ours = (string) config('services.whatsapp.verify_token');

        // PHP reads hub.mode as hub_mode
        if ($ours === '' || $request->query('hub_mode') !== 'subscribe'
            || ! hash_equals($ours, (string) $request->query('hub_verify_token'))) {
            return response('Forbidden', 403);
        }

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request): Response
    {
        $secret = (string) config('services.whatsapp.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');

        if ($secret === '' || ! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            return response('Forbidden', 403);
        }

        $reports = [];

        foreach ((array) $request->json('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                foreach ((array) ($change['value']['statuses'] ?? []) as $status) {
                    $report = $this->report($status);

                    if ($report !== null) {
                        $reports[] = $report;
                    }
                }
            }
        }

        $waiting = $this->record($reports);

        // A report can arrive before the sender has written Meta's reference down: look once more.
        if ($waiting !== []) {
            usleep((int) config('services.whatsapp.webhook_retry_ms', 1500) * 1000);
            $this->record($waiting);
        }

        return response('OK', 200);
    }

    /** @return array{id: string, delivered: bool, at: ?string, detail: ?string}|null */
    private function report(mixed $status): ?array
    {
        if (! is_array($status) || ! is_string($status['id'] ?? null) || $status['id'] === '') {
            return null;
        }

        $state = $status['status'] ?? null;

        if (! in_array($state, ['delivered', 'read', 'failed'], true)) {
            return null;            // "sent" says nothing new
        }

        $at = is_numeric($status['timestamp'] ?? null) ? Carbon::createFromTimestamp((int) $status['timestamp'])->format('Y-m-d H:i:sP') : null;

        return [
            'id' => $status['id'],
            'delivered' => $state !== 'failed',
            'at' => $at,
            'detail' => $state === 'failed' ? WhatsAppCloudProvider::reason(null, $this->error($status['errors'][0] ?? null)) : null,
        ];
    }

    /** A webhook error is {"code", "title", "message", "error_data": {"details"}}: the shape reason() reads. */
    private function error(mixed $error): ?array
    {
        if (! is_array($error)) {
            return null;
        }

        return ['code' => $error['code'] ?? null, 'message' => $error['message'] ?? ($error['title'] ?? null), 'error_data' => $error['error_data'] ?? null];
    }

    /**
     * @param  list<array{id: string, delivered: bool, at: ?string, detail: ?string}>  $reports
     * @return list<array{id: string, delivered: bool, at: ?string, detail: ?string}> those no message was found for
     */
    private function record(array $reports): array
    {
        $missing = [];

        foreach ($reports as $report) {
            $found = DB::connection('worker')->scalar('select mark_provider_delivery(?, ?, ?, ?, ?)', [
                'meta', $report['id'], $report['delivered'] ? 'true' : 'false', $report['at'], $report['detail'],
            ]);

            if (! $found) {
                $missing[] = $report;
            }
        }

        return $missing;
    }
}
