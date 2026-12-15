@use('App\Support\Labels')
{{-- The code or number of a payment that is not cash. Shared by the Issue a receipt and Quick receipt screens. --}}
@if ($method !== 'cash')
    <div class="grid gap-3 md:grid-cols-4">
        <x-input label="{{ $method === 'mobile_money' ? __('Transaction code') : ($method === 'cheque' ? __('Cheque number') : __('Slip or transfer reference')) }}" name="reference" class="md:col-span-2" />
        <x-input label="Date on the slip (if another day)" name="referenceDate" type="date" />
    </div>
@endif
