<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Messages\BulkSms;
use App\Messaging\DeliveryReport;
use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\PhoneList;
use App\Messaging\ReportsDelivery;
use App\Messaging\SendResult;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * An SMS to many people, on the screen (part 33). Who gets it, what it costs
 * and whether the church can afford it are the database's answers; these tests
 * drive the screen and the message sender and then look at what the database
 * recorded. No SMS leaves the computer: the provider here is a made-up one.
 */
class SmsBulkTest extends TestCase
{
    private const WORDING = 'Habari {{name}}, mkutano wa kanisa ni kesho saa nne.';

    protected function setUp(): void
    {
        parent::setUp();

        PretendGateway::$sent = [];
        config(['messaging.providers.pretend' => PretendGateway::class, 'messaging.channels.sms' => 'pretend', 'messaging.sms_only_to' => []]);
    }

    /** The demo church gets an SMS subscription, and exactly this many units. */
    private function units(int $units): void
    {
        $this->asUser('platform', function () use ($units) {
            if (! DB::connection('staff')->scalar("select church_has_service(?, 'sms')", [Demo::CHURCH_A])) {
                DatabaseFunction::call('subscribe_church', [Demo::CHURCH_A, 'sms', 'free', now()->subDay()->toDateString(), now()->addDays(60)->toDateString(), 'trial']);
            }

            $add = $units - $this->balance();

            if ($add !== 0) {
                DatabaseFunction::call('add_sms_credit', [Demo::CHURCH_A, $add, 'adjustment', null, 'Set for a test']);
            }
        });
    }

    private function balance(): int
    {
        return (int) $this->owner()->table('sms_credit_ledger')->where('church_id', Demo::CHURCH_A)->sum('units');
    }

    /** A group of four: two with good phones, one with none and one with a number that is not a phone. */
    private function choir(): string
    {
        $id = $this->owner()->table('groups')->where('church_id', Demo::CHURCH_A)->where('name', 'Bulk SMS choir')->value('id');

        if ($id) {
            return $id;
        }

        return $this->asUser('clerk', function () {
            $db = DB::connection('staff');
            $group = $db->scalar(
                "insert into groups (church_id, group_type_id, name)
                 select current_church_id(), id, 'Bulk SMS choir' from group_types where name = 'Department' returning id"
            );

            foreach ([['Neema', 'Bulkone', '0755 330 001'], ['Baraka', 'Bulktwo', '+255755330002'], ['Zawadi', 'Bulknophone', null], ['Imani', 'Bulkbadphone', '12345']] as [$first, $last, $phone]) {
                $person = $db->scalar(
                    'insert into people (church_id, first_name, last_name, phone_mobile) values (current_church_id(), ?, ?, ?) returning id',
                    [$first, $last, $phone]
                );
                $db->insert(
                    "insert into group_memberships (church_id, group_id, person_id, role_id)
                     select current_church_id(), ?, ?, id from group_roles where name = 'Member'",
                    [$group, $person]
                );
            }

            return $group;
        });
    }

