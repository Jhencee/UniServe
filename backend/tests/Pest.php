<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Configure automatic intake capacity the way an operator would through the Super Admin settings.
 * Walk-in intake is refused while this is missing (NOT CONFIGURED), so tests that register walk-ins call this
 * in their setup. The defaults (one counter, 10-minute service, appointments served at the same counters)
 * reproduce the values the capacity code assumed before these settings were configurable.
 */
/** For tests that build a minimal schema by hand: the settings row and the intake capacity table. */
function installIntakeCapacitySchema(): void
{
    if (! \Illuminate\Support\Facades\Schema::hasTable('shared_system_settings')) {
        \Illuminate\Support\Facades\Schema::create('shared_system_settings', function (\Illuminate\Database\Schema\Blueprint $t) { $t->integer('id')->primary(); $t->json('payload'); $t->unsignedInteger('revision')->default(0); });
        \Illuminate\Support\Facades\DB::table('shared_system_settings')->insert(['id' => 1, 'payload' => json_encode(['maintenanceMode' => false]), 'revision' => 0]);
    }
    (require database_path('migrations/2026_12_16_000002_automatic_intake_capacity.php'))->up();
}

function configureIntakeCapacity(array $overrides = []): void
{
    $row = \Illuminate\Support\Facades\DB::table('shared_system_settings')->where('id', 1)->first();
    $payload = json_decode($row->payload ?? '{}', true) ?? [];
    $payload['intakeCapacity'] = array_merge([
        'appointmentSlotMinutes' => 30, 'appointmentsPerSlot' => 1, 'walkInCutoffMinutes' => 30, 'walkInBufferMinutes' => 15, 'appointmentBookingPaused' => false,
    ], $payload['intakeCapacity'] ?? [], ['walkInCounters' => 1, 'walkInServiceMinutes' => 10, 'appointmentCounterMode' => 'shared'], $overrides);
    \Illuminate\Support\Facades\DB::table('shared_system_settings')->where('id', 1)->update(['payload' => json_encode($payload)]);
}

/**
 * Reproduce Wasmer's production PHP, whose iconv rejects "//TRANSLIT" targets with
 * "iconv(): Wrong encoding ... is not allowed". Unqualified iconv() calls inside
 * App\Support resolve to this stand-in; other conversions use the real function.
 */
function simulateWasmerIconv(): void
{
    if (function_exists('App\Support\iconv')) return;
    eval('namespace App\Support; function iconv(string $from, string $to, string $value): string|false {
        if (str_contains(strtoupper($to), "//TRANSLIT")) { trigger_error("iconv(): Wrong encoding, conversion from \"$from\" to \"$to\" is not allowed", E_USER_WARNING); return false; }
        return \iconv($from, $to, $value);
    }');
}
