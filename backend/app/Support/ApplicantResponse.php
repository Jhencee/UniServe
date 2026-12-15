<?php
namespace App\Support;

use Carbon\CarbonImmutable;

/** Explicit projections for data returned to an email-verified visitor. */
final class ApplicantResponse
{
    private const APPOINTMENT_FIELDS = [
        'id','code','requestReference','visitId','name','email','type','guestClass','isSenior','isPWD',
        'service','serviceKey','status','date','time','office','createdAt','scheduledConfirmedAt',
        'checkedInAt','calledAt','servingAt','completedAt','queueId','revision','shared','requestStatus',
        'transactionStatus','requestStatusReason','declineReason','missingRequirements','needsRescheduling',
        'arrivalStatus','arrivalPolicy','reviewDueAt','rescheduleRequested','rescheduleReason',
        'earlierSlotOptIn','followUpTask','followUpTasks','returnPlan','attachments','requirementsSnapshot',
        'scheduleHistory','ticketHtml','processingDeadline','queueNumber'
    ];

    private const QUEUE_FIELDS = [
        'id','visitId','number','status','createdAt','checkedInAt','calledAt','servingAt','completedAt',
        'cancelledAt','scheduledAt','queueEnteredAt','visitorType','guestClass','isSenior','isPWD','name',
        'serviceKey','serviceLabel','source','requestStatus','transactionStatus','requestStatusReason','missingRequirements','requirementsSnapshot',
        'possibleDuplicate','appointmentId','appointmentProgress','appointment','returnPlan','closureReason',
        'pickupOfVisitId','pickupStatus','pickupProgress','deliveryFormat','deliveryFormatUpdatedAt','documentOutputSnapshot',
        'digitalDeliveryStatus','digitalDeliveryQueuedAt','digitalDeliverySentAt','digitalDeliveryFailedAt',
        'digitalDeliveryReviewAt','pickupTransactionId','feedback','evaluationEligible','caseStatus',
        'followUpTask','followUpTasks','serviceHistory','processingDeadline','shared'
    ];

    public static function appointment(array $record): array
    {
        $safe = array_intersect_key($record, array_flip(self::APPOINTMENT_FIELDS));
        $safe['attachments'] = array_map(static function ($file) {
            if (!is_array($file)) return [];
            $item = array_intersect_key($file, array_flip(['name','size','type','uploadedAt','requirement','additional','followUpTaskId']));
            if (isset($file['dataUrl']) && is_string($file['dataUrl'])) $item['dataUrl'] = $file['dataUrl'];
            if (is_array($file['review'] ?? null)) {
                $item['review'] = array_intersect_key($file['review'], array_flip(['status','reason','requirement','serviceKey','reviewedAt']));
            }
            return $item;
        }, array_values(array_filter($record['attachments'] ?? [], 'is_array')));
        foreach (['followUpTask'] as $field) {
            if (is_array($record[$field] ?? null)) $safe[$field] = self::followUpTask($record[$field]);
        }
        if (is_array($record['followUpTasks'] ?? null)) $safe['followUpTasks'] = array_map([self::class, 'followUpTask'], $record['followUpTasks']);
        if (is_array($record['scheduleHistory'] ?? null)) {
            $safe['scheduleHistory'] = array_map(static fn ($entry) => is_array($entry)
                ? array_intersect_key($entry, array_flip(['date','time','status','changedAt'])) : [], $record['scheduleHistory']);
        }
        if (is_array($record['requirementsSnapshot'] ?? null)) {
            $snapshot = $record['requirementsSnapshot'];
            $safe['requirementsSnapshot'] = array_intersect_key($snapshot, array_flip(['serviceKey','visitType','requirements']));
        }
        if (is_array($record['processingDeadline'] ?? null)) $safe['processingDeadline'] = self::processingDeadline($record['processingDeadline']);
        return $safe;
    }

