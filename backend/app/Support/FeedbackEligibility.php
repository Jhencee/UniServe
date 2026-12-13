<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

/** The existing visitor and service-lifecycle eligibility policy in one place. */
final class FeedbackEligibility
{
    /** Build the visitor-facing queue projection from the authoritative row status. */
    public static function visitorRecord(object $row, array $queue): array
    {
        $queue['status'] = $row->status ?? ($queue['status'] ?? null);
        $rootId = self::rootQueueId($queue, (string) $row->id);
        if ($rootId && $rootId !== (string) $row->id) {
            $rootRow = DB::table('queues')->where('id', $rootId)->first();
            if ($rootRow) {
                $root = QueueData::read($rootRow->portal_payload);
                if (strtolower(trim((string) ($root['email'] ?? ''))) === strtolower(trim((string) ($queue['email'] ?? '')))
                    && is_array($root['feedback'] ?? null)) {
                    $queue['feedback'] = $root['feedback'];
                }
            }
        }
        $queue['evaluationEligible'] = self::eligible($queue, $queue['status'], (string) $row->id);
        return $queue;
    }

    public static function statusEligible(array $queue, ?string $status = null): bool
    {
        // Demonstration records never take part in feedback, CSAT or CSM response rates.
        if (SampleData::isId($queue['id'] ?? null) || SampleData::hasMarker($queue)) return false;
        $status ??= (string) ($queue['status'] ?? '');
        return $status === 'Completed'
            && empty($queue['pickupOfVisitId'])
            && empty($queue['pickupTransactionId'])
            && (!config('services.appointment_lifecycle_integration', false)
                || !isset($queue['requestStatus'])
                || $queue['requestStatus'] === 'Completed')
            && (empty($queue['pickupStatus']) || $queue['pickupStatus'] === 'Claimed')
            && (empty($queue['caseStatus']) || in_array($queue['caseStatus'], ['Resolved', 'Closed'], true));
    }

    public static function rootQueueId(array $queue, ?string $queueId = null): ?string
    {
        $key = $queue['assignmentKey'] ?? (!empty($queue['appointmentId'])
            ? 'appointment:'.$queue['appointmentId']
            : ($queueId ? 'queue:'.$queueId : ''));
        if (str_starts_with((string) $key, 'queue:')) return substr($key, 6) ?: null;
        if (str_starts_with((string) $key, 'appointment:')) {
            if (!\Illuminate\Support\Facades\Schema::hasTable('shared_appointments')) return null;
            $id = substr($key, 12);
            return $id !== '' ? (DB::table('shared_appointments')->where('id', $id)->value('queue_id') ?: null) : null;
        }
        return $queueId;
    }

    /** Also applies the existing root-record, email-match, and duplicate checks. */
    public static function eligible(array $queue, ?string $status = null, ?string $queueId = null): bool
    {
        if (!self::statusEligible($queue, $status)) return false;
        $rootId = self::rootQueueId($queue, $queueId);
        if (!$rootId) return false;
        $rootRow = DB::table('queues')->where('id', $rootId)->first();
        if (!$rootRow) return false;
        $root = QueueData::read($rootRow->portal_payload);
        if (strtolower(trim((string) ($root['email'] ?? ''))) !== strtolower(trim((string) ($queue['email'] ?? '')))) return false;
        if (isset($root['feedback']) || isset($queue['feedback'])) return false;
        return (empty($root['pickupStatus']) || $root['pickupStatus'] === 'Claimed')
            && (empty($root['caseStatus']) || in_array($root['caseStatus'], ['Resolved', 'Closed'], true));
    }

    /** Completed records eligible for a CSM response-rate denominator. A submitted
     * CSM v2 response remains in its cohort; legacy feedback is not recast as CSM. */
    public static function csmReportable(array $queue, ?string $status = null, ?string $queueId = null): bool
    {
        if (!self::statusEligible($queue, $status)) return false;
        $rootId = self::rootQueueId($queue, $queueId);
        if (!$rootId) return false;
        $rootRow = DB::table('queues')->where('id', $rootId)->first();
        if (!$rootRow) return false;
        $root = QueueData::read($rootRow->portal_payload);
        if (strtolower(trim((string) ($root['email'] ?? ''))) !== strtolower(trim((string) ($queue['email'] ?? '')))) return false;
        foreach ([$root['feedback'] ?? null, $queue['feedback'] ?? null] as $feedback) {
            if (is_array($feedback) && ($feedback['questionnaireVersion'] ?? null) !== CsmSurvey::VERSION) return false;
        }
        return (empty($root['pickupStatus']) || $root['pickupStatus'] === 'Claimed')
            && (empty($root['caseStatus']) || in_array($root['caseStatus'], ['Resolved', 'Closed'], true));
    }
}
