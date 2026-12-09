<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * Money steps are the database's. Laravel calls the function and shows the
 * database's own answer.
 */
class DatabaseDecidesTest extends TestCase
{
    use IssuesReceipts;

    public function test_a_teller_is_refused_when_approving_another_tellers_void(): void
    {
        $receipt = $this->issueReceipt('teller1');

        $this->asUser('teller1', fn () => DatabaseFunction::call('request_receipt_void', [$receipt, 'wrong amount']));

        try {
            $this->asUser('teller2', fn () => DatabaseFunction::call('approve_receipt_void', [$receipt]));
            $this->fail('A teller approved another teller\'s void.');
        } catch (DatabaseRefusal $e) {
            $this->assertNotSame('', $e->getMessage());
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
        }

        $this->assertSame('void_requested', $this->owner()->table('receipts')->where('id', $receipt)->value('status'));

        // the one who asked cannot approve their own request either
        try {
            $this->asUser('teller1', fn () => DatabaseFunction::call('approve_receipt_void', [$receipt]));
            $this->fail('A teller approved their own void.');
        } catch (DatabaseRefusal) {
        }

        // a second person with the approve permission can
        $this->asUser('treasurer', fn () => DatabaseFunction::call('approve_receipt_void', [$receipt]));
        $this->assertSame('voided', $this->owner()->table('receipts')->where('id', $receipt)->value('status'));
    }

    public function test_after_a_refusal_the_request_can_carry_on(): void
    {
        $this->asUser('teller1', function () {
            try {
                DatabaseFunction::call('approve_receipt_void', ['00000000-0000-4000-8000-00000000dead']);
                $this->fail('Expected a refusal.');
            } catch (DatabaseRefusal) {
            }

            // the surrounding transaction is still usable, with its church
            $this->assertSame(2, DB::connection('staff')->table('people')->count());
        });
    }

    public function test_a_receipt_cannot_be_changed_by_writing_to_the_table(): void
    {
        $receipt = $this->issueReceipt('teller1');

        try {
            $this->asUser('teller1', fn () => DB::connection('staff')->table('receipts')->where('id', $receipt)->update(['total_amount' => 1]));
        } catch (\Throwable) {
        }

        $this->assertEquals(3000, $this->owner()->table('receipts')->where('id', $receipt)->value('total_amount'));
    }
}
