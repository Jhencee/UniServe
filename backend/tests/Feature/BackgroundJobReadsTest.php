<?php
use App\Support\{AppointmentSlots, OfficeCalendar};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache, DB, Hash, Schema};

/*
 * The per-minute background jobs must not re-read every stored record (with its uploaded files) on each run.
 * Full appointment records are read only where a job actually needs them, and the jobs' results are unchanged.
 */
beforeEach(function () {
    if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') throw new RuntimeException('These tests require SQLite memory.');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    Cache::flush();
    DB::table('staff_users')->insert(['id' => 'reads-admin', 'username' => 'reads-admin', 'email' => 'reads-admin@example.com', 'full_name' => 'Reads Admin', 'role' => 'ADMIN', 'password_hash' => Hash::make('ReadsFixture42!'), 'is_active' => true]);
    DB::table('office_calendar')->where('id', 1)->update(['payload' => json_encode(OfficeCalendar::defaults())]);
    configureIntakeCapacity();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:00', 'Asia/Manila'));
});
afterEach(function () { CarbonImmutable::setTestNow(); Cache::flush(); Schema::dropAllTables(); });

function readsAppointment(int $n, string $date): array
{
    $pdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n".str_repeat('x', 20000)."\n%%EOF");
    $requirements = \App\Support\ServiceRequirements::forVisit(json_decode(DB::table('service_catalog')->where('key', 'good_moral')->value('payload'), true), 'appointment');
    $time = AppointmentSlots::slots($date, 'Office of Student Services')[0];
    return test()->verifiedPostJson('/api/appointments', ['office' => 'Office of Student Services', 'date' => $date, 'time' => $time, 'type' => 'Guest', 'name' => 'Reads Visitor', 'email' => 'reads'.$n.'@gmail.com', 'contact' => '09123456789', 'serviceKey' => 'good_moral',
        'attachments' => array_map(fn ($r) => ['name' => 'file.pdf', 'dataUrl' => $pdf, 'requirement' => $r], $requirements)])->assertCreated()->json('appointment');
}
/** Queries that read whole appointment records (select * or the payload column), with their bindings. */
function readsFullAppointmentQueries(callable $run): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        if (preg_match('/^select (\*|.*"payload").* from "shared_appointments"/i', $query->sql)) $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });
    $run();
    return $queries;
}

it('reads each tracked appointment once per ARTA monitor run instead of re-reading every record, and still tracks new ones', function () {
    $ids = array_map(fn ($n) => readsAppointment($n, '2026-10-14')['id'], [1, 2, 3]);
    $this->artisan('arta:monitor')->assertSuccessful();
    foreach ($ids as $id) expect(DB::table('personnel_assignments')->where('id', 'appointment:'.$id)->exists())->toBeTrue();

    $queries = readsFullAppointmentQueries(fn () => $this->artisan('arta:monitor')->assertSuccessful());
    // One locked load per monitored appointment; no scan of every record and no second unlocked copy.
    expect($queries)->toHaveCount(3);
    foreach ($queries as $query) expect($query['sql'])->toContain('where "id" = ?');
    expect(collect($queries)->pluck('bindings.0')->sort()->values()->all())->toBe(collect($ids)->sort()->values()->all());

    // A record created after the last run is still picked up and tracked on the next run.
    $new = readsAppointment(4, '2026-10-15')['id'];
    $this->artisan('arta:monitor')->assertSuccessful();
    expect(DB::table('personnel_assignments')->where('id', 'appointment:'.$new)->exists())->toBeTrue()
        ->and(DB::table('personnel_assignments')->where('id', 'like', 'appointment:%')->count())->toBe(4);
});

it('checks no-shows from the schedule columns and loads a full record only for the appointment it marks', function () {
    $missed = readsAppointment(1, '2026-10-14')['id'];
    $future = readsAppointment(2, '2026-10-15')['id'];
    // The first was due at 08:00 today, beyond the 60-minute threshold at 10:00; the second is tomorrow.
    DB::table('shared_appointments')->where('id', $missed)->update(['status' => 'Booked', 'date' => '2026-10-13', 'time' => '08:00']);
    DB::table('shared_appointments')->where('id', $future)->update(['status' => 'Booked', 'date' => '2026-10-14', 'time' => '09:00']);

    $queries = readsFullAppointmentQueries(fn () => $this->artisan('appointments:no-shows')->assertSuccessful());
    expect(DB::table('shared_appointments')->where('id', $missed)->value('status'))->toBe('No-show')
        ->and(DB::table('shared_appointments')->where('id', $future)->value('status'))->toBe('Booked');
    expect($queries)->not->toBeEmpty();
    foreach ($queries as $query) expect($query['bindings'])->toContain($missed)->not->toContain($future);

    // Nothing left to mark: a later run reads no full record at all.
    expect(readsFullAppointmentQueries(fn () => $this->artisan('appointments:no-shows')->assertSuccessful()))->toBe([]);
});
