<?php

namespace Tests\Feature;

use App\Livewire\People\Import;
use App\People\MemberSheet;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Support\Phase1Data;
use Tests\TestCase;

/** Phase 1: members are loaded from the spreadsheet template, all of a sheet or none of it. */
class MemberSheetTest extends TestCase
{
    use Phase1Data;

    private const FAMILY = [
        ['member_number' => 'M-001', 'first_name' => 'Daudi', 'last_name' => 'Kimaro', 'gender' => 'M', 'date_of_birth' => '14/03/1975',
            'marital_status' => 'married', 'baptism_date' => '02/06/1990', 'phone_mobile' => '0713 500 001', 'household' => 'Kimaro family',
            'household_role' => 'head', 'spouse' => 'M-002', 'groups' => 'Church Choir; Deacons', 'city' => 'Dar es Salaam'],
        ['member_number' => 'M-002', 'first_name' => 'Rehema', 'last_name' => 'Kimaro', 'maiden_name' => 'Mrema', 'gender' => 'F',
            'date_of_birth' => '1979-09-30', 'phone_mobile' => '+255 713 500 002', 'household' => 'Kimaro family', 'household_role' => 'spouse',
            'spouse' => 'Daudi Kimaro', 'groups' => 'Dorcas'],
        ['first_name' => 'Amani', 'last_name' => 'Kimaro', 'gender' => 'm', 'date_of_birth' => '5/1/2014', 'standing' => 'no',
            'household' => 'Kimaro family', 'household_role' => 'child', 'father' => 'M-001', 'mother' => 'Rehema Kimaro'],
        ['first_name' => 'Zawadi', 'middle_name' => 'D', 'last_name' => 'Kimaro', 'gender' => 'F', 'date_of_birth' => '20/08/2009',
            'standing' => 'yes', 'baptism_date' => '15/11/2025', 'household' => 'Kimaro family', 'household_role' => 'child',
            'father' => 'Daudi Kimaro', 'mother' => 'M-002', 'groups' => 'Church Choir'],
    ];

    private function sheet(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
        MemberSheet::write($path, $rows);

        return UploadedFile::fake()->createWithContent('members.xlsx', file_get_contents($path));
    }

    public function test_the_template_reads_back_as_written(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
        MemberSheet::write($path, self::FAMILY);

        $read = MemberSheet::read($path, 'xlsx');

        $this->assertSame([], $read['problems']);
        $this->assertCount(4, $read['rows']);                       // the headings and the guidance row are not people
        $this->assertSame('Daudi', $read['rows'][0]['values']['first_name']);
        $this->assertSame('Church Choir; Deacons', $read['rows'][0]['values']['groups']);
        $this->assertSame(3, $read['rows'][0]['line']);
    }

    public function test_a_sheet_with_a_mistake_loads_nothing(): void
    {
        $rows = self::FAMILY;
        $rows[2]['date_of_birth'] = '31/02/2014';                   // no such day
        $rows[3]['father'] = 'Nobody Known';
        $rows[] = ['first_name' => 'Nameless'];

        $this->onScreen('clerk', fn () => Livewire::test(Import::class)
            ->set('file', $this->sheet($rows))
            ->assertSee('3 things need correcting')
            ->assertSee('Row 5: The date of birth')
            ->assertSee('Row 6: The father')
            ->assertSee('Row 7: The first name and the last name are both needed.')
            ->assertDontSee('Load 5 people')
            ->call('load'));

        $this->assertSame(2, $this->owner()->table('people')->where('church_id', Demo::CHURCH_A)->count());
    }

