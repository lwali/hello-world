<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's chart of accounts (part 48): the accounts its books are kept
 * on. A new church starts with the usual ones; whoever holds 'accounts.manage'
 * adds and changes its own, and 'accounts.view' reads the list. The database
 * decides what may change: an account keeps its type, and one that is used or
 * has a balance stays in use.
 */
#[Layout('layouts.app')]
#[Title('Chart of accounts')]
class Accounts extends Component
{
    use StaffScreen;

    public const PERMISSION = 'accounts.manage|accounts.view';

    private const CHANGE = 'accounts.manage';

    /** null, 'new' or the account being changed. */
    public ?string $editing = null;

    /** code, name, name_local, account_type, parent_id, description, is_active; is_header and system_tag are shown only. */
    public array $a = [];

    public function open(string $which): void
    {
        abort_unless($this->allowed(self::CHANGE), 403);
        $this->resetErrorBag();
        $this->notice = null;

        if ($this->editing === $which) {
            $this->editing = null;

            return;
        }

        $this->editing = $which;
        $this->a = ['code' => '', 'name' => '', 'name_local' => '', 'account_type' => 'expense', 'parent_id' => '',
            'description' => '', 'is_active' => true, 'is_header' => false, 'system_tag' => null, 'used' => false];

        if ($which !== 'new') {
            $row = $this->db()->table('ledger_accounts')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->a = ['code' => $row->code, 'name' => $row->name, 'name_local' => (string) $row->name_local, 'account_type' => $row->account_type,
                'parent_id' => (string) $row->parent_id, 'description' => (string) $row->description, 'is_active' => (bool) $row->is_active,
                'is_header' => (bool) $row->is_header, 'system_tag' => $row->system_tag,
                'used' => $this->db()->table('journal_lines')->where('account_id', $which)->exists()];
        } else {
            $this->a['parent_id'] = $this->heading('expense');
        }
    }

    /** A new account goes under the heading of its type. */
    public function updatedA($value, string $key): void
    {
        if ($key === 'account_type' && $this->editing === 'new') {
            $this->a['parent_id'] = $this->heading((string) $value);
        }
    }

    public function save(): void
    {
        abort_unless($this->allowed(self::CHANGE), 403);
        $new = $this->editing === 'new';

        $this->validate([
            'a.code' => ['required', 'regex:/^[A-Za-z0-9]{2,10}$/'],
            'a.name' => 'required|string|max:80',
            'a.name_local' => 'nullable|string|max:80',
            'a.account_type' => [Rule::in(array_keys(Labels::ACCOUNT_TYPE))],
            'a.parent_id' => 'nullable|uuid',
            'a.description' => 'nullable|string|max:300',
        ], ['a.code.regex' => __('An account code is 2 to 10 digits or letters with no spaces.')],
            ['a.code' => 'code', 'a.name' => 'name', 'a.name_local' => 'name', 'a.account_type' => 'type', 'a.parent_id' => 'heading', 'a.description' => 'description']);

        $values = $this->clean([
            'code' => $this->a['code'], 'name' => $this->a['name'], 'name_local' => $this->a['name_local'],
            'parent_id' => $this->a['parent_id'], 'description' => $this->a['description'],
        ]);

        $done = $this->attempt(function () use ($new, $values) {
            $new
                ? $this->db()->table('ledger_accounts')->insert($values + ['church_id' => $this->churchId(), 'account_type' => $this->a['account_type'], 'is_header' => (bool) $this->a['is_header']])
                : $this->db()->table('ledger_accounts')->where('id', $this->editing)->update($values + ['is_active' => (bool) $this->a['is_active']]);
        }, __('The account was saved.'));

        if ($done) {
            $this->editing = null;
        }
    }

    private function heading(string $type): string
    {
        return (string) $this->db()->table('ledger_accounts')->where('account_type', $type)->where('is_header', true)
            ->where('is_active', true)->orderBy('code')->value('id');
    }

    public function render()
    {
        $db = $this->db();
        $accounts = $db->table('ledger_accounts as a')
            ->leftJoin('v_trial_balance as b', 'b.account_id', '=', 'a.id')
            ->leftJoin('ledger_accounts as h', 'h.id', '=', 'a.parent_id')
            ->selectRaw('a.*, b.balance, h.name as heading')
            ->orderByRaw("array_position(array['asset','liability','equity','income','expense'], a.account_type::text), a.code")->get();

        return view('livewire.settings.accounts', [
            'canChange' => $this->allowed(self::CHANGE),
            'currency' => $this->currency(),
            'accounts' => $accounts->groupBy('account_type'),
            'headings' => $this->editing === null ? [] : $accounts->where('is_header', true)->where('account_type', $this->a['account_type'])
                ->where('id', '<>', $this->editing)->mapWithKeys(fn ($h) => [$h->id => $h->code.' '.Labels::local($h->name, $h->name_local)])->all(),
        ]);
    }
}
