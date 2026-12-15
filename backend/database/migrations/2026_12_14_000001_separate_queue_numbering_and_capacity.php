<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Appointment (A-###) and Walk-in (W-###) queue numbers are issued per operating day.
 * - queues.day_key records the operating day a queue number belongs to; together with the
 *   queue number it is unique, so two visits can never share a number on the same day.
 * - shared_appointments.queue_number/queue_day keep the appointment's number with the request,
 *   so it can be shown before check-in and carried into the queue at check-in.
 * - personnel_assignments.assignment_status/staff_role record who currently owns a transaction
 *   (an Admin, or the Super Admin after forwarding or a take-over).
 * Existing records are kept. day_key is backfilled from each visit's own creation time so that
 * today's capacity counts include visits registered before this migration ran.
 */
return new class extends Migration
{
    // Each step checks its own column or index, so the migration can be re-run safely if a
    // MySQL schema change (which is not transactional) stops part-way.
    public function up(): void
    {
        if (Schema::hasTable('queues')) {
            if (! Schema::hasColumn('queues', 'day_key')) {
                Schema::table('queues', function (Blueprint $table) {
                    $table->date('day_key')->nullable()->index();
                });
            }
            if (! Schema::hasIndex('queues', 'queues_day_number_unique')) {
                $this->backfillQueueDays();
                Schema::table('queues', function (Blueprint $table) {
                    $table->unique(['day_key', 'queue_number'], 'queues_day_number_unique');
                });
            }
        }
        if (Schema::hasTable('shared_appointments')) {
            if (! Schema::hasColumn('shared_appointments', 'queue_number')) {
                Schema::table('shared_appointments', function (Blueprint $table) {
                    $table->string('queue_number', 20)->nullable();
                    $table->date('queue_day')->nullable();
                });
            }
            if (! Schema::hasIndex('shared_appointments', 'appointments_day_number_unique')) {
                Schema::table('shared_appointments', function (Blueprint $table) {
                    $table->unique(['queue_day', 'queue_number'], 'appointments_day_number_unique');
                });
            }
        }
        if (Schema::hasTable('personnel_assignments')) {
            if (! Schema::hasColumn('personnel_assignments', 'assignment_status')) {
                Schema::table('personnel_assignments', function (Blueprint $table) {
                    $table->string('assignment_status', 30)->nullable();
                    $table->string('staff_role', 20)->nullable();
                });
            }
            DB::table('personnel_assignments')->whereNotNull('staff_id')->whereNull('assignment_status')->update(['assignment_status' => 'Assigned', 'staff_role' => 'ADMIN']);
        }
    }

    private function backfillQueueDays(): void
    {
        // Days already recorded (for example by an earlier, interrupted run) are kept and reserved.
        $seen = [];
        foreach (DB::table('queues')->whereNotNull('day_key')->get(['day_key', 'queue_number']) as $row) {
            $seen[substr((string) $row->day_key, 0, 10).'|'.$row->queue_number] = true;
        }
        DB::table('queues')->whereNull('day_key')->orderBy('id')->select(['id', 'queue_number', 'portal_payload'])->chunkById(200, function ($rows) use (&$seen) {
            foreach ($rows as $row) {
                try {
                    $payload = \App\Support\QueueData::read($row->portal_payload) ?? [];
                } catch (\Throwable $e) {
                    continue;
                }
                $started = $payload['checkedInAt'] ?? $payload['createdAt'] ?? null;
                if (! $started) continue;
                try {
                    $day = CarbonImmutable::parse($started)->setTimezone('Asia/Manila')->toDateString();
                } catch (\Throwable $e) {
                    continue;
                }
                // Never let a legacy duplicate block the migration; such rows keep a null day.
                $key = $day.'|'.$row->queue_number;
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                DB::table('queues')->where('id', $row->id)->update(['day_key' => $day]);
            }
        });
    }

    public function down(): void
    {
        // Preserve issued queue numbers and assignment ownership during rollback.
    }
};
