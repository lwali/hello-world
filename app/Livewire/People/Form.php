<?php

namespace App\Livewire\People;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use App\Support\Phone;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Add a person or change their details. */
#[Layout('layouts.app')]
class Form extends Component
{
    use StaffScreen;

    public const PERMISSION = 'members.manage';

    public const FIELDS = [
        'member_number', 'title', 'first_name', 'middle_name', 'last_name', 'maiden_name', 'preferred_name',
        'gender', 'date_of_birth', 'marital_status', 'email', 'phone_mobile', 'phone_alt',
        'address_line1', 'address_line2', 'city', 'region', 'occupation', 'notes',
    ];

    /** Set when the page opens; the browser cannot change it. */
    #[Locked]
    public ?string $personId = null;

    /** @var array<string, mixed> */
    public array $f = [];

    public string $membership_status = 'member';

    public bool $wants_paper_receipt = true;

    public function mount(?string $person = null): void
    {
        $this->f = array_fill_keys(self::FIELDS, '');

        if ($person !== null) {
            abort_unless(Str::isUuid($person), 404);
            $row = $this->db()->table('people')->where('id', $person)->first();
            abort_if($row === null, 404);

            $this->personId = $row->id;
            foreach (self::FIELDS as $field) {
                $this->f[$field] = (string) ($row->{$field} ?? '');
            }
            $this->membership_status = $row->membership_status;
            $this->wants_paper_receipt = (bool) $row->wants_paper_receipt;
        }
    }

    public function save()
    {
        // quick feedback only; the database's answer is final
        $this->validate([
            'f.first_name' => 'required|string|max:100',
            'f.last_name' => 'required|string|max:100',
            'f.date_of_birth' => 'nullable|date|before_or_equal:today',
            'f.email' => 'nullable|email',
            'f.gender' => ['nullable', Rule::in(array_keys(Labels::GENDER))],
            'f.marital_status' => ['nullable', Rule::in(array_keys(Labels::MARITAL_STATUS))],
            'membership_status' => [Rule::in(array_keys(Labels::MEMBERSHIP_STATUS))],
        ], attributes: [
            'f.first_name' => 'first name', 'f.last_name' => 'last name', 'f.date_of_birth' => 'date of birth', 'f.email' => 'email',
        ]);

        $country = $this->db()->table('churches')->where('id', $this->churchId())->value('country_code') ?: 'TZ';

        $values = $this->clean($this->f);
        $values['phone_mobile'] = Phone::normalize($values['phone_mobile'], $country);
        $values['phone_alt'] = Phone::normalize($values['phone_alt'], $country);
        $values['wants_paper_receipt'] = $this->wants_paper_receipt;

        $id = $this->personId;

        $saved = $this->attempt(function () use ($values, &$id) {
            if ($id === null) {
                // a new person is entered with the status they have; later changes are membership events
                $id = $this->db()->table('people')->insertGetId(
                    $values + ['church_id' => $this->churchId(), 'membership_status' => $this->membership_status]
                );
            } else {
                $this->db()->table('people')->where('id', $id)->update($values);
            }
        });

        if ($saved) {
            session()->flash('status', $this->personId === null ? __('The person was added.') : __('The changes were saved.'));

            return $this->redirectRoute('people.show', $id);
        }
    }

    public function render()
    {
        return view('livewire.people.form')->title($this->personId === null ? 'Add a person' : 'Change a person');
    }
}
