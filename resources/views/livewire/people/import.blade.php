<div>
    <p class="text-sm"><a class="link" href="{{ route('people.index') }}">{{ __('People') }}</a></p>
    <h1 class="h1 mb-4">{{ __('Load members from a spreadsheet') }}</h1>
    <x-notice :notice="$notice" />

    @if ($loaded)
        <div class="card mb-4" data-test="loaded">
            <h2 class="h2 mb-2">{{ __('The members were loaded') }}</h2>
            <p class="text-sm">
                {{ __(':people people, :households new households, :links family links, :places places in groups.', ['people' => number_format($loaded['people']), 'households' => number_format($loaded['households']), 'links' => number_format($loaded['family_links']), 'places' => number_format($loaded['group_places'])]) }}
                @if ($loaded['groups']) {{ __(':count new groups.', ['count' => $loaded['groups']]) }} @endif
            </p>
            <p class="mt-3"><a class="btn" href="{{ route('people.index') }}">{{ __('See the people') }}</a></p>
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <section class="card lg:col-span-2">
            <ol class="space-y-5 text-sm">
                <li>
                    <h2 class="h2">{{ __('1. Fill in the template') }}</h2>
                    <p class="hint mt-1">{{ __('One row for each person. The template is the same for every church.') }}</p>
                    <p class="mt-2"><a class="btn-light" href="{{ route('people.import.template') }}">{{ __('Download the template') }}</a></p>
                </li>
                <li>
                    <h2 class="h2">{{ __('2. Choose the filled-in file') }}</h2>
                    <input type="file" wire:model="file" accept=".xlsx,.csv" class="mt-2 block text-sm" aria-label="{{ __('The filled-in spreadsheet') }}">
                    <p wire:loading wire:target="file" class="hint mt-1">{{ __('Reading the file…') }}</p>
                    @error('file') <p class="error" role="alert">{{ $message }}</p> @enderror
                </li>

                @if ($result)
                    <li data-test="check">
                        <h2 class="h2">{{ __('3. Check what will be loaded') }}</h2>

                        @foreach ($result['problems'] as $problem)
                            <p class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-amber-900">{{ $problem }}</p>
                        @endforeach

                        <p class="mt-2">
                            {!! __('The sheet has :rows people. :adding would be added (:members members, :others not members).', [
                                'rows' => '<strong>'.number_format($result['rows']).'</strong>', 'adding' => '<strong>'.number_format($result['to_load']).'</strong>',
                                'members' => number_format($result['members']), 'others' => number_format($result['to_load'] - $result['members']),
                            ]) !!}
                            @if ($result['skipped'])
                                {{ __(':count are already on record and would be left as they are.', ['count' => number_format($result['skipped'])]) }}
                            @endif
                            {{ __(':links family links, :households new households.', ['links' => number_format($result['links']), 'households' => count($result['new_households'])]) }}
                        </p>
                        @if ($result['new_groups'])
                            <p class="mt-2">{{ __('These groups are not on record yet and would be added as departments:') }}
                                <strong>{{ implode(', ', $result['new_groups']) }}</strong>. {{ __('If one is a spelling slip, correct the sheet first.') }}</p>
                        @endif

                        @if ($result['error_count'])
                            <div class="mt-3 rounded-md bg-red-50 p-3 text-red-900" role="alert" data-test="errors">
                                <p class="font-medium">{{ trans_choice(':count thing needs correcting in the sheet. Nothing has been loaded.|:count things need correcting in the sheet. Nothing has been loaded.', $result['error_count'], ['count' => number_format($result['error_count'])]) }}</p>
                                <ul class="mt-2 max-h-80 list-disc space-y-1 overflow-y-auto pl-5">
                                    @foreach ($result['errors'] as $error)
                                        <li>{{ __('Row :number', ['number' => $error['line']]) }}: {{ $error['message'] }}</li>
                                    @endforeach
                                </ul>
                                @if ($result['error_count'] > count($result['errors']))
                                    <p class="mt-2">{{ __('Only the first :count are shown.', ['count' => count($result['errors'])]) }}</p>
                                @endif
                            </div>
                        @endif

                        @if ($result['warnings'])
                            <div class="mt-3 rounded-md bg-amber-50 p-3 text-amber-900">
                                <p class="font-medium">{{ __('Please look at these before loading:') }}</p>
                                <ul class="mt-2 list-disc space-y-1 pl-5">
                                    @foreach ($result['warnings'] as $warning)
                                        <li>{{ __('Row :number', ['number' => $warning['line']]) }}: {{ $warning['message'] }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($result['sample'])
                            <p class="mt-4 font-medium">{{ __('The first rows, as they were read:') }}</p>
                            <div class="overflow-x-auto">
                                <table class="tbl mt-1">
                                    <thead><tr><th>{{ __('Row') }}</th><th>{{ __('Name') }}</th><th>{{ __('Member no.') }}</th><th>{{ __('Born') }}</th><th>{{ __('Mobile phone') }}</th><th>{{ __('Household') }}</th><th>{{ __('Member') }}</th></tr></thead>
                                    <tbody>
                                        @foreach ($result['sample'] as $row)
                                            <tr>
                                                <td>{{ $row['line'] }}</td><td>{{ $row['name'] }}</td><td>{{ $row['member_number'] }}</td>
                                                <td>{{ $row['date_of_birth'] }}</td><td>{{ $row['phone_mobile'] }}</td><td>{{ $row['household'] }}</td>
                                                <td>{{ $row['member'] ? __('Yes') : __('No') }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if (! $result['error_count'] && $result['to_load'] > 0)
                            <p class="mt-4">
                                <button type="button" class="btn" wire:click="load" wire:loading.attr="disabled"
                                        wire:confirm="{{ __('Load :count people into this church?', ['count' => number_format($result['to_load'])]) }}">
                                    {{ __('Load :count people', ['count' => number_format($result['to_load'])]) }}
                                </button>
                                <span wire:loading wire:target="load" class="hint ml-2">{{ __('Loading…') }}</span>
                            </p>
                        @elseif (! $result['error_count'])
                            <p class="mt-4 font-medium">{{ __('Everyone in this sheet is already on record. There is nothing to load.') }}</p>
                        @endif
                    </li>
                @endif
            </ol>
        </section>

        <section class="card">
            <h2 class="h2 mb-2">{{ __('The columns') }}</h2>
            <dl class="space-y-1.5 text-sm">
                @foreach ($columns as [$heading, $what])
                    <div>
                        <dt class="inline font-medium">{{ $heading }}{{ $what ? ':' : '' }}</dt>
                        @if ($what) <dd class="inline text-slate-600">{{ $what }}</dd> @endif
                    </div>
                @endforeach
            </dl>
            <p class="hint mt-3">{{ __('A person already on record (same member number, or same name with the same date of birth or phone) is left as they are, so a sheet can be loaded again after adding rows.') }}</p>
        </section>
    </div>
</div>
