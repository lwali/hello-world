<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The Treasurer report (Taarifa ya Mhazini): by Sabbath, what each fund
 * collected in a period, with what it held at the start, what was paid out or
 * remitted, and what it holds at the end. Money held for the conference (A),
 * the church's own money (B), and both together. The figures are the
 * database's (treasurer_report, part 31); the screen only lays them out.
 */
#[Layout('layouts.app')]
#[Title('Treasurer report')]
class TreasurerReport extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.view';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** A month chosen from the list; it sets the two dates. */
    public string $month = '';

    public function mount(): void
    {
        $this->settle();
    }

    public function updated(string $name): void
    {
        if ($name === 'month' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->month)) {
            $this->from = $this->month;
            $this->to = date('Y-m-t', strtotime($this->month));
        } elseif ($name !== 'month') {
            $this->month = '';
        }
        $this->settle();
    }

    /** Real dates in order, a year at most; the current month when none is given. */
    private function settle(): void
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

    public function render()
    {
        $db = $this->db();
        $report = json_decode((string) $db->scalar('select treasurer_report(?, ?)', [$this->from, $this->to]), true);

        $funds = collect($report['funds']);
        // a fund with nothing at all in the period is left out of the table
        $funds = $funds->filter(fn ($f) => $f['held_at_start'] != 0 || $f['held_at_end'] != 0 || $f['collected'] != 0
            || $f['paid_out'] != 0 || $f['other'] != 0 || $f['by_sabbath'] !== [])->values();
        $sum = function ($rows) use ($report) {
            $total = ['held_at_start' => 0.0, 'collected' => 0.0, 'paid_out' => 0.0, 'other' => 0.0, 'held_at_end' => 0.0, 'by_sabbath' => []];
            foreach ($rows as $row) {
                foreach (['held_at_start', 'collected', 'paid_out', 'other', 'held_at_end'] as $key) {
                    $total[$key] += (float) $row[$key];
                }
                foreach ($report['sabbaths'] as $sabbath) {
                    $total['by_sabbath'][$sabbath] = ($total['by_sabbath'][$sabbath] ?? 0) + (float) ($row['by_sabbath'][$sabbath] ?? 0);
                }
            }

            return $total;
        };
        $conference = $funds->where('fund_class', 'conference')->values();
        $church = $funds->where('fund_class', '<>', 'conference')->values();

        return view('livewire.reports.treasurer-report', [
            'sabbaths' => $report['sabbaths'],
            'closedThrough' => $report['closed_through'],
            'sections' => [
                ['title' => __('A. Held for the conference'), 'key' => 'a', 'funds' => $conference, 'total' => $sum($conference)],
                ['title' => __('B. The church\'s own funds'), 'key' => 'b', 'funds' => $church, 'total' => $sum($church)],
            ],
            'all' => $sum($funds),
            'months' => $db->table('accounting_periods')->where('start_date', '<=', $this->today())
                ->orderByDesc('start_date')->limit(24)->pluck('start_date')
                ->mapWithKeys(fn ($start) => [$start => Labels::day($start, 'F Y')])->all(),
            'churchName' => (string) $db->table('churches')->where('id', $this->churchId())->value('name'),
            'currency' => $this->currency(),
        ]);
    }
}
