<?php

use App\Support\CaseAccess;
use App\Support\QueueData;
use App\Support\ServicePrivacy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Confidential transactions already forwarded to or taken over by the Super Admin before the
 * Super Admin became the case's assigned handler on hand-over. Point those cases to the Super Admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('personnel_assignments', 'staff_role') || !Schema::hasTable('confidential_cases')) return;
        $rows = DB::table('personnel_assignments')->where('staff_role', 'SUPER_ADMIN')->whereNotNull('staff_id')->get(['id', 'staff_id']);
        foreach ($rows as $row) {
            try {
                [$kind, $id] = array_pad(explode(':', $row->id, 2), 2, null);
                if ($kind === 'appointment') {
                    $appointment = DB::table('shared_appointments')->where('id', $id)->first();
                    if (!$appointment || !ServicePrivacy::confidential($appointment->service_key)) continue;
                    $caseId = CaseAccess::appointmentCaseId($appointment);
                    $code = $appointment->visit_id;
                } elseif ($kind === 'queue') {
                    $queueRow = DB::table('queues')->where('id', $id)->first();
                    if (!$queueRow || !$queueRow->portal_payload) continue;
                    $queue = QueueData::read($queueRow->portal_payload);
                    if (!ServicePrivacy::confidential($queue['serviceKey'] ?? '')) continue;
                    $caseId = CaseAccess::queueCaseId($queue);
                    $code = $queue['visitId'] ?? $id;
                } else {
                    continue;
                }
                $exists = DB::table('confidential_cases')->where('id', $caseId)->exists();
                if ($exists) DB::table('confidential_cases')->where('id', $caseId)->update(['assigned_admin_id' => $row->staff_id, 'updated_at' => now()]);
                else DB::table('confidential_cases')->insert(['id' => $caseId, 'code' => $code, 'assigned_admin_id' => $row->staff_id, 'created_at' => now(), 'updated_at' => now()]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function down(): void
    {
        // Case assignments are not reverted: the previous holders handed these cases over.
    }
};
