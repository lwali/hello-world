@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Fixed assets') }}</h1>
            <p class="hint">{{ __('What the church owns: what it cost, where it is and who looks after it. The register is a list kept beside the books. It posts nothing to the ledger, and no fund balance changes here.') }}</p>
        </div>
        @if ($canManage) <a class="btn" href="{{ route('assets.create') }}" data-test="add">{{ __('Add an asset') }}</a> @endif
    </div>

    <x-notice :notice="$notice" />

    <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="card">
            <p class="label">{{ __('Assets the church holds') }}</p>
            <p class="text-xl font-semibold tabular-nums" data-test="lines">{{ number_format($totals['lines']) }}</p>
            <p class="text-xs text-slate-500">{{ __(':count items in all', ['count' => number_format($totals['items'])]) }}</p>
        </div>
        <div class="card">
            <p class="label">{{ __('Cost') }} ({{ $currency }})</p>
            <p class="text-xl font-semibold tabular-nums" data-test="cost">{{ Labels::money($totals['cost']) }}</p>
            @if ($totals['no_cost'] > 0) <p class="text-xs text-slate-500">{{ __(':count with no cost recorded', ['count' => $totals['no_cost']]) }}</p> @endif
        </div>
        <div class="card">
            <p class="label">{{ __('Book value') }} ({{ $currency }})</p>
            <p class="text-xl font-semibold tabular-nums" data-test="book">{{ Labels::money($totals['book_value']) }}</p>
            <p class="text-xs text-slate-500">{{ __('Cost less wear over the useful life') }}</p>
        </div>
        <div class="card text-sm">
            <p class="label">{{ __('To look at') }}</p>
            <p>{{ __('Not checked in the last year') }}: <strong data-test="not-checked">{{ $totals['not_checked'] }}</strong></p>
            <p>{{ __('In repair') }}: <strong>{{ $totals['in_repair'] }}</strong></p>
            @if ($totals['warranty_ending'] > 0) <p>{{ __('Warranty ending within 60 days') }}: <strong>{{ $totals['warranty_ending'] }}</strong></p> @endif
            <p class="text-slate-500">{{ __('Lost') }}: {{ $totals['lost'] }} · {{ __('Disposed of') }}: {{ $totals['disposed'] }}</p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <x-input label="Find" name="search" type="search" placeholder="Name, tag, serial number or place" live />
            <x-input label="Category" name="categoryId" :options="$categories->pluck('name', 'id')->all()" empty="All categories" live />
            <x-input label="Show" name="show" :options="['held' => 'Held by the church', 'in_repair' => 'In repair', 'lost' => 'Lost', 'disposed' => 'Disposed of', 'all' => 'Everything']" live />
            @if ($groups !== [])
                <x-input label="Department" name="groupId" :options="$groups" empty="All departments" live />
            @endif
            <x-input label="As it stood on" name="asOf" type="date" live hint="Empty for today" />
        </div>
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <a class="btn" href="{{ route('assets.download', ['format' => 'xlsx', 'asOf' => $day]) }}" data-test="excel">{{ __('Download Excel') }}</a>
            <a class="btn-light" href="{{ route('assets.download', ['format' => 'pdf', 'asOf' => $day]) }}" data-test="pdf">{{ __('Download PDF') }}</a>
            <span class="text-xs text-slate-500">{{ __('The file holds the whole register as it stood on :day.', ['day' => Labels::day($day)]) }}</span>
        </div>
    </div>

    <div class="card mb-4 overflow-x-auto">
        @unless ($isToday)
            <p class="mb-2 text-sm text-amber-800">{{ __('The register as it stood on :day. Place, keeper and condition are as they are today.', ['day' => Labels::day($day)]) }}</p>
        @endunless
        <table class="tbl">
            <thead>
                <tr><th>{{ __('Tag') }}</th><th>{{ __('Asset') }}</th><th>{{ __('Category') }}</th><th>{{ __('Where and who') }}</th>
                    <th>{{ __('Acquired') }}</th><th class="text-right">{{ __('Cost') }}</th><th class="text-right">{{ __('Book value') }}</th>
                    <th>{{ __('Status') }}</th><th>{{ __('Last checked') }}</th></tr>
            </thead>
            <tbody>
                @forelse ($assets as $a)
                    <tr wire:key="a-{{ $a->id }}" @class(['text-slate-500' => in_array($a->status, ['lost', 'disposed'], true)])>
                        <td class="whitespace-nowrap">{{ $a->tag_number }}</td>
                        <td><a class="link" href="{{ route('assets.show', $a->id) }}">{{ $a->name }}</a>
                            @if ($a->quantity > 1) <span class="badge">× {{ number_format($a->quantity) }}</span> @endif
                            @if ($a->model || $a->serial_number) <div class="text-xs text-slate-500">{{ trim($a->model.' '.$a->serial_number) }}</div> @endif</td>
                        <td>{{ __((string) $a->category_name) }}</td>
                        <td>{{ $a->location }}
                            @if ($a->group_name || $a->custodian_name) <div class="text-xs text-slate-500">{{ implode(' · ', array_filter([$a->group_name, $a->custodian_name])) }}</div> @endif</td>
                        <td class="whitespace-nowrap">{{ Labels::day($a->acquired_date) }}</td>
                        <td class="text-right tabular-nums">{{ $a->cost === null ? '' : Labels::money($a->cost) }}</td>
                        <td class="text-right tabular-nums">{{ $a->book_value === null ? '' : Labels::money($a->book_value) }}</td>
                        <td><span class="{{ ['in_use' => 'badge-green', 'in_repair' => 'badge-amber', 'lost' => 'badge-red'][$a->status] ?? 'badge' }}">{{ Labels::of('ASSET_STATUS', $a->status) }}</span>
                            @if ($a->condition !== 'good' && in_array($a->status, ['in_use', 'in_repair'], true)) <span class="badge">{{ Labels::of('ASSET_CONDITION', $a->condition) }}</span> @endif</td>
                        <td class="whitespace-nowrap">{{ $a->last_checked_on ? Labels::day($a->last_checked_on) : __('Never checked') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-slate-600">{{ $totals['lines'] + $totals['lost'] + $totals['disposed'] === 0 ? __('No asset has been entered yet.') : __('No asset matches.') }}</td></tr>
                @endforelse
            </tbody>
            @if ($assets->count() > 1)
                <tfoot>
                    <tr class="font-semibold"><td colspan="5">{{ __(':count shown', ['count' => $assets->count()]) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($assets->sum('cost')) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($assets->sum('book_value')) }}</td><td colspan="2"></td></tr>
                </tfoot>
            @endif
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="h2">{{ __('Asset categories') }}</h2>
            <div class="flex gap-3">
                @if ($canManage && $categoriesOpen) <button type="button" class="btn" wire:click="openCategory('new')">{{ __('Add a category') }}</button> @endif
                <button type="button" class="btn-light" wire:click="toggleCategories" data-test="categories">{{ $categoriesOpen ? __('Hide') : __('Show') }}</button>
            </div>
        </div>
        <p class="hint">{{ __('A category carries the useful life its assets are written down over, unless an asset has its own. A category with no useful life, such as land, keeps its cost.') }}</p>

        @if ($categoriesOpen)
            @if ($category !== null)
                <form wire:submit="saveCategory" class="mt-3 rounded-md bg-slate-50 p-3">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-input label="Name" name="categoryName" />
                        <x-input label="Useful life in years" name="categoryYears" type="number" step="0.5" min="0.5" hint="Empty when the assets do not wear out, such as land" />
                    </div>
                    <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" wire:model="categoryActive"> {{ __('In use') }}</label>
                    <div class="mt-3 flex gap-3">
                        <button type="submit" class="btn">{{ __('Save') }}</button>
                        <button type="button" class="btn-light" wire:click="openCategory('{{ $category }}')">{{ __('Not now') }}</button>
                    </div>
                </form>
            @endif

            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Useful life') }}</th><th class="text-right">{{ __('Assets') }}</th>
                    <th class="text-right">{{ __('Cost') }} ({{ $currency }})</th><th class="text-right">{{ __('Book value') }}</th><th></th></tr></thead>
                <tbody>
                    @php
                        $byCategory = collect($totals['categories'])->keyBy('category_id');
                    @endphp
                    @foreach ($categories as $row)
                        <tr wire:key="c-{{ $row->id }}" @class(['text-slate-400' => ! $row->is_active])>
                            <td>{{ __($row->name) }} @if (! $row->is_active) <span class="badge">{{ __('No longer in use') }}</span> @endif</td>
                            <td>{{ \App\Livewire\Assets\Form::life($row->useful_life_months) }}</td>
                            <td class="text-right tabular-nums">{{ $byCategory[$row->id]['lines'] ?? 0 }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($byCategory[$row->id]['cost'] ?? 0) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($byCategory[$row->id]['book_value'] ?? 0) }}</td>
                            <td class="text-right">@if ($canManage) <button type="button" class="link" wire:click="openCategory('{{ $row->id }}')">{{ __('Change') }}</button> @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
