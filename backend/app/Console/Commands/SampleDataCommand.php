<?php
namespace App\Console\Commands;

use App\Support\{ArtaSnapshot, CsmSurvey, DocumentOutput, EmailIndex, OfficeCalendar, QueueData, SampleData, ServicePrivacy, ServiceRequirements, SystemAudit, TransactionCode, VisitId};
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Crypt, DB, Schema};
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Demonstration data for UniServe dashboards and reports.
 *
 *   preview  Build and print the plan. Writes nothing.
 *   insert   Insert the plan in one transaction. Refuses if any sample row already exists.
 *            With --if-absent: a complete, consistent batch is left alone and verified (exit 0);
 *            an incomplete or inconsistent batch is refused with the exact discrepancies (exit 1).
 *   extend   Add the batch extensions (request actions, document pickup where the service
 *            confirms physical output, demonstration CSM responses) to the existing batch in
 *            place. Idempotent per record; never adds or removes rows.
 *   verify   Read-only check that the complete batch exists and is consistent. Fails if it is absent.
 *   purge    Delete only rows that carry both sample markers (row id and payload batch).
 *
 * Sample records never enter official ARTA monitoring, dashboards or reports, CSAT or public ratings, and use
 * reserved example.com addresses so no message can reach a real person. With the arta-demo-v1 extension they
 * carry the service's verified Citizen's Charter snapshot and labelled completion events, and are measured by the
 * same ARTA calculation as genuine records; they appear only in the clearly labelled demonstration view.
 */
class SampleDataCommand extends Command
{
    protected $signature = 'uniserve:sample-data {action=preview : preview|insert|extend|verify|purge} {--confirm= : Required for insert/purge: the batch name} {--seed=20261213 : Deterministic generator seed} {--today= : Override today (Y-m-d), for tests} {--json : Print the plan as JSON} {--if-absent : With insert: skip, verify and succeed when the complete batch already exists}';
    protected $description = 'Preview, insert, verify or purge marked UniServe demonstration records';

    private const VISITORS = ['Student' => 36, 'Alumni' => 8, 'Parent/Guardian of a Student' => 9, 'Senior Citizen' => 7];
    private const WALK_INS = ['Completed' => 46, 'Cancelled' => 8];
    private const APPOINTMENTS = ['Completed' => 26, 'Cancelled' => 6, 'No-show' => 4];
    // Fixed demonstration window: production go-live to December 12, 2026. Never today or later.
    private const WINDOW_FROM = '2026-11-10';
    private const WINDOW_TO = '2026-12-12';
    /** Earliest date the sample visits' copy of the ARTA calendar covers (before WINDOW_FROM, for advance uploads). */
    private const SAMPLE_CALENDAR_FROM = '2026-10-01';

    private Randomizer $rng;
    private array $extensionCounts = [];

    /** Demonstration CSM responses per batch (about two in three completed visits). */
    private const CSM_RESPONSES = 48;

    public function handle(): int
    {
        $action = $this->argument('action');
        if (!in_array($action, ['preview', 'insert', 'extend', 'verify', 'purge'], true)) { $this->error('Action must be preview, insert, extend, verify or purge.'); return self::INVALID; }
        if (in_array($action, ['insert', 'extend', 'purge'], true) && $this->option('confirm') !== SampleData::BATCH) {
            $this->error('Refused: pass --confirm='.SampleData::BATCH.' to '.$action.' sample data.');
            return self::FAILURE;
        }
        return match ($action) {
            'preview' => $this->preview(),
            'insert' => $this->insert(),
            'extend' => $this->extend(),
            'verify' => $this->verify(),
            'purge' => $this->purge(),
        };
    }

    // ---------------------------------------------------------------- plan

    private function today(): CarbonImmutable
    {
        return $this->option('today') ? CarbonImmutable::parse($this->option('today'), 'Asia/Manila')->startOfDay() : CarbonImmutable::now('Asia/Manila')->startOfDay();
    }

    /** Deterministic plan: same seed, catalog, calendar and date give the same records. */
    public function plan(): array
    {
        $this->rng = new Randomizer(new Mt19937((int) $this->option('seed')));
        [$services, $catalogReport, $source] = $this->catalog();

        [$start, $end, $windowNote] = $this->window();
        $calendar = OfficeCalendar::get();
        $days = [];
        for ($d = $start; $d <= $end; $d = $d->addDay()) {
            $intervals = OfficeCalendar::intervals($d->toDateString(), $calendar);
            if ($intervals) $days[] = ['date' => $d->toDateString(), 'intervals' => $intervals];
        }
        if (count($days) < 10) throw new \RuntimeException('Fewer than 10 open office days in the sample window ('.$start->toDateString().' to '.$end->toDateString().').');

        $visitors = $this->visitors();
        // 90 visits from 60 visitors: every visitor once, and 30 students (shuffled) a second time.
        // Students return more often, and most live services admit only students.
        $order = $this->rng->shuffleArray(array_keys($visitors));
        $returning = array_slice(array_values(array_filter($order, fn ($k) => $visitors[$k]['visitorType'] === 'Student')), 0, 30);
        $visitOwners = $this->rng->shuffleArray(array_merge($order, $returning));
        $kinds = [];
        foreach (self::WALK_INS as $status => $n) for ($i = 0; $i < $n; $i++) $kinds[] = ['Walk-in', $status];
        foreach (self::APPOINTMENTS as $status => $n) for ($i = 0; $i < $n; $i++) $kinds[] = ['Appointment', $status];
        $kinds = $this->rng->shuffleArray($kinds);

        $visits = [];
        foreach ($visitOwners as $i => $owner) {
            [$channel, $status] = $kinds[$i];
            $class = $visitors[$owner]['guestClass'] ?: 'Student';
            $eligible = array_values(array_filter($services, fn ($s) => in_array($class, $s['eligible'], true)));
            if (!$eligible) throw new \RuntimeException('No live service lists '.$class.' visitors under "Who may avail"; refusing to assign them an ineligible service.');
            $service = $eligible[$this->weightedIndex(count($eligible))];
            $day = $days[$this->rng->getInt(0, count($days) - 1)];
            $visits[] = $this->visit($i + 1, $visitors[$owner], $service, $channel, $status, $day, $start);
        }
        usort($visits, fn ($a, $b) => strcmp($a['checkedInAt'] ?? $a['createdAt'], $b['checkedInAt'] ?? $b['createdAt']));
        return ['batch' => SampleData::BATCH, 'window' => ['from' => $start->toDateString(), 'to' => $end->toDateString(), 'openDays' => count($days), 'note' => $windowNote], 'source' => $source, 'catalog' => $catalogReport, 'services' => array_map(fn ($s) => $s['key'], $services), 'visitors' => $visitors, 'visits' => $visits];
    }

    /**
     * Reads services only from the service_catalog table of the database this command runs against.
     * There is no fallback list: if the catalog cannot be read or is empty, the command stops.
     */
    private function catalog(): array
    {
        try {
            $rows = DB::table('service_catalog')->orderBy('key')->get(['key', 'label', 'payload']);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Stopped: the live service catalog could not be read ('.class_basename($e).'). No sample data was generated.');
        }
        if ($rows->isEmpty()) throw new \RuntimeException('Stopped: the service catalog is empty. No sample data was generated.');
        $classes = array_keys(self::VISITORS);
        $services = []; $report = [];
        foreach ($rows as $row) {
            $catalog = json_decode((string) $row->payload, true);
            $reason = match (true) {
                !is_array($catalog) => 'Excluded: catalog entry could not be read.',
                // Confidential services need case assignment and restricted handling.
                ServicePrivacy::confidential($row->key) => 'Excluded: confidential service.',
                // Never fabricate complaints, concerns or incident reports.
                (bool) preg_match('/complaint|concern|incident/i', $row->key.' '.$row->label) => 'Excluded: complaint, concern or incident service.',
                ($catalog['active'] ?? true) === false => 'Excluded: service is inactive.',
                default => null,
            };
            $who = is_array($catalog) ? trim((string) ($catalog['arta']['whoMayAvail'] ?? '')) : '';
            $eligible = $reason ? [] : $this->eligibleClasses($who, $classes);
            if (!$reason && !$eligible) $reason = 'Excluded: "Who may avail" names no sample visitor category.';
            $report[] = ['key' => $row->key, 'label' => $row->label, 'included' => $reason === null, 'reason' => $reason ?? 'Included.', 'whoMayAvail' => $who !== '' ? $who : '(not set: open to all visitor categories)', 'eligibleVisitors' => $eligible, 'channels' => $reason ? [] : ['Walk-in', 'Appointment']];
            if (!$reason) $services[] = ['key' => $row->key, 'label' => $row->label, 'eligible' => $eligible];
        }
        if (!$services) throw new \RuntimeException('Stopped: no live service is eligible for sample data. No sample data was generated.');
        $source = ['table' => 'service_catalog', 'connection' => DB::getDefaultConnection(), 'driver' => DB::connection()->getDriverName(), 'catalogRows' => $rows->count(), 'fallback' => 'none'];
        return [$services, $report, $source];
    }

    /** Visitor categories a service's "Who may avail" text admits. Empty text admits every category. */
    private function eligibleClasses(string $who, array $classes): array
    {
        if ($who === '' || preg_match('/\b(all|any|anyone|everyone|public|clients?|visitors?|guests?)\b/i', $who)) return $classes;
        $map = ['Student' => '/student/i', 'Alumni' => '/alumn/i', 'Parent/Guardian of a Student' => '/parent|guardian/i', 'Senior Citizen' => '/senior/i'];
        return array_values(array_filter($classes, fn ($c) => preg_match($map[$c], $who)));
    }

    private function window(): array
    {
        $start = CarbonImmutable::parse(self::WINDOW_FROM, 'Asia/Manila');
        $end = CarbonImmutable::parse(self::WINDOW_TO, 'Asia/Manila');
        $note = 'Fixed window '.self::WINDOW_FROM.' to '.self::WINDOW_TO.' (production go-live to December 12, 2026).';
        // Never today or later: today's queue numbering and the live queue stay untouched.
        $yesterday = $this->today()->subDay();
        if ($end > $yesterday) { $end = $yesterday; $note .= ' Capped at yesterday ('.$end->toDateString().').'; }
        if (Schema::hasTable('academic_years') && ($year = DB::table('academic_years')->where('is_current', true)->first())) {
            if ($start->toDateString() < $year->start_date) { $start = CarbonImmutable::parse($year->start_date, 'Asia/Manila'); $note .= ' Start clamped to academic year '.$year->label.'.'; }
            if ($end->toDateString() > $year->end_date) { $end = CarbonImmutable::parse($year->end_date, 'Asia/Manila'); $note .= ' End clamped to academic year '.$year->label.'.'; }
        }
        if ($end < $start) throw new \RuntimeException('The fixed sample window '.self::WINDOW_FROM.' to '.self::WINDOW_TO.' has no usable dates (it must end before today and lie in the current academic year).');
        return [$start, $end, $note];
    }

    /** Earlier services in the catalog receive more visits, giving an uneven, realistic service distribution. */
    private function weightedIndex(int $n): int
    {
        $total = $n * ($n + 1) / 2; $pick = $this->rng->getInt(1, (int) $total);
        foreach (range(0, $n - 1) as $i) { $pick -= $n - $i; if ($pick <= 0) return $i; }
        return $n - 1;
    }

    private function pick(array $values): mixed { return $values[$this->rng->getInt(0, count($values) - 1)]; }

