<?php

namespace App\Livewire\Payroll;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The workers the church pays itself and the pay items of its payroll. A
 * worker has a month's pay (or allowance), the fund that pays, and the items
 * they get every month. The database decides who reads ('payroll.view',
 * 'payroll.manage', 'payroll.approve') and who keeps them ('payroll.manage'),
 * and works out what a worker's month comes to (payroll_worker_pay, part 46).
 */
#[Layout('layouts.app')]
#[Title('Workers and pay items')]
class Workers extends Component
{
    use PicksPeople, StaffScreen;

    public const PERMISSION = 'payroll.view|payroll.manage|payroll.approve';

    /** null, 'new' or the worker being changed. */
    public ?string $worker = null;

    public string $name = '';

    public string $jobTitle = '';

    public string $kind = 'employee';

    public string $startDate = '';

    public string $endDate = '';

    public string $basicPay = '';

    public string $fundId = '';

    public string $groupId = '';

    public string $payMethod = '';

    public string $bankName = '';

    public string $payAccount = '';

    public string $taxNumber = '';

    public string $pensionNumber = '';

    public string $notes = '';

    public bool $active = true;

    /** The items the worker gets every month: item id => ['on' => bool, 'value' => string]. */
    public array $gets = [];

    /** null, 'new' or the pay item being changed. */
    public ?string $item = null;

    public string $itemName = '';

    public string $itemKind = 'allowance';

    public string $itemCalc = 'fixed';

    public string $itemRate = '';

    public string $itemPayee = '';

    public bool $itemKept = false;

    public bool $itemActive = true;

    public bool $showLeft = false;

    private const NUMBER = ['nullable', 'regex:/^\d[\d,]*(\.\d{1,4})?$/'];

    private static function number(string $typed): ?float
    {
        return trim($typed) === '' ? null : (float) str_replace(',', '', $typed);
    }

    public function openWorker(string $which): void
    {
        abort_unless($this->allowed('payroll.manage'), 403);
        $this->resetErrorBag();
        $this->notice = null;
        $this->item = null;
        $this->unpick();
        $this->reset('name', 'jobTitle', 'kind', 'endDate', 'basicPay', 'groupId', 'payMethod', 'bankName', 'payAccount', 'taxNumber', 'pensionNumber', 'notes', 'active', 'gets');

        if ($this->worker === $which) {
            $this->worker = null;

            return;
        }
        $this->worker = $which;
        $this->startDate = $this->today();
        $this->fundId = (string) $this->db()->table('funds')->where('code', 'LOCAL')->value('id');
        foreach ($this->db()->table('payroll_items')->pluck('id') as $id) {
            $this->gets[$id] = ['on' => false, 'value' => ''];
        }

        if ($which !== 'new') {
            $row = $this->db()->table('payroll_workers')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->name = $row->name;
            $this->jobTitle = (string) $row->job_title;
            $this->kind = $row->kind;
            $this->startDate = $row->start_date;
            $this->endDate = (string) $row->end_date;
            $this->basicPay = (string) (float) $row->basic_pay;
            $this->fundId = $row->fund_id;
            $this->groupId = (string) $row->group_id;
            $this->payMethod = (string) $row->pay_method;
            $this->bankName = (string) $row->bank_name;
            $this->payAccount = (string) $row->pay_account;
            $this->taxNumber = (string) $row->tax_number;
            $this->pensionNumber = (string) $row->pension_number;
            $this->notes = (string) $row->notes;
            $this->active = (bool) $row->is_active;
            if ($row->person_id) {
                $this->pick($row->person_id);
            }
            foreach ($this->db()->table('payroll_worker_items')->where('worker_id', $which)->get() as $mine) {
                $this->gets[$mine->item_id] = ['on' => true, 'value' => $mine->value === null ? '' : (string) (float) $mine->value];
            }
        }
    }

    public function saveWorker(): void
    {
        if ($this->pickedId !== null && trim($this->name) === '') {
            $this->name = (string) preg_replace('/ \([^)]*\)$/', '', (string) $this->pickedName);
        }
        $this->validate([
            'name' => 'required|string|max:120', 'jobTitle' => 'nullable|string|max:120',
            'kind' => [Rule::in(array_keys(Labels::WORKER_KIND))],
            'startDate' => 'required|date', 'endDate' => 'nullable|date|after_or_equal:startDate',
            'basicPay' => ['required', 'regex:/^\d[\d,]*(\.\d{1,2})?$/'],
            'fundId' => 'required|uuid', 'groupId' => 'nullable|uuid',
            'payMethod' => ['nullable', Rule::in(array_keys(Labels::WORKER_PAY_METHOD))],
            'gets.*.value' => self::NUMBER,
        ], ['basicPay.regex' => __('Write the amount as a number.'), 'gets.*.value.regex' => __('Write the amount as a number.')],
            ['name' => 'name', 'jobTitle' => 'job', 'startDate' => 'first day of work', 'endDate' => 'last day of work',
                'basicPay' => 'pay', 'fundId' => 'fund', 'groupId' => 'department']);

        $id = $this->worker === 'new' ? (string) Str::uuid() : $this->worker;
        $values = [
            'person_id' => $this->pickedId, 'name' => trim($this->name), 'job_title' => trim($this->jobTitle) ?: null, 'kind' => $this->kind,
            'start_date' => $this->startDate, 'end_date' => $this->endDate ?: null, 'basic_pay' => self::number($this->basicPay) ?? 0,
            'fund_id' => $this->fundId, 'group_id' => $this->groupId ?: null, 'pay_method' => $this->payMethod ?: null,
            'bank_name' => trim($this->bankName) ?: null, 'pay_account' => trim($this->payAccount) ?: null,
            'tax_number' => trim($this->taxNumber) ?: null, 'pension_number' => trim($this->pensionNumber) ?: null,
            'notes' => trim($this->notes) ?: null, 'is_active' => $this->active,
        ];
        $gets = collect($this->gets)->filter(fn ($g) => ! empty($g['on']))->map(fn ($g) => self::number((string) ($g['value'] ?? '')));

        if ($this->attempt(function () use ($id, $values, $gets) {
            $db = $this->db();
            $this->worker === 'new'
                ? $db->table('payroll_workers')->insert($values + ['id' => $id, 'church_id' => $this->churchId()])
                : $db->table('payroll_workers')->where('id', $id)->update($values);
            $db->table('payroll_worker_items')->where('worker_id', $id)->whereNotIn('item_id', $gets->keys()->all())->delete();
            foreach ($gets as $itemId => $value) {
                $db->table('payroll_worker_items')->updateOrInsert(
                    ['worker_id' => $id, 'item_id' => $itemId], ['church_id' => $this->churchId(), 'value' => $value]
                );
            }
        }, __('The worker was saved.'))) {
            $this->worker = null;
            $this->unpick();
        }
    }

