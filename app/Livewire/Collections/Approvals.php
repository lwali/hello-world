<?php

namespace App\Livewire\Collections;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * What waits for a second person or a supervisor: cash hand-overs to receive,
 * receipt voids to decide, tellers' Sabbath closes to approve (part 61) and batches not counted.
 * Each part shows only to someone who holds its permission, and the database
 * checks it again: nobody approves what they asked for themselves.
 */
#[Layout('layouts.app')]
#[Title('Tellers and approvals')]
class Approvals extends Component
{
    use StaffScreen;

    public const PERMISSION = 'tellers.supervise|teller_closes.approve|transfers.approve|receipts.void.approve';

    public function approveHandover(string $transferId): void
    {
        $number = $this->step('approve_money_transfer', [$transferId]);

        if ($number !== null) {
            $this->notice = __('The hand-over was received and posted as :number.', ['number' => $number]);
        }
    }

    /** The hand-over being refused, while its reason is typed. */
    public ?string $refusing = null;

    public string $refuseReason = '';

    public function startRefusal(string $transferId): void
    {
        $this->refusing = $this->refusing === $transferId ? null : $transferId;
        $this->reset('refuseReason');
        $this->resetErrorBag();
    }

    public function refuseHandover(): void
    {
        if ($this->step('reject_money_transfer', [$this->refusing, $this->refuseReason],
            __('The hand-over was refused. The cash stays in the teller\'s drawer.')) !== null) {
            $this->reset('refusing', 'refuseReason');
        }
    }

    /** A teller's Sabbath close (part 61): approved by the Treasurer or the Assistant Treasurer, never by the teller. */
    public function approveClose(string $closureId): void
    {
        $released = $this->step('approve_teller_close', [$closureId]);

        if ($released !== null) {
            $released = (int) $released;
            $this->notice = __('The Sabbath close is approved; the teller can record again.').' '.($released === 0 ? __('No messages were waiting.')
                : trans_choice(':count message was handed to the sender.|:count messages were handed to the sender.', $released));
        }
    }

    /** The close being sent back, while its reason is typed. */
    public ?string $sendingBack = null;

    public string $sendBackReason = '';

    public function startSendBack(string $closureId): void
    {
        $this->sendingBack = $this->sendingBack === $closureId ? null : $closureId;
        $this->reset('sendBackReason');
        $this->resetErrorBag();
    }

    public function sendBackClose(): void
    {
        if ($this->step('reject_teller_close', [$this->sendingBack, $this->sendBackReason],
            __('The Sabbath close was sent back. The teller counts again and starts it anew.')) !== null) {
            $this->reset('sendingBack', 'sendBackReason');
        }
    }

    public function render()
    {
        $db = $this->db();
        $supervises = $this->allowed('tellers.supervise');
        $handovers = $this->allowed('transfers.approve');
        $voids = $this->allowed('receipts.void.approve');

        return view('livewire.collections.approvals', [
            'supervises' => $supervises,
            'approvesHandovers' => $handovers,
            'decidesVoids' => $voids,
            'approvesCloses' => $this->allowed('teller_closes.approve'),
            'closes' => $this->allowed('teller_closes.approve') ? $db->table('teller_day_closures as c')
                ->join('users as t', 't.id', '=', 'c.teller_user_id')->leftJoin('users as u', 'u.id', '=', 'c.closed_by')
                ->where('c.status', 'pending_approval')->orderBy('c.closed_at')
                ->get(['c.*', 't.full_name as teller_name', 'u.full_name as closed_by_name']) : collect(),
            'me' => $this->userId(),
            'handovers' => $handovers ? $db->table('money_transfers as t')
                ->join('money_accounts as f', 'f.id', '=', 't.from_money_account_id')
                ->join('money_accounts as m', 'm.id', '=', 't.to_money_account_id')
                ->leftJoin('users as u', 'u.id', '=', 't.requested_by')
                ->where('t.kind', 'teller_close')->where('t.status', 'pending_approval')->orderBy('t.created_at')
                ->get(['t.id', 't.amount', 't.transfer_date', 't.requested_by', 'f.name as from_name', 'm.name as to_name', 'u.full_name as teller_name']) : collect(),
            'voids' => $voids ? $db->table('receipts as r')->leftJoin('people as p', 'p.id', '=', 'r.person_id')
                ->leftJoin('users as u', 'u.id', '=', 'r.void_requested_by')
                ->where('r.status', 'void_requested')->orderBy('r.void_requested_at')
                ->get(['r.id', 'r.receipt_number', 'r.receipt_date', 'r.total_amount', 'r.payer_type', 'r.payer_name', 'r.void_reason', 'r.void_requested_by',
                    'p.first_name', 'p.middle_name', 'p.last_name', 'p.member_number', 'u.full_name as asked_by']) : collect(),
            'openDays' => $supervises ? collect($db->select('select * from open_teller_days(next_sabbath(church_today()))')) : collect(),
            'openBatches' => $supervises ? $db->table('collection_batches as b')->join('money_accounts as m', 'm.id', '=', 'b.money_account_id')
                ->where('b.status', 'open')->orderBy('b.batch_date')
                ->get(['b.id', 'b.label', 'b.batch_date', 'm.name as drawer']) : collect(),
            'drawers' => $supervises ? $db->select(
                "select m.name, u.full_name as teller_name, money_account_balance(m.id) as balance
                   from money_accounts m left join users u on u.id = m.custodian_user_id
                  where m.kind = 'cash_drawer' and m.is_active order by m.name") : [],
            'currency' => $this->currency(),
        ]);
    }
}
