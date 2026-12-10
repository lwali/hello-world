<?php

namespace App\Livewire\Groups;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Departments, classes, choirs, committees: the church's groups, by kind. */
#[Layout('layouts.app')]
#[Title('Groups')]
class Index extends Component
{
    use StaffScreen;

    public const PERMISSION = 'members.view';

    public string $typeId = '';

    public string $name = '';

    public string $parentId = '';

    public string $newType = '';

    public string $newRole = '';

    public bool $newRoleLeads = false;

    public function create()
    {
        $this->validate(['typeId' => 'required|uuid', 'name' => 'required|string|max:120', 'parentId' => 'nullable|uuid'],
            attributes: ['typeId' => 'kind of group']);

        $id = null;
        $done = $this->attempt(function () use (&$id) {
            $id = $this->db()->table('groups')->insertGetId([
                'church_id' => $this->churchId(), 'group_type_id' => $this->typeId,
                'parent_group_id' => $this->parentId ?: null, 'name' => trim($this->name),
            ]);
        });

        if ($done) {
            return $this->redirectRoute('groups.show', $id);
        }
    }

    public function addType(): void
    {
        $this->validate(['newType' => 'required|string|max:80'], attributes: ['newType' => 'kind of group']);

        if ($this->attempt(fn () => $this->db()->table('group_types')->insert([
            'church_id' => $this->churchId(), 'name' => trim($this->newType),
            'sort_order' => 1 + (int) $this->db()->table('group_types')->max('sort_order'),
        ]), __('The kind of group was added.'))) {
            $this->reset('newType');
        }
    }

    public function addRole(): void
    {
        $this->validate(['newRole' => 'required|string|max:80'], attributes: ['newRole' => 'role']);

        if ($this->attempt(fn () => $this->db()->table('group_roles')->insert([
            'church_id' => $this->churchId(), 'name' => trim($this->newRole), 'is_leader' => $this->newRoleLeads,
            'sort_order' => 8,
        ]), __('The role was added.'))) {
            $this->reset('newRole', 'newRoleLeads');
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.groups.index', [
            'canManage' => $this->allowed('members.manage'),
            'types' => $db->table('group_types')->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
            'roles' => $db->table('group_roles')->orderBy('sort_order')->orderBy('name')->get(),
            'groups' => $db->table('groups as g')
                ->leftJoin('groups as parent', 'parent.id', '=', 'g.parent_group_id')
                ->selectRaw("g.id, g.group_type_id, g.name, g.is_active, g.meeting_day, g.meeting_place, parent.name as parent_name,
                    (select count(distinct gm.person_id) from group_memberships gm where gm.group_id = g.id and gm.end_date is null) as members,
                    (select string_agg(distinct concat_ws(' ', p.first_name, p.last_name), ', ')
                       from group_memberships gm join group_roles r on r.id = gm.role_id and r.is_leader
                       join people p on p.id = gm.person_id
                      where gm.group_id = g.id and gm.end_date is null) as leaders")
                ->orderBy('g.name')->get()->groupBy('group_type_id'),
        ]);
    }
}
