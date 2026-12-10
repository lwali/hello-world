@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">People</h1>
            <p class="hint">{{ number_format($counts->active) }} active, of whom {{ number_format($counts->members) }} are members. {{ number_format($counts->everyone) }} on record in all.</p>
        </div>
        @if ($canManage)
            <div class="flex gap-2">
                <a href="{{ route('people.import') }}" class="btn-light">Load from a spreadsheet</a>
                <a href="{{ route('people.create') }}" class="btn">Add a person</a>
            </div>
        @endif
    </div>

    @if ($counts->to_confirm > 0 || $toConfirm)
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="to-confirm">
            @if ($toConfirm)
                These people were added at the teller's desk as visitors. @if ($canManage) Open each one, complete the details and confirm them. @endif
                <button type="button" class="link" wire:click="$set('toConfirm', false)">Show everyone</button>
            @else
                {{ $counts->to_confirm }} {{ $counts->to_confirm == 1 ? 'person was' : 'people were' }} added at the teller's desk and {{ $counts->to_confirm == 1 ? 'is' : 'are' }} waiting to be confirmed.
                <button type="button" class="link" wire:click="$set('toConfirm', true)">Show them</button>
            @endif
        </p>
    @endif

    <div class="card">
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-64 flex-1">
                <label for="people-search" class="label">Find a person</label>
                <input id="people-search" type="search" class="field" wire:model.live.debounce.300ms="query"
                       placeholder="Part of a name, a phone number or a member number" autofocus autocomplete="off" @disabled($toConfirm)>
            </div>
            <div>
                <label for="people-status" class="label">Status</label>
                <select id="people-status" class="field" wire:model.live="status" @disabled($found !== null)>
                    <option value="">Any</option>
                    @foreach (Labels::MEMBERSHIP_STATUS_SHORT as $value => $text)
                        <option value="{{ $value }}">{{ $text }}</option>
                    @endforeach
                </select>
            </div>
            <label class="flex items-center gap-2 pb-2 text-sm">
                <input type="checkbox" wire:model.live="everyone"> Include people no longer active
            </label>
        </div>

        <div class="mt-4 overflow-x-auto">
            <table class="tbl">
                <thead>
                    <tr><th>Name</th><th>Member no.</th><th>Status</th><th>Mobile phone</th><th>Born</th><th>Household</th></tr>
                </thead>
                <tbody>
                    @if ($found !== null)
                        @forelse ($found as $person)
                            <tr wire:key="p-{{ $person->person_id }}">
                                <td><a class="link" href="{{ route('people.show', $person->person_id) }}">{{ $person->full_name }}</a>
                                    @if ($person->preferred_name) <span class="text-slate-500">({{ $person->preferred_name }})</span> @endif
                                    @if (isset($provisional[$person->person_id])) <span class="badge-amber">Visitor, to confirm</span> @endif</td>
                                <td>{{ $person->member_number }}</td>
                                <td>{{ Labels::MEMBERSHIP_STATUS_SHORT[$person->membership_status] }}</td>
                                <td>{{ $person->phone_mobile }}</td>
                                <td>{{ $person->birth_year }}</td>
                                <td>{{ $person->household_name }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-slate-600">Nobody matches "{{ $query }}".</td></tr>
                        @endforelse
                    @else
                        @forelse ($list as $person)
                            <tr wire:key="p-{{ $person->id }}">
                                <td><a class="link" href="{{ route('people.show', $person->id) }}">{{ Labels::name($person) }}</a>
                                    @if ($person->is_archived) <span class="badge">Archived</span> @endif
                                    @if ($person->is_provisional) <span class="badge-amber">Visitor, to confirm</span> @endif</td>
                                <td>{{ $person->member_number }}</td>
                                <td>{{ Labels::MEMBERSHIP_STATUS_SHORT[$person->membership_status] }}</td>
                                <td>{{ $person->phone_mobile }}</td>
                                <td>{{ $person->birth_year }}</td>
                                <td>{{ $person->household_name }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-slate-600">Nobody is on record yet.</td></tr>
                        @endforelse
                    @endif
                </tbody>
            </table>
        </div>

        @if ($list !== null)
            <div class="mt-4">{{ $list->links() }}</div>
        @elseif (count($found) === 50)
            <p class="hint mt-3">Showing the 50 best matches. Type more to narrow it down.</p>
        @endif
    </div>
</div>
