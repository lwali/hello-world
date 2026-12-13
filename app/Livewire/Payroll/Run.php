<?php

namespace App\Livewire\Payroll;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One month's pay run: its pay sheet, and its steps. A draft is changed line
 * by line, sent for approval, approved by someone else or sent back, and
 * once approved paid through the expense requests it made. Every step is a
 * database function (part 46); the screen only shows which steps are open
 * to the user, and the database decides again.
 */
#[Layout('layouts.app')]
class Run extends Component
{
    use StaffScreen;

    public const PERMISSION = 'payroll.view|payroll.manage|payroll.approve';

    #[Locked]
    public string $runId = '';

    /** The line being changed in a draft. */
    public ?string $line = null;

    public string $basic = '';

    /** item id => amount typed for this month. */
    public array $amounts = [];

    public string $lineNote = '';

    public string $addWorker = '';

    public string $payDate = '';

    /** null, or the step that asks for words: 'back', 'approve', 'cancel'. */
    public ?string $panel = null;

    public string $reason = '';

    public function mount(string $run): void
    {
        abort_unless(Str::isUuid($run), 404);
        $row = $this->db()->table('payroll_runs')->where('id', $run)->first();
        abort_if($row === null, 404);
        $this->runId = $run;
        $this->payDate = (string) $row->pay_date;
    }

    private function sheet(): array
    {
        return json_decode((string) $this->db()->scalar('select payroll_run_sheet(?)', [$this->runId]), true);
    }

    public function openLine(string $lineId): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        if ($this->line === $lineId) {
            $this->line = null;

            return;
        }
        $row = collect($this->sheet()['lines'])->firstWhere('line_id', $lineId);
        abort_if($row === null, 404);
        $this->line = $lineId;
        $this->basic = (string) (float) $row['basic'];
        $this->lineNote = (string) $row['note'];
        $this->amounts = [];
        foreach ($this->db()->table('payroll_items')->where('is_active', true)->pluck('id') as $id) {
            $this->amounts[$id] = isset($row['items'][$id]) ? (string) (float) $row['items'][$id] : '';
        }
        foreach ($row['items'] as $id => $amount) {
            $this->amounts[$id] = (string) (float) $amount;
        }
    }

    public function saveLine(): void
    {
        $number = ['nullable', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'];
        $this->validate(['basic' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'], 'amounts.*' => $number, 'lineNote' => 'nullable|string|max:200'],
            ['basic.regex' => __('Write the amount as a number.'), 'amounts.*.regex' => __('Write the amount as a number.')],
            ['basic' => 'pay', 'lineNote' => 'note']);

        $items = collect($this->amounts)->filter(fn ($a) => trim((string) $a) !== '')
            ->map(fn ($a, $id) => ['item_id' => $id, 'amount' => (float) str_replace(',', '', (string) $a)])->values()->all();

        if ($this->step('set_payroll_line', [$this->line, (float) str_replace(',', '', $this->basic), json_encode($items), $this->lineNote],
            __('The line was saved.')) !== null) {
            $this->line = null;
        }
    }

    public function leaveOut(string $lineId): void
    {
        $this->step('remove_payroll_line', [$lineId], __('The worker was left out of this pay run.'));
        $this->line = null;
    }

    public function add(): void
    {
        $this->validate(['addWorker' => 'required|uuid'], ['addWorker.required' => __('Choose the worker to add.')]);
        if ($this->step('add_payroll_line', [$this->runId, $this->addWorker], __('The worker was added.')) !== null) {
            $this->addWorker = '';
        }
    }

    public function workOutAgain(): void
    {
        $this->line = null;
        $this->step('refresh_payroll_run', [$this->runId], __('The pay run was worked out again from the workers\' pay.'));
    }

    public function send(): void
    {
        $this->validate(['payDate' => 'nullable|date'], attributes: ['payDate' => 'pay date']);
        $this->line = null;
        $this->step('submit_payroll_run', [$this->runId, $this->payDate ?: null], __('The pay run was sent for approval. Someone else approves it.'));
    }

    public function show(?string $panel): void
    {
        $this->resetErrorBag();
        $this->panel = $this->panel === $panel ? null : $panel;
        $this->reason = '';
    }

    public function takeBack(): void
    {
        $this->step('return_payroll_run', [$this->runId], __('The pay run is a draft again.'));
    }

    public function sendBack(): void
    {
        if ($this->step('return_payroll_run', [$this->runId, $this->reason], __('The pay run was sent back.')) !== null) {
            $this->panel = null;
        }
    }

    public function approve(): void
    {
        $made = $this->step('approve_payroll_run', [$this->runId, $this->reason]);
        if ($made !== null) {
            $this->notice = __('The pay run was approved. :count expense requests were made for it; they are paid by payment voucher.', ['count' => $made]);
            $this->panel = null;
        }
    }

    public function cancel(): void
    {
        if ($this->step('cancel_payroll_run', [$this->runId, $this->reason], __('The pay run was cancelled.')) !== null) {
            $this->panel = null;
        }
    }

    public function render()
    {
        $sheet = $this->sheet();
        $run = $sheet['run'];
        $me = $this->userId();
        $manage = $this->allowed('payroll.manage');
        $approve = $this->allowed('payroll.approve');
        $inRun = array_column($sheet['lines'], 'worker_id');

        return view('livewire.payroll.run', [
            'run' => $run,
            'items' => $sheet['items'],
            'lines' => $sheet['lines'],
            'requests' => $sheet['requests'],
            'currency' => $this->currency(),
            'canChange' => $manage && $run['status'] === 'draft',
            'canTakeBack' => $manage && $run['status'] === 'submitted' && $run['submitted_by'] === $me,
            'canDecide' => $approve && $run['status'] === 'submitted' && $run['submitted_by'] !== $me && $run['prepared_by'] !== $me,
            'ownRun' => $run['status'] === 'submitted' && $approve && ($run['submitted_by'] === $me || $run['prepared_by'] === $me),
            'canCancel' => ($run['status'] === 'approved' && $approve) || (in_array($run['status'], ['draft', 'submitted'], true) && ($manage || $approve)),
            'canPay' => $this->allowed('payments.create|payments.approve'),
            'allItems' => $this->line === null ? collect() : $this->db()->table('payroll_items')->whereIn('id', array_keys($this->amounts))
                ->orderByRaw("array_position(array['allowance', 'deduction', 'employer'], kind), sort_order, name")->get(),
            'others' => $run['status'] !== 'draft' ? [] : $this->db()->table('payroll_workers')->where('is_active', true)
                ->whereNotIn('id', $inRun)->orderBy('name')->pluck('name', 'id')->all(),
        ])->title(__('Pay run :number', ['number' => $run['run_number']]));
    }
}
