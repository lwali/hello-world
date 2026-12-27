<?php

namespace App\Livewire\Budgets;

use App\Database\DatabaseFunction;
use App\Livewire\Concerns\StaffScreen;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's budgets, year by year, with every version of each. A budget is
 * entered as a draft by someone with 'budgets.manage', approved by someone
 * else with 'budgets.approve', and never changed after that: a change is a
 * new version, which takes the old one's place when it is approved. The steps
 * are the database's (part 36).
 */
#[Layout('layouts.app')]
#[Title('Budgets')]
class Index extends Component
{
    use StaffScreen;

    public const PERMISSION = 'budgets.manage|budgets.approve|budgets.view';

    public string $fiscalYearId = '';

    public string $name = '';

    /** A budget to start from, or '' for an empty one. */
    public string $copyFrom = '';

    public function create()
    {
        $this->validate([
            'fiscalYearId' => 'required|uuid', 'name' => 'required|string|max:80', 'copyFrom' => 'nullable|uuid',
        ], ['fiscalYearId.required' => __('Choose the year of the budget.')], ['name' => 'name']);

        $id = null;
        $done = $this->attempt(function () use (&$id) {
            $id = $this->copyFrom !== ''
                ? DatabaseFunction::value('copy_budget', [$this->copyFrom, $this->fiscalYearId, trim($this->name)])
                : DatabaseFunction::value('save_budget', [null, $this->fiscalYearId, trim($this->name), '[]', null]);
        });

        return $done ? $this->redirectRoute('budgets.show', $id, navigate: false) : null;
    }

    public function render()
    {
        $db = $this->db();
        $budgets = $db->table('v_budgets')->orderByDesc('start_date')->orderBy('name')->orderByDesc('version')->get();

        return view('livewire.budgets.index', [
            'years' => $budgets->groupBy('fiscal_year'),
            'canManage' => $this->allowed('budgets.manage'),
            'fiscalYears' => $db->table('fiscal_years')->where('status', '<>', 'closed')->orderBy('start_date')->pluck('name', 'id')->all(),
            'sources' => $budgets->mapWithKeys(fn ($b) => [$b->id => "{$b->fiscal_year} · {$b->name} · v{$b->version}"])->all(),
            'currency' => $this->currency(),
        ]);
    }
}
