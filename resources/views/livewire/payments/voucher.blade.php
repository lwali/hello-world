@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3 print:hidden">
        <div>
            <h1 class="h1">{{ __('Payment voucher') }} {{ $v->voucher_number }}</h1>
            <p class="hint"><a class="link" href="{{ route('payments.index') }}">{{ __('Back to the payment vouchers') }}</a></p>
        </div>
        <button type="button" class="btn-light" onclick="window.print()">{{ __('Print the voucher') }}</button>
    </div>

    <div class="print:hidden"><x-notice :notice="$notice" /></div>

    <div class="card mb-4">
        {{-- the head of the paper voucher --}}
        <div class="mb-3 hidden text-center print:block">
            <div class="text-lg font-semibold">{{ $church->name }}</div>
            <div class="font-medium uppercase tracking-wide">{{ $v->kind === 'remittance' ? __('Remittance to the conference') : __('Payment voucher') }}</div>
        </div>

        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="h2">{{ Labels::voucherTitle($v) }}</h2>
                <p class="hint">@if ($v->kind !== 'expense' && $v->kind !== 'remittance') {{ Labels::of('PAYMENT_KIND', $v->kind) }}. @endif
                    @if ($v->period_start) {{ __('For :from to :to.', ['from' => Labels::day($v->period_start), 'to' => Labels::day($v->period_end)]) }} @endif</p>
            </div>
            <span class="{{ $v->status === 'paid' ? 'badge-green' : ($v->status === 'voided' ? 'badge-red' : 'badge-amber') }}" data-test="status">{{ Labels::of('PAYMENT_STATUS', $v->status) }}</span>
        </div>

        <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-slate-500">{{ __('Voucher number') }}</dt><dd>{{ $v->voucher_number ?: __('Given when it is paid') }}</dd></div>
            <div><dt class="text-slate-500">{{ __('Date') }}</dt><dd>{{ Labels::date($v->payment_date) }}</dd></div>
            <div><dt class="text-slate-500">{{ __('Paid to') }}</dt><dd>{{ $v->payee_name ?: __('Not named') }}</dd></div>
            <div><dt class="text-slate-500">{{ __('Amount') }} ({{ $currency }})</dt><dd class="font-semibold tabular-nums">{{ Labels::money($v->total_amount) }}</dd></div>
            <div><dt class="text-slate-500">{{ __('Paid from') }}</dt><dd>{{ $v->account_name }}@if ($v->float_number) <span class="text-slate-500">({{ __('Float :number', ['number' => $v->float_number]) }})</span> @endif</dd></div>
            <div><dt class="text-slate-500">{{ __('Way of paying') }}</dt><dd>{{ Labels::of('PAYMENT_METHOD', $v->method) }}</dd></div>
            <div><dt class="text-slate-500">{{ $v->method === 'cheque' ? __('Cheque number') : __('Slip or transaction number') }}</dt><dd>{{ $v->cheque_number ?: ($v->reference ?: ($v->method === 'cash' ? __('None: paid in cash') : __('Not given yet'))) }}</dd></div>
            @if ($v->request_numbers) <div><dt class="text-slate-500">{{ __('Expense requests') }}</dt><dd>{{ $v->request_numbers }}</dd></div> @endif
        </dl>

        <div class="overflow-x-auto">
            <table class="tbl mt-4">
                <thead><tr><th>#</th><th>{{ __('For') }}</th><th>{{ __('Fund') }}</th><th>{{ __('Ledger account') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th class="print:hidden"></th></tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr wire:key="l-{{ $line->id }}" @class(['text-slate-400 line-through' => $line->void_id])>
                            <td>{{ $line->line_no }}</td>
                            <td>{{ $line->description }}@if ($line->department) <div class="text-xs text-slate-500">{{ $line->department }}</div> @endif</td>
                            <td>{{ Labels::local($line->fund_name, $line->fund_name_local) }}</td>
                            <td>{{ $line->account_code }} {{ __($line->account_name) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($line->amount) }}</td>
                            <td class="whitespace-nowrap text-right print:hidden">
                                @if ($line->void_id)
                                    <span class="badge-red no-underline">{{ __('Voided') }}</span>
                                @elseif ($canAskVoid && $lines->whereNull('void_id')->count() > 1)
                                    <button type="button" class="link" wire:click="show('{{ $line->id }}')">{{ __('Ask to void this line') }}</button>
                                @endif
                            </td>
                        </tr>
                        @if ($line->void_id)
                            <tr wire:key="lv-{{ $line->id }}"><td></td><td colspan="5" class="text-xs text-slate-500">{{ __('Voided :time: :reason', ['time' => Labels::time($line->voided_at, $tz), 'reason' => $line->void_reason]) }}</td></tr>
                        @endif
                        @if ($open === $line->id)
                            <tr wire:key="lf-{{ $line->id }}" class="bg-slate-50 print:hidden"><td colspan="6">
                                <form wire:submit="askVoid" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="{{ __('Why line :number should be voided', ['number' => $line->line_no]) }}" name="reason" class="min-w-72 flex-1" hint="A second person approves the void. The rest of the voucher stands." />
                                    <button type="submit" class="btn">{{ __('Ask for the void') }}</button>
                                    <button type="button" class="btn-light" wire:click="show('{{ $line->id }}')">{{ __('Not now') }}</button>
                                </form>
                            </td></tr>
                        @endif
                    @endforeach
                    <tr class="font-medium"><td colspan="4">{{ __('Total') }}</td><td class="text-right tabular-nums">{{ Labels::money($v->total_amount) }}</td><td class="print:hidden"></td></tr>
                    @if ($v->status === 'paid' && $v->standing_amount < $v->total_amount)
                        <tr class="font-medium"><td colspan="4">{{ __('Still standing after voids') }}</td><td class="text-right tabular-nums">{{ Labels::money($v->standing_amount) }}</td><td class="print:hidden"></td></tr>
                    @endif
                </tbody>
            </table>
        </div>

        <dl class="mt-4 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
            <div><dt class="text-slate-500">{{ __('Prepared by') }}</dt><dd>{{ $v->prepared_by_name }}<div class="text-xs text-slate-500">{{ Labels::time($v->created_at, $tz) }}</div></dd></div>
            <div><dt class="text-slate-500">{{ __('Approved by') }}</dt><dd>{{ $v->approved_by_name ?: __('Not approved yet') }}<div class="text-xs text-slate-500">{{ Labels::time($v->approved_at, $tz) }}</div></dd></div>
            <div><dt class="text-slate-500">{{ __('Paid out by') }}</dt><dd>{{ $v->paid_by_name ?: __('Not paid yet') }}<div class="text-xs text-slate-500">{{ Labels::time($v->paid_at, $tz) }}</div></dd></div>
        </dl>

        @if ($v->status === 'voided')
            <p class="mt-3 text-sm text-red-700">{{ __('Voided: :reason', ['reason' => $v->void_reason]) }}</p>
        @endif

        {{-- signatures, on paper only --}}
        <div class="mt-12 hidden grid-cols-2 gap-x-12 gap-y-10 text-sm print:grid">
            <div class="border-t border-slate-400 pt-1">{{ __('Received by (name and signature)') }}</div>
            <div class="border-t border-slate-400 pt-1">{{ __('Date') }}</div>
            <div class="border-t border-slate-400 pt-1">{{ __('Treasurer (signature)') }}</div>
            <div class="border-t border-slate-400 pt-1">{{ __('Approved by (signature)') }}</div>
        </div>
    </div>

    <div class="print:hidden">
        @if ($v->void_request_id)
            <div class="card mb-4">
                <h2 class="h2">{{ __('A void is waiting for approval') }}</h2>
                <p class="mt-1 text-sm">{{ $v->void_document_type === 'payment_line' ? __('Line :number only', ['number' => $v->void_line_no]) : __('The whole voucher') }}: {{ $v->void_request_reason }}</p>
                <p class="hint">{{ __('Asked by :name.', ['name' => $v->void_requested_by_name]) }} <a class="link" href="{{ route('payments.index') }}">{{ __('It is decided under Payment vouchers.') }}</a></p>
            </div>
        @elseif ($canAskVoid)
            <div class="card mb-4">
                <h2 class="h2">{{ __('Void this payment') }}</h2>
                <p class="hint">{{ __('A paid voucher is never changed or deleted. One person asks for the void with a reason and a second person approves it; the money then goes back to the account and the fund.') }}</p>
                @if ($open === 'all')
                    <form wire:submit="askVoid" class="mt-2 flex flex-wrap items-end gap-3">
                        <x-input label="Why the whole voucher should be voided" name="reason" class="min-w-72 flex-1" />
                        <button type="submit" class="btn">{{ __('Ask for the void') }}</button>
                        <button type="button" class="btn-light" wire:click="show('all')">{{ __('Not now') }}</button>
                    </form>
                @else
                    <button type="button" class="btn-danger mt-2" wire:click="show('all')">{{ __('Ask to void the whole voucher') }}</button>
                @endif
            </div>
        @endif

        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('What happened to it') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('When') }}</th><th>{{ __('What') }}</th><th>{{ __('Who') }}</th><th>{{ __('Note') }}</th></tr></thead>
                <tbody>
                    @foreach ($trail as $step)
                        <tr><td class="whitespace-nowrap">{{ Labels::time($step->acted_at, $tz) }}</td><td>{{ Labels::of('TRAIL_ACTION', $step->action) ?? $step->action }}</td><td>{{ $step->full_name }}</td><td>{{ $step->comment }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
