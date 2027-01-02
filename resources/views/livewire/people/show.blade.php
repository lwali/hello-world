@use('App\Support\Labels')
@use('Illuminate\Support\Carbon')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-sm"><a class="link" href="{{ route('people.index') }}">{{ __('People') }}</a></p>
            <h1 class="h1">
                {{ trim(($person->title ? $person->title.' ' : '').Labels::name($person)) }}
                @if ($person->preferred_name) <span class="font-normal text-slate-500">({{ $person->preferred_name }})</span> @endif
            </h1>
            <p class="mt-1 flex flex-wrap items-center gap-2 text-sm">
                <span class="{{ $person->is_active ? 'badge-green' : 'badge-amber' }}" data-test="status">{{ Labels::of('MEMBERSHIP_STATUS_SHORT', $person->membership_status) }}</span>
                @if ($person->is_archived) <span class="badge">{{ __('Archived') }}</span> @endif
                @if ($person->is_provisional) <span class="badge-amber">{{ __('Visitor, to confirm') }}</span> @endif
                @if ($person->member_number) <span>{{ __('Member no. :number', ['number' => $person->member_number]) }}</span> @endif
            </p>
        </div>
        @if ($canManage || $canSeeGiving)
            <div class="flex gap-2">
                @if ($canSeeGiving) <a href="{{ route('people.statement', $person->id) }}" class="btn-light" data-test="statement">{{ __('Giving statement') }}</a> @endif
                @if ($canManage)
                <a href="{{ route('people.edit', $person->id) }}" class="btn">{{ __('Change details') }}</a>
                @if ($person->is_active) <a href="{{ route('member-transfers', ['person' => $person->id]) }}" class="btn-light" data-test="transfer-out">{{ __('Transfer to another church') }}</a> @endif
                @if ($person->is_archived)
                    <button type="button" class="btn-light" wire:click="archive(false)">{{ __('Bring back') }}</button>
                @else
                    <button type="button" class="btn-light" wire:click="archive(true)"
                            wire:confirm="{{ __('Archive this person? They stay on record but are left out of searches.') }}">{{ __('Archive') }}</button>
                @endif
                @endif
            </div>
        @endif
    </div>

    <x-notice :notice="$notice" />

    @if ($person->is_provisional)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" data-test="provisional">
            <p>{{ $addedBy ? __('Added at the teller\'s desk as a visitor by :name on :date.', ['name' => $addedBy, 'date' => Labels::day($person->provisional_at)]) : __('Added at the teller\'s desk as a visitor on :date.', ['date' => Labels::day($person->provisional_at)]) }}
                @if ($canManage) {{ __('Check the details, complete them, then confirm. If this person was already on record under another entry, archive this one.') }} @endif</p>
            @if ($canManage)
                <button type="button" class="btn" wire:click="confirm">{{ __('Confirm this person') }}</button>
            @endif
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        {{-- details --}}
        <section class="card">
            <h2 class="h2 mb-3">{{ __('Details') }}</h2>
            <dl class="grid grid-cols-3 gap-x-3 gap-y-1.5 text-sm">
                @foreach ([
                    'Gender' => Labels::of('GENDER', $person->gender) ?? null,
                    'Born' => $person->date_of_birth ? Labels::day($person->date_of_birth) : null,
                    'Died' => $person->date_of_death ? Labels::day($person->date_of_death) : null,
                    'Marital status' => Labels::of('MARITAL_STATUS', $person->marital_status) ?? null,
                    'Maiden name' => $person->maiden_name,
                    'Mobile phone' => $person->phone_mobile,
                    'Other phone' => $person->phone_alt,
                    'Email' => $person->email,
                    'Address' => implode(', ', array_filter([$person->address_line1, $person->address_line2, $person->city, $person->region])),
                    'Occupation' => $person->occupation,
                    'Paper receipts' => $person->wants_paper_receipt ? __('Yes') : __('No'),
                    'Notes' => $person->notes,
                ] as $label => $value)
                    @if ($value !== null && $value !== '')
                        <dt class="text-slate-500">{{ __($label) }}</dt>
                        <dd class="col-span-2 whitespace-pre-line">{{ $value }}</dd>
                    @endif
                @endforeach
            </dl>
        </section>

        {{-- family --}}
        <section class="card">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="h2">{{ __('Family') }}</h2>
                @if ($canManage) <button type="button" class="btn-light" wire:click="show('link')">{{ __('Link a person') }}</button> @endif
            </div>

            @if ($open === 'link')
                <form wire:submit="link" class="mb-4 space-y-3 rounded-md border border-slate-200 bg-slate-50 p-3">
                    <x-input label="{{ __('What they are to :name', ['name' => $person->first_name]) }}" name="linkAs" live :options="[
                        'parent' => __('A parent or guardian of :name', ['name' => $person->first_name]),
                        'child' => __('A child of :name', ['name' => $person->first_name]),
                        'spouse' => __('Husband or wife of :name', ['name' => $person->first_name]),
                        'told' => __('Someone to tell when :name gives', ['name' => $person->first_name]),
                    ]" />
                    @include('livewire.partials.person-picker')
                    @error('find') <p class="error" role="alert">{{ $message }}</p> @enderror
                    @if (in_array($linkAs, ['parent', 'child']))
                        <x-input label="Kind of parent" name="parentType" :options="Labels::PARENT_CHILD" />
                    @elseif ($linkAs === 'spouse')
                        <x-input label="Date of marriage (if known)" name="marriageDate" type="date" />
                    @else
                        <x-input label="Relationship" name="toldRelationship" :options="Labels::CONTACT_RELATIONSHIP" />
                        <x-input label="Told by" name="toldChannel" :options="['sms' => 'SMS', 'whatsapp' => 'WhatsApp']" hint="WhatsApp only with their agreement, and only when the church has the WhatsApp service." />
                        @if (! $pickedId)
                            <p class="hint">{{ __('Or someone who is not on the church\'s record:') }}</p>
                            <div class="grid gap-3 md:grid-cols-2">
                                <x-input label="Name" name="outsideName" />
                                <x-input label="Mobile phone" name="outsidePhone" type="tel" />
                            </div>
                        @endif
                    @endif
                    <button type="submit" class="btn">{{ __('Save') }}</button>
                </form>
            @endif

            <dl class="space-y-2 text-sm">
                <div>
                    <dt class="text-slate-500">{{ __('Parents and guardians') }}</dt>
                    <dd>
                        @forelse ($parents as $parent)
                            <div wire:key="par-{{ $parent->id }}">
                                <a class="link" href="{{ route('people.show', $parent->id) }}">{{ $parent->name }}</a>
                                @if ($parent->relationship_type !== 'biological') <span class="text-slate-500">({{ strtolower(Labels::of('PARENT_CHILD', $parent->relationship_type)) }})</span> @endif
                                @if ($canManage) <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="unlinkParent('{{ $parent->id }}', '{{ $person->id }}')" wire:confirm="{{ __('Remove this link?') }}">{{ __('remove') }}</button> @endif
                            </div>
                        @empty <span class="text-slate-400">{{ __('None recorded') }}</span> @endforelse
                    </dd>
                </div>
                <div>
                    <dt class="text-slate-500">{{ __('Husband or wife') }}</dt>
                    <dd>
                        @forelse ($marriages as $marriage)
                            <div wire:key="mar-{{ $marriage->id }}">
                                <a class="link" href="{{ route('people.show', $marriage->spouse_id) }}">{{ $marriage->name }}</a>
                                <span class="text-slate-500">
                                    @if ($marriage->marriage_date) {{ __('married :date', ['date' => Labels::day($marriage->marriage_date)]) }} @endif
                                    @if ($marriage->end_date) · {{ __('ended :date', ['date' => Labels::day($marriage->end_date)]) }} ({{ mb_strtolower(Labels::of('MARRIAGE_END', $marriage->end_reason) ?? '') }}) @endif
                                </span>
                                @if ($canManage)
                                    @if (! $marriage->end_date) <button type="button" class="ml-2 text-xs underline" wire:click="show('{{ $marriage->id }}')">{{ __('mark as ended') }}</button> @endif
                                    <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="removeMarriage('{{ $marriage->id }}')" wire:confirm="{{ __('Remove this marriage as entered by mistake?') }}">{{ __('remove') }}</button>
                                @endif
                                @if ($open === $marriage->id)
                                    <form wire:submit="endMarriage('{{ $marriage->id }}')" class="mt-2 grid gap-3 rounded-md border border-slate-200 bg-slate-50 p-3 md:grid-cols-3">
                                        <x-input label="Ended on" name="endDate" type="date" />
                                        <x-input label="Reason" name="endReason" :options="Labels::MARRIAGE_END" />
                                        <div class="self-end"><button type="submit" class="btn">{{ __('Save') }}</button></div>
                                    </form>
                                @endif
                            </div>
                        @empty <span class="text-slate-400">{{ __('None recorded') }}</span> @endforelse
                    </dd>
                </div>
                <div>
                    <dt class="text-slate-500">{{ __('Children') }}</dt>
                    <dd>
                        @forelse ($children as $child)
                            <div wire:key="chi-{{ $child->id }}">
                                <a class="link" href="{{ route('people.show', $child->id) }}">{{ $child->name }}</a>
                                @if ($child->date_of_birth) <span class="text-slate-500">{{ __('born :year', ['year' => Carbon::parse($child->date_of_birth)->format('Y')]) }}</span> @endif
                                @if ($canManage) <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="unlinkParent('{{ $person->id }}', '{{ $child->id }}')" wire:confirm="{{ __('Remove this link?') }}">{{ __('remove') }}</button> @endif
                            </div>
                        @empty <span class="text-slate-400">{{ __('None recorded') }}</span> @endforelse
                    </dd>
                </div>
                @if ($siblings->isNotEmpty())
                    <div>
                        <dt class="text-slate-500">{{ __('Brothers and sisters') }}</dt>
                        <dd>
                            @foreach ($siblings as $sibling)
                                <a class="link mr-2" href="{{ route('people.show', $sibling->id) }}">{{ $sibling->name }}</a>
                            @endforeach
                        </dd>
                    </div>
                @endif
                <div>
                    <dt class="text-slate-500">{{ __('Told when :name gives', ['name' => $person->first_name]) }}</dt>
                    <dd>
                        @forelse ($contacts as $contact)
                            <div wire:key="con-{{ $contact->id }}">
                                @if ($contact->recipient_person_id)
                                    <a class="link" href="{{ route('people.show', $contact->recipient_person_id) }}">{{ $contact->name }}</a>
                                @else {{ $contact->name }} @endif
                                <span class="text-slate-500">({{ strtolower(Labels::of('CONTACT_RELATIONSHIP', $contact->relationship)) }}) {{ $contact->address ?: __('no phone on record') }} · {{ Labels::of('CHANNEL', $contact->channel) }}</span>
                                @if ($canManage) <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="removeContact('{{ $contact->id }}')">{{ __('remove') }}</button> @endif
                            </div>
                        @empty
                            <span class="text-slate-400">{{ __('Nobody named. For a child, the parents above are told by SMS.') }}</span>
                        @endforelse
                    </dd>
                </div>
            </dl>
        </section>

        {{-- how this person's own receipt messages come (part 41) --}}
        <section class="card" data-test="receipt-messages">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="h2">{{ __('Receipt messages') }}</h2>
                @if ($canManage) <button type="button" class="btn-light" wire:click="show('messages')">{{ __('Change') }}</button> @endif
            </div>
            @if ($open === 'messages')
                <form wire:submit="saveMessages" class="mb-4 space-y-2 rounded-md border border-slate-200 bg-slate-50 p-3">
                    @foreach ($receiptMessages as $choice)
                        <label class="flex items-start gap-2 text-sm" wire:key="rm-{{ $choice->channel }}">
                            <input type="checkbox" class="mt-1" wire:model="receiptBy.{{ $choice->channel }}">
                            <span>{{ Labels::of('CHANNEL', $choice->channel) }}
                                <span class="text-slate-500">{{ $choice->address ?: ($choice->channel === 'email' ? __('no email on record') : __('no phone on record')) }}</span>
                                @if (! $choice->available) <span class="badge-amber">{{ __('The church does not have this service') }}</span> @endif
                            </span>
                        </label>
                    @endforeach
                    <p class="hint">{{ __('SMS is on for everyone with a mobile phone; untick it where the person wants none. Tick WhatsApp or email only where the person has agreed. On WhatsApp the wording is the platform\'s approved one.') }}</p>
                    <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Save') }}</button>
                </form>
            @endif
            @php $chosen = array_filter($receiptMessages, fn ($choice) => $choice->enabled); @endphp
            <p class="text-sm">
                @forelse ($chosen as $choice)
                    <span class="mr-3 whitespace-nowrap"><span class="badge-green">{{ Labels::of('CHANNEL', $choice->channel) }}</span>
                        <span class="text-slate-600">{{ $choice->address ?: __('nowhere to send it') }}</span>
                        @if (! $choice->available) <span class="badge-amber">{{ __('The church does not have this service') }}</span> @endif</span>
                @empty
                    <span class="text-slate-400">{{ __(':name gets no message when a receipt is issued.', ['name' => $person->first_name]) }}</span>
                @endforelse
            </p>
        </section>

        {{-- household and groups --}}
        <section class="card">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="h2">{{ __('Household') }}</h2>
                @if ($canManage) <button type="button" class="btn-light" wire:click="show('household')">{{ $households->isEmpty() ? __('Put in a household') : __('Move') }}</button> @endif
            </div>
            @if ($open === 'household')
                <form wire:submit="setHousehold" class="mb-4 space-y-3 rounded-md border border-slate-200 bg-slate-50 p-3">
                    <x-input label="Household" name="householdId" :options="$allHouseholds" empty="A new household" live />
                    @if ($householdId === '')
                        <x-input label="Name of the new household" name="newHousehold" placeholder="{{ __('The :name family', ['name' => $person->last_name]) }}" />
                    @endif
                    <x-input label="Place in the household" name="householdRole" :options="Labels::HOUSEHOLD_ROLE" />
                    <button type="submit" class="btn">{{ __('Save') }}</button>
                </form>
            @endif
            @forelse ($households as $household)
                <p class="text-sm" wire:key="hh-{{ $household->id }}">
                    <a class="link" href="{{ route('households.show', $household->id) }}">{{ $household->name }}</a>
                    <span class="text-slate-500">({{ strtolower(Labels::of('HOUSEHOLD_ROLE', $household->role)) }})</span>
                    @if ($canManage) <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="leaveHousehold('{{ $household->id }}')" wire:confirm="{{ __('Take them out of this household?') }}">{{ __('take out') }}</button> @endif
                </p>
            @empty
                <p class="text-sm text-slate-400">{{ __('Not in a household.') }}</p>
            @endforelse

            <div class="mb-3 mt-6 flex items-center justify-between">
                <h2 class="h2">{{ __('Groups') }}</h2>
                @if ($canManage) <button type="button" class="btn-light" wire:click="show('group')">{{ __('Place in a group') }}</button> @endif
            </div>
            @if ($open === 'group')
                <form wire:submit="joinGroup" class="mb-4 grid gap-3 rounded-md border border-slate-200 bg-slate-50 p-3 md:grid-cols-3">
                    <x-input label="Group" name="groupId" :options="$allGroups" empty="Choose" />
                    <x-input label="Role" name="groupRoleId" :options="$groupRoles" empty="Choose" />
                    <x-input label="Term (optional)" name="termLabel" placeholder="2027" />
                    <div><button type="submit" class="btn">{{ __('Save') }}</button></div>
                </form>
            @endif
            @forelse ($memberships as $membership)
                <p class="text-sm" wire:key="gm-{{ $membership->id }}">
                    <a class="link" href="{{ route('groups.show', $membership->group_id) }}">{{ $membership->group_name }}</a>
                    <span class="text-slate-500">{{ $membership->role_name }}@if ($membership->term_label), {{ $membership->term_label }}@endif</span>
                    @if ($canManage) <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="leaveGroup('{{ $membership->id }}')" wire:confirm="{{ __('Take them out of this group?') }}">{{ __('take out') }}</button> @endif
                </p>
            @empty
                <p class="text-sm text-slate-400">{{ __('Not in any group.') }}</p>
            @endforelse
        </section>

        {{-- membership --}}
        <section class="card">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="h2">{{ __('Membership') }}</h2>
                @if ($canManage)
                    <div class="flex gap-2">
                        <button type="button" class="btn-light" wire:click="show('event')">{{ __('Record an event') }}</button>
                        <button type="button" class="btn-light" wire:click="show('correct')">{{ __('Correct the status') }}</button>
                    </div>
                @endif
            </div>
            @if ($open === 'event')
                <form wire:submit="recordEvent" class="mb-4 space-y-3 rounded-md border border-slate-200 bg-slate-50 p-3">
                    <div class="grid gap-3 md:grid-cols-2">
                        <x-input label="Event" name="eventType" :options="Labels::MEMBERSHIP_EVENT" live />
                        <x-input label="Date" name="eventDate" type="date" />
                        @if (in_array($eventType, ['baptism', 'profession_of_faith', 'reinstatement']))
                            <x-input label="Place" name="eventPlace" />
                            <x-input label="Officiated by" name="eventBy" />
                        @elseif (in_array($eventType, ['transfer_in', 'transfer_out']))
                            <x-input label="{{ $eventType === 'transfer_in' ? __('From which church') : __('To which church') }}" name="eventOtherChurch" />
                        @endif
                        <x-input label="Reason or note" name="eventReason" class="md:col-span-2" />
                    </div>
                    <p class="hint">{{ __('The event sets the standing: baptism, profession of faith, transfer in and reinstatement make a member; transfer out, removal and death end it.') }}</p>
                    <button type="submit" class="btn">{{ __('Record') }}</button>
                </form>
            @elseif ($open === 'correct')
                <form wire:submit="correctStatus" class="mb-4 space-y-3 rounded-md border border-slate-200 bg-slate-50 p-3">
                    <p class="hint">{{ __('Only for a status that was entered by mistake, when no event took place.') }}</p>
                    <div class="grid gap-3 md:grid-cols-2">
                        <x-input label="Correct status" name="correctTo" :options="Labels::MEMBERSHIP_STATUS_SHORT" />
                        <x-input label="Reason" name="correctReason" />
                    </div>
                    <button type="submit" class="btn">{{ __('Correct') }}</button>
                </form>
            @endif
            <table class="tbl">
                <tbody>
                    @forelse ($events as $event)
                        <tr wire:key="ev-{{ $event->id }}">
                            <td class="whitespace-nowrap">{{ Labels::day($event->event_date) }}</td>
                            <td>{{ Labels::of('MEMBERSHIP_EVENT', $event->event_type) }}</td>
                            <td class="text-slate-600">{{ implode(' · ', array_filter([$event->place, $event->officiated_by, $event->other_church_name, $event->reason])) }}</td>
                        </tr>
                    @empty
                        <tr><td class="text-slate-400">{{ __('No membership events recorded.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</div>
