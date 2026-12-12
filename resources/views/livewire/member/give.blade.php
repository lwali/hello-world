@use('App\Support\Labels')
<div class="space-y-4">
    <h1 class="h1">{{ __('Give') }}</h1>
    <p class="hint">{{ __('Paid by mobile money or through the bank? Tell the treasury office here. A teller checks that the money arrived and your receipt follows.') }}</p>

    <x-notice :notice="$notice" />

    @if ($canSend)
        <form wire:submit="send" class="card space-y-4">
            <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="{{ __('How you paid') }}">
                @foreach (\App\Livewire\Member\Give::METHODS as $code)
                    <label class="flex cursor-pointer items-center justify-center rounded-md border px-3 py-2 text-center text-sm {{ $method === $code ? 'border-teal-600 bg-teal-50 font-medium text-teal-900' : 'border-slate-300' }}">
                        <input type="radio" class="sr-only" wire:model.live="method" value="{{ $code }}"> {{ Labels::of('PAYMENT_METHOD', $code) }}
                    </label>
                @endforeach
            </div>

            <div>
                <label for="g-reference" class="label">{{ $method === 'mobile_money' ? __('Transaction code from the SMS') : __('Reference on the bank slip') }}</label>
                <input id="g-reference" type="text" class="field uppercase" wire:model="reference" autocomplete="off" autocapitalize="characters" required>
                @error('reference') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="g-paid-on" class="label">{{ __('Date paid') }}</label>
                <input id="g-paid-on" type="date" class="field" wire:model="paidOn" max="{{ $frame->today }}" required>
                @error('paidOn') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>

            <fieldset>
                <legend class="label">{{ __('How much for each giving') }} ({{ $frame->currency_code }})</legend>
                <ul class="divide-y divide-slate-100">
                    @foreach ($categories as $category)
                        <li class="flex items-center justify-between gap-3 py-2" wire:key="c-{{ $category->category_id }}">
                            <label for="a-{{ $category->category_id }}" class="text-sm">{{ Labels::local(__($category->name), $category->name_local) }}</label>
                            <input id="a-{{ $category->category_id }}" type="text" inputmode="decimal" class="field-sm w-32 text-right tabular-nums" wire:model="amounts.{{ $category->category_id }}" placeholder="0" data-amount>
                        </li>
                    @endforeach
                    @foreach ($pledges as $pledge)
                        <li class="flex items-center justify-between gap-3 py-2" wire:key="t-{{ $pledge->pledge_id }}">
                            <label for="t-{{ $pledge->pledge_id }}" class="text-sm">{{ __('Towards my pledge: :campaign', ['campaign' => $pledge->campaign]) }}
                                <span class="block text-xs text-slate-500">{{ __('Still to give :amount', ['amount' => Labels::money(max(0, (float) $pledge->outstanding))]) }}</span></label>
                            <input id="t-{{ $pledge->pledge_id }}" type="text" inputmode="decimal" class="field-sm w-32 text-right tabular-nums" wire:model="towards.{{ $pledge->pledge_id }}" placeholder="0" data-amount>
                        </li>
                    @endforeach
                </ul>
                @error('amounts.*') <p class="error" role="alert">{{ $message }}</p> @enderror
                @error('towards.*') <p class="error" role="alert">{{ $message }}</p> @enderror
            </fieldset>

            <div>
                <label for="g-note" class="label">{{ __('Note for the office (if any)') }}</label>
                <input id="g-note" type="text" class="field" wire:model="note" maxlength="300">
            </div>

            <button type="submit" class="button" wire:loading.attr="disabled">{{ __('Send to the treasury office') }}</button>
            <p class="text-center text-sm text-slate-600">{{ __('Have only a photo of the slip?') }} <a class="link" href="{{ route('member.chat') }}">{{ __('Send it in the chat') }}</a></p>
        </form>
    @endif

    <section class="card">
        <h2 class="h2">{{ __('What I sent') }}</h2>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($sent as $row)
                <li class="py-3" wire:key="s-{{ $row->collection_id }}" data-test="sent-{{ $row->status }}">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-medium tabular-nums">{{ Labels::money($row->total_amount) }} <span class="font-normal text-slate-600">· {{ Labels::of('PAYMENT_METHOD', $row->payment_method) }} {{ $row->payment_reference }}</span></p>
                            <p class="text-xs text-slate-500">{{ Labels::time($row->submitted_at, $frame->timezone) }}</p>
                        </div>
                        <span class="{{ ['pending' => 'badge-amber', 'verified' => 'badge-green', 'rejected' => 'badge-red'][$row->status] ?? 'badge' }}">{{ Labels::of('MEMBER_GIFT_STATUS', $row->status) }}</span>
                    </div>
                    <ul class="mt-1 text-slate-700">
                        @foreach ($row->lines as $line)
                            <li class="flex justify-between gap-3"><span>{{ __($line->category_name) }}</span><span class="tabular-nums">{{ Labels::money($line->amount) }}</span></li>
                        @endforeach
                    </ul>
                    @if ($row->status === 'verified')
                        <p class="mt-1 text-teal-800">{{ __('Receipt :number', ['number' => $row->receipt_number]) }}</p>
                        @if ($row->corrected)
                            <p class="mt-1 rounded bg-amber-50 px-2 py-1 text-amber-900">{{ __('The office received :amount and corrected it: :reason', ['amount' => Labels::money($row->received_amount), 'reason' => $row->correction_reason]) }}</p>
                        @endif
                    @elseif ($row->status === 'rejected')
                        <p class="mt-1 rounded bg-red-50 px-2 py-1 text-red-800">{{ __('Not accepted: :reason', ['reason' => $row->rejection_reason]) }}</p>
                    @elseif ($row->status === 'pending' && $row->submitted_by_me)
                        <button type="button" class="mt-1 text-xs text-red-700 underline" wire:click="takeBack('{{ $row->collection_id }}')" wire:confirm="{{ __('Take this back? The office will not look at it.') }}">{{ __('Take it back') }}</button>
                    @endif
                </li>
            @empty
                <li class="py-2 text-slate-600">{{ __('Nothing sent yet.') }}</li>
            @endforelse
        </ul>
    </section>
</div>
