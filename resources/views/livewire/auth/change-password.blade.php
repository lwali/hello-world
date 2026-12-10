<form wire:submit="save" class="space-y-4">
    <h1 class="text-lg font-semibold">{{ __('Change your password') }}</h1>

    @if ($forced)
        <p class="text-sm text-slate-700">{{ __('You must choose your own password before you continue.') }}</p>
    @endif

    <div>
        <label for="current" class="label">{{ __('Current password') }}</label>
        <input id="current" type="password" wire:model="current" class="field" autocomplete="current-password" required>
        @error('current') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="password" class="label">{{ __('New password (at least :count characters)', ['count' => \App\Auth\Passwords::MIN_LENGTH]) }}</label>
        <input id="password" type="password" wire:model="password" class="field" autocomplete="new-password" required>
        @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="password_confirmation" class="label">{{ __('New password again') }}</label>
        <input id="password_confirmation" type="password" wire:model="password_confirmation" class="field" autocomplete="new-password" required>
    </div>

    <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Change password') }}</button>

    @unless ($forced)
        <p class="text-center text-sm"><a href="{{ route('home') }}" class="link">{{ __('Back') }}</a></p>
    @endunless
</form>
