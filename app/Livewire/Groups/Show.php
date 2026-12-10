<?php

namespace App\Livewire\Groups;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** One group: its details and the people in it, each with a role. */
#[Layout('layouts.app')]
class Show extends Component
{
    use PicksPeople, StaffScreen;

    public const PERMISSION = 'members.view';

    /** Set when the page opens; the browser cannot change it. */
    #[Locked]
    public string $groupId;

    public string $name = '';

    public string $typeId = '';

    public string $description = '';

    public string $meetingDay = '';

    public string $meetingPlace = '';

    public bool $is_active = true;

    public string $roleId = '';

    public string $termLabel = '';

    public function mount(string $group): void
    {
        abort_unless(Str::isUuid($group), 404);
        $row = $this->db()->table('groups')->where('id', $group)->first();
        abort_if($row === null, 404);

        $this->groupId = $row->id;
        $this->name = $row->name;
        $this->typeId = $row->group_type_id;
        $this->description = (string) $row->description;
        $this->meetingDay = $row->meeting_day === null ? '' : (string) $row->meeting_day;
        $this->meetingPlace = (string) $row->meeting_place;
        $this->is_active = (bool) $row->is_active;
        $this->roleId = (string) $this->db()->table('group_roles')->where('name', 'Member')->value('id');
    }

    public function save(): void
    {
        $this->validate(['name' => 'required|string|max:120', 'typeId' => 'required|uuid', 'meetingDay' => 'nullable|integer|between:0,6']);

        $this->attempt(fn () => $this->db()->table('groups')->where('id', $this->groupId)->update([
            'name' => trim($this->name), 'group_type_id' => $this->typeId,
            'description' => trim($this->description) ?: null,
            'meeting_day' => $this->meetingDay === '' ? null : (int) $this->meetingDay,
            'meeting_place' => trim($this->meetingPlace) ?: null,
            'is_active' => $this->is_active,
        ]), __('The changes were saved.'));
    }

    public function add(): void
    {
        if ($this->pickedId === null) {
            $this->addError('find', __('Choose a person first.'));

            return;
        }
        $this->validate(['roleId' => 'required|uuid', 'termLabel' => 'nullable|string|max:30'], attributes: ['roleId' => 'role']);

        $done = $this->attempt(fn () => $this->db()->table('group_memberships')->insert([
            'church_id' => $this->churchId(), 'group_id' => $this->groupId, 'person_id' => $this->pickedId,
            'role_id' => $this->roleId, 'term_label' => trim($this->termLabel) ?: null,
            'start_date' => $this->db()->scalar('select church_today()'),
        ]), __('They were placed in the group.'));

        if ($done) {
            $this->unpick();
        }
    }

    public function takeOut(string $membershipId): void
    {
        $this->attempt(fn () => $this->db()->table('group_memberships')->where('id', $membershipId)
            ->where('group_id', $this->groupId)->update(['end_date' => $this->db()->scalar('select church_today()')]),
            __('They were taken out of the group.'));
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.groups.show', [
            'canManage' => $this->allowed('members.manage'),
            'types' => $db->table('group_types')->orderBy('sort_order')->pluck('name', 'id')->all(),
            'roles' => $db->table('group_roles')->orderBy('sort_order')->pluck('name', 'id')->all(),
            'members' => $db->table('group_memberships as gm')
                ->join('people as p', 'p.id', '=', 'gm.person_id')->join('group_roles as r', 'r.id', '=', 'gm.role_id')
                ->where('gm.group_id', $this->groupId)->whereNull('gm.end_date')
                ->selectRaw("gm.id, p.id as person_id, concat_ws(' ', p.first_name, nullif(btrim(p.middle_name), ''), p.last_name) as name,
                    r.name as role_name, r.is_leader, gm.term_label, gm.start_date, p.phone_mobile")
                ->orderByDesc('r.is_leader')->orderBy('r.sort_order')->orderBy('p.last_name')->orderBy('p.first_name')
                ->get(),
        ])->title($this->name);
    }
}
