@use('App\Support\Labels')
{{-- How it was paid and into what. Shared by the Issue a receipt and Quick receipt screens. --}}
{{-- set once and kept from one giver to the next --}}
<div class="grid gap-3 md:grid-cols-4" title="{{ __('These stay as they are from one giver to the next.') }}">
    <x-input label="Paid by" name="method" :options="Labels::RECEIPT_METHOD" live tabindex="-1" />
    <div>
        <label for="f-accountId" class="label">{{ __('Received into') }}</label>
        <select id="f-accountId" class="field-sm" wire:model.live="accountId" tabindex="-1" @disabled(count($accounts) <= 1)>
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
    {{-- the batch follows from the reporting Sabbath and the drawer; one opened by hand can still be chosen --}}
    @if ($batches)
        <x-input label="Collection batch" name="batchId" :options="collect($batches)->mapWithKeys(fn ($b) => [$b->id => $b->label.' ('.$b->drawer.')'])->all()"
                 empty="{{ $automaticBatch ?? __('No batch') }}" live tabindex="-1" />
    @else
        <div title="{{ __('Chosen from the Sabbath the receipt is reported on and the cash drawer.') }}">
            <span class="label">{{ __('Collection batch') }}</span>
            <p class="truncate rounded border border-slate-200 bg-slate-50 px-2 py-1.5 text-sm text-slate-700" data-test="automatic-batch">{{ $automaticBatch ?? __('No batch') }}</p>
        </div>
    @endif
    {{-- not on or before a closed Sabbath, nor on an earlier day this teller has closed (part 57) --}}
    <x-input label="Date received" name="receiptDate" type="date" min="{{ $earliestDate }}" max="{{ $today }}" live tabindex="-1" />
</div>
