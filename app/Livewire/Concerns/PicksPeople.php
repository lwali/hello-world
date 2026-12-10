<?php

namespace App\Livewire\Concerns;

use App\Support\Labels;
use Illuminate\Support\Facades\DB;

/**
 * A small "find a person" box for screens that link people together. It uses
 * the database's own search (search_people), as the teller's desk will.
 */
trait PicksPeople
{
    public string $find = '';

    public ?string $pickedId = null;

    public ?string $pickedName = null;

    /** @return list<object> */
    public function foundPeople(): array
    {
        if (mb_strlen(trim($this->find)) < 2 || $this->pickedId !== null) {
            return [];
        }

        return DB::connection('staff')->select('select * from search_people(?, 8)', [$this->find]);
    }

    public function pick(string $id): void
    {
        $person = DB::connection('staff')->table('people')->where('id', $id)->first();

        if ($person) {
            $this->pickedId = $person->id;
            $this->pickedName = Labels::name($person).($person->member_number ? " ({$person->member_number})" : '');
            $this->find = '';
        }
    }

    public function unpick(): void
    {
        $this->pickedId = $this->pickedName = null;
        $this->find = '';
    }
}
