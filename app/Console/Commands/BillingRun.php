<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The daily billing run: asks the database to issue the renewal invoice of
 * each subscription that ends soon (billing_issue_renewals, part 40). The
 * database decides which and never issues one twice, so running it again the
 * same day does nothing.
 */
class BillingRun extends Command
{
    protected $signature = 'billing:run';

    protected $description = 'Issue the renewal invoices of subscriptions that end soon';

    public function handle(): int
    {
        $issued = (int) DB::connection(config('database.owner_connection'))->scalar('select billing_issue_renewals()');
        $this->info($issued === 0 ? 'No subscription needed a renewal invoice.' : "{$issued} renewal invoice(s) were issued.");

        return self::SUCCESS;
    }
}
