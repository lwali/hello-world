<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Groups;
use App\Livewire\Households;
use App\Livewire\People;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Phase1Data;
use Tests\TestCase;

/** Phase 1: the Clerk keeps the church's people, families, households and groups on screens. */
class PeopleScreensTest extends TestCase
{
    use Phase1Data;

    public function test_screens_open_by_permission(): void
    {
        $this->signedIn('clerk')->get('/people')->assertOk()->assertSee('Grace Mushi')->assertSee('Add a person');
        $this->get('/people/'.self::GRACE)->assertOk()->assertSee('Record an event');
        $this->get('/people/new')->assertOk();
        $this->get('/households')->assertOk();
        $this->get('/groups')->assertOk()->assertSee('Sabbath School Class');
        $this->get('/people/load')->assertOk()->assertSee('Download the template');
        $this->get('/users')->assertForbidden();
        $this->get('/settings')->assertForbidden();
        $this->get('/platform/churches')->assertForbidden();

        // a pastor finds people but changes nothing
        $this->signedIn('pastor')->get('/people')->assertOk()->assertSee('Grace Mushi')->assertDontSee('Add a person');
        $this->get('/people/'.self::GRACE)->assertOk()->assertDontSee('Record an event');
        $this->get('/people/new')->assertForbidden();
        $this->get('/people/load')->assertForbidden();
        $this->get('/people/load/template')->assertForbidden();
        $this->get('/people/'.self::GRACE.'/change')->assertForbidden();

        // another church's person is not there at all
        $this->get('/people/'.self::NEEMA)->assertNotFound();

        // the members are not the teller's to open (part 53): no menu entry, no screen
        $this->signedIn('teller1')->get('/')->assertOk()->assertDontSee(route('people.index'))->assertDontSee(route('households.index'))
            ->assertDontSee(route('groups.index'))->assertDontSee(route('member-transfers'));
        foreach (['/people', '/people/'.self::GRACE, '/people/'.self::GRACE.'/statement', '/households', '/groups', '/member-transfers'] as $address) {
            $this->get($address)->assertForbidden();
        }
    }

    public function test_a_person_is_found_by_part_of_a_name_a_phone_or_a_member_number(): void
    {
        $this->owner()->update("update people set member_number = 'T-012' where id = ?", [self::BARAKA]);

        try {
            $this->onScreen('pastor', function () {
                Livewire::test(People\Index::class)->set('query', 'gra mus')->assertSee('Grace Mushi')->assertDontSee('Baraka');
                Livewire::test(People\Index::class)->set('query', '0712 000 001')->assertSee('Grace Mushi')->assertDontSee('Baraka');
                Livewire::test(People\Index::class)->set('query', 't-012')->assertSee('Baraka')->assertDontSee('Grace');
                Livewire::test(People\Index::class)->set('query', 'kileo')->assertSee('Nobody matches');     // she is in the other church
            });
        } finally {
            $this->owner()->update('update people set member_number = null where id = ?', [self::BARAKA]);
        }
    }

    public function test_the_clerk_adds_and_changes_a_person(): void
    {
        $this->onScreen('clerk', fn () => Livewire::test(People\Form::class)
            ->set('f.first_name', 'Juma')->set('f.last_name', 'Mwakalinga')
            ->set('f.phone_mobile', '0713 111 222')->set('f.date_of_birth', '1990-05-17')
            ->set('membership_status', 'non_member')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect());

        $juma = $this->owner()->table('people')->where('last_name', 'Mwakalinga')->first();
        $this->assertSame('+255713111222', $juma->phone_mobile);
        $this->assertSame('non_member', $juma->membership_status);
        $this->assertNull($juma->middle_name);
        $this->assertSame(Demo::CHURCH_A, $juma->church_id);

        $this->onScreen('clerk', function () use ($juma) {
            Livewire::test(People\Form::class, ['person' => $juma->id])
                ->assertSet('f.first_name', 'Juma')
                ->set('f.first_name', '')
                ->call('save')
                ->assertHasErrors('f.first_name');

            Livewire::test(People\Form::class, ['person' => $juma->id])
                ->set('f.member_number', 'M-100')
                ->call('save')->assertHasNoErrors();

            // the database's rule, in plain words: a member number is used once
            Livewire::test(People\Form::class)
                ->set('f.first_name', 'Other')->set('f.last_name', 'Person')->set('f.member_number', 'M-100')
                ->call('save')
                ->assertHasErrors('database')
                ->assertSee('Another person already has that member number.');
        });

        $this->assertSame('M-100', $this->owner()->table('people')->where('id', $juma->id)->value('member_number'));
        $this->assertFalse($this->owner()->table('people')->where('first_name', 'Other')->exists());
    }

