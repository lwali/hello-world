<?php

namespace App\Livewire\Payroll;

use App\Livewire\Concerns\StaffScreen;
use App\Reports\Payroll;
use App\Support\Labels;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The approved pay runs of a period, month by month, worker by worker and
 * item by item (what went to the tax office or the pension fund in a year),
 * with its Excel and PDF files. The figures are payroll_summary's (part 46).
 */
#[Layout('layouts.app')]
#[Title('Payroll summary')]
class Summary extends Component
{
    use StaffScreen;

    public const PERMISSION = 'payroll.view|payroll.manage|payroll.approve';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $this->settle();
    }

    public function updated(): void
    {
        $this->settle();
    }

    /** Two months in order, three years at most; this year when none is given. */
    private function settle(): void
    {
        $month = fn (string $v) => preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $v) && strtotime($v) !== false ? Carbon::parse($v)->startOfMonth() : null;
        $from = $month($this->from);
        $to = $month($this->to);
        if ($from === null || $to === null || $from > $to) {
            $from = Carbon::parse($this->today())->startOfYear();
            $to = $from->copy()->addMonths(11);
        }
        if ($from->diffInMonths($to) > 35) {
            $to = $from->copy()->addMonths(35);
        }
        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
    }

    private function months(): array
    {
        $now = Carbon::parse($this->today())->startOfMonth()->addMonth();
        $choices = [];
        for ($i = 0; $i < 48; $i++) {
            $month = $now->copy()->subMonths($i)->toDateString();
            $choices[$month] = Labels::day($month, 'F Y');
        }
        foreach ([$this->from, $this->to] as $chosen) {
            $choices[$chosen] ??= Labels::day($chosen, 'F Y');
        }
        krsort($choices);

        return $choices;
    }

    public function render()
    {
        return view('livewire.payroll.summary', [
            'document' => Payroll::summary($this->db(), $this->from, $this->to),
            'months' => $this->months(),
        ]);
    }
}
