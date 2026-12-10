<?php

namespace App\Livewire\Users;

use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** What each role may do. The roles that come with the system can be adjusted; a church can add its own. */
#[Layout('layouts.app')]
#[Title('Roles')]
class Roles extends Component
{
    use StaffScreen;

    public const PERMISSION = 'users.manage';

    /** The headings the permissions are grouped under. @translated */
    public const MODULES = [
        'members' => 'Members', 'receipts' => 'Receipts and collections', 'expenses' => 'Expenses and payments',
        'cash' => 'Cash, bank and mobile money', 'funds' => 'Funds', 'remittance' => 'Remittance', 'budgets' => 'Budgets',
        'ledger' => 'Ledger', 'assets' => 'Assets', 'notify' => 'Messages', 'admin' => 'Administration',
    ];

    public string $roleId = '';

    /** @var list<string> permission codes of the chosen role */
    public array $codes = [];

    public string $newName = '';

    public string $newDescription = '';

    public function mount(): void
    {
        $this->choose((string) $this->db()->table('roles')->orderByDesc('is_system')->orderBy('name')->value('id'));
    }

    public function choose(string $roleId): void
    {
        $this->roleId = $roleId;
        $this->codes = $this->db()->table('role_permissions')->where('role_id', $roleId)->pluck('permission_code')->all();
        $this->resetErrorBag();
        $this->notice = null;
    }

    public function save(): void
    {
        $db = $this->db();
        $role = $db->table('roles')->where('id', $this->roleId)->first();
        abort_if($role === null, 404);

        $wanted = $db->table('permissions')->whereIn('code', $this->codes)->pluck('code')->all();
        $held = $db->table('role_permissions')->where('role_id', $role->id)->pluck('permission_code')->all();

        $this->attempt(function () use ($db, $role, $wanted, $held) {
            foreach (array_diff($wanted, $held) as $code) {
                $db->table('role_permissions')->insert(['church_id' => $this->churchId(), 'role_id' => $role->id, 'permission_code' => $code]);
            }
            if ($remove = array_diff($held, $wanted)) {
                $db->table('role_permissions')->where('role_id', $role->id)->whereIn('permission_code', $remove)->delete();
            }
        }, __('What :name may do was saved.', ['name' => __($role->name)]));

        $this->codes = $db->table('role_permissions')->where('role_id', $role->id)->pluck('permission_code')->all();
    }

    public function add(): void
    {
        $this->validate(['newName' => 'required|string|max:60', 'newDescription' => 'nullable|string|max:200'], attributes: ['newName' => 'name']);

        $id = null;
        $done = $this->attempt(function () use (&$id) {
            $id = $this->db()->table('roles')->insertGetId($this->clean([
                'church_id' => $this->churchId(), 'name' => $this->newName, 'description' => $this->newDescription,
            ]));
        }, __('The role was added. Tick what it may do and save.'));

        if ($done) {
            $this->reset('newName', 'newDescription');
            $this->roleId = $id;
            $this->codes = [];
        }
    }

    public function remove(): void
    {
        if ($this->attempt(fn () => $this->db()->table('roles')->where('id', $this->roleId)->delete(), __('The role was removed.'))) {
            $this->mount();
            $this->notice = __('The role was removed.');
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.users.roles', [
            'roles' => $db->table('roles as r')
                ->selectRaw('r.id, r.name, r.description, r.is_system, (select count(*) from church_user_roles cur where cur.role_id = r.id) as users')
                ->orderByDesc('r.is_system')->orderBy('r.name')->get(),
            'permissions' => $db->table('permissions')->orderBy('code')->get()->groupBy('module'),
            'modules' => self::MODULES,
        ]);
    }
}
