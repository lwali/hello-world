<?php

namespace App\Livewire\Messages;

use App\Livewire\Concerns\StaffScreen;
use App\Messaging\PhoneList;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * An SMS to many people: write the wording, choose groups or load a list of
 * names and phones from a spreadsheet, read what sending would do, then send.
 *
 * Who gets the message, who is left out and why, what it costs in SMS units
 * and whether the church can afford it are all the database's answers
 * (bulk_sms_preview, send_bulk_sms: part 33). The screen reads the spreadsheet
 * and shows them. The message sender takes it from there.
 */
#[Layout('layouts.app')]
#[Title('SMS to many people')]
class BulkSms extends Component
{
    use StaffScreen, WithFileUploads;

    public const PERMISSION = 'sms.bulk';

    public string $body = '';

    /** @var list<string> */
    public array $groupIds = [];

    public $file = null;

    /** The message whose recipients are shown. */
    public ?string $open = null;

    /** The list as read from the file, for this request only. */
    private ?array $list = null;

    public function updatedFile(): void
    {
        $this->resetErrorBag('file');

        if ($this->file === null) {
            return;
        }

        $this->validate(['file' => 'file|max:10240|extensions:xlsx,csv'], [
            'file.extensions' => __('Choose an Excel file (.xlsx) or a CSV file.'),
            'file.max' => __('The file is larger than 10 MB.'),
        ]);

        $this->rows();
    }

    public function removeFile(): void
    {
        $this->file = null;
        $this->resetErrorBag('file');
    }

    /** @return list<array{name: string, phone: string}> the rows of the loaded list; none when there is no list or it cannot be read */
    private function rows(): array
    {
        if ($this->file === null) {
            return [];
        }

        if ($this->list !== null) {
            return $this->list;
        }

        try {
            $read = PhoneList::read($this->file->getRealPath(), $this->file->getClientOriginalExtension());
        } catch (\Throwable $e) {
            report($e);
            $read = ['rows' => [], 'problem' => __('The file could not be read. Save it as an Excel workbook (.xlsx) and try again.')];
        }

        if ($read['problem'] !== null) {
            $this->addError('file', $read['problem']);
        }

        return $this->list = $read['rows'];
    }

    private function groups(): string
    {
        return '{'.implode(',', array_filter($this->groupIds, Str::isUuid(...))).'}';
    }

    /** What sending would do, by the database; null until there is wording and someone to send to. */
    private function preview(): ?object
    {
        $rows = $this->rows();

        if (trim($this->body) === '' || ($rows === [] && $this->groups() === '{}')) {
            return null;
        }

        $preview = $this->db()->selectOne(
            'select * from bulk_sms_preview(?, ?::uuid[], ?::jsonb)', [trim($this->body), $this->groups(), json_encode($rows)]
        );
        $preview->sample = json_decode($preview->sample);

        return $preview;
    }

    public function send(): void
    {
        $this->validate(['body' => 'required|string|max:154'], [
            'body.required' => __('Write the message to send.'),
            'body.max' => __('The message is longer than 154 characters.'),
        ]);

        $id = $this->step('send_bulk_sms', [
            'p_body' => trim($this->body), 'p_group_ids' => $this->groups(), 'p_list' => json_encode($this->rows()),
            'p_list_name' => $this->file?->getClientOriginalName(),
        ]);

        if ($id !== null) {
            $count = (int) $this->db()->table('bulk_sms')->where('id', $id)->value('recipient_count');
            $this->notice = trans_choice('The message is on its way to :count person.|The message is on its way to :count people.', $count, ['count' => number_format($count)]);
            $this->reset('body', 'groupIds', 'file');
            $this->open = (string) $id;
        }
    }

    public function stop(string $id): void
    {
        $stopped = $this->step('cancel_bulk_sms', [$id]);

        if ($stopped !== null) {
            $this->notice = trans_choice(':count SMS that had not gone out was stopped.|:count SMS that had not gone out were stopped.', (int) $stopped, ['count' => number_format((int) $stopped)]);
        }
    }

    public function show(string $id): void
    {
        $this->open = $this->open === $id ? null : $id;
    }

    public function render()
    {
        $db = $this->db();
        $credit = $db->selectOne('select * from sms_credit_status()');
        $rows = $this->rows();

        return view('livewire.messages.bulk-sms', [
            'groups' => $db->table('groups as g')->join('group_types as t', 't.id', '=', 'g.group_type_id')
                ->where('g.is_active', true)
                ->selectRaw('g.id, g.name, t.name as type_name,
                    (select count(distinct m.person_id) from group_memberships m join people p on p.id = m.person_id and p.is_active
                      where m.group_id = g.id and m.start_date <= church_today() and (m.end_date is null or m.end_date >= church_today())) as people')
                ->orderBy('t.sort_order')->orderBy('t.name')->orderBy('g.name')->get()->groupBy('type_name'),
            'listRows' => count($rows),
            'preview' => $this->preview(),
            'balance' => (int) ($credit->balance ?? 0),
            'waitingUnits' => (int) $db->scalar('select bulk_sms_units_waiting()'),
            'hasService' => (bool) $db->scalar("select church_has_service(current_church_id(), 'sms', church_today())"),
            'senderId' => $db->scalar('select sms_sender_id_for(current_church_id())'),
            'sent' => $db->table('v_bulk_sms')->orderByDesc('created_at')->limit(30)->get()
                ->each(fn ($message) => $message->left_out = (array) json_decode($message->left_out)),
            'recipients' => $this->open && Str::isUuid($this->open)
                ? $db->table('bulk_sms_recipients')->where('bulk_sms_id', $this->open)->orderBy('name')->orderBy('phone')->limit(500)->get()
                : collect(),
            'tz' => $this->timezone(),
        ]);
    }
}
