@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Tellers and approvals') }}</h1>
        <p class="hint">{{ __('What is waiting for a second person. Nobody approves what they asked for themselves.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($approvesCloses)
        <div class="card mb-4 overflow-x-auto" data-test="closes">
            <h2 class="h2">{{ __('Tellers\' Sabbath closes to approve') }}</h2>
            <p class="hint">{{ __('A teller records nothing while their close waits here. Approving it sends the held receipt messages.') }}</p>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Teller') }}</th><th>{{ __('Sabbath') }}</th><th class="text-right">{{ __('Receipts') }}</th><th class="text-right">{{ __('Total') }} ({{ $currency }})</th><th class="text-right">{{ __('Cash expected') }}</th><th class="text-right">{{ __('Cash counted') }}</th><th class="text-right">{{ __('Difference') }}</th><th></th></tr></thead>
                <tbody>
                    @forelse ($closes as $close)
                        <tr wire:key="c-{{ $close->id }}">
                            <td>{{ $close->teller_name }}@if ($close->closed_by !== $close->teller_user_id) <div class="text-xs text-slate-500">{{ __('started by :name', ['name' => $close->closed_by_name]) }}</div> @endif</td>
                            <td class="whitespace-nowrap">{{ Labels::date($close->business_date) }}</td>
                            <td class="text-right tabular-nums">{{ $close->receipts_count }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($close->receipts_total) }}</td>
                            <td class="text-right tabular-nums">{{ $close->expected_cash === null ? '' : Labels::money($close->expected_cash) }}</td>
                            <td class="text-right tabular-nums">{{ $close->counted_cash === null ? '' : Labels::money($close->counted_cash) }}</td>
                            <td class="text-right tabular-nums {{ (float) $close->cash_difference != 0 ? 'font-semibold text-red-700' : '' }}">{{ $close->cash_difference === null ? '' : Labels::money($close->cash_difference) }}
                                @if ($close->difference_note) <div class="text-xs font-normal text-slate-500">{{ $close->difference_note }}</div> @endif</td>
                            <td class="whitespace-nowrap text-right">
                                @if ($me === $close->teller_user_id || $me === $close->closed_by)
                                    <span class="text-slate-500">{{ __('Yours; someone else approves it') }}</span>
                                @else
                                    <button type="button" class="btn" wire:click="approveClose('{{ $close->id }}')"
                                            wire:confirm="{{ __('Approve :teller\'s close for Sabbath :date?', ['teller' => $close->teller_name, 'date' => Labels::date($close->business_date)]) }}">{{ __('Approve the close') }}</button>
                                    <button type="button" class="btn-light" wire:click="startSendBack('{{ $close->id }}')">{{ __('Send back') }}</button>
                                @endif
                            </td>
                        </tr>
                        @if ($sendingBack === $close->id)
                            <tr wire:key="cr-{{ $close->id }}" class="bg-slate-50"><td colspan="8">
                                <form wire:submit="sendBackClose" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="Why it is sent back" name="sendBackReason" class="min-w-72 flex-1" />
                                    <button type="submit" class="btn">{{ __('Send the close back') }}</button>
                                    <button type="button" class="btn-light" wire:click="startSendBack('{{ $close->id }}')">{{ __('Not now') }}</button>
                                </form>
                            </td></tr>
                        @endif
                    @empty
                        <tr><td colspan="8" class="text-slate-600">{{ __('No Sabbath close is waiting.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif

    @if ($approvesHandovers)
        <div class="card mb-4 overflow-x-auto">
            <h2 class="h2">{{ __('Cash hand-overs to receive') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Teller') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th>{{ __('Day') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th></th></tr></thead>
                <tbody>
                    @forelse ($handovers as $handover)
                        <tr wire:key="h-{{ $handover->id }}">
                            <td>{{ $handover->teller_name }}</td><td>{{ $handover->from_name }}</td><td>{{ $handover->to_name }}</td>
                            <td class="whitespace-nowrap">{{ Labels::date($handover->transfer_date) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($handover->amount) }}</td>
                            <td class="whitespace-nowrap text-right">
                                @if ($handover->requested_by === $me)
                                    <span class="text-slate-500">{{ __('You asked for it; someone else receives it') }}</span>
                                @else
                                    <button type="button" class="btn" wire:click="approveHandover('{{ $handover->id }}')"
                                            wire:confirm="{{ __('You counted and received :amount from :teller?', ['amount' => $currency.' '.Labels::money($handover->amount), 'teller' => $handover->teller_name]) }}">{{ __('I have received the cash') }}</button>
                                    <button type="button" class="btn-light" wire:click="startRefusal('{{ $handover->id }}')">{{ __('Refuse') }}</button>
                                @endif
                            </td>
                        </tr>
                        @if ($refusing === $handover->id)
                            <tr wire:key="hr-{{ $handover->id }}" class="bg-slate-50"><td colspan="6">
                                <form wire:submit="refuseHandover" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="Why it is refused" name="refuseReason" class="min-w-72 flex-1" />
                                    <button type="submit" class="btn">{{ __('Refuse the hand-over') }}</button>
                                    <button type="button" class="btn-light" wire:click="startRefusal('{{ $handover->id }}')">{{ __('Not now') }}</button>
                                </form>
                            </td></tr>
                        @endif
                    @empty
                        <tr><td colspan="6" class="text-slate-600">{{ __('No hand-over is waiting.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif

    @if ($decidesVoids)
        <div class="card mb-4 overflow-x-auto">
            <h2 class="h2">{{ __('Receipt voids to decide') }}</h2>
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Giver') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th><th>{{ __('Asked by') }}</th><th>{{ __('Why') }}</th><th></th></tr></thead>
                <tbody>
                    @forelse ($voids as $void)
                        <tr wire:key="v-{{ $void->id }}">
                            <td class="whitespace-nowrap"><a class="link" href="{{ route('receipts.show', $void->id) }}">{{ $void->receipt_number }}</a>
                                <div class="text-xs text-slate-500">{{ Labels::date($void->receipt_date) }}</div></td>
                            <td>{{ Labels::giver($void) }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($void->total_amount) }}</td>
                            <td>{{ $void->asked_by }}</td>
                            <td>{{ $void->void_reason }}</td>
                            <td class="text-right"><a class="link" href="{{ route('receipts.show', $void->id) }}">{{ $void->void_requested_by === $me ? __('You asked for it') : __('Open to decide') }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-slate-600">{{ __('No void is waiting.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif

    @if ($supervises)
        <div class="grid gap-4 lg:grid-cols-2">
            <div class="card overflow-x-auto">
                <h2 class="h2">{{ __('Tellers\' Sabbath closes not approved') }}</h2>
                <p class="hint">{{ __('A Sabbath\'s report cannot be closed until each of these is closed by the teller and approved.') }}</p>
                <table class="tbl mt-2">
                    <thead><tr><th>{{ __('Teller') }}</th><th>{{ __('Sabbath') }}</th><th class="text-right">{{ __('Receipts not in an approved close') }}</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($openDays as $day)
                            <tr wire:key="d-{{ $day->teller_user_id }}-{{ $day->business_date }}">
                                <td>{{ $day->teller_name }}</td><td class="whitespace-nowrap">{{ Labels::date($day->business_date) }}</td>
                                <td class="text-right tabular-nums">{{ $day->receipts_not_closed }}</td>
                                <td class="text-right"><a class="link" href="{{ route('teller-day', ['teller' => $day->teller_user_id === $me ? null : $day->teller_user_id]) }}">{{ __('Open the close') }}</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-slate-600">{{ __('Every teller\'s Sabbath close is approved.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="space-y-4">
                <div class="card overflow-x-auto">
                    <h2 class="h2">{{ __('Batches not counted') }}</h2>
                    <table class="tbl mt-2">
                        <tbody>
                            @forelse ($openBatches as $batch)
                                <tr wire:key="b-{{ $batch->id }}"><td>{{ $batch->label }}</td><td class="whitespace-nowrap">{{ Labels::date($batch->batch_date) }}</td><td>{{ $batch->drawer }}</td></tr>
                            @empty
                                <tr><td class="text-slate-600">{{ __('Every batch is counted.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    @if ($openBatches->isNotEmpty()) <p class="mt-2 text-sm"><a class="link" href="{{ route('batches.index') }}">{{ __('Go to the batches') }}</a></p> @endif
                </div>

                <div class="card overflow-x-auto">
                    <h2 class="h2">{{ __('Cash in the tellers\' drawers') }}</h2>
                    <table class="tbl mt-2">
                        <thead><tr><th>{{ __('Drawer') }}</th><th>{{ __('Teller') }}</th><th class="text-right">{{ __('Holds') }} ({{ $currency }})</th></tr></thead>
                        <tbody>
                            @foreach ($drawers as $drawer)
                                <tr><td>{{ $drawer->name }}</td><td>{{ $drawer->teller_name ?: __('Nobody yet') }}</td><td class="text-right tabular-nums">{{ Labels::money($drawer->balance) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif
</div>
