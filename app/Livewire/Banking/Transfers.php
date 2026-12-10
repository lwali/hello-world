<?php

namespace App\Livewire\Banking;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Money between the safe and the bank: one person asks for a deposit or a
 * withdrawal, another approves or refuses it, and a posted transfer is undone
 * only by a reversal that one person asks for and another approves.
 *
 * Every step is the database's (request_money_transfer, approve_money_transfer,
 * reject_money_transfer, cancel_money_transfer, request_money_transfer_reversal,
 * approve_void_request ...). The screen only offers what the user's
 * permissions allow; the database checks each step again.
 */
#[Layout('layouts.app')]
#[Title('Transfers and banking')]
class Transfers extends Component
{
    use StaffScreen;

    public const PERMISSION = 'transfers.create|transfers.approve';

    /** The kinds this screen deals with; hand-overs and floats have their own screens. */
    public const KINDS = ['bank_deposit', 'bank_withdrawal'];

    private const CASH = ['cash_drawer', 'safe', 'petty_cash'];

    private const BANK = ['bank', 'mobile_money'];

    public string $kind = 'bank_deposit';

    public string $fromId = '';

    public string $toId = '';

    public string $amount = '';

    public string $transferDate = '';

    public string $reference = '';

    public string $description = '';

    /** @var list<string> the counted batches a deposit carries */
    public array $batchIds = [];

    /** The row with a small form open, as "what:id" (refuse, slip, reverse, refuse-reversal). */
    public ?string $open = null;

    public string $reason = '';

    public function mount(): void
    {
        $this->transferDate = $this->today();
    }

    public function updatedKind(): void
    {
        $this->reset('fromId', 'toId', 'batchIds');
        $this->resetErrorBag();
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} the accounts money may leave and go to, for the chosen kind */
    private function sides(): array
    {
        $accounts = $this->db()->table('money_accounts')->where('is_active', true)
            ->orderByRaw("case kind when 'safe' then 0 when 'bank' then 1 when 'mobile_money' then 2 else 3 end, name")->get(['id', 'name', 'kind']);
        $cash = $accounts->whereIn('kind', self::CASH)->pluck('name', 'id')->all();
        $bank = $accounts->whereIn('kind', self::BANK)->pluck('name', 'id')->all();

        return $this->kind === 'bank_withdrawal' ? [$bank, $cash] : [$cash, $bank];
    }

    public function ask(): void
    {
        $this->validate([
            'kind' => 'required|in:'.implode(',', self::KINDS),
            'fromId' => 'required|uuid', 'toId' => 'required|uuid',
            'amount' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'transferDate' => 'required|date', 'reference' => 'nullable|string|max:60', 'description' => 'nullable|string|max:200',
            'batchIds' => 'array', 'batchIds.*' => 'uuid',
        ], [
            'amount.regex' => __('Write the amount as a number, such as 125000.'),
            'fromId.required' => __('Choose the account the money leaves.'),
            'toId.required' => __('Choose the account the money goes to.'),
        ], ['transferDate' => 'date']);

        $batches = $this->kind === 'bank_deposit' && $this->batchIds
            ? '{'.implode(',', $this->batchIds).'}' : null;

        if ($this->step('request_money_transfer', [
            'p_kind' => $this->kind, 'p_from_money_account_id' => $this->fromId, 'p_to_money_account_id' => $this->toId,
            'p_amount' => (float) str_replace(',', '', $this->amount),
            'p_reference' => trim($this->reference) ?: null, 'p_description' => trim($this->description) ?: null,
            'p_transfer_date' => $this->transferDate, 'p_batch_ids' => $batches,
        ], __('The transfer is waiting for a second person to approve it.')) !== null) {
            $this->reset('amount', 'reference', 'description', 'batchIds');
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
        $number = $this->step('approve_money_transfer', [$transferId]);

        if ($number !== null) {
            $this->notice = __('The transfer was approved and posted as :number.', ['number' => $number]);
        }
    }

    public function refuse(string $transferId): void
    {
        $this->done($this->step('reject_money_transfer', [$transferId, $this->reason],
            __('The transfer was refused. No money moved.')));
    }

    public function withdraw(string $transferId): void
    {
        $this->step('cancel_money_transfer', [$transferId], __('The transfer was withdrawn. No money moved.'));
    }

    public function saveSlip(string $transferId): void
    {
        $this->done($this->step('set_money_transfer_reference', [$transferId, $this->reason], __('The slip or transaction number was saved.')));
    }

    public function askReversal(string $transferId): void
    {
        $this->done($this->step('request_money_transfer_reversal', [$transferId, $this->reason],
            __('The reversal is waiting for a second person to approve it.')));
    }

    public function approveReversal(string $requestId): void
    {
        $this->step('approve_void_request', [$requestId], __('The transfer was reversed: the money is back where it came from.'));
    }

    public function refuseReversal(string $requestId): void
    {
        $this->done($this->step('reject_void_request', [$requestId, $this->reason], __('The reversal was refused. The transfer stands.')));
    }

    public function withdrawReversal(string $requestId): void
    {
        $this->step('cancel_void_request', [$requestId], __('The reversal request was withdrawn. The transfer stands.'));
    }

    public function render()
    {
        $db = $this->db();
        [$from, $to] = $this->sides();
        $transfers = fn () => $db->table('v_money_transfers')->whereIn('kind', self::KINDS);

        return view('livewire.banking.transfers', [
            'canAsk' => $this->allowed('transfers.create'),
            'canApprove' => $this->allowed('transfers.approve'),
            'me' => $this->userId(),
            'from' => $from,
            'to' => $to,
            'accounts' => $db->select(
                'select m.id, m.name, m.kind, money_account_balance(m.id) as holds, money_account_waiting_out(m.id) as waiting
                   from money_accounts m where m.is_active
                  order by case m.kind when \'safe\' then 0 when \'bank\' then 1 when \'mobile_money\' then 2 else 3 end, m.name'
            ),
            'batches' => $this->kind === 'bank_deposit' ? $db->table('collection_batches as b')
                ->join('money_accounts as m', 'm.id', '=', 'b.money_account_id')
                ->whereIn('b.status', ['counted', 'posted'])->whereNull('b.deposit_transfer_id')
                ->orderBy('b.batch_date')->orderBy('b.batch_number')
                ->get(['b.id', 'b.batch_number', 'b.label', 'b.batch_date', 'b.counted_total', 'm.name as drawer']) : collect(),
            'waiting' => $transfers()->where('status', 'pending_approval')->orderBy('created_at')->get(),
            'reversals' => $transfers()->where('status', 'posted')->where('reversal_status', 'pending')->orderBy('transfer_date')->get(),
            'recent' => $transfers()->where('status', '<>', 'pending_approval')
                ->whereRaw('transfer_date >= church_today() - 90')
                ->orderByDesc('transfer_date')->orderByDesc('created_at')->limit(100)->get(),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
