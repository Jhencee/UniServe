<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn()=>\Illuminate\Support\Facades\Cache::put('system:scheduler-heartbeat',now()->toIso8601String(),600))->name('system-heartbeat')->everyMinute();
Schedule::command('backup:create')->dailyAt('02:00')->timezone('Asia/Manila')->withoutOverlapping(60)->when(fn()=>config('backups.scheduled',false));
Schedule::command('backup:prune-previews')->hourly()->withoutOverlapping(60);

// Host jobs can stop a run without a termination signal, so locks expire instead of blocking a task for 24 hours.
Schedule::command('notifications:send')->everyMinute()->withoutOverlapping(10);
Schedule::command('arta:monitor')->everyMinute()->withoutOverlapping(10);
Schedule::command('appointments:no-shows')->everyMinute()->withoutOverlapping(10);
Schedule::command('confidential:expire')->everyMinute()->withoutOverlapping(10);
Schedule::command('walk-ins:notify-cutoff')->everyMinute()->withoutOverlapping(10);
Schedule::command('queue:close-previous-day')->everyMinute()->withoutOverlapping(10);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('appointments:review-pending')->everyMinute()->withoutOverlapping(10);
