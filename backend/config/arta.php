<?php

return [
    /*
     * Counting policies are versioned snapshots. Operational office rules are
     * explicitly separate from officially confirmed ARTA interpretations.
     */
    'counting_policies' => [
        'office-calendar-operational-v1' => [
            'version' => 'office-calendar-operational-v1',
            'type' => 'operational',
            'documented' => true,
            'documentation' => 'UniServe office-based operational convention for deadline monitoring. It is not an officially confirmed ARTA counting interpretation and does not establish statutory compliance.',
            'rules' => [
                'receipt_day' => 'exclude',
                'after_hours_receipt' => 'next_working_interval',
                'processing_intervals' => 'configured_working_intervals',
                'breaks' => 'exclude_configured_breaks',
                'closed_days' => 'exclude_calendar_closed_days',
                'compound_order' => 'working_days_then_hours_then_minutes',
                'processing_start' => 'complete_requirements_and_applicable_payment_received',
            ],
            'deadlineCalculationVersion' => 5,
        ],
    ],
];
