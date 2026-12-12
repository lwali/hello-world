<?php

namespace App\Livewire\Member;

use App\Livewire\Concerns\MemberScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The member's own giving statement for a year or any two dates: the totals
 * per giving, every receipt with its lines, and their pledges. The figures are
 * my_statement's (part 13): the same document the office prints for them.
 */
#[Layout('layouts.member')]
#[Title('My giving')]
class Giving extends Component
{
    use MemberScreen;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** 'sabbath' (like the church's reports) or 'actual' (the date of each receipt) */
    #[Url]
    public string $basis = 'actual';

    public string $year = '';

    public function mount(): void
    {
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
            $year = substr((string) $this->frame->today, 0, 4);
            $this->from = $year.'-01-01';
            $this->to = $year.'-12-31';
            $this->year = $year;
        }
        if (! in_array($this->basis, ['sabbath', 'actual'], true)) {
            $this->basis = 'actual';
        }
    }

    public function render()
    {
        $db = $this->db();
        $thisYear = (int) substr((string) $this->frame->today, 0, 4);
        $first = (int) substr((string) ($db->table('v_my_receipts')->min('receipt_date') ?? $this->frame->today), 0, 4);

        return view('livewire.member.giving', [
            'statement' => json_decode((string) $db->scalar('select my_statement(?, ?, ?)', [$this->from, $this->to, $this->basis === 'actual']), true),
            'years' => range($thisYear, min($first, $thisYear)),
        ]);
    }
}
