@use('App\Support\Labels')
{{-- The vouchers paid or waiting on one float, and what went back. --}}
<div class="py-2 text-sm">
    <p class="text-xs text-slate-500">{{ __('Asked by :name.', ['name' => $f->requested_by_name]) }} {{ __('Approved by :name, :time.', ['name' => $f->approved_by_name, 'time' => Labels::time($f->approved_at, $tz)]) }}</p>
    @if ($vouchers->isEmpty() && $returns->isEmpty())
        <p class="mt-1 text-slate-600">{{ __('Nothing was paid from this float yet and nothing went back.') }}</p>
    @else
        <table class="tbl mt-1">
            <thead><tr><th>{{ __('What') }}</th><th>{{ __('Number') }}</th><th>{{ __('Date') }}</th><th>{{ __('Details') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('State') }}</th></tr></thead>
            <tbody>
                @foreach ($vouchers as $v)
                    <tr wire:key="dv-{{ $v->id }}">
                        <td>{{ __('Payment voucher') }}</td>
                        <td class="whitespace-nowrap"><a class="link" href="{{ route('payments.show', $v->id) }}">{{ $v->voucher_number ?: __('No number yet') }}</a></td>
                        <td class="whitespace-nowrap">{{ Labels::date($v->payment_date) }}</td>
                        <td>{{ Labels::voucherTitle($v) }}@if ($v->payee_name) <div class="text-xs text-slate-500">{{ __('To :name.', ['name' => $v->payee_name]) }}</div> @endif</td>
                        <td class="text-right tabular-nums">{{ Labels::money($v->total_amount) }}
                            @if ($v->status === 'paid' && $v->standing_amount < $v->total_amount) <div class="text-xs text-slate-500">{{ __(':amount still stands', ['amount' => Labels::money($v->standing_amount)]) }}</div> @endif</td>
                        <td>{{ Labels::of('PAYMENT_STATUS', $v->status) }}</td>
                    </tr>
                @endforeach
                @foreach ($returns as $t)
                    <tr wire:key="dr-{{ $t->id }}">
                        <td>{{ Labels::of('TRANSFER_KIND', $t->kind) }}</td>
                        <td class="whitespace-nowrap">{{ $t->transfer_number ?: __('No number yet') }}</td>
                        <td class="whitespace-nowrap">{{ Labels::date($t->transfer_date) }}</td>
                        <td>{{ __('To :name.', ['name' => $t->to_name]) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                        <td>{{ Labels::of('TRANSFER_STATUS', $t->status) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
