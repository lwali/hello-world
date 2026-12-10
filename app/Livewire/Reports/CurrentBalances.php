<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Current balances: what each fund holds and where the money is, today or at
 * the end of an earlier day. The two totals are the same money seen two ways.
 * The figures are the ledger's (current_balances, part 31).
 */
#[Layout('layouts.app')]
#[Title('Current balances')]
class CurrentBalances extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.view';

    #[Url]
    public string $date = '';

    public function mount(): void
    {
        $this->settle();
    }

    public function updated(): void
    {
        $this->settle();
    }

    private function settle(): void
    {
        $today = $this->today();

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date) || strtotime($this->date) === false || $this->date > $today) {
            $this->date = $today;
        }
    }

    public function render()
    {
        $db = $this->db();
        $balances = json_decode((string) $db->scalar('select current_balances(?)', [$this->date]), true);
        $funds = collect($balances['funds']);
        $accounts = collect($balances['accounts']);

        return view('livewire.reports.current-balances', [
            'conference' => $funds->where('fund_class', 'conference')->values(),
            'church' => $funds->where('fund_class', '<>', 'conference')->values(),
            'fundsTotal' => $funds->sum('balance'),
            'accounts' => $accounts,
            'accountsTotal' => $accounts->sum('balance'),
            'otherAssets' => (float) $balances['other_assets'],
            'isToday' => $this->date === $this->today(),
            'churchName' => (string) $db->table('churches')->where('id', $this->churchId())->value('name'),
            'currency' => $this->currency(),
        ]);
    }
}
