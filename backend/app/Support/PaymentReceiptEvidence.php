<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Crypt, DB, Schema};

final class PaymentReceiptEvidence
{
    /** Return only receipt evidence that belongs to this exact service period. */
    public static function state(string $key, string $serviceKey, array $data): array
    {
        if (!Schema::hasColumn('personnel_assignments', 'receipt_evidence_payload')
            || !Schema::hasColumn('personnel_assignments', 'receipt_evidence_revision')) {
            return ['status' => 'unavailable', 'receivedAt' => null];
        }

        $row = DB::table('personnel_assignments')->where('id', $key)->first();
        if (!$row || !$row->receipt_evidence_payload) return ['status' => 'pending', 'receivedAt' => null];

        try {
            $payload = json_decode(Crypt::decryptString($row->receipt_evidence_payload), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return ['status' => 'review', 'receivedAt' => null];
        }
        if (!is_array($payload) || ($payload['version'] ?? null) !== 1 || ($payload['key'] ?? null) !== $key || !is_array($payload['history'] ?? null)) {
            return ['status' => 'review', 'receivedAt' => null];
        }

        $transferRevision = (int) ($data['transferRevision'] ?? 0);
        $requirements = $data['requirementsSnapshot'] ?? null;
        if (!is_array($requirements) || ($requirements['serviceKey'] ?? null) !== $serviceKey) {
            return ['status' => 'review', 'receivedAt' => null];
        }
        $matched = [];
        foreach ($payload['history'] as $index => $entry) {
            if (!is_array($entry) || ($entry['kind'] ?? null) !== 'payment'
                || ($entry['serviceKey'] ?? null) !== $serviceKey
                || (int) ($entry['transferRevision'] ?? -1) !== $transferRevision) continue;
            if (!empty($entry['unverified']) || ($entry['requirementsSnapshot'] ?? null) !== $requirements
                || empty($entry['recordedBy']) || empty($entry['evidence']) || mb_strlen(trim((string) $entry['evidence'])) < 10) {
                return ['status' => 'review', 'receivedAt' => null];
            }
            try {
                $eventAt = CarbonImmutable::parse($entry['eventAt'] ?? '');
                $recordedAt = CarbonImmutable::parse($entry['recordedAt'] ?? '');
                if ($eventAt->isFuture() || $recordedAt->isFuture()) return ['status' => 'review', 'receivedAt' => null];
            } catch (\Throwable) {
                return ['status' => 'review', 'receivedAt' => null];
            }
            $matched[] = ['index' => $index, 'entry' => $entry];
        }

        if (!$matched) return ['status' => 'pending', 'receivedAt' => null];
        $priorIndices=[];
        foreach ($matched as $position => $item) {
            if ($position > 0 && (!isset($item['entry']['correctionOf']) || !in_array($item['entry']['correctionOf'], $priorIndices, true))) {
                return ['status' => 'review', 'receivedAt' => null];
            }
            $priorIndices[]=$item['index'];
        }
        $latest = end($matched)['entry'];
        return ['status' => 'received', 'receivedAt' => $latest['eventAt']];
    }
}
