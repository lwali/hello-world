@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Gifts sent by members') }}</h1>
        <p class="hint">{{ __('What members entered in the member app: mobile money and bank gifts. Check that the money arrived, then verify it: the receipt is issued in your name. If the money differs, correct it and say why; if it cannot be found, turn it down with a reason. The member sees the outcome in the app.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($blocked)
        <p class="mb-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-800" role="alert" data-test="blocked">{{ $blocked }}.
            {{ __('Members can still send gifts; you check them once your close is approved.') }}
            <a class="link" href="{{ route('teller-day') }}">{{ __('My Sabbath close') }}</a></p>
    @endif

    <div class="mb-3 flex gap-2 text-sm">
        <button type="button" class="{{ $show === 'pending' ? 'btn' : 'btn-light' }}" wire:click="$set('show', 'pending')">{{ __('Waiting') }} ({{ $waiting }})</button>
        <button type="button" class="{{ $show === 'done' ? 'btn' : 'btn-light' }}" wire:click="$set('show', 'done')">{{ __('Dealt with') }}</button>
    </div>

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Sent') }}</th><th>{{ __('Paid by') }}</th><th>{{ __('For') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th></th></tr></thead>
            <tbody>
                @forelse ($gifts as $gift)
                    <tr wire:key="g-{{ $gift->collection_id }}" data-test="gift-{{ $gift->status }}">
                        <td><x-person-link :id="$gift->person_id">{{ $gift->giver_name }}</x-person-link> <span class="text-slate-500">{{ $gift->member_number }}</span>
                            @if ($gift->member_note) <div class="text-xs text-slate-500">{{ $gift->member_note }}</div> @endif</td>
                        <td class="whitespace-nowrap">{{ Labels::time($gift->submitted_at, $timezone) }}</td>
                        <td>{{ Labels::of('PAYMENT_METHOD', $gift->payment_method) }} <span class="font-medium">{{ $gift->payment_reference }}</span>
                            @if ($gift->payment_reference_date) <div class="text-xs text-slate-500">{{ __('paid :date', ['date' => Labels::day($gift->payment_reference_date)]) }}</div> @endif
                            @if ($gift->status === 'pending')
                                @if ($gift->already_receipted) <div><span class="badge-red">{{ __('This reference already has a receipt') }}</span></div>
                                @elseif ($gift->on_statement) <div><span class="badge-green">{{ __('On the loaded statement of :account', ['account' => $accountNames[$gift->statement_money_account_id] ?? '']) }}</span></div>
                                @else <div><span class="badge">{{ __('Not on a loaded statement yet') }}</span></div> @endif
                            @endif</td>
                        <td>{{ $gift->lines }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($gift->total_amount) }}
                            @if ($gift->correction_reason) <div class="text-xs text-amber-800">{{ __('received :amount', ['amount' => Labels::money($gift->received_amount)]) }}</div> @endif</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($gift->status === 'pending')
                                <button type="button" class="btn" wire:click="verify('{{ $gift->collection_id }}')">{{ __('Verify') }}</button>
                                <button type="button" class="btn-light" wire:click="turnDown('{{ $gift->collection_id }}')">{{ __('Turn down') }}</button>
                            @else
                                <span class="{{ ['verified' => 'badge-green', 'rejected' => 'badge-red'][$gift->status] ?? 'badge' }}">{{ Labels::of('MEMBER_GIFT_STATUS', $gift->status) }}</span>
                                @if ($gift->receipt_id) <div><a class="link" href="{{ route('receipts.show', $gift->receipt_id) }}">{{ $gift->receipt_number }}</a></div> @endif
                                @if ($gift->rejection_reason) <div class="max-w-56 whitespace-normal text-xs text-slate-500">{{ $gift->rejection_reason }}</div> @endif
                                @if ($gift->correction_reason) <div class="max-w-56 whitespace-normal text-xs text-slate-500">{{ $gift->correction_reason }}</div> @endif
                            @endif
                        </td>
                    </tr>

                    @if ($open && $openId === $gift->collection_id)
                        <tr wire:key="gv-{{ $gift->collection_id }}" class="bg-slate-50"><td colspan="6">
                            <form wire:submit="confirm" class="space-y-3 py-2" data-test="verify-form">
                                <div class="flex flex-wrap items-end gap-3">
                                    <x-input label="Money account it arrived in" name="accountId" :options="collect($accounts)->pluck('name', 'id')" empty="Choose" class="min-w-56" />
                                    <x-input label="Date of the receipt" name="receiptDate" type="date" />
                                    <label class="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" wire:model.live="correct"> {{ __('The money received differs from what the member entered') }}</label>
                                </div>
                                @if ($correct)
                                    <div class="space-y-2">
                                        @foreach ($lines as $index => $line)
                                            <div class="flex flex-wrap items-end gap-3" wire:key="l-{{ $index }}">
                                                <x-input label="Giving" name="lines.{{ $index }}.category" :options="$categories->mapWithKeys(fn ($c) => [$c->id => Labels::local(__($c->name), $c->name_local)])" empty="Choose" class="min-w-56" />
                                                <x-input label="Amount received" name="lines.{{ $index }}.amount" inputmode="decimal" class="w-40" />
                                                @if (count($lines) > 1) <button type="button" class="mb-2 text-xs text-red-700 underline" wire:click="removeLine({{ $index }})">{{ __('remove') }}</button> @endif
                                            </div>
                                        @endforeach
                                        <button type="button" class="link text-sm" wire:click="addLine">{{ __('Add a line') }}</button>
                                        <x-input label="Why it is corrected (the member sees this)" name="reason" class="max-w-xl" />
                                    </div>
                                @endif
                                <div class="flex gap-2">
                                    <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Issue the receipt') }}</button>
                                    <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                                </div>
                            </form>
                        </td></tr>
                    @endif

                    @if ($rejectId === $gift->collection_id)
                        <tr wire:key="gr-{{ $gift->collection_id }}" class="bg-slate-50"><td colspan="6">
                            <form wire:submit="reject" class="flex flex-wrap items-end gap-3 py-2" data-test="reject-form">
                                <x-input label="Why it is turned down (the member sees this)" name="rejectReason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">{{ __('Turn it down') }}</button>
                                <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="6" class="text-slate-600">{{ $show === 'pending' ? __('No gift from a member is waiting.') : __('Nothing has been dealt with yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
