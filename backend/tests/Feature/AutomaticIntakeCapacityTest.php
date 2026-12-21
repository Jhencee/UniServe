<?php
use App\Support\{AppointmentSlots, IntakeCapacity, OfficeCalendar, QueueNumber, StaffAuth, VisitorAccess, WalkInCapacity};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache, DB, Hash, Schema};

/*
 * Automatic daily intake capacity: calculation from configured resources, enforcement on every intake path,
 * manual overrides, pauses, duplicates, migration safety and read-only status. Concurrency is verified
 * separately against MySQL (scripts/capacity-concurrency-mysql.php); SQLite cannot hold row locks.
 */
beforeEach(function () {
    if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') throw new RuntimeException('Capacity tests require SQLite memory.');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    Cache::flush();
    foreach (['auto-head' => 'SUPER_ADMIN', 'auto-admin' => 'ADMIN'] as $id => $role) {
        DB::table('staff_users')->insert(['id' => $id, 'username' => $id, 'email' => $id.'@example.com', 'full_name' => $id, 'role' => $role, 'password_hash' => Hash::make('CapacityFixture42!'), 'is_active' => true]);
    }
    DB::table('office_calendar')->where('id', 1)->update(['payload' => json_encode(OfficeCalendar::defaults())]);
    // Tuesday: 08:00-17:00 with a 12:00-13:00 lunch break, so 480 open minutes and sixteen 30-minute slots.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:00', 'Asia/Manila'));
});
afterEach(function () { CarbonImmutable::setTestNow(); Cache::flush(); Schema::dropAllTables(); });

function autoHeaders(string $id = 'auto-admin'): array { return ['Authorization' => 'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id', $id)->first())]; }
function autoWalkIn(int $n, array $extra = []): array
{
    return $extra + ['visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral', 'name' => 'Walk In Visitor', 'idNumber' => '2026-0000'.$n.'-SM-0', 'contact' => '09123456789', 'email' => 'walkin'.$n.'@gmail.com'];
}
function autoAppointment(int $n, string $date = '2026-10-14', ?string $time = null): array
{
    $pdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
    $requirements = \App\Support\ServiceRequirements::forVisit(json_decode(DB::table('service_catalog')->where('key', 'good_moral')->value('payload'), true), 'appointment');
    $time ??= AppointmentSlots::slots($date, 'Office of Student Services')[0] ?? '08:00';
    return ['office' => 'Office of Student Services', 'date' => $date, 'time' => $time, 'type' => 'Guest', 'name' => 'Appointment Visitor', 'email' => 'booker'.$n.'@gmail.com', 'contact' => '09123456789', 'serviceKey' => 'good_moral', 'attachments' => array_map(fn ($r) => ['name' => 'file.pdf', 'dataUrl' => $pdf, 'requirement' => $r], $requirements)];
}
function autoDay(array $values, string $date = '2026-10-13', string $as = 'auto-admin'): \Illuminate\Testing\TestResponse
{
    $revision = IntakeCapacity::day($date)['revision'];
    return test()->putJson('/api/capacity-day', $values + ['date' => $date, 'revision' => $revision, 'walkInCounters' => null, 'walkInLimit' => null, 'appointmentLimit' => null, 'walkInPaused' => false, 'appointmentPaused' => false], autoHeaders($as));
}
function autoConfig(array $values): \Illuminate\Testing\TestResponse
{
    $revision = (int) DB::table('shared_system_settings')->where('id', 1)->value('revision');
    return test()->putJson('/api/capacity-config', $values + ['revision' => $revision, 'walkInCounters' => 2, 'walkInServiceMinutes' => 10, 'appointmentCounterMode' => 'separate', 'appointmentSlotMinutes' => 30, 'appointmentsPerSlot' => 1, 'walkInCutoffMinutes' => 30, 'walkInBufferMinutes' => 15], autoHeaders('auto-head'));
}

