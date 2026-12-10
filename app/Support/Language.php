<?php

namespace App\Support;

use App\Database\DatabaseFunction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

/**
 * The language of the screens: English or Swahili.
 *
 * The database decides it for a signed-in user (my_language(), part 29): the
 * user's own choice, else the language of the church they are working in. On
 * the sign-in pages, where nobody is known yet, a cookie remembers the language
 * last used on that device.
 *
 * Wording: every screen is written in English inside __('...'), and
 * lang/sw.json gives the Swahili for each English sentence. Messages the
 * database raises are matched in lang/sw/refusals.php. docs/languages.md
 * explains how to add wording for a new screen.
 */
class Language
{
    /** The languages the screens have, each named in its own language. */
    public const NAMES = ['en' => 'English', 'sw' => 'Kiswahili'];

    public const COOKIE = 'language';

    public static function has(?string $code): bool
    {
        return $code !== null && array_key_exists($code, self::NAMES);
    }

    /** Set the language of this request. Called once the database knows the user and church. */
    public static function apply(Request $request, bool $signedIn): string
    {
        $code = $signedIn ? (string) DB::connection('staff')->scalar('select my_language()') : $request->cookie(self::COOKIE);

        if (! self::has($code)) {
            $code = config('app.locale');
        }

        App::setLocale($code);      // Carbon follows, so dates are in the same language

        return $code;
    }

    /** A user chooses their language; the database remembers it for a signed-in user. */
    public static function choose(string $code, bool $signedIn): void
    {
        if ($signedIn) {
            DatabaseFunction::call('set_my_language', [$code]);
        }

        Cookie::queue(self::COOKIE, $code, 60 * 24 * 365);
        App::setLocale($code);
    }

    /** The current church's own language: paper receipts and messages are for the giver, not the teller. */
    public static function ofChurch(): string
    {
        $code = DB::connection('staff')->table('churches')->where('id', session('church_id'))->value('default_language');

        return self::has($code) ? $code : config('app.locale');
    }

    /**
     * A message raised by the database, in the user's language. The database
     * writes its messages in English; lang/sw/refusals.php holds the Swahili
     * for each, with % where the database puts a value. A message that has no
     * Swahili yet is shown as the database wrote it.
     */
    public static function refusal(string $message): string
    {
        if (App::getLocale() === 'en') {
            return $message;
        }

        static $patterns = [];
        $locale = App::getLocale();

        if (! isset($patterns[$locale])) {
            $patterns[$locale] = ['exact' => [], 'shaped' => []];
            $path = lang_path($locale.'/refusals.php');

            foreach (is_file($path) ? require $path : [] as $english => $local) {
                if (! str_contains($english, '%')) {
                    $patterns[$locale]['exact'][$english] = $local;

                    continue;
                }
                $regex = '/^'.implode('(.*?)', array_map(fn ($part) => preg_quote($part, '/'), explode('%', $english))).'$/su';
                $patterns[$locale]['shaped'][$regex] = $local;
            }
        }

        if (isset($patterns[$locale]['exact'][$message])) {
            return $patterns[$locale]['exact'][$message];
        }

        foreach ($patterns[$locale]['shaped'] as $regex => $local) {
            if (preg_match($regex, $message, $found)) {
                // %1, %2 ... name the values in the English order; a bare % takes the next one.
                // A value that is itself a few words of the file ("issue a receipt") is put in Swahili too.
                $next = 0;
                $exact = $patterns[$locale]['exact'];

                return preg_replace_callback('/%(\d?)/', function ($m) use ($found, $exact, &$next) {
                    $at = $m[1] === '' ? ++$next : (int) $m[1];
                    $value = $found[$at] ?? '';

                    return $exact[$value] ?? $value;
                }, $local);
            }
        }

        return $message;
    }
}
