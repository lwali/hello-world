<?php

namespace App\Livewire\Banking;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Payer floats: money given to a payer's drawer or petty cash box to pay
 * approved requests from, the vouchers paid from it, and what is left coming
 * back. One person asks to give or take back a float and a second person
 * approves it.
 *
 * Every step is the database's (request_float, return_float,
 * approve_money_transfer, reject_money_transfer, cancel_money_transfer). A
 * float is the church's own money: the database gives none of the money held
 * for the conference. Vouchers are paid from a float on the Payment vouchers
 * screen.
 */
#[Layout('layouts.app')]
#[Title('Payer floats')]
class Floats extends Component
{
    use StaffScreen;

    public const PERMISSION = 'transfers.create|transfers.approve|payments.create|payments.approve';

    public const KINDS = ['float_issue', 'float_return'];

    public string $fromId = '';

    public string $payerId = '';

    public string $amount = '';

    public string $transferDate = '';

    public string $reference = '';

    public string $description = '';

    /** The row with a small form open, as "what:id" (refuse, slip, back). */
    public ?string $open = null;

    public string $reason = '';

    /** How much of a float to take back; empty means all that is left. */
    public string $backAmount = '';

    /** The float whose vouchers and returns are shown. */
    public string $detail = '';

    public function mount(): void
    {
        $this->transferDate = $this->today();
    }

    public function give(): void
    {
        $this->validate([
            'fromId' => 'required|uuid', 'payerId' => 'required|uuid',
            'amount' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'transferDate' => 'required|date', 'reference' => 'nullable|string|max:60', 'description' => 'nullable|string|max:200',
        ], [
            'amount.regex' => __('Write the amount as a number, such as 125000.'),
            'fromId.required' => __('Choose the account the money leaves.'),
            'payerId.required' => __('Choose the payer\'s drawer or petty cash box.'),
        ], ['transferDate' => 'date']);

        if ($this->step('request_float', [
            'p_from_money_account_id' => $this->fromId, 'p_payer_money_account_id' => $this->payerId,
            'p_amount' => (float) str_replace(',', '', $this->amount),
            'p_description' => trim($this->description) ?: null, 'p_transfer_date' => $this->transferDate,
            'p_reference' => trim($this->reference) ?: null,
        ], __('The float is waiting for a second person to approve it.')) !== null) {
            $this->reset('amount', 'reference', 'description');
        }
    }

    /** Open or close the small form of one row. */
    public function show(string $what, string $id): void
    {
        $key = "{$what}:{$id}";
        $this->open = $this->open === $key ? null : $key;
        $this->reset('reason', 'backAmount');
        $this->resetErrorBag();
    }

    public function details(string $floatId): void
    {
        $this->detail = $this->detail === $floatId ? '' : $floatId;
    }

    private function done(mixed $result): void
    {
        if ($result !== null) {
            $this->open = null;
            $this->reset('reason', 'backAmount');
        }
    }

    /** Ask to take back what is left of a float, or part of it. */
    public function takeBack(string $floatId): void
    {
        $typed = trim($this->backAmount);
        $this->resetErrorBag('backAmount');

        if ($typed !== '' && ! preg_match('/^\d[\d,]*(\.\d{1,2})?$/', $typed)) {
            $this->addError('backAmount', __('Write the amount as a number, such as 125000.'));

            return;
        }

        $this->done($this->step('return_float', [$floatId, $typed === '' ? null : (float) str_replace(',', '', $typed)],
            __('The return is waiting for a second person to approve it.')));
    }

    public function approve(string $transferId): void
    {
        $number = $this->step('approve_money_transfer', [$transferId]);

        if ($number !== null) {
            $this->notice = __('Approved and posted as :number.', ['number' => $number]);
        }
    }

    public function refuse(string $transferId): void
    {
        $this->done($this->step('reject_money_transfer', [$transferId, $this->reason], __('It was refused. No money moved.')));
    }

    public function withdraw(string $transferId): void
    {
        $this->step('cancel_money_transfer', [$transferId], __('The request was withdrawn. No money moved.'));
    }

    public function saveSlip(string $transferId): void
    {
        $this->done($this->step('set_money_transfer_reference', [$transferId, $this->reason], __('The slip or transaction number was saved.')));
    }

    public function render()
    {
        $db = $this->db();
        $moves = fn () => $db->table('v_money_transfers as t')
            ->join('money_transfers as s', 's.id', '=', 't.id')
            ->leftJoin('money_transfers as fl', 'fl.id', '=', 's.float_transfer_id')
            ->whereIn('t.kind', self::KINDS)
            ->select('t.*', 'fl.transfer_number as float_number');

        return view('livewire.banking.floats', [
            'canAsk' => $this->allowed('transfers.create'),
            'canApprove' => $this->allowed('transfers.approve'),
            'canPay' => $this->allowed('payments.create'),
            'me' => $this->userId(),
            'sources' => $db->select(
                "select m.id, m.name, m.kind, money_account_cash(m.id, true) as own from money_accounts m
                  where m.is_active and m.kind in ('safe', 'bank', 'mobile_money')
                  order by case m.kind when 'safe' then 0 when 'bank' then 1 else 2 end, m.name"
            ),
            'payers' => $db->select(
                "select m.id, m.name, u.full_name as payer from money_accounts m join users u on u.id = m.custodian_user_id
                  where m.is_active and m.kind in ('cash_drawer', 'petty_cash') order by m.name"
            ),
            'waiting' => $moves()->where('t.status', 'pending_approval')->orderBy('t.created_at')->get(),
            'floats' => $db->table('v_payer_floats')->where('float_status', '<>', 'settled')
                ->orderBy('transfer_date')->orderBy('transfer_number')->get(),
            'settled' => $db->table('v_payer_floats')->where('float_status', 'settled')
                ->whereRaw('transfer_date >= church_today() - 90')
                ->orderByDesc('transfer_date')->orderByDesc('transfer_number')->limit(50)->get(),
            'vouchers' => $this->detail === '' ? collect() : $db->table('v_payments')->where('float_transfer_id', $this->detail)
                ->orderBy('created_at')->get(),
            'returns' => $this->detail === '' ? collect() : $moves()->where('s.float_transfer_id', $this->detail)
                ->whereIn('t.status', ['pending_approval', 'posted'])->orderBy('t.created_at')->get(),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
