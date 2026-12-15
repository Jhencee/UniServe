<?php
namespace App\Support;

/**
 * Code-managed regulatory rules for RA 11032 and its IRR.
 * Institution-specific facts (Charter periods, receipt evidence and calendars)
 * are captured separately in each transaction snapshot.
 */
final class ArtaCountingPolicy
{
    public const VERSION = 'ra11032-irr-2026-01';
    public const LOCAL_TEST_VERSION = 'ra11032-local-testing-2026-12-09';
    public const PRIOR_LOCAL_TEST_CALCULATION_VERSION = 3;
    public const LOCAL_TEST_CALCULATION_VERSION = 4;

    /** Maximum processing periods in working days under RA 11032, Sec. 9(b)(1). */
    public const STATUTORY_LIMITS = ['Simple' => 3, 'Complex' => 7, 'Highly Technical' => 20];

    public static function snapshot(): array
    {
        return [
            'version' => self::VERSION,
            'source' => 'code_managed_regulatory_rules',
            'implementationReady' => true,
            'statutoryLimits' => self::STATUTORY_LIMITS,
            'processingStart' => 'complete_requirements_and_applicable_payment_received',
            'incompleteRequirements' => 'processing_starts_after_charter_deficiencies_are_rectified',
            'workingDayDefinition' => 'day_on_which_agency_personnel_are_required_to_work',
            'extensionRule' => 'one_equal_charter_period_with_prior_notice_and_required_evidence',
            'suspensionRule' => 'qualifying_statutory_intervals_only',
            'automaticApprovalRule' => 'covered_authorizations_only_after_statutory_conditions',
            'references' => [
                'RA 11032 §§4, 6, 9(b)(1), 9(f), 10',
                'RA 11032 IRR Rule I §4(yy), Rule IV §§2(d), 3(a), Rule VII §§2(b), 3(a)-(e), 4, 7',
                'ARTA Citizen’s Charter Handbook 2025 (official reference; application details require service review)',
            ],
            // This baseline preserves the earlier transaction-snapshot shape.
            // It is not enough to activate calculations for new transactions.
            'unresolvedInterpretations' => [
                'receipt_day_fractional_counting',
                'after_hours_digital_receipt_boundary',
                'break_treatment_for_minutes_and_hours',
                'statutory_day_limit_comparison_for_minutes_and_hours',
                'extension_calculation_for_minutes_and_hours',
            ],
        ];
    }

    /**
     * Explicit local-only conventions approved for manual testing. They use
     * the same calculator as production; the server rejects them outside the
     * local environment with ARTA_LOCAL_MOCK_DATA enabled.
     */
    public static function localTestingSnapshot(): array
    {
        return array_merge(self::snapshot(), [
            'version' => self::LOCAL_TEST_VERSION,
            'policyActivation' => 'local_testing_only',
            'receiptDayRule' => 'exclude_receipt_date',
            'partialReceiptDayRule' => 'do_not_count_receipt_date',
            'afterHoursRule' => 'next_working_interval',
            'breakTreatment' => 'exclude_configured_breaks',
            'hourMinuteStatutoryComparison' => 'deadline_instant_against_working_day_cap',
            'deadlineCalculationVersion' => self::LOCAL_TEST_CALCULATION_VERSION,
            'unresolvedInterpretations' => [
                'receipt_day_rule_requires_official_confirmation',
                'after_hours_rule_requires_official_confirmation',
                'break_treatment_requires_service_schedule_confirmation',
                'hour_minute_cap_comparison_requires_official_confirmation',
                'extension_calculation_for_minutes_and_hours',
            ],
        ]);
    }

    /** Capture the selected office-operational or officially confirmed policy for new transactions. */
    public static function transactionSnapshot(): array
    {
        if (\App\Support\ArtaReadiness::isLocalMockMode()) return self::localTestingSnapshot();

        $selected = trim((string)config('services.arta_counting_policy_version', ''));
        $operational = self::operationalPolicySnapshot($selected);
        if ($operational !== null) return $operational;
        $official = self::officialPolicySnapshot($selected);
        if ($official !== null) return $official;

        return array_merge(self::snapshot(), [
            'policyActivation' => 'not_activated',
            'calculationProfile' => null,
        ]);
    }

