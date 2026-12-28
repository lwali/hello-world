<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Livewire\Collections\Desk;
use App\Livewire\Member;
use App\Livewire\MemberApp;
use App\Member\MemberSession;
use App\Models\User;
use Closure;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Phase 7: the member app (a PWA under /m) and the staff screens that answer
 * it. The database decides who a member is and what they see; these tests
 * drive the screens and look at what the database kept.
 */
class Phase7MemberAppTest extends TestCase
{
    use IssuesReceipts;

    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    private const BARAKA = '00000000-0000-4000-8000-000000000e02';

    private const GRACE_PHONE = '+255712000001';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('chat');

        // codes asked for by an earlier test do not count against this one's limits
        $this->owner()->update("update member_signup_requests set created_at = created_at - interval '2 days' where created_at > now() - interval '1 day'");
        $this->owner()->delete("delete from church_settings where key like 'member_portal.%'");
    }

    // ---- helpers ---------------------------------------------------------------

    /** A person of the demo church, made once. */
    private function person(string $first, string $last, ?string $phone): string
    {
        $id = $this->owner()->table('people')->where('church_id', Demo::CHURCH_A)->where('first_name', $first)->where('last_name', $last)->value('id');

        if (! $id) {
            $id = (string) Str::uuid();
            $this->owner()->insert(
                "insert into people (id, church_id, first_name, last_name, phone_mobile, membership_status) values (?, ?, ?, ?, ?, 'member')",
                [$id, Demo::CHURCH_A, $first, $last, $phone]
            );
        }

        return $id;
    }

    /** A member login for a person, as the office gives one (part 9). Returns the login's user id. */
    private function memberLogin(string $personId, string $username): string
    {
        $user = $this->owner()->table('users')->where('username', $username)->value('id');

        if (! $user) {
            $user = (string) Str::uuid();
            $this->owner()->insert(
                'insert into users (id, username, phone, full_name, password_hash, must_change_password) values (?, ?, ?, ?, ?, false)',
                [$user, $username, $username, 'Member '.$username, self::demoHash()]
            );
        }

        if (! $this->owner()->table('member_logins')->where('person_id', $personId)->where('status', '<>', 'revoked')->exists()) {
            $this->asUser('clerk', fn () => DB::connection('staff')->select('select grant_member_login(?, ?)', [$personId, $user]));
        }
        $this->owner()->update("update member_logins set status = 'active', status_reason = null where person_id = ? and status = 'suspended'", [$personId]);

        return $user;
    }

    private function grace(): string
    {
        return $this->memberLogin(self::GRACE, self::GRACE_PHONE);
    }

    /** Do something on the member connection as a signed-in member. */
    private function asMember(string $userId, Closure $work, string $church = Demo::CHURCH_A)
    {
        $db = DB::connection('member');

        return $db->transaction(function () use ($db, $userId, $church, $work) {
            $db->select("select set_config('app.current_church_id', ?, true), set_config('app.current_user_id', ?, true)", [$church, $userId]);

            return $work($db);
        });
    }

    /** Drive a member screen: Livewire's test helper skips the middleware, so this opens the member's work itself. */
    private function onMemberScreen(string $userId, Closure $work)
    {
        $this->memberSignedIn($userId);

        return $this->asMember($userId, $work);
    }

    private function memberSignedIn(string $userId): static
    {
        $this->actingAs(User::findOrFail($userId));

        return $this->withSession([MemberSession::CHURCH => Demo::CHURCH_A]);
    }

    /** The code of the SMS the stand-in provider was handed. */
    private function catchCode(?string &$code, int $times = 1): void
    {
        Log::shouldReceive('channel')->with('messages')->times($times)->andReturnSelf();
        Log::shouldReceive('info')->times($times)->withArgs(function ($line, $context) use (&$code) {
            $code = substr((string) $context['body'], 0, 6);

            return str_starts_with($line, 'sms to ');
        });
    }

    private function till(): string
    {
        return $this->asUser('admin', function () {
            $db = DB::connection('staff');
            $id = $db->table('money_accounts')->where('name', 'P7 M-Pesa till')->value('id');
            if (! $id) {
                $id = (string) Str::uuid();
                $db->insert(
                    "insert into money_accounts (id, church_id, name, kind, ledger_account_id, institution_name, account_number)
                     select ?, current_church_id(), 'P7 M-Pesa till', 'mobile_money', id, 'Vodacom', '557700' from ledger_accounts where system_tag = 'mobile_money'",
                    [$id]
                );
            }

            return $id;
        });
    }

    private function category(string $code): string
    {
        return (string) $this->owner()->table('giving_categories')->where('church_id', Demo::CHURCH_A)->where('code', $code)->value('id');
    }

    // ---- signing up, signing in, a forgotten password ---------------------------

    public function test_a_member_signs_up_with_a_code_and_is_linked_to_the_one_person_with_that_phone(): void
    {
        $person = $this->person('Zawadi', 'Signup', '+255713700001');
        $this->catchCode($code);

        $screen = Livewire::test(Member\Join::class, ['church' => 'mikocheni-demo'])
            ->assertSee('Mikocheni SDA (demo)')
            ->set('phone', '0713 700 001')->call('askForCode')->assertHasNoErrors()->assertSet('stage', 2);

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);
        // the code's text is wiped once it has gone out
        $this->assertNull($this->owner()->table('member_signup_requests')->where('phone', '+255713700001')->orderByDesc('created_at')->value('sms_body'));

        $wrong = $code === '000000' ? '111111' : '000000';
        $screen->set('name', 'Zawadi Signup')->set('password', 'a-long-password')->set('password_confirmation', 'a-long-password')
            ->set('code', $wrong)->call('finish')->assertHasErrors('code')->assertSee('4 more tries')
            ->set('code', $code)->call('finish')->assertHasNoErrors()->assertRedirect(route('member.home'));

        $login = $this->owner()->table('member_logins')->where('person_id', $person)->first();
        $this->assertSame('self_signup', $login->source);
        $this->assertSame('active', $login->status);
        $this->assertAuthenticatedAs(User::findOrFail($login->user_id));

        // signing in afterwards with the phone as it is usually typed
        auth()->logout();
        Livewire::test(Member\Login::class)->set('phone', '0713700001')->set('password', 'wrong-password')->call('signIn')
            ->assertHasErrors('phone')->assertSee('The phone number or password is not correct.');
        $this->owner()->update('update users set password_hash = ? where id = ?', [password_hash('a-long-password', PASSWORD_BCRYPT, ['cost' => 4]), $login->user_id]);
        Livewire::test(Member\Login::class)->set('phone', '0713700001')->set('password', 'a-long-password')->call('signIn')
            ->assertHasNoErrors()->assertRedirect(route('member.home'));

        $this->memberSignedIn($login->user_id)->get('/m/home')->assertOk()->assertSee('Mikocheni SDA (demo)')->assertSee('Zawadi Signup');
    }

    public function test_a_sign_up_the_database_cannot_link_waits_for_the_office_which_links_it(): void
    {
        $person = $this->person('Fumo', 'Nophone', null);
        $this->catchCode($code);

        Livewire::test(Member\Join::class)
            ->set('church', 'mikocheni-demo')->set('phone', '+255713700002')->call('askForCode')->assertSet('stage', 2)
            // the same words whatever the number is
            ->assertSee('If +255713700002 can be used here')
            ->set('name', 'Fumo Nophone')->set('password', 'a-long-password')->set('password_confirmation', 'a-long-password')
            ->set('code', $code)->call('finish')->assertRedirect(route('member.waiting'));

        $request = $this->owner()->table('member_signup_requests')->where('phone', '+255713700002')->where('status', 'office_review')->first();
        $this->assertNotNull($request);

        // signed in, but a member of no church yet: told to wait
        $this->actingAs(User::findOrFail($request->user_id))->get('/m/home')->assertRedirect(route('member.waiting'));
        $this->actingAs(User::findOrFail($request->user_id))->get('/m/waiting')->assertOk()->assertSee('Waiting for the church office');
        // and the staff screens send a member to the member app
        $this->memberLogin(self::GRACE, self::GRACE_PHONE);
        $this->actingAs(User::findOrFail($this->grace()))->get('/')->assertRedirect(route('member.home'));

        $this->signedIn('teller1')->get('/member-signups')->assertForbidden();
        $this->onScreen('clerk', function () use ($request, $person) {
            Livewire::test(MemberApp\SignUps::class)
                ->assertSee('+255713700002')->assertSee('Fumo Nophone')->assertSee('Nobody on record has this number')
                ->call('review', $request->id)->call('link')->assertHasErrors('database')
                ->set('find', 'Fumo')->call('pick', $person)->call('link')->assertHasNoErrors()
                ->assertSee('Linked. The member can now sign in');
        });

        $this->assertSame('completed', $this->owner()->table('member_signup_requests')->where('id', $request->id)->value('status'));
        $this->memberSignedIn($request->user_id)->get('/m/home')->assertOk()->assertSee('Fumo Nophone');

        // the office suspends the login: the member is out at once
        $login = $this->owner()->table('member_logins')->where('person_id', $person)->value('id');
        $this->onScreen('clerk', function () use ($login) {
            Livewire::test(MemberApp\SignUps::class)
                ->call('changeLogin', $login, 'suspended')->call('saveLogin')->assertHasErrors('loginReason')
                ->set('loginReason', 'Phone reported lost')->call('saveLogin')->assertHasNoErrors();
        });
        $this->memberSignedIn($request->user_id)->get('/m/home')->assertRedirect(route('member.waiting'));
    }

    public function test_a_member_sets_a_new_password_with_a_code_and_staff_get_no_code(): void
    {
        $user = $this->grace();
        $this->catchCode($code);

        Livewire::test(Member\Forgot::class)->set('phone', '0712000001')->call('askForCode')->assertSet('stage', 2)
            ->set('password', 'brand-new-password')->set('password_confirmation', 'brand-new-password')
            ->set('code', $code === '999999' ? '888888' : '999999')->call('setPassword')->assertHasErrors('code')
            ->set('code', $code)->call('setPassword')->assertHasNoErrors()->assertRedirect(route('member.login'));

        $this->assertSame($user, app(SignIn::class)->attempt(self::GRACE_PHONE, 'brand-new-password')->id);

        // a number nobody signs in with, and a staff login: the same answer, and no code is made
        $before = $this->owner()->table('member_signup_requests')->count();
        $this->owner()->update("update users set username = '+255713700009' where username = 'teller2'");
        try {
            foreach (['+255713700008', '+255713700009'] as $phone) {
                Livewire::test(Member\Forgot::class)->set('phone', $phone)->call('askForCode')->assertHasNoErrors()->assertSet('stage', 2)
                    ->set('password', 'brand-new-password')->set('password_confirmation', 'brand-new-password')
                    ->set('code', '123456')->call('setPassword')->assertSet('stage', 1)->assertHasErrors('phone');
            }
        } finally {
            $this->owner()->update("update users set username = 'teller2' where username = '+255713700009'");
        }
        $this->assertSame($before, $this->owner()->table('member_signup_requests')->count());

        // the office's sign-up queue never shows a password reset
        $this->assertSame(0, $this->asUser('clerk', fn () => DB::connection('staff')->table('v_member_signup_requests')->where('status', 'password_set')->count()));
    }

    // ---- what a member sees ------------------------------------------------------

    public function test_a_member_sees_their_own_giving_and_nobody_elses(): void
    {
        $grace = $this->grace();
        $baraka = $this->memberLogin(self::BARAKA, 'p7-baraka');
        $hers = $this->issueReceipt('teller1', self::GRACE, 12345);
        $his = $this->issueReceipt('teller1', self::BARAKA, 54321);
        $number = fn ($id) => $this->owner()->table('receipts')->where('id', $id)->value('receipt_number');

        $this->memberSignedIn($grace)->get('/m/home')->assertOk()->assertSee($number($hers))->assertDontSee($number($his))->assertDontSee('54,321.00');
        $this->memberSignedIn($grace)->get('/m/giving')->assertOk()->assertSee($number($hers))->assertSee('12,345.00')->assertDontSee($number($his));
        $this->memberSignedIn($baraka)->get('/m/giving')->assertOk()->assertSee($number($his))->assertDontSee($number($hers));

        $year = now('Africa/Dar_es_Salaam')->year;
        $pdf = $this->memberSignedIn($grace)->get("/m/giving/statement.pdf?from={$year}-01-01&to={$year}-12-31&basis=actual")->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));

        $this->onMemberScreen($grace, function () use ($year) {
            Livewire::test(Member\Giving::class)->assertSet('from', $year.'-01-01')->assertSee('12,345.00')
                ->set('year', (string) ($year - 1))->assertSet('to', ($year - 1).'-12-31')->assertSee('No receipt in your name in this period.');
        });

        // the member connection reads no table and runs no staff step, whoever is signed in
        foreach ([
            'select * from receipts', 'select * from people', 'select * from users', 'select * from member_messages',
            "select member_statement('".self::BARAKA."', '2026-01-01', '2026-12-31')",
            'select * from v_member_logins', 'select * from v_member_collections',
        ] as $sql) {
            try {
                $this->asMember($grace, fn ($db) => $db->select($sql));
                $this->fail("The member connection could run: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }

        // a treasurer has no member access: the member app gives them nothing
        $this->signedIn('treasurer')->get('/m/home')->assertRedirect(route('member.waiting'));
        // a guest is sent to the member app's own sign-in page
        auth()->logout();
        $this->get('/m/home')->assertRedirect(route('member.login'));
    }

    // ---- giving from the app -----------------------------------------------------

    public function test_a_member_enters_a_gift_and_a_teller_verifies_corrects_or_turns_it_down(): void
    {
        $grace = $this->grace();
        $till = $this->till();
        $tithe = $this->category('TITHE');
        $reference = 'P7'.strtoupper(Str::random(8));

        $this->onMemberScreen($grace, function () use ($tithe, $reference) {
            Livewire::test(Member\Give::class)
                ->call('send')->assertHasErrors('reference')
                ->set('reference', $reference)->call('send')->assertHasErrors('database')->assertSee('Type an amount for at least one giving.')
                ->set("amounts.{$tithe}", '25,000')->call('send')->assertHasNoErrors()
                ->assertSee('Sent to the treasury office')->assertSee('Waiting for a teller')->assertSee('25,000.00');
        });

        $gift = $this->owner()->table('member_collections')->where('payment_reference', $reference)->first();
        $this->assertSame('pending', $gift->status);
        $this->memberSignedIn($grace)->get('/m/home')->assertSee('1 gift is waiting for a teller');

        // the queue: a clerk does not see it; the teller verifies it into the till
        $this->signedIn('clerk')->get('/member-gifts')->assertForbidden();

        // while the teller's own Sabbath close waits for approval the member was not stopped from sending,
        // but the teller checks no gift until the close is approved (part 61)
        $this->issueReceipt('teller1');
        $close = $this->closeSabbathOf('teller1', null);
        $this->onScreen('teller1', fn () => Livewire::test(MemberApp\Gifts::class)
            ->assertSee('waits for approval')->assertSee('Members can still send gifts')
            ->call('verify', $gift->id)->set('accountId', $till)->call('confirm')->assertHasErrors('database'));
        $this->assertSame('pending', $this->owner()->table('member_collections')->where('id', $gift->id)->value('status'));
        $this->asUser('assistant', fn () => DB::connection('staff')->select('select approve_teller_close(?)', [$close]));
        $this->onScreen('teller1', function () use ($gift, $till) {
            Livewire::test(MemberApp\Gifts::class)
                ->assertSee('Grace Mushi')->assertSee($gift->payment_reference)->assertSee('Not on a loaded statement yet')
                ->call('verify', $gift->id)->assertNotSet('accountId', '')->set('accountId', $till)
                ->call('confirm')->assertHasNoErrors()->assertSee('was issued. The member is told in the app.');
        });

        $receipt = $this->owner()->table('receipts')->where('payment_reference', $reference)->first();
        $this->assertSame('issued', $receipt->status);
        $this->assertSame($this->userId('teller1'), $receipt->created_by ?? $this->userId('teller1'));
        $this->assertSame('verified', $this->owner()->table('member_collections')->where('id', $gift->id)->value('status'));

        // the member sees the receipt, and the chat tells them
        $this->memberSignedIn($grace)->get('/m/give')->assertSee('Received')->assertSee($receipt->receipt_number);
        $this->memberSignedIn($grace)->get('/m/chat')->assertSee('was received')->assertSee($receipt->receipt_number);

        // a second gift is corrected, a third is turned down, a fourth taken back by the member
        $references = [];
        foreach (['corrected', 'rejected', 'taken'] as $what) {
            $references[$what] = 'P7'.strtoupper(Str::random(8));
            $this->onMemberScreen($grace, fn () => Livewire::test(Member\Give::class)
                ->set('method', 'bank_transfer')->set('reference', $references[$what])->set("amounts.{$tithe}", '10000')->call('send')->assertHasNoErrors());
        }
        $id = fn ($what) => $this->owner()->table('member_collections')->where('payment_reference', $references[$what])->value('id');

        $bank = $this->asUser('admin', function () {
            $db = DB::connection('staff');

            return $db->table('money_accounts')->where('kind', 'bank')->where('is_active', true)->value('id') ?? tap((string) Str::uuid(), fn ($new) => $db->insert(
                "insert into money_accounts (id, church_id, name, kind, ledger_account_id, institution_name, account_number)
                 select ?, current_church_id(), 'P7 bank', 'bank', id, 'NBC', '0110077' from ledger_accounts where system_tag = 'bank'", [$new]
            ));
        });

        $this->onScreen('teller1', function () use ($id, $bank) {
            Livewire::test(MemberApp\Gifts::class)
                ->call('verify', $id('corrected'))->set('accountId', $bank)->set('correct', true)
                ->set('lines.0.amount', '9,000')->call('confirm')->assertHasErrors('reason')
                ->set('reason', 'The bank shows 9,000')->call('confirm')->assertHasNoErrors()
                ->call('turnDown', $id('rejected'))->call('reject')->assertHasErrors('rejectReason')
                ->set('rejectReason', 'Not on the bank statement')->call('reject')->assertHasNoErrors()
                ->set('show', 'done')->assertSee('The bank shows 9,000')->assertSee('Not on the bank statement');
        });

        $this->assertSame('9000.00', $this->owner()->table('receipts')->where('payment_reference', $references['corrected'])->value('total_amount'));

        $this->onMemberScreen($grace, function () use ($id) {
            Livewire::test(Member\Give::class)
                ->assertSee('The office received 9,000.00 and corrected it: The bank shows 9,000')
                ->assertSee('Not accepted: Not on the bank statement')
                ->call('takeBack', $id('taken'))->assertHasNoErrors()->assertSee('Taken back');
        });
        $this->assertSame('cancelled', $this->owner()->table('member_collections')->where('id', $id('taken'))->value('status'));
    }

    // ---- pledges -------------------------------------------------------------------

    public function test_a_member_pledges_changes_it_and_the_office_confirming_it_locks_it(): void
    {
        $grace = $this->grace();
        $name = 'P7 campaign '.Str::random(5);
        $this->asUser('treasurer', fn () => DB::connection('staff')->insert(
            'insert into pledge_campaigns (church_id, name, category_id, start_date) select current_church_id(), ?, id, church_today() from giving_categories where code = ?',
            [$name, 'BUDGET']
        ));
        $campaign = $this->owner()->table('pledge_campaigns')->where('name', $name)->value('id');

        $this->onMemberScreen($grace, function () use ($campaign, $name) {
            Livewire::test(Member\Pledges::class)
                ->assertSee($name)->call('start', $campaign)
                ->set('amount', '0')->call('save')->assertHasErrors('database')
                ->set('amount', '120,000')->set('frequency', 'monthly')->call('save')->assertHasNoErrors()
                ->assertSee('Your pledge was recorded.')->assertSee('120,000.00');
        });

        $pledge = $this->owner()->table('pledges')->where('campaign_id', $campaign)->where('person_id', self::GRACE)->first();
        $this->assertSame('member_app', $pledge->entered_via);

        $this->onMemberScreen($grace, function () use ($pledge) {
            Livewire::test(Member\Pledges::class)
                ->call('change', $pledge->id)->assertSet('amount', '120000')
                ->set('amount', '150000')->call('save')->assertHasNoErrors()->assertSee('150,000.00');
        });

        // a gift towards it can be entered from the Give screen
        $this->memberSignedIn($grace)->get('/m/give')->assertSee('Towards my pledge: '.$name);

        // the office confirms it (the Pledges screen's step): the member can no longer change it
        $this->asUser('teller1', fn () => DB::connection('staff')->select('select confirm_pledge(?)', [$pledge->id]));
        $this->onMemberScreen($grace, function () use ($pledge) {
            Livewire::test(Member\Pledges::class)
                ->assertSee('To change this pledge, ask the treasury office.')
                ->call('withdraw', $pledge->id)->assertHasErrors('database');
        });
        $this->assertSame('150000.00', $this->owner()->table('pledges')->where('id', $pledge->id)->value('amount'));
    }

    // ---- the chat ------------------------------------------------------------------

    public function test_a_member_sends_a_photo_and_the_office_answers_and_records_a_receipt_from_it(): void
    {
        $grace = $this->grace();
        $baraka = $this->memberLogin(self::BARAKA, 'p7-baraka');
        $this->till();
        $text = 'My slip '.Str::random(6);

        $this->onMemberScreen($grace, function () use ($text) {
            Livewire::test(Member\Chat::class)
                ->call('send')->assertHasErrors('body')
                ->set('files', [UploadedFile::fake()->create('notes.txt', 5, 'text/plain')])->call('send')->assertHasErrors('files.0')
                ->call('removeFile', 0)
                ->set('files', [UploadedFile::fake()->image('slip.jpg', 600, 800)])->set('body', $text)
                ->call('send')->assertHasNoErrors()->assertSee($text);
        });

        $message = $this->owner()->table('member_messages')->where('body', $text)->first();
        $file = $this->owner()->table('member_message_attachments')->where('message_id', $message->id)->first();
        $this->assertSame('image/jpeg', $file->content_type);
        $this->assertStringStartsWith(Demo::CHURCH_A.'/chat/', $file->storage_key);
        Storage::disk('chat')->assertExists($file->storage_key);

        // the photo: its owner sees it, another member does not; staff need 'members.chat'
        $this->memberSignedIn($grace)->get('/m/chat/file/'.$file->id)->assertOk()->assertHeader('content-type', 'image/jpeg');
        $this->memberSignedIn($baraka)->get('/m/chat/file/'.$file->id)->assertNotFound();
        $this->signedIn('teller1')->get('/member-chat/file/'.$file->id)->assertOk();
        $this->signedIn('clerk')->get('/member-chat/file/'.$file->id)->assertNotFound();
        $this->signedIn('admin-b', Demo::CHURCH_B)->get('/member-chat/file/'.$file->id)->assertNotFound();
        $this->signedIn('clerk')->get('/member-chat')->assertForbidden();

        // the office's inbox
        $answer = 'Thank you '.Str::random(6);
        $this->onScreen('teller1', function () use ($message, $text, $answer) {
            Livewire::test(MemberApp\Inbox::class)
                ->assertSee('Grace Mushi')->call('open', $message->conversation_id)->assertSee($text)->assertSee('Record a receipt from this')
                ->set('body', $answer)->call('reply')->assertHasNoErrors()->assertSee($answer)
                ->call('take', true)->assertSee('Followed up by Tatu Teller')
                ->call('mark', 'resolved')->assertSee('Marked as done');
        });
        $this->assertSame('resolved', $this->owner()->table('member_conversations')->where('id', $message->conversation_id)->value('status'));

        // the member: one unread message, signed "Treasury office", read once the chat is opened
        $this->memberSignedIn($grace)->get('/m/home')->assertSee('1 new message from the treasury office');
        $this->memberSignedIn($grace)->get('/m/chat')->assertSee($answer)->assertSee('Treasury office')->assertDontSee('Tatu Teller');
        $this->memberSignedIn($grace)->get('/m/home')->assertDontSee('new message from the treasury office');

        // a receipt recorded at the desk from that message: the database tells the member in the chat
        $reference = 'P7'.strtoupper(Str::random(8));
        $tithe = $this->category('TITHE');
        $this->signedIn('teller1')->withSession(['church_id' => Demo::CHURCH_A]);
        $this->onScreen('teller1', function () use ($message, $reference, $tithe) {
            request()->query->set('message', $message->id);
            Livewire::withQueryParams(['message' => $message->id])->test(Desk::class)
                ->assertSet('fromMessage', $message->id)->assertSet('pickedId', self::GRACE)->assertSet('method', 'mobile_money')
                ->set('reference', $reference)->set('lines.0.category', $tithe)->set('lines.0.amount', '7000')
                ->call('issue')->assertHasNoErrors();
            request()->query->remove('message');
        });
        $receipt = $this->owner()->table('receipts')->where('payment_reference', $reference)->first();
        $this->assertSame($message->id, $receipt->member_message_id);
        $this->memberSignedIn($grace)->get('/m/chat')->assertSee("Receipt {$receipt->receipt_number} issued");
    }

    // ---- the member's own details -------------------------------------------------

    public function test_a_member_changes_their_contact_details_but_not_their_mobile_number_and_a_church_can_turn_it_off(): void
    {
        $grace = $this->grace();
        $email = 'grace'.Str::random(5).'@example.org';

        $this->onMemberScreen($grace, function () use ($email) {
            Livewire::test(Member\Me::class)
                ->assertSee('Grace')->assertSee(self::GRACE_PHONE)
                ->set('f.email', 'not-an-email')->call('saveContact')->assertHasErrors('f.email')
                ->set('f.email', $email)->set('f.phone_alt', '123')->call('saveContact')->assertHasErrors('database')
                ->set('f.phone_alt', '0754 111 222')->set('f.city', 'Dar es Salaam')->call('saveContact')->assertHasNoErrors()
                ->assertSee('Your details were saved.');
        });

        $person = $this->owner()->table('people')->where('id', self::GRACE)->first();
        $this->assertSame($email, $person->email);
        $this->assertSame('0754 111 222', $person->phone_alt);
        $this->assertSame(self::GRACE_PHONE, $person->phone_mobile);
        // the office is told in the member's chat, and the audit log has who changed it
        $this->assertTrue($this->owner()->table('member_messages')->where('sender_kind', 'system')->where('body', 'like', 'Contact details changed in the member app:%email%')->exists());

        // the church turns it off (Church settings): the database refuses, and the screen offers no form
        $this->owner()->insert("insert into church_settings (church_id, key, value) values (?, 'member_portal.edit_contact', 'false')", [Demo::CHURCH_A]);
        $this->memberSignedIn($grace)->get('/m/me')->assertOk()->assertSee('To change these, ask the church office.')->assertDontSee('Save my details');
        try {
            $this->asMember($grace, fn ($db) => $db->select('select update_my_contact(null, null, null, null, null, null, null, null, null)'));
            $this->fail('The database changed contact details that the church keeps at the office.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('changes contact details at the office', $e->getMessage());
        }

        // the member changes their own password
        $this->onMemberScreen($grace, function () {
            Livewire::test(Member\Me::class)
                ->set('current', 'wrong')->set('password', 'another-long-one')->set('password_confirmation', 'another-long-one')
                ->call('changePassword')->assertHasErrors('current')
                ->set('current', Demo::DEMO_PASSWORD)->call('changePassword')->assertHasNoErrors()->assertSee('Your password is changed.');
        });
        $this->assertSame($grace, app(SignIn::class)->attempt(self::GRACE_PHONE, 'another-long-one')->id);
    }

    // ---- the PWA --------------------------------------------------------------------

    public function test_the_member_app_can_be_installed_and_keeps_no_personal_page_on_the_phone(): void
    {
        $manifest = $this->get('/m/manifest.webmanifest')->assertOk()->assertHeader('content-type', 'application/manifest+json')->json();
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/m/', $manifest['scope']);
        $this->assertSame('/m/home', $manifest['start_url']);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(parse_url($icon['src'], PHP_URL_PATH)));
        }

        $worker = $this->get('/m/sw.js')->assertOk()->assertHeader('content-type', 'application/javascript')->getContent();
        $this->assertStringContainsString('/m/offline', $worker);
        $this->assertStringNotContainsString('/m/home', $worker);      // no page with a member's records is kept

        $this->get('/m/offline')->assertOk()->assertSee('Hakuna mtandao');
        $this->get('/m/login')->assertOk()->assertSee('manifest.webmanifest', false)->assertSee('Join with your phone number');

        // a church that turned sign-up off is not offered
        $this->get('/m/join')->assertOk()->assertSee('Mikocheni SDA (demo)');
        $this->owner()->insert("insert into church_settings (church_id, key, value) values (?, 'member_portal.self_signup', 'false')", [Demo::CHURCH_A]);
        $this->get('/m/join')->assertOk()->assertDontSee('Mikocheni SDA (demo)');
    }

    public function test_the_member_app_reads_in_swahili_for_a_member_of_a_swahili_church(): void
    {
        $grace = $this->grace();
        $this->owner()->update('update users set language = null where id = ?', [$grace]);     // follows the church, which is Swahili

        $this->memberSignedIn($grace)->get('/m/home')->assertOk()->assertSee('Mwanzo')->assertSee('Matoleo yangu')->assertDontSee('My giving');
        $this->memberSignedIn($grace)->get('/m/give')->assertOk()->assertSee('Zaka');
    }
}