    public function test_family_household_groups_and_membership_events(): void
    {
        $owner = $this->owner();

        $this->onScreen('clerk', function () {
            // Grace is Baraka's mother
            Livewire::test(People\Show::class, ['person' => self::BARAKA])
                ->call('show', 'link')->set('linkAs', 'parent')
                ->set('find', 'grace')->assertSee('Grace Mushi')
                ->call('pick', self::GRACE)->call('link')
                ->assertHasNoErrors()
                ->assertSee('Parents and guardians');

            // and nobody is their own ancestor: the database refuses, the screen says why
            Livewire::test(People\Show::class, ['person' => self::GRACE])
                ->call('show', 'link')->set('linkAs', 'parent')->call('pick', self::BARAKA)->call('link')
                ->assertHasErrors('database')->assertSee('their own ancestor');

            // a husband, added as a new person
            Livewire::test(People\Form::class)->set('f.first_name', 'Elia')->set('f.last_name', 'Mushi')->call('save')->assertHasNoErrors();
        });

        $this->assertTrue($owner->table('parent_child')->where('parent_id', self::GRACE)->where('child_id', self::BARAKA)->exists());
        $this->assertSame(1, $owner->table('parent_child')->count());
        $elia = $owner->table('people')->where('first_name', 'Elia')->value('id');

        $this->onScreen('clerk', function () use ($elia) {
            Livewire::test(People\Show::class, ['person' => self::GRACE])
                ->call('show', 'link')->set('linkAs', 'spouse')->call('pick', $elia)->set('marriageDate', '2010-08-01')->call('link')
                ->assertHasNoErrors()->assertSee('Elia Mushi');

            // one household for the family
            Livewire::test(People\Show::class, ['person' => self::GRACE])
                ->call('show', 'household')->set('newHousehold', 'Mushi family')->set('householdRole', 'head')->call('setHousehold')
                ->assertHasNoErrors()->assertSee('Mushi family');
        });

        $this->assertSame('married', $owner->table('people')->where('id', self::GRACE)->value('marital_status'));
        $household = $owner->table('households')->where('name', 'Mushi family')->first();
        $this->assertSame(self::GRACE, $household->head_person_id);

        $type = $owner->table('group_types')->where('church_id', Demo::CHURCH_A)->where('name', 'Department')->value('id');
        $leader = $owner->table('group_roles')->where('church_id', Demo::CHURCH_A)->where('name', 'Leader')->value('id');

        $this->onScreen('clerk', function () use ($household, $type) {
            Livewire::test(Households\Show::class, ['household' => $household->id])
                ->call('pick', self::BARAKA)->set('role', 'child')->call('add')
                ->assertHasNoErrors()->assertSee('Baraka Mushi');

            Livewire::test(Groups\Index::class)->set('typeId', $type)->set('name', 'Dorcas')->call('create')
                ->assertHasNoErrors()->assertRedirect();
        });

        $group = $owner->table('groups')->where('name', 'Dorcas')->value('id');

        $this->onScreen('clerk', function () use ($group, $leader) {
            Livewire::test(Groups\Show::class, ['group' => $group])
                ->call('pick', self::GRACE)->set('roleId', $leader)->set('termLabel', '2027')->call('add')
                ->assertHasNoErrors()->assertSee('Grace Mushi')->assertSee('Leader');

            // a baptism makes Baraka a member: the event sets the status (part 20)
            Livewire::test(People\Show::class, ['person' => self::BARAKA])
                ->call('show', 'event')->set('eventType', 'baptism')->set('eventDate', '2026-11-28')->set('eventPlace', 'Mikocheni')
                ->call('recordEvent')->assertHasNoErrors()->assertSee('Baptism');
        });

        $this->assertSame('member', $owner->table('people')->where('id', self::BARAKA)->value('membership_status'));

        $this->signedIn('clerk')->get('/households')->assertOk()->assertSee('Mushi family');
        $this->get('/groups')->assertOk()->assertSee('Dorcas')->assertSee('Grace Mushi');
        $this->get('/people/'.self::GRACE)->assertOk()->assertSee('Dorcas')->assertSee('Mushi family')->assertSee('Elia Mushi');
        $this->get('/people/'.self::BARAKA)->assertOk()->assertSee('Grace Mushi')->assertSee('Baptism');

        $this->onScreen('clerk', function () {
            // a mistake is corrected with a reason, or not at all
            Livewire::test(People\Show::class, ['person' => self::BARAKA])
                ->call('show', 'correct')->set('correctTo', 'non_member')->set('correctReason', '')->call('correctStatus')
                ->assertHasErrors('database')->assertSee('Give a reason');
            Livewire::test(People\Show::class, ['person' => self::BARAKA])
                ->call('show', 'correct')->set('correctTo', 'non_member')->set('correctReason', 'Entered on the wrong person')->call('correctStatus')
                ->assertHasNoErrors();

            // someone outside the church is told when Baraka gives
            Livewire::test(People\Show::class, ['person' => self::BARAKA])
                ->call('show', 'link')->set('linkAs', 'told')->set('toldRelationship', 'guardian')
                ->set('outsideName', 'Aunt Rehema')->set('outsidePhone', '0754 000 111')->call('link')
                ->assertHasNoErrors()->assertSee('Aunt Rehema');
        });

        $this->assertSame('non_member', $owner->table('people')->where('id', self::BARAKA)->value('membership_status'));
        $this->assertSame('+255754000111', $owner->table('notification_contacts')->where('subject_person_id', self::BARAKA)->value('address'));
    }

