@use('App\Support\Labels')
{{--
    The bar above the slips is for the person printing (their own language).
    The slips are for the givers: they are printed in the church's language
    ($language, from the church's settings), whatever language the teller works in.
    An offering that is shared out between funds prints one line per share, as it
    was posted to the ledger ($shares, from v_receipt_line_shares).
--}}
@php
    $slip = fn (string $text, array $with = []) => __($text, $with, $language);
    $upper = fn (?string $text) => mb_strtoupper((string) $text);
@endphp
<div>
    <div class="bar">
        <span>{{ trans_choice('Print run :number: :count receipt, in envelope order (member number, then name).|Print run :number: :count receipts, in envelope order (member number, then name).', $items->count(), ['number' => $run->run_number]) }}</span>
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    @foreach ($items as $item)
        <div class="slip" data-test="slip" lang="{{ $language }}">
            <div class="church">{{ $upper($church->name) }}</div>
            {{-- the denomination's registered name and logo, the same in every language --}}
            <div class="heading">SEVENTH-DAY ADVENTIST CHURCH</div>
            <img class="logo" src="{{ asset('images/sda-logo.svg') }}" alt="Seventh-day Adventist Church">
            @if ($church->conference) <div class="heading">{{ $upper($church->conference) }}</div> @endif
            @if ($item->is_reprint) <div class="copy">{{ $slip('COPY :number', ['number' => $item->copy_number]) }}</div> @endif

            <table class="about">
                <tr><th>{{ $upper($slip('Receipt #')) }}</th><td>{{ $item->receipt_number }}</td></tr>
                <tr><th>{{ $upper($slip('Name')) }}</th><td>{{ $item->member_number ? $item->member_number.'-' : '' }}{{ $upper($item->giver_name ?: $slip('Loose offering')) }}</td></tr>
                <tr><th>{{ $upper($slip('Paid by')) }}</th><td>{{ $upper(isset(Labels::PAYMENT_METHOD[$item->payment_method]) ? $slip(Labels::PAYMENT_METHOD[$item->payment_method]) : $item->payment_method) }}</td></tr>
                @if ($item->payment_reference) <tr><th>{{ $upper($slip('Reference')) }}</th><td>{{ $item->payment_reference }}</td></tr> @endif
                <tr><th>{{ $upper($slip('Date')) }}</th><td>{{ Labels::receivedAt($item->receipt_date, $item->issued_at, $church->timezone) }}</td></tr>
            </table>

            <div class="title">{{ $upper($slip('How the offerings are shared out')) }}</div>
            <table class="shares">
                <thead><tr><th>{{ $slip('SN.') }}</th><th>{{ $upper($slip('Share')) }}</th><th>{{ $slip('Amount') }}</th></tr></thead>
                <tbody>
                    @foreach ($shares[$item->receipt_id] ?? [] as $share)
                        <tr><td>{{ $loop->iteration }}.</td><td>{{ $upper($share->category_name_local ?: $share->category_name) }}@if ($share->shares_count > 1) {{ (float) $share->percentage }}%@endif</td><td class="amount">{{ Labels::slipMoney($share->amount, $item->currency_code) }}</td></tr>
                    @endforeach
                    <tr><td></td><td>{{ $upper($slip('Total')) }}</td><td class="amount">{{ Labels::slipMoney($item->total_amount, $item->currency_code) }}</td></tr>
                </tbody>
            </table>
            @if ($footer) <div class="footer">{{ $footer }}</div> @endif
        </div>
    @endforeach
</div>
