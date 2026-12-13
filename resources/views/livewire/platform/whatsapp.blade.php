@use('App\Support\Labels')
<div>
    <p class="text-sm"><a class="link" href="{{ route('platform.churches') }}">{{ __('Churches and subscriptions') }}</a></p>
    <h1 class="h1 mb-1">{{ __('WhatsApp wordings') }}</h1>
    <p class="hint mb-4">{{ __('WhatsApp lets a business start a message only with a wording it approved beforehand. Every church sends from the platform\'s one number, so these wordings are the platform\'s and hold for all churches.') }}
        {{ __('Register each wording in Meta\'s WhatsApp Manager exactly as shown under "As registered with WhatsApp", in the category Utility, then mark it approved here once WhatsApp has said yes. Only an approved wording is used.') }}</p>

    <x-notice :notice="$notice" />

    @if ($editing)
        @php $open = $rows->firstWhere('id', $editing); @endphp
        <form wire:submit="save" class="card mb-4 space-y-4">
            <h2 class="h2">{{ Labels::of('MESSAGE_EVENT', $open->event_type) }}: {{ __(':language to :audience', ['language' => Labels::of('LANGUAGE', $open->language), 'audience' => lcfirst(Labels::of('MESSAGE_AUDIENCE', $open->audience))]) }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                <x-input label="Registered name" name="templateName" hint="Small letters, digits and _ only. One name can hold both languages." />
                <x-input label="Language at WhatsApp" name="languageCode" hint="As WhatsApp writes it: en, sw, en_US" />
            </div>
            <div>
                <label for="f-body" class="label">{{ __('Wording') }}</label>
                <textarea id="f-body" class="field-sm" rows="4" wire:model="body"></textarea>
                @error('body') <p class="error" role="alert">{{ $message }}</p> @enderror
                <p class="mt-1 text-xs text-slate-600">{{ __('The database fills in:') }}
                    @foreach (['giver_name', 'recipient_name', 'church_name', 'receipt_number', 'date', 'lines', 'currency', 'total'] as $name) <code class="rounded bg-slate-100 px-1">{{ '{{'.$name.'}'.'}' }}</code> @endforeach
                    {{ __('WhatsApp refuses a wording that starts or ends with one of these.') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Save the wording') }}</button>
                <button type="button" class="btn-light" wire:click="edit('{{ $editing }}')">{{ __('Close') }}</button>
            </div>
        </form>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            @foreach ($rows as $row)
                <section class="card" wire:key="wa-{{ $row->id }}" data-test="wording-{{ $row->event_type }}-{{ $row->audience }}-{{ $row->language }}">
                    <div class="mb-2 flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 class="h2">{{ Labels::of('MESSAGE_EVENT', $row->event_type) }}</h2>
                            <p class="text-sm text-slate-600">{{ Labels::of('MESSAGE_AUDIENCE', $row->audience) }}, {{ Labels::of('LANGUAGE', $row->language) }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="{{ ['approved' => 'badge-green', 'rejected' => 'badge-red', 'submitted' => 'badge-amber'][$row->status] ?? 'badge' }}">{{ __($statuses[$row->status]) }}</span>
                            <button type="button" class="btn-light" wire:click="mark('{{ $row->id }}')">{{ __('Set the state') }}</button>
                            <button type="button" class="btn-light" wire:click="edit('{{ $row->id }}')">{{ __('Change') }}</button>
                        </div>
                    </div>
                    @if ($row->status_note) <p class="mb-2 text-sm text-slate-600">{{ $row->status_note }}</p> @endif

                    @if ($marking === $row->id)
                        <form wire:submit="setStatus" class="mb-3 grid gap-3 rounded-md border border-slate-200 bg-slate-50 p-3 md:grid-cols-3">
                            <x-input label="State" name="status" :options="$statuses" />
                            <x-input label="Note" name="note" class="md:col-span-2" hint="For example the reason WhatsApp gave" />
                            <div class="md:col-span-3"><button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Record the state') }}</button></div>
                        </form>
                    @endif

                    <dl class="space-y-2 text-sm">
                        <div><dt class="text-slate-500">{{ __('Registered name and language') }}</dt>
                            <dd><code class="rounded bg-slate-100 px-1">{{ $row->template_name }}</code> <code class="rounded bg-slate-100 px-1">{{ $row->language_code }}</code></dd></div>
                        <div><dt class="text-slate-500">{{ __('As registered with WhatsApp') }}</dt>
                            <dd class="whitespace-pre-line rounded-md border border-slate-200 bg-slate-50 p-2 font-mono text-xs" data-test="numbered">{{ $row->numbered }}</dd></div>
                        <div><dt class="text-slate-500">{{ __('The values, in order, with an example of each') }}</dt>
                            <dd>
                                @foreach ($row->fields as $i => $field)
                                    <span class="mr-3 whitespace-nowrap"><code class="rounded bg-slate-100 px-1">{{ '{{'.($i + 1).'}'.'}' }}</code> {{ $field }}: <span class="text-slate-600">{{ $row->examples[$i] }}</span></span>
                                @endforeach
                            </dd></div>
                    </dl>
                </section>
            @endforeach
        </div>

        <div class="space-y-4">
            <section class="card">
                <h2 class="h2 mb-2">{{ __('This server and WhatsApp') }}</h2>
                <ul class="space-y-2 text-sm">
                    @foreach ($connection as $line)
                        <li><span class="{{ $line['ok'] ? 'badge-green' : 'badge-red' }}">{{ $line['ok'] ? __('Ready') : __('Not ready') }}</span>
                            <strong>{{ $line['what'] }}</strong><br><span class="break-all text-slate-600">{{ $line['found'] }}</span></li>
                    @endforeach
                </ul>
                @if ($provider === 'standin')
                    <p class="hint mt-3">{{ __('With the stand-in, a WhatsApp message is written to the message log and reaches no phone. Churches can already choose WhatsApp and see their messages.') }}</p>
                @endif
                @if ($onlyTo)
                    <p class="hint mt-3">{{ __('A test copy: only :count listed phones get a real WhatsApp message.', ['count' => count($onlyTo)]) }}</p>
                @endif
                <p class="hint mt-3">{{ __('Address for WhatsApp\'s delivery reports (the webhook, field "messages"):') }}<br><code class="break-all rounded bg-slate-100 px-1">{{ $webhook }}</code></p>
                <p class="hint mt-3">{{ __('To try the connection from the server: php artisan whatsapp:test') }}</p>
            </section>

            <section class="card">
                <h2 class="h2 mb-2">{{ __('Units a WhatsApp message uses') }}</h2>
                <p class="hint mb-3">{{ __('A WhatsApp message uses the same message units as an SMS. This sets how many units one WhatsApp message takes, for all churches.') }}</p>
                <form wire:submit="saveUnits" class="flex items-end gap-2">
                    <x-input label="Units for one message" name="units" type="number" min="1" max="20" />
                    <button type="submit" class="btn" wire:loading.attr="disabled">{{ __('Save') }}</button>
                </form>
                <p class="hint mt-3">{{ trans_choice(':count church has the WhatsApp service today.|:count churches have the WhatsApp service today.', $subscribed) }}</p>
            </section>
        </div>
    </div>
</div>
