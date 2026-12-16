<?php
namespace App\Http\Controllers;

use App\Support\{AppointmentSlots, DailyCapacity, IntakeCapacity, StaffAuth, SystemAudit};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily intake capacity for Walk-ins and Appointments.
 *
 * - Admin and Super Admin: view capacity for any date; change that date's counters, overrides and pauses; pause
 *   new appointment requests for all dates; change or clear the standing limits (the manual limits that existed
 *   before automatic capacity).
 * - Super Admin only: the global configuration (default counters, standard service minutes, where appointments are
 *   served, slot length and appointments per slot, cutoff and buffer).
 * Every change is audited, guarded by a revision, and made under the office_calendar lock used by registration.
 */
class CapacityController extends Controller
{
    private function staff(Request $request): object
    {
        $user = StaffAuth::user($request);
        abort_unless(in_array($user->role, ['ADMIN', 'SUPER_ADMIN'], true), 403, 'Admin access required.');
        return $user;
    }

    private function summary(?string $date = null, ?object $user = null): array
    {
        $settings = DB::table('shared_system_settings')->where('id', 1)->first();
        $payload = json_decode($settings->payload ?? '{}', true) ?? [];
        $date ??= now('Asia/Manila')->toDateString();

        return [
            'limits' => DailyCapacity::limits($payload),
            'walkIn' => DailyCapacity::walkIn($date, $payload),
            'appointment' => DailyCapacity::appointment($date, null, $payload),
            'revision' => (int) ($settings->revision ?? 0),
            'date' => $date,
            'today' => now('Asia/Manila')->toDateString(),
            'details' => ['walkIn' => IntakeCapacity::walkIn($date, null, $payload), 'appointment' => IntakeCapacity::appointment($date, null, $payload)],
            'day' => IntakeCapacity::day($date),
            'config' => IntakeCapacity::config($payload),
            'canConfigure' => $user?->role === 'SUPER_ADMIN',
        ];
    }

    private function broadcast(): void
    {
        if (config('broadcasting.default') === 'reverb') {
            try { event(new \App\Events\PortalChanged('settings', ['private-office', 'public-queue'])); } catch (\Throwable $e) { report($e); }
        }
    }

    public function show(Request $request)
    {
        $user = $this->staff($request);
        $data = $request->validate(['date' => 'nullable|date_format:Y-m-d']);
        return response()->json($this->summary($data['date'] ?? null, $user))->header('Cache-Control', 'no-store, private');
    }

