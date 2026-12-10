<div>
    <p class="text-sm"><a class="link" href="{{ route('users.index') }}">{{ __('Users and roles') }}</a></p>
    <h1 class="h1 mb-4">{{ __('What each role may do') }}</h1>
    <x-notice :notice="$notice" />

    @php
        $chosen = $roles->firstWhere('id', $roleId);
    @endphp

    <div class="grid gap-4 lg:grid-cols-3">
        <section class="card">
            <h2 class="h2 mb-2">{{ __('Roles') }}</h2>
            <ul class="space-y-1 text-sm">
                @foreach ($roles as $role)
                    <li wire:key="r-{{ $role->id }}">
                        <button type="button" wire:click="choose('{{ $role->id }}')"
                                class="block w-full rounded px-2 py-1.5 text-left hover:bg-slate-100 {{ $role->id === $roleId ? 'bg-slate-100 font-medium' : '' }}">
                            {{ __($role->name) }}
                            <span class="font-normal text-slate-500">· {{ trans_choice(':count user|:count users', $role->users) }}@unless ($role->is_system) · {{ __('your own') }} @endunless</span>
                        </button>
                    </li>
                @endforeach
            </ul>

            <form wire:submit="add" class="mt-5 space-y-2 border-t border-slate-200 pt-4">
                <h3 class="text-sm font-semibold">{{ __('Add a role of your own') }}</h3>
                <x-input label="Name" name="newName" />
                <x-input label="What it is for" name="newDescription" />
                <button type="submit" class="btn-light">{{ __('Add') }}</button>
            </form>
        </section>

        @if ($chosen)
            <form wire:submit="save" class="card lg:col-span-2" wire:key="perm-{{ $roleId }}">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="h2">{{ __($chosen->name) }}</h2>
                        <p class="hint">{{ __((string) $chosen->description) }}</p>
                    </div>
                    <div class="flex gap-2">
                        @unless ($chosen->is_system)
                            <button type="button" class="btn-danger" wire:click="remove" wire:confirm="{{ __('Remove the role :name? Users who hold it lose what it allowed.', ['name' => $chosen->name]) }}">{{ __('Remove') }}</button>
                        @endunless
                        <button type="submit" class="btn">{{ __('Save') }}</button>
                    </div>
                </div>

                <div class="space-y-4">
                    @foreach ($permissions as $module => $list)
                        <fieldset>
                            <legend class="text-sm font-semibold">{{ __($modules[$module] ?? ucfirst($module)) }}</legend>
                            <div class="mt-1 grid gap-x-6 gap-y-1 md:grid-cols-2">
                                @foreach ($list as $permission)
                                    <label class="flex items-start gap-2 text-sm" wire:key="p-{{ $permission->code }}">
                                        <input type="checkbox" class="mt-1" wire:model="codes" value="{{ $permission->code }}">
                                        <span>{{ __((string) $permission->description) }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach
                </div>
            </form>
        @endif
    </div>
</div>
