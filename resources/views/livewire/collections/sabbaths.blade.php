@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">Sabbath close</h1>
        <p class="hint">Money received on a Sabbath is reported on that Sabbath; money received from Sunday to Friday on the coming one.
            A Sabbath is closed once every batch is counted and every teller's day is closed.</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>Sabbath</th><th>State</th><th class="text-right">Receipts</th><th class="text-right">Cash ({{ $currency }})</th><th class="text-right">Not cash</th><th class="text-right">Voids reported</th><th class="text-right">Net</th><th></th></tr></thead>
            <tbody>
                @forelse ($reports as $report)
                    @php
                        $blocker = $blockers[$report->report_date] ?? null;
                        $inTheWay = $blocker ? $blocker->batches_not_counted + $blocker->teller_days_not_closed : 0;
                        $isSelected = $selected === $report->report_date;
                    @endphp
                    <tr wire:key="s-{{ $report->report_date }}" class="{{ $isSelected ? 'bg-slate-50' : '' }}">
                        <td class="whitespace-nowrap"><button type="button" class="link" wire:click="show('{{ $report->report_date }}')">{{ Labels::date($report->report_date) }}</button></td>
                        <td>
                            @if ($report->status === 'closed')
                                <span class="badge-green">Closed</span>
                                <div class="text-xs text-slate-500">{{ $report->closed_by_name }}, {{ Labels::time($report->closed_at, $tz) }}@if ($report->times_closed > 1), closed {{ $report->times_closed }} times @endif</div>
                            @elseif ($report->report_date > $today)
                                <span class="badge">Coming</span>
                            @else
                                <span class="badge-amber">{{ $report->reopened_at ? 'Reopened' : 'Open' }}</span>
                                @if ($report->reopen_reason) <div class="text-xs text-slate-500">{{ $report->reopen_reason }}</div> @endif
                            @endif
                            @if ($report->status === 'open' && $inTheWay > 0)
                                <div class="text-xs text-amber-800" data-test="blockers">
                                    @if ($blocker->batches_not_counted) {{ $blocker->batches_not_counted }} {{ $blocker->batches_not_counted == 1 ? 'batch' : 'batches' }} not counted. @endif
                                    @if ($blocker->teller_days_not_closed) {{ $blocker->teller_days_not_closed }} {{ $blocker->teller_days_not_closed == 1 ? "teller's day" : "tellers' days" }} not closed. @endif
                                </div>
                            @endif
                        </td>
                        <td class="text-right tabular-nums">{{ $report->receipts_count }} @if ($report->void_pending_count) <div class="text-xs text-amber-800">{{ $report->void_pending_count }} waiting for a void decision</div> @endif</td>
                        <td class="text-right tabular-nums">{{ Labels::money($report->cash_total) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($report->non_cash_total) }}</td>
                        <td class="text-right tabular-nums">{{ $report->voids_count ? Labels::money($report->voids_total) : '' }}</td>
                        <td class="text-right font-medium tabular-nums">{{ Labels::money($report->net_total) }}</td>
                        <td class="whitespace-nowrap text-right">
                            <a class="link" href="{{ route('receipts.index', ['sabbath' => $report->report_date]) }}">Receipts</a>
                        </td>
                    </tr>
                    @if ($isSelected)
                        <tr wire:key="sd-{{ $report->report_date }}" class="bg-slate-50">
                            <td colspan="8">
                                <div class="grid gap-4 py-2 lg:grid-cols-3">
                                    <div>
                                        <h3 class="text-sm font-semibold">By giving</h3>
                                        <table class="tbl">
                                            @forelse ($byCategory as $row)
                                                <tr><td>{{ $row->category_name }}</td><td class="text-right tabular-nums">{{ Labels::money($row->total) }}</td></tr>
                                            @empty
                                                <tr><td class="text-slate-600">No receipts.</td></tr>
                                            @endforelse
                                        </table>
                                    </div>
                                    <div>
                                        <h3 class="text-sm font-semibold">By teller</h3>
                                        <table class="tbl">
                                            @forelse ($byTeller as $row)
                                                <tr><td>{{ $row->teller_name }} <span class="text-slate-500">{{ $row->receipts }}</span></td><td class="text-right tabular-nums">{{ Labels::money($row->total) }}</td></tr>
                                            @empty
                                                <tr><td class="text-slate-600">No receipts.</td></tr>
                                            @endforelse
                                        </table>
                                    </div>
                                    <div class="space-y-3">
                                        @if ($openBatches || $openDays)
                                            <div>
                                                <h3 class="text-sm font-semibold">In the way of closing</h3>
                                                <ul class="mt-1 space-y-1 text-sm">
                                                    @foreach ($openBatches as $batch)
                                                        <li>Batch {{ $batch->name }} of {{ Labels::date($batch->batch_date) }} is not counted. <a class="link" href="{{ route('batches.index') }}">Batches</a></li>
                                                    @endforeach
                                                    @foreach ($openDays as $day)
                                                        <li>{{ $day->teller_name }}'s day of {{ Labels::date($day->business_date) }} is not closed ({{ $day->receipts_not_closed }} {{ $day->receipts_not_closed == 1 ? 'receipt' : 'receipts' }}).</li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endif
                                        @if ($canClose && $report->status === 'open' && $report->report_date <= $today)
                                            <form wire:submit="close('{{ $report->report_date }}')" class="space-y-2" wire:confirm="Close the report for Sabbath {{ Labels::date($report->report_date) }}? Nothing more is posted to it or to an earlier Sabbath.">
                                                <x-input label="Note for the close (optional)" name="closeNotes" />
                                                <button type="submit" class="btn">Close this Sabbath</button>
                                            </form>
                                        @elseif ($canClose && $report->status === 'open')
                                            <p class="hint">This Sabbath has not come yet, so it cannot be closed.</p>
                                        @elseif ($canClose && $report->status === 'closed' && $report->report_date === $lastClosed)
                                            <form wire:submit="reopen('{{ $report->report_date }}')" class="space-y-2">
                                                <x-input label="Why it has to be reopened" name="reopenReason" hint="Only the latest closed Sabbath can be reopened" />
                                                <button type="submit" class="btn-danger">Reopen this Sabbath</button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="8" class="text-slate-600">Nothing has been recorded yet. The first receipt opens its Sabbath's report.</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="hint mt-3">Choose a Sabbath to see its figures and to close it.</p>
    </div>

    <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <h2 class="h2">What each fund holds now</h2>
            <table class="tbl mt-2">
                <thead><tr><th>Fund</th><th>For</th><th class="text-right">Balance ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($funds as $fund)
                        <tr><td>{{ $fund->name }}</td><td>{{ $fund->fund_class === 'conference' ? 'The conference' : 'The church' }}</td><td class="text-right tabular-nums">{{ Labels::money($fund->balance) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td colspan="2" class="font-semibold">All funds</td><td class="text-right font-semibold tabular-nums">{{ Labels::money($funds->sum('balance')) }}</td></tr></tfoot>
            </table>
        </div>
        <div class="card overflow-x-auto">
            <h2 class="h2">Where the money is now</h2>
            <table class="tbl mt-2">
                <thead><tr><th>Money account</th><th>Kind</th><th class="text-right">Balance ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($accounts as $account)
                        <tr><td>{{ $account->name }}</td><td>{{ Labels::MONEY_ACCOUNT_KIND[$account->kind] }}</td><td class="text-right tabular-nums">{{ Labels::money($account->balance) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td colspan="2" class="font-semibold">All accounts</td><td class="text-right font-semibold tabular-nums">{{ Labels::money($accounts->sum('balance')) }}</td></tr></tfoot>
            </table>
        </div>
    </div>
</div>
