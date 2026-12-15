@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Collection batches') }}</h1>
        <p class="hint">{{ __('Receipts go by themselves into one batch for each reporting Sabbath and cash drawer. Two people count its cash against its cash receipts; a counted batch takes no more receipts.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($canOpen)
        <form wire:submit="open" class="card mb-4">
            <h2 class="h2">{{ __('Open a batch') }}</h2>
            <p class="hint">{{ __('Only for a collection you want to count apart. Choose it on the receipt screen for each of its receipts.') }}</p>
            <div class="mt-3 flex flex-wrap items-end gap-3">
                <x-input label="Name" name="label" placeholder="{{ __('Sabbath 12 Dec, divine service') }}" class="min-w-64 flex-1" />
                <x-input label="Date" name="batchDate" type="date" />
                <x-input label="Cash drawer" name="drawerId" :options="$drawers" />
                <button type="submit" class="btn">{{ __('Open the batch') }}</button>
            </div>
            @unless ($drawers)
                <p class="error" role="alert">{{ __('You have no cash drawer in your name. Ask the Administrator to name you for a drawer under Money accounts.') }}</p>
            @endunless
        </form>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('Batch') }}</th><th>{{ __('Date') }}</th><th>{{ __('Drawer') }}</th><th class="text-right">{{ __('Receipts') }}</th><th class="text-right">{{ __('Cash') }} ({{ $currency }})</th><th class="text-right">{{ __('Not cash') }}</th><th>{{ __('State') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($batches as $batch)
                    <tr wire:key="b-{{ $batch->id }}">
                        <td>{{ $batch->label }} @if ($batch->batch_number) <span class="text-slate-500">{{ $batch->batch_number }}</span> @endif
                            <div class="text-xs text-slate-500">{{ __('Opened by :name', ['name' => $batch->opened_by]) }}</div></td>
                        <td class="whitespace-nowrap">{{ Labels::date($batch->batch_date) }}</td>
                        <td>{{ $batch->drawer }}</td>
                        <td class="text-right tabular-nums">{{ $batch->receipts }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($batch->cash) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($batch->non_cash) }}</td>
                        <td><span class="{{ $batch->status === 'open' ? 'badge-amber' : 'badge-green' }}">{{ Labels::of('BATCH_STATUS', $batch->status) }}</span>
                            @if ($batch->status !== 'open')
                                <div class="text-xs text-slate-500">{{ __(':amount by :first and :second, :time', ['amount' => Labels::money($batch->counted_total), 'first' => $batch->counter_1, 'second' => $batch->counter_2, 'time' => Labels::time($batch->counted_at, $tz)]) }}</div>
                            @elseif ($batch->waiting > 0)
                                <div class="text-xs text-slate-500">{{ __(':count waiting for a void decision (still counted as cash held)', ['count' => $batch->waiting]) }}</div>
                            @endif</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($batch->status === 'open')
                                @if ($canCount) <button type="button" class="link" wire:click="count('{{ $batch->id }}')">{{ __('Count') }}</button> @endif
                                @if ($batch->receipts == 0 && $canOpen) <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="remove('{{ $batch->id }}')">{{ __('remove') }}</button> @endif
                            @endif
                        </td>
                    </tr>
                    @if ($counting === $batch->id)
                        <tr wire:key="c-{{ $batch->id }}" class="bg-slate-50">
                            <td colspan="8">
                                <form wire:submit="close" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="{{ __('Cash counted') }} ({{ $currency }})" name="counted" inputmode="decimal" hint="It must equal the batch's cash receipts" />
                                    <x-input label="Counted with" name="counter2" :options="$staff" empty="Choose the second counter" />
                                    <button type="submit" class="btn">{{ __('Record the count and close the batch') }}</button>
                                    <button type="button" class="btn-light" wire:click="count('{{ $batch->id }}')">{{ __('Not now') }}</button>
                                </form>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="8" class="text-slate-600">{{ __('No batch is open and none was counted in the last two weeks.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
