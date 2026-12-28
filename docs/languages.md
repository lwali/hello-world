# English and Swahili

Every screen of Ghala is in English and in Swahili. This page says how the language is chosen, where the Swahili wording is kept so that it can be read and corrected, and what a new screen has to do.

## Who sees which language

| What | Language | Where it is kept |
|---|---|---|
| A user's screens | The user's own choice. A user who has not chosen follows the church they are working in. | `users.language` in the database (part 29); the user changes it with the **English / Kiswahili** switch at the top of every screen |
| The sign-in pages | The language last used on that computer or phone, English before that (`APP_LOCALE` in `.env` changes the starting language) | a cookie |
| Paper receipts | The church's language, whatever language the teller works in: the slip is for the giver | `churches.default_language`, changed under Church settings |
| SMS and email to givers | The giver's own language where one is recorded, otherwise the church's | `notification_preferences.language`, `churches.default_language`, and the wording in `notification_templates` (changed under Message wording) |
| Names of giving and funds on receipts and messages | The church's own name where it has written one (`name_local`). A Swahili church gets the Swahili names of the standard giving and funds by itself: Zaka, Sadaka ya pamoja and so on | `giving_categories.name_local`, `funds.name_local` |
| Invitation and password emails | The language of the person they go to, if they have chosen; otherwise the language of the screen that sent them | |

The database decides the language of a signed-in user: the app asks `my_language()` on every request and records a choice with `set_my_language()`. A further language needs a later database part (two CHECKs) and its own wording files.

## Where the Swahili is, and how to correct it

All of it is in three files in the `lang` folder. Each line has the English on the left and the Swahili on the right. To correct a word, change the right-hand side and save; nothing else has to be done.

| File | What is in it |
|---|---|
| `lang/sw.json` | Every sentence, label, button, menu entry and message of the screens, in the alphabetical order of the English. At the end: the names the database holds in English (roles, what each permission allows, the standard giving, kinds of group). |
| `lang/sw/refusals.php` | The messages the database gives when it refuses a step ("Receipt % is issued and cannot be changed"), grouped by subject. `%` stands for a value the database fills in. |
| `lang/sw/validation.php` | The short messages under a form field ("Sehemu ya sababu inahitajika."), and the Swahili names of fields. |

Keep the words that start with a colon (`:name`, `:count`, `:date`) and the `%` signs exactly as they are: the app puts a value there. Where the English has two forms separated by `|` (one receipt | many receipts), the Swahili has two as well.

The message wording for SMS and email is not in these files: it is in the database, and a church changes its own under **Message wording**.

### The words to look at first

These terms are used throughout. If one of them should be another word, search for it in `lang/sw.json` and `lang/sw/refusals.php` and replace it everywhere.