// 13, 14: missing configuration
it('reports walk-ins as not configured until the Super Admin sets the resources, and refuses intake', function () {
    $status = IntakeCapacity::walkIn('2026-10-13');
    expect($status['configured'])->toBeFalse()->and($status['limit'])->toBeNull()
        ->and($status['missing'])->toBe(['walk-in counters', 'standard walk-in service minutes', 'where appointments are served']);
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting', false)->assertJsonPath('configured', false)->assertJsonPath('dailyLimit', null)
        ->assertJsonPath('message', IntakeCapacity::notConfiguredMessage());
    $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertConflict()->assertJsonPath('message', IntakeCapacity::notConfiguredMessage());
    expect(DB::table('queues')->count())->toBe(0)->and(DB::table('queue_counters')->count())->toBe(0);
});

it('keeps the pre-existing appointment slot rules after migration and never invents walk-in resources', function () {
    $config = IntakeCapacity::config();
    expect($config['appointmentSlotMinutes'])->toBe(30)->and($config['appointmentsPerSlot'])->toBe(1)
        ->and($config['walkInCounters'])->toBeNull()->and($config['walkInServiceMinutes'])->toBeNull()->and($config['appointmentCounterMode'])->toBeNull();
    expect(IntakeCapacity::appointment('2026-10-14')['configured'])->toBeTrue();
});

it('treats a date-specific counter count as the staff available that day', function () {
    autoConfig([])->assertOk();
    autoDay(['walkInCounters' => 3])->assertOk();
    $status = IntakeCapacity::walkIn('2026-10-13');
    expect($status['counters'])->toBe(3)->and($status['countersSource'])->toBe('date')->and($status['calculated'])->toBe(144);
    expect(IntakeCapacity::walkIn('2026-10-14')['counters'])->toBe(2);
});

// 1, 2: automatic calculation
it('calculates walk-in capacity from counters, open minutes and service minutes', function () {
    autoConfig([])->assertOk();
    $status = IntakeCapacity::walkIn('2026-10-13');
    expect($status['configured'])->toBeTrue()->and($status['openMinutes'])->toBe(480)->and($status['calculated'])->toBe(96)
        ->and($status['limit'])->toBe(96)->and($status['mode'])->toBe('automatic');
    // Closed day: no capacity, not "unlimited".
    expect(IntakeCapacity::walkIn('2026-10-18')['calculated'])->toBe(0);
});

it('reduces walk-in capacity by appointments only when they share the walk-in counters', function () {
    autoConfig([])->assertOk();
    $this->verifiedPostJson('/api/appointments', autoAppointment(1, '2026-10-14'))->assertCreated();
    expect(IntakeCapacity::walkIn('2026-10-14')['calculated'])->toBe(96);
    autoConfig(['appointmentCounterMode' => 'shared'])->assertOk();
    $shared = IntakeCapacity::walkIn('2026-10-14');
    expect($shared['sharedAppointmentMinutes'])->toBe(30)->and($shared['calculated'])->toBe(93);
    // Walk-ins and appointments are still counted separately.
    expect($shared['registered'])->toBe(0)->and(IntakeCapacity::appointment('2026-10-14')['booked'])->toBe(1);
});

it('calculates appointment capacity from slots and appointments per slot, capped by shared counters', function () {
    autoConfig(['appointmentsPerSlot' => 3, 'walkInCounters' => 4])->assertOk();
    expect(IntakeCapacity::appointment('2026-10-14'))->toMatchArray(['slots' => 16, 'perSlot' => 3, 'calculated' => 48]);
    autoConfig(['appointmentsPerSlot' => 2, 'walkInCounters' => 2, 'appointmentCounterMode' => 'shared'])->assertOk();
    autoDay(['walkInCounters' => 1], '2026-10-14')->assertOk();
    $status = IntakeCapacity::appointment('2026-10-14');
    expect($status['perSlot'])->toBe(1)->and($status['calculated'])->toBe(16)->and(collect($status['reasons'])->pluck('code'))->toContain('counters_limit_slots');
    autoConfig(['slotMinutes' => null, 'appointmentSlotMinutes' => 60, 'appointmentCounterMode' => 'separate'])->assertOk();
    expect(IntakeCapacity::appointment('2026-10-14')['slots'])->toBe(8);
});

