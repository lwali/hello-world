<?php

namespace App\Livewire\Households;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use App\Support\Phone;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** One household: its details and the people in it. */
#[Layout('layouts.app')]
class Show extends Component
{
    use PicksPeople, StaffScreen;

    public const PERMISSION = 'members.view';

    public const FIELDS = ['name', 'address_line1', 'city', 'region', 'phone'];

    /** Set when the page opens; the browser cannot change it. */
    #[Locked]
    public string $householdId;

    /** @var array<string, string> */
    public array $f = [];

    public bool $is_active = true;

    public string $role = 'other';

    public function mount(string $household): void
    {
        abort_unless(Str::isUuid($household), 404);
        $row = $this->db()->table('households')->where('id', $household)->first();
        abort_if($row === null, 404);

        $this->householdId = $row->id;
        foreach (self::FIELDS as $field) {
            $this->f[$field] = (string) ($row->{$field} ?? '');
        }
        $this->is_active = (bool) $row->is_active;
    }

    public function save(): void
    {
        $this->validate(['f.name' => 'required|string|max:120'], attributes: ['f.name' => 'name']);

        $values = $this->clean($this->f);
        $values['phone'] = Phone::normalize($values['phone'],
            $this->db()->table('churches')->where('id', $this->churchId())->value('country_code') ?: 'TZ');
        $values['is_active'] = $this->is_active;

        $this->attempt(fn () => $this->db()->table('households')->where('id', $this->householdId)->update($values), __('The changes were saved.'));
    }

    public function add(): void
    {
        if ($this->pickedId === null) {
            $this->addError('find', __('Choose a person first.'));

            return;
        }
        $this->validate(['role' => [Rule::in(array_keys(Labels::HOUSEHOLD_ROLE))]]);

        $person = $this->pickedId;
        $today = (string) $this->db()->scalar('select church_today()');

        $done = $this->attempt(function () use ($person, $today) {
            $db = $this->db();
            // a person has one main household: leave the present one first
            $db->table('household_members')->where('person_id', $person)->whereNull('end_date')
                ->where('household_id', '<>', $this->householdId)->update(['end_date' => $today]);
            $db->table('household_members')->updateOrInsert(
                ['church_id' => $this->churchId(), 'household_id' => $this->householdId, 'person_id' => $person],
                ['role' => $this->role, 'is_primary' => true, 'end_date' => null],
            );
            if ($this->role === 'head') {
                $db->table('households')->where('id', $this->householdId)->update(['head_person_id' => $person]);
            }
        }, __('They were added to the household.'));

        if ($done) {
            $this->unpick();
        }
    }

    public function setRole(string $personId, string $role): void
    {
        abort_unless(isset(Labels::HOUSEHOLD_ROLE[$role]), 404);

        $this->attempt(function () use ($personId, $role) {
            $db = $this->db();
            $db->table('household_members')->where('household_id', $this->householdId)->where('person_id', $personId)->update(['role' => $role]);
            if ($role === 'head') {
                $db->table('households')->where('id', $this->householdId)->update(['head_person_id' => $personId]);
            } else {
                $db->table('households')->where('id', $this->householdId)->where('head_person_id', $personId)->update(['head_person_id' => null]);
            }
        }, 'Saved.');
    }

    public function takeOut(string $personId): void
    {
        $today = (string) $this->db()->scalar('select church_today()');

        $this->attempt(function () use ($personId, $today) {
            $this->db()->table('household_members')->where('household_id', $this->householdId)->where('person_id', $personId)->update(['end_date' => $today]);
            $this->db()->table('households')->where('id', $this->householdId)->where('head_person_id', $personId)->update(['head_person_id' => null]);
        }, __('They were taken out of the household.'));
    }

    public function render()
    {
        return view('livewire.households.show', [
            'canManage' => $this->allowed('members.manage'),
            'members' => $this->db()->table('household_members as hm')->join('people as p', 'p.id', '=', 'hm.person_id')
                ->where('hm.household_id', $this->householdId)->whereNull('hm.end_date')
                ->selectRaw("p.id, concat_ws(' ', p.first_name, nullif(btrim(p.middle_name), ''), p.last_name) as name, hm.role, p.date_of_birth, p.phone_mobile, p.membership_status")
                ->orderByRaw("array_position(array['head','spouse','child','relative','other'], hm.role::text), p.date_of_birth")
                ->get(),
        ])->title($this->f['name']);
    }
}
