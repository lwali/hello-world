<?php

namespace App\Livewire\People;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use App\Support\Phone;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One person: their details, family, household, groups, membership history and
 * who is told when they give. Everyone with "view members" may read it; the
 * changes need "manage members", which the database checks again.
 */
#[Layout('layouts.app')]
class Show extends Component
{
    use PicksPeople, StaffScreen;

    public const PERMISSION = 'members.view';

    /** Set when the page opens; the browser cannot change it. */
    #[Locked]
    public string $personId;

    /** Which small form is open: link, household, group, event, correct, or a marriage id being ended. */
    public ?string $open = null;

    // link a person
    public string $linkAs = 'parent';

    public string $parentType = 'biological';

    public string $marriageDate = '';

    public string $toldRelationship = 'parent';

    public string $outsideName = '';

    public string $outsidePhone = '';

    /** How someone told about this person's giving is written to: sms or whatsapp. */
    public string $toldChannel = 'sms';

    /** How this person's own receipt messages come: channel => chosen (the "messages" form). */
    public array $receiptBy = [];

    // end a marriage
    public string $endDate = '';

    public string $endReason = 'death';

    // household
    public string $householdId = '';

    public string $newHousehold = '';

    public string $householdRole = 'other';

    // group
    public string $groupId = '';

    public string $groupRoleId = '';

    public string $termLabel = '';

    // membership event
    public string $eventType = 'baptism';

    public string $eventDate = '';

    public string $eventPlace = '';

    public string $eventBy = '';

    public string $eventOtherChurch = '';

    public string $eventReason = '';

    // correct a status entered by mistake
    public string $correctTo = 'member';

    public string $correctReason = '';

    public function mount(string $person): void
    {
        abort_unless(Str::isUuid($person), 404);
        abort_unless($this->db()->table('people')->where('id', $person)->exists(), 404);
        $this->personId = $person;
    }

    public function show(?string $form): void
    {
        $this->open = $this->open === $form ? null : $form;
        $this->unpick();
        $this->resetErrorBag();
        $this->notice = null;

        if ($this->open === 'messages') {
            $this->receiptBy = [];
            foreach ($this->receiptMessages() as $choice) {
                $this->receiptBy[$choice->channel] = (bool) $choice->enabled;
            }
        }
    }

    /** The database's answer: each channel, whether it is chosen, where it would go, whether the church sends on it. */
    private function receiptMessages(): array
    {
        return $this->db()->select('select * from receipt_message_choices(?)', [$this->personId]);
    }

    /** The person's own receipt messages: the database's set_receipt_messages (part 41). */
    public function saveMessages(): void
    {
        $chosen = array_keys(array_filter($this->receiptBy));
        abort_unless(array_diff($chosen, array_keys(Labels::CHANNEL)) === [], 404);

        if ($this->step('set_receipt_messages', [$this->personId, '{'.implode(',', $chosen).'}'], __('Saved. It holds for receipts issued from now on.')) !== null) {
            $this->open = null;
        }
    }

    private function today(): string
    {
        return (string) $this->db()->scalar('select church_today()');
    }

    // ---- family and contacts -------------------------------------------------