    private function list(string $content = "Name,Phone\nGuest Three,0755330003\nSame As Neema,255755330001\n,0755330004\n", string $name = 'wageni.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function last(): object
    {
        return $this->owner()->table('v_bulk_sms')->where('church_id', Demo::CHURCH_A)->orderByDesc('created_at')->first();
    }

    public function test_the_screen_opens_only_for_those_who_may_send_to_many(): void
    {
        $this->signedIn('teller1')->get('/bulk-sms')->assertForbidden();
        $this->get('/bulk-sms/template')->assertForbidden();
        $this->get('/')->assertDontSee('SMS to many people');

        foreach (['clerk', 'admin', 'treasurer', 'pastor'] as $user) {
            $this->signedIn($user)->get('/bulk-sms')->assertOk()->assertSee('SMS to many people');
        }

        $this->signedIn('clerk')->get('/bulk-sms/template')->assertOk()->assertDownload('sms-list-template.xlsx');
    }

    public function test_a_message_goes_to_a_group_and_a_list_once_each_and_uses_the_churchs_units(): void
    {
        $this->units(50);
        $choir = $this->choir();

        $this->onScreen('clerk', fn () => Livewire::test(BulkSms::class)
            ->assertSee('Bulk SMS choir')
            ->set('body', self::WORDING)
            ->set('groupIds', [$choir])
            ->set('file', $this->list())
            ->assertHasNoErrors()
            ->assertSee('The list has 3 rows.')
            ->assertSeeHtml('<strong>3</strong> people will get the message.')
            ->assertSeeHtml('It needs <strong>3</strong> SMS units; the church has <strong>50</strong> to use.')
            ->assertSee('1 with no mobile phone on record')->assertSee('1 with a number that is not a phone number')
            ->assertSee('1 with no name in the list')->assertSee('1 with a phone already in the list')
            ->assertSee('Habari Neema, mkutano wa kanisa ni kesho saa nne.')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSee('The message is on its way to 3 people.')
            ->assertSee('3 waiting')
            ->assertSeeInOrder(['Baraka Bulktwo', 'Guest Three', 'Neema Bulkone']));

        $message = $this->last();
        $this->assertSame(self::WORDING, $message->body);
        $this->assertSame('Bulk SMS choir; list wageni.csv', $message->audience);
        $this->assertSame([3, 3, 3], [$message->recipient_count, $message->units, $message->waiting]);
        $this->assertSame('Kelvin Clerk', $message->requested_by_name);
        $this->assertEquals(['no_phone' => 1, 'bad_phone' => 1, 'no_name' => 1, 'duplicate' => 1], json_decode($message->left_out, true));

        // the message sender hands each one to the provider, and the church's units go down as they are sent
        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['255755330001', '255755330002', '255755330003'], array_column(PretendGateway::$sent, 'to'));
        $this->assertContains('Habari Guest, mkutano wa kanisa ni kesho saa nne.', array_column(PretendGateway::$sent, 'body'));
        $this->assertSame(47, $this->balance());

        $rows = $this->owner()->table('bulk_sms_recipients')->where('bulk_sms_id', $message->id)->get();
        $this->assertSame(['sent'], $rows->pluck('status')->unique()->all());
        $this->assertSame(['pretend'], $rows->pluck('provider')->unique()->all());

        // nothing goes twice
        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();
        $this->assertCount(3, PretendGateway::$sent);

        // a little later the sender asks the provider what the network said
        $this->owner()->update("update bulk_sms_recipients set sent_at = now() - interval '2 minutes' where bulk_sms_id = ?", [$message->id]);
        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();

        $after = $this->last();
        $this->assertSame([3, 2, 1, 0, 3], [$after->sent, $after->delivered, $after->not_delivered, $after->waiting, $after->units_used]);
        $this->assertSame('Pretend: expired', $this->owner()->table('bulk_sms_recipients')->where('bulk_sms_id', $message->id)->where('phone', '255755330003')->value('last_error'));
        $this->assertSame(47, $this->balance());

        $this->onScreen('clerk', fn () => Livewire::test(BulkSms::class)
            ->assertSee('2 delivered')->assertSee('1 not delivered')
            ->call('show', $message->id)
            ->assertSee('Not delivered')->assertSee('Pretend: expired'));
    }

