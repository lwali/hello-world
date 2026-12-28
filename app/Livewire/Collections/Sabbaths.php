<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The Sabbath reports: each Sabbath's receipts and totals, what still stands
 * in the way of closing it, and the close itself (close_sabbath). The closes
 * are one ladder: batches counted, tellers' Sabbath closes approved, then the Sabbath.
 */
#[Layout('layouts.app')]
#[Title('Sabbath close')]
class Sabbaths extends Component
{
    use StaffScreen;

    public const PERMISSION = 'sabbath.close';

    /** The Sabbath whose figures are shown below the list. */
    #[Url]
    public string $sabbath = '';

    public string $closeNotes = '';

    public string $reopenReason = '';

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }

    public function show(string $date): void
    {
        $this->sabbath = $this->sabbath === $date ? '' : $date;
        $this->resetErrorBag();
    }

    public function close(string $date): void
    {
        $closed = $this->step('close_sabbath', [$date, trim($this->closeNotes) ?: null]);

        if ($closed !== null) {
            $this->notice = __('The report for Sabbath :date is closed. Anything recorded from now on goes to the next Sabbath.', ['date' => Labels::day((string) $closed)]);
            $this->reset('closeNotes');
        }
    }

    public function reopen(string $date): void
    {
        $this->validate(['reopenReason' => 'required|string|max:300'], attributes: ['reopenReason' => 'reason']);

        if ($this->step('reopen_sabbath', [$date, $this->reopenReason], __('The Sabbath is open again. Close it once the correction is made.')) !== null) {
            $this->reset('reopenReason');
        }
    }

    public function render()
    {
        $db = $this->db();
        $church = $this->churchId();
        $selected = $this->isDate($this->sabbath) ? $this->sabbath : null;
        $today = $this->today();

        $reports = $db->table('v_sabbath_reports as s')->leftJoin('users as u', 'u.id', '=', 's.closed_by')
            ->where('s.church_id', $church)->orderByDesc('s.report_date')->limit(30)
            ->get(['s.*', 'u.full_name as closed_by_name']);

        return view('livewire.collections.sabbaths', [
            'reports' => $reports,
            'blockers' => $db->table('v_sabbath_close_blockers')->where('church_id', $church)->get()->keyBy('report_date'),
            'lastClosed' => $db->scalar('select last_closed_sabbath()'),
            'today' => $today,
            'selected' => $selected,
            'byCategory' => $selected ? $db->table('v_giving')->where('church_id', $church)->where('report_date', $selected)
                ->selectRaw("category_name, count(distinct receipt_id) as receipts, sum(amount) as total,
                             coalesce(sum(amount) filter (where payment_method = 'cash'), 0) as cash")
                ->groupBy('category_name')->orderByRaw('min(category_code)')->get() : collect(),
            'byTeller' => $selected ? $db->table('receipts as r')->leftJoin('users as u', 'u.id', '=', 'r.issued_by')
                ->where('r.report_date', $selected)->whereIn('r.status', ['issued', 'void_requested'])
                ->selectRaw("u.full_name as teller_name, count(*) as receipts, sum(r.total_amount) as total,
                             coalesce(sum(r.total_amount) filter (where r.payment_method = 'cash'), 0) as cash")
                ->groupBy('u.full_name')->orderBy('u.full_name')->get() : collect(),
            'openDays' => $selected ? $db->select('select * from open_teller_days(?)', [$selected]) : [],
            'openBatches' => $selected ? $db->select(
                "select coalesce(b.batch_number, b.label) as name, b.batch_date from collection_batches b
                  where b.status = 'open' and exists (select 1 from receipts r where r.batch_id = b.id and r.status <> 'draft' and r.report_date <= ?)
                  order by b.batch_date", [$selected]) : [],
            'funds' => $db->table('v_fund_balances')->where('church_id', $church)->orderBy('fund_class')->orderBy('name')->get(),
            'accounts' => $db->table('v_money_account_balances')->where('church_id', $church)
                ->orderByRaw("array_position(array['cash_drawer','safe','petty_cash','bank','mobile_money'], kind::text), name")->get(),
            'canClose' => $this->allowed('sabbath.close'),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
