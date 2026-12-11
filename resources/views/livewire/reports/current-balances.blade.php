@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Current balances') }}</h1>
        <p class="hint print:hidden">{{ __('What each fund holds and where the money is. Both sides are the same money: the funds say what it is for, the accounts say where it sits.') }}</p>
        <p class="hidden text-sm print:block">{{ $churchName }}</p>
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3 print:hidden">
        <x-input label="At the end of" name="date" type="date" live />
        @include('livewire.reports.partials.downloads', ['key' => 'balances', 'query' => ['to' => $date]])
        <button type="button" class="btn-light" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    <p class="mb-2 text-sm font-medium">{{ $isToday ? __('Now, :date', ['date' => Labels::date($date)]) : __('At the end of :date', ['date' => Labels::date($date)]) }}</p>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('What each fund holds') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Fund') }}</th><th>{{ __('Department') }}</th><th class="text-right">{{ __('Balance') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    <tr class="bg-slate-50"><td colspan="3" class="font-semibold">{{ __('A. Held for the conference') }}</td></tr>
                    @foreach ($conference as $fund)
                        <tr><td>{{ Labels::local($fund['name'], $fund['name_local']) }}</td><td></td>
                            <td class="text-right tabular-nums" data-test="fund-{{ $fund['code'] }}">{{ Labels::money($fund['balance']) }}</td></tr>
                    @endforeach
                    <tr class="font-medium"><td colspan="2">{{ __('Total :letter', ['letter' => 'A']) }}</td><td class="text-right tabular-nums">{{ Labels::money($conference->sum('balance')) }}</td></tr>
                    <tr class="bg-slate-50"><td colspan="3" class="font-semibold">{{ __('B. The church\'s own funds') }}</td></tr>
                    @foreach ($church as $fund)
                        <tr><td>{{ Labels::local($fund['name'], $fund['name_local']) }}</td><td>{{ $fund['department'] }}</td>
                            <td @class(['text-right tabular-nums', 'text-red-700' => $fund['balance'] < 0]) data-test="fund-{{ $fund['code'] }}">{{ Labels::money($fund['balance']) }}</td></tr>
                    @endforeach
                    <tr class="font-medium"><td colspan="2">{{ __('Total :letter', ['letter' => 'B']) }}</td><td class="text-right tabular-nums">{{ Labels::money($church->sum('balance')) }}</td></tr>
                </tbody>
                <tfoot><tr><td colspan="2" class="font-semibold">{{ __('All funds') }}</td><td class="text-right font-semibold tabular-nums" data-test="funds-total">{{ Labels::money($fundsTotal) }}</td></tr></tfoot>
            </table>
        </div>

        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('Where the money is') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Money account') }}</th><th>{{ __('Kind') }}</th><th class="text-right">{{ __('Balance') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($accounts as $account)
                        <tr><td>{{ $account['name'] }}</td><td>{{ Labels::of('MONEY_ACCOUNT_KIND', $account['kind']) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($account['balance']) }}</td></tr>
                    @endforeach
                    @if ($otherAssets != 0)
                        <tr><td colspan="2">{{ __('Held outside the money accounts (advances and other assets)') }}</td><td class="text-right tabular-nums">{{ Labels::money($otherAssets) }}</td></tr>
                    @endif
                </tbody>
                <tfoot><tr><td colspan="2" class="font-semibold">{{ __('All accounts') }}</td><td class="text-right font-semibold tabular-nums" data-test="accounts-total">{{ Labels::money($accountsTotal + $otherAssets) }}</td></tr></tfoot>
            </table>
            @if (abs($fundsTotal - $accountsTotal - $otherAssets) >= 0.005)
                <p class="error mt-2" role="alert">{{ __('The funds and the accounts differ by :amount. Tell the platform\'s support.', ['amount' => Labels::money($fundsTotal - $accountsTotal - $otherAssets)]) }}</p>
            @endif
        </div>
    </div>
</div>
