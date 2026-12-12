@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Treasurer report') }}</h1>
        <p class="hint print:hidden">{{ __('By Sabbath: money received from Sunday to Friday is reported on the coming Sabbath, and a void on the Sabbath it is approved.') }}
            {{ __('A month\'s report covers the Sabbaths that fall in it.') }}</p>
        <p class="hidden text-sm print:block">{{ $churchName }}</p>
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3 print:hidden">
        <x-input label="Month" name="month" :options="$months" empty="Choose" live />
        <x-input label="From date" name="from" type="date" live />
        <x-input label="To date" name="to" type="date" live />
        @include('livewire.reports.partials.downloads', ['key' => 'treasurer', 'query' => ['from' => $from, 'to' => $to]])
        <button type="button" class="btn-light" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    <div class="card overflow-x-auto">
        <h2 class="h2">{{ __(':from to :to', ['from' => Labels::date($from), 'to' => Labels::date($to)]) }}</h2>
        @if ($sabbaths === [])
            <p class="hint mt-1">{{ __('No Sabbath falls in this period.') }}</p>
        @endif
        <table class="tbl mt-2">
            <thead>
                <tr><th>{{ __('Fund') }}</th>
                    <th class="text-right">{{ __('Held at the start') }} ({{ $currency }})</th>
                    @foreach ($sabbaths as $sabbath)
                        <th class="whitespace-nowrap text-right">{{ Labels::day($sabbath, 'j M') }}
                            @if ($closedThrough === null || $sabbath > $closedThrough) <div class="text-xs font-normal text-amber-800">{{ __('Open') }}</div> @endif</th>
                    @endforeach
                    <th class="text-right">{{ __('Collected') }}</th>
                    <th class="text-right">{{ __('Paid out or remitted') }}</th>
                    <th class="text-right">{{ __('Other') }}</th>
                    <th class="text-right">{{ __('Held at the end') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($sections as $section)
                    <tr class="bg-slate-50"><td colspan="{{ count($sabbaths) + 6 }}" class="font-semibold">{{ $section['title'] }}</td></tr>
                    @forelse ($section['funds'] as $fund)
                        <tr wire:key="f-{{ $fund['fund_id'] }}">
                            <td>{{ Labels::local($fund['name'], $fund['name_local']) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($fund['held_at_start']) }}</td>
                            @foreach ($sabbaths as $sabbath)
                                <td class="text-right tabular-nums">{{ isset($fund['by_sabbath'][$sabbath]) ? Labels::money($fund['by_sabbath'][$sabbath]) : '' }}</td>
                            @endforeach
                            <td class="text-right tabular-nums" data-test="collected-{{ $fund['code'] }}">{{ Labels::money($fund['collected']) }}</td>
                            <td class="text-right tabular-nums" data-test="paid-{{ $fund['code'] }}">{{ $fund['paid_out'] != 0 ? Labels::money($fund['paid_out']) : '' }}</td>
                            <td class="text-right tabular-nums">{{ $fund['other'] != 0 ? Labels::money($fund['other']) : '' }}</td>
                            <td class="text-right font-medium tabular-nums" data-test="end-{{ $fund['code'] }}">{{ Labels::money($fund['held_at_end']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($sabbaths) + 6 }}" class="text-slate-600">{{ __('Nothing in this period.') }}</td></tr>
                    @endforelse
                    <tr class="font-medium">
                        <td>{{ __('Total :letter', ['letter' => strtoupper($section['key'])]) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($section['total']['held_at_start']) }}</td>
                        @foreach ($sabbaths as $sabbath)
                            <td class="text-right tabular-nums">{{ Labels::money($section['total']['by_sabbath'][$sabbath] ?? 0) }}</td>
                        @endforeach
                        <td class="text-right tabular-nums">{{ Labels::money($section['total']['collected']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($section['total']['paid_out']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($section['total']['other']) }}</td>
                        <td class="text-right tabular-nums" data-test="end-{{ $section['key'] }}">{{ Labels::money($section['total']['held_at_end']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="font-semibold">
                    <td>{{ __('Total A + B') }}</td>
                    <td class="text-right tabular-nums">{{ Labels::money($all['held_at_start']) }}</td>
                    @foreach ($sabbaths as $sabbath)
                        <td class="text-right tabular-nums">{{ Labels::money($all['by_sabbath'][$sabbath] ?? 0) }}</td>
                    @endforeach
                    <td class="text-right tabular-nums" data-test="collected-all">{{ Labels::money($all['collected']) }}</td>
                    <td class="text-right tabular-nums">{{ Labels::money($all['paid_out']) }}</td>
                    <td class="text-right tabular-nums">{{ Labels::money($all['other']) }}</td>
                    <td class="text-right tabular-nums" data-test="end-all">{{ Labels::money($all['held_at_end']) }}</td>
                </tr>
            </tfoot>
        </table>
        <p class="hint mt-3">{{ __('Held at the end of A is what is owed to the conference. "Other" is money moved between funds and entries made by hand. Opening balances signed off in the period count as held at the start.') }}</p>
    </div>

    <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('Expenses') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Expense account') }}</th><th>{{ __('Fund') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @forelse ($expenses as $expense)
                        <tr><td>{{ $expense['account_code'] }} {{ Labels::local(__($expense['account']), $expense['account_local']) }}</td>
                            <td>{{ Labels::local($expense['fund'], $expense['fund_local']) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($expense['amount']) }}</td></tr>
                    @empty
                        <tr><td colspan="3" class="text-slate-600">{{ __('Nothing in this period.') }}</td></tr>
                    @endforelse
                </tbody>
                <tfoot><tr class="font-semibold"><td colspan="2">{{ __('Total') }}</td><td class="text-right tabular-nums" data-test="expenses-total">{{ Labels::money($expensesTotal) }}</td></tr></tfoot>
            </table>
        </div>

        <div class="card overflow-x-auto">
            <h2 class="h2">{{ __('Remittances to the conference') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Voucher') }}</th><th>{{ __('Date') }}</th><th>{{ __('Reference') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @forelse ($remittances as $remittance)
                        <tr><td><a class="link" href="{{ route('payments.show', $remittance['payment_id']) }}">{{ $remittance['voucher_number'] }}</a>
                                @if ($remittance['is_void']) <span class="badge-red">{{ __('Voided') }}</span> @endif</td>
                            <td class="whitespace-nowrap">{{ Labels::day($remittance['date']) }}</td>
                            <td>{{ $remittance['reference'] }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($remittance['amount']) }}</td></tr>
                    @empty
                        <tr><td colspan="4" class="text-slate-600">{{ __('Nothing in this period.') }}</td></tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr class="font-semibold"><td colspan="3">{{ __('Total') }}</td><td class="text-right tabular-nums" data-test="remitted-total">{{ Labels::money($remittancesTotal) }}</td></tr>
                    <tr class="font-semibold"><td colspan="3">{{ __('Owed to the conference at the end') }}</td><td class="text-right tabular-nums" data-test="owed">{{ Labels::money($sections[0]['total']['held_at_end']) }}</td></tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>
