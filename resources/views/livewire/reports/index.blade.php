<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Reports') }}</h1>
        <p class="hint">{{ __('Each report is for a period you choose, and can be downloaded as Excel or PDF. The church\'s reports go by Sabbath: money received from Sunday to Friday is reported on the coming Sabbath.') }}</p>
    </div>

    <div class="card">
        <table class="tbl">
            <tbody>
                @foreach ($reports as $number => $entry)
                    <tr data-test="report-{{ $number }}">
                        <td class="w-8 text-slate-500">{{ $number }}</td>
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ $entry['url'] }}">{{ $entry['title'] }}</a></td>
                        <td class="text-slate-600">{{ $entry['about'] }}</td>
                    </tr>
                @endforeach
                @if ($mine)
                    <tr data-test="report-mine">
                        <td class="w-8 text-slate-500"></td>
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ route('reports.show', 'my-collection') }}">{{ $mine->title() }}</a></td>
                        <td class="text-slate-600">{{ $mine->about() }}</td>
                    </tr>
                @endif
                @if ($canSeePeople)
                    <tr data-test="report-10">
                        <td class="w-8 text-slate-500">10</td>
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ route('people.index') }}">{{ __('Member statement') }}</a></td>
                        <td class="text-slate-600">{{ __('One person\'s giving for a period, to print or to download. Open the person under People and choose "Giving statement".') }}</td>
                    </tr>
                @endif
                @if ($canSeeCampaigns)
                    <tr data-test="report-campaigns">
                        <td class="w-8 text-slate-500"></td>
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ route('campaigns.index') }}">{{ __('Campaign reports') }}</a></td>
                        <td class="text-slate-600">{{ __('How far each campaign has come: its goal, what is pledged, what has been received and what is still expected.') }}</td>
                    </tr>
                @endif
                @if ($canSeeBudgets)
                    <tr data-test="report-budget">
                        <td class="w-8 text-slate-500"></td>
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ route('budgets.index') }}">{{ __('Budget against actual') }}</a></td>
                        <td class="text-slate-600">{{ __('What was planned for the year beside what was earned and spent. Open a budget under Budgets.') }}</td>
                    </tr>
                    <tr data-test="report-goals">
                        <td class="w-8 text-slate-500"></td>
                        <td class="whitespace-nowrap"><a class="link font-medium" href="{{ route('budgets.goals') }}">{{ __('Conference goals') }}</a></td>
                        <td class="text-slate-600">{{ __('The conference\'s goals for tithe and offerings beside what was collected, for the year and month by month.') }}</td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>
</div>
