{{-- The "find a person" box of the PicksPeople trait. --}}
<div>
    <label for="find-person" class="label">{{ $pickerLabel ?? __('Person') }}</label>
    @if ($pickedId)
        <p class="flex items-center gap-2 text-sm">
            <span class="badge-green" data-test="picked">{{ $pickedName }}</span>
            <button type="button" class="link" wire:click="unpick">{{ __('Change') }}</button>
        </p>
    @else
        <input id="find-person" type="search" class="field-sm" wire:model.live.debounce.300ms="find"
               placeholder="{{ __('Name, phone or member number') }}" autocomplete="off">
        @php
            $found = $this->foundPeople();
        @endphp
        @if ($found)
            <ul class="mt-1 divide-y divide-slate-100 rounded-md border border-slate-200 bg-white text-sm">
                @foreach ($found as $person)
                    <li wire:key="found-{{ $person->person_id }}">
                        <button type="button" class="block w-full px-3 py-1.5 text-left hover:bg-slate-50" wire:click="pick('{{ $person->person_id }}')">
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
        @elseif (mb_strlen(trim($find)) >= 2)
            <p class="mt-1 text-xs text-slate-500">{{ __('Nobody found. Add the person first if they are new.') }}</p>
        @endif
    @endif
</div>
