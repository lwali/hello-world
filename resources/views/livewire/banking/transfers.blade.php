@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">Transfers and banking</h1>
        <p class="hint">One person asks to bank cash or to withdraw from the bank, and a second person approves it. Nobody approves what they asked for themselves.</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">What each account holds</h2>
        <table class="tbl mt-2">
            <thead><tr><th>Account</th><th>Kind</th><th class="text-right">Holds ({{ $currency }})</th><th class="text-right">Waiting to leave</th><th></th></tr></thead>
            <tbody>
                @foreach ($accounts as $account)
                    <tr wire:key="a-{{ $account->id }}">
                        <td>{{ $account->name }}</td><td>{{ Labels::MONEY_ACCOUNT_KIND[$account->kind] }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($account->holds) }}</td>
                        <td class="text-right tabular-nums">{{ $account->waiting > 0 ? Labels::money($account->waiting) : '' }}</td>
                        <td class="text-right"><a class="link" href="{{ route('statements', ['account' => $account->id]) }}">Statement</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($canAsk)
        <form wire:submit="ask" class="card mb-4">
            <h2 class="h2">Ask for a transfer</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <x-input label="What" name="kind" :options="Labels::TRANSFER_KIND_ASK" live />
                <x-input label="From" name="fromId" :options="$from" empty="Choose" />
                <x-input label="To" name="toId" :options="$to" empty="Choose" />
                <x-input label="Amount ({{ $currency }})" name="amount" inputmode="decimal" />
                <x-input label="Date" name="transferDate" type="date" />
                <x-input label="Slip or transaction number" name="reference" hint="Needed before it is approved. It can be added after the bank gives it." />
                <x-input label="Note" name="description" class="sm:col-span-2" />
            </div>
            @if ($kind === 'bank_deposit' && $batches->isNotEmpty())
                <fieldset class="mt-3">
                    <legend class="label">Counted batches this deposit carries (they become banked when it is approved)</legend>
                    <div class="mt-1 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                        @foreach ($batches as $batch)
                            <label wire:key="pb-{{ $batch->id }}" class="flex items-center gap-2">
                                <input type="checkbox" value="{{ $batch->id }}" wire:model="batchIds">
                                <span>{{ $batch->label }} <span class="text-slate-500">{{ $batch->batch_number }}, {{ Labels::date($batch->batch_date) }}, {{ Labels::money($batch->counted_total) }}</span></span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @if (! $from || ! $to)
                <p class="error" role="alert">{{ $kind === 'bank_deposit' ? 'A deposit needs a safe or drawer and a bank or mobile money account.' : 'A withdrawal needs a bank or mobile money account and a safe or drawer.' }} The Administrator adds them under Money accounts.</p>
            @endif
            <button type="submit" class="btn mt-3">Ask for the transfer</button>
        </form>
    @endif

    <div class="card mb-4 overflow-x-auto">
        <h2 class="h2">Waiting for approval</h2>
        <table class="tbl mt-2">
            <thead><tr><th>What</th><th>From</th><th>To</th><th>Date</th><th class="text-right">Amount ({{ $currency }})</th><th>Slip number</th><th>Asked by</th><th></th></tr></thead>
            <tbody>
                @forelse ($waiting as $t)
                    <tr wire:key="w-{{ $t->id }}">
                        <td>{{ Labels::TRANSFER_KIND[$t->kind] }}
                            @if ($t->batches > 0) <div class="text-xs text-slate-500">{{ $t->batches }} {{ $t->batches == 1 ? 'batch' : 'batches' }}</div> @endif
                            @if ($t->description) <div class="text-xs text-slate-500">{{ $t->description }}</div> @endif</td>
                        <td>{{ $t->from_name }}</td><td>{{ $t->to_name }}</td>
                        <td class="whitespace-nowrap">{{ Labels::date($t->transfer_date) }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                        <td>{{ $t->reference ?: 'Not given yet' }}</td>
                        <td>{{ $t->requested_by_name }}</td>
                        <td class="whitespace-nowrap text-right">
                            @if ($t->requested_by === $me)
                                <button type="button" class="link" wire:click="show('slip', '{{ $t->id }}')">{{ $t->reference ? 'Change the slip number' : 'Add the slip number' }}</button>
                                <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="withdraw('{{ $t->id }}')" wire:confirm="Withdraw this request? No money moves.">withdraw</button>
                            @elseif ($canApprove)
                                <button type="button" class="btn" wire:click="approve('{{ $t->id }}')"
                                        wire:confirm="Approve moving {{ $currency }} {{ Labels::money($t->amount) }} from {{ $t->from_name }} to {{ $t->to_name }}?">Approve</button>
                                <button type="button" class="btn-light" wire:click="show('refuse', '{{ $t->id }}')">Refuse</button>
                            @else
                                <span class="text-slate-500">Someone else approves it</span>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'refuse:'.$t->id)
                        <tr wire:key="wr-{{ $t->id }}" class="bg-slate-50"><td colspan="8">
                            <form wire:submit="refuse('{{ $t->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why it is refused" name="reason" class="min-w-72 flex-1" />
                                <button type="submit" class="btn">Refuse the transfer</button>
                                <button type="button" class="btn-light" wire:click="show('refuse', '{{ $t->id }}')">Not now</button>
                            </form>
                        </td></tr>
                    @elseif ($open === 'slip:'.$t->id)
                        <tr wire:key="ws-{{ $t->id }}" class="bg-slate-50"><td colspan="8">
                            <form wire:submit="saveSlip('{{ $t->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Slip or transaction number" name="reason" />
                                <button type="submit" class="btn">Save</button>
                                <button type="button" class="btn-light" wire:click="show('slip', '{{ $t->id }}')">Not now</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="8" class="text-slate-600">No transfer is waiting.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($reversals->isNotEmpty())
        <div class="card mb-4 overflow-x-auto">
            <h2 class="h2">Reversals waiting for approval</h2>
            <p class="hint">Approving puts the money back where it came from and frees any batches the deposit carried.</p>
            <table class="tbl mt-2">
                <thead><tr><th>Transfer</th><th>From</th><th>To</th><th class="text-right">Amount ({{ $currency }})</th><th>Asked by</th><th>Why</th><th></th></tr></thead>
                <tbody>
                    @foreach ($reversals as $t)
                        <tr wire:key="r-{{ $t->id }}">
                            <td class="whitespace-nowrap">{{ $t->transfer_number }}<div class="text-xs text-slate-500">{{ Labels::date($t->transfer_date) }}</div></td>
                            <td>{{ $t->from_name }}</td><td>{{ $t->to_name }}</td>
                            <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                            <td>{{ $t->reversal_requested_by_name }}</td><td>{{ $t->reversal_reason }}</td>
                            <td class="whitespace-nowrap text-right">
                                @if ($t->reversal_requested_by === $me)
                                    <button type="button" class="text-xs text-red-700 underline" wire:click="withdrawReversal('{{ $t->reversal_request_id }}')">withdraw</button>
                                @elseif ($canApprove)
                                    <button type="button" class="btn" wire:click="approveReversal('{{ $t->reversal_request_id }}')"
                                            wire:confirm="Reverse {{ $t->transfer_number }}? {{ $currency }} {{ Labels::money($t->amount) }} goes back to {{ $t->from_name }}.">Approve the reversal</button>
                                    <button type="button" class="btn-light" wire:click="show('refuse-reversal', '{{ $t->id }}')">Refuse</button>
                                @else
                                    <span class="text-slate-500">Someone else approves it</span>
                                @endif
                            </td>
                        </tr>
                        @if ($open === 'refuse-reversal:'.$t->id)
                            <tr wire:key="rr-{{ $t->id }}" class="bg-slate-50"><td colspan="7">
                                <form wire:submit="refuseReversal('{{ $t->reversal_request_id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                    <x-input label="Why the reversal is refused" name="reason" class="min-w-72 flex-1" />
                                    <button type="submit" class="btn">Refuse the reversal</button>
                                    <button type="button" class="btn-light" wire:click="show('refuse-reversal', '{{ $t->id }}')">Not now</button>
                                </form>
                            </td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="card overflow-x-auto">
        <h2 class="h2">Decided in the last 90 days</h2>
        <table class="tbl mt-2">
            <thead><tr><th>Transfer</th><th>What</th><th>From</th><th>To</th><th class="text-right">Amount ({{ $currency }})</th><th>Slip number</th><th>State</th><th></th></tr></thead>
            <tbody>
                @forelse ($recent as $t)
                    <tr wire:key="d-{{ $t->id }}">
                        <td class="whitespace-nowrap">{{ $t->transfer_number ?: 'No number' }}<div class="text-xs text-slate-500">{{ Labels::date($t->transfer_date) }}</div></td>
                        <td>{{ Labels::TRANSFER_KIND[$t->kind] }}
                            @if ($t->batches > 0) <div class="text-xs text-slate-500">{{ $t->batches }} {{ $t->batches == 1 ? 'batch' : 'batches' }}</div> @endif</td>
                        <td>{{ $t->from_name }}</td><td>{{ $t->to_name }}</td>
                        <td class="text-right tabular-nums">{{ Labels::money($t->amount) }}</td>
                        <td>{{ $t->reference }}</td>
                        <td><span class="{{ $t->status === 'posted' ? 'badge-green' : ($t->status === 'reversed' ? 'badge-red' : 'badge') }}">{{ Labels::TRANSFER_STATUS[$t->status] }}</span>
                            <div class="text-xs text-slate-500">
                                Asked by {{ $t->requested_by_name }}.
                                @if ($t->status === 'posted' || $t->status === 'reversed') Approved by {{ $t->approved_by_name }}, {{ Labels::time($t->approved_at, $tz) }}. @endif
                                @if ($t->status === 'reversed') Reversed by {{ $t->reversal_decided_by_name }} at the request of {{ $t->reversal_requested_by_name }}: {{ $t->reversal_reason }} @endif
                                @if ($t->status === 'rejected') Refused by {{ $t->decided_by_name }}: {{ $t->decision_note }} @endif
                                @if ($t->status === 'cancelled') Withdrawn{{ $t->decision_note ? ': '.$t->decision_note : '' }}. @endif
                                @if ($t->status === 'posted' && $t->reversal_status === 'pending') A reversal is waiting for approval. @endif
                            </div></td>
                        <td class="whitespace-nowrap text-right">
                            @if ($t->status === 'posted' && $t->reversal_status !== 'pending')
                                <button type="button" class="link" wire:click="show('reverse', '{{ $t->id }}')">Ask to reverse</button>
                            @endif
                        </td>
                    </tr>
                    @if ($open === 'reverse:'.$t->id)
                        <tr wire:key="dv-{{ $t->id }}" class="bg-slate-50"><td colspan="8">
                            <form wire:submit="askReversal('{{ $t->id }}')" class="flex flex-wrap items-end gap-3 py-2">
                                <x-input label="Why {{ $t->transfer_number }} should be reversed" name="reason" class="min-w-72 flex-1" hint="A second person approves the reversal. The transfer stays on record." />
                                <button type="submit" class="btn">Ask for the reversal</button>
                                <button type="button" class="btn-light" wire:click="show('reverse', '{{ $t->id }}')">Not now</button>
                            </form>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="8" class="text-slate-600">No deposit or withdrawal was decided in the last 90 days.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
