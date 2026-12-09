<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('philippine_national_holidays')) {
            throw new RuntimeException('Apply the Philippine national holidays schema migration first.');
        }

        $annual2026 = 'https://pco.gov.ph/wp-content/uploads/2025/09/20250903-PROC-1006-FRM.pdf';
        $eidFitr2026 = 'https://pco.gov.ph/wp-content/uploads/2026/03/20260312-PROC-1189-FRM_.pdf';
        $eidAdha2026 = 'https://pco.gov.ph/wp-content/uploads/2026/05/20260521-PROC-1264-FRM.pdf';
        $annual2027 = 'https://pco.gov.ph/issuances/proclamation-no-1427-declaring-the-regular-holidays-and-special-non-working-days-for-the-year-2027/';
        $rows = [
            ['2026-01-01', "New Year's Day", 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-03-20', "Eid’l Fitr (Feast of Ramadhan)", 'Proclamation No. 1189, s. 2026', $eidFitr2026],
            ['2026-04-02', 'Maundy Thursday', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-04-03', 'Good Friday', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-04-09', 'Araw ng Kagitingan', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-05-01', 'Labor Day', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-05-27', 'Eid’l Adha (Feast of Sacrifice)', 'Proclamation No. 1264, s. 2026', $eidAdha2026],
            ['2026-06-12', 'Independence Day', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-08-31', 'National Heroes Day', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-11-30', 'Bonifacio Day', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-12-25', 'Christmas Day', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2026-12-30', 'Rizal Day', 'Proclamation No. 1006, s. 2025', $annual2026],
            ['2027-01-01', "New Year's Day", 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-03-25', 'Maundy Thursday', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-03-26', 'Good Friday', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-04-09', 'Araw ng Kagitingan', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-05-01', 'Labor Day', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-06-12', 'Independence Day', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-08-30', 'National Heroes Day', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-11-30', 'Bonifacio Day', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-12-25', 'Christmas Day', 'Proclamation No. 1427, s. 2026', $annual2027],
            ['2027-12-30', 'Rizal Day', 'Proclamation No. 1427, s. 2026', $annual2027],
        ];

        // source_hash stores a digest of the normalized locally verified rows,
        // not a hash of a fetched webpage or PDF binary.
        $digests = [];
        foreach ($rows as [$date, $name, $reference, $url]) {
            $digests[$url][] = [$date, $name, 'regular', $reference];
        }
        foreach ($digests as $url => $sourceRows) {
            $digests[$url] = hash('sha256', json_encode($sourceRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        DB::transaction(function () use ($rows, $digests) {
            $now = now('Asia/Manila');
            foreach ($rows as [$date, $name, $reference, $url]) {
                $existing = DB::table('philippine_national_holidays')->where('holiday_date', $date)->first();
                if ($existing) {
                    if ($existing->name !== $name || $existing->classification !== 'regular' || $existing->proclamation_reference !== $reference) {
                        throw new RuntimeException("A conflicting verified holiday record already exists for {$date}; no records were overwritten.");
                    }
                    continue;
                }

                DB::table('philippine_national_holidays')->insert([
                    'holiday_date' => $date,
                    'name' => $name,
                    'classification' => 'regular',
                    'proclamation_reference' => $reference,
                    'source_url' => $url,
                    'source_hash' => $digests[$url],
                    'verified_at' => $now,
                    'active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Verified holiday provenance is retained. Do not delete calendar records.
    }
};
