<div>
    <p class="text-sm"><a class="link" href="{{ route('platform.churches') }}">{{ __('Churches and subscriptions') }}</a></p>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h1 class="h1">{{ __('Service packages') }}</h1>
        <button type="button" class="btn" wire:click="edit">{{ __('Add a package') }}</button>
    </div>
    <x-notice :notice="$notice" />

    @if ($editing)
        <form wire:submit="save" class="card mb-4 space-y-4">
            <h2 class="h2">{{ __('Package') }}</h2>
            <div class="grid gap-4 md:grid-cols-4">
                <x-input label="Service" name="service_code" :options="$services->pluck('name', 'code')->all()" />
                <x-input label="Code" name="code" hint="Saving an existing code changes that package" />
                <x-input label="Name" name="name" class="md:col-span-2" />
                <x-input label="Billed" name="billing_period" :options="$periods" />
                <x-input label="Price" name="price" type="number" step="0.01" min="0" />
                <x-input label="Currency" name="currency_code" maxlength="3" />
                <x-input label="Length in days" name="duration_days" type="number" min="1" hint="Sets the end date; empty means no end" />
                <x-input label="SMS included" name="included_units" type="number" min="1" hint="Empty if not counted" />
                <label class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" wire:model="is_default"> {{ __('Given to every new church') }}</label>
                <label class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" wire:model="is_active"> {{ __('On offer') }}</label>
            </div>
            <div class="flex gap-2">
                <button type="submit" class="btn">{{ __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="$set('editing', false)">{{ __('Cancel') }}</button>
            </div>
        </form>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            @foreach ($services as $service)
                <section class="card" wire:key="svc-{{ $service->code }}">
                    <h2 class="h2">{{ $service->name }}</h2>
                    <p class="hint mb-2">{{ $service->description }}</p>
                    <table class="tbl">
                        <thead><tr><th>{{ __('Package') }}</th><th>{{ __('Billed') }}</th><th class="text-right">{{ __('Price') }}</th><th>{{ __('Length') }}</th><th>{{ __('Churches on it') }}</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($plans->get($service->code, []) as $plan)
                                <tr wire:key="pl-{{ $plan->id }}" class="{{ $plan->is_active ? '' : 'text-slate-400' }}">
                                    <td>{{ $plan->name }} <span class="text-slate-500">{{ $plan->code }}</span>
                                        @if ($plan->is_default) <span class="badge-green">{{ __('For new churches') }}</span> @endif
                                        @unless ($plan->is_active) <span class="badge">{{ __('Not on offer') }}</span> @endunless</td>
                                    <td>{{ $periods[$plan->billing_period] }}</td>
                                    <td class="text-right tabular-nums">{{ $plan->price > 0 ? trim($plan->currency_code).' '.number_format((float) $plan->price) : __('Free') }}</td>
                                    <td>{{ $plan->duration_days ? __(':count days', ['count' => $plan->duration_days]) : __('No end') }}</td>
                                    <td>{{ $plan->churches }}</td>
                                    <td class="text-right"><button type="button" class="link" wire:click="edit('{{ $plan->id }}')">{{ __('Change') }}</button></td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-slate-600">{{ __('No packages.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </section>
            @endforeach
        </div>

        <form wire:submit="saveSettings" class="card space-y-3 self-start">
            <h2 class="h2">{{ __('Platform settings') }}</h2>
            <x-input label="SMS sender ID for churches without their own" name="defaultSenderId" maxlength="11" />
            <x-input label="Days a church may finish open work after its subscription ends" name="graceDays" type="number" min="0" max="60"
                     hint="After that the church can only read its records" />
            <button type="submit" class="btn">{{ __('Save') }}</button>
        </form>
    </div>
</div>
