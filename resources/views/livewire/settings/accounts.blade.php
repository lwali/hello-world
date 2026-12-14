@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Chart of accounts') }}</h1>
            <p class="hint">{{ __('The accounts the church\'s books are kept on. Funds, shares of giving, money accounts and expense categories each point at one of them.') }}</p>
            @unless ($canChange) <p class="hint">{{ __('You can look at this list. The church\'s Administrator changes it.') }}</p> @endunless
        </div>
        @if ($canChange) <button type="button" class="btn" wire:click="open('new')">{{ __('Add an account') }}</button> @endif
    </div>

    <x-notice :notice="$notice" />

    @if ($editing)
        <form wire:submit="save" class="card mb-4 space-y-4">
            <h2 class="h2">{{ $editing === 'new' ? __('Add an account') : __('Change :name', ['name' => $a['code'].' '.$a['name']]) }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                @if ($editing === 'new' || ! $a['used'])
                    <x-input label="Code" name="a.code" placeholder="4600" hint="The number the account is listed by. Accounts of one type start with the same digit." />
                @else
                    <div><span class="label">{{ __('Code') }}</span><p class="text-sm">{{ $a['code'] }}</p><p class="mt-1 text-xs text-slate-500">{{ __('Entries are recorded on this account, so it keeps its code.') }}</p></div>
                @endif
                <x-input label="Name" name="a.name" placeholder="Youth camp income" />
                <x-input label="Name in the church's language" name="a.name_local" />
                @if ($editing === 'new')
                    <x-input label="Type" name="a.account_type" :options="Labels::ACCOUNT_TYPE" live hint="The type cannot be changed later." />
                @else
                    <div><span class="label">{{ __('Type') }}</span><p class="text-sm">{{ Labels::of('ACCOUNT_TYPE', $a['account_type']) }}{{ $a['is_header'] ? ' · '.__('Heading') : '' }}</p></div>
                @endif
                <x-input label="Under the heading" name="a.parent_id" :options="$headings" empty="None" />
                <x-input label="Description" name="a.description" />
            </div>
            @if ($editing === 'new')
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="a.is_header"> {{ __('This is a heading: it groups accounts and nothing is recorded on it') }}</label>
            @endif
            @if ($editing !== 'new')
                @if ($a['system_tag'])
                    <p class="text-sm text-slate-600">{{ __('The system records on this account itself, so it stays in use. Its name can be changed.') }}</p>
                @else
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="a.is_active"> {{ __('In use') }}</label>
                @endif
            @endif
            <div class="flex gap-2">
                <button type="submit" class="btn">{{ __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="open('{{ $editing }}')">{{ __('Close') }}</button>
            </div>
        </form>
    @endif

    @foreach ($accounts as $type => $rows)
        <h2 class="h2 mb-2 mt-6">{{ Labels::of('ACCOUNT_TYPE', $type) }}</h2>
        <div class="card overflow-x-auto">
            <table class="tbl">
                <thead><tr><th class="w-24">{{ __('Code') }}</th><th>{{ __('Name') }}</th><th>{{ __('Under the heading') }}</th><th class="text-right">{{ __('Balance') }} ({{ $currency }})</th><th></th></tr></thead>
                <tbody>
                    @foreach ($rows as $account)
                        <tr wire:key="a-{{ $account->id }}" class="{{ $account->is_active ? '' : 'text-slate-400' }}">
                            <td class="tabular-nums">{{ $account->code }}</td>
                            <td class="{{ $account->is_header ? 'font-semibold' : '' }}">
                                {{ Labels::local($account->name, $account->name_local) }}
                                @if ($account->is_header) <span class="badge">{{ __('Heading') }}</span> @endif
                                @if ($account->system_tag) <span class="badge">{{ __('Used by the system') }}</span> @endif
                                @unless ($account->is_active) <span class="badge">{{ __('Not in use') }}</span> @endunless
                                @if ($account->description) <div class="text-xs text-slate-500">{{ $account->description }}</div> @endif
                            </td>
                            <td>{{ $account->heading }}</td>
                            <td class="text-right tabular-nums">{{ $account->is_header ? '' : Labels::money($account->balance) }}</td>
                            <td class="text-right">@if ($canChange) <button type="button" class="link" wire:click="open('{{ $account->id }}')">{{ __('Change') }}</button> @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach
</div>
