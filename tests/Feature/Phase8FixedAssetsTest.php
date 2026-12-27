<?php

namespace Tests\Feature;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Assets;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Phase 8: the fixed asset register (part 44). The Treasurer keeps it, those
 * with 'assets.view' read it, and it stays beside the books: nothing posts.
 */
class Phase8FixedAssetsTest extends TestCase
{
    private function asset(string $name): ?object
    {
        return $this->owner()->table('fixed_assets')->where('church_id', Demo::CHURCH_A)->where('name', $name)->first();
    }

    private function category(string $name): string
    {
        return (string) $this->owner()->table('asset_categories')->where('church_id', Demo::CHURCH_A)->where('name', $name)->value('id');
    }

    /** An asset put straight into the register, for tests about what happens to it later. */
    private function enter(string $name, array $values = []): string
    {
        $id = (string) Str::uuid();
        $this->asUser('treasurer', fn () => DB::connection('staff')->table('fixed_assets')->insert($values + [
            'id' => $id, 'church_id' => Demo::CHURCH_A, 'name' => $name,
        ]));

        return $id;
    }

    public function test_who_reads_the_register_and_who_keeps_it(): void
    {
        $id = $this->enter('Pulpit '.Str::random(5));

        // the Treasurer keeps it; the Pastor and the Administrator read it; the Assistant Treasurer does not (part 59)
        $this->signedIn('treasurer')->get('/assets')->assertOk()->assertSee('Fixed assets')->assertSee('Add an asset');
        $this->signedIn('assistant')->get('/assets')->assertForbidden();
        $this->signedIn('assistant')->get("/assets/{$id}")->assertForbidden();
        foreach (['pastor', 'admin'] as $user) {
            $this->signedIn($user)->get('/assets')->assertOk()->assertSee('Fixed assets')->assertDontSee('Add an asset');
            $this->signedIn($user)->get('/assets/new')->assertForbidden();
            $this->signedIn($user)->get("/assets/{$id}")->assertOk()->assertDontSee('Record a check');
            $this->signedIn($user)->get("/assets/{$id}/change")->assertForbidden();
            $this->signedIn($user)->get('/')->assertSee('Fixed assets');
        }

        // a teller and the Clerk hold neither permission: no screen, no file, and no row from the database
        foreach (['teller1', 'clerk'] as $user) {
            $this->signedIn($user)->get('/')->assertDontSee('Fixed assets');
            $this->signedIn($user)->get('/assets')->assertForbidden();
            $this->signedIn($user)->get("/assets/{$id}")->assertForbidden();
            $this->signedIn($user)->get('/assets/download/xlsx')->assertForbidden();
            $this->assertSame(0, (int) $this->asUser($user, fn () => DB::connection('staff')->table('fixed_assets')->count()), $user);
            try {
                $this->asUser($user, fn () => DatabaseFunction::call('asset_register'));
                $this->fail("{$user} read the asset register");
            } catch (DatabaseRefusal $e) {
                $this->assertStringContainsString('You do not have permission to see the fixed asset register', $e->getMessage());
            }
        }

        // reading is not keeping: the database refuses the Pastor's write, whatever the screen shows
        try {
            $this->asUser('pastor', fn () => DB::connection('staff')->table('fixed_assets')->where('id', $id)->update(['name' => 'Changed by hand']));
            $this->fail('The Pastor changed an asset');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('You do not have permission to add or change a fixed asset', $e->getMessage());
        }

        // another church sees none of it
        $this->assertSame(0, (int) $this->asUser('admin-b', fn () => DB::connection('staff')->table('fixed_assets')->count(), Demo::CHURCH_B));
        $this->signedIn('pastor', Demo::CHURCH_B)->get("/assets/{$id}")->assertNotFound();
    }

