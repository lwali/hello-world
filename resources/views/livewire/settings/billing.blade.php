@use('App\Support\Labels')
@use('App\Billing\Invoices')
<div>
    <h1 class="h1 mb-4">{{ __('Subscription and invoices') }}</h1>
    <x-notice :notice="$notice" />

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <section class="card">
                <h2 class="h2 mb-2">{{ __('Invoices from the platform') }}</h2>
                <div class="overflow-x-auto">
                    <table class="tbl">
                        <thead><tr><th>{{ __('Invoice') }}</th><th>{{ __('Issued') }}</th><th>{{ __('Due') }}</th>
                            <th class="text-right">{{ __('Total') }}</th><th class="text-right">{{ __('Left to pay') }}</th><th>{{ __('State') }}</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($invoices as $invoice)
                                <tr wire:key="inv-{{ $invoice->id }}" class="{{ $invoice->status === 'cancelled' ? 'text-slate-400' : '' }}">
                                    <td class="whitespace-nowrap"><button type="button" class="link" wire:click="open('{{ $invoice->id }}')">{{ $invoice->invoice_number }}</button></td>
                                    <td class="whitespace-nowrap">{{ Labels::day($invoice->issued_on) }}</td>
                                    <td class="whitespace-nowrap">{{ Labels::day($invoice->due_on) }}</td>
                                    <td class="whitespace-nowrap text-right tabular-nums">{{ trim($invoice->currency_code) }} {{ Labels::money($invoice->total) }}</td>
                                    <td class="text-right tabular-nums">{{ Labels::money($invoice->balance) }}</td>
                                    <td class="whitespace-nowrap"><span class="{{ $invoice->status === 'paid' ? 'badge-green' : ($invoice->is_overdue ? 'badge-red' : ($invoice->status === 'cancelled' ? 'badge' : 'badge-amber')) }}">{{ Invoices::state($invoice) }}</span></td>
                                    <td class="text-right"><a class="link" href="{{ route('invoices.pdf', $invoice->id) }}">{{ __('PDF') }}</a></td>
                                </tr>
                                @if ($openId === $invoice->id)
                                    <tr wire:key="open-{{ $invoice->id }}"><td colspan="7" class="bg-slate-50">
                                        <ul class="space-y-1 text-sm">
                                            @foreach ($lines as $line)
                                                <li class="flex justify-between gap-4"><span>{{ Invoices::line($line) }}</span><span class="tabular-nums">{{ Labels::money($line->amount) }}</span></li>
                                            @endforeach
                                        </ul>
                                        @if ($invoice->notes) <p class="hint mt-2">{{ $invoice->notes }}</p> @endif
                                        @if ($invoice->status === 'cancelled') <p class="mt-2 text-sm">{{ __('Cancelled: :reason', ['reason' => $invoice->cancelled_reason]) }}</p> @endif
                                        @if ($payments)
                                            <p class="mt-3 text-sm font-semibold">{{ __('Payments') }}</p>
                                            <ul class="space-y-1 text-sm">
                                                @foreach ($payments as $payment)
                                                    <li class="{{ $payment->reversed_at ? 'text-slate-400 line-through' : '' }}">{{ Labels::day($payment->received_on) }} ·
                                                        {{ Labels::of('PLATFORM_PAYMENT_METHOD', $payment->method) }} {{ $payment->reference }} ·
                                                        <span class="tabular-nums">{{ Labels::money($payment->amount) }}</span></li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </td></tr>
                                @endif
                            @empty
                                <tr><td colspan="7" class="text-slate-600">{{ __('The platform has sent this church no invoice.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="hint mt-2">{{ __('A payment shows here once the platform has recorded it. When an invoice is paid in full, the subscription is renewed by itself.') }}</p>
            </section>
        </div>

        <div class="space-y-4">
            <section class="card">
                <h2 class="h2 mb-2">{{ __('Subscriptions') }}</h2>
                <ul class="space-y-2 text-sm">
                    @forelse ($subscriptions as $subscription)
                        <li>
                            <strong>{{ __($subscription->service_name) }}</strong>
                            <span class="{{ $subscription->in_service_today ? 'badge-green' : 'badge-red' }}">{{ Labels::of('SUBSCRIPTION_STATUS', $subscription->effective_status) ?? $subscription->effective_status }}</span><br>
                            <span class="text-slate-600">{{ $subscription->plan_name }}
                                @if ($subscription->price > 0) · {{ trim($subscription->currency_code) }} {{ number_format((float) $subscription->price) }} ({{ Labels::of('BILLING_PERIOD', $subscription->billing_period) }}) @endif ·
                                {{ $subscription->ends_on ? __('until :date', ['date' => Labels::day($subscription->ends_on)]) : __('no end date') }}
                                @if ($subscription->days_left !== null && $subscription->days_left <= 30) ({{ __(':count days left', ['count' => $subscription->days_left]) }}) @endif</span>
                        </li>
                    @empty
                        <li class="text-red-700">{{ __('No subscription.') }}</li>
                    @endforelse
                    <li><strong>{{ __('SMS credit') }}</strong> {{ __(':left left, :used used this month', ['left' => number_format($credit?->balance ?? 0), 'used' => number_format($credit?->used_this_month ?? 0)]) }}</li>
                    @if ($whatsappCredit?->has_service || ($whatsappCredit?->balance ?? 0) !== 0)
                        <li data-test="whatsapp-units"><strong>{{ __('WhatsApp units') }}</strong> {{ __(':left left, :used used this month', ['left' => number_format($whatsappCredit->balance), 'used' => number_format($whatsappCredit->used_this_month ?? 0)]) }}</li>
                    @endif
                </ul>
            </section>

            <section class="card">
                <h2 class="h2 mb-2">{{ __('How to pay') }}</h2>
                @if ($details['payment_instructions'] ?? null)
                    <p class="whitespace-pre-line text-sm">{{ $details['payment_instructions'] }}</p>
                    <p class="hint mt-2">{{ __('Give the invoice number as the reference of the payment.') }}</p>
                @else
                    <p class="text-sm text-slate-600">{{ __('The platform will tell the church how to pay.') }}</p>
                @endif
                @if ($details['seller_name'] ?? null) <p class="hint mt-2">{{ $details['seller_name'] }} {{ $details['seller_address'] ?? '' }}</p> @endif
            </section>
        </div>
    </div>
</div>
