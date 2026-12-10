<?php

namespace App\Livewire\People;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Find a person by part of a name, a phone number or a member number. */
#[Layout('layouts.app')]
#[Title('People')]
class Index extends Component
{
    use StaffScreen, WithPagination;

    public const PERMISSION = 'members.view';

    #[Url(as: 'q')]
    public string $query = '';

    /** Also people who transferred out, were removed, died or were archived. */
    #[Url]
    public bool $everyone = false;

    #[Url]
    public string $status = '';

    /** Only people a teller added at the desk, whom the Clerk has still to confirm (part 25). */
    #[Url(as: 'desk')]
    public bool $toConfirm = false;

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $searching = mb_strlen(trim($this->query)) >= 2 && ! $this->toConfirm;

        if ($searching) {
            // the database's own search: best match first
            $found = $this->db()->select('select * from search_people(?, 50, ?)', [$this->query, $this->everyone ? 'true' : 'false']);
            $list = null;
        } else {
            $found = null;
            $list = $this->db()->table('people as p')
                ->selectRaw('p.id, p.member_number, p.first_name, p.middle_name, p.last_name, p.membership_status, p.phone_mobile, p.is_active, p.is_archived, p.is_provisional,
                    extract(year from p.date_of_birth)::int as birth_year,
                    (select h.name from household_members hm join households h on h.church_id = hm.church_id and h.id = hm.household_id
                      where hm.church_id = p.church_id and hm.person_id = p.id and hm.is_primary and hm.end_date is null limit 1) as household_name')
                ->when(! $this->everyone, fn ($q) => $q->where('p.is_active', true))
                ->when($this->toConfirm, fn ($q) => $q->where('p.is_provisional', true))
                ->when($this->status !== '', fn ($q) => $q->where('p.membership_status', $this->status))
                ->orderBy('p.last_name')->orderBy('p.first_name')
                ->paginate(25);
        }

        return view('livewire.people.index', [
            'found' => $found,
            'provisional' => $found ? $this->db()->table('people')->where('is_provisional', true)
                ->whereIn('id', array_column($found, 'person_id'))->pluck('id')->flip()->all() : [],
            'list' => $list,
            'canManage' => $this->allowed('members.manage'),
            'counts' => $this->db()->table('people')
                ->selectRaw("count(*) filter (where is_active) as active, count(*) filter (where is_active and membership_status = 'member') as members, count(*) as everyone, count(*) filter (where is_provisional) as to_confirm")
                ->first(),
        ]);
    }
}
