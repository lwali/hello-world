<?php

namespace App\Livewire\Member;

use App\Livewire\Concerns\MemberScreen;
use App\Member\ChatFiles;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * The member's one running conversation with the treasury office (part 10):
 * text, and photos or PDFs of a payment slip. The office answers as "the
 * treasury office", not as a named person, and the outcome of a gift the
 * member entered is written here by the database.
 */
#[Layout('layouts.member')]
#[Title('Chat')]
class Chat extends Component
{
    use MemberScreen;
    use WithFileUploads;

    public string $body = '';

    /** @var array<int, UploadedFile> */
    public array $files = [];

    public function send(): void
    {
        $this->validate(['body' => 'nullable|string|max:4000'] + ChatFiles::rules(), [], ['body' => 'message', 'files' => 'files', 'files.*' => 'file']);

        if (trim($this->body) === '' && $this->files === []) {
            $this->addError('body', __('Write a message or attach a photo.'));

            return;
        }

        $kept = ChatFiles::keep($this->files, $this->frame->church_id);

        if ($this->step('send_my_message', [trim($this->body), json_encode($kept)]) === null) {
            ChatFiles::forget($kept);

            return;
        }

        $this->reset('body', 'files');
        $this->dispatch('chat-sent');
    }

    public function removeFile(int $index): void
    {
        unset($this->files[$index]);
        $this->files = array_values($this->files);
    }

    public function render()
    {
        $db = $this->db();

        // opening the chat reads it
        if ($this->frame->unread_messages > 0) {
            $db->select('select mark_my_conversation_read()');
            $this->frame->unread_messages = 0;
        }

        return view('livewire.member.chat', [
            'messages' => $db->table('v_my_messages')->orderByDesc('created_at')->limit(200)->get()->reverse()
                ->each(fn ($row) => $row->attachments = json_decode((string) $row->attachments) ?? []),
            'canSend' => $this->canSend(),
        ]);
    }
}
