<?php

namespace App\Livewire\Payments;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Payment vouchers: one person prepares a voucher for approved expense
 * requests, a second person approves it or sends it back, and it is then
 * paid. A paid voucher is undone only by a void that one person asks for and
 * another approves. Remittances to the conference are vouchers too and are
 * approved, paid and voided here; they are prepared on the Remittance screen.
 * A voucher may be paid from a payer's float: it is then a cash voucher from
 * the float's drawer (prepare_float_payment).
 *
 * Every step is the database's (prepare_payment_voucher, approve_payment,
 * return_payment_voucher, pay_payment_voucher, approve_void_request ...). The
 * screen only offers what the user's permissions allow; the database checks
 * each step again, and refuses a payment that would take a fund below zero.
 */
#[Layout('layouts.app')]
#[Title('Payment vouchers')]
class Vouchers extends Component
{
    use StaffScreen;

    public const PERMISSION = 'payments.create|payments.approve|remittances.manage';

    /** The ways of paying that fit each kind of money account (payment_method_problem, part 30). */
    public const METHODS = [
        'cash_drawer' => ['cash'], 'safe' => ['cash'], 'petty_cash' => ['cash'],
        'bank' => ['bank_transfer', 'cheque'], 'mobile_money' => ['mobile_money'],
    ];

    /** The payer's float this voucher is paid from, if any. */
    #[Url(as: 'float')]
    public string $floatId = '';

    public string $accountId = '';

    public string $method = 'cash';

    public string $payeeId = '';

    public string $paymentDate = '';

    public string $chequeNumber = '';

    public string $reference = '';

    public string $description = '';

    /** @var list<string> the approved requests this voucher pays */
    public array $chosen = [];

    /** @var array<string, string> request id => how much of it this voucher pays */
    public array $amounts = [];

    /** The row with a small form open, as "what:id" (back, pay, unapprove, refuse-void). */
    public ?string $open = null;

    public string $reason = '';

    public string $payReference = '';

    public string $payCheque = '';

    public function mount(): void
    {
        $this->paymentDate = $this->today();
        $this->updatedFloatId();
    }

    /** Floats that still have something no voucher has paid or is waiting to pay. */
    private function floats()
    {
        return $this->db()->table('v_payer_floats')->where('free_to_use', '>', 0)
            ->orderBy('transfer_date')->orderBy('transfer_number')->get()->keyBy('float_id');
    }

    /** A voucher from a float is paid in cash from the float's drawer. */
    public function updatedFloatId(): void
    {
        $float = $this->floatId === '' ? null : $this->floats()->get($this->floatId);

        if ($float === null) {
            $this->floatId = '';

            return;
        }
        $this->accountId = $float->payer_money_account_id;
        $this->method = 'cash';
        $this->reset('chequeNumber', 'reference');
    }

    /** @return list<string> the ways of paying from the chosen account */
    private function methods(): array
    {
        $kind = $this->accountId === '' ? null
            : $this->db()->table('money_accounts')->where('id', $this->accountId)->value('kind');

        return self::METHODS[$kind] ?? ['cash'];
    }

    public function updatedAccountId(): void
    {
        $this->method = $this->methods()[0];
        $this->reset('chequeNumber', 'reference');
    }

