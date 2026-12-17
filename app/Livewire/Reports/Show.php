<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\PicksPeriod;
use App\Livewire\Concerns\StaffScreen;
use App\Reports\Report;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One report on the screen for a period, with its Excel and PDF downloads.
 * The tables are the same ones the files are written from (App\Reports), and
 * the figures are the database's (part 36), which checks the permission again.
 * A long list shows its first lines here; the files hold all of it.
 */
#[Layout('layouts.app')]
class Show extends Component
{
    use PicksPeriod, StaffScreen;

    /** Lines of one table shown on the screen. */
    public const SHOWN = 200;

    public string $key = '';

    public function mount(string $report): void
    {
        $class = Report::ALL[$report] ?? null;
        abort_if($class === null, 404);
        abort_unless(collect($class::PERMISSIONS)->every(fn ($code) => $this->allowed($code)), 403);
        $this->key = $report;

        // a report of the day opens on today unless the address names its dates
        if ($class::DAILY && ! request()->has('from') && ! request()->has('to')) {
            $this->from = $this->to = $this->today();
        }
    }

    public function render()
    {
        $report = Report::find($this->key);
        abort_if($report === null, 404);

        return view('livewire.reports.show', [
            'report' => $report,
            'document' => $report->document($this->db(), $this->from, $this->to),
            'months' => $this->monthChoices(),
            'shown' => self::SHOWN,
        ])->title($report->title());
    }
}
