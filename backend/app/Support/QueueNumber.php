<?php
namespace App\Support;

use Illuminate\Support\Facades\{DB, Schema};

/**
 * Queue numbers are issued per operating day (Asia/Manila) from two independent sequences:
 * Appointments use A-001, A-002, ... and Walk-ins use W-001, W-002, ...
 * Numbers are never reused on the same day, including after a cancellation, so records stay unambiguous.
 */
final class QueueNumber
{
    public const APPOINTMENT = 'A';
    public const WALK_IN = 'W';

    public static function prefix(string $source): string
    {
        return $source === 'Appointment' ? self::APPOINTMENT : self::WALK_IN;
    }

    public static function format(string $prefix, int $seq): string
    {
        return $prefix.'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Reserve the next number for a source and operating day. Call inside a database transaction:
     * the counter row is locked, so simultaneous submissions receive different numbers, and a
     * rolled-back submission does not consume one.
     *
     * @return array{prefix:string,seq:int,number:string,day:string}
     */
    public static function issue(string $source, string $day): array
    {
        abort_unless(DB::transactionLevel() > 0, 500, 'Queue numbers must be issued inside a transaction.');
        $prefix = self::prefix($source);
        DB::table('queue_counters')->insertOrIgnore(['day_key' => $day, 'prefix' => $prefix, 'last_seq' => 0]);
        $counter = DB::table('queue_counters')->where('day_key', $day)->where('prefix', $prefix)->lockForUpdate()->first();
        $seq = (int) $counter->last_seq + 1;
        DB::table('queue_counters')->where('day_key', $day)->where('prefix', $prefix)->update(['last_seq' => $seq]);

        return ['prefix' => $prefix, 'seq' => $seq, 'number' => self::format($prefix, $seq), 'day' => $day];
    }

    /** Column values recording the operating day on a queue row, when the schema has the column. */
    public static function queueDayColumns(string $day): array
    {
        return Schema::hasColumn('queues', 'day_key') ? ['day_key' => $day] : [];
    }

    /** Column values recording an appointment's queue number, when the schema has the columns. */
    public static function appointmentColumns(array $issued): array
    {
        return Schema::hasColumn('shared_appointments', 'queue_number') ? ['queue_number' => $issued['number'], 'queue_day' => $issued['day']] : [];
    }

    /** The queue number currently held by an appointment: the indexed columns first, its stored record otherwise. */
    public static function forAppointment(object $row, array $payload): array
    {
        $number = ($row->queue_number ?? null) ?: ($payload['queueNumber'] ?? null);
        $day = ($row->queue_day ?? null) ?: ($payload['queueDay'] ?? null);
        return ['number' => $number, 'day' => $day];
    }

    /** Issue numbers only when the operating day arrives, in scheduled-time order. */
    public static function assignAppointmentsForDay(string $day): void
    {
        DB::transaction(function () use ($day) {
            $rows = DB::table('shared_appointments')->where('date', $day)
                ->whereIn('status', ['Booked', 'Checked-in'])->orderBy('time')->orderBy('created_at')->orderBy('id')
                ->lockForUpdate()->get();
            foreach ($rows as $row) {
                $payload = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload), true) ?? [];
                $current = self::forAppointment($row, $payload);
                if ($current['number'] && $current['day'] === $day) continue;
                $issued = self::issue('Appointment', $day);
                $payload['queueNumber'] = $issued['number'];
                $payload['queueDay'] = $day;
                DB::table('shared_appointments')->where('id', $row->id)->update(
                    self::appointmentColumns($issued) + ['payload' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload)), 'updated_at' => now()]
                );
            }
        });
    }

    public static function today(): string
    {
        return now('Asia/Manila')->toDateString();
    }
}