    public function test_a_message_the_church_cannot_afford_is_refused(): void
    {
        $this->units(1);
        $choir = $this->choir();

        $this->onScreen('pastor', fn () => Livewire::test(BulkSms::class)
            ->set('body', 'Mkutano ni kesho.')
            ->set('groupIds', [$choir])
            ->assertSee('The church does not have enough SMS units for this message.')
            ->call('send')
            ->assertHasErrors('database')
            ->assertSee('This message needs 2 SMS units and the church has 1 to use; ask for a top-up first'));

        $this->assertSame(0, $this->owner()->table('bulk_sms')->where('body', 'Mkutano ni kesho.')->count());

        // a bulk message is one SMS to each phone: 154 characters at most, also once the name is filled in
        $this->units(20);
        $this->onScreen('pastor', fn () => Livewire::test(BulkSms::class)
            ->set('body', str_repeat('a', 155))->set('groupIds', [$choir])
            ->call('send')->assertHasErrors('body')
            ->set('body', '{{name}} '.str_repeat('a', 145))
            ->set('file', $this->list("Name,Phone\nBartholomayonikodemu Juma,0755330005\n"))
            ->assertSee('This message would take 2 SMS for some people.')
            ->call('send')->assertHasErrors('database')
            ->assertSee('The message would take 2 SMS for some people; shorten it so that it goes as one SMS'));
        $this->assertSame(0, $this->owner()->table('bulk_sms')->where('body', 'like', '{{name}} aaa%')->count());

        // units a message still waiting will use are not there for the next one
        $this->units(3);
        $this->onScreen('pastor', fn () => Livewire::test(BulkSms::class)->set('body', 'Wa kwanza.')->set('groupIds', [$choir])->call('send')->assertHasNoErrors());
        $this->onScreen('pastor', fn () => Livewire::test(BulkSms::class)
            ->set('body', 'Wa pili.')->set('groupIds', [$choir])
            ->assertSeeHtml('the church has <strong>1</strong> to use')
            ->call('send')->assertHasErrors('database'));

        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();
    }

    public function test_what_has_not_gone_out_can_be_stopped(): void
    {
        $this->units(20);
        $choir = $this->choir();

        $this->onScreen('admin', fn () => Livewire::test(BulkSms::class)->set('body', 'Usitume huu.')->set('groupIds', [$choir])->call('send')->assertHasNoErrors());
        $message = $this->last();

        $this->onScreen('treasurer', fn () => Livewire::test(BulkSms::class)
            ->assertSee('stop the rest')
            ->call('stop', $message->id)
            ->assertHasNoErrors()
            ->assertSee('2 SMS that had not gone out were stopped.')
            ->assertSee('2 stopped')->assertSee('Stopped by Tumaini Treasurer')
            ->call('stop', $message->id)
            ->assertHasErrors('database'));

        $this->artisan('notifications:work', ['--once' => true])->assertSuccessful();
        $this->assertSame([], PretendGateway::$sent);
        $this->assertSame(20, $this->balance());
    }

