<?php

namespace App\Console\Commands;

use App\Support\ServerCheck;
use Illuminate\Console\Command;

/**
 * The server checks of docs/go-live.md from the command line. The upload
 * limits it reads are those of command-line PHP; the platform admin's Server
 * check screen shows the web site's own.
 */
class GoLiveCheck extends Command
{
    protected $signature = 'go-live:check';

    protected $description = 'Check that this server is ready for live churches (HTTPS, upload limit, scheduler, message sender, backups)';

    public function handle(): int
    {
        app()->setLocale('en');
        $checks = ServerCheck::run();

        $this->table(['Check', 'Result', 'Found', 'What to do'], array_map(fn (array $check) => [
            $check['check'], $check['ok'] ? 'ready' : 'NOT READY', $check['found'], $check['ok'] ? '' : wordwrap($check['fix'], 60),
        ], $checks));

        $open = count(array_filter($checks, fn (array $check) => ! $check['ok']));
        if ($open === 0) {
            $this->info('This server is ready.');

            return self::SUCCESS;
        }
        $this->warn("{$open} check(s) are not ready. The upload limit shown is command-line PHP's: see the Server check screen for the web site's.");

        return self::FAILURE;
    }
}
