@use('App\Support\Labels')
@use('App\Reports\CampaignReport')
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Campaign reports') }}</h1>
            <p class="hint">{{ __('How far each campaign has come: its goal, what is pledged, what has been received and what is still expected. Open a campaign for its months and its pledges.') }}</p>
        </div>
        @if ($canKeep) <a class="btn-light" href="{{ route('pledges') }}">{{ __('Campaigns and pledges') }}</a> @endif
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3">
        <x-input label="As it stood on" name="asOf" type="date" live hint="Empty for today" />
        <a class="btn" href="{{ route('campaigns.download', ['format' => 'xlsx', 'asOf' => $day]) }}" data-test="excel">{{ __('Download Excel') }}</a>
        <a class="btn-light" href="{{ route('campaigns.download', ['format' => 'pdf', 'asOf' => $day]) }}" data-test="pdf">{{ __('Download PDF') }}</a>
    </div>

    <p class="mb-2 text-sm font-medium" data-test="period">{{ __('As at :day', ['day' => Labels::date($day)]) }}</p>

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead>
                <tr><th>{{ __('Campaign') }}</th><th>{{ __('Runs') }}</th><th class="text-right">{{ __('Goal') }} ({{ $currency }})</th>
                    <th class="text-right">{{ __('Pledged') }}</th><th class="text-right">{{ __('Received') }}</th>
                    <th class="text-right">{{ __('Still expected on pledges') }}</th><th class="w-48">{{ __('Of the goal') }}</th></tr>
            </thead>
            <tbody>
                @forelse ($campaigns as $c)
                    <tr wire:key="c-{{ $c['id'] }}" data-test="campaign">
                        <td><a class="link font-medium" href="{{ route('campaigns.show', ['campaign' => $c['id']] + ($asOf === '' ? [] : ['asOf' => $day])) }}">{{ $c['name'] }}</a>
                            @unless ($c['is_active']) <span class="badge">{{ __('Closed for pledges') }}</span> @endunless
                            <div class="text-xs text-slate-500">{{ Labels::local($c['category'], $c['category_local']) }}</div></td>
                        <td class="whitespace-nowrap">{{ $c['end_date'] ? __(':from to :to', ['from' => Labels::day($c['start_date']), 'to' => Labels::day($c['end_date'])]) : Labels::day($c['start_date']) }}</td>
                        <td class="text-right tabular-nums">{{ $c['goal'] === null ? '' : Labels::money($c['goal']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($c['pledged']) }} <span class="text-slate-500">({{ $c['pledges'] }})</span></td>
                        <td class="text-right tabular-nums">{{ Labels::money($c['received']) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($c['outstanding']) }}</td>
                        <td>
                            @if ($c['percent'] !== null)
                                <div class="flex items-center gap-2">
                                    <div class="h-2 flex-1 rounded bg-slate-200" role="img" aria-label="{{ CampaignReport::percent($c['percent']) }}"><div class="h-2 rounded bg-teal-700" style="width: {{ min(100, max(0, (float) $c['percent'])) }}%"></div></div>
                                    <span class="w-12 text-right text-xs tabular-nums">{{ CampaignReport::percent($c['percent']) }}</span>
                                </div>
                            @else
                                <span class="text-xs text-slate-500">{{ __('No goal set') }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-slate-600">{{ __('No campaign yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
