@use('App\Support\Labels')
<div class="space-y-4">
    <section class="card">
        <p class="text-sm text-slate-600">{{ __('Given in :year', ['year' => $year]) }}</p>
        <p class="mt-1 text-3xl font-semibold tabular-nums text-teal-900" data-test="year-total">{{ Labels::money($statement['total']['amount']) }} <span class="text-base font-normal text-slate-600">{{ $frame->currency_code }}</span></p>
        <p class="text-sm text-slate-600">{{ trans_choice(':count receipt|:count receipts', $statement['total']['receipts'], ['count' => $statement['total']['receipts']]) }}</p>
        @if ($statement['by_category'])
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach ($statement['by_category'] as $row)
                    <li class="flex justify-between gap-3 py-1.5"><span>{{ Labels::local(__($row['category']), $row['category_local']) }}</span><span class="tabular-nums">{{ Labels::money($row['total']) }}</span></li>
                @endforeach
            </ul>
        @endif
        <div class="mt-4 flex gap-2">
            <a class="btn flex-1" href="{{ route('member.give') }}">{{ __('Tell the office what I gave') }}</a>
            <a class="btn-light flex-1" href="{{ route('member.giving') }}">{{ __('My statement') }}</a>
        </div>
    </section>

    @if ($frame->pending_collections > 0)
        <a href="{{ route('member.give') }}" class="card block border-l-4 border-amber-400" data-test="pending">
            <p class="font-medium">{{ trans_choice(':count gift is waiting for a teller|:count gifts are waiting for a teller', $frame->pending_collections, ['count' => $frame->pending_collections]) }}</p>
            <p class="text-sm text-slate-600">{{ __('The receipt follows once a teller has checked that the money arrived.') }}</p>
        </a>
    @endif

    @if ($frame->unread_messages > 0)
        <a href="{{ route('member.chat') }}" class="card block border-l-4 border-teal-600">
            <p class="font-medium">{{ trans_choice(':count new message from the treasury office|:count new messages from the treasury office', $frame->unread_messages, ['count' => $frame->unread_messages]) }}</p>
        </a>
    @endif

    <section class="card">
        <h2 class="h2">{{ __('Latest receipts') }}</h2>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($receipts as $receipt)
                <li class="flex items-center justify-between gap-3 py-2" wire:key="r-{{ $receipt->receipt_id }}">
                    <span>{{ $receipt->receipt_number }}<span class="block text-xs text-slate-500">{{ Labels::date($receipt->receipt_date) }} · {{ Labels::of('PAYMENT_METHOD', $receipt->payment_method) }}</span></span>
                    <span class="text-right tabular-nums {{ $receipt->status === 'voided' ? 'text-slate-400 line-through' : '' }}">{{ Labels::money($receipt->total_amount) }}
                        @if ($receipt->status === 'voided') <span class="badge-red block no-underline">{{ __('Voided') }}</span> @endif</span>
                </li>
            @empty
                <li class="py-2 text-slate-600">{{ __('No receipt in your name yet.') }}</li>
            @endforelse
        </ul>
    </section>

    @if ($pledges->isNotEmpty())
        <section class="card">
            <h2 class="h2">{{ __('My pledges') }}</h2>
            <ul class="mt-2 space-y-3 text-sm">
                @foreach ($pledges as $pledge)
                    @php $share = $pledge->pledged > 0 ? min(100, round(100 * $pledge->paid / $pledge->pledged)) : 0; @endphp
                    <li wire:key="p-{{ $pledge->pledge_id }}">
                        <div class="flex justify-between gap-3"><span class="font-medium">{{ $pledge->campaign }}</span><span class="tabular-nums">{{ Labels::money($pledge->paid) }} / {{ Labels::money($pledge->pledged) }}</span></div>
                        <div class="mt-1 h-2 rounded bg-slate-100" role="img" aria-label="{{ __(':percent% given', ['percent' => $share]) }}"><div class="h-2 rounded bg-teal-600" style="width: {{ $share }}%"></div></div>
                    </li>
                @endforeach
            </ul>
            <a class="link mt-3 inline-block text-sm" href="{{ route('member.pledges') }}">{{ __('See my pledges') }}</a>
        </section>
    @endif
</div>
