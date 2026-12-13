<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's own wording for receipt messages. The built-in wording is used
 * until the church writes its own; a change affects new messages only, since
 * every message keeps the text it was created with.
 */
#[Layout('layouts.app')]
#[Title('Message wording')]
class Messages extends Component
{
    use StaffScreen;

    public const PERMISSION = 'notifications.templates';

    /** What the database fills in ({{name}} in the wording). */
    public const FIELDS = [
        'church_name' => 'Mikocheni SDA', 'giver_name' => 'Grace Mushi', 'recipient_name' => 'Juma Mushi',
        'receipt_number' => 'R-2026-000123', 'date' => '12/12/2026', 'currency' => 'TZS', 'total' => '50,000.00',
        'lines' => 'Zaka 25,000.00, Sadaka 25,000.00',
    ];

    /** The wording being changed: event|channel|language|audience. */
    public ?string $editing = null;

    public string $subject = '';

    public string $body = '';

    private function parts(string $key): array
    {
        $parts = explode('|', $key);
        abort_unless(count($parts) === 4 && isset(Labels::MESSAGE_EVENT[$parts[0]], Labels::CHANNEL[$parts[1]], Labels::LANGUAGE[$parts[2]], Labels::MESSAGE_AUDIENCE[$parts[3]]), 404);

        return ['event_type' => $parts[0], 'channel' => $parts[1], 'language' => $parts[2], 'audience' => $parts[3]];
    }

    /** @return array<string, object> the wordings by event|channel|language|audience, the church's own over the built-in */
    private function wordings(): array
    {
        $rows = [];

        foreach ($this->db()->table('notification_templates')->whereIn('event_type', array_keys(Labels::MESSAGE_EVENT))
            ->orderByRaw('church_id is not null')->get() as $row) {
            $key = "{$row->event_type}|{$row->channel}|{$row->language}|{$row->audience}";
            $rows[$key] ??= (object) (['key' => $key, 'builtin' => null, 'own' => null] + $this->parts($key));
            $rows[$key]->{$row->church_id === null ? 'builtin' : 'own'} = $row;
        }

        ksort($rows);

        return $rows;
    }

    public function edit(string $key): void
    {
        $this->resetErrorBag();
        $this->notice = null;

        if ($this->editing === $key) {
            $this->editing = null;

            return;
        }

        $wording = $this->wordings()[$key] ?? null;
        abort_if($wording === null, 404);
        $current = $wording->own ?? $wording->builtin;
        $this->editing = $key;
        $this->subject = (string) $current->subject;
        $this->body = str_replace('\n', "\n", (string) $current->body);
    }

    public function save(): void
    {
        $parts = $this->parts((string) $this->editing);
        $this->validate([
            'body' => 'required|string|max:1000',
            'subject' => [$parts['channel'] === 'email' ? 'required' : 'nullable', 'string', 'max:200'],
        ], attributes: ['body' => 'wording']);

        // quick feedback: a name the database does not fill in would go out as it is typed
        preg_match_all('/\{\{\s*([^}]*?)\s*\}\}/', $this->subject.' '.$this->body, $found);
        $unknown = array_diff(array_unique($found[1]), array_keys(self::FIELDS));

        if ($unknown) {
            $this->addError('body', __('The database does not fill in :names. Use only the names listed below, written exactly so.', ['names' => '{{'.implode('}}, {{', $unknown).'}}']));

            return;
        }

        if ($this->attempt(fn () => $this->db()->table('notification_templates')->updateOrInsert(
            ['church_id' => $this->churchId()] + $parts,
            ['subject' => trim($this->subject) ?: null, 'body' => trim($this->body), 'is_active' => true],
        ), __('The wording was saved. It is used for messages written from now on.'))) {
            $this->editing = null;
        }
    }

    /** Go back to the built-in wording. */
    public function remove(string $key): void
    {
        $parts = $this->parts($key);

        if ($this->attempt(fn () => $this->db()->table('notification_templates')->where('church_id', $this->churchId())->where($parts)->delete(),
            __('The church\'s own wording was removed. The built-in wording is used again.'))) {
            $this->editing = null;
        }
    }

    public function render()
    {
        $preview = strtr(preg_replace('/\{\{\s*(\w+)\s*\}\}/', '{{$1}}', $this->body) ?? '',
            array_combine(array_map(fn ($name) => '{{'.$name.'}}', array_keys(self::FIELDS)), array_values(self::FIELDS)));

        return view('livewire.settings.messages', [
            'wordings' => $this->wordings(),
            'preview' => $preview,
            'smsParts' => $this->editing && str_contains($this->editing, '|sms|') && $preview !== ''
                ? (int) $this->db()->scalar('select sms_parts(?)', [$preview]) : null,
            // the platform's approved WhatsApp wordings, shown when the church has that service
            'whatsapp' => $this->db()->scalar("select church_has_service(current_church_id(), 'whatsapp')")
                ? $this->db()->table('whatsapp_templates')->where('status', 'approved')->orderBy('event_type')->orderBy('audience')->orderBy('language')->get()
                : collect(),
            'sendMode' => json_decode((string) $this->db()->table('church_settings')->where('key', 'notifications.send_mode')->value('value'), true),
        ]);
    }
}
