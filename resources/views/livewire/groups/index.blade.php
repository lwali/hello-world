<div>
    <h1 class="h1 mb-4">{{ __('Groups') }}</h1>
    <x-notice :notice="$notice" />

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            @foreach ($types as $type)
                @php
                    $ofType = $groups->get($type->id, collect());
                @endphp
                <section class="card" wire:key="t-{{ $type->id }}">
                    <h2 class="h2 mb-2">{{ __($type->name) }} <span class="font-normal text-slate-500">({{ $ofType->count() }})</span></h2>
                    @if ($ofType->isEmpty())
                        <p class="text-sm text-slate-400">{{ __('None yet.') }}</p>
                    @else
                        <table class="tbl">
                            <thead><tr><th>{{ __('Group') }}</th><th>{{ __('Led by') }}</th><th>{{ __('People') }}</th></tr></thead>
                            <tbody>
                                @foreach ($ofType as $group)
                                    <tr wire:key="g-{{ $group->id }}">
                                        <td><a class="link" href="{{ route('groups.show', $group->id) }}">{{ $group->name }}</a>
                                            @if ($group->parent_name) <span class="text-slate-500">{{ __('under :name', ['name' => $group->parent_name]) }}</span> @endif
                                            @unless ($group->is_active) <span class="badge">{{ __('Closed') }}</span> @endunless</td>
                                        <td>{{ $group->leaders }}</td>
                                        <td>{{ $group->members }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </section>
            @endforeach
        </div>

        @if ($canManage)
            <div class="space-y-4">
                <section class="card">
                    <h2 class="h2 mb-3">{{ __('Add a group') }}</h2>
                    <form wire:submit="create" class="space-y-3">
                        <x-input label="Kind of group" name="typeId" :options="$types->pluck('name', 'id')->all()" empty="Choose" />
                        <x-input label="Name" name="name" placeholder="{{ __('Dorcas') }}" />
                        <x-input label="Part of (optional)" name="parentId" :options="$groups->flatten(1)->pluck('name', 'id')->all()" empty="No larger group" />
                        <button type="submit" class="btn">{{ __('Add') }}</button>
                    </form>
                </section>

                <section class="card">
                    <h2 class="h2 mb-3">{{ __('Kinds of group') }}</h2>
                    <form wire:submit="addType" class="flex items-end gap-2">
                        <x-input label="Another kind" name="newType" class="flex-1" />
                        <button type="submit" class="btn-light">{{ __('Add') }}</button>
                    </form>
                </section>

                <section class="card">
                    <h2 class="h2 mb-2">{{ __('Roles people hold in groups') }}</h2>
                    <p class="mb-3 text-sm">
                        @foreach ($roles as $role)
                            <span class="{{ $role->is_leader ? 'badge-green' : 'badge' }}">{{ $role->name }}</span>
                        @endforeach
                    </p>
                    <form wire:submit="addRole" class="space-y-2">
                        <x-input label="Another role" name="newRole" />
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="newRoleLeads"> {{ __('Leads the group') }}</label>
                        <button type="submit" class="btn-light">{{ __('Add') }}</button>
                    </form>
                </section>
            </div>
        @endif
    </div>
</div>
