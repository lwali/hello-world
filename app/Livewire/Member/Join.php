<?php

namespace App\Livewire\Member;

use App\Auth\Passwords;
use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Member\MemberSession;
use App\Messaging\Sender;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

/**
 * A member signs up alone (part 11): they choose their church and type their
 * phone number, a code goes to that phone, and with the code they choose a
 * password. The database links the login to the one person who has that number
 * on file, or leaves it for the church office to look at. The answer on step 1
 * is the same whatever the number is.
 */
#[Layout('layouts.member-guest')]
#[Title('Join')]
class Join extends Component
{
    /** 1 = church and phone, 2 = the code and a password */
    public int $stage = 1;

    public string $church = '';

    public string $phone = '';

    #[Locked]
    public ?string $requestId = null;

    public string $code = '';

    public string $name = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(?string $church = null): void
    {
        $this->church = (string) $church;
    }

    public function askForCode(): void
    {
        $this->validate(['church' => 'required|string|max:100', 'phone' => 'required|string|max:30'], [], ['church' => 'church', 'phone' => 'phone number']);

        // each code is an SMS the platform pays for; the database limits them per number and per church too
        $key = 'member-code:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $this->addError('phone', __('Too many codes were asked for from this device. Try again in an hour.'));

            return;
        }
        RateLimiter::hit($key, 3600);

        try {
            $this->requestId = (string) DatabaseFunction::value('request_member_signup', [$this->church, (string) Phone::normalize($this->phone)], 'member');
        } catch (DatabaseRefusal $e) {
            $this->addError('phone', $e->getMessage());

            return;
        }

        self::sendCodesNow();
        $this->reset('code', 'password', 'password_confirmation');
        $this->stage = 2;
    }

    public function finish()
    {
        $this->validate([
            'code' => 'required|digits:6',
            'name' => 'required|string|min:3|max:120',
            'password' => 'required|string|min:'.Passwords::MIN_LENGTH.'|max:1024|confirmed',
        ], [], ['code' => 'code', 'name' => 'name', 'password' => 'password']);

        try {
            $answer = DatabaseFunction::call('verify_member_signup', [$this->requestId, $this->code, Hash::make($this->password), $this->name], 'member')[0];
        } catch (DatabaseRefusal $e) {
            $this->addError('code', $e->getMessage());

            return null;
        }

        switch ($answer->outcome) {
            case 'wrong_code':
                $this->addError('code', trans_choice('That is not the code. You have :count more try.|That is not the code. You have :count more tries.', $answer->attempts_left));

                return null;

            case 'expired':
            case 'locked':
                $this->stage = 1;
                $this->reset('code', 'requestId');
                $this->addError('phone', $answer->outcome === 'locked'
                    ? __('Too many wrong codes. Ask for a new code.')
                    : __('That code no longer works. Ask for a new code.'));

                return null;

            case 'already_linked':
                return redirect()->route('member.login')->with('status', __('This phone number already has access to the app. Sign in with your password; if you forgot it, set a new one.'));
        }

        // 'linked' or 'office_review': the login is theirs, so they are signed in
        Auth::login(User::findOrFail($answer->user_id));
        session()->regenerate();
        session()->forget('church_id');

        if ($answer->outcome === 'linked') {
            session()->put(MemberSession::CHURCH, $answer->church_id);

            return redirect()->route('member.home')->with('status', __('Welcome, :name. This is your own giving at the church.', ['name' => $answer->person_name]));
        }

        return redirect()->route('member.waiting');
    }

    public function startAgain(): void
    {
        $this->stage = 1;
        $this->reset('code', 'requestId', 'password', 'password_confirmation');
        $this->resetErrorBag();
    }

    /** Hand the waiting codes to the SMS sender now, so the member is not kept waiting for its next round. */
    public static function sendCodesNow(): void
    {
        try {
            app(Sender::class)->sendSignupCodes(5);
        } catch (Throwable $e) {
            report($e);      // the sender (notifications:work) will pick the code up
        }
    }

    public function validate($rules = null, $messages = [], $attributes = [])
    {
        return parent::validate($rules, $messages, array_map(fn ($name) => __($name), $attributes));
    }

    public function render()
    {
        $db = DB::connection('member');

        return view('livewire.member.join', [
            'churches' => $db->transaction(fn () => $db->select('select church_code, church_name from signup_churches()')),
            'minimum' => Passwords::MIN_LENGTH,
        ]);
    }
}
