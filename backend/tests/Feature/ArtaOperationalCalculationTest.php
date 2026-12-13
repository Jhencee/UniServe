<?php
use App\Support\ArtaCountingPolicy;
use App\Support\ArtaDeadlineCalculator;
use App\Support\ArtaReadiness;

/**
 * Exercises the registered office operational policy (office-calendar-operational-v1) that production uses.
 * Calendar values are synthetic: Mon-Fri 09:00-17:00 with a 12:00-13:00 break. 2026-10-12 is a Monday.
 */
function operationalCalculationInput(array $duration, string $receivedAt = '2026-10-12T10:00:00+08:00', array $days = [], string $classification = 'Simple'): array
{
    config(['services.arta_counting_policy_version' => 'office-calendar-operational-v1', 'services.arta_local_mock_data' => false]);
    $closed = ['open' => false, 'start' => null, 'end' => null];
    $work = ['open' => true, 'start' => '09:00', 'end' => '17:00'];
    $components = array_merge(['workingDays' => 0, 'hours' => 0, 'minutes' => 0], $duration);
    [$time, $unit] = \App\Support\ArtaDuration::legacyPair($components);
    return [
        'service' => ['classification' => $classification, 'processingDuration' => $components, 'processingTime' => $time, 'processingUnit' => $unit, 'paymentRequirement' => 'not_required'],
        'policy' => ArtaCountingPolicy::transactionSnapshot(),
        'evidenceStatus' => 'verified',
        'requirementsReceivedAt' => $receivedAt,
        'asOf' => '2026-10-12T10:30:00+08:00',
        'calendarVersions' => [['effectiveDate' => '2026-01-01', 'verified' => true, 'verificationSource' => 'official', 'timezone' => 'Asia/Manila',
            'weekly' => [$closed, $work, $work, $work, $work, $work, $closed], 'breaks' => [['start' => '12:00', 'end' => '13:00']], 'days' => $days]],
    ];
}

it('captures the documented operational policy, not an official ARTA interpretation', function () {
    $policy = operationalCalculationInput(['workingDays' => 1])['policy'];
    expect($policy['policyActivation'])->toBe('operational')
        ->and($policy['officiallyConfirmed'])->toBeFalse()
        ->and($policy['hourMinuteStatutoryComparison'])->toBe('not_supported');
});

it('excludes the receipt date and counts whole working days to the close of the last day', function () {
    $result = ArtaDeadlineCalculator::calculate(operationalCalculationInput(['workingDays' => 2]));
    expect($result['status'])->toBe('calculated')
        ->and($result['deadline'])->toBe('2026-10-14T17:00:00+08:00')
        ->and($result['countingPolicyScope'])->toBe('operational');
});

it('skips configured holidays and closures', function () {
    $result = ArtaDeadlineCalculator::calculate(operationalCalculationInput(['workingDays' => 2], days: ['2026-10-13' => ['type' => 'holiday'], '2026-10-14' => ['type' => 'closed']]));
    expect($result['deadline'])->toBe('2026-10-16T17:00:00+08:00');
});

it('uses special office hours on an exception date', function () {
    $result = ArtaDeadlineCalculator::calculate(operationalCalculationInput(['workingDays' => 1], days: ['2026-10-13' => ['type' => 'special', 'start' => '09:00', 'end' => '12:00']]));
    expect($result['deadline'])->toBe('2026-10-13T12:00:00+08:00');
});

it('accrues hour periods only inside working intervals and excludes the break', function () {
    $input = operationalCalculationInput(['hours' => 2], '2026-10-12T11:30:00+08:00');
    $input['asOf'] = '2026-10-12T11:45:00+08:00';
    $result = ArtaDeadlineCalculator::calculate($input);
    expect($result['deadline'])->toBe('2026-10-12T14:30:00+08:00');
});

it('starts an after-hours receipt at the next working interval', function () {
    $input = operationalCalculationInput(['minutes' => 90], '2026-10-12T18:00:00+08:00');
    $input['asOf'] = '2026-10-12T18:30:00+08:00';
    $result = ArtaDeadlineCalculator::calculate($input);
    expect($result['processingStart'])->toBe('2026-10-13T09:00:00+08:00')
        ->and($result['deadline'])->toBe('2026-10-13T10:30:00+08:00');
});

it('applies compound durations as working days, then hours, then minutes', function () {
    $result = ArtaDeadlineCalculator::calculate(operationalCalculationInput(['workingDays' => 1, 'hours' => 2, 'minutes' => 30]));
    // Day 1 closes Tue 17:00; 2h30 more starts Wed 09:00 and crosses no break.
    expect($result['deadline'])->toBe('2026-10-14T11:30:00+08:00')
        ->and($result['statutoryLimitAssessment']['status'])->toBe('not_assessed');
});

