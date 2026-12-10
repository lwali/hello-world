<div class="space-y-4">
    <h1 class="text-lg font-semibold">{{ __('Forgot your password') }}</h1>

    @if ($sent)
        <p class="text-slate-700" role="status">
            {{ __('If that account exists and has an email address, a link to set a new password is on its way. It works for one hour.') }}
        </p>
        <p class="text-sm text-slate-700">{{ __('No email on your account? Ask your church Administrator for a new link.') }}</p>
    @else
        <form wire:submit="send" class="space-y-4">
            <div>
                <label for="username" class="label">{{ __('Username or email') }}</label>
                <input id="username" type="text" wire:model="username" class="field" autocomplete="username" autofocus required>
                @error('username') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Send me a link') }}</button>
        </form>
    @endif

    <p class="text-center text-sm"><a href="{{ route('login') }}" class="link">{{ __('Back to sign in') }}</a></p>
</div>
