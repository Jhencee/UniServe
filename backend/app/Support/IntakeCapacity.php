<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Automatic daily intake capacity, calculated from configured office resources.
 *
 * Walk-ins: floor((counters x open minutes - shared appointment minutes) / standard service minutes).
 *   Shared appointment minutes apply only when appointments are served at the walk-in counters
 *   (appointmentCounterMode = shared): each appointment holding a slot that day uses one slot of counter time.
 * Appointments: bookable slots x appointments per slot (capped at that day's counters when shared).
 *
 * The effective limit is the lower of the calculated capacity and a manual override. A date-specific override
 * (intake_capacity_days) wins over a standing override (walkInDailyLimit / appointmentDailyLimit). When required
 * configuration is missing the result is "not configured" and callers must refuse new intake.
 *
 * Counts are kept separate: walk-ins are queue rows with source Walk-in for the operating day; appointments are
 * shared_appointments rows holding a slot on the date (see OCCUPYING). Everything here is read-only; checks that
 * guard a registration must run inside the transaction holding the office_calendar row lock.
 */
final class IntakeCapacity
{
    public const TIMEZONE = 'Asia/Manila';
    public const WALK_IN_MODES = ['automatic', 'closed', 'scheduled', 'extra'];
    public const COUNTER_MODES = ['shared', 'separate'];
    /** Appointment statuses that hold their slot and the date's capacity. Unfinished counts only with a linked visit. */
    public const OCCUPYING = ['Requested', 'Booked', 'Checked-in', 'Completed', 'No-show'];
    public const ACTIVE_APPOINTMENT = ['Requested', 'Booked', 'Checked-in'];
    public const MAX_COUNTERS = 50;

    public static function settings(): array
    {
        if (! Schema::hasTable('shared_system_settings')) return [];
        return json_decode(DB::table('shared_system_settings')->where('id', 1)->value('payload') ?? '{}', true) ?? [];
    }

    /** Normalized global configuration. Missing values stay null; nothing is invented. */
    public static function config(?array $settings = null): array
    {
        $settings ??= self::settings();
        $raw = is_array($settings['intakeCapacity'] ?? null) ? $settings['intakeCapacity'] : [];
        $int = static function ($value, int $min, int $max): ?int {
            if ($value === null || $value === '' || ! is_numeric($value)) return null;
            $value = (int) $value;
            return $value >= $min && $value <= $max ? $value : null;
        };
        $mode = $raw['appointmentCounterMode'] ?? null;

        return [
            'walkInCounters' => $int($raw['walkInCounters'] ?? null, 1, self::MAX_COUNTERS),
            'walkInServiceMinutes' => $int($raw['walkInServiceMinutes'] ?? null, 1, 240),
            'appointmentCounterMode' => in_array($mode, self::COUNTER_MODES, true) ? $mode : null,
            'appointmentSlotMinutes' => $int($raw['appointmentSlotMinutes'] ?? null, 5, 240),
            'appointmentsPerSlot' => $int($raw['appointmentsPerSlot'] ?? null, 1, self::MAX_COUNTERS),
            // Pre-existing walk-in cutoff rules (30 and 15 minutes) remain the values when none is stored.
            'walkInCutoffMinutes' => $int($raw['walkInCutoffMinutes'] ?? ($settings['walkInCutoffMinutes'] ?? null), 0, 240) ?? 30,
            'walkInBufferMinutes' => $int($raw['walkInBufferMinutes'] ?? ($settings['walkInBufferMinutes'] ?? null), 0, 120) ?? 15,
            'appointmentBookingPaused' => (bool) ($raw['appointmentBookingPaused'] ?? false),
        ];
    }

    /** The stored decisions for one date, or the automatic defaults. */
    public static function day(string $date, bool $lock = false): array
    {
        $row = Schema::hasTable('intake_capacity_days')
            ? DB::table('intake_capacity_days')->where('date', $date)->when($lock, fn ($q) => $q->lockForUpdate())->first()
            : null;

        return [
            'date' => $date,
            'exists' => (bool) $row,
            'walkInCounters' => $row && $row->walk_in_counters ? (int) $row->walk_in_counters : null,
            'walkInLimit' => $row && $row->walk_in_limit ? (int) $row->walk_in_limit : null,
            'appointmentLimit' => $row && $row->appointment_limit ? (int) $row->appointment_limit : null,
            'walkInMode' => $row && in_array($row->walk_in_mode, self::WALK_IN_MODES, true) ? $row->walk_in_mode : 'automatic',
            'walkInCutoffAt' => $row->walk_in_cutoff_at ?? null,
            'appointmentPaused' => (bool) ($row->appointment_paused ?? false),
            'revision' => (int) ($row->revision ?? 0),
            'updatedBy' => $row->updated_by ?? null,
        ];
    }

    /** Restrict an appointments query to rows holding a slot (and the date's capacity). */
    public static function occupying(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->whereIn('status', self::OCCUPYING)
                ->orWhere(fn ($u) => $u->where('status', 'Unfinished')->whereNotNull('queue_id'));
        });
    }

    public static function appointmentsHeld(string $date, ?string $except = null): int
    {
        if (! Schema::hasTable('shared_appointments')) return 0;
        return self::occupying(DB::table('shared_appointments')->where('date', $date))
            ->when($except, fn ($q) => $q->where('id', '!=', $except))->count();
    }

    public static function walkInsRegistered(string $date, ?string $exceptQueueId = null): int
    {
        if (! Schema::hasTable('queues') || ! Schema::hasColumn('queues', 'day_key')) return 0;
        return DB::table('queues')->where('day_key', $date)->where('source', 'Walk-in')->where('status', '!=', 'Cancelled')
            ->when($exceptQueueId, fn ($q) => $q->where('id', '!=', $exceptQueueId))->count();
    }

    public static function calendar(): array
    {
        return Schema::hasTable('office_calendar') ? (OfficeCalendar::get() ?? []) : [];
    }

    public static function openMinutes(array $ranges): int
    {
        $minutes = 0;
        foreach ($ranges as [$start, $end]) {
            [$sh, $sm] = array_map('intval', explode(':', $start));
            [$eh, $em] = array_map('intval', explode(':', $end));
            $minutes += max(0, ($eh * 60 + $em) - ($sh * 60 + $sm));
        }
        return $minutes;
    }

    /** Slot start times for a date under the configured slot length (every service). */
    public static function slotTimes(string $date, array $calendar, int $slotMinutes): array
    {
        $times = [];
        foreach ($calendar ? OfficeCalendar::intervals($date, $calendar) : [] as [$start, $end]) {
            $at = CarbonImmutable::parse($date.' '.$start, self::TIMEZONE);
            $until = CarbonImmutable::parse($date.' '.$end, self::TIMEZONE);
            while ($at->addMinutes($slotMinutes) <= $until) { $times[] = $at->format('H:i'); $at = $at->addMinutes($slotMinutes); }
        }
        return $times;
    }

    /**
     * Student ID appointment hours are stored as 30-minute window starts (the calendar editor's step). A slot is
     * offered for student ID only when its whole length fits inside those hours, so the hours keep their meaning
     * whatever slot length the Super Admin configures. With 30-minute slots this equals an exact time match.
     */
    public static function withinStudentIdHours(?array $windows, string $time, int $slotMinutes): bool
    {
        if ($windows === null) return true;
        $minute = fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $covered = [];
        foreach ($windows as $start) for ($m = $minute($start); $m < $minute($start) + 30; $m++) $covered[$m] = true;
        for ($m = $minute($time); $m < $minute($time) + $slotMinutes; $m++) if (! isset($covered[$m])) return false;
        return true;
    }

    private static function standing(array $settings): array
    {
        return DailyCapacity::limits($settings);
    }

    private static function override(?int $date, ?int $standing): array
    {
        if ($date !== null) return [$date, 'date'];
        if ($standing !== null) return [$standing, 'standing'];
        return [null, null];
    }

    /** Walk-in capacity for an operating day. */
    public static function walkIn(string $date, ?string $exceptQueueId = null, ?array $settings = null): array
    {
        $settings ??= self::settings();
        $config = self::config($settings);
        $day = self::day($date);
        $calendar = self::calendar();
        $ranges = $calendar ? OfficeCalendar::intervals($date, $calendar) : [];
        $open = self::openMinutes($ranges);
        $counters = $day['walkInCounters'] ?? $config['walkInCounters'];
        $service = $config['walkInServiceMinutes'];
        $mode = $config['appointmentCounterMode'];

        $missing = [];
        if ($counters === null) $missing[] = 'walk-in counters';
        if ($service === null) $missing[] = 'standard walk-in service minutes';
        if ($mode === null) $missing[] = 'where appointments are served';
        if ($mode === 'shared' && $config['appointmentSlotMinutes'] === null) $missing[] = 'appointment slot minutes';
        $configured = ! $missing;

        $held = $mode === 'shared' ? self::appointmentsHeld($date) : 0;
        $sharedMinutes = $mode === 'shared' && $config['appointmentSlotMinutes'] ? $held * $config['appointmentSlotMinutes'] : 0;
        $calculated = $configured ? max(0, intdiv(max(0, $counters * $open - $sharedMinutes), $service)) : null;

        [$override, $overrideSource] = self::override($day['walkInLimit'], self::standing($settings)['walkIn']);
        $limit = $configured ? ($override === null ? $calculated : min($calculated, $override)) : null;
        $registered = self::walkInsRegistered($date, $exceptQueueId);
        $paused = $day['walkInMode'] === 'closed';

        $reasons = [];
        if (! $configured) $reasons[] = ['code' => 'not_configured', 'text' => 'Capacity is not configured. Missing: '.implode(', ', $missing).'.'];
        if (! $ranges) $reasons[] = ['code' => 'office_closed', 'text' => 'The office is closed on this date.'];
        if ($paused) $reasons[] = ['code' => 'paused', 'text' => 'Walk-in registration is paused for this date.'];
        if ($day['walkInMode'] === 'scheduled') $reasons[] = ['code' => 'scheduled', 'text' => 'Walk-in intake closes early at a scheduled time.'];
        if ($configured && $override !== null && $override > $calculated) $reasons[] = ['code' => 'override_capped', 'text' => 'The manual limit is higher than the calculated capacity, so the calculated capacity applies.'];
        if ($sharedMinutes > 0) $reasons[] = ['code' => 'shared_appointments', 'text' => $held.' '.($held === 1 ? 'appointment uses' : 'appointments use').' '.$sharedMinutes.' minutes of shared counter time.'];
        if ($limit !== null && $registered >= $limit) $reasons[] = ['code' => 'full', 'text' => 'Walk-in capacity for this date is full.'];

        return [
            'date' => $date, 'configured' => $configured, 'missing' => $missing,
            'counters' => $counters, 'countersSource' => $day['walkInCounters'] !== null ? 'date' : ($counters !== null ? 'default' : null),
            'serviceMinutes' => $service, 'openMinutes' => $open, 'sharedAppointmentMinutes' => $sharedMinutes,
            'calculated' => $calculated, 'override' => $override, 'overrideSource' => $overrideSource,
            'mode' => $override === null ? 'automatic' : 'manual',
            'limit' => $limit, 'registered' => $registered,
            'remaining' => $limit === null ? null : max(0, $limit - $registered),
            'full' => $limit !== null && $registered >= $limit,
            'paused' => $paused, 'intakeMode' => $day['walkInMode'], 'officeOpenDay' => (bool) $ranges,
            'reasons' => $reasons,
        ];
    }

    /** Appointment capacity for a date. */
    public static function appointment(string $date, ?string $except = null, ?array $settings = null): array
    {
        $settings ??= self::settings();
        $config = self::config($settings);
        $day = self::day($date);
        $calendar = self::calendar();
        $slotMinutes = $config['appointmentSlotMinutes'];
        $perSlot = $config['appointmentsPerSlot'];

        $missing = [];
        if ($slotMinutes === null) $missing[] = 'appointment slot minutes';
        if ($perSlot === null) $missing[] = 'appointments per slot';
        $counters = $day['walkInCounters'] ?? $config['walkInCounters'];
        if ($config['appointmentCounterMode'] === 'shared' && $counters === null) $missing[] = 'walk-in counters (appointments share them)';
        $configured = ! $missing;
        $effectivePerSlot = $configured ? ($config['appointmentCounterMode'] === 'shared' ? min($perSlot, $counters) : $perSlot) : null;

        $slots = $configured ? count(self::slotTimes($date, $calendar, $slotMinutes)) : 0;
        $calculated = $configured ? $slots * $effectivePerSlot : null;
        [$override, $overrideSource] = self::override($day['appointmentLimit'], self::standing($settings)['appointment']);
        $limit = $configured ? ($override === null ? $calculated : min($calculated, $override)) : null;
        $booked = self::appointmentsHeld($date, $except);
        $globalPaused = $config['appointmentBookingPaused'];

        $reasons = [];
        if (! $configured) $reasons[] = ['code' => 'not_configured', 'text' => 'Capacity is not configured. Missing: '.implode(', ', $missing).'.'];
        if ($configured && ! $slots) $reasons[] = ['code' => 'office_closed', 'text' => 'The office has no appointment hours on this date.'];
        if ($globalPaused) $reasons[] = ['code' => 'paused_all', 'text' => 'New appointment requests are paused for all dates.'];
        if ($day['appointmentPaused']) $reasons[] = ['code' => 'paused', 'text' => 'Appointment booking is paused for this date.'];
        if ($configured && $effectivePerSlot < $perSlot) $reasons[] = ['code' => 'counters_limit_slots', 'text' => 'Only '.$effectivePerSlot.' of '.$perSlot.' appointments per slot can be served with the counters available.'];
        if ($configured && $override !== null && $override > $calculated) $reasons[] = ['code' => 'override_capped', 'text' => 'The manual limit is higher than the calculated capacity, so the calculated capacity applies.'];
        if ($limit !== null && $booked >= $limit) $reasons[] = ['code' => 'full', 'text' => 'Appointments for this date are fully booked.'];

        return [
            'date' => $date, 'configured' => $configured, 'missing' => $missing,
            'slotMinutes' => $slotMinutes, 'perSlot' => $effectivePerSlot, 'configuredPerSlot' => $perSlot, 'slots' => $slots,
            'calculated' => $calculated, 'override' => $override, 'overrideSource' => $overrideSource,
            'mode' => $override === null ? 'automatic' : 'manual',
            'limit' => $limit, 'booked' => $booked,
            'remaining' => $limit === null ? null : max(0, $limit - $booked),
            'full' => $limit !== null && $booked >= $limit,
            'paused' => $globalPaused || $day['appointmentPaused'], 'datePaused' => $day['appointmentPaused'], 'globalPaused' => $globalPaused,
            'reasons' => $reasons,
        ];
    }

    public static function notConfiguredMessage(): string
    {
        return 'Registration is not available right now because daily capacity has not been set up. Please contact OSS or try again later.';
    }
}
