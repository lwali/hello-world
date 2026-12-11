<?php

namespace App\Livewire\Concerns;

use App\Support\Labels;
use Livewire\Attributes\Url;

/**
 * The period of a report: a month chosen from the list, or two dates. Kept
 * in the address, so a report can be bookmarked. Always real dates in order,
 * a year at most; the current month when none is given.
 */
trait PicksPeriod
{
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** A month chosen from the list; it sets the two dates. */
    public string $month = '';

    public function mountPicksPeriod(): void
    {
        $this->settlePeriod();
    }

    public function updatedPicksPeriod(string $name): void
    {
        if ($name === 'month' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->month)) {
            $this->from = $this->month;
            $this->to = date('Y-m-t', strtotime($this->month));
        } elseif (in_array($name, ['from', 'to'], true)) {
            $this->month = '';
        }
        $this->settlePeriod();
    }

    protected function settlePeriod(): void
    {
        $date = fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;

        if (! $date($this->from) || ! $date($this->to) || $this->from > $this->to) {
            $this->from = substr($this->today(), 0, 8).'01';
            $this->to = date('Y-m-t', strtotime($this->from));
        }
        if (strtotime($this->to) - strtotime($this->from) > 366 * 86400) {
            $this->to = date('Y-m-d', strtotime($this->from.' +1 year -1 day'));
        }
    }

    /** The last 24 months, newest first, for the list. */
    protected function monthChoices(): array
    {
        return $this->db()->table('accounting_periods')->where('start_date', '<=', $this->today())
            ->orderByDesc('start_date')->limit(24)->pluck('start_date')
            ->mapWithKeys(fn ($start) => [$start => Labels::day($start, 'F Y')])->all();
    }
}
