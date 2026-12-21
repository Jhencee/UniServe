<?php
use App\Support\{DailyCapacity, QueueNumber, StaffAuth, VisitorAccess};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache, DB, Hash, Schema};

beforeEach(function () {
    if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') throw new RuntimeException('Capacity tests require SQLite memory.');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    Cache::flush();
    foreach (['cap-head' => 'SUPER_ADMIN', 'cap-admin' => 'ADMIN', 'cap-admin-2' => 'ADMIN'] as $id => $role) {
        DB::table('staff_users')->insert(['id' => $id, 'username' => $id, 'email' => $id.'@example.com', 'full_name' => $id, 'role' => $role, 'password_hash' => Hash::make('CapacityFixture42!'), 'is_active' => true]);
    }
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:00', 'Asia/Manila'));
    configureIntakeCapacity();
});
afterEach(function () { CarbonImmutable::setTestNow(); Cache::flush(); Schema::dropAllTables(); });

function capHeaders(string $id = 'cap-admin'): array { return ['Authorization' => 'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id', $id)->first())]; }
function capWalkIn(int $n, string $type = 'Student'): array
{
    return ['visitorType' => $type, 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral', 'name' => 'Visitor Number', 'idNumber' => $type === 'Student' ? '2026-0000'.$n.'-SM-0' : '', 'idType' => $type === 'Guest' ? 'Passport' : '', 'contact' => '09123456789', 'email' => 'walker'.$n.'@gmail.com'];
}
function capAppointment(int $n, ?string $date = null): array
{
    $day = CarbonImmutable::now('Asia/Manila')->addDay()->startOfDay();
    $date ??= $day->toDateString();
    while (! ($slots = \App\Support\AppointmentSlots::slots($date, 'Office of Student Services'))) { $day = $day->addDay(); $date = $day->toDateString(); }
    $pdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
    $requirements = \App\Support\ServiceRequirements::forVisit(json_decode(DB::table('service_catalog')->where('key', 'good_moral')->value('payload'), true), 'appointment');
    return ['office' => 'Office of Student Services', 'date' => $date, 'time' => $slots[0], 'type' => 'Guest', 'name' => 'Appointment Visitor', 'email' => 'booker'.$n.'@gmail.com', 'contact' => '09123456789', 'serviceKey' => 'good_moral', 'attachments' => array_map(fn ($r) => ['name' => 'file.pdf', 'dataUrl' => $pdf, 'requirement' => $r], $requirements)];
}
function capLimits(?int $walkIn, ?int $appointment, string $as = 'cap-admin'): \Illuminate\Testing\TestResponse
{
    $revision = (int) DB::table('shared_system_settings')->where('id', 1)->value('revision');
    return test()->putJson('/api/capacity-limits', ['walkInDailyLimit' => $walkIn, 'appointmentDailyLimit' => $appointment, 'revision' => $revision], capHeaders($as));
}

it('numbers walk-ins W-001 onward regardless of visitor type', function () {
    $first = $this->verifiedPostJson('/api/visits', capWalkIn(1, 'Student'))->assertCreated()->json('queue.number');
    $second = $this->verifiedPostJson('/api/visits', capWalkIn(2, 'Guest'))->assertCreated()->json('queue.number');
    expect([$first, $second])->toBe(['W-001', 'W-002']);
    expect(DB::table('queues')->pluck('day_key')->unique()->all())->toBe(['2026-10-13']);
});

it('keeps appointment numbering independent of walk-in numbering', function () {
    $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->assertJsonPath('queue.number', 'W-001');
    $a1 = $this->verifiedPostJson('/api/appointments', capAppointment(1))->assertCreated()->json('appointment');
    $a2 = $this->verifiedPostJson('/api/appointments', capAppointment(2, $a1['date']))->assertCreated()->json('appointment');
    expect([$a1['queueNumber'], $a2['queueNumber']])->toBe([null, null]);
    $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertCreated()->assertJsonPath('queue.number', 'W-002');
    expect($a1['ticketHtml'])->not->toContain('Your appointment queue number');
    // Requests do not reserve numbers. Approval allocates only when this is the operating day.
    $this->patchJson('/api/appointments/'.$a1['id'], ['date'=>$a1['date'],'time'=>$a1['time'],'revision'=>$a1['revision']], capHeaders())->assertOk()->assertJsonPath('appointment.queueNumber', null);
    $this->patchJson('/api/appointments/'.$a2['id'], ['date'=>$a2['date'],'time'=>$a2['time'],'revision'=>$a2['revision']], capHeaders())->assertOk()->assertJsonPath('appointment.queueNumber', null);
    CarbonImmutable::setTestNow(CarbonImmutable::parse($a1['date'].' 08:00', 'Asia/Manila'));
    QueueNumber::assignAppointmentsForDay($a1['date']);
    $today = DB::table('shared_appointments')->whereIn('id',[$a1['id'],$a2['id']])->orderBy('time')->pluck('queue_number')->all();
    expect($today)->toBe(['A-001','A-002']);
    $this->getJson('/api/appointments/visit/'.$a1['requestReference'], ['X-Visitor-Token' => VisitorAccess::token('booker1@gmail.com')])->assertOk()->assertJsonPath('appointment.queueNumber', 'A-001');
});

it('releases cancelled and declined appointments from capacity while completed and no-show rows retain their capacity', function () {
    capLimits(null, 1)->assertOk();
    $input = capAppointment(1);
    $a = $this->verifiedPostJson('/api/appointments', $input)->assertCreated()->json('appointment');
    $row = DB::table('shared_appointments')->where('id',$a['id'])->first();
    DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Cancelled']);
    expect(\App\Support\IntakeCapacity::appointmentsHeld($input['date']))->toBe(0);
    DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Declined']);
    expect(\App\Support\IntakeCapacity::appointmentsHeld($input['date']))->toBe(0);
    DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Completed']);
    expect(\App\Support\IntakeCapacity::appointmentsHeld($input['date']))->toBe(1);
    DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'No-show']);
    expect(\App\Support\IntakeCapacity::appointmentsHeld($input['date']))->toBe(1);
    expect(DB::table('shared_appointments')->where('id',$a['id'])->exists())->toBeTrue();
    expect($row->visit_id)->toBe($a['requestReference']);
});

