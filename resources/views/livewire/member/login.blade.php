<form wire:submit="signIn" class="space-y-4">
    <h1 class="text-lg font-semibold">{{ __('Sign in') }}</h1>

    <div>
        <label for="phone" class="label">{{ __('Phone number') }}</label>
        <input id="phone" type="tel" wire:model="phone" class="field" autocomplete="username" inputmode="tel" placeholder="0712 345 678" autofocus required>
        @error('phone') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="password" class="label">{{ __('Password') }}</label>
        <input id="password" type="password" wire:model="password" class="field" autocomplete="current-password" required>
        @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Sign in') }}</button>

    <p class="text-center text-sm"><a href="{{ route('member.forgot') }}" class="link">{{ __('Forgot your password?') }}</a></p>
    <p class="border-t border-slate-200 pt-4 text-center text-sm text-slate-700">{{ __('First time here?') }}
        <a href="{{ route('member.join') }}" class="link font-medium">{{ __('Join with your phone number') }}</a></p>
</form>
