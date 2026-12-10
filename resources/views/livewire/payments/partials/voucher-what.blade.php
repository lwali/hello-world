@use('App\Support\Labels')
{{-- What a voucher pays: its description, the payee, and where the money comes from. --}}
@if ($v->kind !== 'expense' && $v->kind !== 'remittance') <span class="badge">{{ Labels::of('PAYMENT_KIND', $v->kind) }}</span> @endif
<a class="link" href="{{ route('payments.show', $v->id) }}">{{ Labels::voucherTitle($v) }}</a>
<div class="text-xs text-slate-500">
    @if ($v->payee_name) {{ __('To :name.', ['name' => $v->payee_name]) }} @endif
    {{ __('From :account, :method.', ['account' => $v->account_name, 'method' => Labels::of('PAYMENT_METHOD', $v->method)]) }}
    @if ($v->float_number) {{ __('Float :number.', ['number' => $v->float_number]) }} @endif
    @if ($v->cheque_number) {{ __('Cheque :number.', ['number' => $v->cheque_number]) }} @endif
    @if ($v->reference) {{ __('Reference :number.', ['number' => $v->reference]) }} @endif
    @if ($v->period_start) {{ __('For :from to :to.', ['from' => Labels::day($v->period_start), 'to' => Labels::day($v->period_end)]) }} @endif
</div>
