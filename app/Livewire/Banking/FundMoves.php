<?php

namespace App\Livewire\Banking;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Moving money from one fund (department) to another: one person asks, with
 * a reason and the board minute, and a second person approves or refuses. The
 * money stays in the same money account; only the fund it belongs to changes.
 * A posted move is undone only by a reversal that one person asks for and
 * another approves.
 *
 * Every step is the database's (request_fund_transfer, approve_fund_transfer,
 * reject_fund_transfer, cancel_fund_transfer, request_fund_transfer_reversal,
 * approve_void_request ...). It refuses to move conference money and to take
 * a fund below zero.
 */
#[Layout('layouts.app')]
#[Title('Moves between funds')]
class FundMoves extends Component
{
    use StaffScreen;

    public const PERMISSION = 'funds.transfer.request|funds.transfer.approve';

    public string $fromFund = '';

    public string $toFund = '';

    public string $accountId = '';

    public string $amount = '';

    public string $transferDate = '';

    public string $why = '';

    public string $boardMinute = '';

    /** The row with a small form open, as "what:id" (refuse, reverse, refuse-reversal). */
    public ?string $open = null;

    public string $reason = '';

    public function mount(): void
    {
        $this->transferDate = $this->today();
    }

    /** The money accounts that hold some of the chosen fund, the fullest first. */
    private function holders(): array
    {
        if (! Str::isUuid($this->fromFund)) {
            return [];
        }

        return $this->db()->select(
            'select m.id, m.name, c.balance - fund_transfer_waiting_out(m.id, c.fund_id) as free
               from v_fund_cash c join money_accounts m on m.id = c.money_account_id
              where c.fund_id = ? and c.balance > 0 and m.is_active order by c.balance desc, m.name', [$this->fromFund]
        );
    }

    public function updatedFromFund(): void
    {
        // the account that holds most of the fund, until the user chooses another
        $this->accountId = (string) ($this->holders()[0]->id ?? '');
        $this->resetErrorBag();
    }

    public function ask(): void
    {
        $this->validate([
            'fromFund' => 'required|uuid', 'toFund' => 'required|uuid|different:fromFund', 'accountId' => 'required|uuid',
            'amount' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'transferDate' => 'required|date', 'why' => 'required|string|max:300', 'boardMinute' => 'nullable|string|max:80',
        ], [
            'amount.regex' => __('Write the amount as a number, such as 125000.'),
            'fromFund.required' => __('Choose the fund the money leaves.'),
            'toFund.required' => __('Choose the fund the money goes to.'),
            'toFund.different' => __('Choose two different funds.'),
            'accountId.required' => __('Choose the money account where the money sits.'),
            'why.required' => __('Say why the money is moved.'),
        ], ['transferDate' => 'date']);

        if ($this->step('request_fund_transfer', [
            'p_money_account_id' => $this->accountId, 'p_from_fund_id' => $this->fromFund, 'p_to_fund_id' => $this->toFund,
            'p_amount' => (float) str_replace(',', '', $this->amount), 'p_reason' => trim($this->why),
            'p_transfer_date' => $this->transferDate, 'p_board_minute' => trim($this->boardMinute) ?: null,
        ], __('The move is waiting for a second person to approve it.')) !== null) {
            $this->reset('amount', 'why', 'boardMinute');
        }
    }

    /** Open or close the small form of one row. */
    public function show(string $what, string $id): void
    {
        $key = "{$what}:{$id}";
        $this->open = $this->open === $key ? null : $key;
        $this->reset('reason');
        $this->resetErrorBag();
    }

    private function done(mixed $result): void
    {
        if ($result !== null) {
            $this->open = null;
            $this->reset('reason');
        }
    }

    public function approve(string $transferId): void
    {
        $number = $this->step('approve_fund_transfer', [$transferId]);

        if ($number !== null) {
            $this->notice = __('The move was approved and posted as :number.', ['number' => $number]);
        }
    }

    public function refuse(string $transferId): void
    {
        $this->done($this->step('reject_fund_transfer', [$transferId, $this->reason], __('The move was refused. No money moved.')));
    }

    public function withdraw(string $transferId): void
    {
        $this->step('cancel_fund_transfer', [$transferId], __('The request was withdrawn. No money moved.'));
    }

    public function askReversal(string $transferId): void
    {
        $this->done($this->step('request_fund_transfer_reversal', [$transferId, $this->reason],
            __('The reversal is waiting for a second person to approve it.')));
    }

    public function approveReversal(string $requestId): void
    {
        $this->step('approve_void_request', [$requestId], __('The move was reversed: the money is back in the fund it came from.'));
    }

    public function refuseReversal(string $requestId): void
    {
        $this->done($this->step('reject_void_request', [$requestId, $this->reason], __('The reversal was refused. The move stands.')));
    }

    public function withdrawReversal(string $requestId): void
    {
        $this->step('cancel_void_request', [$requestId], __('The reversal request was withdrawn. The move stands.'));
    }

    public function render()
    {
        $db = $this->db();
        $moves = fn () => $db->table('v_fund_transfers');

        return view('livewire.banking.fund-moves', [
            'canAsk' => $this->allowed('funds.transfer.request'),
            'canApprove' => $this->allowed('funds.transfer.approve'),
            'me' => $this->userId(),
            // conference money is remitted, never moved, so only the church's own funds are offered
            'funds' => $db->table('funds as f')->join('v_fund_balances as b', 'b.fund_id', '=', 'f.id')
                ->where('f.is_active', true)->where('f.fund_class', '<>', 'conference')->orderBy('f.name')
                ->get(['f.id', 'f.name', 'f.name_local', 'b.balance']),
            'holders' => $this->holders(),
            'waiting' => $moves()->where('status', 'pending_approval')->orderBy('requested_at')->get(),
            'reversals' => $moves()->where('status', 'posted')->where('reversal_status', 'pending')->orderBy('transfer_date')->get(),
            'recent' => $moves()->where('status', '<>', 'pending_approval')
                ->whereRaw('transfer_date >= church_today() - 90')
                ->orderByDesc('transfer_date')->orderByDesc('requested_at')->limit(100)->get(),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
