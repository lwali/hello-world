@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('people.index') }}">{{ __('People') }}</a> ·
            <a class="link" href="{{ route('people.show', $person->id) }}">{{ $name }}</a></p>
        <h1 class="h1">{{ __('Giving statement') }}</h1>
        <p class="hint">{{ __('What this person gave in a period, receipt by receipt, with the totals per giving and their pledges. Download the PDF to print it or hand it over.') }}</p>
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3">
        <x-input label="Year" name="year" :options="$years" empty="Choose" live />
        <x-input label="From date" name="from" type="date" live />
        <x-input label="To date" name="to" type="date" live />
        <x-input label="Dates" name="basis" :options="$bases" live />
        <a class="btn" href="{{ route('people.statement.download', ['person' => $person->id, 'format' => 'pdf', 'from' => $from, 'to' => $to, 'basis' => $basis]) }}" data-test="pdf">{{ __('Download PDF') }}</a>
        <a class="btn-light" href="{{ route('people.statement.download', ['person' => $person->id, 'format' => 'xlsx', 'from' => $from, 'to' => $to, 'basis' => $basis]) }}" data-test="excel">{{ __('Download Excel') }}</a>
    </div>

    <p class="mb-1 text-sm font-medium" data-test="period">{{ $document->period }}</p>
    @foreach ($document->lines as $line)
        <p class="mb-1 text-sm">{{ $line }}</p>
    @endforeach
    <p class="mb-3 text-sm">{{ __('Total given') }}: <strong class="tabular-nums" data-test="total">{{ Labels::money($data['total']['amount']) }}</strong> {{ $document->currency }}</p>

    @include('livewire.reports.partials.tables', ['document' => $document])
</div>
