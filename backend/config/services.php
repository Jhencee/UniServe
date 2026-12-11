<?php

return [
    'uniserve' => [
        'login_url' => env('UNISERVE_LOGIN_URL', 'https://oss.uniserve.vercel.app/Landing/landing.html'),
    ],
    // Default-off deployment flag retained for future authorized activation.
    'appointment_lifecycle_integration' => filter_var(env('APPOINTMENT_LIFECYCLE_INTEGRATION', false), FILTER_VALIDATE_BOOLEAN),
    // Test-only institutional records; the backend enforces APP_ENV=local.
    'arta_local_mock_data' => filter_var(env('ARTA_LOCAL_MOCK_DATA', false), FILTER_VALIDATE_BOOLEAN),
    // Select a registered operational or officially confirmed counting policy.
    // The default enables documented office-based operational monitoring only.
    'arta_counting_policy_version' => env('ARTA_COUNTING_POLICY_VERSION', 'office-calendar-operational-v1'),
    // Operational reminder threshold in working minutes; not an ARTA policy.
    'arta_reminder_working_minutes' => (int) env('ARTA_REMINDER_WORKING_MINUTES', 480),
    'turnstile' => [
        'enabled' => env('TURNSTILE_ENABLED', false),
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'hostnames' => array_filter(array_map('trim', explode(',', env('TURNSTILE_HOSTNAMES', '')))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
