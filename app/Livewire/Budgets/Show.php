<?php

namespace App\Livewire\Budgets;

use App\Database\DatabaseFunction;
use App\Livewire\Concerns\StaffScreen;
use App\Reports\BudgetAgainstActual;
use App\Support\Labels;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One budget. While it is a draft its lines are typed here (save_budget) and
 * someone else approves it (approve_budget). Once approved it is compared
 * with what was really earned and spent (budget_report), and a change is made
 * by entering a new version (copy_budget). All of it is the database's
 * (part 36); the screen offers only what the user's permissions allow.
 */
#[Layout('layouts.app')]
#[Title('Budget')]
class Show extends Component
{
    use StaffScreen;

    public const PERMISSION = 'budgets.manage|budgets.approve|budgets.view';

    #[Locked]
    public string $budgetId;

    public string $name = '';

    public string $notes = '';

    /**
     * A line is one amount for the year, or (byMonth) one amount for each month, which the year's amount then adds up.
     *
     * @var list<array{accountId: string, fundId: string, groupId: string, amount: string, notes: string, byMonth: bool, months: list<string>}>
     */
    public array $lines = [];

    public string $boardVoteDate = '';

    public string $businessVoteDate = '';

    public string $approvalNote = '';

    /** Budget against actual up to this day. */
    #[Url]
    public string $asOf = '';

    public function mount(string $budget): void
    {
        abort_unless($this->db()->table('budgets')->where('id', $budget)->exists(), 404);
        $this->budgetId = $budget;
        $this->fromDatabase();
    }

    private function budget(): object
    {
        return $this->db()->table('v_budgets')->where('id', $this->budgetId)->first() ?? abort(404);
    }

    private function fromDatabase(): void
    {
        $budget = $this->budget();
        $this->name = $budget->name;
        $this->notes = (string) $budget->notes;
        // the lines that were typed month by month (part 37); the others are split equally by the database
        $typed = $this->db()->table('budget_line_periods as p')->join('budget_lines as l', 'l.id', '=', 'p.budget_line_id')
            ->where('l.budget_id', $this->budgetId)->get(['p.budget_line_id', 'p.period_no', 'p.amount'])->groupBy('budget_line_id');
        $this->lines = $this->db()->table('budget_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
            ->join('funds as f', 'f.id', '=', 'l.fund_id')->where('l.budget_id', $this->budgetId)
            ->orderBy('a.account_type')->orderBy('a.code')->orderBy('f.name')
            ->get(['l.id', 'l.account_id', 'l.fund_id', 'l.group_id', 'l.amount', 'l.notes'])
            ->map(function ($l) use ($typed) {
                $months = $typed->get($l->id);

                return [
                    'accountId' => $l->account_id, 'fundId' => $l->fund_id, 'groupId' => (string) $l->group_id,
                    'amount' => number_format((float) $l->amount, 2), 'notes' => (string) $l->notes,
                    'byMonth' => $months !== null,
                    'months' => array_map(
                        fn ($no) => $months === null ? '' : number_format((float) ($months->firstWhere('period_no', $no)->amount ?? 0), 2),
                        range(1, $this->monthCount()),
                    ),
                ];
            })->all();

        if ($budget->status === 'draft' && $this->lines === []) {
            $this->lines = [$this->blankLine()];
        }
    }

    private function blankLine(): array
    {
        return ['accountId' => '', 'fundId' => '', 'groupId' => '', 'amount' => '', 'notes' => '',
            'byMonth' => false, 'months' => array_fill(0, $this->monthCount(), '')];
    }

    /** The months of the budget's fiscal year, by their first day. */
    private function monthStarts(): array
    {
        return $this->db()->table('accounting_periods as p')->join('budgets as b', 'b.fiscal_year_id', '=', 'p.fiscal_year_id')
            ->where('b.id', $this->budgetId)->orderBy('p.period_no')->pluck('p.start_date')->all();
    }

    private function monthCount(): int
    {
        return count($this->monthStarts());
    }

    /** Open or close the months of a line. Opening them starts from the year's amount in equal portions. */
    public function byMonth(int $index): void
    {
        if (! isset($this->lines[$index])) {
            return;
        }
        $line = &$this->lines[$index];
        $line['byMonth'] = ! $line['byMonth'];

        if ($line['byMonth'] && implode('', array_map('trim', $line['months'])) === '' && self::number($line['amount']) > 0) {
            $count = $this->monthCount();
            $portion = round(self::number($line['amount']) / $count, 2);
            $line['months'] = array_map(
                fn ($no) => number_format($no < $count ? $portion : self::number($line['amount']) - $portion * ($count - 1), 2),
                range(1, $count),
            );
        }
    }

    /** A line's months as typed, or null when the line is one amount for the year. */
    private static function months(array $line): ?array
    {
        if (! $line['byMonth'] || implode('', array_map('trim', $line['months'])) === '') {
            return null;
        }

        return array_map(fn ($typed) => trim((string) $typed) === '' ? 0.0 : self::number($typed), $line['months']);
    }

    public function addLine(): void
    {
        $this->lines[] = $this->blankLine();
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines) ?: [$this->blankLine()];
    }

    private static function number(mixed $typed): float
    {
        return (float) str_replace([',', ' '], '', (string) $typed);
    }

