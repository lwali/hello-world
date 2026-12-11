<?php

namespace App\Banking\Statements;

/**
 * A statement as read from a file, in the one shape the database's
 * load_statement step takes, whichever bank or mobile money operator it
 * came from.
 */
class ParsedStatement
{
    /** Why the file cannot be loaded, in the user's language; null when it can. */
    public ?string $problem = null;

    /** True when Ghala does not know the file's layout by itself: the user says which column is which. */
    public bool $needsColumns = false;

    /** The account, till or paybill number the statement names, when it names one. */
    public ?string $accountNumber = null;

    public ?string $periodFrom = null;

    public ?string $periodTo = null;

    public ?float $openingBalance = null;

    public ?float $closingBalance = null;

    /**
     * In the statement's own order, oldest first.
     *
     * @var list<array{date: string, value_date: ?string, description: ?string, reference: ?string, amount: float, balance: ?float}>
     */
    public array $lines = [];

    public function __construct(public string $format, public string $formatName) {}

    public static function unreadable(string $problem): self
    {
        $statement = new self('', '');
        $statement->problem = $problem;

        return $statement;
    }

    public function moneyIn(): float
    {
        return round(array_sum(array_map(fn ($line) => max($line['amount'], 0), $this->lines)), 2);
    }

    public function moneyOut(): float
    {
        return round(array_sum(array_map(fn ($line) => max(-$line['amount'], 0), $this->lines)), 2);
    }

    /**
     * Do the balances follow each other from the first line to the last?
     * Returns the number (counted from 1) of the first line that does not, or null.
     */
    public function firstBreak(): ?int
    {
        $before = null;

        foreach ($this->lines as $index => $line) {
            if ($line['balance'] === null) {
                return null;       // a statement without balances cannot be checked this way
            }
            if ($before !== null && abs($before + $line['amount'] - $line['balance']) > 0.005) {
                return $index + 1;
            }
            $before = $line['balance'];
        }

        return null;
    }

    /** Fill the period and the balances from the lines, where the file did not state them. */
    public function settle(): void
    {
        if ($this->lines === []) {
            return;
        }

        $dates = array_column($this->lines, 'date');
        $this->periodFrom ??= min($dates);
        $this->periodTo ??= max($dates);

        $first = $this->lines[0];
        $last = $this->lines[count($this->lines) - 1];

        if ($first['balance'] !== null && $last['balance'] !== null && $this->firstBreak() === null) {
            $this->openingBalance ??= round($first['balance'] - $first['amount'], 2);
            $this->closingBalance ??= $last['balance'];
        }
    }
}
