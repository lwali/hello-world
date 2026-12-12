<?php

namespace App\Livewire\MemberApp;

use App\Livewire\Concerns\StaffScreen;
use App\Member\ChatFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * The treasury office's shared inbox of the chat with members (part 10). Any
 * user with 'members.chat' reads and answers; the member sees the answer as
 * from "the treasury office". A conversation can be taken by one person and is
 * marked done when nothing is left to answer; a new message from the member
 * opens it again.
 */
#[Layout('layouts.app')]
#[Title('Chat with members')]
class Inbox extends Component
{
    use StaffScreen;
    use WithFileUploads;

    public const PERMISSION = 'members.chat';

    /** 'open' or 'all' */
    #[Url]
    public string $show = 'open';

    #[Url(as: 'c')]
    public ?string $conversationId = null;

    public string $body = '';

    /** @var array<int, UploadedFile> */
    public array $files = [];

    public function mount(): void
    {
        // "Chat" beside a member login starts (or finds) that member's conversation
        $person = (string) request()->query('person');
        if (Str::isUuid($person)) {
            $id = $this->step('open_member_conversation', [$person]);
            $this->conversationId = is_string($id) ? $id : null;
        }

        if ($this->conversationId !== null) {
            $this->open($this->conversationId);
        }
    }

    public function open(string $conversationId): void
    {
        if (! Str::isUuid($conversationId) || ! $this->db()->table('member_conversations')->where('id', $conversationId)->exists()) {
            $this->conversationId = null;

            return;
        }

        $this->conversationId = $conversationId;
        $this->reset('body', 'files');
        $this->db()->select('select mark_member_conversation_read(?)', [$conversationId]);
    }

    public function reply(): void
    {
        $this->validate(['body' => 'nullable|string|max:4000'] + ChatFiles::rules(), [], ['body' => 'message', 'files' => 'files', 'files.*' => 'file']);

        if (trim($this->body) === '' && $this->files === []) {
            $this->addError('body', __('Write a message or attach a file.'));

            return;
        }

        $kept = ChatFiles::keep($this->files, $this->churchId());

        if ($this->step('reply_to_member', [$this->conversationId, trim($this->body), json_encode($kept)]) === null) {
            ChatFiles::forget($kept);

            return;
        }

        $this->reset('body', 'files');
    }

    public function removeFile(int $index): void
    {
        unset($this->files[$index]);
        $this->files = array_values($this->files);
    }

    /** Mark it done or open it again; who follows it up stays as it is. */
    public function mark(string $status): void
    {
        $assigned = $this->db()->table('member_conversations')->where('id', $this->conversationId)->value('assigned_to');
        $this->step('set_member_conversation', [$this->conversationId, $status === 'resolved' ? 'resolved' : 'open', $assigned],
            $status === 'resolved' ? __('Marked as done. A new message from the member opens it again.') : __('Opened again.'));
    }

    /** Take it, or give it back to the whole office. */
    public function take(bool $mine): void
    {
        $status = $this->db()->table('member_conversations')->where('id', $this->conversationId)->value('status');
        $this->step('set_member_conversation', [$this->conversationId, $status, $mine ? $this->userId() : null],
            $mine ? __('You are following this up.') : __('It is the whole office\'s again.'));
    }

    public function render()
    {
        $db = $this->db();

        // a message that came in while the conversation is on the screen is read
        if ($this->conversationId) {
            $db->select('select mark_member_conversation_read(?)', [$this->conversationId]);
        }

        return view('livewire.member-app.inbox', [
            'conversations' => $db->table('v_member_inbox')
                ->when($this->show === 'open', fn ($q) => $q->where('status', 'open'))
                ->orderByRaw('last_message_at desc nulls last')->limit(200)->get(),
            'current' => $this->conversationId ? $db->table('v_member_inbox')->where('conversation_id', $this->conversationId)->first() : null,
            'messages' => $this->conversationId
                ? $db->table('v_member_messages')->where('conversation_id', $this->conversationId)->orderByDesc('created_at')->limit(200)->get()->reverse()
                    ->each(fn ($row) => $row->attachments = json_decode((string) $row->attachments) ?? [])
                : collect(),
            'timezone' => $this->timezone(),
            'me' => $this->userId(),
            'canReceipt' => $this->allowed('receipts.create'),
        ]);
    }
}
