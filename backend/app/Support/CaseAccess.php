<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

class CaseAccess
{
    public static function canEdit(object $user, string $id): bool
    {
        $case = DB::table('confidential_cases')->where('id', $id)->first();
        return $case && self::canView($user, $id);
    }

    public static function canEditAppointment(object $user, object $appointment): bool
    {
        if (!ServicePrivacy::confidential($appointment->service_key)) return true;
        if ($appointment->queue_id) {
            $row = DB::table('queues')->where('id', $appointment->queue_id)->first();
            $queue = $row ? QueueData::read($row->portal_payload) : [];
            $caseId = $queue['transactionId'] ?? DB::table('shared_transactions')->where('queue_id', $appointment->queue_id)->value('id');
            if ($caseId) return self::canEdit($user, $caseId);
            if (($queue['status'] ?? '') === 'Completed') return false;
        }
        $id = 'appointment:'.$appointment->id;
        if ($appointment->status === 'Completed' || !self::canView($user, $id)) return false;
        return self::canEdit($user, $id);
    }

    public static function canView(object $user, string $id): bool
    {
        $case = DB::table('confidential_cases')->where('id', $id)->first();
        // Record access remains limited to the existing permanent case assignment.
        // Temporary file grants are checked only by ConfidentialFileAccess and never
        // expand access to transaction details or other files. The Super Admin holds a case
        // only after taking it over or receiving it by forwarding, and needs no separate permission.
        return $case && $case->assigned_admin_id === $user->id
            && (($user->role ?? null) === 'SUPER_ADMIN' || ($user->confidential_access ?? false));
    }

    public static function canViewAppointment(object $user, object $appointment): bool
    {
        if (!ServicePrivacy::confidential($appointment->service_key)) return true;
        if ($appointment->queue_id) {
            $row = DB::table('queues')->where('id', $appointment->queue_id)->first();
            $queue = $row ? QueueData::read($row->portal_payload) : [];
            $caseId = $queue['transactionId'] ?? DB::table('shared_transactions')->where('queue_id', $appointment->queue_id)->value('id');
            if ($caseId) return self::canView($user, $caseId);
            // Completed confidential visits must never fall back to intake permission.
            if ($appointment->status === 'Completed' || ($queue['status'] ?? '') === 'Completed') return false;
        }
        if ($appointment->status === 'Completed') return false;
        return self::canView($user, 'appointment:'.$appointment->id);
    }

    /** The confidential case id the access checks use for an appointment. */
    public static function appointmentCaseId(object $appointment): string
    {
        if ($appointment->queue_id) {
            $row = DB::table('queues')->where('id', $appointment->queue_id)->first();
            $queue = $row ? QueueData::read($row->portal_payload) : [];
            $caseId = $queue['transactionId'] ?? DB::table('shared_transactions')->where('queue_id', $appointment->queue_id)->value('id');
            if ($caseId) return $caseId;
        }
        return 'appointment:'.$appointment->id;
    }

    public static function queueCaseId(array $queue): string
    {
        return !empty($queue['pickupTransactionId']) ? $queue['pickupTransactionId'] : (!empty($queue['transactionId']) ? $queue['transactionId'] : (!empty($queue['appointmentId']) ? 'appointment:'.$queue['appointmentId'] : 'queue:'.$queue['id']));
    }

    public static function canHandleQueue(object $user, array $queue): bool
    {
        return !ServicePrivacy::confidential($queue['serviceKey'] ?? '') || self::activeQueue($queue) || self::canEdit($user, self::queueCaseId($queue));
    }

    /**
     * A confidential visitor still in an active queue session with no service record yet
     * (a new walk-in or a checked-in appointment). The Admin serving them may check
     * requirements and complete the visit without a case assignment; the record created
     * at completion is protected as usual. Returning visitors linked to an existing
     * transaction (including document pickups) still require the case assignment.
     */
    public static function openQueueSession(array $queue): bool
    {
        return self::activeQueue($queue) && empty($queue['transactionId']) && empty($queue['pickupTransactionId']);
    }

    public static function activeQueue(array $queue): bool
    {
        return in_array($queue['status'] ?? '', ['Waiting','Called','Serving','Skipped','Unfinished'], true);
    }

    public static function walkInIntake(array $queue): bool
    {
        return ($queue['source']??'')==='Walk-in' && empty($queue['appointmentId']) && empty($queue['transactionId']) && empty($queue['pickupTransactionId']);
    }
}
