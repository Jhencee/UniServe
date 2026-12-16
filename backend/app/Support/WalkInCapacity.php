<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Today's walk-in availability. Read-only: it changes no state, so the public status endpoint is safe to poll.
 *
 * Walk-ins are accepted while all of these hold:
 * - the office is open and not in maintenance, and capacity is configured (IntakeCapacity);
 * - walk-in registration is not paused or past a scheduled cutoff for today (intake_capacity_days);
 * - today's daily limit is not reached (calculated capacity, or a lower manual override);
 * - before the normal intake cutoff, the projected queue work still fits in the remaining counter time.
 *   This projection is recalculated on every request, so a cancellation can reopen intake.
 * "Extra" intake bypasses the time-based cutoff and projection, never office hours, pauses or the daily limit.
 */
class WalkInCapacity
{
    /** @param string|null $exceptQueueId a same-day visit being re-queued, which already holds a place */
    public static function status(?string $exceptQueueId = null): array
    {
        $now = CarbonImmutable::now('Asia/Manila');
        $day = $now->toDateString();
        $calendar = OfficeCalendar::get();
        $ranges = OfficeCalendar::intervals($day, $calendar);
        $office = OfficeCalendar::status($now, $calendar);
        $settings = IntakeCapacity::settings();
        $config = IntakeCapacity::config($settings);
        $stored = IntakeCapacity::day($day);
        $capacity = IntakeCapacity::walkIn($day, $exceptQueueId, $settings);
        $lead = $config['walkInCutoffMinutes'];
        $buffer = $config['walkInBufferMinutes'];
        $counters = $capacity['counters'];
        $service = $capacity['serviceMinutes'];

        $effectiveAt = in_array($stored['walkInMode'], ['closed', 'scheduled'], true) && $stored['walkInCutoffAt'] ? CarbonImmutable::parse($stored['walkInCutoffAt'])->setTimezone('Asia/Manila') : null;
        $manualClosed = $stored['walkInMode'] === 'closed' || ($stored['walkInMode'] === 'scheduled' && $effectiveAt && $now->greaterThanOrEqualTo($effectiveAt));
        $extra = $stored['walkInMode'] === 'extra';
        $cutoff = $ranges ? CarbonImmutable::parse($day.' '.end($ranges)[1], 'Asia/Manila')->subMinutes($lead) : null;

        $result = [
            'manualCutoff' => $manualClosed, 'scheduledCutoff' => $stored['walkInMode'] === 'scheduled',
            'counters' => $counters, 'cutoffTime' => $effectiveAt?->format('H:i'), 'manualCutoffTime' => $effectiveAt?->format('g:i A'),
            'closedAt' => $manualClosed ? $effectiveAt?->toIso8601String() : null, 'closedTime' => $manualClosed ? $effectiveAt?->format('g:i A') : null,
            'timezone' => 'Asia/Manila', 'override' => $extra, 'officeOpen' => $office['open'], 'cutoff' => $cutoff?->format('g:i A'), 'officeMessage' => $office['reason'],
            'configured' => $capacity['configured'], 'capacityMode' => $capacity['mode'], 'calculatedCapacity' => $capacity['calculated'],
            'dailyLimit' => $capacity['limit'], 'registeredToday' => $capacity['registered'], 'remainingToday' => $capacity['remaining'], 'dailyLimitReached' => $capacity['full'],
        ];

        if (! $ranges || ! $office['open'] || ($settings['maintenanceMode'] ?? false)) {
            return $result + ['accepting' => false, 'message' => ($settings['maintenanceMode'] ?? false) ? 'New visits are unavailable during maintenance.' : $office['reason']];
        }

        // Today's active queue only (plus legacy rows without an operating day): bounded, never the whole table.
        $rows = DB::table('queues')->whereIn('status', ['Waiting', 'Called', 'Serving'])
            ->when(Schema::hasColumn('queues', 'day_key'), fn ($q) => $q->where(fn ($d) => $d->where('day_key', $day)->orWhereNull('day_key')))->get();
        $active = [];
        foreach ($rows as $row) {
            $q = QueueData::read($row->portal_payload);
            if (! is_array($q)) continue;
            $q['id'] = $q['id'] ?? $row->id; $q['status'] = $row->status; $q['createdAt'] = $q['createdAt'] ?? $row->created_at ?? $now->toIso8601String();
            $active[] = $q;
        }

        // Wait estimates use recent real service durations when there are enough; otherwise the configured standard.
        $samples = self::recentServiceMinutes($now);
        $average = count($samples) >= 5 ? max(1, array_sum($samples) / count($samples)) : $service;

        $remainingMinutes = 0;
        foreach ($ranges as [$start, $end]) {
            $from = max($now->timestamp, CarbonImmutable::parse($day.' '.$start, 'Asia/Manila')->timestamp);
            $to = CarbonImmutable::parse($day.' '.$end, 'Asia/Manila')->timestamp;
            $remainingMinutes += max(0, ($to - $from) / 60);
        }

        $estimates = []; $positions = []; $estimatedWork = 0; $projectedFull = false;
        if ($capacity['configured']) {
            $shared = $config['appointmentCounterMode'] === 'shared';
            $work = 0; $inProgress = 0;
            foreach ($active as $q) {
                $elapsed = ($q['status'] ?? '') === 'Serving' && ! empty($q['servingAt']) ? max(0, ($now->timestamp - strtotime($q['servingAt'])) / 60) : 0;
                $estimate = max(1, $average - $elapsed);
                $estimatedWork += $estimate;
                if (in_array($q['status'] ?? '', ['Called', 'Serving'], true)) $inProgress += $estimate;
                // Appointment visits use counter time only when appointments are served at the walk-in counters.
                if ($shared || ($q['source'] ?? '') !== 'Appointment') $work += max(1, $service - $elapsed);
            }
            if ($shared && Schema::hasTable('shared_appointments')) {
                $upcoming = DB::table('shared_appointments')->where('date', $day)->where('status', 'Booked')->whereNull('queue_id')->where('time', '>=', $now->format('H:i'))->count();
                $work += $upcoming * ($config['appointmentSlotMinutes'] ?? 0);
            }
            $projectedFull = ($work + $service) / $counters + $buffer > $remainingMinutes;

            $waiting = array_values(array_filter($active, fn ($q) => ($q['status'] ?? '') === 'Waiting' && (($q['source'] ?? '') !== 'Appointment' || empty($q['scheduledAt']) || CarbonImmutable::parse($q['scheduledAt'])->lessThanOrEqualTo($now))));
            usort($waiting, function ($a, $b) { $key = fn ($q) => [empty($q['isSenior']) && empty($q['isPWD']) ? 1 : 0, ($q['source'] ?? '') === 'Appointment' ? 0 : 1, $q['queueEnteredAt'] ?? $q['scheduledAt'] ?? $q['createdAt']]; return $key($a) <=> $key($b); });
            foreach ($waiting as $position => $q) { $positions[$q['id']] = $position; $estimates[$q['id']] = (int) ceil(($inProgress + $position * $average) / $counters); }
        }

        $timeOpen = $extra || ($now->lessThan($cutoff) && ! $projectedFull);
        $accepting = $capacity['configured'] && ! $manualClosed && ! $capacity['full'] && $timeOpen;
        $message = $accepting ? 'Walk-ins are available.'
            : (! $capacity['configured'] ? IntakeCapacity::notConfiguredMessage()
            : ($capacity['full'] ? DailyCapacity::walkInFullMessage($capacity)
            : 'Walk-in intake is closed for today. Book an appointment or return on the next opening day.'));

        return array_merge($result, [
            'accepting' => $accepting, 'message' => $message, 'cutoff' => $cutoff->format('g:i A'),
            'projectedFull' => $projectedFull,
            'estimatedMinutes' => $capacity['configured'] ? (int) ceil($estimatedWork / $counters) : null,
            'peopleAhead' => $positions, 'sampleCount' => count($samples),
            'estimateBasis' => count($samples) >= 5 ? 'Recent service durations' : 'Standard service minutes',
            'waitEstimates' => $estimates,
        ]);
    }

    /** Service durations (minutes) from the last 30 days, read from indexed timing columns without decrypting visits. */
    private static function recentServiceMinutes(CarbonImmutable $now): array
    {
        if (! Schema::hasColumn('queues', 'serving_at') || ! Schema::hasColumn('queues', 'completed_at')) return [];
        $since = $now->subDays(30)->setTimezone('UTC')->format('Y-m-d H:i:s');
        $samples = [];
        foreach (DB::table('queues')->where('status', 'Completed')->whereNotNull('serving_at')->whereNotNull('completed_at')->where('completed_at', '>=', $since)
            ->orderByDesc('completed_at')->limit(500)->get(['serving_at', 'completed_at']) as $row) {
            $seconds = strtotime($row->completed_at.' UTC') - strtotime($row->serving_at.' UTC');
            if ($seconds > 0) $samples[] = min(120, $seconds / 60);
        }
        return $samples;
    }
}
