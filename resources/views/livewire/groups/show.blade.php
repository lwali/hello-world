@use('App\Support\Labels')
<div>
    <p class="text-sm"><a class="link" href="{{ route('groups.index') }}">{{ __('Groups') }}</a></p>
    <h1 class="h1 mb-4">{{ $name }} <span class="font-normal text-slate-500">· {{ $types[$typeId] ?? '' }}</span></h1>
    <x-notice :notice="$notice" />

    <div class="grid gap-4 lg:grid-cols-3">
        <section class="card lg:col-span-2">
            <h2 class="h2 mb-3">{{ __('People in this group (:count)', ['count' => $members->unique('person_id')->count()]) }}</h2>
            <table class="tbl">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Role') }}</th><th>{{ __('Term') }}</th><th>{{ __('Mobile phone') }}</th>@if ($canManage)<th></th>@endif</tr></thead>
                <tbody>
                    @forelse ($members as $member)
                        <tr wire:key="gm-{{ $member->id }}">
                            <td><a class="link" href="{{ route('people.show', $member->person_id) }}">{{ $member->name }}</a></td>
                            <td><span class="{{ $member->is_leader ? 'badge-green' : 'badge' }}">{{ $member->role_name }}</span></td>
                            <td>{{ $member->term_label }}</td>
                            <td>{{ $member->phone_mobile }}</td>
                            @if ($canManage)
                                <td><button type="button" class="text-xs text-red-700 underline" wire:click="takeOut('{{ $member->id }}')" wire:confirm="{{ __('Take :name out of this group?', ['name' => $member->name]) }}">{{ __('take out') }}</button></td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-slate-600">{{ __('Nobody is in this group yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>

            @if ($canManage)
                <form wire:submit="add" class="mt-4 grid gap-3 rounded-md border border-slate-200 bg-slate-50 p-3 md:grid-cols-4">
                    <div class="md:col-span-2">
                        @include('livewire.partials.person-picker', ['pickerLabel' => __('Add a person')])
                        @error('find') <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <x-input label="Role" name="roleId" :options="$roles" />
                    <x-input label="Term (optional)" name="termLabel" placeholder="2027" />
                    <div><button type="submit" class="btn">{{ __('Add') }}</button></div>
                </form>
            @endif
        </section>

        <section class="card">
            <h2 class="h2 mb-3">{{ __('Details') }}</h2>
            <form wire:submit="save" class="space-y-3">
                <fieldset class="space-y-3" @disabled(! $canManage)>
                    <x-input label="Name" name="name" />
                    <x-input label="Kind of group" name="typeId" :options="$types" />
                    <x-input label="What it is for" name="description" type="textarea" />
                    <x-input label="Meets on" name="meetingDay" :options="Labels::WEEKDAY" empty="Not set" />
                    <x-input label="Meets at" name="meetingPlace" />
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="is_active"> {{ __('In use') }}</label>
                </fieldset>
                @if ($canManage) <button type="submit" class="btn">{{ __('Save') }}</button> @endif
            </form>
        </section>
    </div>
</div>
