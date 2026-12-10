@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Fund balances') }}</h1>
        <p class="hint">{{ __('What each fund holds now, by the ledger. A fund never goes below zero: a payment that would take it there is refused.') }}</p>
    </div>

    <div class="card mb-4 overflow-x-auto print:hidden">
        <table class="tbl">
            <thead><tr><th>{{ __('Fund') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Department') }}</th><th class="text-right">{{ __('Holds') }} ({{ $currency }})</th><th></th></tr></thead>
            <tbody>
                @foreach ($funds as $row)
                    <tr wire:key="f-{{ $row->id }}" @class(['text-slate-400' => ! $row->is_active, 'bg-teal-50' => $row->id === $fund])>
                        <td>{{ Labels::local($row->name, $row->name_local) }}</td>
                        <td>{{ Labels::of('FUND_CLASS', $row->fund_class) }}</td>
                        <td>{{ $row->department }}</td>
                        <td class="text-right tabular-nums" data-test="fund-{{ $row->code }}">{{ Labels::money($row->balance) }}</td>
                        <td class="text-right"><button type="button" class="link" wire:click="$set('fund', '{{ $row->id }}')">{{ __('Statement') }}</button></td>
                    </tr>
                @endforeach
                <tr class="font-medium"><td colspan="3">{{ __('The church\'s own funds') }}</td><td class="text-right tabular-nums">{{ Labels::money($funds->where('fund_class', '<>', 'conference')->sum('balance')) }}</td><td></td></tr>
                <tr class="font-medium"><td colspan="3">{{ __('Held for the conference') }}</td><td class="text-right tabular-nums">{{ Labels::money($funds->where('fund_class', 'conference')->sum('balance')) }}</td><td></td></tr>
            </tbody>
        </table>
    </div>

    @if ($detail)
        <div class="card mb-4 flex flex-wrap items-end gap-3 print:hidden">
            <x-input label="From date" name="from" type="date" live />
            <x-input label="To date" name="to" type="date" live />
            <button type="button" class="btn-light" onclick="window.print()">{{ __('Print') }}</button>
        </div>

        <div class="card overflow-x-auto">
            <h2 class="h2">{{ Labels::local($detail->name, $detail->name_local) }} <span class="text-sm font-normal text-slate-500">{{ Labels::of('FUND_CLASS', $detail->fund_class) }}</span></h2>
            <p class="hint">{{ __(':from to :to', ['from' => Labels::date($from), 'to' => Labels::date($to)]) }}</p>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Date') }}</th><th>{{ __('What') }}</th><th>{{ __('Number') }}</th><th>{{ __('Details') }}</th>
                    <th class="text-right">{{ __('In') }} ({{ $currency }})</th><th class="text-right">{{ __('Out') }}</th><th class="text-right">{{ __('Balance') }}</th></tr></thead>
                <tbody>
                    <tr class="font-medium"><td colspan="6">{{ __('Held at the start') }}</td><td class="text-right tabular-nums">{{ Labels::money($opening) }}</td></tr>
                    @forelse ($lines as $line)
                        <tr wire:key="l-{{ $line->entry_number }}">
                            <td class="whitespace-nowrap">{{ Labels::date($line->entry_date) }}</td>
                            <td>{{ Labels::of('STATEMENT_SOURCE', $line->source_type) ?? $line->source_type }}</td>
                            <td class="whitespace-nowrap">
                                @if (in_array($line->source_type, ['receipt', 'receipt_void'], true))
                                    <a class="link" href="{{ route('receipts.show', $line->source_id) }}">{{ $line->document_number }}</a>
                                @elseif (in_array($line->source_type, ['payment', 'payment_void'], true))
                                    <a class="link" href="{{ route('payments.show', $line->source_id) }}">{{ $line->document_number }}</a>
                                @else
                                    {{ $line->document_number ?: $line->entry_number }}
                                @endif
                            </td>
                            <td>{{ $line->description }}</td>
                            <td class="text-right tabular-nums">{{ $line->money_in !== null ? Labels::money($line->money_in) : '' }}</td>
                            <td class="text-right tabular-nums">{{ $line->money_out !== null ? Labels::money($line->money_out) : '' }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($line->balance_after) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-slate-600">{{ __('Nothing moved in this period.') }}</td></tr>
                    @endforelse
                    <tr class="font-medium"><td colspan="4">{{ __('Held at the end') }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($lines->sum('money_in')) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($lines->sum('money_out')) }}</td>
                        <td class="text-right tabular-nums" data-test="closing">{{ Labels::money($lines->isNotEmpty() ? $lines->last()->balance_after : $opening) }}</td></tr>
                </tbody>
            </table>
        </div>
    @endif
</div>
