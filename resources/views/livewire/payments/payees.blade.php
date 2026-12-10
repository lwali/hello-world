@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Payees and expense categories') }}</h1>
        <p class="hint">{{ __('Who the church pays, and the kinds of expense a request is made of. A payee or category that was used is not deleted; mark it as no longer in use.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card mb-4 overflow-x-auto">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="h2">{{ __('Payees') }}</h2>
            @if ($canPayees) <button type="button" class="btn" wire:click="openPayee('new')">{{ __('Add a payee') }}</button> @endif
        </div>

        @if ($payee !== null)
            <form wire:submit="savePayee" class="mt-3 rounded-md bg-slate-50 p-3">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <x-input label="Name" name="name" class="sm:col-span-2" />
                    <x-input label="Kind" name="kind" :options="Labels::PAYEE_KIND" />
                    <x-input label="Phone" name="phone" />
                    <x-input label="Bank" name="bank_name" />
                    <x-input label="Bank account number" name="bank_account" />
                    <x-input label="Mobile money number" name="mobile_money_number" />
                    <x-input label="Tax number (TIN)" name="tax_number" />
                </div>
                <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" wire:model="is_active"> {{ __('In use') }}</label>
                <div class="mt-3 flex gap-3">
                    <button type="submit" class="btn">{{ __('Save') }}</button>
                    <button type="button" class="btn-light" wire:click="openPayee('{{ $payee }}')">{{ __('Not now') }}</button>
                </div>
            </form>
        @endif

        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Phone') }}</th><th>{{ __('Paid through') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($payees as $row)
                    <tr wire:key="y-{{ $row->id }}" @class(['text-slate-400' => ! $row->is_active])>
                        <td>{{ $row->name }} @if (! $row->is_active) <span class="badge">{{ __('No longer in use') }}</span> @endif</td>
                        <td>{{ Labels::of('PAYEE_KIND', $row->kind) }}</td>
                        <td>{{ $row->phone }}</td>
                        <td>{{ implode(', ', array_filter([trim($row->bank_name.' '.$row->bank_account), $row->mobile_money_number])) }}</td>
                        <td class="text-right">@if ($canPayees) <button type="button" class="link" wire:click="openPayee('{{ $row->id }}')">{{ __('Change') }}</button> @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No payee yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="h2">{{ __('Expense categories') }}</h2>
            @if ($canCategories) <button type="button" class="btn" wire:click="openCategory('new')">{{ __('Add a category') }}</button> @endif
        </div>
        <p class="hint">{{ __('Each kind of expense is posted to one expense account of the ledger. The Treasurer or the Administrator changes them.') }}</p>

        @if ($category !== null)
            <form wire:submit="saveCategory" class="mt-3 rounded-md bg-slate-50 p-3">
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-input label="Name" name="categoryName" />
                    <x-input label="Ledger account" name="accountId" :options="$expenseAccounts" empty="Choose" />
                </div>
                <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" wire:model="categoryActive"> {{ __('In use') }}</label>
                <div class="mt-3 flex gap-3">
                    <button type="submit" class="btn">{{ __('Save') }}</button>
                    <button type="button" class="btn-light" wire:click="openCategory('{{ $category }}')">{{ __('Not now') }}</button>
                </div>
            </form>
        @endif

        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Ledger account') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($categories as $row)
                    <tr wire:key="c-{{ $row->id }}" @class(['text-slate-400' => ! $row->is_active])>
                        <td>{{ __($row->name) }} @if (! $row->is_active) <span class="badge">{{ __('No longer in use') }}</span> @endif</td>
                        <td>{{ $row->account_code }} {{ __($row->account_name) }}</td>
                        <td class="text-right">@if ($canCategories) <button type="button" class="link" wire:click="openCategory('{{ $row->id }}')">{{ __('Change') }}</button> @endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
