@use('App\Support\Labels')
@use('App\Reports\CampaignReport')
<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('campaigns.index') }}">{{ __('Campaign reports') }}</a></p>
        <h1 class="h1">{{ $campaign['name'] }} @unless ($campaign['is_active']) <span class="badge align-middle">{{ __('Closed for pledges') }}</span> @endunless</h1>
        <p class="hint">{{ Labels::local($campaign['category'], $campaign['category_local']) }} ·
            {{ $campaign['end_date'] ? __(':from to :to', ['from' => Labels::day($campaign['start_date']), 'to' => Labels::day($campaign['end_date'])]) : __('from :date', ['date' => Labels::day($campaign['start_date'])]) }}</p>
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3">
        <x-input label="As it stood on" name="asOf" type="date" live hint="Empty for today" />
        <a class="btn" href="{{ route('campaigns.report', ['campaign' => $campaign['id'], 'format' => 'xlsx', 'asOf' => $day]) }}" data-test="excel">{{ __('Download Excel') }}</a>
        <a class="btn-light" href="{{ route('campaigns.report', ['campaign' => $campaign['id'], 'format' => 'pdf', 'asOf' => $day]) }}" data-test="pdf">{{ __('Download PDF') }}</a>
    </div>

    <p class="mb-2 text-sm font-medium" data-test="period">{{ $document->period }}</p>

    <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="card">
            <p class="label">{{ __('Received') }} ({{ $currency }})</p>
            <p class="text-xl font-semibold tabular-nums" data-test="received">{{ Labels::money($totals['received']) }}</p>
            @if ($totals['goal'] > 0)
                @php
                    $percent = round($totals['received'] * 100 / $totals['goal'], 1);
                @endphp
                <div class="mt-1 h-2 rounded bg-slate-200" role="img" aria-label="{{ CampaignReport::percent($percent) }}"><div class="h-2 rounded bg-teal-700" style="width: {{ min(100, max(0, $percent)) }}%"></div></div>
                <p class="mt-1 text-xs text-slate-500" data-test="percent">{{ __(':percent of the goal', ['percent' => CampaignReport::percent($percent)]) }}</p>
            @endif
        </div>
        <div class="card">
            <p class="label">{{ __('Goal') }} ({{ $currency }})</p>
            <p class="text-xl font-semibold tabular-nums" data-test="goal">{{ $totals['goal'] === null ? __('No goal set') : Labels::money($totals['goal']) }}</p>
        </div>
        <div class="card">
            <p class="label">{{ __('Pledged') }} ({{ $currency }})</p>
            <p class="text-xl font-semibold tabular-nums" data-test="pledged">{{ Labels::money($totals['pledged']) }}</p>
            <p class="text-xs text-slate-500">{{ trans_choice(':count pledge|:count pledges', (int) $totals['pledges'], ['count' => number_format($totals['pledges'])]) }}</p>
        </div>
        <div class="card">
            <p class="label">{{ __('Still expected on pledges') }} ({{ $currency }})</p>
            <p class="text-xl font-semibold tabular-nums" data-test="outstanding">{{ Labels::money($totals['outstanding']) }}</p>
            @if ($totals['overdue'] > 0) <p class="text-xs text-amber-800">{{ __(':count past the date to be completed by', ['count' => $totals['overdue']]) }}</p> @endif
        </div>
    </div>

    @include('livewire.reports.partials.tables', ['document' => $document, 'shown' => $shown])
</div>
