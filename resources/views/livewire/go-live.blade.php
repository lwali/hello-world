@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Ready to start') }}</h1>
        <p class="hint">{{ __('What the church needs before its first real day in the system. Each line leads to the screen where it is done.') }}</p>
    </div>

    <p class="mb-4 rounded-md px-3 py-2 text-sm {{ $ready ? 'bg-teal-50 text-teal-900' : 'bg-amber-50 text-amber-900' }}" role="status" data-test="ready">
        {{ $ready ? __('Everything on this list is done. The church can start.') : __('Some lines are still open.') }}
    </p>

    <div class="card overflow-x-auto">
        <table class="tbl">
            <tbody>
                <tr data-test="line-people">
                    <td class="w-28">@if ($status['people'] > 0) <span class="badge-green">{{ __('Done') }}</span> @else <span class="badge-amber">{{ __('To do') }}</span> @endif</td>
                    <td><strong>{{ __('The church\'s people are on record') }}</strong>
                        <div class="text-slate-600">{{ trans_choice(':count person on record|:count people on record', $status['people']) }}, {{ trans_choice(':count member|:count members', $status['members']) }}.
                            @if ($status['people_to_confirm'] > 0) {{ trans_choice(':count added at the desk waits for the Clerk to confirm.|:count added at the desk wait for the Clerk to confirm.', $status['people_to_confirm']) }} @endif</div></td>
                    <td class="text-right">@if ($can['people']) <a class="link" href="{{ route('people.import') }}">{{ __('Load from a spreadsheet') }}</a> @endif</td>
                </tr>
                <tr data-test="line-staff">
                    <td>@if ($status['staff'] > 0 && $status['staff_without_password'] === [] && $status['staff_without_role'] === []) <span class="badge-green">{{ __('Done') }}</span> @else <span class="badge-amber">{{ __('To do') }}</span> @endif</td>
                    <td><strong>{{ __('Every staff user has a role and has set a password') }}</strong>
                        <div class="text-slate-600">{{ trans_choice(':count user|:count users', $status['staff']) }}.
                            @if ($status['staff_without_password']) {{ __('No password yet: :names.', ['names' => implode(', ', $status['staff_without_password'])]) }} @endif
                            @if ($status['staff_without_role']) {{ __('No role yet: :names.', ['names' => implode(', ', $status['staff_without_role'])]) }} @endif</div></td>
                    <td class="text-right">@if ($can['users']) <a class="link" href="{{ route('users.index') }}">{{ __('Users and roles') }}</a> @endif</td>
                </tr>
                <tr data-test="line-accounts">
                    <td>@if ($status['drawers_with_teller'] > 0 && $status['safes'] > 0) <span class="badge-green">{{ __('Done') }}</span> @else <span class="badge-amber">{{ __('To do') }}</span> @endif</td>
                    <td><strong>{{ __('A cash drawer in a teller\'s name, and a safe') }}</strong>
                        <div class="text-slate-600">{{ trans_choice(':count drawer with a teller|:count drawers with a teller', $status['drawers_with_teller']) }},
                            {{ trans_choice(':count safe|:count safes', $status['safes']) }},
                            {{ trans_choice(':count bank or mobile money account|:count bank or mobile money accounts', $status['bank_accounts']) }}.
                            @if ($status['bank_accounts'] === 0) {{ __('Add the church\'s bank and mobile money accounts before typing the opening balances.') }} @endif</div></td>
                    <td class="text-right">@if ($can['accounts']) <a class="link" href="{{ route('money-accounts.index') }}">{{ __('Money accounts') }}</a> @endif</td>
                </tr>
                <tr data-test="line-year">
                    <td>@if ($status['fiscal_year'] !== null) <span class="badge-green">{{ __('Done') }}</span> @else <span class="badge-amber">{{ __('To do') }}</span> @endif</td>
                    <td><strong>{{ __('A fiscal year that covers today') }}</strong>
                        <div class="text-slate-600">@if ($status['fiscal_year'] !== null) {{ __('Fiscal year :year.', ['year' => $status['fiscal_year']]) }} @else {{ __('No fiscal year covers today. The platform admin sets the first one.') }} @endif
                            @if ($status['last_fiscal_year_ends']) {{ __('Years are in place up to :date; the next one is created by itself.', ['date' => Labels::day($status['last_fiscal_year_ends'])]) }} @endif</div></td>
                    <td class="text-right">@if ($can['months']) <a class="link" href="{{ route('month-close') }}">{{ __('Month close') }}</a> @endif</td>
                </tr>
                <tr data-test="line-opening">
                    <td>@if ($opening['status'] === 'signed_off') <span class="badge-green">{{ __('Done') }}</span> @else <span class="badge-amber">{{ __('To do') }}</span> @endif</td>
                    <td><strong>{{ __('The opening balances are signed off by the Treasurer') }}</strong>
                        <div class="text-slate-600">
                            @if ($opening['nil'])
                                {{ __('The church starts with no balances as at :date, signed off by :name.', ['date' => Labels::day($opening['as_of_date']), 'name' => $opening['signed_off_by']]) }}
                            @elseif ($opening['status'] === 'signed_off')
                                {{ __(':amount as at :date, signed off by :name.', ['amount' => $currency.' '.Labels::money($opening['total']), 'date' => Labels::day($opening['as_of_date']), 'name' => $opening['signed_off_by']]) }}
                            @elseif ($opening['status'] === 'draft')
                                {{ __('A draft of :amount as at :date waits for the Treasurer.', ['amount' => $currency.' '.Labels::money($opening['total']), 'date' => Labels::day($opening['as_of_date'])]) }}
                            @else
                                {{ __('Not typed yet.') }}
                            @endif</div></td>
                    <td class="text-right">@if ($can['opening']) <a class="link" href="{{ route('opening-balances') }}">{{ __('Opening balances') }}</a> @endif</td>
                </tr>
                <tr data-test="line-subscription">
                    <td>@if ($status['platform_subscription']) <span class="badge-green">{{ __('Done') }}</span> @else <span class="badge-amber">{{ __('To do') }}</span> @endif</td>
                    <td><strong>{{ __('A current platform subscription') }}</strong></td>
                    <td></td>
                </tr>
            </tbody>
        </table>
        <p class="hint mt-3">
            @if ($status['first_receipt_date']) {{ __('The first receipt was issued on :date.', ['date' => Labels::date($status['first_receipt_date'])]) }}
            @else {{ __('No receipt has been issued yet.') }} @endif
        </p>
    </div>
</div>
