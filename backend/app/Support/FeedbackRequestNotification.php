<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Keeps the voluntary feedback request outbox entry aligned with shared eligibility. */
final class FeedbackRequestNotification
{
    public static function capture(?object $row): bool
    {
        if (!$row || empty($row->portal_payload)) return false;
        $queue = QueueData::read($row->portal_payload);
        return FeedbackEligibility::eligible($queue, $row->status, (string) $row->id);
    }

    /** Re-read after a completion/pickup/case event so every workflow uses the same current record. */
    public static function reevaluate(string $queueId, bool $wasEligible): void
    {
        $row = DB::table('queues')->where('id', $queueId)->first();
        if (!$row || empty($row->portal_payload)) return;
        $queue = QueueData::read($row->portal_payload);
        $eligible = FeedbackEligibility::eligible($queue, $row->status, (string) $row->id);
        self::sync($row, $queue, $eligible && !$wasEligible);
    }

    public static function sync(object $row, array $queue, bool $becameEligible = false): void
    {
        if (!DB::getSchemaBuilder()->hasTable('notification_outbox')) return;
        $dedup = hash('sha256', 'feedback-required|'.$row->id);
        $outbox = DB::table('notification_outbox')->where('dedup_key', $dedup)->lockForUpdate()->first();
        $eligible = FeedbackEligibility::eligible($queue, $row->status, (string) $row->id);
        if (!$eligible || !filter_var($queue['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            if ($outbox && in_array($outbox->status, ['pending','paused','failed'], true)) {
                DB::table('notification_outbox')->where('id', $outbox->id)->update(['status' => 'superseded', 'updated_at' => now()]);
            }
            return;
        }
        // Do not reset an existing pending schedule or retry counter when unrelated
        // queue metadata changes; the outbox retains its delivery/retry semantics.
        if ($outbox && $outbox->status !== 'superseded') return;
        if (!$becameEligible) return;
        $body = 'Hi '.($queue['name'] ?? 'Visitor').",\n\nYou may share feedback about your completed service transaction. Participation is voluntary. Personal information shared will be kept confidential, and you may choose not to answer the form.\n\nService: ".($queue['serviceLabel'] ?? $queue['serviceKey'] ?? 'Service')."\nVisit ID: ".($queue['visitId'] ?? '')."\n\nThe secure feedback link expires in ".(int) config('feedback.email_link_days', 7)." days.\n\nOffice of Student Services";
        $fields = PrivateNotification::fields($queue['email'], 'Feedback requested', $body) + [
            'visit_id' => $queue['visitId'] ?? null,
            'scheduled_at' => now(),
            'send_at' => now()->addDay(),
            'kind' => 'feedback-required',
            'dedup_key' => $dedup,
            'actor_id' => 'system',
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if ($outbox) {
            unset($fields['created_at'], $fields['kind'], $fields['dedup_key']);
            DB::table('notification_outbox')->where('id', $outbox->id)->update($fields + ['status' => 'pending', 'attempts' => 0, 'last_error' => null]);
        } else {
            DB::table('notification_outbox')->insertOrIgnore($fields);
        }
    }
}
