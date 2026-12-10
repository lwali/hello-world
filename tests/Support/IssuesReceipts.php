<?php

namespace Tests\Support;

use App\Database\DatabaseFunction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Issues a real receipt through the database's own steps, as a teller would. */
trait IssuesReceipts
{
    /** @return string the receipt id */
    protected function issueReceipt(string $teller = 'teller1', string $personId = '00000000-0000-4000-8000-000000000e02', float $amount = 3000, string $category = 'TITHE'): string
    {
        $tellerId = $this->userId($teller);

        // The Administrator gives the teller a drawer of their own.
        $drawer = $this->asUser('admin', function () use ($tellerId, $teller) {
            $db = DB::connection('staff');
            $existing = $db->table('money_accounts')->where('custodian_user_id', $tellerId)->where('kind', 'cash_drawer')->value('id');
            if ($existing) {
                return $existing;
            }
            $id = (string) Str::uuid();
            $db->insert(
                "insert into money_accounts (id, church_id, name, kind, ledger_account_id, custodian_user_id)
                 select ?, current_church_id(), ?, 'cash_drawer', id, ? from ledger_accounts where system_tag = 'cash'",
                [$id, "Drawer of {$teller}", $tellerId]
            );

            return $id;
        });

        return $this->asUser($teller, function () use ($drawer, $personId, $amount, $category) {
            $db = DB::connection('staff');
            $batch = (string) Str::uuid();
            $receipt = (string) Str::uuid();

            $db->insert(
                "insert into collection_batches (id, church_id, batch_date, label, money_account_id)
                 values (?, current_church_id(), church_today(), 'Test batch', ?)",
                [$batch, $drawer]
            );
            $db->insert(
                "insert into receipts (id, church_id, receipt_date, batch_id, money_account_id, payer_type, person_id, total_amount)
                 values (?, current_church_id(), church_today(), ?, ?, 'person', ?, ?)",
                [$receipt, $batch, $drawer, $personId, $amount]
            );
            $db->insert(
                'insert into receipt_lines (church_id, receipt_id, line_no, category_id, amount)
                 select current_church_id(), ?, 1, id, ? from giving_categories where code = ?',
                [$receipt, $amount, $category]
            );

            DatabaseFunction::call('post_receipt', [$receipt]);

            return $receipt;
        });
    }
}
