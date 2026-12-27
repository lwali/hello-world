<?php

namespace App\Livewire\Budgets;

use App\Database\DatabaseFunction;
use App\Livewire\Concerns\StaffScreen;
use App\Reports\ConferenceGoals;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The goals the conference gives the church for tithe and for offerings, per
 * fiscal year, and what was collected against them. That money is not the
 * church's to spend, so the goals are kept beside the budget and not in it.
 * A goal is one amount for the year (split into equal monthly portions) or
 * typed month by month. The steps are the database's (part 37):
 * save_conference_goals for 'budgets.manage', conference_goals_report to read.
 */
#[Layout('layouts.app')]
#[Title('Conference goals')]
class Goals extends Component
{
    use StaffScreen;

    public const PERMISSION = 'budgets.manage|budgets.approve|budgets.view';

    #[Url]
    public string $year = '';

    #[Url]
    public string $asOf = '';

    /** @var array<string, array{amount: string, notes: string, byMonth: bool, months: list<string>}> by fund id */
    public array $goals = [];

    public function mount(): void
    {
        $this->settle();
        $this->fromDatabase();
    }

    public function updatedYear(): void
    {
        $this->asOf = '';
        $this->settle();
        $this->fromDatabase();
    }

    private function years()
    {
        return $this->db()->table('fiscal_years')->orderByDesc('start_date')->get(['id', 'name', 'start_date', 'end_date', 'status']);
    }

    /** The year asked for, else the one today falls in, else the latest. */
    private function settle(): void
    {
        $years = $this->years();
        abort_if($years->isEmpty(), 404);
        $today = $this->today();

        $year = $years->firstWhere('id', $this->year)
            ?? $years->first(fn ($y) => $y->start_date <= $today && $today <= $y->end_date)
            ?? $years->first();
        $this->year = $year->id;

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->asOf) || strtotime($this->asOf) === false) {
            $this->asOf = $today;
        }
        $this->asOf = max($year->start_date, min($this->asOf, $year->end_date));
    }

    private function fromDatabase(): void
    {
        $this->goals = [];
        foreach (ConferenceGoals::figures($this->db(), $this->year, $this->asOf)['funds'] as $fund) {
            $this->goals[$fund['fund_id']] = [
                'amount' => $fund['goal'] === null ? '' : number_format((float) $fund['goal'], 2),
                'notes' => (string) $fund['notes'],
                'byMonth' => (bool) $fund['by_month'],
                'months' => array_map(fn ($m) => $fund['by_month'] ? number_format((float) $m['goal'], 2) : '', $fund['months']),
            ];
        }
    }

    private static function number(mixed $typed): float
    {
        return (float) str_replace([',', ' '], '', (string) $typed);
    }

    /** Open or close the months of a goal. Opening them starts from the year's goal in equal portions. */
    public function byMonth(string $fundId): void
    {
        if (! isset($this->goals[$fundId])) {
            return;
        }
        $goal = &$this->goals[$fundId];
        $goal['byMonth'] = ! $goal['byMonth'];

        if ($goal['byMonth'] && implode('', array_map('trim', $goal['months'])) === '' && self::number($goal['amount']) > 0) {
            $count = count($goal['months']);
            $portion = round(self::number($goal['amount']) / $count, 2);
            $goal['months'] = array_map(
                fn ($no) => number_format($no < $count ? $portion : self::number($goal['amount']) - $portion * ($count - 1), 2),
                range(1, $count),
            );
        }
    }

    public function save(): void
    {
        $this->validate([
            'goals.*.amount' => ['nullable', 'regex:/^\d[\d, ]*(\.\d{1,2})?$/'],
            'goals.*.months.*' => ['nullable', 'regex:/^\d[\d, ]*(\.\d{1,2})?$/'],
            'goals.*.notes' => 'nullable|string|max:200',
        ], [
            'goals.*.amount.regex' => __('Write the amount as a number, such as 125000.'),
            'goals.*.months.*.regex' => __('Write the amount as a number, such as 125000.'),
        ]);

        $goals = [];
        foreach ($this->goals as $fundId => $goal) {
            $months = $goal['byMonth'] && implode('', array_map('trim', $goal['months'])) !== ''
                ? array_map(fn ($typed) => trim((string) $typed) === '' ? 0.0 : self::number($typed), $goal['months'])
                : null;
            $goals[] = [
                'fund_id' => $fundId, 'amount' => trim($goal['amount']) === '' ? null : self::number($goal['amount']),
                'months' => $months, 'notes' => trim($goal['notes']) ?: null,
            ];
        }

        if ($this->attempt(fn () => DatabaseFunction::call('save_conference_goals', [$this->year, json_encode($goals)]), __('The goals are saved.'))) {
            $this->fromDatabase();
        }
    }

    public function render()
    {
        $this->settle();
        $db = $this->db();
        $figures = ConferenceGoals::figures($db, $this->year, $this->asOf);

        return view('livewire.budgets.goals', [
            'figures' => $figures,
            'funds' => collect($figures['funds'])->keyBy('fund_id'),
            'document' => ConferenceGoals::document($db, $figures),
            'years' => $this->years()->pluck('name', 'id')->all(),
            'monthNames' => array_map(fn ($m) => Labels::day($m['start'], 'M'), $figures['funds'][0]['months'] ?? []),
            'canManage' => $this->allowed('budgets.manage') && ! $figures['closed'],
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