    public function removeWorker(string $id): void
    {
        $this->attempt(fn () => $this->db()->table('payroll_workers')->where('id', $id)->delete(), __('The worker was removed.'));
        $this->worker = null;
    }

    public function openItem(string $which): void
    {
        abort_unless($this->allowed('payroll.manage'), 403);
        $this->resetErrorBag();
        $this->notice = null;
        $this->worker = null;
        $this->reset('itemName', 'itemKind', 'itemCalc', 'itemRate', 'itemPayee', 'itemKept', 'itemActive');

        if ($this->item === $which) {
            $this->item = null;

            return;
        }
        $this->item = $which;

        if ($which !== 'new') {
            $row = $this->db()->table('payroll_items')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->itemName = $row->name;
            $this->itemKind = $row->kind;
            $this->itemCalc = $row->calc;
            $this->itemRate = $row->rate === null ? '' : (string) (float) $row->rate;
            $this->itemPayee = (string) $row->payee_id;
            $this->itemKept = (bool) $row->kept_by_church;
            $this->itemActive = (bool) $row->is_active;
        }
    }

    public function saveItem(): void
    {
        $this->validate([
            'itemName' => ['required', 'string', 'max:80', Rule::unique('staff.payroll_items', 'name')
                ->where('church_id', $this->churchId())->ignore($this->item === 'new' ? null : $this->item)],
            'itemKind' => [Rule::in(array_keys(Labels::PAY_ITEM_KIND))],
            'itemCalc' => [Rule::in($this->itemKind === 'allowance' ? ['fixed', 'percent_basic'] : array_keys(Labels::PAY_ITEM_CALC))],
            'itemRate' => self::NUMBER, 'itemPayee' => 'nullable|uuid',
        ], ['itemName.unique' => __('There is already a pay item with this name.'), 'itemRate.regex' => __('Write the amount as a number.'),
            'itemCalc.in' => __('An allowance is a fixed amount or a percentage of the basic pay.')],
            ['itemName' => 'name', 'itemRate' => 'usual amount or percentage', 'itemPayee' => 'payee']);

        $rate = self::number($this->itemRate);
        if ($this->itemCalc !== 'fixed' && $rate !== null && $rate > 100) {
            $this->addError('itemRate', __('A percentage is 100 at most.'));

            return;
        }
        $kept = $this->itemKind === 'deduction' && $this->itemKept;
        $values = [
            'name' => trim($this->itemName), 'kind' => $this->itemKind, 'calc' => $this->itemCalc, 'rate' => $rate,
            'payee_id' => $this->itemKind === 'allowance' || $kept ? null : ($this->itemPayee ?: null),
            'kept_by_church' => $kept, 'is_active' => $this->itemActive,
        ];

        if ($this->attempt(fn () => $this->item === 'new'
            ? $this->db()->table('payroll_items')->insert($values + ['church_id' => $this->churchId(),
                'sort_order' => 10 + (int) $this->db()->table('payroll_items')->max('sort_order')])
            : $this->db()->table('payroll_items')->where('id', $this->item)->update($values), __('The pay item was saved.'))) {
            $this->item = null;
        }
    }

    public function render()
    {
        $db = $this->db();
        $workers = $db->table('v_payroll_workers')->when(! $this->showLeft, fn ($q) => $q->where('is_active', true))
            ->orderByDesc('is_active')->orderBy('name')->get()
            ->each(fn ($w) => $w->pay = json_decode((string) $db->scalar('select payroll_worker_pay(?)', [$w->id]), true));

        return view('livewire.payroll.workers', [
            'workers' => $workers,
            'left' => $db->table('payroll_workers')->where('is_active', false)->count(),
            'items' => $db->table('payroll_items as i')->leftJoin('payees as y', 'y.id', '=', 'i.payee_id')
                ->orderByRaw("array_position(array['allowance', 'deduction', 'employer'], i.kind), i.sort_order, i.name")
                ->get(['i.*', 'y.name as payee_name']),
            'funds' => $db->table('funds')->where('is_active', true)->where('fund_class', '<>', 'conference')->orderBy('name')->pluck('name', 'id')->all(),
            'groups' => $db->table('groups')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'payees' => $db->table('payees')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'canManage' => $this->allowed('payroll.manage'),
            'canPickPeople' => $this->allowed('members.view'),
            'canSeePayees' => $this->allowed('payments.create|remittances.manage'),
            'currency' => $this->currency(),
        ]);
    }
}
