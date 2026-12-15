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

it('feeds the combined report and the ARTA dashboard, but never deadline alerts', function () {
    $before = $this->getJson('/api/arta-dashboard', superHeaders())->assertOk()->json('counts.total');
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    expect($this->getJson('/api/arta-dashboard', superHeaders())->assertOk()->json('counts.total'))->toBe($before + 90);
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

it('never enters CSAT, CSM response rates or personnel assignments, but appears in ARTA reports', function () {
    $reports = fn () => $this->getJson('/api/reports', superHeaders())->assertOk()->json();
    $arta = fn () => $this->postJson('/api/arta-report', ['format' => 'pdf'], superHeaders())->assertOk()->json('counts');
    [$csatBefore, $artaBefore] = [$reports(), $arta()];
    $this->artisan('uniserve:sample-data', ['action' => 'insert', '--confirm' => SampleData::BATCH, '--today' => '2026-12-14'])->assertSuccessful();
    app(\App\Http\Controllers\PersonnelAssignmentController::class)->monitorDeadlines();
    $csatAfter = $reports();
    expect($csatAfter['feedbackSummary'])->toBe($csatBefore['feedbackSummary'])
        ->and($csatAfter['csmSummary'])->toBe($csatBefore['csmSummary'])
        ->and($arta()['total'])->toBe($artaBefore['total'] + 90)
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

it('fails verification for an absent batch, and reports staff assignments on sample records without failing', function () {
    [$absent, $absentOut] = sampleRun('verify');
    expect($absent)->toBe(1)->and($absentOut)->toContain('The sample batch is not present.');
    sampleRun('insert');
    // A staff member assigned or forwarded a sample record (this is what blocked the production deploy step).
    DB::table('personnel_assignments')->insert(['id' => 'queue:'.SampleData::queueId(1), 'staff_id' => 'admin', 'staff_name' => 'Office Admin', 'revision' => 1, 'history' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    [$code, $out] = sampleRun('verify');
    expect($code)->toBe(0)->and($out)->toContain('1 personnel assignment rows reference sample records');
    [$ifAbsent, $ifAbsentOut] = sampleRun('insert', ['--if-absent' => true]);
    expect($ifAbsent)->toBe(0)->and($ifAbsentOut)->toContain('1 personnel assignment rows reference sample records')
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

it('records a labelled request action only for completed sample visits, at their existing completion time', function () {
    sampleRun('insert');
    $decode = fn ($row) => json_decode(Crypt::decryptString($row->payload), true);
    $checked = 0;
    foreach (DB::table('shared_transactions')->get() as $row) if (SampleData::isId($row->id)) {
        $t = $decode($row);
        expect($t['requestStatus'])->toBe('Completed')
            ->and($t['requestStatusHistory'])->toHaveCount(1)
            ->and($t['requestStatusHistory'][0])->toMatchArray(['from' => 'Pending', 'to' => 'Completed', 'by' => SampleData::ACTOR_NAME, 'at' => $t['completedAt'], 'sampleData' => SampleData::BATCH])
            ->and($t['requestStatusHistory'][0]['reason'])->toContain('Not an action by OSS staff')
            ->and($t['serviceFulfilledAt'])->toBe($t['completedAt'])
            ->and($t['serviceFulfilledBy'])->toBe(SampleData::ACTOR_ID)
            // The action is never before the request date.
            ->and(CarbonImmutable::parse($t['serviceFulfilledAt'])->gte(CarbonImmutable::parse($t['receivedAt'])))->toBeTrue();
        $queue = QueueData::read(DB::table('queues')->where('id', $row->queue_id)->value('portal_payload'));
        expect($queue['requestStatusHistory'])->toBe($t['requestStatusHistory'])->and($queue['serviceFulfilledAt'])->toBe($t['completedAt']);
        $checked++;
    }
    expect($checked)->toBe(72);
    foreach (DB::table('shared_appointments')->get() as $row) if (SampleData::isId($row->id)) {
        $a = $decode($row);
        if ($row->status === 'Completed') expect($a['requestStatusHistory'][0]['at'])->toBe($a['serviceFulfilledAt'])->and($a['requestStatus'])->toBe('Completed');
        else expect($a)->not->toHaveKey('requestStatusHistory')->and($a)->not->toHaveKey('serviceFulfilledAt')->and($a['requestStatus'])->not->toBe('Completed');
    }
    foreach (DB::table('queues')->where('status', 'Cancelled')->get() as $row) if (SampleData::isId($row->id)) expect(QueueData::read($row->portal_payload))->not->toHaveKey('requestStatusHistory');

    // The service report receives the recorded action; ARTA and lifecycle records stay untouched.
    DB::table('academic_years')->insert(['id' => 'ay-2026', 'label' => 'AY 2026-2027', 'start_date' => '2026-08-01', 'end_date' => '2027-07-31', 'is_current' => true, 'created_at' => now(), 'updated_at' => now()]);
    $service = DB::table('shared_transactions')->get()->filter(fn ($r) => SampleData::isId($r->id))->map($decode)->countBy('service')->keys()->first();
    $report = collect($this->postJson('/api/report-data', ['kind' => 'service', 'serviceKey' => $service, 'academicYearId' => 'ay-2026', 'includeConf' => false], adminHeaders())->assertOk()->json('transactions'))->filter(fn ($t) => SampleData::isId($t['id']));
    expect($report)->not->toBeEmpty()->and($report->every(fn ($t) => !empty($t['serviceFulfilledAt']) && ($t['requestStatusHistory'][0]['to'] ?? null) === 'Completed'))->toBeTrue()
        ->and(DB::table('transaction_lifecycles')->count())->toBe(0)
        ->and(DB::table('personnel_assignments')->get(['id'])->filter(fn ($r) => SampleData::isId($r->id))->count())->toBe(0);
});

// ---------------------------------------------------------------- extend (request actions, pickups, demonstration CSM)

const EXTENSION_KEYS = ['requestStatusRevision', 'requestStatusHistory', 'serviceFulfilledAt', 'serviceFulfilledBy', 'documentPreparation', 'deliveryFormat', 'pickupStatus', 'pickupUpdatedAt', 'documentReadyAt', 'documentReleasedAt', 'documentReleasedBy', 'pickupSampleNote', 'pickupClaimedBy', 'pickupIdentityCheck'];

/** Decrypted sample payloads keyed by table and id, for comparisons independent of ciphertext. */
function samplePayloads(): array
{
    $out = [];
    foreach (SampleData::LIKE_PREFIXES as $table => $prefix) foreach (DB::table($table)->get() as $row) if (SampleData::isId($row->id)) {
        $payload = $table === 'queues' ? QueueData::read($row->portal_payload) : json_decode(Crypt::decryptString($row->payload), true);
        $out[$table][$row->id] = ['status' => $row->status ?? null, 'revision' => $row->revision ?? null, 'payload' => $payload];
    }
    return $out;
}
/**
 * Returns the batch to the state the production insert (commit c34e297) left it in: no request
 * actions, no pickups, no demonstration feedback, no extension markers. That insert never set any
 * of these keys, and set requestStatus Pending on every completed record.
 */
function sortedKeys(array $a): array { foreach ($a as &$v) if (is_array($v)) $v = sortedKeys($v); unset($v); if (!array_is_list($a)) ksort($a); return $a; }
function stripSampleExtensions(): void
{
    $strip = function (array $p): array {
        if (!SampleData::extensions($p)) return $p;
        foreach (EXTENSION_KEYS as $k) unset($p[$k]);
        if (($p['feedback']['sampleData'] ?? null) === SampleData::BATCH) unset($p['feedback']);
        unset($p['sampleData']['extensions']);
        if (in_array($p['requestStatus'] ?? null, ['Completed', 'Released'], true)) $p['requestStatus'] = 'Pending';
        return $p;
    };
    foreach (DB::table('queues')->get() as $row) if (SampleData::isId($row->id)) DB::table('queues')->where('id', $row->id)->update(['portal_payload' => QueueData::write($strip(QueueData::read($row->portal_payload)))]);
    foreach (['shared_transactions', 'shared_appointments'] as $table) foreach (DB::table($table)->get() as $row) if (SampleData::isId($row->id)) {
        $p = json_decode(Crypt::decryptString($row->payload), true);
        if (!SampleData::extensions($p)) continue;
        $update = ['payload' => Crypt::encryptString(json_encode($strip($p)))];
        if ($table === 'shared_appointments') $update['revision'] = $row->revision - 1;
        DB::table($table)->where('id', $row->id)->update($update);
    }
}
function setDocumentOutput(string $value): void
{
    foreach (DB::table('service_catalog')->get() as $row) {
        $p = json_decode($row->payload, true) ?? [];
        $p['arta']['documentOutput'] = $value;
        DB::table('service_catalog')->where('key', $row->key)->update(['payload' => json_encode($p)]);
    }
}

it('extends a batch inserted before extensions existed, once, matching a fresh insert exactly', function () {
    $real = ($this->realSnapshot)();
    sampleRun('insert');
    $fresh = sortedKeys(samplePayloads());
    stripSampleExtensions();
    $old = samplePayloads();
    expect(collect($old['shared_transactions'])->every(fn ($r) => $r['payload']['requestStatus'] === 'Pending' && !isset($r['payload']['requestStatusHistory'])))->toBeTrue();

    [$vCode, $vOut] = sampleRun('verify');
    expect($vCode)->toBe(0)->and($vOut)->toContain('Extension request-actions-v1 is not yet applied to 72 completed sample visits (run extend).')
        ->and($vOut)->toContain('Extension csm-demo-v1 is not yet applied to 72');

    $audits = DB::table('system_audit')->count();
    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(0)->and($out)->toContain('Extended sample batch')
        ->and($out)->toContain('queues: 72 updated')->and($out)->toContain('shared_transactions: 72 updated')->and($out)->toContain('shared_appointments: 26 updated')
        ->and($out)->toContain('72 request actions (0 with document pickup), 48 demonstration CSM responses')
        ->and($out)->toContain('"problems": []')->and($out)->toContain('"notes": []')
        ->and(DB::table('system_audit')->count())->toBe($audits + 1)
        ->and(DB::table('system_audit')->where('action', 'Sample data extended')->count())->toBe(1);
    // The same records, statuses, revisions and timestamps as a batch inserted with the extensions.
    expect(sortedKeys(samplePayloads()))->toBe($fresh)->and(sampleCounts())->toBe(FULL_BATCH)
        ->and(array_diff_key(($this->realSnapshot)(), ['system_audit' => 1]))->toBe(array_diff_key($real, ['system_audit' => 1]));
    // Only payloads changed: no row was added to any table.
    expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});

it('changes nothing and writes no audit entry when extend runs again', function () {
    sampleRun('insert');
    stripSampleExtensions();
    sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    $before = sampleTablesDump(); $audits = DB::table('system_audit')->count();
    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(0)->and($out)->toContain('already has every extension it can take. Nothing was changed.')
        ->and(sampleTablesDump())->toBe($before)->and(DB::table('system_audit')->count())->toBe($audits);
});

it('refuses to extend without confirmation, an absent batch, or an inconsistent batch', function () {
    [$noConfirm] = sampleRun('extend');
    expect($noConfirm)->toBe(1);
    [$absent, $absentOut] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($absent)->toBe(1)->and($absentOut)->toContain('is not present. Nothing was changed.');
    sampleRun('insert');
    stripSampleExtensions();
    $id = DB::table('shared_visitor_log')->get(['id'])->first(fn ($r) => SampleData::isId($r->id))->id;
    DB::table('shared_visitor_log')->where('id', $id)->delete();
    $before = sampleTablesDump();
    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(1)->and($out)->toContain('incomplete or inconsistent. Nothing was changed.')
        ->and($out)->toContain('shared_visitor_log: 71 marked sample rows, expected 72.')
        ->and(sampleTablesDump())->toBe($before);
});

it('rolls back a failed extension completely', function () {
    sampleRun('insert');
    stripSampleExtensions();
    $before = sampleTablesDump();
    // Fail on the last appointment write, after queues and transactions were already updated.
    DB::statement("CREATE TRIGGER fail_extend BEFORE UPDATE ON shared_appointments BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
    expect(fn () => sampleRun('extend', ['--confirm' => SampleData::BATCH]))->toThrow(Exception::class);
    DB::statement('DROP TRIGGER fail_extend');
    expect(sampleTablesDump())->toBe($before)->and(DB::table('system_audit')->where('action', 'Sample data extended')->count())->toBe(0);
    expect(sampleRun('extend', ['--confirm' => SampleData::BATCH])[0])->toBe(0);
});

it('records labelled document pickups only for services confirmed as producing a physical document', function () {
    setDocumentOutput('physical');
    [$code, $out] = sampleRun('insert');
    expect($code)->toBe(0);
    $pickups = 0;
    foreach (samplePayloads()['shared_transactions'] as $r) {
        $t = $r['payload'];
        if (($t['pickupStatus'] ?? null) !== 'Claimed') { expect($t['requestStatus'])->toBe('Completed'); continue; }
        $pickups++;
        $h = $t['requestStatusHistory'];
        expect($t['requestStatus'])->toBe('Released')->and(array_column($h, 'to'))->toBe(['In Progress', 'For Release', 'Released'])
            ->and(collect($h)->every(fn ($e) => $e['by'] === SampleData::ACTOR_NAME && $e['sampleData'] === SampleData::BATCH && str_contains($e['reason'], 'Not an action by OSS staff')))->toBeTrue()
            ->and($h[0]['at'])->toBe($t['completedAt'])
            ->and($t['documentReadyAt'] > $t['completedAt'] && $t['documentReleasedAt'] > $t['documentReadyAt'])->toBeTrue()
            ->and($t['serviceFulfilledAt'])->toBe($t['documentReleasedAt'])
            ->and($t['pickupSampleNote'])->toBe('Demonstration only. No document was prepared or released.')
            ->and($t['pickupIdentityCheck'])->toContain('no identity check was performed')
            ->and(CarbonImmutable::parse($t['documentReleasedAt'])->setTimezone('Asia/Manila')->toDateString() <= '2026-12-12')->toBeTrue();
    }
    expect($pickups)->toBeGreaterThan(30)->and($pickups)->toBeLessThan(72)
        ->and($out)->toContain("72 request actions ({$pickups} with document pickup)");
    // Nothing is left in a state the admin dashboard counts as work in progress.
    foreach (samplePayloads()['queues'] as $r) expect(in_array($r['payload']['pickupStatus'] ?? null, ['Preparing', 'Ready'], true))->toBeFalse();
});

it('records no pickups for services that are not confirmed, digital-only or without a document', function () {
    foreach (['not_confirmed', 'none', 'digital'] as $value) {
        setDocumentOutput($value);
        sampleRun('insert');
        expect(collect(samplePayloads()['shared_transactions'])->filter(fn ($r) => isset($r['payload']['pickupStatus']))->count())->toBe(0);
        sampleRun('purge');
    }
});

it('keeps demonstration CSM responses out of official CSM, CSAT and public ratings, and shows them only on request', function () {
    // A genuine completed visit with a real CSM response, which official figures must keep counting.
    $genuine = ['id' => 'q00000000000feed1', 'visitId' => 'VIS-000777', 'number' => 'A-002', 'name' => 'Genuine Respondent', 'email' => 'respondent@gmail.com', 'visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral', 'source' => 'Walk-in', 'status' => 'Completed', 'createdAt' => '2026-12-01T01:00:00+00:00', 'completedAt' => '2026-12-01T02:00:00+00:00',
        'feedback' => ['questionnaireVersion' => \App\Support\CsmSurvey::VERSION, 'clientType' => 'Citizen', 'cc1' => 1, 'cc2' => 1, 'cc3' => 1, 'sqd' => array_fill(0, 9, 5), 'originalReference' => 'VIS-000777', 'service' => 'Good Moral', 'serviceKey' => 'good_moral', 'submittedAt' => '2026-12-01T02:10:00+00:00', 'completedAt' => '2026-12-01T02:00:00+00:00']];
    DB::table('queues')->insert(QueueData::index($genuine) + ['id' => $genuine['id'], 'queue_number' => 'A-002', 'prefix' => 'A', 'seq' => 2, 'visitor_type' => 'Student', 'service_label_text' => 'Good Moral', 'source' => 'Walk-in', 'status' => 'Completed', 'portal_payload' => QueueData::write($genuine)]);

    $official = fn () => [
        $this->getJson('/api/reports', superHeaders())->assertOk()->json(['csmSummary']),
        $this->getJson('/api/reports', superHeaders())->assertOk()->json(['feedbackSummary']),
        $this->getJson('/api/service-evaluations', adminHeaders())->assertOk()->json(),
        $this->getJson('/api/public-feedback')->assertOk()->json(),
    ];
    $before = $official();
    sampleRun('insert');
    $after = $official();
    expect($after)->toBe($before)
        ->and(collect($after[2]['csmResponses'])->pluck('reference')->all())->toBe(['VIS-000777'])
        ->and($after[2])->not->toHaveKey('demonstration');

    $demo = $this->getJson('/api/service-evaluations?demonstration=1', adminHeaders())->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    $sampleFeedback = collect(samplePayloads()['queues'])->pluck('payload.feedback')->filter()->values();
    expect($demo['demonstration'])->toBeTrue()->and($demo['demonstrationBatch'])->toBe(SampleData::BATCH)
        ->and($demo['csmResponses'])->toHaveCount(48)->and($sampleFeedback)->toHaveCount(48)
        ->and(collect($demo['csmResponses'])->pluck('reference')->contains('VIS-000777'))->toBeFalse()
        ->and($demo['csmTransactions'])->toHaveCount(72)
        ->and($demo['responses'])->toBe([])
        ->and($sampleFeedback->every(fn ($f) => \App\Support\CsmSurvey::complete($f) && $f['sampleData'] === SampleData::BATCH && $f['email'] === null && $f['clientType'] === 'Citizen'))->toBeTrue();
    // Each response belongs to a completed sample visit and was submitted after it, inside the window.
    foreach (samplePayloads()['queues'] as $r) if (isset($r['payload']['feedback'])) {
        $f = $r['payload']['feedback'];
        expect($r['status'])->toBe('Completed')->and($f['originalReference'])->toBe($r['payload']['visitId'])
            ->and($f['submittedAt'] > $f['completedAt'])->toBeTrue()->and($f['surveyDate'] <= '2026-12-12')->toBeTrue();
    }
    // Demonstration mode is staff-only, like the official summary.
    $this->getJson('/api/service-evaluations?demonstration=1')->assertUnauthorized();
});

it('purges extended records, including demonstration feedback and pickups, and nothing genuine', function () {
    $real = ($this->realSnapshot)();
    setDocumentOutput('physical');
    sampleRun('insert');
    expect(sampleRun('purge')[0])->toBe(0)->and(array_sum(sampleCounts()))->toBe(0)
        ->and($this->getJson('/api/service-evaluations?demonstration=1', adminHeaders())->json('csmResponses'))->toBe([]);
    $after = ($this->realSnapshot)();
    expect(array_diff_key($after, ['system_audit' => 1, 'service_catalog' => 1]))->toBe(array_diff_key($real, ['system_audit' => 1, 'service_catalog' => 1]));
});

it('gives the Transaction Summary and Service Report a recorded action for every completed sample transaction', function () {
    sampleRun('insert');
    $rows = collect($this->postJson('/api/report-data', ['kind' => 'combined', 'includeConf' => false], adminHeaders())->assertOk()->json('transactions'))
        ->filter(fn ($t) => SampleData::isId($t['id'] ?? null));
    expect($rows)->toHaveCount(72)
        ->and($rows->every(fn ($t) => $t['requestStatus'] === 'Completed' && $t['serviceFulfilledAt'] === $t['completedAt'] && end($t['requestStatusHistory'])['to'] === 'Completed'))->toBeTrue();
    // Hand the same records to the Transaction Summary's own row builder (shared/service-transaction-summary.js).
    file_put_contents($file = sys_get_temp_dir().'/uniserve-summary-rows.json', json_encode($rows->values()->all()));
    $script = base_path('../shared/service-transaction-summary.js');
    $node = "const vm=require('vm'),fs=require('fs');const c={window:{},Intl,Date,Map,Number,String,Math};vm.createContext(c);vm.runInContext(fs.readFileSync(process.argv[1],'utf8'),c);"
        ."const rows=c.window.ServiceTransactionSummary.build(JSON.parse(fs.readFileSync(process.argv[2],'utf8')),{from:'2026-11-10',to:'2026-12-12'});console.log(JSON.stringify(rows));";
    $out = json_decode(shell_exec('node -e '.escapeshellarg($node).' '.escapeshellarg($script).' '.escapeshellarg($file)), true);
    @unlink($file);
    expect($out)->toHaveCount(72)
        ->and(collect($out)->every(fn ($r) => $r['actedAt'] !== null && $r['processingTime'] !== 'Not available'))->toBeTrue();
});

it('never overwrites a sample request that staff already acted on, and keeps reporting it', function () {
    sampleRun('insert');
    stripSampleExtensions();
    // A staff member moved one completed sample walk-in's request to In Progress after insertion.
    $row = DB::table('shared_transactions')->get()->first(fn ($r) => SampleData::isId($r->id));
    $t = json_decode(Crypt::decryptString($row->payload), true);
    $staff = ['from' => 'Pending', 'to' => 'In Progress', 'by' => 'Office Admin', 'at' => '2026-12-13T06:00:00+00:00', 'reason' => ''];
    $t['requestStatus'] = 'In Progress'; $t['requestStatusHistory'] = [$staff];
    DB::table('shared_transactions')->where('id', $row->id)->update(['payload' => Crypt::encryptString(json_encode($t))]);
    $q = QueueData::read(DB::table('queues')->where('id', $row->queue_id)->value('portal_payload'));
    $q['requestStatus'] = 'In Progress'; $q['requestStatusHistory'] = [$staff];
    DB::table('queues')->where('id', $row->queue_id)->update(['portal_payload' => QueueData::write($q)]);
    $txnBefore = DB::table('shared_transactions')->where('id', $row->id)->value('payload');

    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(0)->and($out)->toContain('71 request actions')->and($out)->toContain('skipped: 1 completed sample visits')
        ->and($out)->toContain($q['visitId'])
        ->and($out)->toContain('Extension request-actions-v1 is not yet applied to 1 completed sample visits')
        ->and(DB::table('shared_transactions')->where('id', $row->id)->value('payload'))->toBe($txnBefore);
    $after = QueueData::read(DB::table('queues')->where('id', $row->queue_id)->value('portal_payload'));
    expect($after['requestStatusHistory'])->toBe([$staff])->and($after['requestStatus'])->toBe('In Progress')
        ->and($after)->not->toHaveKey('serviceFulfilledAt')
        ->and(SampleData::extensions($after))->not->toContain('request-actions-v1');

    // Later deployments leave it alone and write nothing.
    $dump = sampleTablesDump(); $audits = DB::table('system_audit')->count();
    [$again, $againOut] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($again)->toBe(0)->and($againOut)->toContain('Nothing was changed.')->and($againOut)->toContain('skipped: 1')
        ->and(sampleTablesDump())->toBe($dump)->and(DB::table('system_audit')->count())->toBe($audits);
});

// ---------------------------------------------------------------- ARTA demonstration (arta-demo-v1)

/** Every catalog service verified against a synthetic Charter on a Monday-Friday 08:00-17:00 ARTA calendar. */
function verifySampleArta(int $workingDays = 3, string $payment = 'not_required'): void
{
    $document = ['documentTitle' => 'Synthetic test Charter', 'edition' => 'Test edition', 'effectiveDate' => '2026-01-01', 'officialUrl' => 'https://example.test/charter.pdf', 'verifiedAt' => '2026-01-02T08:00:00+08:00'];
    $settings = json_decode(DB::table('shared_system_settings')->where('id', 1)->value('payload') ?? '{}', true) ?: [];
    $settings['citizensCharter'] = $document + ['verified' => true];
    DB::table('shared_system_settings')->updateOrInsert(['id' => 1], ['payload' => json_encode($settings)]);
    foreach (DB::table('service_catalog')->get() as $row) {
        $p = json_decode($row->payload, true) ?? [];
        $p['arta'] = array_merge($p['arta'] ?? [], ['classification' => 'Simple', 'processingTime' => $workingDays, 'processingUnit' => 'Working Days', 'processingDuration' => ['workingDays' => $workingDays, 'hours' => 0, 'minutes' => 0],
            'paymentRequirement' => $payment, 'standardsVerified' => true, 'charterReference' => 'Synthetic fixture Charter, page 1', 'effectiveDate' => '2026-01-01', 'standardsVerifiedAt' => '2026-01-01T00:00:00+08:00', 'charterDocumentSnapshot' => $document]);
        DB::table('service_catalog')->where('key', $row->key)->update(['payload' => json_encode($p)]);
    }
    $calendar = json_decode(DB::table('office_calendar')->where('id', 1)->value('payload') ?? '{}', true) ?: \App\Support\OfficeCalendar::defaults();
    $work = ['open' => true, 'start' => '08:00', 'end' => '17:00']; $closed = ['open' => false, 'start' => null, 'end' => null];
    $calendar['artaCalendars'] = [['effectiveDate' => '2026-01-01', 'verified' => true, 'verificationSource' => 'official', 'timezone' => 'Asia/Manila', 'weekly' => [$closed, $work, $work, $work, $work, $work, $closed], 'breaks' => [], 'days' => []]];
    DB::table('office_calendar')->updateOrInsert(['id' => 1], ['payload' => json_encode($calendar)]);
}

function artaDemoConfig(): void
{
    config(['services.appointment_lifecycle_integration' => true, 'services.arta_counting_policy_version' => 'office-calendar-operational-v1', 'services.arta_local_mock_data' => false, 'services.arta_counting_policy_test_fixture' => null]);
}
function sampleTiming($test, string $kind, string $id): array
{
    return $test->getJson("/api/personnel-assignments/{$kind}/{$id}/timing?establishedOnly=1", superHeaders())->assertOk()->json('artaTiming');
}
function sampleAssignmentRows(): int
{
    return DB::table('personnel_assignments')->get(['id'])->filter(fn ($r) => SampleData::isId($r->id))->count();
}

it('measures sample visits with the ARTA calculation and shows them in the ordinary dashboard, report and monitor', function () {
    artaDemoConfig(); setDocumentOutput('physical'); verifySampleArta();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $official = fn () => $this->getJson('/api/arta-dashboard', superHeaders())->assertOk()->json();
    $officialReport = fn () => $this->postJson('/api/arta-report', ['format' => 'pdf'], superHeaders())->assertOk()->json('counts');
    [$dashBefore, $reportBefore] = [$official(), $officialReport()];

    [$code, $out] = sampleRun('insert');
    expect($code)->toBe(0)->and($out)->toContain("ARTA demonstration: 72 visits with a Citizen's Charter snapshot, 72 original deadlines established")
        ->and(sampleAssignmentRows())->toBe(72);

    // The ordinary dashboard, report and monitor list include the sample visits, with no separate label.
    $dash = $official(); $c = $dash['counts']; $b = $dashBefore['counts'];
    expect($dash)->not->toHaveKey('demonstration')->not->toHaveKey('demonstrationNotice')
        ->and($c['total'] - $b['total'])->toBe(90)->and($c['walkIn'] - $b['walkIn'])->toBe(54)->and($c['appointment'] - $b['appointment'])->toBe(36)
        ->and(($c['completed_within_deadline'] + $c['completed_beyond_deadline']) - ($b['completed_within_deadline'] + $b['completed_beyond_deadline']))->toBe(72)
        ->and($c['completed_within_deadline'] - $b['completed_within_deadline'])->toBeGreaterThan(60)
        ->and($c['completed_beyond_deadline'] - $b['completed_beyond_deadline'])->toBeGreaterThan(0)
        ->and($c['review_required'])->toBe($b['review_required'])->and($c['cancelled'] - $b['cancelled'])->toBe(14)
        ->and($c['officiallyIssued'] - $b['officiallyIssued'])->toBe(72)
        ->and($dash['timeMeasures']['artaProcessing']['count'] - $dashBefore['timeMeasures']['artaProcessing']['count'])->toBe(72);
    expect($officialReport()['total'] - $reportBefore['total'])->toBe(90);
    $report = $this->postJson('/api/arta-report', ['format' => 'preview'], superHeaders())->assertOk()->json();
    expect($report)->not->toHaveKey('demonstrationNotice')
        ->and(collect($report['records'])->pluck('reference')->filter(fn ($r) => str_starts_with((string) $r, 'APT-SMPL'))->count())->toBeGreaterThan(0);
    expect(collect($this->getJson('/api/arta-monitor', superHeaders())->assertOk()->json('transactions'))->filter(fn ($t) => SampleData::isId($t['key']))->count())->toBeGreaterThan(0);

    // Deadline alerts and notifications still never fire for sample records.
    app(\App\Http\Controllers\PersonnelAssignmentController::class)->monitorDeadlines();
    foreach (DB::table('personnel_assignments')->get() as $row) if (SampleData::isId($row->id))
        expect(json_decode(Crypt::decryptString($row->receipt_evidence_payload), true)['monitorEvents'] ?? [])->toBe([])->and($row->staff_id)->toBeNull();

    $decode = fn ($row) => json_decode(Crypt::decryptString($row->payload), true);
    $walkIns = 0; $advance = 0;
    foreach (DB::table('shared_transactions')->get() as $row) if (SampleData::isId($row->id)) {
        $t = $decode($row); $q = QueueData::read(DB::table('queues')->where('id', $row->queue_id)->value('portal_payload'));
        $timing = sampleTiming($this, 'transaction', $row->id);
        expect($timing['status'])->toBe('calculated')->and($timing['processingEndEvent'])->toBe('document_issued')
            ->and($timing['documentIssuedAt'])->toBe(CarbonImmutable::parse($t['documentIssuedAt'])->toIso8601String())
            ->and(CarbonImmutable::parse($t['documentIssuedAt'])->lte(CarbonImmutable::parse($t['documentReleasedAt'] ?? $t['serviceFulfilledAt'])))->toBeTrue()
            ->and($t['documentIssuanceNote'])->toContain('Demonstration only');
        if (($q['source'] ?? null) === 'Walk-in') {
            // Walk-in: the clock starts at the counter receipt of the last requirement, never at registration.
            $walkIns++;
            expect(CarbonImmutable::parse($timing['processingStart'])->eq(CarbonImmutable::parse($q['servingAt'])))->toBeTrue()
                ->and($t['documentIssuedAt'])->toBe($t['documentReadyAt'] ?? $t['completedAt']);
        } elseif (CarbonImmutable::parse($t['documentIssuedAt'])->lt(CarbonImmutable::parse($q['checkedInAt']))) {
            // Appointment: accepted uploads start the clock, so the document is issued before the visit and collected at it.
            $advance++;
            expect(CarbonImmutable::parse($timing['processingStart'])->lt(CarbonImmutable::parse($q['checkedInAt'])))->toBeTrue()
                ->and($t['documentReleasedAt'])->toBe($q['completedAt'])->and($timing['monitorState'])->toBe('completed_within_deadline');
        }
    }
    expect($walkIns)->toBe(46)->and($advance)->toBeGreaterThan(15);
});

it('records a written approval for services without a document and leaves unconfirmed outputs as genuine records would be', function () {
    artaDemoConfig(); setDocumentOutput('none'); verifySampleArta();
    sampleRun('insert');
    $txn = DB::table('shared_transactions')->get()->first(fn ($r) => SampleData::isId($r->id));
    $t = json_decode(Crypt::decryptString($txn->payload), true);
    expect(collect($t['requestStatusHistory'])->pluck('to')->all())->toBe(['Approved', 'Completed'])
        ->and(collect($t['requestStatusHistory'])->every(fn ($e) => ($e['sampleData'] ?? null) === SampleData::BATCH))->toBeTrue();
    $timing = sampleTiming($this, 'transaction', $txn->id);
    expect($timing['processingEndEvent'])->toBe('approved')->and($timing['endEventConfirmed'])->toBeTrue()
        ->and($this->getJson('/api/arta-dashboard', superHeaders())->json('counts.review_required'))->toBe(0);
});

it('records the counter payment receipt when the Charter requires a fee, so every completed visit gets its deadline', function () {
    artaDemoConfig(); setDocumentOutput('physical'); verifySampleArta(3, 'required');
    [$code, $out] = sampleRun('insert');
    expect($code)->toBe(0)->and($out)->toContain("72 visits with a Citizen's Charter snapshot, 72 original deadlines established");
    foreach (DB::table('queues')->get() as $row) if (SampleData::isId($row->id) && $row->status === 'Completed') {
        $q = QueueData::read($row->portal_payload);
        $paid = collect($q['requirementChecks'])->firstWhere('requirement', QueueData::PAYMENT_REQUIREMENT);
        expect($paid['checked'])->toBeTrue()->and($paid['paymentReceivedAt'])->not->toBeEmpty();
    }
    $c = $this->getJson('/api/arta-dashboard', superHeaders())->assertOk()->json('counts');
    expect($c['review_required'])->toBe(0)->and($c['completed_within_deadline'] + $c['completed_beyond_deadline'])->toBe(72);
});

it('repairs a batch that received the ARTA extension before the fee was recorded, and only once', function () {
    artaDemoConfig(); setDocumentOutput('physical'); verifySampleArta(3, 'required');
    sampleRun('insert');
    // As in production before this fix: the extension is marked, but no payment check and no deadline exist.
    foreach (['queues' => 'portal_payload', 'shared_transactions' => 'payload'] as $table => $column) foreach (DB::table($table)->get() as $row) if (SampleData::isId($row->id)) {
        $p = $table === 'queues' ? QueueData::read($row->$column) : json_decode(Crypt::decryptString($row->$column), true);
        if (empty($p['requirementChecks'])) continue;
        $p['requirementChecks'] = array_values(array_filter($p['requirementChecks'], fn ($c) => ($c['requirement'] ?? null) !== QueueData::PAYMENT_REQUIREMENT));
        DB::table($table)->where('id', $row->id)->update([$column => $table === 'queues' ? QueueData::write($p) : Crypt::encryptString(json_encode($p))]);
    }
    DB::table('personnel_assignments')->get()->each(fn ($r) => SampleData::isId($r->id) ? DB::table('personnel_assignments')->where('id', $r->id)->delete() : null);
    expect(sampleAssignmentRows())->toBe(0);

    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(0)->and($out)->toContain('72 original deadlines established')->and(sampleAssignmentRows())->toBe(72);
    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(0)->and($out)->toContain('0 original deadlines established');
});

it('gives no ARTA timing without verified Charter data, then applies it once the Charter is verified', function () {
    artaDemoConfig(); setDocumentOutput('physical');
    [, $out] = sampleRun('insert');
    expect($out)->toContain("no verified Citizen's Charter data, so no ARTA timing for:")->and(sampleAssignmentRows())->toBe(0);
    // Nothing is pending while no service has verified Charter data.
    expect(sampleRun('verify')[1])->not->toContain('Extension arta-demo-v1 is not yet applied');

    verifySampleArta();
    [$verify, $verifyOut] = sampleRun('verify');
    expect($verify)->toBe(0)->and($verifyOut)->toContain('Extension arta-demo-v1 is not yet applied to 72 completed sample visits');
    [$code, $extendOut] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(0)->and($extendOut)->toContain('72 original deadlines established')->and(sampleAssignmentRows())->toBe(72);

    // A rerun changes nothing and writes no audit entry.
    $dump = sampleTablesDump(); $audits = DB::table('system_audit')->count();
    [$again, $againOut] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($again)->toBe(0)->and($againOut)->toContain('Nothing was changed.')->and(sampleTablesDump())->toBe($dump)->and(DB::table('system_audit')->count())->toBe($audits);

    // Purge removes the demonstration deadlines with the batch.
    sampleRun('purge');
    expect(sampleAssignmentRows())->toBe(0);
});

it('reports sample records that staff assigned or acted on without failing, and adds no events to their requests', function () {
    artaDemoConfig(); setDocumentOutput('physical');
    sampleRun('insert');
    $row = DB::table('shared_transactions')->get()->first(fn ($r) => SampleData::isId($r->id));
    $t = json_decode(Crypt::decryptString($row->payload), true);
    $staff = ['from' => 'For Release', 'to' => 'Released', 'by' => 'Office Admin', 'at' => '2026-12-13T06:00:00+00:00', 'reason' => ''];
    $t['requestStatusHistory'][] = $staff;
    DB::table('shared_transactions')->where('id', $row->id)->update(['payload' => Crypt::encryptString(json_encode($t))]);
    DB::table('personnel_assignments')->insert(['id' => $t['assignmentKey'], 'staff_id' => 'admin', 'staff_name' => 'Office Admin', 'revision' => 1, 'history' => '[]', 'created_at' => now(), 'updated_at' => now()]);

    verifySampleArta();
    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    $after = json_decode(Crypt::decryptString(DB::table('shared_transactions')->where('id', $row->id)->value('payload')), true);
    expect($code)->toBe(0)->and($out)->toContain('personnel assignment rows reference sample records')
        ->and($after['requestStatusHistory'])->toBe($t['requestStatusHistory'])->and($after)->not->toHaveKey('documentIssuedAt')
        ->and($after['artaSnapshot']['classification'])->toBe('Simple')
        ->and(DB::table('personnel_assignments')->where('id', $t['assignmentKey'])->value('staff_id'))->toBe('admin');
});

it('covers the visit dates in the sample calendar copy, fits short standards, and never changes the office calendar', function () {
    artaDemoConfig(); setDocumentOutput('physical'); verifySampleArta();
    foreach (DB::table('service_catalog')->get() as $row) {
        $p = json_decode($row->payload, true);
        $p['arta'] = array_merge($p['arta'], ['processingTime' => 15, 'processingUnit' => 'Minutes', 'processingDuration' => ['workingDays' => 0, 'hours' => 0, 'minutes' => 15]]);
        DB::table('service_catalog')->where('key', $row->key)->update(['payload' => json_encode($p)]);
    }
    // As in production: the office entered its ARTA calendar after the sample visit dates.
    $c = json_decode(DB::table('office_calendar')->where('id', 1)->value('payload'), true); $c['artaCalendars'][0]['effectiveDate'] = '2026-12-13';
    DB::table('office_calendar')->where('id', 1)->update(['payload' => json_encode($c)]);
    $office = DB::table('office_calendar')->where('id', 1)->value('payload');

    [$code, $out] = sampleRun('insert');
    expect($code)->toBe(0)->and($out)->toContain('72 original deadlines established')->and($out)->toContain('issuance times fitted')
        ->and($out)->not->toContain('no ARTA deadline yet')
        ->and(DB::table('office_calendar')->where('id', 1)->value('payload'))->toBe($office);
    $counts = $this->getJson('/api/arta-dashboard', superHeaders())->assertOk()->json('counts');
    expect($counts['review_required'])->toBe(0)->and($counts['completed_within_deadline'] + $counts['completed_beyond_deadline'])->toBe(72)
        ->and($counts['completed_within_deadline'])->toBeGreaterThan(55)->and($counts['completed_beyond_deadline'])->toBeGreaterThan(0);
    foreach (DB::table('shared_transactions')->get() as $row) if (SampleData::isId($row->id)) {
        $t = json_decode(Crypt::decryptString($row->payload), true);
        expect($t['artaSnapshot']['calendarVersions'][0]['effectiveDate'])->toBe('2026-10-01');
        if (!empty($t['documentReleasedAt'])) expect(CarbonImmutable::parse($t['documentIssuedAt'])->lte(CarbonImmutable::parse($t['documentReleasedAt'])))->toBeTrue();
    }

    // Visits extended before this (calendar copy starting 2026-12-13, no deadline) are repaired once by extend.
    $old = json_decode($office, true)['artaCalendars'];
    foreach (['queues' => 'portal_payload', 'shared_transactions' => 'payload'] as $table => $column) foreach (DB::table($table)->get() as $row) if (SampleData::isId($row->id)) {
        $p = $table === 'queues' ? QueueData::read($row->$column) : json_decode(Crypt::decryptString($row->$column), true);
        if (empty($p['artaSnapshot'])) continue;
        $p['artaSnapshot']['calendarVersions'] = \App\Support\PhilippineHolidayCalendar::applyToArtaVersions($old);
        DB::table($table)->where('id', $row->id)->update([$column => $table === 'queues' ? QueueData::write($p) : Crypt::encryptString(json_encode($p))]);
    }
    DB::table('personnel_assignments')->get()->each(fn ($r) => SampleData::isId($r->id) ? DB::table('personnel_assignments')->where('id', $r->id)->delete() : null);
    [$code, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($code)->toBe(0)->and($out)->toContain('72 original deadlines established')->and(sampleAssignmentRows())->toBe(72);
    [, $out] = sampleRun('extend', ['--confirm' => SampleData::BATCH]);
    expect($out)->toContain('Nothing was changed');
});