it('reports completion within and beyond the prescribed period from actual timestamps', function () {
    $input = operationalCalculationInput(['workingDays' => 1]);
    $input['asOf'] = '2026-10-15T10:00:00+08:00';
    $input['completedAt'] = '2026-10-13T16:00:00+08:00';
    expect(ArtaDeadlineCalculator::calculate($input)['overdue'])->toBeFalse();
    $input['completedAt'] = '2026-10-14T09:30:00+08:00';
    $late = ArtaDeadlineCalculator::calculate($input);
    expect($late['overdue'])->toBeTrue()->and($late['overdueWorkingSeconds'])->toBe(1800);
});

it('starts a payment-required period at the later of complete receipt and payment receipt', function () {
    $input = operationalCalculationInput(['workingDays' => 1]);
    $input['service']['paymentRequirement'] = 'required';
    unset($input['paymentReceivedAt']);
    expect(ArtaDeadlineCalculator::calculate($input)['status'])->toBe('unavailable');
    $input['paymentReceivedAt'] = '2026-10-13T10:00:00+08:00';
    $input['asOf'] = '2026-10-13T11:00:00+08:00';
    expect(ArtaDeadlineCalculator::calculate($input)['deadline'])->toBe('2026-10-14T17:00:00+08:00');
});

it('refuses a deadline without complete-requirements receipt evidence', function () {
    $input = operationalCalculationInput(['workingDays' => 1]);
    unset($input['requirementsReceivedAt']);
    expect(ArtaDeadlineCalculator::calculate($input)['status'])->toBe('unavailable');
});

it('assesses statutory limits by classification without converting units', function (string $classification, array $duration, string $expected) {
    expect(ArtaReadiness::statutoryLimitStatus($classification, $duration)['assessment'])->toBe($expected);
})->with([
    'Simple at limit' => ['Simple', ['workingDays' => 3], 'within_limit'],
    'Simple above limit' => ['Simple', ['workingDays' => 4], 'exceeds_cap'],
    'Complex at limit' => ['Complex', ['workingDays' => 7], 'within_limit'],
    'Complex above limit' => ['Complex', ['workingDays' => 8], 'exceeds_cap'],
    'Highly Technical within 20 is within the maximum' => ['Highly Technical', ['workingDays' => 20], 'within_limit'],
    'Highly Technical above 20' => ['Highly Technical', ['workingDays' => 21], 'exceeds_cap'],
    'compound duration cannot hide an over-limit working-day component' => ['Simple', ['workingDays' => 4, 'hours' => 1], 'exceeds_cap'],
    'hours are not converted' => ['Simple', ['hours' => 4], 'not_assessed'],
    'minutes are not converted' => ['Complex', ['minutes' => 45], 'not_assessed'],
    'compound is not compared' => ['Simple', ['workingDays' => 1, 'hours' => 2], 'not_assessed'],
]);

it('keeps Highly Technical deadline and ARTA assessment aligned with its saved 20-day maximum', function () {
    $input = operationalCalculationInput(['workingDays' => 20], classification: 'Highly Technical');
    $result = ArtaDeadlineCalculator::calculate($input);
    expect($result['status'])->toBe('calculated')
        ->and($result['statutoryLimitAssessment']['status'])->toBe('within_limit')
        ->and(ArtaReadiness::statutoryAssessmentForService('Highly Technical', ['workingDays' => 20]))
            ->toMatchArray(['status' => 'within_limit', 'maximumWorkingDays' => 20]);
});

it('never treats a calculated operational deadline as statutory compliance for hour periods', function () {
    $result = ArtaDeadlineCalculator::calculate(operationalCalculationInput(['hours' => 2]));
    expect($result['status'])->toBe('calculated')
        ->and($result['statutoryLimitAssessment']['status'])->toBe('not_assessed');
});

it('calculates a working-day extension only for a positive whole working-day period', function () {
    $input = operationalCalculationInput(['workingDays' => 2]);
    $base = ArtaDeadlineCalculator::calculate($input)['deadline'];
    $extension = ArtaDeadlineCalculator::extension($input, $base);
    expect($extension['status'])->toBe('calculated')->and($extension['deadline'])->toBe('2026-10-16T17:00:00+08:00');
    $hours = operationalCalculationInput(['hours' => 2]);
    expect(ArtaDeadlineCalculator::extension($hours, '2026-10-12T14:30:00+08:00')['status'])->toBe('unavailable');
});
