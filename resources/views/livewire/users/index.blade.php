@use('Illuminate\Support\Carbon')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h1 class="h1">{{ __('Users and roles') }}</h1>
        <div class="flex gap-2">
            <a href="{{ route('roles.index') }}" class="btn-light">{{ __('What each role may do') }}</a>
            <button type="button" class="btn" wire:click="open('new')">{{ __('Invite a user') }}</button>
        </div>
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

    @if ($editing)
        <form wire:submit="{{ $editing === 'new' ? 'invite' : 'save' }}" class="card mb-4 space-y-4">
            <h2 class="h2">{{ $editing === 'new' ? __('Invite a user') : __('Change :name', ['name' => $full_name]) }}</h2>
            <div class="grid gap-4 md:grid-cols-4">
                <x-input label="Full name" name="full_name" />
                @if ($editing === 'new')
                    <x-input label="Username" name="username" hint="What they type to sign in" autocomplete="off" />
                @else
                    <div><span class="label">{{ __('Username') }}</span><p class="text-sm">{{ $username }}</p></div>
                @endif
                <x-input label="Email" name="email" type="email" hint="The link is sent here if given" />
                <x-input label="Phone" name="phone" type="tel" />
            </div>
            <fieldset>
                <legend class="label">{{ __('Roles in this church') }}</legend>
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
                <button type="submit" class="btn" wire:loading.attr="disabled">{{ $editing === 'new' ? __('Invite') : __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="open('{{ $editing }}')">{{ __('Cancel') }}</button>
            </div>
        </form>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Username') }}</th><th>{{ __('Roles') }}</th><th>{{ __('Email and phone') }}</th><th>{{ __('Last signed in') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($users as $user)
                    <tr wire:key="u-{{ $user->id }}" class="{{ $user->is_active ? '' : 'text-slate-400' }}">
                        <td>
                            {{ $user->full_name }}
                            @if (! $user->is_active) <span class="badge">{{ __('Access ended') }}</span>
                            @elseif ($user->never_signed_in) <span class="badge-amber">{{ __('Invited') }}</span>
                            @elseif ($user->locked) <span class="badge-red">{{ __('Locked') }}</span> @endif
                        </td>
                        <td>{{ $user->username }}</td>
                        <td>{{ $user->roles ? implode(', ', array_map('__', explode(', ', $user->roles))) : __('No role') }}</td>
                        <td>{{ $user->email }} {{ $user->phone }}</td>
                        <td>{{ $user->last_login_at ? Carbon::parse($user->last_login_at)->diffForHumans() : __('Never') }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($user->is_active)
                                <button type="button" class="link" wire:click="open('{{ $user->id }}')">{{ __('Change') }}</button>
                                <button type="button" class="link ml-2" wire:click="sendLink('{{ $user->id }}')">{{ $user->never_signed_in ? __('Invite again') : __('Password link') }}</button>
                                @if ($user->locked) <button type="button" class="link ml-2" wire:click="unlock('{{ $user->id }}')">{{ __('Unlock') }}</button> @endif
                                @if ($user->id !== auth()->id())
                                    <button type="button" class="ml-2 text-red-700 underline" wire:click="setAccess('{{ $user->id }}', false)"
                                            wire:confirm="{{ __('End :name\'s access to this church?', ['name' => $user->full_name]) }}">{{ __('End access') }}</button>
                                @endif
                            @else
                                <button type="button" class="link" wire:click="setAccess('{{ $user->id }}', true)">{{ __('Restore access') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
