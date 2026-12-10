<?php

namespace App\Livewire\Ledger;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The month close and the year end. A month is closed in order, once it has
 * ended and its last Sabbath is closed (close_accounting_period); only the
 * latest closed month is reopened, with a reason (reopen_accounting_period).
 * A year is closed once every month of it is (close_fiscal_year). The rules
 * are the database's (parts 16 and 21); the screen shows what stands in the
 * way (v_accounting_periods, v_fiscal_years) and what the database answered.
 */
#[Layout('layouts.app')]
#[Title('Month close')]
class MonthClose extends Component
{
    use StaffScreen;

    public const PERMISSION = 'ledger.close_period';

    public string $closeNotes = '';

    public string $reopenReason = '';

    public string $yearNotes = '';

    public string $yearReopenReason = '';

    /** What the database warned about at the last close. */
    public array $warnings = [];

    public function mount(): void
    {
        // the next fiscal year is created ahead of time; opening this screen is a good moment to look
        try {
            DatabaseFunction::call('ensure_next_fiscal_year');
        } catch (DatabaseRefusal) {
            // a church that can only read its records gets no new year until it is renewed
        }
    }

    public function close(string $periodId): void
    {
        abort_unless(Str::isUuid($periodId), 404);
        $this->warnings = [];
        $result = $this->step('close_accounting_period', [$periodId, trim($this->closeNotes) ?: null]);

        if ($result !== null) {
            $result = json_decode((string) $result, true);
            $this->notice = __('The month :from to :to is closed. Nothing more is posted into it.', [
                'from' => Labels::day($result['start_date']), 'to' => Labels::day($result['end_date']),
            ]);
            if ($result['unreconciled_receipts'] > 0) {
                $this->warnings[] = trans_choice(':count bank or mobile money receipt of this month is not matched to a statement yet.|:count bank or mobile money receipts of this month are not matched to a statement yet.', $result['unreconciled_receipts']);
            }
            if ($result['unclaimed_statement_lines'] > 0) {
                $this->warnings[] = trans_choice(':count statement line of this month shows money in that no receipt claims.|:count statement lines of this month show money in that no receipt claims.', $result['unclaimed_statement_lines']);
            }
            $this->reset('closeNotes');
        }
    }

    public function reopen(string $periodId): void
    {
        abort_unless(Str::isUuid($periodId), 404);
        $this->warnings = [];
        $this->validate(['reopenReason' => 'required|string|max:300'], attributes: ['reopenReason' => 'reason']);

        if ($this->step('reopen_accounting_period', [$periodId, $this->reopenReason], __('The month is open again. Close it once the correction is made.')) !== null) {
            $this->reset('reopenReason');
        }
    }

    public function closeYear(string $yearId): void
    {
        abort_unless(Str::isUuid($yearId), 404);
        $this->warnings = [];
        $result = $this->step('close_fiscal_year', [$yearId, trim($this->yearNotes) ?: null]);

        if ($result !== null) {
            $result = json_decode((string) $result, true);
            $this->notice = __('Fiscal year :year is closed. Income :income, expenses :expenses, result :result.', [
                'year' => $result['fiscal_year'], 'income' => Labels::money($result['income']),
                'expenses' => Labels::money($result['expenses']), 'result' => Labels::money($result['result']),
            ]);
            $this->reset('yearNotes');
        }
    }

    public function reopenYear(string $yearId): void
    {
        abort_unless(Str::isUuid($yearId), 404);
        $this->warnings = [];
        $this->validate(['yearReopenReason' => 'required|string|max:300'], attributes: ['yearReopenReason' => 'reason']);

        if ($this->step('reopen_fiscal_year', [$yearId, $this->yearReopenReason], __('The fiscal year is open again and its year-end entry is taken back.')) !== null) {
            $this->reset('yearReopenReason');
        }
    }

    public function render()
    {
        $db = $this->db();
        $today = $this->today();

        // every month that has started and is still open, and the last twelve closed ones
        $periods = $db->table('v_accounting_periods')->where('start_date', '<=', $today)
            ->orderByDesc('start_date')->limit(36)->get()
            ->filter(fn ($p) => $p->status === 'open' || $p->start_date >= date('Y-m-d', strtotime($today.' -13 months')))->values();

        // the month that is next to close: the earliest open month
        $next = $periods->where('status', 'open')->sortBy('start_date')->first();
        $openWork = $next ? json_decode((string) $db->scalar('select accounting_period_open_work(?)', [$next->id]), true) : [];

        return view('livewire.ledger.month-close', [
            'periods' => $periods,
            'next' => $next,
            'openWork' => array_filter($openWork ?? []),
            'years' => $db->table('v_fiscal_years')->orderByDesc('start_date')->limit(6)->get(),
            'today' => $today,
            'tz' => $this->timezone(),
        ]);
    }
}
