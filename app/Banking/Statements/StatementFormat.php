<?php

namespace App\Banking\Statements;

/**
 * One bank's or mobile money operator's statement layout.
 *
 * To add a layout: write a class like NbcStatement or MpesaStatement that
 * finds its heading row and reads its columns, and name it in
 * StatementReader::FORMATS. Nothing else changes: the database takes the same
 * lines from every layout (load_statement, part 34).
 */
interface StatementFormat
{
    /** A short fixed name, kept with each load: 'nbc', 'mpesa'. */
    public function key(): string;

    /** The name the user sees (written in English; shown through __()). */
    public function name(): string;

    /**
     * Is this file in this layout?
     *
     * @param  list<list<mixed>>  $rows  the cells of the sheet, row by row
     */
    public function recognises(array $rows): bool;

    /** @param  list<list<mixed>>  $rows */
    public function read(array $rows): ParsedStatement;
}
