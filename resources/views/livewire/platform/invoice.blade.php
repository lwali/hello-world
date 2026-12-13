@use('App\Support\Labels')
@use('App\Billing\Invoices')
<div>
    <p class="text-sm"><a class="link" href="{{ route('platform.invoices') }}">{{ __('Invoices to churches') }}</a> ·
        <a class="link" href="{{ route('platform.churches.show', $invoice->church_id) }}">{{ $invoice->church_name }}</a></p>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h1 class="h1">{{ __('Invoice :number', ['number' => $invoice->invoice_number]) }}
            <span class="{{ $invoice->status === 'paid' ? 'badge-green' : ($invoice->is_overdue ? 'badge-red' : ($invoice->status === 'cancelled' ? 'badge' : 'badge-amber')) }}" data-test="invoice-state">{{ Invoices::state($invoice) }}</span></h1>
        <div class="flex gap-2">
            <a class="btn-light" href="{{ route('invoices.pdf', $invoice->id) }}">{{ __('PDF') }}</a>
            @if ($invoice->status === 'issued')
                <button type="button" class="btn-danger" wire:click="$toggle('cancelling')">{{ __('Cancel the invoice') }}</button>
            @endif
        </div>
    </div>
    <x-notice :notice="$notice" />

    @if ($cancelling)
        <form wire:submit="cancel" class="card mb-4 flex flex-wrap items-end gap-3">
            <x-input label="Reason for cancelling" name="cancelReason" class="min-w-[20rem]" />
            <button type="submit" class="btn-danger">{{ __('Cancel the invoice') }}</button>
        </form>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <section class="card">
                <p class="mb-3 text-sm text-slate-600">
                    {{ __('To: :church', ['church' => $invoice->church_name]) }} ·
                    {{ __('Issued :issued, due :due', ['issued' => Labels::day($invoice->issued_on), 'due' => Labels::day($invoice->due_on)]) }}
                    @if ($invoice->source === 'renewal') · {{ __('issued by the renewal run') }} @endif
                </p>
                <table class="tbl">
                    <thead><tr><th>{{ __('For') }}</th><th class="text-right">{{ __('Amount (:currency)', ['currency' => trim($invoice->currency_code)]) }}</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr>
                                <td>{{ Invoices::line($line) }}</td>
                                <td class="text-right tabular-nums">{{ Labels::money($line->amount) }}</td>
                                <td class="text-slate-500">@if ($line->applied_at && $line->kind !== 'other') {{ __('Given to the church') }} @endif</td>
                            </tr>
                        @endforeach
                        <tr class="font-semibold"><td>{{ __('Total') }}</td><td class="text-right tabular-nums">{{ Labels::money($invoice->total) }}</td><td></td></tr>
                        <tr><td>{{ __('Paid') }}</td><td class="text-right tabular-nums">{{ Labels::money($invoice->paid) }}</td><td></td></tr>
                        <tr class="font-semibold"><td>{{ __('Left to pay') }}</td><td class="text-right tabular-nums" data-test="invoice-balance">{{ Labels::money($invoice->balance) }}</td><td></td></tr>
                    </tbody>
                </table>
                @if ($invoice->notes) <p class="hint mt-2">{{ $invoice->notes }}</p> @endif
                @if ($invoice->status === 'cancelled') <p class="mt-2 text-sm text-red-700">{{ __('Cancelled: :reason', ['reason' => $invoice->cancelled_reason]) }}</p> @endif
            </section>

            <section class="card">
                <h2 class="h2 mb-2">{{ __('Payments') }}</h2>
                <table class="tbl">
                    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('How') }}</th><th>{{ __('Reference') }}</th><th class="text-right">{{ __('Amount') }}</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($payments as $payment)
                            <tr wire:key="pay-{{ $payment->id }}" class="{{ $payment->reversed_at ? 'text-slate-400 line-through' : '' }}">
                                <td class="whitespace-nowrap">{{ Labels::day($payment->received_on) }}</td>
                                <td>{{ Labels::of('PLATFORM_PAYMENT_METHOD', $payment->method) }}</td>
                                <td>{{ $payment->reference }} <span class="text-slate-500">{{ $payment->note }}</span></td>
                                <td class="text-right tabular-nums">{{ Labels::money($payment->amount) }}</td>
                                <td class="text-right">
                                    @if ($payment->reversed_at)
                                        <span class="no-underline">{{ __('Reversed: :reason', ['reason' => $payment->reversal_reason]) }}</span>
                                    @else
                                        <button type="button" class="link" wire:click="openReverse('{{ $payment->id }}')">{{ __('Reverse') }}</button>
                                    @endif
                                </td>
                            </tr>
                            @if ($reversing === $payment->id)
                                <tr wire:key="rev-{{ $payment->id }}"><td colspan="5" class="bg-slate-50">
                                    <form wire:submit="reverse" class="flex flex-wrap items-end gap-3">
                                        <x-input label="Reason for reversing" name="reason" class="min-w-[20rem]" />
                                        <button type="submit" class="btn-danger">{{ __('Reverse the payment') }}</button>
                                    </form>
                                </td></tr>
                            @endif
                        @empty
                            <tr><td colspan="5" class="text-slate-600">{{ __('Nothing paid yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
        </div>

        @if ($invoice->status === 'issued')
            <form wire:submit="pay" class="card space-y-3 self-start">
                <h2 class="h2">{{ __('Record a payment') }}</h2>
                <x-input label="Amount paid" name="amount" type="number" step="0.01" min="0" />
                <x-input label="Date received" name="receivedOn" type="date" hint="Empty means today" />
                <x-input label="How" name="method" :options="['bank' => 'Bank', 'mobile_money' => 'Mobile money', 'cash' => 'Cash', 'cheque' => 'Cheque', 'other' => 'Another way']" />
                <x-input label="Bank or mobile money reference" name="reference" />
                <x-input label="Note" name="note" />
                <p class="hint">{{ __('When the invoice is paid in full, the subscription is renewed to the last day and the SMS units are added, in the same step.') }}</p>
                <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Record the payment') }}</button>
            </form>
        @endif
    </div>
</div>
