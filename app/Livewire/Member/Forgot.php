<?php

namespace App\Livewire\Member;

use App\Auth\Passwords;
use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Support\Phone;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A member who forgot their password sets a new one with a code sent to their
 * phone (part 38). The first step answers the same way whatever the number is.
 */
#[Layout('layouts.member-guest')]
#[Title('Forgot your password?')]
class Forgot extends Component
{
    public int $stage = 1;

    public string $phone = '';

    #[Locked]
    public ?string $requestId = null;

    public string $code = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function askForCode(): void
    {
        $this->validate(['phone' => 'required|string|max:30'], [], ['phone' => 'phone number']);

        $key = 'member-code:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $this->addError('phone', __('Too many codes were asked for from this device. Try again in an hour.'));

            return;
        }
        RateLimiter::hit($key, 3600);

        try {
            $this->requestId = (string) DatabaseFunction::value('request_member_password_reset', [(string) Phone::normalize($this->phone)], 'member');
        } catch (DatabaseRefusal $e) {
            $this->addError('phone', $e->getMessage());

            return;
        }

        Join::sendCodesNow();
        $this->reset('code', 'password', 'password_confirmation');
        $this->stage = 2;
    }

    public function setPassword()
    {
        $this->validate([
            'code' => 'required|digits:6',
            'password' => 'required|string|min:'.Passwords::MIN_LENGTH.'|max:1024|confirmed',
        ], [], ['code' => 'code', 'password' => 'new password']);

        try {
            $answer = DatabaseFunction::call('reset_member_password', [$this->requestId, $this->code, Hash::make($this->password)], 'member')[0];
        } catch (DatabaseRefusal $e) {
            $this->addError('code', $e->getMessage());

            return null;
        }

        if ($answer->outcome === 'wrong_code') {
            $this->addError('code', trans_choice('That is not the code. You have :count more try.|That is not the code. You have :count more tries.', $answer->attempts_left));

            return null;
        }

        if ($answer->outcome !== 'password_set') {
            $this->stage = 1;
            $this->reset('code', 'requestId');
            $this->addError('phone', $answer->outcome === 'locked'
                ? __('Too many wrong codes. Ask for a new code.')
                : __('That code no longer works. Ask for a new code.'));

            return null;
        }

        return redirect()->route('member.login')->with('status', __('Your new password is set. Sign in with it.'));
    }

    public function validate($rules = null, $messages = [], $attributes = [])
    {
        return parent::validate($rules, $messages, array_map(fn ($name) => __($name), $attributes));
    }

    public function render()
    {
        return view('livewire.member.forgot', ['minimum' => Passwords::MIN_LENGTH]);
    }
}