    /** Registered office convention; it deliberately carries no official approval metadata. */
    private static function operationalPolicySnapshot(string $version): ?array
    {
        $definition = config('arta.counting_policies.'.$version);
        $rules = [
            'receipt_day' => 'exclude',
            'after_hours_receipt' => 'next_working_interval',
            'processing_intervals' => 'configured_working_intervals',
            'breaks' => 'exclude_configured_breaks',
            'closed_days' => 'exclude_calendar_closed_days',
            'compound_order' => 'working_days_then_hours_then_minutes',
            'processing_start' => 'complete_requirements_and_applicable_payment_received',
        ];
        if (!is_array($definition) || ($definition['version'] ?? null) !== $version
            || ($definition['type'] ?? null) !== 'operational' || ($definition['documented'] ?? false) !== true
            || !is_string($definition['documentation'] ?? null) || trim($definition['documentation']) === ''
            || ($definition['rules'] ?? null) !== $rules || ($definition['deadlineCalculationVersion'] ?? null) !== 5) return null;

        return array_merge(self::snapshot(), [
            'version' => $version,
            'source' => 'documented_office_operational_policy',
            'policyActivation' => 'operational',
            'policyType' => 'office_operational',
            'policyDocumentation' => trim((string)($definition['documentation'] ?? '')),
            'officiallyConfirmed' => false,
            'receiptDayRule' => 'exclude_receipt_date',
            'partialReceiptDayRule' => 'do_not_count_receipt_date',
            'afterHoursRule' => 'next_working_interval',
            'breakTreatment' => 'exclude_configured_breaks',
            'hourMinuteStatutoryComparison' => 'not_supported',
            'durationOrder' => 'working_days_then_hours_then_minutes',
            'deadlineCalculationVersion' => 5,
            'assessmentScope' => 'operational',
            'unresolvedInterpretations' => [
                'receipt_day_rule_requires_official_confirmation',
                'after_hours_rule_requires_official_confirmation',
                'break_treatment_requires_official_confirmation',
                'compound_duration_rule_requires_official_confirmation',
                'hour_minute_statutory_comparison_requires_official_confirmation',
                'compound_statutory_comparison_requires_official_confirmation',
                'extension_calculation_for_hour_minute_and_compound_periods',
            ],
        ]);
    }

