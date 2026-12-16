<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\People\ReceiptSms;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Receipt messages by SMS switched on or off for many people at once (part
 * 52). Who changes is the database's answer; these tests drive the screen and
 * look at what was recorded.
 */
class SmsReceiptsForManyTest extends TestCase
{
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

    /** First names in the group who have receipt messages by SMS on. */
    private function on(string $group, string $channel = 'sms'): array
    {
        return $this->owner()->table('group_memberships as gm')->join('people as p', 'p.id', '=', 'gm.person_id')
            ->join('notification_preferences as np', 'np.person_id', '=', 'p.id')
            ->where('gm.group_id', $group)->where('np.channel', $channel)->where('np.event_type', 'receipt_issued')->where('np.enabled', true)
            ->orderBy('p.first_name')->pluck('p.first_name')->all();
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

    public function test_a_group_is_switched_on_and_off_and_a_persons_own_no_is_kept(): void
    {
        $this->service();
        $group = $this->group();

        $this->onScreen('clerk', fn () => Livewire::test(ReceiptSms::class)
            ->set('who', 'groups')
            ->set('groupIds', [$group])
            ->assertSee('It will be switched on for 3 people.')
            ->assertSee('1 with no mobile phone on record')
            ->assertSee('2 of them have the same phone number as someone else on record.')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Receipt messages by SMS are now on for 3 people.')
            ->assertSee('3 who have it on already'));

        $this->assertSame(['Debora', 'Rehema', 'Yohana'], $this->on($group));

        // Debora says no, on her own page or in the member app: she also has email
        $debora = $this->owner()->table('people as p')->join('group_memberships as gm', 'gm.person_id', '=', 'p.id')
            ->where('gm.group_id', $group)->where('p.first_name', 'Debora')->value('p.id');
        $this->asUser('clerk', function () use ($debora) {
            DB::connection('staff')->update("update people set email = 'debora@example.org' where id = ?", [$debora]);
            DatabaseFunction::call('set_receipt_messages', [$debora, '{email}']);
        });

        $this->onScreen('admin', fn () => Livewire::test(ReceiptSms::class)
            ->set('who', 'groups')->set('groupIds', [$group])
            ->assertSee('It will be switched on for 0 people.')
            ->assertSee('1 for whom it was switched off before')
            ->set('includeSwitchedOff', true)
            ->assertSee('It will be switched on for 1 person.'));
        $this->assertSame(['Rehema', 'Yohana'], $this->on($group));

        $this->onScreen('treasurer', fn () => Livewire::test(ReceiptSms::class)
            ->set('turn', 'off')->set('who', 'groups')->set('groupIds', [$group])
            ->assertSee('It will be switched off for 2 people.')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Receipt messages by SMS are now off for 2 people.'));

        $this->assertSame([], $this->on($group));
        $this->assertSame(['Debora'], $this->on($group, 'email'));      // only SMS changes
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

        $this->assertSame([], $this->on($group));
    }
}
