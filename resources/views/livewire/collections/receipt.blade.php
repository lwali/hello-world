@use('App\Support\Labels')
<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm"><a class="link" href="{{ route('receipts.index') }}">{{ __('Receipts') }}</a></p>
            <h1 class="h1">{{ __('Receipt :number', ['number' => $receipt->receipt_number]) }}
                <span class="{{ ['issued' => 'badge-green', 'void_requested' => 'badge-amber', 'voided' => 'badge-red'][$receipt->status] ?? 'badge' }} align-middle" data-test="status">{{ Labels::of('RECEIPT_STATUS', $receipt->status) }}</span>
            </h1>
        </div>
        @if ($receipt->status === 'voided' && $canIssue)
            <a class="btn" href="{{ route('receipts.create', ['from' => $receipt->id]) }}">{{ __('Issue the corrected receipt') }}</a>
        @endif
    </div>

    <x-notice :notice="$notice" />

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="card lg:col-span-2">
            <dl class="grid gap-x-6 gap-y-3 text-sm md:grid-cols-3">
                <div><dt class="text-slate-500">{{ __('Giver') }}</dt>
                    <dd>@if ($receipt->person_id) <a class="link" href="{{ route('people.show', $receipt->person_id) }}">{{ Labels::giver($receipt) }}</a> @else {{ Labels::giver($receipt) }} @endif
                        @if ($receipt->is_provisional) <span class="badge-amber">{{ __('Visitor, to confirm') }}</span> @endif</dd></div>
                <div><dt class="text-slate-500">{{ __('Date received') }}</dt><dd>{{ Labels::date($receipt->receipt_date) }}</dd></div>
                <div><dt class="text-slate-500">{{ __('Reported on Sabbath') }}</dt><dd>{{ Labels::date($receipt->report_date) }}</dd></div>
                <div><dt class="text-slate-500">{{ __('Paid by') }}</dt><dd>{{ Labels::of('PAYMENT_METHOD', $receipt->payment_method) }}</dd></div>
                <div><dt class="text-slate-500">{{ __('Received into') }}</dt><dd>{{ $receipt->account_name }}</dd></div>
                <div><dt class="text-slate-500">{{ __('Collection batch') }}</dt><dd>{{ $receipt->batch_name ?: __('None') }} @if ($receipt->batch_status) <span class="badge">{{ Labels::of('BATCH_STATUS', $receipt->batch_status) }}</span> @endif</dd></div>
                @if ($receipt->payment_reference)
                    <div><dt class="text-slate-500">{{ __('Reference') }}</dt><dd>{{ $receipt->payment_reference }} @if ($receipt->payment_reference_date) ({{ Labels::date($receipt->payment_reference_date) }}) @endif</dd></div>
                @endif
                <div><dt class="text-slate-500">{{ __('Issued by') }}</dt><dd>{{ $receipt->issued_by_name }}, {{ Labels::time($receipt->issued_at, $tz) }}</dd></div>
                <div><dt class="text-slate-500">{{ __('Ledger entry') }}</dt><dd>{{ $receipt->entry_number }}</dd></div>
                @if ($receipt->notes) <div class="md:col-span-3"><dt class="text-slate-500">{{ __('Note') }}</dt><dd>{{ $receipt->notes }}</dd></div> @endif
            </dl>

            <table class="tbl mt-4">
                <thead><tr><th>{{ __('For') }}</th><th>{{ __('Towards a pledge') }}</th><th class="text-right">{{ __('Amount') }} ({{ $currency }})</th></tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr><td>{{ $line->name }}@if ($line->name_local) / {{ $line->name_local }}@endif</td><td>{{ $line->campaign }}</td><td class="text-right tabular-nums">{{ Labels::money($line->amount) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td colspan="2" class="font-semibold">{{ __('Total') }}</td><td class="text-right font-semibold tabular-nums {{ $receipt->status === 'voided' ? 'line-through' : '' }}">{{ Labels::money($receipt->total_amount) }}</td></tr></tfoot>
            </table>
        </div>

        {{-- steps --}}
        <div class="space-y-4">
            @if ($receipt->status !== 'issued' || $canAskVoid)
                <div class="card space-y-3">
                    <h2 class="h2">{{ __('Void') }}</h2>
                    @if ($receipt->status === 'issued' && $receipt->void_rejected_at)
                        <p class="text-sm text-slate-700">{{ __('A void was refused by :name: :reason', ['name' => $receipt->void_rejected_by_name, 'reason' => $receipt->void_rejection_reason]) }}</p>
                    @endif
                    @if ($receipt->status === 'void_requested')
                        <p class="text-sm">{{ __(':name asked to void this receipt:', ['name' => $receipt->void_requested_by_name]) }} <strong>{{ $receipt->void_reason }}</strong></p>
                        @if ($canDecideVoid && ! $askedByMe)
                            <button type="button" class="btn" wire:click="approveVoid" wire:confirm="{{ __('Void receipt :number? It is reversed in the ledger and cannot be brought back.', ['number' => $receipt->receipt_number]) }}">{{ __('Approve the void') }}</button>
                            <form wire:submit="rejectVoid" class="space-y-2 border-t border-slate-200 pt-3">
                                <x-input label="Or refuse it, and say why" name="rejectReason" />
                                <button type="submit" class="btn-light">{{ __('Refuse the void') }}</button>
                            </form>
                        @elseif ($askedByMe)
                            <p class="hint">{{ __('You asked for this void, so a different person has to decide it: the Treasurer, the Assistant Treasurer or an Elder.') }}</p>
                        @else
                            <p class="hint">{{ __('Waiting for the Treasurer, the Assistant Treasurer or an Elder to decide.') }}</p>
                        @endif
                    @elseif ($receipt->status === 'voided')
                        <p class="text-sm">{{ __('Voided by :name on :date, asked for by :asker:', ['name' => $receipt->voided_by_name, 'date' => Labels::time($receipt->voided_at, $tz, 'j M Y'), 'asker' => $receipt->void_requested_by_name]) }} <strong>{{ $receipt->void_reason }}</strong></p>
                    @elseif ($canAskVoid)
                        <form wire:submit="requestVoid" class="space-y-2">
                            <x-input label="Why this receipt is wrong" name="voidReason" hint="A second person approves the void. Then issue the corrected receipt." />
                            <button type="submit" class="btn-danger">{{ __('Ask for a void') }}</button>
                        </form>
                    @endif
                </div>
            @endif

            @if ($canPrint || $prints->isNotEmpty())
                <div class="card space-y-3">
                    <h2 class="h2">{{ __('Paper receipt') }}</h2>
                    @foreach ($prints as $print)
                        <p class="text-sm">
                            <a class="link" href="{{ route('receipts.print', $print->run_id) }}" target="_blank" rel="noopener">{{ $print->copy_number == 1 ? __('Original') : __('Copy :number', ['number' => $print->copy_number]) }}</a>
                            <span class="text-slate-500">{{ $print->full_name }}, {{ Labels::time($print->printed_at, $tz, 'j M Y') }}@if ($print->reason): {{ $print->reason }}@endif</span>
                        </p>
                    @endforeach
                    @if ($printUrl)
                        <a class="btn" href="{{ $printUrl }}" target="_blank" rel="noopener">{{ __('Open the paper receipt') }}</a>
                    @elseif ($canPrint)
                        <form wire:submit="printCopy" class="space-y-2">
                            @if ($prints->isNotEmpty())
                                <x-input label="Why another copy is needed" name="printReason" />
                            @endif
                            <button type="submit" class="btn-light">{{ $prints->isEmpty() ? __('Print') : __('Print another copy') }}</button>
                        </form>
                    @endif
                </div>
            @endif

            @if ($canMove)
                <form wire:submit="move" class="card space-y-3">
                    <h2 class="h2">{{ __('Move to another Sabbath') }}</h2>
                    <p class="hint">{{ __('Both Sabbaths must still be open.') }}</p>
                    <x-input label="Sabbath to report it on" name="newSabbath" type="date" />
                    <x-input label="Why" name="moveReason" />
                    <button type="submit" class="btn-light">{{ __('Move the receipt') }}</button>
                </form>
            @endif
        </div>
    </div>

    <div class="card mt-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="h2">{{ __('Messages') }}</h2>
            @if ($canSend && $messages->where('status', 'held')->isNotEmpty())
                <button type="button" class="btn-light" wire:click="sendNow">{{ __('Send now, without waiting for the day close') }}</button>
            @endif
        </div>
        @if ($messages->isEmpty())
            <p class="hint mt-2">{{ __('No message was written for this receipt: the giver has not asked for messages and no parent or guardian is to be told.') }}</p>
        @else
            <table class="tbl mt-2">
                <thead><tr><th>{{ __('Sent to') }}</th><th>{{ __('Message') }}</th><th>{{ __('State') }}</th><th></th></tr></thead>
                <tbody>
                    @foreach ($messages as $message)
                        <tr wire:key="m-{{ $message->id }}">
                            <td class="whitespace-nowrap">{{ $message->recipient_name }}
                                <div class="text-xs text-slate-500">{{ Labels::of('CHANNEL', $message->channel) }} {{ $message->recipient_address }}</div>
                                <div class="text-xs text-slate-500">{{ $message->audience === 'giver' ? __('The giver') : __('Parent, guardian or contact') }}@if ($message->resend_of) · {{ __('sent again') }} @endif</div></td>
                            <td class="whitespace-pre-line">{{ $message->rendered_body }}</td>
                            <td><span class="{{ in_array($message->status, ['sent', 'delivered']) ? 'badge-green' : (in_array($message->status, ['failed', 'cancelled']) ? 'badge-red' : 'badge-amber') }}">{{ Labels::of('MESSAGE_STATUS', $message->status) }}</span>
                                @if ($message->cancelled_reason) <div class="text-xs text-slate-500">{{ $message->cancelled_reason }}</div> @endif
                                @if ($message->delivery_status === 'not_delivered') <span class="badge-red">{{ __('Not delivered') }}</span> @endif
                                @if ($message->status === 'delivered' && $message->delivered_at) <div class="text-xs text-slate-500">{{ Labels::time($message->delivered_at, $tz) }}</div> @endif
                                @if (($message->status === 'failed' || $message->delivery_status === 'not_delivered') && $message->last_error) <div class="text-xs text-slate-500">{{ $message->last_error }}</div> @endif</td>
                            <td class="text-right">
                                @if ($canResend && (in_array($message->status, ['sent', 'delivered']) || ($message->status === 'failed' && $message->attempts >= 5)))
                                    @if ($resending === $message->id)
                                        <form wire:submit="resend" class="flex items-end gap-2">
                                            <x-input label="Send it to" name="resendAddress" />
                                            <button type="submit" class="btn-light">{{ __('Send again') }}</button>
                                        </form>
                                    @else
                                        <button type="button" class="link" wire:click="startResend('{{ $message->id }}')">{{ __('Send again') }}</button>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    @if ($trail->isNotEmpty() || $moves->isNotEmpty())
        <div class="card mt-4">
            <h2 class="h2">{{ __('What happened to it') }}</h2>
            <ul class="mt-2 space-y-1 text-sm">
                @foreach ($trail as $step)
                    <li>{{ Labels::time($step->acted_at, $tz, 'j M Y') }} · {{ $step->full_name }}: {{ $step->action === 'voided' ? __('Void approved:').' ' : '' }}{{ $step->comment }}</li>
                @endforeach
                @foreach ($moves as $move)
                    <li>{{ Labels::time($move->moved_at, $tz, 'j M Y') }} · {{ __(':name moved it from Sabbath :from to :to: :reason', ['name' => $move->full_name, 'from' => Labels::date($move->old_report_date), 'to' => Labels::date($move->new_report_date), 'reason' => $move->reason]) }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
