@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Payment vouchers') }}</h1>
        <p class="hint">{{ __('One person prepares a voucher for approved requests, a second person approves it, and then it is paid. Nobody approves a voucher they prepared. A payment that would take a fund below zero is refused.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($canPrepare)
        <form wire:submit="prepare" class="card mb-4">
            <h2 class="h2">{{ __('Prepare a voucher') }}</h2>
            @if ($payable->isEmpty())
                <p class="mt-2 text-slate-600">{{ __('No approved request is waiting to be paid. A request is approved under Expense requests.') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="tbl mt-2">
                        <thead><tr><th></th><th>{{ __('Request') }}</th><th>{{ __('What for') }}</th><th>{{ __('Fund') }}</th><th class="text-right">{{ __('Left to pay') }} ({{ $currency }})</th><th>{{ __('This voucher pays') }}</th></tr></thead>
                        <tbody>
                            @foreach ($payable as $r)
                                <tr wire:key="p-{{ $r->request_id }}">
                                    <td><input type="checkbox" id="c-{{ $r->request_id }}" value="{{ $r->request_id }}" wire:model.live="chosen" aria-label="{{ __('Pay :number', ['number' => $r->request_number]) }}"></td>
                                    <td class="whitespace-nowrap"><label for="c-{{ $r->request_id }}">{{ $r->request_number }}</label><div class="text-xs text-slate-500">{{ Labels::date($r->request_date) }}</div></td>
                                    <td>{{ $r->description }}
                                        <div class="text-xs text-slate-500">
                                            @if ($r->department) {{ $r->department }}. @endif
                                            @if ($r->payee_name) {{ __('To be paid to :name.', ['name' => $r->payee_name]) }} @endif
                                            @if ($r->needed_by) {{ __('Needed by :date.', ['date' => Labels::day($r->needed_by)]) }} @endif
                                        </div></td>
                                    <td>{{ Labels::local($r->fund_name, $r->fund_name_local) }}
                                        <div class="text-xs {{ $r->fund_holds < $r->free ? 'text-red-700' : 'text-slate-500' }}">{{ __('holds :amount', ['amount' => Labels::money($r->fund_holds)]) }}</div></td>
                                    <td class="text-right tabular-nums">{{ Labels::money($r->free) }}
                                        @if ($r->free < $r->total_amount) <div class="text-xs text-slate-500">{{ __('of :amount', ['amount' => Labels::money($r->total_amount)]) }}</div> @endif</td>
                                    <td>
                                        @if (in_array($r->request_id, $chosen, true))
                                            <input type="text" inputmode="decimal" class="field-sm w-36" wire:model="amounts.{{ $r->request_id }}" placeholder="{{ Labels::money($r->free) }}" aria-label="{{ __('Amount for :number', ['number' => $r->request_number]) }}">
                                            @error('amounts.'.$r->request_id) <p class="error" role="alert">{{ $message }}</p> @enderror
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @error('chosen') <p class="error" role="alert">{{ $message }}</p> @enderror
                <p class="mt-1 text-xs text-slate-500">{{ __('Leave the amount empty to pay all that is left of a request.') }}</p>

                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @if ($floats->isNotEmpty())
                        <div>
                            <label for="f-floatId" class="label">{{ __('From a payer\'s float') }}</label>
                            <select id="f-floatId" class="field-sm" wire:model.live="floatId">
                                <option value="">{{ __('No, from an account') }}</option>
                                @foreach ($floats as $float)
                                    <option value="{{ $float->float_id }}">{{ $float->transfer_number }}, {{ $float->payer_name }} ({{ __(':amount left', ['amount' => Labels::money($float->free_to_use)]) }})</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    @if ($floatId !== '')
                        <div><span class="label">{{ __('Pay from') }}</span><p class="mt-1 text-sm">{{ __(':account, in cash', ['account' => $floats[$floatId]->payer_money_account]) }}</p></div>
                    @else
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
                    @endif
                    <x-input label="Paid to" name="payeeId" :options="$payees" empty="As on the request" />
                    <x-input label="Date" name="paymentDate" type="date" />
                    @if ($method === 'cheque')
                        <x-input label="Cheque number" name="chequeNumber" />
                    @elseif ($method !== 'cash')
                        <x-input label="Slip or transaction number" name="reference" hint="Needed before it is paid. It can be added when paying." />
                    @endif
                    <x-input label="Note on the voucher" name="description" class="sm:col-span-2" />
                </div>
                <button type="submit" class="btn mt-3">{{ __('Send the voucher for approval') }}</button>
            @endif
        </form>
    @endif

    @if ($back->isNotEmpty())
        <div class="card mb-4 overflow-x-auto">
            <h2 class="h2">{{ __('Sent back to the person who prepared them') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Voucher') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Prepared by') }}</th><th>{{ __('Why it came back') }}</th><th></th></tr></thead>
                <tbody>
                    @foreach ($back as $v)
                        <tr wire:key="b-{{ $v->id }}">
                            <td>@include('livewire.payments.partials.voucher-what', ['v' => $v])</td>
                            <td class="text-right tabular-nums">{{ Labels::money($v->total_amount) }}</td>
                            <td>{{ $v->prepared_by_name }}</td>
                            <td>{{ $v->returned_note }}@if ($v->returned_by_name) <div class="text-xs text-slate-500">{{ $v->returned_by_name }}, {{ Labels::time($v->returned_at, $tz) }}</div> @endif</td>
                            <td class="whitespace-nowrap text-right">
                                @if ($v->prepared_by === $me)
                                    <button type="button" class="btn" wire:click="resend('{{ $v->id }}')">{{ __('Send again') }}</button>
                                    <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="discard('{{ $v->id }}')" wire:confirm="{{ __('Discard this voucher? Nothing was paid.') }}">{{ __('discard') }}</button>
                                @else
                                    <span class="text-slate-500">{{ __('With the person who prepared it') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Waiting for approval') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Voucher') }}</th><th>{{ __('Date') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Prepared by') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($waiting as $v)
                    <tr wire:key="w-{{ $v->id }}">
                        <td>@include('livewire.payments.partials.voucher-what', ['v' => $v])</td>
                        <td class="whitespace-nowrap">{{ Labels::date($v->payment_date) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($v->total_amount) }}</td>
                        <td>{{ $v->prepared_by_name }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($v->prepared_by === $me)
                                <button type="button" class="text-xs text-red-700 underline" wire:click="discard('{{ $v->id }}')" wire:confirm="{{ __('Discard this voucher? Nothing was paid.') }}">{{ __('discard') }}</button>
                            @elseif ($canApprove)
                                <button type="button" class="btn" wire:click="approve('{{ $v->id }}')"
                                        wire:confirm="{{ __('Approve paying :amount from :account?', ['amount' => $currency.' '.Labels::money($v->total_amount), 'account' => $v->account_name]) }}">{{ __('Approve') }}</button>
                                <button type="button" class="btn-light" wire:click="show('back', '{{ $v->id }}')">{{ __('Send back') }}</button>
                            @else
                                <span class="text-slate-500">{{ __('Someone else approves it') }}</span>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'back:'.$v->id)
                        <tr wire:key="wb-{{ $v->id }}" class="bg-slate-50"><td colspan="5">
                            <form wire:submit="sendBack('{{ $v->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why it is sent back" name="reason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">{{ __('Send the voucher back') }}</button>
                                <button type="button" class="btn-light" wire:click="show('back', '{{ $v->id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No voucher is waiting.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Approved, to be paid') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Voucher') }}</th><th>{{ __('Date') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Approved by') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($approved as $v)
                    <tr wire:key="a-{{ $v->id }}">
                        <td>@include('livewire.payments.partials.voucher-what', ['v' => $v])</td>
                        <td class="whitespace-nowrap">{{ Labels::date($v->payment_date) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($v->total_amount) }}</td>
                        <td>{{ $v->approved_by_name }}<div class="text-xs text-slate-500">{{ Labels::time($v->approved_at, $tz) }}</div></td>
                        <td class="whitespace-nowrap text-right">
                            @if ($v->method !== 'cash' && ! $v->reference && ! $v->cheque_number)
                                <button type="button" class="btn" wire:click="show('pay', '{{ $v->id }}')">{{ __('Pay') }}</button>
                            @else
                                <button type="button" class="btn" wire:click="pay('{{ $v->id }}')"
                                        wire:confirm="{{ __('Record that :amount was paid from :account?', ['amount' => $currency.' '.Labels::money($v->total_amount), 'account' => $v->account_name]) }}">{{ __('Pay') }}</button>
                            @endif
                            @if ($canApprove)
                                <button type="button" class="btn-light" wire:click="show('unapprove', '{{ $v->id }}')">{{ __('Withdraw the approval') }}</button>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'pay:'.$v->id)
                        <tr wire:key="ap-{{ $v->id }}" class="bg-slate-50"><td colspan="5">
                            <form wire:submit="pay('{{ $v->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Slip or transaction number" name="payReference" hint="As the bank or mobile money statement will show it." />
                                <button type="submit" class="btn">{{ __('Record the payment') }}</button>
                                <button type="button" class="btn-light" wire:click="show('pay', '{{ $v->id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @elseif ($open === 'unapprove:'.$v->id)
                        <tr wire:key="au-{{ $v->id }}" class="bg-slate-50"><td colspan="5">
                            <form wire:submit="withdrawApproval('{{ $v->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why the approval is withdrawn" name="reason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">{{ __('Withdraw the approval') }}</button>
                                <button type="button" class="btn-light" wire:click="show('unapprove', '{{ $v->id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No approved voucher is waiting to be paid.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($voids->isNotEmpty())
        <div class="card mb-4 overflow-x-auto">
            <h2 class="h2">{{ __('Voids waiting for approval') }}</h2>
            <p class="hint">{{ __('Approving puts the money back in the account and the fund, and the request can be paid again.') }}</p>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Voucher') }}</th><th>{{ __('What is voided') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Asked by') }}</th><th>{{ __('Why') }}</th><th></th></tr></thead>
                <tbody>
                    @foreach ($voids as $v)
                        <tr wire:key="v-{{ $v->id }}">
                            <td class="whitespace-nowrap"><a class="link" href="{{ route('payments.show', $v->id) }}">{{ $v->voucher_number }}</a><div class="text-xs text-slate-500">{{ Labels::voucherTitle($v) }}</div></td>
                            <td>{{ $v->void_document_type === 'payment_line' ? __('Line :number only', ['number' => $v->void_line_no]) : __('The whole voucher') }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($v->void_document_type === 'payment_line' ? $v->void_line_amount : $v->standing_amount) }}</td>
                            <td>{{ $v->void_requested_by_name }}</td><td>{{ $v->void_request_reason }}</td>
                            <td class="whitespace-nowrap text-right">
                                @if ($v->void_requested_by === $me)
                                    <button type="button" class="text-xs text-red-700 underline" wire:click="withdrawVoid('{{ $v->void_request_id }}')">{{ __('withdraw') }}</button>
                                @elseif ($canApprove)
                                    <button type="button" class="btn" wire:click="approveVoid('{{ $v->void_request_id }}')"
                                            wire:confirm="{{ __('Void this payment of :number? The money goes back to :account.', ['number' => $v->voucher_number, 'account' => $v->account_name]) }}">{{ __('Approve the void') }}</button>
                                    <button type="button" class="btn-light" wire:click="show('refuse-void', '{{ $v->id }}')">{{ __('Refuse') }}</button>
                                @else
                                    <span class="text-slate-500">{{ __('Someone else approves it') }}</span>
                                @endif
                            </td>
                        </tr>
                        @if ($open === 'refuse-void:'.$v->id)
                            <tr wire:key="vr-{{ $v->id }}" class="bg-slate-50"><td colspan="6">
                                <form wire:submit="refuseVoid('{{ $v->void_request_id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="Why the void is refused" name="reason" class="min-w-72 flex-1" />
                                    <button type="submit" class="btn">{{ __('Refuse the void') }}</button>
                                    <button type="button" class="btn-light" wire:click="show('refuse-void', '{{ $v->id }}')">{{ __('Not now') }}</button>
                                </form>
                            </td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="card overflow-x-auto">
        <h2 class="h2">{{ __('Paid in the last 90 days') }}</h2>
        <p class="hint">{{ __('Open a voucher to print it or to ask for a void.') }}</p>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Number') }}</th><th>{{ __('Voucher') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('State') }}</th></tr></thead>
            <tbody>
                @forelse ($recent as $v)
                    <tr wire:key="d-{{ $v->id }}">
                        <td class="whitespace-nowrap"><a class="link" href="{{ route('payments.show', $v->id) }}">{{ $v->voucher_number }}</a><div class="text-xs text-slate-500">{{ Labels::date($v->payment_date) }}</div></td>
                        <td>@include('livewire.payments.partials.voucher-what', ['v' => $v])</td>
                        <td class="text-right tabular-nums">{{ Labels::money($v->total_amount) }}
                            @if ($v->status === 'paid' && $v->standing_amount < $v->total_amount) <div class="text-xs text-slate-500">{{ __(':amount still stands', ['amount' => Labels::money($v->standing_amount)]) }}</div> @endif</td>
                        <td><span class="{{ $v->status === 'paid' ? 'badge-green' : 'badge-red' }}">{{ Labels::of('PAYMENT_STATUS', $v->status) }}</span>
                            <div class="text-xs text-slate-500">
                                {{ __('Prepared by :name.', ['name' => $v->prepared_by_name]) }}
                                {{ __('Approved by :name.', ['name' => $v->approved_by_name]) }}
                                {{ __('Paid by :name, :time.', ['name' => $v->paid_by_name, 'time' => Labels::time($v->paid_at, $tz)]) }}
                                @if ($v->status === 'voided') {{ __('Voided: :reason', ['reason' => $v->void_reason]) }} @endif
                                @if ($v->void_request_id) {{ __('A void is waiting for approval.') }} @endif
                            </div></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-slate-600">{{ __('No voucher was paid in the last 90 days.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