    private function visitors(): array
    {
        $students = [
            'F' => ['Althea', 'Bea', 'Kyla', 'Rhian', 'Andrea', 'Princess', 'Jasmine', 'Nicole', 'Mikaela', 'Patricia', 'Angelica', 'Czarina', 'Erika', 'Shaira', 'Trisha', 'Danica', 'Hazel Mae', 'Ysabel', 'Maria Cristina', 'Lovely'],
            'M' => ['Ezekiel', 'Joshua', 'John Paul', 'Mark Anthony', 'Carlo', 'Rafael', 'Kian', 'Jerome', 'Nathaniel', 'Paolo', 'Lorenzo', 'Jericho', 'Vince', 'Adrian', 'Gabriel', 'Miguel', 'Christian', 'Jhon Rey'],
        ];
        $alumni = ['F' => ['Kristine', 'Camille', 'Joanna', 'Charmaine', 'Rochelle', 'Michelle', 'Abigail'], 'M' => ['Jeffrey', 'Ryan', 'Kevin', 'Joseph', 'Jayson', 'Ramon', 'Patrick']];
        $parents = ['F' => ['Maricel', 'Rowena', 'Gemma', 'Jocelyn', 'Ma. Theresa', 'Arlene', 'Marilou'], 'M' => ['Edwin', 'Ramil', 'Allan', 'Ronaldo', 'Noel', 'Dennis', 'Joel']];
        $seniors = ['F' => ['Remedios', 'Conchita', 'Erlinda', 'Rosario', 'Leticia', 'Josefina', 'Corazon', 'Milagros', 'Teresita'], 'M' => ['Rogelio', 'Teodoro', 'Ernesto', 'Romeo', 'Danilo', 'Reynaldo', 'Bienvenido', 'Rodolfo', 'Wilfredo']];
        $surnames = ['Dela Cruz', 'Santos', 'Reyes', 'Bautista', 'Ocampo', 'Garcia', 'Mendoza', 'Torres', 'Tolentino', 'Villanueva', 'Aquino', 'Castillo', 'Ramos', 'Gonzales', 'Navarro', 'Salazar', 'Pascual', 'Manalo', 'Dimaculangan', 'Macaraeg', 'Panganiban', 'Soriano', 'Cabrera', 'Fernandez', 'De Guzman', 'Mercado', 'Agustin', 'Velasco', 'Samonte', 'Buenaventura', 'Magbanua', 'Evangelista', 'Bernardo', 'Galang', 'Esguerra', 'Sison', 'Peñaflor', 'Nuñez', 'Lacsamana', 'Dizon', 'Sarmiento', 'Hernandez', 'Mallari', 'Concepcion', 'Lualhati'];
        $guestIds = ["Driver's License", 'Passport', 'UMID', 'PhilID (National ID)', "Voter's ID", 'PhilHealth ID'];
        $visitors = []; $names = []; $emails = []; $n = 0;
        foreach (self::VISITORS as $class => $count) {
            for ($i = 0; $i < $count; $i++) {
                do {
                    $sex = $this->rng->getInt(0, 1) ? 'F' : 'M';
                    $pool = match ($class) { 'Student' => $students, 'Alumni' => $alumni, 'Parent/Guardian of a Student' => $parents, default => $seniors };
                    $first = $this->pick($pool[$sex]); $last = $this->pick($surnames); do { $middle = $this->pick($surnames); } while ($middle === $last);
                    $pattern = $this->rng->getInt(1, 10);
                    $display = match (true) {
                        $pattern <= 5 => $first.' '.mb_substr($middle, 0, 1).'. '.$last,
                        $pattern <= 7 => $first.' '.$last,
                        default => $first.' '.$middle.' '.$last,
                    };
                    if ($sex === 'M' && in_array($class, ['Parent/Guardian of a Student', 'Senior Citizen'], true) && $this->rng->getInt(1, 6) === 1) $display .= ' Jr.';
                } while (isset($names[$display]));
                $names[$display] = true;
                $slug = fn ($v) => preg_replace('/[^a-z]/', '', strtolower(\Illuminate\Support\Str::ascii($v)));
                $local = $slug(explode(' ', $first)[0]).'.'.$slug($last);
                $variants = [$local, $local.$this->rng->getInt(10, 99), $slug(explode(' ', $first)[0]).$slug($last).$this->rng->getInt(1, 9), $local.'.'.$slug(mb_substr($middle, 0, 1))];
                $choice = $variants[$this->rng->getInt(0, 3)];
                while (isset($emails[$choice])) $choice .= $this->rng->getInt(0, 9);
                $emails[$choice] = true;
                $n++;
                $student = $class === 'Student';
                $year = $this->rng->getInt(2021, 2025);
                $visitors['V'.$n] = [
                    'name' => $display,
                    'visitorType' => $student ? 'Student' : 'Guest',
                    'guestClass' => $student ? '' : $class,
                    'email' => $choice.'@'.SampleData::EMAIL_DOMAIN,
                    'previewEmail' => $choice.'@gmail.com',
                    // 0900 is not an allocated Philippine mobile prefix, so no real subscriber is listed.
                    'contact' => '0900'.str_pad((string) $this->rng->getInt(0, 9999999), 7, '0', STR_PAD_LEFT),
                    'idType' => $student ? '' : $this->pick($guestIds),
                    'idNumber' => $student ? sprintf('%d-%05d-MN-0', $year, $this->rng->getInt(1, 99999)) : strtoupper(bin2hex($this->rng->getBytes(5))),
                    'isSenior' => $class === 'Senior Citizen',
                    'isPWD' => $this->rng->getInt(1, 20) === 1,
                ];
            }
        }
        return $visitors;
    }

    private function slotTime(array $day, bool $halfHour): CarbonImmutable
    {
        $range = $this->pick($day['intervals']);
        $from = CarbonImmutable::parse($day['date'].' '.$range[0], 'Asia/Manila');
        $until = CarbonImmutable::parse($day['date'].' '.$range[1], 'Asia/Manila')->subMinutes(45);
        if ($until <= $from) $until = $from->addMinutes(1);
        $minutes = $this->rng->getInt(0, (int) $from->diffInMinutes($until));
        $at = $from->addMinutes($minutes);
        return $halfHour ? $at->setTime((int) $at->format('H'), (int) $at->format('i') < 30 ? 0 : 30) : $at;
    }

    private function visit(int $n, array $visitor, array $service, string $source, string $status, array $day, CarbonImmutable $windowStart): array
    {
        $v = ['n' => $n, 'visitor' => $visitor, 'serviceKey' => $service['key'], 'serviceLabel' => $service['label'], 'source' => $source, 'status' => $status, 'date' => $day['date']];
        if ($source === 'Walk-in') {
            $in = $this->slotTime($day, false);
            $v['createdAt'] = $v['checkedInAt'] = $in->toIso8601String();
            if ($status === 'Completed') {
                $called = $in->addMinutes($this->rng->getInt(4, 35));
                $serving = $called->addMinutes($this->rng->getInt(1, 3));
                $v['calledAt'] = $called->toIso8601String(); $v['servingAt'] = $serving->toIso8601String();
                $v['completedAt'] = $serving->addMinutes($this->rng->getInt(6, 25))->toIso8601String();
            } else {
                $v['cancelledAt'] = $in->addMinutes($this->rng->getInt(5, 40))->toIso8601String();
            }
            return $v;
        }
        $slot = $this->slotTime($day, true);
        $requested = $slot->subDays($this->rng->getInt(2, 9))->setTime($this->rng->getInt(7, 21), $this->rng->getInt(0, 59));
        if ($requested < $windowStart) $requested = $windowStart->setTime(9, $this->rng->getInt(0, 59));
        $v['time'] = $slot->format('H:i'); $v['createdAt'] = $requested->toIso8601String();
        if ($status !== 'Cancelled') $v['scheduledConfirmedAt'] = $requested->addHours($this->rng->getInt(2, 26))->min($slot->subHour())->toIso8601String();
        if ($status === 'Cancelled') $v['cancelledAt'] = $requested->addHours($this->rng->getInt(3, 30))->min($slot->subHour())->toIso8601String();
        if ($status === 'Completed') {
            $in = $slot->addMinutes($this->rng->getInt(-15, 10));
            $called = $in->addMinutes($this->rng->getInt(2, 15)); $serving = $called->addMinutes($this->rng->getInt(1, 3));
            $v['checkedInAt'] = $in->toIso8601String(); $v['calledAt'] = $called->toIso8601String(); $v['servingAt'] = $serving->toIso8601String();
            $v['completedAt'] = $serving->addMinutes($this->rng->getInt(6, 25))->toIso8601String();
        }
        if ($status === 'No-show') $v['noShowAt'] = $slot->addMinutes(60)->toIso8601String();
        return $v;
    }

    // ---------------------------------------------------------------- preview

