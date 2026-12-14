<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * What decides how a receipt is posted: the church's kinds of giving, its
 * funds, and how each giving is shared out between funds (part 47). A new
 * church starts with the usual ones; here it changes its own. The database
 * checks every change and keeps the shares that were in force on each day.
 */
#[Layout('layouts.app')]
#[Title('Giving setup')]
class Giving extends Component
{
    use StaffScreen;

    /** 'giving.view' opens the screen to look only (the Treasurer); 'giving.setup' changes it. */
    public const PERMISSION = 'giving.setup|giving.view';

    private const CHANGE = 'giving.setup';

    /** What is open: null, 'giving', 'shares' or 'fund'. */
    public ?string $panel = null;

    /** 'new' or the id of the giving or fund that is open. */
    public ?string $editing = null;

    /** A giving: code, name, name_local, kind, group_id, requires_giver, member_can_select, is_active, fund_id (new only). */
    public array $g = [];

    /** A fund: code, name, name_local, fund_class, owner_group_id, default_account_id, description, is_active. */
    public array $f = [];

    /** The shares being typed: fund, percentage, account ('' is the fund's usual account). */
    public array $lines = [];

    /** The day the new shares start; '' lets the database choose. */
    public string $from = '';

    public function openGiving(string $which): void
    {
        if (! $this->toggle('giving', $which)) {
            return;
        }

        $this->g = ['code' => '', 'name' => '', 'name_local' => '', 'kind' => 'offering', 'group_id' => '',
            'requires_giver' => false, 'member_can_select' => true, 'is_active' => true, 'fund_id' => ''];

        if ($which !== 'new') {
            $row = $this->db()->table('giving_categories')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->g = ['code' => $row->code, 'name' => $row->name, 'name_local' => (string) $row->name_local, 'kind' => $row->kind,
                'group_id' => (string) $row->group_id, 'requires_giver' => (bool) $row->requires_giver,
                'member_can_select' => (bool) $row->member_can_select, 'is_active' => (bool) $row->is_active, 'fund_id' => ''];
        }
    }

    public function saveGiving(): void
    {
        abort_unless($this->allowed(self::CHANGE), 403);
        $new = $this->editing === 'new';
        $this->validate([
            'g.code' => $new ? ['required', 'regex:/^[A-Za-z0-9_]{2,20}$/'] : [],
            'g.name' => 'required|string|max:80',
            'g.name_local' => 'nullable|string|max:80',
            'g.kind' => [Rule::in(array_keys(Labels::GIVING_KIND))],
            'g.group_id' => 'nullable|uuid',
            'g.fund_id' => $new ? 'required|uuid' : 'nullable',
        ], ['g.code.regex' => __('A code is 2 to 20 letters, digits or _ with no spaces.')],
            ['g.code' => 'code', 'g.name' => 'name', 'g.name_local' => 'name', 'g.kind' => 'kind', 'g.group_id' => 'department', 'g.fund_id' => 'fund']);

        $values = $this->clean([
            'name' => $this->g['name'], 'name_local' => $this->g['name_local'], 'kind' => $this->g['kind'], 'group_id' => $this->g['group_id'],
            'requires_giver' => (bool) $this->g['requires_giver'], 'member_can_select' => (bool) $this->g['member_can_select'],
        ]);

        $done = $new
            ? $this->step('add_giving_category', [json_encode($values + ['code' => $this->g['code']]), $this->g['fund_id']], __('The giving was added. All of it goes to the fund you chose; change its shares if it is shared out.')) !== null
            : $this->attempt(fn () => $this->db()->table('giving_categories')->where('id', $this->editing)
                ->update($values + ['is_active' => (bool) $this->g['is_active']]), __('The giving was saved.'));

        if ($done) {
            $this->panel = $this->editing = null;
        }
    }

    public function openShares(string $giving): void
    {
        if (! $this->toggle('shares', $giving)) {
            return;
        }

        $current = $this->db()->table('giving_category_allocations')->where('category_id', $giving)
            ->whereRaw('effective_from <= church_today() and (effective_to is null or effective_to >= church_today())')
            ->orderBy('sort_order')->orderByDesc('percentage')->get();

        $this->lines = $current->map(fn ($row) => [
            'fund' => $row->fund_id, 'percentage' => rtrim(rtrim((string) $row->percentage, '0'), '.'), 'account' => $row->account_id,
        ])->all() ?: [['fund' => '', 'percentage' => '100', 'account' => '']];
        $this->from = '';
    }

