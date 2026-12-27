@use('App\Support\Labels')
<div>
    <div class="mb-4">
        {{-- on paper the statement says whose it is; the screen has the church's name in the top bar --}}
        <p class="hidden text-sm font-semibold print:block" data-test="print-church">{{ $churchName }}</p>
        <h1 class="h1">{{ __('Account statements') }}</h1>
        <p class="hint print:hidden">{{ __('Every movement of a drawer, safe, bank or mobile money account, oldest first, with what the account held after it.') }}</p>
    </div>

    @if (! $accounts)
        <div class="card"><p class="text-slate-600">{{ __('There is no money account you may see. A teller sees the drawer in their own name; the Administrator names it under Money accounts.') }}</p></div>
    @else
        <div class="card mb-4 flex flex-wrap items-end gap-3 print:hidden">
            <x-input label="Account" name="account" :options="$accounts" live />
            <x-input label="From date" name="from" type="date" live />
            <x-input label="To date" name="to" type="date" live />
            <button type="button" class="btn-light" onclick="window.print()">{{ __('Print') }}</button>
        </div>

        <div class="card overflow-x-auto print:border-0 print:p-0">
            <h2 class="h2">{{ $detail->name }} <span class="text-sm font-normal text-slate-500">{{ Labels::of('MONEY_ACCOUNT_KIND', $detail->kind) }}@if ($detail->institution_name), {{ $detail->institution_name }}@endif @if ($detail->account_number) {{ $detail->account_number }}@endif</span></h2>
            <p class="hint">{{ __(':from to :to', ['from' => Labels::date($from), 'to' => Labels::date($to)]) }}</p>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Date') }}</th><th>{{ __('What') }}</th><th>{{ __('Number') }}</th><th>{{ __('Details') }}</th><th>{{ __('Reference') }}</th>
                    <th class="text-right">{{ __('In') }} ({{ $currency }})</th><th class="text-right">{{ __('Out') }}</th><th class="text-right">{{ __('Balance') }}</th></tr></thead>
                <tbody>
                    <tr class="font-medium"><td colspan="7">{{ __('Held at the start') }}</td><td class="text-right tabular-nums" data-test="opening">{{ Labels::money($opening) }}</td></tr>
                    @forelse ($lines as $line)
                        <tr wire:key="l-{{ $line->entry_number }}">
                            <td class="whitespace-nowrap">{{ Labels::date($line->entry_date) }}</td>
                            <td>{{ Labels::statementWhat($line) }}</td>
                            <td class="whitespace-nowrap">
                                @if ($line->what === 'receipt' || $line->what === 'receipt_void')
                                    <a class="link" href="{{ route('receipts.show', $line->source_id) }}">{{ $line->document_number }}</a>
                                @else
                                    {{ $line->document_number ?: $line->entry_number }}
                                @endif
                            </td>
                            <td>@if ($line->other_account) {{ $line->money_in !== null ? __('From') : __('To') }} {{ $line->other_account }}@if ($line->detail). {{ $line->detail }}@endif @else {{ $line->detail }} @endif</td>
                            <td>{{ $line->reference }}</td>
                            <td class="text-right tabular-nums">{{ $line->money_in !== null ? Labels::money($line->money_in) : '' }}</td>
                            <td class="text-right tabular-nums">{{ $line->money_out !== null ? Labels::money($line->money_out) : '' }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($line->balance_after) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-slate-600">{{ __('Nothing moved in this period.') }}</td></tr>
                    @endforelse
                    <tr class="font-medium"><td colspan="5">{{ __('Held at the end') }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money(collect($lines)->sum('money_in')) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money(collect($lines)->sum('money_out')) }}</td>
                        <td class="text-right tabular-nums" data-test="closing">{{ Labels::money($closing) }}</td></tr>
                </tbody>
            </table>
        </div>
    @endif
</div>
