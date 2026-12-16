<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Cache, DB, Schema};

/**
 * Automatic daily intake capacity.
 *
 * Additive only. Existing records and limits are preserved:
 * - intake_capacity_days stores per-date operating decisions (walk-in counters, pause or cutoff, date-specific
 *   overrides, appointment pause) that were previously kept only in the cache.
 * - The global capacity configuration is added under shared_system_settings.payload.intakeCapacity. The values
 *   the system already used (30-minute appointment slots, 1 appointment per slot, 30-minute walk-in cutoff,
 *   15-minute buffer) are recorded there so behaviour does not change. Walk-in counters and standard service
 *   minutes are not invented: they stay unset (NOT CONFIGURED) unless a value was already configured.
 * - walkInDailyLimit / appointmentDailyLimit are left untouched; they now act as standing manual overrides.
 * - Today's cached walk-in decisions are copied into intake_capacity_days so a deployment does not reopen intake.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('intake_capacity_days')) {
            Schema::create('intake_capacity_days', function (Blueprint $table) {
                $table->date('date')->primary();
                $table->unsignedSmallInteger('walk_in_counters')->nullable();
                $table->unsignedInteger('walk_in_limit')->nullable();
                $table->unsignedInteger('appointment_limit')->nullable();
                $table->string('walk_in_mode', 20)->default('automatic');
                $table->string('walk_in_cutoff_at', 40)->nullable();
                $table->boolean('appointment_paused')->default(false);
                $table->unsignedInteger('revision')->default(0);
                $table->string('updated_by', 20)->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('shared_system_settings')) {
            DB::transaction(function () {
                $row = DB::table('shared_system_settings')->where('id', 1)->lockForUpdate()->first();
                if (! $row) return;
                $payload = json_decode($row->payload ?? '{}', true) ?? [];
                if (isset($payload['intakeCapacity']) && is_array($payload['intakeCapacity'])) return;
                $positive = static fn ($value) => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
                $payload['intakeCapacity'] = [
                    // Carried over only when an operator had already configured it.
                    'walkInCounters' => $positive($payload['walkInCounters'] ?? null),
                    'walkInServiceMinutes' => null,
                    'appointmentCounterMode' => null,
                    // Values the system enforced before this change (AppointmentSlots and WalkInCapacity).
                    'appointmentSlotMinutes' => 30,
                    'appointmentsPerSlot' => 1,
                    'walkInCutoffMinutes' => is_numeric($payload['walkInCutoffMinutes'] ?? null) ? max(0, (int) $payload['walkInCutoffMinutes']) : 30,
                    'walkInBufferMinutes' => is_numeric($payload['walkInBufferMinutes'] ?? null) ? max(0, (int) $payload['walkInBufferMinutes']) : 15,
                    'appointmentBookingPaused' => false,
                ];
                // The revision is kept: intakeCapacity is protected from general settings saves, so no edit can be lost.
                DB::table('shared_system_settings')->where('id', 1)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
            });
        }

        $this->carryOverTodaysCachedDecisions();
    }

    private function carryOverTodaysCachedDecisions(): void
    {
        try {
            $day = CarbonImmutable::now('Asia/Manila')->toDateString();
            $counters = Cache::get('walk-in-counters:'.$day);
            $decision = Cache::get('walk-in-manual-cutoff:'.$day);
            $extra = (bool) Cache::get('walk-in-override:'.$day, false);
        } catch (\Throwable $e) {
            return; // No usable cache store: nothing to carry over.
        }
        if ($counters === null && ! is_array($decision) && ! $extra) return;
        if (DB::table('intake_capacity_days')->where('date', $day)->exists()) return;
        $mode = is_array($decision) ? (($decision['scheduled'] ?? false) ? 'scheduled' : 'closed') : ($extra ? 'extra' : 'automatic');
        DB::table('intake_capacity_days')->insert([
            'date' => $day,
            'walk_in_counters' => is_numeric($counters) && (int) $counters > 0 ? min(50, (int) $counters) : null,
            'walk_in_mode' => $mode,
            'walk_in_cutoff_at' => is_array($decision) ? ($decision['effectiveAt'] ?? null) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Preserve stored capacity decisions and configuration during rollback.
    }
};