    public function test_the_database_refuses_when_the_screen_is_gone_around(): void
    {
        $this->units(20);
        $choir = $this->choir();

        try {
            $this->asUser('teller1', fn () => DatabaseFunction::call('send_bulk_sms', ['Habari', '{'.$choir.'}']));
            $this->fail('A teller sent an SMS to many people.');
        } catch (DatabaseRefusal $e) {
            $this->assertSame('You do not have permission to send an SMS to many people (sms.bulk)', $e->getMessage());
        }

        $this->asUser('clerk', fn () => DatabaseFunction::call('send_bulk_sms', ['Kwa karani tu.', '{'.$choir.'}']));
        $id = $this->last()->id;

        // a teller reads none of it, and nobody writes the tables directly
        $this->assertSame(0, $this->asUser('teller1', fn () => DB::connection('staff')->table('bulk_sms_recipients')->count()));
        $this->assertGreaterThan(0, $this->asUser('clerk', fn () => DB::connection('staff')->table('bulk_sms_recipients')->count()));

        foreach (["update bulk_sms_recipients set phone = '255700000000' where bulk_sms_id = ?", "update bulk_sms set body = 'Mwingine' where id = ?"] as $sql) {
            try {
                $this->asUser('clerk', fn () => DB::connection('staff')->transaction(fn () => DB::connection('staff')->update($sql, [$id])));
                $this->fail('The app wrote a bulk SMS table directly.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }

        // another church's group is not a group of this church
        $other = $this->owner()->scalar(
            "insert into groups (church_id, group_type_id, name) select ?, id, 'Bulk other church ".uniqid()."' from group_types where church_id = ? limit 1 returning id",
            [Demo::CHURCH_B, Demo::CHURCH_B]
        );
        try {
            $this->asUser('clerk', fn () => DatabaseFunction::call('send_bulk_sms', ['Habari', '{'.$other.'}']));
            $this->fail('A message went to another church\'s group.');
        } catch (DatabaseRefusal $e) {
            $this->assertSame('One of the groups chosen is not a group of this church', $e->getMessage());
        }

        $this->asUser('clerk', fn () => DatabaseFunction::call('cancel_bulk_sms', [$id]));
    }

    public function test_a_list_is_read_with_swahili_headings_without_headings_and_from_excel(): void
    {
        $dir = sys_get_temp_dir();

        file_put_contents($csv = $dir.'/bulk-sw.csv', "Jina,Simu\nJuma Hamisi,0713 000 111\nAsha,+255 713 000 222\n");
        $this->assertSame([['name' => 'Juma Hamisi', 'phone' => '0713 000 111'], ['name' => 'Asha', 'phone' => '+255 713 000 222']], PhoneList::read($csv, 'csv')['rows']);

        file_put_contents($csv = $dir.'/bulk-bare.csv', "0713000111\n0713000222\n");
        $this->assertSame([['name' => '', 'phone' => '0713000111'], ['name' => '', 'phone' => '0713000222']], PhoneList::read($csv, 'csv')['rows']);

        file_put_contents($csv = $dir.'/bulk-none.csv', "Juma,Dar es Salaam\n");
        $this->assertSame([], PhoneList::read($csv, 'csv')['rows']);
        $this->assertNotNull(PhoneList::read($csv, 'csv')['problem']);

        // Excel keeps a phone typed as a number without its leading zero; the database still reads it
        $writer = new Writer;
        $writer->openToFile($xlsx = $dir.'/bulk.xlsx');
        $writer->addRow(Row::fromValues(['Phone', 'Name']));
        $writer->addRow(Row::fromValues([713000111, 'Juma']));
        $writer->addRow(Row::fromValues([255713000222.0, 'Asha']));
        $writer->close();
        $this->assertSame([['name' => 'Juma', 'phone' => '713000111'], ['name' => 'Asha', 'phone' => '255713000222']], PhoneList::read($xlsx, 'xlsx')['rows']);
        $this->assertSame('255713000111', $this->owner()->scalar("select sms_phone('713000111', 'TZ')"));

        $this->units(20);
        $this->onScreen('clerk', fn () => Livewire::test(BulkSms::class)
            ->set('file', UploadedFile::fake()->createWithContent('bulk-none.csv', "Juma,Dar es Salaam\n"))
            ->assertHasErrors('file')
            ->set('file', UploadedFile::fake()->createWithContent('picha.png', 'x'))
            ->assertHasErrors('file'));
    }
}

/** A provider that sends nothing, remembers what it was handed, and answers for the network. */
class PretendGateway implements MessageProvider, ReportsDelivery
{
    /** @var list<array{to: string, body: string, sender: ?string}> */
    public static array $sent = [];

    public function name(): string
    {
        return 'pretend';
    }

    public function send(OutboundMessage $message): SendResult
    {
        self::$sent[] = ['to' => $message->to, 'body' => $message->body, 'sender' => $message->senderId];

        return SendResult::sent('pretend-'.$message->to, 1);
    }

    public function delivery(string $providerMessageId): ?DeliveryReport
    {
        return str_ends_with($providerMessageId, '330003') ? DeliveryReport::notDelivered('Pretend: expired') : DeliveryReport::delivered(now());
    }
}
