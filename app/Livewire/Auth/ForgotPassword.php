<?php

namespace App\Livewire\Auth;

use App\Auth\UserTokens;
use App\Support\Language;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.guest')]
#[Title('Forgot your password')]
class ForgotPassword extends Component
{
    public string $username = '';

    public bool $sent = false;

    public function send(UserTokens $tokens): void
    {
        $this->validate(['username' => 'required|string|max:255']);

        $key = 'password-reset:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('username', __('Too many requests from this device. Try again in an hour.'));

            return;
        }
        RateLimiter::hit($key, 3600);

        $user = DB::connection('staff')->table('users')
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('username', trim($this->username))->orWhere('email', trim($this->username)))
            ->first();

        if ($user && $user->email) {
            $link = route('password.set', ['token' => $tokens->issue($user->id, 'password_reset')]);

            // in the user's own language if they chose one, else the language of this page
            $locale = Language::has($user->language ?? null) ? $user->language : app()->getLocale();

            Mail::raw(
                __("Hello :name,\n\nUse this link to set a new password for :app. It works once, for one hour:\n\n:link\n\nIf you did not ask for this, ignore this message; your password stays as it is.", [
                    'name' => $user->full_name, 'app' => config('app.name'), 'link' => $link,
                ], $locale),
                fn ($mail) => $mail->to($user->email)->subject(config('app.name').': '.__('set a new password', [], $locale))
            );
        }

        // The same answer whether or not the user exists.
        $this->sent = true;
    }

    public function render()
    {
        return view('livewire.auth.forgot-password');
    }
}
