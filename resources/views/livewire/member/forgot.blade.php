<div>
    @if ($stage === 1)
        <form wire:submit="askForCode" class="space-y-4">
            <h1 class="text-lg font-semibold">{{ __('Forgot your password?') }}</h1>
            <p class="text-sm text-slate-600">{{ __('Type the phone number you sign in with. We send a code to it by SMS, and with the code you choose a new password.') }}</p>

            <div>
                <label for="phone" class="label">{{ __('Phone number') }}</label>
                <input id="phone" type="tel" wire:model="phone" class="field" autocomplete="username" inputmode="tel" placeholder="0712 345 678" autofocus required>
                @error('phone') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>

            <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Send me the code') }}</button>
            <p class="text-center text-sm"><a href="{{ route('member.login') }}" class="link">{{ __('Back to sign in') }}</a></p>
        </form>
    @else
        <form wire:submit="setPassword" class="space-y-4">
            <h1 class="text-lg font-semibold">{{ __('Choose a new password') }}</h1>
            <p class="text-sm text-slate-600" data-test="code-sent">{{ __('If :phone can be used here, a code of 6 digits is on its way by SMS. It works for 10 minutes.', ['phone' => $phone]) }}</p>

            <div>
                <label for="code" class="label">{{ __('Code from the SMS') }}</label>
                <input id="code" type="text" wire:model="code" class="field tracking-widest" inputmode="numeric" autocomplete="one-time-code" maxlength="6" autofocus required>
                @error('code') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password" class="label">{{ __('New password') }}</label>
                <input id="password" type="password" wire:model="password" class="field" autocomplete="new-password" required>
                <p class="mt-1 text-xs text-slate-500">{{ __('At least :count characters.', ['count' => $minimum]) }}</p>
                @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password_confirmation" class="label">{{ __('The password again') }}</label>
                <input id="password_confirmation" type="password" wire:model="password_confirmation" class="field" autocomplete="new-password" required>
            </div>

            <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Set the new password') }}</button>
        </form>
    @endif
</div>
