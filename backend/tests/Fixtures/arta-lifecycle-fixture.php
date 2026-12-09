<?php

/**
 * Synthetic values used only by automated lifecycle tests; never an institutional policy.
 */
return [
    'label' => 'SYNTHETIC TEST FIXTURE ONLY - NOT AN OFFICIAL CITIZEN CHARTER',
    'serviceStandards' => [
        [
            'key' => 'test_synthetic_clearance',
            'label' => '[TEST] Sample Clearance',
            'arta' => [
                'classification' => 'Simple',
                'processingTime' => 2,
                'processingUnit' => 'Working Days',
                'charterReference' => 'Synthetic test fixture standard; not an official Charter reference',
                'effectiveDate' => '2026-01-01',
                'standardsVerified' => true,
                'standardsVerifiedAt' => '2026-01-01T00:00:00+08:00',
                'paymentRequirement' => 'not_required',
                'fees' => 'Synthetic test fixture; no actual fee',
                'procedures' => 'Synthetic test fixture procedure',
                'personnel' => 'Synthetic test fixture role',
                'extensionEligibility' => [
                    'eligible' => true,
                    'verified' => true,
                    'charterReference' => 'Synthetic test fixture extension standard; not official',
                    'approvalReference' => 'Synthetic test approval reference only',
                    'effectiveDate' => '2026-01-01',
                    'noticeMethod' => 'signed',
                    'recordedBy' => 'Synthetic test fixture fixture',
                    'recordedAt' => '2026-01-01T00:00:00+08:00',
                ],
            ],
            'requirements' => ['Synthetic sample identity document'],
        ],
    ],
    'countingPolicy' => [
        'version' => 'arta-counting-test-synthetic-v1',
        'syntheticFixture' => true,
        'verified' => true,
        'verificationStatus' => 'synthetic_test_only',
        'reference' => 'Synthetic test fixture rule; not an institutional or legal interpretation',
        'startRule' => 'latest_complete_receipt_and_payment',
        'outsideHours' => 'next_working_interval',
        'workingDayRule' => 'receipt_day_inclusive_end_of_day',
        'timeUnitRule' => 'working_minutes',
        'periodLimitVerified' => true,
        'suspensionRule' => 'pause_working_time_within_recorded_intervals',
        'calendarVersions' => [[
            'effectiveDate' => '2026-01-01', 'verified' => true, 'timezone' => 'Asia/Manila',
            'weekly' => [
                ['open' => false, 'start' => null, 'end' => null],
                ['open' => true, 'start' => '09:00', 'end' => '17:00'],
                ['open' => true, 'start' => '09:00', 'end' => '17:00'],
                ['open' => true, 'start' => '09:00', 'end' => '17:00'],
                ['open' => true, 'start' => '09:00', 'end' => '17:00'],
                ['open' => true, 'start' => '09:00', 'end' => '17:00'],
                ['open' => false, 'start' => null, 'end' => null],
            ],
            'breaks' => [['start' => '12:00', 'end' => '13:00']], 'days' => [],
        ]],
    ],
];

