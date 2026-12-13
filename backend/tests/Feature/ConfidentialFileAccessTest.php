<?php
// File-specific confidential access: /api/confidential/files, /file-requests and /file-permissions.
// Every scenario goes through the HTTP API with real staff sessions; nothing is pre-authorized in the database.
use App\Support\StaffAuth;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Crypt,DB,Hash,Schema};

beforeEach(function(){
    Schema::create('staff_users',function(Blueprint $t){$t->string('id')->primary();$t->string('full_name');$t->string('username')->nullable();$t->string('email')->nullable();$t->string('role');$t->string('password_hash');$t->boolean('is_active');$t->boolean('confidential_access');$t->timestamps();});
    (require database_path('migrations/2026_10_13_000005_confidential_access.php'))->up();
    (require database_path('migrations/2026_10_12_000004_audit_and_notifications.php'))->up();
    (require database_path('migrations/2026_12_09_000001_create_confidential_file_access.php'))->up();
    (require database_path('migrations/2026_12_04_000001_personnel_assignments.php'))->up();
    Schema::create('shared_transactions',function(Blueprint $t){$t->string('id')->primary();$t->string('queue_id')->nullable();$t->longText('payload');$t->timestamps();});
    // owner: assigned Admin with confidential access; other: confidential access, not assigned;
    // blocked: assigned to case2 without confidential access; super: approver.
    foreach(['owner','other','blocked','super'] as $id)DB::table('staff_users')->insert(['id'=>$id,'username'=>$id,'full_name'=>'Fixture '.$id,'email'=>$id.'@example.test','role'=>$id==='super'?'SUPER_ADMIN':'ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true,'confidential_access'=>$id!=='blocked']);
    fileAccessRecord('case1','incident_report',[['name'=>'statement.pdf','type'=>'application/pdf','content'=>'SYNTHETIC-STATEMENT'],['name'=>'photo.png','type'=>'image/png','content'=>'SYNTHETIC-PHOTO']]);
    fileAccessRecord('case2','incident_report',[['name'=>'other.pdf','type'=>'application/pdf','content'=>'SYNTHETIC-OTHER']]);
    fileAccessRecord('public1','good_moral',[['name'=>'public.pdf','type'=>'application/pdf','content'=>'SYNTHETIC-PUBLIC']]);
    DB::table('confidential_cases')->insert([
        ['id'=>'case1','code'=>'VIS-CASE1','assigned_admin_id'=>'owner','created_at'=>now(),'updated_at'=>now()],
        ['id'=>'case2','code'=>'VIS-CASE2','assigned_admin_id'=>'blocked','created_at'=>now(),'updated_at'=>now()],
        ['id'=>'public1','code'=>'VIS-PUBLIC','assigned_admin_id'=>'owner','created_at'=>now(),'updated_at'=>now()],
    ]);
    DB::table('personnel_assignments')->insert(['id'=>'transaction:case1','staff_id'=>'owner','staff_name'=>'Fixture owner','revision'=>1,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
});
afterEach(function(){foreach(['confidential_file_permissions','confidential_file_requests','confidential_requests','confidential_cases','personnel_assignments','shared_transactions','notification_outbox','system_audit','staff_users'] as $table)Schema::dropIfExists($table);});

/** Writes a synthetic encrypted service record with base64 attachments. */
function fileAccessRecord(string $id,string $service,array $files):void{
    $attachments=array_map(fn($file)=>['name'=>$file['name'],'type'=>$file['type'],'dataUrl'=>'data:'.$file['type'].';base64,'.base64_encode($file['content']),'uploadedAt'=>'2026-10-12T09:00:00+08:00'],$files);
    $payload=Crypt::encryptString(json_encode(['id'=>$id,'visitId'=>'VIS-'.strtoupper($id),'service'=>$service,'assignmentKey'=>'transaction:'.$id,'attachments'=>$attachments]));
    DB::table('shared_transactions')->updateOrInsert(['id'=>$id],['payload'=>$payload,'created_at'=>now(),'updated_at'=>now()]);
}
/** One signed-in session per staff member and test; a new token is a new session. */
function fileHeaders(string $id,bool $fresh=false):array{
    static $tokens=[];$key=spl_object_id(app()).':'.$id;
    if($fresh||!isset($tokens[$key]))$tokens[$key]=StaffAuth::token(DB::table('staff_users')->where('id',$id)->first());
    return ['Authorization'=>'Bearer '.$tokens[$key]];
}
function fileCatalog(string $staff,string $record='case1'):array{
    return test()->getJson('/api/confidential/files?sourceType=transaction&recordId='.$record,fileHeaders($staff))->assertOk()->json('files');
}
function requestFile(string $staff,string $slot='attachment:0',string $record='case1'):string{
    $file=collect(fileCatalog($staff,$record))->firstWhere('slot',$slot);
    return test()->postJson('/api/confidential/file-requests',['sourceType'=>'transaction','recordId'=>$record,'fileSlot'=>$slot,'fileId'=>$file['fileId'],'reason'=>'Review the synthetic statement'],fileHeaders($staff))->assertCreated()->json('id');
}
function approveFile(string $requestId,int $minutes=5,bool $download=false):string{
    test()->patchJson('/api/confidential/file-requests/'.$requestId,['decision'=>'Approved','minutes'=>$minutes,'allowDownload'=>$download],fileHeaders('super'))->assertOk();
    return DB::table('confidential_file_permissions')->where('request_id',$requestId)->value('id');
}
function servePath(string $permission,string $operation='view'):string{return '/api/confidential/file-permissions/'.$permission.'/content/'.$operation;}

it('lets the assigned Admin request, receive approval and view only the approved file',function(){
    $files=fileCatalog('owner');
    expect($files)->toHaveCount(2);
    // Before approval the catalog exposes names and opaque identifiers only, never content or storage metadata.
    foreach($files as $file)expect($file)->not->toHaveKeys(['dataUrl','type','size'])->and($file['accessStatus'])->toBeNull();
    $requestId=requestFile('owner');
    expect(DB::table('confidential_file_permissions')->count())->toBe(0);
    $this->getJson(servePath('00000000-0000-0000-0000-000000000000'),fileHeaders('owner'))->assertForbidden();
    $permission=approveFile($requestId);
    $response=$this->get(servePath($permission),fileHeaders('owner'))->assertOk();
    expect($response->getContent())->toBe('SYNTHETIC-STATEMENT')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('Content-Disposition'))->toContain('inline');
    // View-only approval does not allow download.
    $this->get(servePath($permission,'download'),fileHeaders('owner'))->assertForbidden();
    $this->get(servePath($permission,'print'),fileHeaders('owner'))->assertNotFound();
    expect(DB::table('system_audit')->where('action','Confidential file viewed')->count())->toBe(1)
        ->and(DB::table('system_audit')->where('action','Unauthorized confidential file access attempt')->count())->toBeGreaterThan(0);
    $listed=collect($this->getJson('/api/confidential/file-requests',fileHeaders('owner'))->assertOk()->json('requests'))->firstWhere('id',$requestId);
    expect($listed)->toMatchArray(['requestStatus'=>'Approved','accessStatus'=>'Access Granted','permissionId'=>$permission,'allowDownload'=>false,'canRevoke'=>false]);
});

it('serves a download only when download was explicitly approved',function(){
    $permission=approveFile(requestFile('owner'),10,true);
    $response=$this->get(servePath($permission,'download'),fileHeaders('owner'))->assertOk();
    expect($response->getContent())->toBe('SYNTHETIC-STATEMENT')->and($response->headers->get('Content-Disposition'))->toContain('attachment');
});

it('refuses access requests from unassigned, non-confidential and non-Admin staff and from anonymous callers',function(){
    $owner=collect(fileCatalog('owner'))->firstWhere('slot','attachment:0');
    $body=['sourceType'=>'transaction','recordId'=>'case1','fileSlot'=>'attachment:0','fileId'=>$owner['fileId'],'reason'=>'Review the synthetic statement'];
    $this->getJson('/api/confidential/files?sourceType=transaction&recordId=case1')->assertUnauthorized();
    $this->postJson('/api/confidential/file-requests',$body)->assertUnauthorized();
    foreach(['other','blocked'] as $staff){
        $this->getJson('/api/confidential/files?sourceType=transaction&recordId=case1',fileHeaders($staff))->assertForbidden();
        $this->postJson('/api/confidential/file-requests',$body,fileHeaders($staff))->assertForbidden();
    }
    // Being assigned is not enough without confidential access.
    $this->getJson('/api/confidential/files?sourceType=transaction&recordId=case2',fileHeaders('blocked'))->assertForbidden();
    // The Super Admin approves requests but cannot request or open files.
    $this->getJson('/api/confidential/files?sourceType=transaction&recordId=case1',fileHeaders('super'))->assertForbidden();
    $this->postJson('/api/confidential/file-requests',$body,fileHeaders('super'))->assertForbidden();
    // Non-confidential services are not part of this flow.
    $this->getJson('/api/confidential/files?sourceType=transaction&recordId=public1',fileHeaders('owner'))->assertForbidden();
    // A personnel assignment to someone else overrides the case assignment.
    DB::table('personnel_assignments')->where('id','transaction:case1')->update(['staff_id'=>'other','revision'=>2]);
    $this->getJson('/api/confidential/files?sourceType=transaction&recordId=case1',fileHeaders('owner'))->assertForbidden();
    $this->postJson('/api/confidential/file-requests',$body,fileHeaders('owner'))->assertForbidden();
    expect(DB::table('confidential_file_requests')->count())->toBe(0);
});

it('binds a request to one current file and rejects forged or mismatched identifiers',function(){
    $files=collect(fileCatalog('owner'))->keyBy('slot');
    $base=['sourceType'=>'transaction','recordId'=>'case1','reason'=>'Review the synthetic statement'];
    // A file identifier from one slot cannot be used to request another slot or another record.
    $this->postJson('/api/confidential/file-requests',$base+['fileSlot'=>'attachment:1','fileId'=>$files['attachment:0']['fileId']],fileHeaders('owner'))->assertConflict();
    $this->postJson('/api/confidential/file-requests',['recordId'=>'case2']+$base+['fileSlot'=>'attachment:0','fileId'=>$files['attachment:0']['fileId']],fileHeaders('owner'))->assertForbidden();
    $this->postJson('/api/confidential/file-requests',$base+['fileSlot'=>'attachment:9','fileId'=>str_repeat('a',64)],fileHeaders('owner'))->assertConflict();
    $this->postJson('/api/confidential/file-requests',$base+['fileSlot'=>'attachment:0','fileId'=>'not-a-hash'],fileHeaders('owner'))->assertUnprocessable();
    $first=requestFile('owner');
    // Duplicate pending requests are refused.
    $this->postJson('/api/confidential/file-requests',$base+['fileSlot'=>'attachment:0','fileId'=>$files['attachment:0']['fileId']],fileHeaders('owner'))->assertConflict();
    $permission=approveFile($first);
    // The permission serves exactly the approved slot; the other attachment needs its own approval.
    expect($this->get(servePath($permission),fileHeaders('owner'))->assertOk()->getContent())->toBe('SYNTHETIC-STATEMENT');
    $photo=collect(fileCatalog('owner'))->firstWhere('slot','attachment:1');
    expect($photo['accessStatus'])->toBeNull()->and($photo['permissionId'])->toBeNull();
});

it('denies direct API use of a permission by anyone other than the approved session',function(){
    $permission=approveFile(requestFile('owner'));
    $this->get(servePath($permission))->assertUnauthorized();
    $this->get(servePath($permission),['Authorization'=>'Bearer forged-token'])->assertUnauthorized();
    // Another eligible Admin, the Super Admin, and the same Admin in a different session are all refused.
    $this->get(servePath($permission),fileHeaders('other'))->assertForbidden();
    $this->get(servePath($permission),fileHeaders('super'))->assertForbidden();
    $this->get(servePath($permission),fileHeaders('owner',true))->assertForbidden();
    // Admins cannot approve or revoke, including their own requests.
    $pending=requestFile('owner','attachment:1');
    $this->patchJson('/api/confidential/file-requests/'.$pending,['decision'=>'Approved','minutes'=>5],fileHeaders('owner',true))->assertForbidden();
    $this->patchJson('/api/confidential/file-permissions/'.$permission.'/revoke',['reason'=>'Not allowed to revoke'],fileHeaders('other'))->assertForbidden();
    $this->patchJson('/api/confidential/file-requests/'.$pending,['decision'=>'Approved','minutes'=>5])->assertUnauthorized();
    $this->patchJson('/api/confidential/file-permissions/'.$permission.'/revoke',['reason'=>'Not allowed to revoke'])->assertUnauthorized();
    // Approval durations are limited to the offered choices.
    $this->patchJson('/api/confidential/file-requests/'.$pending,['decision'=>'Approved','minutes'=>600],fileHeaders('super'))->assertUnprocessable();
});

it('stops serving a file as soon as its permission expires',function(){
    $permission=approveFile(requestFile('owner'),5);
    $this->get(servePath($permission),fileHeaders('owner'))->assertOk();
    $this->travel(4)->minutes();
    $this->get(servePath($permission),fileHeaders('owner'))->assertOk();
    $this->travel(2)->minutes();
    $this->get(servePath($permission),fileHeaders('owner'))->assertForbidden();
    expect(collect($this->getJson('/api/confidential/file-requests',fileHeaders('owner'))->json('requests'))->first()['accessStatus'])->toBe('Expired')
        ->and(DB::table('system_audit')->where('action','Confidential file permission expired')->count())->toBe(1);
    // An expired permission cannot be revoked or reused; a new request is required.
    $this->patchJson('/api/confidential/file-permissions/'.$permission.'/revoke',['reason'=>'Expired already'],fileHeaders('super'))->assertConflict();
});

it('stops serving a file immediately after revocation, with no cached copy left to reuse',function(){
    $permission=approveFile(requestFile('owner'),30,true);
    $first=$this->get(servePath($permission),fileHeaders('owner'))->assertOk();
    // Content is never cacheable, so a browser or proxy must not keep a reusable copy.
    expect($first->headers->get('Cache-Control'))->toContain('no-store')->and($first->headers->get('Pragma'))->toBe('no-cache');
    $this->patchJson('/api/confidential/file-permissions/'.$permission.'/revoke',['reason'=>'Synthetic revocation'],fileHeaders('super'))->assertOk();
    foreach(['view','download'] as $operation)$this->get(servePath($permission,$operation),fileHeaders('owner'))->assertForbidden();
    $this->get(servePath($permission),fileHeaders('owner')+['Range'=>'bytes=0-4'])->assertForbidden();
    $listed=collect($this->getJson('/api/confidential/file-requests',fileHeaders('super'))->json('requests'))->first();
    expect($listed)->toMatchArray(['accessStatus'=>'Revoked','revocationReason'=>'Synthetic revocation','canRevoke'=>false]);
    $this->patchJson('/api/confidential/file-permissions/'.$permission.'/revoke',['reason'=>'Synthetic revocation'],fileHeaders('super'))->assertConflict();
    expect(DB::table('system_audit')->where('action','Confidential file access revoked')->count())->toBe(1);
});

it('rechecks assignment, capability and the file itself on every request',function(string $change){
    $permission=approveFile(requestFile('owner'),30);
    $this->get(servePath($permission),fileHeaders('owner'))->assertOk();
    match($change){
        'case reassigned'=>DB::table('confidential_cases')->where('id','case1')->update(['assigned_admin_id'=>'other','updated_at'=>now()->addSecond()]),
        'confidential access removed'=>DB::table('staff_users')->where('id','owner')->update(['confidential_access'=>false]),
        'personnel assignment moved'=>DB::table('personnel_assignments')->where('id','transaction:case1')->update(['staff_id'=>'other','revision'=>2]),
        'file replaced'=>fileAccessRecord('case1','incident_report',[['name'=>'statement.pdf','type'=>'application/pdf','content'=>'REPLACED-CONTENT'],['name'=>'photo.png','type'=>'image/png','content'=>'SYNTHETIC-PHOTO']]),
    };
    $this->get(servePath($permission),fileHeaders('owner'))->assertStatus(410);
    // The grant is revoked, so later requests stay refused and nothing of the file is returned.
    expect(DB::table('confidential_file_permissions')->where('id',$permission)->value('revoked_at'))->not->toBeNull();
    $again=$this->get(servePath($permission),fileHeaders('owner'))->assertForbidden();
    expect($again->getContent())->not->toContain('SYNTHETIC-STATEMENT')->not->toContain('REPLACED-CONTENT');
})->with(['case reassigned','confidential access removed','personnel assignment moved','file replaced']);

it('ends pending requests and grants when the requesting session ends or the account is deactivated',function(){
    $pending=requestFile('owner','attachment:1');
    $permission=approveFile(requestFile('owner'),30);
    $this->postJson('/api/logout',[],fileHeaders('owner'))->assertOk();
    $this->get(servePath($permission),fileHeaders('owner'))->assertUnauthorized();
    $this->get(servePath($permission),fileHeaders('owner',true))->assertForbidden();
    $this->patchJson('/api/confidential/file-requests/'.$pending,['decision'=>'Approved','minutes'=>5],fileHeaders('super'))->assertConflict();
    expect(DB::table('confidential_file_requests')->where('id',$pending)->value('status'))->toBe('Cancelled')
        ->and(DB::table('confidential_file_permissions')->where('request_id',$pending)->exists())->toBeFalse();
    DB::table('staff_users')->where('id','owner')->update(['is_active'=>false]);
    $this->getJson('/api/confidential/files?sourceType=transaction&recordId=case1',fileHeaders('owner',true))->assertUnauthorized();
});

it('records a declined request without granting access',function(){
    $requestId=requestFile('owner');
    $this->patchJson('/api/confidential/file-requests/'.$requestId,['decision'=>'Declined'],fileHeaders('super'))->assertUnprocessable();
    $this->patchJson('/api/confidential/file-requests/'.$requestId,['decision'=>'Declined','reason'=>'Not required for this case'],fileHeaders('super'))->assertOk();
    $this->patchJson('/api/confidential/file-requests/'.$requestId,['decision'=>'Approved','minutes'=>5],fileHeaders('super'))->assertConflict();
    expect(DB::table('confidential_file_permissions')->count())->toBe(0)
        ->and(collect(fileCatalog('owner'))->firstWhere('slot','attachment:0'))->toMatchArray(['requestStatus'=>'Declined','accessStatus'=>null,'decisionReason'=>'Not required for this case']);
});

it('keeps the retired record-wide request, approval and unlock endpoints closed',function(){
    $this->postJson('/api/confidential/requests',['caseId'=>'case1','reason'=>'Legacy request'],fileHeaders('owner'))->assertStatus(410);
    $this->patchJson('/api/confidential/requests/legacy',['decision'=>'Approved'],fileHeaders('super'))->assertStatus(410);
    $this->postJson('/api/confidential/cases/case1/unlock',['password'=>'FixturePassword123'],fileHeaders('owner'))->assertStatus(410);
});

it('lists file approvals only to the requesting Admin with their current access status',function(){
    $granted=requestFile('owner');$permission=approveFile($granted);
    $declined=requestFile('owner','attachment:1');
    $this->patchJson('/api/confidential/file-requests/'.$declined,['decision'=>'Declined','reason'=>'Not needed for this review'],fileHeaders('super'))->assertOk();
    $this->getJson('/api/confidential/approvals')->assertUnauthorized();
    $this->getJson('/api/confidential/approvals',fileHeaders('super'))->assertForbidden();
    foreach(['other','blocked'] as $staff)$this->getJson('/api/confidential/approvals',fileHeaders($staff))->assertOk()->assertJsonCount(0,'approvals');
    $list=collect($this->getJson('/api/confidential/approvals',fileHeaders('owner'))->assertOk()->assertHeader('Cache-Control','no-store, private')->json('approvals'));
    expect($list)->toHaveCount(2)->and($list->firstWhere('id',$granted)['accessStatus'])->toBe('Access Granted')->and($list->firstWhere('id',$declined)['accessStatus'])->toBe('Declined');
    expect(json_encode($list))->not->toContain('SYNTHETIC-STATEMENT')->not->toContain('dataUrl');
    // Expiry is reported and audited once.
    $this->travel(6)->minutes();
    $this->getJson('/api/confidential/approvals',fileHeaders('owner'))->assertOk();
    $expired=collect($this->getJson('/api/confidential/approvals',fileHeaders('owner'))->json('approvals'))->firstWhere('id',$granted);
    expect($expired['accessStatus'])->toBe('Expired')->and(DB::table('system_audit')->where('action','Confidential file permission expired')->count())->toBe(1);
    // A revoked grant is reported as revoked.
    $again=requestFile('owner');$second=approveFile($again);
    $this->patchJson('/api/confidential/file-permissions/'.$second.'/revoke',['reason'=>'Review completed early'],fileHeaders('super'))->assertOk();
    expect(collect($this->getJson('/api/confidential/approvals',fileHeaders('owner'))->json('approvals'))->firstWhere('id',$again)['accessStatus'])->toBe('Revoked');
    $this->getJson(servePath($second),fileHeaders('owner'))->assertForbidden();
});

it('shows pending file requests only to Super Admin and drops reviewed or no-longer-eligible requests',function(){
    $pending=requestFile('owner');
    $this->getJson('/api/confidential/notifications')->assertUnauthorized();
    foreach(['owner','other','blocked'] as $staff)$this->getJson('/api/confidential/notifications',fileHeaders($staff))->assertForbidden();
    $this->getJson('/api/confidential/notifications',fileHeaders('super'))->assertOk()->assertJsonCount(1,'requests')->assertJsonPath('requests.0.id',$pending)->assertJsonPath('requests.0.requester_name','Fixture owner')->assertJsonPath('requests.0.file_access_request',true);
    $this->patchJson('/api/confidential/file-requests/'.$pending,['decision'=>'Declined','reason'=>'Not needed for this review'],fileHeaders('super'))->assertOk();
    $this->getJson('/api/confidential/notifications',fileHeaders('super'))->assertOk()->assertJsonCount(0,'requests');
    // A pending request whose requester lost confidential access is cancelled, audited and never shown.
    $stale=requestFile('owner','attachment:1');
    DB::table('staff_users')->where('id','owner')->update(['confidential_access'=>false]);
    $this->getJson('/api/confidential/notifications',fileHeaders('super'))->assertOk()->assertJsonCount(0,'requests');
    expect(DB::table('confidential_file_requests')->where('id',$stale)->value('status'))->toBe('Cancelled')
        ->and(DB::table('system_audit')->where('action','Confidential file request cancelled after authorization changed')->count())->toBe(1);
});

it('revokes active file permissions and cancels pending requests when account management removes confidential access',function(){
    $granted=requestFile('owner');$permission=approveFile($granted);$pending=requestFile('owner','attachment:1');
    $this->getJson(servePath($permission),fileHeaders('owner'))->assertOk();
    $super=fileHeaders('super');$this->postJson('/api/password/confirm',['password'=>'FixturePassword123'],$super)->assertOk();
    // Only a Super Admin can change the account.
    $this->patchJson('/api/admins/owner',['confidentialAccess'=>false],fileHeaders('other'))->assertForbidden();
    $this->patchJson('/api/admins/owner',['confidentialAccess'=>false],$super)->assertOk();
    expect(DB::table('confidential_file_permissions')->where('id',$permission)->value('revocation_reason'))->toBe('Confidential service access removed.')
        ->and(DB::table('confidential_file_requests')->where('id',$pending)->value('status'))->toBe('Cancelled')
        ->and(DB::table('system_audit')->where('action','File access revoked after Admin authorization change')->count())->toBe(1);
    $this->getJson(servePath($permission),fileHeaders('owner'))->assertForbidden();
});
