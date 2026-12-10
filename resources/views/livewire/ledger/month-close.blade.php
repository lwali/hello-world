@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Month close') }}</h1>
        <p class="hint">{{ __('Months are closed in order. A month is closed once it has ended and its last Sabbath is closed; nothing more is posted into a closed month.') }}
            {{ __('Only the latest closed month can be reopened, and a reason is recorded.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($warnings)
        <ul class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" role="status" data-test="warnings">
            @foreach ($warnings as $warning) <li>{{ $warning }}</li> @endforeach
        </ul>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Month') }}</th><th>{{ __('State') }}</th><th>{{ __('Last Sabbath') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($periods as $period)
                    @php $isNext = $next && $next->id === $period->id; @endphp
                    <tr wire:key="p-{{ $period->id }}" class="{{ $isNext ? 'bg-slate-50' : '' }}">
                        <td class="whitespace-nowrap font-medium" data-test="month-{{ substr($period->start_date, 0, 7) }}">{{ Labels::day($period->start_date, 'F Y') }}
                            <div class="text-xs font-normal text-slate-500">{{ __('Fiscal year :year', ['year' => $period->fiscal_year]) }}</div></td>
                        <td>
                            @if ($period->status === 'closed')
                                <span class="badge-green">{{ __('Closed') }}</span>
                                <div class="text-xs text-slate-500">{{ $period->closed_by_name }}, {{ Labels::time($period->closed_at, $tz) }}@if ($period->times_closed > 1), {{ __('closed :count times', ['count' => $period->times_closed]) }} @endif</div>
                                @if ($period->close_notes) <div class="text-xs text-slate-500">{{ $period->close_notes }}</div> @endif
                            @else
                                <span class="badge-amber">{{ $period->reopened_at ? __('Reopened') : __('Open') }}</span>
                                @if ($period->reopen_reason) <div class="text-xs text-slate-500">{{ $period->reopened_by_name }}: {{ $period->reopen_reason }}</div> @endif
                                @if ($period->close_blocker === 'not_ended')
                                    <div class="text-xs text-slate-500">{{ __('Ends on :date.', ['date' => Labels::day($period->end_date)]) }}</div>
                                @elseif ($period->close_blocker === 'earlier_month')
                                    <div class="text-xs text-slate-500">{{ __('Waits for the month before it.') }}</div>
                                @elseif ($period->close_blocker === 'sabbath_open')
                                    <div class="text-xs text-amber-800" data-test="blocker">{{ __('The report for Sabbath :date is not closed yet.', ['date' => Labels::day($period->last_sabbath)]) }} <a class="link" href="{{ route('sabbaths') }}">{{ __('Sabbath close') }}</a></div>
                                @endif
                            @endif
                        </td>
                        <td class="whitespace-nowrap">{{ $period->last_sabbath >= $period->start_date ? Labels::day($period->last_sabbath) : '' }}</td>
                        <td class="text-right">
                            <a class="link whitespace-nowrap" href="{{ route('reports.treasurer', ['from' => $period->start_date, 'to' => $period->end_date]) }}">{{ __('Treasurer report') }}</a>
                        </td>
                    </tr>
                    @if ($isNext && $period->close_blocker === null)
                        <tr wire:key="pc-{{ $period->id }}" class="bg-slate-50">
                            <td colspan="4">
                                @if ($openWork)
                                    <div class="mb-2 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="open-work">
                                        <p class="font-medium">{{ __('Dated in this month and not finished. Once the month is closed these cannot be approved or paid on their date:') }}</p>
                                        <ul class="mt-1 list-disc pl-5">
                                            @if ($openWork['transfers_waiting'] ?? 0) <li>{{ trans_choice(':count transfer waiting for approval|:count transfers waiting for approval', $openWork['transfers_waiting']) }} <a class="link" href="{{ route('transfers') }}">{{ __('Transfers and banking') }}</a></li> @endif
                                            @if ($openWork['vouchers_not_paid'] ?? 0) <li>{{ trans_choice(':count payment voucher not paid yet|:count payment vouchers not paid yet', $openWork['vouchers_not_paid']) }} <a class="link" href="{{ route('payments.index') }}">{{ __('Payment vouchers') }}</a></li> @endif
                                            @if ($openWork['fund_moves_waiting'] ?? 0) <li>{{ trans_choice(':count move between funds waiting for approval|:count moves between funds waiting for approval', $openWork['fund_moves_waiting']) }}</li> @endif
                                            @if ($openWork['batches_open'] ?? 0) <li>{{ trans_choice(':count collection batch not counted|:count collection batches not counted', $openWork['batches_open']) }} <a class="link" href="{{ route('batches.index') }}">{{ __('Collection batches') }}</a></li> @endif
                                            @if ($openWork['voids_waiting'] ?? 0) <li>{{ trans_choice(':count receipt waiting for a void decision|:count receipts waiting for a void decision', $openWork['voids_waiting']) }} <a class="link" href="{{ route('approvals') }}">{{ __('Tellers and approvals') }}</a></li> @endif
                                        </ul>
                                    </div>
                                @endif
                                <form wire:submit="close('{{ $period->id }}')" class="flex flex-wrap items-end gap-2"
                                      wire:confirm="{{ __('Close :month? Nothing more is posted into it.', ['month' => Labels::day($period->start_date, 'F Y')]) }}">
                                    <x-input label="Note for the close (optional)" name="closeNotes" class="w-80" />
                                    <button type="submit" class="btn">{{ __('Close :month', ['month' => Labels::day($period->start_date, 'F Y')]) }}</button>
                                </form>
                            </td>
                        </tr>
                    @elseif ($period->can_reopen)
                        <tr wire:key="pr-{{ $period->id }}">
                            <td colspan="4">
                                <form wire:submit="reopen('{{ $period->id }}')" class="flex flex-wrap items-end gap-2">
                                    <x-input label="Why it has to be reopened" name="reopenReason" class="w-80" hint="Only the latest closed month can be reopened" />
                                    <button type="submit" class="btn-danger">{{ __('Reopen :month', ['month' => Labels::day($period->start_date, 'F Y')]) }}</button>
                                </form>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="4" class="text-slate-600">{{ __('The church has no fiscal year yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card mt-4 overflow-x-auto">
        <h2 class="h2">{{ __('Fiscal years') }}</h2>
        <p class="hint">{{ __('The next year is created by itself before the current one ends. A year is closed once every month of it is closed: income and expenses are closed into each fund\'s balance, and the new year starts them at zero.') }}</p>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Year') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th>{{ __('State') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($years as $year)
                    <tr wire:key="y-{{ $year->id }}">
                        <td class="font-medium" data-test="year-{{ $year->name }}">{{ $year->name }}</td>
                        <td class="whitespace-nowrap">{{ Labels::day($year->start_date) }}</td>
                        <td class="whitespace-nowrap">{{ Labels::day($year->end_date) }}</td>
                        <td>
                            @if ($year->status === 'closed')
                                <span class="badge-green">{{ __('Closed') }}</span>
                                <div class="text-xs text-slate-500">{{ $year->closed_by_name }}, {{ Labels::time($year->closed_at, $tz) }}@if ($year->year_end_entry), {{ __('entry :number', ['number' => $year->year_end_entry]) }} @endif</div>
                            @elseif ($year->start_date > $today)
                                <span class="badge">{{ __('Coming') }}</span>
                            @else
                                <span class="badge-amber">{{ $year->reopened_at ? __('Reopened') : __('Open') }}</span>
                                @if ($year->reopen_reason) <div class="text-xs text-slate-500">{{ $year->reopened_by_name }}: {{ $year->reopen_reason }}</div> @endif
                                @if ($year->close_blocker === 'months_open')
                                    <div class="text-xs text-slate-500">{{ trans_choice(':count month still open.|:count months still open.', $year->open_months) }}</div>
                                @elseif ($year->close_blocker === 'earlier_year')
                                    <div class="text-xs text-slate-500">{{ __('Waits for the year before it.') }}</div>
                                @endif
                            @endif
                        </td>
                        <td>
                            @if ($year->status === 'open' && $year->close_blocker === null)
                                <form wire:submit="closeYear('{{ $year->id }}')" class="flex flex-wrap items-end gap-2"
                                      wire:confirm="{{ __('Close fiscal year :year? Its income and expenses are closed into the fund balances.', ['year' => $year->name]) }}">
                                    <x-input label="Note for the close (optional)" name="yearNotes" />
                                    <button type="submit" class="btn">{{ __('Close year :year', ['year' => $year->name]) }}</button>
                                </form>
                            @elseif ($year->can_reopen)
                                <form wire:submit="reopenYear('{{ $year->id }}')" class="flex flex-wrap items-end gap-2">
                                    <x-input label="Why it has to be reopened" name="yearReopenReason" />
                                    <button type="submit" class="btn-danger">{{ __('Reopen year :year', ['year' => $year->name]) }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
