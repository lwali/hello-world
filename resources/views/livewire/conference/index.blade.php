@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Conference reports') }}</h1>
        <p class="text-sm font-medium" data-test="conference-name">{{ $conference['name'] }}</p>
        <p class="hint">{{ __('Reports across the churches of the conference. They show totals per church: no giver is named, and of a church\'s own funds only the total received is shown, never its expenses or accounts.') }}</p>
    </div>

    @if (count($choices) > 1)
        <div class="card mb-4 max-w-md">
            <x-input label="Conference" name="org" :options="$choices" live />
        </div>
    @endif

    <div class="card mb-4">
        <table class="tbl">
            <tbody>
                @foreach ($reports as $key => $entry)
                    <tr data-test="report-{{ $key }}">
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ $entry['url'] }}">{{ $entry['title'] }}</a></td>
                        <td class="text-slate-600">{{ $entry['about'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <h2 class="h2 mb-2">{{ trans_choice('The church of the conference on the platform|The :count churches of the conference on the platform', count($conference['churches']), ['count' => count($conference['churches'])]) }}</h2>
        <table class="tbl" data-test="churches">
            <thead>
                <tr><th>{{ __('Church') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Place') }}</th>
                    <th class="whitespace-nowrap">{{ __('Months closed up to') }}</th><th class="whitespace-nowrap">{{ __('Last receipt') }}</th></tr>
            </thead>
            <tbody>
                @forelse ($conference['churches'] as $church)
                    <tr>
                        <td>{{ $church['name'] }}</td>
                        <td>{{ __(Labels::CHURCH_TYPE[$church['church_type']] ?? $church['church_type']) }}</td>
                        <td>{{ $church['place'] }}</td>
                        <td class="whitespace-nowrap">{{ $church['closed_through'] ? Labels::day($church['closed_through']) : __('None yet') }}</td>
                        <td class="whitespace-nowrap">{{ $church['last_receipt_on'] ? Labels::day($church['last_receipt_on']) : __('None yet') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-slate-600">{{ __('No church of this conference is on the platform yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="hint mt-2">{{ __('"Months closed up to" is the last month a church has closed; later figures may still change.') }}</p>
    </div>
</div>
