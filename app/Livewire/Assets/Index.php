<?php

namespace App\Livewire\Assets;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The fixed asset register: what the church owns, what it cost, where it is
 * and who looks after it. A list beside the books, not part of them: nothing
 * here posts to the ledger. Every figure is the database's (asset_register,
 * asset_register_totals, part 44), which also decides who reads the register
 * ('assets.view') and who changes it ('assets.manage').
 */
#[Layout('layouts.app')]
#[Title('Fixed assets')]
class Index extends Component
{
    use StaffScreen;

    public const PERMISSION = 'assets.view|assets.manage';

    #[Url]
    public string $search = '';

    #[Url]
    public string $categoryId = '';

    /** 'held' (in use or in repair), 'all', or one status. */
    #[Url]
    public string $show = 'held';

    #[Url]
    public string $groupId = '';

    /** The day the register is read for; '' is today. */
    #[Url]
    public string $asOf = '';

    public bool $categoriesOpen = false;

    /** null, 'new' or the category being changed. */
    public ?string $category = null;

    public string $categoryName = '';

    public string $categoryYears = '';

    public bool $categoryActive = true;

    public function updatedAsOf(): void
    {
        $this->validateOnly('asOf', ['asOf' => 'nullable|date_format:Y-m-d|before_or_equal:today'], attributes: ['asOf' => 'date']);
    }

    public function toggleCategories(): void
    {
        $this->categoriesOpen = ! $this->categoriesOpen;
        $this->category = null;
    }

    public function openCategory(string $which): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->reset('categoryName', 'categoryYears', 'categoryActive');

        if ($this->category === $which) {
            $this->category = null;

            return;
        }
        $this->category = $which;

        if ($which !== 'new') {
            $row = $this->db()->table('asset_categories')->where('id', $which)->first();
            abort_if($row === null, 404);
            $this->categoryName = $row->name;
            $this->categoryYears = Form::toYears($row->useful_life_months);
            $this->categoryActive = (bool) $row->is_active;
        }
    }

    public function saveCategory(): void
    {
        $this->validate([
            'categoryName' => ['required', 'string', 'max:80', Rule::unique('staff.asset_categories', 'name')
                ->where('church_id', $this->churchId())->ignore($this->category === 'new' ? null : $this->category)],
            'categoryYears' => 'nullable|numeric|min:0.5|max:100',
        ], ['categoryName.unique' => __('There is already an asset category with this name.')],
            ['categoryName' => 'name', 'categoryYears' => 'useful life']);

        $values = [
            'name' => trim($this->categoryName),
            'useful_life_months' => Form::toMonths($this->categoryYears),
            'is_active' => $this->categoryActive,
        ];

        if ($this->attempt(fn () => $this->category === 'new'
            ? $this->db()->table('asset_categories')->insert($values + ['church_id' => $this->churchId()])
            : $this->db()->table('asset_categories')->where('id', $this->category)->update($values), __('The asset category was saved.'))) {
            $this->category = null;
        }
    }

    /** The day asked for, or null for today; a date that makes no sense is today. */
    private function day(): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->asOf) && $this->asOf <= $this->today() ? $this->asOf : null;
    }

    public function render()
    {
        $db = $this->db();
        $day = $this->day();
        $find = mb_strtolower(trim($this->search));

        $assets = collect($db->select('select * from asset_register(?)', [$day]))
            ->filter(fn ($a) => match ($this->show) {
                'held' => in_array($a->status, ['in_use', 'in_repair'], true),
                'all' => true,
                default => $a->status === $this->show,
            })
            ->filter(fn ($a) => $this->categoryId === '' || $a->category_id === $this->categoryId)
            ->filter(fn ($a) => $this->groupId === '' || $a->group_id === $this->groupId)
            ->filter(fn ($a) => $find === '' || str_contains(mb_strtolower(implode(' ', [
                $a->tag_number, $a->name, $a->model, $a->serial_number, $a->location, $a->custodian_name, $a->supplier,
            ])), $find))
            ->values();

        return view('livewire.assets.index', [
            'assets' => $assets,
            'totals' => json_decode((string) $db->scalar('select asset_register_totals(?)', [$day]), true),
            'day' => $day ?? $this->today(),
            'isToday' => $day === null || $day === $this->today(),
            'canManage' => $this->allowed('assets.manage'),
            'currency' => $this->currency(),
            'categories' => $db->table('asset_categories')->orderByDesc('is_active')->orderBy('name')->get(),
            'groups' => $db->table('groups')->whereIn('id', $db->table('fixed_assets')->whereNotNull('group_id')->select('group_id'))
                ->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
