@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Teller Sabbath close') }}</h1>
            <p class="hint">{{ $own ? __('Your close for Sabbath :date.', ['date' => Labels::date($position->sabbath)]) : __(':name\'s close for Sabbath :date.', ['name' => $tellerName, 'date' => Labels::date($position->sabbath)]) }}
                {{ __('One close a week: the week ends on the Sabbath at midnight. The Treasurer or the Assistant Treasurer approves it, and the receipt messages go out then.') }}</p>
        </div>
        <div class="flex items-end gap-3">
            @if ($supervises && $tellers)
                <x-input label="Teller" name="teller" :options="$tellers" empty="Myself" live />
            @endif
        </div>
    </div>

    <x-notice :notice="$notice" />

    @if ($position->state === 'pending_approval')
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="close-state">
            {{ __('The close for Sabbath :date waits for approval by the Treasurer or the Assistant Treasurer. Nothing is recorded until it is approved.', ['date' => Labels::date($position->sabbath)]) }}</p>
    @elseif ($blocked)
        <p class="mb-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-800" data-test="close-state">{{ $blocked }}</p>
    @endif
    @if ($position->state !== 'pending_approval' && $closures->isNotEmpty() && $closures->first()->status === 'rejected')
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="sent-back">
            {{ __('The close for Sabbath :date was sent back by :name: :reason', ['date' => Labels::date($closures->first()->business_date), 'name' => $closures->first()->decided_by_name, 'reason' => $closures->first()->decision_note]) }}</p>
    @endif

    {{-- 1. the closing position --}}
    <div class="grid gap-4 md:grid-cols-4" data-test="position">
        <div class="card"><p class="text-sm text-slate-500">{{ __('Receipts in this close') }}</p><p class="text-2xl font-semibold tabular-nums">{{ $position->receipts_count }}</p>
            <p class="text-xs text-slate-500">{{ __('every receipt not in an approved close') }}</p></div>
        <div class="card"><p class="text-sm text-slate-500">{{ __('Collected') }} ({{ $currency }})</p><p class="text-2xl font-semibold tabular-nums">{{ Labels::money($position->collected) }}</p>
            <p class="text-xs text-slate-500">{{ __(':cash cash, :other not cash', ['cash' => Labels::money($position->cash_collected), 'other' => Labels::money($position->non_cash_collected)]) }}</p></div>
        <div class="card"><p class="text-sm text-slate-500">{{ __('Cash the drawer should hold') }}</p><p class="text-2xl font-semibold tabular-nums" data-test="expected">{{ Labels::money($expected) }}</p>
            <p class="text-xs text-slate-500">{{ $drawers ? implode(', ', array_map(fn ($d) => $d->name, $drawers)) : __('No cash drawer in this teller\'s name') }}</p></div>
        <div class="card"><p class="text-sm text-slate-500">{{ __('Messages held') }}</p><p class="text-2xl font-semibold tabular-nums">{{ $held }}</p>
            <p class="text-xs text-slate-500">@if ($position->void_requested_count) {{ trans_choice(':count receipt waits for a void decision; its message stays held|:count receipts wait for a void decision; their messages stay held', $position->void_requested_count) }} @else {{ __('sent when the close is approved') }} @endif</p></div>
    </div>

    @if ($byMethod->isNotEmpty())
        <div class="card mt-4 overflow-x-auto">
            <h2 class="h2">{{ __('What was collected') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Received into') }}</th><th>{{ __('Paid by') }}</th><th class="text-right">{{ __('Receipts') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($byMethod as $row)
                        <tr><td>{{ $row->money_account_name }}</td><td>{{ Labels::of('PAYMENT_METHOD', $row->payment_method) }}</td>
                            <td class="text-right tabular-nums">{{ $row->receipts_count }}</td><td class="text-right tabular-nums">{{ Labels::money($row->collected) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="mt-2 text-sm"><a class="link" href="{{ route('receipts.index', ['from' => $byMethod->min('first_date'), 'to' => $byMethod->max('last_date'), 'teller' => $own ? auth()->id() : $teller]) }}">{{ __('See these receipts') }}</a>
                @if ($own && auth()->user()->can('receipts.create'))
                    · <a class="link" href="{{ route('reports.show', ['report' => 'my-collection', 'from' => $byMethod->min('first_date'), 'to' => $byMethod->max('last_date')]) }}" data-test="my-collection">{{ __('My daily collection') }}</a>
                @endif
            </p>
        </div>
    @endif

    <div class="mt-4 grid gap-4 lg:grid-cols-2">
        {{-- 2. hand the cash to the safe --}}
        <div class="card space-y-3">
            <h2 class="h2">{{ __('Hand the cash to the safe') }}</h2>
            @foreach ($handovers as $handover)
                <p class="text-sm" wire:key="h-{{ $handover->id }}">
                    {{ __(':amount to :account:', ['amount' => $currency.' '.Labels::money($handover->amount), 'account' => $handover->to_name]) }}
                    <span class="{{ $handover->status === 'posted' ? 'badge-green' : ($handover->status === 'pending_approval' ? 'badge-amber' : 'badge') }}">{{ Labels::of('TRANSFER_STATUS', $handover->status) }}</span>
                    @if ($handover->status === 'posted') <span class="text-slate-500">{{ __('received by :name (:number)', ['name' => $handover->approved_by_name, 'number' => $handover->transfer_number]) }}</span> @endif
                    @if ($handover->status === 'pending_approval' && $handover->requested_by === auth()->id())
                        <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="withdrawHandover('{{ $handover->id }}')">{{ __('withdraw') }}</button>
                    @endif
                </p>
            @endforeach
            @if ($own && $drawers && $expected > 0)
                <form wire:submit="handOver" class="flex flex-wrap items-end gap-3">
                    @if (count($drawers) > 1)
                        <x-input label="From" name="handFrom" :options="collect($drawers)->pluck('name', 'id')->all()" />
                    @endif
                    <x-input label="To" name="handTo" :options="$safes" empty="Choose the safe" />
                    <x-input label="{{ __('Amount') }} ({{ $currency }})" name="handAmount" inputmode="decimal" placeholder="{{ __('All of it') }}" />
                    <button type="submit" class="btn-light">{{ __('Ask for the hand-over') }}</button>
                </form>
                <p class="hint">{{ __('The cash stays in your drawer\'s figures until the person who receives it approves the hand-over.') }}</p>
            @elseif (! $own)
                <p class="hint">{{ __('Only the teller asks for a hand-over from their own drawer. Hand-overs waiting are approved under Tellers and approvals.') }}</p>
            @elseif ($handovers->isEmpty())
                <p class="hint">{{ __('There is no cash in your drawer to hand over.') }}</p>
            @endif
        </div>

        {{-- 3. count and start the close --}}
        @if ($position->state === 'pending_approval')
            <div class="card space-y-2">
                <h2 class="h2">{{ __('Count the drawer and start the Sabbath close') }}</h2>
                <p class="text-sm text-slate-700">{{ __('The close is started. It is approved or sent back under Tellers and approvals.') }}</p>
            </div>
        @elseif ($position->opens_on)
            <div class="card space-y-2" data-test="opens-on">
                <h2 class="h2">{{ __('Count the drawer and start the Sabbath close') }}</h2>
                <p class="text-sm text-slate-700">{{ __('This week\'s Sabbath is closed already. These receipts are for Sabbath :sabbath, and that close can be started from :date.', ['sabbath' => Labels::date($position->sabbath), 'date' => Labels::date($position->opens_on)]) }}</p>
            </div>
        @elseif ($position->receipts_count === 0)
            <div class="card space-y-2">
                <h2 class="h2">{{ __('Count the drawer and start the Sabbath close') }}</h2>
                <p class="text-sm text-slate-700">{{ __('There are no receipts to close.') }}</p>
            </div>
        @else
            <form wire:submit="close" class="card space-y-3" wire:confirm="{{ __('Start the close for Sabbath :date? Nothing more is recorded until it is approved, and what is recorded after that goes to the following Sabbath.', ['date' => Labels::date($position->sabbath)]) }}">
                <h2 class="h2">{{ __('Count the drawer and start the Sabbath close') }}</h2>
                <div class="grid gap-3 md:grid-cols-2">
                    <x-input label="{{ __('Cash counted in the drawer now') }} ({{ $currency }})" name="counted" inputmode="decimal"
                             hint="{{ __('The drawer should hold :amount', ['amount' => Labels::money($expected)]) }}" />
                    <x-input label="If it differs, why" name="differenceNote" />
                    <x-input label="Note (optional)" name="notes" class="md:col-span-2" />
                </div>
                <button type="submit" class="btn">{{ __('Start the Sabbath close') }}</button>
            </form>
        @endif
    </div>

    <div class="card mt-4 overflow-x-auto">
        <h2 class="h2">{{ __('Sabbath closes') }}</h2>
        @if ($printUrl)
            <p class="mt-2"><a class="btn" href="{{ $printUrl }}" target="_blank" rel="noopener">{{ __('Open the paper receipts to print') }}</a></p>
        @endif
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Sabbath') }}</th><th class="text-right">{{ __('Receipts') }}</th><th class="text-right">{{ __('Total') }} ({{ $currency }})</th><th class="text-right">{{ __('Cash expected') }}</th><th class="text-right">{{ __('Cash counted') }}</th><th class="text-right">{{ __('Difference') }}</th><th class="text-right">{{ __('Messages sent') }}</th><th>{{ __('Started') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($closures as $closure)
                    <tr wire:key="cl-{{ $closure->id }}">
                        <td class="whitespace-nowrap">{{ Labels::date($closure->business_date) }}</td>
                        <td class="text-right tabular-nums">{{ $closure->receipts_count }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($closure->receipts_total) }}</td>
                        <td class="text-right tabular-nums">{{ $closure->expected_cash === null ? '' : Labels::money($closure->expected_cash) }}</td>
                        <td class="text-right tabular-nums">{{ $closure->counted_cash === null ? '' : Labels::money($closure->counted_cash) }}</td>
                        <td class="text-right tabular-nums {{ (float) $closure->cash_difference != 0 ? 'font-semibold text-red-700' : '' }}">{{ $closure->cash_difference === null ? '' : Labels::money($closure->cash_difference) }}
                            @if ($closure->difference_note) <div class="text-xs font-normal text-slate-500">{{ $closure->difference_note }}</div> @endif</td>
                        <td class="text-right tabular-nums">{{ $closure->notifications_released }}</td>
                        <td>{{ Labels::time($closure->closed_at, $tz) }} <span class="text-slate-500">{{ $closure->closed_by_name }}@if ($closure->times_closed > 1), {{ __(':count times', ['count' => $closure->times_closed]) }} @endif</span></td>
                        <td><span class="{{ $closure->status === 'approved' ? 'badge-green' : ($closure->status === 'pending_approval' ? 'badge-amber' : 'badge') }}">{{ Labels::of('CLOSE_STATUS', $closure->status) }}</span>
                            @if ($closure->decided_by_name) <div class="text-xs text-slate-500">{{ $closure->decided_by_name }}@if ($closure->decision_note): {{ $closure->decision_note }} @endif</div> @endif</td>
                        <td class="text-right">@if ($canPrint && $closure->receipts_count > 0 && $closure->status === 'approved') <button type="button" class="link" wire:click="printDay('{{ $closure->id }}')">{{ __('Print the paper receipts') }}</button> @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="text-slate-600">{{ __('No Sabbath has been closed yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
