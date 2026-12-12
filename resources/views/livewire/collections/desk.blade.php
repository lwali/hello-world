@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Issue a receipt') }}</h1>
            <p class="hint">{{ __('Find the giver, enter what they gave, and issue. The receipt is numbered and posted when you issue it.') }}</p>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('batches.index') }}" class="btn-light">{{ __('Collection batches') }}</a>
            <a href="{{ route('teller-day') }}" class="btn-light">{{ __('Close my day') }}</a>
        </div>
    </div>

    <x-notice :notice="$notice" />

    @if ($fromMessage)
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="from-message">{{ __('This receipt is recorded from what the member sent in the chat. When it is issued, the member is told there.') }}
            <a class="link" href="{{ route('member-chat') }}">{{ __('Back to the chat') }}</a></p>
    @endif

    @if ($last)
        <div class="mb-4 rounded-md border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-teal-900" role="status" data-test="issued">
            <p>
                {!! __('Receipt :number was issued to :giver for :amount.', [
                    'number' => '<a class="link font-semibold" href="'.e(route('receipts.show', $last['id'])).'">'.e($last['number']).'</a>',
                    'giver' => e($last['giver']), 'amount' => e($currency.' '.Labels::money($last['total'])),
                ]) !!}
            </p>
            <p class="mt-2 flex flex-wrap items-center gap-3">
                @if ($last['held'] > 0)
                    <span>{{ trans_choice(':count message is held until you close your day.|:count messages are held until you close your day.', $last['held']) }}</span>
                    <button type="button" class="btn-light" wire:click="sendNow">{{ __('Send now') }}</button>
                @endif
                @if ($last['print'] ?? null)
                    <a class="btn" href="{{ $last['print'] }}" target="_blank" rel="noopener">{{ __('Open the paper receipt') }}</a>
                @elseif ($canPrint)
                    <button type="button" class="btn-light" wire:click="printLast">{{ __('Print a paper receipt') }}</button>
                @endif
            </p>
        </div>
    @endif

    <form wire:submit="issue" class="space-y-4">
        {{-- 1. the giver --}}
        <div class="card space-y-3">
            <h2 class="h2">{{ __('Who gave') }}</h2>
            <div class="flex flex-wrap gap-4 text-sm">
                <label class="flex items-center gap-2"><input type="radio" wire:model.live="payerType" value="person"> {{ __('A person on record') }}</label>
                <label class="flex items-center gap-2"><input type="radio" wire:model.live="payerType" value="anonymous"> {{ __('No name (loose offering)') }}</label>
                <label class="flex items-center gap-2"><input type="radio" wire:model.live="payerType" value="external"> {{ __('Another name (a visitor\'s group, a company)') }}</label>
            </div>

            @if ($payerType === 'person')
                @if ($pickedId)
                    <p class="flex flex-wrap items-center gap-2 text-sm">
                        <span class="badge-green text-sm" data-test="picked">{{ $pickedName }}</span>
                        @if ($picked?->is_provisional) <span class="badge-amber">{{ __('Visitor, to confirm') }}</span> @endif
                        @if ($picked?->phone_mobile) <span class="text-slate-500">{{ $picked->phone_mobile }}</span> @endif
                        <button type="button" class="link" wire:click="unpick">{{ __('Change') }}</button>
                    </p>
                @elseif ($adding)
                    <div class="rounded-md border border-amber-200 bg-amber-50 p-3" data-test="add-giver">
                        <p class="text-sm text-amber-900">{{ __('A new giver is saved as a visitor marked "Visitor, to confirm". The Clerk checks and completes the details later.') }}</p>
                        <div class="mt-3 grid gap-3 md:grid-cols-4">
                            <x-input label="First name" name="g_first" />
                            <x-input label="Last name" name="g_last" />
                            <x-input label="Mobile phone (if they give one)" name="g_phone" placeholder="0712 345 678" />
                            <x-input label="Gender" name="g_gender" :options="Labels::GENDER" empty="Not said" />
                        </div>
                        <div class="mt-3 flex gap-2">
                            <button type="button" class="btn" wire:click="addGiver">{{ __('Add this giver') }}</button>
                            <button type="button" class="btn-light" wire:click="$set('adding', false)">{{ __('Back to the search') }}</button>
                        </div>
                    </div>
                @else
                    <div>
                        <label for="find-person" class="label">{{ __('Find the giver') }}</label>
                        <input id="find-person" type="search" class="field" wire:model.live.debounce.300ms="find"
                               placeholder="{{ __('Part of a name, a phone number or a member number') }}" autocomplete="off" autofocus wire:keydown.enter.prevent>
                        @php
                            $found = $this->foundPeople();
                        @endphp
                        @if ($found)
                            <ul class="mt-1 divide-y divide-slate-100 rounded-md border border-slate-200 bg-white text-sm">
                                @foreach ($found as $person)
                                    <li wire:key="found-{{ $person->person_id }}">
                                        <button type="button" class="block w-full px-3 py-2 text-left hover:bg-slate-50" wire:click="pick('{{ $person->person_id }}')">
                                            {{ $person->full_name }}
                                            <span class="text-slate-500">
                                                {{ $person->member_number }} {{ $person->phone_mobile }}
                                                @if ($person->birth_year) · {{ __('born :year', ['year' => $person->birth_year]) }} @endif
                                                @if ($person->household_name) · {{ $person->household_name }} @endif
                                            </span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        @if (mb_strlen(trim($find)) >= 2)
                            <p class="mt-2 text-sm text-slate-600">
                                @unless ($found) {{ __('Nobody on record matches.') }} @endunless
                                <button type="button" class="link" wire:click="startAdding">{{ __('Not on record? Add them as a new giver') }}</button>
                            </p>
                        @endif
                        @error('pickedId') <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                @endif
            @else
                <x-input label="{{ $payerType === 'external' ? __('Name on the receipt') : __('Note on the receipt (optional), such as Sabbath School plate') }}" name="payerName" class="max-w-xl" />
                @if ($payerType === 'anonymous')
                    <p class="hint">{{ __('Tithe must name its giver, so a gift with no name cannot hold tithe.') }}</p>
                @endif
            @endif
        </div>

        {{-- 2. how it was paid --}}
        <div class="card space-y-3">
            <h2 class="h2">{{ __('How it was paid') }}</h2>
            <div class="grid gap-4 md:grid-cols-4">
                <x-input label="Paid by" name="method" :options="Labels::PAYMENT_METHOD" live />
                <div>
                    <label for="f-accountId" class="label">{{ __('Received into') }}</label>
                    <select id="f-accountId" class="field-sm" wire:model="accountId" @disabled(count($accounts) <= 1)>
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
                <x-input label="Collection batch" name="batchId" :options="collect($batches)->mapWithKeys(fn ($b) => [$b->id => $b->label.' ('.$b->drawer.')'])->all()" empty="No batch" live
                         hint="A batch is one service's collection, counted by two people" />
                <x-input label="Date received" name="receiptDate" type="date" max="{{ $today }}" live />
            </div>
            @if ($method !== 'cash')
                <div class="grid gap-4 md:grid-cols-4">
                    <x-input label="{{ $method === 'mobile_money' ? __('Transaction code') : ($method === 'cheque' ? __('Cheque number') : __('Slip or transfer reference')) }}" name="reference"
                             hint="As the bank or mobile money statement will show it" class="md:col-span-2" />
                    <x-input label="Date on the slip (if another day)" name="referenceDate" type="date" />
                </div>
            @endif
        </div>

        {{-- 3. what it is for --}}
        <div class="card space-y-3">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <h2 class="h2">{{ __('What it is for') }}</h2>
                <div class="flex items-end gap-2">
                    <div>
                        <label for="f-systematic" class="label">{{ __('Systematic giving: one amount') }}</label>
                        <input id="f-systematic" type="text" inputmode="decimal" class="field-sm w-40" wire:model="systematic" placeholder="0.00"
                               wire:keydown.enter.prevent="split">
                    </div>
                    <button type="button" class="btn-light" wire:click="split">{{ __('Split half tithe, half combined offering') }}</button>
                </div>
            </div>
            @error('systematic') <p class="error" role="alert">{{ $message }}</p> @enderror

            <table class="tbl">
                <thead><tr><th>{{ __('Giving') }}</th><th class="w-44">{{ __('Amount') }} ({{ $currency }})</th>@if ($pledges->isNotEmpty())<th>{{ __('Towards a pledge') }}</th>@endif<th class="w-10"></th></tr></thead>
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
                <tfoot>
                    <tr>
                        <td><button type="button" class="link text-sm" wire:click="addLine">{{ __('Add another line') }}</button></td>
                        <td class="text-right text-base font-semibold tabular-nums" data-test="total">{{ Labels::money($total) }}</td>
                        <td colspan="2" class="text-slate-600">{{ __('Total') }}</td>
                    </tr>
                </tfoot>
            </table>

            <div class="grid gap-4 md:grid-cols-3">
                <x-input label="Note (optional)" name="notes" class="md:col-span-3" />
                @if ($canChooseSabbath)
                    <x-input label="Report on another Sabbath (optional)" name="reportDate" type="date"
                             hint="{{ __('Left empty it is reported on Sabbath :date', ['date' => Labels::date($comingSabbath)]) }}" />
                    <x-input label="Why another Sabbath" name="reportReason" class="md:col-span-2" />
                @else
                    <p class="hint md:col-span-3">{{ __('It will be reported on Sabbath :date.', ['date' => Labels::date($comingSabbath)]) }}</p>
                @endif
            </div>

            <div class="flex items-center gap-3">
                <button type="submit" class="btn px-5 py-2 text-base" wire:loading.attr="disabled" wire:target="issue">{{ __('Issue the receipt') }}</button>
                <span class="text-sm text-slate-600" wire:loading wire:target="issue">{{ __('Issuing…') }}</span>
            </div>
        </div>
    </form>
</div>
