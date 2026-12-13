<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Pledge campaigns and the pledges people make to them. What is paid is never
 * typed here: it is summed from the receipt lines that name the pledge, and a
 * pledge becomes fulfilled by itself when it is paid in full.
 */
#[Layout('layouts.app')]
#[Title('Pledges')]
class Pledges extends Component
{
    use PicksPeople, StaffScreen;

    public const PERMISSION = 'pledges.manage|receipts.create';

    #[Url]
    public string $campaign = '';

    /** null, 'new' or the campaign being changed. */
    public ?string $editing = null;

    public string $c_name = '';

    public string $c_category = '';

    public string $c_goal = '';

    public string $c_start = '';

    public string $c_end = '';

    public bool $c_active = true;

    public bool $pledging = false;

    public string $p_campaign = '';

    public string $p_amount = '';

    public string $p_frequency = 'once';

    public string $p_due = '';

    public string $p_notes = '';

    public function edit(string $which): void
    {
        $this->resetErrorBag();
        $this->notice = null;

        if ($this->editing === $which) {
            $this->editing = null;

            return;
        }

        $this->editing = $which;
        $this->reset('c_name', 'c_category', 'c_goal', 'c_end', 'c_active');
        $this->c_start = $this->today();

        if ($which !== 'new') {
            $row = $this->db()->table('pledge_campaigns')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->c_name = $row->name;
            $this->c_category = $row->category_id;
            $this->c_goal = $row->goal_amount === null ? '' : (string) (float) $row->goal_amount;
            $this->c_start = $row->start_date;
            $this->c_end = (string) $row->end_date;
            $this->c_active = (bool) $row->is_active;
        }
    }

    public function saveCampaign(): void
    {
        $this->validate([
            'c_name' => 'required|string|max:120', 'c_category' => 'required|uuid',
            'c_goal' => ['nullable', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'c_start' => 'required|date', 'c_end' => 'nullable|date|after_or_equal:c_start',
        ], ['c_goal.regex' => __('Write the goal as a number.')],
            ['c_name' => 'name', 'c_category' => 'giving', 'c_goal' => 'goal', 'c_start' => 'start date', 'c_end' => 'end date']);

        $values = $this->clean([
            'name' => $this->c_name, 'category_id' => $this->c_category,
            'goal_amount' => trim($this->c_goal) === '' ? null : (float) str_replace(',', '', $this->c_goal),
            'start_date' => $this->c_start, 'end_date' => $this->c_end, 'is_active' => $this->c_active,
        ]);

        if ($this->attempt(fn () => $this->editing === 'new'
            ? $this->db()->table('pledge_campaigns')->insert($values + ['id' => (string) Str::uuid(), 'church_id' => $this->churchId()])
            : $this->db()->table('pledge_campaigns')->where('id', $this->editing)->update($values), __('The campaign was saved.'))) {
            $this->editing = null;
        }
    }

    public function startPledge(): void
    {
        $this->pledging = ! $this->pledging;
        $this->p_campaign = $this->campaign;
        $this->resetErrorBag();
    }

    public function savePledge(): void
    {
        $this->validate([
            'pickedId' => 'required|uuid', 'p_campaign' => 'required|uuid',
            'p_amount' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'p_frequency' => [Rule::in(array_keys(Labels::PLEDGE_FREQUENCY))], 'p_due' => 'nullable|date',
        ], ['pickedId.required' => __('Choose who is pledging.'), 'p_amount.regex' => __('Write the amount as a number.')],
            ['p_campaign' => 'campaign', 'p_amount' => 'amount', 'p_due' => 'date']);

        if ($this->attempt(fn () => $this->db()->table('pledges')->insert($this->clean([
            'id' => (string) Str::uuid(), 'church_id' => $this->churchId(), 'campaign_id' => $this->p_campaign,
            'person_id' => $this->pickedId, 'amount' => (float) str_replace(',', '', $this->p_amount),
            'frequency' => $this->p_frequency, 'due_date' => $this->p_due, 'notes' => $this->p_notes,
        ])), __('The pledge was recorded.'))) {
            $this->unpick();
            $this->reset('p_amount', 'p_due', 'p_notes');
        }
    }

    public function withdraw(string $pledgeId): void
    {
        $this->attempt(fn () => $this->db()->table('pledges')->where('id', $pledgeId)->whereIn('status', ['active', 'fulfilled'])
            ->update(['status' => 'cancelled']), __('The pledge was withdrawn. What was already given stays on its receipts.'));
    }

    /** A pledge a member made in the app: the office confirms it (confirm_pledge), which locks it. */
    public function confirm(string $pledgeId): void
    {
        $this->step('confirm_pledge', [$pledgeId], __('The pledge was confirmed.'));
    }

    public function render()
    {
        $db = $this->db();
        $campaign = Str::isUuid($this->campaign) ? $this->campaign : null;

        return view('livewire.collections.pledges', [
            'campaigns' => $db->select(
                "select c.*, g.name as category_name,
                        (select count(*) from pledges p where p.campaign_id = c.id and p.status <> 'cancelled') as pledges,
                        (select coalesce(sum(v.pledged), 0) from v_pledge_progress v join pledges p on p.id = v.pledge_id and p.status <> 'cancelled' where v.campaign_id = c.id) as pledged,
                        (select coalesce(sum(v.paid), 0) from v_pledge_progress v where v.campaign_id = c.id) as paid
                   from pledge_campaigns c join giving_categories g on g.id = c.category_id
                  order by c.is_active desc, c.start_date desc, c.name"
            ),
            'pledges' => $db->table('pledges as p')
                ->join('pledge_campaigns as c', 'c.id', '=', 'p.campaign_id')
                ->join('v_pledge_progress as v', 'v.pledge_id', '=', 'p.id')
                ->leftJoin('people as pe', 'pe.id', '=', 'p.person_id')
                ->leftJoin('households as h', 'h.id', '=', 'p.household_id')
                ->leftJoin('groups as g', 'g.id', '=', 'p.group_id')
                ->when($campaign, fn ($q) => $q->where('p.campaign_id', $campaign))
                ->orderByRaw("(p.status = 'cancelled'), c.name, pe.last_name, pe.first_name")->limit(300)
                ->get(['p.id', 'p.person_id', 'p.amount', 'p.frequency', 'p.pledge_date', 'p.due_date', 'p.status', 'p.entered_via', 'p.confirmed_at', 'p.notes',
                    'c.name as campaign_name', 'v.paid', 'v.outstanding', 'pe.first_name', 'pe.middle_name', 'pe.last_name', 'pe.member_number',
                    'h.name as household_name', 'g.name as group_name']),
            'categories' => $db->table('giving_categories')->where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->all(),
            'openCampaigns' => $db->table('pledge_campaigns')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'canManage' => $this->allowed('pledges.manage'),
            'canConfirm' => $this->allowed('receipts.create'),
            'canReport' => $this->allowed('ledger.view|pledges.manage'),
            'currency' => $this->currency(),
        ]);
    }
}
