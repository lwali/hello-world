@use('App\Support\Labels')
<div class="space-y-4">
    <h1 class="h1">{{ __('More') }}</h1>

    <x-notice :notice="$notice" />

    <section class="card text-sm">
        <h2 class="h2">{{ __('My record at the church') }}</h2>
        <dl class="mt-2 grid grid-cols-3 gap-x-3 gap-y-1.5">
            <dt class="text-slate-600">{{ __('Name') }}</dt><dd class="col-span-2">{{ trim(implode(' ', array_filter([$profile->title, $profile->first_name, $profile->middle_name, $profile->last_name]))) }}</dd>
            <dt class="text-slate-600">{{ __('Member number') }}</dt><dd class="col-span-2">{{ $profile->member_number ?: __('None') }}</dd>
            <dt class="text-slate-600">{{ __('Membership') }}</dt><dd class="col-span-2">{{ Labels::of('MEMBERSHIP_STATUS_SHORT', $profile->membership_status) }}</dd>
            <dt class="text-slate-600">{{ __('Mobile phone') }}</dt><dd class="col-span-2">{{ $profile->phone_mobile ?: __('None') }}</dd>
            @if ($profile->date_of_birth)
                <dt class="text-slate-600">{{ __('Date of birth') }}</dt><dd class="col-span-2">{{ Labels::day($profile->date_of_birth) }}</dd>
            @endif
            @if ($groups->isNotEmpty())
                <dt class="text-slate-600">{{ __('Groups') }}</dt><dd class="col-span-2">{{ $groups->map(fn ($g) => $g->group_name)->unique()->implode(', ') }}</dd>
            @endif
        </dl>
        <p class="mt-3 text-xs text-slate-500">{{ __('Is a name, the mobile number or the date of birth wrong? Tell the church office; they keep these.') }} <a class="link" href="{{ route('member.chat') }}">{{ __('Open the chat') }}</a></p>
    </section>

    <section class="card">
        <h2 class="h2">{{ __('My contact details') }}</h2>
        @if ($canEdit)
            <form wire:submit="saveContact" class="mt-3 space-y-3">
                <x-input label="The name I am called by" name="f.preferred_name" />
                <x-input label="Email" name="f.email" type="email" autocomplete="email" />
                <x-input label="Other phone" name="f.phone_alt" type="tel" autocomplete="tel" />
                <x-input label="Address" name="f.address_line1" autocomplete="address-line1" />
                <x-input label="Address, second line" name="f.address_line2" autocomplete="address-line2" />
                <div class="grid grid-cols-2 gap-3">
                    <x-input label="Town or city" name="f.city" />
                    <x-input label="Region" name="f.region" />
                </div>
                <x-input label="Postal code" name="f.postal_code" />
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" class="mt-1" wire:model="paper">
                    <span>{{ __('I want a paper receipt as well') }}</span></label>
                <button type="submit" class="btn w-full" wire:loading.attr="disabled">{{ __('Save my details') }}</button>
            </form>
        @else
            <dl class="mt-2 grid grid-cols-3 gap-x-3 gap-y-1.5 text-sm">
                <dt class="text-slate-600">{{ __('Email') }}</dt><dd class="col-span-2">{{ $profile->email ?: __('None') }}</dd>
                <dt class="text-slate-600">{{ __('Other phone') }}</dt><dd class="col-span-2">{{ $profile->phone_alt ?: __('None') }}</dd>
                <dt class="text-slate-600">{{ __('Address') }}</dt><dd class="col-span-2">{{ implode(', ', array_filter([$profile->address_line1, $profile->address_line2, $profile->city, $profile->region])) ?: __('None') }}</dd>
            </dl>
            <p class="mt-3 text-xs text-slate-500">{{ __('To change these, ask the church office.') }}</p>
        @endif
    </section>

    <section class="card" data-test="receipt-messages">
        <h2 class="h2">{{ __('My receipt messages') }}</h2>
        <p class="mt-1 text-sm text-slate-600">{{ __('When the church issues a receipt for my giving, tell me by:') }}</p>
        <form wire:submit="saveMessages" class="mt-3 space-y-3">
            @foreach ($receiptMessages as $choice)
                @if ($choice->available || $choice->enabled)
                    <label class="flex items-start gap-2 text-sm" wire:key="rm-{{ $choice->channel }}">
                        <input type="checkbox" class="mt-1" wire:model="receiptBy.{{ $choice->channel }}" @disabled(! $choice->address && ! $choice->enabled)>
                        <span>{{ Labels::of('CHANNEL', $choice->channel) }}
                            <span class="block text-xs text-slate-500">{{ $choice->address ?: ($choice->channel === 'email' ? __('The church has no email address for me yet.') : __('The church has no mobile number for me yet.')) }}</span>
                        </span>
                    </label>
                @endif
            @endforeach
            @if ($canSend)
                <button type="submit" class="btn w-full" wire:loading.attr="disabled">{{ __('Save my choice') }}</button>
            @endif
        </form>
    </section>

    <section class="card text-sm">
        <h2 class="h2">{{ __('Language') }}</h2>
        <div class="mt-2">@include('layouts.language')</div>
    </section>

    <section class="card text-sm" x-data="{ can: !! window.ghalaInstall, installed: window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true }"
             x-on:ghala-can-install.window="can = true" x-show="! installed" x-cloak>
        <h2 class="h2">{{ __('Put the app on this phone') }}</h2>
        <p class="mt-1 text-slate-600">{{ __('It opens from the home screen like any other app, without typing the address.') }}</p>
        <button type="button" class="btn mt-3 w-full" x-show="can" x-on:click="window.ghalaInstall.prompt(); window.ghalaInstall.userChoice.then(() => { can = false })">{{ __('Install the app') }}</button>
        <p class="mt-2 text-slate-600" x-show="! can">{{ __('Open the browser\'s menu and choose "Add to Home screen" (on an iPhone: the Share button, then "Add to Home Screen").') }}</p>
    </section>

    <section class="card">
        <h2 class="h2">{{ __('Change my password') }}</h2>
        <form wire:submit="changePassword" class="mt-3 space-y-3">
            <x-input label="Current password" name="current" type="password" autocomplete="current-password" />
            <x-input label="New password" name="password" type="password" autocomplete="new-password" hint="{{ __('At least :count characters.', ['count' => $minimum]) }}" />
            <x-input label="The password again" name="password_confirmation" type="password" autocomplete="new-password" />
            <button type="submit" class="btn-light w-full" wire:loading.attr="disabled">{{ __('Change my password') }}</button>
        </form>
    </section>

    <section class="card space-y-3 text-sm">
        @if ($severalChurches)
            <a class="btn-light w-full" href="{{ route('member.church') }}">{{ __('Change church') }}</a>
        @endif
        <form method="POST" action="{{ route('member.logout') }}">
            @csrf
            <button type="submit" class="btn-danger w-full">{{ __('Sign out') }}</button>
        </form>
    </section>
</div>