    public function test_an_asset_is_entered_valued_and_changed(): void
    {
        $name = 'Plastic chairs '.Str::random(5);
        $furniture = $this->category('Furniture');
        $twoYearsAgo = Carbon::today()->subYears(2)->toDateString();
        $ledger = $this->owner()->table('journal_lines')->count();

        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Form::class)
            ->call('save')->assertHasErrors('f.name')
            ->set('f.name', $name)->set('f.category_id', $furniture)->set('quantity', '200')
            ->set('cost', '2400000')->set('f.acquired_date', Carbon::tomorrow()->toDateString())
            ->call('save')->assertHasErrors('f.acquired_date')
            ->set('f.acquired_date', $twoYearsAgo)->set('f.location', 'Main hall')
            ->call('save')->assertHasNoErrors()->assertRedirect());

        $asset = $this->asset($name);
        $this->assertNotNull($asset);
        $this->assertMatchesRegularExpression('/^FA-\d{4}$/', $asset->tag_number);
        $this->assertSame($this->userId('treasurer'), $asset->created_by);

        // Furniture is written down over ten years: after two, a fifth is gone
        $page = $this->signedIn('treasurer')->get("/assets/{$asset->id}")->assertOk()
            ->assertSee($name)->assertSee($asset->tag_number)->assertSee('10 years')
            ->assertSee('2,400,000.00')->assertSee('480,000.00')->assertSee('1,920,000.00');
        $page->assertSee('Main hall')->assertSee('Never checked');

        // its own useful life wins over the category's; a tag already taken is refused
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Form::class, ['asset' => $asset->id])
            ->assertSet('f.name', $name)->assertSet('quantity', '200')->assertSet('cost', '2400000')
            ->set('years', '4')->call('save')->assertHasNoErrors()->assertRedirect());
        $this->signedIn('pastor')->get("/assets/{$asset->id}")->assertSee('4 years')->assertSee('1,200,000.00');
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Form::class)
            ->set('f.name', 'Second with the same tag')->set('f.tag_number', $asset->tag_number)
            ->call('save')->assertHasErrors('f.tag_number'));

        // the list: found by its place, counted in the totals, and as it stood before it was bought
        $this->signedIn('pastor')->get('/assets?search=main+hall')->assertOk()->assertSee($name);
        $this->signedIn('pastor')->get('/assets?search=nowhere-'.Str::random(6))->assertOk()->assertDontSee($name)->assertSee('No asset matches.');
        $this->signedIn('pastor')->get('/assets?asOf='.Carbon::today()->subYears(3)->toDateString())->assertOk()->assertDontSee($name);

        // land keeps its cost
        $plot = $this->enter('Plot '.Str::random(5), ['category_id' => $this->category('Land'), 'cost' => 50000000, 'acquired_date' => '2001-05-01']);
        $row = collect($this->asUser('treasurer', fn () => DatabaseFunction::call('asset_register')))->firstWhere('id', $plot);
        $this->assertSame([50000000.0, 0.0], [(float) $row->book_value, (float) $row->depreciation]);

        // nothing of this touched the ledger
        $this->assertSame($ledger, $this->owner()->table('journal_lines')->count());
    }

    public function test_checks_repairs_and_leaving_the_register(): void
    {
        $name = 'Keyboard '.Str::random(5);
        $id = $this->enter($name, ['cost' => 1400000, 'acquired_date' => Carbon::today()->subMonths(14)->toDateString(), 'useful_life_months' => 28]);
        $today = Carbon::today()->toDateString();

        // a check: found, in fair condition, in another place. The asset then shows it
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])
            ->assertSee('No check has been recorded')
            ->call('openPanel', 'check')->assertSet('panel', 'check')
            ->set('day', Carbon::tomorrow()->toDateString())->call('saveCheck')->assertHasErrors('day')
            ->set('day', $today)->set('condition', 'fair')->set('place', 'Youth hall')->set('note', 'One key sticks')
            ->call('saveCheck')->assertHasNoErrors()->assertSee('The check was recorded.')
            ->assertSee('Youth hall')->assertSee('One key sticks')->assertSee('Tumaini Treasurer'));
        $asset = $this->asset($name);
        $this->assertSame(['fair', 'Youth hall', $today], [$asset->condition, $asset->location, $asset->last_checked_on]);

        // not found is recorded, and marks nothing as lost by itself
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])
            ->call('openPanel', 'check')->set('found', '0')->call('saveCheck')->assertHasNoErrors()->assertSee('record it as lost'));
        $this->assertSame('in_use', $this->asset($name)->status);
        $this->assertSame(2, $this->owner()->table('asset_checks')->where('asset_id', $id)->count());

        // a check is never changed
        try {
            $this->asUser('treasurer', fn () => DB::connection('staff')->table('asset_checks')->where('asset_id', $id)->update(['found' => true]));
            $this->fail('A check was changed');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }

        // in repair and back
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])
            ->call('openPanel', 'repair')->set('note', 'With the technician')->call('saveRepair')->assertHasNoErrors()
            ->assertSee('In repair')->assertSee('With the technician')
            ->call('backInUse')->assertHasNoErrors()->assertSee('back in use'));

        // sold: it needs the date and how, leaves the count, keeps its history, and posts nothing
        $ledger = $this->owner()->table('journal_lines')->count();
        $before = json_decode((string) $this->asUser('treasurer', fn () => DatabaseFunction::value('asset_register_totals')), true);
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])
            ->call('openPanel', 'dispose')->set('method', 'sold')->set('soldFor', '500000')->set('note', 'Sold to a member')
            ->call('saveDisposal')->assertHasNoErrors()->assertSee('recorded as sold')->assertSee('Disposed of')
            ->assertSee('500,000.00')->assertSee('Sold to a member')->assertDontSee('Record a check'));
        $after = json_decode((string) $this->asUser('treasurer', fn () => DatabaseFunction::value('asset_register_totals')), true);
        $this->assertSame($before['lines'] - 1, $after['lines']);
        $this->assertSame($before['disposed'] + 1, $after['disposed']);
        $this->assertEqualsWithDelta($before['book_value'] - 700000, $after['book_value'], 0.01);
        $this->assertSame($ledger, $this->owner()->table('journal_lines')->count());

        $this->signedIn('pastor')->get('/assets')->assertOk()->assertDontSee($name);
        $this->signedIn('pastor')->get('/assets?show=disposed')->assertOk()->assertSee($name);

        // the database's own rules, whatever a screen sends
        foreach ([
            [['status' => 'disposed', 'disposed_date' => null], 'Give the date the asset was disposed of or lost'],
            [['status' => 'disposed', 'disposed_date' => $today, 'disposal_method' => null], 'Say how the asset was disposed of'],
            [['status' => 'lost', 'disposed_date' => '2000-01-01'], 'it cannot have left before that'],
        ] as [$values, $because]) {
            try {
                $this->asUser('treasurer', fn () => DB::connection('staff')->table('fixed_assets')->where('id', $id)->update($values));
                $this->fail("Allowed: {$because}");
            } catch (\Throwable $e) {
                $this->assertStringContainsString($because, $e->getMessage());
            }
        }

        // found again: back in the register
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])->call('restore')->assertHasNoErrors());
        $asset = $this->asset($name);
        $this->assertSame(['in_use', null, null, null], [$asset->status, $asset->disposed_date, $asset->disposal_method, $asset->disposal_value]);

        // lost needs a word on what happened
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])
            ->call('openPanel', 'lost')->call('saveLost')->assertHasErrors('note')
            ->set('note', 'Stolen from the store')->call('saveLost')->assertHasNoErrors()->assertSee('recorded as lost'));
        $this->assertSame('lost', $this->asset($name)->status);
    }

    public function test_an_asset_is_deleted_only_on_the_day_it_was_entered(): void
    {
        $name = 'Typed twice '.Str::random(5);
        $id = $this->enter($name);
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])
            ->assertSee('Delete')->call('remove')->assertHasNoErrors()->assertRedirect('/assets'));
        $this->assertNull($this->asset($name));

        $old = 'Entered last week '.Str::random(5);
        $id = $this->enter($old);
        $this->owner()->update("update fixed_assets set created_at = created_at - interval '7 days' where id = ?", [$id]);
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Show::class, ['asset' => $id])
            ->call('remove')->assertHasErrors('database')->assertSee('An asset is not deleted after the day it was entered'));
        $this->assertNotNull($this->asset($old));
    }

    public function test_categories_and_the_register_as_a_file(): void
    {
        // a new church gets the usual categories, with useful lives the church can change
        $this->assertSame(10, $this->owner()->table('asset_categories')->where('church_id', Demo::CHURCH_B)->count());

        $category = 'Tents '.Str::random(5);
        $this->onScreen('treasurer', fn () => Livewire::test(Assets\Index::class)
            ->call('toggleCategories')->assertSee('Musical instruments')->assertSee('Does not wear out')
            ->call('openCategory', 'new')->call('saveCategory')->assertHasErrors('categoryName')
            ->set('categoryName', 'Furniture')->call('saveCategory')->assertHasErrors('categoryName')
            ->set('categoryName', $category)->set('categoryYears', '5')->call('saveCategory')->assertHasNoErrors()
            ->assertSee('The asset category was saved.')->assertSee($category));
        $this->assertSame(60, $this->owner()->table('asset_categories')->where('name', $category)->value('useful_life_months'));

        // the Pastor reads the categories and changes none
        $this->onScreen('pastor', fn () => Livewire::test(Assets\Index::class)
            ->call('toggleCategories')->assertDontSee('Add a category')
            ->call('openCategory', 'new')->set('categoryName', 'By the Pastor')->call('saveCategory')
            ->assertHasErrors('database')->assertSee('You do not have permission to add or change an asset category'));

        $name = 'Camp tent '.Str::random(5);
        $this->enter($name, ['category_id' => $this->category($category), 'cost' => 900000, 'quantity' => 3, 'location' => 'Store']);
        $gone = 'Old projector '.Str::random(5);
        $this->enter($gone, ['cost' => 300000, 'status' => 'disposed', 'disposed_date' => Carbon::today()->toDateString(), 'disposal_method' => 'scrapped']);

        $excel = $this->signedIn('pastor')->get('/assets/download/xlsx')->assertOk();
        $reader = new Reader;
        $reader->open($excel->baseResponse->getFile()->getPathname());
        $text = '';
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $text .= implode(' | ', array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (string) $v, $row->toArray()))."\n";
            }
        }
        $reader->close();
        $this->assertStringContainsString('Fixed asset register', $text);
        $this->assertStringContainsString($category, $text);
        $this->assertStringContainsString($name, $text);
        $this->assertStringContainsString('Lost or disposed of', $text);
        $this->assertStringContainsString($gone, $text);
        $this->assertStringContainsString('Scrapped', $text);

        $pdf = $this->signedIn('treasurer')->get('/assets/download/pdf?asOf='.Carbon::today()->toDateString())->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', file_get_contents($pdf->baseResponse->getFile()->getPathname()));
        $this->signedIn('treasurer')->get('/assets/download/pdf?asOf='.Carbon::tomorrow()->toDateString())->assertStatus(302);
    }
}
