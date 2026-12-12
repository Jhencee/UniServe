<?php
use App\Support\CaseAccess;
use App\Support\StaffAuth;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

beforeEach(function(){
    Schema::create('staff_users',function(Blueprint $t){$t->string('id')->primary();$t->string('full_name');$t->string('username')->nullable();$t->string('email')->nullable();$t->string('role');$t->string('password_hash');$t->boolean('is_active');$t->boolean('confidential_access');$t->timestamps();});
    (require database_path('migrations/2026_10_13_000005_confidential_access.php'))->up();
    (require database_path('migrations/2026_10_12_000004_audit_and_notifications.php'))->up();
    (require database_path('migrations/2026_12_09_000001_create_confidential_file_access.php'))->up();
    // owner: assigned to case1; other: confidential access but unassigned; blocked: assigned to case2 but without the permission.
    foreach(['owner','other','blocked','super'] as $id) DB::table('staff_users')->insert(['id'=>$id,'username'=>$id,'full_name'=>'Fixture '.$id,'email'=>$id.'@example.test','role'=>$id==='super'?'SUPER_ADMIN':'ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true,'confidential_access'=>$id!=='blocked']);
    DB::table('confidential_cases')->insert([
        ['id'=>'case1','code'=>'OSS-001','assigned_admin_id'=>'owner','created_at'=>now(),'updated_at'=>now()],
        ['id'=>'case2','code'=>'OSS-002','assigned_admin_id'=>'blocked','created_at'=>now(),'updated_at'=>now()],
    ]);
});
afterEach(function(){foreach(['confidential_file_permissions','confidential_file_requests','confidential_requests','confidential_cases','notification_outbox','system_audit','staff_users'] as $table)Schema::dropIfExists($table);});

function caseViewHeaders(string $id): array {
    $headers=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id',$id)->first())];
    if($id==='super')test()->postJson('/api/password/confirm',['password'=>'FixturePassword123'],$headers)->assertOk();
    return $headers;
}
function caseViewEntries(): \Illuminate\Support\Collection {
    return DB::table('system_audit')->where('action','Confidential case viewed')->get();
}

it('records one confidential case viewed entry for the assigned Admin without case contents',function(){
    $this->postJson('/api/confidential/cases/case1/viewed',[],caseViewHeaders('owner'))->assertNoContent();

    $entries=caseViewEntries();
    expect($entries)->toHaveCount(1);
    $entry=$entries->first();
    expect($entry->actor_id)->toBe('owner')
        ->and($entry->category)->toBe('Confidential')
        ->and($entry->target)->toBe('OSS-001')
        ->and($entry->created_at)->not->toBeNull();
    // Only the action and case code are recorded: no visitor details, file contents or field changes.
    expect(json_decode((string)($entry->changes??'[]'),true)?:[])->toBe([]);
    expect(json_encode((array)$entry))->not->toContain('dataUrl')->not->toContain('@gmail.com');
});

it('does not duplicate the view entry when the same case is reopened within a minute',function(){
    $headers=caseViewHeaders('owner');
    $this->postJson('/api/confidential/cases/case1/viewed',[],$headers)->assertNoContent();
    $this->postJson('/api/confidential/cases/case1/viewed',[],$headers)->assertNoContent();
    expect(caseViewEntries())->toHaveCount(1);
    // The audit middleware must not add a second, generic entry for the repeat call either.
    expect(DB::table('system_audit')->where('actor_id','owner')->count())->toBe(1);
});

it('lets a failed audit write be retried instead of suppressing it as a duplicate',function(){
    $headers=caseViewHeaders('owner');
    // Simulate an unavailable audit table for the first attempt only.
    Schema::rename('system_audit','system_audit_offline');
    $this->withoutExceptionHandling();
    expect(fn()=>$this->postJson('/api/confidential/cases/case1/viewed',[],$headers))->toThrow(\Illuminate\Database\QueryException::class);
    Schema::rename('system_audit_offline','system_audit');
    $this->withExceptionHandling();

    $this->postJson('/api/confidential/cases/case1/viewed',[],$headers)->assertNoContent();
    expect(caseViewEntries())->toHaveCount(1);
});

it('denies unassigned Admins, Admins without confidential access, other cases and Super Admin',function(){
    $this->postJson('/api/confidential/cases/case1/viewed')->assertUnauthorized();
    $this->postJson('/api/confidential/cases/case1/viewed',[],caseViewHeaders('other'))->assertForbidden();
    // Assigned to case2 but lacking the confidential-access permission.
    $this->postJson('/api/confidential/cases/case2/viewed',[],caseViewHeaders('blocked'))->assertForbidden();
    // The assigned owner of case1 has no access to a different case.
    $this->postJson('/api/confidential/cases/case2/viewed',[],caseViewHeaders('owner'))->assertForbidden();
    $this->postJson('/api/confidential/cases/missing/viewed',[],caseViewHeaders('owner'))->assertForbidden();
    // Super Admin permissions are unchanged: this Admin-only action stays unavailable to them.
    $this->postJson('/api/confidential/cases/case1/viewed',[],caseViewHeaders('super'))->assertForbidden();

    expect(caseViewEntries())->toHaveCount(0);
    foreach(['other','blocked','super'] as $id){
        $user=DB::table('staff_users')->where('id',$id)->first();
        expect(CaseAccess::canView($user,'case1'))->toBeFalse()->and(CaseAccess::canEdit($user,'case1'))->toBeFalse();
    }
});

it('keeps temporary file grants limited to the file and never opens case details',function(){
    $requestId=(string)\Illuminate\Support\Str::uuid();
    DB::table('confidential_file_requests')->insert(['id'=>$requestId,'file_id'=>str_repeat('a',64),'source_type'=>'transaction','record_id'=>'case1','file_slot'=>'attachment:0','file_version'=>str_repeat('b',64),'eligibility_version'=>str_repeat('c',64),'case_id'=>'case1','service_key'=>'incident_report','file_name'=>'evidence.pdf','requester_id'=>'other','session_hash'=>str_repeat('d',64),'reason'=>'Case review','status'=>'Approved','decision_by'=>'super','decision_at'=>now(),'duration_minutes'=>30,'created_at'=>now(),'updated_at'=>now()]);
    DB::table('confidential_file_permissions')->insert(['id'=>(string)\Illuminate\Support\Str::uuid(),'request_id'=>$requestId,'requester_id'=>'other','file_id'=>str_repeat('a',64),'file_version'=>str_repeat('b',64),'eligibility_version'=>str_repeat('c',64),'session_hash'=>str_repeat('d',64),'allow_download'=>true,'approved_by'=>'super','approved_at'=>now(),'expires_at'=>now()->addMinutes(30),'created_at'=>now(),'updated_at'=>now()]);

    $other=DB::table('staff_users')->where('id','other')->first();
    expect(CaseAccess::canView($other,'case1'))->toBeFalse()
        ->and(CaseAccess::canEdit($other,'case1'))->toBeFalse()
        ->and(CaseAccess::canView($other,'case2'))->toBeFalse();
    $this->postJson('/api/confidential/cases/case1/viewed',[],caseViewHeaders('other'))->assertForbidden();
    $this->postJson('/api/confidential/cases/case2/viewed',[],caseViewHeaders('other'))->assertForbidden();
    expect(caseViewEntries())->toHaveCount(0);
});

it('leaves the permanently assigned Admin rule unchanged',function(){
    $owner=DB::table('staff_users')->where('id','owner')->first();
    expect(CaseAccess::canView($owner,'case1'))->toBeTrue()
        ->and(CaseAccess::canEdit($owner,'case1'))->toBeTrue()
        ->and(CaseAccess::canView($owner,'case2'))->toBeFalse();
});
