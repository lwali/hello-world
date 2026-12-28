<?php

namespace Tests\Feature;

use App\Console\Commands\LanguageCheck;
use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Collections;
use App\Support\Labels;
use App\Support\Language;
use Database\Seeders\DatabaseSeeder as Demo;
use Livewire\Livewire;
use Tests\Support\IssuesReceipts;
use Tests\TestCase;

/**
 * English and Swahili. The database keeps each user's choice (part 29) and the
 * church's own language; the wording is in lang/sw.json, and the database's
 * refusals in lang/sw/refusals.php.
 *
 * TestCase sets every demo user to English before each test, so the other
 * tests read English; here a user or the church is set to Swahili.
 * (This file sorts after PeopleScreensTest because it issues a receipt.)
 */
class SwahiliTest extends TestCase
{
    use IssuesReceipts;

    private function language(string $username, ?string $code): void
    {
        $this->owner()->update('update users set language = ? where id = ?', [$code, $this->userId($username)]);
    }

    public function test_the_sign_in_page_changes_language_and_remembers_it_on_the_device(): void
    {
        $this->get('/login')->assertOk()->assertSee('Sign in')->assertSee('Kiswahili')->assertSee('data-test="language-switch"', false);

        $this->from('/login')->post('/language/sw')->assertRedirect('/login')->assertCookie(Language::COOKIE, 'sw');

        $this->withCookie(Language::COOKIE, 'sw')->get('/login')->assertOk()
            ->assertSee('Ingia')->assertSee('Nenosiri')->assertSee('Umesahau nenosiri?')->assertDontSee('Forgot your password?')
            ->assertSee('<html lang="sw">', false);

        $this->post('/language/fr')->assertNotFound();
    }

    public function test_a_user_chooses_swahili_and_the_database_remembers_it(): void
    {
        $this->signedIn('teller1')->get('/')->assertOk()->assertSee('Issue a receipt')->assertSee('Sign out');

        $this->signedIn('teller1')->from('/')->post('/language/sw')->assertRedirect('/');
        $this->assertSame('sw', $this->owner()->table('users')->where('id', $this->userId('teller1'))->value('language'));

        // the frame, the menu and the screen are in Swahili; another user is not touched
        $this->signedIn('teller1')->get('/')->assertOk()
            ->assertSee('Toa risiti')->assertSee('Kufunga Sabato kwa mpokeaji')->assertSee('Toka')->assertSee('Karibu, Tatu Teller')
            ->assertSee('Mpokeaji')                       // the role's name, which the database holds in English
            ->assertDontSee('Issue a receipt')->assertDontSee('Sign out');
        $this->signedIn('teller1')->get('/receipts/new')->assertOk()->assertSee('Tafuta mtoaji')->assertSee('Zaka');
        $this->signedIn('clerk')->get('/')->assertOk()->assertSee('People')->assertDontSee('Watu');

        // and back
        $this->signedIn('teller1')->post('/language/en');
        $this->signedIn('teller1')->get('/')->assertOk()->assertSee('Issue a receipt');
    }

    public function test_a_user_who_has_not_chosen_follows_the_church(): void
    {
        $this->language('clerk', null);
        $this->language('admin-b', null);

        // church A is a Swahili church, church B an English one
        $this->signedIn('clerk')->get('/')->assertOk()->assertSee('Watu')->assertSee('Kaya')->assertDontSee('Households');
        $this->signedIn('admin-b', Demo::CHURCH_B)->get('/')->assertOk()->assertSee('Users and roles');

        $this->assertSame('sw', $this->asUser('clerk', fn () => DatabaseFunction::value('my_language')));
        $this->assertSame('en', $this->asUser('admin-b', fn () => DatabaseFunction::value('my_language'), Demo::CHURCH_B));
    }

    public function test_the_database_takes_only_the_languages_the_screens_have(): void
    {
        $this->asUser('clerk', function () {
            DatabaseFunction::call('set_my_language', ['sw']);
            $this->assertSame('sw', DatabaseFunction::value('my_language'));

            try {
                DatabaseFunction::call('set_my_language', ['fr']);
                $this->fail('French was accepted.');
            } catch (DatabaseRefusal $e) {
                $this->assertStringContainsString('English (en) and Swahili (sw)', $e->getMessage());
            }

            DatabaseFunction::call('set_my_language', [null]);          // back to following the church
        });

        $this->assertNull($this->owner()->table('users')->where('id', $this->userId('clerk'))->value('language'));
    }

    public function test_every_sentence_on_the_screens_has_swahili(): void
    {
        $swahili = json_decode(file_get_contents(lang_path('sw.json')), true, flags: JSON_THROW_ON_ERROR);
        $missing = array_values(array_filter(LanguageCheck::used(), fn ($text) => trim((string) ($swahili[$text] ?? '')) === ''));

        $this->assertSame([], $missing, 'These sentences have no Swahili in lang/sw.json. Run: php artisan language:check --add');
    }