    public function test_the_database_refuses_a_reader_even_when_the_screen_is_gone_around(): void
    {
        // the actions are called directly, as a forged request would
        $this->onScreen('pastor', function () {
            Livewire::test(People\Show::class, ['person' => self::GRACE])
                ->call('archive', true)
                ->assertHasErrors('database')
                ->assertSee('You do not have permission');

            Livewire::test(People\Show::class, ['person' => self::BARAKA])
                ->set('eventType', 'baptism')->set('eventDate', '2026-11-28')->call('recordEvent')
                ->assertHasErrors('database');

            Livewire::test(Households\Index::class)->set('name', 'Sneaked in')->call('create')->assertHasErrors('database');
        });

        $this->assertFalse((bool) $this->owner()->table('people')->where('id', self::GRACE)->value('is_archived'));
        $this->assertSame(0, $this->owner()->table('membership_events')->count());
        $this->assertSame(0, $this->owner()->table('households')->count());
    }

    public function test_a_teller_adds_a_new_giver_who_is_a_visitor_until_the_clerk_confirms(): void
    {
        $owner = $this->owner();

        // the desk screen comes in Phase 2; the database step it will call is here already (part 25)
        $visitor = $this->asUser('teller1', fn () => DatabaseFunction::value('add_giver', ['Mgeni', 'Mpya', '+255755123456']));

        $row = $owner->table('people')->where('id', $visitor)->first();
        $this->assertTrue((bool) $row->is_provisional);
        $this->assertSame('non_member', $row->membership_status);
        $this->assertSame($this->userId('teller1'), $row->provisional_by);

        // the same phone again: the teller is pointed to the person already there
        try {
            $this->asUser('teller2', fn () => DatabaseFunction::call('add_giver', ['Mgeni', 'Tena', '0755 123 456']));
            $this->fail('The same phone number was added twice.');
        } catch (DatabaseRefusal $e) {
            $this->assertStringContainsString('Mgeni Mpya is already on record', $e->getMessage());
        }

        // a user who can neither issue receipts nor manage members is refused
        try {
            $this->asUser('pastor', fn () => DatabaseFunction::call('add_giver', ['Not', 'Allowed']));
            $this->fail('A user who cannot issue receipts added a giver.');
        } catch (DatabaseRefusal) {
        }

        // the teller finds the visitor at once at the desk
        $this->assertSame([$visitor], array_column($this->asUser('teller1', fn () => DB::connection('staff')->select('select * from search_people(?, 8)', ['mgeni'])), 'person_id'));

        // the pastor sees the mark, but cannot confirm
        $this->signedIn('pastor')->get('/people?q=mgeni')->assertOk()->assertSee('Mgeni Mpya')->assertSee('Visitor, to confirm');
        $this->get('/people/'.$visitor)->assertOk()->assertSee('Added at the teller')->assertDontSee('Confirm this person');

        // the Clerk is told, opens the list, and confirms
        $this->signedIn('clerk')->get('/people')->assertOk()->assertSee('1 person was added at the teller');
        $this->get('/people?desk=1')->assertOk()->assertSee('Mgeni Mpya')->assertDontSee('Grace Mushi');
        $this->get('/people/'.$visitor)->assertOk()->assertSee('by Tatu Teller')->assertSee('Confirm this person');

        $this->onScreen('clerk', fn () => Livewire::test(People\Show::class, ['person' => $visitor])
            ->call('confirm')->assertHasNoErrors()->assertDontSee('Confirm this person'));

        $this->assertFalse((bool) $owner->table('people')->where('id', $visitor)->value('is_provisional'));
        $this->signedIn('clerk')->get('/people')->assertOk()->assertDontSee('added at the teller');
    }
}
