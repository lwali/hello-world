<?php

namespace App\Support;

use App\Messaging\Providers\WhatsAppCloudProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Is this server ready for live churches? The checks behind
 * `php artisan go-live:check` and the platform admin's Server check screen
 * (docs/go-live.md has the list they come from).
 *
 * PHP run from the command line and PHP serving the web site can have
 * different settings (the upload limits above all), so the screen is the one
 * to trust for those.
 */
final class ServerCheck
{
    public const UPLOAD = 12 * 1024 * 1024;

    public const POST = 64 * 1024 * 1024;

    /** Where the backup script leaves its mark (deploy/backup.sh). */
    public const BACKUP_MARK = 'app/backup.last';

    /**
     * @param  ?bool  $secureRequest  whether the page was asked for over HTTPS; null from the command line
     * @return list<array{check: string, ok: bool, found: string, fix: string}>
     */
    public static function run(?bool $secureRequest = null): array
    {
        $live = app()->environment('production');
        $results = [];
        $add = function (string $check, bool $ok, string $found, string $fix) use (&$results) {
            $results[] = compact('check', 'ok', 'found', 'fix');
        };

        $https = str_starts_with((string) config('app.url'), 'https://') && $secureRequest !== false;
        $add(__('HTTPS'), $https, (string) config('app.url').($secureRequest === false ? ' ('.__('this page came over plain HTTP').')' : ''),
            __('Give the site a certificate and set APP_URL to its https address. The member app installs on a phone only over HTTPS.'));

        $add(__('Live settings'), $live && ! config('app.debug'),
            'APP_ENV='.app()->environment().', APP_DEBUG='.(config('app.debug') ? 'true' : 'false'),
            __('Set APP_ENV=production and APP_DEBUG=false in .env.'));

        $add(__('Sign-in cookie over HTTPS only'), (bool) config('session.secure'),
            'SESSION_SECURE_COOKIE='.(config('session.secure') ? 'true' : 'false'),
            __('Set SESSION_SECURE_COOKIE=true in .env.'));

        $upload = self::bytes((string) ini_get('upload_max_filesize'));
        $post = self::bytes((string) ini_get('post_max_size'));
        $add(__('Upload limit'), $upload >= self::UPLOAD && $post >= self::POST,
            'upload_max_filesize='.ini_get('upload_max_filesize').', post_max_size='.ini_get('post_max_size'),
            __('Set upload_max_filesize = 12M and post_max_size = 64M (or more) in the PHP settings of the web site, and client_max_body_size 64m in Nginx.'));

        [$installed, $files] = self::parts();
        $add(__('Database parts'), $installed !== null && $installed === $files,
            $installed === null ? __('The database could not be read.') : __(':installed of :files installed', ['installed' => $installed, 'files' => $files]),
            __('Run php artisan migrate --force.'));

        $add(__('Scheduler'), self::fresh(Cache::get('heartbeat.scheduler'), 5), self::when(Cache::get('heartbeat.scheduler')),
            __('Add the cron line that runs php artisan schedule:run every minute.'));

        $add(__('Message sender'), self::fresh(Cache::get('heartbeat.worker'), 5), self::when(Cache::get('heartbeat.worker')),
            __('Keep php artisan notifications:work running under Supervisor.'));

        $sms = (string) config('messaging.channels.sms');
        $onlyTo = (array) config('messaging.sms_only_to');
        $add(__('SMS'), $sms !== 'standin' && $onlyTo === [],
            'MESSAGING_SMS_PROVIDER='.$sms.($onlyTo !== [] ? ', MESSAGING_SMS_ONLY_TO '.__('lists :count phones', ['count' => count($onlyTo)]) : ''),
            __('On the live server set the SMS provider and leave MESSAGING_SMS_ONLY_TO empty. On a test copy keep the list, so that only those phones get a real SMS.'));

        // WhatsApp is ready when it is connected to Meta in full, or honestly not connected at all (the stand-in)
        $whatsapp = (string) config('messaging.channels.whatsapp');
        $whatsappOnlyTo = (array) config('messaging.whatsapp_only_to');
        $connected = $whatsapp !== 'meta' || (WhatsAppCloudProvider::configured() && config('services.whatsapp.app_secret') && config('services.whatsapp.verify_token'));
        $add(__('WhatsApp'), $whatsapp === 'standin' || ($connected && $whatsappOnlyTo === []),
            'MESSAGING_WHATSAPP_PROVIDER='.$whatsapp.($whatsapp === 'standin' ? ' ('.__('no WhatsApp message reaches a phone').')' : '')
                .($whatsappOnlyTo !== [] && $whatsapp !== 'standin' ? ', MESSAGING_WHATSAPP_ONLY_TO '.__('lists :count phones', ['count' => count($whatsappOnlyTo)]) : ''),
            __('Set the WHATSAPP_ lines in .env (docs/whatsapp.md) and leave MESSAGING_WHATSAPP_ONLY_TO empty on the live server.'));

        $mailer = (string) config('mail.default');
        $add(__('Email'), ! in_array($mailer, ['log', 'array'], true), 'MAIL_MAILER='.$mailer,
            __('Set the MAIL_ lines in .env to a real mail service, or invitations and password links go nowhere.'));

        $writable = is_writable(storage_path('app')) && is_writable(storage_path('logs')) && is_writable(storage_path('framework'));
        try {
            Storage::disk('chat')->put('.check', 'ok');
            Storage::disk('chat')->delete('.check');
        } catch (\Throwable) {
            $writable = false;
        }
        $add(__('Storage folders'), $writable, storage_path(),
            __('The web server\'s user must be able to write in storage and bootstrap/cache.'));

        $mark = storage_path(self::BACKUP_MARK);
        $backup = is_file($mark) ? Carbon::createFromTimestamp(filemtime($mark))->toIso8601String() : null;
        $add(__('Backup'), self::fresh($backup, 26 * 60), self::when($backup),
            __('Run deploy/backup.sh every night from cron. It saves the database and the chat files and leaves a mark here.'));

        return $results;
    }

    /** @return array{0: ?int, 1: int} parts installed and parts in the repository */
    private static function parts(): array
    {
        $files = count(glob(database_path('sql/[0-9][0-9][0-9]_*.sql')) ?: []);
        try {
            $installed = (int) DB::connection(config('database.owner_connection'))->table(config('database.migrations.table'))->count();
        } catch (\Throwable) {
            return [null, $files];
        }

        return [$installed, $files];
    }

    /** Whether the message sender (notifications:work) has been seen in the last five minutes. */
    public static function senderRunning(): bool
    {
        return self::fresh(Cache::get('heartbeat.worker'), 5);
    }

    private static function fresh(?string $moment, int $minutes): bool
    {
        return $moment !== null && Carbon::parse($moment)->gt(now()->subMinutes($minutes));
    }

    private static function when(?string $moment): string
    {
        return $moment === null ? __('Never seen') : __('Last seen :when', ['when' => Carbon::parse($moment)->diffForHumans()]);
    }

    /** "12M" as bytes; -1 or 0 (no limit) as a very large number. */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;
        if ($number <= 0) {
            return PHP_INT_MAX;
        }

        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
