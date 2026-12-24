@use('App\Support\Labels')
{{-- What this teller issued last, and the receipt just issued. Shared by the Issue a receipt and Quick receipt screens. --}}
<div class="card px-3 py-2" data-test="recent">
    <div class="mb-1 flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
        @if ($last)
            <h2 class="sr-only">{{ __('Your last receipts') }}</h2>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm font-medium text-teal-900" role="status" data-test="issued">
                <span>
                    ✓ {!! __('Receipt :number was issued to :giver for :amount.', [
                        'number' => '<a class="link font-semibold" tabindex="-1" href="'.e(route('receipts.show', $last['id'])).'">'.e($last['number']).'</a>',
                        'giver' => e($last['giver']), 'amount' => e($currency.' '.Labels::money($last['total'])),
                    ]) !!}
                </span>
                @if ($last['held'] > 0)
                    <button type="button" class="btn-light px-2 py-0 text-xs" wire:click="sendNow" tabindex="-1"
                            title="{{ trans_choice(':count message is held until you close your day.|:count messages are held until you close your day.', $last['held']) }}">{{ __('Send now') }}</button>
                @endif
                @if ($last['print'] ?? null)
                    <a class="btn px-2 py-0 text-xs" href="{{ $last['print'] }}" target="_blank" rel="noopener" tabindex="-1">{{ __('Open the paper receipt') }}</a>
                @elseif ($canPrint)
                    <button type="button" class="btn-light px-2 py-0 text-xs" wire:click="printLast" tabindex="-1">{{ __('Print a paper receipt') }}</button>
                @endif
            </div>
        @else
            <h2 class="label mb-0">{{ __('Your last receipts') }}</h2>
        @endif
        <a class="link text-sm" href="{{ route('receipts.index') }}" tabindex="-1">{{ __('All receipts') }}</a>
    </div>
    @if ($recent)
        <table class="tbl [&_td]:py-0.5 [&_th]:py-0.5">
            <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Date') }}</th><th>{{ __('Giver') }}</th><th>{{ __('What it is for') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th></tr></thead>
            <tbody>
                @foreach ($recent as $r)
                    <tr wire:key="recent-{{ $r->id }}" @class(['text-slate-400 line-through' => $r->status === 'voided', 'bg-teal-50' => ($last['id'] ?? null) === $r->id])>
                        <td class="whitespace-nowrap">
                            <a class="link" href="{{ route('receipts.show', $r->id) }}" tabindex="-1">{{ $r->receipt_number }}</a>
                            @if ($r->status !== 'issued') <span class="badge-amber no-underline">{{ __(Labels::RECEIPT_STATUS[$r->status] ?? $r->status) }}</span> @endif
                        </td>
                        <td class="whitespace-nowrap">{{ Labels::date($r->receipt_date) }}</td>
                        <td class="max-w-48 truncate whitespace-nowrap">{{ $r->first_name ? Labels::name($r) : ($r->payer_name ?: __('No name (loose offering)')) }}</td>
                        <td class="max-w-xs truncate text-slate-600" title="{{ $r->lines }}">{{ $r->lines }}</td>
                        <td class="whitespace-nowrap text-right font-semibold tabular-nums">{{ Labels::money($r->total_amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="hint">{{ __('You have not issued a receipt yet.') }}</p>
    @endif
</div>
