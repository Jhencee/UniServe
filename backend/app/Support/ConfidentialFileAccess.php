<?php

namespace App\Support;

use Illuminate\Support\Facades\{Crypt, DB, Schema};

/** Resolves encrypted record attachments without ever trusting client supplied file content. */
final class ConfidentialFileAccess
{
    public static function ready(): bool
    {
        if (!Schema::hasTable('confidential_file_requests') || !Schema::hasTable('confidential_file_permissions')) return false;
        foreach (['eligibility_version', 'session_hash', 'pending_key'] as $column) if (!Schema::hasColumn('confidential_file_requests', $column)) return false;
        foreach (['eligibility_version', 'session_hash', 'allow_download', 'expired_audited_at'] as $column) if (!Schema::hasColumn('confidential_file_permissions', $column)) return false;
        return true;
    }

    public static function resolve(string $sourceType, string $recordId, string $slot): ?array
    {
        if ($sourceType === 'transaction') {
            $row = DB::table('shared_transactions')->where('id', $recordId)->first();
            if (!$row) return null;
            $record = json_decode(Crypt::decryptString($row->payload), true) ?? [];
            $serviceKey = (string)($record['serviceKey'] ?? $record['service'] ?? '');
            $caseId = (string)$row->id;
            $reference = (string)($record['visitId'] ?? $record['code'] ?? $row->id);
            $serviceName = (string)($record['serviceLabel'] ?? $record['service'] ?? '');
            $files = self::currentAttachments($record['attachments'] ?? [], $sourceType, $recordId, $row->updated_at ?? '', $reference, $serviceKey, $serviceName, $caseId);
            $assignmentKey = (string)($record['assignmentKey'] ?? '');
        } elseif ($sourceType === 'queue') {
            $row = DB::table('queues')->where('id', $recordId)->first();
            if (!$row || !$row->portal_payload) return null;
            $record = QueueData::read($row->portal_payload);
            $serviceKey = (string)($record['serviceKey'] ?? '');
            $caseId = CaseAccess::queueCaseId($record + ['id' => $row->id]);
            $reference = (string)($record['visitId'] ?? $row->id);
            $serviceName = (string)($record['serviceLabel'] ?? $record['service'] ?? '');
            $files = self::currentAttachments($record['attachments'] ?? [], $sourceType, $recordId, $row->updated_at ?? '', $reference, $serviceKey, $serviceName, $caseId);
            $assignmentKey = (string)($record['assignmentKey'] ?? $caseId);
        } elseif ($sourceType === 'appointment') {
            $row = DB::table('shared_appointments')->where('id', $recordId)->first();
            if (!$row) return null;
            $record = json_decode(Crypt::decryptString($row->payload), true) ?? [];
            $serviceKey = (string)$row->service_key;
            $reference = (string)($record['requestReference'] ?? $record['code'] ?? $row->visit_id);
            $serviceName = (string)($record['service'] ?? DB::table('service_catalog')->where('key', $serviceKey)->value('label') ?? '');
            $caseId = 'appointment:'.$row->id;
            $assignmentKey = (string)($record['assignmentKey'] ?? $caseId);
            if ($row->queue_id) {
                $transaction = DB::table('shared_transactions')->where('queue_id', $row->queue_id)->first();
                if ($transaction) {
                    $caseId = (string)$transaction->id;
                    $transactionData = json_decode(Crypt::decryptString($transaction->payload), true) ?? [];
                    $assignmentKey = (string)($transactionData['assignmentKey'] ?? $assignmentKey);
                }
            }
            $files = self::currentAttachments($record['attachments'] ?? [], $sourceType, $recordId, (string)$row->revision, $reference, $serviceKey, $serviceName, $caseId);
            foreach (($record['documentVersions'] ?? []) as $index => $versions) {
                foreach ((array)$versions as $versionIndex => $file) {
                    $files[] = self::descriptor($file, $sourceType, $recordId, 'version:'.$index.':'.$versionIndex, (string)$row->revision, $reference, $serviceKey, $serviceName, $caseId);
                }
            }
            // Completed confidential appointments are intentionally inaccessible under the existing policy.
            if ($row->status === 'Completed') $record['_confidentialUnavailable'] = true;
        } else {
            return null;
        }

        $case = DB::table('confidential_cases')->where('id', $caseId)->first();
        $context = [
            'sourceType' => $sourceType,
            'recordId' => $recordId,
            'serviceKey' => $serviceKey,
            'reference' => $reference,
            'serviceName' => $serviceName,
            'caseId' => $caseId,
            'assignmentKey' => $assignmentKey,
            'assignedAdminId' => $case->assigned_admin_id ?? null,
            'caseUpdatedAt' => $case->updated_at ?? null,
            'confidential' => ServicePrivacy::confidential($serviceKey),
            'unavailable' => !empty($record['_confidentialUnavailable']),
            'files' => $files,
        ];
        return $context;
    }

