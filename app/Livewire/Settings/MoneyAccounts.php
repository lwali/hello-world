<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Where the church's money sits: each teller's drawer, the safe, bank accounts
 * and mobile money tills, who is responsible for each and who may use it.
 */
#[Layout('layouts.app')]
#[Title('Money accounts')]
class MoneyAccounts extends Component
{
    use StaffScreen;

    public const PERMISSION = 'settings.manage';

    /** The ledger account a kind of money account posts to (its system tag in the chart of accounts). */
    private const LEDGER_TAG = ['cash_drawer' => 'cash', 'safe' => 'cash', 'petty_cash' => 'petty_cash', 'bank' => 'bank', 'mobile_money' => 'mobile_money'];

    /** null, 'new' or the account being changed. */
    public ?string $editing = null;

    public string $name = '';

    public string $kind = 'cash_drawer';

    public string $institution_name = '';

    public string $branch = '';

    public string $account_number = '';

    public string $custodian = '';

    public bool $is_active = true;

    // who may use the open account
    public string $userId = '';

    public bool $can_receive = true;

    public bool $can_pay = false;

    public function open(string $which): void
    {
        $this->resetErrorBag();
        $this->notice = null;

        if ($this->editing === $which) {
            $this->editing = null;

            return;
        }

        $this->editing = $which;
        $this->reset('name', 'kind', 'institution_name', 'branch', 'account_number', 'custodian', 'is_active', 'userId');

        if ($which !== 'new') {
            $row = $this->db()->table('money_accounts')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->name = $row->name;
            $this->kind = $row->kind;
            $this->institution_name = (string) $row->institution_name;
            $this->branch = (string) $row->branch;
            $this->account_number = (string) $row->account_number;
            $this->custodian = (string) $row->custodian_user_id;
            $this->is_active = (bool) $row->is_active;
        }
    }

    public function save(): void
    {
        $this->validate([
            'name' => 'required|string|max:80',
            'kind' => [Rule::in(array_keys(Labels::MONEY_ACCOUNT_KIND))],
            'custodian' => 'nullable|uuid',
        ]);

        $values = $this->clean([
            'name' => $this->name, 'institution_name' => $this->institution_name, 'branch' => $this->branch,
            'account_number' => $this->account_number, 'custodian_user_id' => $this->custodian, 'is_active' => $this->is_active,
        ]);

        $done = $this->attempt(function () use ($values) {
            $db = $this->db();

            if ($this->editing === 'new') {
                $ledger = $db->table('ledger_accounts')->where('system_tag', self::LEDGER_TAG[$this->kind])->value('id');
                abort_if($ledger === null, 422, 'The chart of accounts has no account for this kind of money account.');
                $db->table('money_accounts')->insert($values + [
                    'church_id' => $this->churchId(), 'kind' => $this->kind, 'ledger_account_id' => $ledger,
                ]);
            } else {
                $db->table('money_accounts')->where('id', $this->editing)->update($values);
            }
        }, __('The money account was saved.'));

        if ($done) {
            $this->editing = null;
        }
    }

    public function allow(): void
    {
        $this->validate(['userId' => 'required|uuid'], attributes: ['userId' => 'user']);

        if ($this->attempt(fn () => $this->db()->table('money_account_users')->updateOrInsert(
            ['church_id' => $this->churchId(), 'money_account_id' => $this->editing, 'user_id' => $this->userId],
            ['can_receive' => $this->can_receive, 'can_pay' => $this->can_pay, 'can_view' => true],
        ), 'Saved.')) {
            $this->reset('userId');
        }
    }

    public function disallow(string $userId): void
    {
        $this->attempt(fn () => $this->db()->table('money_account_users')
            ->where('money_account_id', $this->editing)->where('user_id', $userId)->delete(), 'Removed.');
    }

    public function render()
    {
        $db = $this->db();
        $editing = $this->editing !== null && $this->editing !== 'new';

        return view('livewire.settings.money-accounts', [
            'accounts' => $db->table('money_accounts as m')->leftJoin('users as u', 'u.id', '=', 'm.custodian_user_id')
                ->selectRaw("m.*, u.full_name as custodian_name, money_account_balance(m.id) as balance,
                    (select string_agg(x.full_name, ', ' order by x.full_name) from money_account_users mu join users x on x.id = mu.user_id where mu.money_account_id = m.id) as allowed")
                ->orderByRaw("array_position(array['cash_drawer','safe','petty_cash','bank','mobile_money'], m.kind::text), m.name")->get(),
            'staff' => $db->table('church_users as cu')->join('users as u', 'u.id', '=', 'cu.user_id')
                ->where('cu.is_active', true)->orderBy('u.full_name')->pluck('u.full_name', 'u.id')->all(),
            'allowed' => $editing ? $db->table('money_account_users as mu')->join('users as u', 'u.id', '=', 'mu.user_id')
                ->where('mu.money_account_id', $this->editing)->orderBy('u.full_name')
                ->get(['u.id', 'u.full_name', 'mu.can_receive', 'mu.can_pay']) : collect(),
            'currency' => $db->table('churches')->where('id', $this->churchId())->value('currency_code'),
            'status' => json_decode((string) $db->scalar('select church_setup_status()'), true),
        ]);
    }
}
