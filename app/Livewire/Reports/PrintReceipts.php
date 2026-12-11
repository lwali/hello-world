<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Report 8: the paper receipts of a period, one after the other, on the page
 * the browser prints (or saves as a PDF). The database chooses the receipts
 * and records every copy (create_receipt_print_run, part 8): a teller gets
 * their own, a supervisor any teller's; a voided receipt is left out; one that
 * was printed before comes again only with a reason, marked as a copy.
 */
#[Layout('layouts.app')]
#[Title('Print receipts')]
class PrintReceipts extends Component
{
    use StaffScreen;

    public const PERMISSION = 'receipts.print';

    public string $from = '';

    public string $to = '';

    public string $teller = '';

    public string $which = 'not_opted_out';

    public bool $includePrinted = false;

    public string $reason = '';

    public bool $closedDaysOnly = true;

    public ?string $printUrl = null;

    public int $count = 0;

    public function mount(): void
    {
        $this->from = $this->to = $this->today();
    }

    public function prepare(): void
    {
        $this->printUrl = null;
        $this->validate([
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
            'which' => 'required|in:not_opted_out,named,all',
            'reason' => $this->includePrinted ? 'required|string|max:200' : 'nullable|string|max:200',
        ], attributes: ['from' => 'from date', 'to' => 'to date', 'reason' => 'reason']);

        $run = $this->step('create_receipt_print_run', [
            'p_date_from' => $this->from, 'p_date_to' => $this->to,
            'p_teller_user_id' => $this->teller !== '' ? $this->teller : null,
            'p_which' => $this->which, 'p_closed_days_only' => $this->closedDaysOnly,
            'p_include_printed' => $this->includePrinted,
            'p_reprint_reason' => $this->includePrinted ? trim($this->reason) : null,
        ]);

        if ($run !== null) {
            $this->count = (int) $this->db()->table('receipt_print_runs')->where('id', $run)->value('receipts_count');
            $this->printUrl = route('receipts.print', $run);
        }
    }

    public function render()
    {
        $supervises = $this->allowed('tellers.supervise');

        return view('livewire.reports.print-receipts', [
            'supervises' => $supervises,
            'tellers' => $supervises
                ? $this->db()->table('receipts as r')->join('users as u', 'u.id', '=', 'r.issued_by')
                    ->distinct()->orderBy('u.full_name')->pluck('u.full_name', 'u.id')->all()
                : [],
            'choices' => [
                'not_opted_out' => 'Everyone except givers who asked for no paper receipt',
                'named' => 'Receipts in a person\'s name only',
                'all' => 'Every receipt',
            ],
        ]);
    }
}
