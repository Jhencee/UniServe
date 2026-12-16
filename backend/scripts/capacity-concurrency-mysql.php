<?php
/**
 * Concurrency check for automatic intake capacity against a real MySQL server.
 *
 * SQLite cannot hold row locks, so the feature tests cannot prove that simultaneous registrations are
 * serialized. This script creates a scratch database (uniserve_capacity_test), migrates it, and fires
 * simultaneous requests from separate PHP processes through the real HTTP kernel. It never touches any other
 * database and drops the scratch database at the end (pass --keep to inspect it).
 *
 *   php scripts/capacity-concurrency-mysql.php
 *
 * Connection: CAPACITY_MYSQL_HOST, CAPACITY_MYSQL_PORT, CAPACITY_MYSQL_USER, CAPACITY_MYSQL_PASSWORD
 * (each defaults to the DB_* value in .env). The account needs CREATE and DROP on uniserve_capacity_test.
 */

const SCRATCH = 'uniserve_capacity_test';
const NOW = '2026-10-13 10:00';
$root = dirname(__DIR__);

function env_file(string $root): array
{
    $values = [];
    foreach (@file($root.'/.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/', $line, $m)) $values[$m[1]] = trim($m[2], "\"'");
    }
    return $values;
}

function connection(string $root): array
{
    $env = env_file($root);
    return [
        'host' => getenv('CAPACITY_MYSQL_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'),
        'port' => getenv('CAPACITY_MYSQL_PORT') ?: ($env['DB_PORT'] ?? '3306'),
        'user' => getenv('CAPACITY_MYSQL_USER') ?: ($env['DB_USERNAME'] ?? 'root'),
        'password' => getenv('CAPACITY_MYSQL_PASSWORD') !== false ? getenv('CAPACITY_MYSQL_PASSWORD') : ($env['DB_PASSWORD'] ?? ''),
    ];
}

function child_env(array $c): array
{
    return array_merge(getenv(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => $c['host'], 'DB_PORT' => (string) $c['port'],
        'DB_DATABASE' => SCRATCH, 'DB_USERNAME' => $c['user'], 'DB_PASSWORD' => $c['password'], 'DB_URL' => '',
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'BROADCAST_CONNECTION' => 'null', 'TURNSTILE_ENABLED' => 'false', 'APPOINTMENT_LIFECYCLE_INTEGRATION' => 'false', 'ARTA_LOCAL_MOCK_DATA' => 'false',
    ]);
}

/** Inside a child process: boot the application against the scratch database only. */
function boot(string $root)
{
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $kernel->bootstrap();
    if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== SCRATCH) {
        fwrite(STDERR, "Refusing to run: not connected to the scratch database.\n");
        exit(3);
    }
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse(NOW, 'Asia/Manila'));
    Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse(NOW, 'Asia/Manila'));
    return $kernel;
}

function appointment_payload(int $n, string $date, string $time, string $email): array
{
    $pdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
    $requirements = App\Support\ServiceRequirements::forVisit(json_decode(Illuminate\Support\Facades\DB::table('service_catalog')->where('key', 'good_moral')->value('payload'), true), 'appointment');
    return ['office' => 'Office of Student Services', 'date' => $date, 'time' => $time, 'type' => 'Guest', 'name' => 'Concurrent Visitor', 'email' => $email, 'contact' => '09123456789', 'serviceKey' => 'good_moral',
        'attachments' => array_map(fn ($r) => ['name' => 'file.pdf', 'dataUrl' => $pdf, 'requirement' => $r], $requirements)];
}

// ---------------------------------------------------------------- child modes
if (($argv[1] ?? '') === 'setup') {
    boot($root);
    $db = Illuminate\Support\Facades\DB::class;
    $db::table('office_calendar')->where('id', 1)->update(['payload' => json_encode(App\Support\OfficeCalendar::defaults())]);
    $row = $db::table('shared_system_settings')->where('id', 1)->first();
    $payload = json_decode($row->payload, true);
    $payload['intakeCapacity'] = ['walkInCounters' => 2, 'walkInServiceMinutes' => 10, 'appointmentCounterMode' => 'separate', 'appointmentSlotMinutes' => 30, 'appointmentsPerSlot' => 1, 'walkInCutoffMinutes' => 30, 'walkInBufferMinutes' => 15, 'appointmentBookingPaused' => false];
    $db::table('shared_system_settings')->where('id', 1)->update(['payload' => json_encode($payload)]);
    $db::table('intake_capacity_days')->insert([
        ['date' => '2026-10-13', 'walk_in_limit' => 5, 'appointment_limit' => null, 'walk_in_mode' => 'automatic', 'revision' => 1],
        ['date' => '2026-10-15', 'walk_in_limit' => null, 'appointment_limit' => 3, 'walk_in_mode' => 'automatic', 'revision' => 1],
    ]);
    echo "ok\n";
    exit(0);
}

