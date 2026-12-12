<?php
namespace App\Http\Controllers;
use App\Support\StaffAuth;
use App\Support\SystemAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
class ConfidentialAccessController extends Controller {
    public function approvals(Request $r) {
        $u=StaffAuth::user($r,'ADMIN');
        $approvals=collect();
        if(\App\Support\ConfidentialFileAccess::ready())$approvals=DB::table('confidential_file_requests as r')->leftJoin('confidential_file_permissions as p','p.request_id','=','r.id')
            ->where('r.requester_id',$u->id)->whereIn('r.status',['Approved','Declined'])
            ->orderByDesc('r.decision_at')->limit(100)->get(['r.id','r.case_id','r.file_id','r.file_name','r.source_type','r.record_id','r.file_slot','r.reference as code','r.service_name','r.status','r.decision_at as updated_at','r.decision_reason','p.id as permission_id','p.expires_at','p.revoked_at','p.revocation_reason','p.allow_download','p.session_hash','p.expired_audited_at'])
            ->map(function($row)use($u){
                $sessionActive=!empty($row->session_hash)&&\App\Support\StaffSessions::isActive($row->session_hash,(string)$u->id);
                $expired=empty($row->expires_at)||now()->greaterThanOrEqualTo($row->expires_at)||!$sessionActive;
                if($row->status==='Approved'&&!empty($row->permission_id)&&empty($row->revoked_at)&&$expired&&empty($row->expired_audited_at)){
                    $changed=DB::table('confidential_file_permissions')->where('id',$row->permission_id)->whereNull('expired_audited_at')->update(['expired_audited_at'=>now(),'updated_at'=>now()]);
                    if($changed)SystemAudit::record((object)['id'=>'system','full_name'=>'UniServe'],'Confidential','Confidential file permission expired',$row->code,[['field'=>'Access request','from'=>'','to'=>$row->id],['field'=>'File identifier','from'=>'','to'=>$row->file_id],['field'=>'Outcome','from'=>'Access Granted','to'=>'Expired']]);
                }
                $status=$row->status==='Declined'?'Declined':($row->revoked_at?'Revoked':($expired?'Expired':'Access Granted'));
                return (array)$row+['fileRequest'=>true,'scope'=>$row->allow_download?'view,download':'view','accessStatus'=>$status];
            });
        return response()->json(['approvals'=>$approvals->sortByDesc('updated_at')->values()])->header('Cache-Control','private, no-store');
    }
    public function notifications(Request $r) {
        $u=StaffAuth::user($r,'SUPER_ADMIN');
        $requests=collect();
        if(\App\Support\ConfidentialFileAccess::ready()){
            $requests=DB::table('confidential_file_requests as r')->join('staff_users as u','u.id','=','r.requester_id')
                ->where('r.status','Pending Approval')->where('r.requester_id','!=',$u->id)->where('u.is_active',true)
                ->orderByDesc('r.created_at')->limit(200)->get(['r.*','u.full_name as requester_name','u.is_active as requester_active','u.confidential_access as requester_confidential_access'])
                ->filter(function($row){
                    $sessionActive=\App\Support\StaffSessions::isActive((string)$row->session_hash,(string)$row->requester_id);
                    $currentFile=null;try{$currentFile=\App\Support\ConfidentialFileAccess::currentFile($row);}catch(\Throwable){}
                    if($sessionActive&&$row->requester_active&&$row->requester_confidential_access&&$currentFile)return true;
                    $reason=$sessionActive?'The file or underlying case authorization changed before review.':'The requesting Admin session ended before review.';
                    $changed=DB::table('confidential_file_requests')->where('id',$row->id)->where('status','Pending Approval')
                        ->update(['status'=>'Cancelled','pending_key'=>null,'decision_at'=>now(),'decision_reason'=>$reason,'updated_at'=>now()]);
                    if($changed)SystemAudit::record((object)['id'=>'system','full_name'=>'UniServe'],'Confidential','Confidential file request cancelled after authorization changed',$row->reference,[
                        ['field'=>'Access request','from'=>'','to'=>$row->id],['field'=>'File identifier','from'=>'','to'=>$row->file_id],['field'=>'Outcome','from'=>'Pending Approval','to'=>'Cancelled'],['field'=>'Reason','from'=>'','to'=>$reason]
                    ]);
                    return false;
                })
                ->map(fn($row)=>(array)['id'=>$row->id,'created_at'=>$row->created_at,'code'=>$row->reference,'requester_name'=>$row->requester_name]+['scope'=>'file','file_access_request'=>true]);
        }
        return response()->json(['requests'=>$requests->sortByDesc('created_at')->values()])->header('Cache-Control','private, no-store');
    }
    private function permitted(object $u, string $id, string $scope): bool {
        return $scope==='view' && \App\Support\CaseAccess::canView($u,$id);
    }
    public function status(Request $r,string $id) {
        $u=$this->actor($r,true);
        $scope=$r->validate(['scope'=>'sometimes|in:view,print'])['scope']??'view';
        abort_unless($this->permitted($u,$id,$scope),403,'Case access expired or was revoked.');
        return response()->json(['allowed'=>true]);
    }
    /**
     * Audit an assigned Admin opening confidential case details. Authorization uses the unchanged
     * CaseAccess rule (confidential-access permission plus permanent assignment) before anything is
     * recorded; nothing from the case is returned or stored. Repeat calls within a minute are recorded once.
     */
    public function recordView(Request $r,string $id) {
        $u=StaffAuth::user($r,'ADMIN');
        abort_unless(\App\Support\CaseAccess::canView($u,$id),403,'Confidential case assignment is required.');
        $dedupeKey='audit-case-opened:'.$u->id.':'.$id;
        if(\Illuminate\Support\Facades\Cache::add($dedupeKey,true,60)){
            // Release the suppression key if the entry cannot be written, so a retry records it
            // instead of being treated as a duplicate; the failure still surfaces as a server error.
            try{
                $code=DB::table('confidential_cases')->where('id',$id)->value('code');
                SystemAudit::record($u,'Confidential','Confidential case viewed',$code?:$id);
            }catch(\Throwable $exception){
                \Illuminate\Support\Facades\Cache::forget($dedupeKey);
                throw $exception;
            }
        }else $r->attributes->set('system_audit_recorded',true);
        return response()->noContent();
    }
    public function history(Request $r,string $id) {
        $u=$this->actor($r,true);
        abort_unless($this->permitted($u,$id,'view'),403);
        $code=DB::table('confidential_cases')->where('id',$id)->value('code');
        return response()->json(['events'=>DB::table('system_audit')->where('category','Confidential')->whereIn('target',array_filter([$id,$code]))->orderByDesc('created_at')->limit(100)->get(['actor_name','action','created_at'])]);
    }
    private function actor(Request $r,bool $requester=false): object {
        $u=StaffAuth::user($r);
        abort_unless($u->role==='ADMIN' && ($requester || $u->confidential_access),403,'Confidential access required.');
        return $u;
    }
    public function index(Request $r) {
        $u=StaffAuth::user($r);
        abort_unless(in_array($u->role,['ADMIN','SUPER_ADMIN'],true),403);
        $approver=$u->role==='SUPER_ADMIN';
        if($approver){
            foreach(\Illuminate\Support\Facades\Schema::hasTable('shared_appointments')?DB::table('shared_appointments')->whereIn('status',['Requested','Booked','Checked-in','No-show','Unfinished'])->get(['id','visit_id','service_key']):[] as $appointment){
                if(\App\Support\ServicePrivacy::confidential($appointment->service_key))DB::table('confidential_cases')->insertOrIgnore(['id'=>'appointment:'.$appointment->id,'code'=>$appointment->visit_id,'created_at'=>now(),'updated_at'=>now()]);
            }
            foreach(\Illuminate\Support\Facades\Schema::hasTable('queues')?DB::table('queues')->whereIn('status',['Waiting','Called','Serving','Skipped','Unfinished'])->get(['id','portal_payload']):[] as $row){
                $queue=\App\Support\QueueData::read($row->portal_payload);
                if(empty($queue['appointmentId'])&&empty($queue['transactionId'])&&\App\Support\ServicePrivacy::confidential($queue['serviceKey']??''))DB::table('confidential_cases')->insertOrIgnore(['id'=>'queue:'.$row->id,'code'=>$queue['visitId']??$row->id,'created_at'=>now(),'updated_at'=>now()]);
            }
        }
        $q=DB::table('confidential_requests as r')->join('staff_users as u','u.id','=','r.requester_id')->join('confidential_cases as c','c.id','=','r.case_id');
        if (!$approver) $q->where('r.requester_id',$u->id);
        return response()->json(['approver'=>$approver,'requests'=>$q->select('r.*','u.full_name as requester_name','c.code')->orderByDesc('r.created_at')->limit(200)->get(),
            'cases'=>DB::table('confidential_cases')->when(!$approver,fn($q)=>$q->where('assigned_admin_id',$u->id))->get(['id','code','assigned_admin_id']),
            'admins'=>DB::table('staff_users')->where('role','ADMIN')->where('is_active',true)->get(['id','full_name'])]);
    }
    public function register(Request $r) {
        $u=$this->actor($r); $d=$r->validate(['id'=>'required|string|max:80','code'=>'required|string|max:80']);
        $added=DB::table('confidential_cases')->insertOrIgnore($d+['created_at'=>now(),'updated_at'=>now()]);
        if($added)SystemAudit::record($u,'Confidential','Confidential case registered',$d['id']);
        $r->attributes->set('system_audit_recorded',true);
        return response()->json(['saved'=>true]);
    }
    public function assign(Request $r,string $id) {
        $u=StaffAuth::user($r,'SUPER_ADMIN');
        $d=$r->validate(['adminId'=>'required|string','password'=>'required|string|max:255']);
        abort_unless(Hash::check($d['password'],$u->password_hash),422,'Incorrect Super Admin password.');
        DB::transaction(function()use($d,$id,$u){
            $admin=DB::table('staff_users')->where('id',$d['adminId'])->where('role','ADMIN')->where('is_active',true)->lockForUpdate()->first();
            abort_unless($admin,422,'Select an active Admin.');
            $case=DB::table('confidential_cases')->where('id',$id)->lockForUpdate()->first();abort_unless($case,404);
            if(!$admin->confidential_access){
                abort_if(DB::table('confidential_cases')->where('assigned_admin_id',$admin->id)->where('id','!=',$id)->exists(),409,'This Admin has other existing case assignments. Review those assignments before restoring access.');
                DB::table('staff_users')->where('id',$admin->id)->update(['confidential_access'=>true,'updated_at'=>now()]);
                SystemAudit::record($u,'Confidential','Confidential access enabled for case assignment',$id,[['field'=>'Admin','from'=>'','to'=>$admin->full_name]]);
            }
            DB::table('confidential_cases')->where('id',$id)->update(['assigned_admin_id'=>$admin->id,'updated_at'=>now()]);
            DB::table('confidential_requests')->where('case_id',$id)->where('status','Approved')->update(['status'=>'Revoked','updated_at'=>now()]);
            SystemAudit::record($u,'Confidential','Confidential case assigned',$id,[['field'=>'Assigned Admin','from'=>$case->assigned_admin_id??'','to'=>$admin->full_name]]);
        });
        return response()->json(['saved'=>true]);
    }
    public function store(Request $r) {
        abort(410,'Record-wide access requests were replaced by file-specific authorization.');
    }
    public function review(Request $r,string $id) {
        abort(410,'Record-wide approvals were replaced by file-specific authorization.');
    }
    public function unlock(Request $r,string $id) {
        abort(410,'Password-based confidential unlocks were replaced by session-bound file permissions.');
    }
}