it('validates the Super Admin configuration and keeps it out of reach of Admins and general settings saves', function () {
    $revision = (int) DB::table('shared_system_settings')->where('id', 1)->value('revision');
    $this->putJson('/api/capacity-config', ['revision' => $revision, 'walkInCounters' => 2, 'walkInServiceMinutes' => 10, 'appointmentCounterMode' => 'separate', 'appointmentSlotMinutes' => 30, 'appointmentsPerSlot' => 1, 'walkInCutoffMinutes' => 30, 'walkInBufferMinutes' => 15], autoHeaders('auto-admin'))->assertForbidden();
    autoConfig(['appointmentSlotMinutes' => 32])->assertUnprocessable();
    autoConfig(['walkInServiceMinutes' => 0])->assertUnprocessable();
    autoConfig(['appointmentCounterMode' => 'shared', 'appointmentsPerSlot' => 3, 'walkInCounters' => 2])->assertUnprocessable();
    autoConfig([])->assertOk()->assertJsonPath('config.walkInCounters', 2);
    expect(DB::table('system_audit')->where('action', 'Updated intake capacity configuration')->count())->toBe(1);
    $row = DB::table('shared_system_settings')->where('id', 1)->first();
    $settings = json_decode($row->payload, true);
    $settings['intakeCapacity']['walkInCounters'] = 40;
    $this->putJson('/api/settings', ['settings' => $settings + ['maintenanceMode' => false, 'sessionTimeout' => 30, 'gracePeriodMinutes' => 15, 'noShowThresholdMinutes' => 60], 'revision' => $row->revision], autoHeaders('auto-head'))->assertOk();
    expect(IntakeCapacity::config()['walkInCounters'])->toBe(2);
});

// 3, 4, 19, 22: capacity reached, direct API, no queue number on rejection
it('blocks walk-ins at the limit through the API and issues no queue number for a rejected registration', function () {
    autoConfig([])->assertOk();
    autoDay(['walkInLimit' => 2])->assertOk();
    $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertCreated()->assertJsonPath('queue.number', 'W-001');
    $this->verifiedPostJson('/api/visits', autoWalkIn(2))->assertCreated()->assertJsonPath('queue.number', 'W-002');
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting', false)->assertJsonPath('dailyLimitReached', true)->assertJsonPath('capacityMode', 'manual');
    $this->verifiedPostJson('/api/visits', autoWalkIn(3))->assertConflict();
    expect(DB::table('queues')->count())->toBe(2)->and((int) DB::table('queue_counters')->where('prefix', 'W')->value('last_seq'))->toBe(2);
});

it('blocks appointments at the date limit, hides the slots and rejects direct submissions without numbering a future request', function () {
    autoConfig([])->assertOk();
    autoDay(['appointmentLimit' => 1], '2026-10-14')->assertOk();
    $this->verifiedPostJson('/api/appointments', autoAppointment(1))->assertCreated()->assertJsonPath('appointment.queueNumber', null);
    $this->getJson('/api/appointment-slots?'.http_build_query(['office' => 'Office of Student Services', 'date' => '2026-10-14']))->assertOk()->assertJsonPath('slots', [])->assertJsonPath('dailyCapacity.full', true);
    $this->verifiedPostJson('/api/appointments', autoAppointment(2, '2026-10-14', '15:00'))->assertConflict();
    $this->getJson('/api/appointment-dates?from=2026-10-13&days=3')->assertOk()->assertJsonPath('dates.2026-10-14', 'full')->assertJsonPath('dates.2026-10-15', 'available');
    expect((int) DB::table('queue_counters')->where('prefix', 'A')->where('day_key', '2026-10-14')->value('last_seq'))->toBe(0);
});