    public static function queue(array $record): array
    {
        $safe = array_intersect_key($record, array_flip(self::QUEUE_FIELDS));
        foreach (['followUpTask'] as $field) {
            if (is_array($record[$field] ?? null)) $safe[$field] = self::followUpTask($record[$field]);
        }
        if (is_array($record['followUpTasks'] ?? null)) $safe['followUpTasks'] = array_map([self::class, 'followUpTask'], $record['followUpTasks']);
        if (is_array($record['serviceHistory'] ?? null)) {
            $safe['serviceHistory'] = array_map(static fn ($entry) => is_array($entry)
                ? array_intersect_key($entry, array_flip(['serviceLabel','outcome','calledAt','servingAt','endedAt'])) : [], $record['serviceHistory']);
        }
        if (is_array($record['requirementsSnapshot'] ?? null)) {
            $safe['requirementsSnapshot'] = array_intersect_key($record['requirementsSnapshot'], array_flip(['serviceKey','visitType','requirements']));
        }
        if (is_array($record['appointment'] ?? null)) $safe['appointment'] = self::appointment($record['appointment']);
        if (is_array($record['appointmentProgress'] ?? null)) {
            $safe['appointmentProgress'] = array_intersect_key($record['appointmentProgress'], array_flip(['createdAt','scheduledConfirmedAt']));
        }
        if (is_array($record['pickupProgress'] ?? null)) {
            $progress = $record['pickupProgress'];
            $project = static fn ($item) => is_array($item) ? array_intersect_key($item, array_flip(['visitId','status','createdAt','checkedInAt','calledAt','servingAt','completedAt'])) : null;
            $safe['pickupProgress'] = array_intersect_key($progress, array_flip(['documentStatus']));
            if (array_key_exists('original', $progress)) $safe['pickupProgress']['original'] = $project($progress['original']);
            if (array_key_exists('pickup', $progress)) $safe['pickupProgress']['pickup'] = $project($progress['pickup']);
        }
        if (is_array($record['feedback'] ?? null) && ($record['feedback']['questionnaireVersion'] ?? null) === \App\Support\CsmSurvey::VERSION) {
            // A visitor can confirm submission, but survey answers and profile details
            // are returned only to authorized staff reporting endpoints.
            $safe['feedback'] = array_intersect_key($record['feedback'], array_flip(['submittedAt','questionnaireVersion']));
        } elseif (is_array($record['feedback'] ?? null)) {
            $safe['feedback'] = array_intersect_key($record['feedback'], array_flip(['rating','comment','service','serviceKey','originalReference']));
        }
        if (is_array($record['processingDeadline'] ?? null)) $safe['processingDeadline'] = self::processingDeadline($record['processingDeadline']);
        return $safe;
    }