    private function preview(): int
    {
        try { $plan = $this->plan(); } catch (\RuntimeException $e) { $this->error($e->getMessage()); return self::FAILURE; }
        $summary = $this->summary($plan);
        if ($this->option('json')) { $this->line(json_encode(['summary' => $summary, 'visitors' => array_values($plan['visitors'])], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); return self::SUCCESS; }
        $this->info('UniServe sample data preview (batch '.SampleData::BATCH.'). Nothing has been written.');
        $src = $summary['serviceSource'];
        $this->line(sprintf('Services read at runtime from table %s on connection "%s" (%s): %d catalog rows, no fallback list.', $src['table'], $src['connection'], $src['driver'], $src['catalogRows']));
        $this->line(sprintf('Window: %s to %s, %d open office days. %s', $summary['window']['from'], $summary['window']['to'], $summary['window']['openDays'], $summary['window']['note']));
        foreach ($summary['serviceCatalog'] as $s) {
            $this->line(sprintf('  [%s] %s (%s)', $s['included'] ? 'IN ' : 'OUT', $s['service'], $s['key']));
            $this->line('        Who may avail: '.$s['whoMayAvail'].' | '.$s['reason'].($s['included'] ? ' Eligible: '.implode(', ', $s['eligibleVisitors']).'. Channels: '.implode(', ', $s['channels']).'.' : ''));
            if ($s['included']) $this->line('        '.$s['total'].' visits: '.($s['byChannelAndStatus'] ? implode(', ', array_map(fn ($k, $n) => "$k $n", array_keys($s['byChannelAndStatus']), $s['byChannelAndStatus'])) : 'none drawn'));
        }
        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->line('Example identities (stored email uses @'.SampleData::EMAIL_DOMAIN.'; Gmail form shown for preview only):');
        $examples = collect($plan['visitors'])->groupBy(fn ($v) => $v['guestClass'] ?: 'Student')->flatMap(fn ($group) => $group->take(3));
        foreach ($examples as $v) $this->line(sprintf('  %-34s %-30s %-24s %s', $v['name'], $v['visitorType'].($v['guestClass'] ? ' / '.$v['guestClass'] : ''), $v['previewEmail'], $v['email']));
        return self::SUCCESS;
    }

    private function summary(array $plan): array
    {
        $count = fn (callable $f) => count(array_filter($plan['visits'], $f));
        $by = function (string $field) use ($plan) { $r = []; foreach ($plan['visits'] as $v) { $k = $field === 'source+status' ? $v['source'].' / '.$v['status'] : $v[$field]; $r[$k] = ($r[$k] ?? 0) + 1; } ksort($r); return $r; };
        $visitorClasses = []; foreach ($plan['visitors'] as $v) { $k = $v['guestClass'] ?: 'Student'; $visitorClasses[$k] = ($visitorClasses[$k] ?? 0) + 1; }
        $months = []; foreach ($plan['visits'] as $v) { $m = substr($v['date'], 0, 7); $months[$m] = ($months[$m] ?? 0) + 1; } ksort($months);
        $perService = [];
        foreach ($plan['catalog'] as $s) {
            $row = ['service' => $s['label'], 'key' => $s['key'], 'included' => $s['included'], 'reason' => $s['reason'], 'whoMayAvail' => $s['whoMayAvail'], 'eligibleVisitors' => $s['eligibleVisitors'], 'channels' => $s['channels'], 'total' => 0, 'byChannelAndStatus' => [], 'byVisitorCategory' => []];
            foreach ($plan['visits'] as $v) {
                if ($v['serviceKey'] !== $s['key']) continue;
                $row['total']++;
                $k = $v['source'].' / '.$v['status']; $row['byChannelAndStatus'][$k] = ($row['byChannelAndStatus'][$k] ?? 0) + 1;
                $c = $v['visitor']['guestClass'] ?: 'Student'; $row['byVisitorCategory'][$c] = ($row['byVisitorCategory'][$c] ?? 0) + 1;
            }
            ksort($row['byChannelAndStatus']); ksort($row['byVisitorCategory']);
            $perService[] = $row;
        }
        $completed = $count(fn ($v) => $v['status'] === 'Completed');
        $checkedIn = $count(fn ($v) => $v['source'] === 'Walk-in' || $v['status'] === 'Completed');
        return [
            'serviceSource' => $plan['source'], 'serviceCatalog' => $perService,
            'visitors' => count($plan['visitors']), 'visitorClasses' => $visitorClasses,
            'visits' => count($plan['visits']), 'walkIns' => $count(fn ($v) => $v['source'] === 'Walk-in'), 'appointments' => $count(fn ($v) => $v['source'] === 'Appointment'),
            'statusDistribution' => $by('source+status'), 'services' => $by('serviceLabel'),
            'window' => $plan['window'], 'visitsByMonth' => $months, 'distinctVisitDays' => count(array_unique(array_column($plan['visits'], 'date'))),
            'rowsToInsert' => ['queues' => $checkedIn, 'shared_transactions' => $completed, 'shared_visitor_log' => $completed, 'shared_appointments' => $count(fn ($v) => $v['source'] === 'Appointment'), 'system_audit' => 1],
        ];
    }

    // ---------------------------------------------------------------- insert

    private function sampleRowCount(): int
    {
        $total = 0;
        foreach (SampleData::LIKE_PREFIXES as $table => $prefix) if (Schema::hasTable($table)) $total += DB::table($table)->where('id', 'like', $prefix)->get(['id'])->filter(fn ($r) => SampleData::isId($r->id))->count();
        return $total;
    }

    private function insert(): int
    {
        $ifAbsent = (bool) $this->option('if-absent');
        if ($ifAbsent && ($state = $this->inspectBatch())['present']) {
            // Never insert over an existing batch, complete or not.
            if (!$state['complete']) {
                $this->error('Refused: sample batch '.SampleData::BATCH.' exists but is incomplete or inconsistent. Nothing was inserted. Discrepancies:');
                foreach ($state['problems'] as $p) $this->line('  - '.$p);
                $this->line('Investigate with "verify". To start over, purge with --confirm='.SampleData::BATCH.' and insert again.');
                return self::FAILURE;
            }
            $this->info('Sample batch '.SampleData::BATCH.' is already present and complete. Nothing was inserted.');
            return $this->verify();
        }
        $result = $this->insertBatch();
        // With --if-absent the run always ends with verification of what is now stored.
        return $result === self::SUCCESS && $ifAbsent ? $this->verify() : $result;
    }

    private function insertBatch(): int
    {
        if ($existing = $this->sampleRowCount()) { $this->error("Refused: {$existing} sample rows already exist. Run verify, or purge before inserting again."); return self::FAILURE; }
        try { $plan = $this->plan(); } catch (\RuntimeException $e) { $this->error($e->getMessage()); return self::FAILURE; }
        $hashes = array_map(fn ($v) => EmailIndex::key($v['email']), $plan['visitors']);
        $taken = DB::table('queues')->whereIn('email_hash', $hashes)->exists() || DB::table('shared_appointments')->whereIn('email', $hashes)->exists();
        if ($taken) { $this->error('Refused: a sample email address already belongs to an existing record.'); return self::FAILURE; }
        $settings = json_decode(DB::table('shared_system_settings')->where('id', 1)->value('payload') ?? '{}', true) ?? [];
        $prefixes = ['Student' => $settings['queuePrefixStudent'] ?? 'A', 'Guest' => $settings['queuePrefixGuest'] ?? 'G'];
        $threshold = max(1, (int) ($settings['noShowThresholdMinutes'] ?? 60));

        $counts = DB::transaction(function () use ($plan, $prefixes, $threshold) {
            if ($this->sampleRowCount()) throw new \RuntimeException('Sample rows appeared during insertion.');
            $seqs = $this->existingSequences();
            $codes = TransactionCode::fromDatabase();
            $q = $t = $l = $a = 0; $counts = ['queues' => 0, 'shared_transactions' => 0, 'shared_visitor_log' => 0, 'shared_appointments' => 0];
            foreach ($plan['visits'] as $v) {
                $p = $v['visitor'];
                $base = ['visitorType' => $p['visitorType'], 'serviceKey' => $v['serviceKey'], 'serviceLabel' => $v['serviceLabel'], 'name' => $p['name'], 'idNumber' => $p['idNumber'], 'idType' => $p['idType'], 'guestClass' => $p['guestClass'], 'contact' => $p['contact'], 'email' => $p['email'], 'isSenior' => $p['isSenior'], 'isPWD' => $p['isPWD']];
                $appointment = null;
                if ($v['source'] === 'Appointment') {
                    $appointment = $this->insertAppointment(SampleData::appointmentId(++$a), $v, $base, $threshold);
                    $counts['shared_appointments']++;
                    if ($v['status'] !== 'Completed') continue;
                }
                $queue = $this->buildQueue(SampleData::queueId(++$q), $v, $base, $appointment, $prefixes, $seqs);
                $txnId = SampleData::transactionId(++$t); $logId = SampleData::logId(++$l);
                if ($v['status'] === 'Completed') {
                    $queue['transactionId'] = $txnId;
                    $this->insertCompletion($queue, $txnId, $logId, $codes->next(), $appointment);
                    $counts['shared_transactions']++; $counts['shared_visitor_log']++;
                }
                $at = fn (?string $iso) => $iso ? CarbonImmutable::parse($iso)->utc()->format('Y-m-d H:i:s') : null;
                DB::table('queues')->insert(QueueData::index($queue) + [
                    'id' => $queue['id'], 'queue_number' => $queue['number'] ?? 'SCHED-'.substr($queue['id'], 1, 12), 'prefix' => $queue['prefix'], 'seq' => $queue['seq'],
                    'visitor_type' => $p['visitorType'], 'service_label_text' => $v['serviceLabel'], 'visitor_name' => null, 'id_number' => null, 'contact' => null,
                    'source' => $v['source'], 'status' => $queue['status'], 'assigned_admin_id' => null, 'assigned_admin_name' => $queue['assignedAdminName'],
                    'called_at' => $at($queue['calledAt'] ?? null), 'serving_at' => $at($queue['servingAt'] ?? null), 'completed_at' => $at($queue['completedAt'] ?? null),
                    'portal_payload' => QueueData::write($queue), 'created_at' => $at($queue['createdAt']), 'updated_at' => $at($queue['completedAt'] ?? $queue['cancelledAt'] ?? $queue['createdAt']),
                ]);
                $counts['queues']++;
                if ($appointment) DB::table('shared_appointments')->where('id', $appointment['id'])->update(['queue_id' => $queue['id']]);
            }
            $this->extensionCounts = $this->applyExtensions();
            SystemAudit::record((object) ['id' => null, 'full_name' => SampleData::ACTOR_NAME], 'Data', 'Sample data inserted', SampleData::BATCH, array_map(fn ($table, $n) => ['field' => $table, 'from' => '0', 'to' => (string) $n], array_keys($counts), $counts));
            return $counts;
        });
        $this->info('Inserted sample batch '.SampleData::BATCH.':');
        foreach ($counts as $table => $n) $this->line("  {$table}: {$n}");
        $this->line('  system_audit: 1');
        $this->printExtensionCounts($this->extensionCounts);
        return self::SUCCESS;
    }

    /** Highest queue sequence already used per Manila day and prefix, from rows and counters. */
    private function existingSequences(): array
    {
        $seqs = [];
        foreach (DB::table('queues')->whereNotNull('portal_payload')->get(['prefix', 'seq', 'portal_payload', 'created_at']) as $row) {
            $q = QueueData::read($row->portal_payload);
            $created = $q['createdAt'] ?? ($row->created_at ? CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String() : null);
            if (!$created) continue;
            $key = CarbonImmutable::parse($created)->setTimezone('Asia/Manila')->toDateString().'|'.$row->prefix;
            $seqs[$key] = max($seqs[$key] ?? 0, (int) $row->seq);
        }
        foreach (DB::table('queue_counters')->get() as $c) { $key = $c->day_key.'|'.$c->prefix; $seqs[$key] = max($seqs[$key] ?? 0, (int) $c->last_seq); }
        return $seqs;
    }

    private function requirementChecks(string $serviceKey, string $visitType, string $at): array
    {
        $catalog = json_decode(DB::table('service_catalog')->where('key', $serviceKey)->value('payload') ?? '{}', true) ?? [];
        return array_map(fn ($r) => ['serviceKey' => $serviceKey, 'requirement' => $r, 'checked' => true, 'checkedAt' => $at, 'checkedBy' => SampleData::ACTOR_ID],
            array_values(array_unique(array_filter(array_map('trim', ServiceRequirements::forVisit($catalog, $visitType))))));
    }

    private function samplePdf(string $title): string
    {
        $text = 'SAMPLE DOCUMENT - demonstration only. '.preg_replace('/[^A-Za-z0-9 .,\-\/]/', '', $title);
        $stream = "BT /F1 11 Tf 40 760 Td ({$text}) Tj ET";
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream"];
        $pdf = "%PDF-1.4\n"; $offsets = [];
        foreach ($objects as $i => $object) { $offsets[] = strlen($pdf); $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n"; }
        $xref = strlen($pdf); $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) $pdf .= sprintf("%010d 00000 n \n", $offset);
        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function insertAppointment(string $id, array $v, array $base, int $threshold): array
    {
        $catalog = json_decode(DB::table('service_catalog')->where('key', $v['serviceKey'])->value('payload') ?? '{}', true) ?? [];
        $files = [];
        foreach (array_values(array_unique(array_filter(array_map('trim', ServiceRequirements::forVisit($catalog, 'appointment'))))) as $i => $requirement) {
            $pdf = $this->samplePdf($requirement);
            $review = ['status' => $v['status'] === 'Completed' ? 'Accepted' : 'Pending review', 'requirement' => $requirement, 'serviceKey' => $v['serviceKey']];
            if ($v['status'] === 'Completed') { $review['reviewedBy'] = SampleData::ACTOR_NAME; $review['reviewedAt'] = $v['scheduledConfirmedAt']; }
            $files[] = ['name' => 'requirement-'.($i + 1).'.pdf', 'dataUrl' => 'data:application/pdf;base64,'.base64_encode($pdf), 'size' => strlen($pdf), 'type' => 'application/pdf', 'review' => $review, 'uploadedAt' => $v['createdAt']];
        }
        $scheduled = $v['status'] !== 'Cancelled';
        $visitId = $scheduled ? VisitId::next() : $id;
        $rowStatus = $v['status'];
        $a = $base + ['office' => 'Office of Student Services', 'date' => $v['date'], 'time' => $v['time'], 'submissionKey' => null, 'attachments' => $files,
            'id' => $id, 'code' => $id, 'requestReference' => $id, 'visitId' => $scheduled ? $visitId : null, 'service' => $v['serviceLabel'], 'status' => $rowStatus,
            'requestStatus' => $v['status'] === 'Cancelled' ? 'Cancelled' : 'Pending', 'preferredDate' => $v['date'], 'preferredTime' => $v['time'], 'queueId' => null,
            'createdAt' => $v['createdAt'], 'receivedAt' => $v['createdAt'], 'shared' => true, 'revision' => 0, 'possibleDuplicate' => false,
            'assignmentKey' => 'appointment:'.$id, 'artaSnapshot' => null, 'documentOutputSnapshot' => DocumentOutput::forService($v['serviceKey']),
            'requirementsSnapshot' => ServiceRequirements::snapshot($v['serviceKey'], 'appointment'), 'sampleData' => SampleData::marker()];
        if ($scheduled) {
            $a['scheduledConfirmedAt'] = $v['scheduledConfirmedAt'];
            $a['scheduleHistory'] = [['date' => $v['date'], 'time' => $v['time'], 'status' => 'Requested', 'changedAt' => $v['scheduledConfirmedAt'], 'changedBy' => SampleData::ACTOR_NAME]];
        }
        if ($v['status'] === 'Cancelled') { $a['cancelledAt'] = $v['cancelledAt']; $a['cancelledBy'] = 'Visitor'; $a['requestStatusReason'] = ''; }
        if ($v['status'] === 'No-show') $a['noShowHistory'] = [['markedAt' => $v['noShowAt'], 'date' => $v['date'], 'time' => $v['time'], 'reason' => 'No check-in was recorded within '.$threshold.' minutes of the appointment.']];
        $updated = $v['completedAt'] ?? $v['noShowAt'] ?? $v['cancelledAt'] ?? $v['createdAt'];
        DB::table('shared_appointments')->insert(['id' => $id, 'visit_id' => $visitId, 'email' => EmailIndex::key($base['email']), 'service_key' => $v['serviceKey'], 'submission_key' => null,
            'status' => $rowStatus, 'date' => $v['date'], 'time' => $v['time'], 'queue_id' => null, 'payload' => Crypt::encryptString(json_encode($a)),
            'revision' => $scheduled ? ($v['status'] === 'Completed' ? 3 : 2) : 1,
            'created_at' => CarbonImmutable::parse($v['createdAt'])->utc()->format('Y-m-d H:i:s'), 'updated_at' => CarbonImmutable::parse($updated)->utc()->format('Y-m-d H:i:s')]);
        return $a + ['visitIdIssued' => $visitId];
    }

    private function buildQueue(string $id, array $v, array $base, ?array $appointment, array $prefixes, array &$seqs): array
    {
        $q = $base + ['id' => $id, 'source' => $v['source'], 'status' => $v['status'], 'requestStatus' => $v['status'] === 'Cancelled' ? 'Cancelled' : 'Pending',
            'createdAt' => $v['checkedInAt'], 'checkedInAt' => $v['checkedInAt'], 'receivedAt' => $v['createdAt'], 'assignedAdminId' => null,
            'assignedAdminName' => $v['status'] === 'Completed' ? SampleData::ACTOR_NAME : null, 'calledAt' => $v['calledAt'] ?? null, 'servingAt' => $v['servingAt'] ?? null,
            'completedAt' => $v['completedAt'] ?? null, 'recallCount' => 0, 'shared' => true, 'possibleDuplicate' => false, 'artaSnapshot' => null,
            'documentOutputSnapshot' => DocumentOutput::forService($v['serviceKey']), 'serviceHistory' => [], 'sampleData' => SampleData::marker()];
        if ($appointment) {
            $q += ['visitId' => $appointment['visitIdIssued'], 'number' => null, 'prefix' => 'S', 'seq' => 0, 'appointmentId' => $appointment['id'], 'office' => 'Office of Student Services',
                'scheduledAt' => CarbonImmutable::parse($v['date'].' '.$v['time'], 'Asia/Manila')->toIso8601String(), 'assignmentKey' => 'appointment:'.$appointment['id'],
                'requirementsSnapshot' => $appointment['requirementsSnapshot'], 'artaTransferHistory' => [], 'transferRevision' => 0, 'requestStatusReason' => ''];
        } else {
            $prefix = $prefixes[$base['visitorType']];
            $key = $v['date'].'|'.$prefix; $seqs[$key] = ($seqs[$key] ?? 0) + 1;
            $q += ['visitId' => VisitId::next(), 'number' => $prefix.'-'.str_pad((string) $seqs[$key], 3, '0', STR_PAD_LEFT), 'prefix' => $prefix, 'seq' => $seqs[$key],
                'assignmentKey' => 'queue:'.$id, 'requirementsSnapshot' => ServiceRequirements::snapshot($v['serviceKey'], 'walkin')];
            if ($v['status'] === 'Cancelled') { $q['cancelledBy'] = 'Visitor'; $q['cancelledAt'] = $v['cancelledAt']; $q['requestStatusReason'] = ''; }
        }
        if ($v['status'] === 'Completed') $q['requirementChecks'] = $this->requirementChecks($v['serviceKey'], $appointment ? 'appointment' : 'walkin', $v['servingAt']);
        return $q;
    }

    /** Mirrors ServiceOutcome::save for a completed visit, attributed to the labelled sample actor. */
    private function insertCompletion(array $q, string $txnId, string $logId, string $code, ?array $appointment): void
    {
        $at = fn (string $iso) => CarbonImmutable::parse($iso)->utc()->format('Y-m-d H:i:s');
        $log = ['id' => $logId, 'visitId' => $q['visitId'], 'name' => $q['name'], 'type' => $q['visitorType'], 'guestClass' => $q['guestClass'], 'idNumber' => $q['idNumber'], 'idType' => $q['idType'],
            'contact' => $q['contact'], 'email' => $q['email'], 'source' => $q['source'], 'purpose' => $q['serviceLabel'], 'timeIn' => $q['checkedInAt'], 'timeOut' => $q['completedAt'],
            'serviceHistory' => [], 'outcome' => 'Completed', 'shared' => true, 'sampleData' => SampleData::marker()];
        DB::table('shared_visitor_log')->insert(['id' => $logId, 'queue_id' => $q['id'], 'payload' => Crypt::encryptString(json_encode($log)), 'created_at' => $at($q['checkedInAt']), 'updated_at' => $at($q['completedAt'])]);
        $minutes = fn ($a, $b) => (CarbonImmutable::parse($b)->getTimestamp() - CarbonImmutable::parse($a)->getTimestamp()) / 60;
        $txn = ['id' => $txnId, 'code' => $code, 'name' => $q['name'], 'type' => $q['visitorType'], 'guestClass' => $q['guestClass'], 'service' => $q['serviceKey'], 'email' => $q['email'],
            'idNumber' => $q['idNumber'], 'idType' => $q['idType'], 'status' => 'Completed', 'queueId' => $q['id'], 'visitId' => $q['visitId'], 'appointmentId' => $q['appointmentId'] ?? null,
            'queueNumber' => $q['number'], 'entryMethod' => $q['source'], 'servedBy' => SampleData::ACTOR_NAME, 'createdAt' => $q['createdAt'], 'completedAt' => $q['completedAt'], 'shared' => true,
            'assignmentKey' => $q['assignmentKey'], 'artaSnapshot' => null, 'documentOutputSnapshot' => $q['documentOutputSnapshot'], 'receivedAt' => $q['receivedAt'],
            'requirementsVerification' => QueueData::requirements($q), 'requirementChecks' => $q['requirementChecks'], 'requirementsSnapshot' => $q['requirementsSnapshot'] ?? null,
            'serviceHistory' => [], 'artaTransferHistory' => [], 'transferRevision' => 0, 'caseStatus' => null, 'requestStatus' => $q['requestStatus'],
            'waitingTimeMin' => $minutes($q['checkedInAt'], $q['servingAt']), 'serviceTimeMin' => $minutes($q['servingAt'], $q['completedAt']), 'totalTimeMin' => $minutes($q['checkedInAt'], $q['completedAt']),
            'sampleData' => SampleData::marker()];
        if ($appointment) $txn['attachments'] = array_map(fn ($f) => array_diff_key($f, ['dataUrl' => true]), $appointment['attachments']);
        DB::table('shared_transactions')->insert(['id' => $txnId, 'queue_id' => $q['id'], 'payload' => Crypt::encryptString(json_encode($txn)), 'created_at' => $at($q['completedAt']), 'updated_at' => $at($q['completedAt'])]);
    }

    // ---------------------------------------------------------------- extensions

    /**
     * Extend the existing batch in place: never adds or removes rows, touches only rows that carry
     * both sample markers, and records each applied extension on the record so a rerun changes nothing.
     *
     *  request-actions-v1  Completed sample visits record their request action at their own
     *                      completedAt. Where the service snapshot confirms physical document
     *                      output, a document pickup (Ready, then Claimed) is recorded instead.
     *  csm-demo-v1         48 completed sample visits receive a fictional ARTA CSM v2 response,
     *                      marked as sample feedback and excluded from every official figure.
     *  arta-demo-v1        Completed sample visits receive the service's current verified Citizen's
     *                      Charter snapshot and labelled completion events (official issuance at the
     *                      Ready time for a physical document; a written approval at completion for a
     *                      service with no document), then their original ARTA deadline is established
     *                      by the same calculation genuine records use. A service whose Charter data is
     *                      not verified gets no snapshot and is reported, never given an invented value.
     */
    private function applyExtensions(): array
    {
        $rows = $this->sampleRows();
        $txnByQueue = []; foreach ($rows['shared_transactions'] as $id => $r) $txnByQueue[$r['row']->queue_id] = $id;
        $apptByQueue = []; foreach ($rows['shared_appointments'] as $id => $r) if ($r['row']->queue_id) $apptByQueue[$r['row']->queue_id] = $id;
        $completed = array_filter($rows['queues'], fn ($r) => $r['row']->status === 'Completed' && isset($txnByQueue[$r['row']->id]));
        // Deterministic choice of respondents, independent of insertion order.
        $ids = array_keys($completed);
        usort($ids, fn ($a, $b) => strcmp(hash('sha256', 'csm|'.$a), hash('sha256', 'csm|'.$b)));
        $respondents = array_flip(array_slice($ids, 0, self::CSM_RESPONSES));
        $calendar = OfficeCalendar::get(); $snapshots = [];
        $counts = ['requestActions' => 0, 'pickups' => 0, 'csmResponses' => 0, 'artaSnapshots' => 0, 'artaNoSnapshot' => [], 'artaDeadlines' => 0, 'artaFitted' => 0, 'artaNoDeadline' => [], 'skippedChanged' => [], 'rowsUpdated' => ['queues' => 0, 'shared_transactions' => 0, 'shared_appointments' => 0]];
        foreach ($completed as $queueId => $r) {
            $q = $r['payload']; $done = SampleData::extensions($q);
            $txnId = $txnByQueue[$queueId]; $t = $rows['shared_transactions'][$txnId]['payload'];
            $apptId = $apptByQueue[$queueId] ?? null; $a = $apptId ? $rows['shared_appointments'][$apptId]['payload'] : null;
            $changed = ['queue' => false, 'transaction' => false, 'appointment' => false];
            // Never overwrite a record whose request was already acted on (by OSS staff or anyone else):
            // it is skipped, left unmarked, and keeps being reported by verify.
            if (!in_array('request-actions-v1', $done, true) && !($this->requestUntouched($q) && $this->requestUntouched($t) && ($a === null || $this->requestUntouched($a)))) {
                $counts['skippedChanged'][] = $q['visitId'] ?? $queueId;
            } elseif (!in_array('request-actions-v1', $done, true)) {
                $fields = $this->requestActionFields($q, $calendar);
                $q = $this->withExtension(array_merge($q, $fields['queue']), 'request-actions-v1');
                $t = $this->withExtension(array_merge($t, $fields['record']), 'request-actions-v1');
                if ($a !== null) { $a = $this->withExtension(array_merge($a, $fields['appointment']), 'request-actions-v1'); $changed['appointment'] = true; }
                $changed['queue'] = $changed['transaction'] = true;
                $counts['requestActions']++; if ($fields['pickup']) $counts['pickups']++;
            }
            if (!in_array('csm-demo-v1', $done, true)) {
                if (isset($respondents[$queueId]) && !isset($q['feedback'])) { $q['feedback'] = $this->demoFeedback($q); $counts['csmResponses']++; }
                $q = $this->withExtension($q, 'csm-demo-v1'); $changed['queue'] = true;
            }
            if (!in_array('arta-demo-v1', $done, true)) {
                $serviceKey = (string) ($q['serviceKey'] ?? '');
                $snapshot = $snapshots[$serviceKey] ??= ($this->sampleSnapshot($serviceKey) ?? false);
                if (!$snapshot) $counts['artaNoSnapshot'][$serviceKey] = $q['serviceLabel'] ?? $serviceKey;
                else {
                    if (empty($q['artaSnapshot'])) $q['artaSnapshot'] = $snapshot;
                    if (empty($t['artaSnapshot'])) $t['artaSnapshot'] = $snapshot;
                    if ($a !== null && empty($a['artaSnapshot'])) $a['artaSnapshot'] = $snapshot;
                    // Receipt and completion events only on a request nobody but the sample generator has acted on.
                    if ($this->sampleOnlyHistory($t)) {
                        $end = $this->artaEndFields($q, $t, $a, $calendar);
                        $q = array_merge($q, $end['queue']); $t = array_merge($t, $end['record']);
                        if ($a !== null) $a = array_merge($a, $end['appointment']);
                    }
                    $q = $this->withExtension($q, 'arta-demo-v1'); $t = $this->withExtension($t, 'arta-demo-v1');
                    if ($a !== null) { $a = $this->withExtension($a, 'arta-demo-v1'); $changed['appointment'] = true; }
                    $changed['queue'] = $changed['transaction'] = true; $counts['artaSnapshots']++;
                }
            }
            // A fee-required service starts its clock only once the counter records the payment. Also repairs visits
            // that received arta-demo-v1 before this was added; a visit that already has the payment receipt is left as it is.
            if (in_array('arta-demo-v1', SampleData::extensions($q), true) && $this->sampleOnlyHistory($t) && ($pay = $this->paymentCheckFields($q, $t, $a))) {
                $q = array_merge($q, $pay['queue']); $t = array_merge($t, $pay['record']);
                $changed['queue'] = $changed['transaction'] = true;
            }
            if ($changed['queue']) { DB::table('queues')->where('id', $queueId)->update(['portal_payload' => QueueData::write($q)]); $counts['rowsUpdated']['queues']++; }
            if ($changed['transaction']) { DB::table('shared_transactions')->where('id', $txnId)->update(['payload' => Crypt::encryptString(json_encode($t))]); $counts['rowsUpdated']['shared_transactions']++; }
            if ($changed['appointment']) { DB::table('shared_appointments')->where('id', $apptId)->update(['payload' => Crypt::encryptString(json_encode($a)), 'revision' => $rows['shared_appointments'][$apptId]['row']->revision + 1]); $counts['rowsUpdated']['shared_appointments']++; }
        }
        // Visits that never completed (cancelled walk-ins and appointments, no-shows) carry the snapshot like any
        // registered visit, and a cancellation records its time, so it reads as cancelled rather than unresolved.
        $openAppointments = array_filter($rows['shared_appointments'], fn ($r) => !$r['row']->queue_id);
        foreach (['queues' => array_diff_key($rows['queues'], $completed), 'shared_appointments' => $openAppointments] as $table => $list) foreach ($list as $id => $r) {
            $p = $r['payload'];
            if (in_array('arta-demo-v1', SampleData::extensions($p), true)) continue;
            $serviceKey = (string) ($p['serviceKey'] ?? $r['row']->service_key ?? '');
            $snapshot = $snapshots[$serviceKey] ??= ($this->sampleSnapshot($serviceKey) ?? false);
            if (!$snapshot) { $counts['artaNoSnapshot'][$serviceKey] = $p['serviceLabel'] ?? $p['service'] ?? $serviceKey; continue; }
            if (empty($p['artaSnapshot'])) $p['artaSnapshot'] = $snapshot;
            if (($p['requestStatus'] ?? null) === 'Cancelled' && empty($p['requestStatusHistory']) && !empty($p['cancelledAt']))
                $p['requestStatusHistory'] = [$this->sampleHistory('Pending', 'Cancelled', $p['cancelledAt'], 'demonstration cancellation by the visitor.')];
            $p = $this->withExtension($p, 'arta-demo-v1');
            if ($table === 'queues') DB::table('queues')->where('id', $id)->update(['portal_payload' => QueueData::write($p)]);
            else DB::table('shared_appointments')->where('id', $id)->update(['payload' => Crypt::encryptString(json_encode($p)), 'revision' => $r['row']->revision + 1]);
            $counts['rowsUpdated'][$table]++;
        }
        // Same calculation as genuine records; idempotent, so a rerun establishes nothing twice.
        $controller = app(\App\Http\Controllers\PersonnelAssignmentController::class);
        foreach ($completed as $queueId => $r) {
            $q = QueueData::read(DB::table('queues')->where('id', $queueId)->value('portal_payload'));
            if (!in_array('arta-demo-v1', SampleData::extensions($q), true)) continue;
            $key = (string) ($q['assignmentKey'] ?? 'queue:'.$queueId);
            $had = (bool) DB::table('personnel_assignments')->where('id', $key)->whereNotNull('receipt_evidence_payload')->exists();
            if (!$had) $this->refreshSampleCalendar($queueId, $q, $txnByQueue[$queueId], $apptByQueue[$queueId] ?? null, $counts);
            if ($controller->establishDemonstrationDeadline($key) !== null && !$had) { $counts['artaDeadlines']++; $counts['rowsUpdated']['personnel_assignments'] = ($counts['rowsUpdated']['personnel_assignments'] ?? 0) + 1; }
        }
        // arta-timing-v2: with an established deadline, a standard shorter than one office day is met the way the
        // office meets it: the document is issued (or the approval written) within that standard after receipt.
        // About one in eight is issued shortly after the deadline, so the late status also shows. Longer standards
        // keep their recorded timing. A visit whose deadline cannot be established yet is retried on the next run.
        foreach ($completed as $queueId => $r) {
            $q = QueueData::read(DB::table('queues')->where('id', $queueId)->value('portal_payload'));
            $done = SampleData::extensions($q);
            if (!in_array('arta-demo-v1', $done, true) || in_array('arta-timing-v2', $done, true)) continue;
            $key = (string) ($q['assignmentKey'] ?? 'queue:'.$queueId);
            $stored = DB::table('personnel_assignments')->where('id', $key)->value('receipt_evidence_payload');
            $result = $stored ? (json_decode(Crypt::decryptString($stored), true)['originalDeadline']['result'] ?? null) : null;
            if (!is_array($result) || empty($result['deadline']) || empty($result['processingStart'])) { $counts['artaNoDeadline'][(string) ($q['serviceKey'] ?? '')] = $q['serviceLabel'] ?? $q['serviceKey'] ?? ''; continue; }
            $txnId = $txnByQueue[$queueId]; $t = json_decode(Crypt::decryptString(DB::table('shared_transactions')->where('id', $txnId)->value('payload')), true);
            $apptId = $apptByQueue[$queueId] ?? null; $aRow = $apptId ? DB::table('shared_appointments')->where('id', $apptId)->first() : null;
            $a = $aRow ? json_decode(Crypt::decryptString($aRow->payload), true) : null;
            if ($this->sampleOnlyHistory($t) && ($fit = $this->fittedIssuance($q, $t, $result))) {
                $q = array_merge($q, $fit); $t = array_merge($t, $fit);
                if ($a !== null && isset($fit['requestStatusHistory']) && !empty($a['requestStatusHistory'])) $a['requestStatusHistory'] = $fit['requestStatusHistory'];
                $counts['artaFitted']++;
            }
            DB::table('queues')->where('id', $queueId)->update(['portal_payload' => QueueData::write($this->withExtension($q, 'arta-timing-v2'))]); $counts['rowsUpdated']['queues']++;
            DB::table('shared_transactions')->where('id', $txnId)->update(['payload' => Crypt::encryptString(json_encode($this->withExtension($t, 'arta-timing-v2')))]); $counts['rowsUpdated']['shared_transactions']++;
            if ($a !== null) { DB::table('shared_appointments')->where('id', $apptId)->update(['payload' => Crypt::encryptString(json_encode($this->withExtension($a, 'arta-timing-v2'))), 'revision' => $aRow->revision + 1]); $counts['rowsUpdated']['shared_appointments']++; }
        }
        return $counts;
    }

    /**
     * The counter's "Payment received" check for a completed sample visit whose Charter snapshot requires a fee,
     * recorded when the last requirement was received (the visitor pays when the requirements are handed in).
     * Null when no fee applies, the payment is already recorded, or no receipt time can be derived.
     */
    private function paymentCheckFields(array $q, array $t, ?array $a): ?array
    {
        $snapshot = $t['artaSnapshot'] ?? null;
        if (!is_array($snapshot) || ($snapshot['paymentRequirement'] ?? null) !== 'required') return null;
        $paid = fn (array $checks) => (bool) array_filter($checks, fn ($c) => is_array($c) && ($c['requirement'] ?? null) === QueueData::PAYMENT_REQUIREMENT && !empty($c['checked']) && !empty($c['paymentReceivedAt']));
        if ($paid($q['requirementChecks'] ?? []) || $paid($t['requirementChecks'] ?? [])) return null;
        $serviceKey = (string) ($q['serviceKey'] ?? ''); $checks = $q['requirementChecks'] ?? $t['requirementChecks'] ?? [];
        // Payment-proof documents are proven by the payment itself, exactly as the ARTA calculation treats them.
        $requirements = $t['requirementsSnapshot'] ?? null;
        if (is_array($requirements) && is_array($requirements['requirements'] ?? null))
            $requirements['requirements'] = array_values(array_filter($requirements['requirements'], fn ($label) => !ServiceRequirements::isVisitorPaymentProofRequirement($label)));
        $files = array_map(fn ($f) => ['uploadedAt' => $f['uploadedAt'] ?? null, 'review' => $f['review'] ?? []], $a['attachments'] ?? []);
        $at = !empty($requirements['requirements']) ? ServiceRequirements::completeReceipt($requirements, $serviceKey, $checks, $files) : null;
        if (!$at) {
            $times = array_filter(array_map(fn ($c) => is_array($c) ? ($c['physicalReceivedAt'] ?? $c['checkedAt'] ?? null) : null, $checks));
            $at = $times ? max(array_map(fn ($time) => CarbonImmutable::parse($time)->toIso8601String(), $times)) : ($q['servingAt'] ?? null);
        }
        if (!$at) return null;
        $entry = ['serviceKey' => $serviceKey, 'requirement' => QueueData::PAYMENT_REQUIREMENT, 'checked' => true, 'checkedAt' => $at, 'checkedBy' => SampleData::ACTOR_ID,
            'paymentReceivedAt' => $at, 'paymentReceivedBy' => SampleData::ACTOR_ID];
        $with = fn (array $list) => array_values(array_merge(array_filter($list, fn ($c) => !is_array($c) || ($c['requirement'] ?? null) !== QueueData::PAYMENT_REQUIREMENT), [$entry]));
        return ['queue' => isset($q['requirementChecks']) ? ['requirementChecks' => $with($q['requirementChecks'])] : [],
            'record' => isset($t['requirementChecks']) ? ['requirementChecks' => $with($t['requirementChecks'])] : []];
    }

    /**
     * Issuance fitted to a prescribed period that ends on the day processing starts (a standard measured in minutes
     * or hours). Only times the sample generator itself recorded are moved; null leaves the visit as it is.
     */
    private function fittedIssuance(array $q, array $t, array $result): ?array
    {
        $start = CarbonImmutable::parse($result['processingStart'])->setTimezone('Asia/Manila');
        $deadline = CarbonImmutable::parse($result['deadline'])->setTimezone('Asia/Manila');
        if ($deadline <= $start || $start->toDateString() !== $deadline->toDateString()) return null;
        $id = (string) ($q['id'] ?? ''); $span = $deadline->getTimestamp() - $start->getTimestamp();
        $rng = new Randomizer(new Mt19937(crc32('arta-fit|'.$id)));
        $at = crc32('arta-fit-late|'.$id) % 8 === 0
            ? $deadline->addSeconds($rng->getInt(120, max(180, intdiv($span, 2))))
            : $start->addSeconds($rng->getInt(intdiv($span * 35, 100), max(intdiv($span * 35, 100), intdiv($span * 90, 100))));
        $iso = $at->toIso8601String(); $history = $t['requestStatusHistory'] ?? [];
        $issuedBySample = !empty($t['documentIssuedAt']) && ($t['documentIssuedBy'] ?? null) === SampleData::ACTOR_ID;
        if ($issuedBySample && !empty($t['pickupStatus'])) {
            // Prepared from receipt, issued (marked ready) at $at, collected later as recorded.
            foreach ($history as $entry) if (($entry['to'] ?? null) === 'Released' && CarbonImmutable::parse($entry['at']) < $at) return null;
            if (!empty($t['documentReleasedAt']) && CarbonImmutable::parse($t['documentReleasedAt']) < $at) return null;
            $history = array_map(fn ($e) => match ($e['to'] ?? null) { 'In Progress' => ['at' => $start->toIso8601String()] + $e, 'For Release' => ['at' => $iso] + $e, default => $e }, $history);
            return ['documentIssuedAt' => $iso, 'documentReadyAt' => $iso, 'requestStatusHistory' => $history];
        }
        if ($issuedBySample) return ['documentIssuedAt' => $iso];
        if (DocumentOutput::of($t) === 'none' && collect($history)->contains(fn ($e) => ($e['to'] ?? null) === 'Approved')) {
            $history = array_map(function ($e) use ($iso, $at) {
                if (($e['to'] ?? null) === 'Approved') return ['at' => $iso] + $e;
                if (($e['to'] ?? null) === 'Completed' && CarbonImmutable::parse($e['at']) < $at) return ['at' => $iso] + $e;
                return $e;
            }, $history);
            return ['requestStatusHistory' => $history];
        }
        return null;
    }

    /**
     * A sample visit with no established deadline whose Charter snapshot carries an ARTA calendar that did not yet
     * apply on the visit date takes the current calendar versions, so a corrected calendar reaches it. Only sample
     * records no one else has acted on; genuine transactions always keep the snapshot captured at registration.
     */
    private function refreshSampleCalendar(string $queueId, array $q, string $txnId, ?string $apptId, array &$counts): void
    {
        $t = json_decode(Crypt::decryptString(DB::table('shared_transactions')->where('id', $txnId)->value('payload')), true);
        if (!$this->sampleOnlyHistory($t) || !is_array($q['artaSnapshot'] ?? null)) return;
        $fresh = $this->sampleSnapshot((string) ($q['serviceKey'] ?? ''));
        if (!$fresh || ($fresh['calendarVersions'] ?? null) === ($q['artaSnapshot']['calendarVersions'] ?? null)) return;
        $calendars = fn (array $p) => array_merge($p, ['artaSnapshot' => array_merge($p['artaSnapshot'] ?? $fresh, ['calendarVersions' => $fresh['calendarVersions']])]);
        DB::table('queues')->where('id', $queueId)->update(['portal_payload' => QueueData::write($calendars($q))]); $counts['rowsUpdated']['queues']++;
        DB::table('shared_transactions')->where('id', $txnId)->update(['payload' => Crypt::encryptString(json_encode($calendars($t)))]); $counts['rowsUpdated']['shared_transactions']++;
        if ($apptId && ($row = DB::table('shared_appointments')->where('id', $apptId)->first())) {
            $a = json_decode(Crypt::decryptString($row->payload), true);
            if (is_array($a['artaSnapshot'] ?? null)) { DB::table('shared_appointments')->where('id', $apptId)->update(['payload' => Crypt::encryptString(json_encode($calendars($a))), 'revision' => $row->revision + 1]); $counts['rowsUpdated']['shared_appointments']++; }
        }
    }

    /**
     * The service's current Charter snapshot for a sample visit. Its copy of the ARTA working calendar starts no later
     * than SAMPLE_CALENDAR_FROM, with the same weekly hours, breaks and holidays, because the sample visits predate the
     * date the office calendar was entered. Only the copy on sample records changes; the office calendar itself and
     * every genuine transaction keep their own dates.
     */
    private function sampleSnapshot(string $serviceKey): ?array
    {
        $snapshot = ArtaSnapshot::forService($serviceKey);
        if (!$snapshot) return null;
        $raw = json_decode(DB::table('office_calendar')->where('id', 1)->value('payload') ?? '{}', true)['artaCalendars'] ?? [];
        if (!is_array($raw) || !$raw || array_filter($raw, fn ($v) => !is_array($v))) return $snapshot;
        usort($raw, fn ($a, $b) => strcmp($a['effectiveDate'] ?? '', $b['effectiveDate'] ?? ''));
        if (($raw[0]['effectiveDate'] ?? '') <= self::SAMPLE_CALENDAR_FROM) return $snapshot;
        $raw[0]['effectiveDate'] = self::SAMPLE_CALENDAR_FROM;
        $snapshot['calendarVersions'] = \App\Support\PhilippineHolidayCalendar::applyToArtaVersions($raw);
        return $snapshot;
    }

    /** Every recorded request action on this record came from the sample generator (no staff action). */
    private function sampleOnlyHistory(array $p): bool
    {
        foreach ($p['requestStatusHistory'] ?? [] as $entry) if (!is_array($entry) || ($entry['sampleData'] ?? null) !== SampleData::BATCH) return false;
        return !empty($p['requestStatusHistory']);
    }

    /**
     * Labelled ARTA receipt and completion events for one completed sample request, following the office practice
     * the calculation measures:
     *  - Receipt: each counter tick records when the document was physically received (at the tick).
     *  - Walk-in: a physical document is officially issued when it is marked Ready; a service with no document
     *    records its written approval when the visit is completed.
     *  - Appointment with accepted uploads: the clock starts at the upload, so OSS issues the document (or records
     *    the approval) on the next open office day, before the appointment, and the visitor collects it at the visit.
     *    About one in five keeps the after-visit timing instead, so the demonstration also shows late completions.
     * Other document outputs are left as they are, so the calculation treats them exactly as a genuine record.
     */
    private function artaEndFields(array $q, array $t, ?array $a, array $calendar): array
    {
        $fields = ['queue' => [], 'record' => [], 'appointment' => []];
        $receivedChecks = fn (array $checks) => array_map(fn ($c) => is_array($c) && !empty($c['checked']) && empty($c['physicalReceivedAt']) && !empty($c['checkedAt']) ? $c + ['physicalReceivedAt' => $c['checkedAt']] : $c, $checks);
        if (!empty($q['requirementChecks'])) $fields['queue']['requirementChecks'] = $receivedChecks($q['requirementChecks']);
        if (!empty($t['requirementChecks'])) $fields['record']['requirementChecks'] = $receivedChecks($t['requirementChecks']);
        $physical = !empty($t['pickupStatus']) && empty($t['documentIssuedAt']) && !empty($t['documentReadyAt']);
        // A physical document whose pickup would fall after the sample period was handed over when the visit completed.
        $handedOver = empty($t['pickupStatus']) && empty($t['documentIssuedAt']) && in_array(DocumentOutput::of($t), ['physical', 'both'], true) && ($t['requestStatus'] ?? null) === 'Completed';
        $noDocument = empty($t['pickupStatus']) && DocumentOutput::of($t) === 'none' && ($t['requestStatus'] ?? null) === 'Completed';
        if (!$physical && !$handedOver && !$noDocument) return $fields;
        foreach ($t['requestStatusHistory'] ?? [] as $entry) if (($entry['to'] ?? null) === 'Approved') return $fields;
        $completedAt = $t['serviceFulfilledAt'] ?? $t['completedAt'];
        // Appointment: issue before the visit, on the next open office day after the accepted upload.
        $advance = null;
        if ($a !== null && crc32('arta-late|'.$q['id']) % 5 !== 0) {
            $receipt = ServiceRequirements::completeReceipt($t['requirementsSnapshot'] ?? null, (string) $t['service'], $fields['record']['requirementChecks'] ?? [], array_map(fn ($f) => ['uploadedAt' => $f['uploadedAt'] ?? null, 'review' => $f['review'] ?? []], $a['attachments'] ?? []));
            $candidate = $receipt ? $this->nextOpenTime(CarbonImmutable::parse($receipt)->setTimezone('Asia/Manila'), $calendar, 'arta|'.$q['id']) : null;
            if ($candidate && $candidate < CarbonImmutable::parse($q['checkedInAt'])) $advance = $candidate->toIso8601String();
        }
        if ($physical) {
            $issuedAt = $advance ?? $t['documentReadyAt'];
            $issued = ['documentIssuedAt' => $issuedAt, 'documentIssuanceSource' => 'recorded_at_issuance', 'documentIssuedBy' => SampleData::ACTOR_ID,
                'documentIssuanceNote' => 'Demonstration only. No document was signed or issued.'];
            if ($advance) {
                // Prepared and issued before the appointment, collected at the visit.
                $collected = ['documentReadyAt' => $issuedAt, 'documentReleasedAt' => $q['completedAt'], 'pickupUpdatedAt' => $q['completedAt'], 'serviceFulfilledAt' => $q['completedAt'],
                    'requestStatusHistory' => [
                        $this->sampleHistory('Pending', 'In Progress', $issuedAt, 'demonstration document preparation.'),
                        $this->sampleHistory('In Progress', 'For Release', $issuedAt, 'demonstration document issued before the appointment.'),
                        $this->sampleHistory('For Release', 'Released', $q['completedAt'], 'demonstration pickup at the appointment. No document was prepared or released.'),
                    ]];
                return ['queue' => $fields['queue'] + $issued + $collected, 'record' => $fields['record'] + $issued + $collected,
                    'appointment' => ['serviceFulfilledAt' => $q['completedAt'], 'requestStatusHistory' => $collected['requestStatusHistory']]];
            }
            return ['queue' => $fields['queue'] + $issued, 'record' => $fields['record'] + $issued, 'appointment' => []];
        }
        if ($handedOver) {
            $issued = ['documentIssuedAt' => $advance ?? $completedAt, 'documentIssuanceSource' => 'recorded_at_issuance', 'documentIssuedBy' => SampleData::ACTOR_ID,
                'documentIssuanceNote' => 'Demonstration only. No document was signed or issued.'];
            return ['queue' => $fields['queue'] + $issued, 'record' => $fields['record'] + $issued, 'appointment' => []];
        }
        $approvedAt = $advance ?? $completedAt;
        $request = ['requestStatusRevision' => 2, 'requestStatusHistory' => [
            $this->sampleHistory('Pending', 'Approved', $approvedAt, 'demonstration written approval.'),
            $this->sampleHistory('Approved', 'Completed', $completedAt, 'demonstration request completion.'),
        ]];
        return ['queue' => $fields['queue'] + $request, 'record' => $fields['record'] + $request, 'appointment' => $request];
    }

    /** A deterministic time within office hours on the first open office day after $from's date. */
    private function nextOpenTime(CarbonImmutable $from, array $calendar, string $seed): ?CarbonImmutable
    {
        $rng = new Randomizer(new Mt19937(crc32($seed)));
        $day = $from->startOfDay();
        for ($guard = 0; $guard < 60; $guard++) {
            $day = $day->addDay();
            if (!($intervals = OfficeCalendar::intervals($day->toDateString(), $calendar))) continue;
            $start = CarbonImmutable::parse($day->toDateString().' '.$intervals[0][0], 'Asia/Manila');
            $minutes = max(1, (int) $start->diffInMinutes(CarbonImmutable::parse($day->toDateString().' '.$intervals[0][1], 'Asia/Manila')) - 60);
            return $start->addMinutes($rng->getInt(30, max(30, $minutes)));
        }
        return null;
    }

    /** The request is exactly as the sample insert left it: Pending, with no recorded action, fulfilment or pickup. */
    private function requestUntouched(array $p): bool
    {
        return ($p['requestStatus'] ?? null) === 'Pending' && empty($p['requestStatusHistory']) && empty($p['serviceFulfilledAt'])
            && !isset($p['pickupStatus']) && empty($p['documentReleasedAt']) && empty($p['documentReadyAt']);
    }

    /** Tables extend writes to that cannot roll back (MySQL engines other than InnoDB). Empty on other drivers. */
    private function nonTransactionalTables(): array
    {
        if (DB::getDriverName() !== 'mysql') return [];
        $bad = [];
        foreach (['queues', 'shared_transactions', 'shared_appointments', 'personnel_assignments', 'system_audit'] as $table) {
            $engine = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table])->engine ?? 'missing';
            if (strtolower((string) $engine) !== 'innodb') $bad[] = "{$table} ({$engine})";
        }
        return $bad;
    }

