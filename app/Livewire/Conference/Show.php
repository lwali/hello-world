<?php

namespace App\Livewire\Conference;

use App\Livewire\Concerns\PicksConference;
use App\Livewire\Concerns\PicksPeriod;
use App\Livewire\Concerns\StaffScreen;
use App\Reports\Conference\ConferenceReport;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One conference report on the screen for a period, with its Excel and PDF
 * downloads. The tables are the same ones the files are written from
 * (App\Reports\Conference), and the figures are the database's (part 43),
 * which checks on every call that the user belongs to the conference.
 */
#[Layout('layouts.app')]
class Show extends Component
{
    use PicksConference, PicksPeriod, StaffScreen;

    public const CONFERENCE = true;

    public string $key = '';

    public function mount(string $report): void
    {
        abort_unless(isset(ConferenceReport::ALL[$report]), 404);
        $this->key = $report;
    }

    /** The conference's own day: that of most of its churches. */
    protected function today(): string
    {
        return (string) $this->conference()['today'];
    }

    /** The last 24 months, newest first, for the list. */
    protected function monthChoices(): array
    {
        $first = strtotime(substr($this->today(), 0, 8).'01');
        $months = [];
        for ($back = 0; $back < 24; $back++) {
            $start = date('Y-m-d', strtotime("-{$back} months", $first));
            $months[$start] = Labels::day($start, 'F Y');
        }

        return $months;
    }

    public function render()
    {
        $report = ConferenceReport::find($this->key);
        abort_if($report === null, 404);
        $this->settleConference();
        $this->settlePeriod();
        if (! $report::RANGE) {
            // a report up to one day: never a day still to come
            $this->to = min($this->to, $this->today());
            $this->from = substr($this->to, 0, 8).'01';
        }

        return view('livewire.conference.show', [
            'report' => $report,
            'ranged' => $report::RANGE,
            'document' => $report->document($this->db(), $this->org, $this->from, $this->to),
            'months' => $this->monthChoices(),
            'choices' => $this->conferenceChoices(),
        ])->title($report->title());
    }
}
