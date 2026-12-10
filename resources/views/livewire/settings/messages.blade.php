@use('App\Support\Labels')
@use('App\Livewire\Settings\Messages')
<div>
    <div class="mb-4">
        <h1 class="h1">Message wording</h1>
        <p class="hint">What givers, parents and guardians are sent when a receipt is issued. The built-in wording is used until the church writes its own.
            A change is used for messages written from now on; a message already held or sent keeps its text.</p>
        <p class="hint mt-1">Messages go out {{ $sendMode === 'immediate' ? 'as soon as a receipt is issued' : "when the teller closes the day" }}. That is chosen under Church settings.</p>
    </div>

    <x-notice :notice="$notice" />

    @if ($editing)
        @php
            $open = $wordings[$editing];
        @endphp
        <form wire:submit="save" class="card mb-4 space-y-4">
            <h2 class="h2">{{ Labels::MESSAGE_EVENT[$open->event_type] }}: {{ Labels::CHANNEL[$open->channel] }} in {{ Labels::LANGUAGE[$open->language] }} to {{ lcfirst(Labels::MESSAGE_AUDIENCE[$open->audience]) }}</h2>
            <div class="grid gap-4 lg:grid-cols-2">
                <div class="space-y-3">
                    @if ($open->channel === 'email') <x-input label="Subject" name="subject" /> @endif
                    <div>
                        <label for="f-body" class="label">Wording</label>
                        <textarea id="f-body" class="field-sm" rows="6" wire:model.live.debounce.400ms="body"></textarea>
                        @error('body') <p class="error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <p class="text-xs text-slate-600">The database fills in:
                        @foreach (array_keys(Messages::FIELDS) as $name) <code class="rounded bg-slate-100 px-1">{{ '{{'.$name.'}'.'}' }}</code> @endforeach
                    </p>
                </div>
                <div>
                    <span class="label">As it would read</span>
                    <p class="whitespace-pre-line rounded-md border border-slate-200 bg-slate-50 p-3 text-sm" data-test="preview">{{ $preview }}</p>
                    @if ($smsParts !== null)
                        <p class="mt-1 text-xs text-slate-600">{{ mb_strlen($preview) }} characters with these example values: {{ $smsParts }} SMS {{ $smsParts === 1 ? 'unit' : 'units' }} each time it is sent.</p>
                    @endif
                    @if ($open->builtin)
                        <span class="label mt-3">Built-in wording</span>
                        <p class="whitespace-pre-line text-sm text-slate-600">{{ str_replace('\n', "\n", $open->builtin->body) }}</p>
                    @endif
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn">Save the church's wording</button>
                @if ($open->own) <button type="button" class="btn-danger" wire:click="remove('{{ $editing }}')">Use the built-in wording again</button> @endif
                <button type="button" class="btn-light" wire:click="edit('{{ $editing }}')">Close</button>
            </div>
        </form>
    @endif

    <div class="card overflow-x-auto">
        <table class="tbl">
            <thead><tr><th>When</th><th>To</th><th>Sent by</th><th>Wording in use</th><th></th></tr></thead>
            <tbody>
                @foreach ($wordings as $wording)
                    <tr wire:key="w-{{ $wording->key }}">
                        <td>{{ Labels::MESSAGE_EVENT[$wording->event_type] }}</td>
                        <td>{{ Labels::MESSAGE_AUDIENCE[$wording->audience] }}</td>
                        <td class="whitespace-nowrap">{{ Labels::CHANNEL[$wording->channel] }}, {{ Labels::LANGUAGE[$wording->language] }}</td>
                        <td class="whitespace-pre-line">{{ str_replace('\n', "\n", ($wording->own ?? $wording->builtin)->body) }}
                            <div><span class="{{ $wording->own ? 'badge-green' : 'badge' }}">{{ $wording->own ? "The church's own" : 'Built-in' }}</span></div></td>
                        <td class="text-right"><button type="button" class="link" wire:click="edit('{{ $wording->key }}')">Change</button></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