    public function test_the_swahili_keeps_every_value_the_english_carries(): void
    {
        $swahili = json_decode(file_get_contents(lang_path('sw.json')), true, flags: JSON_THROW_ON_ERROR);

        foreach ($swahili as $english => $local) {
            preg_match_all('/:[a-z_]+\b/', $english, $in);
            preg_match_all('/:[a-z_]+\b/', $local, $out);
            $this->assertEqualsCanonicalizing(array_unique($in[0]), array_unique($out[0]), "The values (:name ...) differ in: {$english}");
            $this->assertSame(substr_count($english, '|'), substr_count($local, '|'), "One and many (a|b) differ in: {$english}");
        }

        foreach (require lang_path('sw/refusals.php') as $english => $local) {
            $this->assertSame(substr_count($english, '%'), preg_match_all('/%\d?/', $local), "The values (%) differ in: {$english}");
        }
    }

    public function test_the_databases_refusals_are_shown_in_swahili(): void
    {
        $this->assertSame('Receipt R-1 is issued and cannot be changed; void it instead',
            Language::refusal('Receipt R-1 is issued and cannot be changed; void it instead'));       // English: as written

        app()->setLocale('sw');

        $this->assertSame('Risiti R-1 imetolewa na haiwezi kubadilishwa; badala yake omba ifutwe',
            Language::refusal('Receipt R-1 is issued and cannot be changed; void it instead'));
        $this->assertSame('Taslimu iliyohesabiwa (900.00) inatofautiana na inayotarajiwa (1000.00) kwa -100.00; andika maelezo ya tofauti hiyo',
            Language::refusal('The cash counted (900.00) differs from the cash expected (1000.00) by -100.00; add a note explaining the difference'));
        $this->assertSame('Huna ruhusa ya kutoa risiti (receipts.create)',
            Language::refusal('You do not have permission to issue a receipt (receipts.create)'));
        $this->assertSame('Something the file does not know', Language::refusal('Something the file does not know'));

        // through a real step: a teller may not close a Sabbath
        $message = $this->asUser('teller1', function () {
            try {
                DatabaseFunction::call('close_sabbath', ['2020-01-04']);
            } catch (DatabaseRefusal $e) {
                return $e->getMessage();
            }

            return null;
        });
        $this->assertNotNull($message);
        $this->assertStringContainsString('Huna ruhusa', $message);
    }

    public function test_a_screen_and_its_messages_read_in_swahili(): void
    {
        $receipt = $this->issueReceipt();

        $this->onScreen('teller1', function () use ($receipt) {
            app()->setLocale('sw');

            Livewire::test(Collections\Receipt::class, ['receipt' => $receipt])
                ->assertSee('Imetolewa')->assertSee('Omba kufuta')->assertSee('Zaka')
                ->call('requestVoid')->assertHasErrors('voidReason')->assertSee('Sehemu ya sababu inahitajika.')
                ->set('voidReason', 'Kiasi si sahihi')->call('requestVoid')->assertHasNoErrors()
                ->assertSee('Kufuta kumeombwa. Mtu wa pili lazima aidhinishe.')->assertSee('Inasubiri idhini');
        });

        $this->assertSame('Jmos 12 Des 2026', Labels::date('2026-12-12'));
        app()->setLocale('en');
        $this->assertSame('Sat 12 Dec 2026', Labels::date('2026-12-12'));
    }

    public function test_a_paper_receipt_is_in_the_churchs_language_whatever_the_tellers(): void
    {
        $receipt = $this->issueReceipt();

        // the teller works in English; the church is a Swahili one
        $url = $this->onScreen('teller1', fn () => Livewire::test(Collections\Receipt::class, ['receipt' => $receipt])
            ->call('printCopy')->assertHasNoErrors()->get('printUrl'));

        $this->signedIn('teller1')->get($url)->assertOk()
            ->assertSee('Print run')                                // the bar is the teller's
            ->assertSee('RISITI #')->assertSee('NJIA YA MALIPO')->assertSee('MGAWANYO WA MATOLEO')->assertSee('JUMLA')->assertSee('ZAKA')      // the slip is the giver's
            ->assertDontSee('PAID BY')->assertDontSee('TITHE');

        // the same church's standard giving and funds carry their Swahili names; the English church's do not
        $owner = $this->owner();
        $this->assertSame('Zaka', $owner->table('giving_categories')->where('church_id', Demo::CHURCH_A)->where('code', 'TITHE')->value('name_local'));
        $this->assertSame('Sadaka za Konferensi', $owner->table('funds')->where('church_id', Demo::CHURCH_A)->where('code', 'CONF_OFF')->value('name_local'));
        $this->assertNull($owner->table('giving_categories')->where('church_id', Demo::CHURCH_B)->where('code', 'TITHE')->value('name_local'));
    }
}
