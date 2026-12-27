<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\StaffScreen;
use App\Reports\MyCollection;
use App\Reports\Report;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's reports in one place: the nine of the old system, each for a
 * period and each as Excel or PDF, and the two that are not date-range
 * downloads (paper receipts, and a member's statement from their own page).
 * A report the user may not open is not listed.
 */
#[Layout('layouts.app')]
#[Title('Reports')]
class Index extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.view|receipts.print|receipts.create';

    public function render()
    {
        $reports = [];
        $number = ['collection-summary' => 1, 'cash-collection' => 2, 'daily-collection' => 3, 'treasurer' => 4,
            'stewardship' => 5, 'departments' => 6, 'detailed-collections' => 7, 'balances' => 9];

        foreach (Report::ALL as $key => $class) {
            if (! isset($number[$key])) {
                continue;       // listed below, without a number
            }
            $report = new $class;
            $mayOpen = collect($class::PERMISSIONS)->every(fn ($code) => $this->allowed($code));
            if ($mayOpen) {
                $reports[$number[$key]] = [
                    'title' => $report->title(), 'about' => $report->about(),
                    'url' => match ($key) {
                        'treasurer' => route('reports.treasurer'),
                        'balances' => route('reports.balances'),
                        default => route('reports.show', $key),
                    },
                ];
            }
        }
        if ($this->allowed('receipts.print')) {
            $reports[8] = [
                'title' => __('Print receipts'), 'url' => route('reports.receipts'),
                'about' => __('The paper receipts of a period, one after the other, to print or to save as a PDF.'),
            ];
        }
        ksort($reports);

        return view('livewire.reports.index', [
            'reports' => $reports,
            'mine' => $this->allowed('receipts.create') ? new MyCollection : null,
            'canSeePeople' => $this->allowed('receipts.view') && $this->allowed('members.view'),
            'canSeeCampaigns' => $this->allowed('ledger.view|pledges.manage'),
            'canSeeBudgets' => $this->allowed('budgets.manage|budgets.approve|budgets.view'),
        ]);
    }
}