    private function withExtension(array $payload, string $extension): array
    {
        $payload['sampleData']['extensions'] = array_values(array_unique(array_merge(SampleData::extensions($payload), [$extension])));
        return $payload;
    }

    private function sampleHistory(string $from, string $to, string $at, string $reason): array
    {
        return ['from' => $from, 'to' => $to, 'by' => SampleData::ACTOR_NAME, 'at' => $at, 'reason' => 'Sample data: '.$reason.' Not an action by OSS staff.', 'sampleData' => SampleData::BATCH];
    }

    /**
     * Request-lifecycle fields for one completed sample visit. Without a confirmed physical document
     * output, the request is completed at the visit's own completedAt (no new timestamp). With one,
     * the document is marked ready and claimed on later open office days inside the sample window;
     * those two times are generated, sample-labelled, and state that no document was released.
     */
    private function requestActionFields(array $q, array $calendar): array
    {
        $completedAt = $q['completedAt'];
        $pickup = in_array(DocumentOutput::of($q), ['physical', 'both'], true) ? $this->pickupTimes($q, $calendar) : null;
        if (!$pickup) {
            $request = ['requestStatus' => 'Completed', 'requestStatusRevision' => 1, 'requestStatusReason' => '',
                'requestStatusHistory' => [$this->sampleHistory('Pending', 'Completed', $completedAt, 'demonstration request completion.')],
                'serviceFulfilledAt' => $completedAt, 'serviceFulfilledBy' => SampleData::ACTOR_ID];
            return ['queue' => $request, 'record' => $request, 'appointment' => $request, 'pickup' => false];
        }
        [$readyAt, $releasedAt] = $pickup;
        $request = ['requestStatus' => 'Released', 'requestStatusRevision' => 3, 'requestStatusReason' => '',
            'requestStatusHistory' => [
                $this->sampleHistory('Pending', 'In Progress', $completedAt, 'demonstration document preparation.'),
                $this->sampleHistory('In Progress', 'For Release', $readyAt, 'demonstration document marked ready.'),
                $this->sampleHistory('For Release', 'Released', $releasedAt, 'demonstration pickup. No document was prepared or released.'),
            ],
            'serviceFulfilledAt' => $releasedAt, 'serviceFulfilledBy' => SampleData::ACTOR_ID];
        $document = ['documentPreparation' => true, 'deliveryFormat' => 'physical', 'pickupStatus' => 'Claimed', 'pickupUpdatedAt' => $releasedAt,
            'documentReadyAt' => $readyAt, 'documentReleasedAt' => $releasedAt, 'documentReleasedBy' => SampleData::ACTOR_ID,
            'pickupSampleNote' => 'Demonstration only. No document was prepared or released.'];
        return ['queue' => $request + $document, 'appointment' => $request,
            'record' => $request + $document + ['pickupClaimedBy' => SampleData::ACTOR_NAME, 'pickupIdentityCheck' => 'Sample data: no identity check was performed.'],
            'pickup' => true];
    }

