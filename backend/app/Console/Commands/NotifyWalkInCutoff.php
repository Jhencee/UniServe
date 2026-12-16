<?php
namespace App\Console\Commands;

use App\Events\{PortalChanged, WalkInIntakeChanged};
use App\Support\IntakeCapacity;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class NotifyWalkInCutoff extends Command
{
    protected $signature = 'walk-ins:notify-cutoff';
    protected $description = 'Notify staff when today’s scheduled walk-in cutoff takes effect';

    public function handle(): int
    {
        $now = CarbonImmutable::now('Asia/Manila');
        $day = $now->toDateString();
        // The decision is read from durable storage; the cache only de-duplicates the notification.
        $stored = IntakeCapacity::day($day);
        if ($stored['walkInMode'] !== 'scheduled' || ! $stored['walkInCutoffAt'] || $now->lessThan(CarbonImmutable::parse($stored['walkInCutoffAt']))) return self::SUCCESS;
        if (config('broadcasting.default') !== 'reverb') return self::SUCCESS;
        $key = 'walk-in-notified:'.$day.':'.hash('sha256', $stored['walkInCutoffAt']);
        if (! Cache::add($key, true, $now->endOfDay())) return self::SUCCESS;
        try {
            event(new WalkInIntakeChanged('closed', CarbonImmutable::parse($stored['walkInCutoffAt'])->setTimezone('Asia/Manila')->format('g:i A')));
            event(new PortalChanged('walk-in-capacity', ['private-office', 'public-queue']));
        } catch (\Throwable $e) { Cache::forget($key); report($e); return self::FAILURE; }
        return self::SUCCESS;
    }
}
