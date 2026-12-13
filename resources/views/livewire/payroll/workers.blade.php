@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-sm"><a class="link" href="{{ route('payroll.index') }}">{{ __('Payroll') }}</a></p>
            <h1 class="h1">{{ __('Workers and pay items') }}</h1>
            <p class="hint">{{ __('The people the church pays itself, with a month\'s pay or allowance and the items each gets every month. A pay run starts from what is written here.') }}</p>
        </div>
        @if ($canManage) <button type="button" class="btn" wire:click="openWorker('new')" data-test="add-worker">{{ __('Add a worker') }}</button> @endif
    </div>

    <x-notice :notice="$notice" />

    @if ($worker !== null)
        <form wire:submit="saveWorker" class="card mb-4 space-y-4" data-test="worker-form">
            <h2 class="h2">{{ $worker === 'new' ? __('Add a worker') : __('Change :name', ['name' => $name]) }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                @if ($canPickPeople)
                    <div>@include('livewire.partials.person-picker', ['pickerLabel' => __('Person on record (optional)')])</div>
                @endif
                <x-input label="Name" name="name" hint="As it is written on the pay sheet" />
                <x-input label="Job" name="jobTitle" placeholder="Guard" />
                <x-input label="Kind of worker" name="kind" :options="Labels::WORKER_KIND" />
                <x-input label="{{ __('Pay for a month (:currency)', ['currency' => $currency]) }}" name="basicPay" inputmode="decimal" hint="The basic pay, or the allowance of a helper" />
                <x-input label="Fund that pays" name="fundId" :options="$funds" empty="Choose" />
                <x-input label="Department (optional)" name="groupId" :options="$groups" empty="None" />
                <x-input label="First day of work" name="startDate" type="date" />
                <x-input label="Last day of work (optional)" name="endDate" type="date" />
                <x-input label="Paid by" name="payMethod" :options="Labels::WORKER_PAY_METHOD" empty="Not said" />
                <x-input label="Bank (optional)" name="bankName" />
                <x-input label="Bank account or mobile money number (optional)" name="payAccount" />
                <x-input label="TIN (optional)" name="taxNumber" />
                <x-input label="Pension fund number (optional)" name="pensionNumber" />
                <x-input label="Note (optional)" name="notes" />
            </div>

            <div>
                <h3 class="label">{{ __('What the worker gets every month') }}</h3>
                <p class="hint">{{ __('Tick an item and, when this worker\'s amount or percentage is not the usual one, write it. An amount that changes every month, such as PAYE, can be left empty and typed in the pay run.') }}</p>
                <table class="tbl mt-2">
                    <tbody>
                        @foreach ($items->where('is_active', true) as $row)
                            <tr wire:key="g-{{ $row->id }}">
                                <td class="w-8"><input type="checkbox" wire:model="gets.{{ $row->id }}.on" aria-label="{{ __($row->name) }}"></td>
                                <td>{{ __($row->name) }} <span class="badge">{{ Labels::of('PAY_ITEM_KIND', $row->kind) }}</span></td>
                                <td class="text-slate-500">{{ $row->calc === 'fixed' ? ($row->rate === null ? __('amount typed') : Labels::money($row->rate)) : rtrim(rtrim(number_format((float) $row->rate, 2), '0'), '.').'% '.($row->calc === 'percent_basic' ? __('of the basic pay') : __('of the gross pay')) }}</td>
                                <td class="w-48"><input type="text" inputmode="decimal" class="field-sm text-right" wire:model="gets.{{ $row->id }}.value"
                                           placeholder="{{ $row->calc === 'fixed' ? __('Amount') : __('Percentage') }}" aria-label="{{ __('This worker\'s own amount or percentage') }}">
                                    @error("gets.{$row->id}.value") <p class="error" role="alert">{{ $message }}</p> @enderror</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="active"> {{ __('At work (in the pay runs)') }}</label>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn">{{ __('Save') }}</button>
                <button type="button" class="btn-light" wire:click="openWorker('{{ $worker }}')">{{ __('Close') }}</button>
                @if ($worker !== 'new')
                    <button type="button" class="btn-danger ml-auto" wire:click="removeWorker('{{ $worker }}')" wire:confirm="{{ __('Remove this worker? Only a worker who has never been in a pay run can be removed.') }}">{{ __('Remove') }}</button>
                @endif
            </div>
        </form>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="h2">{{ __('Workers') }}</h2>
            @if ($left > 0) <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="showLeft"> {{ __('Show those no longer at work (:count)', ['count' => $left]) }}</label> @endif
        </div>
        <table class="tbl mt-2">
            <thead>
                <tr><th>{{ __('Worker') }}</th><th>{{ __('Fund') }}</th><th class="text-right">{{ __('Basic pay') }} ({{ $currency }})</th><th class="text-right">{{ __('Allowances') }}</th>
                    <th class="text-right">{{ __('Deductions') }}</th><th class="text-right">{{ __('Net pay') }}</th><th class="text-right">{{ __('Paid by the church on top') }}</th><th>{{ __('Last paid') }}</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($workers as $w)
                    <tr wire:key="w-{{ $w->id }}" @class(['text-slate-400' => ! $w->is_active]) data-test="worker">
                        <td><span class="font-medium">{{ $w->name }}</span> @if ($w->member_number) <span class="text-slate-500">{{ $w->member_number }}</span> @endif
                            @if ($w->kind === 'allowance') <span class="badge">{{ Labels::of('WORKER_KIND', 'allowance') }}</span> @endif
                            @unless ($w->is_active) <span class="badge">{{ __('No longer at work') }}</span> @endunless
                            <div class="text-xs text-slate-500">{{ implode(' · ', array_filter([$w->job_title, $w->group_name])) }}</div></td>
                        <td>{{ Labels::local($w->fund_name, $w->fund_name_local) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($w->pay['basic']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($w->pay['allowances']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($w->pay['deductions']) }}</td>
                        <td class="text-right font-medium tabular-nums">{{ Labels::money($w->pay['net']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($w->pay['employer']) }}</td>
                        <td class="whitespace-nowrap">{{ $w->last_paid_month ? Labels::day($w->last_paid_month, 'F Y') : '' }}</td>
                        <td class="text-right">@if ($canManage) <button type="button" class="link" wire:click="openWorker('{{ $w->id }}')">{{ __('Change') }}</button> @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-slate-600">{{ __('No worker has been entered yet.') }}</td></tr>
                @endforelse
            </tbody>
            @if ($workers->where('is_active', true)->count() > 1)
                @php
                    $at = $workers->where('is_active', true);
                @endphp
                <tfoot>
                    <tr class="font-semibold"><td colspan="2">{{ __('A month, for those at work') }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($at->sum(fn ($w) => $w->pay['basic'])) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($at->sum(fn ($w) => $w->pay['allowances'])) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($at->sum(fn ($w) => $w->pay['deductions'])) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($at->sum(fn ($w) => $w->pay['net'])) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($at->sum(fn ($w) => $w->pay['employer'])) }}</td><td colspan="2"></td></tr>
                </tfoot>
            @endif
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="h2">{{ __('Pay items') }}</h2>
            @if ($canManage) <button type="button" class="btn-light" wire:click="openItem('new')" data-test="add-item">{{ __('Add a pay item') }}</button> @endif
        </div>
        <p class="hint">{{ __('An allowance is added to the pay. A deduction is taken from it and paid to someone (a tax office, a pension fund), or kept by the church (an advance repaid). What the church pays on top, such as its own share to a pension fund, is not taken from the worker. Ghala does not work out income tax from the tax bands: PAYE is typed.') }}</p>

        @if ($item !== null)
            <form wire:submit="saveItem" class="mt-3 rounded-md bg-slate-50 p-3" data-test="item-form">
                <div class="grid gap-3 md:grid-cols-3">
                    <x-input label="Name" name="itemName" />
                    <x-input label="Kind" name="itemKind" :options="Labels::PAY_ITEM_KIND" live />
                    <x-input label="Worked out as" name="itemCalc" :options="$itemKind === 'allowance' ? array_slice(Labels::PAY_ITEM_CALC, 0, 2, true) : Labels::PAY_ITEM_CALC" live />
                    <x-input label="{{ $itemCalc === 'fixed' ? __('Usual amount (optional)') : __('Usual percentage') }}" name="itemRate" inputmode="decimal" />
                    @if ($itemKind !== 'allowance' && ! $itemKept)
                        <x-input label="Paid to" name="itemPayee" :options="$payees" empty="Choose" hint="A payee, added under Payees and expense categories" />
                    @endif
                </div>
                @if ($itemKind === 'deduction')
                    <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="itemKept"> {{ __('The church keeps it (an advance repaid, a loan from the church)') }}</label>
                @endif
                <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" wire:model="itemActive"> {{ __('In use') }}</label>
                <div class="mt-3 flex gap-3">
                    <button type="submit" class="btn">{{ __('Save') }}</button>
                    <button type="button" class="btn-light" wire:click="openItem('{{ $item }}')">{{ __('Not now') }}</button>
                </div>
            </form>
        @endif

        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Worked out as') }}</th><th>{{ __('Paid to') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($items as $row)
                    <tr wire:key="i-{{ $row->id }}" @class(['text-slate-400' => ! $row->is_active])>
                        <td>{{ __($row->name) }} @unless ($row->is_active) <span class="badge">{{ __('No longer in use') }}</span> @endunless</td>
                        <td>{{ Labels::of('PAY_ITEM_KIND', $row->kind) }}</td>
                        <td>{{ $row->calc === 'fixed' ? ($row->rate === null ? __('An amount typed for each worker') : Labels::money($row->rate)) : rtrim(rtrim(number_format((float) $row->rate, 2), '0'), '.').'% '.($row->calc === 'percent_basic' ? __('of the basic pay') : __('of the gross pay')) }}</td>
                        <td>@if ($row->kind === 'allowance') {{ __('The worker') }}
                            @elseif ($row->kept_by_church) {{ __('Kept by the church') }}
                            @elseif ($row->payee_name) {{ $row->payee_name }}
                            @else <span class="badge-amber">{{ __('Nobody chosen yet') }}</span> @endif</td>
                        <td class="text-right">@if ($canManage) <button type="button" class="link" wire:click="openItem('{{ $row->id }}')">{{ __('Change') }}</button> @endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($canSeePayees) <p class="hint mt-2"><a class="link" href="{{ route('payees') }}">{{ __('Payees and expense categories') }}</a></p> @endif
    </div>
</div>
