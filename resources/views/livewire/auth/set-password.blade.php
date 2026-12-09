<div class="space-y-4">
    <h1 class="text-lg font-semibold">Set your password</h1>

    @if ($invitation)
        <p class="text-sm text-slate-700">
            {{ $invitation->full_name }}, your username is <strong>{{ $invitation->username }}</strong>. Choose a password to sign in with.
        </p>

        <form wire:submit="save" class="space-y-4">
            <div>
                <label for="password" class="label">Password (at least {{ \App\Auth\Passwords::MIN_LENGTH }} characters)</label>
                <input id="password" type="password" wire:model="password" class="field" autocomplete="new-password" autofocus required>
                @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="password_confirmation" class="label">Password again</label>
                <input id="password_confirmation" type="password" wire:model="password_confirmation" class="field" autocomplete="new-password" required>
            </div>
            <button type="submit" class="button" wire:loading.attr="disabled">Set password</button>
        </form>
    @else
        <p class="text-slate-700" role="alert">This link has expired or was already used. Ask for a new one.</p>
        <p class="text-center text-sm"><a href="{{ route('login') }}" class="link">Back to sign in</a></p>
    @endif
</div>
