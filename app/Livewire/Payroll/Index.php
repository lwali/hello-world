<?php

namespace App\Livewire\Payroll;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's pay runs, one a month: prepared by whoever keeps the payroll,
 * approved by someone else, and paid through expense requests and payment
 * vouchers like any other expense. Every step and every figure is the
 * database's (part 46), which also keeps pay from those who may not see it.
 */
#[Layout('layouts.app')]
#[Title('Payroll')]
class Index extends Component
{
    use StaffScreen;

    public const PERMISSION = 'payroll.view|payroll.manage|payroll.approve';

    public string $month = '';

    public string $payDate = '';

    public function mount(): void
    {
        $this->month = array_key_first($this->monthChoices()) ?? '';
    }

    /** Last month, this month and the next, without those that already have a run. */
    private function monthChoices(): array
    {
        $now = Carbon::parse($this->today())->startOfMonth();
        $taken = $this->db()->table('payroll_runs')->where('status', '<>', 'cancelled')->pluck('period_month')->all();
        $choices = [];
        foreach ([0, 1, -1, -2] as $offset) {
            $month = $now->copy()->addMonths($offset)->toDateString();
            if (! in_array($month, $taken, true)) {
                $choices[$month] = Labels::day($month, 'F Y');
            }
        }

        return $choices;
    }

    public function prepare(): void
    {
        $this->validate(['month' => 'required|date_format:Y-m-d', 'payDate' => 'nullable|date'], attributes: ['month' => 'month', 'payDate' => 'pay date']);
        $run = $this->step('prepare_payroll_run', [$this->month, $this->payDate ?: null]);
        if ($run !== null) {
            $this->redirectRoute('payroll.run', ['run' => $run]);
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.payroll.index', [
            'runs' => $db->table('v_payroll_runs')->orderByDesc('period_month')->orderByDesc('prepared_at')->limit(60)->get(),
            'workers' => $db->table('payroll_workers')->where('is_active', true)->count(),
            'months' => $this->monthChoices(),
            'canManage' => $this->allowed('payroll.manage'),
            'currency' => $this->currency(),
            'year' => substr($this->today(), 0, 4),
        ]);
    }
}
