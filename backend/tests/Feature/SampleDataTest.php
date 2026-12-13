<?php
use App\Support\{EmailIndex, QueueData, SampleData, StaffAuth};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Crypt, DB, Hash};

const SAMPLE_TABLES = ['queues', 'shared_transactions', 'shared_visitor_log', 'shared_appointments', 'personnel_assignments', 'transaction_lifecycles', 'notification_outbox', 'queue_counters', 'confidential_cases', 'service_catalog', 'shared_system_settings', 'office_calendar'];

beforeEach(function () {
    $this->artisan('migrate', ['--force' => true]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 10:00', 'Asia/Manila'));
    DB::table('staff_users')->insert(['id' => 'super', 'username' => 'super', 'password_hash' => Hash::make('FixturePassword123'), 'full_name' => 'Super Admin', 'role' => 'SUPER_ADMIN', 'is_active' => true]);
    DB::table('staff_users')->insert(['id' => 'admin', 'username' => 'admin', 'password_hash' => Hash::make('FixturePassword123'), 'full_name' => 'Office Admin', 'role' => 'ADMIN', 'is_active' => true]);
    // Genuine records that must never be touched. APT-SMPL4K is a valid real reference
    // that a case-insensitive LIKE 'APT-SMPL%' would match; the strict id rules must not.
    $real = ['id' => 'APT-SMPL4K', 'code' => 'APT-SMPL4K', 'requestReference' => 'APT-SMPL4K', 'name' => 'Genuine Visitor', 'email' => 'genuine@gmail.com', 'type' => 'Guest', 'service' => 'Good Moral', 'serviceKey' => 'good_moral', 'status' => 'Requested', 'requestStatus' => 'Pending', 'createdAt' => '2026-12-10T09:00:00+08:00', 'receivedAt' => '2026-12-10T09:00:00+08:00', 'attachments' => [], 'shared' => true];
    DB::table('shared_appointments')->insert(['id' => 'APT-SMPL4K', 'visit_id' => 'APT-SMPL4K', 'email' => EmailIndex::key('genuine@gmail.com'), 'service_key' => 'good_moral', 'status' => 'Requested', 'date' => '2026-12-18', 'time' => '09:00', 'payload' => Crypt::encryptString(json_encode($real)), 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $queue = ['id' => 'q0123456789abcdef', 'visitId' => 'VIS-000123', 'number' => 'A-001', 'name' => 'Genuine Walk-in', 'email' => 'walkin@gmail.com', 'visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral', 'source' => 'Walk-in', 'status' => 'Waiting', 'createdAt' => '2026-12-11T09:00:00+08:00', 'checkedInAt' => '2026-12-11T09:00:00+08:00', 'shared' => true];
    DB::table('queues')->insert(QueueData::index($queue) + ['id' => $queue['id'], 'queue_number' => 'A-001', 'prefix' => 'A', 'seq' => 1, 'visitor_type' => 'Student', 'service_label_text' => 'Good Moral', 'source' => 'Walk-in', 'status' => 'Waiting', 'portal_payload' => QueueData::write($queue)]);
    $this->realSnapshot = fn () => collect(SAMPLE_TABLES)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->reject(fn ($r) => SampleData::isId($r->id ?? $r->assignment_key ?? null))->map(fn ($r) => json_encode($r))->sort()->values()->all()])->all();
});
afterEach(fn () => CarbonImmutable::setTestNow());

function sampleCounts(): array
{
    return collect(SampleData::LIKE_PREFIXES)->map(fn ($p, $t) => DB::table($t)->get(['id'])->filter(fn ($r) => SampleData::isId($r->id))->count())->all();
}
function adminHeaders(): array { return ['Authorization' => 'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id', 'admin')->first())]; }
function superHeaders(): array { return ['Authorization' => 'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id', 'super')->first())]; }