    public function link(): void
    {
        $outside = $this->linkAs === 'told' && $this->pickedId === null;

        if ($outside) {
            $this->validate(['outsideName' => 'required|string|max:120', 'outsidePhone' => 'required|string|max:30'],
                attributes: ['outsideName' => 'name', 'outsidePhone' => 'phone number']);
        } elseif ($this->pickedId === null) {
            $this->addError('find', __('Choose a person first.'));

            return;
        }

        $this->validate([
            'linkAs' => [Rule::in(['parent', 'child', 'spouse', 'told'])],
            'parentType' => [Rule::in(array_keys(Labels::PARENT_CHILD))],
            'marriageDate' => 'nullable|date',
            'toldRelationship' => [Rule::in(array_keys(Labels::CONTACT_RELATIONSHIP))],
            'toldChannel' => [Rule::in(['sms', 'whatsapp'])],
        ]);

        $church = $this->churchId();
        $other = $this->pickedId;

        $done = $this->attempt(function () use ($church, $other, $outside) {
            $db = $this->db();

            match ($this->linkAs) {
                'parent' => $db->table('parent_child')->insert([
                    'church_id' => $church, 'parent_id' => $other, 'child_id' => $this->personId, 'relationship_type' => $this->parentType,
                ]),
                'child' => $db->table('parent_child')->insert([
                    'church_id' => $church, 'parent_id' => $this->personId, 'child_id' => $other, 'relationship_type' => $this->parentType,
                ]),
                'spouse' => $db->table('marriages')->insert([
                    'church_id' => $church, 'spouse_a_id' => $this->personId, 'spouse_b_id' => $other,
                    'marriage_date' => $this->marriageDate ?: null,
                ]),
                'told' => $db->table('notification_contacts')->insert([
                    'church_id' => $church, 'subject_person_id' => $this->personId,
                    'recipient_person_id' => $outside ? null : $other,
                    'recipient_name' => $outside ? trim($this->outsideName) : null,
                    'address' => $outside ? Phone::normalize($this->outsidePhone, $this->country()) : null,
                    'relationship' => $this->toldRelationship, 'channel' => $this->toldChannel,
                ]),
            };

            if ($this->linkAs === 'spouse') {
                $db->table('people')->whereIn('id', [$this->personId, $other])
                    ->where(fn ($q) => $q->whereNull('marital_status')->orWhere('marital_status', 'single'))
                    ->update(['marital_status' => 'married']);
            }
        }, 'Saved.');

        if ($done) {
            $this->reset('open', 'marriageDate', 'outsideName', 'outsidePhone');
            $this->unpick();
        }
    }

    private function country(): string
    {
        return $this->db()->table('churches')->where('id', $this->churchId())->value('country_code') ?: 'TZ';
    }

    public function unlinkParent(string $parentId, string $childId): void
    {
        abort_unless(in_array($this->personId, [$parentId, $childId], true), 404);

        $this->attempt(fn () => $this->db()->table('parent_child')
            ->where('parent_id', $parentId)->where('child_id', $childId)->delete(), __('The link was removed.'));
    }

    public function endMarriage(string $marriageId): void
    {
        $this->validate([
            'endDate' => 'required|date|before_or_equal:today',
            'endReason' => [Rule::in(array_keys(Labels::MARRIAGE_END))],
        ], attributes: ['endDate' => 'date']);

        $done = $this->attempt(fn () => $this->marriage($marriageId)
            ->update(['end_date' => $this->endDate, 'end_reason' => $this->endReason]), __('The marriage was marked as ended.'));

        if ($done) {
            $this->reset('open', 'endDate');
        }
    }

    /** A marriage entered by mistake. */
    public function removeMarriage(string $marriageId): void
    {
        $this->attempt(fn () => $this->marriage($marriageId)->delete(), __('The marriage was removed.'));
    }

    private function marriage(string $marriageId)
    {
        return $this->db()->table('marriages')->where('id', $marriageId)
            ->where(fn ($q) => $q->where('spouse_a_id', $this->personId)->orWhere('spouse_b_id', $this->personId));
    }

    public function removeContact(string $contactId): void
    {
        $this->attempt(fn () => $this->db()->table('notification_contacts')
            ->where('id', $contactId)->where('subject_person_id', $this->personId)->delete(), __('They will no longer be told.'));
    }

    // ---- household -----------------------------------------------------------

