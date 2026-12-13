<?php

namespace App\Livewire\Platform;

use App\Billing\Invoices as Billing;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Platform admin: one invoice. Recording what the church paid, reversing a
 * payment recorded wrongly, cancelling the invoice. Paid in full, the
 * database renews the subscription and adds the SMS units in the same step
 * (part 40).
 */
#[Layout('layouts.app')]
class Invoice extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    #[Locked]
    public string $invoiceId;

    public string $amount = '';

    public string $receivedOn = '';

    public string $method = 'bank';

    public string $reference = '';

    public string $note = '';

    /** The payment a reversal is being written for. */
    public ?string $reversing = null;

    public string $reason = '';

    public bool $cancelling = false;

    public string $cancelReason = '';

    public function mount(string $invoice): void
    {
        abort_unless(Str::isUuid($invoice), 404);
        $row = Billing::find($this->db(), $invoice);
        abort_if($row === null, 404);
        $this->invoiceId = $row->id;
        $this->amount = (float) $row->balance > 0 ? (string) (float) $row->balance : '';
    }

    public function pay(): void
    {
        $this->validate([
            'amount' => 'required|numeric|gt:0',
            'receivedOn' => 'nullable|date',
            'method' => [Rule::in(['bank', 'mobile_money', 'cash', 'cheque', 'other'])],
        ], attributes: ['amount' => 'amount', 'receivedOn' => 'date received']);

        $done = $this->step('record_invoice_payment', [$this->invoiceId, (float) $this->amount, $this->receivedOn ?: null,
            $this->method, trim($this->reference) ?: null, trim($this->note) ?: null]);

        if ($done !== null) {
            $invoice = Billing::find($this->db(), $this->invoiceId);
            $this->notice = $invoice->status === 'paid'
                ? __('The payment was recorded. The invoice is paid in full and what it was for has been given to the church.')
                : __('The payment was recorded. :amount is left to pay.', ['amount' => Labels::money($invoice->balance)]);
            $this->reset('reference', 'note', 'receivedOn');
            $this->amount = (float) $invoice->balance > 0 ? (string) (float) $invoice->balance : '';
        }
    }

    public function openReverse(?string $paymentId): void
    {
        $this->reversing = $this->reversing === $paymentId ? null : $paymentId;
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function reverse(): void
    {
        $this->validate(['reason' => 'required|string|max:300'], attributes: ['reason' => 'reason']);

        if ($this->step('reverse_invoice_payment', [$this->reversing, trim($this->reason)],
            __('The payment was reversed. What the invoice had already given the church stays as it is: suspend the subscription or correct the SMS credit by hand if that is wanted.')) !== null) {
            $this->reversing = null;
            $this->amount = (string) (float) Billing::find($this->db(), $this->invoiceId)->balance;
        }
    }

    public function cancel(): void
    {
        $this->validate(['cancelReason' => 'required|string|max:300'], attributes: ['cancelReason' => 'reason']);

        if ($this->step('cancel_invoice', [$this->invoiceId, trim($this->cancelReason)], __('The invoice was cancelled.')) !== null) {
            $this->cancelling = false;
        }
    }

    public function render()
    {
        $db = $this->db();
        $invoice = Billing::find($db, $this->invoiceId);

        return view('livewire.platform.invoice', [
            'invoice' => $invoice,
            'lines' => Billing::lines($db, $invoice->id),
            'payments' => Billing::payments($db, $invoice->id),
        ])->title(__('Invoice :number', ['number' => $invoice->invoice_number]));
    }
}
