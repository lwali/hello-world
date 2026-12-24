@use('App\Support\Labels')
<div class="space-y-4">
    <h1 class="h1">{{ __('My giving') }}</h1>

    <section class="card grid grid-cols-2 gap-3">
        <div>
            <label for="g-year" class="label">{{ __('Year') }}</label>
            <select id="g-year" class="field-sm" wire:model.live="year">
                <option value="">{{ __('Other dates') }}</option>
                @foreach ($years as $y) <option value="{{ $y }}">{{ $y }}</option> @endforeach
            </select>
        </div>
        <div>
            <label for="g-basis" class="label">{{ __('Dates') }}</label>
            <select id="g-basis" class="field-sm" wire:model.live="basis">
                <option value="actual">{{ __('By the date of each receipt') }}</option>
                <option value="sabbath">{{ __('By Sabbath, like the church\'s reports') }}</option>
            </select>
        </div>
        <div>
            <label for="g-from" class="label">{{ __('From date') }}</label>
            <input id="g-from" type="date" class="field-sm" wire:model.live="from">
        </div>
        <div>
            <label for="g-to" class="label">{{ __('To date') }}</label>
            <input id="g-to" type="date" class="field-sm" wire:model.live="to">
        </div>
    </section>

    <section class="card">
        <p class="text-sm text-slate-600" data-test="period">{{ __(':from to :to', ['from' => Labels::day($from), 'to' => Labels::day($to)]) }}</p>
        <p class="mt-1 text-3xl font-semibold tabular-nums text-teal-900" data-test="total">{{ Labels::money($statement['total']['amount']) }} <span class="text-base font-normal text-slate-600">{{ $frame->currency_code }}</span></p>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
            @forelse ($statement['by_category'] as $row)
                <li class="flex justify-between gap-3 py-1.5"><span>{{ Labels::local(__($row['category']), $row['category_local']) }}</span><span class="tabular-nums">{{ Labels::money($row['total']) }}</span></li>
            @empty
                <li class="py-1.5 text-slate-600">{{ __('No receipt in your name in this period.') }}</li>
            @endforelse
        </ul>
        <a class="btn-light mt-4 w-full" href="{{ route('member.statement.download', ['from' => $from, 'to' => $to, 'basis' => $basis]) }}" data-test="pdf">{{ __('Download the statement (PDF)') }}</a>
    </section>

    @if ($statement['receipts'])
        <section class="card">
            <h2 class="h2">{{ __('Receipts') }}</h2>
            <ul class="mt-2 divide-y divide-slate-100 text-sm">
                @foreach (array_reverse($statement['receipts']) as $receipt)
                    <li class="py-2" wire:key="r-{{ $receipt['receipt_number'] }}">
                        <details>
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-3">
                                <span class="min-w-0 truncate">{{ $receipt['receipt_number'] }}@if ($receipt['void_pending']) *@endif
                                    <span class="text-xs text-slate-500">· {{ Labels::date($receipt['receipt_date']) }} · {{ Labels::of('PAYMENT_METHOD', $receipt['payment_method']) }}@if ($receipt['payment_reference']) · {{ $receipt['payment_reference'] }}@endif</span></span>
                                <span class="shrink-0 whitespace-nowrap tabular-nums font-medium">{{ Labels::money($receipt['total']) }}</span>
                            </summary>
                            <ul class="mt-2 rounded bg-slate-50 px-3 py-2">
                                @foreach ($receipt['lines'] as $line)
                                    <li class="flex justify-between gap-3 py-0.5"><span>{{ Labels::local(__($line['category']), $line['category_local']) }}@if ($line['pledge']) ({{ $line['pledge'] }})@endif</span><span class="tabular-nums">{{ Labels::money($line['amount']) }}</span></li>
                                @endforeach
                                @if ($basis === 'sabbath') <li class="pt-1 text-xs text-slate-500">{{ __('On the report of Sabbath :date', ['date' => Labels::day($receipt['sabbath'])]) }}</li> @endif
                            </ul>
                        </details>
                    </li>
                @endforeach
            </ul>
            @if (collect($statement['receipts'])->contains('void_pending', true))
                <p class="mt-2 text-xs text-slate-500">{{ __('* A void has been asked for this receipt and is waiting for approval.') }}</p>
            @endif
        </section>
    @endif

    @if ($statement['pledges'])
        <section class="card">
            <h2 class="h2">{{ __('Pledges') }}</h2>
            <ul class="mt-2 divide-y divide-slate-100 text-sm">
                @foreach ($statement['pledges'] as $pledge)
                    <li class="py-2">
                        <p class="font-medium">{{ $pledge['campaign'] }}</p>
                        <p class="text-slate-600">{{ __('Pledged :pledged, given so far :paid, still to give :left', ['pledged' => Labels::money($pledge['pledged']), 'paid' => Labels::money($pledge['paid_to_period_end']), 'left' => Labels::money(max(0, (float) $pledge['outstanding_at_period_end']))]) }}</p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <p class="px-1 text-xs text-slate-500">{{ __('Only giving in your own name is here. A voided receipt is not counted.') }}</p>
</div>
