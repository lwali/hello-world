@use('App\Support\Labels')
{{--
    The full receipt screen: any giving, line by line, with pledges. Kept short so that it fits a
    laptop's window without scrolling; explanations are tooltips.
--}}
<div class="space-y-2">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
        <h1 class="h1" title="{{ __('Find the giver, enter what they gave, and issue. The receipt is numbered and posted when you issue it.') }}">{{ __('Issue a receipt') }}</h1>
        <div class="flex gap-2">
            <a href="{{ route('batches.index') }}" class="btn-light py-1">{{ __('Collection batches') }}</a>
            <a href="{{ route('teller-day') }}" class="btn-light py-1">{{ __('My Sabbath close') }}</a>
        </div>
    </div>

    <div class="[&>p]:mb-0">
        <x-notice :notice="$notice" />
    </div>

    @if ($blocked)
        <p class="rounded-md bg-red-50 px-3 py-2 text-sm text-red-800" role="alert" data-test="blocked">{{ $blocked }}.
            <a class="link" href="{{ route('teller-day') }}">{{ __('My Sabbath close') }}</a></p>
    @endif

    @if ($fromMessage)
        <p class="rounded-md bg-amber-50 px-3 py-1.5 text-sm text-amber-900" data-test="from-message">{{ __('This receipt is recorded from what the member sent in the chat. When it is issued, the member is told there.') }}
            <a class="link" href="{{ route('member-chat') }}">{{ __('Back to the chat') }}</a></p>
    @endif

    <form wire:submit="issue" class="card space-y-2.5 p-3">
        @include('livewire.collections.paid-into')

        {{-- 1. the giver --}}
        @include('livewire.collections.giver')

        {{-- 2. what it is for: the lines, and beside them one amount to split half and half --}}
        <div class="flex flex-wrap items-start gap-x-6 gap-y-2">
            <table class="min-w-80 flex-1 text-sm tabular-nums [&_td]:pb-0.5 [&_th]:whitespace-nowrap [&_td]:pr-2 [&_td]:align-top">
                <thead><tr class="text-left"><th class="label table-cell pb-1">{{ __('What it is for') }}</th><th class="label table-cell w-40 pb-1">{{ __('Amount') }} ({{ $currency }})</th>@if ($pledges->isNotEmpty())<th class="label table-cell pb-1">{{ __('Towards a pledge') }}</th>@endif<th class="w-10"></th></tr></thead>
                <tbody>
                    @foreach ($lines as $i => $line)
                        <tr wire:key="line-{{ $i }}">
                            <td>
                                <select class="field-sm" wire:model.live="lines.{{ $i }}.category" aria-label="{{ __('Giving, line :number', ['number' => $i + 1]) }}">
                                    <option value="">{{ __('Choose') }}</option>
                                    @foreach ($categories as $category)
                                        <option value="{{ $category->id }}">{{ $category->name }}@if ($category->name_local) / {{ $category->name_local }}@endif</option>
                                    @endforeach
                                </select>
                                @error("lines.$i.category") <p class="error" role="alert">{{ $message }}</p> @enderror
                            </td>
                            <td>
                                <input type="text" inputmode="decimal" class="field-sm text-right tabular-nums" wire:model.live.debounce.400ms="lines.{{ $i }}.amount" aria-label="{{ __('Amount, line :number', ['number' => $i + 1]) }}">
                                @error("lines.$i.amount") <p class="error" role="alert">{{ $message }}</p> @enderror
                            </td>
                            @if ($pledges->isNotEmpty())
                                <td>
                                    @php
                                        $forLine = $pledges->where('category_id', $line['category']);
                                    @endphp
                                    @if ($forLine->isNotEmpty())
                                        <select class="field-sm" wire:model="lines.{{ $i }}.pledge" aria-label="{{ __('Pledge, line :number', ['number' => $i + 1]) }}">
                                            <option value="">{{ __('Not towards a pledge') }}</option>
                                            @foreach ($forLine as $pledge)
                                                <option value="{{ $pledge->id }}">{{ __(':name (:amount still to give)', ['name' => $pledge->name, 'amount' => Labels::money($pledge->outstanding)]) }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                </td>
                            @endif
                            <td class="text-right">
                                @if (count($lines) > 1)
                                    <button type="button" class="text-xs text-red-700 underline" wire:click="removeLine({{ $i }})">{{ __('remove') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="w-full md:w-64">
                <label for="f-systematic" class="label text-teal-900">{{ __('Systematic giving: one amount') }}</label>
                <div class="flex gap-2">
                    <input id="f-systematic" type="text" inputmode="decimal" autocomplete="off" class="field-sm min-w-0 flex-1 border-teal-600 bg-teal-50 text-right tabular-nums" wire:model="systematic" placeholder="0.00"
                           wire:keydown.enter.prevent="split">
                    <button type="button" class="btn-light shrink-0" wire:click="split" title="{{ __('Split half tithe, half combined offering') }}">{{ __('Split in half') }}</button>
                </div>
                @error('systematic') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
        </div>

        @include('livewire.collections.payment-reference')

        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <button type="submit" class="btn px-5 py-2 text-base" wire:loading.attr="disabled" wire:target="issue">{{ __('Issue the receipt') }}</button>
                <span class="text-sm text-slate-600" wire:loading wire:target="issue">{{ __('Issuing…') }}</span>
                <button type="button" class="link text-sm" wire:click="addLine">{{ __('Add another line') }}</button>
                @include('livewire.collections.note-or-sabbath')
            </div>
            <p class="text-right">
                <span class="text-sm text-slate-600">{{ __('Total') }} ({{ $currency }})</span>
                <span class="ml-2 text-2xl font-semibold tabular-nums" data-test="total">{{ Labels::money($total) }}</span>
            </p>
        </div>
    </form>

    @include('livewire.collections.last-receipts')
</div>
