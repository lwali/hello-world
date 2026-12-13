@use('App\Support\Labels')
<div>
    <h1 class="h1 mb-4">{{ $assetId ? __('Change an asset') : __('Add an asset') }}</h1>
    <x-notice :notice="$notice" />

    <form wire:submit="save" class="card space-y-6">
        <div class="grid gap-4 md:grid-cols-3">
            <x-input label="Name" name="f.name" class="md:col-span-2" placeholder="Plastic chairs" />
            <x-input label="Tag number" name="f.tag_number" hint="Leave empty and the next number is given (FA-0001, FA-0002 and so on)" />
            <x-input label="Category" name="f.category_id" :options="$categories" empty="No category" />
            <x-input label="Quantity" name="quantity" type="number" min="1" step="1" hint="More than one when like items are kept as one line, such as 200 chairs" />
            <x-input label="Condition" name="condition" :options="Labels::ASSET_CONDITION" />
            <x-input label="Model" name="f.model" />
            <x-input label="Serial number" name="f.serial_number" />
        </div>

        <div>
            <h2 class="h2">{{ __('How it came') }}</h2>
            <div class="mt-2 grid gap-4 md:grid-cols-3">
                <x-input label="How it came" name="acquired_how" :options="Labels::ASSET_ACQUIRED" />
                <x-input label="Date acquired" name="f.acquired_date" type="date" />
                <x-input label="{{ __('Cost').' ('.$currency.')' }}" name="cost" type="number" min="0" step="0.01" hint="For the whole line. What a donated asset is worth, or empty when not known" />
                <x-input label="Supplier or giver" name="f.supplier" />
                <x-input label="Fund that paid" name="f.fund_id" :options="$funds" empty="Not recorded" />
                @if ($vouchers !== [])
                    <x-input label="Payment voucher that bought it" name="f.payment_id" :options="$vouchers" empty="Not recorded" />
                @endif
                <x-input label="Useful life in years" name="years" type="number" min="0.5" step="0.5" hint="Empty to use the category's useful life" />
                <x-input label="Warranty ends" name="f.warranty_expires" type="date" />
            </div>
        </div>

        <div>
            <h2 class="h2">{{ __('Where it is and who looks after it') }}</h2>
            <div class="mt-2 grid gap-4 md:grid-cols-3">
                <x-input label="Place" name="f.location" placeholder="Main hall" hint="Building or room" />
                <x-input label="Department using it" name="f.group_id" :options="$groups" empty="The whole church" />
                @if ($canPickPerson)
                    @include('livewire.partials.person-picker', ['pickerLabel' => __('Person who looks after it')])
                @endif
            </div>
        </div>

        <x-input label="Description" name="f.description" type="textarea" />

        <div class="flex gap-2">
            <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Save') }}</button>
            <a href="{{ $assetId ? route('assets.show', $assetId) : route('assets.index') }}" class="btn-light">{{ __('Cancel') }}</a>
        </div>
    </form>
</div>