if (($argv[1] ?? '') === 'request') {
    [$scenario, $n, $startAt] = [$argv[2], (int) $argv[3], (float) $argv[4]];
    $kernel = boot($root);
    if ($scenario === 'walkin') {
        $email = 'walker'.$n.'@gmail.com';
        [$uri, $body] = ['/api/visits', ['visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral', 'name' => 'Concurrent Visitor', 'idNumber' => '2026-1'.str_pad((string) $n, 4, '0', STR_PAD_LEFT).'-SM-0', 'contact' => '09123456789', 'email' => $email]];
    } elseif ($scenario === 'same-slot') {
        $email = 'slot'.$n.'@gmail.com';
        [$uri, $body] = ['/api/appointments', appointment_payload($n, '2026-10-14', '09:00', $email)];
    } elseif ($scenario === 'date-limit') {
        $email = 'limit'.$n.'@gmail.com';
        $time = sprintf('%02d:%02d', 8 + intdiv($n, 2), ($n % 2) * 30);
        [$uri, $body] = ['/api/appointments', appointment_payload($n, '2026-10-15', $time, $email)];
    } else { // same visitor, same service and date, different times
        $email = 'same.visitor@gmail.com';
        $time = sprintf('%02d:%02d', 8 + intdiv($n, 2), ($n % 2) * 30);
        [$uri, $body] = ['/api/appointments', appointment_payload($n, '2026-10-16', $time, $email)];
    }
    $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '10.0.'.intdiv($n, 200).'.'.($n % 200 + 1), 'HTTP_X_VISITOR_TOKEN' => App\Support\VisitorAccess::token($email)];
    $request = Illuminate\Http\Request::create($uri, 'POST', [], [], [], $headers, json_encode($body));
    // Wait for the shared start time so every process submits at once.
    while (microtime(true) < $startAt) usleep(500);
    $response = $kernel->handle($request);
    $data = json_decode($response->getContent(), true) ?? [];
    echo json_encode(['status' => $response->getStatusCode(), 'number' => $data['queue']['number'] ?? $data['appointment']['queueNumber'] ?? null, 'message' => $data['message'] ?? null]), "\n";
    exit(0);
}