it('restarts each sequence on a new operating day without touching earlier records', function () {
    $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->assertJsonPath('queue.number', 'W-001');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 10:00', 'Asia/Manila'));
    $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertCreated()->assertJsonPath('queue.number', 'W-001');
    expect(DB::table('queues')->count())->toBe(2);
    expect(DB::table('queues')->orderBy('day_key')->pluck('day_key')->all())->toBe(['2026-10-13', '2026-10-14']);
});

it('never issues the same number twice, even after a cancellation', function () {
    $q = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->postJson('/api/visits/'.$q['visitId'].'/cancel', ['reason' => 'Changed my plans today'], ['X-Visitor-Token' => VisitorAccess::token('walker1@gmail.com')])->assertOk();
    $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertCreated()->assertJsonPath('queue.number', 'W-002');
});

it('rejects a duplicate queue number at the database level', function () {
    DB::transaction(fn () => QueueNumber::issue('Walk-in', '2026-10-13'));
    $row = ['queue_number' => 'W-050', 'prefix' => 'W', 'seq' => 50, 'day_key' => '2026-10-13', 'portal_payload' => null];
    DB::table('queues')->insert($row + ['id' => 'QDUP1']);
    expect(fn () => DB::table('queues')->insert($row + ['id' => 'QDUP2']))->toThrow(\Illuminate\Database\QueryException::class);
});