    /**
     * Add only authority-reviewed, named versions here. Activating one uses the
     * existing calculator and a deployment setting; no editable policy payload
     * or Super Admin override is accepted.
     */
    private static function officialPolicySnapshot(string $version): ?array
    {
        if (!preg_match('/^ra11032-[a-z0-9-]+$/', $version)) return null;
        $definition = config('arta.counting_policies.'.$version);
        if (!is_array($definition)
            || ($definition['version'] ?? null) !== $version
            || ($definition['officiallyConfirmed'] ?? false) !== true) return null;
        $receiptDayRule = $definition['receiptDayRule'] ?? null;
        $afterHoursRule = $definition['afterHoursRule'] ?? null;
        $breakTreatment = $definition['breakTreatment'] ?? null;
        $comparison = $definition['hourMinuteStatutoryComparison'] ?? null;
        $calculationVersion = $definition['deadlineCalculationVersion'] ?? null;
        if (($receiptDayRule !== null && !in_array($receiptDayRule, ['exclude_receipt_date','include_receipt_date'], true))
            || ($afterHoursRule !== null && $afterHoursRule !== 'next_working_interval')
            || ($breakTreatment !== null && !in_array($breakTreatment, ['exclude_configured_breaks','include_configured_breaks'], true))
            || ($comparison !== null && !in_array($comparison, ['deadline_instant_against_working_day_cap','not_supported'], true))
            || !($receiptDayRule || $afterHoursRule || $breakTreatment || $comparison)
            || !is_int($calculationVersion) || $calculationVersion < 4
            || !is_string($definition['officialReference'] ?? null) || trim($definition['officialReference']) === ''
            || !is_string($definition['confirmationReference'] ?? null) || trim($definition['confirmationReference']) === ''
            || !is_string($definition['effectiveDate'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$definition['effectiveDate'])
            || !checkdate((int)substr($definition['effectiveDate'],5,2),(int)substr($definition['effectiveDate'],8,2),(int)substr($definition['effectiveDate'],0,4))) return null;
        if ($definition['effectiveDate'] > \Carbon\CarbonImmutable::now('Asia/Manila')->toDateString()) return null;

        $unresolved = [];
        if ($receiptDayRule === null) $unresolved[] = 'receipt_day_rule_requires_official_confirmation';
        if ($afterHoursRule === null) $unresolved[] = 'after_hours_rule_requires_official_confirmation';
        if ($breakTreatment === null) $unresolved[] = 'hour_minute_break_treatment_requires_official_confirmation';
        if ($comparison === null) $unresolved[] = 'hour_minute_statutory_comparison_requires_official_confirmation';

        return array_merge(self::snapshot(), [
            'version' => $version,
            'policyActivation' => 'officially_confirmed',
            'officialReference' => trim($definition['officialReference']),
            'confirmationReference' => trim($definition['confirmationReference']),
            'effectiveDate' => $definition['effectiveDate'],
            'partialReceiptDayRule' => $receiptDayRule === null ? null : ($receiptDayRule === 'exclude_receipt_date' ? 'do_not_count_receipt_date' : 'count_receipt_date'),
            'afterHoursRule' => $afterHoursRule,
            'breakTreatment' => $breakTreatment,
            'hourMinuteStatutoryComparison' => $comparison,
            'deadlineCalculationVersion' => $calculationVersion,
            'unresolvedInterpretations' => $unresolved,
        ]);
    }

    public static function activationStatus(): array
    {
        if (\App\Support\ArtaReadiness::isLocalMockMode()) {
            return [
                'ready' => false,
                'localTestReady' => true,
                'mock' => true,
                'version' => self::LOCAL_TEST_VERSION,
                'reason' => 'A versioned local-testing convention is active; it is not official policy approval.',
            ];
        }
        $version = trim((string)config('services.arta_counting_policy_version', ''));
        $operational = self::operationalPolicySnapshot($version);
        if ($operational !== null) return [
            'ready' => true,
            'operationalReady' => true,
            'officiallyConfirmed' => false,
            'localTestReady' => false,
            'mock' => false,
            'version' => $version,
            'policyType' => 'office_operational',
            'hourMinuteStatutoryComparison' => 'not_supported',
            'reason' => 'Documented office-based deadline monitoring is active; statutory compliance remains separately assessed.',
        ];
        $policy = self::officialPolicySnapshot($version);
        return $policy !== null
            ? ['ready' => true, 'localTestReady' => false, 'mock' => false, 'version' => $version, 'hourMinuteStatutoryComparison' => $policy['hourMinuteStatutoryComparison'], 'reason' => null]
            : ['ready' => false, 'localTestReady' => false, 'mock' => false, 'version' => null, 'reason' => 'No officially confirmed counting-policy version is activated.'];
    }

    /** Return the calculation profile only when its activation scope is valid. */
    /**
     * The single receipt-day convention used for every working-day period (deadline, statutory cap comparison).
     * RA 11032 §9(b)(1) and IRR Rule VII §3(a) count working days "from the date the request or complete application
     * was received" but do not say whether that date is day one. IRR Rule I §4(ooo) defines a working day only as a day
     * on which personnel are required to work. The convention is therefore taken from the captured, versioned policy:
     * office-operational and local-testing policies exclude the receipt date; an officially confirmed version may include it.
     * Elapsed processing time is always measured from the actual receipt instant, because §4(j) defines processing time
     * as the time the office actually consumed; this convention only places the deadline.
     */
    public static function excludesReceiptDate(array $profile, bool $countReceiptDateOverride = false): bool
    {
        if (($profile['assessmentScope'] ?? null) === 'operational') return true;
        return ($profile['receiptDayRule'] ?? null) === 'exclude_receipt_date' && !$countReceiptDateOverride;
    }

    public static function calculationProfile(array $policy, bool $allowLocalMock, int $legacyCalculationVersion = 1): ?array
    {
        if (($policy['version'] ?? null) === self::LOCAL_TEST_VERSION) {
            if (!$allowLocalMock || !self::supports($policy)
                || ($policy['policyActivation'] ?? null) !== 'local_testing_only') return null;
            return [
                'version' => self::LOCAL_TEST_VERSION,
                'receiptDayRule' => 'exclude_receipt_date',
                'afterHoursRule' => 'next_working_interval',
                'breakTreatment' => 'exclude_configured_breaks',
                'hourMinuteStatutoryComparison' => 'deadline_instant_against_working_day_cap',
                'deadlineCalculationVersion' => (int)$policy['deadlineCalculationVersion'],
                'assessmentScope' => 'local_test_only',
            ];
        }

        // Preserve the exact interpretation for snapshots captured before the
        // explicit versioned convention was introduced.
        if (self::isLegacySnapshot($policy)) {
            return [
                'version' => self::VERSION,
                'receiptDayRule' => 'legacy_receipt_day_inclusive',
                'afterHoursRule' => 'legacy',
                'breakTreatment' => $legacyCalculationVersion === 1 ? 'exclude_configured_breaks' : 'include_configured_breaks',
                'hourMinuteStatutoryComparison' => null,
                'deadlineCalculationVersion' => $legacyCalculationVersion,
                'assessmentScope' => 'legacy_snapshot',
            ];
        }

        if (($policy['policyActivation'] ?? null) === 'operational'
            && ($operational = self::operationalPolicySnapshot((string)($policy['version'] ?? ''))) !== null
            && self::supports($policy)) {
            return [
                'version' => $operational['version'],
                'receiptDayRule' => $operational['receiptDayRule'],
                'afterHoursRule' => $operational['afterHoursRule'],
                'breakTreatment' => $operational['breakTreatment'],
                'hourMinuteStatutoryComparison' => 'not_supported',
                'durationOrder' => $operational['durationOrder'],
                'deadlineCalculationVersion' => 5,
                'assessmentScope' => 'operational',
            ];
        }

        $official = self::officialPolicySnapshot((string)($policy['version'] ?? ''));
        if ($official !== null && self::supports($policy)) {
            return [
                'version' => $official['version'],
                'receiptDayRule' => $official['receiptDayRule'],
                'afterHoursRule' => $official['afterHoursRule'],
                'breakTreatment' => $official['breakTreatment'],
                'hourMinuteStatutoryComparison' => $official['hourMinuteStatutoryComparison'],
                'deadlineCalculationVersion' => $official['deadlineCalculationVersion'],
                'assessmentScope' => 'officially_confirmed',
            ];
        }
        return null;
    }

    public static function isLegacySnapshot(array $policy): bool
    {
        return ($policy['version'] ?? null) === self::VERSION
            && !array_key_exists('policyActivation', $policy)
            && self::supports($policy);
    }

    public static function supports(array $policy): bool
    {
        if (($policy['version'] ?? null) === self::LOCAL_TEST_VERSION) {
            $expected = self::localTestingSnapshot();
            foreach (['version','source','implementationReady','policyActivation','receiptDayRule','partialReceiptDayRule','afterHoursRule','breakTreatment','hourMinuteStatutoryComparison','deadlineCalculationVersion','statutoryLimits','processingStart','incompleteRequirements','workingDayDefinition','extensionRule','suspensionRule','automaticApprovalRule','references','unresolvedInterpretations'] as $field) {
                if($field==='deadlineCalculationVersion'&&in_array($policy[$field]??null,[self::PRIOR_LOCAL_TEST_CALCULATION_VERSION,self::LOCAL_TEST_CALCULATION_VERSION],true))continue;
                if (($policy[$field] ?? null) !== ($expected[$field] ?? null)) return false;
            }
            return true;
        }
        if (($policy['policyActivation'] ?? null) === 'operational') {
            $expected = self::operationalPolicySnapshot((string)($policy['version'] ?? ''));
            if ($expected === null) return false;
            foreach (['version','source','policyActivation','policyType','policyDocumentation','officiallyConfirmed','receiptDayRule','partialReceiptDayRule','afterHoursRule','breakTreatment','hourMinuteStatutoryComparison','durationOrder','deadlineCalculationVersion','statutoryLimits','processingStart','incompleteRequirements','workingDayDefinition','extensionRule','suspensionRule','automaticApprovalRule','references','unresolvedInterpretations'] as $field) {
                if (($policy[$field] ?? null) !== ($expected[$field] ?? null)) return false;
            }
            return true;
        }
        $official = self::officialPolicySnapshot((string)($policy['version'] ?? ''));
        if ($official !== null) {
            foreach (['version','source','implementationReady','policyActivation','officialReference','confirmationReference','effectiveDate','receiptDayRule','partialReceiptDayRule','afterHoursRule','breakTreatment','hourMinuteStatutoryComparison','deadlineCalculationVersion','statutoryLimits','processingStart','incompleteRequirements','workingDayDefinition','extensionRule','suspensionRule','automaticApprovalRule','references','unresolvedInterpretations'] as $field) {
                if (($policy[$field] ?? null) !== ($official[$field] ?? null)) return false;
            }
            return true;
        }
        $expected = self::snapshot();
        return ($policy['version'] ?? null) === self::VERSION
            && ($policy['source'] ?? null) === 'code_managed_regulatory_rules'
            && ($policy['implementationReady'] ?? false) === true
            && ($policy['statutoryLimits'] ?? null) === self::STATUTORY_LIMITS
            && ($policy['processingStart'] ?? null) === $expected['processingStart']
            && ($policy['incompleteRequirements'] ?? null) === $expected['incompleteRequirements']
            && ($policy['workingDayDefinition'] ?? null) === $expected['workingDayDefinition'];
    }
}
