@use('App\Support\Labels')
@use('App\Livewire\Settings\Messages')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('Message wording') }}</h1>
        <p class="hint">{{ __('What givers, parents and guardians are sent when a receipt is issued. The built-in wording is used until the church writes its own.') }}
            {{ __('A change is used for messages written from now on; a message already held or sent keeps its text.') }}</p>
        <p class="hint mt-1">{{ $sendMode === 'immediate' ? __('Messages go out as soon as a receipt is issued.') : __('Messages go out when the teller\'s Sabbath close is approved.') }} {{ __('That is chosen under Church settings.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($whatsapp->isNotEmpty())
        <section class="card mb-4" data-test="whatsapp-wordings">
            <h2 class="h2">{{ __('On WhatsApp') }}</h2>
            <p class="hint mb-2">{{ __('WhatsApp approves a wording before it may be used, and every church sends from the platform\'s number, so the WhatsApp wording is the platform\'s and cannot be changed here. The church\'s name is filled in.') }}</p>
            <ul class="space-y-2 text-sm">
                @foreach ($whatsapp as $wording)
                    <li wire:key="wa-{{ $wording->id }}"><span class="text-slate-600">{{ Labels::of('MESSAGE_EVENT', $wording->event_type) }}, {{ lcfirst(Labels::of('MESSAGE_AUDIENCE', $wording->audience)) }}, {{ Labels::of('LANGUAGE', $wording->language) }}:</span><br>{{ $wording->body }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($editing)
        @php
            $open = $wordings[$editing];
        @endphp
        <form wire:submit="save" class="card mb-4 space-y-4">
            <h2 class="h2">{{ Labels::of('MESSAGE_EVENT', $open->event_type) }}: {{ __(':channel in :language to :audience', ['channel' => Labels::of('CHANNEL', $open->channel), 'language' => Labels::of('LANGUAGE', $open->language), 'audience' => lcfirst(Labels::of('MESSAGE_AUDIENCE', $open->audience))]) }}</h2>
            <div class="grid gap-4 lg:grid-cols-2">
                <div class="space-y-3">
                    @if ($open->channel === 'email') <x-input label="Subject" name="subject" /> @endif
                    <div>
                        <label for="f-body" class="label">{{ __('Wording') }}</label>
                        <textarea id="f-body" class="field-sm" rows="6" wire:model.live.debounce.400ms="body"></textarea>
                        @error('body') <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <p class="text-xs text-slate-600">{{ __('The database fills in:') }}
                        @foreach (array_keys(Messages::FIELDS) as $name) <code class="rounded bg-slate-100 px-1">{{ '{{'.$name.'}'.'}' }}</code> @endforeach
                    </p>
                </div>
                <div>
                    <span class="label">{{ __('As it would read') }}</span>
                    <p class="whitespace-pre-line rounded-md border border-slate-200 bg-slate-50 p-3 text-sm" data-test="preview">{{ $preview }}</p>
                    @if ($smsParts !== null)
                        <p class="mt-1 text-xs text-slate-600">{{ trans_choice(':length characters with these example values: :count SMS unit each time it is sent.|:length characters with these example values: :count SMS units each time it is sent.', $smsParts, ['length' => mb_strlen($preview)]) }}</p>
                    @endif
                    @if ($open->builtin)
                        <span class="label mt-3">{{ __('Built-in wording') }}</span>
                        <p class="whitespace-pre-line text-sm text-slate-600">{{ str_replace('\n', "\n", $open->builtin->body) }}</p>
                    @endif
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn">{{ __('Save the church\'s wording') }}</button>
                @if ($open->own) <button type="button" class="btn-danger" wire:click="remove('{{ $editing }}')">{{ __('Use the built-in wording again') }}</button> @endif
                <button type="button" class="btn-light" wire:click="edit('{{ $editing }}')">{{ __('Close') }}</button>
            </div>
        </form>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>{{ __('When') }}</th><th>{{ __('Sent to') }}</th><th>{{ __('Sent by') }}</th><th>{{ __('Wording in use') }}</th><th></th></tr></thead>
            <tbody>
                @foreach ($wordings as $wording)
                    <tr wire:key="w-{{ $wording->key }}">
                        <td>{{ Labels::of('MESSAGE_EVENT', $wording->event_type) }}</td>
                        <td>{{ Labels::of('MESSAGE_AUDIENCE', $wording->audience) }}</td>
                        <td class="whitespace-nowrap">{{ Labels::of('CHANNEL', $wording->channel) }}, {{ Labels::of('LANGUAGE', $wording->language) }}</td>
                        <td class="whitespace-pre-line">{{ str_replace('\n', "\n", ($wording->own ?? $wording->builtin)->body) }}
                            <div><span class="{{ $wording->own ? 'badge-green' : 'badge' }}">{{ $wording->own ? __('The church\'s own') : __('Built-in') }}</span></div></td>
                        <td class="text-right"><button type="button" class="link" wire:click="edit('{{ $wording->key }}')">{{ __('Change') }}</button></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
