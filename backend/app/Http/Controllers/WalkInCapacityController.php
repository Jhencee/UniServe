<?php
namespace App\Http\Controllers;

use App\Support\{IntakeCapacity, OfficeCalendar, StaffAuth, SystemAudit, WalkInCapacity};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Today's walk-in intake decision (counters serving, pause, scheduled cutoff, extra intake). Stored durably per
 * operating day in intake_capacity_days, so clearing the cache never reopens intake. The status read is public
 * and read-only.
 */
class WalkInCapacityController extends Controller
{
    public function show()
    {
        return response()->json(WalkInCapacity::status())->header('Cache-Control', 'no-store');
    }

    public function override(Request $r)
    {
        $u = StaffAuth::user($r, 'ADMIN');
        $d = $r->validate(['counters' => 'required|integer|min:1|max:'.IntakeCapacity::MAX_COUNTERS, 'mode' => 'sometimes|required|in:automatic,closed,scheduled,extra', 'cutoffTime' => 'required_if:mode,scheduled|nullable|date_format:H:i', 'enabled' => 'required_without:mode|boolean']);
        $mode = $d['mode'] ?? ($d['enabled'] ? 'extra' : 'automatic');
        $day = now('Asia/Manila')->toDateString();
        $effectiveAt = CarbonImmutable::now('Asia/Manila');
        if ($mode === 'scheduled') {
            $effectiveAt = CarbonImmutable::parse($day.' '.$d['cutoffTime'], 'Asia/Manila');
            $ranges = OfficeCalendar::intervals($day, OfficeCalendar::get());
            abort_unless($ranges, 422, 'The office is closed today. Update Office Availability before scheduling an intake cutoff.');
            $closing = CarbonImmutable::parse($day.' '.end($ranges)[1], 'Asia/Manila');
            abort_unless($effectiveAt->isFuture() && $effectiveAt->lessThan($closing), 422, 'Choose a future cutoff time before office closing today.');
        }
        DB::transaction(function () use ($day, $d, $mode, $effectiveAt, $u) {
            // Same lock as registration, so a decision and a registration never interleave.
            DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
            $before = IntakeCapacity::day($day, true);
            $values = ['walk_in_counters' => $d['counters'], 'walk_in_mode' => $mode,
                'walk_in_cutoff_at' => in_array($mode, ['closed', 'scheduled'], true) ? $effectiveAt->toIso8601String() : null,
                'revision' => $before['revision'] + 1, 'updated_by' => $u->id, 'updated_at' => now()];
            if ($before['exists']) DB::table('intake_capacity_days')->where('date', $day)->update($values);
            else DB::table('intake_capacity_days')->insert($values + ['date' => $day, 'created_at' => now()]);
            $changes = [['field' => 'Cutoff time', 'from' => '', 'to' => in_array($mode, ['closed', 'scheduled'], true) ? $effectiveAt->format('g:i A') : 'Automatic']];
            if ($before['walkInCounters'] !== (int) $d['counters']) $changes[] = ['field' => 'Counters serving walk-ins', 'from' => (string) ($before['walkInCounters'] ?? 'Default'), 'to' => (string) $d['counters']];
            SystemAudit::record($u, 'Queue', match ($mode) { 'closed' => 'Walk-in intake closed by Admin', 'scheduled' => 'Walk-in cutoff scheduled by Admin', 'extra' => 'Walk-in cutoff overridden', default => 'Automatic walk-in cutoff restored' }, $day, $changes);
        });
        if (config('broadcasting.default') === 'reverb') {
            try { event(new \App\Events\WalkInIntakeChanged($mode, in_array($mode, ['closed', 'scheduled'], true) ? $effectiveAt->format('g:i A') : null)); } catch (\Throwable $e) { report($e); }
        }
        return $this->show();
    }
}