it('previews without writing anything and is deterministic', function () {
    $before = collect(SAMPLE_TABLES)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    expect(Artisan::call('uniserve:sample-data', ['action' => 'preview', '--json' => true, '--today' => '2026-12-14']))->toBe(0);
    $first = Artisan::output();
    expect(Artisan::call('uniserve:sample-data', ['action' => 'preview', '--json' => true, '--today' => '2026-12-14']))->toBe(0);
    expect(Artisan::output())->toBe($first)
        ->and(collect(SAMPLE_TABLES)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all())->toBe($before);
    $summary = json_decode($first, true)['summary'];
    expect($summary['visitors'])->toBe(60)->and($summary['walkIns'])->toBe(54)->and($summary['appointments'])->toBe(36)
        ->and($summary['visitorClasses'])->toBe(['Student' => 36, 'Alumni' => 8, 'Parent/Guardian of a Student' => 9, 'Senior Citizen' => 7])
        ->and($summary['window']['from'])->toBe('2026-11-10')->and($summary['window']['to'])->toBe('2026-12-12')
        ->and(array_keys($summary['visitsByMonth']))->toBe(['2026-11', '2026-12'])
        ->and($summary['serviceSource'])->toMatchArray(['table' => 'service_catalog', 'fallback' => 'none', 'catalogRows' => DB::table('service_catalog')->count()]);
    foreach (json_decode($first, true)['visitors'] as $v) expect($v['email'])->toEndWith('@example.com')->and($v['name'])->toMatch('/^[\p{L}\p{M}][\p{L}\p{M}\x{27}\x{2019}\x{2018} .-]*$/u')->and($v['contact'])->toMatch('/^0900\d{7}$/');
});

it('keeps every record inside November 10 to December 12, 2026 and before today', function () {
    // Run on December 1: the window ends the day before, never today or later.
    Artisan::call('uniserve:sample-data', ['action' => 'preview', '--json' => true, '--today' => '2026-12-01']);
    expect(json_decode(Artisan::output(), true)['summary']['window'])->toMatchArray(['from' => '2026-11-10', 'to' => '2026-11-30']);

    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    $manila = fn ($iso) => CarbonImmutable::parse($iso)->setTimezone('Asia/Manila')->toDateString();
    $dates = collect();
    foreach (DB::table('queues')->get() as $row) if (SampleData::isId($row->id)) { $q = QueueData::read($row->portal_payload); foreach (['createdAt', 'checkedInAt', 'calledAt', 'servingAt', 'completedAt', 'cancelledAt', 'receivedAt'] as $f) if (!empty($q[$f])) $dates->push($manila($q[$f])); }
    foreach (['shared_transactions', 'shared_visitor_log', 'shared_appointments'] as $table) foreach (DB::table($table)->get() as $row) if (SampleData::isId($row->id)) {
        $p = json_decode(Crypt::decryptString($row->payload), true);
        foreach (['createdAt', 'completedAt', 'receivedAt', 'timeIn', 'timeOut', 'cancelledAt', 'scheduledConfirmedAt', 'noShowAt'] as $f) if (!empty($p[$f])) $dates->push($manila($p[$f]));
        if ($table === 'shared_appointments') $dates->push($row->date);
    }
    expect($dates->count())->toBeGreaterThan(300)->and($dates->min())->toBeGreaterThanOrEqual('2026-11-10')->and($dates->max())->toBeLessThanOrEqual('2026-12-12');
});

it('uses only the live service catalog, honours who may avail, and stops without one', function () {
    $keys = DB::table('service_catalog')->pluck('key')->all();
    $studentOnly = collect($keys)->first(fn ($k) => !\App\Support\ServicePrivacy::confidential($k) && !preg_match('/complaint|concern|incident/i', $k));
    $row = DB::table('service_catalog')->where('key', $studentOnly)->first();
    $payload = json_decode($row->payload, true); $payload['arta']['whoMayAvail'] = 'Students';
    DB::table('service_catalog')->where('key', $studentOnly)->update(['payload' => json_encode($payload)]);

    Artisan::call('uniserve:sample-data', ['action' => 'preview', '--json' => true, '--today' => '2026-12-14']);
    $catalog = collect(json_decode(Artisan::output(), true)['summary']['serviceCatalog']);
    // Every catalog row is reported, and only catalog keys are used.
    expect($catalog->pluck('key')->sort()->values()->all())->toBe(collect($keys)->sort()->values()->all())
        ->and($catalog->where('included', false)->every(fn ($s) => $s['total'] === 0 && str_starts_with($s['reason'], 'Excluded')))->toBeTrue()
        ->and($catalog->sum('total'))->toBe(90);
    $restricted = $catalog->firstWhere('key', $studentOnly);
    expect($restricted['eligibleVisitors'])->toBe(['Student'])->and(array_keys($restricted['byVisitorCategory']))->each->toBe('Student');

    // An empty catalog stops the command; nothing is generated from any other source.
    $before = collect(SAMPLE_TABLES)->reject(fn ($t) => $t === 'service_catalog')->values()->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    DB::table('service_catalog')->delete();
    expect(Artisan::call('uniserve:sample-data', ['action' => 'preview', '--today' => '2026-12-14']))->toBe(1)
        ->and(Artisan::output())->toContain('service catalog is empty');
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertFailed();
    expect(collect(SAMPLE_TABLES)->reject(fn ($t) => $t === 'service_catalog')->values()->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all())->toBe($before);
});

