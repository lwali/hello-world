<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates the next fiscal year for every church whose last year is about to
 * end, by asking the database (create_due_fiscal_years, part 21). The
 * database also creates the year on the first posting dated in it, so a
 * receipt on 1 January works even if this never ran; running it daily means
 * the year is there to be seen beforehand.
 */
class FiscalYearsEnsure extends Command
{
    protected $signature = 'fiscal-years:ensure';

    protected $description = 'Create the next fiscal year for each church whose last year is about to end';

    public function handle(): int
    {
        $created = (int) DB::connection(config('database.owner_connection'))->scalar('select create_due_fiscal_years()');
        $this->info($created === 0 ? 'No church needed a new fiscal year.' : "A new fiscal year was created for {$created} church(es).");

        return self::SUCCESS;
    }
}
