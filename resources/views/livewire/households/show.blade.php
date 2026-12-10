@use('App\Support\Labels')
<div>
    <p class="text-sm"><a class="link" href="{{ route('households.index') }}">{{ __('Households') }}</a></p>
    <h1 class="h1 mb-4">{{ $f['name'] }}</h1>
    <x-notice :notice="$notice" />

    <div class="grid gap-4 lg:grid-cols-3">
        <section class="card lg:col-span-2">
            <h2 class="h2 mb-3">{{ __('People in this household') }}</h2>
            <table class="tbl">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Place') }}</th><th>{{ __('Born') }}</th><th>{{ __('Mobile phone') }}</th>@if ($canManage)<th></th>@endif</tr></thead>
                <tbody>
                    @forelse ($members as $member)
                        <tr wire:key="m-{{ $member->id }}">
                            <td><a class="link" href="{{ route('people.show', $member->id) }}">{{ $member->name }}</a></td>
                            <td>
                                @if ($canManage)
                                    <select class="field-sm" aria-label="{{ __('Place of :name in the household', ['name' => $member->name]) }}" wire:change="setRole('{{ $member->id }}', $event.target.value)">
                                        @foreach (Labels::HOUSEHOLD_ROLE as $value => $text)
                                            <option value="{{ $value }}" @selected($member->role === $value)>{{ __($text) }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    {{ Labels::of('HOUSEHOLD_ROLE', $member->role) }}
                                @endif
                            </td>
                            <td>{{ $member->date_of_birth ? substr($member->date_of_birth, 0, 4) : '' }}</td>
                            <td>{{ $member->phone_mobile }}</td>
                            @if ($canManage)
                                <td><button type="button" class="text-xs text-red-700 underline" wire:click="takeOut('{{ $member->id }}')" wire:confirm="{{ __('Take :name out of this household?', ['name' => $member->name]) }}">{{ __('take out') }}</button></td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-slate-600">{{ __('Nobody is in this household yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>

            @if ($canManage)
                <form wire:submit="add" class="mt-4 grid gap-3 rounded-md border border-slate-200 bg-slate-50 p-3 md:grid-cols-3">
                    <div class="md:col-span-2">
                        @include('livewire.partials.person-picker', ['pickerLabel' => __('Add a person')])
                        @error('find') <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <x-input label="Place in the household" name="role" :options="Labels::HOUSEHOLD_ROLE" />
                    <div><button type="submit" class="btn">{{ __('Add') }}</button></div>
                </form>
            @endif
        </section>

        <section class="card">
            <h2 class="h2 mb-3">{{ __('Details') }}</h2>
            <form wire:submit="save" class="space-y-3">
                <fieldset class="space-y-3" @disabled(! $canManage)>
                    <x-input label="Name" name="f.name" />
                    <x-input label="Address" name="f.address_line1" />
                    <x-input label="City or town" name="f.city" />
                    <x-input label="Region" name="f.region" />
                    <x-input label="Phone" name="f.phone" type="tel" />
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="is_active"> {{ __('In use') }}</label>
                </fieldset>
                @if ($canManage) <button type="submit" class="btn">{{ __('Save') }}</button> @endif
            </form>
        </section>
    </div>
</div>