// 8, 9, 10: overrides
it('rejects a manual limit above the calculated capacity and returns to automatic when cleared', function () {
    autoConfig(['walkInCounters' => 1])->assertOk();
    autoDay(['walkInLimit' => 49])->assertUnprocessable()->assertJsonValidationErrors('walkInLimit');
    expect(IntakeCapacity::day('2026-10-13')['exists'])->toBeFalse();
    autoDay(['walkInLimit' => 5])->assertOk()->assertJsonPath('details.walkIn.mode', 'manual')->assertJsonPath('details.walkIn.limit', 5)->assertJsonPath('details.walkIn.overrideSource', 'date');
    autoDay(['walkInLimit' => null])->assertOk()->assertJsonPath('details.walkIn.mode', 'automatic')->assertJsonPath('details.walkIn.limit', 48);
    expect(DB::table('system_audit')->where('action', 'Updated intake capacity for a date')->count())->toBe(2);
});

it('keeps existing registrations when a limit is lowered below them and only blocks new ones', function () {
    autoConfig([])->assertOk();
    $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertCreated();
    $this->verifiedPostJson('/api/visits', autoWalkIn(2))->assertCreated();
    autoDay(['walkInLimit' => 1])->assertOk()->assertJsonPath('details.walkIn.remaining', 0);
    expect(DB::table('queues')->where('status', 'Waiting')->count())->toBe(2);
    $this->verifiedPostJson('/api/visits', autoWalkIn(3))->assertConflict();
});

it('lets a date override take precedence over a preserved standing limit, capped by calculated capacity', function () {
    autoConfig(['walkInCounters' => 1])->assertOk();
    $revision = (int) DB::table('shared_system_settings')->where('id', 1)->value('revision');
    $this->putJson('/api/capacity-limits', ['walkInDailyLimit' => 4000, 'appointmentDailyLimit' => 3, 'revision' => $revision], autoHeaders())->assertOk();
    $walkIn = IntakeCapacity::walkIn('2026-10-13');
    expect($walkIn['overrideSource'])->toBe('standing')->and($walkIn['limit'])->toBe(48)->and(collect($walkIn['reasons'])->pluck('code'))->toContain('override_capped');
    expect(IntakeCapacity::appointment('2026-10-14')['limit'])->toBe(3);
    autoDay(['appointmentLimit' => 2], '2026-10-14')->assertOk();
    expect(IntakeCapacity::appointment('2026-10-14'))->toMatchArray(['limit' => 2, 'overrideSource' => 'date']);
});

// 11, 12: pauses
it('pauses and resumes walk-in registration for a date', function () {
    autoConfig([])->assertOk();
    autoDay(['walkInPaused' => true])->assertOk();
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting', false)->assertJsonPath('manualCutoff', true);
    $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertConflict();
    autoDay(['walkInPaused' => false])->assertOk();
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting', true);
    $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertCreated();
});

