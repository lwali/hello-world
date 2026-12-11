@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Payer floats') }}</h1>
        <p class="hint">{{ __('A float is money given to a payer to pay approved requests from. One person asks to give it or to take it back, and a second person approves. A float is the church\'s own money: money held for the conference is never given out.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($canAsk)
        <form wire:submit="give" class="card mb-4">
            <h2 class="h2">{{ __('Give a float') }}</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="f-fromId" class="label">{{ __('From') }}</label>
                    <select id="f-fromId" class="field-sm" wire:model="fromId">
                        <option value="">{{ __('Choose') }}</option>
                        @foreach ($sources as $account)
                            <option value="{{ $account->id }}">{{ $account->name }} ({{ __(':amount of the church\'s own money', ['amount' => Labels::money($account->own)]) }})</option>
                        @endforeach
                    </select>
                    @error('fromId') <p class="error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="f-payerId" class="label">{{ __('To the payer') }}</label>
                    <select id="f-payerId" class="field-sm" wire:model="payerId">
                        <option value="">{{ __('Choose') }}</option>
                        @foreach ($payers as $account)
                            <option value="{{ $account->id }}">{{ $account->payer }} ({{ $account->name }})</option>
                        @endforeach
                    </select>
                    @error('payerId') <p class="error" role="alert">{{ $message }}</p> @enderror
                </div>
                <x-input label="{{ __('Amount') }} ({{ $currency }})" name="amount" inputmode="decimal" />
                <x-input label="Date" name="transferDate" type="date" />
                <x-input label="Slip or transaction number" name="reference" hint="Only when the float comes from a bank or mobile money account." />
                <x-input label="What the float is for" name="description" class="sm:col-span-2" />
            </div>
            @if (! $payers)
                <p class="error" role="alert">{{ __('No drawer or petty cash box has a person in charge yet. The Administrator names the payer under Money accounts.') }}</p>
            @endif
            <button type="submit" class="btn mt-3">{{ __('Ask for the float') }}</button>
        </form>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Waiting for approval') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('What') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th>{{ __('Date') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Asked by') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($waiting as $t)
                    <tr wire:key="w-{{ $t->id }}">
                        <td>{{ Labels::of('TRANSFER_KIND', $t->kind) }}
                            @if ($t->float_number) <div class="text-xs text-slate-500">{{ __('Float :number', ['number' => $t->float_number]) }}</div> @endif
                            @if ($t->description) <div class="text-xs text-slate-500">{{ $t->description }}</div> @endif
                            @if (in_array('bank', [$t->from_kind, $t->to_kind], true) || in_array('mobile_money', [$t->from_kind, $t->to_kind], true))
                                <div class="text-xs text-slate-500">{{ __('Slip number') }}: {{ $t->reference ?: __('Not given yet') }}</div>
                            @endif</td>
                        <td>{{ $t->from_name }}</td><td>{{ $t->to_name }}</td>
                        <td class="whitespace-nowrap">{{ Labels::date($t->transfer_date) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                        <td>{{ $t->requested_by_name }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($t->requested_by === $me)
                                @if (in_array('bank', [$t->from_kind, $t->to_kind], true) || in_array('mobile_money', [$t->from_kind, $t->to_kind], true))
                                    <button type="button" class="link" wire:click="show('slip', '{{ $t->id }}')">{{ $t->reference ? __('Change the slip number') : __('Add the slip number') }}</button>
                                @endif
                                <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="withdraw('{{ $t->id }}')" wire:confirm="{{ __('Withdraw this request? No money moves.') }}">{{ __('withdraw') }}</button>
                            @elseif ($canApprove)
                                <button type="button" class="btn" wire:click="approve('{{ $t->id }}')"
                                        wire:confirm="{{ __('Approve moving :amount from :from to :to?', ['amount' => $currency.' '.Labels::money($t->amount), 'from' => $t->from_name, 'to' => $t->to_name]) }}">{{ __('Approve') }}</button>
                                <button type="button" class="btn-light" wire:click="show('refuse', '{{ $t->id }}')">{{ __('Refuse') }}</button>
                            @else
                                <span class="text-slate-500">{{ __('Someone else approves it') }}</span>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'refuse:'.$t->id)
                        <tr wire:key="wr-{{ $t->id }}" class="bg-slate-50"><td colspan="7">
                            <form wire:submit="refuse('{{ $t->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why it is refused" name="reason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">{{ __('Refuse') }}</button>
                                <button type="button" class="btn-light" wire:click="show('refuse', '{{ $t->id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @elseif ($open === 'slip:'.$t->id)
                        <tr wire:key="ws-{{ $t->id }}" class="bg-slate-50"><td colspan="7">
                            <form wire:submit="saveSlip('{{ $t->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Slip or transaction number" name="reason" />
                                <button type="submit" class="btn">{{ __('Save') }}</button>
                                <button type="button" class="btn-light" wire:click="show('slip', '{{ $t->id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="text-slate-600">{{ __('No float or return is waiting.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Floats with money left') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Float') }}</th><th>{{ __('Payer') }}</th><th class="text-right">{{ __('Given') }} ({{ $currency }})</th><th class="text-right">{{ __('Paid out') }}</th><th class="text-right">{{ __('Returned') }}</th><th class="text-right">{{ __('Left') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($floats as $f)
                    <tr wire:key="f-{{ $f->float_id }}" @class(['bg-teal-50' => $detail === $f->float_id])>
                        <td class="whitespace-nowrap">{{ $f->transfer_number }}<div class="text-xs text-slate-500">{{ Labels::date($f->transfer_date) }}, {{ __('from :account', ['account' => $f->issued_from_money_account]) }}</div>
                            @if ($f->description) <div class="text-xs text-slate-500">{{ $f->description }}</div> @endif</td>
                        <td>{{ $f->payer_name }}<div class="text-xs text-slate-500">{{ $f->payer_money_account }}</div></td>
                        <td class="text-right tabular-nums">{{ Labels::money($f->issued) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($f->paid_out) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($f->returned) }}</td>
                        <td class="text-right tabular-nums font-medium" data-test="left-{{ $f->transfer_number }}">{{ Labels::money($f->outstanding) }}
                            @if ($f->vouchers_waiting > 0) <div class="text-xs font-normal text-slate-500">{{ __(':amount on vouchers not yet paid', ['amount' => Labels::money($f->vouchers_waiting)]) }}</div> @endif
                            @if ($f->return_pending > 0) <div class="text-xs font-normal text-slate-500">{{ __(':amount waiting to go back', ['amount' => Labels::money($f->return_pending)]) }}</div> @endif</td>
                        <td class="whitespace-nowrap text-right">
                            <button type="button" class="link" wire:click="details('{{ $f->float_id }}')">{{ $detail === $f->float_id ? __('Hide') : __('Vouchers and returns') }}</button>
                            @if ($canPay && $f->free_to_use > 0)
                                <a class="link ml-2" href="{{ route('payments.index', ['float' => $f->float_id]) }}">{{ __('Pay from it') }}</a>
                            @endif
                            @if ($canAsk && $f->outstanding - $f->return_pending > 0)
                                <button type="button" class="link ml-2" wire:click="show('back', '{{ $f->float_id }}')">{{ __('Take back') }}</button>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'back:'.$f->float_id)
                        <tr wire:key="fb-{{ $f->float_id }}" class="bg-slate-50"><td colspan="7">
                            <form wire:submit="takeBack('{{ $f->float_id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="{{ __('Amount to take back') }} ({{ $currency }})" name="backAmount" inputmode="decimal" placeholder="{{ Labels::money($f->outstanding - $f->return_pending) }}"
                                         hint="Leave it empty to take back all that is left. It goes back to the account the float came from, when a second person approves." />
                                <button type="submit" class="btn">{{ __('Ask to take it back') }}</button>
                                <button type="button" class="btn-light" wire:click="show('back', '{{ $f->float_id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                    @if ($detail === $f->float_id)
                        <tr wire:key="fd-{{ $f->float_id }}" class="bg-slate-50"><td colspan="7">@include('livewire.banking.partials.float-detail')</td></tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="text-slate-600">{{ __('No payer holds a float.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <h2 class="h2">{{ __('Floats used up or returned in the last 90 days') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Float') }}</th><th>{{ __('Payer') }}</th><th class="text-right">{{ __('Given') }} ({{ $currency }})</th><th class="text-right">{{ __('Paid out') }}</th><th class="text-right">{{ __('Returned') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($settled as $f)
                    <tr wire:key="s-{{ $f->float_id }}" @class(['bg-teal-50' => $detail === $f->float_id])>
                        <td class="whitespace-nowrap">{{ $f->transfer_number }}<div class="text-xs text-slate-500">{{ Labels::date($f->transfer_date) }}, {{ __('from :account', ['account' => $f->issued_from_money_account]) }}</div></td>
                        <td>{{ $f->payer_name }}<div class="text-xs text-slate-500">{{ $f->payer_money_account }}</div></td>
                        <td class="text-right tabular-nums">{{ Labels::money($f->issued) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($f->paid_out) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($f->returned) }}</td>
                        <td class="text-right"><button type="button" class="link" wire:click="details('{{ $f->float_id }}')">{{ $detail === $f->float_id ? __('Hide') : __('Vouchers and returns') }}</button></td>
                    </tr>
                    @if ($detail === $f->float_id)
                        <tr wire:key="sd-{{ $f->float_id }}" class="bg-slate-50"><td colspan="6">@include('livewire.banking.partials.float-detail')</td></tr>
                    @endif
                @empty
                    <tr><td colspan="6" class="text-slate-600">{{ __('No float was used up or returned in the last 90 days.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
