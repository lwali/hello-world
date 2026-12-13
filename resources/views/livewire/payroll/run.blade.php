@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-sm"><a class="link" href="{{ route('payroll.index') }}">{{ __('Payroll') }}</a></p>
            <h1 class="h1">{{ __('Pay for :month', ['month' => Labels::day($run['period_month'], 'F Y')]) }}
                <span class="{{ ['draft' => 'badge', 'paid' => 'badge-green', 'cancelled' => 'badge'][$run['state']] ?? 'badge-amber' }} align-middle" data-test="state">{{ Labels::of('PAY_RUN_STATE', $run['state']) }}</span></h1>
            <p class="hint">{{ $run['run_number'] }} · {{ __('Prepared by :name', ['name' => $run['prepared_by_name']]) }}
                @if ($run['submitted_by_name']) · {{ __('Sent by :name', ['name' => $run['submitted_by_name']]) }} @endif
                @if ($run['approved_by_name']) · {{ __('Approved by :name', ['name' => $run['approved_by_name']]) }} @endif
                @if ($run['pay_date']) · {{ __('Pay date :date', ['date' => Labels::day($run['pay_date'])]) }} @endif</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a class="btn-light" href="{{ route('payroll.sheet', ['run' => $run['id'], 'format' => 'xlsx']) }}" data-test="excel">{{ __('Pay sheet as Excel') }}</a>
            <a class="btn-light" href="{{ route('payroll.sheet', ['run' => $run['id'], 'format' => 'pdf']) }}" data-test="pdf">{{ __('Pay sheet as PDF') }}</a>
        </div>
    </div>

    <x-notice :notice="$notice" />

    @if ($run['decision_note'])
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="note">
            {{ ['draft' => __('Sent back:'), 'cancelled' => __('Cancelled:')][$run['status']] ?? __('Note on approval:') }} {{ $run['decision_note'] }}</p>
    @endif

    <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="card"><p class="label">{{ __('Gross pay') }} ({{ $currency }})</p><p class="text-xl font-semibold tabular-nums" data-test="gross">{{ Labels::money($run['gross']) }}</p>
            <p class="text-xs text-slate-500">{{ trans_choice(':count worker|:count workers', (int) $run['workers'], ['count' => $run['workers']]) }}</p></div>
        <div class="card"><p class="label">{{ __('Deductions') }}</p><p class="text-xl font-semibold tabular-nums">{{ Labels::money($run['deductions']) }}</p></div>
        <div class="card"><p class="label">{{ __('Net pay') }}</p><p class="text-xl font-semibold tabular-nums" data-test="net">{{ Labels::money($run['net']) }}</p></div>
        <div class="card"><p class="label">{{ __('Cost to the church') }}</p><p class="text-xl font-semibold tabular-nums" data-test="cost">{{ Labels::money($run['cost']) }}</p>
            <p class="text-xs text-slate-500">{{ __('Gross pay and what the church pays on top') }}</p></div>
    </div>

    @if ($canChange || $canTakeBack || $canDecide || $canCancel || $ownRun)
        <div class="card mb-4 space-y-3" data-test="steps">
            @if ($canChange)
                <div class="flex flex-wrap items-end gap-3">
                    <x-input label="Pay date (optional)" name="payDate" type="date" />
                    <button type="button" class="btn" wire:click="send" data-test="send">{{ __('Send for approval') }}</button>
                    <button type="button" class="btn-light" wire:click="workOutAgain" wire:confirm="{{ __('Work the pay run out again from the workers\' pay? What was typed for this month only is lost.') }}">{{ __('Work it out again') }}</button>
                    @if ($others !== [])
                        <x-input label="Add a worker" name="addWorker" :options="$others" empty="Choose" />
                        <button type="button" class="btn-light" wire:click="add">{{ __('Add') }}</button>
                    @endif
                </div>
            @endif
            @if ($ownRun) <p class="text-sm text-slate-600">{{ __('You prepared or sent this pay run, so someone else approves it.') }}</p> @endif
            <div class="flex flex-wrap gap-2">
                @if ($canTakeBack) <button type="button" class="btn-light" wire:click="takeBack">{{ __('Take it back to change it') }}</button> @endif
                @if ($canDecide)
                    <button type="button" class="btn" wire:click="show('approve')" data-test="approve">{{ __('Approve') }}</button>
                    <button type="button" class="btn-light" wire:click="show('back')">{{ __('Send back') }}</button>
                @endif
                @if ($canCancel) <button type="button" class="btn-danger" wire:click="show('cancel')">{{ __('Cancel the pay run') }}</button> @endif
            </div>
            @if ($panel !== null)
                <div class="rounded-md bg-slate-50 p-3">
                    <x-input label="{{ ['approve' => __('Note (optional), such as the board\'s vote'), 'back' => __('Why it is sent back'), 'cancel' => __('Why it is cancelled')][$panel] }}" name="reason" />
                    <div class="mt-3 flex gap-2">
                        @if ($panel === 'approve') <button type="button" class="btn" wire:click="approve" data-test="confirm-approve">{{ __('Approve the pay run') }}</button>
                        @elseif ($panel === 'back') <button type="button" class="btn" wire:click="sendBack">{{ __('Send it back') }}</button>
                        @else <button type="button" class="btn-danger" wire:click="cancel">{{ __('Cancel the pay run') }}</button> @endif
                        <button type="button" class="btn-light" wire:click="show(null)">{{ __('Not now') }}</button>
                    </div>
                </div>
            @endif
        </div>
    @endif

    @if ($line !== null)
        @php
            $changing = collect($lines)->firstWhere('line_id', $line);
        @endphp
        <form wire:submit="saveLine" class="card mb-4 space-y-3" data-test="line-form">
            <h2 class="h2">{{ __(':name, this month', ['name' => $changing['name'] ?? '']) }}</h2>
            <p class="hint">{{ __('What is written here is for this pay run only; the worker\'s usual pay is changed under Workers and pay items.') }}</p>
            <div class="grid gap-3 md:grid-cols-4">
                <x-input label="{{ __('Basic pay') }} ({{ $currency }})" name="basic" inputmode="decimal" />
                @foreach ($allItems as $it)
                    <div wire:key="a-{{ $it->id }}">
                        <label class="label" for="amount-{{ $it->id }}">{{ __($it->name) }} <span class="font-normal text-slate-500">({{ Labels::of('PAY_ITEM_KIND', $it->kind) }})</span></label>
                        <input id="amount-{{ $it->id }}" type="text" inputmode="decimal" class="field-sm" wire:model="amounts.{{ $it->id }}">
                        @error("amounts.{$it->id}") <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                @endforeach
                <x-input label="Note (optional)" name="lineNote" class="md:col-span-2" />
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn">{{ __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="openLine('{{ $line }}')">{{ __('Close') }}</button>
                <button type="button" class="btn-danger ml-auto" wire:click="leaveOut('{{ $line }}')" wire:confirm="{{ __('Leave this worker out of this month\'s pay run?') }}">{{ __('Leave out of this pay run') }}</button>
            </div>
        </form>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2 mb-2">{{ __('Pay sheet') }}</h2>
        <table class="tbl">
            <thead>
                <tr><th>{{ __('Worker') }}</th><th class="text-right">{{ __('Basic pay') }}</th>
                    @foreach ($items as $it) <th class="text-right">{{ __($it['name']) }}</th> @endforeach
                    <th class="text-right">{{ __('Gross pay') }}</th><th class="text-right">{{ __('Deductions') }}</th><th class="text-right">{{ __('Net pay') }}</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($lines as $l)
                    <tr wire:key="l-{{ $l['line_id'] }}" data-test="line">
                        <td class="min-w-40"><span class="whitespace-nowrap font-medium">{{ $l['name'] }}</span>
                            <div class="text-xs text-slate-500">{{ implode(' · ', array_filter([$l['job_title'], $l['fund_code'], $l['group_name'], $l['note']])) }}</div></td>
                        <td class="text-right tabular-nums">{{ Labels::money($l['basic']) }}</td>
                        @foreach ($items as $it) <td class="text-right tabular-nums">{{ isset($l['items'][$it['item_id']]) ? Labels::money($l['items'][$it['item_id']]) : '' }}</td> @endforeach
                        <td class="text-right tabular-nums">{{ Labels::money($l['gross']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($l['deductions']) }}</td>
                        <td class="text-right font-medium tabular-nums">{{ Labels::money($l['net']) }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($canChange) <button type="button" class="link" wire:click="openLine('{{ $l['line_id'] }}')">{{ __('Change') }}</button> @endif
                            @if ($run['status'] === 'approved') <a class="link" href="{{ route('payroll.payslip', ['run' => $run['id'], 'line' => $l['line_id']]) }}" data-test="payslip">{{ __('Payslip') }}</a> @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ count($items) + 6 }}" class="text-slate-600">{{ __('No worker is in this pay run.') }}</td></tr>
                @endforelse
            </tbody>
            @if (count($lines) > 1)
                <tfoot>
                    <tr class="font-semibold"><td>{{ __('Total') }}</td><td class="text-right tabular-nums">{{ Labels::money($run['basic']) }}</td>
                        @foreach ($items as $it) <td class="text-right tabular-nums">{{ Labels::money($it['total']) }}</td> @endforeach
                        <td class="text-right tabular-nums">{{ Labels::money($run['gross']) }}</td><td class="text-right tabular-nums">{{ Labels::money($run['deductions']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($run['net']) }}</td><td></td></tr>
                </tfoot>
            @endif
        </table>
        @if (collect($items)->where('kind', 'employer')->isNotEmpty())
            <p class="hint mt-2">{{ __('What the church pays on top (:amount) is not taken from the workers and is not part of the gross pay.', ['amount' => Labels::money($run['employer'])]) }}</p>
        @endif
    </div>

    @if ($run['status'] === 'approved' || $requests !== [])
        <div class="card overflow-x-auto" data-test="requests">
            <h2 class="h2">{{ __('Paying it') }}</h2>
            <p class="hint">{{ __('Approving the pay run made these expense requests, already approved. They are paid by payment voucher: prepared by one person, approved by another. One voucher can pay all the workers, or one voucher each.') }}
                @if ($canPay && $run['status'] === 'approved') <a class="link" href="{{ route('payments.index') }}">{{ __('Payment vouchers') }}</a> @endif</p>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Request') }}</th><th>{{ __('For') }}</th><th>{{ __('Paid to') }}</th><th>{{ __('Fund') }}</th>
                    <th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th class="text-right">{{ __('Paid') }}</th><th>{{ __('State') }}</th></tr></thead>
                <tbody>
                    @foreach ($requests as $q)
                        <tr wire:key="q-{{ $q['request_id'] }}" @class(['text-slate-400' => $q['status'] === 'cancelled'])>
                            <td class="whitespace-nowrap">{{ $q['request_number'] }}</td><td>{{ $q['description'] }}</td>
                            <td>{{ $q['payee'] ?? __('The workers') }}</td><td>{{ $q['fund_code'] }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($q['total']) }}</td><td class="text-right tabular-nums">{{ Labels::money($q['paid']) }}</td>
                            <td><span class="{{ $q['status'] === 'paid' ? 'badge-green' : 'badge' }}">{{ $q['status'] === 'approved' && $q['paid'] > 0 ? Labels::of('PAY_RUN_STATE', 'part_paid') : ($q['status'] === 'approved' ? __('To be paid') : Labels::of('REQUEST_STATUS', $q['status'])) }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
