@use('App\Support\Labels')
@use('App\Billing\Invoices')
<div>
    <p class="text-sm"><a class="link" href="{{ route('platform.churches') }}">{{ __('Churches and subscriptions') }}</a></p>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h1 class="h1">{{ __('Invoices to churches') }}</h1>
        <div class="flex gap-2">
            <button type="button" class="btn-light" wire:click="runRenewals" wire:loading.attr="disabled">{{ __('Issue renewal invoices now') }}</button>
            <button type="button" class="btn" wire:click="$toggle('issuing')">{{ __('Issue an invoice') }}</button>
        </div>
    </div>
    <x-notice :notice="$notice" />

    @if ($issuing)
        <form wire:submit="issue" class="card mb-4 space-y-4">
            <h2 class="h2">{{ __('Issue an invoice') }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                <x-input label="Church" name="toChurch" :options="$churches" empty="Choose" />
                <x-input label="Due on" name="dueOn" type="date" hint="Empty gives the usual number of days" />
                <x-input label="Note on the invoice" name="notes" />
            </div>
            <fieldset class="space-y-3 border-t border-slate-200 pt-3">
                <legend class="text-sm font-semibold">{{ __('A service for a period') }}</legend>
                <div class="grid gap-4 md:grid-cols-5">
                    <x-input label="Service" name="service" :options="$services" empty="None" live />
                    <x-input label="Package" name="plan" :options="$plans" empty="As the church has now" />
                    <x-input label="First day" name="periodFrom" type="date" hint="Empty continues from the end of the subscription" />
                    <x-input label="Last day" name="periodTo" type="date" hint="Empty gives one billing period" />
                    <x-input label="Amount" name="subAmount" type="number" step="0.01" min="0" hint="Empty takes the package's price" />
                </div>
            </fieldset>
            <fieldset class="space-y-3 border-t border-slate-200 pt-3">
                <legend class="text-sm font-semibold">{{ __('SMS units') }}</legend>
                <div class="grid gap-4 md:grid-cols-5">
                    <x-input label="SMS units" name="smsUnits" type="number" min="1" />
                    <x-input label="Amount" name="smsAmount" type="number" step="0.01" min="0" />
                </div>
            </fieldset>
            <fieldset class="space-y-3 border-t border-slate-200 pt-3">
                <legend class="text-sm font-semibold">{{ __('WhatsApp units') }}</legend>
                <div class="grid gap-4 md:grid-cols-5">
                    <x-input label="WhatsApp units" name="waUnits" type="number" min="1" />
                    <x-input label="Amount" name="waAmount" type="number" step="0.01" min="0" />
                </div>
            </fieldset>
            <fieldset class="space-y-3 border-t border-slate-200 pt-3">
                <legend class="text-sm font-semibold">{{ __('Something else') }}</legend>
                <div class="grid gap-4 md:grid-cols-5">
                    <x-input label="What for" name="otherText" class="md:col-span-2" />
                    <x-input label="Amount" name="otherAmount" type="number" step="0.01" min="0" />
                </div>
            </fieldset>
            <p class="hint">{{ __('When the invoice is paid in full, the subscription is renewed to the last day and the SMS units and WhatsApp units are added, in the same step.') }}</p>
            <div class="flex gap-2">
                <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Issue the invoice') }}</button>
                <button type="button" class="btn-light" wire:click="$set('issuing', false)">{{ __('Cancel') }}</button>
            </div>
        </form>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <section class="card">
                <div class="mb-3 flex flex-wrap items-end gap-3">
                    <x-input label="Show" name="show" live :options="['open' => 'Not paid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'cancelled' => 'Cancelled']" empty="All" />
                    <x-input label="Church" name="church" live :options="$churches" empty="All churches" />
                    <p class="pb-2 text-sm text-slate-600" data-test="owed">
                        @forelse ($owed as $sum)
                            {{ __('Owed: :currency :amount on :count invoices', ['currency' => trim($sum->currency_code), 'amount' => Labels::money($sum->balance), 'count' => $sum->invoices]) }}@if ((float) $sum->overdue > 0), {{ __(':amount of it overdue', ['amount' => Labels::money($sum->overdue)]) }}@endif.
                        @empty
                            {{ __('No church owes anything.') }}
                        @endforelse
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="tbl min-w-[44rem]">
                        <thead><tr><th>{{ __('Invoice') }}</th><th>{{ __('Church') }}</th><th>{{ __('Issued') }}</th><th>{{ __('Due') }}</th>
                            <th class="text-right">{{ __('Total') }}</th><th class="text-right">{{ __('Left to pay') }}</th><th>{{ __('State') }}</th></tr></thead>
                        <tbody>
                            @forelse ($invoices as $invoice)
                                <tr wire:key="inv-{{ $invoice->id }}" class="{{ $invoice->status === 'cancelled' ? 'text-slate-400' : '' }}">
                                    <td class="whitespace-nowrap"><a class="link" href="{{ route('platform.invoices.show', $invoice->id) }}">{{ $invoice->invoice_number }}</a>
                                        @if ($invoice->source === 'renewal') <span class="badge">{{ __('Renewal') }}</span> @endif</td>
                                    <td>{{ $invoice->church_name }}</td>
                                    <td class="whitespace-nowrap">{{ Labels::day($invoice->issued_on) }}</td>
                                    <td class="whitespace-nowrap">{{ Labels::day($invoice->due_on) }}</td>
                                    <td class="whitespace-nowrap text-right tabular-nums">{{ trim($invoice->currency_code) }} {{ Labels::money($invoice->total) }}</td>
                                    <td class="text-right tabular-nums">{{ Labels::money($invoice->balance) }}</td>
                                    <td class="whitespace-nowrap"><span class="{{ $invoice->status === 'paid' ? 'badge-green' : ($invoice->is_overdue ? 'badge-red' : ($invoice->status === 'cancelled' ? 'badge' : 'badge-amber')) }}">{{ Invoices::state($invoice) }}</span></td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-slate-600">{{ __('No invoices here.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <form wire:submit="saveSettings" class="card space-y-3 self-start">
            <h2 class="h2">{{ __('Billing settings') }}</h2>
            <x-input label="Invoices are from (name)" name="s.seller_name" />
            <x-input label="Address" name="s.seller_address" />
            <x-input label="TIN" name="s.seller_tax_id" />
            <x-input label="How a church pays" name="s.payment_instructions" type="textarea"
                     hint="Bank account, mobile money number. Shown to the church and printed on the invoice." />
            <x-input label="Days to pay an invoice issued by hand" name="s.due_days" type="number" min="0" max="90" />
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="autoRenew"> {{ __('Issue renewal invoices automatically') }}</label>
            <x-input label="Days before a subscription ends that its renewal invoice is issued" name="s.invoice_days_before" type="number" min="1" max="90" />
            <x-input label="Package invoiced when the free first period ends" name="s.plan_after_trial" :options="$paidPlans" empty="None: renew by hand" />
            <button type="submit" class="btn">{{ __('Save') }}</button>
        </form>
    </div>
</div>
