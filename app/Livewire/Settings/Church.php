<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use App\Support\Phone;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's own details and settings, its SMS sender ID, and what it has
 * from the platform (read only: subscriptions are the platform admin's).
 */
#[Layout('layouts.app')]
#[Title('Church settings')]
class Church extends Component
{
    use StaffScreen;

    public const PERMISSION = 'settings.manage';

    public const DETAILS = ['name', 'email', 'phone', 'address_line1', 'address_line2', 'city', 'region'];

    /** @var array<string, string> */
    public array $f = [];

    public string $default_language = 'sw';

    // settings (church_settings)
    public string $send_mode = 'teller_close';

    public string $auto_release_hours = '0';

    public bool $guardians_of_minors = true;

    public string $minor_age = '18';

    public string $low_credit_threshold = '';

    /** WhatsApp units are a balance of their own (part 41), with their own warning figure. */
    public string $whatsapp_low_threshold = '';

    public string $receipt_footer = '';

    // the member app: may members sign up alone, and change their own contact details
    public bool $member_signup = true;

    public bool $member_edit_contact = true;

    public string $sender_id = '';

    public function mount(): void
    {
        $church = $this->db()->table('churches')->where('id', $this->churchId())->first();

        foreach (self::DETAILS as $field) {
            $this->f[$field] = (string) ($church->{$field} ?? '');
        }
        $this->default_language = $church->default_language;

        $settings = $this->db()->table('church_settings')->pluck('value', 'key')->map(fn ($value) => json_decode($value, true));
        $this->send_mode = (string) ($settings['notifications.send_mode'] ?? 'teller_close');
        $this->auto_release_hours = (string) ($settings['notifications.auto_release_hours'] ?? 0);
        $this->guardians_of_minors = (bool) ($settings['notifications.guardians_of_minors'] ?? true);
        $this->minor_age = (string) ($settings['notifications.minor_age'] ?? 18);
        $this->low_credit_threshold = (string) ($settings['sms.low_credit_threshold'] ?? '');
        $this->whatsapp_low_threshold = (string) ($settings['whatsapp.low_credit_threshold'] ?? '');
        $this->receipt_footer = (string) ($settings['receipt.footer'] ?? '');
        $this->member_signup = (bool) ($settings['member_portal.self_signup'] ?? true);
        $this->member_edit_contact = (bool) ($settings['member_portal.edit_contact'] ?? true);
        $this->sender_id = (string) $this->db()->table('church_sms_sender_ids')->value('sender_id');
    }

    public function saveDetails(): void
    {
        $this->validate([
            'f.name' => 'required|string|max:150',
            'f.email' => 'nullable|email',
            'default_language' => [Rule::in(array_keys(Labels::LANGUAGE))],
        ], attributes: ['f.name' => 'name', 'f.email' => 'email']);

        $church = $this->db()->table('churches')->where('id', $this->churchId());
        $values = $this->clean($this->f);
        $values['phone'] = Phone::normalize($values['phone'], $church->value('country_code') ?: 'TZ');
        $values['default_language'] = $this->default_language;

        $this->attempt(fn () => $church->update($values), __('The church\'s details were saved.'));
    }

    public function saveSettings(): void
    {
        $this->validate([
            'send_mode' => [Rule::in(['teller_close', 'immediate'])],
            'auto_release_hours' => 'required|integer|min:0|max:168',
            'minor_age' => 'required|integer|min:10|max:25',
            'low_credit_threshold' => 'nullable|integer|min:0',
            'whatsapp_low_threshold' => 'nullable|integer|min:0|max:1000000',
            'receipt_footer' => 'nullable|string|max:200',
        ], attributes: ['auto_release_hours' => 'hours', 'minor_age' => 'age', 'low_credit_threshold' => 'SMS credit warning',
            'whatsapp_low_threshold' => 'WhatsApp units warning', 'receipt_footer' => 'receipt footer']);

        $settings = [
            'notifications.send_mode' => $this->send_mode,
            'notifications.auto_release_hours' => (int) $this->auto_release_hours,
            'notifications.guardians_of_minors' => $this->guardians_of_minors,
            'notifications.minor_age' => (int) $this->minor_age,
            'sms.low_credit_threshold' => $this->low_credit_threshold === '' ? null : (int) $this->low_credit_threshold,
            'whatsapp.low_credit_threshold' => $this->whatsapp_low_threshold === '' ? null : (int) $this->whatsapp_low_threshold,
            'receipt.footer' => trim($this->receipt_footer) === '' ? null : trim($this->receipt_footer),
            'member_portal.self_signup' => $this->member_signup,
            'member_portal.edit_contact' => $this->member_edit_contact,
        ];

        $this->attempt(function () use ($settings) {
            $db = $this->db();
            foreach ($settings as $key => $value) {
                if ($value === null) {
                    $db->table('church_settings')->where('key', $key)->delete();

                    continue;
                }
                $db->statement(
                    'insert into church_settings (church_id, key, value, updated_by) values (?, ?, ?::jsonb, ?)
                     on conflict (church_id, key) do update set value = excluded.value, updated_by = excluded.updated_by, updated_at = now()
                     where church_settings.value is distinct from excluded.value',
                    [$this->churchId(), $key, json_encode($value), auth()->id()]
                );
            }
        }, __('The settings were saved.'));
    }

    public function requestSenderId(): void
    {
        $this->step('request_sms_sender_id', [trim($this->sender_id)], trim($this->sender_id) === ''
            ? __('The church\'s own sender ID was removed.')
            : __('The sender ID was sent to the platform for approval. Until then messages go out under the platform\'s name.'));
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.settings.church', [
            'status' => json_decode((string) $db->scalar('select church_setup_status()'), true),
            'church' => $db->table('churches as c')->leftJoin('organizations as o', 'o.id', '=', 'c.conference_id')
                ->where('c.id', $this->churchId())->select('c.code', 'c.currency_code', 'c.timezone', 'c.country_code', 'o.name as conference')->first(),
            // who at the conference reads this church's totals (part 43)
            'conferenceUsers' => $db->select('select * from church_conference_users()'),
            'subscriptions' => $db->table('v_church_subscriptions')->where('church_id', $this->churchId())
                ->whereNotIn('status', ['cancelled', 'expired'])->orderBy('service_code')->get(),
            'credit' => $db->selectOne('select * from sms_credit_status()'),
            'whatsappCredit' => $db->selectOne('select * from whatsapp_credit_status()'),
            'platformWhatsappThreshold' => (int) ($db->scalar("select value #>> '{}' from platform_settings where key = 'whatsapp.low_credit_threshold'") ?? 100),
            'sender' => $db->table('church_sms_sender_ids')->first(),
            'platformSender' => $db->scalar("select value #>> '{}' from platform_settings where key = 'sms.default_sender_id'"),
            'fiscalYears' => $db->table('fiscal_years')->orderByDesc('start_date')->limit(3)->get(['name', 'start_date', 'end_date', 'status']),
        ]);
    }
}