    public function test_a_good_sheet_loads_people_families_households_and_groups(): void
    {
        $this->onScreen('clerk', fn () => Livewire::test(Import::class)
            ->set('file', $this->sheet(self::FAMILY))
            ->assertHasNoErrors()
            ->assertSee('would be added')
            ->assertSee('Church Choir, Deacons, Dorcas')
            ->assertSee('Load 4 people')
            ->call('load')
            ->assertHasNoErrors()
            ->assertSee('The members were loaded'));

        $owner = $this->owner();
        $people = $owner->table('people')->where('last_name', 'Kimaro')->get()->keyBy('first_name');

        $this->assertCount(4, $people);
        $this->assertSame('+255713500001', $people['Daudi']->phone_mobile);
        $this->assertSame('1975-03-14', $people['Daudi']->date_of_birth);
        $this->assertSame('member', $people['Daudi']->membership_status);
        $this->assertSame('non_member', $people['Amani']->membership_status);
        $this->assertSame('2014-01-05', $people['Amani']->date_of_birth);       // day first
        $this->assertSame('married', $people['Rehema']->marital_status);

        $this->assertSame(2, $owner->table('membership_events')->where('event_type', 'baptism')->count());
        $this->assertSame(1, $owner->table('marriages')->count());
        $this->assertSame(4, $owner->table('parent_child')->count());
        $this->assertTrue($owner->table('parent_child')->where('parent_id', $people['Rehema']->id)->where('child_id', $people['Amani']->id)->exists());

        $household = $owner->table('households')->where('name', 'Kimaro family')->first();
        $this->assertSame($people['Daudi']->id, $household->head_person_id);
        $this->assertSame(4, $owner->table('household_members')->where('household_id', $household->id)->count());

        $this->assertSame(['Church Choir', 'Deacons', 'Dorcas'], $owner->table('groups')->orderBy('name')->pluck('name')->all());
        $this->assertSame(4, $owner->table('group_memberships')->count());

        // loading the same sheet again, with one more person, adds only that person
        $again = self::FAMILY;
        $again[] = ['first_name' => 'Bibi', 'last_name' => 'Kimaro', 'gender' => 'F', 'household' => 'Kimaro family', 'household_role' => 'relative', 'standing' => 'no'];

        $this->onScreen('clerk', fn () => Livewire::test(Import::class)
            ->set('file', $this->sheet($again))
            ->assertSee('Load 1 people')
            ->assertSee('4 are already on record')
            ->call('load')
            ->assertSee('The members were loaded'));

        $this->assertSame(5, $owner->table('people')->where('last_name', 'Kimaro')->count());
        $this->assertSame(5, $owner->table('household_members')->where('household_id', $household->id)->count());
        $this->assertSame(1, $owner->table('marriages')->count());

        // and the people are found from the People screen
        $this->signedIn('teller1')->get('/people?q=kimaro')->assertOk()->assertSee('Daudi Kimaro')->assertSee('Kimaro family');
    }

    public function test_a_file_that_is_not_the_template_is_turned_away(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.csv';
        file_put_contents($path, "Jina,Simu\nJuma,0713\n");

        $this->onScreen('clerk', fn () => Livewire::test(Import::class)
            ->set('file', UploadedFile::fake()->createWithContent('wanachama.csv', file_get_contents($path)))
            ->assertHasErrors('file')
            ->assertSee('The first row must hold the template'));
    }

    public function test_a_csv_in_the_template_layout_is_read_too(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.csv';
        file_put_contents($path, "First name,Last name,Mobile phone,Member\nSalma,Abdallah,0655 123 456,yes\n");

        $this->onScreen('clerk', fn () => Livewire::test(Import::class)
            ->set('file', UploadedFile::fake()->createWithContent('members.csv', file_get_contents($path)))
            ->assertHasNoErrors()
            ->assertSee('Load 1 people')
            ->call('load'));

        $this->assertSame('+255655123456', $this->owner()->table('people')->where('first_name', 'Salma')->value('phone_mobile'));
    }

    public function test_the_made_up_members_for_a_test_church_load_cleanly(): void
    {
        $this->artisan('members:sample', ['--church' => 'second-demo', '--households' => 12])->assertSuccessful();

        $owner = $this->owner();
        $people = $owner->table('people')->where('church_id', Demo::CHURCH_B)->count();

        $this->assertGreaterThan(25, $people);
        $this->assertGreaterThan(5, $owner->table('households')->where('church_id', Demo::CHURCH_B)->count());
        $this->assertGreaterThan(10, $owner->table('parent_child')->where('church_id', Demo::CHURCH_B)->count());
        $this->assertSame(0, $owner->table('people')->where('church_id', Demo::CHURCH_A)->whereNotIn('id', [self::GRACE, self::BARAKA])->count());

        // the same people every time: a second run adds nobody
        $this->artisan('members:sample', ['--church' => 'second-demo', '--households' => 12])->assertSuccessful();
        $this->assertSame($people, $owner->table('people')->where('church_id', Demo::CHURCH_B)->count());

        // and the same rows can be written as a spreadsheet for the screen
        $path = tempnam(sys_get_temp_dir(), 'sample').'.xlsx';
        $this->artisan('members:sample', ['--file' => $path, '--households' => 12])->assertSuccessful();
        $this->assertCount($people - 1, MemberSheet::read($path, 'xlsx')['rows']);        // all but Neema, who was there before
    }
}
