@use('App\Support\Labels')
<div>
    <div class="mb-4">
        <h1 class="h1">{{ __('SMS to many people') }}</h1>
        <p class="hint">{{ __('Write one message and send it to everyone in the groups you choose, to a list of phone numbers from a spreadsheet, or both. Each phone gets it once.') }}</p>
    </div>

    <x-notice :notice="$notice" />

    @if (! $hasService)
        <p class="mb-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">{{ __('This church has no active SMS subscription, so nothing can be sent yet. Ask the platform office.') }}</p>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <form wire:submit="send" class="card space-y-5 lg:col-span-2">
            <div>
                <label for="f-body" class="label">{{ __('1. The message') }}</label>
                <textarea id="f-body" class="field-sm" rows="4" maxlength="154" wire:model.live.debounce.500ms="body"></textarea>
                <p class="mt-1 text-xs text-slate-500">{!! __('Write :name where each person\'s first name should go, such as Habari :name. Up to 154 characters, so that it goes as one SMS.', ['name' => '<code class="rounded bg-slate-100 px-1">{'.'{name}'.'}</code>']) !!}</p>
                @error('body') <p class="error" role="alert">{{ $message }}</p> @enderror
            </div>

            <fieldset>
                <legend class="label">{{ __('2. Groups to send to') }}</legend>
                @forelse ($groups as $type => $list)
                    <p class="mt-2 text-xs font-medium uppercase tracking-wide text-slate-500">{{ __($type) }}</p>
                    <div class="mt-1 grid gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                        @foreach ($list as $group)
                            <label class="flex items-center gap-2" wire:key="g-{{ $group->id }}">
                                <input type="checkbox" value="{{ $group->id }}" wire:model.live="groupIds">
                                <span>{{ $group->name }} <span class="text-slate-500">({{ number_format($group->people) }})</span></span>
                            </label>
                        @endforeach
                    </div>
                @empty
                    <p class="mt-1 text-sm text-slate-600">{{ __('The church has no groups yet.') }}</p>
                @endforelse
            </fieldset>

            <div>
                <span class="label">{{ __('3. Or a list from a spreadsheet') }}</span>
                <p class="hint">{{ __('An Excel or CSV file with a "Phone" column and, if the message uses names, a "Name" column.') }}
                    <a class="link" href="{{ route('bulk-sms.template') }}">{{ __('Download the template') }}</a></p>
                <input type="file" wire:model="file" accept=".xlsx,.csv" class="mt-2 block text-sm" aria-label="{{ __('The list of phone numbers') }}">
                <p wire:loading wire:target="file" class="hint mt-1">{{ __('Reading the file…') }}</p>
                @error('file') <p class="error" role="alert">{{ $message }}</p> @enderror
                @if ($listRows)
                    <p class="mt-1 text-sm" data-test="list">{{ trans_choice('The list has :count row.|The list has :count rows.', $listRows, ['count' => number_format($listRows)]) }}
                        <button type="button" class="text-xs text-red-700 underline" wire:click="removeFile">{{ __('remove the list') }}</button></p>
                @endif
            </div>

            @if ($preview)
                <div class="rounded-md border border-slate-200 p-3 text-sm" data-test="preview">
                    <h2 class="h2">{{ __('4. What will be sent') }}</h2>
                    <p class="mt-1">
                        {!! trans_choice(':count person will get the message.|:count people will get the message.', $preview->recipients, ['count' => '<strong>'.number_format($preview->recipients).'</strong>']) !!}
                        {!! __('It needs :units SMS units; the church has :free to use.', ['units' => '<strong>'.number_format($preview->units).'</strong>', 'free' => '<strong>'.number_format($preview->free_units).'</strong>']) !!}
                    </p>
                    @php
                        $leftOut = array_filter(['no_phone' => $preview->no_phone, 'bad_phone' => $preview->bad_phone, 'opted_out' => $preview->opted_out, 'no_name' => $preview->no_name, 'duplicate' => $preview->duplicates]);
                    @endphp
                    @if ($leftOut)
                        <p class="mt-1 text-amber-900">{{ __('Left out:') }}
                            {{ collect($leftOut)->map(fn ($count, $reason) => number_format($count).' '.Labels::of('SMS_LEFT_OUT', $reason))->implode(', ') }}.
                        </p>
                    @endif
                    @if ($preview->sample)
                        <p class="mt-3 font-medium">{{ __('The first messages, as they will read:') }}</p>
                        <ul class="mt-1 space-y-1">
                            @foreach ($preview->sample as $row)
                                <li><span class="text-slate-500">{{ $row->name ?: __('No name') }} · {{ $row->phone }}:</span> {{ $row->text }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($preview->most_parts > 1)
                        <p class="mt-3 rounded-md bg-red-50 px-3 py-2 text-red-900" role="alert">{{ __('This message would take :count SMS for some people. Shorten it so that it goes as one SMS: names are filled in, and letters outside the plain alphabet take more room.', ['count' => $preview->most_parts]) }}</p>
                    @endif
                    @if ($preview->recipients > 0 && ! $preview->enough)
                        <p class="mt-3 rounded-md bg-red-50 px-3 py-2 text-red-900" role="alert">{{ __('The church does not have enough SMS units for this message. Ask the platform office for a top-up, or send to fewer people.') }}</p>
                    @endif
                </div>
            @endif

            @error('database') <p class="error" role="alert">{{ $message }}</p> @enderror

            <div>
                <button type="submit" class="btn" wire:loading.attr="disabled" @disabled(! $preview || $preview->recipients === 0 || ! $preview->enough || $preview->most_parts > 1 || ! $hasService)
                        @if ($preview) wire:confirm="{{ trans_choice('Send this SMS to :count person? It cannot be called back once it has gone out.|Send this SMS to :count people? It cannot be called back once it has gone out.', $preview->recipients, ['count' => number_format($preview->recipients)]) }}" @endif>
                    {{ $preview && $preview->recipients ? trans_choice('Send to :count person|Send to :count people', $preview->recipients, ['count' => number_format($preview->recipients)]) : __('Send') }}
                </button>
                <span wire:loading wire:target="send" class="hint ml-2">{{ __('Sending…') }}</span>
            </div>
        </form>

        <section class="card text-sm">
            <h2 class="h2 mb-2">{{ __('SMS units') }}</h2>
            <dl class="space-y-1.5">
                <div><dt class="inline text-slate-600">{{ __('The church has:') }}</dt> <dd class="inline font-medium" data-test="balance">{{ number_format($balance) }}</dd></div>
                @if ($waitingUnits)
                    <div><dt class="inline text-slate-600">{{ __('Waiting to go out:') }}</dt> <dd class="inline font-medium">{{ number_format($waitingUnits) }}</dd></div>
                @endif
                <div><dt class="inline text-slate-600">{{ __('Sent under the name:') }}</dt> <dd class="inline font-medium">{{ $senderId ?: __('The platform\'s sender name') }}</dd></div>
            </dl>
            <p class="hint mt-3">{{ __('Left out by themselves: people with no mobile phone on record, numbers that are not phone numbers, people who asked for no SMS, and a phone that appears twice.') }}</p>
            <p class="hint mt-2">{{ __('Units are used as each SMS goes out. The platform office adds units.') }}</p>
        </section>
    </div>

    <div class="card mt-4 overflow-x-auto">
        <h2 class="h2">{{ __('Messages sent to many people') }}</h2>
        <table class="tbl mt-2">
            <thead><tr><th>{{ __('Sent') }}</th><th>{{ __('Message') }}</th><th>{{ __('To') }}</th><th class="text-right">{{ __('People') }}</th><th>{{ __('How far it has got') }}</th><th class="text-right">{{ __('Units used') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($sent as $message)
                    <tr wire:key="m-{{ $message->id }}">
                        <td class="whitespace-nowrap">{{ Labels::time($message->created_at, $tz) }}<div class="text-xs text-slate-500">{{ $message->requested_by_name }}</div></td>
                        <td class="max-w-md">{{ $message->body }}</td>
                        <td>{{ $message->audience }}</td>
                        <td class="text-right tabular-nums">{{ number_format($message->recipient_count) }}</td>
                        <td>
                            @if ($message->waiting) <span class="badge-amber">{{ __(':count waiting', ['count' => number_format($message->waiting)]) }}</span> @endif
                            @if ($message->sent) <span class="badge-green">{{ __(':count sent', ['count' => number_format($message->sent)]) }}</span> @endif
                            @if ($message->delivered) <span class="badge-green">{{ __(':count delivered', ['count' => number_format($message->delivered)]) }}</span> @endif
                            @if ($message->not_delivered) <span class="badge-red">{{ __(':count not delivered', ['count' => number_format($message->not_delivered)]) }}</span> @endif
                            @if ($message->failed) <span class="badge-red">{{ __(':count failed', ['count' => number_format($message->failed)]) }}</span> @endif
                            @if ($message->cancelled) <span class="badge">{{ __(':count stopped', ['count' => number_format($message->cancelled)]) }}</span> @endif
                            @if ($message->cancelled_at) <div class="text-xs text-slate-500">{{ __('Stopped by :name, :time.', ['name' => $message->cancelled_by_name, 'time' => Labels::time($message->cancelled_at, $tz)]) }}</div> @endif
                        </td>
                        <td class="text-right tabular-nums">{{ number_format($message->units_used) }}</td>
                        <td class="whitespace-nowrap text-right">
                            <button type="button" class="link" wire:click="show('{{ $message->id }}')">{{ $open === $message->id ? __('Hide') : __('Who got it') }}</button>
                            @if ($message->waiting)
                                <button type="button" class="ml-2 text-xs text-red-700 underline" wire:click="stop('{{ $message->id }}')"
                                        wire:confirm="{{ __('Stop the :count SMS that have not gone out yet?', ['count' => number_format($message->waiting)]) }}">{{ __('stop the rest') }}</button>
                            @endif
                        </td>
                    </tr>
                    @if ($open === $message->id)
                        <tr wire:key="mr-{{ $message->id }}" class="bg-slate-50"><td colspan="7">
                            @if ($message->left_out)
                                <p class="py-1 text-sm text-slate-600">{{ __('Left out:') }}
                                    {{ collect($message->left_out)->map(fn ($count, $reason) => number_format($count).' '.Labels::of('SMS_LEFT_OUT', $reason))->implode(', ') }}.
                                </p>
                            @endif
                            <table class="tbl" data-test="recipients">
                                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Phone') }}</th><th>{{ __('State') }}</th><th>{{ __('When') }}</th></tr></thead>
                                <tbody>
                                    @foreach ($recipients as $r)
                                        <tr wire:key="r-{{ $r->id }}">
                                            <td>@if ($r->person_id) <a class="link" href="{{ route('people.show', $r->person_id) }}">{{ $r->name }}</a> @else {{ $r->name ?: __('No name') }} @endif</td>
                                            <td>{{ $r->phone }}</td>
                                            <td>
                                                @if ($r->delivery_status === 'not_delivered')
                                                    <span class="badge-red">{{ __('Not delivered') }}</span>
                                                @else
                                                    <span class="{{ in_array($r->status, ['sent', 'delivered']) ? 'badge-green' : (in_array($r->status, ['failed', 'cancelled']) ? 'badge-red' : 'badge-amber') }}">{{ $r->status === 'cancelled' ? __('Stopped') : Labels::of('MESSAGE_STATUS', $r->status) }}</span>
                                                @endif
                                                @if (($r->status === 'failed' || $r->delivery_status === 'not_delivered') && $r->last_error) <div class="text-xs text-slate-500">{{ $r->last_error }}</div> @endif
                                            </td>
                                            <td class="whitespace-nowrap">{{ $r->delivered_at ? Labels::time($r->delivered_at, $tz) : ($r->sent_at ? Labels::time($r->sent_at, $tz) : '') }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            @if ($message->recipient_count > $recipients->count())
                                <p class="py-1 text-sm text-slate-600">{{ __('Only the first :count are shown.', ['count' => $recipients->count()]) }}</p>
                            @endif
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="text-slate-600">{{ __('No message has been sent to many people yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
