@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Member app sign-ups') }}</h1>
        <p class="hint">{{ __('A member signs up in the member app with a code sent to their phone. When exactly one person has that number, they are linked at once. The others wait here for you to say who they are.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card mb-4 text-sm">
        @if ($selfSignup)
            <p>{{ __('Give members this address to join:') }} <a class="link break-all font-medium" href="{{ $joinLink }}" data-test="join-link">{{ $joinLink }}</a></p>
        @else
            <p class="text-amber-900">{{ __('Signing up in the app is turned off for this church (Church settings).') }}</p>
        @endif
    </div>

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">{{ __('Waiting for the office') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Phone') }}</th><th>{{ __('Name they typed') }}</th><th>{{ __('Confirmed their phone') }}</th><th>{{ __('People with that number') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($waiting as $row)
                    <tr wire:key="w-{{ $row->request_id }}" data-test="signup-waiting">
                        <td class="whitespace-nowrap">{{ $row->phone }}</td>
                        <td>{{ $row->claimed_name }}</td>
                        <td class="whitespace-nowrap">{{ Labels::time($row->verified_at, $timezone) }}</td>
                        <td>
                            @forelse ($row->phone_matches as $match)
                                <div>{{ $match->name }} <span class="text-slate-500">{{ $match->member_number }}</span>
                                    @if ($match->has_login) <span class="badge">{{ __('already has a login') }}</span>
                                    @else <button type="button" class="link" wire:click="linkTo('{{ $row->request_id }}', '{{ $match->person_id }}')" wire:confirm="{{ __('Link this sign-up to :name?', ['name' => $match->name]) }}">{{ __('This is them') }}</button> @endif</div>
                            @empty
                                <span class="text-slate-500">{{ __('Nobody on record has this number') }}</span>
                            @endforelse
                        </td>
                        <td class="whitespace-nowrap text-right">
                            <button type="button" class="btn-light" wire:click="review('{{ $row->request_id }}')">{{ __('Find the person') }}</button>
                            <button type="button" class="btn-light" wire:click="review('{{ $row->request_id }}', 'reject')">{{ __('Turn down') }}</button>
                        </td>
                    </tr>
                    @if ($requestId === $row->request_id)
                        <tr wire:key="wr-{{ $row->request_id }}" class="bg-slate-50"><td colspan="5">
                            @if ($doing === 'reject')
                                <form wire:submit="reject" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="Why it is turned down" name="note" class="min-w-72 flex-1" />
                                    <button type="submit" class="btn">{{ __('Turn it down') }}</button>
                                    <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                                </form>
                            @else
                                <div class="space-y-2 py-2">
                                    @if ($pickedId)
                                        <p class="text-sm">{{ __('Link this sign-up to') }} <strong>{{ $pickedName }}</strong>
                                            <button type="button" class="link" wire:click="unpick">{{ __('someone else') }}</button></p>
                                        <button type="button" class="btn" wire:click="link">{{ __('Link them') }}</button>
                                    @else
                                        <x-input label="Find the person: name, phone or member number" name="find" live class="max-w-md" />
                                        <ul class="text-sm">
                                            @foreach ($found as $person)
                                                <li wire:key="f-{{ $person->person_id }}"><button type="button" class="link" wire:click="pick('{{ $person->person_id }}')">{{ $person->full_name }}</button>
                                                    <span class="text-slate-500">{{ $person->member_number }} {{ $person->phone_mobile ?? '' }}</span></li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                                </div>
                            @endif
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No sign-up is waiting.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card mb-4 overflow-x-auto">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 class="h2">{{ __('Members who can use the app') }}</h2>
            <x-input label="Find" name="search" live class="w-64" />
        </div>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Member') }}</th><th>{{ __('Signs in with') }}</th><th>{{ __('How') }}</th><th>{{ __('Last signed in') }}</th><th>{{ __('State') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($logins as $login)
                    <tr wire:key="l-{{ $login->member_login_id }}" class="{{ $login->status === 'revoked' ? 'text-slate-400' : '' }}" data-test="login-{{ $login->status }}">
                        <td><a class="link" href="{{ route('people.show', $login->person_id) }}">{{ $login->person_name }}</a> <span class="text-slate-500">{{ $login->member_number }}</span></td>
                        <td>{{ $login->username }}</td>
                        <td>{{ Labels::of('MEMBER_LOGIN_SOURCE', $login->source) }}<div class="text-xs text-slate-500">{{ Labels::time($login->granted_at, $timezone, 'j M Y') }}</div></td>
                        <td class="whitespace-nowrap">{{ $login->last_login_at ? Labels::time($login->last_login_at, $timezone) : __('Never') }}</td>
                        <td><span class="{{ ['active' => 'badge-green', 'suspended' => 'badge-amber'][$login->status] ?? 'badge' }}">{{ Labels::of('MEMBER_LOGIN_STATUS', $login->status) }}</span>
                            @if ($login->status_reason) <div class="max-w-56 text-xs text-slate-500">{{ $login->status_reason }}</div> @endif</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($login->status === 'active')
                                @if ($canChat) <a class="link" href="{{ route('member-chat', ['person' => $login->person_id]) }}">{{ __('Chat') }}</a> @endif
                                <button type="button" class="link ml-2" wire:click="changeLogin('{{ $login->member_login_id }}', 'suspended')">{{ __('Suspend') }}</button>
                            @elseif ($login->status === 'suspended')
                                <button type="button" class="link" wire:click="changeLogin('{{ $login->member_login_id }}', 'active')">{{ __('Put back in use') }}</button>
                            @endif
                            @if ($login->status !== 'revoked')
                                <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="changeLogin('{{ $login->member_login_id }}', 'revoked')">{{ __('take away') }}</button>
                            @endif
                        </td>
                    </tr>
                    @if ($loginId === $login->member_login_id && $loginStatus !== 'active')
                        <tr wire:key="lr-{{ $login->member_login_id }}" class="bg-slate-50"><td colspan="6">
                            <form wire:submit="saveLogin" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="{{ $loginStatus === 'revoked' ? __('Why the login is taken away for good') : __('Why the login is suspended') }}" name="loginReason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">{{ $loginStatus === 'revoked' ? __('Take it away') : __('Suspend') }}</button>
                                <button type="button" class="btn-light" wire:click="close">{{ __('Not now') }}</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="6" class="text-slate-600">{{ __('No member can use the app yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($recent->isNotEmpty())
        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('Latest sign-ups') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Phone') }}</th><th>{{ __('Name they typed') }}</th><th>{{ __('When') }}</th><th>{{ __('Outcome') }}</th></tr></thead>
                <tbody>
                    @foreach ($recent as $row)
                        <tr wire:key="r-{{ $row->request_id }}">
                            <td>{{ $row->phone }}</td><td>{{ $row->claimed_name }}</td>
                            <td class="whitespace-nowrap">{{ Labels::time($row->verified_at, $timezone) }}</td>
                            <td>{{ Labels::of('SIGNUP_STATUS', $row->status) ?? $row->status }}@if ($row->linked_person_name): {{ $row->linked_person_name }}@endif
                                @if ($row->review_note) <div class="text-xs text-slate-500">{{ $row->review_note }}</div> @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
