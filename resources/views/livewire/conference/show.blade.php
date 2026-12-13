<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('conference.index', ['org' => $org]) }}">{{ __('Conference reports') }}</a></p>
        <h1 class="h1">{{ $report->title() }}</h1>
        <p class="text-sm font-medium" data-test="conference-name">{{ $document->church }}</p>
        <p class="hint">{{ $report->about() }}</p>
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3">
        @if (count($choices) > 1)
            <x-input label="Conference" name="org" :options="$choices" live />
        @endif
        @if ($ranged)
            <x-input label="Month" name="month" :options="$months" empty="Choose" live />
            <x-input label="From date" name="from" type="date" live />
            <x-input label="To date" name="to" type="date" live />
        @else
            <x-input label="Up to" name="to" type="date" live />
        @endif
        @php $query = ['report' => $key, 'org' => $org, 'from' => $from, 'to' => $to]; @endphp
        <a class="btn" href="{{ route('conference.download', $query + ['format' => 'xlsx']) }}" data-test="excel">{{ __('Download Excel') }}</a>
        <a class="btn-light" href="{{ route('conference.download', $query + ['format' => 'pdf']) }}" data-test="pdf">{{ __('Download PDF') }}</a>
    </div>

    <p class="mb-2 text-sm font-medium" data-test="period">{{ $document->period }}</p>

    @include('livewire.reports.partials.tables', ['document' => $document])
</div>
