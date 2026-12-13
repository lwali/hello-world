<?php

namespace App\Livewire\Member;

use App\Auth\Passwords;
use App\Livewire\Concerns\MemberScreen;
use App\Member\MemberSession;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The member's own details as the church holds them, the contact details they
 * may change themselves (update_my_contact, part 38; a church can turn that
 * off), how their receipt messages come (SMS, WhatsApp, email: part 41), the
 * language, the password, and installing the app on the phone.
 */
#[Layout('layouts.member')]
#[Title('More')]
class Me extends Component
{
    use MemberScreen;

    public const CONTACT = ['preferred_name', 'email', 'phone_alt', 'address_line1', 'address_line2', 'city', 'region', 'postal_code'];

    /** @var array<string, string> */
    public array $f = [];

    public bool $paper = false;

    /** How my receipt messages come: channel => chosen (set_my_receipt_messages, part 41). */
    public array $receiptBy = [];

    public string $current = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(): void
    {
        $profile = $this->db()->table('v_my_profile')->first();

        foreach (self::CONTACT as $field) {
            $this->f[$field] = (string) ($profile->{$field} ?? '');
        }
        $this->paper = (bool) $profile->wants_paper_receipt;

        foreach ($this->receiptMessages() as $choice) {
            $this->receiptBy[$choice->channel] = (bool) $choice->enabled;
        }
    }

    /** Each channel, whether I chose it, where it would go and whether the church sends on it. */
    private function receiptMessages(): array
    {
        return $this->db()->select('select * from my_receipt_messages()');
    }

    public function saveMessages(): void
    {
        $chosen = array_values(array_intersect(['sms', 'whatsapp', 'email'], array_keys(array_filter($this->receiptBy))));

        $this->step('set_my_receipt_messages', ['{'.implode(',', $chosen).'}'], __('Saved. It holds for receipts issued from now on.'));
    }

    public function saveContact(): void
    {
        $this->validate([
            'f.preferred_name' => 'nullable|string|max:60', 'f.email' => 'nullable|email|max:150', 'f.phone_alt' => 'nullable|string|max:30',
            'f.address_line1' => 'nullable|string|max:120', 'f.address_line2' => 'nullable|string|max:120',
            'f.city' => 'nullable|string|max:60', 'f.region' => 'nullable|string|max:60', 'f.postal_code' => 'nullable|string|max:20',
        ], [], ['f.preferred_name' => 'name', 'f.email' => 'email', 'f.phone_alt' => 'other phone', 'f.address_line1' => 'address',
            'f.address_line2' => 'address', 'f.city' => 'town or city', 'f.region' => 'region', 'f.postal_code' => 'postal code']);

        $this->step('update_my_contact', [...array_map(fn ($field) => trim($this->f[$field] ?? ''), self::CONTACT), $this->paper],
            __('Your details were saved. The church office can see the change.'));
    }

    public function changePassword(): void
    {
        $this->validate([
            'current' => 'required|string',
            'password' => 'required|string|min:'.Passwords::MIN_LENGTH.'|max:1024|confirmed|different:current',
        ], [], ['current' => 'current password', 'password' => 'new password']);

        // the password is the sign-in service's, shared with the staff app
        if (! Passwords::matches($this->current, Auth::user()->password_hash)) {
            $this->addError('current', __('The current password is not correct.'));

            return;
        }

        Passwords::set((string) Auth::id(), $this->password);
        session()->regenerate();
        $this->reset('current', 'password', 'password_confirmation');
        $this->notice = __('Your password is changed.');
    }

    public function render(MemberSession $member)
    {
        $db = $this->db();

        return view('livewire.member.me', [
            'profile' => $db->table('v_my_profile')->first(),
            'groups' => $db->table('v_my_groups')->orderBy('group_name')->get(),
            'receiptMessages' => $this->receiptMessages(),
            'severalChurches' => count($member->churches()) > 1,
            'canEdit' => (bool) $this->frame->can_edit_contact && $this->canSend(),
            'canSend' => $this->canSend(),
            'minimum' => Passwords::MIN_LENGTH,
        ]);
    }
}
