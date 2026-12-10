@use('App\Support\Labels')
{{--
    The bar above the slips is for the person printing (their own language).
    The slips are for the givers: they are printed in the church's language
    ($language, from the church's settings), whatever language the teller works in.
--}}
@php
    $slip = fn (string $text, array $with = []) => __($text, $with, $language);
@endphp
<div>
    <div class="bar">
        <span>{{ trans_choice('Print run :number: :count receipt, in envelope order (member number, then name).|Print run :number: :count receipts, in envelope order (member number, then name).', $items->count(), ['number' => $run->run_number]) }}</span>
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    @foreach ($items as $item)
        @php
            // one line of text per receipt line, as the database wrote it: "Zaka 25,000.00"
            $lines = array_filter(array_map('trim', preg_split('/\R/', (string) $item->lines)));
        @endphp
        <div class="slip" data-test="slip" lang="{{ $language }}">
            <div class="center">
                <div class="church">{{ $church->name }}</div>
                @if ($church->conference) <div class="small">{{ $church->conference }}</div> @endif
                @if ($church->phone) <div class="small">{{ $church->phone }}</div> @endif
            </div>
            @if ($item->is_reprint) <div class="copy">{{ $slip('COPY :number', ['number' => $item->copy_number]) }}</div> @endif
            <div class="rule"></div>
            <table>
                <tr><td>{{ $slip('Receipt') }}</td><td class="amount"><strong>{{ $item->receipt_number }}</strong></td></tr>
                <tr><td>{{ $slip('Date') }}</td><td class="amount">{{ date('d/m/Y', strtotime($item->receipt_date)) }}</td></tr>
                <tr><td>{{ $slip('Sabbath') }}</td><td class="amount">{{ date('d/m/Y', strtotime($item->report_date)) }}</td></tr>
            </table>
            <div class="rule"></div>
            <div><strong>{{ $item->giver_name ?: $slip('Loose offering') }}</strong></div>
            @if ($item->member_number) <div class="small">{{ $slip('Member no. :number', ['number' => $item->member_number]) }}</div> @endif
            <div class="rule"></div>
            <table>
                @foreach ($lines as $line)
                    @php
                        $at = strrpos($line, ' ');
                    @endphp
                    <tr><td>{{ $at === false ? $line : substr($line, 0, $at) }}</td><td class="amount">{{ $at === false ? '' : substr($line, $at + 1) }}</td></tr>
                @endforeach
                <tr class="total"><td>{{ $slip('Total') }} ({{ $item->currency_code }})</td><td class="amount">{{ Labels::money($item->total_amount) }}</td></tr>
            </table>
            <div class="rule"></div>
            <div class="small">
                {{ $slip('Paid by') }}: {{ isset(Labels::PAYMENT_METHOD[$item->payment_method]) ? $slip(Labels::PAYMENT_METHOD[$item->payment_method]) : $item->payment_method }}
                @if ($item->payment_reference) <br>{{ $slip('Reference') }}: {{ $item->payment_reference }}@if ($item->payment_reference_date) ({{ date('d/m/Y', strtotime($item->payment_reference_date)) }})@endif @endif
                <br>{{ $slip('Received by') }}: {{ $item->issued_by_name }}, {{ Labels::time($item->issued_at, $church->timezone, 'd/m/Y H:i') }}
                <br>{{ $slip('Ledger entry') }}: {{ $item->journal_entry_number }}
            </div>
            @if ($footer)
                <div class="rule"></div>
                <div class="center small">{{ $footer }}</div>
            @endif
        </div>
    @endforeach
</div>
