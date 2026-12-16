<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\People;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase 8: a member transfers between two churches on the platform (part 42).
 * The demo church (A) and the second demo church (B) each do their own part on
 * the Membership transfers screen; the database moves the record on acceptance.
 */
class Phase8TransfersTest extends TestCase
{
    // ---- helpers ---------------------------------------------------------------

    private function person(string $church, string $first, string $last, string $status = 'member', ?string $phone = null): string
    {
        $id = (string) Str::uuid();
        $this->owner()->insert(
            'insert into people (id, church_id, first_name, last_name, phone_mobile, membership_status, date_of_birth) values (?, ?, ?, ?, ?, ?::membership_status_type, ?)',
            [$id, $church, $first, $last, $phone, $status, '1985-03-04']
        );

        return $id;
    }

    private function refused(string $user, string $church, string $function, array $arguments, string $because): void
    {
        try {
            $this->asUser($user, fn () => DatabaseFunction::call($function, $arguments), $church);
            $this->fail("{$user} was allowed {$function}");
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString($because, $e->getMessage());
        }
    }

    private function take(string $user, string $church, string $function, array $arguments): mixed
    {
        $rows = $this->asUser($user, fn () => DatabaseFunction::call($function, $arguments), $church);

        return array_values((array) ($rows[0] ?? []))[0] ?? null;
    }

    private function transfer(string $id): object
    {
        return $this->owner()->table('membership_transfers')->where('id', $id)->first();
    }

    private function standing(string $personId): string
    {
        return $this->owner()->table('people')->where('id', $personId)->value('membership_status');
    }

    // ---- tests -----------------------------------------------------------------

    public function test_the_screen_opens_by_permission_and_lists_the_other_churches(): void
    {
        $this->signedIn('clerk')->get('/member-transfers')->assertOk()
            ->assertSee('Membership transfers')->assertSee('Start a transfer')->assertSee('Second Church (demo)')
            ->assertDontSee('Mikocheni SDA (demo)</option>', false);

        // a pastor reads people, so reads the list, but starts nothing; a teller does not open it
        $this->signedIn('pastor')->get('/member-transfers')->assertOk()->assertDontSee('Start a transfer');
        $this->signedIn('teller1')->get('/member-transfers')->assertForbidden();
        $anyone = $this->person(Demo::CHURCH_A, 'Tito', 'Teller-'.Str::random(5));
        $this->refused('teller1', Demo::CHURCH_A, 'request_transfer_out', [$anyone, Demo::CHURCH_B, null], 'You do not have permission to start a membership transfer');

        // the table is written by the steps only
        try {
            $this->asUser('clerk', fn () => DB::connection('staff')->table('membership_transfers')->insert([
                'from_church_id' => Demo::CHURCH_A, 'to_church_id' => Demo::CHURCH_B, 'person_name' => 'By hand',
            ]));
            $this->fail('A transfer was written by hand');
        } catch (QueryException $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }
    }