    /** Standing manual limits (every day). Kept for compatibility; a date-specific override takes precedence. */
    public function update(Request $request)
    {
        $user = $this->staff($request);
        $data = $request->validate([
            'walkInDailyLimit' => 'present|nullable|integer|min:1|max:'.DailyCapacity::MAX_LIMIT,
            'appointmentDailyLimit' => 'present|nullable|integer|min:1|max:'.DailyCapacity::MAX_LIMIT,
            'revision' => 'required|integer|min:0',
        ], [
            'walkInDailyLimit.min' => 'Enter a walk-in limit of at least 1, or leave it blank for no daily limit.',
            'appointmentDailyLimit.min' => 'Enter an appointment limit of at least 1, or leave it blank for no daily limit.',
        ]);
        DB::transaction(function () use ($data, $user) {
            // Same lock as visit and appointment creation, so a limit change and a registration never interleave.
            DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
            $row = DB::table('shared_system_settings')->where('id', 1)->lockForUpdate()->first();
            abort_unless($row && (int) $row->revision === (int) $data['revision'], 409, 'Capacity settings changed. Reload and try again.');
            $payload = json_decode($row->payload, true) ?? [];
            $label = static fn ($value) => $value === null ? 'No daily limit' : (string) $value;
            $changes = [];
            foreach (['walkInDailyLimit' => 'Daily walk-in limit', 'appointmentDailyLimit' => 'Daily appointment limit'] as $key => $field) {
                $before = DailyCapacity::limits($payload)[$key === 'walkInDailyLimit' ? 'walkIn' : 'appointment'];
                if ($before !== $data[$key]) $changes[] = ['field' => $field, 'from' => $label($before), 'to' => $label($data[$key])];
                $payload[$key] = $data[$key];
            }
            DB::table('shared_system_settings')->where('id', 1)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1]);
            if ($changes) SystemAudit::record($user, 'Settings', 'Updated daily intake capacity', null, $changes);
        });
        $this->broadcast();

        return response()->json($this->summary(null, $user));
    }

    /** One date's counters, date-specific overrides and pauses. Existing registrations are never cancelled. */
    public function updateDay(Request $request)
    {
        $user = $this->staff($request);
        $today = now('Asia/Manila')->toDateString();
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:'.$today,
            'revision' => 'required|integer|min:0',
            'walkInCounters' => 'present|nullable|integer|min:1|max:'.IntakeCapacity::MAX_COUNTERS,
            'walkInLimit' => 'present|nullable|integer|min:1|max:'.DailyCapacity::MAX_LIMIT,
            'appointmentLimit' => 'present|nullable|integer|min:1|max:'.DailyCapacity::MAX_LIMIT,
            'walkInPaused' => 'required|boolean',
            'appointmentPaused' => 'required|boolean',
        ], ['date.after_or_equal' => 'Choose today or a future date.']);
        DB::transaction(function () use ($data, $user, $today) {
            DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
            $before = IntakeCapacity::day($data['date'], true);
            abort_unless($before['revision'] === (int) $data['revision'], 409, 'Capacity for this date changed. Reload and try again.');
            $mode = $before['walkInMode'];
            $cutoffAt = $before['walkInCutoffAt'];
            if ($data['walkInPaused'] && $mode !== 'closed') { $mode = 'closed'; $cutoffAt = $data['date'] === $today ? CarbonImmutable::now('Asia/Manila')->toIso8601String() : null; }
            if (! $data['walkInPaused'] && $mode === 'closed') { $mode = 'automatic'; $cutoffAt = null; }
            $values = ['walk_in_counters' => $data['walkInCounters'], 'walk_in_limit' => $data['walkInLimit'], 'appointment_limit' => $data['appointmentLimit'],
                'walk_in_mode' => $mode, 'walk_in_cutoff_at' => $cutoffAt, 'appointment_paused' => $data['appointmentPaused'],
                'revision' => $before['revision'] + 1, 'updated_by' => $user->id, 'updated_at' => now()];
            if ($before['exists']) DB::table('intake_capacity_days')->where('date', $data['date'])->update($values);
            else DB::table('intake_capacity_days')->insert($values + ['date' => $data['date'], 'created_at' => now()]);

            // A manual limit may lower capacity, never raise it above what the configured resources support.
            $walkIn = IntakeCapacity::walkIn($data['date']);
            $appointment = IntakeCapacity::appointment($data['date']);
            foreach ([['walkInLimit', $walkIn, 'walk-in'], ['appointmentLimit', $appointment, 'appointment']] as [$key, $status, $label]) {
                if ($data[$key] === null || $data[$key] === $before[$key]) continue;
                if (! $status['configured']) throw ValidationException::withMessages([$key => 'Set up '.$label.' capacity before adding a manual limit.']);
                if ($data[$key] > $status['calculated']) throw ValidationException::withMessages([$key => 'The '.$label.' limit cannot be more than the calculated capacity of '.$status['calculated'].' for this date.']);
            }

            $text = static fn ($v) => $v === null ? 'Automatic' : (is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v);
            $changes = [];
            foreach (['walkInCounters' => 'Counters serving walk-ins', 'walkInLimit' => 'Walk-in limit for this date', 'appointmentLimit' => 'Appointment limit for this date', 'appointmentPaused' => 'Appointment booking paused'] as $key => $field) {
                if ($before[$key] !== $data[$key]) $changes[] = ['field' => $field, 'from' => $text($before[$key]), 'to' => $text($data[$key])];
            }
            if (($before['walkInMode'] === 'closed') !== $data['walkInPaused']) $changes[] = ['field' => 'Walk-in registration paused', 'from' => $text($before['walkInMode'] === 'closed'), 'to' => $text($data['walkInPaused'])];
            if ($changes) SystemAudit::record($user, 'Settings', 'Updated intake capacity for a date', $data['date'], $changes);
        });
        $this->broadcast();

        return response()->json($this->summary($data['date'], $user));
    }

    /** Pause or resume new visitor appointment requests for all dates. */
    public function appointmentBooking(Request $request)
    {
        $user = $this->staff($request);
        $data = $request->validate(['paused' => 'required|boolean', 'revision' => 'required|integer|min:0', 'date' => 'nullable|date_format:Y-m-d']);
        DB::transaction(function () use ($data, $user) {
            DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
            $row = DB::table('shared_system_settings')->where('id', 1)->lockForUpdate()->first();
            abort_unless($row && (int) $row->revision === (int) $data['revision'], 409, 'Capacity settings changed. Reload and try again.');
            $payload = json_decode($row->payload, true) ?? [];
            $before = IntakeCapacity::config($payload)['appointmentBookingPaused'];
            if ($before === $data['paused']) return;
            $payload['intakeCapacity'] = array_merge(is_array($payload['intakeCapacity'] ?? null) ? $payload['intakeCapacity'] : [], ['appointmentBookingPaused' => $data['paused']]);
            DB::table('shared_system_settings')->where('id', 1)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1]);
            SystemAudit::record($user, 'Settings', $data['paused'] ? 'Paused new appointment requests' : 'Resumed new appointment requests', null, [['field' => 'New appointment requests', 'from' => $before ? 'Paused' : 'Open', 'to' => $data['paused'] ? 'Paused' : 'Open']]);
        });
        $this->broadcast();

        return response()->json($this->summary($data['date'] ?? null, $user));
    }

    /** Global capacity configuration. Super Admin only. */
    public function updateConfig(Request $request)
    {
        $user = StaffAuth::user($request, 'SUPER_ADMIN');
        $data = $request->validate([
            'revision' => 'required|integer|min:0',
            'walkInCounters' => 'required|integer|min:1|max:'.IntakeCapacity::MAX_COUNTERS,
            'walkInServiceMinutes' => 'required|integer|min:1|max:240',
            'appointmentCounterMode' => 'required|in:'.implode(',', IntakeCapacity::COUNTER_MODES),
            'appointmentSlotMinutes' => 'required|integer|min:5|max:240|multiple_of:5',
            'appointmentsPerSlot' => 'required|integer|min:1|max:'.IntakeCapacity::MAX_COUNTERS,
            'walkInCutoffMinutes' => 'required|integer|min:0|max:240',
            'walkInBufferMinutes' => 'required|integer|min:0|max:120',
        ], [
            'walkInServiceMinutes.required' => 'Enter the standard minutes a counter spends on one walk-in visitor.',
            'appointmentSlotMinutes.multiple_of' => 'Use a slot length in 5-minute steps.',
        ]);
        if ($data['appointmentCounterMode'] === 'shared' && $data['appointmentsPerSlot'] > $data['walkInCounters']) {
            throw ValidationException::withMessages(['appointmentsPerSlot' => 'When appointments are served at the walk-in counters, appointments per slot cannot exceed the number of counters.']);
        }
        DB::transaction(function () use ($data, $user) {
            DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
            $row = DB::table('shared_system_settings')->where('id', 1)->lockForUpdate()->first();
            abort_unless($row && (int) $row->revision === (int) $data['revision'], 409, 'Capacity settings changed. Reload and try again.');
            $payload = json_decode($row->payload, true) ?? [];
            $before = IntakeCapacity::config($payload);
            // A new slot length must still fit inside the Student ID appointment hours, or student ID booking would silently stop.
            $idHours = IntakeCapacity::calendar()['studentIdSlots'] ?? null;
            if ($idHours && $before['appointmentSlotMinutes'] !== $data['appointmentSlotMinutes']) {
                $fits = false;
                $calendar = IntakeCapacity::calendar();
                for ($day = CarbonImmutable::now('Asia/Manila')->startOfDay(), $i = 0; $i < 14 && ! $fits; $i++, $day = $day->addDay()) {
                    foreach (IntakeCapacity::slotTimes($day->toDateString(), $calendar, $data['appointmentSlotMinutes']) as $time) {
                        if (IntakeCapacity::withinStudentIdHours($idHours, $time, $data['appointmentSlotMinutes'])) { $fits = true; break; }
                    }
                }
                if (! $fits) throw ValidationException::withMessages(['appointmentSlotMinutes' => 'No '.$data['appointmentSlotMinutes'].'-minute slot fits inside the Student ID appointment hours. Widen those hours in the office calendar first, or keep the current slot length.']);
            }
            $next = array_merge(is_array($payload['intakeCapacity'] ?? null) ? $payload['intakeCapacity'] : [], array_diff_key($data, ['revision' => true]));
            $payload['intakeCapacity'] = $next;
            DB::table('shared_system_settings')->where('id', 1)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1]);
            $labels = ['walkInCounters' => 'Default walk-in counters', 'walkInServiceMinutes' => 'Standard walk-in service minutes', 'appointmentCounterMode' => 'Where appointments are served',
                'appointmentSlotMinutes' => 'Appointment slot minutes', 'appointmentsPerSlot' => 'Appointments per slot', 'walkInCutoffMinutes' => 'Walk-in cutoff before closing (minutes)', 'walkInBufferMinutes' => 'Walk-in safety buffer (minutes)'];
            $changes = [];
            foreach ($labels as $key => $field) if ($before[$key] !== $data[$key]) $changes[] = ['field' => $field, 'from' => $before[$key] === null ? 'Not configured' : (string) $before[$key], 'to' => (string) $data[$key]];
            if ($changes) SystemAudit::record($user, 'Settings', 'Updated intake capacity configuration', null, $changes);
        });
        $this->broadcast();

        return response()->json($this->summary(null, $user));
    }

    /**
     * Public: which dates in a range can still take appointment requests, so the visitor calendar can mark full dates.
     * Returns only a status per date, never counts or records.
     */
    public function appointmentDates(Request $request)
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'days' => 'nullable|integer|min:1|max:62', 'serviceKey' => 'nullable|string|max:100']);
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        $from = CarbonImmutable::parse($data['from'], 'Asia/Manila')->startOfDay();
        $globalPaused = IntakeCapacity::config()['appointmentBookingPaused'];
        $dates = [];
        for ($i = 0, $days = (int) ($data['days'] ?? 42); $i < $days; $i++) {
            $date = $from->addDays($i);
            $key = $date->toDateString();
            if ($date < $today) { $dates[$key] = 'past'; continue; }
            $capacity = IntakeCapacity::appointment($key);
            if (! $capacity['configured']) { $dates[$key] = 'unavailable'; continue; }
            if (! $capacity['slots']) { $dates[$key] = 'closed'; continue; }
            if ($globalPaused || $capacity['datePaused']) { $dates[$key] = 'paused'; continue; }
            if ($capacity['full']) { $dates[$key] = 'full'; continue; }
            $open = array_filter(AppointmentSlots::availability($key, 'Office of Student Services', null, $data['serviceKey'] ?? null, $capacity), fn ($slot) => $slot['available']);
            $dates[$key] = $open ? 'available' : 'full';
        }

        return response()->json(['dates' => $dates])->header('Cache-Control', 'no-store');
    }
}