    /** Approved requests that still have something no voucher pays or is waiting to pay. */
    private function payable()
    {
        return $this->db()->table('v_expense_requests as r')
            ->join('funds as f', 'f.id', '=', 'r.fund_id')
            ->leftJoin('groups as g', 'g.id', '=', 'r.group_id')
            ->leftJoin('payees as y', 'y.id', '=', 'r.payee_id')
            ->where('r.status', 'approved')->whereRaw('expense_request_uncommitted(r.request_id) > 0')
            ->orderBy('r.request_date')->orderBy('r.request_number')
            ->selectRaw('r.request_id, r.request_number, r.request_date, r.description, r.total_amount, r.paid, r.needed_by,
                expense_request_uncommitted(r.request_id) as free, f.name as fund_name, f.name_local as fund_name_local,
                fund_balance(r.fund_id) as fund_holds, g.name as department, y.name as payee_name')
            ->get();
    }

    public function prepare(): void
    {
        $this->validate([
            'accountId' => 'required|uuid', 'method' => 'required|in:'.implode(',', $this->methods()),
            'payeeId' => 'nullable|uuid', 'paymentDate' => 'required|date',
            'chequeNumber' => ($this->method === 'cheque' ? 'required' : 'nullable').'|string|max:40',
            'reference' => 'nullable|string|max:60', 'description' => 'nullable|string|max:300',
            'chosen' => 'required|array|min:1', 'chosen.*' => 'uuid',
        ], [
            'accountId.required' => __('Choose the account to pay from.'),
            'chosen.required' => __('Tick at least one approved request to pay.'),
            'chequeNumber.required' => __('Write the cheque number.'),
        ], ['paymentDate' => 'date']);

        $free = $this->payable()->pluck('free', 'request_id');
        $lines = [];

        foreach ($this->chosen as $requestId) {
            $typed = trim((string) ($this->amounts[$requestId] ?? ''));

            if ($typed !== '' && ! preg_match('/^\d[\d,]*(\.\d{1,2})?$/', $typed)) {
                $this->addError('amounts.'.$requestId, __('Write the amount as a number, such as 125000.'));

                return;
            }
            // nothing typed pays all that is left of the request
            $lines[] = ['expense_request_id' => $requestId, 'amount' => $typed === '' ? (float) ($free[$requestId] ?? 0) : (float) str_replace(',', '', $typed)];
        }

        $done = $this->floatId !== ''
            ? $this->step('prepare_float_payment', [
                'p_float_id' => $this->floatId, 'p_lines' => json_encode($lines),
                'p_payee_id' => $this->payeeId ?: null, 'p_description' => trim($this->description) ?: null,
                'p_payment_date' => $this->paymentDate,
            ], __('The voucher is waiting for a second person to approve it.'))
            : $this->step('prepare_payment_voucher', [
                'p_money_account_id' => $this->accountId, 'p_method' => $this->method, 'p_lines' => json_encode($lines),
                'p_payee_id' => $this->payeeId ?: null, 'p_description' => trim($this->description) ?: null,
                'p_payment_date' => $this->paymentDate, 'p_cheque_number' => trim($this->chequeNumber) ?: null,
                'p_reference' => trim($this->reference) ?: null,
            ], __('The voucher is waiting for a second person to approve it.'));

        if ($done !== null) {
            $this->reset('chosen', 'amounts', 'chequeNumber', 'reference', 'description', 'payeeId');
            $this->updatedFloatId();      // the float may have nothing left for another voucher
        }
    }

    /** Open or close the small form of one row. */
    public function show(string $what, string $id): void
    {
        $key = "{$what}:{$id}";
        $this->open = $this->open === $key ? null : $key;
        $this->reset('reason', 'payReference', 'payCheque');
        $this->resetErrorBag();
    }

    private function done(mixed $result): void
    {
        if ($result !== null) {
            $this->open = null;
            $this->reset('reason', 'payReference', 'payCheque');
        }
    }

    public function approve(string $paymentId): void
    {
        $this->step('approve_payment', [$paymentId], __('The voucher was approved. It can now be paid.'));
    }

    public function sendBack(string $paymentId): void
    {
        $this->done($this->step('return_payment_voucher', [$paymentId, $this->reason], __('The voucher was sent back to the person who prepared it.')));
    }

    public function withdrawApproval(string $paymentId): void
    {
        $this->done($this->step('withdraw_payment_approval', [$paymentId, $this->reason], __('The approval was withdrawn. The voucher is back with the person who prepared it.')));
    }

    public function resend(string $paymentId): void
    {
        $this->step('resend_payment_voucher', [$paymentId], __('The voucher is waiting for a second person to approve it.'));
    }

    public function discard(string $paymentId): void
    {
        $this->step('discard_payment_voucher', [$paymentId], __('The voucher was discarded. Nothing was paid.'));
    }

    public function pay(string $paymentId): void
    {
        $number = $this->step('pay_payment_voucher', [$paymentId, trim($this->payReference) ?: null, trim($this->payCheque) ?: null]);
        $this->done($number);

        if ($number !== null) {
            $this->notice = __('Voucher :number was paid and posted to the ledger.', ['number' => $number]);
        }
    }

    public function approveVoid(string $requestId): void
    {
        $this->step('approve_void_request', [$requestId], __('The void was approved: the money is back in the account and the fund.'));
    }

    public function refuseVoid(string $requestId): void
    {
        $this->done($this->step('reject_void_request', [$requestId, $this->reason], __('The void was refused. The payment stands.')));
    }

    public function withdrawVoid(string $requestId): void
    {
        $this->step('cancel_void_request', [$requestId], __('The void request was withdrawn. The payment stands.'));
    }

    public function render()
    {
        $db = $this->db();
        $vouchers = fn () => $db->table('v_payments');
        $canPrepare = $this->allowed('payments.create');

        return view('livewire.payments.vouchers', [
            'canPrepare' => $canPrepare,
            'canRemit' => $this->allowed('remittances.manage'),
            'canApprove' => $this->allowed('payments.approve'),
            'me' => $this->userId(),
            'payable' => $canPrepare ? $this->payable() : collect(),
            'accounts' => $db->select(
                'select m.id, m.name, m.kind, money_account_balance(m.id) as holds from money_accounts m where m.is_active
                  order by case m.kind when \'petty_cash\' then 0 when \'safe\' then 1 when \'bank\' then 2 when \'mobile_money\' then 3 else 4 end, m.name'
            ),
            'methods' => $this->methods(),
            'floats' => $canPrepare ? $this->floats() : collect(),
            'payees' => $db->table('payees')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'back' => $vouchers()->where('status', 'draft')->orderBy('created_at')->get(),
            'waiting' => $vouchers()->where('status', 'pending_approval')->orderBy('created_at')->get(),
            'approved' => $vouchers()->where('status', 'approved')->orderBy('approved_at')->get(),
            'voids' => $vouchers()->where('status', 'paid')->whereNotNull('void_request_id')->orderBy('void_requested_at')->get(),
            'recent' => $vouchers()->whereIn('status', ['paid', 'voided'])->whereRaw('payment_date >= church_today() - 90')
                ->orderByDesc('payment_date')->orderByDesc('paid_at')->limit(100)->get(),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