    public function setHousehold(): void
    {
        $this->validate([
            'householdRole' => [Rule::in(array_keys(Labels::HOUSEHOLD_ROLE))],
            'newHousehold' => 'required_without:householdId|nullable|string|max:120',
        ], messages: ['newHousehold.required_without' => __('Choose a household or name a new one.')]);

        $church = $this->churchId();
        $today = $this->today();

        $done = $this->attempt(function () use ($church, $today) {
            $db = $this->db();
            $household = $this->householdId ?: $db->table('households')->insertGetId([
                'church_id' => $church, 'name' => trim($this->newHousehold),
                'head_person_id' => $this->householdRole === 'head' ? $this->personId : null,
            ]);

            // a person has one main household: leave the present one first
            $db->table('household_members')->where('person_id', $this->personId)->whereNull('end_date')
                ->where('household_id', '<>', $household)->update(['end_date' => $today]);

            $db->table('household_members')->updateOrInsert(
                ['church_id' => $church, 'household_id' => $household, 'person_id' => $this->personId],
                ['role' => $this->householdRole, 'is_primary' => true, 'end_date' => null],
            );

            if ($this->householdRole === 'head') {
                $db->table('households')->where('id', $household)->update(['head_person_id' => $this->personId]);
            }
        }, __('The household was set.'));

        if ($done) {
            $this->reset('open', 'householdId', 'newHousehold');
        }
    }

    public function leaveHousehold(string $householdId): void
    {
        $today = $this->today();

        $this->attempt(function () use ($householdId, $today) {
            $this->db()->table('household_members')->where('household_id', $householdId)
                ->where('person_id', $this->personId)->update(['end_date' => $today]);
            $this->db()->table('households')->where('id', $householdId)
                ->where('head_person_id', $this->personId)->update(['head_person_id' => null]);
        }, __('They were taken out of the household.'));
    }

    // ---- groups --------------------------------------------------------------

    public function joinGroup(): void
    {
        $this->validate(['groupId' => 'required|uuid', 'groupRoleId' => 'required|uuid', 'termLabel' => 'nullable|string|max:30'],
            attributes: ['groupId' => 'group', 'groupRoleId' => 'role']);

        $done = $this->attempt(fn () => $this->db()->table('group_memberships')->insert([
            'church_id' => $this->churchId(), 'group_id' => $this->groupId, 'person_id' => $this->personId,
            'role_id' => $this->groupRoleId, 'term_label' => trim($this->termLabel) ?: null, 'start_date' => $this->today(),
        ]), __('They were placed in the group.'));

        if ($done) {
            $this->reset('open', 'groupId', 'termLabel');
        }
    }

    public function leaveGroup(string $membershipId): void
    {
        $today = $this->today();

        $this->attempt(fn () => $this->db()->table('group_memberships')->where('id', $membershipId)
            ->where('person_id', $this->personId)->update(['end_date' => $today]), __('They were taken out of the group.'));
    }

    // ---- membership ----------------------------------------------------------

    /** The event sets the status: that rule is the database's (part 20). */
    public function recordEvent(): void
    {
        $this->validate([
            'eventType' => [Rule::in(array_keys(Labels::MEMBERSHIP_EVENT))],
            'eventDate' => 'required|date|before_or_equal:today',
        ], attributes: ['eventDate' => 'date']);

        $done = $this->attempt(fn () => $this->db()->table('membership_events')->insert($this->clean([
            'church_id' => $this->churchId(), 'person_id' => $this->personId,
            'event_type' => $this->eventType, 'event_date' => $this->eventDate,
            'place' => $this->eventPlace, 'officiated_by' => $this->eventBy,
            'other_church_name' => $this->eventOtherChurch, 'reason' => $this->eventReason,
        ])), __('The membership event was recorded.'));

        if ($done) {
            $this->reset('open', 'eventDate', 'eventPlace', 'eventBy', 'eventOtherChurch', 'eventReason');
        }
    }

    public function correctStatus(): void
    {
        if ($this->step('correct_membership_status', [$this->personId, $this->correctTo, $this->correctReason], __('The status was corrected.')) !== null) {
            $this->reset('open', 'correctReason');
        }
    }

    /** A visitor a teller added at the desk has been checked: the database's confirm_person (part 25). */
    public function confirm(): void
    {
        $this->step('confirm_person', [$this->personId], __('The person was confirmed.'));
    }

    public function archive(bool $archived): void
    {
        $this->attempt(fn () => $this->db()->table('people')->where('id', $this->personId)
            ->update(['is_archived' => $archived]), $archived ? __('The person was archived.') : __('The person was brought back.'));
    }

