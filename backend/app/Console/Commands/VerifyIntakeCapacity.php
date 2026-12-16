<?php
namespace App\Console\Commands;

use App\Support\{DailyCapacity, IntakeCapacity};
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only check after deploying automatic intake capacity: shows the stored configuration, the preserved
 * standing limits and today's calculated capacity, and fails when walk-in capacity is not configured.
 */
class VerifyIntakeCapacity extends Command
{
    protected $signature = 'capacity:verify {--date= : Operating day to report (Y-m-d, Asia/Manila); defaults to today}';
    protected $description = 'Report the automatic intake capacity configuration and preserved limits (changes nothing)';

    public function handle(): int
    {
        if (! Schema::hasTable('intake_capacity_days')) {
            $this->error('The automatic intake capacity migration has not run.');
            return self::FAILURE;
        }
        $date = $this->option('date') ?: CarbonImmutable::now('Asia/Manila')->toDateString();
        $config = IntakeCapacity::config();
        $limits = DailyCapacity::limits();
        $show = static fn ($value) => $value === null ? 'NOT CONFIGURED' : (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value);

        $this->line('Configuration');
        foreach ($config as $key => $value) $this->line('  '.$key.': '.$show($value));
        $this->line('Preserved standing limits');
        $this->line('  Standing walk-in limit: '.($limits['walkIn'] ?? 'none'));
        $this->line('  Standing appointment limit: '.($limits['appointment'] ?? 'none'));

        $walkIn = IntakeCapacity::walkIn($date);
        $appointment = IntakeCapacity::appointment($date);
        $this->line('Capacity on '.$date);
        $this->line('  Walk-ins: '.($walkIn['configured'] ? "calculated {$walkIn['calculated']}, limit {$walkIn['limit']}, registered {$walkIn['registered']}" : 'NOT CONFIGURED (missing: '.implode(', ', $walkIn['missing']).')'));
        $this->line('  Appointments: '.($appointment['configured'] ? "calculated {$appointment['calculated']}, limit {$appointment['limit']}, booked {$appointment['booked']}" : 'NOT CONFIGURED (missing: '.implode(', ', $appointment['missing']).')'));

        if (! $walkIn['configured']) {
            $this->warn('Walk-in registration is refused until the Super Admin saves the capacity configuration.');
        }
        return self::SUCCESS;
    }
}
