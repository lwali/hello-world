<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every day: the next fiscal year for a church whose last year is about to end
// (the server's scheduler runs `php artisan schedule:run` each minute).
Schedule::command('fiscal-years:ensure')->dailyAt('00:10');

// Every day: the renewal invoice of each subscription that ends soon (part 40).
Schedule::command('billing:run')->dailyAt('00:20');

// Every minute: a mark that the scheduler is alive, for the server check.
Schedule::call(fn () => Cache::forever('heartbeat.scheduler', now()->toIso8601String()))->everyMinute()->name('heartbeat');
