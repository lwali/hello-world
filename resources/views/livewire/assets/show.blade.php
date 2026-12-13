@use('App\Support\Labels')
@use('App\Livewire\Assets\Form')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-sm"><a class="link" href="{{ route('assets.index') }}">{{ __('Fixed assets') }}</a></p>
            <h1 class="h1">{{ $a->name }} @if ($a->quantity > 1) <span class="font-normal text-slate-500">× {{ number_format($a->quantity) }}</span> @endif</h1>
            <p class="mt-1 flex flex-wrap items-center gap-2 text-sm">
                <span class="{{ ['in_use' => 'badge-green', 'in_repair' => 'badge-amber', 'lost' => 'badge-red'][$a->status] ?? 'badge' }}" data-test="status">{{ Labels::of('ASSET_STATUS', $a->status) }}</span>
                <span>{{ __('Tag :tag', ['tag' => $a->tag_number]) }}</span>
                @if ($a->category_name) <span class="text-slate-500">{{ __($a->category_name) }}</span> @endif
            </p>
        </div>
        @if ($canManage)
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('assets.edit', $a->id) }}" class="btn" data-test="change">{{ __('Change details') }}</a>
                @if ($gone)
                    <button type="button" class="btn-light" wire:click="restore"
                            wire:confirm="{{ __('Put this asset back in the register as in use? Do this only when it was recorded as gone by mistake, or it was found.') }}">{{ __('Put back in the register') }}</button>
                @else
                    <button type="button" class="btn-light" wire:click="openPanel('check')" data-test="check">{{ __('Record a check') }}</button>
                    @if ($a->status === 'in_repair')
                        <button type="button" class="btn-light" wire:click="backInUse">{{ __('Back in use') }}</button>
                    @else
                        <button type="button" class="btn-light" wire:click="openPanel('repair')">{{ __('Send for repair') }}</button>
                    @endif
                    <button type="button" class="btn-light" wire:click="openPanel('lost')">{{ __('Record as lost') }}</button>
                    <button type="button" class="btn-light" wire:click="openPanel('dispose')" data-test="dispose">{{ __('Dispose of') }}</button>
                @endif
                @if ($canDelete)
                    <button type="button" class="btn-danger" wire:click="remove"
                            wire:confirm="{{ __('Delete this asset? This is for an asset entered by mistake, and only on the day it was entered.') }}">{{ __('Delete') }}</button>
                @endif
            </div>
        @endif
    </div>

    <x-notice :notice="$notice" />

    @if ($panel === 'check')
        <form wire:submit="saveCheck" class="card mb-4 space-y-3">
            <h2 class="h2">{{ __('Record a check') }}</h2>
            <p class="hint">{{ __('Someone went and looked. A check is kept as it was recorded and is not changed afterwards.') }}</p>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <x-input label="Date of the check" name="day" type="date" />
                <div>
                    <span class="label">{{ __('Was it there?') }}</span>
                    <label class="mr-4 inline-flex items-center gap-2 text-sm"><input type="radio" wire:model.live="found" value="1"> {{ __('Was found') }}</label>
                    <label class="inline-flex items-center gap-2 text-sm"><input type="radio" wire:model.live="found" value="0"> {{ __('Not found') }}</label>
                </div>
                @if ($found === '1')
                    <x-input label="Condition" name="condition" :options="Labels::ASSET_CONDITION" />
                    <x-input label="Place" name="place" hint="Where it was found" />
                @endif
            </div>
            <x-input label="Note" name="note" />
            <div class="flex gap-3">
                <button type="submit" class="btn">{{ __('Save the check') }}</button>
                <button type="button" class="btn-light" wire:click="openPanel('check')">{{ __('Not now') }}</button>
            </div>
        </form>
    @elseif ($panel === 'repair')
        <form wire:submit="saveRepair" class="card mb-4 space-y-3">
            <h2 class="h2">{{ __('In repair') }}</h2>
            <x-input label="Note" name="note" hint="What is wrong and who has it" />
            <div class="flex gap-3">
                <button type="submit" class="btn">{{ __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="openPanel('repair')">{{ __('Not now') }}</button>
            </div>
        </form>
    @elseif ($panel === 'lost')
        <form wire:submit="saveLost" class="card mb-4 space-y-3">
            <h2 class="h2">{{ __('Record as lost') }}</h2>
            <p class="hint">{{ __('Lost, stolen or destroyed. The asset leaves the count from that day and stays in the register with its history.') }}</p>
            <div class="grid gap-3 sm:grid-cols-3">
                <x-input label="Date it was lost" name="day" type="date" />
                <x-input label="What happened" name="note" class="sm:col-span-2" />
            </div>
            <div class="flex gap-3">
                <button type="submit" class="btn">{{ __('Record as lost') }}</button>
                <button type="button" class="btn-light" wire:click="openPanel('lost')">{{ __('Not now') }}</button>
            </div>
        </form>
    @elseif ($panel === 'dispose')
        <form wire:submit="saveDisposal" class="card mb-4 space-y-3">
            <h2 class="h2">{{ __('Dispose of') }}</h2>
            <p class="hint">{{ __('Sold, given away or scrapped. Nothing is posted to the ledger here: money from a sale is received at the desk like any other income.') }}</p>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <x-input label="Date" name="day" type="date" />
                <x-input label="How" name="method" :options="Labels::ASSET_DISPOSAL" live />
                @if ($method === 'sold')
                    <x-input label="{{ __('Sold for').' ('.$currency.')' }}" name="soldFor" type="number" min="0" step="0.01" />
                @endif
                <x-input label="Note" name="note" hint="Who it went to, and who agreed" />
            </div>
            <div class="flex gap-3">
                <button type="submit" class="btn">{{ __('Record the disposal') }}</button>
                <button type="button" class="btn-light" wire:click="openPanel('dispose')">{{ __('Not now') }}</button>
            </div>
        </form>
    @endif

    <div class="mb-4 grid gap-4 lg:grid-cols-3">
        <div class="card lg:col-span-2">
            <h2 class="h2">{{ __('Details') }}</h2>
            <dl class="mt-2 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                @foreach ([
                    'Model' => $a->model, 'Serial number' => $a->serial_number,
                    'Place' => $a->location, 'Department using it' => $a->group_name ?? __('The whole church'),
                    'Person who looks after it' => $a->custodian_name,
                    'Condition' => Labels::of('ASSET_CONDITION', $a->condition),
                    'Last checked' => $a->last_checked_on ? Labels::day($a->last_checked_on) : __('Never checked'),
                    'How it came' => Labels::of('ASSET_ACQUIRED', $a->acquired_how),
                    'Date acquired' => Labels::day($a->acquired_date),
                    'Supplier or giver' => $a->supplier,
                    'Fund that paid' => $a->fund_name ? Labels::local($a->fund_name, $a->fund_name_local) : null,
                    'Payment voucher' => $a->voucher_number,
                    'Warranty ends' => Labels::day($a->warranty_expires),
                ] as $label => $value)
                    @if ($value !== null && $value !== '')
                        <div><dt class="text-xs text-slate-500">{{ __($label) }}</dt><dd>{{ $value }}</dd></div>
                    @endif
                @endforeach
            </dl>
            @if ($a->description) <p class="mt-3 whitespace-pre-line text-sm">{{ $a->description }}</p> @endif
            @if ($a->status_note && $a->status !== 'in_use')
                <p class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="status-note">{{ $a->status_note }}</p>
            @endif
        </div>

        <div class="card text-sm">
            <h2 class="h2">{{ __('Value') }} ({{ $currency }})</h2>
            <dl class="mt-2 space-y-2">
                <div class="flex justify-between gap-3"><dt>{{ __('Cost') }}</dt><dd class="tabular-nums" data-test="cost">{{ $a->cost === null ? __('Not recorded') : Labels::money($a->cost) }}</dd></div>
                <div class="flex justify-between gap-3"><dt>{{ __('Useful life') }}</dt><dd>{{ Form::life($a->life_months) }}</dd></div>
                @if ($a->cost !== null)
                    @if ($gone)
                        <div class="flex justify-between gap-3"><dt>{{ $a->status === 'lost' ? __('Lost on') : __('Disposed of on') }}</dt><dd>{{ Labels::day($a->disposed_date) }}</dd></div>
                        @if ($a->disposal_method) <div class="flex justify-between gap-3"><dt>{{ __('How') }}</dt><dd>{{ Labels::of('ASSET_DISPOSAL', $a->disposal_method) }}</dd></div> @endif
                        @if ($a->disposal_value !== null) <div class="flex justify-between gap-3"><dt>{{ __('Sold for') }}</dt><dd class="tabular-nums">{{ Labels::money($a->disposal_value) }}</dd></div> @endif
                    @else
                        @if ($a->months_used !== null && $a->life_months) <div class="flex justify-between gap-3"><dt>{{ __('Months in use') }}</dt><dd class="tabular-nums">{{ number_format($a->months_used) }}</dd></div> @endif
                        <div class="flex justify-between gap-3"><dt>{{ __('Written down so far') }}</dt><dd class="tabular-nums">{{ Labels::money($a->depreciation) }}</dd></div>
                        <div class="flex justify-between gap-3 border-t border-slate-200 pt-2 font-semibold"><dt>{{ __('Book value today') }}</dt><dd class="tabular-nums" data-test="book">{{ Labels::money($a->book_value) }}</dd></div>
                    @endif
                @endif
            </dl>
            <p class="mt-3 text-xs text-slate-500">{{ __('Book value is the cost written down in equal monthly parts over the useful life. It is a figure of the register only and is in no report of the treasury.') }}</p>
        </div>
    </div>

    <div class="card overflow-x-auto">
        <h2 class="h2">{{ __('Checks') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Was it there?') }}</th><th>{{ __('Condition') }}</th><th>{{ __('Place') }}</th><th>{{ __('Note') }}</th><th>{{ __('Checked by') }}</th></tr></thead>
            <tbody>
                @forelse ($checks as $check)
                    <tr wire:key="k-{{ $check->id }}">
                        <td class="whitespace-nowrap">{{ Labels::day($check->checked_on) }}</td>
                        <td>@if ($check->found) <span class="badge-green">{{ __('Was found') }}</span> @else <span class="badge-red">{{ __('Not found') }}</span> @endif</td>
                        <td>{{ Labels::of('ASSET_CONDITION', $check->condition) }}</td>
                        <td>{{ $check->location }}</td>
                        <td>{{ $check->notes }}</td>
                        <td>{{ $check->checked_by_name }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-slate-600">{{ __('No check has been recorded for this asset.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
