<?php
namespace App\Support;

use Illuminate\Support\Facades\{DB, Schema};

/**
 * Daily intake limits, kept independently for Walk-ins and Appointments.
 *
 * The limit itself comes from IntakeCapacity: the capacity calculated from configured office resources, lowered
 * by a manual override when one is set. walkInDailyLimit / appointmentDailyLimit (limits()) are the standing
 * manual overrides that existed before automatic capacity; a date-specific override takes precedence over them.
 *
 * Counts are derived from the records for one operating day, so they "reset" naturally when the
 * Manila date changes and no history is ever deleted. Cancelled visits and cancelled or declined
 * appointment requests release their place; the appointment rule is the same one that decides slot occupancy.
 *
 * Checks that guard a new registration must run inside the transaction that also holds the
 * office_calendar row lock (as visit and appointment creation already do), so simultaneous
 * submissions are serialized and cannot exceed a limit.
 */
final class DailyCapacity
{
    public const MAX_LIMIT = 5000;

    /** Standing manual overrides. @return array{walkIn:?int,appointment:?int} */
    public static function limits(?array $settings = null): array
    {
        $settings ??= Schema::hasTable('shared_system_settings')
            ? (json_decode(DB::table('shared_system_settings')->where('id', 1)->value('payload') ?? '{}', true) ?? [])
            : [];
        $read = static function ($value): ?int {
            if ($value === null || $value === '' || ! is_numeric($value)) return null;
            $value = (int) $value;
            return $value > 0 ? $value : null;
        };

        return ['walkIn' => $read($settings['walkInDailyLimit'] ?? null), 'appointment' => $read($settings['appointmentDailyLimit'] ?? null)];
    }

    /** @param string|null $exceptQueueId a visit being re-queued, so it is not counted twice */
    public static function walkInRegistered(string $day, ?string $exceptQueueId = null): int
    {
        return IntakeCapacity::walkInsRegistered($day, $exceptQueueId);
    }

    public static function appointmentsBooked(string $date, ?string $except = null): int
    {
        return IntakeCapacity::appointmentsHeld($date, $except);
    }

    /** @return array{limit:?int,registered:int,remaining:?int,full:bool,day:string,configured:bool} */
    public static function walkIn(?string $day = null, ?array $settings = null, ?string $exceptQueueId = null): array
    {
        $day ??= QueueNumber::today();
        $status = IntakeCapacity::walkIn($day, $exceptQueueId, $settings);

        return ['limit' => $status['limit'], 'registered' => $status['registered'], 'remaining' => $status['remaining'], 'full' => $status['full'], 'day' => $day,
            'configured' => $status['configured'], 'calculated' => $status['calculated'], 'override' => $status['override'], 'overrideSource' => $status['overrideSource'], 'mode' => $status['mode']];
    }

    /** @return array{limit:?int,booked:int,remaining:?int,full:bool,date:string,configured:bool} */
    public static function appointment(string $date, ?string $except = null, ?array $settings = null): array
    {
        $status = IntakeCapacity::appointment($date, $except, $settings);

        return ['limit' => $status['limit'], 'booked' => $status['booked'], 'remaining' => $status['remaining'], 'full' => $status['full'], 'date' => $date,
            'configured' => $status['configured'], 'calculated' => $status['calculated'], 'override' => $status['override'], 'overrideSource' => $status['overrideSource'], 'mode' => $status['mode'],
            'paused' => $status['paused']];
    }

    public static function walkInFullMessage(array $status): string
    {
        return 'Walk-in capacity for today is full ('.$status['registered'].' of '.$status['limit'].' registered). Request an appointment or return on the next opening day.';
    }

    public static function requireWalkInSpace(?string $day = null, ?string $exceptQueueId = null): void
    {
        $status = self::walkIn($day, null, $exceptQueueId);
        abort_unless($status['configured'], 409, IntakeCapacity::notConfiguredMessage());
        abort_if($status['full'], 409, self::walkInFullMessage($status));
    }

    public static function requireAppointmentSpace(string $date, ?string $except = null): void
    {
        $status = self::appointment($date, $except);
        abort_unless($status['configured'], 409, IntakeCapacity::notConfiguredMessage());
        abort_if($status['full'], 409, 'Appointments for this date are fully booked. Choose another date.');
    }
}
