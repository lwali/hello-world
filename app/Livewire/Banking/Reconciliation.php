<?php

namespace App\Livewire\Banking;

use App\Auth\Permissions;
use App\Banking\Statements\MappedStatement;
use App\Banking\Statements\ParsedStatement;
use App\Banking\Statements\StatementReader;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Reconciliation: load the statement a bank or M-Pesa gave for an account and
 * match its lines to what is recorded (receipts paid straight into the
 * account, deposits and other transfers, vouchers paid from it), record the
 * charges the bank took, and see whether the bank agrees with the books.
 *
 * The screen reads the file (App\Banking\Statements knows the layouts; for
 * any other bank the user says once which column is which, and the church
 * keeps that for the account: part 35). The rest is the database's (part 34): which lines are new, whether the
 * statement adds up, what matches, and every step taken on a line.
 */
#[Layout('layouts.app')]
#[Title('Reconciliation')]
class Reconciliation extends Component
{
    use StaffScreen, WithFileUploads, WithPagination;

    public const PERMISSION = 'bank.reconcile';

    #[Url]
    public string $account = '';

    /** Which lines are listed: unmatched, matched, set_aside or all. */
    #[Url]
    public string $show = 'unmatched';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url(as: 'q')]
    public string $query = '';

    public $file = null;

    /**
     * For a file in a layout Ghala does not know: which heading of the file is
     * which column (MappedStatement::COLUMNS => the heading), and the row the
     * headings are on, counted from 1.
     *
     * @var array<string, string>
     */
    public array $columns = [];

    public string $headingRow = '';

    /** The fund that bears a charge; empty for the local church budget. */
    public string $chargeFund = '';

    /** The line whose small form is open: "aside:<id>" or "undo:<id>". */
    public ?string $open = null;

    public string $reason = '';

    public string $asideBefore = '';

    public string $asideReason = '';

    /** The statement as read from the file, for this request only. */
    private ?ParsedStatement $read = null;

    /** The cells of the file, for this request only. */
    private ?array $rows = null;

    public function mount(): void
    {
        $this->settle();
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['account', 'show', 'from', 'to', 'query'], true)) {
            $this->settle();
            $this->resetPage();
        }
        if ($name === 'account') {
            $this->reset('columns', 'headingRow');       // each account has its own columns
        }
        if ($name === 'headingRow') {
            $this->columns = [];                         // other headings: guess again
        }
        if ($name === 'account' || $name === 'headingRow' || str_starts_with($name, 'columns.')) {
            $this->read = null;
            $this->resetErrorBag('file');
            $this->statement();
        }
    }

    public function updatedFile(): void
    {
        $this->resetErrorBag('file');
        $this->notice = null;
        $this->reset('columns', 'headingRow');

        if ($this->file === null) {
            return;
        }

        $this->validate(['file' => 'file|max:10240|extensions:xlsx,xls,csv'], [
            'file.extensions' => __('Choose the statement as an Excel file (.xlsx or .xls) or a CSV file.'),
            'file.max' => __('The file is larger than 10 MB.'),
        ]);

        $this->statement();
    }

    public function removeFile(): void
    {
        $this->file = null;
        $this->reset('columns', 'headingRow');
        $this->resetErrorBag('file');
    }

    /** The cells of the chosen file. */
    private function rows(): array
    {
        return $this->rows ??= StatementReader::rows($this->file->getRealPath());
    }

    /** The columns kept for the account from an earlier statement (part 35). */
    private function keptColumns(): array
    {
        $kept = $this->account === '' ? null : $this->db()->table('statement_layouts')->where('money_account_id', $this->account)->value('columns');

        return $kept === null ? [] : (array) json_decode($kept, true);
    }

    /**
     * A file in a layout Ghala does not know: start from the columns kept for
     * the account if this file has them, or else from a guess by the headings.
     */
    private function startColumns(): void
    {
        $rows = $this->rows();
        $kept = $this->keptColumns();

        if ($this->headingRow === '' && $kept !== [] && (new MappedStatement($kept))->recognises($rows)) {
            $this->columns = $kept;

            return;
        }

        if ($this->headingRow === '') {
            $guess = MappedStatement::guessHeadingRow($rows);
            $this->headingRow = $guess === null ? '1' : (string) ($guess + 1);
        }

        $this->columns = MappedStatement::suggest($this->headings());
    }

    /** @return list<string> the headings the user chooses from */
    private function headings(): array
    {
        if ($this->file === null) {
            return [];
        }

        $rows = $this->rows();

        if ($this->headingRow === '') {
            // the columns kept for the account: the row that has them
            foreach (array_slice($rows, 0, 60, true) as $number => $row) {
                $headings = MappedStatement::headingsOf($rows, $number);
                if (array_diff(array_filter($this->columns), $headings) === [] && array_filter($this->columns) !== []) {
                    return $headings;
                }
            }

            return [];
        }

        return MappedStatement::headingsOf($rows, max(1, (int) $this->headingRow) - 1);
    }

    public function forgetColumns(): void
    {
        if ($this->step('forget_statement_layout', [$this->account], __('The columns kept for this account are forgotten. The next statement asks again.')) !== null) {
            $this->reset('columns', 'headingRow');
        }
    }

    /** The bank and mobile money accounts of the church. */
    private function accounts(): array
    {
        return $this->db()->table('money_accounts')->whereIn('kind', ['bank', 'mobile_money'])
            ->orderByDesc('is_active')->orderBy('kind')->orderBy('name')->pluck('name', 'id')->all();
    }

    private function settle(): void
    {
        $accounts = $this->accounts();
        $date = fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;

        if (! Str::isUuid($this->account) || ! isset($accounts[$this->account])) {
            $this->account = (string) (array_key_first($accounts) ?? '');
        }
        if (! in_array($this->show, ['unmatched', 'matched', 'set_aside', 'all'], true)) {
            $this->show = 'unmatched';
        }
        if (! $date($this->from)) {
            $this->from = '';
        }
        if (! $date($this->to)) {
            $this->to = '';
        }
    }

    /** The chosen file as a statement; null when no file is chosen. A file that cannot be loaded says why. */
    private function statement(): ?ParsedStatement
    {
        if ($this->file === null) {
            return null;
        }
        if ($this->read !== null) {
            return $this->read;
        }

        try {
            $this->read = StatementReader::fromRows($this->rows());

            if ($this->read->needsColumns) {
                if ($this->columns === []) {
                    $this->startColumns();
                }
                $this->read = StatementReader::fromRows($this->rows(), array_filter($this->columns));
            }
        } catch (\Throwable $e) {
            report($e);
            $this->read = ParsedStatement::unreadable(__('The file could not be read. Load the statement as the bank or M-Pesa gave it, in Excel.'));
        }

        if ($this->read->problem !== null) {
            $this->addError('file', $this->read->problem);
        }

        return $this->read;
    }

    public function load(): void
    {
        $statement = $this->statement();

        if ($statement === null) {
            $this->addError('file', __('Choose the statement file first.'));

            return;
        }
        if ($statement->problem !== null || $this->account === '') {
            return;
        }

        $result = $this->step('load_statement', [
            'p_money_account_id' => $this->account,
            'p_lines' => json_encode($statement->lines),
            'p_format' => $statement->format,
            'p_file_name' => $this->file->getClientOriginalName(),
            'p_account_number' => $statement->accountNumber,
            'p_period_from' => $statement->periodFrom,
            'p_period_to' => $statement->periodTo,
            'p_opening_balance' => $statement->openingBalance,
            'p_closing_balance' => $statement->closingBalance,
        ]);

        if ($result === null) {
            return;
        }

        if ($statement->needsColumns) {
            // the church keeps the columns for this account's next statement
            $this->step('save_statement_layout', [$this->account, json_encode(array_filter($this->columns))]);
        }

        $result = json_decode($result);
        $this->notice = $result->new_lines === 0
            ? __('Every line of this statement was loaded before. Nothing was added.')
            : __('New lines loaded: :new. Matched at once: :matched.', ['new' => number_format($result->new_lines), 'matched' => number_format($result->matched)])
                .($result->already_loaded > 0 ? ' '.__('Loaded before and left as they are: :count.', ['count' => number_format($result->already_loaded)]) : '');

        $this->reset('file', 'from', 'to', 'query', 'columns', 'headingRow');
        $this->show = 'unmatched';
        $this->resetPage();
    }

    /** Try again to match what is not matched: after receipts or transfers were recorded. */
    public function matchAgain(): void
    {
        $count = $this->step('match_statement_references', [$this->account]);

        if ($count !== null) {
            $this->notice = (int) $count === 0
                ? __('No more lines could be matched.')
                : trans_choice(':count more line was matched.|:count more lines were matched.', (int) $count, ['count' => number_format((int) $count)]);
        }
    }

    public function match(string $line, string $entry): void
    {
        $this->step('match_statement_line', [$line, $entry], __('The line is matched.'));
    }

    public function charge(string $line): void
    {
        $this->step('record_bank_charge', [
            'p_statement_line_id' => $line,
            'p_fund_id' => Str::isUuid($this->chargeFund) ? $this->chargeFund : null,
        ], __('The charge is recorded in the ledger and the line is matched.'));
    }

    public function form(string $what, string $line): void
    {
        $key = $what.':'.$line;
        $this->open = $this->open === $key ? null : $key;
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function setAside(string $line): void
    {
        if ($this->step('set_statement_line_aside', [$line, $this->reason], __('The line is set aside.')) !== null) {
            $this->open = null;
            $this->reason = '';
        }
    }

    public function restore(string $line): void
    {
        $this->step('restore_statement_line', [$line], __('The line is back among the lines to match.'));
    }

    public function undo(string $line): void
    {
        if ($this->step('unmatch_statement_line', [$line, $this->reason], __('The match is undone.')) !== null) {
            $this->open = null;
            $this->reason = '';
        }
    }

    public function setAsideBefore(): void
    {
        $this->validate(['asideBefore' => 'required|date', 'asideReason' => 'required|string|max:300'], [], ['asideBefore' => 'date', 'asideReason' => 'reason']);

        $count = $this->step('set_statement_lines_aside', [$this->account, $this->asideBefore, $this->asideReason]);

        if ($count !== null) {
            $this->notice = (int) $count === 0
                ? __('There was no unmatched line before that date.')
                : trans_choice(':count line was set aside.|:count lines were set aside.', (int) $count, ['count' => number_format((int) $count)]);
            $this->reset('asideBefore', 'asideReason');
        }
    }

    public function removeLoad(string $import): void
    {
        $count = $this->step('remove_statement_load', [$import]);

        if ($count !== null) {
            $this->notice = trans_choice('The statement was removed, with its :count line.|The statement was removed, with its :count lines.', (int) $count, ['count' => number_format((int) $count)]);
        }
    }

    public function render()
    {
        $db = $this->db();
        $accounts = $this->accounts();
        $has = $this->account !== '' && isset($accounts[$this->account]);
        $statement = $this->statement();

        $lines = null;
        $candidates = [];
        $summary = null;

        if ($has) {
            $q = trim($this->query);
            $lines = $db->table('v_statement_lines')->where('money_account_id', $this->account)
                ->when($this->show !== 'all', fn ($query) => $query->where('status', $this->show))
                ->when($this->from !== '', fn ($query) => $query->where('statement_date', '>=', $this->from))
                ->when($this->to !== '', fn ($query) => $query->where('statement_date', '<=', $this->to))
                ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                    ->where('description', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                    ->orWhere('reference', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                    ->orWhereRaw('amount::text like ?', [str_replace(',', '', $q).'%'])
                    ->orWhereRaw('(-amount)::text like ?', [str_replace(',', '', $q).'%'])))
                ->orderBy('statement_date')->orderBy('loaded_at')->orderBy('line_no')->orderBy('id')
                ->paginate(50);

            $unmatched = collect($lines->items())->where('status', 'unmatched')->pluck('id')->all();

            if ($unmatched !== []) {
                $candidates = collect($db->select(
                    'select l.id as line_id, c.* from statement_lines l cross join lateral statement_line_candidates(l.id) c where l.id = any(?::uuid[])',
                    ['{'.implode(',', $unmatched).'}']
                ))->groupBy('line_id')->all();
            }

            $summary = json_decode((string) $db->scalar('select statement_reconciliation(?)', [$this->account]));
        }

        return view('livewire.banking.reconciliation', [
            'accounts' => $accounts,
            'detail' => $has ? $db->table('money_accounts')->where('id', $this->account)->first(['name', 'kind', 'institution_name', 'account_number']) : null,
            'statement' => $statement,
            'headings' => $statement?->needsColumns ? array_combine($this->headings(), $this->headings()) : [],
            'keptColumns' => $has ? $this->keptColumns() !== [] : false,
            'lines' => $lines,
            'candidates' => $candidates,
            'summary' => $summary,
            'notOnStatement' => $has && $summary
                ? collect($db->select('select * from ledger_not_on_statement(?, ?, ?) limit 200', [$this->account, $summary->first_date, $summary->as_of]))
                : collect(),
            'loads' => $has ? $db->table('v_statement_imports')->where('money_account_id', $this->account)->orderByDesc('loaded_at')->limit(24)->get() : collect(),
            'funds' => $db->table('funds')->where('is_active', true)->where('fund_class', '<>', 'conference')->orderBy('code')->get(['id', 'name', 'name_local'])
                ->mapWithKeys(fn ($fund) => [$fund->id => Labels::local($fund->name, $fund->name_local)])->all(),
            'canPost' => app(Permissions::class)->has('ledger.post'),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
        ]);
    }
}
