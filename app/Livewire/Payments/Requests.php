<?php

namespace App\Livewire\Payments;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Expense requests: a department (or anyone who may ask) says what money is
 * needed and from which fund, and a second person approves or refuses it.
 * An approved request is paid by a payment voucher.
 *
 * Every step is the database's (request_expense, approve_expense_request,
 * reject_expense_request, cancel_expense_request). The screen only offers
 * what the user's permissions allow; the database checks each step again.
 */
#[Layout('layouts.app')]
#[Title('Expense requests')]
class Requests extends Component
{
    use StaffScreen;

    public const PERMISSION = 'expenses.request|expenses.approve';

    public string $fundId = '';

    public string $groupId = '';

    public string $payeeId = '';

    public string $description = '';

    public string $neededBy = '';

    /** @var list<array{categoryId: string, description: string, amount: string}> */
    public array $lines = [];

    /** The row with a small form open, as "what:id" (approve, refuse, cancel). */
    public ?string $open = null;

    public string $reason = '';

    public string $boardVoteDate = '';

    public function mount(): void
    {
        $this->lines = [$this->blankLine()];
    }

    private function blankLine(): array
    {
        return ['categoryId' => '', 'description' => '', 'amount' => ''];
    }

    public function addLine(): void
    {
        $this->lines[] = $this->blankLine();
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines) ?: [$this->blankLine()];
    }

    public function ask(): void
    {
        $this->validate([
            'fundId' => 'required|uuid', 'groupId' => 'nullable|uuid', 'payeeId' => 'nullable|uuid',
            'description' => 'required|string|max:300', 'neededBy' => 'nullable|date',
            'lines' => 'required|array|min:1',
            'lines.*.categoryId' => 'required|uuid',
            'lines.*.amount' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'lines.*.description' => 'nullable|string|max:200',
        ], [
            'fundId.required' => __('Choose the fund that pays.'),
            'lines.*.categoryId.required' => __('Choose what kind of expense this is.'),
            'lines.*.amount.required' => __('Write the amount as a number, such as 125000.'),
            'lines.*.amount.regex' => __('Write the amount as a number, such as 125000.'),
        ], ['description' => 'what the money is for', 'neededBy' => 'date']);

        $lines = array_map(fn (array $line) => [
            'category_id' => $line['categoryId'],
            'amount' => (float) str_replace(',', '', $line['amount']),
            'description' => trim($line['description']) ?: null,
        ], $this->lines);

        $id = $this->step('request_expense', [
            'p_fund_id' => $this->fundId, 'p_description' => $this->description, 'p_lines' => json_encode($lines),
            'p_group_id' => $this->groupId ?: null, 'p_payee_id' => $this->payeeId ?: null, 'p_needed_by' => $this->neededBy ?: null,
        ]);

        if ($id !== null) {
            $number = $this->db()->table('expense_requests')->where('id', $id)->value('request_number');
            $this->notice = __('Request :number is waiting for a second person to approve it.', ['number' => $number]);
            $this->reset('description', 'neededBy', 'payeeId', 'groupId');
            $this->lines = [$this->blankLine()];
        }
    }

    /** Open or close the small form of one row. */
    public function show(string $what, string $id): void
    {
        $key = "{$what}:{$id}";
        $this->open = $this->open === $key ? null : $key;
        $this->reset('reason', 'boardVoteDate');
        $this->resetErrorBag();
    }

    private function done(mixed $result): void
    {
        if ($result !== null) {
            $this->open = null;
            $this->reset('reason', 'boardVoteDate');
        }
    }

    public function approve(string $requestId): void
    {
        $this->validate(['boardVoteDate' => 'nullable|date'], attributes: ['boardVoteDate' => 'date']);

        $number = $this->step('approve_expense_request', [$requestId, trim($this->reason) ?: null, $this->boardVoteDate ?: null]);
        $this->done($number);

        if ($number !== null) {
            $this->notice = __('Request :number was approved. It can now be paid with a payment voucher.', ['number' => $number]);
        }
    }

    public function refuse(string $requestId): void
    {
        $this->done($this->step('reject_expense_request', [$requestId, $this->reason], __('The request was refused. Nothing will be paid.')));
    }

    public function cancel(string $requestId): void
    {
        $this->done($this->step('cancel_expense_request', [$requestId, trim($this->reason) ?: null], __('The request was withdrawn. Nothing will be paid.')));
    }

    private function requests()
    {
        return $this->db()->table('v_expense_requests as r')
            ->leftJoin('groups as g', 'g.id', '=', 'r.group_id')
            ->leftJoin('payees as y', 'y.id', '=', 'r.payee_id')
            ->join('funds as f', 'f.id', '=', 'r.fund_id')
            ->where('r.status', '<>', 'draft')
            ->selectRaw('r.*, g.name as department, y.name as payee_name, f.name as fund_name, f.name_local as fund_name_local,
                fund_balance(r.fund_id) as fund_holds');
    }

    /** The lines of the requests shown, by request. */
    private function linesOf(iterable ...$lists): array
    {
        $ids = collect($lists)->flatMap(fn ($list) => collect($list)->pluck('request_id'))->all();

        return $this->db()->table('expense_request_lines as l')->join('expense_categories as c', 'c.id', '=', 'l.category_id')
            ->whereIn('l.request_id', $ids)->orderBy('l.line_no')
            ->get(['l.request_id', 'c.name as category', 'l.description', 'l.amount'])->groupBy('request_id')->all();
    }

    public function render()
    {
        $db = $this->db();
        $waiting = $this->requests()->where('r.status', 'submitted')->orderBy('r.request_date')->orderBy('r.request_number')->get();
        $approved = $this->requests()->where('r.status', 'approved')->orderBy('r.request_date')->orderBy('r.request_number')->get();
        $recent = $this->requests()->whereIn('r.status', ['paid', 'rejected', 'cancelled'])
            ->whereRaw('r.request_date >= church_today() - 90')
            ->orderByDesc('r.request_date')->orderByDesc('r.request_number')->limit(100)->get();

        return view('livewire.payments.requests', [
            'canAsk' => $this->allowed('expenses.request'),
            'canApprove' => $this->allowed('expenses.approve'),
            'canPay' => $this->allowed('payments.create'),
            'me' => $this->userId(),
            'funds' => $db->table('v_fund_balances as b')->join('funds as f', 'f.id', '=', 'b.fund_id')
                ->where('f.is_active', true)->where('f.fund_class', '<>', 'conference')->orderBy('f.name')
                ->get(['f.id', 'f.name', 'f.name_local', 'b.balance']),
            'groups' => $db->table('groups')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'payees' => $db->table('payees')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'categories' => $db->table('expense_categories')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'waiting' => $waiting, 'approved' => $approved, 'recent' => $recent,
            'linesOf' => $this->linesOf($waiting, $approved, $recent),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
