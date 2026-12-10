<?php

namespace App\Livewire\Payments;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Remittance to the conference: tithe and conference offerings are held in
 * trust until they are sent on. The screen shows what is owed per fund and
 * prepares the remittance voucher (prepare_remittance, part 30), which a
 * second person approves under Payment vouchers before it is paid.
 */
#[Layout('layouts.app')]
#[Title('Remittance')]
class Remittance extends Component
{
    use StaffScreen;

    public const PERMISSION = 'remittances.manage|payments.approve';

    public string $accountId = '';

    public string $method = 'cash';

    public string $periodStart = '';

    public string $periodEnd = '';

    public string $paymentDate = '';

    public string $chequeNumber = '';

    public string $reference = '';

    public string $description = '';

    /** @var array<string, string> fund id => amount to remit; empty leaves the fund out */
    public array $amounts = [];

    public function mount(): void
    {
        $today = $this->today();
        $this->paymentDate = $today;
        $this->periodEnd = $today;

        // the day after the period the last remittance covered, or the first of this month
        $last = $this->db()->table('payments')->where('kind', 'remittance')->where('status', '<>', 'voided')->max('period_end');
        $next = $last ? date('Y-m-d', strtotime($last.' +1 day')) : null;
        $this->periodStart = $next !== null && $next <= $today ? $next : substr($today, 0, 8).'01';

        foreach ($this->owed() as $fund) {
            $left = $fund->amount_due - $fund->waiting;
            $this->amounts[$fund->fund_id] = $left > 0 ? number_format($left, 2, '.', '') : '';
        }
    }

    private function owed()
    {
        return $this->db()->table('v_remittance_owed')->orderBy('code')->get();
    }

    /** @return list<string> the ways of paying from the chosen account */
    private function methods(): array
    {
        $kind = $this->accountId === '' ? null
            : $this->db()->table('money_accounts')->where('id', $this->accountId)->value('kind');

        return Vouchers::METHODS[$kind] ?? ['cash'];
    }

    public function updatedAccountId(): void
    {
        $this->method = $this->methods()[0];
        $this->reset('chequeNumber', 'reference');
    }

    public function prepare(): void
    {
        $this->validate([
            'accountId' => 'required|uuid', 'method' => 'required|in:'.implode(',', $this->methods()),
            'periodStart' => 'required|date', 'periodEnd' => 'required|date|after_or_equal:periodStart', 'paymentDate' => 'required|date',
            'chequeNumber' => ($this->method === 'cheque' ? 'required' : 'nullable').'|string|max:40',
            'reference' => 'nullable|string|max:60', 'description' => 'nullable|string|max:300',
            'amounts.*' => ['nullable', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
        ], [
            'accountId.required' => __('Choose the account to pay from.'),
            'chequeNumber.required' => __('Write the cheque number.'),
            'amounts.*.regex' => __('Write the amount as a number, such as 125000.'),
            'periodEnd.after_or_equal' => __('The period ends on or after the day it starts.'),
        ], ['periodStart' => 'first day', 'periodEnd' => 'last day', 'paymentDate' => 'date']);

        $lines = [];
        foreach ($this->amounts as $fundId => $typed) {
            $amount = (float) str_replace(',', '', (string) $typed);
            if ($amount > 0) {
                $lines[] = ['fund_id' => $fundId, 'amount' => $amount];
            }
        }

        if ($this->step('prepare_remittance', [
            'p_money_account_id' => $this->accountId, 'p_method' => $this->method,
            'p_period_start' => $this->periodStart, 'p_period_end' => $this->periodEnd, 'p_lines' => json_encode($lines),
            'p_description' => trim($this->description) ?: null, 'p_payment_date' => $this->paymentDate,
            'p_cheque_number' => trim($this->chequeNumber) ?: null, 'p_reference' => trim($this->reference) ?: null,
        ], __('The remittance is waiting for a second person to approve it under Payment vouchers.')) !== null) {
            $this->reset('amounts', 'chequeNumber', 'reference', 'description');
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.payments.remittance', [
            'canPrepare' => $this->allowed('remittances.manage'),
            'owed' => $this->owed(),
            'accounts' => $db->select(
                'select m.id, m.name, m.kind, money_account_balance(m.id) as holds from money_accounts m where m.is_active
                  order by case m.kind when \'bank\' then 0 when \'mobile_money\' then 1 when \'safe\' then 2 else 3 end, m.name'
            ),
            // how much of each conference fund sits in the chosen account: a fund pays only from its own money there
            'inAccount' => $this->accountId === '' ? [] : $db->table('v_fund_cash')->where('money_account_id', $this->accountId)->pluck('balance', 'fund_id')->all(),
            'methods' => $this->methods(),
            'vouchers' => $db->table('v_payments')->where('kind', 'remittance')->whereRaw('payment_date >= church_today() - 365')
                ->orderByDesc('payment_date')->orderByDesc('created_at')->limit(60)->get(),
            'currency' => $this->currency(),
        ]);
    }
}
