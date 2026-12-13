<?php

namespace App\Http\Controllers;

use App\Support\StaffAuth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminManagementController extends Controller
{
    public function immediateSupervisors(Request $request)
    {
        StaffAuth::user($request, 'ADMIN');
        $users=DB::table('staff_users')->where('is_active',true)->where('arta_immediate_supervisor',true)->orderBy('full_name')->get(['id','full_name','arta_authority_designation']);
        return response()->json(['supervisors'=>$users]);
    }

    public function handle(Request $request, ?string $id = null)
    {
        $actor = StaffAuth::user($request, 'SUPER_ADMIN');
        $query = DB::table('staff_users')->where('role', 'ADMIN');
        if ($request->isMethod('get')) {
            return response()->json(['users' => DB::table('staff_users')->whereIn('role', ['ADMIN', 'SUPER_ADMIN'])->orderBy('full_name')->get()->map(fn ($user) => $this->present($user))]);
        }
        if (!$request->isMethod('get') && ($request->isMethod('delete') || $request->hasAny(['password','active','confidentialAccess','manageServiceConfidentiality','confidentialApprover','artaImmediateSupervisor','artaAgencyHead']))) \App\Support\StaffSessions::requireConfirmation($request);
        if ($id !== null) {
            abort_unless((clone $query)->where('id', $id)->exists(), 404, 'Admin account not found.');
        }
        if ($request->isMethod('delete')) {
            DB::transaction(function()use($id,$actor){
                $admin=DB::table('staff_users')->where('id',$id)->where('role','ADMIN')->lockForUpdate()->first();abort_unless($admin,404,'Admin account not found.');
                DB::table('notification_outbox')->where('visit_id',$id)->where('kind','admin-credentials')->whereIn('status',['pending','sending','failed','paused'])->update(['status'=>'superseded','body'=>'','updated_at'=>now()]);
                DB::table('confidential_requests')->where('requester_id',$id)->whereIn('status',['Pending','Approved'])->update(['status'=>'Revoked','updated_at'=>now()]);
                if(\App\Support\ConfidentialFileAccess::ready()){
                    $pending=DB::table('confidential_file_requests')->where('requester_id',$id)->where('status','Pending Approval')->lockForUpdate()->get(['id','file_id','reference']);
                    foreach($pending as $accessRequest){$changed=DB::table('confidential_file_requests')->where('id',$accessRequest->id)->where('status','Pending Approval')->update(['status'=>'Cancelled','pending_key'=>null,'decision_at'=>now(),'decision_reason'=>'The Admin account was removed.','updated_at'=>now()]);if($changed)\App\Support\SystemAudit::record($actor,'Confidential','Confidential file request cancelled after Admin account removal',$accessRequest->reference,[['field'=>'Access request','from'=>'','to'=>$accessRequest->id],['field'=>'File identifier','from'=>'','to'=>$accessRequest->file_id],['field'=>'Outcome','from'=>'Pending Approval','to'=>'Cancelled']]);}
                    $grants=DB::table('confidential_file_permissions')->where('requester_id',$id)->whereNull('revoked_at')->where('expires_at','>',now())->get(['id','request_id','file_id']);
                    foreach($grants as $grant){
                        $changed=DB::table('confidential_file_permissions')->where('id',$grant->id)->whereNull('revoked_at')->update(['revoked_at'=>now(),'revocation_reason'=>'Admin account removed.','updated_at'=>now()]);
                        $accessRequest=DB::table('confidential_file_requests')->where('id',$grant->request_id)->first();
                        if($changed&&$accessRequest)\App\Support\SystemAudit::record($actor,'Confidential','File access revoked after Admin account removal',$accessRequest->reference,[['field'=>'Access request','from'=>'','to'=>$accessRequest->id],['field'=>'File identifier','from'=>'','to'=>$grant->file_id],['field'=>'Reason','from'=>'','to'=>'Admin account removed.']]);
                    }
                }
                DB::table('staff_users')->where('id',$id)->delete();
            });
            return response()->json(['message' => 'Admin removed.']);
        }
        $creating = $request->isMethod('post');
        if($request->has('firstName')||$request->has('lastName')){
            $names=$request->validate(['firstName'=>'required|string|max:60','lastName'=>'required|string|max:60']);
            $request->merge(['fullName'=>mb_convert_case(trim($names['firstName']),MB_CASE_TITLE,'UTF-8').' '.mb_convert_case(trim($names['lastName']),MB_CASE_TITLE,'UTF-8')]);
        }
        // Staff sign in with their email address; the username is internal only. It is never accepted from the request:
        // existing usernames are kept unchanged and new accounts get a generated value.
        $request->request->remove('username');
        // An unchanged email address is not re-validated, so legacy values stay as they are.
        $existing = $id !== null ? DB::table('staff_users')->where('id', $id)->first(['username','email']) : null;
        if($request->has('email')) $request->merge(['email'=>trim((string)$request->input('email'))]);
        if($existing && $request->has('email')){
            $email=trim((string)$request->input('email'));
            if(mb_strtolower($email)===mb_strtolower(trim((string)($existing->email??'')))) $request->request->remove('email');
        }
        $data = $request->validate([
            'fullName' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:120'],
            'email' => [$creating ? 'required' : 'sometimes', 'required', 'email', 'max:120', Rule::unique('staff_users', 'email')->ignore($id, 'id'), function ($attribute, $value, $fail) use ($id) { if (is_string($value) && \App\Support\StaffAuth::emailInUse($value, $id)) $fail('That email address is already in use.'); }],
            'password' => [$creating ? 'required' : 'sometimes', 'required', ...\App\Support\AccountPassword::rules()],
            'active' => ['sometimes', 'boolean'],
            'confidentialAccess' => ['sometimes', 'boolean'],
            'manageServiceConfidentiality' => $creating ? ['prohibited'] : ['sometimes', 'boolean'],
            'manageServiceConfidentialityReason' => ['required_with:manageServiceConfidentiality', 'string', 'min:5', 'max:500'],
            'confidentialApprover' => ['prohibited'],
            'artaImmediateSupervisor' => ['sometimes','boolean'],
            'artaAgencyHead' => ['sometimes','boolean'],
            'artaAuthorityDesignation' => ['sometimes','nullable','string','min:3','max:160'],
            'artaAuthorityReference' => ['sometimes','nullable','string','min:8','max:500'],
        ], [
            'email.required' => 'Enter an email address.',
            'email.email' => 'Enter a valid email address.',
            'email.unique' => 'That email address is already in use.',
        ]);
        if (array_key_exists('manageServiceConfidentiality',$data)) abort_if(mb_strlen(trim((string)($data['manageServiceConfidentialityReason']??'')))<5,422,'Enter the reason for this permission change.');
        if (array_key_exists('artaImmediateSupervisor',$data) || array_key_exists('artaAgencyHead',$data)) {
            abort_unless($id !== null && $id !== $actor->id, 422, 'Authority must be assigned to a different staff account.');
            if(!empty($data['artaImmediateSupervisor'])||!empty($data['artaAgencyHead']))abort_if(mb_strlen(trim($data['artaAuthorityDesignation']??''))<3||mb_strlen(trim($data['artaAuthorityReference']??''))<8,422,'Enter the official authority designation and reference.');
        }
        $values = [];
        foreach (['fullName' => 'full_name', 'email' => 'email', 'active' => 'is_active', 'confidentialAccess' => 'confidential_access', 'manageServiceConfidentiality' => 'manage_service_confidentiality','artaImmediateSupervisor'=>'arta_immediate_supervisor','artaAgencyHead'=>'arta_agency_head','artaAuthorityDesignation'=>'arta_authority_designation','artaAuthorityReference'=>'arta_authority_reference'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                if(in_array($key,['artaAuthorityDesignation','artaAuthorityReference'],true)&&$data[$key]===null)continue;
                $values[$column] = $data[$key];
            }
        }
        if (isset($data['password'])) {
            $values['password_hash'] = Hash::make($data['password']);
            $values['is_temporary_password'] = true;
            $values['temporary_password_expires_at'] = now()->addHours(24);
        }
        if (($data['confidentialAccess'] ?? null) === false) $values['confidential_approver'] = false;
        if($id && (array_key_exists('artaImmediateSupervisor',$data)||array_key_exists('artaAgencyHead',$data))) {$values['arta_authority_recorded_by']=$actor->id;$values['arta_authority_recorded_at']=now();\App\Support\SystemAudit::record($actor,'Accounts','Updated ARTA authority designation',$id,[['field'=>'Immediate supervisor','from'=>'','to'=>!empty($data['artaImmediateSupervisor'])?'authorized':'not authorized'],['field'=>'Agency head','from'=>'','to'=>!empty($data['artaAgencyHead'])?'authorized':'not authorized']]);}
        if ($creating) {
            $values['manage_service_confidentiality'] = false;
            $id = 'u'.bin2hex(random_bytes(8));
            $values['username'] = \App\Support\StaffAuth::internalUsername($data['email']);
            $expires=now()->addHours(24);
            $values['temporary_password_expires_at']=$expires;
            DB::transaction(function () use ($id,$values,$expires,$data,$actor) {
                DB::table('staff_users')->insert($values + ['id' => $id, 'role' => 'ADMIN', 'is_active' => true, 'is_temporary_password'=>true, 'temporary_password_expires_at'=>$expires]);
                $body="Hello {$data['fullName']},\n\nYour UniServe Admin account has been successfully created.\n\nSign in with your email address and the temporary password below.\n\nEmail address: {$data['email']}\nTemporary password: {$data['password']}\n\nThis temporary password expires in 24 hours. Please sign in and change it upon your first login.\n\nFor your security, do not share your login credentials with anyone.\n\nOffice of Student Services\nUniServe";
                DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($data['email'],'Your UniServe Admin Account',$body)+[
                    'visit_id'=>$id,'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'admin-credentials',
                    'dedup_key'=>hash('sha256','admin-credentials|'.$id),'actor_id'=>$actor->id,
                    'created_at'=>now(),'updated_at'=>now()
                ]);
            });
            try {
                if(config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))\App\Jobs\DeliverAppointmentNotifications::dispatch();
            } catch (\Throwable $exception) { report($exception); }
            $emailStatus=DB::table('notification_outbox')->where('dedup_key',hash('sha256','admin-credentials|'.$id))->value('status');
            $state=match($emailStatus){
                'sent'=>'sent',
                'uncertain'=>'uncertain',
                'paused'=>'paused',
                'pending','sending'=>'queued',
                'failed','superseded','cancelled'=>'failed',
                default=>'unavailable',
            };
            return response()->json(['user'=>$this->present(DB::table('staff_users')->where('id',$id)->first()),'credentialsEmailState'=>$state],201);
        } else {
            $currentEmail=DB::table('staff_users')->where('id',$id)->value('email');
            DB::transaction(function()use($id,$values,$data,$actor){
                $current=DB::table('staff_users')->where('id',$id)->where('role','ADMIN')->lockForUpdate()->first();abort_unless($current,404,'Admin account not found.');
                if(($data['confidentialAccess']??null)===false||($data['active']??null)===false){
                    DB::table('confidential_requests')->where('requester_id',$id)->whereIn('status',['Pending','Approved'])->update(['status'=>'Revoked','updated_at'=>now()]);
                    if(\App\Support\ConfidentialFileAccess::ready()){
                        $reason=($data['active']??true)===false?'Admin account disabled.':'Confidential service access removed.';
                        $pending=DB::table('confidential_file_requests')->where('requester_id',$id)->where('status','Pending Approval')->lockForUpdate()->get(['id','file_id','reference']);
                        foreach($pending as $accessRequest){$changed=DB::table('confidential_file_requests')->where('id',$accessRequest->id)->where('status','Pending Approval')->update(['status'=>'Cancelled','pending_key'=>null,'decision_at'=>now(),'decision_reason'=>$reason,'updated_at'=>now()]);if($changed)\App\Support\SystemAudit::record($actor,'Confidential','Confidential file request cancelled after Admin authorization change',$accessRequest->reference,[['field'=>'Access request','from'=>'','to'=>$accessRequest->id],['field'=>'File identifier','from'=>'','to'=>$accessRequest->file_id],['field'=>'Outcome','from'=>'Pending Approval','to'=>'Cancelled'],['field'=>'Reason','from'=>'','to'=>$reason]]);}
                        $grants=DB::table('confidential_file_permissions')->where('requester_id',$id)->whereNull('revoked_at')->where('expires_at','>',now())->get(['id','request_id','file_id']);
                        foreach($grants as $grant){
                            $changed=DB::table('confidential_file_permissions')->where('id',$grant->id)->whereNull('revoked_at')->update(['revoked_at'=>now(),'revocation_reason'=>$reason,'updated_at'=>now()]);
                            $accessRequest=DB::table('confidential_file_requests')->where('id',$grant->request_id)->first();
                            if($changed&&$accessRequest)\App\Support\SystemAudit::record($actor,'Confidential','File access revoked after Admin authorization change',$accessRequest->reference,[['field'=>'Access request','from'=>'','to'=>$accessRequest->id],['field'=>'File identifier','from'=>'','to'=>$grant->file_id],['field'=>'Reason','from'=>'','to'=>$reason]]);
                        }
                    }
                }
                if(($values['confidential_approver']??null)===false||($data['active']??null)===false)DB::table('confidential_requests')->where('reviewer_id',$id)->where('status','Approved')->update(['status'=>'Revoked','updated_at'=>now()]);
                DB::table('staff_users')->where('id',$id)->update($values+['updated_at'=>now()]);
                // Server-side record of every Manage Service Confidentiality grant or revocation, written in the
                // same transaction as the change. Actor, target, decision and timestamp come from the server.
                if(array_key_exists('manageServiceConfidentiality',$data)){
                    $before=(bool)($current->manage_service_confidentiality??false);$after=(bool)$data['manageServiceConfidentiality'];
                    // Keep the generic "Admin account updated" entry (RecordSystemAudit) for any other fields in this request.
                    $genericSuppressed=request()->attributes->get('system_audit_recorded');
                    if($before!==$after)\App\Support\SystemAudit::record($actor,'Accounts',$after?'Granted Manage Service Confidentiality':'Revoked Manage Service Confidentiality',$id,[
                        ['field'=>'Manage Service Confidentiality','from'=>$before?'granted':'not granted','to'=>$after?'granted':'not granted'],
                        ['field'=>'Affected Admin','from'=>'','to'=>(string)$current->full_name],
                        ['field'=>'Reason','from'=>'','to'=>trim((string)$data['manageServiceConfidentialityReason'])],
                    ]);
                    request()->attributes->set('system_audit_recorded',$genericSuppressed);
                }
            });
            if(isset($data['password'])||(array_key_exists('email',$data)&&mb_strtolower(trim((string)$data['email']))!==mb_strtolower(trim((string)$currentEmail)))||($data['active']??true)===false){
                DB::table('notification_outbox')->where('visit_id',$id)->where('kind','admin-credentials')->whereIn('status',['pending','sending','failed','paused'])->update(['status'=>'superseded','body'=>'','updated_at'=>now()]);
            }
        }
        return response()->json(['user' => $this->present(DB::table('staff_users')->where('id', $id)->first())], $creating ? 201 : 200);
    }

    private function present(object $user): array
    {
        return ['id' => $user->id, 'username' => $user->username, 'fullName' => $user->full_name,
            'email' => $user->email, 'role' => $user->role, 'active' => (bool) $user->is_active,
            'artaImmediateSupervisor'=>(bool)($user->arta_immediate_supervisor??false),'artaAgencyHead'=>(bool)($user->arta_agency_head??false),
            'artaAuthorityDesignation'=>$user->arta_authority_designation??null,'artaAuthorityReference'=>$user->arta_authority_reference??null,
            'confidentialAccess' => (bool) $user->confidential_access,
            'manageServiceConfidentiality' => (bool) ($user->manage_service_confidentiality ?? false),
            'confidentialApprover' => false];
    }
}
