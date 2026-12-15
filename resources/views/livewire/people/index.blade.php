@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('People') }}</h1>
            <p class="hint">{{ __(':active active, of whom :members are members. :everyone on record in all.', ['active' => number_format($counts->active), 'members' => number_format($counts->members), 'everyone' => number_format($counts->everyone)]) }}</p>
        </div>
        @if ($canManage)
            <div class="flex gap-2">
                <a href="{{ route('people.receipt-sms') }}" class="btn-light">{{ __('Receipt SMS') }}</a>
                <a href="{{ route('people.import') }}" class="btn-light">{{ __('Load from a spreadsheet') }}</a>
                <a href="{{ route('people.create') }}" class="btn">{{ __('Add a person') }}</a>
            </div>
        @endif
    </div>

    @if ($counts->to_confirm > 0 || $toConfirm)
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="to-confirm">
            @if ($toConfirm)
                {{ __('These people were added at the teller\'s desk as visitors.') }} @if ($canManage) {{ __('Open each one, complete the details and confirm them.') }} @endif
                <button type="button" class="link" wire:click="$set('toConfirm', false)">{{ __('Show everyone') }}</button>
            @else
                {{ trans_choice(':count person was added at the teller\'s desk and is waiting to be confirmed.|:count people were added at the teller\'s desk and are waiting to be confirmed.', $counts->to_confirm) }}
                <button type="button" class="link" wire:click="$set('toConfirm', true)">{{ __('Show them') }}</button>
            @endif
        </p>
    @endif

    <div class="card">
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-64 flex-1">
                <label for="people-search" class="label">{{ __('Find a person') }}</label>
                <input id="people-search" type="search" class="field" wire:model.live.debounce.300ms="query"
                       placeholder="{{ __('Part of a name, a phone number or a member number') }}" autofocus autocomplete="off" @disabled($toConfirm)>
            </div>
            <div>
                <label for="people-status" class="label">{{ __('Status') }}</label>
                <select id="people-status" class="field" wire:model.live="status" @disabled($found !== null)>
                    <option value="">{{ __('Any') }}</option>
                    @foreach (Labels::MEMBERSHIP_STATUS_SHORT as $value => $text)
                        <option value="{{ $value }}">{{ __($text) }}</option>
                    @endforeach
                </select>
            </div>
            <label class="flex items-center gap-2 pb-2 text-sm">
                <input type="checkbox" wire:model.live="everyone"> {{ __('Include people no longer active') }}
            </label>
        </div>

        <div class="mt-4 overflow-x-auto">
            <table class="tbl">
                <thead>
                    <tr><th>{{ __('Name') }}</th><th>{{ __('Member no.') }}</th><th>{{ __('Status') }}</th><th>{{ __('Mobile phone') }}</th><th>{{ __('Born') }}</th><th>{{ __('Household') }}</th></tr>
                </thead>
                <tbody>
                    @if ($found !== null)
                        @forelse ($found as $person)
                            <tr wire:key="p-{{ $person->person_id }}">
                                <td><a class="link" href="{{ route('people.show', $person->person_id) }}">{{ $person->full_name }}</a>
                                    @if ($person->preferred_name) <span class="text-slate-500">({{ $person->preferred_name }})</span> @endif
                                    @if (isset($provisional[$person->person_id])) <span class="badge-amber">{{ __('Visitor, to confirm') }}</span> @endif</td>
                                <td>{{ $person->member_number }}</td>
                                <td>{{ Labels::of('MEMBERSHIP_STATUS_SHORT', $person->membership_status) }}</td>
                                <td>{{ $person->phone_mobile }}</td>
                                <td>{{ $person->birth_year }}</td>
                                <td>{{ $person->household_name }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-slate-600">{{ __('Nobody matches ":query".', ['query' => $query]) }}</td></tr>
                        @endforelse
                    @else
                        @forelse ($list as $person)
                            <tr wire:key="p-{{ $person->id }}">
                                <td><a class="link" href="{{ route('people.show', $person->id) }}">{{ Labels::name($person) }}</a>
                                    @if ($person->is_archived) <span class="badge">{{ __('Archived') }}</span> @endif
                                    @if ($person->is_provisional) <span class="badge-amber">{{ __('Visitor, to confirm') }}</span> @endif</td>
                                <td>{{ $person->member_number }}</td>
                                <td>{{ Labels::of('MEMBERSHIP_STATUS_SHORT', $person->membership_status) }}</td>
                                <td>{{ $person->phone_mobile }}</td>
                                <td>{{ $person->birth_year }}</td>
                                <td>{{ $person->household_name }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-slate-600">{{ __('Nobody is on record yet.') }}</td></tr>
                        @endforelse
                    @endif
                </tbody>
            </table>
        </div>

        @if ($list !== null)
            <div class="mt-4">{{ $list->links() }}</div>
        @elseif (count($found) === 50)
            <p class="hint mt-3">{{ __('Showing the 50 best matches. Type more to narrow it down.') }}</p>
        @endif
    </div>
</div>
