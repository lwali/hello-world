<?php

namespace App\Livewire\Platform;

use App\Auth\Invitations;
use App\Database\Write;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use App\Support\Phone;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Platform admin: one church. Its details, its setup up to the first receipt,
 * its subscriptions, its SMS credit and its SMS sender ID. Every change is a
 * database step that checks the platform admin itself.
 */
#[Layout('layouts.app')]
class Church extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    public const DETAILS = ['name', 'code', 'church_type', 'conference_id', 'email', 'phone', 'city', 'region',
        'country_code', 'currency_code', 'timezone', 'default_language'];

    /** Set when the page opens; the browser cannot change it. */
    #[Locked]
    public string $churchId;

    /** @var array<string, string> */
    public array $f = [];

    public bool $is_active = true;

    // setup
    public string $adminUsername = '';

    public string $adminName = '';

    public string $adminEmail = '';

    public string $adminPhone = '';

    public string $fiscalYearStart = '';

    public string $bankName = '';

    public string $bankInstitution = '';

    public string $bankNumber = '';

    public string $mobileName = '';

    public string $mobileOperator = '';

    public string $mobileNumber = '';

    public ?array $link = null;

    // subscriptions
    public string $service = 'platform';

    public string $plan = '';

    public string $startsOn = '';

    public string $endsOn = '';

    public string $subStatus = 'active';

    public string $subNotes = '';

    /** The subscription a small form is open for, and which form. */
    public ?string $subId = null;

    public string $subAction = '';

    public string $renewTo = '';

    public string $reason = '';

    // SMS credit
    public string $units = '';

    public string $creditType = 'top_up';

    public string $reference = '';

    public string $creditNote = '';

    // WhatsApp units: a balance of its own, apart from SMS (part 41)
    public string $waUnits = '';

    public string $waCreditType = 'top_up';

    public string $waReference = '';

    public string $waCreditNote = '';

    // sender ID
    public string $provider = '';

    public string $reviewNote = '';

    public function mount(string $church): void
    {
        abort_unless(Str::isUuid($church), 404);
        $row = $this->db()->table('churches')->where('id', $church)->first();
        abort_if($row === null, 404);

        $this->churchId = $row->id;
        foreach (self::DETAILS as $field) {
            $this->f[$field] = trim((string) ($row->{$field} ?? ''));
        }
        $this->is_active = (bool) $row->is_active;
        $this->fiscalYearStart = now($row->timezone)->startOfYear()->toDateString();
    }

    public function saveDetails(): void
    {
        $this->validate([
            'f.name' => 'required|string|max:150',
            'f.church_type' => [Rule::in(array_keys(Labels::CHURCH_TYPE))],
            'f.default_language' => [Rule::in(array_keys(Labels::LANGUAGE))],
            'f.email' => 'nullable|email',
        ], attributes: ['f.name' => 'name', 'f.email' => 'email']);

        $details = $this->f + ['is_active' => $this->is_active];
        $details['phone'] = (string) Phone::normalize($details['phone'], $details['country_code'] ?: 'TZ');

        $this->step('save_church', [json_encode($details), $this->churchId], __('The church\'s details were saved.'));
    }

    // ---- setup ---------------------------------------------------------------

    /**
     * The database's onboard_church does the work: roles, chart of accounts,
     * funds, the first fiscal year, the money accounts and the first
     * Administrator. Run again it only adds what is missing. The first
     * teller's drawer has nobody responsible yet: the Administrator invites
     * the tellers and names one for it, and only then is the church ready.
     */
    public function setUp(Invitations $invitations): void
    {
        $this->validate([
            'adminUsername' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
            'adminEmail' => 'nullable|email',
            'fiscalYearStart' => 'required|date',
        ], ['adminUsername.regex' => __('A username is letters, digits, dots, hyphens and underscores, with no spaces.')],
            ['adminUsername' => 'username', 'adminEmail' => 'email', 'fiscalYearStart' => 'start of the first fiscal year']);

        $db = $this->db();
        $admin = $db->table('users')->where('username', trim($this->adminUsername))->first();

        if (! $admin && trim($this->adminName) === '') {
            $this->addError('adminName', __('No login has that username yet. Give the person\'s name to create it.'));

            return;
        }

        $status = json_decode((string) $db->scalar('select church_setup_status(?)', [$this->churchId]), true);
        $accounts = [];
        if ((int) $status['money_accounts'] === 0) {
            // nothing yet: a safe and a first drawer. The Administrator has no posting rights (part 26),
            // so the drawer waits for the teller they name under Money accounts.
            $accounts[] = ['name' => 'Main safe', 'kind' => 'safe'];
            $accounts[] = ['name' => 'Teller 1', 'kind' => 'cash_drawer'];
        }
        if (trim($this->bankName) !== '') {
            $accounts[] = ['name' => trim($this->bankName), 'kind' => 'bank', 'institution_name' => trim($this->bankInstitution) ?: null, 'account_number' => trim($this->bankNumber) ?: null];
        }
        if (trim($this->mobileName) !== '') {
            $accounts[] = ['name' => trim($this->mobileName), 'kind' => 'mobile_money', 'institution_name' => trim($this->mobileOperator) ?: null, 'account_number' => trim($this->mobileNumber) ?: null];
        }

        $created = false;
        $done = $this->attempt(function () use ($db, &$admin, &$created, $accounts) {
            if (! $admin) {
                $id = $db->table('users')->insertGetId($this->clean([
                    'username' => $this->adminUsername, 'full_name' => $this->adminName, 'email' => $this->adminEmail,
                    'phone' => Phone::normalize($this->adminPhone, $this->f['country_code'] ?: 'TZ'),
                ]));
                $admin = $db->table('users')->where('id', $id)->first();
                $created = true;
            }

            $db->select('select onboard_church(?, ?, ?, ?::jsonb)', [
                $this->churchId, $admin->id, $this->fiscalYearStart, $accounts ? json_encode($accounts) : null,
            ]);
        }, __('The church was set up.'));

        if (! $done) {
            return;
        }

        $this->reset('adminUsername', 'adminName', 'adminEmail', 'adminPhone', 'bankName', 'bankInstitution', 'bankNumber', 'mobileName', 'mobileOperator', 'mobileNumber');

        if ($admin->password_hash === null) {
            $this->passLink($invitations, $admin);
        } elseif (! $created) {
            $this->notice = __('The church was set up. :name already has a login and signs in with the password they already use.', ['name' => $admin->full_name]);
        }
    }

    public function sendLink(string $userId, Invitations $invitations): void
    {
        $user = $this->db()->table('users')->where('id', $userId)->first();
        abort_if($user === null, 404);
        $this->resetErrorBag();
        $this->notice = null;
        $this->passLink($invitations, $user);
    }

    private function passLink(Invitations $invitations, object $user): void
    {
        try {
            $sent = Write::run(fn () => $invitations->send($user));
        } catch (DatabaseRefusal $e) {
            $this->addError('database', $e->getMessage());

            return;
        }

        $this->link = $sent + ['name' => $user->full_name, 'username' => $user->username, 'email' => $user->email];
    }

    // ---- subscriptions -------------------------------------------------------

    public function subscribe(): void
    {
        $this->validate(['startsOn' => 'nullable|date', 'endsOn' => 'nullable|date', 'subStatus' => [Rule::in(['active', 'trial'])]],
            attributes: ['startsOn' => 'start date', 'endsOn' => 'end date']);

        $done = $this->step('subscribe_church', [
            'p_church_id' => $this->churchId, 'p_service_code' => $this->service, 'p_plan_code' => $this->plan ?: null,
            'p_starts_on' => $this->startsOn ?: null, 'p_ends_on' => $this->endsOn ?: null, 'p_status' => $this->subStatus,
            'p_notes' => trim($this->subNotes) ?: null,
        ], __('The church was subscribed.'));

        if ($done !== null) {
            $this->reset('plan', 'startsOn', 'endsOn', 'subNotes');
        }
    }

    public function openSub(string $id, string $action): void
    {
        [$this->subId, $this->subAction] = $this->subId === $id && $this->subAction === $action ? [null, ''] : [$id, $action];
        $this->reset('renewTo', 'reason');
        $this->resetErrorBag();
    }

    public function renew(): void
    {
        $this->validate(['renewTo' => 'required|date'], attributes: ['renewTo' => 'new end date']);

        if ($this->step('renew_church_subscription', [$this->subId, $this->renewTo, trim($this->reason) ?: null], __('The subscription was renewed.')) !== null) {
            $this->subId = null;
        }
    }

    public function setStatus(string $status): void
    {
        abort_unless(in_array($status, ['active', 'past_due', 'suspended', 'cancelled'], true), 404);

        if ($this->step('set_church_subscription_status', [$this->subId, $status, trim($this->reason) ?: null], __('The subscription was changed.')) !== null) {
            $this->subId = null;
        }
    }

    public function resume(string $id): void
    {
        $this->step('set_church_subscription_status', [$id, 'active', 'resumed'], __('The subscription was resumed.'));
    }

    public function autoRenew(string $id, bool $on): void
    {
        $this->step('set_subscription_auto_renew', [$id, $on ? 'true' : 'false'],
            $on ? __('A renewal invoice will be issued before this subscription ends.') : __('No renewal invoice will be issued for this subscription.'));
    }

    // ---- SMS -----------------------------------------------------------------

    public function addCredit(): void
    {
        $this->validate([
            'units' => 'required|integer|not_in:0',
            'creditType' => [Rule::in(['top_up', 'refund', 'adjustment'])],
        ]);

        $balance = $this->step('add_sms_credit', [$this->churchId, (int) $this->units, $this->creditType,
            trim($this->reference) ?: null, trim($this->creditNote) ?: null]);

        if ($balance !== null) {
            $this->notice = 'SMS credit recorded. The balance is now '.number_format((int) $balance).'.';
            $this->reset('units', 'reference', 'creditNote');
        }
    }

    public function addWhatsAppCredit(): void
    {
        $this->validate([
            'waUnits' => 'required|integer|not_in:0',
            'waCreditType' => [Rule::in(['top_up', 'refund', 'adjustment'])],
        ], attributes: ['waUnits' => 'WhatsApp units']);

        $balance = $this->step('add_whatsapp_credit', [$this->churchId, (int) $this->waUnits, $this->waCreditType,
            trim($this->waReference) ?: null, trim($this->waCreditNote) ?: null]);

        if ($balance !== null) {
            $this->notice = __('WhatsApp units recorded. The balance is now :count.', ['count' => number_format((int) $balance)]);
            $this->reset('waUnits', 'waReference', 'waCreditNote');
        }
    }

    public function reviewSenderId(bool $approved): void
    {
        $this->step('review_sms_sender_id', [$this->churchId, $approved ? 'true' : 'false', trim($this->provider) ?: null, trim($this->reviewNote) ?: null],
            $approved ? __('The sender ID was approved.') : __('The sender ID was rejected.'));
    }

    public function render()
    {
        $db = $this->db();
        $id = $this->churchId;

        return view('livewire.platform.church', [
            'status' => json_decode((string) $db->scalar('select church_setup_status(?)', [$id]), true),
            'administrators' => $db->select('select * from church_administrators(?)', [$id]),
            'conferences' => $db->table('organizations')->orderBy('name')->pluck('name', 'id')->all(),
            'subscriptions' => $db->table('v_church_subscriptions')->where('church_id', $id)->orderByRaw("status in ('cancelled', 'expired'), service_code, starts_on desc")->get(),
            'services' => $db->table('platform_services')->where('is_active', true)->orderBy('sort_order')->pluck('name', 'code')->all(),
            'plans' => $db->table('service_plans')->where('is_active', true)->where('service_code', $this->service)->orderBy('name')
                ->get()->mapWithKeys(fn ($plan) => [$plan->code => $plan->name.($plan->price > 0 ? ' · '.trim($plan->currency_code).' '.number_format((float) $plan->price) : '')])->all(),
            'credit' => $db->selectOne('select * from sms_credit_status(?)', [$id]),
            'creditEntries' => $db->table('sms_credit_ledger')->where('church_id', $id)->where('entry_type', '<>', 'usage')->orderByDesc('created_at')->limit(8)->get(),
            'waCredit' => $db->selectOne('select * from whatsapp_credit_status(?)', [$id]),
            'waEntries' => $db->table('whatsapp_credit_ledger')->where('church_id', $id)->where('entry_type', '<>', 'usage')->orderByDesc('created_at')->limit(8)->get(),
            'sender' => $db->table('church_sms_sender_ids')->where('church_id', $id)->first(),
            'invoiceCount' => $db->table('platform_invoices')->where('church_id', $id)->count(),
            'owed' => (float) $db->table('v_platform_invoices')->where('church_id', $id)->where('status', 'issued')->sum('balance'),
        ])->title($this->f['name']);
    }
}
