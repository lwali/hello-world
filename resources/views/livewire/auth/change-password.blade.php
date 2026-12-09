<form wire:submit="save" class="space-y-4">
    <h1 class="text-lg font-semibold">Change your password</h1>

    @if ($forced)
        <p class="text-sm text-slate-700">You must choose your own password before you continue.</p>
    @endif

    <div>
        <label for="current" class="label">Current password</label>
        <input id="current" type="password" wire:model="current" class="field" autocomplete="current-password" required>
        @error('current') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="password" class="label">New password (at least {{ \App\Auth\Passwords::MIN_LENGTH }} characters)</label>
        <input id="password" type="password" wire:model="password" class="field" autocomplete="new-password" required>
        @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="password_confirmation" class="label">New password again</label>
        <input id="password_confirmation" type="password" wire:model="password_confirmation" class="field" autocomplete="new-password" required>
    </div>

    <button type="submit" class="button" wire:loading.attr="disabled">Change password</button>

    @unless ($forced)
        <p class="text-center text-sm"><a href="{{ route('home') }}" class="link">Back</a></p>
    @endunless
</form>