    public function test_a_family_moves_one_by_one_and_is_a_family_again_in_the_new_church(): void
    {
        $tag = Str::random(5);
        $last = 'Mrema-'.$tag;
        $father = $this->person(Demo::CHURCH_A, 'Juma', $last, 'member', '+2557130'.random_int(10000, 99999));
        $mother = $this->person(Demo::CHURCH_A, 'Neema', $last);
        $child = $this->person(Demo::CHURCH_A, 'Amani', $last, 'non_member');
        $o = $this->owner();
        $o->insert("insert into membership_events (church_id, person_id, event_type, event_date, place) values (?, ?, 'baptism', '2001-06-09', 'Dodoma')", [Demo::CHURCH_A, $father]);
        $o->insert("insert into marriages (church_id, spouse_a_id, spouse_b_id, marriage_date) values (?, ?, ?, '2010-01-10')", [Demo::CHURCH_A, $father, $mother]);
        $o->insert('insert into parent_child (church_id, parent_id, child_id) values (?, ?, ?), (?, ?, ?)', [Demo::CHURCH_A, $father, $child, Demo::CHURCH_A, $mother, $child]);
        $household = (string) Str::uuid();
        $o->insert('insert into households (id, church_id, name, head_person_id, city) values (?, ?, ?, ?, ?)', [$household, Demo::CHURCH_A, 'Family '.$last, $father, 'Dar es Salaam']);
        $o->insert("insert into household_members (church_id, household_id, person_id, role) values (?, ?, ?, 'head'), (?, ?, ?, 'spouse'), (?, ?, ?, 'child')",
            [Demo::CHURCH_A, $household, $father, Demo::CHURCH_A, $household, $mother, Demo::CHURCH_A, $household, $child]);
        // the father uses the member app
        $login = (string) Str::uuid();
        $o->insert('insert into users (id, username, phone, full_name, password_hash, must_change_password) values (?, ?, ?, ?, ?, false)',
            [$login, 'm-'.$tag, 'm-'.$tag, 'Juma '.$last, self::demoHash()]);
        $o->insert('insert into member_logins (church_id, user_id, person_id) values (?, ?, ?)', [Demo::CHURCH_A, $login, $father]);
        // and has a place in a group
        $group = $o->table('groups')->where('church_id', Demo::CHURCH_A)->value('id');
        $role = $o->table('group_roles')->where('church_id', Demo::CHURCH_A)->value('id');
        if ($group && $role) {
            $o->insert('insert into group_memberships (church_id, group_id, person_id, role_id) values (?, ?, ?, ?)', [Demo::CHURCH_A, $group, $father, $role]);
        }

        // 1. the receiving church asks, in words: it cannot see the other church's people
        $this->onScreen('admin-b', fn () => Livewire::test(People\Transfers::class)
            ->set('direction', 'in')->set('otherChurch', Demo::CHURCH_A)
            ->call('start')->assertHasErrors('personName')
            ->set('personName', 'Juma '.$last)->set('personPhone', '0713 000 000')
            ->call('start')->assertHasNoErrors()->assertSee('The other church has been asked for the letter.')
            ->assertSee('We asked for the letter'), Demo::CHURCH_B);

        $t1 = $o->table('membership_transfers')->where('person_name', 'Juma '.$last)->value('id');
        $this->assertNull($this->transfer($t1)->from_person_id);

        // it is the sending church's turn: the receiving church cannot accept yet, nor grant the letter
        $this->refused('admin-b', Demo::CHURCH_B, 'accept_transfer', [$t1, null, null, null], 'once the other church has granted the letter');
        $this->refused('admin-b', Demo::CHURCH_B, 'grant_transfer_letter', [$t1, null, null, null, null], 'That is not a transfer out of this church');

        // 2. the sending church says who it is and grants the letter
        $this->onScreen('clerk', fn () => Livewire::test(People\Transfers::class)
            ->assertSee('They ask for the letter')->assertSee('Say which of your people this is')
            ->call('act', $t1, 'letter')
            ->call('grantLetter')->assertHasErrors('database')->assertSee('Say which person on your records this is')
            ->call('pick', $father)
            ->set('boardVote', '2026-12-01')->set('churchVote', '2026-12-05')
            ->call('grantLetter')->assertHasNoErrors()->assertSee('The letter is granted.')
            ->assertSee('Letter granted, they are to accept'));

        $this->assertSame('letter_sent', $this->transfer($t1)->status);
        $this->assertSame('member', $this->standing($father), 'nothing moves before the other church accepts');
        // one transfer under way per person
        $this->refused('clerk', Demo::CHURCH_A, 'request_transfer_out', [$father, Demo::CHURCH_B, null], 'already has a transfer under way');

        // 3. the receiving church accepts: the record moves
        $this->onScreen('admin-b', fn () => Livewire::test(People\Transfers::class)
            ->assertSee('Letter granted, to accept')->assertSee('Baptised member')
            ->call('act', $t1, 'accept')
            ->set('churchVote', '2026-12-12')->set('memberNumber', 'B-'.$tag)
            ->call('accept')->assertHasNoErrors()->assertSee('Accepted. The member is now on this church\'s records.')
            ->assertSee('member app login')->assertSee('a new household'), Demo::CHURCH_B);

        $done = $this->transfer($t1);
        $this->assertSame('accepted', $done->status);
        $newFather = $done->to_person_id;
        $there = $o->table('people')->where('id', $newFather)->first();
        $this->assertSame([Demo::CHURCH_B, 'Juma', $last, 'member', 'B-'.$tag, '1985-03-04'],
            [$there->church_id, $there->first_name, $there->last_name, $there->membership_status, $there->member_number, $there->date_of_birth]);
        $this->assertSame('transferred_out', $this->standing($father));
        // history on both sides: baptism carried over, transfer in there, transfer out here with the votes
        $this->assertSame(['baptism', 'transfer_in'], $o->table('membership_events')->where('person_id', $newFather)->orderBy('event_date')->pluck('event_type')->all());
        $out = $o->table('membership_events')->where('person_id', $father)->where('event_type', 'transfer_out')->first();
        $this->assertSame([Demo::CHURCH_B, $t1, '2026-12-05'], [$out->other_church_id, $out->transfer_id, $out->business_vote_date]);
        // the member app login opens the new church; the group place in the old church ended
        $this->assertTrue($o->table('member_logins')->where('church_id', Demo::CHURCH_B)->where('user_id', $login)->where('person_id', $newFather)->where('status', 'active')->exists());
        $this->assertFalse($o->table('group_memberships')->where('person_id', $father)->whereNull('end_date')->exists());
        // a household of his own in the new church, with him at its head
        $newHousehold = $o->table('household_members')->where('person_id', $newFather)->value('household_id');
        $this->assertSame(['Family '.$last, $newFather], array_values((array) $o->table('households')->where('id', $newHousehold)->first(['name', 'head_person_id'])));

        // 4. the mother and the child follow, started by the sending church from the person's page
        $this->signedIn('clerk')->get("/people/{$mother}")->assertOk()->assertSee('Transfer to another church');
        $this->onScreen('clerk', fn () => Livewire::withQueryParams(['person' => $mother])->test(People\Transfers::class)
            ->assertSet('direction', 'out')->assertSee('Neema '.$last)
            ->set('otherChurch', Demo::CHURCH_B)
            ->call('start')->assertHasNoErrors()->assertSee('The transfer is started.'));
        $t2 = $o->table('membership_transfers')->where('from_person_id', $mother)->value('id');
        $t3 = $this->take('clerk', Demo::CHURCH_A, 'request_transfer_out', [$child, Demo::CHURCH_B, 'With the parents']);
        $this->take('clerk', Demo::CHURCH_A, 'grant_transfer_letter', [$t2, null, null, null, null]);
        $this->take('clerk', Demo::CHURCH_A, 'grant_transfer_letter', [$t3, null, null, null, null]);
        $newMother = $this->take('admin-b', Demo::CHURCH_B, 'accept_transfer', [$t2, null, null, null]);
        $newChild = $this->take('admin-b', Demo::CHURCH_B, 'accept_transfer', [$t3, null, null, null]);

        $this->assertSame('member', $this->standing($newMother));
        $this->assertSame('non_member', $this->standing($newChild), 'a child who was not baptised stays a non-member');
        $this->assertSame('transferred_out', $this->standing($child));
        $this->assertTrue($o->table('marriages')->where('church_id', Demo::CHURCH_B)
            ->whereIn('spouse_a_id', [$newFather, $newMother])->whereIn('spouse_b_id', [$newFather, $newMother])->where('marriage_date', '2010-01-10')->exists());
        $this->assertEqualsCanonicalizing([$newFather, $newMother],
            $o->table('parent_child')->where('church_id', Demo::CHURCH_B)->where('child_id', $newChild)->pluck('parent_id')->all());
        $this->assertSame([$newHousehold], $o->table('household_members')->whereIn('person_id', [$newMother, $newChild])->distinct()->pluck('household_id')->all());
        $this->assertSame(['joined', 2], [json_decode($this->transfer($t3)->moved)->household, json_decode($this->transfer($t3)->moved)->family_links]);

        // both churches see the finished transfers; the old record keeps its place in the sending church
        $this->signedIn('clerk')->get('/member-transfers')->assertOk()->assertSee('Going to Second Church (demo)')->assertSee('Accepted');
        $this->signedIn('clerk')->get("/people/{$father}")->assertOk()->assertSee('Transferred out')->assertDontSee('Transfer to another church');
    }

