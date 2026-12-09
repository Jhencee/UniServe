<?php

namespace App\Http\Controllers;

use App\Support\{ConfidentialFileAccess, ServicePrivacy, StaffAuth, SystemAudit};
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

class ConfidentialFileAccessController extends Controller
{
    private function requireSchema(): void
    {
        abort_unless(ConfidentialFileAccess::ready(), 503, 'Confidential file access is unavailable until its database migration is applied.');
    }

    private function lockSource(string $sourceType, string $recordId): void
    {
        $table = match ($sourceType) { 'appointment' => 'shared_appointments', 'transaction' => 'shared_transactions', 'queue' => 'queues', default => null };
        abort_unless($table, 404);
        $row = DB::table($table)->where('id', $recordId)->lockForUpdate()->first();
        abort_unless($row, 404, 'The associated record is unavailable.');
    }

    public function catalog(Request $request)
    {
        $user = StaffAuth::user($request, 'ADMIN');
        $this->requireSchema();
        $data = $request->validate([
            'sourceType' => 'required|in:appointment,transaction,queue',
            'recordId' => 'required|string|max:80',
        ]);
        $context = ConfidentialFileAccess::resolve($data['sourceType'], $data['recordId'], '');
        abort_unless($context && ConfidentialFileAccess::eligible($user, $context), 403, 'This confidential file is not available for access requests.');
        return response()->json([
            'reference' => $context['reference'],
            'serviceName' => $context['serviceName'],
            'files' => array_map(fn(array $file) => $this->fileState($file, $user->id), $context['files']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $user = StaffAuth::user($request);
        abort_unless(in_array($user->role, ['ADMIN', 'SUPER_ADMIN'], true), 403);
        $this->requireSchema();
        $rows = DB::table('confidential_file_requests as r')
            ->leftJoin('staff_users as u', 'u.id', '=', 'r.requester_id')
            ->when($user->role === 'ADMIN', fn($query) => $query->where('r.requester_id', $user->id))
            ->when($request->filled('requestId'), fn($query) => $query->where('r.id', $request->query('requestId')))
            ->orderByDesc('r.created_at')->limit(200)
            ->get(['r.*', 'u.full_name as requester_name', 'u.is_active as requester_active', 'u.confidential_access as requester_confidential_access']);

        $items = $rows->map(function ($row) use ($user) {
            $this->closeEndedSessionRequest($row);
            if($row->status==='Pending Approval'&&\App\Support\StaffSessions::isActive($row->session_hash,(string)$row->requester_id)&&!$this->requestMatchesCurrentFile($row)){
                if($this->cancelPendingRequest($row,'The file or underlying case authorization changed before review.','Confidential file request cancelled after authorization changed'))$row->status='Cancelled';
                else $row->status=DB::table('confidential_file_requests')->where('id',$row->id)->value('status')??$row->status;
            }
            if($row->status==='Pending Approval'&&!\App\Support\StaffSessions::isActive($row->session_hash,(string)$row->requester_id))$row->status='Cancelled';
            $grant = DB::table('confidential_file_permissions')->where('request_id', $row->id)->first();
            $sessionActive=$grant?\App\Support\StaffSessions::isActive($grant->session_hash,(string)$row->requester_id):false;
            if($grant&&!$grant->revoked_at&&(now()->greaterThanOrEqualTo($grant->expires_at)||!$sessionActive))$this->recordExpirationOnce($grant);
            if($grant&&!$grant->revoked_at&&now()->lessThan($grant->expires_at)&&$sessionActive&&!$this->grantMatchesCurrentFile($row,$grant)){
                $this->invalidateGrant($grant,$row,'The file or underlying confidential case authorization changed.');
                $grant->revoked_at=now();$grant->revocation_reason='The file or underlying confidential case authorization changed.';
            }
            $accessStatus = !$grant ? null : ($grant->revoked_at ? 'Revoked' : (now()->greaterThanOrEqualTo($grant->expires_at)||!$sessionActive ? 'Expired' : 'Access Granted'));
            $canRevoke = $user->role === 'SUPER_ADMIN' && $accessStatus === 'Access Granted';
            return [
                'id' => $row->id, 'fileId' => $row->file_id, 'fileName' => $row->file_name,
                'sourceType' => $row->source_type, 'recordId' => $row->record_id, 'fileSlot' => $row->file_slot,
                'caseId' => $row->case_id, 'reference' => $row->reference, 'serviceName' => $row->service_name,
                'requesterId' => $row->requester_id, 'requesterName' => $row->requester_name ?: 'Former Admin',
                'createdAt' => $row->created_at,
                'reason' => $row->reason, 'requestStatus' => $row->status,
                'decisionBy' => $row->decision_by, 'decisionAt' => $row->decision_at,
                'decisionReason' => $row->decision_reason, 'durationMinutes' => $row->duration_minutes,
                'accessStatus' => $accessStatus, 'permissionId' => $grant->id ?? null,
                'expiresAt' => $grant->expires_at ?? null, 'allowDownload' => (bool)($grant->allow_download ?? false),
                'revokedAt' => $grant->revoked_at ?? null, 'revocationReason' => $grant->revocation_reason ?? null,
                'canRevoke' => $canRevoke,
            ];
        })->values();

        return response()->json(['requests' => $items, 'approver' => $user->role === 'SUPER_ADMIN'])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $user = StaffAuth::user($request, 'ADMIN');
        $this->requireSchema();
        $data = $request->validate([
            'sourceType' => 'required|in:appointment,transaction,queue',
            'recordId' => 'required|string|max:80', 'fileSlot' => 'required|string|max:120',
            'fileId' => 'required|regex:/^[a-f0-9]{64}$/', 'reason' => 'required|string|min:5|max:500',
        ]);

        try {
            $result = DB::transaction(function () use ($user, $data) {
                $lockedUser=DB::table('staff_users')->where('id',$user->id)->where('role','ADMIN')->lockForUpdate()->first();
                abort_unless($lockedUser&&$lockedUser->is_active&&$lockedUser->confidential_access,403,'You are no longer eligible to request confidential files.');
                abort_unless(\App\Support\StaffSessions::isActive(hash('sha256',(string)request()->bearerToken()),(string)$lockedUser->id),401,'Your session has ended. Sign in again before requesting access.');
                $this->lockSource($data['sourceType'], $data['recordId']);
                $context = ConfidentialFileAccess::resolve($data['sourceType'], $data['recordId'], $data['fileSlot']);
                abort_unless($context && ConfidentialFileAccess::eligible($lockedUser, $context), 403, 'You are no longer eligible to request this file.');
                $file = ConfidentialFileAccess::findFile($context, $data['fileSlot']);
                abort_unless($file && hash_equals($file['fileId'], $data['fileId']), 409, 'This file changed. Refresh the record and try again.');

                DB::table('confidential_cases')->insertOrIgnore([
                    'id' => $context['caseId'], 'code' => $context['reference'], 'created_at' => now(), 'updated_at' => now(),
                ]);
                $case = DB::table('confidential_cases')->where('id', $context['caseId'])->lockForUpdate()->first();
                abort_unless($case, 409, 'The associated record is unavailable.');
                $context = ConfidentialFileAccess::resolve($data['sourceType'], $data['recordId'], $data['fileSlot']);
                abort_unless($context && ConfidentialFileAccess::eligible($lockedUser, $context), 403, 'Your access to this record changed.');
                $file = ConfidentialFileAccess::findFile($context, $data['fileSlot']);
                abort_unless($file && hash_equals($file['fileId'], $data['fileId']), 409, 'This file changed. Refresh the record and try again.');

                $existing = DB::table('confidential_file_requests')->where('requester_id', $user->id)->where('file_id', $file['fileId'])
                    ->whereIn('status', ['Pending Approval', 'Approved'])->orderByDesc('created_at')->first();
                if($existing&&$existing->status==='Pending Approval')$this->closeEndedSessionRequest($existing);
                $existing = DB::table('confidential_file_requests')->where('requester_id', $user->id)->where('file_id', $file['fileId'])
                    ->whereIn('status', ['Pending Approval', 'Approved'])->orderByDesc('created_at')->first();
                if ($existing && $existing->status === 'Pending Approval') abort(409, 'A request for this file is already pending.');
                $sessionHash=hash('sha256',(string)request()->bearerToken());
                $activeGrant=DB::table('confidential_file_permissions as p')->join('confidential_file_requests as r','r.id','=','p.request_id')
                    ->where('p.requester_id',$lockedUser->id)->where('p.file_id',$file['fileId'])->where('r.status','Approved')
                    ->where('p.session_hash',$sessionHash)->whereNull('p.revoked_at')->where('p.expires_at','>',now())->exists();
                abort_if($activeGrant&&\App\Support\StaffSessions::isActive($sessionHash,(string)$lockedUser->id),409,'You already have active access to this file.');

                $id = (string) Str::uuid();
                DB::table('confidential_file_requests')->insert([
                    'id' => $id, 'file_id' => $file['fileId'], 'source_type' => $data['sourceType'],
                    'record_id' => $data['recordId'], 'file_slot' => $data['fileSlot'], 'file_version' => $file['version'],
                    'eligibility_version' => ConfidentialFileAccess::eligibilityVersion($lockedUser, $context),
                    'case_id' => $context['caseId'], 'service_key' => $context['serviceKey'], 'file_name' => $file['name'],
                    'mime_type' => $file['type'], 'file_size' => $file['size'], 'reference' => $context['reference'],
                    'service_name' => $context['serviceName'], 'requester_id' => $user->id, 'reason' => trim($data['reason']),
                    'session_hash' => hash('sha256', (string)request()->bearerToken()),
                    'status' => 'Pending Approval', 'pending_key' => hash('sha256', $user->id."\0".$file['fileId']),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                SystemAudit::record($user, 'Confidential', 'Confidential file access requested', $context['reference'], [
                    ['field' => 'Access request', 'from' => '', 'to' => $id],
                    ['field' => 'File identifier', 'from' => '', 'to' => $file['fileId']],
                    ['field' => 'Reason', 'from' => '', 'to' => trim($data['reason'])],
                    ['field' => 'Outcome', 'from' => '', 'to' => 'Pending Approval'],
                ]);
                request()->attributes->set('system_audit_recorded', true);
                return ['id' => $id];
            });
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'pending_key')) abort(409, 'A request for this file is already pending.');
            throw $exception;
        }
        return response()->json($result, 201)->header('Cache-Control', 'no-store');
    }

    public function review(Request $request, string $id)
    {
        $approver = StaffAuth::user($request, 'SUPER_ADMIN');
        $this->requireSchema();
        $data = $request->validate([
            'decision' => 'required|in:Approved,Declined',
            'minutes' => 'required_if:decision,Approved|nullable|integer|in:5,10,15,30',
            'allowDownload' => 'sometimes|boolean',
            'reason' => 'required_if:decision,Declined|nullable|string|min:5|max:500',
        ]);
        $requesterId=DB::table('confidential_file_requests')->where('id',$id)->value('requester_id');abort_unless($requesterId,404,'Access request not found.');
        $endedSession=false;$staleFile=false;
        DB::transaction(function () use ($approver, $data, $id, $requesterId, &$endedSession, &$staleFile) {
            $admin = DB::table('staff_users')->where('id', $requesterId)->where('role', 'ADMIN')->lockForUpdate()->first();
            abort_unless($admin, 409, 'The requesting Admin account is no longer available.');
            $row = DB::table('confidential_file_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404, 'Access request not found.');
            abort_unless($row->status === 'Pending Approval', 409, 'This request has already been reviewed.');
            abort_unless($row->requester_id !== $approver->id, 403, 'You cannot review your own request.');
            abort_unless($row->requester_id===$requesterId,409,'The request changed. Refresh and try again.');
            $current = null;
            if(!\App\Support\StaffSessions::isActive($row->session_hash,(string)$admin->id)){
                $this->closeEndedSessionRequest($row);$endedSession=true;return;
            }
            if ($data['decision'] === 'Approved') {
                abort_unless($admin->is_active && $admin->confidential_access, 409, 'The requesting Admin is no longer eligible.');
                $this->lockSource($row->source_type, $row->record_id);
                DB::table('confidential_cases')->where('id', $row->case_id)->lockForUpdate()->first();
                $context = ConfidentialFileAccess::resolve($row->source_type, $row->record_id, $row->file_slot);
                $assignmentKey = (string)($context['assignmentKey'] ?? '');
                if ($assignmentKey !== '' && \Illuminate\Support\Facades\Schema::hasTable('personnel_assignments')) {
                    DB::table('personnel_assignments')->where('id', $assignmentKey)->lockForUpdate()->first();
                }
                $current = ConfidentialFileAccess::currentFile($row);
                if(!$current){
                    $reason='The file or underlying case authorization changed before review.';$now=now();
                    $changed=DB::table('confidential_file_requests')->where('id',$row->id)->where('status','Pending Approval')
                        ->update(['status'=>'Cancelled','pending_key'=>null,'decision_at'=>$now,'decision_reason'=>$reason,'updated_at'=>$now]);
                    if($changed)SystemAudit::record((object)['id'=>'system','full_name'=>'UniServe'],'Confidential','Confidential file request cancelled after authorization changed',$row->reference,[
                        ['field'=>'Access request','from'=>'','to'=>$row->id],['field'=>'File identifier','from'=>'','to'=>$row->file_id],['field'=>'Outcome','from'=>'Pending Approval','to'=>'Cancelled'],['field'=>'Reason','from'=>'','to'=>$reason]
                    ]);
                    $staleFile=true;return;
                }
            }

            $now = now();
            if ($data['decision'] === 'Approved') {
                $minutes = (int)$data['minutes'];
                DB::table('confidential_file_permissions')->insert([
                    'id' => (string)Str::uuid(), 'request_id' => $row->id, 'requester_id' => $row->requester_id,
                    'file_id' => $row->file_id, 'file_version' => $row->file_version,
                    'eligibility_version' => $row->eligibility_version,
                    'session_hash' => $row->session_hash,
                    'allow_download' => (bool)($data['allowDownload'] ?? false), 'approved_by' => $approver->id,
                    'approved_at' => $now, 'expires_at' => $now->copy()->addMinutes($minutes),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('confidential_file_requests')->where('id', $row->id)->update([
                'status' => $data['decision'], 'pending_key' => null, 'decision_by' => $approver->id,
                'decision_at' => $now, 'decision_reason' => $data['decision'] === 'Declined' ? trim($data['reason']) : null,
                'duration_minutes' => $data['decision'] === 'Approved' ? (int)$data['minutes'] : null,
                'updated_at' => $now,
            ]);
            SystemAudit::record($approver, 'Confidential', $data['decision'] === 'Approved' ? 'Confidential file access approved' : 'Confidential file access declined', $row->reference, [
                ['field' => 'Access request', 'from' => '', 'to' => $row->id],
                ['field' => 'File identifier', 'from' => '', 'to' => $row->file_id],
                ['field' => 'Requesting Admin', 'from' => '', 'to' => (string)$row->requester_id],
                ['field' => 'Decision', 'from' => 'Pending Approval', 'to' => $data['decision']],
                ['field' => 'Access scope', 'from' => '', 'to' => $data['decision'] === 'Approved' ? ((bool)($data['allowDownload'] ?? false) ? 'View and download' : 'View only') : 'Not granted'],
                ['field' => 'Duration', 'from' => '', 'to' => $data['decision'] === 'Approved' ? ((int)$data['minutes']).' minutes' : 'Not applicable'],
                ...($data['decision'] === 'Declined' ? [['field' => 'Reason', 'from' => '', 'to' => trim($data['reason'])]] : []),
            ]);
            request()->attributes->set('system_audit_recorded', true);
        });
        abort_if($endedSession,409,'The requesting Admin session ended. The request was cancelled; ask the Admin to submit a new request.');
        abort_if($staleFile,409,'The file or underlying authorization changed. The request was cancelled.');
        return response()->json(['saved' => true])->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $request, string $id)
    {
        $user = StaffAuth::user($request, 'ADMIN');
        $this->requireSchema();
        DB::transaction(function () use ($user, $id) {
            $row = DB::table('confidential_file_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->requester_id === $user->id, 404);
            abort_unless($row->status === 'Pending Approval', 409, 'Only pending requests can be cancelled.');
            DB::table('confidential_file_requests')->where('id', $id)->update(['status' => 'Cancelled', 'pending_key' => null, 'updated_at' => now()]);
            SystemAudit::record($user, 'Confidential', 'Confidential file access request cancelled', $row->reference, [
                ['field' => 'Access request', 'from' => '', 'to' => $id], ['field' => 'File identifier', 'from' => '', 'to' => $row->file_id],
            ]);
            request()->attributes->set('system_audit_recorded', true);
        });
        return response()->json(['saved' => true])->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, string $id)
    {
        $approver = StaffAuth::user($request, 'SUPER_ADMIN');
        $this->requireSchema();
        $data = $request->validate(['reason' => 'required|string|min:5|max:500']);
        $permission=DB::table('confidential_file_permissions')->where('id',$id)->first(['requester_id','request_id']);
        abort_unless($permission,404,'File permission not found.');
        $requesterId=(string)$permission->requester_id;
        DB::transaction(function () use ($approver, $id, $data, $requesterId, $permission) {
            DB::table('staff_users')->where('id',$requesterId)->lockForUpdate()->first();
            $row = DB::table('confidential_file_requests')->where('id', $permission->request_id)->lockForUpdate()->first();
            $grant = DB::table('confidential_file_permissions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($grant&&$grant->requester_id===$requesterId,404,'File permission not found.');
            abort_unless($row && $grant->request_id===$row->id, 409, 'The approved request is no longer available.');
            abort_unless($row && $row->status === 'Approved', 409, 'The approved request is no longer available.');
            abort_unless(!$grant->revoked_at && now()->lessThan($grant->expires_at), 409, 'This permission is no longer active.');
            DB::table('confidential_file_permissions')->where('id', $id)->update(['revoked_at' => now(), 'revocation_reason' => trim($data['reason']), 'updated_at' => now()]);
            SystemAudit::record($approver, 'Confidential', 'Confidential file access revoked', $row->reference, [
                ['field' => 'Access request', 'from' => '', 'to' => $row->id], ['field' => 'File identifier', 'from' => '', 'to' => $row->file_id],
                ['field' => 'Reason', 'from' => '', 'to' => trim($data['reason'])],
            ]);
            request()->attributes->set('system_audit_recorded', true);
        });
        return response()->json(['saved' => true])->header('Cache-Control', 'no-store');
    }

    public function serve(Request $request, string $id, string $operation)
    {
        $user = StaffAuth::user($request, 'ADMIN');
        $this->requireSchema();
        abort_unless(in_array($operation, ['view', 'download'], true), 404);
        $grant = DB::table('confidential_file_permissions as p')->join('confidential_file_requests as r', 'r.id', '=', 'p.request_id')
            ->where('p.id', $id)->where('p.requester_id', $user->id)->where('r.requester_id', $user->id)
            ->where('r.status', 'Approved')
            ->first(['p.*', 'r.id as access_request_id', 'r.file_id as requested_file_id', 'r.file_version as requested_file_version', 'r.source_type', 'r.record_id', 'r.file_slot', 'r.reference', 'r.file_name', 'r.service_key', 'r.duration_minutes']);
        if (!$grant) $this->deny($user, $id, $operation, null, 403, 'File access has expired or is unavailable.');
        if ($grant->revoked_at) $this->deny($user, $id, $operation, $grant, 403, 'File access has expired or is unavailable.');
        if (now()->greaterThanOrEqualTo($grant->expires_at)) {
            $this->recordExpirationOnce($grant);
            $this->deny($user, $id, $operation, $grant, 403, 'File access has expired or is unavailable.');
        }
        if (!hash_equals((string)$grant->session_hash, hash('sha256', (string)$request->bearerToken())) || !\App\Support\StaffSessions::isActive($grant->session_hash, (string)$user->id)) $this->deny($user, $id, $operation, $grant, 403, 'File access has expired or is unavailable.');
        if ($operation === 'download' && !$grant->allow_download) $this->deny($user, $id, $operation, $grant, 403, 'Download permission was not approved.');
        $admin = DB::table('staff_users')->where('id', $user->id)->first();
        try{$context = ConfidentialFileAccess::resolve($grant->source_type, $grant->record_id, $grant->file_slot);}catch(\Throwable){$context=null;}
        $eligible=$admin&&$context&&ConfidentialFileAccess::eligible($admin,$context)
            &&hash_equals((string)$grant->eligibility_version,ConfidentialFileAccess::eligibilityVersion($admin,$context));
        $file = $context ? ConfidentialFileAccess::findFile($context, $grant->file_slot) : null;
        if(!$eligible||!$file||!hash_equals((string)$grant->file_id,(string)$file['fileId'])||!hash_equals((string)$grant->file_version,(string)$file['version'])){
            $this->invalidateGrant($grant,(object)['id'=>$grant->access_request_id,'reference'=>$grant->reference,'file_id'=>$grant->file_id],'The file or underlying confidential case authorization changed.');
            $this->deny($user, $id, $operation, $grant, 410, 'This file was replaced or is no longer available.');
        }
        $bytes = ConfidentialFileAccess::decode($file['dataUrl']);
        if ($bytes === '' || strlen($bytes) !== (int)$file['size']) $this->deny($user, $id, $operation, $grant, 410, 'This file is unavailable.');

        $start = 0; $end = strlen($bytes) - 1; $status = 200;
        $range = $request->header('Range');
        if ($range !== null) {
            if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $match) || ($match[1] === '' && $match[2] === '')) {
                return response('', 416, ['Content-Range' => 'bytes */'.strlen($bytes), 'Cache-Control' => 'private, no-store']);
            }
            if ($match[1] === '') { $length = min((int)$match[2], strlen($bytes)); $start = strlen($bytes) - $length; }
            else { $start = (int)$match[1]; if ($match[2] !== '') $end = min((int)$match[2], $end); }
            if ($start > $end || $start >= strlen($bytes)) $this->deny($user, $id, $operation, $grant, 416, 'Requested file range is unavailable.');
            $status = 206;
        }
        $length = $end - $start + 1;
        $disposition = $operation === 'download' ? 'attachment' : 'inline';
        $name = preg_replace('/[\r\n"\\\\]/u', '_', $file['name']) ?: 'confidential-file';
        $headers = [
            'Content-Type' => $file['type'] ?: 'application/octet-stream',
            'Content-Length' => (string)$length,
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $name),
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff', 'Accept-Ranges' => 'bytes',
        ];
        if ($status === 206) $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.strlen($bytes);
        $auditKey = 'confidential-file-served:'.$grant->id.':'.$operation.':'.now()->format('YmdHi');
        if (\Illuminate\Support\Facades\Cache::add($auditKey, true, 70)) {
            SystemAudit::record($user, 'Confidential', $operation === 'download' ? 'Confidential file downloaded' : 'Confidential file viewed', $grant->reference, [
                ['field' => 'Access request', 'from' => '', 'to' => $grant->access_request_id],
                ['field' => 'File identifier', 'from' => '', 'to' => $grant->file_id],
                ['field' => 'Access scope', 'from' => '', 'to' => $operation],
                ['field' => 'Permission duration', 'from' => '', 'to' => (string)$grant->duration_minutes.' minutes'],
                ['field' => 'Outcome', 'from' => '', 'to' => $status === 206 ? 'Served partial content' : 'Served'],
            ]);
        }
        return response(substr($bytes, $start, $length), $status, $headers);
    }

    private function fileState(array $file, string $requesterId): array
    {
        $row = DB::table('confidential_file_requests')->where('requester_id', $requesterId)->where('file_id', $file['fileId'])->orderByDesc('created_at')->first();
        if($row&&$row->status==='Pending Approval'){
            $this->closeEndedSessionRequest($row);
            if($row->status==='Pending Approval'&&\App\Support\StaffSessions::isActive((string)$row->session_hash,$requesterId)&&!$this->requestMatchesCurrentFile($row)){
                if($this->cancelPendingRequest($row,'The file or underlying case authorization changed before review.','Confidential file request cancelled after authorization changed'))$row->status='Cancelled';
                else $row->status=DB::table('confidential_file_requests')->where('id',$row->id)->value('status')??$row->status;
            }
            if(!\App\Support\StaffSessions::isActive($row->session_hash,$requesterId))$row->status='Cancelled';
        }
        $grant = $row ? DB::table('confidential_file_permissions')->where('request_id', $row->id)->first() : null;
        $sessionActive=$grant?\App\Support\StaffSessions::isActive($grant->session_hash,$requesterId):false;
        if($row&&$grant&&!$grant->revoked_at&&now()->lessThan($grant->expires_at)&&$sessionActive&&!$this->grantMatchesCurrentFile($row,$grant)){
            $this->invalidateGrant($grant,$row,'The file or underlying confidential case authorization changed.');
            $grant->revoked_at=now();$grant->revocation_reason='The file or underlying confidential case authorization changed.';
        }
        if ($grant && !$grant->revoked_at && (now()->greaterThanOrEqualTo($grant->expires_at)||!$sessionActive)) $this->recordExpirationOnce($grant);
        $accessStatus = !$grant ? null : ($grant->revoked_at ? 'Revoked' : (now()->greaterThanOrEqualTo($grant->expires_at)||!$sessionActive ? 'Expired' : 'Access Granted'));
        return [
            // Before approval expose only the filename and opaque identifiers required to
            // submit a request; MIME type, size, preview bytes and storage data stay private.
            'fileId' => $file['fileId'], 'slot' => $file['slot'], 'name' => $file['name'],
            'requestStatus' => $row->status ?? null, 'accessStatus' => $accessStatus,
            'expiresAt' => $grant->expires_at ?? null, 'allowDownload' => (bool)($grant->allow_download ?? false),
            'permissionId' => $grant->id ?? null, 'requestId' => $row->id ?? null,
            'decisionReason' => $row->decision_reason ?? null,
        ];
    }

    private function closeEndedSessionRequest(object $row): bool
    {
        if($row->status!=='Pending Approval'||\App\Support\StaffSessions::isActive((string)$row->session_hash,(string)$row->requester_id))return false;
        return $this->cancelPendingRequest($row,'The requesting Admin session ended before review.','Confidential file request cancelled after session ended');
    }

    private function requestMatchesCurrentFile(object $row): bool
    {
        try{return ConfidentialFileAccess::currentFile($row)!==null;}catch(\Throwable){return false;}
    }

    private function cancelPendingRequest(object $row,string $reason,string $action): bool
    {
        $now=now();
        $changed=DB::table('confidential_file_requests')->where('id',$row->id)->where('status','Pending Approval')
            ->update(['status'=>'Cancelled','pending_key'=>null,'decision_at'=>$now,'decision_reason'=>$reason,'updated_at'=>$now]);
        if($changed)SystemAudit::record((object)['id'=>'system','full_name'=>'UniServe'],'Confidential',$action,$row->reference,[
            ['field'=>'Access request','from'=>'','to'=>$row->id],['field'=>'File identifier','from'=>'','to'=>$row->file_id],['field'=>'Outcome','from'=>'Pending Approval','to'=>'Cancelled'],['field'=>'Reason','from'=>'','to'=>$reason],
        ]);
        return (bool)$changed;
    }

    private function recordExpirationOnce(object $grant): void
    {
        $changed = DB::table('confidential_file_permissions')->where('id', $grant->id)->whereNull('expired_audited_at')
            ->update(['expired_audited_at' => now(), 'updated_at' => now()]);
        if (!$changed) return;
        $requestRow = DB::table('confidential_file_requests')->where('id', $grant->request_id)->first();
        if (!$requestRow) return;
        SystemAudit::record((object)['id' => 'system', 'full_name' => 'UniServe'], 'Confidential', 'Confidential file permission expired', $requestRow->reference, [
            ['field' => 'Access request', 'from' => '', 'to' => $requestRow->id],
            ['field' => 'File identifier', 'from' => '', 'to' => $requestRow->file_id],
            ['field' => 'Outcome', 'from' => '', 'to' => 'Expired'],
        ]);
    }

    private function grantMatchesCurrentFile(object $requestRow,object $grant): bool
    {
        try{
            $file=ConfidentialFileAccess::currentFile($requestRow);
            return $file&&hash_equals((string)$grant->request_id,(string)$requestRow->id)
                &&hash_equals((string)$grant->file_id,(string)$file['fileId'])
                &&hash_equals((string)$grant->file_version,(string)$file['version']);
        }catch(\Throwable){return false;}
    }

    private function invalidateGrant(object $grant,object $requestRow,string $reason): void
    {
        $changed=DB::table('confidential_file_permissions')->where('id',$grant->id)->whereNull('revoked_at')
            ->update(['revoked_at'=>now(),'revocation_reason'=>$reason,'updated_at'=>now()]);
        if(!$changed)return;
        SystemAudit::record((object)['id'=>'system','full_name'=>'UniServe'],'Confidential','File access invalidated after authorization changed',$requestRow->reference??'Confidential file',[
            ['field'=>'Access request','from'=>'','to'=>$requestRow->id??$grant->access_request_id??$grant->request_id],
            ['field'=>'File identifier','from'=>'','to'=>$requestRow->file_id??$grant->file_id],
            ['field'=>'Reason','from'=>'','to'=>$reason],['field'=>'Outcome','from'=>'Access Granted','to'=>'Revoked'],
        ]);
    }

    private function deny(object $user, string $permissionId, string $operation, ?object $grant, int $status, string $message): never
    {
        $key = 'confidential-file-denied:'.hash('sha256', $user->id.'|'.$permissionId.'|'.$operation.'|'.$status.'|'.now()->format('YmdHi'));
        if (\Illuminate\Support\Facades\Cache::add($key, true, 70)) {
            SystemAudit::record($user, 'Confidential', 'Unauthorized confidential file access attempt', $grant->reference ?? 'Confidential file permission', [
                ['field' => 'Access request', 'from' => '', 'to' => $grant->access_request_id ?? 'Unavailable'],
                ['field' => 'File permission', 'from' => '', 'to' => $permissionId],
                ['field' => 'Operation', 'from' => '', 'to' => $operation],
                ['field' => 'Outcome', 'from' => '', 'to' => 'Denied ('.$status.')'],
            ]);
        }
        abort($status, $message);
    }
}