it('refuses to insert or purge without the batch confirmation', function () {
    $this->artisan('uniserve:sample-data', ['action' => 'insert'])->assertFailed();
    $this->artisan('uniserve:sample-data', ['action' => 'purge', '--confirm' => 'yes'])->assertFailed();
    expect(array_sum(sampleCounts()))->toBe(0);
});

it('inserts linked, marked records once and leaves genuine records unchanged', function () {
    $real = ($this->realSnapshot)();
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    expect(sampleCounts())->toBe(['queues' => 80, 'shared_transactions' => 72, 'shared_visitor_log' => 72, 'shared_appointments' => 36]);
    $this->artisan('uniserve:sample-data', ['action' => 'verify'])->assertSuccessful();

    // Every sample payload carries the batch marker and no ARTA snapshot; no message was queued.
    foreach (DB::table('queues')->get() as $row) if (SampleData::isId($row->id)) expect(SampleData::hasMarker($q = QueueData::read($row->portal_payload)))->toBeTrue()->and($q['artaSnapshot'])->toBeNull()->and($q['email'])->toEndWith('@example.com');
    foreach (['shared_transactions', 'shared_visitor_log', 'shared_appointments'] as $table) foreach (DB::table($table)->get() as $row) if (SampleData::isId($row->id)) expect(SampleData::hasMarker(json_decode(Crypt::decryptString($row->payload), true)))->toBeTrue();
    expect(DB::table('notification_outbox')->count())->toBe(0)
        ->and(DB::table('system_audit')->where('action', 'Sample data inserted')->count())->toBe(1);

    // Status distribution, linkage and unique visit references.
    expect(DB::table('queues')->where('id', 'like', 'QSMP%')->where('status', 'Completed')->count())->toBe(72)
        ->and(DB::table('queues')->where('id', 'like', 'QSMP%')->where('status', 'Cancelled')->count())->toBe(8)
        ->and(DB::table('shared_appointments')->where('id', 'like', 'APT-SMPL%')->where('status', 'Completed')->whereNotNull('queue_id')->count())->toBe(26)
        ->and(DB::table('shared_appointments')->where('id', 'like', 'APT-SMPL%')->where('status', 'No-show')->count())->toBe(4)
        ->and(DB::table('queues')->distinct()->count('visit_id'))->toBe(DB::table('queues')->count());
    $codes = DB::table('shared_transactions')->get()->map(fn ($r) => json_decode(Crypt::decryptString($r->payload), true)['code']);
    expect($codes->unique()->count())->toBe(72)->and($codes->every(fn ($c) => preg_match('/^OSS-\d{6}$/', $c)))->toBeTrue();
    // Sample visits stay before today, so today's live queue and numbering are untouched.
    expect(DB::table('queues')->where('id', 'like', 'QSMP%')->whereDate('created_at', '>=', '2026-12-14')->count())->toBe(0)
        ->and(DB::table('queue_counters')->count())->toBe(0);

    // Running again does not duplicate anything.
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertFailed();
    expect(array_sum(sampleCounts()))->toBe(80 + 72 + 72 + 36)
        ->and(($this->realSnapshot)())->toBe($real);
});

it('feeds the combined report but never ARTA dashboards or ARTA monitoring', function () {
    $before = $this->getJson('/api/arta-dashboard', superHeaders())->assertOk()->json('counts.total');
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    expect($this->getJson('/api/arta-dashboard', superHeaders())->assertOk()->json('counts.total'))->toBe($before);
    app(\App\Http\Controllers\PersonnelAssignmentController::class)->monitorDeadlines();
    expect(DB::table('personnel_assignments')->get(['id'])->filter(fn ($r) => SampleData::isId($r->id))->count())->toBe(0);

    $report = $this->postJson('/api/report-data', ['kind' => 'combined', 'includeConf' => false], adminHeaders())->assertOk();
    $sampleQueues = collect($report->json('queues'))->filter(fn ($q) => SampleData::isId($q['id']));
    expect(collect($report->json('transactions'))->filter(fn ($t) => SampleData::isId($t['id']))->count())->toBe(72)
        ->and($sampleQueues->where('source', 'Walk-in')->count())->toBe(54)
        ->and($sampleQueues->where('source', 'Appointment')->count())->toBe(26)
        ->and(collect($report->json('appointments'))->filter(fn ($a) => SampleData::isId($a['id']))->count())->toBe(36)
        ->and(collect($report->json('appointments'))->pluck('id'))->toContain('APT-SMPL4K');
});

