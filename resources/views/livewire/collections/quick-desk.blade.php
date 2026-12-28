@use('App\Support\Labels')
{{--
    The quick receipt. Three boxes do the four everyday cases:
      tithe only ............ type in Tithe, Enter
      offerings only ........ type in Offerings, Enter
      tithe and offerings ... type in both, Enter
      systematic giving ..... type the one amount in the third box; it fills the other two half and half, Enter
    A fourth box takes the church budget offering; nothing else changes it. Below, the teller's last five receipts.
    The halving and the total are worked out in the browser as the teller types, so nothing waits on the server until Enter.

    The screen is kept short so that it fits a laptop's window without scrolling: one card for the
    entry, the people found shown as a list over the page, explanations as tooltips.
--}}
<div class="space-y-2"
     x-data="{
        num(v) { const n = parseFloat(String(v ?? '').replace(/,/g, '')); return isNaN(n) ? 0 : n },
        money(n) { return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) },
        halve() {
            const all = this.num($wire.systematic);
            if (all <= 0) { $wire.tithe = ''; $wire.offering = ''; return }
            const half = Math.round(all * 50) / 100;
            $wire.tithe = String(half);
            $wire.offering = String(Math.round((all - half) * 100) / 100);
        },
        get total() {
            return this.num($wire.tithe) + this.num($wire.offering) + this.num($wire.budget) + ($wire.extras ?? []).reduce((sum, line) => sum + this.num(line.amount), 0);
        },
     }"
     x-on:giver-picked.window="$nextTick(() => ($refs.tithe && ! $refs.tithe.disabled ? $refs.tithe : $refs.offering)?.focus())"
     x-on:receipt-issued.window="setTimeout(() => document.getElementById('find-person')?.focus(), 60)">

    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
        <div class="flex flex-wrap items-baseline gap-x-3">
            <h1 class="h1">{{ __('Quick receipt') }}</h1>
            <p class="hidden text-sm text-slate-600 2xl:block">{{ __('Find the giver, type the amount in the box it belongs to, and press Enter.') }}</p>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('receipts.create') }}" class="btn-light py-1" tabindex="-1">{{ __('Full receipt screen') }}</a>
            <a href="{{ route('teller-day') }}" class="btn-light py-1" tabindex="-1">{{ __('My Sabbath close') }}</a>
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

        {{-- 2. the amount, in the box it belongs to --}}
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <div @if ($payerType === 'anonymous') title="{{ __('Tithe must name its giver, so a gift with no name cannot hold tithe.') }}" @endif>
                <label for="q-tithe" class="label">{{ __('Tithe') }}</label>
                <input id="q-tithe" x-ref="tithe" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" x-on:focus="$el.select()"
                       class="field py-1.5 text-right text-xl font-semibold tabular-nums disabled:bg-slate-100"
                       wire:model="tithe" x-on:input="$wire.systematic = ''" @disabled($payerType === 'anonymous' || ! isset($pair['TITHE']))>
                @error('tithe') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="q-offering" class="label">{{ __('Offerings') }}</label>
                <input id="q-offering" x-ref="offering" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" x-on:focus="$el.select()"
                       class="field py-1.5 text-right text-xl font-semibold tabular-nums disabled:bg-slate-100"
                       wire:model="offering" x-on:input="$wire.systematic = ''" @disabled(! isset($pair['COMBINED']))>
                @error('offering') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div title="{{ __('One amount: half goes to Tithe and half to Offerings.') }}">
                <label for="q-systematic" class="label text-teal-900">{{ __('Systematic (half and half)') }}</label>
                <input id="q-systematic" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" x-on:focus="$el.select()"
                       class="field border-teal-600 bg-teal-50 py-1.5 text-right text-xl font-semibold tabular-nums disabled:bg-slate-100"
                       wire:model="systematic" x-on:input="halve()" @disabled($payerType === 'anonymous' || ! isset($pair['TITHE'], $pair['COMBINED']))>
                @error('systematic') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <div title="{{ __('On its own: the other boxes do not change it.') }}">
                <label for="q-budget" class="label">{{ __('Church budget') }}</label>
                <input id="q-budget" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" x-on:focus="$el.select()"
                       class="field py-1.5 text-right text-xl font-semibold tabular-nums disabled:bg-slate-100"
                       wire:model="budget" @disabled(! isset($pair['BUDGET']))>
                @error('budget') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
        </div>

        @if ($extras)
            <table class="tbl [&_td]:py-1 [&_th]:py-1">
                <thead><tr><th>{{ __('Other giving') }}</th><th class="w-44">{{ __('Amount') }} ({{ $currency }})</th>@if ($pledges->isNotEmpty())<th>{{ __('Towards a pledge') }}</th>@endif<th class="w-10"></th></tr></thead>
                <tbody>
                    @foreach ($extras as $i => $line)
                        <tr wire:key="extra-{{ $i }}">
                            <td>
                                <select class="field-sm" wire:model.live="extras.{{ $i }}.category" aria-label="{{ __('Giving, line :number', ['number' => $i + 1]) }}">
                                    <option value="">{{ __('Choose') }}</option>
                                    @foreach ($categories as $category)
                                        @continue (in_array($category->id, $pair, true))
                                        <option value="{{ $category->id }}">{{ $category->name }}@if ($category->name_local) / {{ $category->name_local }}@endif</option>
                                    @endforeach
                                </select>
                                @error("extras.$i.category") <p class="error" role="alert">{{ $message }}</p> @enderror
                            </td>
                            <td>
                                <input type="text" inputmode="decimal" autocomplete="off" class="field-sm text-right tabular-nums" wire:model="extras.{{ $i }}.amount" aria-label="{{ __('Amount, line :number', ['number' => $i + 1]) }}">
                                @error("extras.$i.amount") <p class="error" role="alert">{{ $message }}</p> @enderror
                            </td>
                            @if ($pledges->isNotEmpty())
                                <td>
                                    @php
                                        $forLine = $pledges->where('category_id', $line['category']);
                                    @endphp
                                    @if ($forLine->isNotEmpty())
                                        <select class="field-sm" wire:model="extras.{{ $i }}.pledge" aria-label="{{ __('Pledge, line :number', ['number' => $i + 1]) }}">
                                            <option value="">{{ __('Not towards a pledge') }}</option>
                                            @foreach ($forLine as $pledge)
                                                <option value="{{ $pledge->id }}">{{ __(':name (:amount still to give)', ['name' => $pledge->name, 'amount' => Labels::money($pledge->outstanding)]) }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                </td>
                            @endif
                            <td class="text-right"><button type="button" class="text-xs text-red-700 underline" wire:click="removeExtra({{ $i }})" tabindex="-1">{{ __('remove') }}</button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @include('livewire.collections.payment-reference')

        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <button type="submit" class="btn px-5 py-2 text-base" wire:loading.attr="disabled" wire:target="issue">{{ __('Issue the receipt') }} ↵</button>
                <span class="text-sm text-slate-600" wire:loading wire:target="issue">{{ __('Issuing…') }}</span>
                <button type="button" class="link text-sm" wire:click="addExtra" tabindex="-1">{{ __('Add other giving') }}</button>
                @include('livewire.collections.note-or-sabbath')
            </div>
            <p class="text-right">
                <span class="text-sm text-slate-600">{{ __('Total') }} ({{ $currency }})</span>
                <span class="ml-2 text-2xl font-semibold tabular-nums" data-test="total" x-text="money(total)">0.00</span>
            </p>
        </div>

    </form>

    @include('livewire.collections.last-receipts')
</div>
