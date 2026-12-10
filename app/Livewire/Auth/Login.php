<?php

namespace App\Livewire\Auth;

use App\Auth\SignIn;
use App\Auth\SignInFailed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.guest')]
#[Title('Sign in')]
class Login extends Component
{
    public string $username = '';

    public string $password = '';

    public function signIn(SignIn $signIn)
    {
        $this->validate(['username' => 'required|string|max:255', 'password' => 'required|string|max:1024']);

        // Slows down guessing across many usernames from one address; the
        // per-account lock is kept in the database by SignIn.
        $key = 'sign-in:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 30)) {
            $this->addError('username', __('Too many tries from this device. Wait a few minutes and try again.'));

            return null;
        }

        try {
            $user = $signIn->attempt($this->username, $this->password);
        } catch (SignInFailed $e) {
            RateLimiter::hit($key, 600);
            $this->reset('password');
            $this->addError('username', $e->getMessage());

            return null;
        }

        Auth::login($user);
        session()->regenerate();
        session()->forget('church_id');

        return redirect()->intended(route('home'));
    }

    public function render()
    {
        return view('livewire.auth.login');
    }
}