    /** Ready 1-2 open office days after completion, claimed 0-3 open days later; null if past the sample window. */
    private function pickupTimes(array $q, array $calendar): ?array
    {
        $rng = new Randomizer(new Mt19937(crc32('pickup|'.$q['id'])));
        $openDays = function (CarbonImmutable $from, int $count) use ($calendar): ?array {
            $day = $from;
            for ($guard = 0; $guard < 60; $guard++) {
                $day = $day->addDay();
                $intervals = OfficeCalendar::intervals($day->toDateString(), $calendar);
                if ($intervals && --$count <= 0) return [$day, $intervals];
            }
            return null;
        };
        $at = function (CarbonImmutable $day, array $intervals) use ($rng): CarbonImmutable {
            $range = $intervals[0];
            $start = CarbonImmutable::parse($day->toDateString().' '.$range[0], 'Asia/Manila');
            $minutes = max(1, (int) $start->diffInMinutes(CarbonImmutable::parse($day->toDateString().' '.$range[1], 'Asia/Manila')) - 30);
            return $start->addMinutes($rng->getInt(0, $minutes));
        };
        $completed = CarbonImmutable::parse($q['completedAt'])->setTimezone('Asia/Manila')->startOfDay();
        if (!($ready = $openDays($completed, $rng->getInt(1, 2)))) return null;
        $readyAt = $at(...$ready);
        $releaseDays = $rng->getInt(0, 3);
        $release = $releaseDays ? $openDays($ready[0], $releaseDays) : $ready;
        if (!$release) return null;
        $releasedAt = $at(...$release);
        if ($releasedAt <= $readyAt) $releasedAt = $readyAt->addMinutes($rng->getInt(20, 90));
        $lastDay = min(self::WINDOW_TO, $this->today()->subDay()->toDateString());
        if ($releasedAt->toDateString() > $lastDay) return null;
        return [$readyAt->toIso8601String(), $releasedAt->toIso8601String()];
    }