| English | Swahili used | | English | Swahili used |
|---|---|---|---|---|
| Tithe | Zaka | | Receipt | Risiti |
| Offering | Sadaka | | Giver | Mtoaji |
| Combined offering | Sadaka ya pamoja | | Giving (what was given) | Matoleo |
| Systematic giving | Matoleo ya mpango | | Loose offering | Sadaka isiyo na jina |
| Camp meeting offering | Sadaka ya makambi | | Pledge | Ahadi |
| Treasurer | Mhazini | | Assistant Treasurer | Mhazini Msaidizi |
| Teller (Receiver) | Mpokeaji | | Clerk | Karani |
| Pastor / Elder | Mchungaji / Mzee wa kanisa | | Administrator | Msimamizi |
| Auditor | Mkaguzi | | Platform admin | Msimamizi wa mfumo |
| Member | Mshiriki | | Member number | Namba ya ushirika |
| Household | Kaya | | Group | Kikundi |
| Collection batch | Fungu la makusanyo | | Cash drawer | Droo ya fedha |
| Safe | Sefu | | Mobile money | Fedha za simu |
| Money account | Akaunti ya fedha | | Fund | Mfuko |
| Deposit to the bank | Kuweka benki | | Withdrawal from the bank | Kutoa benki |
| Transfer | Uhamisho | | Teller hand-over | Makabidhiano ya mpokeaji |
| Void (a receipt) | Kufuta | | Reverse (a transfer) | Kutengua |
| Approve / Refuse | Idhinisha / Kataa | | Waiting for approval | Inasubiri idhini |
| Sabbath close | Kufunga Sabato | | Teller Sabbath close | Kufunga Sabato kwa mpokeaji |
| Account statement | Taarifa ya akaunti | | Ledger | Leja |
| Remittance | Mawasilisho kwa Konferensi | | Conference | Konferensi |
| Expense request | Ombi la matumizi | | Payment voucher | Hati ya malipo |
| Subscription | Usajili | | Service package | Kifurushi cha huduma |
| SMS credit | Salio la SMS | | SMS sender ID | Jina la mtumaji wa SMS |
| Role | Jukumu | | Username / Password | Jina la mtumiaji / Nenosiri |
| Slip number (bank) | Namba ya hati ya benki | | Transaction code | Namba ya muamala |
| Payee | Mlipwaji | | Expense category | Aina ya matumizi |
| Prepare (a voucher) | Andaa | | Send back (a voucher) | Rudisha |
| Discard (a voucher) | Tupa | | Void (a payment) | Kufuta |
| Pay / Paid | Lipa / Imelipwa | | Owed (to the conference) | Zinazodaiwa |
| Ledger account | Akaunti ya leja | | Cheque | Hundi |
| Board (of the church) | Baraza la kanisa | | Supplier | Mtoa huduma au bidhaa |
| Opening balances | Salio la kuanzia | | Sign off | Tia saini |
| Month close | Kufunga mwezi | | Fiscal year | Mwaka wa fedha |
| Payer float | Masurufu | | Payer | Mlipaji |
| Move between funds | Uhamisho kati ya mifuko | | Board minute | Muhtasari wa baraza la kanisa |
| Treasurer report | Taarifa ya Mhazini | | Current balances | Salio la sasa |
| Draft | Rasimu | | Entry (in the ledger) | Ingizo |
| Budget / Version (of a budget) | Bajeti / Toleo | | Budget against actual | Bajeti dhidi ya halisi |
| Conference goals | Malengo ya Konferensi | | Month by month | Mwezi kwa mwezi |
| Stewardship report | Ripoti ya uwakili | | Giving statement | Taarifa ya matoleo |
| Collection summary | Muhtasari wa makusanyo | | Business meeting | Mkutano wa mashauri |
| Income / Expenses | Mapato / Matumizi | | Download | Pakua |

## Checking that nothing is left in English

```
php artisan language:check
```

lists every sentence the screens show that has no Swahili yet. `php artisan language:check --add` puts the missing ones in `lang/sw.json` with an empty right-hand side, ready to be filled in. The tests run the same check (`SwahiliTest`), so a screen whose wording has no Swahili does not pass.

## What a new screen has to do

1. Write every sentence in English inside `__('...')`, in the view and in the component:
   `{{ __('Issue a receipt') }}`, `$this->notice = __('The campaign was saved.')`.
2. Put a value in with a name, never by joining pieces of a sentence, because Swahili orders the words differently:
   `__('Receipt :number was issued to :giver.', ['number' => $n, 'giver' => $g])`.
3. For one and many use `trans_choice(':count receipt|:count receipts', $n)`.
4. `<x-input label="..." hint="..." empty="..." placeholder="...">` and its options are translated by the component: write them in plain English.
5. A fixed list of the database (statuses, kinds) goes in `App\Support\Labels`, in English; show it with `Labels::of('LIST', $key)`, or pass the list to `<x-input :options>`.
6. Dates: `Labels::date()` (with the weekday) and `Labels::day()`; they come out in the user's language.
7. The screen's title in `#[Title('...')]`, the menu entry in `config/menu.php` and the field names given to `validate()` are plain English too; the frame and `StaffScreen` translate them.
8. A name the database holds in English (a role, a standard giving) is shown with `__($name)`; its Swahili goes at the end of `lang/sw.json`.
9. Something printed or sent for a giver uses the church's language, not the user's: `__('Total', [], Language::ofChurch())` (see the paper receipt, `print-run.blade.php`).
10. When the phase adds a database part, add the Swahili of its `RAISE EXCEPTION` messages to `lang/sw/refusals.php`.
11. Run `php artisan language:check --add`, fill in the Swahili, and run the tests.

## What is not in Swahili yet

- The members spreadsheet template (its column headings and the line of guidance) is in English, because the loader reads the headings. The messages about a sheet are in both languages.
- Database refusals of steps whose screens are not built yet (the member app). They are shown in English until their phase adds them.
- What a person typed (a request's description, a note, a reason) and the notes the database writes into a voucher's trail ("Void requested: ...") are shown as they were written.
- The names of the platform's services and packages, which the platform admin types.
