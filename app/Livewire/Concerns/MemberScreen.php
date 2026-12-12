<?php

namespace App\Livewire\Concerns;

use App\Database\DatabaseFunction;
use App\Exceptions\DatabaseRefusal;
use App\Member\MemberSession;
use App\Support\Language;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;

/**
 * What every signed-in screen of the member app shares.
 *
 * A member screen reads and writes through the "member" connection only: the
 * v_my_* views and the member functions of the database. It never touches the
 * staff connection, so a member who is also a treasurer has no treasurer
 * powers here. The database decides who the member is (my_person_id) on every
 * request; a login that has lost its access gets nothing.
 *
 * Every sentence a screen shows is written in English inside __('...') and
 * has its Swahili in lang/sw.json (docs/languages.md).
 */
trait MemberScreen
{
    /** A line telling the member what was just done. */
    public ?string $notice = null;

    /** member_frame(): the church, the member, the language, what is waiting. */
    protected ?object $frame = null;

    public function bootMemberScreen(): void
    {
        $this->frame = app(MemberSession::class)->open();

        abort_if($this->frame === null, 403);

        // the login's own language, else the church's (the database's answer)
        if (Language::has($this->frame->language)) {
            App::setLocale($this->frame->language);
        }

        View::share('frame', $this->frame);
    }

    /** Field names in validation messages are shown in the member's language. */
    public function validate($rules = null, $messages = [], $attributes = [])
    {
        return parent::validate($rules, $messages, array_map(fn ($name) => __($name), $attributes));
    }

    protected function db()
    {
        return DB::connection('member');
    }

    /** False while the church's subscription has lapsed: the member can read but not send. */
    protected function canSend(): bool
    {
        return $this->frame->access === 'full';
    }

    /** Call a member function; on a refusal show the database's message and return null. */
    protected function step(string $function, array $arguments = [], ?string $done = null): mixed
    {
        $this->resetErrorBag('database');
        $this->notice = null;

        try {
            $rows = DatabaseFunction::call($function, $arguments, 'member');
        } catch (DatabaseRefusal $e) {
            $this->addError('database', $e->getMessage());

            return null;
        }

        $this->notice = $done;
        $first = $rows[0] ?? null;

        return $first === null ? true : (array_values((array) $first)[0] ?? true);
    }
}
