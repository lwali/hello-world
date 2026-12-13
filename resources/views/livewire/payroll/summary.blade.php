<div>
    <div class="mb-4">
        <p class="text-sm"><a class="link" href="{{ route('payroll.index') }}">{{ __('Payroll') }}</a></p>
        <h1 class="h1">{{ __('Payroll summary') }}</h1>
        <p class="hint">{{ __('The approved pay runs of a period: month by month, worker by worker, and what each pay item came to, such as what went to the tax office or the pension fund.') }}</p>
    </div>

    <div class="card mb-4 flex flex-wrap items-end gap-3">
        <x-input label="From month" name="from" :options="$months" live />
        <x-input label="To month" name="to" :options="$months" live />
        <a class="btn" href="{{ route('payroll.summary.download', ['format' => 'xlsx', 'from' => $from, 'to' => $to]) }}" data-test="excel">{{ __('Download Excel') }}</a>
        <a class="btn-light" href="{{ route('payroll.summary.download', ['format' => 'pdf', 'from' => $from, 'to' => $to]) }}" data-test="pdf">{{ __('Download PDF') }}</a>
    </div>

    <p class="mb-2 text-sm font-medium" data-test="period">{{ $document->period }}</p>

    @include('livewire.reports.partials.tables', ['document' => $document, 'shown' => 500])
</div>
