@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('platform.churches') }}">{{ __('Churches and subscriptions') }}</a></p>
        <h1 class="h1">{{ __('Conferences and their users') }}</h1>
        <p class="hint">{{ __('A conference user reads the conference\'s reports across its churches: totals per church, never a giver\'s name, a church\'s expenses or its accounts. They need no place in any church. A pastor is named for his own district and sees its churches only. Only a platform admin names them.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($link)
        <div class="card mb-4 border border-teal-200" data-test="invite-link">
            <p class="text-sm">
                {!! __('Pass this link to :name (username :username). With it they set their own password. It works once, :life.', ['name' => '<strong>'.e($link['name']).'</strong>', 'username' => '<strong>'.e($link['username']).'</strong>', 'life' => e($link['life'])]) !!}
                @if ($link['emailed']) {{ __('It was also sent to :email.', ['email' => $link['email']]) }} @endif
            </p>
            <input type="text" readonly class="field-sm mt-2 font-mono" value="{{ $link['link'] }}" aria-label="{{ __('The link') }}" onfocus="this.select()">
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            @forelse ($organizations as $organization)
                <div class="card {{ $organization->is_active ? '' : 'text-slate-400' }}" wire:key="o-{{ $organization->id }}" data-test="conference-{{ $organization->short_name ?: $organization->id }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="h2">{{ $organization->name }} @if ($organization->short_name) <span class="text-sm font-normal text-slate-500">{{ $organization->short_name }}</span> @endif</h2>
                        <span class="text-sm text-slate-600">
                            {{ $organization->level === 'district' ? __('District of :conference', ['conference' => $organization->parent_name]) : __(Labels::ORGANIZATION_LEVEL[$organization->level] ?? $organization->level) }}
                            · {{ trans_choice(':count church on the platform|:count churches on the platform', count($organization->churches), ['count' => count($organization->churches)]) }}</span>
                    </div>
                    @if ($organization->level === 'district')
                        <div class="mt-2 text-sm" data-test="district-churches">
                            @forelse ($organization->churches as $church)
                                <span class="mr-3 whitespace-nowrap">{{ $church->name }}
                                    <button type="button" class="link text-xs" wire:click="takeOutOfDistrict('{{ $church->id }}')">{{ __('Take out') }}</button></span>
                            @empty
                                <span class="text-slate-600">{{ __('No church is in this district yet.') }}</span>
                            @endforelse
                            @if ($organization->free)
                                <div class="mt-2 flex flex-wrap items-end gap-2">
                                    <select class="field-sm max-w-xs" wire:model="churchFor.{{ $organization->id }}" aria-label="{{ __('Church') }}">
                                        <option value="">{{ __('Choose a church') }}</option>
                                        @foreach ($organization->free as $churchId => $churchName) <option value="{{ $churchId }}">{{ $churchName }}</option> @endforeach
                                    </select>
                                    <button type="button" class="btn-light" wire:click="putInDistrict('{{ $organization->id }}')">{{ __('Put in this district') }}</button>
                                </div>
                                @error('churchFor.'.$organization->id) <p class="error" role="alert">{{ $message }}</p> @enderror
                            @endif
                        </div>
                    @endif
                    <table class="tbl mt-2">
                        <thead><tr><th>{{ __('Conference user') }}</th><th>{{ __('Username') }}</th><th>{{ __('Since') }}</th><th>{{ __('Last sign-in') }}</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($users[$organization->id] ?? [] as $user)
                                <tr wire:key="u-{{ $organization->id }}-{{ $user->id }}">
                                    <td>{{ $user->full_name }} @unless ($user->is_active) <span class="badge">{{ __('Login closed') }}</span> @endunless</td>
                                    <td>{{ $user->username }}</td>
                                    <td class="whitespace-nowrap">{{ Labels::day(substr((string) $user->granted_at, 0, 10)) }}</td>
                                    <td class="whitespace-nowrap">{{ $user->last_login_at ? Labels::day(substr((string) $user->last_login_at, 0, 10)) : ($user->has_password ? __('Not yet') : __('Has not set a password')) }}</td>
                                    <td class="whitespace-nowrap text-right">
                                        <button type="button" class="link" wire:click="sendLink('{{ $user->id }}')">{{ $user->has_password ? __('Password link') : __('Invite again') }}</button>
                                        <button type="button" class="link ml-2 text-red-700" wire:click="endAccess('{{ $organization->id }}', '{{ $user->id }}')"
                                                wire:confirm="{{ __('End :name\'s access to the reports of :conference?', ['name' => $user->full_name, 'conference' => $organization->name]) }}">{{ __('End access') }}</button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-slate-600">{{ __('Nobody reads this conference\'s reports yet.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @empty
                <div class="card text-slate-600">{{ __('No conference yet. Add one here, or when adding a church.') }}</div>
            @endforelse
        </div>

        <div class="space-y-4">
            <form wire:submit="addUser" class="card space-y-3">
                <h2 class="h2">{{ __('Add a conference user') }}</h2>
                <x-input label="Conference or district" name="conferenceId" :options="$choices" empty="Choose" />
                <x-input label="Username" name="username" hint="An existing login is added as it is. A new username creates a login." />
                <x-input label="Name" name="fullName" hint="Needed for a new login" />
                <x-input label="Email" name="email" type="email" hint="The invitation link is sent here, and shown on this page" />
                <x-input label="Phone" name="phone" type="tel" />
                <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Add the conference user') }}</button>
            </form>

            <form wire:submit="addConference" class="card space-y-3">
                <h2 class="h2">{{ __('Add a conference or a district') }}</h2>
                <x-input label="Kind" name="newLevel" :options="Labels::ORGANIZATION_LEVEL" live />
                @if ($newLevel === 'district')
                    <x-input label="Conference" name="newParent" :options="$parents" empty="Choose" hint="A district is the churches one pastor looks after. A user named for it sees those churches only." />
                @endif
                <x-input label="Name" name="newName" placeholder="{{ __('South-East Tanzania Conference') }}" />
                <x-input label="Short name" name="newShortName" placeholder="SEC" />
                <button type="submit" class="btn-light" wire:loading.attr="disabled">{{ __('Add') }}</button>
            </form>
        </div>
    </div>
</div>
