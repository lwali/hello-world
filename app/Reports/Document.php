<?php

namespace App\Reports;

/**
 * A report ready to be shown or downloaded: its title, the church, the period
 * in words, and its tables. Built by a Report from the database's figures.
 */
final class Document
{
    /** @var list<Table> */
    public array $tables = [];

    /** @var list<string> lines under the title (the member of a statement, the version of a budget) */
    public array $lines = [];

    /** @var list<string> */
    public array $notes = [];

    public function __construct(
        public string $title,
        public string $church,
        public string $period,
        public string $currency = '',
    ) {}

    public function table(string $heading = '', ?string $note = null): Table
    {
        return $this->tables[] = new Table($heading, $note);
    }

    public function line(string $line): static
    {
        $this->lines[] = $line;

        return $this;
    }

    public function note(string $note): static
    {
        $this->notes[] = $note;

        return $this;
    }

    /** The widest table decides whether the PDF lies on its side. */
    public function isWide(): bool
    {
        return max(array_map(fn (Table $t) => count($t->columns), $this->tables) ?: [0]) > 7;
    }
}
