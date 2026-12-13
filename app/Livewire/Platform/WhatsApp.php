<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\StaffScreen;
use App\Livewire\Settings\Messages;
use App\Messaging\Providers\WhatsAppCloudProvider;
use App\Support\Labels;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Platform admin: the WhatsApp wordings. WhatsApp lets a business start a
 * message only with a wording it approved beforehand, and every church sends
 * from the platform's one number, so the wordings are the platform's (part 41).
 *
 * Each wording is written here, registered by hand in Meta's WhatsApp Manager
 * exactly as "As registered with WhatsApp" shows it, and marked approved here
 * once WhatsApp has said yes. Only an approved wording is used. The screen
 * also sets how many message units a WhatsApp message uses and shows whether
 * this server is connected to WhatsApp.
 */
#[Layout('layouts.app')]
#[Title('WhatsApp wordings')]
class WhatsApp extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    public const STATUS = ['draft' => 'Draft', 'submitted' => 'Sent to WhatsApp', 'approved' => 'Approved', 'rejected' => 'Refused'];

    /** The wording being changed (its id). */
    public ?string $editing = null;

    public string $templateName = '';

    public string $languageCode = '';

    public string $body = '';

    public string $units = '';

    /** A wording whose state is being set, and the note that goes with it. */
    public ?string $marking = null;

    public string $status = 'approved';

    public string $note = '';

    public function mount(): void
    {
        $this->units = (string) $this->db()->scalar('select whatsapp_units()');
    }

    public function edit(string $id): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->marking = null;

        if ($this->editing === $id) {
            $this->editing = null;

            return;
        }

        $row = $this->db()->table('whatsapp_templates')->where('id', $id)->first();
        abort_if($row === null, 404);
        $this->editing = $id;
        $this->templateName = $row->template_name;
        $this->languageCode = $row->language_code;
        $this->body = $row->body;
    }

    public function save(): void
    {
        $row = $this->db()->table('whatsapp_templates')->where('id', (string) $this->editing)->first();
        abort_if($row === null, 404);

        $this->validate([
            'templateName' => 'required|string|max:100',
            'languageCode' => 'required|string|max:6',
            'body' => 'required|string|max:1024',
        ], attributes: ['templateName' => 'registered name', 'languageCode' => 'language at WhatsApp', 'body' => 'wording']);

        if ($this->step('save_whatsapp_template', [$row->event_type, $row->audience, $row->language, $this->templateName, $this->languageCode, $this->body],
            __('The wording was saved. If its text, name or language changed it is a draft again: register it with WhatsApp, then mark it approved.')) !== null) {
            $this->editing = null;
        }
    }

    public function mark(string $id): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->editing = null;
        $this->marking = $this->marking === $id ? null : $id;
        $this->note = '';
        $this->status = 'approved';
    }

    public function setStatus(): void
    {
        $this->validate(['status' => [Rule::in(array_keys(self::STATUS))], 'note' => 'nullable|string|max:300'], attributes: ['note' => 'note']);

        if ($this->step('set_whatsapp_template_status', [(string) $this->marking, $this->status, $this->note], __('The state of the wording was recorded.')) !== null) {
            $this->marking = null;
        }
    }

    public function saveUnits(): void
    {
        $this->validate(['units' => 'required|integer|min:1|max:20'], attributes: ['units' => 'units']);

        $this->step('set_whatsapp_units', [(int) $this->units], __('Saved. It holds for WhatsApp messages sent from now on.'));
    }

    public function render()
    {
        $db = $this->db();
        $rows = $db->table('whatsapp_templates')
            ->selectRaw('*, whatsapp_template_numbered(body) as numbered, whatsapp_template_fields(body)::text as fields')
            ->orderBy('event_type')->orderBy('audience')->orderBy('language')->get();

        foreach ($rows as $row) {
            // {a,b} as PostgreSQL writes a list of plain names
            $row->fields = array_values(array_filter(explode(',', trim((string) $row->fields, '{}'))));
            $row->examples = array_map(fn ($field) => Messages::FIELDS[$field] ?? $field, $row->fields);
        }

        $provider = (string) config('messaging.channels.whatsapp');

        return view('livewire.platform.whatsapp', [
            'rows' => $rows,
            'statuses' => self::STATUS,
            'events' => Labels::MESSAGE_EVENT,
            'provider' => $provider,
            'connection' => [
                ['what' => __('WhatsApp provider'), 'ok' => $provider === 'meta', 'found' => 'MESSAGING_WHATSAPP_PROVIDER='.$provider],
                ['what' => __('Access token and sending number'), 'ok' => WhatsAppCloudProvider::configured(),
                    'found' => WhatsAppCloudProvider::configured() ? __('Set') : __('WHATSAPP_TOKEN or WHATSAPP_PHONE_NUMBER_ID is not set')],
                ['what' => __('Delivery reports'), 'ok' => (bool) config('services.whatsapp.app_secret') && (bool) config('services.whatsapp.verify_token'),
                    'found' => config('services.whatsapp.app_secret') && config('services.whatsapp.verify_token') ? __('Set') : __('WHATSAPP_APP_SECRET or WHATSAPP_VERIFY_TOKEN is not set')],
            ],
            'webhook' => route('webhooks.whatsapp'),
            'onlyTo' => (array) config('messaging.whatsapp_only_to'),
            'subscribed' => (int) $db->scalar("select count(*) from churches c where church_has_service(c.id, 'whatsapp')"),
        ]);
    }
}