it('shows sample records in admin records, logbook and the service report with correct totals', function () {
    DB::table('academic_years')->insert(['id' => 'ay-2026', 'label' => 'AY 2026-2027', 'start_date' => '2026-08-01', 'end_date' => '2027-07-31', 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    $sampleTxns = DB::table('shared_transactions')->get()->filter(fn ($r) => SampleData::isId($r->id))->map(fn ($r) => json_decode(Crypt::decryptString($r->payload), true));

    // Records and logbook (the dashboard's transaction activity reads the same endpoint).
    $records = $this->getJson('/api/service-records', adminHeaders())->assertOk();
    expect(collect($records->json('transactions'))->filter(fn ($t) => SampleData::isId($t['id']))->count())->toBe(72)
        ->and(collect($records->json('visitorLog'))->filter(fn ($l) => SampleData::isId($l['id']))->count())->toBe(72);
    $this->getJson('/api/queue', adminHeaders())->assertOk();
    $appointments = $this->getJson('/api/appointments?metadata=1', adminHeaders())->assertOk();
    expect(collect($appointments->json('appointments'))->filter(fn ($a) => SampleData::isId($a['id']))->count())->toBe(36);

    $logbook = $this->postJson('/api/report-data', ['kind' => 'logbook', 'includeConf' => false], adminHeaders())->assertOk();
    $logs = collect($logbook->json('visitorLog'))->filter(fn ($l) => SampleData::isId($l['id']));
    expect($logs->count())->toBe(72)->and($logs->every(fn ($l) => !empty($l['timeIn']) && !empty($l['timeOut']) && $l['timeIn'] < $l['timeOut']))->toBeTrue();

    // Academic-year service report: whole year, then a November-only range.
    $service = $sampleTxns->countBy('service')->sortDesc()->keys()->first();
    $ofService = $sampleTxns->where('service', $service);
    $year = $this->postJson('/api/report-data', ['kind' => 'service', 'serviceKey' => $service, 'academicYearId' => 'ay-2026', 'includeConf' => false], adminHeaders())->assertOk();
    expect(collect($year->json('transactions'))->filter(fn ($t) => SampleData::isId($t['id']))->count())->toBe($ofService->count());
    $november = $this->postJson('/api/report-data', ['kind' => 'service', 'serviceKey' => $service, 'academicYearId' => 'ay-2026', 'from' => '2026-11-01', 'to' => '2026-11-30', 'includeConf' => false], adminHeaders())->assertOk();
    expect(collect($november->json('transactions'))->filter(fn ($t) => SampleData::isId($t['id']))->count())
        ->toBe($ofService->filter(fn ($t) => str_starts_with(CarbonImmutable::parse($t['receivedAt'])->setTimezone('Asia/Manila')->toDateString(), '2026-11'))->count());

    // Each sample transaction is counted once.
    expect($sampleTxns->pluck('id')->unique()->count())->toBe(72)->and($sampleTxns->pluck('queueId')->unique()->count())->toBe(72);
});

it('never enters CSAT, CSM response rates, ARTA reports or personnel assignments', function () {
    $reports = fn () => $this->getJson('/api/reports', superHeaders())->assertOk()->json();
    $arta = fn () => $this->postJson('/api/arta-report', ['format' => 'pdf'], superHeaders())->assertOk()->json('counts');
    [$csatBefore, $artaBefore] = [$reports(), $arta()];
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    app(\App\Http\Controllers\PersonnelAssignmentController::class)->monitorDeadlines();
    $csatAfter = $reports();
    expect($csatAfter['feedbackSummary'])->toBe($csatBefore['feedbackSummary'])
        ->and($csatAfter['csmSummary'])->toBe($csatBefore['csmSummary'])
        ->and($arta())->toBe($artaBefore)
        ->and(DB::table('personnel_assignments')->pluck('id')->filter(fn ($id) => SampleData::isId($id))->count())->toBe(0)
        ->and(DB::table('personnel_assignments')->pluck('id')->all())->toContain('appointment:APT-SMPL4K');
    foreach (DB::table('queues')->get() as $row) if (SampleData::isId($row->id)) expect(\App\Support\FeedbackEligibility::statusEligible(QueueData::read($row->portal_payload)))->toBeFalse();
});

it('purges only double-marked sample rows', function () {
    $real = ($this->realSnapshot)();
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    $this->artisan('uniserve:sample-data', ['action' => 'purge', '--confirm' => SampleData::BATCH])->assertSuccessful();
    expect(array_sum(sampleCounts()))->toBe(0)
        ->and(DB::table('shared_appointments')->where('id', 'APT-SMPL4K')->exists())->toBeTrue()
        ->and(DB::table('system_audit')->where('action', 'Sample data removed')->count())->toBe(1);
    $after = ($this->realSnapshot)();
    expect(array_diff_key($after, ['system_audit' => 1]))->toBe(array_diff_key($real, ['system_audit' => 1]));
    // A fresh insert after a purge is allowed.
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
});

// ---------------------------------------------------------------- insert --if-absent

function sampleRun(string $action, array $options = []): array
{
    $args = ['action' => $action] + $options;
    if (in_array($action, ['insert', 'purge'], true)) $args += ['--confirm' => SampleData::BATCH];
    if ($action === 'insert') $args += ['--today' => '2026-12-14'];
    $code = Artisan::call('uniserve:sample-data', $args);
    return [$code, Artisan::output()];
}
/** Every row of the four sample tables plus personnel assignments, for byte-level "nothing changed" checks. */
function sampleTablesDump(): array
{
    return collect(['queues', 'shared_transactions', 'shared_visitor_log', 'shared_appointments', 'personnel_assignments'])
        ->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => json_encode($r))->sort()->values()->all()])->all();
}
const FULL_BATCH = ['queues' => 80, 'shared_transactions' => 72, 'shared_visitor_log' => 72, 'shared_appointments' => 36];

