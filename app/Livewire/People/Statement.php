<?php

namespace App\Livewire\People;

use App\Livewire\Concerns\StaffScreen;
use App\Reports\MemberStatement;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * A person's giving statement for the office: a year, or any two dates, by
 * Sabbath like every church report or by the actual date (for example a
 * calendar year for tax). To print it, download the PDF. The figures are
 * member_statement's (part 13), which needs 'receipts.view'.
 */
#[Layout('layouts.app')]
#[Title('Giving statement')]
class Statement extends Component
{
    use StaffScreen;

    public const PERMISSION = 'receipts.view';

    #[Locked]
    public string $personId;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** 'sabbath' or 'actual' */
    #[Url]
    public string $basis = 'sabbath';

    public string $year = '';

    public function mount(string $person): void
    {
        abort_unless($this->allowed('members.view'), 403);
        abort_unless($this->db()->table('people')->where('id', $person)->exists(), 404);
        $this->personId = $person;
        $this->settle();
    }

    public function updated(string $name): void
    {
        if ($name === 'year' && preg_match('/^\d{4}$/', $this->year)) {
            $this->from = $this->year.'-01-01';
            $this->to = $this->year.'-12-31';
        } elseif (in_array($name, ['from', 'to'], true)) {
            $this->year = '';
        }
        $this->settle();
    }

    /** Real dates in order; this year when none is given. */
    private function settle(): void
    {
        $date = fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;

        if (! $date($this->from) || ! $date($this->to) || $this->from > $this->to) {
            $year = substr($this->today(), 0, 4);
            $this->from = $year.'-01-01';
            $this->to = $year.'-12-31';
            $this->year = $year;
        }
        if (! in_array($this->basis, ['sabbath', 'actual'], true)) {
            $this->basis = 'sabbath';
        }
    }

    public function render()
    {
        $db = $this->db();
        $data = MemberStatement::figures($db, $this->personId, $this->from, $this->to, $this->basis === 'actual');
        $thisYear = (int) substr($this->today(), 0, 4);

        return view('livewire.people.statement', [
            'person' => $db->table('people')->where('id', $this->personId)->first(),
            'data' => $data,
            'document' => MemberStatement::document($data),
            'years' => array_combine(range($thisYear, $thisYear - 5), range($thisYear, $thisYear - 5)),
            'bases' => ['sabbath' => __('By Sabbath, like the church\'s reports'), 'actual' => __('By the actual date')],
            'name' => Labels::name($db->table('people')->where('id', $this->personId)->first()),
        ]);
    }
}
