<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AppointmentSlots
{
    public static function offices(): array
    {
        return ['Office of Student Services'];
    }

    public static function slots(string $date, string $office, ?string $except = null, ?string $serviceKey = null): array
    {
        return array_values(array_map(fn ($slot) => $slot['time'], array_filter(self::availability($date, $office, $except, $serviceKey), fn ($slot) => $slot['available'])));
    }

    /**
     * Slot length and capacity come from the intake capacity configuration. A slot is occupied by appointments
     * that hold capacity (IntakeCapacity::OCCUPYING), the same rule that counts the date's capacity.
     */
    public static function availability(string $date, string $office, ?string $except = null, ?string $serviceKey = null, ?array $capacity = null): array
    {
        abort_unless(in_array($office, self::offices(), true), 422, 'Choose an available office.');
        $capacity ??= IntakeCapacity::appointment($date, $except);
        if (! $capacity['configured']) return [];
        $slotMinutes = $capacity['slotMinutes'];
        $perSlot = $capacity['perSlot'];
        $counts = [];
        $query = IntakeCapacity::occupying(DB::table('shared_appointments')->where('date', $date));
        if ($except) $query->where('id', '!=', $except);
        foreach ($query->get(['time', 'status']) as $row) {
            $time = substr((string) $row->time, 0, 5);
            $counts[$time] ??= ['pending' => 0, 'confirmed' => 0];
            $counts[$time][$row->status === 'Requested' ? 'pending' : 'confirmed']++;
        }
        // When the date's limit is reached, or booking for the date is paused, every slot on that date closes.
        // The global pause (new visitor requests, all dates) is enforced where requests are submitted.
        $dayFull = $capacity['full'];
        $paused = $capacity['datePaused'];
        $slots = [];
        $calendar = IntakeCapacity::calendar();
        $serviceSlots = $serviceKey === 'student_id' ? ($calendar['studentIdSlots'] ?? null) : null;
        $now = CarbonImmutable::now('Asia/Manila');
        foreach (IntakeCapacity::slotTimes($date, $calendar, $slotMinutes) as $time) {
            if (! IntakeCapacity::withinStudentIdHours($serviceSlots, $time, $slotMinutes)) continue;
            $at = CarbonImmutable::parse($date.' '.$time, 'Asia/Manila');
            $pending = 0; $confirmed = 0;
            foreach ($counts as $reservedTime => $count) {
                $reserved = CarbonImmutable::parse($date.' '.$reservedTime, 'Asia/Manila');
                if ($reserved < $at->addMinutes($slotMinutes) && $reserved->addMinutes($slotMinutes) > $at) {
                    $pending += $count['pending']; $confirmed += $count['confirmed'];
                }
            }
            $occupied = $pending + $confirmed;
            $past = $at <= $now;
            $closed = $dayFull || $paused;
            $slots[] = ['time' => $time, 'capacity' => $perSlot, 'occupied' => $occupied, 'pending' => $pending, 'confirmed' => $confirmed,
                'remaining' => $closed ? 0 : max(0, $perSlot - $occupied), 'available' => ! $past && ! $closed && $occupied < $perSlot,
                'status' => $past ? 'past' : ($paused ? 'paused' : ($occupied >= $perSlot || $dayFull ? 'full' : 'available'))];
        }
        return $slots;
    }

    /**
     * Call while holding the office_calendar row lock, shared by booking and calendar updates.
     * A paused date accepts no new reservation; an appointment already on that date may keep or change its time.
     */
    public static function reserve(string $date, string $time, string $office, ?string $except = null, ?string $serviceKey = null): void
    {
        DailyCapacity::requireAppointmentSpace($date, $except);
        $day = IntakeCapacity::day($date);
        $currentDate = $except ? DB::table('shared_appointments')->where('id', $except)->value('date') : null;
        abort_if($day['appointmentPaused'] && $currentDate !== $date, 409, 'Appointment booking for this date is paused. Choose another date.');
        $capacity = IntakeCapacity::appointment($date, $except);
        if ($currentDate === $date) $capacity['datePaused'] = false;
        $available = array_values(array_map(fn ($slot) => $slot['time'], array_filter(self::availability($date, $office, $except, $serviceKey, $capacity), fn ($slot) => $slot['available'])));
        abort_unless(in_array($time, $available, true), 409, 'This slot is unavailable. Refresh availability and choose another time.');
    }
}
