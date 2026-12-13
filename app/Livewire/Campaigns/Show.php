<?php

namespace App\Livewire\Campaigns;

use App\Livewire\Concerns\StaffScreen;
use App\Reports\CampaignReport;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One campaign's report on the screen: how far it has come against its goal,
 * month by month, pledge by pledge, with its Excel and PDF files. The tables
 * are the ones the files are written from (App\Reports\CampaignReport); the
 * figures are the database's (campaign_report, part 45), which leaves the
 * names out for a user who may not see givers.
 */
#[Layout('layouts.app')]
class Show extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.view|pledges.manage';

    /** Lines of one table shown on the screen. */
    public const SHOWN = 200;

    #[Locked]
    public string $campaignId = '';

    #[Url]
    public string $asOf = '';

    public function mount(string $campaign): void
    {
        abort_unless(Str::isUuid($campaign), 404);
        abort_unless($this->db()->table('pledge_campaigns')->where('id', $campaign)->exists(), 404);
        $this->campaignId = $campaign;
    }

    public function updatedAsOf(): void
    {
        $this->validateOnly('asOf', ['asOf' => 'nullable|date_format:Y-m-d|before_or_equal:today'], attributes: ['asOf' => 'date']);
    }

    public function render()
    {
        $db = $this->db();
        $data = CampaignReport::json($db, 'campaign_report(?, ?)', [$this->campaignId, Index::day($this->asOf, $this->today())]);

        return view('livewire.campaigns.show', [
            'campaign' => $data['campaign'],
            'totals' => $data['totals'],
            'day' => $data['as_of'],
            'document' => CampaignReport::build($db, $data),
            'currency' => $this->currency(),
            'shown' => self::SHOWN,
        ])->title($data['campaign']['name']);
    }
}