    /**
     * One fictional response to the configured ARTA CSM v2 questionnaire (CsmSurvey fields only),
     * generated deterministically per visit and marked as sample feedback. Submitted shortly after
     * the visit's own completion time.
     */
    private function demoFeedback(array $q): array
    {
        $rng = new Randomizer(new Mt19937(crc32('csm|'.$q['id'])));
        $weighted = function (array $weights) use ($rng) { $pick = $rng->getInt(1, array_sum($weights)); foreach ($weights as $value => $w) { $pick -= $w; if ($pick <= 0) return $value; } return array_key_last($weights); };
        $class = $q['guestClass'] ?: 'Student';
        [$minAge, $maxAge] = match ($class) { 'Alumni' => [23, 40], 'Parent/Guardian of a Student' => [36, 62], 'Senior Citizen' => [60, 82], default => [18, 25] };
        $cc1 = (int) $weighted([1 => 48, 2 => 22, 3 => 20, 4 => 10]);
        // A respondent-level tendency keeps answers within one response coherent.
        $tendency = $weighted(['high' => 60, 'mid' => 32, 'low' => 8]);
        $scale = match ($tendency) { 'high' => [5 => 62, 4 => 32, 3 => 5, 2 => 1, 1 => 0], 'mid' => [5 => 25, 4 => 45, 3 => 22, 2 => 6, 1 => 2], default => [5 => 8, 4 => 25, 3 => 35, 2 => 22, 1 => 10] };
        // N/A is more likely for statements about the website, fees and online transactions.
        $naChance = [0 => 0, 1 => 2, 2 => 2, 3 => 3, 4 => 25, 5 => 40, 6 => 35, 7 => 35, 8 => 2];
        $sqd = [];
        foreach (range(0, 8) as $n) $sqd[$n] = $rng->getInt(1, 100) <= $naChance[$n] ? 'na' : (int) $weighted(array_filter($scale));
        $suggestions = ['Please add more chairs in the waiting area.', 'Sana mas mabilis ang pag-release ng mga dokumento.', 'The queue display was very helpful.', 'Mas malinaw sana ang listahan ng requirements sa website.', 'Staff were courteous and helpful.', 'Please post the office hours near the entrance.'];
        $submitted = CarbonImmutable::parse($q['completedAt'])->addMinutes($rng->getInt(3, 90));
        return [
            'questionnaireVersion' => CsmSurvey::VERSION, 'clientType' => 'Citizen',
            'sex' => $rng->getInt(1, 10) === 1 ? null : ($rng->getInt(0, 1) ? 'Female' : 'Male'),
            'age' => $rng->getInt(1, 10) === 1 ? null : $rng->getInt($minAge, $maxAge),
            'region' => $weighted(['Region III' => 82, 'NCR' => 8, '' => 10]) ?: null,
            'cc1' => $cc1, 'cc2' => $cc1 === 4 ? 5 : (int) $weighted([1 => 55, 2 => 30, 3 => 10, 4 => 5]), 'cc3' => $cc1 === 4 ? 4 : (int) $weighted([1 => 60, 2 => 30, 3 => 10]),
            'sqd' => $sqd,
            'suggestions' => $rng->getInt(1, 100) <= 25 ? $suggestions[$rng->getInt(0, count($suggestions) - 1)] : null,
            'email' => null,
            'surveyDate' => $submitted->setTimezone('Asia/Manila')->toDateString(), 'submittedAt' => $submitted->toIso8601String(),
            'completedAt' => $q['completedAt'], 'originalReference' => $q['visitId'] ?? $q['id'],
            'service' => $q['serviceLabel'] ?? $q['serviceKey'] ?? '', 'serviceKey' => $q['serviceKey'] ?? '',
            'sampleData' => SampleData::BATCH,
        ];
    }

