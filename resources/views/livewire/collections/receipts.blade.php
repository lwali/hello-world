@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">Receipts</h1>
            <p class="hint" data-test="totals">
                {{ number_format($totals->receipts) }} {{ $totals->receipts == 1 ? 'receipt' : 'receipts' }},
                {{ $currency }} {{ Labels::money($totals->total) }} in all, of which {{ Labels::money($totals->cash) }} in cash.
                @if ($totals->voided) {{ $totals->voided }} voided, left out of the total. @endif
            </p>
        </div>
        @if ($canIssue)
            <a href="{{ route('receipts.create') }}" class="btn">Issue a receipt</a>
        @endif
    </div>

    @if ($waitingEverywhere > 0 && $status !== 'void_requested')
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="voids-waiting">
            {{ $waitingEverywhere }} {{ $waitingEverywhere === 1 ? 'receipt is' : 'receipts are' }} waiting for a second person to decide a void.
            <button type="button" class="link" wire:click="waiting">Show them</button>
        </p>
    @endif

    <div class="card">
        <div class="grid gap-3 md:grid-cols-4 lg:grid-cols-7">
            <x-input label="Find" name="query" placeholder="Number, giver or reference" live class="md:col-span-2" />
            <x-input label="From" name="from" type="date" live />
            <x-input label="To" name="to" type="date" live />
            <x-input label="Or a Sabbath's report" name="sabbath" type="date" live />
            <x-input label="Status" name="status" :options="array_diff_key(Labels::RECEIPT_STATUS, ['draft' => 1])" empty="Any" live />
            <x-input label="Teller" name="teller" :options="$tellers" empty="Any" live />
        </div>

        <div class="mt-4 overflow-x-auto">
            <table class="tbl">
                <thead>
                    <tr><th>Number</th><th>Date</th><th>Giver</th><th>For</th><th>Paid by</th><th class="text-right">Amount ({{ $currency }})</th><th>Status</th><th>Teller</th></tr>
                </thead>
                <tbody>
                    @forelse ($receipts as $receipt)
                        <tr wire:key="r-{{ $receipt->id }}" class="{{ $receipt->status === 'voided' ? 'text-slate-400' : '' }}">
                            <td><a class="link" href="{{ route('receipts.show', $receipt->id) }}">{{ $receipt->receipt_number }}</a></td>
                            <td class="whitespace-nowrap">{{ Labels::date($receipt->receipt_date) }}
                                <div class="text-xs text-slate-500">Sabbath {{ date('j M', strtotime($receipt->report_date)) }}</div></td>
                            <td>{{ Labels::giver($receipt) }}</td>
                            <td>{{ $receipt->lines }}</td>
                            <td>{{ Labels::PAYMENT_METHOD[$receipt->payment_method] }}
                                <div class="text-xs text-slate-500">{{ $receipt->payment_reference ?: $receipt->account_name }}</div></td>
                            <td class="text-right tabular-nums {{ $receipt->status === 'voided' ? 'line-through' : '' }}">{{ Labels::money($receipt->total_amount) }}</td>
                            <td><span class="{{ ['issued' => 'badge-green', 'void_requested' => 'badge-amber', 'voided' => 'badge-red'][$receipt->status] ?? 'badge' }}">{{ Labels::RECEIPT_STATUS[$receipt->status] }}</span></td>
                            <td>{{ $receipt->teller_name }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-slate-600">No receipts for this choice.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $receipts->links() }}</div>
    </div>
</div>
