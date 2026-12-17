@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Teller day close') }}</h1>
            <p class="hint">{{ $own ? __('Your day of :date.', ['date' => Labels::date($date)]) : __(':name\'s day of :date.', ['name' => $tellerName, 'date' => Labels::date($date)]) }} {{ __('Closing the day sends the receipt messages to givers and to parents of children who gave.') }}</p>
        </div>
        <div class="flex items-end gap-3">
            <x-input label="Day" name="date" type="date" max="{{ $today }}" live />
            @if ($supervises && $tellers)
                <x-input label="Teller" name="teller" :options="$tellers" empty="Myself" live />
            @endif
        </div>
    </div>

    <x-notice :notice="$notice" />

    @foreach ($openDays->where('business_date', '<>', $date) as $open)
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
            {{ trans_choice('The day of :date is not closed yet (:count receipt).|The day of :date is not closed yet (:count receipts).', $open->receipts_not_closed, ['date' => Labels::date($open->business_date)]) }}
            <button type="button" class="link" wire:click="$set('date', '{{ $open->business_date }}')">{{ __('Go to that day') }}</button>
        </p>
    @endforeach

    {{-- 1. the closing position --}}
    <div class="grid gap-4 md:grid-cols-4" data-test="position">
        <div class="card"><p class="text-sm text-slate-500">{{ __('Receipts today') }}</p><p class="text-2xl font-semibold tabular-nums">{{ $position->receipts_count }}</p>
            <p class="text-xs text-slate-500">{{ __(':count since the last close', ['count' => $position->since_last_close_count]) }}</p></div>
        <div class="card"><p class="text-sm text-slate-500">{{ __('Collected') }} ({{ $currency }})</p><p class="text-2xl font-semibold tabular-nums">{{ Labels::money($position->collected) }}</p>
            <p class="text-xs text-slate-500">{{ __(':cash cash, :other not cash', ['cash' => Labels::money($position->cash_collected), 'other' => Labels::money($position->non_cash_collected)]) }}</p></div>
        <div class="card"><p class="text-sm text-slate-500">{{ __('Cash the drawer should hold') }}</p><p class="text-2xl font-semibold tabular-nums" data-test="expected">{{ Labels::money($expected) }}</p>
            <p class="text-xs text-slate-500">{{ $drawers ? implode(', ', array_map(fn ($d) => $d->name, $drawers)) : __('No cash drawer in this teller\'s name') }}</p></div>
        <div class="card"><p class="text-sm text-slate-500">{{ __('Messages held') }}</p><p class="text-2xl font-semibold tabular-nums">{{ $held }}</p>
            <p class="text-xs text-slate-500">@if ($position->void_requested_count) {{ trans_choice(':count receipt waits for a void decision; its message stays held|:count receipts wait for a void decision; their messages stay held', $position->void_requested_count) }} @else {{ __('sent when the day is closed') }} @endif</p></div>
    </div>

    @if ($byMethod->isNotEmpty())
        <div class="card mt-4 overflow-x-auto">
            <h2 class="h2">{{ __('What was collected') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Received into') }}</th><th>{{ __('Paid by') }}</th><th class="text-right">{{ __('Receipts') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th class="text-right">{{ __('Voided') }}</th></tr></thead>
                <tbody>
                    @foreach ($byMethod as $row)
                        <tr><td>{{ $row->money_account_name }}</td><td>{{ Labels::of('PAYMENT_METHOD', $row->payment_method) }}</td>
                            <td class="text-right tabular-nums">{{ $row->receipts_count }}</td><td class="text-right tabular-nums">{{ Labels::money($row->collected) }}</td>
                            <td class="text-right tabular-nums">{{ $row->voided_count ? $row->voided_count.' ('.Labels::money($row->voided_total).')' : '' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="mt-2 text-sm"><a class="link" href="{{ route('receipts.index', ['from' => $date, 'to' => $date, 'teller' => $own ? auth()->id() : $teller]) }}">{{ __('See the day\'s receipts') }}</a>
                @if ($own && auth()->user()->can('receipts.create'))
                    · <a class="link" href="{{ route('reports.show', ['report' => 'my-collection', 'from' => $date, 'to' => $date]) }}" data-test="my-collection">{{ __('My daily collection') }}</a>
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

        {{-- 3. count and close --}}
        <form wire:submit="close" class="card space-y-3" wire:confirm="{{ __('Close the day of :date and send the held messages?', ['date' => Labels::date($date)]) }}">
            <h2 class="h2">{{ __('Count the drawer and close the day') }}</h2>
            @if ($position->last_closed_at)
                <p class="text-sm text-slate-700">{{ trans_choice('Closed once, last at :time.|Closed :count times, last at :time.', $position->times_closed, ['time' => Labels::time($position->last_closed_at, $tz, 'H:i')]) }}
                    {{ __('Close again to send the messages of receipts issued since.') }}</p>
            @endif
            <div class="grid gap-3 md:grid-cols-2">
                <x-input label="{{ __('Cash counted in the drawer now') }} ({{ $currency }})" name="counted" inputmode="decimal"
                         hint="{{ __('The drawer should hold :amount', ['amount' => Labels::money($expected)]) }}" />
                <x-input label="If it differs, why" name="differenceNote" />
                <x-input label="Note (optional)" name="notes" class="md:col-span-2" />
            </div>
            <button type="submit" class="btn">{{ __('Close the day') }}</button>
        </form>
    </div>

    <div class="card mt-4 overflow-x-auto">
        <h2 class="h2">{{ __('Days closed') }}</h2>
        @if ($printUrl)
            <p class="mt-2"><a class="btn" href="{{ $printUrl }}" target="_blank" rel="noopener">{{ __('Open the paper receipts to print') }}</a></p>
        @endif
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Day') }}</th><th class="text-right">{{ __('Receipts') }}</th><th class="text-right">{{ __('Total') }} ({{ $currency }})</th><th class="text-right">{{ __('Cash expected') }}</th><th class="text-right">{{ __('Cash counted') }}</th><th class="text-right">{{ __('Difference') }}</th><th class="text-right">{{ __('Messages sent') }}</th><th>{{ __('Closed') }}</th><th></th></tr></thead>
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
                        <td class="text-right">@if ($canPrint && $closure->receipts_count > 0) <button type="button" class="link" wire:click="printDay('{{ $closure->id }}')">{{ __('Print the paper receipts') }}</button> @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-slate-600">{{ __('No day has been closed yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
