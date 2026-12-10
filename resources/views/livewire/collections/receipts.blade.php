@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Receipts') }}</h1>
            <p class="hint" data-test="totals">
                {{ trans_choice(':count receipt, :total in all, of which :cash in cash.|:count receipts, :total in all, of which :cash in cash.', $totals->receipts, ['count' => number_format($totals->receipts), 'total' => $currency.' '.Labels::money($totals->total), 'cash' => Labels::money($totals->cash)]) }}
                @if ($totals->voided) {{ __(':count voided, left out of the total.', ['count' => $totals->voided]) }} @endif
            </p>
        </div>
        @if ($canIssue)
            <a href="{{ route('receipts.create') }}" class="btn">{{ __('Issue a receipt') }}</a>
        @endif
    </div>

    @if ($waitingEverywhere > 0 && $status !== 'void_requested')
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="voids-waiting">
            {{ trans_choice(':count receipt is waiting for a second person to decide a void.|:count receipts are waiting for a second person to decide a void.', $waitingEverywhere) }}
            <button type="button" class="link" wire:click="waiting">{{ __('Show them') }}</button>
        </p>
    @endif

    <div class="card">
        <div class="grid gap-3 md:grid-cols-4 lg:grid-cols-7">
            <x-input label="Find" name="query" placeholder="{{ __('Number, giver or reference') }}" live class="md:col-span-2" />
            <x-input label="From date" name="from" type="date" live />
            <x-input label="To date" name="to" type="date" live />
            <x-input label="Or a Sabbath's report" name="sabbath" type="date" live />
            <x-input label="Status" name="status" :options="array_diff_key(Labels::RECEIPT_STATUS, ['draft' => 1])" empty="Any" live />
            <x-input label="Teller" name="teller" :options="$tellers" empty="Any" live />
        </div>

        <div class="mt-4 overflow-x-auto">
            <table class="tbl">
                <thead>
                    <tr><th>{{ __('Number') }}</th><th>{{ __('Date') }}</th><th>{{ __('Giver') }}</th><th>{{ __('For') }}</th><th>{{ __('Paid by') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Status') }}</th><th>{{ __('Teller') }}</th></tr>
                </thead>
                <tbody>
                    @forelse ($receipts as $receipt)
                        <tr wire:key="r-{{ $receipt->id }}" class="{{ $receipt->status === 'voided' ? 'text-slate-400' : '' }}">
                            <td><a class="link" href="{{ route('receipts.show', $receipt->id) }}">{{ $receipt->receipt_number }}</a></td>
                            <td class="whitespace-nowrap">{{ Labels::date($receipt->receipt_date) }}
                                <div class="text-xs text-slate-500">{{ __('Sabbath :date', ['date' => Labels::day($receipt->report_date, 'j M')]) }}</div></td>
                            <td>{{ Labels::giver($receipt) }}</td>
                            <td>{{ $receipt->lines }}</td>
                            <td>{{ Labels::of('PAYMENT_METHOD', $receipt->payment_method) }}
                                <div class="text-xs text-slate-500">{{ $receipt->payment_reference ?: $receipt->account_name }}</div></td>
                            <td class="text-right tabular-nums {{ $receipt->status === 'voided' ? 'line-through' : '' }}">{{ Labels::money($receipt->total_amount) }}</td>
                            <td><span class="{{ ['issued' => 'badge-green', 'void_requested' => 'badge-amber', 'voided' => 'badge-red'][$receipt->status] ?? 'badge' }}">{{ Labels::of('RECEIPT_STATUS', $receipt->status) }}</span></td>
                            <td>{{ $receipt->teller_name }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-slate-600">{{ __('No receipts for this choice.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $receipts->links() }}</div>
    </div>
</div>