    /**
     * @param array|null $currentCharter The current, officially verified Citizen's Charter
     *        document (ArtaReadiness::charterStatus()['document'] when ready), or null.
     */
    public static function service(array $service, ?array $currentCharter = null): array
    {
        $safe = array_intersect_key($service, array_flip(['key','label','desc','icon','announcement','requirements','walkinRequirements','appointmentRequirements','walkinOptionalRequirements','appointmentOptionalRequirements','templates','examples']));
        $arta = $service['arta'] ?? null;
        if (!is_array($arta) || ($arta['standardsVerified'] ?? false) !== true || empty($arta['standardsVerifiedAt'])
            || ($arta['standardsVerificationSource'] ?? null) !== 'official'
            || empty($arta['charterReference']) || mb_strlen(trim((string) $arta['charterReference'])) < 10
            || !is_string($arta['effectiveDate'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $arta['effectiveDate'])
            || !checkdate((int) substr($arta['effectiveDate'],5,2), (int) substr($arta['effectiveDate'],8,2), (int) substr($arta['effectiveDate'],0,4))
            || $arta['effectiveDate'] > CarbonImmutable::now('Asia/Manila')->toDateString()
            || !in_array($arta['classification'] ?? null, ['Simple','Complex','Highly Technical'], true)
            || !($duration = ArtaDuration::normalize($arta['processingDuration'] ?? null, $arta['processingTime'] ?? null, $arta['processingUnit'] ?? null))
            || !ArtaDuration::isPositive($duration)
            || !$currentCharter
            || !ArtaReadiness::charterSnapshotMatches($arta['charterDocumentSnapshot'] ?? null, $currentCharter)) return $safe;
        $arta['processingDuration'] = $duration;
        $safe['arta'] = array_intersect_key($arta, array_flip(['classification','transactionType','whoMayAvail','processingTime','processingUnit','processingDuration','charterReference','charterPageReference','effectiveDate','procedures','fees']));
        // The top-level personnel value is free text. Publish only designations
        // encoded in the officially verified structured procedure steps.
        $personnel = self::verifiedProcedurePersonnel($arta['procedures'] ?? null);
        if ($personnel !== null) $safe['arta']['personnel'] = $personnel;
        $document = self::publicCharterDocument($arta['charterDocumentSnapshot'] ?? null, $currentCharter);
        if ($document) $safe['arta']['charterDocument'] = $document;
        return $safe;
    }

    private static function verifiedProcedurePersonnel(mixed $procedures): ?string
    {
        foreach (["UniServeProcedureSteps:v1\n", "UniServeProcedureSteps:v2\n"] as $prefix) {
            if (!is_string($procedures) || !str_starts_with($procedures, $prefix)) continue;
            $steps = json_decode(substr($procedures, strlen($prefix)), true);
            if (!is_array($steps) || !array_is_list($steps) || !$steps) return null;
            $designations = [];
            foreach ($steps as $step) {
                if (!is_array($step) || !is_string($step['personnel'] ?? null) || trim($step['personnel']) === '') return null;
                $designations[] = (count($designations) + 1).'. '.trim($step['personnel']);
            }
            return implode("\n", $designations);
        }
        return null;
    }

    /**
     * Public Citizen's Charter details are returned only when the document the service
     * was verified against is still the current, officially verified charter.
     */
    private static function publicCharterDocument(mixed $snapshot, ?array $currentCharter): ?array
    {
        if (!is_array($snapshot) || !$currentCharter || !ArtaReadiness::charterSnapshotMatches($snapshot, $currentCharter)) return null;
        $document = [];
        foreach (['documentTitle','edition','effectiveDate'] as $field) {
            if (is_string($snapshot[$field] ?? null) && trim($snapshot[$field]) !== '') $document[$field] = trim($snapshot[$field]);
        }
        $url = is_string($snapshot['officialUrl'] ?? null) ? trim($snapshot['officialUrl']) : '';
        if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['https','http'], true)) {
            $document['officialUrl'] = $url;
        }
        return $document ?: null;
    }

    private static function followUpTask(array $task): array
    {
        return array_intersect_key($task, array_flip(['id','text','dueDate','completed','completedAt','completionNotes']));
    }

    private static function processingDeadline(array $timing): array
    {
        $assessment=is_array($timing['statutoryLimitAssessment']??null)?array_intersect_key($timing['statutoryLimitAssessment'],array_flip(['status','basis','maximumWorkingDays','scope','reason'])):null;
        if (($timing['status'] ?? null) !== 'calculated' || empty($timing['deadline'])) {
            $reason=in_array($timing['unavailableReason']??null,['not_started','under_review','ended','not_available'],true)?$timing['unavailableReason']:'not_available';
            return ['status'=>'unavailable','prescribedDeadlineStatus'=>'unavailable','unavailableReason'=>$reason,'statutoryLimitAssessment'=>$assessment,'deadlineBasis'=>$timing['deadlineBasis']??null];
        }
        return ['status'=>'calculated','prescribedDeadlineStatus'=>'calculated','deadline'=>$timing['deadline'],'extended'=>(bool)($timing['extended'] ?? false),'countingPolicyScope'=>$timing['countingPolicyScope']??null,'deadlineBasis'=>$timing['deadlineBasis']??null,'statutoryLimitAssessment'=>$assessment];
    }
}
