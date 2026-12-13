@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Payroll') }}</h1>
            <p class="hint">{{ __('The pay of the workers the church pays itself, one pay run a month. Whoever keeps the payroll prepares the run, someone else approves it, and it is then paid by payment voucher like any other expense.') }}</p>
        </div>
        <div class="flex gap-2">
            <a class="btn-light" href="{{ route('payroll.summary', ['from' => $year.'-01-01', 'to' => $year.'-12-01']) }}">{{ __('Summary of the year') }}</a>
            <a class="btn-light" href="{{ route('payroll.workers') }}" data-test="workers">{{ __('Workers and pay items') }} ({{ $workers }})</a>
        </div>
    </div>

    <x-notice :notice="$notice" />

    @if ($canManage)
        <form wire:submit="prepare" class="card mb-4 flex flex-wrap items-end gap-3" data-test="prepare">
            @if ($workers === 0)
                <p class="text-sm text-slate-600">{{ __('Add the workers first; a pay run is worked out from their pay.') }}</p>
            @elseif ($months === [])
                <p class="text-sm text-slate-600">{{ __('This month, the next and the last two each have their pay run already.') }}</p>
            @else
                <x-input label="Month to pay" name="month" :options="$months" />
                <x-input label="Pay date (optional)" name="payDate" type="date" />
                <button type="submit" class="btn">{{ __('Prepare the pay run') }}</button>
            @endif
        </form>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead>
                <tr><th>{{ __('Month') }}</th><th>{{ __('Pay run') }}</th><th class="text-right">{{ __('Workers') }}</th><th class="text-right">{{ __('Gross pay') }} ({{ $currency }})</th>
                    <th class="text-right">{{ __('Deductions') }}</th><th class="text-right">{{ __('Net pay') }}</th><th class="text-right">{{ __('Cost to the church') }}</th>
                    <th class="text-right">{{ __('Paid') }}</th><th>{{ __('State') }}</th></tr>
            </thead>
            <tbody>
                @forelse ($runs as $run)
                    <tr wire:key="r-{{ $run->id }}" @class(['text-slate-400' => $run->status === 'cancelled']) data-test="run">
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ route('payroll.run', $run->id) }}">{{ Labels::day($run->period_month, 'F Y') }}</a></td>
                        <td class="whitespace-nowrap">{{ $run->run_number }}</td>
                        <td class="text-right tabular-nums">{{ $run->workers }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($run->gross) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($run->deductions) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($run->net) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($run->cost) }}</td>
                        <td class="text-right tabular-nums">{{ $run->status === 'approved' ? Labels::money($run->paid) : '' }}</td>
                        <td><span class="{{ ['draft' => 'badge', 'submitted' => 'badge-amber', 'approved' => 'badge-amber', 'part_paid' => 'badge-amber', 'paid' => 'badge-green'][$run->state] ?? 'badge' }}">{{ Labels::of('PAY_RUN_STATE', $run->state) }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-slate-600">{{ __('No pay run yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
