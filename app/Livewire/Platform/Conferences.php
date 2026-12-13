<?php

namespace App\Livewire\Platform;

use App\Auth\Invitations;
use App\Database\Write;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Labels;
use App\Support\Phone;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Platform admin: the conferences above the churches, and the people named to
 * read each conference's reports across its churches. Naming a person and
 * ending their access are database steps that check the platform admin
 * themselves (add_organization_user, end_organization_user, part 43). A person
 * with no login yet gets one, and sets their own password through the link.
 */
#[Layout('layouts.app')]
#[Title('Conferences and their users')]
class Conferences extends Component
{
    use StaffScreen;

    public const PLATFORM = true;

    public string $newName = '';

    public string $newShortName = '';

    public string $newLevel = 'conference';

    /** The conference a new district belongs to. */
    public string $newParent = '';

    /** @var array<string, string> district id => the church chosen to be put in it */
    public array $churchFor = [];

    public string $conferenceId = '';

    public string $username = '';

    public string $fullName = '';

    public string $email = '';

    public string $phone = '';

    /** @var ?array the link just made, for the platform admin to pass on */
    public ?array $link = null;

    public function addConference(): void
    {
        $this->validate([
            'newName' => 'required|string|max:150', 'newShortName' => 'nullable|string|max:20',
            'newLevel' => [Rule::in(array_keys(Labels::ORGANIZATION_LEVEL))],
            'newParent' => [Rule::requiredIf($this->newLevel === 'district'), 'nullable', 'uuid'],
        ], ['newParent.required' => __('Choose the conference the district belongs to.')], ['newName' => 'name', 'newShortName' => 'short name']);

        $added = $this->step('save_organization', [
            trim($this->newName), $this->newLevel, trim($this->newShortName) ?: null, $this->newLevel === 'district' ? $this->newParent : null,
        ], $this->newLevel === 'district' ? __('The district was added. Put its churches in it next.') : __('The conference was added.'));

        if ($added !== null) {
            $this->reset('newName', 'newShortName', 'newParent');
        }
    }

    /** Put the church chosen on a district's card in that district. */
    public function putInDistrict(string $districtId): void
    {
        $this->resetErrorBag();
        $churchId = (string) ($this->churchFor[$districtId] ?? '');
        if ($churchId === '') {
            $this->addError("churchFor.$districtId", __('Choose a church.'));

            return;
        }
        if ($this->step('set_church_district', [$churchId, $districtId], __('The church is in the district.')) !== null) {
            $this->churchFor = [];
        }
    }

    public function takeOutOfDistrict(string $churchId): void
    {
        $this->step('set_church_district', [$churchId, null], __('The church was taken out of the district.'));
    }

    public function addUser(Invitations $invitations): void
    {
        $this->link = null;
        $this->validate([
            'conferenceId' => 'required|uuid',
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
            'fullName' => 'nullable|string|max:120',
            'email' => 'nullable|email',
            'phone' => 'nullable|string|max:30',
        ], ['username.regex' => __('A username is letters, digits, dots, hyphens and underscores, with no spaces.')],
            ['conferenceId' => 'conference', 'fullName' => 'name']);

        $db = $this->db();
        $user = $db->table('users')->where('username', trim($this->username))->first();

        if (! $user && trim($this->fullName) === '') {
            $this->addError('fullName', __('No login has that username yet. Give the person\'s name to create it.'));

            return;
        }

        $done = $this->attempt(function () use ($db, &$user) {
            if (! $user) {
                $id = $db->table('users')->insertGetId($this->clean([
                    'username' => $this->username, 'full_name' => $this->fullName, 'email' => $this->email,
                    'phone' => Phone::normalize($this->phone, 'TZ'),
                ]));
                $user = $db->table('users')->where('id', $id)->first();
            }
            $db->select('select add_organization_user(?, ?)', [$this->conferenceId, $user->id]);
        }, __('The conference user was added.'));

        if (! $done) {
            return;
        }

        $this->reset('username', 'fullName', 'email', 'phone');

        if ($user->password_hash === null) {
            $this->passLink($invitations, $user);
        } else {
            $this->notice = __(':name already has a login and signs in with the password they already use. They now see the conference\'s reports.', ['name' => $user->full_name]);
        }
    }

    public function endAccess(string $organizationId, string $userId): void
    {
        $this->link = null;
        $this->step('end_organization_user', [$organizationId, $userId], __('The person no longer sees the conference\'s reports.'));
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

    public function render()
    {
        $db = $this->db();
        $users = $db->table('organization_users as ou')->join('users as u', 'u.id', '=', 'ou.user_id')
            ->where('ou.is_active', true)->orderBy('u.full_name')
            ->selectRaw('ou.organization_id, u.id, u.full_name, u.username, u.email, u.last_login_at, u.is_active, ou.granted_at, u.password_hash is not null as has_password')
            ->get()->groupBy('organization_id');

        $organizations = $db->table('organizations as o')->leftJoin('organizations as p', 'p.id', '=', 'o.parent_id')
            ->selectRaw('o.id, o.name, o.short_name, o.level, o.is_active, o.parent_id, p.name as parent_name')
            ->orderByRaw("o.level = 'district', coalesce(p.name, o.name), o.name")->get();
        $churches = $db->table('churches')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'conference_id', 'district_id']);

        foreach ($organizations as $organization) {
            $organization->churches = $organization->level === 'district'
                ? $churches->where('district_id', $organization->id)->values()
                : $churches->where('conference_id', $organization->id)->values();
            // a district takes churches of its own conference that are in no district yet
            $organization->free = $organization->level === 'district'
                ? $churches->where('conference_id', $organization->parent_id)->whereNull('district_id')->pluck('name', 'id')->all()
                : [];
        }

        return view('livewire.platform.conferences', [
            'organizations' => $organizations,
            'users' => $users,
            'choices' => $organizations->where('is_active', true)->mapWithKeys(fn ($o) => [
                $o->id => $o->level === 'district' ? __(':district (district of :conference)', ['district' => $o->name, 'conference' => $o->parent_name]) : $o->name,
            ])->all(),
            'parents' => $organizations->where('is_active', true)->where('level', '<>', 'district')->pluck('name', 'id')->all(),
        ]);
    }
}
