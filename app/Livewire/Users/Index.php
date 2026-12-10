<?php

namespace App\Livewire\Users;

use App\Auth\Invitations;
use App\Database\Write;
use App\Exceptions\DatabaseRefusal;
use App\Livewire\Concerns\StaffScreen;
use App\Support\Phone;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The church's users: invite staff, give them roles, end their access.
 * A user sets their own password through the link; nobody types it for them.
 */
#[Layout('layouts.app')]
#[Title('Users and roles')]
class Index extends Component
{
    use StaffScreen;

    public const PERMISSION = 'users.manage';

    /** null: nothing open; 'new': the invitation form; otherwise the user being changed. */
    public ?string $editing = null;

    public string $full_name = '';

    public string $username = '';

    public string $email = '';

    public string $phone = '';

    /** @var list<string> role ids */
    public array $roleIds = [];

    /** The link to pass on, after an invitation. */
    public ?array $link = null;

    public function open(string $who): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->link = null;

        if ($this->editing === $who) {
            $this->editing = null;

            return;
        }

        $this->editing = $who;
        $this->reset('full_name', 'username', 'email', 'phone', 'roleIds');

        if ($who !== 'new') {
            $user = $this->member($who);
            $this->full_name = $user->full_name;
            $this->username = $user->username;
            $this->email = (string) $user->email;
            $this->phone = (string) $user->phone;
            $this->roleIds = $this->db()->table('church_user_roles')->where('user_id', $who)->pluck('role_id')->all();
        }
    }

    private function member(string $userId): object
    {
        $user = $this->db()->table('users as u')->join('church_users as cu', 'cu.user_id', '=', 'u.id')
            ->where('u.id', $userId)->select('u.*', 'cu.is_active as in_church')->first();
        abort_if($user === null, 404);

        return $user;
    }

    public function invite(Invitations $invitations): void
    {
        $this->validate([
            'full_name' => 'required|string|max:120',
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
            'email' => 'nullable|email',
            'phone' => 'nullable|string|max:30',
            'roleIds' => 'required|array|min:1',
        ], [
            'username.regex' => __('A username is letters, digits, dots, hyphens and underscores, with no spaces.'),
            'roleIds.required' => __('Choose at least one role.'),
        ], ['full_name' => 'name', 'roleIds' => 'roles']);

        $db = $this->db();
        $church = $this->churchId();
        $existing = $db->table('users')->where('username', trim($this->username))
            ->when(trim($this->email) !== '', fn ($q) => $q->orWhere('email', trim($this->email)))->first();

        if ($existing && $db->table('church_users')->where('user_id', $existing->id)->exists()) {
            $this->addError('username', "{$existing->full_name} ({$existing->username}) is already a user of this church.");

            return;
        }

        $userId = $existing->id ?? null;

        $done = $this->attempt(function () use ($db, $church, &$userId) {
            // a login that already serves another church is added as it is
            $userId ??= $db->table('users')->insertGetId($this->clean([
                'username' => $this->username, 'full_name' => $this->full_name, 'email' => $this->email,
                'phone' => Phone::normalize($this->phone, $db->table('churches')->where('id', $church)->value('country_code') ?: 'TZ'),
            ]));
            $db->table('church_users')->insert(['church_id' => $church, 'user_id' => $userId]);
            $this->syncRoles($userId);
        });

        if (! $done) {
            return;
        }

        $user = $db->table('users')->where('id', $userId)->first();

        if ($existing) {
            $this->notice = "{$user->full_name} already has a login ({$user->username}) and was added to this church with it. They sign in with the password they already use.";
        } else {
            $this->passLink($invitations, $user);
        }

        $this->editing = null;
    }

    public function save(): void
    {
        $userId = (string) $this->editing;
        $user = $this->member($userId);

        $this->validate([
            'full_name' => 'required|string|max:120',
            'email' => 'nullable|email',
            'roleIds' => 'required|array|min:1',
        ], ['roleIds.required' => __('Choose at least one role.')], ['full_name' => 'name', 'roleIds' => 'roles']);

        $details = $this->clean(['full_name' => $this->full_name, 'email' => $this->email,
            'phone' => Phone::normalize($this->phone, $this->db()->table('churches')->where('id', $this->churchId())->value('country_code') ?: 'TZ')]);
        $changed = array_filter($details, fn ($value, $key) => (string) $value !== (string) $user->{$key}, ARRAY_FILTER_USE_BOTH);

        $done = $this->attempt(function () use ($userId, $changed) {
            if ($changed !== []) {
                $this->db()->table('users')->where('id', $userId)->update($changed);
            }
            $this->syncRoles($userId);
        }, __('The changes were saved.'));

        if ($done) {
            $this->editing = null;
        }
    }

    private function syncRoles(string $userId): void
    {
        $db = $this->db();
        $wanted = $db->table('roles')->whereIn('id', $this->roleIds)->pluck('id')->all();
        $held = $db->table('church_user_roles')->where('user_id', $userId)->pluck('role_id')->all();

        foreach (array_diff($wanted, $held) as $roleId) {
            $db->table('church_user_roles')->insert([
                'church_id' => $this->churchId(), 'user_id' => $userId, 'role_id' => $roleId, 'granted_by' => auth()->id(),
            ]);
        }
        if ($remove = array_diff($held, $wanted)) {
            $db->table('church_user_roles')->where('user_id', $userId)->whereIn('role_id', $remove)->delete();
        }
    }

    public function setAccess(string $userId, bool $active): void
    {
        $this->attempt(fn () => $this->db()->table('church_users')->where('user_id', $userId)->update([
            'is_active' => $active,
            'end_date' => $active ? null : $this->db()->scalar('select church_today()'),
        ]), $active ? __('Their access was restored.') : __('Their access to this church was ended.'));
    }

    public function unlock(string $userId): void
    {
        $this->member($userId);
        $this->attempt(fn () => $this->db()->table('users')->where('id', $userId)
            ->update(['failed_login_count' => 0, 'locked_until' => null]), __('The login was unlocked.'));
    }

    public function sendLink(string $userId, Invitations $invitations): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->passLink($invitations, $this->member($userId));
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

        return view('livewire.users.index', [
            'users' => $db->table('church_users as cu')->join('users as u', 'u.id', '=', 'cu.user_id')
                ->selectRaw("u.id, u.username, u.full_name, u.email, u.phone, u.last_login_at, u.is_active as login_active,
                    cu.is_active, cu.end_date, u.password_hash is null as never_signed_in,
                    (u.locked_until is not null and u.locked_until > now()) as locked,
                    (select string_agg(r.name, ', ' order by r.name) from church_user_roles cur join roles r on r.id = cur.role_id where cur.user_id = u.id) as roles")
                ->orderByDesc('cu.is_active')->orderBy('u.full_name')->get(),
            'roles' => $db->table('roles')->orderByDesc('is_system')->orderBy('name')->get(['id', 'name', 'description']),
        ]);
    }
}