    public function render()
    {
        $db = $this->db();
        $id = $this->personId;
        $person = $db->table('people')->where('id', $id)->first();
        abort_if($person === null, 404);

        $name = "concat_ws(' ', o.first_name, nullif(btrim(o.middle_name), ''), o.last_name) as name";

        return view('livewire.people.show', [
            'person' => $person,
            'canManage' => $this->allowed('members.manage'),
            'canSeeGiving' => $this->allowed('receipts.view'),
            'addedBy' => $person->is_provisional ? $db->table('users')->where('id', $person->provisional_by)->value('full_name') : null,
            'parents' => $db->table('parent_child as pc')->join('people as o', 'o.id', '=', 'pc.parent_id')
                ->where('pc.child_id', $id)->selectRaw("o.id, {$name}, pc.relationship_type")->orderBy('o.date_of_birth')->get(),
            'children' => $db->table('parent_child as pc')->join('people as o', 'o.id', '=', 'pc.child_id')
                ->where('pc.parent_id', $id)->selectRaw("o.id, {$name}, pc.relationship_type, o.date_of_birth")->orderBy('o.date_of_birth')->get(),
            'siblings' => $db->table('v_siblings as s')->join('people as o', 'o.id', '=', 's.sibling_id')
                ->where('s.person_id', $id)->selectRaw("o.id, {$name}")->orderBy('o.date_of_birth')->get(),
            'marriages' => $db->table('marriages as m')
                ->join('people as o', fn ($join) => $join->on('o.church_id', '=', 'm.church_id')
                    ->whereRaw('o.id = case when m.spouse_a_id = ? then m.spouse_b_id else m.spouse_a_id end', [$id]))
                ->where(fn ($q) => $q->where('m.spouse_a_id', $id)->orWhere('m.spouse_b_id', $id))
                ->selectRaw("m.id, o.id as spouse_id, {$name}, m.marriage_date, m.end_date, m.end_reason")
                ->orderByRaw('m.end_date is not null, m.marriage_date')->get(),
            'households' => $db->table('household_members as hm')->join('households as h', 'h.id', '=', 'hm.household_id')
                ->where('hm.person_id', $id)->whereNull('hm.end_date')
                ->select('h.id', 'h.name', 'hm.role')->get(),
            'memberships' => $db->table('group_memberships as gm')
                ->join('groups as g', 'g.id', '=', 'gm.group_id')->join('group_roles as r', 'r.id', '=', 'gm.role_id')
                ->where('gm.person_id', $id)->whereNull('gm.end_date')
                ->select('gm.id', 'g.id as group_id', 'g.name as group_name', 'r.name as role_name', 'gm.term_label', 'gm.start_date')
                ->orderBy('g.name')->get(),
            'events' => $db->table('membership_events as e')->leftJoin('users as u', 'u.id', '=', 'e.recorded_by')
                ->where('e.person_id', $id)->select('e.*', 'u.full_name as recorded_by_name')
                ->orderByDesc('e.event_date')->orderByDesc('e.created_at')->get(),
            'contacts' => $db->table('notification_contacts as c')->leftJoin('people as o', 'o.id', '=', 'c.recipient_person_id')
                ->where('c.subject_person_id', $id)->where('c.is_active', true)
                ->selectRaw("c.id, c.relationship, c.channel, c.recipient_person_id, coalesce({$this->nameSql()}, c.recipient_name) as name, coalesce(c.address, o.phone_mobile) as address")
                ->get(),
            'receiptMessages' => $this->receiptMessages(),
            'allHouseholds' => $this->open === 'household' ? $db->table('households')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all() : [],
            'allGroups' => $this->open === 'group' ? $db->table('groups')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all() : [],
            'groupRoles' => $this->open === 'group' ? $db->table('group_roles')->orderBy('sort_order')->pluck('name', 'id')->all() : [],
        ])->title(Labels::name($person));
    }

    private function nameSql(): string
    {
        return "nullif(concat_ws(' ', o.first_name, nullif(btrim(o.middle_name), ''), o.last_name), '')";
    }
}