it('pauses appointment booking for one date, and for all dates including staff scheduling', function () {
    autoConfig([])->assertOk();
    $first = $this->verifiedPostJson('/api/appointments', autoAppointment(1))->assertCreated()->json('appointment');
    autoDay(['appointmentPaused' => true], '2026-10-14')->assertOk();
    $this->getJson('/api/appointment-slots?'.http_build_query(['office' => 'Office of Student Services', 'date' => '2026-10-14']))->assertOk()->assertJsonPath('slots', [])->assertJsonPath('dailyCapacity.paused', true);
    $this->verifiedPostJson('/api/appointments', autoAppointment(2, '2026-10-14', '15:00'))->assertConflict();
    // An appointment already on the paused date may still be confirmed there.
    $this->patchJson('/api/appointments/'.$first['id'], ['date' => '2026-10-14', 'time' => $first['time'], 'revision' => 0], autoHeaders())->assertOk();
    $other = $this->verifiedPostJson('/api/appointments', autoAppointment(3, '2026-10-15'))->assertCreated()->json('appointment');
    // But nothing new is moved onto the paused date.
    $this->patchJson('/api/appointments/'.$other['id'], ['date' => '2026-10-14', 'time' => '15:00', 'revision' => 0], autoHeaders())->assertConflict();

    $revision = (int) DB::table('shared_system_settings')->where('id', 1)->value('revision');
    $this->putJson('/api/capacity-appointment-booking', ['paused' => true, 'revision' => $revision], autoHeaders())->assertOk()->assertJsonPath('config.appointmentBookingPaused', true);
    $this->getJson('/api/appointment-slots?'.http_build_query(['office' => 'Office of Student Services', 'date' => '2026-10-16']))->assertOk()->assertJsonPath('slots', []);
    $this->verifiedPostJson('/api/appointments', autoAppointment(4, '2026-10-16', '08:00'))->assertConflict()->assertJsonPath('message', 'New appointment requests are paused at the moment. Please try again later.');
    // Staff cannot confirm a pending request or move an appointment to another date while booking is paused...
    $paused = 'Appointment booking is paused for all dates. Resume it in Daily Intake Capacity before scheduling a request or moving an appointment to another date.';
    $this->patchJson('/api/appointments/'.$other['id'], ['date' => '2026-10-15', 'time' => $other['time'], 'revision' => 0], autoHeaders())->assertConflict()->assertJsonPath('message', $paused);
    $this->patchJson('/api/appointments/'.$other['id'], ['date' => '2026-10-16', 'time' => '08:00', 'revision' => 0], autoHeaders())->assertConflict()->assertJsonPath('message', $paused);
    $this->postJson('/api/appointments/bulk-approve', ['requests' => [['id' => $other['id'], 'revision' => 0]]], autoHeaders())->assertOk()->assertJsonPath('results.0.approved', false)->assertJsonPath('results.0.message', $paused);
    $this->patchJson('/api/appointments/'.$first['id'], ['date' => '2026-10-16', 'time' => '08:00', 'revision' => 1], autoHeaders())->assertConflict();
    expect(DB::table('shared_appointments')->where('id', $other['id'])->value('status'))->toBe('Requested');
    // ...but may still change the time of a booked appointment on its current date.
    $this->patchJson('/api/appointments/'.$first['id'], ['date' => '2026-10-14', 'time' => '16:00', 'revision' => 1], autoHeaders())->assertOk();
    $revision = (int) DB::table('shared_system_settings')->where('id', 1)->value('revision');
    $this->putJson('/api/capacity-appointment-booking', ['paused' => false, 'revision' => $revision], autoHeaders())->assertOk();
    $this->patchJson('/api/appointments/'.$other['id'], ['date' => '2026-10-16', 'time' => '08:00', 'revision' => 0], autoHeaders())->assertOk();
    $this->verifiedPostJson('/api/appointments', autoAppointment(4, '2026-10-16', '09:00'))->assertCreated();
    expect(DB::table('system_audit')->whereIn('action', ['Paused new appointment requests', 'Resumed new appointment requests'])->count())->toBe(2);
});

// 5, 6, 7 and the shared occupancy rule
it('frees capacity on cancellation but keeps no-show and completed appointments holding their slot and the date', function () {
    autoConfig([])->assertOk();
    $a = $this->verifiedPostJson('/api/appointments', autoAppointment(1, '2026-10-14', '08:00'))->assertCreated()->json('appointment');
    $b = $this->verifiedPostJson('/api/appointments', autoAppointment(2, '2026-10-14', '08:30'))->assertCreated()->json('appointment');
    DB::table('shared_appointments')->where('id', $a['id'])->update(['status' => 'No-show']);
    DB::table('shared_appointments')->where('id', $b['id'])->update(['status' => 'Completed']);
    $slots = AppointmentSlots::slots('2026-10-14', 'Office of Student Services');
    expect($slots)->not->toContain('08:00')->not->toContain('08:30')->and(IntakeCapacity::appointment('2026-10-14')['booked'])->toBe(2);
    // Unfinished holds its slot only when the visit was checked in (linked queue visit).
    DB::table('shared_appointments')->where('id', $a['id'])->update(['status' => 'Unfinished', 'queue_id' => null]);
    expect(AppointmentSlots::slots('2026-10-14', 'Office of Student Services'))->toContain('08:00')->and(IntakeCapacity::appointment('2026-10-14')['booked'])->toBe(1);
    DB::table('shared_appointments')->where('id', $a['id'])->update(['queue_id' => 'Qlinked']);
    expect(IntakeCapacity::appointment('2026-10-14')['booked'])->toBe(2);
    DB::table('shared_appointments')->where('id', $b['id'])->update(['status' => 'Cancelled']);
    expect(AppointmentSlots::slots('2026-10-14', 'Office of Student Services'))->toContain('08:30')->and(IntakeCapacity::appointment('2026-10-14')['booked'])->toBe(1);
});