it('inserts the complete batch on the first --if-absent run and verifies it', function () {
    $real = ($this->realSnapshot)();
    [$code, $out] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(0)->and($out)->toContain('Inserted sample batch')->and($out)->toContain('"problems": []')
        ->and(sampleCounts())->toBe(FULL_BATCH)
        ->and(DB::table('system_audit')->where('action', 'Sample data inserted')->count())->toBe(1)
        ->and(($this->realSnapshot)())->toBe($real);
});

it('leaves a complete batch untouched on a second --if-absent run and exits successfully', function () {
    sampleRun('insert', ['--if-absent' => true]);
    $before = sampleTablesDump(); $audits = DB::table('system_audit')->count();
    [$code, $out] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(0)->and($out)->toContain('already present and complete. Nothing was inserted.')->and($out)->toContain('"problems": []')
        ->and(sampleTablesDump())->toBe($before)
        ->and(DB::table('system_audit')->count())->toBe($audits);
});

it('accepts a complete batch from a plain insert, while plain insert still refuses to run twice', function () {
    expect(sampleRun('insert')[0])->toBe(0);
    $before = sampleTablesDump();
    [$plain, $plainOut] = sampleRun('insert');
    expect($plain)->toBe(1)->and($plainOut)->toContain('Refused: 260 sample rows already exist');
    [$code, $out] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(0)->and($out)->toContain('already present and complete')->and(sampleTablesDump())->toBe($before);
});

it('refuses an incomplete batch with the exact discrepancies and changes nothing', function () {
    sampleRun('insert');
    // Simulate a batch that lost rows (for example a manual deletion).
    DB::table('shared_visitor_log')->whereIn('id', [SampleData::logId(1), SampleData::logId(2), SampleData::logId(3)])->delete();
    DB::table('shared_appointments')->where('id', SampleData::appointmentId(36))->delete();
    $before = sampleTablesDump();
    [$code, $out] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(1)
        ->and($out)->toContain('exists but is incomplete or inconsistent. Nothing was inserted.')
        ->and($out)->toContain('shared_visitor_log: 69 marked sample rows, expected 72.')
        ->and($out)->toContain('shared_appointments: 35 marked sample rows, expected 36.')
        ->and(sampleTablesDump())->toBe($before);
    expect(sampleRun('verify')[0])->toBe(1);
});

