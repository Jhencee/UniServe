<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Readiness separates code-managed law from institution-supplied records. */
final class ArtaReadiness
{
    public const STATUTORY_LIMITS = ArtaCountingPolicy::STATUTORY_LIMITS;

    public static function isLocalMockMode(): bool
    {
        try {
            return app()->environment('local') && config('services.arta_local_mock_data', false) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function assessment(?string $date = null): array
    {
        $date = self::validDate($date) ? $date : CarbonImmutable::now('Asia/Manila')->toDateString();
        $mock = self::isLocalMockMode();
        $settingsPayload = Schema::hasTable('shared_system_settings')
            ? json_decode(DB::table('shared_system_settings')->where('id', 1)->value('payload') ?? '{}', true)
            : [];
        $settings = is_array($settingsPayload) ? $settingsPayload : [];
        $charter = is_array($settings['citizensCharter'] ?? null) ? $settings['citizensCharter'] : [];
        $charterStatus = self::charterStatus($charter, $date);

        $regulatory = self::regulatoryImplementationStatus();
        $activeCountingPolicy = ArtaCountingPolicy::activationStatus();
        $statutoryLimits = self::statutoryLimitStatus();
        $calendarPayload = Schema::hasTable('office_calendar')
            ? json_decode(DB::table('office_calendar')->where('id', 1)->value('payload') ?? '{}', true)
            : [];
        $calendar = is_array($calendarPayload) ? $calendarPayload : [];
        $rawCalendarVersions = $calendar['artaCalendars'] ?? [];
        $calendarWellFormed = is_array($rawCalendarVersions) && !array_filter($rawCalendarVersions, fn($version) => !is_array($version));
        $calendarVersions = $calendarWellFormed ? PhilippineHolidayCalendar::applyToArtaVersions($rawCalendarVersions) : [];
        $calendarStatus = $calendarWellFormed
            ? self::calendarStatus($calendarVersions, $date)
            : self::notReady('The applicable ARTA Working Calendar needs review.');

        $institutional = [
            'ready' => $charterStatus['ready'] && $calendarStatus['ready'],
            'localTestReady' => $mock && $charterStatus['localTestReady'] && $calendarStatus['localTestReady'],
            'mock' => $mock,
            'reason' => $mock ? 'Local mock institutional data is not official approval.' : null,
        ];
        $systemChecks = [
            'citizensCharter' => $charterStatus,
            'workingCalendar' => $calendarStatus,
            'regulatoryImplementation' => $regulatory,
            'countingPolicy' => $activeCountingPolicy,
            // This is intentionally independent from counting-policy readiness.
            'statutoryLimit' => $statutoryLimits,
            // Applicable only to a service stated in hours or minutes.
            'timeUnitLimit' => self::timeUnitLimitStatus(),
            'institutionalConfiguration' => $institutional,
        ];
        $services = [];
        if (Schema::hasTable('service_catalog')) {
            // Wasmer's production database can exhaust its small sort buffer
            // when ordering rows that include the JSON payload. Keep the
            // alphabetical response order, but sort the small catalog in PHP
            // so a readiness request does not depend on MySQL sort memory.
            $serviceRows = DB::table('service_catalog')->get(['key', 'label', 'payload'])
                ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($serviceRows as $row) {
                $service = json_decode($row->payload ?? '{}', true) ?: [];
                $services[$row->key] = self::serviceStatus($service, $charterStatus, $calendarStatus, $date);
                $services[$row->key]['label'] = $row->label;
            }
        }
        // Keep the legacy system summary conservative. The service-level
        // capability matrix is authoritative for which action can proceed.
        $systemReady = $regulatory['ready'] && $institutional['ready'];
        $systemLocalTestReady = $regulatory['ready'] && $institutional['localTestReady'];
        foreach ($services as $serviceStatus) foreach ($serviceStatus['capabilities'] ?? [] as $capability) {
            if (($capability['ready'] ?? false) !== true) $systemReady = false;
            if (($capability['ready'] ?? false) !== true && ($capability['localTestReady'] ?? false) !== true) $systemLocalTestReady = false;
        }

        $authorityColumns = Schema::hasTable('staff_users')
            && Schema::hasColumn('staff_users', 'arta_immediate_supervisor')
            && Schema::hasColumn('staff_users', 'arta_agency_head')
            && Schema::hasColumn('staff_users', 'arta_authority_designation')
            && Schema::hasColumn('staff_users', 'arta_authority_reference');
        $activeStaff = $authorityColumns ? DB::table('staff_users')->where('is_active', true) : null;
        $supervisorReady = $activeStaff && (clone $activeStaff)->where('arta_immediate_supervisor', true)
            ->whereNotNull('arta_authority_designation')->where('arta_authority_designation', '<>', '')
            ->whereNotNull('arta_authority_reference')->where('arta_authority_reference', '<>', '')->exists();
        $agencyHeadReady = $activeStaff && (clone $activeStaff)->where('arta_agency_head', true)
            ->whereNotNull('arta_authority_designation')->where('arta_authority_designation', '<>', '')
            ->whereNotNull('arta_authority_reference')->where('arta_authority_reference', '<>', '')->exists();
        $authority = static fn($ready, $reason) => [
            'ready' => (bool)$ready && !$mock,
            'localTestReady' => (bool)$ready && $mock,
            'mock' => $mock && (bool)$ready,
            'verificationStatus' => $mock && $ready ? 'local_test_only' : ($ready ? 'recorded_designation' : 'not_designated'),
            'reason' => $ready ? null : $reason,
        ];

        return [
            'asOf' => $date,
            'system' => [
                'ready' => $systemReady,
                'localTestReady' => $systemLocalTestReady,
                'mock' => $mock,
                'checks' => $systemChecks,
            ],
            'services' => $services,
            // Authority readiness applies only to the corresponding action.
            'actions' => [
                'disapproval' => $authority($supervisorReady, 'An authorized immediate supervisor has not been designated.'),
                'suspension' => $authority($agencyHeadReady, 'An authorized agency head has not been designated.'),
            ],
        ];
    }

    public static function regulatoryImplementationStatus(): array
    {
        $policy = ArtaCountingPolicy::snapshot();
        $ready = ArtaCountingPolicy::supports($policy);
        return [
            'ready' => $ready,
            'reason' => $ready ? null : 'The code-managed RA 11032 rule set needs maintenance review.',
            'version' => $policy['version'],
            'references' => $policy['references'],
        ];
    }

    public static function statutoryLimitStatus(?string $classification = null, mixed $duration = null, ?string $unit = null): array
    {
        if ($classification === null && $duration === null && $unit === null) {
            $ready = ArtaCountingPolicy::supports(ArtaCountingPolicy::snapshot());
            return ['ready' => $ready, 'reason' => $ready ? null : 'The 3/7/20 working-day limits need maintenance review.', 'limits' => self::STATUTORY_LIMITS];
        }
        if (!isset(self::STATUTORY_LIMITS[$classification])) {
            return self::notReady('A classification and prescribed processing period are required.');
        }
        $maximum = self::STATUTORY_LIMITS[$classification];
        if (is_array($duration)) {
            $components = ArtaDuration::normalize($duration);
            if ($components === null || !ArtaDuration::isPositive($components)) return self::notReady('A positive processing duration is required.');
            if (!ArtaDuration::isSingleUnit($components)) return ['ready' => false, 'reason' => 'Compound duration limits cannot be assessed until an official comparison rule is confirmed.', 'maximumWorkingDays' => $maximum, 'comparison' => 'not_assessed', 'assessment' => 'not_assessed'];
            if ($components['workingDays'] > 0 && $components['workingDays'] <= $maximum && $classification === 'Highly Technical') return ['ready' => false, 'reason' => 'The agency-prescribed Highly Technical limit may be shorter than 20 working days and has not been verified.', 'maximumWorkingDays' => $maximum, 'comparison' => 'not_assessed', 'assessment' => 'not_assessed'];
            if ($components['workingDays'] > 0 && $components['workingDays'] <= $maximum) return ['ready' => true, 'reason' => null, 'maximumWorkingDays' => $maximum, 'comparison' => 'within_statutory_limit', 'assessment' => 'within_limit'];
            if ($components['workingDays'] > $maximum) return ['ready' => false, 'reason' => "The prescribed period exceeds the {$maximum} working-day limit for {$classification} services.", 'maximumWorkingDays' => $maximum, 'comparison' => 'exceeds_statutory_limit', 'assessment' => 'exceeds_cap'];
            return ['ready' => false, 'reason' => 'Hour and minute periods cannot be compared with the working-day limit until an official rule is confirmed.', 'maximumWorkingDays' => $maximum, 'comparison' => 'not_assessed', 'assessment' => 'not_assessed'];
        }
        if (!is_int($duration) || $duration < 1 || !in_array($unit, ['Working Days', 'Hours', 'Minutes'], true)) {
            return self::notReady('A classification and prescribed processing period are required.');
        }
        if ($unit === 'Working Days' && $duration > $maximum) return ['ready' => false, 'reason' => "The prescribed period exceeds the {$maximum} working-day limit for {$classification} services.", 'maximumWorkingDays' => $maximum, 'comparison' => 'exceeds_statutory_limit', 'assessment' => 'exceeds_cap'];
        if ($unit === 'Working Days' && $classification === 'Highly Technical') return ['ready' => false, 'reason' => 'The agency-prescribed Highly Technical limit may be shorter than 20 working days and has not been verified.', 'maximumWorkingDays' => $maximum, 'comparison' => 'not_assessed', 'assessment' => 'not_assessed'];
        if ($unit === 'Working Days') return ['ready' => true, 'reason' => null, 'maximumWorkingDays' => $maximum, 'comparison' => 'within_statutory_limit', 'assessment' => 'within_limit'];
        return ['ready' => false, 'reason' => 'Hour and minute periods cannot be compared with the working-day limit until an official rule is confirmed.', 'maximumWorkingDays' => $maximum, 'comparison' => 'not_assessed', 'assessment' => 'not_assessed'];
    }

    /** Assess a Charter duration without depending on a receipt timestamp or calculated deadline. */
    public static function statutoryAssessmentForService(?string $classification, mixed $duration): array
    {
        $status = self::statutoryLimitStatus($classification, $duration);
        $assessment = $status['assessment'] ?? 'not_assessed';
        if ($assessment === 'within_limit') return ['status'=>'within_limit','basis'=>'prescribed_working_days','maximumWorkingDays'=>$status['maximumWorkingDays'],'scope'=>'statutory_rule'];
        if ($assessment === 'exceeds_cap') return ['status'=>'exceeds_cap','basis'=>'prescribed_working_days','maximumWorkingDays'=>$status['maximumWorkingDays'],'scope'=>'statutory_rule','reason'=>$status['reason'] ?? 'The prescribed period exceeds the statutory working-day limit.'];
        return ['status'=>'not_assessed','basis'=>'unresolved_policy','maximumWorkingDays'=>$status['maximumWorkingDays'] ?? (self::STATUTORY_LIMITS[$classification] ?? null),'scope'=>'unresolved','reason'=>$status['reason'] ?? 'The statutory limit has not been assessed.'];
    }

    /** Service-duration capabilities; each policy rule is required only by the unit that uses it. */
    public static function serviceCapabilities(array $service, array $charterStatus, array $calendarStatus, bool $serviceVerified = false): array
    {
        $a = is_array($service['arta'] ?? null) ? $service['arta'] : [];
        $duration = ArtaDuration::normalize($a['processingDuration'] ?? null, $a['processingTime'] ?? null, $a['processingUnit'] ?? null);
        $class = $a['classification'] ?? null;
        $recorded = ($a['standardsVerified'] ?? false) === true && !empty($a['standardsVerifiedAt'])
            && is_string($a['charterReference'] ?? null) && mb_strlen(trim($a['charterReference'])) >= 10
            && self::validDate($a['effectiveDate'] ?? null) && $a['effectiveDate'] <= CarbonImmutable::now('Asia/Manila')->toDateString();
        $charterReady = $serviceVerified && $recorded && $charterStatus['ready']
            && self::charterSnapshotMatches($a['charterDocumentSnapshot'] ?? null, $charterStatus['document'] ?? null);
        $limit = $duration ? self::statutoryLimitStatus($class, $duration) : self::notReady('A verified processing period is required.');
        $policy = ArtaCountingPolicy::transactionSnapshot();
        $profile = ArtaCountingPolicy::calculationProfile($policy, false, (int)($policy['deadlineCalculationVersion'] ?? 1));
        $units = $duration ? array_keys(array_filter($duration, fn($value) => $value > 0)) : [];
        $isCompound = count($units) > 1;
        $workingDayRule = !$isCompound && $units === ['workingDays'];
        $hourMinuteRule = !$isCompound && (in_array('hours', $units, true) || in_array('minutes', $units, true));
        $operationalCompoundReady = $isCompound && $profile && ($profile['assessmentScope'] ?? null) === 'operational'
            && ($profile['durationOrder'] ?? null) === 'working_days_then_hours_then_minutes';
        $deadlineRuleReady = (!$isCompound || $operationalCompoundReady) && $profile && ($profile['afterHoursRule'] ?? null) === 'next_working_interval'
            && ($workingDayRule ? in_array($profile['receiptDayRule'] ?? null, ['include_receipt_date','exclude_receipt_date'], true)
                : ($hourMinuteRule ? in_array($profile['breakTreatment'] ?? null, ['include_configured_breaks','exclude_configured_breaks'], true) : $operationalCompoundReady));
        $durationLabel = $isCompound ? 'compound durations' : ($workingDayRule ? 'working-day periods' : 'hour and minute periods');
        $deadlineReason = $isCompound && !$operationalCompoundReady ? 'Compound deadlines need an officially confirmed rule for combining the stated units.'
            : (!$profile ? 'The counting rules needed for '.$durationLabel.' are not activated.'
                : (!$deadlineRuleReady ? 'A counting rule needed for '.$durationLabel.' is unavailable.'
                    : (!$calendarStatus['ready'] ? ($calendarStatus['reason'] ?? 'The Working Calendar needs verification.') : null)));
        $serviceApplicable = $charterReady && $duration !== null && ArtaDuration::isPositive($duration) && isset(self::STATUTORY_LIMITS[$class]);
        $deadlineReady = $serviceApplicable && $deadlineRuleReady && $calendarStatus['ready'];
        $eligibility = is_array($a['extensionEligibility'] ?? null) ? $a['extensionEligibility'] : [];
        $extensionEligibleFlag = ($eligibility['eligible'] ?? false) === true;
        $extensionEligibilityVerified = ($eligibility['verified'] ?? false) === true
            && is_string($eligibility['charterReference'] ?? null) && mb_strlen(trim($eligibility['charterReference'])) >= 10
            && is_string($eligibility['approvalReference'] ?? null) && mb_strlen(trim($eligibility['approvalReference'])) >= 8
            && self::validDate($eligibility['effectiveDate'] ?? null) && $eligibility['effectiveDate'] <= CarbonImmutable::now('Asia/Manila')->toDateString()
            && ($extensionEligibleFlag ? in_array($eligibility['noticeMethod'] ?? null, ['signed','alternative'], true) : ($eligibility['ineligibleConfirmed'] ?? false) === true);
        $extensionEligible = $extensionEligibilityVerified && $extensionEligibleFlag;
        $extensionRuleReady = $profile && ($profile['afterHoursRule'] ?? null) === 'next_working_interval';
        $extensionApplicable = $extensionEligibilityVerified && $extensionEligible;
        $extensionDurationConfigured = $duration !== null && ArtaDuration::isPositive($duration);
        $extensionReady = $extensionEligibilityVerified && (!$extensionEligible || ($workingDayRule && $extensionRuleReady && $calendarStatus['ready']));
        $limitAssessment = $limit['assessment'] ?? 'not_assessed';
        $limitReady = in_array($limitAssessment, ['within_limit','exceeds_cap'], true);
        $deadlineStatus = !$serviceApplicable ? 'not_configured' : ($deadlineReady ? 'ready' : ((!$profile || !$deadlineRuleReady) ? 'pending_policy' : 'unavailable'));
        $limitStatus = !$serviceApplicable ? 'not_configured' : ($limitReady ? $limitAssessment : ($isCompound || $hourMinuteRule ? 'not_assessed' : 'pending_policy'));
        return [
            'citizensCharter' => ['ready' => $charterReady, 'status' => $charterReady ? 'verified' : 'not_configured', 'reason' => $charterReady ? null : 'Verify the service standard against the current Citizen’s Charter.'],
            'prescribedDeadline' => ['applicable' => $serviceApplicable, 'ready' => $deadlineReady, 'status' => $deadlineStatus, 'policyScope' => $profile['assessmentScope'] ?? null, 'reason' => $deadlineReady ? null : ($deadlineReason ?? 'The service standard is not verified.')],
            'statutoryLimit' => ['applicable' => $serviceApplicable, 'ready' => $limitReady, 'status' => $limitStatus, 'reason' => $limitReady ? ($limit['reason'] ?? null) : ($isCompound ? 'Compound duration comparison needs official confirmation.' : ($limit['reason'] ?? 'The statutory limit has not been assessed.'))],
            'extensionEligibility' => ['applicable' => $charterReady, 'eligible' => $extensionEligible, 'ready' => $extensionEligibilityVerified, 'status' => $extensionEligibilityVerified ? ($extensionEligible ? 'eligible' : 'not_applicable') : 'not_configured', 'reason' => $extensionEligibilityVerified ? null : 'Record the verified Citizen’s Charter extension eligibility.'],
            'extensionCalculation' => ['applicable' => $extensionApplicable, 'eligible' => $extensionEligible, 'ready' => $extensionReady, 'status' => !$extensionEligibilityVerified ? 'not_configured' : (!$extensionEligible ? 'not_applicable' : (!$extensionDurationConfigured ? 'not_configured' : ($extensionReady ? 'ready' : 'pending_policy'))), 'reason' => !$extensionEligibilityVerified ? 'Verify whether the Citizen’s Charter allows an extension.' : (!$extensionEligible ? 'The Citizen’s Charter does not allow an extension for this service.' : (!$extensionDurationConfigured ? 'Record a positive prescribed processing duration before assessing extension calculation.' : ($extensionReady ? null : 'Extension calculation needs confirmed working-day counting rules.')))],
        ];
    }

    public static function timeUnitLimitStatus(): array
    {
        $activation = ArtaCountingPolicy::activationStatus();
        if ($activation['localTestReady']) return [
            'ready' => false,
            'localTestReady' => true,
            'mock' => true,
            'comparison' => 'deadline_instant_against_working_day_cap',
            'reason' => 'Hour and minute periods can be calculated locally; their working-day cap comparison uses an unconfirmed local testing convention.',
        ];
        if ($activation['ready']) return [
            'ready' => ($activation['hourMinuteStatutoryComparison'] ?? null) === 'deadline_instant_against_working_day_cap',
            'localTestReady' => false,
            'mock' => false,
            'comparison' => $activation['hourMinuteStatutoryComparison'] ?? 'not_assessed',
            'reason' => ($activation['hourMinuteStatutoryComparison'] ?? null) === 'deadline_instant_against_working_day_cap' ? null : 'This active policy does not assess hour or minute periods against the working-day ceiling; prescribed deadlines can still be calculated.',
        ];
        return [
            'ready' => false,
            'localTestReady' => false,
            'mock' => false,
            'comparison' => 'not_activated',
            'reason' => 'An officially confirmed policy for comparing hour or minute deadlines with the working-day cap has not been activated.',
        ];
    }

    /** Checks a transaction's captured inputs. It never reads later settings to change its deadline. */
    public static function deadlineBlockers(array $input): array
    {
        $service = $input['service'] ?? [];
        $policy = $input['policy'] ?? null;
        $blockers = [];
        $localSnapshot = ($service['institutionalDataSource'] ?? null) === 'local_mock';
        $allowLocalMock = $localSnapshot && self::isLocalMockMode();

        if ($localSnapshot && !$allowLocalMock) $blockers[] = 'This transaction captured local mock institutional data and cannot be used outside local testing.';
        $calculationVersion = is_int($input['deadlineCalculationVersion'] ?? null) ? $input['deadlineCalculationVersion'] : 1;
        $profile = is_array($policy) ? ArtaCountingPolicy::calculationProfile($policy, $allowLocalMock, $calculationVersion) : null;
        $legacyEstablishedProfile = $profile && ($profile['version'] ?? null) === ArtaCountingPolicy::VERSION
            && ($profile['afterHoursRule'] ?? null) === 'legacy' && !empty($input['legacyDeadlineEstablished']);
        if (!$profile) {
            $blockers[] = is_array($policy) && ($policy['policyActivation'] ?? null) === 'not_activated'
                ? 'No officially confirmed counting policy is active for this transaction.'
                : 'The captured counting-policy version is unsupported or not authorized in this environment.';
        } elseif (($profile['version'] ?? null) === ArtaCountingPolicy::VERSION) {
            if (empty($input['legacyDeadlineEstablished'])) $blockers[] = 'This legacy snapshot has no previously established deadline and cannot be recalculated under a newer convention.';
            if (($service['processingUnit'] ?? null) !== 'Working Days') $blockers[] = 'This legacy snapshot does not support hour or minute deadline calculations.';
        }

        if (($service['readinessVersion'] ?? null) === 1) {
            if (($service['citizenCharterVerified'] ?? false) !== true) $blockers[] = 'The Citizen’s Charter was not verified when this visit was registered.';
            if (($service['charterDocumentMatches'] ?? false) !== true) $blockers[] = 'The service standards did not match the verified Charter when this visit was registered.';
        } elseif (($service['readinessVersion'] ?? null) >= 2) {
            if (!$allowLocalMock && ($service['citizenCharterVerified'] ?? false) !== true) $blockers[] = 'The Citizen’s Charter was not officially verified when this visit was registered.';
            if (($service['charterDocumentMatches'] ?? false) !== true) $blockers[] = 'The service standards did not match the captured Charter record.';
        }

        $classification = $service['classification'] ?? null;
        $duration = ArtaDuration::normalize($service['processingDuration'] ?? null, $service['processingTime'] ?? null, $service['processingUnit'] ?? null);
        $units = $duration ? array_keys(array_filter($duration, fn($value) => $value > 0)) : [];
        if (!$profile || (($profile['afterHoursRule'] ?? null) !== 'next_working_interval' && !$legacyEstablishedProfile)) $blockers[] = 'The active policy does not define the next working interval for after-hours receipts.';
        if ($units === ['workingDays'] && empty($input['countReceiptDateForPeriod']) && (!$profile || (!in_array($profile['receiptDayRule'] ?? null, ['include_receipt_date','exclude_receipt_date'], true) && !$legacyEstablishedProfile))) $blockers[] = 'The active policy does not define how to count the receipt date.';
        if (count($units) === 1 && in_array($units[0], ['hours','minutes'], true) && (!$profile || !in_array($profile['breakTreatment'] ?? null, ['include_configured_breaks','exclude_configured_breaks'], true))) $blockers[] = 'The active policy does not define break treatment for hour and minute periods.';
        if (count($units) > 1 && (($profile['assessmentScope'] ?? null) !== 'operational' || ($profile['durationOrder'] ?? null) !== 'working_days_then_hours_then_minutes')) $blockers[] = 'The active policy does not define compound-duration order.';

        $versions = $input['calendarVersions'] ?? $service['calendarVersions'] ?? [];
        $receipt = $input['requirementsReceivedAt'] ?? null;
        if (($service['paymentRequirement'] ?? null) === 'required' && is_string($input['paymentReceivedAt'] ?? null)) {
            try {
                $paymentAt = CarbonImmutable::parse($input['paymentReceivedAt'])->setTimezone('Asia/Manila');
                $requirementsAt = is_string($receipt) ? CarbonImmutable::parse($receipt)->setTimezone('Asia/Manila') : null;
                if (!$requirementsAt || $paymentAt > $requirementsAt) $receipt = $input['paymentReceivedAt'];
            } catch (\Throwable) {}
        }
        if (!is_string($receipt) || $receipt === '') $blockers[] = 'Complete requirements receipt evidence is unavailable.';
        if (($service['paymentRequirement'] ?? null) === 'required' && (!is_string($input['paymentReceivedAt'] ?? null) || $input['paymentReceivedAt'] === '')) {
            $blockers[] = 'Applicable payment receipt evidence is unavailable.';
        }
        $receiptDate = null;
        if (is_string($receipt) && $receipt !== '') {
            try { $receiptDate = CarbonImmutable::parse($receipt)->setTimezone('Asia/Manila')->toDateString(); } catch (\Throwable) {}
        }
        $calendarStatus = self::calendarStatus(is_array($versions) ? $versions : [], $receiptDate, $allowLocalMock);
        if (!$calendarStatus['ready'] && !$calendarStatus['localTestReady']) $blockers[] = $calendarStatus['reason'];
        $suspensions = $input['suspensionIntervals'] ?? [];
        if (!is_array($suspensions)) $blockers[] = 'Recorded suspension intervals require review.';
        elseif ($suspensions && (($policy['suspensionRule'] ?? null) !== 'qualifying_statutory_intervals_only')) $blockers[] = 'Suspension intervals require a supported regulatory rule version.';

        return array_values(array_unique(array_filter($blockers)));
    }

    public static function calendarStatus(array $versions, ?string $date = null, ?bool $allowLocalMock = null): array
    {
        $date = self::validDate($date) ? $date : CarbonImmutable::now('Asia/Manila')->toDateString();
        $allowLocalMock ??= self::isLocalMockMode();
        $effectiveDates = [];
        foreach ($versions as $version) {
            if (!is_array($version) || !self::validDate($version['effectiveDate'] ?? null) || isset($effectiveDates[$version['effectiveDate']])) return self::notReady('The applicable ARTA Working Calendar needs review.');
            $effectiveDates[$version['effectiveDate']] = true;
        }
        usort($versions, fn($a, $b) => strcmp($a['effectiveDate'] ?? '', $b['effectiveDate'] ?? ''));
        $applicable = null;
        foreach ($versions as $version) if (is_array($version) && $version['effectiveDate'] <= $date) $applicable = $version;
        if (!$applicable) return self::notReady('No ARTA Working Calendar applies to this date.');
        $mock = $allowLocalMock;
        $verificationSource = $applicable['verificationSource'] ?? null;
        if (!$mock && $verificationSource !== 'official') return self::notReady('The applicable Working Calendar requires official verification.');
        if (($applicable['verified'] ?? false) !== true && !$mock) return self::notReady('The applicable ARTA Working Calendar needs verification.');
        if (($applicable['timezone'] ?? null) !== 'Asia/Manila') return self::notReady('The applicable ARTA Working Calendar must use Asia/Manila.');
        if (!is_array($applicable['weekly'] ?? null) || count($applicable['weekly']) !== 7 || !is_array($applicable['breaks'] ?? null) || !is_array($applicable['days'] ?? null)) return self::notReady('The applicable ARTA Working Calendar is incomplete.');
        $hasOpenDay = false;
        for ($weekday = 0; $weekday < 7; $weekday++) {
            $day = $applicable['weekly'][$weekday] ?? null;
            if (!is_array($day) || !array_key_exists('open', $day)) return self::notReady('The applicable ARTA Working Calendar is incomplete.');
            if ($day['open']) {
                $hasOpenDay = true;
                if (!self::validTime($day['start'] ?? null) || !self::validTime($day['end'] ?? null) || $day['start'] >= $day['end']) return self::notReady('The applicable ARTA Working Calendar has invalid working hours.');
            }
        }
        if (!$hasOpenDay) return self::notReady('The applicable ARTA Working Calendar has no regular working hours.');
        foreach ($applicable['breaks'] as $break) if (!is_array($break) || !self::validTime($break['start'] ?? null) || !self::validTime($break['end'] ?? null) || $break['start'] >= $break['end']) return self::notReady('The applicable ARTA Working Calendar has an invalid break period.');
        foreach ($applicable['days'] as $dayDate => $override) {
            if (!self::validDate((string)$dayDate) || !is_array($override)) return self::notReady('The applicable ARTA Working Calendar has an invalid date exception.');
            if (in_array($override['type'] ?? null, ['open','special'], true) && (!self::validTime($override['start'] ?? null) || !self::validTime($override['end'] ?? null) || $override['start'] >= $override['end'])) return self::notReady('The applicable ARTA Working Calendar has invalid exception hours.');
        }
        $officialReady = ($applicable['verified'] ?? false) === true && $verificationSource === 'official' && !$mock;
        return [
            'ready' => $officialReady,
            'localTestReady' => $mock,
            'mock' => $mock,
            'verificationStatus' => $mock ? 'local_test_only' : ($officialReady ? 'verified' : 'unverified'),
            'reason' => $mock ? 'Working Calendar values are being used as local mock data.' : ($officialReady ? null : 'The applicable ARTA Working Calendar needs verification.'),
            'effectiveDate' => $applicable['effectiveDate'],
        ];
    }

    private static function serviceStatus(array $service, array $charterStatus, array $calendarStatus, string $date): array
    {
        $a = is_array($service['arta'] ?? null) ? $service['arta'] : [];
        $missing = [];
        $mock = self::isLocalMockMode();
        $charterUsable = $charterStatus['ready'] || ($mock && $charterStatus['localTestReady']);
        if (!$charterUsable) $missing[] = $charterStatus['reason'] ?? 'Configure the current Citizen’s Charter.';
        if (!in_array($a['classification'] ?? null, array_keys(self::STATUTORY_LIMITS), true)) $missing[] = 'Set the service classification.';
        $duration = ArtaDuration::normalize($a['processingDuration'] ?? null, $a['processingTime'] ?? null, $a['processingUnit'] ?? null);
        if ($duration === null || !ArtaDuration::isPositive($duration)) $missing[] = 'Set a positive prescribed Charter processing duration.';
        $standardsRecorded = ($a['standardsVerified'] ?? false) === true
            && is_string($a['charterReference'] ?? null) && mb_strlen(trim($a['charterReference'])) >= 10
            && !empty($a['standardsVerifiedAt']) && self::validDate($a['effectiveDate'] ?? null);
        $mockStandardsRecorded = $mock
            && is_string($a['charterReference'] ?? null) && mb_strlen(trim($a['charterReference'])) >= 10
            && self::validDate($a['effectiveDate'] ?? null);
        if (!$standardsRecorded && !$mockStandardsRecorded) $missing[] = 'Verify the service period and classification against its Charter source.';
        if (self::validDate($a['effectiveDate'] ?? null) && $a['effectiveDate'] > $date) $missing[] = 'The service standard is not yet effective.';
        if (!in_array($a['paymentRequirement'] ?? null, ['required','not_required'], true)) $missing[] = 'Confirm whether payment is required.';
        if (($standardsRecorded || $mockStandardsRecorded) && !self::charterSnapshotMatches($a['charterDocumentSnapshot'] ?? null, $charterStatus['document'] ?? null, $mock)) $missing[] = 'Reconcile these standards with the current Charter record.';
        $missing = array_values(array_unique($missing));
        $ready = !$mock && !$missing;
        $capabilities = self::serviceCapabilities($service, $charterStatus, $calendarStatus, $ready);
        return [
            'ready' => $ready,
            'localTestReady' => $mock && !$missing,
            'mock' => $mock,
            'missing' => $missing,
            'standardsRecorded' => $standardsRecorded,
            'capabilities' => $capabilities,
        ];
    }

    public static function charterStatus(array $charter, string $date): array
    {
        $configured = trim((string)($charter['documentTitle'] ?? '')) !== ''
            && trim((string)($charter['edition'] ?? '')) !== '' && self::validDate($charter['effectiveDate'] ?? null);
        $effective = $configured && $charter['effectiveDate'] <= $date;
        $mock = self::isLocalMockMode();
        $officialVerified = $effective && ($charter['verified'] ?? false) === true && !empty($charter['verifiedAt']);
        $ready = $officialVerified && !$mock;
        $reason = !$configured ? 'Configure the Citizen’s Charter.'
            : (!$effective ? 'The Citizen’s Charter is not yet effective.'
                : ($mock ? 'Citizen’s Charter values are being used as local mock data.'
                    : (!$officialVerified ? 'Verify the current approved Citizen’s Charter details.' : null)));
        return [
            'ready' => $ready,
            'localTestReady' => $mock && $effective,
            'mock' => $mock && $configured,
            'verificationStatus' => $mock && $configured ? 'local_test_only' : ($ready ? 'verified' : 'unverified'),
            'configured' => $configured,
            'reason' => $reason,
            'document' => $configured ? array_intersect_key($charter, array_flip(['documentTitle','edition','effectiveDate','officialUrl','verifiedAt'])) : null,
        ];
    }

    public static function charterSnapshotMatches(mixed $snapshot, mixed $document, bool $allowMock = false): bool
    {
        if (!is_array($snapshot) || !$snapshot || !is_array($document) || !$document) return false;
        $fields = ['documentTitle','edition','effectiveDate','officialUrl'];
        if (!$allowMock) $fields[] = 'verifiedAt';
        foreach ($fields as $field) if (($snapshot[$field] ?? null) !== ($document[$field] ?? null)) return false;
        return true;
    }

    private static function notReady(string $reason): array
    {
        return ['ready' => false, 'localTestReady' => false, 'mock' => false, 'reason' => $reason];
    }

    private static function validDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            && checkdate((int)substr($value,5,2), (int)substr($value,8,2), (int)substr($value,0,4));
    }

    private static function validTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }
}
