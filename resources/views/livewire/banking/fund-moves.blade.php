@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Moves between funds') }}</h1>
        <p class="hint">{{ __('One person asks to move money from one fund to another, and a second person approves it. The money stays in the same account; only the fund it belongs to changes. Money held for the conference is never moved, and no fund goes below zero.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($canAsk)
        <form wire:submit="ask" class="card mb-4">
            <h2 class="h2">{{ __('Ask to move money') }}</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="f-fromFund" class="label">{{ __('From the fund') }}</label>
                    <select id="f-fromFund" class="field-sm" wire:model.live="fromFund">
                        <option value="">{{ __('Choose') }}</option>
                        @foreach ($funds as $fund)
                            <option value="{{ $fund->id }}">{{ Labels::local($fund->name, $fund->name_local) }} ({{ __('holds :amount', ['amount' => Labels::money($fund->balance)]) }})</option>
                        @endforeach
                    </select>
                    @error('fromFund') <p class="error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="f-toFund" class="label">{{ __('To the fund') }}</label>
                    <select id="f-toFund" class="field-sm" wire:model="toFund">
                        <option value="">{{ __('Choose') }}</option>
                        @foreach ($funds as $fund)
                            @if ($fund->id !== $fromFund)
                                <option value="{{ $fund->id }}">{{ Labels::local($fund->name, $fund->name_local) }}</option>
                            @endif
                        @endforeach
                    </select>
                    @error('toFund') <p class="error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="f-accountId" class="label">{{ __('Where the money sits') }}</label>
                    <select id="f-accountId" class="field-sm" wire:model="accountId">
                        <option value="">{{ __('Choose') }}</option>
                        @foreach ($holders as $account)
                            <option value="{{ $account->id }}">{{ $account->name }} ({{ __(':amount of this fund', ['amount' => Labels::money($account->free)]) }})</option>
                        @endforeach
                    </select>
                    @error('accountId') <p class="error" role="alert">{{ $message }}</p> @enderror
                    @if ($fromFund !== '' && ! $holders) <p class="error" role="alert">{{ __('No money account holds any of this fund.') }}</p> @endif
                </div>
                <x-input label="{{ __('Amount') }} ({{ $currency }})" name="amount" inputmode="decimal" />
                <x-input label="Date" name="transferDate" type="date" />
                <x-input label="Board minute" name="boardMinute" hint="The board or business meeting decision, if there is one." />
                <x-input label="Why the money is moved" name="why" class="sm:col-span-2" />
            </div>
            <button type="submit" class="btn mt-3">{{ __('Ask for the move') }}</button>
        </form>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Waiting for approval') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('From the fund') }}</th><th>{{ __('To the fund') }}</th><th>{{ __('Date') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Why') }}</th><th>{{ __('Asked by') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($waiting as $t)
                    <tr wire:key="w-{{ $t->id }}">
                        <td>{{ Labels::local($t->from_name, $t->from_name_local) }}<div class="text-xs text-slate-500">{{ __('in :account', ['account' => $t->account_name]) }}</div></td>
                        <td>{{ Labels::local($t->to_name, $t->to_name_local) }}</td>
                        <td class="whitespace-nowrap">{{ Labels::date($t->transfer_date) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                        <td>{{ $t->reason }}@if ($t->board_minute) <div class="text-xs text-slate-500">{{ __('Board minute :minute', ['minute' => $t->board_minute]) }}</div> @endif</td>
                        <td>{{ $t->requested_by_name }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($t->requested_by === $me)
                                <button type="button" class="text-xs text-red-700 underline" wire:click="withdraw('{{ $t->id }}')" wire:confirm="{{ __('Withdraw this request? No money moves.') }}">{{ __('withdraw') }}</button>
                            @elseif ($canApprove)
                                <button type="button" class="btn" wire:click="approve('{{ $t->id }}')"
                                        wire:confirm="{{ __('Approve moving :amount from :from to :to?', ['amount' => $currency.' '.Labels::money($t->amount), 'from' => Labels::local($t->from_name, $t->from_name_local), 'to' => Labels::local($t->to_name, $t->to_name_local)]) }}">{{ __('Approve') }}</button>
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
                                <button type="submit" class="btn">{{ __('Refuse the move') }}</button>
                                <button type="button" class="btn-light" wire:click="show('refuse', '{{ $t->id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="text-slate-600">{{ __('No move is waiting.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($reversals->isNotEmpty())
        <div class="card mb-4 overflow-x-auto">
            <h2 class="h2">{{ __('Reversals waiting for approval') }}</h2>
            <p class="hint">{{ __('Approving puts the money back in the fund it came from.') }}</p>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Move') }}</th><th>{{ __('From the fund') }}</th><th>{{ __('To the fund') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Asked by') }}</th><th>{{ __('Why') }}</th><th></th></tr></thead>
                <tbody>
                    @foreach ($reversals as $t)
                        <tr wire:key="r-{{ $t->id }}">
                            <td class="whitespace-nowrap">{{ $t->transfer_number }}<div class="text-xs text-slate-500">{{ Labels::date($t->transfer_date) }}</div></td>
                            <td>{{ Labels::local($t->from_name, $t->from_name_local) }}</td><td>{{ Labels::local($t->to_name, $t->to_name_local) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                            <td>{{ $t->reversal_requested_by_name }}</td><td>{{ $t->reversal_reason }}</td>
                            <td class="whitespace-nowrap text-right">
                                @if ($t->reversal_requested_by === $me)
                                    <button type="button" class="text-xs text-red-700 underline" wire:click="withdrawReversal('{{ $t->reversal_request_id }}')">{{ __('withdraw') }}</button>
                                @elseif ($canApprove)
                                    <button type="button" class="btn" wire:click="approveReversal('{{ $t->reversal_request_id }}')"
                                            wire:confirm="{{ __('Reverse :number? :amount goes back to :from.', ['number' => $t->transfer_number, 'amount' => $currency.' '.Labels::money($t->amount), 'from' => Labels::local($t->from_name, $t->from_name_local)]) }}">{{ __('Approve the reversal') }}</button>
                                    <button type="button" class="btn-light" wire:click="show('refuse-reversal', '{{ $t->id }}')">{{ __('Refuse') }}</button>
                                @else
                                    <span class="text-slate-500">{{ __('Someone else approves it') }}</span>
                                @endif
                            </td>
                        </tr>
                        @if ($open === 'refuse-reversal:'.$t->id)
                            <tr wire:key="rr-{{ $t->id }}" class="bg-slate-50"><td colspan="7">
                                <form wire:submit="refuseReversal('{{ $t->reversal_request_id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="Why the reversal is refused" name="reason" class="min-w-72 flex-1" />
                                    <button type="submit" class="btn">{{ __('Refuse the reversal') }}</button>
                                    <button type="button" class="btn-light" wire:click="show('refuse-reversal', '{{ $t->id }}')">{{ __('Not now') }}</button>
                                </form>
                            </td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="card overflow-x-auto">
        <h2 class="h2">{{ __('Decided in the last 90 days') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Move') }}</th><th>{{ __('From the fund') }}</th><th>{{ __('To the fund') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Why') }}</th><th>{{ __('State') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($recent as $t)
                    <tr wire:key="d-{{ $t->id }}">
                        <td class="whitespace-nowrap">{{ $t->transfer_number ?: __('No number') }}<div class="text-xs text-slate-500">{{ Labels::date($t->transfer_date) }}</div></td>
                        <td>{{ Labels::local($t->from_name, $t->from_name_local) }}<div class="text-xs text-slate-500">{{ __('in :account', ['account' => $t->account_name]) }}</div></td>
                        <td>{{ Labels::local($t->to_name, $t->to_name_local) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                        <td>{{ $t->reason }}@if ($t->board_minute) <div class="text-xs text-slate-500">{{ __('Board minute :minute', ['minute' => $t->board_minute]) }}</div> @endif</td>
                        <td><span class="{{ $t->status === 'posted' ? 'badge-green' : ($t->status === 'reversed' ? 'badge-red' : 'badge') }}">{{ Labels::of('TRANSFER_STATUS', $t->status) }}</span>
                            <div class="text-xs text-slate-500">
                                {{ __('Asked by :name.', ['name' => $t->requested_by_name]) }}
                                @if ($t->status === 'posted' || $t->status === 'reversed') {{ __('Approved by :name, :time.', ['name' => $t->approved_by_name, 'time' => Labels::time($t->approved_at, $tz)]) }} @endif
                                @if ($t->status === 'reversed') {{ __('Reversed by :name at the request of :asker: :reason', ['name' => $t->reversal_decided_by_name, 'asker' => $t->reversal_requested_by_name, 'reason' => $t->reversal_reason]) }} @endif
                                @if ($t->status === 'rejected') {{ __('Refused by :name: :reason', ['name' => $t->refused_by_name, 'reason' => $t->rejection_reason]) }} @endif
                                @if ($t->status === 'cancelled') {{ __('Withdrawn') }}. @endif
                                @if ($t->status === 'posted' && $t->reversal_status === 'pending') {{ __('A reversal is waiting for approval.') }} @endif
                            </div></td>
                        <td class="whitespace-nowrap text-right">
                            @if ($t->status === 'posted' && $t->reversal_status !== 'pending')
                                <button type="button" class="link" wire:click="show('reverse', '{{ $t->id }}')">{{ __('Ask to reverse') }}</button>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'reverse:'.$t->id)
                        <tr wire:key="dv-{{ $t->id }}" class="bg-slate-50"><td colspan="7">
                            <form wire:submit="askReversal('{{ $t->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="{{ __('Why :number should be reversed', ['number' => $t->transfer_number]) }}" name="reason" class="min-w-72 flex-1" hint="A second person approves the reversal. The move stays on record." />
                                <button type="submit" class="btn">{{ __('Ask for the reversal') }}</button>
                                <button type="button" class="btn-light" wire:click="show('reverse', '{{ $t->id }}')">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="text-slate-600">{{ __('No move was decided in the last 90 days.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
