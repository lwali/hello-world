<?php

namespace App\Livewire\Payments;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Who the church pays (suppliers, people, the conference) and the kinds of
 * expense a request is made of. These are plain records: the database lets
 * the treasury office change payees, and the Treasurer or the Administrator
 * change expense categories (part 30), and refuses anyone else.
 */
#[Layout('layouts.app')]
#[Title('Payees and expense categories')]
class Payees extends Component
{
    use StaffScreen;

    public const PERMISSION = 'payments.create|remittances.manage|settings.manage|ledger.post';

    private const PAYEES = 'payments.create|remittances.manage';

    private const CATEGORIES = 'settings.manage|ledger.post';

    /** null, 'new' or the payee being changed. */
    public ?string $payee = null;

    public string $name = '';

    public string $kind = 'supplier';

    public string $phone = '';

    public string $bank_name = '';

    public string $bank_account = '';

    public string $mobile_money_number = '';

    public string $tax_number = '';

    public bool $is_active = true;

    /** null, 'new' or the category being changed. */
    public ?string $category = null;

    public string $categoryName = '';

    public string $accountId = '';

    public bool $categoryActive = true;

    public function openPayee(string $which): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->category = null;
        $this->reset('name', 'kind', 'phone', 'bank_name', 'bank_account', 'mobile_money_number', 'tax_number', 'is_active');

        if ($this->payee === $which) {
            $this->payee = null;

            return;
        }
        $this->payee = $which;

        if ($which !== 'new') {
            $row = $this->db()->table('payees')->where('id', $which)->first();
            abort_if($row === null, 404);
            foreach (['name', 'kind', 'phone', 'bank_name', 'bank_account', 'mobile_money_number', 'tax_number'] as $field) {
                $this->{$field} = (string) $row->{$field};
            }
            $this->is_active = (bool) $row->is_active;
        }
    }

    public function savePayee(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('staff.payees', 'name')
                ->where('church_id', $this->churchId())->ignore($this->payee === 'new' ? null : $this->payee)],
            'kind' => [Rule::in(array_keys(Labels::PAYEE_KIND))],
            'phone' => 'nullable|string|max:30', 'bank_name' => 'nullable|string|max:80', 'bank_account' => 'nullable|string|max:40',
            'mobile_money_number' => 'nullable|string|max:30', 'tax_number' => 'nullable|string|max:30',
        ], ['name.unique' => __('There is already a payee with this name.')]);

        $values = $this->clean([
            'name' => $this->name, 'kind' => $this->kind, 'phone' => $this->phone, 'bank_name' => $this->bank_name,
            'bank_account' => $this->bank_account, 'mobile_money_number' => $this->mobile_money_number,
            'tax_number' => $this->tax_number, 'is_active' => $this->is_active,
        ]);

        if ($this->attempt(fn () => $this->payee === 'new'
            ? $this->db()->table('payees')->insert($values + ['church_id' => $this->churchId()])
            : $this->db()->table('payees')->where('id', $this->payee)->update($values), __('The payee was saved.'))) {
            $this->payee = null;
        }
    }

    public function openCategory(string $which): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->payee = null;
        $this->reset('categoryName', 'accountId', 'categoryActive');

        if ($this->category === $which) {
            $this->category = null;

            return;
        }
        $this->category = $which;

        if ($which !== 'new') {
            $row = $this->db()->table('expense_categories')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->categoryName = $row->name;
            $this->accountId = $row->account_id;
            $this->categoryActive = (bool) $row->is_active;
        }
    }

    public function saveCategory(): void
    {
        $this->validate([
            'categoryName' => ['required', 'string', 'max:80', Rule::unique('staff.expense_categories', 'name')
                ->where('church_id', $this->churchId())->ignore($this->category === 'new' ? null : $this->category)],
            'accountId' => 'required|uuid',
        ], [
            'categoryName.unique' => __('There is already an expense category with this name.'),
            'accountId.required' => __('Choose the ledger account this kind of expense is posted to.'),
        ], ['categoryName' => 'name']);

        $values = ['name' => trim($this->categoryName), 'account_id' => $this->accountId, 'is_active' => $this->categoryActive];

        if ($this->attempt(fn () => $this->category === 'new'
            ? $this->db()->table('expense_categories')->insert($values + ['church_id' => $this->churchId()])
            : $this->db()->table('expense_categories')->where('id', $this->category)->update($values), __('The expense category was saved.'))) {
            $this->category = null;
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.payments.payees', [
            'canPayees' => $this->allowed(self::PAYEES),
            'canCategories' => $this->allowed(self::CATEGORIES),
            'payees' => $db->table('payees')->orderByDesc('is_active')->orderBy('name')->get(),
            'categories' => $db->table('expense_categories as c')->join('ledger_accounts as a', 'a.id', '=', 'c.account_id')
                ->orderByDesc('c.is_active')->orderBy('c.name')
                ->get(['c.id', 'c.name', 'c.is_active', 'a.code as account_code', 'a.name as account_name']),
            'expenseAccounts' => $db->table('ledger_accounts')->where('account_type', 'expense')->where('is_header', false)
                ->orderBy('code')->get(['id', 'code', 'name'])->mapWithKeys(fn ($a) => [$a->id => $a->code.' '.__($a->name)])->all(),
        ]);
    }
}
