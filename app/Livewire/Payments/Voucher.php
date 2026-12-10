<?php

namespace App\Livewire\Payments;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One payment voucher: what it pays, from which fund and account, who
 * prepared, approved and paid it, and its trail. It prints as the paper
 * voucher the payee signs. A paid voucher, or one line of it, is voided by a
 * request with a reason that a different person approves
 * (request_payment_void, request_payment_line_void; part 17).
 */
#[Layout('layouts.app')]
#[Title('Payment voucher')]
class Voucher extends Component
{
    use StaffScreen;

    public const PERMISSION = 'payments.create|payments.approve|remittances.manage|ledger.view';

    public string $paymentId;

    /** What a void form is open for: 'all' or a line's id. */
    public ?string $open = null;

    public string $reason = '';

    public function mount(string $payment): void
    {
        abort_unless(Str::isUuid($payment), 404);
        $this->paymentId = $payment;
        abort_if($this->voucher() === null, 404);
    }

    private function voucher(): ?object
    {
        return $this->db()->table('v_payments')->where('id', $this->paymentId)->first();
    }

    public function show(string $what): void
    {
        $this->open = $this->open === $what ? null : $what;
        $this->reset('reason');
        $this->resetErrorBag();
    }

    public function askVoid(): void
    {
        $done = $this->open === 'all'
            ? $this->step('request_payment_void', [$this->paymentId, $this->reason], __('The void is waiting for a second person to approve it.'))
            : $this->step('request_payment_line_void', [$this->open, $this->reason], __('The void of the line is waiting for a second person to approve it.'));

        if ($done !== null) {
            $this->open = null;
            $this->reset('reason');
        }
    }

    /** The approval trail with the approval and the payment in their place, oldest first. */
    private function trail(object $voucher): array
    {
        $steps = $this->db()->table('approval_actions as t')->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->where('t.document_type', 'payment')->where('t.document_id', $voucher->id)
            ->get(['t.action', 't.comment', 't.acted_at', 'u.full_name'])->all();

        if ($voucher->approved_at) {
            $steps[] = (object) ['action' => 'approved', 'comment' => null, 'acted_at' => $voucher->approved_at, 'full_name' => $voucher->approved_by_name];
        }
        if ($voucher->paid_at) {
            $steps[] = (object) ['action' => 'paid', 'comment' => null, 'acted_at' => $voucher->paid_at, 'full_name' => $voucher->paid_by_name];
        }
        usort($steps, fn ($a, $b) => strtotime($a->acted_at) <=> strtotime($b->acted_at));

        return $steps;
    }

    public function render()
    {
        $db = $this->db();
        $voucher = $this->voucher();
        abort_if($voucher === null, 404);

        return view('livewire.payments.voucher', [
            'v' => $voucher,
            'lines' => $db->table('payment_lines as l')
                ->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
                ->join('funds as f', 'f.id', '=', 'l.fund_id')
                ->leftJoin('groups as g', 'g.id', '=', 'l.group_id')
                ->leftJoin('expense_requests as r', 'r.id', '=', 'l.expense_request_id')
                ->leftJoin('payment_line_voids as x', 'x.payment_line_id', '=', 'l.id')
                ->where('l.payment_id', $voucher->id)->orderBy('l.line_no')
                ->get(['l.id', 'l.line_no', 'l.amount', 'l.description', 'a.code as account_code', 'a.name as account_name',
                    'f.name as fund_name', 'f.name_local as fund_name_local', 'g.name as department', 'r.request_number',
                    'x.id as void_id', 'x.reason as void_reason', 'x.voided_at']),
            'trail' => $this->trail($voucher),
            'church' => $db->table('churches')->where('id', $this->churchId())->first(['name', 'phone']),
            // asking for a void needs the permission to prepare or to approve (void_request_permission, part 17)
            'canAskVoid' => $voucher->status === 'paid' && $voucher->void_request_id === null
                && $this->allowed('payments.create|payments.approve'),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
