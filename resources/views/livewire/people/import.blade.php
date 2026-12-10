<div>
    <p class="text-sm"><a class="link" href="{{ route('people.index') }}">People</a></p>
    <h1 class="h1 mb-4">Load members from a spreadsheet</h1>
    <x-notice :notice="$notice" />

    @if ($loaded)
        <div class="card mb-4" data-test="loaded">
            <h2 class="h2 mb-2">The members were loaded</h2>
            <p class="text-sm">
                {{ number_format($loaded['people']) }} people, {{ number_format($loaded['households']) }} new households,
                {{ number_format($loaded['family_links']) }} family links, {{ number_format($loaded['group_places']) }} places in groups
                @if ($loaded['groups']) and {{ $loaded['groups'] }} new groups @endif.
            </p>
            <p class="mt-3"><a class="btn" href="{{ route('people.index') }}">See the people</a></p>
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <section class="card lg:col-span-2">
            <ol class="space-y-5 text-sm">
                <li>
                    <h2 class="h2">1. Fill in the template</h2>
                    <p class="hint mt-1">One row for each person. The template is the same for every church.</p>
                    <p class="mt-2"><a class="btn-light" href="{{ route('people.import.template') }}">Download the template</a></p>
                </li>
                <li>
                    <h2 class="h2">2. Choose the filled-in file</h2>
                    <input type="file" wire:model="file" accept=".xlsx,.csv" class="mt-2 block text-sm" aria-label="The filled-in spreadsheet">
                    <p wire:loading wire:target="file" class="hint mt-1">Reading the file…</p>
                    @error('file') <p class="error" role="alert">{{ $message }}</p> @enderror
                </li>

                @if ($result)
                    <li data-test="check">
                        <h2 class="h2">3. Check what will be loaded</h2>

                        @foreach ($result['problems'] as $problem)
                            <p class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-amber-900">{{ $problem }}</p>
                        @endforeach

                        <p class="mt-2">
                            The sheet has <strong>{{ number_format($result['rows']) }}</strong> people.
                            <strong>{{ number_format($result['to_load']) }}</strong> would be added
                            ({{ number_format($result['members']) }} members, {{ number_format($result['to_load'] - $result['members']) }} not members).
                            @if ($result['skipped'])
                                {{ number_format($result['skipped']) }} are already on record and would be left as they are.
                            @endif
                            {{ number_format($result['links']) }} family links, {{ count($result['new_households']) }} new households.
                        </p>
                        @if ($result['new_groups'])
                            <p class="mt-2">These groups are not on record yet and would be added as departments:
                                <strong>{{ implode(', ', $result['new_groups']) }}</strong>. If one is a spelling slip, correct the sheet first.</p>
                        @endif

                        @if ($result['error_count'])
                            <div class="mt-3 rounded-md bg-red-50 p-3 text-red-900" role="alert" data-test="errors">
                                <p class="font-medium">{{ number_format($result['error_count']) }} {{ $result['error_count'] === 1 ? 'thing needs' : 'things need' }} correcting in the sheet. Nothing has been loaded.</p>
                                <ul class="mt-2 max-h-80 list-disc space-y-1 overflow-y-auto pl-5">
                                    @foreach ($result['errors'] as $error)
                                        <li>Row {{ $error['line'] }}: {{ $error['message'] }}</li>
                                    @endforeach
                                </ul>
                                @if ($result['error_count'] > count($result['errors']))
                                    <p class="mt-2">Only the first {{ count($result['errors']) }} are shown.</p>
                                @endif
                            </div>
                        @endif

                        @if ($result['warnings'])
                            <div class="mt-3 rounded-md bg-amber-50 p-3 text-amber-900">
                                <p class="font-medium">Please look at these before loading:</p>
                                <ul class="mt-2 list-disc space-y-1 pl-5">
                                    @foreach ($result['warnings'] as $warning)
                                        <li>Row {{ $warning['line'] }}: {{ $warning['message'] }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($result['sample'])
                            <p class="mt-4 font-medium">The first rows, as they were read:</p>
                            <div class="overflow-x-auto">
                                <table class="tbl mt-1">
                                    <thead><tr><th>Row</th><th>Name</th><th>Member no.</th><th>Born</th><th>Mobile phone</th><th>Household</th><th>Member</th></tr></thead>
                                    <tbody>
                                        @foreach ($result['sample'] as $row)
                                            <tr>
                                                <td>{{ $row['line'] }}</td><td>{{ $row['name'] }}</td><td>{{ $row['member_number'] }}</td>
                                                <td>{{ $row['date_of_birth'] }}</td><td>{{ $row['phone_mobile'] }}</td><td>{{ $row['household'] }}</td>
                                                <td>{{ $row['member'] ? 'Yes' : 'No' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if (! $result['error_count'] && $result['to_load'] > 0)
                            <p class="mt-4">
                                <button type="button" class="btn" wire:click="load" wire:loading.attr="disabled"
                                        wire:confirm="Load {{ number_format($result['to_load']) }} people into this church?">
                                    Load {{ number_format($result['to_load']) }} people
                                </button>
                                <span wire:loading wire:target="load" class="hint ml-2">Loading…</span>
                            </p>
                        @elseif (! $result['error_count'])
                            <p class="mt-4 font-medium">Everyone in this sheet is already on record. There is nothing to load.</p>
                        @endif
                    </li>
                @endif
            </ol>
        </section>

        <section class="card">
            <h2 class="h2 mb-2">The columns</h2>
            <dl class="space-y-1.5 text-sm">
                @foreach ($columns as [$heading, $what])
                    <div>
                        <dt class="inline font-medium">{{ $heading }}{{ $what ? ':' : '' }}</dt>
                        @if ($what) <dd class="inline text-slate-600">{{ $what }}</dd> @endif
                    </div>
                @endforeach
            </dl>
            <p class="hint mt-3">A person already on record (same member number, or same name with the same date of birth or phone) is left as they are, so a sheet can be loaded again after adding rows.</p>
        </section>
    </div>
</div>