    public static function eligible(object $user, array $context): bool
    {
        if (($user->role ?? '') !== 'ADMIN' || !($user->is_active ?? false) || !($user->confidential_access ?? false)
            || empty($context['confidential']) || !empty($context['unavailable'])
            || empty($context['caseId']) || !CaseAccess::canView($user, (string)$context['caseId'])) return false;
        $assignmentKey = (string)($context['assignmentKey'] ?? '');
        if ($assignmentKey !== '' && Schema::hasTable('personnel_assignments')) {
            $assignment = DB::table('personnel_assignments')->where('id', $assignmentKey)->first(['staff_id']);
            if ($assignment && $assignment->staff_id !== $user->id) return false;
        }
        return true;
    }

    public static function eligibilityVersion(object $user, array $context): string
    {
        $assignment = null;
        $key = (string)($context['assignmentKey'] ?? '');
        if ($key !== '' && Schema::hasTable('personnel_assignments')) {
            $assignment = DB::table('personnel_assignments')->where('id', $key)->first(['staff_id', 'revision', 'updated_at']);
        }
        return hash('sha256', json_encode([
            (string)$user->id, (bool)($user->confidential_access ?? false),
            $context['caseId'] ?? '', $context['assignedAdminId'] ?? null, $context['caseUpdatedAt'] ?? null,
            $key, $assignment->staff_id ?? null, $assignment->revision ?? null, $assignment->updated_at ?? null,
        ], JSON_UNESCAPED_SLASHES));
    }

    public static function findFile(array $context, string $slot): ?array
    {
        foreach ($context['files'] as $file) if (hash_equals((string)$file['slot'], $slot)) return $file;
        return null;
    }

    public static function currentFile(object $requestRow): ?array
    {
        $context = self::resolve($requestRow->source_type, $requestRow->record_id, $requestRow->file_slot);
        $user = DB::table('staff_users')->where('id', $requestRow->requester_id)->first();
        if (!$context || !$user || !self::eligible($user, $context)) return null;
        $file = self::findFile($context, $requestRow->file_slot);
        if (!$file || !hash_equals((string)$requestRow->file_id, (string)$file['fileId'])
            || !hash_equals((string)$requestRow->file_version, (string)$file['version'])
            || !hash_equals((string)$requestRow->eligibility_version, self::eligibilityVersion($user, $context))) return null;
        return $file + ['context' => $context];
    }

    private static function currentAttachments(array $attachments, string $sourceType, string $recordId, string $revision, string $reference, string $serviceKey, string $serviceName, string $caseId): array
    {
        $files = [];
        foreach ($attachments as $index => $file) {
            $files[] = self::descriptor((array)$file, $sourceType, $recordId, 'attachment:'.$index, $revision, $reference, $serviceKey, $serviceName, $caseId);
        }
        return $files;
    }

    private static function descriptor(array $file, string $sourceType, string $recordId, string $slot, string $revision, string $reference, string $serviceKey, string $serviceName, string $caseId): array
    {
        $dataUrl = (string)($file['dataUrl'] ?? '');
        $bytes = self::decode($dataUrl);
        $fileName = mb_substr((string)($file['name'] ?? 'Confidential file'), 0, 200);
        // Bind the permission to the uploaded object itself. Ordinary transaction
        // updates must not invalidate an unchanged file; replacement/upload metadata
        // and the content digest still make a changed file a different version.
        $version = hash('sha256', $bytes."\0".$slot."\0".$fileName."\0".(string)($file['uploadedAt'] ?? $file['replacedAt'] ?? ''));
        $fileId = hash_hmac('sha256', implode("\0", [$sourceType, $recordId, $slot, $version]), (string)config('app.key'));
        return [
            'fileId' => $fileId,
            'version' => $version,
            'sourceType' => $sourceType,
            'recordId' => $recordId,
            'slot' => $slot,
            'name' => $fileName,
            'type' => (string)($file['type'] ?? 'application/octet-stream'),
            'size' => strlen($bytes),
            'dataUrl' => $dataUrl,
            'reference' => $reference,
            'serviceKey' => $serviceKey,
            'serviceName' => $serviceName,
            'caseId' => $caseId,
        ];
    }

    public static function decode(string $dataUrl): string
    {
        if (!preg_match('~^data:([a-zA-Z0-9.+/-]+);base64,([A-Za-z0-9+/=]+)$~', $dataUrl, $match)) return '';
        $bytes = base64_decode($match[2], true);
        return $bytes === false ? '' : $bytes;
    }
}
