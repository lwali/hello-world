<?php

namespace App\Livewire\Households;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Households: who lives together and gives as a family. */
#[Layout('layouts.app')]
#[Title('Households')]
class Index extends Component
{
    use StaffScreen, WithPagination;

    public const PERMISSION = 'members.view';

    #[Url(as: 'q')]
    public string $query = '';

    public string $name = '';

    public function updatedQuery(): void
    {
        $this->resetPage();
    }

    public function create()
    {
        $this->validate(['name' => 'required|string|max:120']);

        $id = null;
        $done = $this->attempt(function () use (&$id) {
            $id = $this->db()->table('households')->insertGetId(['church_id' => $this->churchId(), 'name' => trim($this->name)]);
        });

        if ($done) {
            return $this->redirectRoute('households.show', $id);
        }
    }

    public function render()
    {
        return view('livewire.households.index', [
            'canManage' => $this->allowed('members.manage'),
            'households' => $this->db()->table('households as h')
                ->leftJoin('people as head', 'head.id', '=', 'h.head_person_id')
                ->selectRaw("h.id, h.name, h.city, h.phone, h.is_active,
                    concat_ws(' ', head.first_name, head.last_name) as head_name,
                    (select count(*) from household_members hm where hm.household_id = h.id and hm.end_date is null) as members")
                ->when(trim($this->query) !== '', fn ($q) => $q->where('h.name', 'ilike', '%'.addcslashes(trim($this->query), '%_\\').'%'))
                ->orderBy('h.name')
                ->paginate(25),
        ]);
    }
}
