<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\People\ReceiptSms;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Receipt messages by SMS: on for every giver with a phone unless it was
 * switched off for them (part 61), and switched off or back on for many people
 * at once (part 52). Who changes is the database's answer; these tests drive
 * the screen and look at what was recorded.
 */
class SmsReceiptsForManyTest extends TestCase
{
    use IssuesReceipts;

    /** The demo church has the SMS service. */
    private function service(): void
    {
        $this->asUser('platform', function () {
            if (! DB::connection('staff')->scalar("select church_has_service(?, 'sms')", [Demo::CHURCH_A])) {
                DatabaseFunction::call('subscribe_church', [Demo::CHURCH_A, 'sms', 'free', now()->subDay()->toDateString(), now()->addDays(60)->toDateString(), 'trial']);
            }
        });
    }

    /** A new group: two people who share a phone, one with their own, one with none. */
    private function group(): string
    {
        return $this->asUser('clerk', function () {
            $db = DB::connection('staff');
            $group = $db->scalar(
                "insert into groups (church_id, group_type_id, name)
                 select current_church_id(), id, ? from group_types where name = 'Department' returning id", ['Receipt SMS '.uniqid()]
            );

            foreach ([['Rehema', '+255755440001'], ['Yohana', '0755 440 001'], ['Debora', '0755 44'.random_int(1000, 9999)], ['Samweli', null]] as [$first, $phone]) {
                $person = $db->scalar(
                    "insert into people (church_id, first_name, last_name, phone_mobile) values (current_church_id(), ?, 'Receiptsms', ?) returning id", [$first, $phone]
                );
                $db->insert(
                    "insert into group_memberships (church_id, group_id, person_id, role_id)
                     select current_church_id(), ?, ?, id from group_roles where name = 'Member'", [$group, $person]
                );
            }

            return $group;
        });
    }

    /** First names in the group whose receipt messages come on that channel today. */
    private function on(string $group, string $channel = 'sms'): array
    {
        return $this->asUser('clerk', fn () => array_column(DB::connection('staff')->select(
            "select p.first_name from group_memberships gm join people p on p.id = gm.person_id
              where gm.group_id = ? and exists (select 1 from receipt_message_choices(p.id) c where c.channel = ? and c.enabled)
              order by p.first_name", [$group, $channel]
        ), 'first_name'));
    }

    private function inGroup(string $group, string $first): string
    {
        return $this->owner()->table('people as p')->join('group_memberships as gm', 'gm.person_id', '=', 'p.id')
            ->where('gm.group_id', $group)->where('p.first_name', $first)->value('p.id');
    }

    /** The phones a receipt's own SMS was written for. */
    private function smsFor(string $receipt): array
    {
        return $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->where('channel', 'sms')
            ->where('audience', 'giver')->whereNotIn('status', ['cancelled'])->pluck('recipient_address')->all();
    }

    public function test_the_screen_opens_only_for_those_who_keep_the_members(): void
    {
        $this->signedIn('teller1')->get('/people/receipt-sms')->assertForbidden();
        $this->get('/people')->assertDontSee('Receipt SMS');

        foreach (['clerk', 'admin', 'treasurer'] as $user) {
            $this->signedIn($user)->get('/people/receipt-sms')->assertOk()->assertSee('Receipt SMS for many people');
        }

        $this->get('/people')->assertOk()->assertSee('/people/receipt-sms');
    }

    public function test_every_giver_with_a_phone_gets_the_sms_paper_receipt_or_not_unless_it_was_switched_off(): void
    {
        $this->service();
        $group = $this->group();
        [$debora, $rehema, $samweli] = [$this->inGroup($group, 'Debora'), $this->inGroup($group, 'Rehema'), $this->inGroup($group, 'Samweli')];

        // nothing was ever said about SMS for any of them
        $this->assertSame(0, $this->owner()->table('notification_preferences')->whereIn('person_id', [$debora, $rehema, $samweli])->count());
        $this->assertSame(['Debora', 'Rehema', 'Yohana'], $this->on($group));

        // Debora wants no paper receipt: the SMS comes all the same
        $this->owner()->update('update people set wants_paper_receipt = false where id = ?', [$debora]);
        $this->assertCount(1, $this->smsFor($this->issueReceipt('teller1', $debora)));
        $this->assertCount(1, $this->smsFor($this->issueReceipt('teller1', $rehema)));

        // no phone, nothing to send
        $this->assertSame([], $this->smsFor($this->issueReceipt('teller1', $samweli)));

        // Rehema says no on her own page: it is written down, and kept
        $this->asUser('clerk', fn () => DatabaseFunction::call('set_receipt_messages', [$rehema, '{}']));
        $this->assertSame([], $this->smsFor($this->issueReceipt('teller1', $rehema)));
        $this->assertSame(['Debora', 'Yohana'], $this->on($group));

        // a number marked as wanting no SMS gets none
        $this->owner()->insert(
            "insert into contact_points (church_id, person_id, channel, address, opted_out_at)
             select church_id, id, 'sms', phone_mobile, now() from people where id = ?", [$debora]
        );
        $this->assertSame([], $this->smsFor($this->issueReceipt('teller1', $debora)));
    }

