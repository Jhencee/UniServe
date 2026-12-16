<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Keep API requests unavailable until the release's additive migrations finish.
 * This protects deployments because Wasmer may activate a version even when a
 * pre-deployment job fails.
 */
class EnsureReleaseSchemaReady
{
    private const REQUIRED_MIGRATIONS = [
        '2026_11_26_000001_use_six_digit_transaction_codes',
        '2026_12_04_000001_personnel_assignments',
        '2026_12_04_000002_transaction_lifecycles',
        '2026_12_05_000003_receipt_evidence_columns',
        '2026_12_06_000001_arta_authority_records',
        '2026_12_06_000002_disapproval_notice_timing',
        '2026_12_08_000001_create_academic_years_table',
        '2026_12_08_000002_create_philippine_national_holidays',
        '2026_12_08_000003_seed_verified_regular_holidays',
        '2026_12_08_000004_add_temporary_staff_password_policy',
        '2026_12_09_000001_create_confidential_file_access',
        '2026_12_09_000002_create_oss_announcements',
        // A/W queue numbering and daily capacity: queue writes need day_key, queue_counters and the unique indexes.
        '2026_12_14_000001_separate_queue_numbering_and_capacity',
        // Automatic intake capacity: per-date decisions and the capacity configuration are read on every intake.
        '2026_12_16_000002_automatic_intake_capacity',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('production')) {
            return $next($request);
        }

        try {
            $applied = DB::table('migrations')
                ->whereIn('migration', self::REQUIRED_MIGRATIONS)
                ->distinct()
                ->count('migration');
        } catch (Throwable) {
            $applied = 0;
        }

        if ($applied !== count(self::REQUIRED_MIGRATIONS)) {
            return response()->json([
                'message' => 'Service is temporarily unavailable while a system update is being completed.',
            ], 503)->header('Retry-After', '30');
        }

        return $next($request);
    }
}
