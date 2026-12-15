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
<div class="space-y-3"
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
            <a href="{{ route('teller-day') }}" class="btn-light py-1" tabindex="-1">{{ __('Close my day') }}</a>
        </div>
    </div>

    <div class="[&>p]:mb-0">
        <x-notice :notice="$notice" />
    </div>

    @if ($fromMessage)
        <p class="rounded-md bg-amber-50 px-3 py-1.5 text-sm text-amber-900" data-test="from-message">{{ __('This receipt is recorded from what the member sent in the chat. When it is issued, the member is told there.') }}
            <a class="link" href="{{ route('member-chat') }}">{{ __('Back to the chat') }}</a></p>
    @endif

    <form wire:submit="issue" class="card space-y-3 p-4">
        {{-- set once and kept from one giver to the next --}}
        <div class="grid gap-3 md:grid-cols-4" title="{{ __('These stay as they are from one giver to the next.') }}">
            <x-input label="Paid by" name="method" :options="Labels::PAYMENT_METHOD" live tabindex="-1" />
            <div>
                <label for="f-accountId" class="label">{{ __('Received into') }}</label>
                <select id="f-accountId" class="field-sm" wire:model="accountId" tabindex="-1" @disabled(count($accounts) <= 1)>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                    @endforeach
                </select>
                @if (! $accounts)
                    <p class="error" role="alert" data-test="no-account">
                        {{ $method === 'cash' ? __('You have no cash drawer in your name. Ask the Administrator to name you for a drawer under Money accounts.') : __('The church has no bank or mobile money account yet. The Administrator adds them under Money accounts.') }}
                    </p>
                @endif
                @error('accountId') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>
            <x-input label="Collection batch" name="batchId" :options="collect($batches)->mapWithKeys(fn ($b) => [$b->id => $b->label.' ('.$b->drawer.')'])->all()" empty="No batch" live tabindex="-1" />
            <x-input label="Date received" name="receiptDate" type="date" max="{{ $today }}" live tabindex="-1" />
        </div>

        {{-- 1. the giver --}}
        <div class="border-t border-slate-200 pt-3">
            <h2 class="sr-only">{{ __('Who gave') }}</h2>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <div class="min-w-64 flex-1">
            @if ($payerType === 'person')
                @if ($pickedId)
                    <p class="flex min-h-[2.375rem] flex-wrap items-center gap-2">
                        <span class="badge-green text-base" data-test="picked">{{ $pickedName }}</span>
                        @if ($picked?->is_provisional) <span class="badge-amber">{{ __('Visitor, to confirm') }}</span> @endif
                        @if ($picked?->phone_mobile) <span class="text-sm text-slate-500">{{ $picked->phone_mobile }}</span> @endif
                        <button type="button" class="link text-sm" wire:click="unpick" tabindex="-1">{{ __('Change') }}</button>
                    </p>
                @elseif ($adding)
                    <div class="rounded-md border border-amber-200 bg-amber-50 p-3" data-test="add-giver">
                        <p class="text-sm text-amber-900">{{ __('A new giver is saved as a visitor marked "Visitor, to confirm". The Clerk checks and completes the details later.') }}</p>
                        <div class="mt-2 grid gap-3 md:grid-cols-4">
                            <x-input label="First name" name="g_first" wire:keydown.enter.prevent="addGiver" />
                            <x-input label="Last name" name="g_last" wire:keydown.enter.prevent="addGiver" />
                            <x-input label="Mobile phone (if they give one)" name="g_phone" placeholder="0712 345 678" wire:keydown.enter.prevent="addGiver" />
                            <x-input label="Gender" name="g_gender" :options="Labels::GENDER" empty="Not said" />
                        </div>
                        <div class="mt-2 flex gap-2">
                            <button type="button" class="btn" wire:click="addGiver">{{ __('Add this giver') }}</button>
                            <button type="button" class="btn-light" wire:click="$set('adding', false)">{{ __('Back to the search') }}</button>
                        </div>
                    </div>
                @else
                    <div class="relative">
                        <label for="find-person" class="sr-only">{{ __('Find the giver') }}</label>
                        <input id="find-person" type="search" class="field py-1.5" wire:model.live.debounce.250ms="find"
                               placeholder="{{ __('Part of a name, a phone number or a member number') }}" autocomplete="off" autofocus
                               wire:keydown.enter.prevent="pickFirst">
                        @php
                            $found = $this->foundPeople();
                        @endphp
                        {{-- the people found lie over the page, so nothing below moves --}}
                        @if (mb_strlen(trim($find)) >= 2)
                            <div class="absolute inset-x-0 top-full z-20 mt-1 rounded-md border border-slate-300 bg-white text-sm shadow-lg" data-test="found">
                                @if ($found)
                                    <ul class="divide-y divide-slate-100">
                                        @foreach ($found as $person)
                                            <li wire:key="found-{{ $person->person_id }}">
                                                <button type="button" tabindex="-1" @class(['block w-full px-3 py-1.5 text-left hover:bg-slate-50', 'bg-teal-50' => $loop->first]) wire:click="pick('{{ $person->person_id }}')">
                                                    {{ $person->full_name }}
                                                    <span class="text-slate-500">
                                                        {{ $person->member_number }} {{ $person->phone_mobile }}
                                                        @if ($person->birth_year) · {{ __('born :year', ['year' => $person->birth_year]) }} @endif
                                                        @if ($person->household_name) · {{ $person->household_name }} @endif
                                                    </span>
                                                    @if ($loop->first) <span class="float-right text-xs text-teal-800">{{ __('Enter takes this one') }}</span> @endif
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                <p class="border-t border-slate-200 px-3 py-1.5 text-slate-600">
                                    @unless ($found) {{ __('Nobody on record matches.') }} @endunless
                                    <button type="button" class="link" wire:click="startAdding" tabindex="-1">{{ __('Not on record? Add them as a new giver') }}</button>
                                </p>
                            </div>
                        @endif
                        @error('pickedId') <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                @endif
            @else
                <label for="f-payerName" class="sr-only">{{ $payerType === 'external' ? __('Name on the receipt') : __('Note on the receipt (optional), such as Sabbath School plate') }}</label>
                <input id="f-payerName" type="text" class="field py-1.5" wire:model="payerName"
                       placeholder="{{ $payerType === 'external' ? __('Name on the receipt') : __('Note on the receipt (optional), such as Sabbath School plate') }}">
                @error('payerName') <p class="error" role="alert">{{ $message }}</p> @enderror
            @endif
            </div>
            <div class="flex flex-wrap gap-x-4 text-sm">
                <label class="flex items-center gap-1.5" title="{{ __('A person on record') }}"><input type="radio" wire:model.live="payerType" value="person" tabindex="-1"> {{ __('Person') }}</label>
                <label class="flex items-center gap-1.5" title="{{ __('No name (loose offering)') }}"><input type="radio" wire:model.live="payerType" value="anonymous" tabindex="-1"> {{ __('No name') }}</label>
                <label class="flex items-center gap-1.5" title="{{ __('Another name (a visitor\'s group, a company)') }}"><input type="radio" wire:model.live="payerType" value="external" tabindex="-1"> {{ __('Another name') }}</label>
            </div>
            </div>
        </div>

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

        @if ($method !== 'cash')
            <div class="grid gap-3 md:grid-cols-4">
                <x-input label="{{ $method === 'mobile_money' ? __('Transaction code') : ($method === 'cheque' ? __('Cheque number') : __('Slip or transfer reference')) }}" name="reference" class="md:col-span-2" />
                <x-input label="Date on the slip (if another day)" name="referenceDate" type="date" />
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <button type="submit" class="btn px-5 py-2 text-base" wire:loading.attr="disabled" wire:target="issue">{{ __('Issue the receipt') }} ↵</button>
                <span class="text-sm text-slate-600" wire:loading wire:target="issue">{{ __('Issuing…') }}</span>
                <button type="button" class="link text-sm" wire:click="addExtra" tabindex="-1">{{ __('Add other giving') }}</button>
                <details class="relative text-sm" title="{{ __('It will be reported on Sabbath :date.', ['date' => Labels::date($comingSabbath)]) }}">
                    <summary class="link" tabindex="-1">{{ __('Note or another Sabbath') }}</summary>
                    <div class="absolute bottom-full left-0 z-20 mb-2 w-[28rem] max-w-[80vw] space-y-3 rounded-md border border-slate-300 bg-white p-3 shadow-lg">
                        <p class="text-xs text-slate-600">{{ __('It will be reported on Sabbath :date.', ['date' => Labels::date($comingSabbath)]) }}</p>
                        <x-input label="Note (optional)" name="notes" />
                        @if ($canChooseSabbath)
                            <x-input label="Report on another Sabbath (optional)" name="reportDate" type="date" />
                            <x-input label="Why another Sabbath" name="reportReason" />
                        @endif
                    </div>
                </details>
            </div>
            <p class="text-right">
                <span class="text-sm text-slate-600">{{ __('Total') }} ({{ $currency }})</span>
                <span class="ml-2 text-2xl font-semibold tabular-nums" data-test="total" x-text="money(total)">0.00</span>
            </p>
        </div>

    </form>

    {{-- what this teller issued last --}}
    <div class="card px-4 py-3" data-test="recent">
        <div class="mb-1 flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
            @if ($last)
                <h2 class="sr-only">{{ __('Your last receipts') }}</h2>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm font-medium text-teal-900" role="status" data-test="issued">
                    <span>
                        ✓ {!! __('Receipt :number was issued to :giver for :amount.', [
                            'number' => '<a class="link font-semibold" tabindex="-1" href="'.e(route('receipts.show', $last['id'])).'">'.e($last['number']).'</a>',
                            'giver' => e($last['giver']), 'amount' => e($currency.' '.Labels::money($last['total'])),
                        ]) !!}
                    </span>
                    @if ($last['held'] > 0)
                        <button type="button" class="btn-light px-2 py-0 text-xs" wire:click="sendNow" tabindex="-1"
                                title="{{ trans_choice(':count message is held until you close your day.|:count messages are held until you close your day.', $last['held']) }}">{{ __('Send now') }}</button>
                    @endif
                    @if ($last['print'] ?? null)
                        <a class="btn px-2 py-0 text-xs" href="{{ $last['print'] }}" target="_blank" rel="noopener" tabindex="-1">{{ __('Open the paper receipt') }}</a>
                    @elseif ($canPrint)
                        <button type="button" class="btn-light px-2 py-0 text-xs" wire:click="printLast" tabindex="-1">{{ __('Print a paper receipt') }}</button>
                    @endif
                </div>
            @else
                <h2 class="label mb-0">{{ __('Your last receipts') }}</h2>
            @endif
            <a class="link text-sm" href="{{ route('receipts.index') }}" tabindex="-1">{{ __('All receipts') }}</a>
        </div>
        @if ($recent)
            <table class="tbl [&_td]:py-0.5 [&_th]:py-0.5">
                <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Date') }}</th><th>{{ __('Giver') }}</th><th>{{ __('What it is for') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($recent as $r)
                        <tr wire:key="recent-{{ $r->id }}" @class(['text-slate-400 line-through' => $r->status === 'voided', 'bg-teal-50' => ($last['id'] ?? null) === $r->id])>
                            <td class="whitespace-nowrap">
                                <a class="link" href="{{ route('receipts.show', $r->id) }}" tabindex="-1">{{ $r->receipt_number }}</a>
                                @if ($r->status !== 'issued') <span class="badge-amber no-underline">{{ __(Labels::RECEIPT_STATUS[$r->status] ?? $r->status) }}</span> @endif
                            </td>
                            <td class="whitespace-nowrap">{{ Labels::date($r->receipt_date) }}</td>
                            <td class="max-w-48 truncate">{{ $r->first_name ? Labels::name($r) : ($r->payer_name ?: __('No name (loose offering)')) }}</td>
                            <td class="max-w-xs truncate text-slate-600" title="{{ $r->lines }}">{{ $r->lines }}</td>
                            <td class="text-right font-semibold tabular-nums">{{ Labels::money($r->total_amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="hint">{{ __('You have not issued a receipt yet.') }}</p>
        @endif
    </div>
</div>
