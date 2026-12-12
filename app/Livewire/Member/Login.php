<?php

namespace App\Livewire\Member;

use App\Auth\SignIn;
use App\Auth\SignInFailed;
use App\Member\MemberSession;
use App\Support\Phone;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A member signs in with the phone number they signed up with and their
 * password. The check, the lock after wrong tries and the session are the
 * sign-in service's, the same as for staff (part 9).
 */
#[Layout('layouts.member-guest')]
#[Title('Sign in')]
class Login extends Component
{
    public string $phone = '';

    public string $password = '';

    public function signIn(SignIn $signIn)
    {
        $this->validate(['phone' => 'required|string|max:255', 'password' => 'required|string|max:1024'], [], ['phone' => 'phone number']);

        $key = 'sign-in:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 30)) {
            $this->addError('phone', __('Too many tries from this device. Wait a few minutes and try again.'));

            return null;
        }

        try {
            $user = $signIn->attempt(self::username($this->phone), $this->password);
        } catch (SignInFailed $e) {
            RateLimiter::hit($key, 600);
            $this->reset('password');
            $this->addError('phone', $e->getMessage() === __('The username or password is not correct.')
                ? __('The phone number or password is not correct.') : $e->getMessage());

            return null;
        }

        Auth::login($user);
        session()->regenerate();
        session()->forget([MemberSession::CHURCH, 'church_id']);

        return redirect()->intended(route('member.home'));
    }

    /** A phone number is written the way the login holds it (+2557...); a username is left as typed. */
    public static function username(string $typed): string
    {
        $typed = trim($typed);

        return preg_match('/^[+\d\s().-]+$/', $typed) ? (string) Phone::normalize($typed) : $typed;
    }

    public function validate($rules = null, $messages = [], $attributes = [])
    {
        return parent::validate($rules, $messages, array_map(fn ($name) => __($name), $attributes));
    }

    public function render()
    {
        return view('livewire.member.login');
    }
}
