@use('Illuminate\Support\Carbon')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h1 class="h1">Users and roles</h1>
        <div class="flex gap-2">
            <a href="{{ route('roles.index') }}" class="btn-light">What each role may do</a>
            <button type="button" class="btn" wire:click="open('new')">Invite a user</button>
        </div>
    </div>

    <x-notice :notice="$notice" />

    @if ($link)
        <div class="card mb-4 border border-teal-200" data-test="invite-link">
            <p class="text-sm">
                Pass this link to <strong>{{ $link['name'] }}</strong> (username <strong>{{ $link['username'] }}</strong>). With it they set their own password. It works once, {{ $link['life'] }}.
                @if ($link['emailed']) It was also sent to {{ $link['email'] }}. @endif
            </p>
            <input type="text" readonly class="field-sm mt-2 font-mono" value="{{ $link['link'] }}" aria-label="The link" onfocus="this.select()">
        </div>
    @endif

    @if ($editing)
        <form wire:submit="{{ $editing === 'new' ? 'invite' : 'save' }}" class="card mb-4 space-y-4">
            <h2 class="h2">{{ $editing === 'new' ? 'Invite a user' : 'Change '.$full_name }}</h2>
            <div class="grid gap-4 md:grid-cols-4">
                <x-input label="Full name" name="full_name" />
                @if ($editing === 'new')
                    <x-input label="Username" name="username" hint="What they type to sign in" autocomplete="off" />
                @else
                    <div><span class="label">Username</span><p class="text-sm">{{ $username }}</p></div>
                @endif
                <x-input label="Email" name="email" type="email" hint="The link is sent here if given" />
                <x-input label="Phone" name="phone" type="tel" />
            </div>
            <fieldset>
                <legend class="label">Roles in this church</legend>
                <div class="grid gap-x-6 gap-y-1 md:grid-cols-2">
                    @foreach ($roles as $role)
                        <label class="flex items-start gap-2 text-sm" wire:key="role-{{ $role->id }}">
                            <input type="checkbox" class="mt-1" wire:model="roleIds" value="{{ $role->id }}">
                            <span><strong>{{ $role->name }}</strong> <span class="text-slate-600">{{ $role->description }}</span></span>
                        </label>
                    @endforeach
                </div>
                @error('roleIds') <p class="error" role="alert">{{ $message }}</p> @enderror
            </fieldset>
            <div class="flex gap-2">
                <button type="submit" class="btn" wire:loading.attr="disabled">{{ $editing === 'new' ? 'Invite' : 'Save' }}</button>
                <button type="button" class="btn-light" wire:click="open('{{ $editing }}')">Cancel</button>
            </div>
        </form>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>Name</th><th>Username</th><th>Roles</th><th>Email and phone</th><th>Last signed in</th><th></th></tr></thead>
            <tbody>
                @foreach ($users as $user)
                    <tr wire:key="u-{{ $user->id }}" class="{{ $user->is_active ? '' : 'text-slate-400' }}">
                        <td>
                            {{ $user->full_name }}
                            @if (! $user->is_active) <span class="badge">Access ended</span>
                            @elseif ($user->never_signed_in) <span class="badge-amber">Invited</span>
                            @elseif ($user->locked) <span class="badge-red">Locked</span> @endif
                        </td>
                        <td>{{ $user->username }}</td>
                        <td>{{ $user->roles ?: 'No role' }}</td>
                        <td>{{ $user->email }} {{ $user->phone }}</td>
                        <td>{{ $user->last_login_at ? Carbon::parse($user->last_login_at)->diffForHumans() : 'Never' }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($user->is_active)
                                <button type="button" class="link" wire:click="open('{{ $user->id }}')">Change</button>
                                <button type="button" class="link ml-2" wire:click="sendLink('{{ $user->id }}')">{{ $user->never_signed_in ? 'Invite again' : 'Password link' }}</button>
                                @if ($user->locked) <button type="button" class="link ml-2" wire:click="unlock('{{ $user->id }}')">Unlock</button> @endif
                                @if ($user->id !== auth()->id())
                                    <button type="button" class="ml-2 text-red-700 underline" wire:click="setAccess('{{ $user->id }}', false)"
                                            wire:confirm="End {{ $user->full_name }}'s access to this church?">End access</button>
                                @endif
                            @else
                                <button type="button" class="link" wire:click="setAccess('{{ $user->id }}', true)">Restore access</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
