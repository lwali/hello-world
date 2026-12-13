<?php

namespace App\Livewire\Concerns;

use App\Auth\Permissions;
use App\Conference\Conferences;
use App\Database\DatabaseFunction;
use App\Database\Write;
use App\Exceptions\DatabaseRefusal;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * What every staff screen shares.
 *
 * A screen names the permission that opens it (PERMISSION, or "a|b" for
 * either of two; asked of the
 * database on every request), or says it is for platform admins (PLATFORM)
 * or for the users of a conference (CONFERENCE), who need no church.
 * That only decides what is shown: each write is checked again by the
 * database, whose refusal is shown to the user in its own words.
 *
 * Every sentence a screen shows is written in English inside __('...') and
 * has its Swahili in lang/sw.json (docs/languages.md).
 */
trait StaffScreen
{
    /** A line telling the user what was just done. */
    public ?string $notice = null;

    public function bootStaffScreen(): void
    {
        if (defined(static::class.'::PLATFORM')) {
            abort_unless((bool) Auth::user()?->is_platform_admin, 403);

            return;
        }

        if (defined(static::class.'::CONFERENCE')) {
            abort_unless(app(Conferences::class)->any(), 403);

            return;
        }

        abort_unless(session('church_id') !== null, 403);

        if (defined(static::class.'::PERMISSION')) {
            abort_unless($this->allowed(constant(static::class.'::PERMISSION')), 403);
        }
    }

    /**
     * The field names a screen gives for its validation messages ("reason",
     * "cash counted") are written in English and shown in the user's language,
     * so "The reason field is required" reads right in Swahili too. A field
     * with no name given is looked up in lang/sw/validation.php (attributes).
     */
    public function validate($rules = null, $messages = [], $attributes = [])
    {
        return parent::validate($rules, $messages, array_map(fn ($name) => __($name), $attributes));
    }

    /** "a|b" asks for either permission. */
    protected function allowed(string $permission): bool
    {
        foreach (explode('|', $permission) as $code) {
            if (app(Permissions::class)->has($code)) {
                return true;
            }
        }

        return false;
    }

    protected function userId(): string
    {
        return (string) Auth::id();
    }

    /** The church's own date (its time zone), as the database sees it. */
    protected function today(): string
    {
        return (string) $this->db()->scalar('select church_today()');
    }

    protected function timezone(): string
    {
        return (string) $this->db()->table('churches')->where('id', $this->churchId())->value('timezone');
    }

    protected function currency(): string
    {
        return (string) $this->db()->table('churches')->where('id', $this->churchId())->value('currency_code');
    }

    protected function churchId(): string
    {
        return (string) session('church_id');
    }

    protected function db()
    {
        return DB::connection('staff');
    }

    /** Do a piece of work; on a refusal show the database's message and return false. */
    protected function attempt(Closure $work, ?string $done = null): bool
    {
        $this->resetErrorBag('database');
        $this->notice = null;

        try {
            Write::run($work);
        } catch (DatabaseRefusal $e) {
            $this->addError('database', $e->getMessage());

            return false;
        }

        $this->notice = $done;

        return true;
    }

    /** Call a database step; on a refusal show its message and return null. */
    protected function step(string $function, array $arguments = [], ?string $done = null): mixed
    {
        $this->resetErrorBag('database');
        $this->notice = null;

        try {
            $rows = DatabaseFunction::call($function, $arguments);
        } catch (DatabaseRefusal $e) {
            $this->addError('database', $e->getMessage());

            return null;
        }

        $this->notice = $done;
        $first = $rows[0] ?? null;

        return $first === null ? true : (array_values((array) $first)[0] ?? true);
    }

    /** '' becomes null, text is trimmed: the database keeps no empty strings. */
    protected function clean(array $values): array
    {
        return array_map(function ($value) {
            if (is_string($value)) {
                $value = trim($value);

                return $value === '' ? null : $value;
            }

            return $value;
        }, $values);
    }
}
