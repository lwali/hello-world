<?php

namespace App\Livewire\Member;

use App\Livewire\Concerns\MemberScreen;
use App\Support\Labels;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The member's pledges, and the campaigns of their church they can pledge to
 * (part 14). A pledge they made here can be changed or withdrawn until it
 * locks: when the office confirms it, when a gift is recorded against it, or
 * when the church's time for changing it has passed (part 19).
 */
#[Layout('layouts.member')]
#[Title('Pledges')]
class Pledges extends Component
{
    use MemberScreen;

    /** The campaign being pledged to, or the pledge being changed. */
    public ?string $campaignId = null;

    public ?string $pledgeId = null;

    public string $amount = '';

    public string $frequency = 'once';

    public string $dueDate = '';

    public function start(string $campaignId): void
    {
        $this->reset('pledgeId', 'amount', 'dueDate');
        $this->frequency = 'once';
        $this->campaignId = $campaignId;
        $this->resetErrorBag();
    }

    public function change(string $pledgeId): void
    {
        $pledge = $this->db()->table('v_my_pledges')->where('pledge_id', $pledgeId)->first();

        if ($pledge && ! $pledge->locked) {
            $this->campaignId = null;
            $this->pledgeId = $pledge->pledge_id;
            $this->amount = (string) (float) $pledge->pledged;
            $this->frequency = $pledge->frequency;
            $this->dueDate = (string) $pledge->due_date;
            $this->resetErrorBag();
        }
    }

    public function close(): void
    {
        $this->reset('campaignId', 'pledgeId', 'amount', 'dueDate');
    }

    public function save(): void
    {
        $this->validate([
            'amount' => ['required', 'regex:/^\s*\d[\d,]*(\.\d{1,2})?\s*$/'],
            'frequency' => [Rule::in(array_keys(Labels::PLEDGE_FREQUENCY))],
            'dueDate' => 'nullable|date_format:Y-m-d',
        ], [], ['amount' => 'amount', 'dueDate' => 'date']);

        $amount = (float) str_replace([',', ' '], '', $this->amount);
        $due = $this->dueDate === '' ? null : $this->dueDate;

        $done = $this->pledgeId
            ? $this->step('change_my_pledge', [$this->pledgeId, $amount, $this->frequency, $due], __('Your pledge was changed.'))
            : $this->step('make_my_pledge', [$this->campaignId, $amount, $this->frequency, $due], __('Your pledge was recorded. Thank you.'));

        if ($done !== null) {
            $this->close();
        }
    }

    public function withdraw(string $pledgeId): void
    {
        if ($this->step('change_my_pledge', ['p_pledge_id' => $pledgeId, 'p_cancel' => true], __('Your pledge was withdrawn.')) !== null) {
            $this->close();
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.member.pledges', [
            'pledges' => $db->table('v_my_pledges')->orderByRaw("(status = 'active') desc")->orderByDesc('pledge_date')->get(),
            'campaigns' => $db->table('v_my_campaigns')->whereNull('my_open_pledge_id')->orderBy('name')->get(),
            'campaign' => $this->campaignId ? $db->table('v_my_campaigns')->where('campaign_id', $this->campaignId)->first() : null,
            'canSend' => $this->canSend(),
        ]);
    }
}
