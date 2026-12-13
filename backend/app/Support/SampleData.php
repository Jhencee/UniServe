<?php
namespace App\Support;

/**
 * Identifies demonstration records created by `php artisan uniserve:sample-data`.
 *
 * Sample rows carry two independent markers:
 *  1. A plain, queryable row id that real records can never produce (real queue,
 *     transaction and log ids are a letter plus lowercase hex; real appointment
 *     references are APT- plus exactly six characters).
 *  2. A `sampleData` block inside the encrypted payload naming the batch.
 * Cleanup requires both, so a genuine record is never matched by accident.
 */
final class SampleData
{
    public const BATCH = 'uniserve-sample-2026-12';
    public const ACTOR_ID = 'sample-data';
    public const ACTOR_NAME = 'Sample data (not OSS staff)';
    public const EMAIL_DOMAIN = 'example.com'; // RFC 2606 reserved: never deliverable.

    /** Row-id patterns, keyed by table. Lengths match the real formats where they are displayed. */
    public const ID_PATTERNS = [
        'queues' => '/^QSMP\d{13}$/',
        'shared_transactions' => '/^TSMP\d{13}$/',
        'shared_visitor_log' => '/^LSMP\d{13}$/',
        'shared_appointments' => '/^APT-SMPL\d{4}$/',
    ];

    /** SQL LIKE prefixes used to narrow candidate rows before the strict checks. */
    public const LIKE_PREFIXES = [
        'queues' => 'QSMP%',
        'shared_transactions' => 'TSMP%',
        'shared_visitor_log' => 'LSMP%',
        'shared_appointments' => 'APT-SMPL%',
    ];

    public static function queueId(int $n): string { return 'QSMP'.str_pad((string) $n, 13, '0', STR_PAD_LEFT); }
    public static function transactionId(int $n): string { return 'TSMP'.str_pad((string) $n, 13, '0', STR_PAD_LEFT); }
    public static function logId(int $n): string { return 'LSMP'.str_pad((string) $n, 13, '0', STR_PAD_LEFT); }
    public static function appointmentId(int $n): string { return 'APT-SMPL'.str_pad((string) $n, 4, '0', STR_PAD_LEFT); }

    /** True for a sample row id or an assignment key such as "queue:QSMP…" / "appointment:APT-SMPL…". */
    public static function isId(?string $id): bool
    {
        $id = (string) $id;
        if (preg_match('/^(queue|appointment|transaction):(.+)$/', $id, $m)) $id = $m[2];
        foreach (self::ID_PATTERNS as $pattern) if (preg_match($pattern, $id)) return true;
        return false;
    }

    public static function marker(): array
    {
        return ['batch' => self::BATCH, 'label' => 'Demonstration record. Not a genuine visitor or office transaction.'];
    }

    public static function hasMarker(?array $payload): bool
    {
        return is_array($payload) && (($payload['sampleData']['batch'] ?? null) === self::BATCH);
    }

    /**
     * True for a sample queue or for a queue carrying sample feedback. Used by every feedback,
     * CSAT and CSM path so demonstration responses never reach official or public figures.
     */
    public static function isSampleQueue(?string $rowId, ?array $queue): bool
    {
        return self::isId($rowId) || self::hasMarker($queue)
            || (is_array($queue) && (($queue['feedback']['sampleData'] ?? null) === self::BATCH));
    }

    /** Extensions recorded on a sample payload, e.g. ['request-actions-v1', 'csm-demo-v1']. */
    public static function extensions(?array $payload): array
    {
        $list = is_array($payload) ? ($payload['sampleData']['extensions'] ?? []) : [];
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
