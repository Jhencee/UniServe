<?php
use App\Support\StaffAuth;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
beforeEach(function(){
    Schema::create('staff_users',function(Blueprint $t){$t->string('id')->primary();$t->string('full_name');$t->string('username')->nullable();$t->string('email')->nullable();$t->string('role');$t->string('password_hash');$t->boolean('is_active');$t->boolean('confidential_access');$t->timestamps();});
    (require database_path('migrations/2026_10_13_000005_confidential_access.php'))->up();
    (require database_path('migrations/2026_10_12_000004_audit_and_notifications.php'))->up();
    (require database_path('migrations/2026_12_08_000004_add_temporary_staff_password_policy.php'))->up();
    foreach(['owner','other','head','super','blocked'] as $id) DB::table('staff_users')->insert(['id'=>$id,'username'=>$id,'full_name'=>$id,'role'=>$id==='super'?'SUPER_ADMIN':'ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true,'confidential_access'=>$id!=='blocked','confidential_approver'=>$id==='head']);
    DB::table('confidential_cases')->insert(['id'=>'case1','code'=>'OSS-001','assigned_admin_id'=>'owner','created_at'=>now(),'updated_at'=>now()]);
});
afterEach(function(){foreach(['confidential_requests','confidential_cases','notification_outbox','system_audit','staff_users'] as $table)Schema::dropIfExists($table);});
function confHeaders($id){$headers=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id',$id)->first())];if($id==='super')test()->postJson('/api/password/confirm',['password'=>'FixturePassword123'],$headers)->assertOk();return $headers;}
it('authorizes staff approval channels only for the owning Admin',function(){
 config(['broadcasting.connections.reverb.key'=>'fixture','broadcasting.connections.reverb.secret'=>'fixture-secret']);
 $data=['socket_id'=>'123.456','channel_name'=>'private-admin-other'];
 $this->postJson('/api/realtime/auth',$data,confHeaders('other'))->assertOk();
 foreach(['owner','head','super'] as $user)$this->postJson('/api/realtime/auth',$data,confHeaders($user))->assertForbidden();
});
it('restricts the access notification realtime channel to Super Admin',function(){
 config(['broadcasting.connections.reverb.key'=>'fixture','broadcasting.connections.reverb.secret'=>'fixture-secret']);
 $data=['socket_id'=>'123.456','channel_name'=>'private-super-admin'];
 foreach(['owner','other','blocked','head'] as $user)$this->postJson('/api/realtime/auth',$data,confHeaders($user))->assertForbidden();
 $this->postJson('/api/realtime/auth',$data,confHeaders('super'))->assertOk();
});
it('records approval expiry once and keeps readable case references in case history',function(){
 DB::table('confidential_cases')->insert(['id'=>'expiry-case','code'=>'OSS-EXPIRY','assigned_admin_id'=>'owner','created_at'=>now(),'updated_at'=>now()]);
 DB::table('confidential_requests')->insert(['id'=>(string)\Illuminate\Support\Str::uuid(),'case_id'=>'expiry-case','requester_id'=>'other','scope'=>'view','reason'=>'Case review','status'=>'Approved','expires_at'=>now()->subMinute(),'created_at'=>now(),'updated_at'=>now()]);
 $this->artisan('confidential:expire')->assertSuccessful();$this->artisan('confidential:expire')->assertSuccessful();
 expect(DB::table('system_audit')->where('action','Temporary access expired')->count())->toBe(1);
 expect(DB::table('confidential_requests')->value('status'))->toBe('Expired');
 $this->getJson('/api/confidential/cases/expiry-case/history',confHeaders('owner'))->assertOk()->assertJsonCount(1,'events');
});
it('blocks default-password accounts until rotation and revokes the old token',function(){
 DB::table('staff_users')->where('id','owner')->update(['password_hash'=>Hash::make('1234')]);$old=confHeaders('owner');
 $this->getJson('/api/confidential',$old)->assertForbidden();
 $this->postJson('/api/password',['current_password'=>'1234','new_password'=>'SecurePassword123!','new_password_confirmation'=>'SecurePassword123!'])->assertUnauthorized();
 $this->postJson('/api/password',['current_password'=>'1234','new_password'=>'short','new_password_confirmation'=>'short'],$old)->assertUnprocessable();
 $result=$this->postJson('/api/password',['current_password'=>'1234','new_password'=>'SecurePassword123!','new_password_confirmation'=>'SecurePassword123!'],$old)->assertOk()->json();
 $this->getJson('/api/confidential',$old)->assertUnauthorized();
 $this->getJson('/api/confidential',['Authorization'=>'Bearer '.$result['token']])->assertOk();
});
it('revokes the current staff token on logout',function(){
 $headers=confHeaders('owner');$this->postJson('/api/logout',[],$headers)->assertOk();
 $this->getJson('/api/confidential',$headers)->assertUnauthorized();
});

// Current contract (replaces the retired record-wide request/approval/unlock tests):
// record access = permanent case assignment + confidential access. Temporary access is file-specific
// and covered by ConfidentialFileAccessTest. Retired endpoints stay closed (410) for every role.
it('keeps retired record-wide request, review and unlock endpoints closed for every role',function(){
 foreach(['owner','other','head','blocked','super'] as $user){
  $h=confHeaders($user);
  $this->postJson('/api/confidential/requests',['caseId'=>'case1','scope'=>'view','reason'=>'Review supporting documents'],$h)->assertStatus(410);
  $this->patchJson('/api/confidential/requests/any',['decision'=>'Approved','minutes'=>30],$h)->assertStatus(410);
  // Stay inside the shared 10-per-minute unlock throttle window per staff member.
  \Carbon\CarbonImmutable::setTestNow(now()->addSeconds(61));
  foreach(['case1','rpt:all'] as $case)foreach(['view','print'] as $scope)$this->postJson('/api/confidential/cases/'.$case.'/unlock',['password'=>'FixturePassword123','reason'=>'Review supporting documents','scope'=>$scope],$h)->assertStatus(410);
 }
 // Nothing was requested or unlocked: no request rows, no cached unlocks, and record access is unchanged.
 expect(DB::table('confidential_requests')->count())->toBe(0);
 foreach(['owner','other','head','blocked'] as $user)foreach(['view','print'] as $scope)expect(\Illuminate\Support\Facades\Cache::get('conf-unlock:'.$user.':case1:'.$scope))->toBeNull();
 foreach(['other','head','blocked'] as $user)expect(\App\Support\CaseAccess::canView(DB::table('staff_users')->where('id',$user)->first(),'case1'))->toBeFalse();
});

it('grants record access only through the permanent assignment, never through legacy approvals or cached unlocks',function(){
 $this->getJson('/api/confidential/cases/case1/status')->assertUnauthorized();
 $this->getJson('/api/confidential/cases/case1/status',confHeaders('owner'))->assertOk();
 $this->getJson('/api/confidential/cases/case1/history',confHeaders('owner'))->assertOk();
 // Print is no longer a record-level scope, even for the assigned Admin.
 $this->getJson('/api/confidential/cases/case1/status?scope=print',confHeaders('owner'))->assertForbidden();
 foreach(['other','head','blocked','super'] as $user){$this->getJson('/api/confidential/cases/case1/status',confHeaders($user))->assertForbidden();$this->getJson('/api/confidential/cases/case1/history',confHeaders($user))->assertForbidden();}
 // A pre-retirement approved request or a cached unlock no longer opens a case.
 DB::table('confidential_requests')->insert(['id'=>'legacy-approval','case_id'=>'case1','requester_id'=>'other','scope'=>'view','status'=>'Approved','reason'=>'Legacy pre-retirement request','expires_at'=>now()->addMinutes(30),'created_at'=>now(),'updated_at'=>now()]);
 \Illuminate\Support\Facades\Cache::put('conf-unlock:other:case1:view',true,300);
 expect(\App\Support\CaseAccess::canView(DB::table('staff_users')->where('id','other')->first(),'case1'))->toBeFalse();
 $this->getJson('/api/confidential/cases/case1/status',confHeaders('other'))->assertForbidden();
 // Losing confidential access removes access even to the assigned case.
 DB::table('staff_users')->where('id','owner')->update(['confidential_access'=>false]);
 $this->getJson('/api/confidential/cases/case1/status',confHeaders('owner'))->assertForbidden();
 \Illuminate\Support\Facades\Cache::forget('conf-unlock:other:case1:view');
});

it('assigns cases only by Super Admin with the correct password and enables access only on success',function(){
 $headers=[];foreach(['owner','head','other','super'] as $user)$headers[$user]=confHeaders($user);
 $assign=fn($id,$data,$user)=>$this->patchJson('/api/confidential/cases/'.$id,$data,$headers[$user]);
 foreach(['owner','head','other'] as $user)$assign('case1',['adminId'=>'blocked','password'=>'FixturePassword123'],$user)->assertForbidden();
 $this->patchJson('/api/confidential/cases/case1',['adminId'=>'blocked','password'=>'FixturePassword123'])->assertUnauthorized();
 $assign('case1',['adminId'=>'blocked'],'super')->assertUnprocessable();
 $assign('case1',['adminId'=>'blocked','password'=>'wrong'],'super')->assertUnprocessable();
 $assign('case1',['adminId'=>'super','password'=>'FixturePassword123'],'super')->assertUnprocessable();
 $assign('missing',['adminId'=>'blocked','password'=>'FixturePassword123'],'super')->assertNotFound();
 expect((bool)DB::table('staff_users')->where('id','blocked')->value('confidential_access'))->toBeFalse()->and(DB::table('confidential_cases')->where('id','case1')->value('assigned_admin_id'))->toBe('owner');
 // Restoring access is refused while the Admin still holds other assignments.
 DB::table('confidential_cases')->insert(['id'=>'older-case','code'=>'OSS-OLD','assigned_admin_id'=>'blocked','created_at'=>now(),'updated_at'=>now()]);
 $assign('case1',['adminId'=>'blocked','password'=>'FixturePassword123'],'super')->assertConflict();
 expect((bool)DB::table('staff_users')->where('id','blocked')->value('confidential_access'))->toBeFalse();
 DB::table('confidential_cases')->where('id','older-case')->delete();
 $assign('case1',['adminId'=>'blocked','password'=>'FixturePassword123'],'super')->assertOk();
 expect((bool)DB::table('staff_users')->where('id','blocked')->value('confidential_access'))->toBeTrue()->and(DB::table('confidential_cases')->where('id','case1')->value('assigned_admin_id'))->toBe('blocked');
 $this->getJson('/api/confidential/cases/case1/status',confHeaders('blocked'))->assertOk();
 $this->getJson('/api/confidential/cases/case1/status',confHeaders('owner'))->assertForbidden();
 expect(DB::table('system_audit')->where('action','Confidential access enabled for case assignment')->count())->toBe(1)->and(DB::table('system_audit')->where('action','Confidential case assigned')->count())->toBe(1);
});

it('does not let the former Head Admin approver flag grant, review or bypass access',function(){
 $this->patchJson('/api/admins/other',['confidentialApprover'=>true],confHeaders('owner'))->assertForbidden();
 $this->patchJson('/api/admins/other',['confidentialApprover'=>true],confHeaders('super'))->assertUnprocessable();
 $this->getJson('/api/confidential/cases/case1/status',confHeaders('head'))->assertForbidden();
 $this->getJson('/api/confidential/cases/case1/status?scope=print',confHeaders('head'))->assertForbidden();
 $this->getJson('/api/confidential/notifications',confHeaders('head'))->assertForbidden();
 $this->patchJson('/api/confidential/cases/case1',['adminId'=>'head','password'=>'FixturePassword123'],confHeaders('head'))->assertForbidden();
 expect(DB::table('confidential_cases')->where('id','case1')->value('assigned_admin_id'))->toBe('owner');
});

it('restricts confidential listings by role and to the caller’s own cases',function(){
 DB::table('confidential_cases')->insert(['id'=>'case2','code'=>'OSS-002','assigned_admin_id'=>'other','created_at'=>now(),'updated_at'=>now()]);
 $this->getJson('/api/confidential')->assertUnauthorized();
 $this->getJson('/api/confidential/notifications')->assertUnauthorized();
 $this->getJson('/api/confidential/approvals')->assertUnauthorized();
 foreach(['owner','other','head','blocked'] as $user)$this->getJson('/api/confidential/notifications',confHeaders($user))->assertForbidden();
 $this->getJson('/api/confidential/notifications',confHeaders('super'))->assertOk();
 $this->getJson('/api/confidential/approvals',confHeaders('super'))->assertForbidden();
 $owner=$this->getJson('/api/confidential',confHeaders('owner'))->assertOk()->assertJsonPath('approver',false)->json();
 expect(array_column($owner['cases'],'id'))->toBe(['case1'])->and($owner['requests'])->toBe([]);
 $super=$this->getJson('/api/confidential',confHeaders('super'))->assertOk()->assertJsonPath('approver',true)->json();
 expect(array_column($super['cases'],'id'))->toContain('case1','case2')->and(array_column($super['admins'],'id'))->toContain('blocked')->not->toContain('super');
});

it('allows confidential appointment edits only for the permanently assigned Admin',function(){
 Schema::create('shared_appointments',function(Blueprint $t){$t->string('id')->primary();$t->string('visit_id');$t->string('service_key');$t->string('status');$t->string('queue_id')->nullable();});
 try {
  DB::table('shared_appointments')->insert(['id'=>'edit-appointment','visit_id'=>'VIS-EDIT','service_key'=>'incident_report','status'=>'Booked']);
  DB::table('confidential_cases')->insert(['id'=>'appointment:edit-appointment','code'=>'VIS-EDIT','assigned_admin_id'=>'owner','created_at'=>now(),'updated_at'=>now()]);
  $appointment=DB::table('shared_appointments')->where('id','edit-appointment')->first();$staff=fn($id)=>DB::table('staff_users')->where('id',$id)->first();
  // An approved legacy edit request does not grant editing.
  DB::table('confidential_requests')->insert(['id'=>'legacy-edit','case_id'=>'appointment:edit-appointment','requester_id'=>'other','scope'=>'edit','status'=>'Approved','reason'=>'Legacy pre-retirement request','expires_at'=>now()->addMinutes(30),'created_at'=>now(),'updated_at'=>now()]);
  expect(\App\Support\CaseAccess::canEditAppointment($staff('other'),$appointment))->toBeFalse()->and(\App\Support\CaseAccess::canEditAppointment($staff('owner'),$appointment))->toBeTrue();
  $this->patchJson('/api/confidential/cases/'.urlencode('appointment:edit-appointment'),['adminId'=>'other','password'=>'FixturePassword123'],confHeaders('super'))->assertOk();
  expect(\App\Support\CaseAccess::canEditAppointment($staff('other'),$appointment))->toBeTrue()->and(\App\Support\CaseAccess::canEditAppointment($staff('owner'),$appointment))->toBeFalse();
 } finally {Schema::dropIfExists('shared_appointments');}
});

it('revokes legacy approvals and record access when account management removes confidential access',function(){
 DB::table('confidential_requests')->insert(['id'=>'legacy-approval','case_id'=>'case1','requester_id'=>'owner','scope'=>'view','status'=>'Approved','reason'=>'Legacy pre-retirement request','expires_at'=>now()->addMinutes(30),'created_at'=>now(),'updated_at'=>now()]);
 $this->patchJson('/api/admins/owner',['confidentialAccess'=>false],confHeaders('other'))->assertForbidden();
 $this->patchJson('/api/admins/owner',['confidentialAccess'=>false],confHeaders('super'))->assertOk();
 expect(DB::table('confidential_requests')->where('id','legacy-approval')->value('status'))->toBe('Revoked')->and((bool)DB::table('staff_users')->where('id','owner')->value('confidential_access'))->toBeFalse();
 $this->getJson('/api/confidential/cases/case1/status',confHeaders('owner'))->assertForbidden();
});
