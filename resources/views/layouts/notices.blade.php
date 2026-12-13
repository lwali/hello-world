{{--
    The notification bell in the top bar. Everything the frame used to show as
    a strip across the page (low SMS credit, low WhatsApp units, an invoice
    from the platform, membership transfers waiting) is listed here instead, so
    a notice no longer pushes the page down. The list opens over the page.
    Only the "subscription has ended" bar stays on the page: it explains why
    the database refuses what the user enters.
--}}
@php
    $notices = [];

    if ($billing) {
        $notices[] = [
            'key' => 'invoice',
            'tone' => $billing->overdue ? 'bg-red-600' : 'bg-sky-600',
            'text' => $billing->overdue
                ? __('An invoice from the platform is overdue: :currency :amount.', ['currency' => trim($billing->currency_code), 'amount' => number_format((float) $billing->amount_due)])
                : __('An invoice from the platform is waiting: :currency :amount, due :date.', ['currency' => trim($billing->currency_code), 'amount' => number_format((float) $billing->amount_due), 'date' => \App\Support\Labels::day($billing->next_due_on)]),
            'url' => route('billing'),
            'link' => __('See the invoice'),
        ];
    }

    if ($smsCredit && $smsCredit->is_low) {
        $notices[] = [
            'key' => 'sms-low',
            'tone' => 'bg-amber-500',
            'text' => __('SMS credit is low: :count left. Messages stop going out when it reaches zero.', ['count' => number_format($smsCredit->balance)]),
        ];
    }

    if ($whatsappCredit && $whatsappCredit->is_low) {
        $notices[] = [
            'key' => 'whatsapp-low',
            'tone' => 'bg-amber-500',
            'text' => __('WhatsApp units are low: :count left. Ask the platform for more.', ['count' => number_format($whatsappCredit->balance)]),
        ];
    }

    if ($transfersWaiting > 0) {
        $notices[] = [
            'key' => 'transfers',
            'tone' => 'bg-sky-600',
            'text' => trans_choice('A membership transfer is waiting for this church.|:count membership transfers are waiting for this church.', $transfersWaiting, ['count' => $transfersWaiting]),
            'url' => route('member-transfers'),
            'link' => __('See the transfers'),
        ];
    }
@endphp
<details class="relative" data-test="notice-bell">
    <summary class="relative flex cursor-pointer list-none items-center rounded p-1 hover:bg-teal-700 [&::-webkit-details-marker]:hidden"
             aria-label="{{ __('Notifications') }}" title="{{ __('Notifications') }}">
        <svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M6 9a6 6 0 0 1 12 0c0 5 2 6 2 7H4c0-1 2-2 2-7zM10 20a2 2 0 0 0 4 0"/>
        </svg>
        @if ($notices)
            <span class="absolute -right-1 -top-1 rounded-full bg-red-600 px-1.5 text-[10px] font-semibold leading-4 text-white" data-test="notice-count">{{ count($notices) }}</span>
        @endif
    </summary>
    <div class="absolute right-0 z-30 mt-2 w-80 max-w-[90vw] rounded-lg bg-white text-slate-900 shadow-lg ring-1 ring-slate-200" data-test="notice-list">
        <p class="border-b border-slate-200 px-4 py-2 text-sm font-semibold">{{ __('Notifications') }}</p>
        @forelse ($notices as $notice)
            <div class="flex gap-3 border-b border-slate-100 px-4 py-3 text-sm last:border-b-0" role="status" data-test="notice-{{ $notice['key'] }}">
                <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full {{ $notice['tone'] }}" aria-hidden="true"></span>
                <p>
                    {{ $notice['text'] }}
                    @isset($notice['url'])
                        <a href="{{ $notice['url'] }}" class="font-medium text-teal-800 underline">{{ $notice['link'] }}</a>
                    @endisset
                </p>
            </div>
        @empty
            <p class="px-4 py-3 text-sm text-slate-600" data-test="notice-none">{{ __('No notifications.') }}</p>
        @endforelse
    </div>
</details>
<script>
    // The list closes when the user clicks anywhere else or presses Escape.
    (function () {
        const bell = document.querySelector('[data-test="notice-bell"]');
        document.addEventListener('click', (e) => { if (! bell.contains(e.target)) bell.open = false; });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') bell.open = false; });
    })();
</script>
