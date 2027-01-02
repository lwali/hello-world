@use('App\Support\Labels')
@php
    $badge = ['held' => 'badge-amber', 'waiting' => 'badge-amber', 'sending' => 'badge-amber', 'sent' => 'badge-green', 'delivered' => 'badge-green', 'not_delivered' => 'badge-red', 'failed' => 'badge-red', 'cancelled' => 'badge'];
@endphp
<div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="h1">{{ __('Receipt messages') }}</h1>
            <p class="hint">{{ __('Every message written for a receipt and what became of it. Open the receipt to send a message again or to another number.') }}</p>
        </div>
        @if ($canSend && $waiting)
            <button type="button" class="btn" wire:click="sendWaiting" wire:loading.attr="disabled" wire:target="sendWaiting"
                    wire:confirm="{{ trans_choice('Send the :count waiting message now?|Send the :count waiting messages now?', $waiting, ['count' => number_format($waiting)]) }}">
                <span wire:loading.remove wire:target="sendWaiting">{{ __('Send waiting messages now') }} ({{ number_format($waiting) }})</span>
                <span wire:loading wire:target="sendWaiting">{{ __('Sending…') }}</span>
            </button>
        @endif
    </div>

    <x-notice :notice="$notice" />
    @error('database') <p class="error mb-4" role="alert" data-test="refusal">{{ $message }}</p> @enderror

    @if (! $senderRunning)
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert" data-test="sender-off">
            {{ __('The message sender is not running, so messages wait and delivery reports are not read.') }}
            @if ($waiting)
                {{ trans_choice(':count message is waiting.|:count messages are waiting.', $waiting, ['count' => number_format($waiting)]) }}
                <button type="button" class="link" wire:click="showWaiting">{{ __('Show them') }}</button>
            @endif
        </p>
    @endif

    @if ($canWriteMissing)
        {{-- the SMS of receipts that never had one (part 63) --}}
        <details class="card mb-4 text-sm" data-test="missing-sms" @if ($errors->has('database') || $notice) open @endif>
            <summary class="cursor-pointer font-medium">{{ __('SMS for receipts already issued') }}</summary>
            <p class="hint mt-2">{{ __('A receipt issued before SMS became the rule for every giver has no SMS. Choose a date: the SMS is written for every receipt issued on or after it that has none. Voided receipts, givers with SMS switched off and receipts that already have an SMS are left out, so nobody gets one twice.') }}</p>
            <div class="mt-3 flex flex-wrap items-end gap-3">
                <x-input label="Receipts issued from" name="missingFrom" type="date" live />
                @if ($missing)
                    <button type="button" class="btn" wire:click="writeMissing" wire:loading.attr="disabled" wire:target="writeMissing"
                            @disabled($missing->receipts === 0 || ! $missing->has_service)
                            wire:confirm="{{ trans_choice('Write the SMS for :count receipt?|Write the SMS for :count receipts?', $missing->receipts, ['count' => number_format($missing->receipts)]) }}">{{ __('Write the SMS') }}</button>
                @endif
            </div>
            @if ($missing)
                <p class="mt-3" data-test="missing-count">
                    {{ trans_choice(':count receipt has no SMS for its giver.|:count receipts have no SMS for their giver.', $missing->receipts, ['count' => number_format($missing->receipts)]) }}
                    @if ($missing->receipts)
                        {{ trans_choice('It is the receipt of :count person.|They are the receipts of :count people.', $missing->people, ['count' => number_format($missing->people)]) }}
                        {{ __('Each SMS uses one SMS unit or more; the church has :units.', ['units' => number_format((int) $missing->balance)]) }}
                    @endif
                </p>
                @if (! $missing->has_service)
                    <p class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-amber-900" role="alert">{{ __('This church does not have the SMS service yet, so no receipt messages go out by SMS. The platform admin adds it under Churches and subscriptions.') }}</p>
                @endif
            @endif
        </details>
    @endif

    <div class="card">
        <div class="grid gap-3 md:grid-cols-4 lg:grid-cols-6">
            <x-input label="Find" name="query" placeholder="Name, phone or receipt number" live class="md:col-span-2" />
            <x-input label="From date" name="from" type="date" live />
            <x-input label="To date" name="to" type="date" live />
            <x-input label="Status" name="state" :options="Labels::RECEIPT_MESSAGE_STATE" empty="Any" live />
            <x-input label="Sent by" name="channel" :options="Labels::CHANNEL" empty="Any" live />
        </div>

        @if ($states)
            <div class="mt-3 flex flex-wrap gap-2" data-test="states">
                @foreach (Labels::RECEIPT_MESSAGE_STATE as $key => $text)
                    @if ($states[$key] ?? 0)
                        <button type="button" wire:key="s-{{ $key }}" class="{{ $badge[$key] }} {{ $state === $key ? 'ring-2 ring-slate-500' : '' }}" aria-pressed="{{ $state === $key ? 'true' : 'false' }}" wire:click="pick('{{ $key }}')">{{ __($text) }}: {{ number_format($states[$key]) }}</button>
                    @endif
                @endforeach
            </div>
        @endif

        <div class="mt-4 overflow-x-auto">
            <table class="tbl">
                <thead><tr><th>{{ __('Written') }}</th><th>{{ __('Receipt') }}</th><th>{{ __('Sent to') }}</th><th>{{ __('Status') }}</th><th>{{ __('Message') }}</th></tr></thead>
                <tbody>
                    @forelse ($messages as $m)
                        <tr wire:key="m-{{ $m->id }}">
                            <td class="whitespace-nowrap">{{ Labels::time($m->created_at, $tz) }}</td>
                            <td class="whitespace-nowrap"><a class="link" href="{{ route('receipts.show', $m->receipt_id) }}">{{ $m->receipt_number }}</a>
                                @if ($m->event_type === 'receipt_voided') <div class="text-xs text-slate-500">{{ __('about the void') }}</div> @endif</td>
                            <td>
                                @if ($canOpenPeople && $m->audience === 'giver' && $m->subject_person_id) <a class="link" href="{{ route('people.show', $m->subject_person_id) }}">{{ $m->recipient_name }}</a> @else {{ $m->recipient_name }} @endif
                                <div class="text-xs text-slate-500">{{ Labels::of('CHANNEL', $m->channel) }} {{ $m->recipient_address }}</div>
                                @if ($m->audience !== 'giver') <div class="text-xs text-slate-500">{{ __('about the giving of :name', ['name' => $m->giver_name]) }}</div> @endif
                            </td>
                            <td><span class="{{ $badge[$m->state] ?? 'badge' }}">{{ Labels::of('RECEIPT_MESSAGE_STATE', $m->state) }}</span>
                                @if ($m->sent_again) <span class="text-xs text-slate-500">{{ __('sent again') }}</span> @endif
                                @if ($m->delivered_at || $m->sent_at) <div class="text-xs text-slate-500">{{ Labels::time($m->delivered_at ?: $m->sent_at, $tz) }}</div> @endif
                                @if ($m->test_only) <div class="text-xs text-amber-800">{{ __('Test copy: written to a log, no phone got it.') }}</div> @endif
                                @if ($m->state === 'cancelled' && $m->cancelled_reason) <div class="text-xs text-slate-500">{{ $m->cancelled_reason }}</div> @endif
                                @if ($m->last_error && in_array($m->state, ['waiting', 'failed', 'not_delivered'])) <div class="max-w-xs text-xs text-red-800">{{ $m->last_error }}</div> @endif
                                @if ($m->state === 'waiting' && $m->attempts) <div class="text-xs text-slate-500">{{ trans_choice('Tried :count time; it will be tried again.|Tried :count times; it will be tried again.', $m->attempts, ['count' => $m->attempts]) }}</div> @endif
                            </td>
                            <td class="max-w-md text-sm"><details><summary class="cursor-pointer text-slate-600">{{ \Illuminate\Support\Str::limit($m->rendered_body, 60) }}</summary><p class="mt-1 whitespace-pre-line">{{ $m->rendered_body }}</p></details></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-slate-600">{{ __('No message for this choice. A giver gets an SMS where the church has a mobile phone for them, unless it was switched off for them.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $messages->links() }}</div>
    </div>
</div>
