<?php

namespace App\Livewire\MemberApp;

use App\Livewire\Concerns\PicksPeople;
use App\Livewire\Concerns\StaffScreen;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Members' access to the member app, for the office (needs 'members.portal').
 *
 * Most members sign up alone and are linked by the database to the one person
 * with their phone number (part 11). The sign-ups it could not link wait here:
 * the office picks the right person, or turns the sign-up down. Below is every
 * member login of the church, which the office can suspend, put back in use or
 * take away for good (part 9).
 */
#[Layout('layouts.app')]
#[Title('Member app sign-ups')]
class SignUps extends Component
{
    use PicksPeople;
    use StaffScreen;

    public const PERMISSION = 'members.portal';

    /** The sign-up being linked or turned down. */
    public ?string $requestId = null;

    /** 'link' or 'reject' */
    public string $doing = 'link';

    public string $note = '';

    /** The member login being suspended, put back or taken away. */
    public ?string $loginId = null;

    public string $loginStatus = 'suspended';

    public string $loginReason = '';

    public string $search = '';

    public function review(string $requestId, string $doing = 'link'): void
    {
        $this->unpick();
        $this->reset('note', 'loginId');
        $this->resetErrorBag();
        $this->requestId = $requestId;
        $this->doing = $doing === 'reject' ? 'reject' : 'link';
    }

    public function link(?string $personId = null): void
    {
        $personId ??= $this->pickedId;

        if ($personId === null) {
            $this->addError('database', __('Choose the person this sign-up belongs to.'));

            return;
        }

        if ($this->step('complete_member_signup', [$this->requestId, $personId], __('Linked. The member can now sign in and see their giving.')) !== null) {
            $this->close();
        }
    }

    /** One of the people who have that phone number is the one. */
    public function linkTo(string $requestId, string $personId): void
    {
        $this->review($requestId);
        $this->link($personId);
    }

    public function reject(): void
    {
        $this->validate(['note' => 'required|string|max:300'], [], ['note' => 'reason']);

        if ($this->step('reject_member_signup', [$this->requestId, trim($this->note)], __('The sign-up was turned down.')) !== null) {
            $this->close();
        }
    }

    public function changeLogin(string $loginId, string $status): void
    {
        $this->reset('requestId', 'loginReason');
        $this->resetErrorBag();
        $this->loginId = $loginId;
        $this->loginStatus = $status;

        if ($status === 'active') {
            $this->saveLogin();
        }
    }

    public function saveLogin(): void
    {
        $this->validate([
            'loginStatus' => [Rule::in(['active', 'suspended', 'revoked'])],
            'loginReason' => $this->loginStatus === 'active' ? 'nullable' : 'required|string|max:300',
        ], [], ['loginReason' => 'reason']);

        $done = $this->step('set_member_login_status', [$this->loginId, $this->loginStatus, trim($this->loginReason) === '' ? null : trim($this->loginReason)], match ($this->loginStatus) {
            'active' => __('The login is in use again.'),
            'suspended' => __('The login is suspended. The member sees nothing until it is put back.'),
            default => __('The login was taken away for good.'),
        });

        if ($done !== null) {
            $this->close();
        }
    }

    public function close(): void
    {
        $this->unpick();
        $this->reset('requestId', 'note', 'loginId', 'loginReason');
    }

    public function render()
    {
        $db = $this->db();
        $search = trim($this->search);

        return view('livewire.member-app.sign-ups', [
            'waiting' => $db->table('v_member_signup_requests')->where('status', 'office_review')->orderBy('verified_at')->get()
                ->each(fn ($row) => $row->phone_matches = json_decode((string) $row->phone_matches) ?? []),
            'recent' => $db->table('v_member_signup_requests')->where('status', '<>', 'office_review')->orderByDesc('verified_at')->limit(15)->get(),
            'logins' => $db->table('v_member_logins')
                ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('person_name', 'ilike', "%{$search}%")
                    ->orWhere('username', 'ilike', "%{$search}%")->orWhere('member_number', 'ilike', "%{$search}%")))
                ->orderByRaw("array_position(array['active','suspended','revoked'], status::text)")->orderBy('person_name')->limit(300)->get(),
            'found' => $this->foundPeople(),
            'selfSignup' => (bool) json_decode((string) ($db->table('church_settings')->where('key', 'member_portal.self_signup')->value('value') ?? 'true')),
            'joinLink' => route('member.join', $db->table('churches')->where('id', $this->churchId())->value('code')),
            'timezone' => $this->timezone(),
            'canChat' => $this->allowed('members.chat'),
        ]);
    }
}