it('releases the old reservation when an appointment is rescheduled', function () {
    autoConfig([])->assertOk();
    autoDay(['appointmentLimit' => 1], '2026-10-14')->assertOk();
    $a = $this->verifiedPostJson('/api/appointments', autoAppointment(1, '2026-10-14', '08:00'))->assertCreated()->json('appointment');
    expect(IntakeCapacity::appointment('2026-10-14')['full'])->toBeTrue();
    $this->patchJson('/api/appointments/'.$a['id'], ['date' => '2026-10-15', 'time' => '09:00', 'revision' => 0], autoHeaders())->assertOk();
    expect(IntakeCapacity::appointment('2026-10-14')['booked'])->toBe(0)->and(IntakeCapacity::appointment('2026-10-15')['booked'])->toBe(1);
    $this->verifiedPostJson('/api/appointments', autoAppointment(2, '2026-10-14', '08:00'))->assertCreated();
});

it('reopens walk-in intake after a cancellation frees a place', function () {
    autoConfig([])->assertOk();
    autoDay(['walkInLimit' => 1])->assertOk();
    $q = $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertCreated()->json('queue');
    $this->getJson('/api/walk-in-capacity')->assertJsonPath('accepting', false);
    $this->postJson('/api/visits/'.$q['visitId'].'/cancel', ['reason' => 'Cannot stay today'], ['X-Visitor-Token' => VisitorAccess::token('walkin1@gmail.com')])->assertOk();
    $this->getJson('/api/walk-in-capacity')->assertJsonPath('accepting', true)->assertJsonPath('remainingToday', 1);
    $this->verifiedPostJson('/api/visits', autoWalkIn(2))->assertCreated()->assertJsonPath('queue.number', 'W-002');
});

// 15, 16: duplicates
it('blocks a second assisted walk-in for the same normalized ID number without revealing the other visit', function () {
    autoConfig([])->assertOk();
    $assisted = ['assisted' => true, 'visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral', 'name' => 'Assisted Visitor', 'contact' => '09123456789', 'email' => null, 'identityCheck' => 'School ID checked at counter'];
    $this->postJson('/api/visits', $assisted + ['idNumber' => '2026-00001-SM-0'], autoHeaders())->assertCreated();
    $response = $this->postJson('/api/visits', $assisted + ['idNumber' => ' 2026 00001 sm 0 '], autoHeaders())->assertConflict();
    expect($response->json('message'))->toContain('already has an active walk-in visit')->and($response->json())->not->toHaveKey('queue');
    $this->postJson('/api/visits', $assisted + ['idNumber' => '2026-00002-SM-0'], autoHeaders())->assertCreated();
    expect(DB::table('queues')->count())->toBe(2);
});

it('blocks a second active appointment for the same visitor, service and date but keeps retries idempotent', function () {
    autoConfig([])->assertOk();
    $input = autoAppointment(1, '2026-10-14', '08:00') + ['submissionKey' => '9b2f0f5e-2f0a-4c8a-9d8f-0a1b2c3d4e5f'];
    $first = $this->verifiedPostJson('/api/appointments', $input)->assertCreated()->json('appointment');
    // A retry of the same submission returns the original request instead of booking again.
    $this->verifiedPostJson('/api/appointments', $input)->assertCreated()->assertJsonPath('appointment.id', $first['id']);
    $again = array_diff_key($input, ['submissionKey' => true]);
    $again['time'] = '09:00';
    $this->verifiedPostJson('/api/appointments', $again)->assertConflict()->assertJsonPath('message', fn ($m) => str_contains($m, 'already exists for this visitor'));
    $this->verifiedPostJson('/api/appointments', ['date' => '2026-10-15', 'time' => '09:00'] + $again)->assertCreated();
    expect(DB::table('shared_appointments')->count())->toBe(2);
});

