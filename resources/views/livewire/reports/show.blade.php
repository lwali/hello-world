<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('reports.index') }}">{{ __('Reports') }}</a></p>
        <h1 class="h1">{{ $report->title() }}</h1>
        <p class="hint">{{ $report->about() }}</p>
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3">
        <x-input label="Month" name="month" :options="$months" empty="Choose" live />
        <x-input label="From date" name="from" type="date" live />
        <x-input label="To date" name="to" type="date" live />
        @include('livewire.reports.partials.downloads', ['key' => $key, 'query' => ['from' => $from, 'to' => $to]])
    </div>

    <p class="mb-2 text-sm font-medium" data-test="period">{{ $document->period }}</p>
    @foreach ($document->lines as $line)
        <p class="mb-2 text-sm">{{ $line }}</p>
    @endforeach

    @include('livewire.reports.partials.tables', ['document' => $document, 'shown' => $shown])
</div>
