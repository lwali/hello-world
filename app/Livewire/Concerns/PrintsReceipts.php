<?php

namespace App\Livewire\Concerns;

/**
 * Paper receipts. The database records every copy (print_receipt,
 * create_receipt_print_run) and decides who may print what; the screen then
 * links to the page the browser prints.
 */
trait PrintsReceipts
{
    /** One receipt at the desk. A second copy needs a reason. Returns the page to print, or null when refused. */
    protected function printOne(string $receiptId, ?string $reason = null): ?string
    {
        if ($this->step('print_receipt', [$receiptId, $reason]) === null) {
            return null;
        }

        $run = $this->db()->table('receipt_prints')->where('receipt_id', $receiptId)->orderByDesc('printed_at')->value('run_id');

        return route('receipts.print', $run);
    }
}
