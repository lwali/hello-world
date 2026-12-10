@use('App\Support\Labels')
<div>
    <h1 class="h1 mb-4">{{ $personId ? __('Change a person') : __('Add a person') }}</h1>
    <x-notice :notice="$notice" />

    <form wire:submit="save" class="card space-y-6">
        <div class="grid gap-4 md:grid-cols-3">
            <x-input label="First name" name="f.first_name" required />
            <x-input label="Middle name" name="f.middle_name" />
            <x-input label="Last name" name="f.last_name" required />
            <x-input label="Title" name="f.title" hint="Mr, Mrs, Dr, Pastor, Elder" />
            <x-input label="Preferred name" name="f.preferred_name" />
            <x-input label="Maiden name" name="f.maiden_name" />
            <x-input label="Member number" name="f.member_number" hint="The church's roll or envelope number, if it uses one" />
            <x-input label="Gender" name="f.gender" :options="Labels::GENDER" empty="Not recorded" />
            <x-input label="Date of birth" name="f.date_of_birth" type="date" />
            <x-input label="Marital status" name="f.marital_status" :options="Labels::MARITAL_STATUS" empty="Not recorded" />
            @if ($personId === null)
                <x-input label="Standing in this church" name="membership_status" :options="Labels::MEMBERSHIP_STATUS"
                         hint="Later changes are recorded as membership events (baptism, transfer and so on)." />
            @else
                <div>
                    <span class="label">{{ __('Standing in this church') }}</span>
                    <p class="text-sm">{{ Labels::of('MEMBERSHIP_STATUS_SHORT', $membership_status) }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ __('Changed by recording a membership event on the person\'s page.') }}</p>
                </div>
            @endif
        </div>

        <div class="grid gap-4 md:grid-cols-3">
            <x-input label="Mobile phone" name="f.phone_mobile" type="tel" hint="Receipt messages go to this number" />
            <x-input label="Other phone" name="f.phone_alt" type="tel" />
            <x-input label="Email" name="f.email" type="email" />
            <x-input label="Address" name="f.address_line1" />
            <x-input label="Address, second line" name="f.address_line2" />
            <x-input label="City or town" name="f.city" />
            <x-input label="Region" name="f.region" />
            <x-input label="Occupation" name="f.occupation" />
            <label class="flex items-center gap-2 self-end pb-2 text-sm">
                <input type="checkbox" wire:model="wants_paper_receipt"> {{ __('Wants paper receipts') }}
            </label>
        </div>

        <x-input label="Notes" name="f.notes" type="textarea" />

        <div class="flex gap-2">
            <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Save') }}</button>
            <a href="{{ $personId ? route('people.show', $personId) : route('people.index') }}" class="btn-light">{{ __('Cancel') }}</a>
        </div>
    </form>
</div>
