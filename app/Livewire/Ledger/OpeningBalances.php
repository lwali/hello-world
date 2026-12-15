<?php

namespace App\Livewire\Ledger;

use App\Database\DatabaseFunction;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's opening balances: how much of each fund is in each money
 * account on the day it starts on the system, typed from the church's own
 * books. Nothing is in the ledger while the figures are a draft
 * (save_opening_balances). The Treasurer checks the totals against the books
 * and signs them off (sign_off_opening_balances), which posts them; a mistake
 * found later is put right by reopening them with a reason
 * (reopen_opening_balances). All three are database steps (part 31).
 */
#[Layout('layouts.app')]
#[Title('Opening balances')]
class OpeningBalances extends Component
{
    use StaffScreen;

    public const PERMISSION = 'opening_balances.enter|opening_balances.sign_off';

    public string $asOf = '';

    public string $notes = '';

    /** @var array<string, array<string, string>> fund id => money account id => the amount as typed */
    public array $amounts = [];

    public string $reopenReason = '';

    public function mount(): void
    {
        $this->fromDatabase();
    }

    /** The figures as the database holds them. */
    private function fromDatabase(): void
    {
        $statement = $this->statement();
        $this->asOf = $statement->as_of_date ?? $this->today();
        $this->notes = (string) ($statement->notes ?? '');
        $this->amounts = [];

        if ($statement) {
            foreach ($this->db()->table('opening_balance_lines')->where('opening_balance_id', $statement->id)->get() as $line) {
                $this->amounts[$line->fund_id][$line->money_account_id] = number_format((float) $line->amount, 2);
            }
        }
    }

    private function statement(): ?object
    {
        return $this->db()->table('v_opening_balances')->first();
    }

    private function funds()
    {
        return $this->db()->table('funds')->where('is_active', true)
            ->orderByRaw("case fund_class when 'conference' then 1 when 'local_unrestricted' then 2 else 3 end, name")
            ->get(['id', 'code', 'name', 'name_local', 'fund_class']);
    }

    private function accounts()
    {
        return $this->db()->table('money_accounts')->where('is_active', true)
            ->orderByRaw("array_position(array['cash_drawer','safe','petty_cash','bank','mobile_money'], kind::text), name")
            ->get(['id', 'name', 'kind']);
    }

    private static function number(mixed $typed): float
    {
        return (float) str_replace([',', ' '], '', (string) $typed);
    }

    /** The typed figures as the database step takes them; null when a field is not a number. */
    private function typed(): ?array
    {
        $this->validate([
            'asOf' => 'required|date',
            'notes' => 'nullable|string|max:300',
            'amounts.*.*' => ['nullable', 'regex:/^-?\d[\d, ]*(\.\d{1,2})?$/'],
        ], [
            'amounts.*.*.regex' => __('Write the amount as a number, such as 125000.'),
        ], ['asOf' => 'date', 'notes' => 'note']);

        $lines = [];
        foreach ($this->amounts as $fundId => $row) {
            foreach ((array) $row as $accountId => $typed) {
                if (trim((string) $typed) !== '' && self::number($typed) != 0.0) {
                    $lines[] = ['fund_id' => $fundId, 'money_account_id' => $accountId, 'amount' => self::number($typed)];
                }
            }
        }

        return $lines;
    }

    private function saveStep(array $lines): void
    {
        DatabaseFunction::call('save_opening_balances', [$this->asOf, json_encode($lines), trim($this->notes) ?: null]);
    }

    public function save(): void
    {
        $lines = $this->typed();

        if ($this->attempt(fn () => $this->saveStep($lines), __('The figures are saved as a draft. Nothing is in the ledger until the Treasurer signs them off.'))) {
            $this->fromDatabase();
        }
    }

    /** What is on the screen is saved first, so the Treasurer signs off exactly what they see. */
    public function signOff(): void
    {
        $lines = $this->typed();
        $number = null;

        $done = $this->attempt(function () use ($lines, &$number) {
            $this->saveStep($lines);
            $number = DatabaseFunction::value('sign_off_opening_balances');
        });

        if ($done) {
            $this->notice = __('The opening balances are signed off and in the ledger as entry :number.', ['number' => $number]);
            $this->fromDatabase();
        }
    }

    /**
     * The church starts with nothing: signed off with no entry (part 50). What is typed on the
     * screen is saved first, so the database refuses it while there is a figure.
     */
    public function signOffNil(): void
    {
        $lines = $this->typed();

        $done = $this->attempt(function () use ($lines) {
            $this->saveStep($lines);
            DatabaseFunction::call('sign_off_nil_opening_balances', [$this->asOf, trim($this->notes) ?: null]);
        }, __('Signed off: the church starts with no balances. Nothing was posted to the ledger.'));

        if ($done) {
            $this->fromDatabase();
        }
    }

    public function reopen(): void
    {
        $this->validate(['reopenReason' => 'required|string|max:300'], attributes: ['reopenReason' => 'reason']);

        if ($this->step('reopen_opening_balances', [$this->reopenReason], $this->statement()?->nil_balances
            ? __('The opening balances are open again. Type the figures, or sign off again.')
            : __('The opening balances are open again. The entry is taken back until they are signed off again.')) !== null) {
            $this->reset('reopenReason');
            $this->fromDatabase();
        }
    }

    public function render()
    {
        $funds = $this->funds();
        $accounts = $this->accounts();
        $statement = $this->statement();

        // a fund or account that is no longer active but has a figure is still shown
        $byFund = [];
        $byAccount = [];
        foreach ($this->amounts as $fundId => $row) {
            foreach ((array) $row as $accountId => $typed) {
                $amount = self::number($typed);
                $byFund[$fundId] = ($byFund[$fundId] ?? 0) + $amount;
                $byAccount[$accountId] = ($byAccount[$accountId] ?? 0) + $amount;
            }
        }

        return view('livewire.ledger.opening-balances', [
            'statement' => $statement,
            'signedOff' => $statement?->status === 'signed_off',
            'nil' => (bool) $statement?->nil_balances,
            'hasFigures' => array_filter(array_merge([], ...array_map(fn ($row) => array_values((array) $row), array_values($this->amounts))), fn ($typed) => self::number($typed) != 0.0) !== [],
            'funds' => $funds,
            'accounts' => $accounts,
            'byFund' => $byFund,
            'byAccount' => $byAccount,
            'total' => array_sum($byFund),
            'church' => array_sum(array_intersect_key($byFund, $funds->where('fund_class', '<>', 'conference')->keyBy('id')->all())),
            'conference' => array_sum(array_intersect_key($byFund, $funds->where('fund_class', 'conference')->keyBy('id')->all())),
            'canEnter' => $this->allowed('opening_balances.enter|opening_balances.sign_off'),
            'canSignOff' => $this->allowed('opening_balances.sign_off'),
            'currency' => $this->currency(),
            'tz' => $this->timezone(),
            'kinds' => Labels::all('MONEY_ACCOUNT_KIND'),
        ]);
    }
}
