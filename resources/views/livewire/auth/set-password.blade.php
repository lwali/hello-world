<div class="space-y-4">
    <h1 class="text-lg font-semibold">{{ __('Set your password') }}</h1>

    @if ($invitation)
        <p class="text-sm text-slate-700">
            {!! __(':name, your username is :username. Choose a password to sign in with.', ['name' => e($invitation->full_name), 'username' => '<strong>'.e($invitation->username).'</strong>']) !!}
        </p>

        <form wire:submit="save" class="space-y-4">
            <div>
                <label for="password" class="label">{{ __('Password (at least :count characters)', ['count' => \App\Auth\Passwords::MIN_LENGTH]) }}</label>
                <input id="password" type="password" wire:model="password" class="field" autocomplete="new-password" autofocus required>
                @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="password_confirmation" class="label">{{ __('Password again') }}</label>
                <input id="password_confirmation" type="password" wire:model="password_confirmation" class="field" autocomplete="new-password" required>
            </div>
            <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Set password') }}</button>
        </form>
    @else
        <p class="text-slate-700" role="alert">{{ __('This link has expired or was already used. Ask for a new one.') }}</p>
        <p class="text-center text-sm"><a href="{{ route('login') }}" class="link">{{ __('Back to sign in') }}</a></p>
    @endif
</div>
