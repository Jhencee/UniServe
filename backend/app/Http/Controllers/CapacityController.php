<?php
namespace App\Http\Controllers;

use App\Support\{DailyCapacity, StaffAuth, SystemAudit};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Daily Walk-in and Appointment intake limits. Admin and Super Admin accounts may view and change them;
 * every change is audited and guarded by the settings revision so concurrent edits are not lost.
 */
class CapacityController extends Controller
{
    private function staff(Request $request): object
    {
        $user = StaffAuth::user($request);
        abort_unless(in_array($user->role, ['ADMIN', 'SUPER_ADMIN'], true), 403, 'Admin access required.');
        return $user;
    }

    private function summary(?string $date = null): array
    {
        $settings = DB::table('shared_system_settings')->where('id', 1)->first();
        $payload = json_decode($settings->payload ?? '{}', true) ?? [];
        $date ??= now('Asia/Manila')->toDateString();

        return [
            'limits' => DailyCapacity::limits($payload),
            'walkIn' => DailyCapacity::walkIn(null, $payload),
            'appointment' => DailyCapacity::appointment($date, null, $payload),
            'revision' => (int) ($settings->revision ?? 0),
        ];
    }

    public function show(Request $request)
    {
        $this->staff($request);
        $data = $request->validate(['date' => 'nullable|date_format:Y-m-d']);
        return response()->json($this->summary($data['date'] ?? null))->header('Cache-Control', 'no-store, private');
    }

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
        if (config('broadcasting.default') === 'reverb') {
            try { event(new \App\Events\PortalChanged('settings', ['private-office', 'public-queue'])); } catch (\Throwable $e) { report($e); }
        }

        return response()->json($this->summary());
    }
}
