<?php

namespace Tests\Feature;

use App\Livewire\Collections\QuickDesk;
use Database\Seeders\DatabaseSeeder as Demo;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The quick receipt screen: the teller's four everyday cases, each from the
 * boxes alone. The receipts are issued by the same database step as on the
 * Issue a receipt screen; these tests look at what the database recorded.
 *
 * (Posted money cannot be deleted, so the receipts stay behind; the file's
 * name keeps it after the Phase 1 tests.)
 */
class QuickReceiptTest extends TestCase
{
    private const GRACE = '00000000-0000-4000-8000-000000000e01';

    /** What the receipt's lines say, by the giving's code. */
    private function lines(string $receiptId): array
    {
        return $this->owner()->table('receipt_lines as l')->join('giving_categories as c', 'c.id', '=', 'l.category_id')
            ->where('l.receipt_id', $receiptId)->orderBy('l.line_no')->pluck('l.amount', 'c.code')->all();
    }

    /** Pick the giver, fill the boxes, issue. Returns the receipt's lines. */
    private function quick(array $boxes): array
    {
        $id = $this->onScreen('teller1', function () use ($boxes) {
            $desk = Livewire::test(QuickDesk::class)->call('pick', self::GRACE)->assertDispatched('giver-picked');

            foreach ($boxes as $box => $amount) {
                $desk->set($box, $amount);
            }

            $desk->call('issue')->assertHasNoErrors()->assertDispatched('receipt-issued')
                ->assertSet('tithe', '')->assertSet('offering', '')->assertSet('budget', '')->assertSet('systematic', '')->assertSet('pickedId', null);

            return $desk->get('last')['id'];
        });

        $receipt = $this->owner()->table('receipts')->where('id', $id)->first();
        $this->assertSame('issued', $receipt->status);
        $this->assertNotNull($receipt->receipt_number);
        $this->assertSame('posted', $this->owner()->table('journal_entries')->where('id', $receipt->journal_entry_id)->value('status'));

        return $this->lines($id);
    }

    public function test_the_screen_opens_beside_the_issue_a_receipt_screen(): void
    {
        $this->signedIn('teller1')->get('/receipts/quick')->assertOk()
            ->assertSee('Quick receipt')->assertSee('Systematic: one amount, half and half')->assertSee('Cash drawer 1');
        $this->get('/receipts/new')->assertOk()->assertSee('Issue the receipt');      // the first screen is as it was
        $this->get('/')->assertSee('Quick receipt');                                  // its own link in the menu
        $this->signedIn('clerk')->get('/receipts/quick')->assertForbidden();
    }

    public function test_the_four_everyday_cases(): void
    {
        // 1. tithe only
        $this->assertSame(['TITHE' => '4000.00'], $this->quick(['tithe' => '4,000']));
        // 2. systematic giving: one amount, half tithe and half offerings
        $this->assertSame(['TITHE' => '5000.50', 'COMBINED' => '5000.50'], $this->quick(['systematic' => '10,001']));
        // 3. tithe and offerings, not half and half
        $this->assertSame(['TITHE' => '7000.00', 'COMBINED' => '1500.50'], $this->quick(['tithe' => '7000', 'offering' => '1500.50']));
        // 4. offerings only
        $this->assertSame(['COMBINED' => '2500.00'], $this->quick(['offering' => '2500']));
        // the church budget box stands on its own, beside the others or alone
        $this->assertSame(['TITHE' => '3000.00', 'COMBINED' => '3000.00', 'BUDGET' => '1250.00'], $this->quick(['systematic' => '6000', 'budget' => '1,250']));
        $this->assertSame(['BUDGET' => '800.00'], $this->quick(['budget' => '800']));

        // the teller sees the receipts just issued under the boxes, the newest first, five at most
        $this->signedIn('teller1')->get('/receipts/quick')->assertOk()->assertSee('Your last receipts')
            ->assertSeeInOrder(['800.00', '1,250.00', '7,250.00', '2,500.00', '8,500.50']);
        $this->onScreen('teller1', fn () => $this->assertCount(5, Livewire::test(QuickDesk::class)->viewData('recent')));
    }

    public function test_other_giving_goes_on_the_same_receipt_and_nothing_is_issued_without_an_amount(): void
    {
        $building = $this->owner()->table('giving_categories')->where('church_id', Demo::CHURCH_A)->where('code', 'BUILDING')->value('id');
        $drafts = fn () => $this->owner()->table('receipts')->where('status', 'draft')->count();

        $id = $this->onScreen('teller1', function () use ($building) {
            // Enter in the search box takes the first person found
            $desk = Livewire::test(QuickDesk::class)->set('find', 'Grace Mushi')->call('pickFirst')->assertSet('pickedId', self::GRACE)
                ->set('tithe', '1000')->call('addExtra')->set('extras.0.category', $building)->set('extras.0.amount', '600')
                ->call('issue')->assertHasNoErrors()->assertSet('extras', []);

            return $desk->get('last')['id'];
        });
        $this->assertSame(['TITHE' => '1000.00', 'BUILDING' => '600.00'], $this->lines($id));

        $this->onScreen('teller1', function () {
            Livewire::test(QuickDesk::class)->call('pick', self::GRACE)->call('issue')->assertHasErrors('tithe');
            Livewire::test(QuickDesk::class)->set('tithe', '1000')->call('issue')->assertHasErrors('pickedId');
            Livewire::test(QuickDesk::class)->call('pick', self::GRACE)->set('offering', 'abc')->call('issue')->assertHasErrors('offering');
            // a gift with no name holds no tithe; an offering needs no name
            Livewire::test(QuickDesk::class)->set('tithe', '900')->set('payerType', 'anonymous')->assertSet('tithe', '')
                ->set('offering', '900')->call('issue')->assertHasNoErrors()->assertSee('was issued to');
        });
        $this->assertSame(0, $drafts());
    }
}