    public function test_a_church_without_the_sms_service_writes_no_sms(): void
    {
        $this->service();
        $group = $this->group();
        $debora = $this->inGroup($group, 'Debora');

        // the church's SMS service ends
        $this->asUser('platform', function () {
            $id = DB::connection('staff')->table('church_subscriptions')->where('church_id', Demo::CHURCH_A)->where('service_code', 'sms')
                ->whereIn('status', ['trial', 'active', 'past_due', 'suspended'])->value('id');
            DatabaseFunction::call('set_church_subscription_status', [$id, 'cancelled', 'Ended for a test']);
        });

        try {
            // not even a cancelled message is written for a giver who never asked for SMS
            $receipt = $this->issueReceipt('teller1', $debora);
            $this->assertSame(0, $this->owner()->table('notification_outbox')->where('receipt_id', $receipt)->where('channel', 'sms')->count());
        } finally {
            $this->service();       // the tests that follow find the church as it was
        }
    }

    public function test_a_group_is_switched_off_and_back_on_and_a_persons_own_no_is_kept(): void
    {
        $this->service();
        $group = $this->group();

        // on already for the three with a phone; nothing to switch on
        $this->onScreen('clerk', fn () => Livewire::test(ReceiptSms::class)
            ->set('who', 'groups')
            ->set('groupIds', [$group])
            ->assertSee('It will be switched on for 0 people.')
            ->assertSee('3 who have it on already')
            ->assertSee('1 with no mobile phone on record'));

        // Debora says no, on her own page or in the member app: she also has email
        $debora = $this->inGroup($group, 'Debora');
        $this->asUser('clerk', function () use ($debora) {
            DB::connection('staff')->update("update people set email = 'debora@example.org' where id = ?", [$debora]);
            DatabaseFunction::call('set_receipt_messages', [$debora, '{email}']);
        });
        $this->assertSame(['Rehema', 'Yohana'], $this->on($group));

        // the other two are switched off together
        $this->onScreen('treasurer', fn () => Livewire::test(ReceiptSms::class)
            ->set('turn', 'off')->set('who', 'groups')->set('groupIds', [$group])
            ->assertSee('It will be switched off for 2 people.')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Receipt messages by SMS are now off for 2 people.'));

        $this->assertSame([], $this->on($group));
        $this->assertSame(['Debora'], $this->on($group, 'email'));      // only SMS changes
        $this->assertSame([], $this->smsFor($this->issueReceipt('teller1', $this->inGroup($group, 'Rehema'))));

        // back on: a "no" is kept unless asked for, and two of them share a phone
        $this->onScreen('admin', fn () => Livewire::test(ReceiptSms::class)
            ->set('who', 'groups')->set('groupIds', [$group])
            ->assertSee('It will be switched on for 0 people.')
            ->assertSee('3 for whom it was switched off before')
            ->set('includeSwitchedOff', true)
            ->assertSee('It will be switched on for 3 people.')
            ->assertSee('2 of them have the same phone number as someone else on record.')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Receipt messages by SMS are now on for 3 people.'));

        $this->assertSame(['Debora', 'Rehema', 'Yohana'], $this->on($group));
        $this->assertCount(1, $this->smsFor($this->issueReceipt('teller1', $this->inGroup($group, 'Rehema'))));
    }

    public function test_without_the_sms_service_or_the_permission_the_database_refuses(): void
    {
        // the second demo church has no SMS service
        $this->onScreen('admin-b', fn () => Livewire::test(ReceiptSms::class)
            ->assertSee('This church does not have the SMS service yet')
            ->set('who', 'everyone')
            ->call('save')
            ->assertHasErrors('database')
            ->assertSee('This church does not send SMS messages at present'), Demo::CHURCH_B);
        $this->assertSame(0, $this->owner()->table('notification_preferences')->where('church_id', Demo::CHURCH_B)->where('channel', 'sms')->count());

        $this->service();
        $group = $this->group();

        foreach (['teller1' => Demo::CHURCH_A, 'admin-b' => Demo::CHURCH_B] as $user => $church) {
            try {
                $this->asUser($user, fn () => DatabaseFunction::call('set_receipt_sms_for_many', ['true', 'groups', '{'.$group.'}']), $church);
                $this->fail("{$user} switched receipt messages on.");
            } catch (DatabaseRefusal $e) {
                $this->assertSame($user === 'teller1'
                    ? 'You do not have permission to change how receipt messages come (members.manage)'
                    : 'One of the groups chosen is not a group of this church', $e->getMessage());
            }
        }

        // nothing was written down: the three with a phone have it on as before
        $this->assertSame(['Debora', 'Rehema', 'Yohana'], $this->on($group));
        $this->assertSame(0, $this->owner()->table('notification_preferences')->where('channel', 'sms')
            ->whereIn('person_id', $this->owner()->table('group_memberships')->where('group_id', $group)->pluck('person_id'))->count());
    }
}