it('requires a transaction to issue numbers so concurrent submissions serialize on the counter lock', function () {
    expect(fn () => QueueNumber::issue('Walk-in', '2026-10-13'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $numbers = [];
    for ($i = 0; $i < 25; $i++) $numbers[] = DB::transaction(fn () => QueueNumber::issue($i % 2 ? 'Appointment' : 'Walk-in', '2026-10-13'))['number'];
    expect(count(array_unique($numbers)))->toBe(25);
});

it('lets Admin and Super Admin configure daily limits but not visitors', function () {
    $this->putJson('/api/capacity-limits', ['walkInDailyLimit' => 2, 'appointmentDailyLimit' => 1, 'revision' => 0])->assertUnauthorized();
    capLimits(2, null)->assertOk()->assertJsonPath('limits.walkIn', 2)->assertJsonPath('limits.appointment', null);
    capLimits(3, 4, 'cap-head')->assertOk()->assertJsonPath('limits.walkIn', 3)->assertJsonPath('limits.appointment', 4);
    capLimits(0, 1)->assertUnprocessable();
    expect(DB::table('system_audit')->where('action', 'Updated daily intake capacity')->count())->toBe(2);
});

it('rejects a stale capacity revision so concurrent edits are not lost', function () {
    $revision = (int) DB::table('shared_system_settings')->where('id', 1)->value('revision');
    $this->putJson('/api/capacity-limits', ['walkInDailyLimit' => 5, 'appointmentDailyLimit' => null, 'revision' => $revision], capHeaders())->assertOk();
    $this->putJson('/api/capacity-limits', ['walkInDailyLimit' => 9, 'appointmentDailyLimit' => null, 'revision' => $revision], capHeaders('cap-head'))->assertConflict();
});

it('keeps capacity limits when the Super Admin saves general settings', function () {
    capLimits(7, 8)->assertOk();
    $row = DB::table('shared_system_settings')->where('id', 1)->first();
    $settings = json_decode($row->payload, true);
    $settings['walkInDailyLimit'] = 999;
    $this->putJson('/api/settings', ['settings' => $settings + ['maintenanceMode' => false, 'sessionTimeout' => 30, 'gracePeriodMinutes' => 15, 'noShowThresholdMinutes' => 60], 'revision' => $row->revision], capHeaders('cap-head'))->assertOk();
    expect(DailyCapacity::limits())->toBe(['walkIn' => 7, 'appointment' => 8]);
});

it('closes walk-in registration at the daily limit and shows remaining places', function () {
    capLimits(2, null)->assertOk();
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('dailyLimit', 2)->assertJsonPath('registeredToday', 0)->assertJsonPath('remainingToday', 2)->assertJsonPath('accepting', true);
    $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated();
    $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertCreated();
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('remainingToday', 0)->assertJsonPath('accepting', false)->assertJsonPath('dailyLimitReached', true);
    $this->verifiedPostJson('/api/visits', capWalkIn(3))->assertConflict()->assertJsonPath('message', fn ($m) => str_contains($m, 'Walk-in capacity for today is full'));
    expect(DB::table('queues')->count())->toBe(2);
});

it('releases a walk-in place when a visit is cancelled and resets the count on the next day', function () {
    capLimits(1, null)->assertOk();
    $q = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertConflict();
    $this->postJson('/api/visits/'.$q['visitId'].'/cancel', ['reason' => 'Changed my plans today'], ['X-Visitor-Token' => VisitorAccess::token('walker1@gmail.com')])->assertOk();
    $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertCreated();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 10:00', 'Asia/Manila'));
    $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('registeredToday', 0)->assertJsonPath('remainingToday', 1);
    $this->verifiedPostJson('/api/visits', capWalkIn(3))->assertCreated();
    expect(DB::table('queues')->count())->toBe(3);
});

it('closes appointment booking for a full date while other dates stay open', function () {
    capLimits(null, 1)->assertOk();
    $first = capAppointment(1);
    $this->getJson('/api/appointment-slots?'.http_build_query(['office' => 'Office of Student Services', 'date' => $first['date']]))->assertOk()->assertJsonPath('dailyCapacity.remaining', 1);
    $this->verifiedPostJson('/api/appointments', $first)->assertCreated();
    $slots = $this->getJson('/api/appointment-slots?'.http_build_query(['office' => 'Office of Student Services', 'date' => $first['date']]))->assertOk();
    expect($slots->json('slots'))->toBe([]);
    $slots->assertJsonPath('dailyCapacity.full', true)->assertJsonPath('dailyCapacity.remaining', 0);
    // Same date, a different (otherwise free) slot: only the daily limit blocks it.
    $second = ['email' => 'booker2@gmail.com', 'time' => '15:00'] + $first;
    $this->verifiedPostJson('/api/appointments', $second)->assertConflict()->assertJsonPath('message', 'Appointments for this date are fully booked. Choose another date.');
    $next = CarbonImmutable::parse($first['date'])->addDay()->toDateString();
    $this->verifiedPostJson('/api/appointments', capAppointment(3, $next))->assertCreated();
});

it('frees an appointment place after cancellation and keeps walk-in and appointment limits independent', function () {
    capLimits(1, 1)->assertOk();
    $input = capAppointment(1);
    $a = $this->verifiedPostJson('/api/appointments', $input)->assertCreated()->json('appointment');
    // A full appointment day does not block walk-ins.
    $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated();
    $this->verifiedPostJson('/api/appointments', ['email' => 'booker2@gmail.com'] + $input)->assertConflict();
    $booked = $this->patchJson('/api/appointments/'.$a['id'], ['date'=>$a['date'],'time'=>$a['time'],'revision'=>$a['revision']], capHeaders())->assertOk()->json('appointment');
    expect($booked['status'])->toBe('Booked');
    $this->postJson('/api/appointments/'.$a['id'].'/cancel', ['reason' => 'Schedule conflict today', 'revision' => $booked['revision']], ['X-Visitor-Token' => VisitorAccess::token('booker1@gmail.com')])->assertOk();
    $second = $this->verifiedPostJson('/api/appointments', ['email' => 'booker2@gmail.com'] + $input)->assertCreated()->json('appointment');
    expect($second['queueNumber'])->toBeNull();
});

it('lets an Admin forward a transaction to the Super Admin and records the history', function () {
    $q = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'], ['revision' => 0], capHeaders())->assertOk()->assertJsonPath('transaction.assignedId', 'cap-admin');
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/forward', ['revision' => 1, 'reason' => 'Requires head approval'], capHeaders('cap-admin-2'))->assertForbidden();
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/forward', ['revision' => 1, 'reason' => 'no'], capHeaders())->assertUnprocessable();
    $t = $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/forward', ['revision' => 1, 'reason' => 'Requires head approval'], capHeaders())->assertOk()->json('transaction');
    expect($t['assignedId'])->toBe('cap-head');
    expect($t['assignedRole'])->toBe('SUPER_ADMIN');
    expect($t['assignmentStatus'])->toBe('Forwarded to Super Admin');
    expect(end($t['history']))->toMatchArray(['action' => 'forwarded', 'previousId' => 'cap-admin', 'assignedById' => 'cap-admin', 'reason' => 'Requires head approval']);
    // Forwarded transactions stay visible to Admins.
    $list = $this->getJson('/api/personnel-assignments', capHeaders('cap-admin-2'))->assertOk()->json('transactions');
    expect(collect($list)->firstWhere('id', $q['id'])['assignmentStatus'])->toBe('Forwarded to Super Admin');
    // Another Admin cannot claim a forwarded transaction.
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'], ['revision' => 2], capHeaders('cap-admin-2'))->assertConflict();
    expect(DB::table('system_audit')->where('action', 'Transaction forwarded to Super Admin')->exists())->toBeTrue();
});

it('lets only the Super Admin take over or return a transaction', function () {
    $q = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'], ['revision' => 0], capHeaders())->assertOk();
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/take-over', ['revision' => 1, 'reason' => 'Head handling escalation'], capHeaders('cap-admin-2'))->assertForbidden();
    $t = $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/take-over', ['revision' => 1, 'reason' => 'Head handling escalation'], capHeaders('cap-head'))->assertOk()->json('transaction');
    expect([$t['assignedId'], $t['assignmentStatus']])->toBe(['cap-head', 'Taken over by Super Admin']);
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/take-over', ['revision' => 2, 'reason' => 'Head handling escalation'], capHeaders('cap-head'))->assertConflict();
    $back = $this->postJson('/api/personnel-assignments/queue/'.$q['id'], ['revision' => 2, 'personnelId' => 'cap-admin-2', 'reason' => 'Resolved, return to Admin'], capHeaders('cap-head'))->assertOk()->json('transaction');
    expect([$back['assignedId'], $back['assignmentStatus'], $back['assignedRole']])->toBe(['cap-admin-2', 'Assigned', 'ADMIN']);
    expect(array_column($back['history'], 'action'))->toBe(['accepted', 'taken over', 'returned to Admin']);
});

it('accepts a forwarded transaction as the Super Admin and rejects stale revisions', function () {
    $q = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/forward', ['revision' => 0, 'reason' => 'Unassigned escalation'], capHeaders())->assertOk();
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/take-over', ['revision' => 0, 'reason' => 'Accepting the escalation'], capHeaders('cap-head'))->assertConflict();
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/take-over', ['revision' => 1, 'reason' => 'Accepting the escalation'], capHeaders('cap-head'))->assertOk()->assertJsonPath('transaction.assignmentStatus', 'Taken over by Super Admin');
});

it('makes the Super Admin the confidential case handler when a confidential transaction is forwarded or taken over', function () {
    $payload = json_decode(DB::table('service_catalog')->where('key', 'good_moral')->value('payload'), true);
    DB::table('service_catalog')->where('key', 'good_moral')->update(['payload' => json_encode(['confidential' => true] + $payload)]);
    $head = DB::table('staff_users')->where('id', 'cap-head')->first();
    expect((bool) $head->confidential_access)->toBeFalse();

    $forwarded = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->postJson('/api/personnel-assignments/queue/'.$forwarded['id'].'/forward', ['revision' => 0, 'reason' => 'Requires head approval'], capHeaders())->assertOk();
    expect(DB::table('confidential_cases')->where('id', 'queue:'.$forwarded['id'])->value('assigned_admin_id'))->toBe('cap-head');
    expect(\App\Support\CaseAccess::canEdit($head, 'queue:'.$forwarded['id']))->toBeTrue();

    $taken = $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertCreated()->json('queue');
    expect(\App\Support\CaseAccess::canEdit($head, 'queue:'.$taken['id']))->toBeFalse();
    $this->postJson('/api/personnel-assignments/queue/'.$taken['id'].'/take-over', ['revision' => 0, 'reason' => 'Head handling escalation'], capHeaders('cap-head'))->assertOk();
    expect(\App\Support\CaseAccess::canEdit($head, 'queue:'.$taken['id']))->toBeTrue();
    // Super Admin is still denied on confidential cases it does not hold.
    $other = $this->verifiedPostJson('/api/visits', capWalkIn(3))->assertCreated()->json('queue');
    DB::table('confidential_cases')->insert(['id' => 'queue:'.$other['id'], 'code' => 'X', 'assigned_admin_id' => 'cap-admin', 'created_at' => now(), 'updated_at' => now()]);
    expect(\App\Support\CaseAccess::canEdit($head, 'queue:'.$other['id']))->toBeFalse();
    expect(DB::table('system_audit')->where('action', 'Confidential case assigned')->count())->toBe(2);
});

it('keeps a forwarded transaction visible to the Admin and notifies both sides on forward and accept', function () {
    $payload = json_decode(DB::table('service_catalog')->where('key', 'good_moral')->value('payload'), true);
    DB::table('service_catalog')->where('key', 'good_moral')->update(['payload' => json_encode(['confidential' => true] + $payload)]);
    DB::table('staff_users')->where('id', 'cap-admin')->update(['confidential_access' => true]);
    $q = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'], ['revision' => 0], capHeaders())->assertOk();
    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/forward', ['revision' => 1, 'reason' => 'Requires head approval'], capHeaders())->assertOk();
    // Once the visit leaves the active queue, the forwarding Admin (who lost case access) still sees the row; an uninvolved Admin does not.
    $row = DB::table('queues')->where('id', $q['id'])->first();
    DB::table('queues')->where('id', $q['id'])->update(['status' => 'Unfinished-closed', 'portal_payload' => \App\Support\QueueData::write(['status' => 'Closed'] + \App\Support\QueueData::read($row->portal_payload))]);
    $mine = collect($this->getJson('/api/personnel-assignments', capHeaders())->assertOk()->json('transactions'))->firstWhere('id', $q['id']);
    expect($mine['assignmentStatus'])->toBe('Forwarded to Super Admin');
    DB::table('staff_users')->where('id', 'cap-admin-2')->update(['confidential_access' => true]);
    expect(collect($this->getJson('/api/personnel-assignments', capHeaders('cap-admin-2'))->json('transactions'))->firstWhere('id', $q['id']))->toBeNull();

    $titles = fn (string $who) => collect($this->getJson('/api/attention', capHeaders($who))->assertOk()->json('notifications'))->where('kind', 'ownership')->pluck('title')->all();
    expect($titles('cap-head'))->toBe(['Transaction forwarded to you']);
    expect($titles('cap-admin'))->toBe(['Transaction forwarded to Super Admin']);
    expect($titles('cap-admin-2'))->toBe([]);

    $this->postJson('/api/personnel-assignments/queue/'.$q['id'].'/take-over', ['revision' => 2, 'reason' => 'Accepting the escalation'], capHeaders('cap-head'))->assertOk();
    expect($titles('cap-head'))->toContain('You accepted a forwarded transaction');
    expect($titles('cap-admin'))->toContain('Super Admin accepted your forwarded transaction');
});

it('invalidates staff sessions on logout so the token cannot be reused', function () {
    $headers = capHeaders();
    $this->getJson('/api/session', $headers)->assertOk();
    $this->postJson('/api/logout', [], $headers)->assertOk()->assertHeader('Cache-Control');
    $this->getJson('/api/session', $headers)->assertUnauthorized();
    $this->getJson('/api/capacity-limits', $headers)->assertUnauthorized();
});

it('blocks protected endpoints for the wrong role', function () {
    $this->postJson('/api/personnel-assignments/queue/x/forward', ['revision' => 0, 'reason' => 'Escalating this item'], capHeaders('cap-head'))->assertForbidden();
    $this->getJson('/api/capacity-limits')->assertUnauthorized();
});

it('counts a same-day returning walk-in only once against the daily limit', function () {
    capLimits(2, null)->assertOk();
    $first = $this->verifiedPostJson('/api/visits', capWalkIn(1))->assertCreated()->json('queue');
    $this->verifiedPostJson('/api/visits', capWalkIn(2))->assertCreated();
    $this->verifiedPostJson('/api/visits', capWalkIn(3))->assertStatus(409);
    $this->postJson('/api/queue/'.$first['id'].'/follow-up', ['reason' => 'Needs another visit today', 'returnMode' => 'walkin'], capHeaders())->assertOk();
    // The returning visitor already holds one of today's places, so the full day does not block them.
    $this->postJson('/api/queue/'.$first['id'].'/return-walkin', [], capHeaders())->assertOk()->assertJsonPath('queue.number', 'W-003');
    expect(DailyCapacity::walkIn()['registered'])->toBe(2);
    $this->verifiedPostJson('/api/visits', capWalkIn(4))->assertStatus(409);
});

it('rejects capacity and ownership changes without a staff session', function () {
    $visitor = ['X-Visitor-Token' => VisitorAccess::token('outsider@gmail.com')];
    $this->putJson('/api/capacity-limits', ['walkInDailyLimit' => 1, 'appointmentDailyLimit' => 1, 'revision' => 0], $visitor)->assertUnauthorized();
    $this->postJson('/api/personnel-assignments/queue/x/forward', ['revision' => 0, 'reason' => 'Escalating this item'])->assertUnauthorized();
    $this->postJson('/api/personnel-assignments/queue/x/take-over', ['revision' => 0, 'reason' => 'Taking this over'], capHeaders('cap-admin'))->assertForbidden();
    $this->postJson('/api/personnel-assignments/queue/x/take-over', ['revision' => 0, 'reason' => 'Taking this over'], ['Authorization' => 'Bearer forged-token'])->assertUnauthorized();
});

it('keeps the production API unavailable until the queue numbering migration has run', function () {
    $migration = '2026_12_14_000001_separate_queue_numbering_and_capacity';
    $row = (array) DB::table('migrations')->where('migration', $migration)->first();
    expect($row)->not->toBeEmpty();
    $env = app()['env'];
    app()['env'] = 'production';
    try {
        DB::table('migrations')->where('migration', $migration)->delete();
        $this->getJson('/api/walk-in-capacity')->assertStatus(503);
        DB::table('migrations')->insert(['migration' => $migration, 'batch' => $row['batch']]);
        $this->getJson('/api/walk-in-capacity')->assertOk();
    } finally {
        app()['env'] = $env;
    }
});
