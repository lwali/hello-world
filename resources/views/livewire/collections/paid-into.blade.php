@use('App\Support\Labels')
{{-- How it was paid and into what. Shared by the Issue a receipt and Quick receipt screens. --}}
{{-- set once and kept from one giver to the next --}}
<div class="grid gap-3 md:grid-cols-4" title="{{ __('These stay as they are from one giver to the next.') }}">
    <x-input label="Paid by" name="method" :options="Labels::PAYMENT_METHOD" live tabindex="-1" />
    <div>
        <label for="f-accountId" class="label">{{ __('Received into') }}</label>
        <select id="f-accountId" class="field-sm" wire:model="accountId" tabindex="-1" @disabled(count($accounts) <= 1)>
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}">{{ $account->name }}</option>
            @endforeach
        </select>
        @if (! $accounts)
            <p class="error" role="alert" data-test="no-account">
                {{ $method === 'cash' ? __('You have no cash drawer in your name. Ask the Administrator to name you for a drawer under Money accounts.') : __('The church has no bank or mobile money account yet. The Administrator adds them under Money accounts.') }}
            </p>
        @endif
        @error('accountId') <p class="error" role="alert">{{ $message }}</p> @enderror
    </div>
    <x-input label="Collection batch" name="batchId" :options="collect($batches)->mapWithKeys(fn ($b) => [$b->id => $b->label.' ('.$b->drawer.')'])->all()" empty="No batch" live tabindex="-1" />
    <x-input label="Date received" name="receiptDate" type="date" max="{{ $today }}" live tabindex="-1" />
</div>
