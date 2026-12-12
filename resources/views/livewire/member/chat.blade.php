@use('App\Support\Labels')
@use('App\Support\Language')
<div wire:poll.20s>
    <h1 class="h1">{{ __('Chat') }}</h1>
    <p class="hint mb-3">{{ __('Write to the treasury office, or send a photo of your payment slip. They answer here.') }}</p>

    <x-notice :notice="$notice" />

    <div class="space-y-2" data-test="messages"
         x-data x-init="$nextTick(() => window.scrollTo(0, document.body.scrollHeight))"
         x-on:chat-sent.window="$nextTick(() => window.scrollTo(0, document.body.scrollHeight))">
        @forelse ($messages as $message)
            <div wire:key="m-{{ $message->message_id }}" class="flex {{ $message->from_me ? 'justify-end' : 'justify-start' }}">
                <div class="max-w-[85%] rounded-2xl px-3 py-2 text-sm shadow-sm {{ $message->from_me ? 'bg-teal-700 text-white' : ($message->sender_kind === 'system' ? 'bg-amber-50 text-slate-800' : 'bg-white text-slate-900') }}">
                    @unless ($message->from_me)
                        <p class="text-xs font-medium {{ $message->sender_kind === 'system' ? 'text-amber-800' : 'text-teal-800' }}">{{ $message->sender_kind === 'system' ? __('Notice') : ($message->sender_kind === 'staff' ? __('Treasury office') : $message->sender_name) }}</p>
                    @endunless
                    @if ($message->body)
                        <p class="whitespace-pre-line break-words">{{ $message->sender_kind === 'system' ? Language::refusal($message->body) : $message->body }}</p>
                    @endif
                    @foreach ($message->attachments as $file)
                        @if (str_starts_with($file->content_type, 'image/') && $file->content_type !== 'image/heic')
                            <a href="{{ route('member.chat.file', $file->attachment_id) }}" target="_blank" rel="noopener"><img src="{{ route('member.chat.file', $file->attachment_id) }}" alt="{{ $file->file_name }}" class="mt-1 max-h-56 rounded-lg" loading="lazy"></a>
                        @else
                            <a href="{{ route('member.chat.file', $file->attachment_id) }}" target="_blank" rel="noopener" class="mt-1 block underline">{{ $file->file_name }}</a>
                        @endif
                    @endforeach
                    <p class="mt-1 text-right text-[10px] {{ $message->from_me ? 'text-teal-100' : 'text-slate-500' }}">{{ Labels::time($message->created_at, $frame->timezone, 'j M H:i') }}</p>
                </div>
            </div>
        @empty
            <p class="card text-sm text-slate-600">{{ __('No message yet. Say hello, or send the photo of a slip.') }}</p>
        @endforelse
    </div>

    @if ($canSend)
        <form wire:submit="send" class="card mt-4 space-y-2"
              x-data="{ busy: false,
                  async take(event) {
                      const picked = [...event.target.files].slice(0, {{ \App\Member\ChatFiles::MAX_FILES }});
                      event.target.value = '';
                      if (! picked.length) return;
                      this.busy = true;
                      const ready = await Promise.all(picked.map((file) => window.ghalaShrink ? window.ghalaShrink(file) : file));
                      $wire.uploadMultiple('files', ready, () => this.busy = false, () => this.busy = false);
                  } }">
            <label for="c-body" class="sr-only">{{ __('Message') }}</label>
            <textarea id="c-body" rows="2" class="field" wire:model="body" maxlength="4000" placeholder="{{ __('Write a message') }}"></textarea>
            @error('body') <p class="error" role="alert">{{ $message }}</p> @enderror
            @error('files') <p class="error" role="alert">{{ $message }}</p> @enderror
            @error('files.*') <p class="error" role="alert">{{ $message }}</p> @enderror

            @if ($files)
                <ul class="space-y-1 text-sm" data-test="chosen-files">
                    @foreach ($files as $index => $file)
                        <li class="flex items-center justify-between gap-2 rounded bg-slate-50 px-2 py-1" wire:key="f-{{ $index }}">
                            <span class="truncate">{{ $file->getClientOriginalName() }} <span class="text-xs text-slate-500">({{ number_format($file->getSize() / 1024) }} KB)</span></span>
                            <button type="button" class="text-xs text-red-700 underline" wire:click="removeFile({{ $index }})">{{ __('remove') }}</button>
                        </li>
                    @endforeach
                </ul>
            @endif

            <div class="flex items-center gap-2">
                <input type="file" x-ref="pick" class="hidden" multiple accept="image/jpeg,image/png,image/webp,image/heic,application/pdf" x-on:change="take($event)" data-test="pick-files">
                <button type="button" class="btn-light" x-on:click="$refs.pick.click()" x-bind:disabled="busy">{{ __('Photo or PDF') }}</button>
                <span class="text-xs text-slate-500" x-show="busy" x-cloak>{{ __('Loading the file...') }}</span>
                <button type="submit" class="btn ml-auto" wire:loading.attr="disabled" x-bind:disabled="busy">{{ __('Send') }}</button>
            </div>
            <p class="text-xs text-slate-500">{{ __('Up to :count photos or PDFs with one message.', ['count' => \App\Member\ChatFiles::MAX_FILES]) }}</p>
        </form>
    @endif
</div>
