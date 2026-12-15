<?php

namespace App\Livewire\People;

use App\Livewire\Concerns\StaffScreen;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Receipt messages by SMS, switched on or off for many people at once:
 * everyone, the members, or the people of some groups. One person's choice is
 * on their own page.
 *
 * Who changes and who stays as they are is the database's answer
 * (receipt_sms_preview, set_receipt_sms_for_many: part 52). Nothing is sent.
 */
#[Layout('layouts.app')]
#[Title('Receipt SMS for many people')]
class ReceiptSms extends Component
{
    use StaffScreen;

    public const PERMISSION = 'members.manage|notifications.manage';

    /** "on" or "off" */
    public string $turn = 'on';

    /** "everyone", "members" or "groups" */
    public string $who = 'members';

    /** @var list<string> */
    public array $groupIds = [];

    /** Also people for whom it was switched off before. */
    public bool $includeSwitchedOff = false;

    public function updated(): void
    {
        $this->notice = null;
        $this->resetErrorBag();
    }

    /** What the database's two functions are asked with. */
    private function choice(): array
    {
        return [
            $this->turn === 'off' ? 'false' : 'true',
            $this->who,
            '{'.implode(',', array_filter($this->groupIds, Str::isUuid(...))).'}',
            $this->includeSwitchedOff ? 'true' : 'false',
        ];
    }

    public function save(): void
    {
        $changed = $this->step('set_receipt_sms_for_many', $this->choice());

        if ($changed !== null) {
            $this->notice = $this->turn === 'off'
                ? trans_choice('Receipt messages by SMS are now off for :count person.|Receipt messages by SMS are now off for :count people.', (int) $changed, ['count' => number_format((int) $changed)])
                : trans_choice('Receipt messages by SMS are now on for :count person. It holds for receipts issued from now on.|Receipt messages by SMS are now on for :count people. It holds for receipts issued from now on.', (int) $changed, ['count' => number_format((int) $changed)]);
        }
    }

    public function render()
    {
        $db = $this->db();

        return view('livewire.people.receipt-sms', [
            'preview' => $this->who === 'groups' && array_filter($this->groupIds, Str::isUuid(...)) === []
                ? null
                : $db->selectOne('select * from receipt_sms_preview(?, ?, ?::uuid[], ?)', $this->choice()),
            'hasService' => (bool) $db->scalar("select church_has_service(current_church_id(), 'sms')"),
            'counts' => $db->selectOne(
                "select count(*) as people, count(*) filter (where exists (
                     select 1 from notification_preferences np
                      where np.church_id = p.church_id and np.person_id = p.id and np.channel = 'sms'
                        and np.event_type = 'receipt_issued' and np.enabled)) as switched_on
                   from people p where p.is_active"
            ),
            'groups' => $db->table('groups as g')->join('group_types as t', 't.id', '=', 'g.group_type_id')
                ->where('g.is_active', true)->orderBy('t.sort_order')->orderBy('t.name')->orderBy('g.name')
                ->get(['g.id', 'g.name', 't.name as type_name'])->groupBy('type_name'),
        ]);
    }
}