    private function printExtensionCounts(array $c): void
    {
        if (!$c) return;
        $this->line(sprintf('  extensions: %d request actions (%d with document pickup), %d demonstration CSM responses', $c['requestActions'], $c['pickups'], $c['csmResponses']));
        $this->line(sprintf('  ARTA demonstration: %d visits with a Citizen\'s Charter snapshot, %d original deadlines established', $c['artaSnapshots'], $c['artaDeadlines']));
        if ($c['artaFitted']) $this->line(sprintf('  ARTA demonstration: %d issuance times fitted to standards shorter than one office day', $c['artaFitted']));
        if ($c['artaNoDeadline']) $this->warn('  no ARTA deadline yet (the service standard or ARTA calendar is not effective on the visit date) for: '.implode(', ', array_values($c['artaNoDeadline'])));
        if ($c['artaNoSnapshot']) $this->warn('  no verified Citizen\'s Charter data, so no ARTA timing for: '.implode(', ', array_values($c['artaNoSnapshot'])));
        if ($c['skippedChanged']) $this->warn('  skipped: '.count($c['skippedChanged']).' completed sample visits whose request was already changed after insertion, left untouched ('.implode(', ', $c['skippedChanged']).')');
    }

    private function extend(): int
    {
        $state = $this->inspectBatch();
        if (!$state['present']) { $this->error('Refused: sample batch '.SampleData::BATCH.' is not present. Nothing was changed.'); return self::FAILURE; }
        if (!$state['complete']) {
            $this->error('Refused: sample batch '.SampleData::BATCH.' is incomplete or inconsistent. Nothing was changed. Discrepancies:');
            foreach ($state['problems'] as $p) $this->line('  - '.$p);
            return self::FAILURE;
        }
        if ($bad = $this->nonTransactionalTables()) {
            $this->error('Refused: these tables cannot roll back a failed extension (InnoDB required): '.implode(', ', $bad).'. Nothing was changed.');
            return self::FAILURE;
        }
        $counts = DB::transaction(function () {
            $counts = $this->applyExtensions();
            // A genuine record of this operation only when something changed; no other audit entries are created.
            if (array_sum($counts['rowsUpdated'])) SystemAudit::record((object) ['id' => null, 'full_name' => SampleData::ACTOR_NAME], 'Data', 'Sample data extended', SampleData::BATCH,
                array_map(fn ($table, $n) => ['field' => $table, 'from' => '', 'to' => (string) $n.' updated'], array_keys($counts['rowsUpdated']), $counts['rowsUpdated']));
            return $counts;
        });
        if (!array_sum($counts['rowsUpdated'])) { $this->info('Sample batch '.SampleData::BATCH.' already has every extension it can take. Nothing was changed.'); $this->printExtensionCounts($counts); }
        else {
            $this->info('Extended sample batch '.SampleData::BATCH.':');
            foreach ($counts['rowsUpdated'] as $table => $n) $this->line("  {$table}: {$n} updated");
            $this->printExtensionCounts($counts);
        }
        return $this->verify();
    }

