@use('App\Support\Labels')
{{-- Who gave. Shared by the Issue a receipt and Quick receipt screens. --}}
<div class="border-t border-slate-200 pt-2">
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
