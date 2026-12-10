<form wire:submit="signIn" class="space-y-4">
    <h1 class="text-lg font-semibold">{{ __('Sign in') }}</h1>

    <div>
        <label for="username" class="label">{{ __('Username or email') }}</label>
        <input id="username" type="text" wire:model="username" class="field" autocomplete="username" autofocus required>
        @error('username') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="password" class="label">{{ __('Password') }}</label>
        <input id="password" type="password" wire:model="password" class="field" autocomplete="current-password" required>
        @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>

    <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Sign in') }}</button>

    <p class="text-center text-sm"><a href="{{ route('password.forgot') }}" class="link">{{ __('Forgot your password?') }}</a></p>
</form>
