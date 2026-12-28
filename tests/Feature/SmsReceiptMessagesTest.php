<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Livewire\Messages\ReceiptMessages;
use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\SendResult;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * The list of receipt messages and what became of each, and sending a church's
 * waiting messages from the screen (part 55). The gateway here is a made-up one.
 */
class SmsReceiptMessagesTest extends TestCase
{
    use IssuesReceipts;

    private const CHILD = '00000000-0000-4000-8000-000000000e02';

    protected function setUp(): void
    {
        parent::setUp();

        ScreenGateway::$sent = [];
        ScreenGateway::$down = false;
        config(['messaging.providers.screen' => ScreenGateway::class, 'messaging.channels.email' => 'screen']);
        Cache::forget('heartbeat.worker');

        $this->owner()->update("update notification_outbox set status = 'cancelled' where status in ('queued', 'held', 'failed', 'sending')");
    }

    /** A receipt whose giver's aunt is told by email (email needs no subscription); its message waits for the day close. */
    private function receipt(string $aunt): object
    {
        $this->owner()->delete('delete from notification_contacts');
        $this->asUser('clerk', fn () => DB::connection('staff')->insert(
            "insert into notification_contacts (church_id, subject_person_id, recipient_name, relationship, channel, address, events)
             values (current_church_id(), ?, ?, 'guardian', 'email', ?, '{receipt_issued}')",
            [self::CHILD, $aunt, strtolower(str_replace(' ', '.', $aunt)).'@example.org']
        ));

        $id = $this->issueReceipt('teller1', self::CHILD);

        return $this->owner()->table('receipts')->where('id', $id)->first();
    }

    private function release(object $receipt): void
    {
        $this->asUser('teller1', fn () => DatabaseFunction::call('release_held_notifications', [$receipt->id]));
    }

    public function test_the_list_opens_for_whoever_may_see_receipts(): void
    {
        $this->signedIn('clerk')->get('/receipt-messages')->assertForbidden();

        foreach (['teller1', 'treasurer', 'admin', 'pastor'] as $user) {
            $this->signedIn($user)->get('/receipt-messages')->assertOk()->assertSee('Receipt messages');
        }
    }

    public function test_a_message_is_found_and_its_state_followed_until_it_is_sent_from_the_screen(): void
    {
        $first = $this->receipt('Aunt Salome');

        // held: the button is not offered, because nothing is in line yet
        $this->onScreen('treasurer', fn () => Livewire::test(ReceiptMessages::class)
            ->assertSee($first->receipt_number)->assertSee('Aunt Salome')->assertSee('Held until the Sabbath close is approved: 1')
            ->assertSee('The message sender is not running')
            ->assertDontSee('Send waiting messages now'));

        $this->release($first);

        // a pastor reads the list and has no button; going around the screen is refused
        $this->onScreen('pastor', fn () => Livewire::test(ReceiptMessages::class)
            ->assertSee('Waiting to be sent: 1')->assertDontSee('Send waiting messages now')
            ->call('sendWaiting')->assertHasErrors('database'));
        $this->assertSame([], ScreenGateway::$sent);

        $this->onScreen('teller1', fn () => Livewire::test(ReceiptMessages::class)
            ->set('query', $first->receipt_number)      // other tests leave sent messages behind
            ->assertSee('Send waiting messages now')
            ->call('sendWaiting')
            ->assertHasNoErrors()
            ->assertSee('1 message was sent.')
            ->assertSee('Sent, no delivery report yet: 1')
            ->assertDontSee('Send waiting messages now'));
        $this->assertSame(['aunt.salome@example.org'], ScreenGateway::$sent);

        // the sender coming along afterwards does not send it again
        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();
        $this->assertCount(1, ScreenGateway::$sent);

        // now the sender has been seen; and the filters find the message or leave it out
        $this->onScreen('treasurer', fn () => Livewire::test(ReceiptMessages::class)
            ->assertDontSee('The message sender is not running')
            ->set('query', 'salome')->assertSee($first->receipt_number)
            ->set('query', $first->receipt_number)->assertSee('Aunt Salome')
            ->set('query', 'nobody at all')->assertDontSee('Aunt Salome')->assertSee('No message for this choice.')
            ->set('query', $first->receipt_number)->set('state', 'failed')->assertDontSee('Aunt Salome')
            ->set('state', '')->set('to', now()->subDays(3)->toDateString())->assertDontSee('Aunt Salome'));
    }

    public function test_a_message_that_failed_shows_why_and_is_tried_again_at_once(): void
    {
        $receipt = $this->receipt('Aunt Lydia');
        $this->release($receipt);
        ScreenGateway::$down = true;

        $this->onScreen('teller1', fn () => Livewire::test(ReceiptMessages::class)
            ->call('sendWaiting')
            ->assertSee('0 messages were sent. 1 could not be sent; the reason is in the list.')
            ->assertSee('The gateway is down')->assertSee('Tried 1 time; it will be tried again.')
            ->assertSee('Send waiting messages now'));

        ScreenGateway::$down = false;
        $this->onScreen('teller1', fn () => Livewire::test(ReceiptMessages::class)->call('sendWaiting')->assertSee('1 message was sent.'));
        $this->assertSame('sent', $this->owner()->table('notification_outbox')->where('receipt_id', $receipt->id)->value('status'));
    }

    public function test_a_church_sends_and_sees_only_its_own_messages(): void
    {
        $receipt = $this->receipt('Aunt Priscilla');
        $this->release($receipt);

        $this->onScreen('admin-b', fn () => Livewire::test(ReceiptMessages::class)
            ->assertDontSee('Aunt Priscilla')->assertDontSee('Send waiting messages now')
            ->call('sendWaiting')->assertSee('0 messages were sent.'), Demo::CHURCH_B);

        $this->assertSame([], ScreenGateway::$sent);
        $this->assertSame('queued', $this->owner()->table('notification_outbox')->where('receipt_id', $receipt->id)->value('status'));
    }

    public function test_a_phone_is_found_however_it_is_written(): void
    {
        $receipt = $this->receipt('Aunt Eunice');
        // the list reads the address as it was written; this row stands for an SMS
        $this->owner()->statement('alter table notification_outbox disable trigger trg_outbox_guard');
        $this->owner()->update("update notification_outbox set recipient_address = '+255784000555', channel = 'sms' where receipt_id = ?", [$receipt->id]);
        $this->owner()->statement('alter table notification_outbox enable trigger trg_outbox_guard');

        foreach (['0784 000 555', '+255784000555', '784000555'] as $typed) {
            $this->onScreen('treasurer', fn () => Livewire::test(ReceiptMessages::class)->set('query', $typed)->assertSee('Aunt Eunice'));
        }

        $this->onScreen('treasurer', fn () => Livewire::test(ReceiptMessages::class)->set('query', '0784 000 556')->assertDontSee('Aunt Eunice'));
    }
}

class ScreenGateway implements MessageProvider
{
    /** @var list<string> */
    public static array $sent = [];

    public static bool $down = false;

    public function name(): string
    {
        return 'screen';
    }

    public function send(OutboundMessage $message): SendResult
    {
        if (self::$down) {
            return SendResult::failed('The gateway is down');
        }

        self::$sent[] = $message->to;

        return SendResult::sent('screen-1');
    }
}
