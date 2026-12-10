<?php

namespace App\Livewire\Auth;

use App\Auth\Passwords;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.guest')]
#[Title('Change your password')]
class ChangePassword extends Component
{
    public string $current = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function save()
    {
        $this->validate([
            'current' => 'required|string',
            'password' => 'required|string|min:'.Passwords::MIN_LENGTH.'|max:1024|confirmed|different:current',
        ], [], ['current' => __('current password'), 'password' => __('new password')]);

        $user = Auth::user();

        if (! Passwords::matches($this->current, $user->password_hash)) {
            $this->addError('current', __('The current password is not correct.'));

            return null;
        }

        Passwords::set($user->id, $this->password);
        session()->regenerate();

        return redirect()->route('home')->with('status', __('Your password is changed.'));
    }

    public function render()
    {
        return view('livewire.auth.change-password', ['forced' => Auth::user()->must_change_password]);
    }
}
