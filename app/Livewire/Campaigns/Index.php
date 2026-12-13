<?php

namespace App\Livewire\Campaigns;

use App\Livewire\Concerns\StaffScreen;
use App\Reports\CampaignReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Every campaign of the church on one line: its goal, what is pledged, what
 * has been received and what is still expected. The figures are the
 * database's (campaigns_overview, part 45), which checks who asks. Campaigns
 * and pledges themselves are kept on the Pledges screen.
 */
#[Layout('layouts.app')]
#[Title('Campaign reports')]
class Index extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.view|pledges.manage';

    /** The day the campaigns are read for; '' is today. */
    #[Url]
    public string $asOf = '';

    public function updatedAsOf(): void
    {
        $this->validateOnly('asOf', ['asOf' => 'nullable|date_format:Y-m-d|before_or_equal:today'], attributes: ['asOf' => 'date']);
    }

    /** The day asked for, or null for today; a date that makes no sense is today. */
    public static function day(string $asked, string $today): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked) && strtotime($asked) !== false && $asked <= $today ? $asked : null;
    }

    public function render()
    {
        $data = CampaignReport::json($this->db(), 'campaigns_overview(?)', [self::day($this->asOf, $this->today())]);

        return view('livewire.campaigns.index', [
            'campaigns' => $data['campaigns'],
            'day' => $data['as_of'],
            'currency' => $this->currency(),
            'canKeep' => $this->allowed('pledges.manage|receipts.create'),
        ]);
    }
}
