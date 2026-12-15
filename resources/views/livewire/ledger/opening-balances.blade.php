@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Opening balances') }}</h1>
        <p class="hint">{{ __('What the church held on the day it starts on the system, from its own books: how much of each fund is in each drawer, safe and bank account.') }}
            {{ __('Nothing is in the ledger until the Treasurer has checked every figure and signed them off.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card mb-4">
        @if ($signedOff)
            <p><span class="badge-green" data-test="state">{{ __('Signed off') }}</span>
                @if ($nil)
                    {{ __('by :name on :when: the church starts with no balances.', ['name' => $statement->signed_off_by_name, 'when' => Labels::time($statement->signed_off_at, $tz)]) }}
                @else
                {{ __('by :name on :when, as entry :number.', ['name' => $statement->signed_off_by_name, 'when' => Labels::time($statement->signed_off_at, $tz), 'number' => $statement->entry_number]) }}
                @endif
                @if ($statement->times_signed_off > 1) {{ __('Signed off :count times.', ['count' => $statement->times_signed_off]) }} @endif</p>
            <p class="hint mt-1">{{ __('The balances are as at :date.', ['date' => Labels::date($statement->as_of_date)]) }} @if ($statement->notes) {{ $statement->notes }} @endif</p>
        @elseif ($statement)
            <p><span class="badge-amber" data-test="state">{{ __('Draft') }}</span>
                {{ __('Last typed by :name on :when.', ['name' => $statement->entered_by_name, 'when' => Labels::time($statement->entered_at, $tz)]) }}</p>
            @if ($statement->reopen_reason)
                <p class="hint mt-1">{{ __('Reopened by :name on :when: :reason', ['name' => $statement->reopened_by_name, 'when' => Labels::time($statement->reopened_at, $tz), 'reason' => $statement->reopen_reason]) }}</p>
            @endif
        @else
            <p><span class="badge" data-test="state">{{ __('Not typed yet') }}</span></p>
        @endif
    </div>

    <form wire:submit="save" class="card mb-4">
        @unless ($signedOff)
            <div class="mb-3 grid gap-3 sm:grid-cols-3">
                <x-input label="Balances as at" name="asOf" type="date" hint="The first day the church works in the system" />
                <x-input label="Note (optional)" name="notes" class="sm:col-span-2" hint="For example, the book or statement the figures come from" />
            </div>
        @endunless

        <div class="overflow-x-auto">
            <table class="tbl">
                <thead>
                    <tr><th>{{ __('Fund') }}</th>
                        @foreach ($accounts as $account)
                            <th class="text-right">{{ $account->name }}<div class="text-xs font-normal text-slate-500">{{ $kinds[$account->kind] ?? '' }}</div></th>
                        @endforeach
                        <th class="text-right">{{ __('Fund total') }} ({{ $currency }})</th></tr>
                </thead>
                <tbody>
                    @foreach ($funds as $fund)
                        <tr wire:key="f-{{ $fund->id }}">
                            <td class="min-w-56">{{ Labels::local($fund->name, $fund->name_local) }}<div class="text-xs text-slate-500">{{ Labels::of('FUND_CLASS', $fund->fund_class) }}</div></td>
                            @foreach ($accounts as $account)
                                <td class="text-right tabular-nums">
                                    @if ($signedOff || ! $canEnter)
                                        {{ ($amounts[$fund->id][$account->id] ?? '') !== '' ? Labels::money(str_replace(',', '', $amounts[$fund->id][$account->id])) : '' }}
                                    @else
                                        <input type="text" inputmode="decimal" class="field-sm w-32 text-right" wire:model.live.blur="amounts.{{ $fund->id }}.{{ $account->id }}"
                                               aria-label="{{ __(':fund in :account', ['fund' => $fund->name, 'account' => $account->name]) }}">
                                        @error('amounts.'.$fund->id.'.'.$account->id) <p class="error" role="alert">{{ $message }}</p> @enderror
                                    @endif
                                </td>
                            @endforeach
                            <td class="text-right font-medium tabular-nums" data-test="fund-{{ $fund->code }}">{{ Labels::money($byFund[$fund->id] ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold"><td>{{ __('Account total') }}</td>
                        @foreach ($accounts as $account)
                            <td @class(['text-right tabular-nums', 'text-red-700' => ($byAccount[$account->id] ?? 0) < 0])>{{ Labels::money($byAccount[$account->id] ?? 0) }}</td>
                        @endforeach
                        <td class="text-right tabular-nums" data-test="total">{{ Labels::money($total) }}</td></tr>
                </tfoot>
            </table>
        </div>

        <p class="mt-3 text-sm">{{ __('The church\'s own funds') }}: <strong class="tabular-nums">{{ Labels::money($church) }}</strong>.
            {{ __('Held for the conference') }}: <strong class="tabular-nums">{{ Labels::money($conference) }}</strong>.</p>
        <p class="hint mt-1">{{ __('Check each fund total against the church\'s books, and each account total against the cash counted and the bank and mobile money statements of that day.') }}
            {{ __('A fund may start below zero if the books have it so; a drawer, safe or bank account may not.') }}
            {{ __('Tithe and conference offerings not yet sent on are typed against their own funds, so they show as owed to the conference.') }}</p>

        @if (! $signedOff && $canEnter)
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="submit" class="btn-light">{{ __('Save as a draft') }}</button>
                @if ($canSignOff)
                    <button type="button" class="btn" wire:click="signOff"
                            wire:confirm="{{ __('Sign off the opening balances? They go into the ledger as they stand on this screen.') }}">{{ __('Sign off the opening balances') }}</button>
                    @unless ($hasFigures)
                        <button type="button" class="btn-light" wire:click="signOffNil" data-test="sign-off-nil"
                                wire:confirm="{{ __('Sign off that the church starts with no balances? Nothing is posted to the ledger.') }}">{{ __('The church starts with no balances') }}</button>
                    @endunless
                @else
                    <span class="hint self-center">{{ __('The Treasurer signs them off.') }}</span>
                @endif
            </div>
            @if ($canSignOff && ! $hasFigures)
                <p class="hint mt-2">{{ __('No figure is typed. If the church truly starts with nothing, press "The church starts with no balances". Otherwise type the figures first.') }}</p>
            @endif
        @endif
    </form>

    @if ($signedOff && $canSignOff)
        <form wire:submit="reopen" class="card space-y-2">
            <h2 class="h2">{{ $nil ? __('The church has balances after all') : __('A figure is wrong') }}</h2>
            <p class="hint">{{ $nil ? __('Reopen them to type the figures, then sign off again.') : __('Reopening takes the entry back out of the ledger on its own date. Correct the figure and sign off again.') }}</p>
            <x-input label="Why they have to be reopened" name="reopenReason" />
            <button type="submit" class="btn-danger">{{ __('Reopen the opening balances') }}</button>
        </form>
    @endif
</div>
