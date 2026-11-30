<?php
namespace App\Http\Controllers;
use App\Support\StaffAuth;
use App\Support\SystemAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
class ConfidentialAccessController extends Controller {
    public function approvals(Request $r) {
        $u=StaffAuth::user($r,'ADMIN');
        return response()->json(['approvals'=>DB::table('confidential_requests as r')->join('confidential_cases as c','c.id','=','r.case_id')
            ->where('r.requester_id',$u->id)->where('r.status','Approved')->where('r.expires_at','>',now())
            ->orderByDesc('r.updated_at')->get(['r.id','r.case_id','r.scope','r.expires_at','c.code'])]);
    }
    public function notifications(Request $r) {
        $u=StaffAuth::user($r,'SUPER_ADMIN');
        $query=DB::table('confidential_requests as r')->join('staff_users as u','u.id','=','r.requester_id')->join('confidential_cases as c','c.id','=','r.case_id')
            ->where('r.status','Pending')->where('r.requester_id','!=',$u->id)->where('u.is_active',true);
        return response()->json(['requests'=>$query->orderByDesc('r.created_at')->get(['r.id','r.scope','r.created_at','u.full_name as requester_name','c.code'])]);
    }
    private function permitted(object $u, string $id, string $scope): bool {
        $case=DB::table('confidential_cases')->where('id',$id)->first();
        if (!$case) return false;
        if (!($u->confidential_access ?? false)) return false;
        if ($scope==='view' && $case->assigned_admin_id===$u->id) return true;
        $q=DB::table('confidential_requests')->where('case_id',$id)->where('requester_id',$u->id)->where('status','Approved')->where('expires_at','>',now());
        if ($scope==='print') $q->where('scope','print');
        return $q->exists();
    }
    public function status(Request $r,string $id) {
        $u=$this->actor($r,true);
        $scope=$r->validate(['scope'=>'sometimes|in:view,print'])['scope']??'view';
        abort_unless($this->permitted($u,$id,$scope),403,'Case access expired or was revoked.');
        return response()->json(['allowed'=>true]);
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
                abort_if(DB::table('confidential_requests')->where('requester_id',$admin->id)->where('case_id','!=',$id)->where('status','Approved')->where('expires_at','>',now())->exists(),409,'This Admin has other active approvals. Review those approvals before restoring access.');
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
        $u=$this->actor($r,true); $d=$r->validate(['caseId'=>'required|string|max:80','scope'=>'required|in:view,print','reason'=>'required|string|min:5|max:500']);
        if(str_starts_with($d['caseId'],'appointment:')) {
            abort_unless($d['scope']==='view',422,'Appointment requests are for viewing.');
            $appointment=DB::table('shared_appointments')->where('id',substr($d['caseId'],12))->first();
            abort_unless($appointment && \App\Support\ServicePrivacy::confidential($appointment->service_key),404,'Confidential appointment not found.');
            DB::table('confidential_cases')->insertOrIgnore(['id'=>$d['caseId'],'code'=>$appointment->visit_id,'created_at'=>now(),'updated_at'=>now()]);
        }
        if(str_starts_with($d['caseId'],'queue:')) {
            abort_unless($d['scope']==='view',422,'Queue requests are for viewing.');
            $row=DB::table('queues')->where('id',substr($d['caseId'],6))->first();
            $queue=$row?\App\Support\QueueData::read($row->portal_payload):[];
            abort_unless($row && \App\Support\ServicePrivacy::confidential($queue['serviceKey']??''),404,'Confidential visit not found.');
            DB::table('confidential_cases')->insertOrIgnore(['id'=>$d['caseId'],'code'=>$queue['visitId']??$row->id,'created_at'=>now(),'updated_at'=>now()]);
        }
        abort_unless(DB::table('confidential_cases')->where('id',$d['caseId'])->exists(),404);
        $id=(string)Str::uuid();
        DB::transaction(function() use($u,$d,$id) {
            DB::table('confidential_cases')->where('id',$d['caseId'])->lockForUpdate()->first();
            abort_if(DB::table('confidential_requests')->where('case_id',$d['caseId'])->where('requester_id',$u->id)->where('scope',$d['scope'])->where('status','Pending')->exists(),409,'This access request is already pending.');
            DB::table('confidential_requests')->insert(['id'=>$id,'case_id'=>$d['caseId'],'requester_id'=>$u->id,'scope'=>$d['scope'],'reason'=>$d['reason'],'created_at'=>now(),'updated_at'=>now()]);
            SystemAudit::record($u,'Confidential','Requested '.$d['scope'].' access',$d['caseId']);
        });
        return response()->json(['id'=>$id],201);
    }
    public function review(Request $r,string $id) {
        $u=StaffAuth::user($r,'SUPER_ADMIN');
        $d=$r->validate(['scope'=>'sometimes|in:view,print','decision'=>'required|in:Approved,Denied,Revoked','minutes'=>'required|integer|min:5|max:120','note'=>'sometimes|nullable|string|max:500']);
        DB::transaction(function()use($u,$d,$id){
            $row=DB::table('confidential_requests')->where('id',$id)->lockForUpdate()->first(); abort_unless($row,404);
            if($d['decision']==='Approved'){
                $admin=DB::table('staff_users')->where('id',$row->requester_id)->where('role','ADMIN')->where('is_active',true)->lockForUpdate()->first();
                abort_unless($admin,422,'The requesting Admin must be active.');
                if(!$admin->confidential_access){
                    abort_if(DB::table('confidential_cases')->where('assigned_admin_id',$admin->id)->where('id','!=',$row->case_id)->exists(),409,'This Admin has other existing case assignments. Review those assignments before restoring access.');
                    abort_if(DB::table('confidential_requests')->where('requester_id',$admin->id)->where('case_id','!=',$row->case_id)->where('status','Approved')->where('expires_at','>',now())->exists(),409,'This Admin has other active approvals. Review those approvals before restoring access.');
                    DB::table('staff_users')->where('id',$admin->id)->update(['confidential_access'=>true,'updated_at'=>now()]);
                    SystemAudit::record($u,'Confidential','Confidential access enabled for approved request',$row->case_id,[['field'=>'Admin','from'=>'','to'=>$admin->full_name]]);
                }
            }
            abort_if($row->requester_id===$u->id,403,'Another approver must review your request.');
            abort_unless(in_array($row->status,['Pending','Approved','Denied','Revoked','Expired']),409,'This request cannot be reviewed.');
            abort_if($d['decision']==='Revoked'&&$row->status!=='Approved',422,'Only approved access can be revoked.');
            if($row->status!=='Pending')SystemAudit::record($u,'Confidential','Access decision changed',$row->case_id,[['field'=>'Decision','from'=>$row->status,'to'=>$d['decision']]]);
            \Illuminate\Support\Facades\Cache::forget('conf-unlock:'.$row->requester_id.':'.$row->case_id.':view');
            \Illuminate\Support\Facades\Cache::forget('conf-unlock:'.$row->requester_id.':'.$row->case_id.':print');
            DB::table('confidential_requests')->where('id',$id)->update(['status'=>$d['decision'],'scope'=>$d['scope']??$row->scope,'reviewer_id'=>$u->id,'decision_note'=>$d['note']??('Access '.strtolower($d['decision']).' by Super Admin.'),'expires_at'=>$d['decision']==='Approved'?now()->addMinutes($d['minutes']):null,'updated_at'=>now()]);
            if($d['decision']==='Approved')DB::table('confidential_requests')->where('case_id',$row->case_id)->where('requester_id',$row->requester_id)->where('id','!=',$id)->whereIn('status',['Pending','Approved'])->update(['status'=>'Revoked','decision_note'=>'Replaced by a newer Super Admin decision.','updated_at'=>now()]);
            SystemAudit::record($u,'Confidential','Confidential access '.strtolower($d['decision']),$row->case_id,[['field'=>'Requested by','from'=>'','to'=>DB::table('staff_users')->where('id',$row->requester_id)->value('full_name')],['field'=>'Access','from'=>'','to'=>$d['scope']??$row->scope],['field'=>'Approval duration','from'=>'','to'=>$d['decision']==='Approved'?$d['minutes'].' minutes':'Not applicable']]);
        });
        return response()->json(['saved'=>true]);
    }
    public function unlock(Request $r,string $id) {
        $u=$this->actor($r,true); $d=$r->validate(['password'=>'required|string','reason'=>'required|string|min:5|max:500','scope'=>'required|in:view,print']);
        abort_unless(Hash::check($d['password'],$u->password_hash),422,'Incorrect password.');
        if(str_starts_with($id,'apt:')){
            $appointment=DB::table('shared_appointments')->where('id',substr($id,4))->first();abort_unless($appointment,404);
            abort_unless(\App\Support\CaseAccess::canViewAppointment($u,$appointment),403,'Appointment access required.');
            abort_unless($d['scope']==='print',422,'Print scope required.');
            $expiry=now()->addMinutes(5);\Illuminate\Support\Facades\Cache::put('appointment-print:'.$u->id.':'.$appointment->id,true,$expiry);
            SystemAudit::record($u,'Confidential','Unlocked appointment printing',$appointment->visit_id);
            return response()->json(['expiresAt'=>$expiry->toIso8601String()]);
        }
        if (str_starts_with($id,'rpt:') || str_starts_with($id,'svc:')) {
            abort(403,'Combined confidential reports are unavailable. Request access to individual records.');
        }
        $case=DB::table('confidential_cases')->where('id',$id)->first(); abort_unless($case,404);
        $grant=DB::table('confidential_requests')->where('case_id',$id)->where('requester_id',$u->id)->where('status','Approved')->where('expires_at','>',now());
        if ($d['scope']==='print') $grant->where('scope','print');
        $grant=$grant->orderByDesc('expires_at')->first();
        abort_unless(($u->confidential_access??false) && (($d['scope']==='view' && $case->assigned_admin_id===$u->id) || $grant),403,'Request approval for this record first.');
        $expiry=now()->addMinutes(5); if ($grant && $grant->expires_at<$expiry->toDateTimeString()) $expiry=\Carbon\Carbon::parse($grant->expires_at);
        SystemAudit::record($u,'Confidential','Unlocked '.$d['scope'].' access: '.$d['reason'],$id);
        \Illuminate\Support\Facades\Cache::put('conf-unlock:'.$u->id.':'.$id.':'.$d['scope'],true,$expiry);
        if($d['scope']==='print')\Illuminate\Support\Facades\Cache::put('conf-unlock:'.$u->id.':'.$id.':view',true,$expiry);
        return response()->json(['expiresAt'=>$expiry->toIso8601String(),
            'assignedAdmin'=>DB::table('staff_users')->where('id',$case->assigned_admin_id)->value('full_name')]);
    }
}