    // ---------------------------------------------------------------- verify / purge

    /**
     * Sample rows per table that pass both the id pattern and the payload batch marker.
     * $unmarked receives, per table, ids that use a sample pattern but lack the marker
     * (or cannot be read): those are never treated as sample data and never purged.
     */
    private function sampleRows(?array &$unmarked = null): array
    {
        $rows = []; $unmarked = [];
        foreach (SampleData::LIKE_PREFIXES as $table => $prefix) {
            $rows[$table] = []; $unmarked[$table] = [];
            foreach (DB::table($table)->where('id', 'like', $prefix)->get() as $row) {
                if (!preg_match(SampleData::ID_PATTERNS[$table], $row->id)) continue;
                try { $payload = $table === 'queues' ? QueueData::read($row->portal_payload) : json_decode(Crypt::decryptString($row->payload), true); }
                catch (\Throwable $e) { $payload = null; }
                if (SampleData::hasMarker($payload)) $rows[$table][$row->id] = ['row' => $row, 'payload' => $payload];
                else $unmarked[$table][] = $row->id;
            }
        }
        return $rows;
    }

    /** Row counts and queue/appointment statuses of one complete batch, from the fixed plan sizes. */
    private function expectedBatch(): array
    {
        $completed = self::WALK_INS['Completed'] + self::APPOINTMENTS['Completed'];
        $status = ['queues / Cancelled' => self::WALK_INS['Cancelled'], 'queues / Completed' => $completed];
        foreach (self::APPOINTMENTS as $s => $n) $status['shared_appointments / '.$s] = $n;
        ksort($status);
        return ['rows' => ['queues' => array_sum(self::WALK_INS) + self::APPOINTMENTS['Completed'], 'shared_transactions' => $completed, 'shared_visitor_log' => $completed, 'shared_appointments' => array_sum(self::APPOINTMENTS)], 'status' => $status];
    }

    /**
     * Read-only state of the batch. "problems" are integrity failures (missing or extra rows,
     * unmarked rows with sample ids, broken links, duplicate Visit IDs, ARTA assignments).
     * "notes" are status changes staff may legitimately make to sample records; they are reported, not failed.
     */
    private function inspectBatch(): array
    {
        $rows = $this->sampleRows($unmarked); $problems = []; $notes = [];
        $expected = $this->expectedBatch();
        $present = array_sum(array_map('count', $rows)) + array_sum(array_map('count', $unmarked));
        foreach ($rows as $table => $list) if (count($list) !== $expected['rows'][$table]) $problems[] = "{$table}: ".count($list)." marked sample rows, expected {$expected['rows'][$table]}.";
        foreach ($unmarked as $table => $ids) if ($ids) $problems[] = "{$table}: ".count($ids).' rows use a sample id but lack the batch marker ('.implode(', ', array_slice($ids, 0, 5)).(count($ids) > 5 ? ', ...' : '').').';
        foreach ($rows['shared_transactions'] as $id => $r) if (!isset($rows['queues'][$r['row']->queue_id])) $problems[] = "Transaction {$id} has no sample queue.";
        foreach ($rows['shared_visitor_log'] as $id => $r) if (!isset($rows['queues'][$r['row']->queue_id])) $problems[] = "Visitor log {$id} has no sample queue.";
        foreach ($rows['shared_appointments'] as $id => $r) {
            if ($r['row']->status === 'Completed' && !isset($rows['queues'][$r['row']->queue_id])) $problems[] = "Completed appointment {$id} has no sample queue.";
        }
        foreach ($rows['queues'] as $id => $r) if ($r['row']->status === 'Completed' && !DB::table('shared_transactions')->where('queue_id', $id)->exists()) $problems[] = "Completed queue {$id} has no transaction.";
        $visitIds = array_merge(array_map(fn ($r) => $r['row']->visit_id, $rows['queues']), array_map(fn ($r) => $r['row']->visit_id, array_filter($rows['shared_appointments'], fn ($r) => !$r['row']->queue_id)));
        if (count($visitIds) !== count(array_unique($visitIds))) $problems[] = 'Duplicate Visit IDs among sample records.';
        $status = []; foreach (['queues', 'shared_appointments'] as $table) foreach ($rows[$table] as $r) { $k = $table.' / '.$r['row']->status; $status[$k] = ($status[$k] ?? 0) + 1; }
        ksort($status);
        if (!$problems) foreach (array_unique(array_merge(array_keys($status), array_keys($expected['status']))) as $k) {
            if (($status[$k] ?? 0) !== ($expected['status'][$k] ?? 0)) $notes[] = "Status {$k}: ".($status[$k] ?? 0).", inserted as ".($expected['status'][$k] ?? 0).' (changed after insertion).';
        }
        $assignments = DB::table('personnel_assignments')->get(['id'])->filter(fn ($r) => SampleData::isId($r->id))->count();
        // ARTA demonstration deadlines live in personnel_assignments, and staff may assign or forward sample records:
        // both are reported, never failed. Purge removes them with the batch.
        if ($assignments) $notes[] = "{$assignments} personnel assignment rows reference sample records (ARTA demonstration deadlines or staff actions).";
        $visitors = array_merge(array_map(fn ($r) => $r['row']->email_hash, $rows['queues']), array_map(fn ($r) => $r['row']->email, $rows['shared_appointments']));
        // Extensions are reported, never failed, so a batch inserted before they existed still verifies.
        $completedQueues = array_filter($rows['queues'], fn ($r) => $r['row']->status === 'Completed');
        $extensions = ['completedVisits' => count($completedQueues)];
        $snapshots = [];
        foreach (['request-actions-v1', 'csm-demo-v1', 'arta-demo-v1'] as $ext) {
            $extensions[$ext] = count(array_filter($completedQueues, fn ($r) => in_array($ext, SampleData::extensions($r['payload']), true)));
            // ARTA timing can only be applied where the service has verified Citizen's Charter data; others are not pending.
            $applicable = $ext !== 'arta-demo-v1' ? $completedQueues : array_filter($completedQueues, function ($r) use (&$snapshots) {
                $key = (string) ($r['payload']['serviceKey'] ?? '');
                return in_array('arta-demo-v1', SampleData::extensions($r['payload']), true) || ($snapshots[$key] ??= ArtaSnapshot::forService($key) !== null);
            });
            if ($present > 0 && $extensions[$ext] < count($applicable)) $notes[] = "Extension {$ext} is not yet applied to ".(count($applicable) - $extensions[$ext]).' completed sample visits (run extend).';
        }
        $extensions['documentPickups'] = count(array_filter($rows['shared_transactions'], fn ($r) => ($r['payload']['pickupStatus'] ?? null) === 'Claimed'));
        $extensions['csmResponses'] = count(array_filter($rows['queues'], fn ($r) => (($r['payload']['feedback']['sampleData'] ?? null) === SampleData::BATCH) && CsmSurvey::complete($r['payload']['feedback'])));
        return ['batch' => SampleData::BATCH, 'present' => $present > 0, 'complete' => $present > 0 && !$problems,
            'rows' => array_map('count', $rows), 'expectedRows' => $expected['rows'], 'statusDistribution' => $status,
            'distinctVisitors' => count(array_unique($visitors)), 'extensions' => $extensions, 'problems' => $problems, 'notes' => $notes];
    }

    private function verify(): int
    {
        $state = $this->inspectBatch();
        if (!$state['present']) $state['problems'] = array_merge(['The sample batch is not present.'], $state['problems']);
        $this->line(json_encode(array_diff_key($state, ['present' => 1, 'complete' => 1]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $state['problems'] ? self::FAILURE : self::SUCCESS;
    }

    private function purge(): int
    {
        $counts = DB::transaction(function () {
            $rows = $this->sampleRows(); $counts = [];
            $visitIds = array_values(array_unique(array_filter(array_merge(array_map(fn ($r) => $r['row']->visit_id, $rows['queues']), array_map(fn ($r) => $r['row']->visit_id, $rows['shared_appointments']), array_keys($rows['shared_appointments'])))));
            foreach (['shared_transactions', 'shared_visitor_log', 'queues', 'shared_appointments'] as $table) $counts[$table] = DB::table($table)->whereIn('id', array_keys($rows[$table]))->delete();
            // Rows that later staff activity may have attached to sample records only.
            $counts['personnel_assignments'] = DB::table('personnel_assignments')->get(['id'])->filter(fn ($r) => SampleData::isId($r->id))->pluck('id')->pipe(fn ($ids) => DB::table('personnel_assignments')->whereIn('id', $ids->all())->delete());
            $counts['transaction_lifecycles'] = DB::table('transaction_lifecycles')->get(['assignment_key'])->filter(fn ($r) => SampleData::isId($r->assignment_key))->pluck('assignment_key')->pipe(fn ($ids) => DB::table('transaction_lifecycles')->whereIn('assignment_key', $ids->all())->delete());
            $counts['notification_outbox'] = $visitIds ? DB::table('notification_outbox')->whereIn('visit_id', $visitIds)->delete() : 0;
            SystemAudit::record((object) ['id' => null, 'full_name' => SampleData::ACTOR_NAME], 'Data', 'Sample data removed', SampleData::BATCH, array_map(fn ($table, $n) => ['field' => $table, 'from' => (string) $n, 'to' => '0'], array_keys($counts), $counts));
            return $counts;
        });
        $this->info('Removed sample batch '.SampleData::BATCH.':');
        foreach ($counts as $table => $n) $this->line("  {$table}: {$n}");
        return self::SUCCESS;
    }
}
