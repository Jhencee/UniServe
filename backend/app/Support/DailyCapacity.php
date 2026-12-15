<?php
namespace App\Support;

use Illuminate\Support\Facades\{DB, Schema};

/**
 * Configurable daily intake limits, kept independently for Walk-ins and Appointments.
 * A limit of null means no daily limit (the behaviour before limits were configured).
 *
 * Counts are derived from the records for one operating day, so they "reset" naturally when the
 * Manila date changes and no history is ever deleted. Cancelled visits and cancelled or declined
 * appointment requests release their place.
 *
 * Checks that guard a new registration must run inside the transaction that also holds the
 * office_calendar row lock (as visit and appointment creation already do), so simultaneous
 * submissions are serialized and cannot exceed a limit.
 */
final class DailyCapacity
{
    public const MAX_LIMIT = 5000;
    private const RELEASED_APPOINTMENT_STATUSES = ['Cancelled', 'Declined'];

    /** @return array{walkIn:?int,appointment:?int} */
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
        if (! Schema::hasColumn('queues', 'day_key')) return 0;
        return DB::table('queues')->where('day_key', $day)->where('source', 'Walk-in')->where('status', '!=', 'Cancelled')
            ->when($exceptQueueId, fn ($query) => $query->where('id', '!=', $exceptQueueId))->count();
    }

    public static function appointmentsBooked(string $date, ?string $except = null): int
    {
        return DB::table('shared_appointments')->where('date', $date)
            ->whereNotIn('status', self::RELEASED_APPOINTMENT_STATUSES)
            ->when($except, fn ($query) => $query->where('id', '!=', $except))
            ->count();
    }

    /** @return array{limit:?int,registered:int,remaining:?int,full:bool,day:string} */
    public static function walkIn(?string $day = null, ?array $settings = null, ?string $exceptQueueId = null): array
    {
        $day ??= QueueNumber::today();
        $limit = self::limits($settings)['walkIn'];
        $registered = self::walkInRegistered($day, $exceptQueueId);

        return ['limit' => $limit, 'registered' => $registered, 'remaining' => $limit === null ? null : max(0, $limit - $registered), 'full' => $limit !== null && $registered >= $limit, 'day' => $day];
    }

    /** @return array{limit:?int,booked:int,remaining:?int,full:bool,date:string} */
    public static function appointment(string $date, ?string $except = null, ?array $settings = null): array
    {
        $limit = self::limits($settings)['appointment'];
        $booked = self::appointmentsBooked($date, $except);

        return ['limit' => $limit, 'booked' => $booked, 'remaining' => $limit === null ? null : max(0, $limit - $booked), 'full' => $limit !== null && $booked >= $limit, 'date' => $date];
    }

    public static function walkInFullMessage(array $status): string
    {
        return 'Walk-in capacity for today is full ('.$status['registered'].' of '.$status['limit'].' registered). Request an appointment or return on the next opening day.';
    }

    public static function requireWalkInSpace(?string $day = null, ?string $exceptQueueId = null): void
    {
        $status = self::walkIn($day, null, $exceptQueueId);
        abort_if($status['full'], 409, self::walkInFullMessage($status));
    }

    public static function requireAppointmentSpace(string $date, ?string $except = null): void
    {
        $status = self::appointment($date, $except);
        abort_if($status['full'], 409, 'Appointments for this date are fully booked. Choose another date.');
    }
}