    public function save(): void
    {
        // a line left wholly empty is not a line
        $this->lines = array_values(array_filter($this->lines, fn ($l) => trim($l['accountId'].$l['fundId'].$l['amount'].$l['notes'].implode('', $l['months'])) !== ''));
        // month by month: the year's amount is what the months add up to
        foreach ($this->lines as $i => $line) {
            if (($months = self::months($line)) !== null && ! array_filter($line['months'], fn ($m) => trim((string) $m) !== '' && ! preg_match('/^\d[\d, ]*(\.\d{1,2})?$/', trim((string) $m)))) {
                $this->lines[$i]['amount'] = number_format(array_sum($months), 2);
            }
        }

        $this->validate([
            'name' => 'required|string|max:80',
            'notes' => 'nullable|string|max:500',
            'lines.*.accountId' => 'required|uuid',
            'lines.*.fundId' => 'required|uuid',
            'lines.*.groupId' => 'nullable|uuid',
            'lines.*.amount' => ['required', 'regex:/^\d[\d, ]*(\.\d{1,2})?$/'],
            'lines.*.notes' => 'nullable|string|max:200',
            'lines.*.months.*' => ['nullable', 'regex:/^\d[\d, ]*(\.\d{1,2})?$/'],
        ], [
            'lines.*.months.*.regex' => __('Write the amount as a number, such as 125000.'),
            'lines.*.accountId.required' => __('Choose the account.'),
            'lines.*.fundId.required' => __('Choose the fund.'),
            'lines.*.amount.required' => __('Write the amount as a number, such as 125000.'),
            'lines.*.amount.regex' => __('Write the amount as a number, such as 125000.'),
        ], ['name' => 'name', 'notes' => 'note']);

        $lines = array_map(fn ($l) => [
            'account_id' => $l['accountId'], 'fund_id' => $l['fundId'], 'group_id' => $l['groupId'] !== '' ? $l['groupId'] : null,
            'amount' => self::number($l['amount']), 'notes' => trim($l['notes']) ?: null, 'months' => self::months($l),
        ], $this->lines);

        $saved = $this->attempt(
            fn () => DatabaseFunction::call('save_budget', [$this->budgetId, null, trim($this->name), json_encode($lines), trim($this->notes) ?: null]),
            __('The draft is saved.'),
        );
        if ($saved) {
            $this->fromDatabase();
        } elseif ($this->lines === []) {
            $this->lines = [$this->blankLine()];
        }
    }

    public function approve(): void
    {
        $this->validate([
            'boardVoteDate' => 'nullable|date', 'businessVoteDate' => 'nullable|date', 'approvalNote' => 'nullable|string|max:300',
        ], attributes: ['boardVoteDate' => 'date of the board\'s vote', 'businessVoteDate' => 'date of the business meeting', 'approvalNote' => 'note']);

        $done = $this->step('approve_budget', [
            $this->budgetId, $this->boardVoteDate ?: null, $this->businessVoteDate ?: null, trim($this->approvalNote) ?: null,
        ], __('The budget is approved and in force.'));

        if ($done !== null) {
            $this->fromDatabase();
        }
    }

    public function newVersion()
    {
        $id = $this->step('copy_budget', [$this->budgetId]);

        return $id === null ? null : $this->redirectRoute('budgets.show', $id, navigate: false);
    }

    public function delete()
    {
        return $this->step('delete_budget', [$this->budgetId]) === null ? null : $this->redirectRoute('budgets.index', navigate: false);
    }

    public function render()
    {
        $db = $this->db();
        $budget = $this->budget();
        $draft = $budget->status === 'draft';
        $canManage = $this->allowed('budgets.manage');

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->asOf) || strtotime($this->asOf) === false) {
            $this->asOf = min($this->today(), $budget->end_date);
        }
        $this->asOf = max($budget->start_date, min($this->asOf, $budget->end_date));
        $figures = BudgetAgainstActual::figures($db, $this->budgetId, $this->asOf);

        $accounts = $db->table('ledger_accounts')->whereIn('account_type', ['income', 'expense'])->where('is_header', false)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', array_filter(array_column($this->lines, 'accountId'), Str::isUuid(...))))
            ->orderBy('code')->get(['id', 'code', 'name', 'name_local', 'account_type']);

        return view('livewire.budgets.show', [
            'budget' => $budget,
            'draft' => $draft,
            'editing' => $draft && $canManage,
            'canManage' => $canManage,
            'canApprove' => $draft && $this->allowed('budgets.approve') && $budget->created_by !== $this->userId() && $budget->lines > 0,
            'ownDraft' => $draft && $this->allowed('budgets.approve') && $budget->created_by === $this->userId(),
            'hasDraft' => $db->table('budgets')->where('fiscal_year_id', $budget->fiscal_year_id)->whereRaw('lower(name) = lower(?)', [$budget->name])->where('status', 'draft')->exists(),
            'accounts' => [
                __('Income') => $accounts->where('account_type', 'income')->mapWithKeys(fn ($a) => [$a->id => $a->code.' '.Labels::local(__($a->name), $a->name_local)])->all(),
                __('Expenses') => $accounts->where('account_type', 'expense')->mapWithKeys(fn ($a) => [$a->id => $a->code.' '.Labels::local(__($a->name), $a->name_local)])->all(),
            ],
            'funds' => $db->table('funds')->where('fund_class', '<>', 'conference')->where('is_active', true)->orderBy('name')
                ->get(['id', 'name', 'name_local'])->mapWithKeys(fn ($f) => [$f->id => Labels::local($f->name, $f->name_local)])->all(),
            'groups' => $db->table('groups')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'document' => BudgetAgainstActual::document($db, $figures),
            'monthNames' => array_map(fn ($start) => Labels::day($start, 'M'), $this->monthStarts()),
            'figures' => $figures,
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