    public function addLine(): void
    {
        $this->lines[] = ['fund' => '', 'percentage' => '', 'account' => ''];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    /** A line whose fund changes goes back to that fund's usual account. */
    public function updatedLines($value, string $key): void
    {
        if (str_ends_with($key, '.fund')) {
            $this->lines[(int) $key]['account'] = '';
        }
    }

    public function saveShares(): void
    {
        abort_unless($this->allowed(self::CHANGE), 403);
        $this->validate([
            'lines' => 'required|array|min:1',
            'lines.*.fund' => 'required|uuid',
            'lines.*.percentage' => 'required|numeric|gt:0|max:100',
            'lines.*.account' => 'nullable|uuid',
            'from' => 'nullable|date',
        ], attributes: ['lines.*.fund' => 'fund', 'lines.*.percentage' => 'share', 'lines.*.account' => 'account', 'from' => 'date']);

        $lines = array_map(fn ($line) => [
            'fund_id' => $line['fund'], 'percentage' => (string) $line['percentage'], 'account_id' => $line['account'] ?: null,
        ], $this->lines);

        $start = $this->step('set_giving_split', [$this->editing, json_encode($lines), $this->from ?: null]);

        if ($start !== null) {
            $this->notice = (string) $start <= $this->today()
                ? __('The shares were saved. Receipts already issued keep the shares they were posted with.')
                : __('The shares were saved and start on :day. Until then the present shares stay.', ['day' => Labels::day((string) $start)]);
            $this->panel = $this->editing = null;
        }
    }

    public function openFund(string $which): void
    {
        if (! $this->toggle('fund', $which)) {
            return;
        }

        $this->f = ['code' => '', 'name' => '', 'name_local' => '', 'fund_class' => 'local_restricted', 'owner_group_id' => '',
            'default_account_id' => '', 'description' => '', 'is_active' => true];

        if ($which !== 'new') {
            $row = $this->db()->table('funds')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->f = ['code' => $row->code, 'name' => $row->name, 'name_local' => (string) $row->name_local, 'fund_class' => $row->fund_class,
                'owner_group_id' => (string) $row->owner_group_id, 'default_account_id' => (string) $row->default_account_id,
                'description' => (string) $row->description, 'is_active' => (bool) $row->is_active];
        }
    }

    /** The accounts on offer depend on the kind of fund. */
    public function updatedF($value, string $key): void
    {
        if ($key === 'fund_class') {
            $this->f['default_account_id'] = '';
        }
    }

    public function saveFund(): void
    {
        abort_unless($this->allowed(self::CHANGE), 403);
        $new = $this->editing === 'new';
        $this->validate([
            'f.code' => $new ? ['required', 'regex:/^[A-Za-z0-9_]{2,20}$/'] : [],
            'f.name' => 'required|string|max:80',
            'f.name_local' => 'nullable|string|max:80',
            'f.fund_class' => [Rule::in(array_keys(Labels::FUND_CLASS))],
            'f.owner_group_id' => 'nullable|uuid',
            'f.default_account_id' => 'required|uuid',
            'f.description' => 'nullable|string|max:300',
        ], ['f.code.regex' => __('A code is 2 to 20 letters, digits or _ with no spaces.')],
            ['f.code' => 'code', 'f.name' => 'name', 'f.name_local' => 'name', 'f.fund_class' => 'kind', 'f.owner_group_id' => 'department',
                'f.default_account_id' => 'account', 'f.description' => 'description']);

        $values = $this->clean([
            'name' => $this->f['name'], 'name_local' => $this->f['name_local'], 'owner_group_id' => $this->f['owner_group_id'],
            'default_account_id' => $this->f['default_account_id'], 'description' => $this->f['description'],
        ]);

        $done = $this->attempt(function () use ($new, $values) {
            $new
                ? $this->db()->table('funds')->insert($values + ['church_id' => $this->churchId(), 'code' => $this->f['code'], 'fund_class' => $this->f['fund_class']])
                : $this->db()->table('funds')->where('id', $this->editing)->update($values + ['is_active' => (bool) $this->f['is_active']]);
        }, __('The fund was saved.'));

        if ($done) {
            $this->panel = $this->editing = null;
        }
    }

    public function shut(): void
    {
        $this->panel = $this->editing = null;
    }

    /** Opens a panel, or closes it when it is the one already open. False when it closed. */
    private function toggle(string $panel, string $which): bool
    {
        abort_unless($this->allowed(self::CHANGE), 403);
        $this->resetErrorBag();
        $this->notice = null;

        if ($this->panel === $panel && $this->editing === $which) {
            $this->panel = $this->editing = null;

            return false;
        }

        $this->panel = $panel;
        $this->editing = $which;

        return true;
    }

    public function render()
    {
        $db = $this->db();
        $today = $this->today();

        $funds = $db->table('funds as f')
            ->leftJoin('groups as d', 'd.id', '=', 'f.owner_group_id')
            ->leftJoin('ledger_accounts as a', 'a.id', '=', 'f.default_account_id')
            ->selectRaw('f.*, d.name as department, a.code as account_code, a.name as account_name, a.name_local as account_name_local, fund_balance(f.id) as balance')
            ->orderByRaw("array_position(array['conference','local_unrestricted','local_restricted'], f.fund_class::text), f.name")->get();

        // the shares in force today and those still to start, per giving and start day
        $shares = $db->table('giving_category_allocations as s')
            ->join('funds as f', 'f.id', '=', 's.fund_id')
            ->join('ledger_accounts as a', 'a.id', '=', 's.account_id')
            ->where(fn ($q) => $q->whereNull('s.effective_to')->orWhere('s.effective_to', '>=', $today))
            ->orderBy('s.effective_from')->orderBy('s.sort_order')->orderByDesc('s.percentage')
            ->get(['s.category_id', 's.effective_from', 's.percentage', 'f.name', 'f.name_local', 'f.fund_class', 'a.code as account_code', 'a.name as account_name'])
            ->groupBy('category_id')->map(fn ($rows) => $rows->groupBy('effective_from'));

        $accounts = $db->table('ledger_accounts')->where('is_header', false)->where('is_active', true)
            ->whereIn('account_type', ['liability', 'income'])->orderBy('code')->get(['id', 'code', 'name', 'name_local', 'account_type']);
        $accountsOf = fn (string $class) => $accounts->where('account_type', $class === 'conference' ? 'liability' : 'income')
            ->mapWithKeys(fn ($a) => [$a->id => $a->code.' '.Labels::local($a->name, $a->name_local)])->all();

        $open = $this->panel === 'shares' ? $db->table('giving_categories')->where('id', $this->editing)->first() : null;

        return view('livewire.settings.giving', [
            'today' => $today,
            'canChange' => $this->allowed(self::CHANGE),
            'currency' => $this->currency(),
            'givings' => $db->table('giving_categories as c')->leftJoin('groups as d', 'd.id', '=', 'c.group_id')
                ->selectRaw('c.*, d.name as department')->orderByDesc('c.is_active')->orderBy('c.sort_order')->orderBy('c.name')->get(),
            'shares' => $shares,
            'funds' => $funds,
            'fundOptions' => $funds->where('is_active', true)->mapWithKeys(fn ($f) => [$f->id => Labels::local($f->name, $f->name_local)])->all(),
            'fundClass' => $funds->pluck('fund_class', 'id')->all(),
            'usualAccount' => $funds->mapWithKeys(fn ($f) => [$f->id => $f->account_code ? $f->account_code.' '.$f->account_name : null])->all(),
            'accountsOf' => $accountsOf,
            'groups' => $db->table('groups')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'open' => $open,
            'earliest' => $open ? $db->scalar('select giving_split_earliest(?)', [$open->id]) : null,
            'history' => $open ? $db->table('giving_category_allocations as s')->join('funds as f', 'f.id', '=', 's.fund_id')
                ->where('s.category_id', $open->id)->where('s.effective_to', '<', $today)
                ->orderByDesc('s.effective_from')->orderBy('s.sort_order')
                ->get(['s.effective_from', 's.effective_to', 's.percentage', 'f.name', 'f.name_local'])->groupBy('effective_from') : collect(),
        ]);
    }
}
