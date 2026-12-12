@use('App\Support\Labels')
@use('App\Support\Language')
<div wire:poll.30s>
    <div class="mb-4">
        <h1 class="h1">{{ __('Chat with members') }}</h1>
        <p class="hint">{{ __('The treasury office\'s shared inbox. Members write from the member app and send photos of their slips; whoever answers, the member sees "the treasury office".') }}</p>
    </div>

    <x-notice :notice="$notice" />

    <div class="flex flex-col gap-4 lg:flex-row">
        <div class="card lg:w-80 lg:shrink-0">
            <div class="mb-2 flex gap-2 text-sm">
                <button type="button" class="{{ $show === 'open' ? 'btn' : 'btn-light' }}" wire:click="$set('show', 'open')">{{ __('To answer') }}</button>
                <button type="button" class="{{ $show === 'all' ? 'btn' : 'btn-light' }}" wire:click="$set('show', 'all')">{{ __('All') }}</button>
            </div>
            <ul class="divide-y divide-slate-100 text-sm" data-test="conversations">
                @forelse ($conversations as $row)
                    <li wire:key="c-{{ $row->conversation_id }}">
                        <button type="button" wire:click="open('{{ $row->conversation_id }}')" class="block w-full px-1 py-2 text-left hover:bg-slate-50 {{ $conversationId === $row->conversation_id ? 'bg-teal-50' : '' }}">
                            <span class="flex items-center justify-between gap-2">
                                <span class="font-medium">{{ $row->member_name }}</span>
                                @if ($row->unread > 0) <span class="rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white">{{ $row->unread }}</span> @endif
                            </span>
                            <span class="block truncate text-xs text-slate-600">{{ $row->last_message_from === 'system' ? Language::refusal((string) $row->last_message_preview) : ($row->last_message_preview === '[attachment]' ? __('A photo or file') : $row->last_message_preview) }}</span>
                            <span class="block text-xs text-slate-400">{{ Labels::time($row->last_message_at, $timezone, 'j M H:i') }}
                                @if ($row->status === 'resolved') · {{ __('done') }} @endif
                                @if ($row->pending_collections > 0) · {{ trans_choice(':count gift waiting|:count gifts waiting', $row->pending_collections, ['count' => $row->pending_collections]) }} @endif</span>
                        </button>
                    </li>
                @empty
                    <li class="py-2 text-slate-600">{{ __('No conversation here.') }}</li>
                @endforelse
            </ul>
        </div>

        <div class="card min-w-0 flex-1">
            @if ($current)
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
                    <div>
                        <a class="link font-medium" href="{{ route('people.show', $current->person_id) }}">{{ $current->member_name }}</a>
                        <span class="text-sm text-slate-500">{{ $current->member_number }} {{ $current->phone_mobile }}</span>
                        <div class="text-xs text-slate-500">{{ $current->assigned_to ? __('Followed up by :name', ['name' => $current->assigned_to_name]) : __('Nobody has taken it: the whole office answers') }}</div>
                    </div>
                    <div class="flex flex-wrap gap-2 text-sm">
                        @if ($current->pending_collections > 0 && $canReceipt) <a class="btn-light" href="{{ route('member-gifts') }}">{{ __('Their gifts waiting') }}</a> @endif
                        @if ($current->assigned_to === $me) <button type="button" class="btn-light" wire:click="take(false)">{{ __('Give it back to the office') }}</button>
                        @else <button type="button" class="btn-light" wire:click="take(true)">{{ __('I will follow this up') }}</button> @endif
                        @if ($current->status === 'open') <button type="button" class="btn-light" wire:click="mark('resolved')">{{ __('Mark as done') }}</button>
                        @else <button type="button" class="btn-light" wire:click="mark('open')">{{ __('Open again') }}</button> @endif
                    </div>
                </div>

                <div class="max-h-[28rem] space-y-2 overflow-y-auto pr-1" data-test="messages" wire:key="thread-{{ $conversationId }}-{{ $messages->count() }}" x-data x-init="$el.scrollTop = $el.scrollHeight">
                    @foreach ($messages as $message)
                        <div wire:key="m-{{ $message->message_id }}" class="flex {{ $message->sender_kind === 'staff' ? 'justify-end' : 'justify-start' }}">
                            <div class="max-w-[80%] rounded-2xl px-3 py-2 text-sm {{ $message->sender_kind === 'staff' ? 'bg-teal-700 text-white' : ($message->sender_kind === 'system' ? 'bg-amber-50 text-slate-800' : 'bg-slate-100 text-slate-900') }}">
                                <p class="text-xs font-medium {{ $message->sender_kind === 'staff' ? 'text-teal-100' : 'text-slate-600' }}">{{ $message->sender_kind === 'system' ? __('Notice') : ($message->sender_kind === 'staff' ? $message->sender_user_name : $current->member_name) }}</p>
                                @if ($message->body) <p class="whitespace-pre-line break-words">{{ $message->sender_kind === 'system' ? Language::refusal($message->body) : $message->body }}</p> @endif
                                @foreach ($message->attachments as $file)
                                    @if (str_starts_with($file->content_type, 'image/') && $file->content_type !== 'image/heic')
                                        <a href="{{ route('member-chat.file', $file->attachment_id) }}" target="_blank" rel="noopener"><img src="{{ route('member-chat.file', $file->attachment_id) }}" alt="{{ $file->file_name }}" class="mt-1 max-h-64 rounded-lg" loading="lazy"></a>
                                    @else
                                        <a href="{{ route('member-chat.file', $file->attachment_id) }}" target="_blank" rel="noopener" class="mt-1 block underline">{{ $file->file_name }}</a>
                                    @endif
                                @endforeach
                                @if ($message->receipts_recorded_from_it) <p class="mt-1 text-xs">{{ __('Receipt recorded from this: :numbers', ['numbers' => trim((string) $message->receipts_recorded_from_it, '{}')]) }}</p> @endif
                                <p class="mt-1 flex items-center justify-between gap-3 text-[10px] {{ $message->sender_kind === 'staff' ? 'text-teal-100' : 'text-slate-500' }}">
                                    <span>{{ Labels::time($message->created_at, $timezone, 'j M H:i') }}</span>
                                    @if ($message->sender_kind === 'member' && $canReceipt)
                                        <a class="underline" href="{{ route('receipts.create', ['message' => $message->message_id]) }}">{{ __('Record a receipt from this') }}</a>
                                    @endif
                                </p>
                            </div>
                        </div>
                    @endforeach
                </div>

                <form wire:submit="reply" class="mt-3 space-y-2 border-t border-slate-100 pt-3">
                    <label for="r-body" class="sr-only">{{ __('Message') }}</label>
                    <textarea id="r-body" rows="2" class="field-sm" wire:model="body" maxlength="4000" placeholder="{{ __('Answer as the treasury office') }}"></textarea>
                    @error('body') <p class="error" role="alert">{{ $message }}</p> @enderror
                    @error('files') <p class="error" role="alert">{{ $message }}</p> @enderror
                    @error('files.*') <p class="error" role="alert">{{ $message }}</p> @enderror
                    <div class="flex flex-wrap items-center gap-3">
                        <input type="file" class="text-sm" wire:model="files" multiple accept="image/jpeg,image/png,image/webp,application/pdf">
                        <span class="text-xs text-slate-500" wire:loading wire:target="files">{{ __('Loading the file...') }}</span>
                        <button type="submit" class="btn ml-auto" wire:loading.attr="disabled">{{ __('Send') }}</button>
                    </div>
                </form>
            @else
                <p class="text-slate-600">{{ __('Choose a conversation on the left.') }}</p>
            @endif
        </div>
    </div>
</div>