it('refuses inconsistent records: unmarked sample ids and broken links', function () {
    sampleRun('insert');
    // A row with a sample id but no batch marker is never treated as sample data.
    $row = DB::table('shared_transactions')->where('id', SampleData::transactionId(5))->first();
    $payload = json_decode(Crypt::decryptString($row->payload), true); unset($payload['sampleData']);
    DB::table('shared_transactions')->where('id', $row->id)->update(['payload' => Crypt::encryptString(json_encode($payload))]);
    // A sample logbook entry pointing at a genuine queue.
    DB::table('shared_visitor_log')->where('id', SampleData::logId(7))->update(['queue_id' => 'q0123456789abcdef']);
    $before = sampleTablesDump();
    [$code, $out] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(1)
        ->and($out)->toContain('shared_transactions: 1 rows use a sample id but lack the batch marker ('.SampleData::transactionId(5).').')
        ->and($out)->toContain('shared_transactions: 71 marked sample rows, expected 72.')
        ->and($out)->toContain('Visitor log '.SampleData::logId(7).' has no sample queue.')
        ->and(sampleTablesDump())->toBe($before);
    // Purge removes only double-marked rows; the unmarked one stays for investigation.
    sampleRun('purge');
    expect(DB::table('shared_transactions')->where('id', SampleData::transactionId(5))->exists())->toBeTrue()
        ->and(sampleRun('insert', ['--if-absent' => true])[0])->toBe(1);
});

it('rolls back a partial insertion completely, then inserts cleanly on retry (SQLite)', function () {
    $real = ($this->realSnapshot)();
    // Fail on the 40th transaction row, well after queues, logs and appointments were written.
    DB::statement("CREATE TRIGGER sample_abort BEFORE INSERT ON shared_transactions WHEN NEW.id = '".SampleData::transactionId(40)."' BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
    expect(fn () => sampleRun('insert', ['--if-absent' => true]))->toThrow(Exception::class, 'simulated failure');
    expect(array_sum(sampleCounts()))->toBe(0)
        ->and(DB::table('system_audit')->where('action', 'Sample data inserted')->count())->toBe(0)
        ->and(($this->realSnapshot)())->toBe($real);
    DB::statement('DROP TRIGGER sample_abort');
    [$code] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(0)->and(sampleCounts())->toBe(FULL_BATCH)->and(($this->realSnapshot)())->toBe($real);
});

it('fails verification for an absent batch and for ARTA assignments on sample records', function () {
    [$absent, $absentOut] = sampleRun('verify');
    expect($absent)->toBe(1)->and($absentOut)->toContain('The sample batch is not present.');
    sampleRun('insert');
    DB::table('personnel_assignments')->insert(['id' => 'queue:'.SampleData::queueId(1), 'staff_id' => 'admin', 'staff_name' => 'Office Admin', 'revision' => 1, 'history' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    [$code, $out] = sampleRun('verify');
    expect($code)->toBe(1)->and($out)->toContain('1 personnel assignments reference sample records.');
    [$ifAbsent, $ifAbsentOut] = sampleRun('insert', ['--if-absent' => true]);
    expect($ifAbsent)->toBe(1)->and($ifAbsentOut)->toContain('1 personnel assignments reference sample records.')
        ->and(sampleCounts())->toBe(FULL_BATCH);
});

it('reports staff status changes on sample records without failing', function () {
    sampleRun('insert');
    $id = DB::table('shared_appointments')->where('status', 'No-show')->get(['id'])->first(fn ($r) => SampleData::isId($r->id))->id;
    DB::table('shared_appointments')->where('id', $id)->update(['status' => 'Cancelled']);
    [$code, $out] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(0)->and($out)->toContain('already present and complete')
        ->and($out)->toContain('Status shared_appointments / No-show: 3, inserted as 4 (changed after insertion).');
});

it('purges and then inserts a fresh complete batch with --if-absent', function () {
    $real = ($this->realSnapshot)();
    sampleRun('insert', ['--if-absent' => true]);
    expect(sampleRun('purge')[0])->toBe(0)->and(array_sum(sampleCounts()))->toBe(0);
    [$code, $out] = sampleRun('insert', ['--if-absent' => true]);
    expect($code)->toBe(0)->and($out)->toContain('Inserted sample batch')->and(sampleCounts())->toBe(FULL_BATCH)
        ->and(array_diff_key(($this->realSnapshot)(), ['system_audit' => 1]))->toBe(array_diff_key($real, ['system_audit' => 1]));
});
