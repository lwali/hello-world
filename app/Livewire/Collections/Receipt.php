<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\PrintsReceipts;
use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One receipt: what it says, its messages and paper copies, and the steps that
 * can still be taken on it. A void is asked for by one person and decided by
 * another; the database refuses anything else.
 */
#[Layout('layouts.app')]
#[Title('Receipt')]
class Receipt extends Component
{
    use PrintsReceipts, StaffScreen;

    public const PERMISSION = 'receipts.view';

    public string $receiptId;

    public string $voidReason = '';

    public string $rejectReason = '';

    public string $newSabbath = '';

    public string $moveReason = '';

    public string $printReason = '';

    public ?string $printUrl = null;

    /** The message being resent, and the address to send it to. */
    public ?string $resending = null;

    public string $resendAddress = '';

    public function mount(string $receipt): void
    {
        abort_unless(Str::isUuid($receipt), 404);
        $this->receiptId = $receipt;
        abort_if($this->receipt() === null, 404);
    }

    private function receipt(): ?object
    {
        return $this->db()->table('receipts as r')
            ->leftJoin('people as p', 'p.id', '=', 'r.person_id')
            ->join('money_accounts as m', 'm.id', '=', 'r.money_account_id')
            ->leftJoin('collection_batches as b', 'b.id', '=', 'r.batch_id')
            ->leftJoin('journal_entries as e', 'e.id', '=', 'r.journal_entry_id')
            ->where('r.id', $this->receiptId)->where('r.status', '<>', 'draft')
            ->selectRaw('r.*, p.first_name, p.middle_name, p.last_name, p.member_number, p.is_provisional,
                m.name as account_name, coalesce(b.batch_number, b.label) as batch_name, b.status as batch_status, e.entry_number,
                (select full_name from users where id = r.issued_by) as issued_by_name,
                (select full_name from users where id = r.void_requested_by) as void_requested_by_name,
                (select full_name from users where id = r.voided_by) as voided_by_name,
                (select full_name from users where id = r.void_rejected_by) as void_rejected_by_name,
                (select full_name from users where id = r.report_date_set_by) as report_date_set_by_name')
            ->first();
    }

    public function requestVoid(): void
    {
        $this->validate(['voidReason' => 'required|string|max:300'], attributes: ['voidReason' => 'reason']);

        if ($this->step('request_receipt_void', [$this->receiptId, $this->voidReason],
            __('The void was asked for. A second person has to approve it.')) !== null) {
            $this->reset('voidReason');
        }
    }

    public function approveVoid(): void
    {
        $this->step('approve_receipt_void', [$this->receiptId], __('The receipt is voided and reversed in the ledger.'));
    }

    public function rejectVoid(): void
    {
        $this->validate(['rejectReason' => 'required|string|max:300'], attributes: ['rejectReason' => 'reason']);

        if ($this->step('reject_receipt_void', [$this->receiptId, $this->rejectReason], __('The void was refused. The receipt stands.')) !== null) {
            $this->reset('rejectReason');
        }
    }

    public function move(): void
    {
        $this->validate(['newSabbath' => 'required|date', 'moveReason' => 'required|string|max:300'],
            attributes: ['newSabbath' => 'Sabbath', 'moveReason' => 'reason']);

        if ($this->step('move_receipt_report_date', [$this->receiptId, $this->newSabbath, $this->moveReason],
            __('The receipt was moved to the other Sabbath\'s report.')) !== null) {
            $this->reset('newSabbath', 'moveReason');
        }
    }

    public function sendNow(): void
    {
        $sent = $this->step('release_held_notifications', [$this->receiptId]);

        if ($sent !== null) {
            $this->notice = ((int) $sent).' '.((int) $sent === 1 ? 'message was' : 'messages were').' handed to the sender.';
        }
    }

    public function startResend(string $messageId): void
    {
        $this->resending = $messageId;
        $this->resendAddress = (string) $this->db()->table('notification_outbox')
            ->where('id', $messageId)->where('receipt_id', $this->receiptId)->value('recipient_address');
    }

    public function resend(): void
    {
        $this->validate(['resendAddress' => 'required|string|max:160'], attributes: ['resendAddress' => 'phone number or email address']);

        if ($this->step('resend_notification', [$this->resending, $this->resendAddress], __('A fresh copy of the message was handed to the sender.')) !== null) {
            $this->reset('resending', 'resendAddress');
        }
    }

    public function printCopy(): void
    {
        $this->printUrl = $this->printOne($this->receiptId, trim($this->printReason) ?: null);

        if ($this->printUrl !== null) {
            $this->reset('printReason');
        }
    }

    public function render()
    {
        $db = $this->db();
        $receipt = $this->receipt();
        $mine = $receipt->issued_by === $this->userId();
        $supervises = $this->allowed('tellers.supervise');

        return view('livewire.collections.receipt', [
            'receipt' => $receipt,
            'lines' => $db->table('receipt_lines as l')->join('giving_categories as c', 'c.id', '=', 'l.category_id')
                ->leftJoin('pledges as pl', 'pl.id', '=', 'l.pledge_id')->leftJoin('pledge_campaigns as pc', 'pc.id', '=', 'pl.campaign_id')
                ->where('l.receipt_id', $receipt->id)->orderBy('l.line_no')
                ->get(['l.line_no', 'l.amount', 'l.memo', 'c.name', 'c.name_local', 'pc.name as campaign']),
            'messages' => $db->table('notification_outbox')->where('receipt_id', $receipt->id)->orderBy('created_at')
                ->get(['id', 'event_type', 'channel', 'audience', 'recipient_name', 'recipient_address', 'rendered_body', 'status',
                    'cancelled_reason', 'attempts', 'last_error', 'sent_at', 'delivered_at', 'delivery_status', 'resend_of', 'created_at']),
            'prints' => $db->table('receipt_prints as x')->leftJoin('users as u', 'u.id', '=', 'x.printed_by')
                ->where('x.receipt_id', $receipt->id)->orderBy('x.copy_number')
                ->get(['x.copy_number', 'x.reason', 'x.printed_at', 'x.run_id', 'u.full_name']),
            'trail' => $db->table('approval_actions as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->where('a.document_type', 'receipt')->where('a.document_id', $receipt->id)->orderBy('a.acted_at')
                ->get(['a.action', 'a.comment', 'a.acted_at', 'u.full_name']),
            'moves' => $db->table('receipt_report_date_moves as mv')->leftJoin('users as u', 'u.id', '=', 'mv.moved_by')
                ->where('mv.receipt_id', $receipt->id)->orderBy('mv.moved_at')
                ->get(['mv.old_report_date', 'mv.new_report_date', 'mv.reason', 'mv.moved_at', 'u.full_name']),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
            'canAskVoid' => $receipt->status === 'issued' && $this->allowed('receipts.void.request'),
            'canDecideVoid' => $receipt->status === 'void_requested' && $this->allowed('receipts.void.approve'),
            'askedByMe' => $receipt->void_requested_by === $this->userId(),
            'canMove' => in_array($receipt->status, ['issued', 'void_requested'], true) && $this->allowed('receipts.report_date'),
            'canSend' => $receipt->status === 'issued' && ($mine || $supervises),
            'canResend' => $mine || $supervises || $this->allowed('notifications.manage'),
            'canPrint' => $receipt->status === 'issued' && $this->allowed('receipts.print') && ($mine || $supervises),
            'canIssue' => $this->allowed('receipts.create'),
        ]);
    }
}
