<?php

namespace App\Livewire\Conference;

use App\Livewire\Concerns\PicksConference;
use App\Livewire\Concerns\StaffScreen;
use App\Reports\Conference\ConferenceReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The conference's own page: its reports across its churches, and the churches
 * themselves. For the users a platform admin named for the conference
 * (organization_users, part 43); they read totals per church and nothing of a
 * church's givers or of its own funds.
 */
#[Layout('layouts.app')]
#[Title('Conference reports')]
class Index extends Component
{
    use PicksConference, StaffScreen;

    public const CONFERENCE = true;

    public function render()
    {
        $conference = $this->conference();
        $reports = [];
        foreach (ConferenceReport::ALL as $key => $class) {
            $report = new $class;
            $reports[$key] = ['title' => $report->title(), 'about' => $report->about(),
                'url' => route('conference.show', ['report' => $key, 'org' => $this->org])];
        }

        return view('livewire.conference.index', [
            'conference' => $conference,
            'choices' => $this->conferenceChoices(),
            'reports' => $reports,
        ]);
    }
}
