<?php

namespace App\Console\Commands;

use App\Messaging\Sender;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class NotificationsWork extends Command
{
    protected $signature = 'notifications:work
        {--once : Send what is waiting now, then stop}
        {--limit=50 : Messages claimed per round}
        {--sleep=5 : Seconds to wait when nothing is waiting}';

    protected $description = 'Send the messages waiting in the database outbox and read delivery reports (the message sender)';

    public function handle(Sender $sender): int
    {
        $stop = false;

        if (! $this->option('once') && extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT], function () use (&$stop) {
                $stop = true;
            });
        }

        do {
            $count = $sender->sendBatch((int) $this->option('limit'));

            $reports = $sender->checkDeliveries((int) $this->option('limit'));

            // a mark that the sender is alive, for the server check
            Cache::forever('heartbeat.worker', now()->toIso8601String());

            if ($count['sent'] + $count['failed'] > 0) {
                $this->info(now()->toDateTimeString()."  sent {$count['sent']}, failed {$count['failed']}");
            }

            if ($reports['delivered'] + $reports['not_delivered'] > 0) {
                $this->info(now()->toDateTimeString()."  delivered {$reports['delivered']}, not delivered {$reports['not_delivered']}");
            }

            if ($count['sent'] + $count['failed'] > 0) {
                // more may be waiting: go round again at once
            } elseif (! $this->option('once')) {
                sleep(max(1, (int) $this->option('sleep')));
            }
        } while (! $this->option('once') && ! $stop);

        return self::SUCCESS;
    }
}
