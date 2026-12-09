<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PhilippineHolidayCalendar
{
    /** Locally stored, proclamation-verified regular-holiday coverage only. */
    private const VERIFIED_REGULAR_HOLIDAY_COUNTS = [2026 => 12, 2027 => 10];

    public static function monthRecords(string $month): array
    {
        if (!Schema::hasTable('philippine_national_holidays') || !preg_match('/^\d{4}-\d{2}$/', $month)) return [];
        try {
            $first = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Manila');
        } catch (\Throwable) {
            return [];
        }
        if (!$first || $first->format('Y-m') !== $month) return [];
        return DB::table('philippine_national_holidays')->where('active', true)
            ->whereBetween('holiday_date', [$first->toDateString(), $first->endOfMonth()->toDateString()])
            ->orderBy('holiday_date')->get()->map(fn ($row) => [
                'date' => $row->holiday_date,
                'name' => $row->name,
                'classification' => $row->classification,
                'proclamationReference' => $row->proclamation_reference,
                'sourceUrl' => $row->source_url,
                'verifiedAt' => $row->verified_at,
            ])->all();
    }

    /**
     * Distinguish the finite preloaded regular-holiday records from overall
     * working-calendar verification. This is not a claim of complete annual
     * closure coverage; local and special closures remain manual exceptions.
     */
    public static function regularHolidayCoverage(array $years): array
    {
        $years = array_values(array_unique(array_filter(array_map('intval', $years), fn ($year) => $year >= 1900 && $year <= 2200)));
        if (!$years || !Schema::hasTable('philippine_national_holidays')) return [];
        $counts = DB::table('philippine_national_holidays')->where('active', true)
            ->where('classification', 'regular')->whereIn(DB::raw('YEAR(holiday_date)'), $years)
            ->whereNotNull('verified_at')->selectRaw('YEAR(holiday_date) as year, COUNT(*) as total')
            ->groupByRaw('YEAR(holiday_date)')->pluck('total', 'year');
        $coverage = [];
        foreach ($years as $year) {
            $expected = self::VERIFIED_REGULAR_HOLIDAY_COUNTS[$year] ?? null;
            $count = (int) ($counts[$year] ?? 0);
            $coverage[$year] = [
                'status' => $expected === null ? 'not_preloaded' : ($count === $expected ? 'complete_regular_holiday_records' : 'incomplete_regular_holiday_records'),
                'count' => $count,
                'expected' => $expected,
            ];
        }
        return $coverage;
    }

    /** Add only verified regular national holidays to future ARTA calculations. */
    public static function applyToArtaVersions(array $versions): array
    {
        if (!$versions || !Schema::hasTable('philippine_national_holidays')) return $versions;
        usort($versions, fn ($a, $b) => strcmp($a['effectiveDate'] ?? '', $b['effectiveDate'] ?? ''));
        $holidays = DB::table('philippine_national_holidays')->where('active', true)
            ->where('classification', 'regular')->whereNotNull('verified_at')
            ->orderBy('holiday_date')->get();
        foreach ($holidays as $holiday) {
            $target = null;
            foreach ($versions as $index => $version) {
                if (($version['effectiveDate'] ?? '9999-99-99') <= $holiday->holiday_date) $target = $index;
            }
            if ($target === null) continue;
            $versions[$target]['days'] ??= [];
            // An authorized, versioned local exception takes precedence and remains auditable.
            if (isset($versions[$target]['days'][$holiday->holiday_date])) continue;
            $versions[$target]['days'][$holiday->holiday_date] = [
                'type' => 'holiday',
                'name' => $holiday->name,
                'officialHoliday' => true,
                'classification' => 'regular',
                'proclamationReference' => $holiday->proclamation_reference,
                'sourceUrl' => $holiday->source_url,
            ];
        }
        return $versions;
    }
}
