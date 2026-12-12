{{-- The two files of a report for the period on the screen. $key is the report, $query its dates. --}}
<a class="btn" href="{{ route('reports.download', ['report' => $key, 'format' => 'xlsx'] + $query) }}" data-test="excel">{{ __('Download Excel') }}</a>
<a class="btn-light" href="{{ route('reports.download', ['report' => $key, 'format' => 'pdf'] + $query) }}" data-test="pdf">{{ __('Download PDF') }}</a>
