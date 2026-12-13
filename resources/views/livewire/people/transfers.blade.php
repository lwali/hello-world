@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Membership transfers') }}</h1>
        <p class="hint">{{ __('A member moving to or from another church that uses this system. One church asks, the church the member is leaving grants the letter, and the church they are joining accepts. The member\'s record moves only when the transfer is accepted; their giving history stays with the church they gave to.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($canManage)
        <div class="card mb-4">
            <h2 class="h2">{{ __('Start a transfer') }}</h2>
            @if ($churches->isEmpty())
                <p class="mt-2 text-sm text-slate-600">{{ __('No other church uses this system yet. For a church that does not, record "Transfer in" or "Transfer out" on the person\'s page with the church\'s name.') }}</p>
            @else
                <form wire:submit="start" class="mt-2 space-y-3">
                    <div class="flex flex-wrap gap-4 text-sm">
                        <label class="flex items-center gap-2"><input type="radio" wire:model.live="direction" value="in" data-test="direction-in"> {{ __('A member is coming to us') }}</label>
                        <label class="flex items-center gap-2"><input type="radio" wire:model.live="direction" value="out" data-test="direction-out"> {{ __('One of our members is leaving') }}</label>
                    </div>
                    <div class="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                        <x-input label="{{ $direction === 'in' ? __('The church they are coming from') : __('The church they are going to') }}" name="otherChurch"
                                 :options="$churches->mapWithKeys(fn ($c) => [$c->church_id => $c->church_name.($c->place ? ' ('.$c->place.')' : '')])->all()" empty="Choose" />
                        @if ($direction === 'in')
                            <x-input label="Name, as the other church knows them" name="personName" />
                            <x-input label="Mobile phone" name="personPhone" hint="Helps the other church find the right person" />
                            <x-input label="Date of birth" name="personBirth" type="date" />
                        @else
                            <div class="md:col-span-2">
                                @if ($pickedId && ! $transferId)
                                    <p class="label">{{ __('The member who is leaving') }}</p>
                                    <p class="text-sm"><strong data-test="picked">{{ $pickedName }}</strong>
                                        <button type="button" class="link" wire:click="unpick">{{ __('someone else') }}</button></p>
                                @elseif (! $transferId)
                                    <x-input label="Find the member: name, phone or member number" name="find" live />
                                    <ul class="text-sm">
                                        @foreach ($found as $one)
                                            <li wire:key="s-{{ $one->person_id }}"><button type="button" class="link" wire:click="pick('{{ $one->person_id }}')">{{ $one->full_name }}</button>
                                                <span class="text-slate-500">{{ $one->member_number }} {{ $one->phone_mobile ?? '' }}</span></li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @endif
                    </div>
                    <x-input label="Note for the other church" name="notes" class="max-w-xl" />
                    <button type="submit" class="btn" data-test="start">{{ $direction === 'in' ? __('Ask for the letter') : __('Start the transfer') }}</button>
                </form>
            @endif
        </div>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Waiting for us') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Other church') }}</th><th>{{ __('Where it stands') }}</th><th>{{ __('Asked on') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($ours as $row)
                    <tr wire:key="o-{{ $row->transfer_id }}" data-test="ours-{{ $row->direction }}">
                        <td>
                            @if ($row->person_id) <a class="link" href="{{ route('people.show', $row->person_id) }}">{{ $row->person_name }}</a>
                            @else {{ $row->person_name }} @endif
                            <div class="text-xs text-slate-500">{{ $row->person_phone }} @if ($row->person_date_of_birth) · {{ __('born :date', ['date' => Labels::day($row->person_date_of_birth)]) }} @endif</div>
                            @if ($row->notes) <div class="max-w-72 text-xs text-slate-500">{{ $row->notes }}</div> @endif
                        </td>
                        <td>{{ $row->direction === 'in' ? __('Coming from :church', ['church' => $row->other_church_name]) : __('Going to :church', ['church' => $row->other_church_name]) }}</td>
                        <td>
                            @if ($row->direction === 'out') <span class="badge-amber">{{ $row->started_by_us ? __('Letter still to grant') : __('They ask for the letter') }}</span>
                                @if ($row->person_id === null) <div class="text-xs text-slate-500">{{ __('Say which of your people this is') }}</div> @endif
                                @if ($row->open_pledges > 0) <div class="text-xs text-amber-900" data-test="open-pledges">{{ __('Has :count open pledge(s), :amount in all. They stay with this church.', ['count' => $row->open_pledges, 'amount' => Labels::money($row->open_pledge_amount).' '.$currency]) }}</div> @endif
                            @else <span class="badge-green">{{ __('Letter granted, to accept') }}</span>
                                <div class="text-xs text-slate-500">{{ Labels::day($row->letter_sent_date) }} · {{ $row->is_baptised_member ? __('Baptised member') : __('Not a baptised member') }}</div>
                            @endif
                        </td>
                        <td class="whitespace-nowrap">{{ Labels::day($row->requested_date) }}<div class="text-xs text-slate-500">{{ $row->started_by_us ? __('by us') : __('by them') }}</div></td>
                        <td class="whitespace-nowrap text-right">
                            @if ($canManage)
                                @if ($row->direction === 'out')
                                    <button type="button" class="btn-light" wire:click="act('{{ $row->transfer_id }}', 'letter')" data-test="letter">{{ __('Grant the letter') }}</button>
                                    @if ($row->started_by_us)
                                        <button type="button" class="btn-light" wire:click="act('{{ $row->transfer_id }}', 'cancel')">{{ __('Take back') }}</button>
                                    @else
                                        <button type="button" class="btn-light" wire:click="act('{{ $row->transfer_id }}', 'decline')">{{ __('Decline') }}</button>
                                    @endif
                                @else
                                    <button type="button" class="btn-light" wire:click="act('{{ $row->transfer_id }}', 'accept')" data-test="accept">{{ __('Accept') }}</button>
                                    <button type="button" class="btn-light" wire:click="act('{{ $row->transfer_id }}', 'decline')">{{ __('Decline') }}</button>
                                @endif
                            @endif
                        </td>
                    </tr>
                    @if ($transferId === $row->transfer_id && $doing !== '')
                        <tr wire:key="of-{{ $row->transfer_id }}" class="bg-slate-50"><td colspan="5">
                            @if ($doing === 'letter')
                                <form wire:submit="grantLetter" class="space-y-3 py-2">
                                    @if ($row->person_id === null)
                                        @if ($pickedId)
                                            <p class="text-sm">{{ __('On our records this is') }} <strong>{{ $pickedName }}</strong>
                                                <button type="button" class="link" wire:click="unpick">{{ __('someone else') }}</button></p>
                                        @else
                                            <x-input label="Find the member on our records: name, phone or member number" name="find" live class="max-w-md" />
                                            <ul class="text-sm">
                                                @foreach ($found as $one)
                                                    <li wire:key="lf-{{ $one->person_id }}"><button type="button" class="link" wire:click="pick('{{ $one->person_id }}')">{{ $one->full_name }}</button>
                                                        <span class="text-slate-500">{{ $one->member_number }} {{ $one->phone_mobile ?? '' }}</span></li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    @endif
                                    <div class="flex flex-wrap items-end gap-3">
                                        <x-input label="Church board voted on" name="boardVote" type="date" />
                                        <x-input label="Church voted on" name="churchVote" type="date" />
                                        <button type="submit" class="btn" data-test="grant">{{ __('Grant the letter') }}</button>
                                        <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                                    </div>
                                    <p class="text-xs text-slate-500">{{ __('The member stays on your records, and can still give here, until the other church accepts.') }}</p>
                                </form>
                            @elseif ($doing === 'accept')
                                <form wire:submit="accept" class="space-y-3 py-2">
                                    <div class="flex flex-wrap items-end gap-3">
                                        <x-input label="Church voted on" name="churchVote" type="date" />
                                        <x-input label="Member number here" name="memberNumber" hint="Leave empty to give one later" />
                                    </div>
                                    <div class="text-sm">
                                        @if ($pickedId)
                                            <p>{{ __('Use the record we already have:') }} <strong>{{ $pickedName }}</strong>
                                                <button type="button" class="link" wire:click="unpick">{{ __('make a new record instead') }}</button></p>
                                        @else
                                            <x-input label="Already on our records (a visitor, or a member coming back)? Find them" name="find" live class="max-w-md" hint="Leave empty and a new record is made from the other church's details" />
                                            <ul>
                                                @foreach ($found as $one)
                                                    <li wire:key="af-{{ $one->person_id }}"><button type="button" class="link" wire:click="pick('{{ $one->person_id }}')">{{ $one->full_name }}</button>
                                                        <span class="text-slate-500">{{ $one->member_number }} {{ $one->phone_mobile ?? '' }} · {{ Labels::of('MEMBERSHIP_STATUS_SHORT', $one->membership_status) }}</span></li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                    <button type="submit" class="btn" data-test="accept-now"
                                            wire:confirm="{{ __('Accept :name into this church? Their record moves here now and this cannot be undone.', ['name' => $row->person_name]) }}">{{ __('Accept the member') }}</button>
                                    <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                                </form>
                            @else
                                <form wire:submit="closeTransfer" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="{{ $doing === 'decline' ? __('Why it is declined (the other church sees this)') : __('Why it is taken back (the other church sees this)') }}" name="reason" class="min-w-72 flex-1" />
                                    <button type="submit" class="btn" data-test="close-transfer">{{ $doing === 'decline' ? __('Decline') : __('Take back') }}</button>
                                    <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                                </form>
                            @endif
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('Nothing is waiting for this church.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Waiting for the other church') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Other church') }}</th><th>{{ __('Where it stands') }}</th><th>{{ __('Asked on') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($theirs as $row)
                    <tr wire:key="t-{{ $row->transfer_id }}" data-test="theirs-{{ $row->direction }}">
                        <td>
                            @if ($row->person_id) <a class="link" href="{{ route('people.show', $row->person_id) }}">{{ $row->person_name }}</a>
                            @else {{ $row->person_name }} @endif
                            <div class="text-xs text-slate-500">{{ $row->person_phone }}</div>
                        </td>
                        <td>{{ $row->direction === 'in' ? __('Coming from :church', ['church' => $row->other_church_name]) : __('Going to :church', ['church' => $row->other_church_name]) }}</td>
                        <td>
                            @if ($row->direction === 'in') <span class="badge">{{ __('We asked for the letter') }}</span>
                            @else <span class="badge">{{ __('Letter granted, they are to accept') }}</span>
                                <div class="text-xs text-slate-500">{{ Labels::day($row->letter_sent_date) }}</div>
                            @endif
                        </td>
                        <td class="whitespace-nowrap">{{ Labels::day($row->requested_date) }}<div class="text-xs text-slate-500">{{ $row->started_by_us ? __('by us') : __('by them') }}</div></td>
                        <td class="whitespace-nowrap text-right">
                            @if ($canManage && (($row->status === 'requested' && $row->started_by_us) || ($row->status === 'letter_sent' && $row->direction === 'out')))
                                <button type="button" class="btn-light" wire:click="act('{{ $row->transfer_id }}', 'cancel')" data-test="take-back">{{ __('Take back') }}</button>
                            @endif
                        </td>
                    </tr>
                    @if ($transferId === $row->transfer_id && $doing === 'cancel')
                        <tr wire:key="tf-{{ $row->transfer_id }}" class="bg-slate-50"><td colspan="5">
                            <form wire:submit="closeTransfer" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why it is taken back (the other church sees this)" name="reason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn" data-test="close-transfer">{{ __('Take back') }}</button>
                                <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('Nothing is waiting for another church.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($finished->isNotEmpty())
        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('Finished') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Other church') }}</th><th>{{ __('Outcome') }}</th><th>{{ __('What moved') }}</th></tr></thead>
                <tbody>
                    @foreach ($finished as $row)
                        <tr wire:key="f-{{ $row->transfer_id }}" data-test="finished-{{ $row->status }}">
                            <td>
                                @if ($row->person_id) <a class="link" href="{{ route('people.show', $row->person_id) }}">{{ $row->person_name }}</a>
                                @else {{ $row->person_name }} @endif
                            </td>
                            <td>{{ $row->direction === 'in' ? __('Coming from :church', ['church' => $row->other_church_name]) : __('Going to :church', ['church' => $row->other_church_name]) }}</td>
                            <td>
                                <span class="{{ ['accepted' => 'badge-green', 'rejected' => 'badge-red'][$row->status] ?? 'badge' }}">{{ Labels::of('MEMBER_TRANSFER_STATUS', $row->status) }}</span>
                                <span class="text-xs text-slate-500">{{ Labels::day($row->accepted_date ?? $row->closed_at) }}
                                    @if ($row->status !== 'accepted') · {{ $row->closed_by_us ? __('by us') : __('by them') }} @endif</span>
                                @if ($row->closed_reason) <div class="max-w-72 text-xs text-slate-500">{{ $row->closed_reason }}</div> @endif
                            </td>
                            <td class="text-xs text-slate-600">
                                @if ($row->status === 'accepted' && $row->moved)
                                    {{ $row->moved->existing_record ? __('Joined to a record the church already had') : __('Personal details') }}@if ($row->moved->family_links > 0), {{ __(':count family link(s)', ['count' => $row->moved->family_links]) }}@endif@if ($row->moved->household === 'joined'), {{ __('joined the family\'s household') }}@elseif ($row->moved->household === 'new'), {{ __('a new household') }}@endif@if ($row->moved->member_login), {{ __('member app login') }}@endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