// 20: daily reset and timezone
it('counts walk-ins by the Manila operating day across the UTC date boundary', function () {
    autoConfig([])->assertOk();
    $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertCreated();
    // 07:59 on 14 October in Manila is still 13 October in UTC.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 07:59', 'Asia/Manila'));
    expect(QueueNumber::today())->toBe('2026-10-14')->and(IntakeCapacity::walkIn('2026-10-14')['registered'])->toBe(0)->and(IntakeCapacity::walkIn('2026-10-13')['registered'])->toBe(1);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 09:00', 'Asia/Manila'));
    $this->verifiedPostJson('/api/visits', autoWalkIn(2))->assertCreated()->assertJsonPath('queue.number', 'W-001');
});

// Read-only status (R3)
it('changes no data when the public walk-in status is read', function () {
    autoConfig([])->assertOk();
    $this->verifiedPostJson('/api/visits', autoWalkIn(1))->assertCreated();
    $writes = [];
    DB::listen(function ($query) use (&$writes) { if (preg_match('/^\s*(insert|update|delete|replace)/i', $query->sql)) $writes[] = $query->sql; });
    $this->getJson('/api/walk-in-capacity')->assertOk();
    $this->getJson('/api/appointment-dates?from=2026-10-13&days=14')->assertOk();
    expect($writes)->toBe([]);
});

// R1: durable decisions
it('keeps walk-in intake decisions when the cache is cleared', function () {
    autoConfig([])->assertOk();
    $this->postJson('/api/walk-in-capacity/override', ['mode' => 'closed', 'counters' => 3], autoHeaders())->assertOk()->assertJsonPath('accepting', false);
    Cache::flush();
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting', false)->assertJsonPath('manualCutoff', true)->assertJsonPath('counters', 3);
});

it('shows Admin capacity for a selected date for both walk-ins and appointments', function () {
    autoConfig([])->assertOk();
    $this->verifiedPostJson('/api/appointments', autoAppointment(1, '2026-10-14'))->assertCreated();
    $this->getJson('/api/capacity-limits?date=2026-10-14', autoHeaders())->assertOk()
        ->assertJsonPath('date', '2026-10-14')->assertJsonPath('walkIn.day', '2026-10-14')->assertJsonPath('details.appointment.booked', 1)
        ->assertJsonPath('details.walkIn.calculated', 96)->assertJsonPath('canConfigure', false);
    $this->getJson('/api/capacity-limits?date=2026-10-14', autoHeaders('auto-head'))->assertOk()->assertJsonPath('canConfigure', true);
    $this->getJson('/api/capacity-limits?date=2026-10-14')->assertUnauthorized();
    autoDay(['walkInLimit' => 1], '2026-10-12')->assertUnprocessable();
});

// Decision 4: migration safety
it('migrates without changing standing limits, existing records or the settings revision, and carries today\'s cached decisions', function () {
    $row = DB::table('shared_system_settings')->where('id', 1)->first();
    $payload = json_decode($row->payload, true);
    unset($payload['intakeCapacity']);
    $payload['walkInDailyLimit'] = 25; $payload['appointmentDailyLimit'] = 12;
    DB::table('shared_system_settings')->where('id', 1)->update(['payload' => json_encode($payload), 'revision' => 7]);
    DB::table('intake_capacity_days')->delete();
    Cache::put('walk-in-counters:2026-10-13', 2, 3600);
    Cache::put('walk-in-manual-cutoff:2026-10-13', ['effectiveAt' => '2026-10-13T09:30:00+08:00', 'scheduled' => false], 3600);
    (require database_path('migrations/2026_12_16_000002_automatic_intake_capacity.php'))->up();
    $after = DB::table('shared_system_settings')->where('id', 1)->first();
    $settings = json_decode($after->payload, true);
    expect((int) $after->revision)->toBe(7)->and($settings['walkInDailyLimit'])->toBe(25)->and($settings['appointmentDailyLimit'])->toBe(12)
        ->and($settings['intakeCapacity']['walkInCounters'])->toBeNull()->and($settings['intakeCapacity']['appointmentSlotMinutes'])->toBe(30);
    expect(IntakeCapacity::day('2026-10-13'))->toMatchArray(['walkInCounters' => 2, 'walkInMode' => 'closed', 'walkInCutoffAt' => '2026-10-13T09:30:00+08:00']);
    // Running it again changes nothing.
    (require database_path('migrations/2026_12_16_000002_automatic_intake_capacity.php'))->up();
    expect(DB::table('shared_system_settings')->where('id', 1)->value('payload'))->toBe($after->payload);
    $this->artisan('capacity:verify')->assertSuccessful()->expectsOutputToContain('Standing walk-in limit: 25');
});

