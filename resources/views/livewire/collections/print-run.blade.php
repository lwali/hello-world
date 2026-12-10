@use('App\Support\Labels')
<div>
    <div class="bar">
        <span>Print run {{ $run->run_number }}: {{ $items->count() }} {{ $items->count() === 1 ? 'receipt' : 'receipts' }}, in envelope order (member number, then name).</span>
        <button type="button" onclick="window.print()">Print</button>
    </div>

    @foreach ($items as $item)
        @php
            // one line of text per receipt line, as the database wrote it: "Zaka 25,000.00"
            $lines = array_filter(array_map('trim', preg_split('/\R/', (string) $item->lines)));
        @endphp
        <div class="slip" data-test="slip">
            <div class="center">
                <div class="church">{{ $church->name }}</div>
                @if ($church->conference) <div class="small">{{ $church->conference }}</div> @endif
                @if ($church->phone) <div class="small">{{ $church->phone }}</div> @endif
            </div>
            @if ($item->is_reprint) <div class="copy">COPY / NAKALA {{ $item->copy_number }}</div> @endif
            <div class="rule"></div>
            <table>
                <tr><td>Receipt / Risiti</td><td class="amount"><strong>{{ $item->receipt_number }}</strong></td></tr>
                <tr><td>Date / Tarehe</td><td class="amount">{{ date('d/m/Y', strtotime($item->receipt_date)) }}</td></tr>
                <tr><td>Sabbath / Sabato</td><td class="amount">{{ date('d/m/Y', strtotime($item->report_date)) }}</td></tr>
            </table>
            <div class="rule"></div>
            <div><strong>{{ $item->giver_name ?: 'Loose offering / Sadaka ya wazi' }}</strong></div>
            @if ($item->member_number) <div class="small">Member no. / Namba ya mshiriki: {{ $item->member_number }}</div> @endif
            <div class="rule"></div>
            <table>
                @foreach ($lines as $line)
                    @php
                        $at = strrpos($line, ' ');
                    @endphp
                    <tr><td>{{ $at === false ? $line : substr($line, 0, $at) }}</td><td class="amount">{{ $at === false ? '' : substr($line, $at + 1) }}</td></tr>
                @endforeach
                <tr class="total"><td>Total / Jumla ({{ $item->currency_code }})</td><td class="amount">{{ Labels::money($item->total_amount) }}</td></tr>
            </table>
            <div class="rule"></div>
            <div class="small">
                Paid by / Malipo: {{ Labels::PAYMENT_METHOD[$item->payment_method] ?? $item->payment_method }}
                @if ($item->payment_reference) <br>Ref: {{ $item->payment_reference }}@if ($item->payment_reference_date) ({{ date('d/m/Y', strtotime($item->payment_reference_date)) }})@endif @endif
                <br>Received by / Amepokea: {{ $item->issued_by_name }}, {{ Labels::time($item->issued_at, $church->timezone, 'd/m/Y H:i') }}
                <br>Ledger / Leja: {{ $item->journal_entry_number }}
            </div>
            @if ($footer)
                <div class="rule"></div>
                <div class="center small">{{ $footer }}</div>
            @endif
        </div>
    @endforeach
</div>
