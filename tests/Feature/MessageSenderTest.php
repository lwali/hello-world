<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\SendResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

class MessageSenderTest extends TestCase
{
    use IssuesReceipts;

    private const CHILD = '00000000-0000-4000-8000-000000000e02';

    /** A receipt for the child, whose aunt is told by email; released by the teller. */
    private function queueOneMessage(): string
    {
        $this->owner()->delete('delete from notification_contacts');
        $this->owner()->update("update notification_outbox set status = 'cancelled' where status in ('queued', 'held', 'failed', 'sending')");

        $this->asUser('clerk', fn () => DB::connection('staff')->insert(
            "insert into notification_contacts (church_id, subject_person_id, recipient_name, relationship, channel, address, events)
             values (current_church_id(), ?, 'Aunt Rehema', 'guardian', 'email', 'rehema@example.org', '{receipt_issued}')",
            [self::CHILD]
        ));

        $receipt = $this->issueReceipt('teller1', self::CHILD);

        $this->asUser('teller1', fn () => DatabaseFunction::call('release_held_notifications', [$receipt]));

        return $receipt;
    }

    public function test_a_message_goes_through_the_stand_in_provider_and_is_recorded_as_sent(): void
    {
        Log::shouldReceive('channel')->with('messages')->once()->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(fn ($line) => $line === 'email to rehema@example.org');

        $receipt = $this->queueOneMessage();

        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();

        $row = $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->first();

        $this->assertSame('sent', $row->status);
        $this->assertSame('standin', $row->provider);
        $this->assertStringStartsWith('standin-', $row->provider_message_id);
        $this->assertNotNull($row->sent_at);
        $this->assertNotEmpty($row->rendered_body);

        // nothing is sent twice
        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();
        $this->assertSame(1, $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->value('attempts'));
    }

    public function test_a_provider_failure_is_recorded_and_left_for_the_database_to_retry(): void
    {
        $receipt = $this->queueOneMessage();

        config(['messaging.providers.broken' => BrokenProvider::class, 'messaging.channels.email' => 'broken']);

        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();

        $row = $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->first();

        $this->assertSame('failed', $row->status);
        $this->assertSame('broken', $row->provider);
        $this->assertSame('The gateway is down', $row->last_error);
        $this->assertGreaterThan(now(), $row->next_attempt_at);
    }
}

class BrokenProvider implements MessageProvider
{
    public function name(): string
    {
        return 'broken';
    }

    public function send(OutboundMessage $message): SendResult
    {
        throw new \RuntimeException('The gateway is down');
    }
}
