<?php

namespace App\Livewire\People;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Members moving between this church and another church on the platform
 * (part 42). Each church does its own part: one asks, the sending church grants
 * the letter, the receiving church accepts, and only then does the member's
 * record move. The steps and what they carry over are the database's; this
 * screen shows whose turn it is and asks for what each step needs.
 *
 * Anyone with 'members.view' may read the list; the steps need 'members.manage'.
 */
#[Layout('layouts.app')]
#[Title('Membership transfers')]
class Transfers extends Component
{
    use PicksPeople;
    use StaffScreen;

    public const PERMISSION = 'members.view|members.manage';

    /** A person of ours to start a transfer out for (from the person's page). */
    #[Url]
    public string $person = '';

    /** 'in' = coming to us, 'out' = leaving us. */
    public string $direction = 'in';

    public string $otherChurch = '';

    public string $personName = '';

    public string $personPhone = '';

    public string $personBirth = '';

    public string $notes = '';

    /** The transfer a step is being taken on, and which step. */
    public ?string $transferId = null;

    public string $doing = '';

    public string $boardVote = '';

    public string $churchVote = '';

    public string $memberNumber = '';

    public string $reason = '';

    public function mount(): void
    {
        if (Str::isUuid($this->person) && $this->allowed('members.manage')) {
            $this->direction = 'out';
            $this->pick($this->person);
        }
    }

    public function updatedDirection(): void
    {
        $this->unpick();
        $this->resetErrorBag();
    }

    public function start(): void
    {
        $this->transferId = null;

        if ($this->direction === 'out') {
            $this->validate(['otherChurch' => 'required|uuid'], [], ['otherChurch' => 'church']);

            if ($this->pickedId === null) {
                $this->addError('database', __('Choose the member who is leaving.'));

                return;
            }

            $done = $this->step('request_transfer_out', [$this->pickedId, $this->otherChurch, $this->blank($this->notes)],
                __('The transfer is started. Grant the letter below once your church has voted.'));
        } else {
            $this->validate([
                'otherChurch' => 'required|uuid',
                'personName' => 'required|string|max:150',
                'personPhone' => 'nullable|string|max:30',
                'personBirth' => 'nullable|date',
            ], [], ['otherChurch' => 'church', 'personName' => 'name', 'personPhone' => 'phone', 'personBirth' => 'date of birth']);

            $done = $this->step('request_transfer_in', [$this->otherChurch, trim($this->personName), $this->blank($this->personPhone),
                $this->blank($this->personBirth), $this->blank($this->notes)],
                __('The other church has been asked for the letter. It shows here when they answer.'));
        }

        if ($done !== null) {
            $this->unpick();
            $this->reset('otherChurch', 'personName', 'personPhone', 'personBirth', 'notes', 'person');
        }
    }

    /** Open the small form of a step under a transfer's line. */
    public function act(string $transferId, string $doing): void
    {
        $this->unpick();
        $this->resetErrorBag();
        $this->reset('boardVote', 'churchVote', 'memberNumber', 'reason');
        $this->transferId = $transferId;
        $this->doing = in_array($doing, ['letter', 'accept', 'decline', 'cancel'], true) ? $doing : '';
    }

    public function grantLetter(): void
    {
        $this->validate(['boardVote' => 'nullable|date', 'churchVote' => 'nullable|date'], [],
            ['boardVote' => 'board vote date', 'churchVote' => 'church vote date']);

        $done = $this->step('grant_transfer_letter', [$this->transferId, $this->pickedId, $this->blank($this->boardVote), $this->blank($this->churchVote), null],
            __('The letter is granted. The member stays on your records until the other church accepts.'));

        if ($done !== null) {
            $this->close();
        }
    }

    public function accept(): void
    {
        $this->validate(['churchVote' => 'nullable|date', 'memberNumber' => 'nullable|string|max:30'], [],
            ['churchVote' => 'church vote date', 'memberNumber' => 'member number']);

        $done = $this->step('accept_transfer', [$this->transferId, $this->blank($this->churchVote), $this->pickedId, $this->blank($this->memberNumber)],
            __('Accepted. The member is now on this church\'s records.'));

        if ($done !== null) {
            $this->close();
        }
    }

    public function closeTransfer(): void
    {
        $this->validate(['reason' => 'required|string|max:300'], [], ['reason' => 'reason']);

        $done = $this->doing === 'decline'
            ? $this->step('decline_transfer', [$this->transferId, trim($this->reason)], __('Declined. The other church sees your reason.'))
            : $this->step('cancel_transfer', [$this->transferId, trim($this->reason)], __('Taken back. The other church sees your reason.'));

        if ($done !== null) {
            $this->close();
        }
    }

    public function close(): void
    {
        $this->unpick();
        $this->reset('transferId', 'doing', 'boardVote', 'churchVote', 'memberNumber', 'reason');
    }

    /** People are found among the inactive too when accepting: a member coming back is 'transferred out' here. */
    public function foundPeople(): array
    {
        if (mb_strlen(trim($this->find)) < 2 || $this->pickedId !== null) {
            return [];
        }

        return $this->db()->select('select * from search_people(?, 8, ?)', [$this->find, $this->doing === 'accept']);
    }

    private function blank(string $value): ?string
    {
        return trim($value) === '' ? null : trim($value);
    }

    public function render()
    {
        $db = $this->db();
        $all = $db->table('v_membership_transfers')->orderBy('requested_date')->orderBy('created_at')->get()
            ->each(fn ($row) => $row->moved = json_decode((string) $row->moved));
        $open = $all->whereIn('status', ['requested', 'letter_sent']);

        return view('livewire.people.transfers', [
            'ours' => $open->where('our_turn', true)->values(),
            'theirs' => $open->where('our_turn', false)->values(),
            'finished' => $all->whereNotIn('status', ['requested', 'letter_sent'])->sortByDesc(fn ($row) => $row->accepted_date ?? $row->closed_at)->take(50)->values(),
            'churches' => collect($db->select('select * from transfer_churches()')),
            'found' => $this->foundPeople(),
            'canManage' => $this->allowed('members.manage'),
            'currency' => $this->currency(),
        ]);
    }
}