// ---------------------------------------------------------------- parent
$c = connection($root);
$keep = in_array('--keep', $argv, true);
echo "MySQL {$c['host']}:{$c['port']} as {$c['user']}, scratch database ".SCRATCH."\n";
try {
    $pdo = new PDO("mysql:host={$c['host']};port={$c['port']}", $c['user'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) { fwrite(STDERR, 'Cannot connect: '.$e->getMessage()."\n"); exit(2); }
echo 'Server version '.$pdo->query('select version()')->fetchColumn()."\n";
$pdo->exec('DROP DATABASE IF EXISTS `'.SCRATCH.'`');
$pdo->exec('CREATE DATABASE `'.SCRATCH.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$env = child_env($c);

$run = function (array $command) use ($root, $env): array {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($process), $out, $err];
};
[$code, $out, $err] = $run([PHP_BINARY, 'artisan', 'migrate:fresh', '--force', '--no-interaction']);
if ($code !== 0) { fwrite(STDERR, "Migration failed:\n$out\n$err\n"); exit(1); }
[$code, $out, $err] = $run([PHP_BINARY, __FILE__, 'setup']);
if ($code !== 0) { fwrite(STDERR, "Setup failed:\n$out\n$err\n"); exit(1); }

$scenario = function (string $name, int $count) use ($root, $env): array {
    $startAt = microtime(true) + 4.0; // time for every process to boot before the shared start
    $processes = [];
    for ($n = 1; $n <= $count; $n++) {
        $processes[$n] = proc_open([PHP_BINARY, __FILE__, 'request', $name, (string) $n, sprintf('%.6f', $startAt)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        $processes[$n] = [$processes[$n], $pipes];
    }
    $results = [];
    foreach ($processes as $n => [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        $line = trim((string) strrchr("\n".trim($out), "\n"));
        $results[$n] = json_decode($line, true) ?? ['status' => 0, 'error' => trim($err ?: $out)];
    }
    if (microtime(true) < $startAt) echo "  warning: processes finished before the shared start time\n";
    return $results;
};

$pdoScratch = new PDO("mysql:host={$c['host']};port={$c['port']};dbname=".SCRATCH, $c['user'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$checks = [];
$check = function (string $label, bool $ok, string $detail) use (&$checks) { $checks[] = $ok; echo ($ok ? '  PASS ' : '  FAIL ').$label.' — '.$detail."\n"; };
$summary = function (array $results): array {
    $by = [];
    foreach ($results as $r) $by[$r['status']] = ($by[$r['status']] ?? 0) + 1;
    ksort($by);
    return $by;
};

echo "\n1. 20 simultaneous walk-ins, walk-in limit 5 for the day\n";
$r = $scenario('walkin', 20); $s = $summary($r);
$numbers = array_values(array_filter(array_column($r, 'number'))); sort($numbers);
$rows = (int) $pdoScratch->query("select count(*) from queues where day_key='2026-10-13' and source='Walk-in'")->fetchColumn();
$seq = (int) $pdoScratch->query("select last_seq from queue_counters where day_key='2026-10-13' and prefix='W'")->fetchColumn();
$check('accepted exactly the limit', ($s[201] ?? 0) === 5 && ($s[409] ?? 0) === 15, json_encode($s));
$check('distinct numbers W-001..W-005', $numbers === ['W-001', 'W-002', 'W-003', 'W-004', 'W-005'], implode(',', $numbers));
$check('rows and counter match', $rows === 5 && $seq === 5, "rows=$rows last_seq=$seq");

echo "\n2. 10 simultaneous requests for the same appointment slot (1 per slot)\n";
$r = $scenario('same-slot', 10); $s = $summary($r);
$held = (int) $pdoScratch->query("select count(*) from shared_appointments where date='2026-10-14' and time like '09:00%' and status not in ('Cancelled','Declined')")->fetchColumn();
$check('one booking wins the slot', ($s[201] ?? 0) === 1 && ($s[409] ?? 0) === 9, json_encode($s));
$check('one row holds the slot', $held === 1, "rows=$held");

echo "\n3. 10 simultaneous requests on a date limited to 3 appointments (different times)\n";
$r = $scenario('date-limit', 10); $s = $summary($r);
$held = (int) $pdoScratch->query("select count(*) from shared_appointments where date='2026-10-15'")->fetchColumn();
$numbers = array_values(array_filter(array_column($r, 'number'))); sort($numbers);
$check('accepted exactly the date limit', ($s[201] ?? 0) === 3 && ($s[409] ?? 0) === 7, json_encode($s));
$check('rows match and numbers are distinct', $held === 3 && $numbers === ['A-001', 'A-002', 'A-003'], "rows=$held numbers=".implode(',', $numbers));

echo "\n4. 6 simultaneous requests from one visitor for the same service and date\n";
$r = $scenario('duplicate', 6); $s = $summary($r);
$held = (int) $pdoScratch->query("select count(*) from shared_appointments where date='2026-10-16'")->fetchColumn();
$check('only one request is accepted', ($s[201] ?? 0) === 1 && ($s[409] ?? 0) === 5, json_encode($s));
$check('one row stored', $held === 1, "rows=$held");

$failed = count(array_filter($checks, fn ($ok) => ! $ok));
if (! $keep) $pdo->exec('DROP DATABASE IF EXISTS `'.SCRATCH.'`');
echo "\n".($failed ? "$failed check(s) FAILED" : 'All concurrency checks passed').($keep ? ' (scratch database kept)' : ' (scratch database dropped)')."\n";
exit($failed ? 1 : 0);
