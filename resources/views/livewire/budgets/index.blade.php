@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Budgets') }}</h1>
        <p class="hint">{{ __('A budget says what the church plans to earn and spend in a year, per account, fund and department. It is entered as a draft and approved by someone else.') }}
            {{ __('An approved budget is not changed: a change is a new version, which takes its place when it is approved.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card mb-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm">{{ __('Tithe and conference offerings are not in the budget. The goals the conference gives for them are kept on their own page, with what has been collected.') }}</p>
        <a class="btn-light" href="{{ route('budgets.goals') }}" data-test="goals">{{ __('Conference goals') }}</a>
    </div>

    @forelse ($years as $year => $budgets)
        <div class="card mb-4 overflow-x-auto">
            <h2 class="h2">{{ $year }}</h2>
            <table class="tbl mt-2">
                <thead>
                    <tr><th>{{ __('Budget') }}</th><th>{{ __('Version') }}</th><th>{{ __('Status') }}</th>
                        <th class="text-right">{{ __('Income') }} ({{ $currency }})</th><th class="text-right">{{ __('Expenses') }}</th>
                        <th>{{ __('Entered by') }}</th><th>{{ __('Approved by') }}</th></tr>
                </thead>
                <tbody>
                    @foreach ($budgets as $budget)
                        <tr wire:key="b-{{ $budget->id }}" @class(['text-slate-500' => $budget->status === 'superseded'])>
                            <td><a class="link" href="{{ route('budgets.show', $budget->id) }}">{{ $budget->name }}</a></td>
                            <td>{{ $budget->version }}</td>
                            <td><span class="{{ ['draft' => 'badge-amber', 'approved' => 'badge-green'][$budget->status] ?? 'badge' }}" data-test="status-{{ $budget->version }}">{{ Labels::of('BUDGET_STATUS', $budget->status) }}</span></td>
                            <td class="text-right tabular-nums">{{ Labels::money($budget->income) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($budget->expenses) }}</td>
                            <td>{{ $budget->created_by_name }}</td>
                            <td>{{ $budget->approved_by_name }} @if ($budget->approved_at) <span class="text-xs text-slate-500">{{ Labels::day(substr($budget->approved_at, 0, 10)) }}</span> @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @empty
        <div class="card mb-4"><p class="text-slate-600">{{ __('No budget has been entered yet.') }}</p></div>
    @endforelse

    @if ($canManage)
        <form wire:submit="create" class="card space-y-3">
            <h2 class="h2">{{ __('Enter a budget') }}</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                <x-input label="Fiscal year" name="fiscalYearId" :options="$fiscalYears" empty="Choose" />
                <x-input label="Name" name="name" placeholder="Church budget" hint="A budget with the name of an earlier one of the same year is its next version" />
                @if ($sources !== [])
                    <x-input label="Start from (optional)" name="copyFrom" :options="$sources" empty="An empty budget" hint="The lines of another budget, to change" />
                @endif
            </div>
            <button type="submit" class="btn">{{ __('Start the draft') }}</button>
        </form>
    @endif
</div>