    public function test_declining_taking_back_and_whose_turn_it_is(): void
    {
        $last = 'Kimaro-'.Str::random(5);
        $one = $this->person(Demo::CHURCH_A, 'Rehema', $last);

        // the sending church starts, then takes it back
        $t = $this->take('clerk', Demo::CHURCH_A, 'request_transfer_out', [$one, Demo::CHURCH_B, null]);
        $this->refused('admin-b', Demo::CHURCH_B, 'decline_transfer', [$t, 'Not ours'], 'It is the other church\'s turn');
        $this->refused('admin-b', Demo::CHURCH_B, 'cancel_transfer', [$t, 'Not ours'], 'A request is taken back by the church that made it');
        $this->onScreen('clerk', fn () => Livewire::test(People\Transfers::class)
            ->call('act', $t, 'cancel')
            ->call('closeTransfer')->assertHasErrors('reason')
            ->set('reason', 'She is staying after all')
            ->call('closeTransfer')->assertHasNoErrors()->assertSee('Taken back.'));
        $this->assertSame(['cancelled', Demo::CHURCH_A], [$this->transfer($t)->status, $this->transfer($t)->closed_by_church_id]);
        $this->refused('clerk', Demo::CHURCH_A, 'grant_transfer_letter', [$t, null, null, null, null], 'only for a transfer that is still asked for');

        // the receiving church asks; the sending church declines with a reason the other church reads
        $t = $this->take('admin-b', Demo::CHURCH_B, 'request_transfer_in', [Demo::CHURCH_A, 'Rehema '.$last, null, null, null]);
        $this->onScreen('clerk', fn () => Livewire::test(People\Transfers::class)
            ->call('act', $t, 'decline')->set('reason', 'Nobody of that name is on our records')
            ->call('closeTransfer')->assertHasNoErrors()->assertSee('Declined.'));
        $this->signedIn('admin-b', Demo::CHURCH_B)->get('/member-transfers')->assertOk()
            ->assertSee('Declined')->assertSee('Nobody of that name is on our records')->assertSee('by them');

        // a letter is granted, then the receiving church declines it; the member has not moved
        $t = $this->take('clerk', Demo::CHURCH_A, 'request_transfer_out', [$one, Demo::CHURCH_B, null]);
        $this->take('clerk', Demo::CHURCH_A, 'grant_transfer_letter', [$t, null, null, null, null]);
        $this->take('admin-b', Demo::CHURCH_B, 'decline_transfer', [$t, 'The church did not vote her in']);
        $this->assertSame(['rejected', 'member'], [$this->transfer($t)->status, $this->standing($one)]);
        $this->refused('admin-b', Demo::CHURCH_B, 'accept_transfer', [$t, null, null, null], 'once the other church has granted the letter');

        // a church transfers to another church, never to itself, and only a person who is active
        $this->refused('clerk', Demo::CHURCH_A, 'request_transfer_out', [$one, Demo::CHURCH_A, null], 'Choose the other church');
        $gone = $this->person(Demo::CHURCH_A, 'Petro', $last, 'removed');
        $this->refused('clerk', Demo::CHURCH_A, 'request_transfer_out', [$gone, Demo::CHURCH_B, null], 'archived, deceased, transferred out or removed');
    }

