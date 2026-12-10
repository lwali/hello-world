<?php

namespace App\Livewire\Auth;

use App\Auth\Passwords;
use App\Auth\UserTokens;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Sets a password from an invitation or a password-reset link. */
#[Layout('layouts.guest')]
#[Title('Set your password')]
class SetPassword extends Component
{
    #[Locked]
    public string $token = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $this->token = $token;
    }

    public function save(UserTokens $tokens)
    {
        $this->validate(['password' => 'required|string|min:'.Passwords::MIN_LENGTH.'|max:1024|confirmed']);

        if (! $tokens->redeem($this->token, $this->password)) {
            $this->addError('password', __('This link has expired or was already used. Ask for a new one.'));

            return null;
        }

        return redirect()->route('login')->with('status', __('Your password is set. You can sign in now.'));
    }

    public function render(UserTokens $tokens)
    {
        return view('livewire.auth.set-password', ['invitation' => $tokens->find($this->token)]);
    }
}
