<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Auth\UserTokens;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class SignInTest extends TestCase
{
    private function userRow(string $username): object
    {
        return $this->owner()->table('users')->where('username', $username)->first();
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Sign in')->assertSee(config('app.name'));
    }

    public function test_a_user_signs_in_with_username_or_email_in_any_letter_case(): void
    {
        Livewire::test(Login::class)
            ->set('username', 'TELLER1')->set('password', Demo::DEMO_PASSWORD)
            ->call('signIn')
            ->assertHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($this->user('teller1'));
        $this->assertNotNull($this->userRow('teller1')->last_login_at);

        auth()->logout();

        Livewire::test(Login::class)
            ->set('username', 'teller1@example.org')->set('password', Demo::DEMO_PASSWORD)
            ->call('signIn')
            ->assertHasNoErrors();
    }

    public function test_a_wrong_password_is_refused_and_counted(): void
    {
        Livewire::test(Login::class)
            ->set('username', 'teller1')->set('password', 'wrong-password')
            ->call('signIn')
            ->assertHasErrors('username')
            ->assertSet('password', '');

        $this->assertGuest();
        $this->assertSame(1, $this->userRow('teller1')->failed_login_count);
    }

    public function test_an_unknown_user_gets_the_same_answer_as_a_wrong_password(): void
    {
        $unknown = Livewire::test(Login::class)->set('username', 'nobody')->set('password', 'x')->call('signIn')->errors()->first('username');
        $wrong = Livewire::test(Login::class)->set('username', 'teller1')->set('password', 'x')->call('signIn')->errors()->first('username');

        $this->assertSame($wrong, $unknown);
    }

    public function test_the_account_locks_after_five_wrong_tries_even_for_the_right_password(): void
    {
        for ($i = 0; $i < SignIn::MAX_ATTEMPTS; $i++) {
            Livewire::test(Login::class)->set('username', 'teller1')->set('password', 'wrong')->call('signIn');
        }

        $this->assertNotNull($this->userRow('teller1')->locked_until);

        Livewire::test(Login::class)
            ->set('username', 'teller1')->set('password', Demo::DEMO_PASSWORD)
            ->call('signIn')
            ->assertHasErrors('username');

        $this->assertGuest();

        // when the lock has run out the right password works again
        $this->owner()->update("update users set locked_until = now() - interval '1 minute' where username = 'teller1'");

        Livewire::test(Login::class)->set('username', 'teller1')->set('password', Demo::DEMO_PASSWORD)->call('signIn')->assertHasNoErrors();
        $this->assertNull($this->userRow('teller1')->locked_until);
        $this->assertSame(0, $this->userRow('teller1')->failed_login_count);
    }

    public function test_an_inactive_user_cannot_sign_in(): void
    {
        $this->owner()->update("update users set is_active = false where username = 'teller1'");

        Livewire::test(Login::class)->set('username', 'teller1')->set('password', Demo::DEMO_PASSWORD)->call('signIn')->assertHasErrors('username');
        $this->assertGuest();
    }

    public function test_an_md5_password_from_the_old_system_is_never_accepted(): void
    {
        $this->owner()->update('update users set password_hash = ? where username = ?', [md5('secret-old-password'), 'teller1']);

        Livewire::test(Login::class)->set('username', 'teller1')->set('password', 'secret-old-password')->call('signIn')->assertHasErrors('username');
        $this->assertGuest();
    }

    public function test_a_user_who_must_change_their_password_does_that_first(): void
    {
        $this->owner()->update("update users set must_change_password = true where username = 'teller1'");

        $this->signedIn('teller1')->get('/')->assertRedirect(route('password.change'));

        Livewire::actingAs($this->user('teller1'))->test(ChangePassword::class)
            ->set('current', Demo::DEMO_PASSWORD)
            ->set('password', 'a-new-long-password')->set('password_confirmation', 'a-new-long-password')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('home'));

        $row = $this->userRow('teller1');
        $this->assertFalse($row->must_change_password);
        $this->assertTrue(password_verify('a-new-long-password', $row->password_hash));
    }

    public function test_an_invitation_link_sets_the_password_once(): void
    {
        $this->owner()->update("update users set password_hash = null, must_change_password = true where username = 'clerk'");
        $token = app(UserTokens::class)->issue($this->userId('clerk'), 'invite');

        $this->get(route('password.set', $token))->assertOk()->assertSee('clerk');

        Livewire::test(SetPassword::class, ['token' => $token])
            ->set('password', 'my-own-password-1')->set('password_confirmation', 'my-own-password-1')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('login'));

        $this->assertTrue(password_verify('my-own-password-1', $this->userRow('clerk')->password_hash));

        // the token is stored only as a hash, and works once
        $this->assertSame(0, $this->owner()->table('user_tokens')->where('token_hash', $token)->count());

        Livewire::test(SetPassword::class, ['token' => $token])
            ->set('password', 'another-password-2')->set('password_confirmation', 'another-password-2')
            ->call('save')
            ->assertHasErrors('password');

        $this->assertTrue(password_verify('my-own-password-1', $this->userRow('clerk')->password_hash));
    }

    public function test_an_expired_link_is_refused(): void
    {
        $token = app(UserTokens::class)->issue($this->userId('clerk'), 'password_reset');
        $this->owner()->update("update user_tokens set expires_at = now() - interval '1 minute'");

        Livewire::test(SetPassword::class, ['token' => $token])
            ->set('password', 'my-own-password-1')->set('password_confirmation', 'my-own-password-1')
            ->call('save')
            ->assertHasErrors('password');
    }

    public function test_forgot_password_emails_a_link_and_does_not_reveal_who_exists(): void
    {
        Mail::fake();

        Livewire::test(ForgotPassword::class)->set('username', 'nobody-here')->call('send')->assertSet('sent', true);
        $this->assertSame(0, $this->owner()->table('user_tokens')->count());

        Livewire::test(ForgotPassword::class)->set('username', 'clerk')->call('send')->assertSet('sent', true);
        $this->assertSame(1, $this->owner()->table('user_tokens')->where('purpose', 'password_reset')->count());
    }

    public function test_signing_out_ends_the_session(): void
    {
        $this->signedIn('teller1')->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }
}
