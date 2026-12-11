@use('App\Support\Labels')
@use('Illuminate\Support\Carbon')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h1 class="h1">{{ __('Churches and subscriptions') }}</h1>
        <div class="flex gap-2">
            <a href="{{ route('platform.packages') }}" class="btn-light">{{ __('Service packages') }}</a>
            <button type="button" class="btn" wire:click="$toggle('adding')">{{ __('Add a church') }}</button>
        </div>
    </div>

    <x-notice :notice="$notice" />

    @if ($providerBalance)
        <div class="card mb-4 flex flex-wrap items-center justify-between gap-3 text-sm" data-test="provider-balance">
            <div>
                <h2 class="h2">{{ __('The platform\'s account with Eski SMS') }}</h2>
                @if ($providerBalance['error'])
                    <p class="error" role="alert">{{ __('The balance could not be read: :reason', ['reason' => $providerBalance['error']]) }}</p>
                @else
                    <p>{{ __('Balance left:') }} <strong>{{ $providerBalance['balance'] }}</strong>
                        @if ($providerBalance['expires']) · {{ __('expires :date', ['date' => $providerBalance['expires']]) }} @endif</p>
                @endif
                <p class="hint">{{ __('Every church\'s SMS go out from this one account. Only platform admins see it.') }}</p>
            </div>
            <button type="button" class="btn-light" wire:click="refreshProviderBalance">{{ __('Read it again') }}</button>
        </div>
    @endif

    @if ($senderRequests->isNotEmpty())
        <div class="card mb-4 border border-amber-200">
            <h2 class="h2 mb-2">{{ __('SMS sender IDs waiting for an answer') }}</h2>
            <ul class="space-y-1 text-sm">
                @foreach ($senderRequests as $request)
                    <li><a class="link" href="{{ route('platform.churches.show', $request->id) }}">{{ $request->name }}</a> {{ __('asks for') }} <strong>{{ $request->sender_id }}</strong>
                        <span class="text-slate-500">{{ Carbon::parse($request->requested_at)->diffForHumans() }}</span></li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($adding)
        <form wire:submit="create" class="card mb-4 space-y-4">
            <h2 class="h2">{{ __('Add a church') }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                <x-input label="Name" name="name" placeholder="{{ __('Mikocheni SDA') }}" wire:blur="$refresh" />
                <x-input label="Code" name="code" hint="A short name in small letters, such as mikocheni. It does not change later." />
                <x-input label="Kind" name="church_type" :options="Labels::CHURCH_TYPE" />
                <x-input label="Conference" name="conferenceId" :options="$conferences" empty="Not set" />
                <x-input label="Or a conference not yet listed" name="newConference" placeholder="{{ __('South-East Tanzania Conference') }}" />
                <x-input label="Language of receipts and messages" name="default_language" :options="Labels::LANGUAGE" />
                <x-input label="City or town" name="city" />
                <x-input label="Region" name="region" />
                <x-input label="Country" name="country_code" maxlength="2" hint="Two letters, such as TZ" />
                <x-input label="Currency" name="currency_code" maxlength="3" hint="Cannot change once the church has posted money" />
                <x-input label="Time zone" name="timezone" hint="Decides the church's own date" />
            </div>
            <div class="flex gap-2">
                <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Add the church') }}</button>
                <button type="button" class="btn-light" wire:click="$set('adding', false)">{{ __('Cancel') }}</button>
            </div>
        </form>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Church') }}</th><th>{{ __('Conference') }}</th><th>{{ __('Set up') }}</th><th>{{ __('Platform subscription') }}</th><th class="text-right">{{ __('SMS credit') }}</th></tr></thead>
            <tbody>
                @forelse ($churches as $church)
                    <tr wire:key="c-{{ $church->id }}" class="{{ $church->is_active ? '' : 'text-slate-400' }}">
                        <td><a class="link" href="{{ route('platform.churches.show', $church->id) }}">{{ $church->name }}</a>
                            <span class="text-slate-500">{{ $church->code }}</span>
                            @unless ($church->is_active) <span class="badge">{{ __('Closed') }}</span> @endunless</td>
                        <td>{{ $church->conference }}</td>
                        <td><span class="{{ $church->ready === 'true' ? 'badge-green' : 'badge-amber' }}">{{ $church->ready === 'true' ? __('Ready') : __('Not finished') }}</span></td>
                        <td>
                            @if ($church->platform)
                                <span class="{{ $church->platform->in_service ? 'badge-green' : 'badge-red' }}">{{ Labels::of('SUBSCRIPTION_STATUS', $church->platform->status) ?? $church->platform->status }}</span>
                                {{ $church->platform->plan }}
                                @if ($church->platform->ends_on) · {{ __('until :date', ['date' => Labels::day($church->platform->ends_on)]) }} @endif
                                @if ($church->platform->days_left !== null && $church->platform->days_left <= 14) <span class="badge-amber">{{ __(':count days left', ['count' => $church->platform->days_left]) }}</span> @endif
                            @else
                                <span class="badge-red">{{ __('None') }}</span>
                            @endif
                        </td>
                        <td class="text-right tabular-nums">{{ $church->has_sms ? number_format($church->sms_balance) : __('No SMS service') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No churches yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