// Student ID appointment hours keep their meaning when the Super Admin changes the slot length.
it('offers student ID slots only where the whole slot fits inside the student ID hours, whatever the slot length', function () {
    autoConfig([])->assertOk();
    $calendar = OfficeCalendar::get();
    $calendar['studentIdSlots'] = ['08:00', '08:30', '09:00', '09:30']; // 8:00 to 10:00 in the calendar editor
    DB::table('office_calendar')->where('id', 1)->update(['payload' => json_encode($calendar)]);
    $office = 'Office of Student Services';
    expect(AppointmentSlots::slots('2026-10-14', $office, null, 'student_id'))->toBe(['08:00', '08:30', '09:00', '09:30']);
    autoConfig(['appointmentSlotMinutes' => 60])->assertOk();
    expect(AppointmentSlots::slots('2026-10-14', $office, null, 'student_id'))->toBe(['08:00', '09:00']);
    autoConfig(['appointmentSlotMinutes' => 45])->assertOk();
    // 09:30 would end at 10:15, outside the hours.
    expect(AppointmentSlots::slots('2026-10-14', $office, null, 'student_id'))->toBe(['08:00', '08:45'])
        ->and(AppointmentSlots::slots('2026-10-14', $office, null, 'good_moral'))->toContain('09:30');
});

it('refuses a slot length that no longer fits inside the student ID hours', function () {
    autoConfig([])->assertOk();
    $calendar = OfficeCalendar::get();
    $calendar['studentIdSlots'] = ['15:00']; // 3:00 to 3:30 PM only
    DB::table('office_calendar')->where('id', 1)->update(['payload' => json_encode($calendar)]);
    autoConfig(['appointmentSlotMinutes' => 60])->assertUnprocessable()->assertJsonValidationErrors('appointmentSlotMinutes');
    expect(IntakeCapacity::config()['appointmentSlotMinutes'])->toBe(30);
    expect(AppointmentSlots::slots('2026-10-14', 'Office of Student Services', null, 'student_id'))->toBe(['15:00']);
});

it('flags a possible duplicate assisted walk-in by normalized ID number and ignores blank emails', function () {
    autoConfig([])->assertOk();
    $assisted = ['assisted' => true, 'visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral', 'name' => 'Assisted Visitor', 'contact' => '09123456789', 'email' => null, 'identityCheck' => 'School ID checked at counter'];
    $this->verifiedPostJson('/api/visits', autoWalkIn(1, ['idNumber' => '2026-00009-SM-0']))->assertCreated();
    // Two different assisted visitors without email are not duplicates of each other.
    $first = $this->postJson('/api/visits', $assisted + ['idNumber' => '2026-00007-SM-0'], autoHeaders())->assertCreated()->json('queue');
    $second = $this->postJson('/api/visits', $assisted + ['idNumber' => '2026-00008-SM-0'], autoHeaders())->assertCreated()->json('queue');
    $read = fn ($q) => \App\Support\QueueData::read(DB::table('queues')->where('id', $q['id'])->value('portal_payload'));
    expect($read($first)['possibleDuplicate'])->toBeFalse()->and($read($second)['possibleDuplicate'])->toBeFalse();
    // The same person registered on their own with another spelling of the ID is caught and blocked.
    $this->postJson('/api/visits', $assisted + ['idNumber' => '2026 00009 sm-0'], autoHeaders())->assertConflict();
});
