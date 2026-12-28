@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Sabbath close') }}</h1>
        <p class="hint">{{ __('Money received on a Sabbath is reported on that Sabbath; money received from Sunday to Friday on the coming one.') }}
            {{ __('A Sabbath is closed once every batch is counted and every teller\'s Sabbath close is approved.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Sabbath') }}</th><th>{{ __('State') }}</th><th class="text-right">{{ __('Receipts') }}</th><th class="text-right">{{ __('Cash') }} ({{ $currency }})</th><th class="text-right">{{ __('Not cash') }}</th><th class="text-right">{{ __('Voids reported') }}</th><th class="text-right">{{ __('Net') }}</th><th></th></tr></thead>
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
                                <span class="badge-green">{{ __('Closed') }}</span>
                                <div class="text-xs text-slate-500">{{ $report->closed_by_name }}, {{ Labels::time($report->closed_at, $tz) }}@if ($report->times_closed > 1), {{ __('closed :count times', ['count' => $report->times_closed]) }} @endif</div>
                            @elseif ($report->report_date > $today)
                                <span class="badge">{{ __('Coming') }}</span>
                            @else
                                <span class="badge-amber">{{ $report->reopened_at ? __('Reopened') : __('Open') }}</span>
                                @if ($report->reopen_reason) <div class="text-xs text-slate-500">{{ $report->reopen_reason }}</div> @endif
                            @endif
                            @if ($report->status === 'open' && $inTheWay > 0)
                                <div class="text-xs text-amber-800" data-test="blockers">
                                    @if ($blocker->batches_not_counted) {{ trans_choice(':count batch not counted.|:count batches not counted.', $blocker->batches_not_counted) }} @endif
                                    @if ($blocker->teller_days_not_closed) {{ trans_choice(':count teller\'s Sabbath close not approved.|:count tellers\' Sabbath closes not approved.', $blocker->teller_days_not_closed) }} @endif
                                </div>
                            @endif
                        </td>
                        <td class="text-right tabular-nums">{{ $report->receipts_count }} @if ($report->void_pending_count) <div class="text-xs text-amber-800">{{ __(':count waiting for a void decision', ['count' => $report->void_pending_count]) }}</div> @endif</td>
                        <td class="text-right tabular-nums">{{ Labels::money($report->cash_total) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($report->non_cash_total) }}</td>
                        <td class="text-right tabular-nums">{{ $report->voids_count ? Labels::money($report->voids_total) : '' }}</td>
                        <td class="text-right font-medium tabular-nums">{{ Labels::money($report->net_total) }}</td>
                        <td class="whitespace-nowrap text-right">
                            <a class="link" href="{{ route('receipts.index', ['sabbath' => $report->report_date]) }}">{{ __('Receipts') }}</a>
                        </td>
                    </tr>
                    @if ($isSelected)
                        <tr wire:key="sd-{{ $report->report_date }}" class="bg-slate-50">
                            <td colspan="8">
                                <div class="grid gap-4 py-2 lg:grid-cols-3">
                                    <div>
                                        <h3 class="text-sm font-semibold">{{ __('By giving') }}</h3>
                                        <table class="tbl">
                                            @forelse ($byCategory as $row)
                                                <tr><td>{{ __($row->category_name) }}</td><td class="text-right tabular-nums">{{ Labels::money($row->total) }}</td></tr>
                                            @empty
                                                <tr><td class="text-slate-600">{{ __('No receipts.') }}</td></tr>
                                            @endforelse
                                        </table>
                                    </div>
                                    <div>
                                        <h3 class="text-sm font-semibold">{{ __('By teller') }}</h3>
                                        <table class="tbl">
                                            @forelse ($byTeller as $row)
                                                <tr><td>{{ $row->teller_name }} <span class="text-slate-500">{{ $row->receipts }}</span></td><td class="text-right tabular-nums">{{ Labels::money($row->total) }}</td></tr>
                                            @empty
                                                <tr><td class="text-slate-600">{{ __('No receipts.') }}</td></tr>
                                            @endforelse
                                        </table>
                                    </div>
                                    <div class="space-y-3">
                                        @if ($openBatches || $openDays)
                                            <div>
                                                <h3 class="text-sm font-semibold">{{ __('In the way of closing') }}</h3>
                                                <ul class="mt-1 space-y-1 text-sm">
                                                    @foreach ($openBatches as $batch)
                                                        <li>{{ __('Batch :name of :date is not counted.', ['name' => $batch->name, 'date' => Labels::date($batch->batch_date)]) }} <a class="link" href="{{ route('batches.index') }}">{{ __('Batches') }}</a></li>
                                                    @endforeach
                                                    @foreach ($openDays as $day)
                                                        <li>{{ trans_choice(':name\'s close for Sabbath :date is not done and approved (:count receipt).|:name\'s close for Sabbath :date is not done and approved (:count receipts).', $day->receipts_not_closed, ['name' => $day->teller_name, 'date' => Labels::date($day->business_date)]) }}</li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endif
                                        @if ($canClose && $report->status === 'open' && $report->report_date <= $today)
                                            <form wire:submit="close('{{ $report->report_date }}')" class="space-y-2" wire:confirm="{{ __('Close the report for Sabbath :date? Nothing more is posted to it or to an earlier Sabbath.', ['date' => Labels::date($report->report_date)]) }}">
                                                <x-input label="Note for the close (optional)" name="closeNotes" />
                                                <button type="submit" class="btn">{{ __('Close this Sabbath') }}</button>
                                            </form>
                                        @elseif ($canClose && $report->status === 'open')
                                            <p class="hint">{{ __('This Sabbath has not come yet, so it cannot be closed.') }}</p>
                                        @elseif ($canClose && $report->status === 'closed' && $report->report_date === $lastClosed)
                                            <form wire:submit="reopen('{{ $report->report_date }}')" class="space-y-2">
                                                <x-input label="Why it has to be reopened" name="reopenReason" hint="Only the latest closed Sabbath can be reopened" />
                                                <button type="submit" class="btn-danger">{{ __('Reopen this Sabbath') }}</button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="8" class="text-slate-600">{{ __('Nothing has been recorded yet. The first receipt opens its Sabbath\'s report.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="hint mt-3">{{ __('Choose a Sabbath to see its figures and to close it.') }}</p>
    </div>

    <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('What each fund holds now') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Fund') }}</th><th>{{ __('For') }}</th><th class="text-right">{{ __('Balance') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($funds as $fund)
                        <tr><td>{{ __($fund->name) }}</td><td>{{ $fund->fund_class === 'conference' ? __('The conference') : __('The church') }}</td><td class="text-right tabular-nums">{{ Labels::money($fund->balance) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td colspan="2" class="font-semibold">{{ __('All funds') }}</td><td class="text-right font-semibold tabular-nums">{{ Labels::money($funds->sum('balance')) }}</td></tr></tfoot>
            </table>
        </div>
        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('Where the money is now') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Money account') }}</th><th>{{ __('Kind') }}</th><th class="text-right">{{ __('Balance') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($accounts as $account)
                        <tr><td>{{ $account->name }}</td><td>{{ Labels::of('MONEY_ACCOUNT_KIND', $account->kind) }}</td><td class="text-right tabular-nums">{{ Labels::money($account->balance) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td colspan="2" class="font-semibold">{{ __('All accounts') }}</td><td class="text-right font-semibold tabular-nums">{{ Labels::money($accounts->sum('balance')) }}</td></tr></tfoot>
            </table>
        </div>
    </div>
</div>