    public function test_accepting_into_a_record_the_church_already_has_and_what_stays_behind(): void
    {
        $tag = Str::random(5);
        $last = 'Shirima-'.$tag;
        $phone = '+2557140'.random_int(10000, 99999);
        $here = $this->person(Demo::CHURCH_A, 'Elia', $last, 'member', $phone);
        // he gave as a visitor in the other church, which kept a record with little on it
        $visitor = (string) Str::uuid();
        $this->owner()->insert("insert into people (id, church_id, first_name, last_name, membership_status) values (?, ?, 'Elia', ?, 'non_member')", [$visitor, Demo::CHURCH_B, $last]);
        // an open pledge in the church he leaves
        $this->asUser('treasurer', fn () => DB::connection('staff')->insert(
            'insert into pledge_campaigns (church_id, name, category_id, start_date) select current_church_id(), ?, id, church_today() from giving_categories where code = ?',
            ['Roof '.$tag, 'BUDGET']
        ));
        $campaign = $this->owner()->table('pledge_campaigns')->where('name', 'Roof '.$tag)->value('id');
        $this->asUser('treasurer', fn () => DB::connection('staff')->insert(
            'insert into pledges (church_id, campaign_id, person_id, amount) values (current_church_id(), ?, ?, 250000)', [$campaign, $here]
        ));

        $t = $this->take('admin-b', Demo::CHURCH_B, 'request_transfer_in', [Demo::CHURCH_A, 'Elia '.$last, $phone, null, null]);
        // the sending church is told about the pledge before it grants the letter
        $this->onScreen('clerk', fn () => Livewire::test(People\Transfers::class)
            ->call('act', $t, 'letter')->call('pick', $here)->call('grantLetter')->assertHasNoErrors());
        $this->take('clerk', Demo::CHURCH_A, 'cancel_transfer', [$t, 'Granted too early']);
        $t = $this->take('clerk', Demo::CHURCH_A, 'request_transfer_out', [$here, Demo::CHURCH_B, null]);
        $this->signedIn('clerk')->get('/member-transfers')->assertOk()->assertSee('Has 1 open pledge(s), 250,000.00 TZS in all. They stay with this church.');
        $this->take('clerk', Demo::CHURCH_A, 'grant_transfer_letter', [$t, null, null, null, null]);

        // the receiving church finds its own record of him, also among people who are not active
        $this->onScreen('admin-b', fn () => Livewire::test(People\Transfers::class)
            ->call('act', $t, 'accept')->set('find', 'Elia '.$last)->assertSee('Not a member')
            ->call('pick', $visitor)->assertSee('Use the record we already have:')
            ->call('accept')->assertHasNoErrors()->assertSee('Joined to a record the church already had'), Demo::CHURCH_B);

        $this->assertSame($visitor, $this->transfer($t)->to_person_id);
        $now = $this->owner()->table('people')->where('id', $visitor)->first();
        $this->assertSame(['member', $phone, '1985-03-04'], [$now->membership_status, $now->phone_mobile, $now->date_of_birth]);
        $this->assertSame(1, $this->owner()->table('people')->where('church_id', Demo::CHURCH_B)->where('last_name', $last)->count());

        // the pledge and the old record stay with the church he left
        $this->assertSame(['active', Demo::CHURCH_A], array_values((array) $this->owner()->table('pledges')->where('person_id', $here)->first(['status', 'church_id'])));
        $this->assertSame(0, $this->owner()->table('pledges')->where('person_id', $visitor)->count());

        // and he can come back: the old record is used again
        $back = $this->take('clerk', Demo::CHURCH_A, 'request_transfer_in', [Demo::CHURCH_B, 'Elia '.$last, null, null, null]);
        $this->take('admin-b', Demo::CHURCH_B, 'grant_transfer_letter', [$back, $visitor, null, null, null]);
        $this->assertSame($here, $this->take('clerk', Demo::CHURCH_A, 'accept_transfer', [$back, null, $here, null]));
        $this->assertSame(['member', 'transferred_out'], [$this->standing($here), $this->standing($visitor)]);
    }
}
