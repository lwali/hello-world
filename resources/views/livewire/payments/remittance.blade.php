@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Remittance') }}</h1>
        <p class="hint">{{ __('Tithe and conference offerings are held for the conference until they are sent on. One person prepares the remittance and a second person approves it under Payment vouchers.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <form wire:submit="prepare" class="card mb-4">
        <h2 class="h2">{{ __('What is owed to the conference') }}</h2>
        <div class="overflow-x-auto">
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Fund') }}</th><th>{{ __('Goes to') }}</th><th class="text-right">{{ __('Owed') }} ({{ $currency }})</th><th class="text-right">{{ __('On a remittance not yet paid') }}</th>
                    @if ($canPrepare) @if ($accountId !== '') <th class="text-right">{{ __('In the chosen account') }}</th> @endif <th>{{ __('Remit now') }}</th> @endif</tr></thead>
                <tbody>
                    @foreach ($owed as $fund)
                        <tr wire:key="f-{{ $fund->fund_id }}">
                            <td>{{ Labels::local($fund->name, $fund->name_local) }}</td>
                            <td>{{ $fund->conference }}</td>
                            <td class="text-right tabular-nums" data-test="owed-{{ $fund->code }}">{{ Labels::money($fund->amount_due) }}</td>
                            <td class="text-right tabular-nums">{{ $fund->waiting > 0 ? Labels::money($fund->waiting) : '' }}</td>
                            @if ($canPrepare)
                                @if ($accountId !== '') <td class="text-right tabular-nums">{{ Labels::money($inAccount[$fund->fund_id] ?? 0) }}</td> @endif
                                <td>
                                    <input type="text" inputmode="decimal" class="field-sm w-40" wire:model="amounts.{{ $fund->fund_id }}" aria-label="{{ __('Amount to remit for :fund', ['fund' => $fund->name]) }}">
                                    @error('amounts.'.$fund->fund_id) <p class="error" role="alert">{{ $message }}</p> @enderror
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    <tr class="font-medium"><td colspan="2">{{ __('Total') }}</td><td class="text-right tabular-nums">{{ Labels::money($owed->sum('amount_due')) }}</td><td class="text-right tabular-nums">{{ $owed->sum('waiting') > 0 ? Labels::money($owed->sum('waiting')) : '' }}</td>@if ($canPrepare) <td colspan="2"></td> @endif</tr>
                </tbody>
            </table>
        </div>

        @if ($canPrepare)
            <h2 class="h2 mt-4">{{ __('Prepare a remittance') }}</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="f-accountId" class="label">{{ __('Pay from') }}</label>
                    <select id="f-accountId" class="field-sm" wire:model.live="accountId">
                        <option value="">{{ __('Choose') }}</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }} ({{ __('holds :amount', ['amount' => Labels::money($account->holds)]) }})</option>
                        @endforeach
                    </select>
                    @error('accountId') <p class="error" role="alert">{{ $message }}</p> @enderror
                </div>
                <x-input label="Way of paying" name="method" :options="array_intersect_key(Labels::PAYMENT_METHOD, array_flip($methods))" live />
                <x-input label="Period from" name="periodStart" type="date" />
                <x-input label="Period to" name="periodEnd" type="date" />
                <x-input label="Date" name="paymentDate" type="date" />
                @if ($method === 'cheque')
                    <x-input label="Cheque number" name="chequeNumber" />
                @elseif ($method !== 'cash')
                    <x-input label="Slip or transaction number" name="reference" hint="Needed before it is paid. It can be added when paying." />
                @endif
                <x-input label="Note on the voucher" name="description" class="sm:col-span-2" />
            </div>
            <p class="mt-2 text-xs text-slate-500">{{ __('Leave a fund empty to leave it out. A fund is remitted from its own money in the chosen account, so bank the collections first.') }}</p>
            <button type="submit" class="btn mt-3">{{ __('Send the remittance for approval') }}</button>
        @endif
    </form>

    <div class="card overflow-x-auto">
        <h2 class="h2">{{ __('Remittances of the last 12 months') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Number') }}</th><th>{{ __('Period') }}</th><th>{{ __('Paid from') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('State') }}</th></tr></thead>
            <tbody>
                @forelse ($vouchers as $v)
                    <tr wire:key="v-{{ $v->id }}">
                        <td class="whitespace-nowrap"><a class="link" href="{{ route('payments.show', $v->id) }}">{{ $v->voucher_number ?: __('Open it') }}</a><div class="text-xs text-slate-500">{{ Labels::date($v->payment_date) }}</div></td>
                        <td>{{ __(':from to :to', ['from' => Labels::day($v->period_start), 'to' => Labels::day($v->period_end)]) }}</td>
                        <td>{{ $v->account_name }}<div class="text-xs text-slate-500">{{ Labels::of('PAYMENT_METHOD', $v->method) }} {{ $v->cheque_number ?: $v->reference }}</div></td>
                        <td class="text-right tabular-nums">{{ Labels::money($v->total_amount) }}</td>
                        <td><span class="{{ $v->status === 'paid' ? 'badge-green' : ($v->status === 'voided' ? 'badge-red' : 'badge-amber') }}">{{ Labels::of('PAYMENT_STATUS', $v->status) }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No remittance in the last 12 months.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
