<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

beforeEach(function(){
    \Tests\Support\LegacySchema::create();
    DB::table('staff_users')->insert([
        'id'=>'u1', 'username'=>'admin', 'email'=>'admin@example.com',
        'full_name'=>'Fixture Administrator', 'role'=>'SUPER_ADMIN',
        'password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123!'),
        'is_active'=>true, 'confidential_access'=>false,
    ]);
});


function superAdminHeaders(): array
{
    $headers=['Authorization' => 'Bearer '.\App\Support\StaffAuth::token(DB::table('staff_users')->where('role', 'SUPER_ADMIN')->first())];
    test()->postJson('/api/password/confirm',['password'=>'FixturePassword123!'],$headers)->assertOk();
    return $headers;
}

it('rejects account management without super admin credentials', function () {
    $this->getJson('/api/admins')->assertUnauthorized();
    $this->postJson('/api/admins', [], ['Authorization' => 'Basic '.base64_encode('oss.admin:1234')])->assertUnauthorized();
});

it('creates edits disables resets and removes a database admin', function () {
    $headers = superAdminHeaders();
    $response = $this->postJson('/api/admins', [
        'fullName' => 'Management Test', 'username' => 'management.test',
        'email' => 'management.test@example.com', 'password' => 'OriginalPassword123!',
    ], $headers)->assertCreated();
    $id = $response->json('user.id');
    expect($response->json('user'))->not->toHaveKeys(['password', 'password_hash']);
    $this->postJson('/api/login', ['username' => 'management.test', 'password' => 'OriginalPassword123!'])->assertOk();
    $this->patchJson('/api/admins/'.$id, ['fullName' => 'Edited Name', 'confidentialAccess' => true, 'active' => false], $headers)
        ->assertOk()->assertJsonPath('user.fullName', 'Edited Name')->assertJsonPath('user.confidentialAccess', true);
    $this->postJson('/api/login', ['username' => 'management.test', 'password' => 'OriginalPassword123!'])->assertForbidden();
    $this->patchJson('/api/admins/'.$id, ['active' => true, 'password' => 'ReplacementPassword123!'], $headers)->assertOk();
    $this->postJson('/api/login', ['username' => 'management.test', 'password' => 'ReplacementPassword123!'])->assertOk();
    $this->getJson('/api/admins', $headers)->assertOk()->assertJsonFragment(['username' => 'Management.test']);
    $this->deleteJson('/api/admins/'.$id, [], $headers)->assertOk();
    expect(DB::table('staff_users')->where('id', $id)->exists())->toBeFalse();
});

it('keeps the internal username, requires a unique email and signs in by email', function () {
    $headers = superAdminHeaders();
    $id = $this->postJson('/api/admins', ['fullName' => 'Legacy Admin', 'username' => 'legacy.admin', 'email' => 'legacy.admin@example.com', 'password' => 'OriginalPassword123!'], $headers)->assertCreated()->json('user.id');
    DB::table('staff_users')->where('id', $id)->update(['username' => 'legacy admin@oss']);
    $this->patchJson('/api/admins/'.$id, ['firstName' => 'Renamed', 'lastName' => 'Admin', 'fullName' => 'Renamed Admin', 'username' => 'legacy admin@oss', 'email' => 'Legacy.Admin@example.com'], $headers)
        ->assertOk()->assertJsonPath('user.fullName', 'Renamed Admin');
    expect(DB::table('staff_users')->where('id', $id)->value('username'))->toBe('legacy admin@oss');
    expect(DB::table('staff_users')->where('id', $id)->value('email'))->toBe('legacy.admin@example.com');
    $this->patchJson('/api/admins/'.$id, ['username' => 'ignored.name'], $headers)->assertOk();
    expect(DB::table('staff_users')->where('id', $id)->value('username'))->toBe('legacy admin@oss');
    $this->patchJson('/api/admins/'.$id, ['email' => ''], $headers)->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson('/api/admins', ['fullName' => 'Duplicate', 'email' => 'LEGACY.ADMIN@example.com', 'password' => 'OriginalPassword123!'], $headers)->assertUnprocessable()->assertJsonValidationErrors('email');
    $second = $this->postJson('/api/admins', ['fullName' => 'Second Admin', 'email' => 'legacy.admin@other.example', 'password' => 'OriginalPassword123!'], $headers)->assertCreated()->json('user');
    expect($second['username'])->toBe('Legacy.admin');
    $this->postJson('/api/login', ['email' => 'legacy.admin@other.example', 'password' => 'OriginalPassword123!'])->assertOk();
});

it('validates duplicate accounts and protects reserved super admin identifiers', function () {
    $data = ['fullName' => 'Test', 'username' => 'admin', 'password' => '1234'];
    $this->postJson('/api/admins', $data, superAdminHeaders())->assertUnprocessable();
    $data['username'] = 'oss.admin';
    $this->postJson('/api/admins', $data, superAdminHeaders())->assertUnprocessable();
    $this->patchJson('/api/admins/u1', ['active' => false], superAdminHeaders())->assertNotFound();
});

it('lists database super admins without exposing credentials or allowing account management edits', function () {
    $headers = superAdminHeaders();
    $response = $this->getJson('/api/admins', $headers)->assertOk()->assertJsonCount(1, 'users')
        ->assertJsonPath('users.0.id', 'u1')->assertJsonPath('users.0.role', 'SUPER_ADMIN');
    expect($response->json('users.0'))->not->toHaveKeys(['password', 'password_hash']);
    $this->deleteJson('/api/admins/u1', [], $headers)->assertNotFound();
});

function serviceConfidentialityAdmin(bool $granted=false): void
{
    DB::table('staff_users')->insert(['id'=>'u-scp','username'=>'Scp.admin','email'=>'scp.admin@example.com','full_name'=>'Permission Fixture Admin','role'=>'ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('AdminFixturePassword123!'),'is_active'=>true,'confidential_access'=>false,'manage_service_confidentiality'=>$granted]);
}
function serviceConfidentialityAudit(): \Illuminate\Support\Collection
{
    return DB::table('system_audit')->where('action','like','%Manage Service Confidentiality%')->where('source','server')->get();
}

it('records a server-side audit entry when a Super Admin grants Manage Service Confidentiality', function () {
    \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-13 09:15:00','Asia/Manila'));
    serviceConfidentialityAdmin();$headers=superAdminHeaders();
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>'  Office memo OSS-2026-041  '],$headers)->assertOk()->assertJsonPath('user.manageServiceConfidentiality',true);
    expect((bool)DB::table('staff_users')->where('id','u-scp')->value('manage_service_confidentiality'))->toBeTrue();
    $rows=serviceConfidentialityAudit();expect($rows)->toHaveCount(1);$row=$rows->first();
    expect($row->actor_id)->toBe('u1')->and($row->actor_name)->toBe('Fixture Administrator')->and($row->actor_role)->toBe('SUPER_ADMIN')->and($row->actor_email)->toBe('admin@example.com')
        ->and($row->category)->toBe('Accounts')->and($row->action)->toBe('Granted Manage Service Confidentiality')->and($row->target)->toBe('u-scp')
        ->and(\Carbon\CarbonImmutable::parse($row->created_at)->equalTo(now()))->toBeTrue();
    expect(json_decode($row->changes,true))->toBe([
        ['field'=>'Manage Service Confidentiality','from'=>'not granted','to'=>'granted'],
        ['field'=>'Affected Admin','from'=>'','to'=>'Permission Fixture Admin'],
        ['field'=>'Reason','from'=>'','to'=>'Office memo OSS-2026-041'],
    ]);
    // The generic account-update entry is still written alongside it, so other field changes in the same request stay audited.
    $this->patchJson('/api/admins/u-scp',['fullName'=>'Renamed Fixture Admin','manageServiceConfidentiality'=>false,'manageServiceConfidentialityReason'=>'Rename and revoke together'],$headers)->assertOk();
    expect(DB::table('system_audit')->where('action','Admin account updated')->where('source','server')->count())->toBe(2)
        ->and(DB::table('system_audit')->where('action','Admin account updated')->where('changes','like','%Renamed Fixture Admin%')->where('changes','like','%Rename and revoke together%')->count())->toBe(1);
    expect(serviceConfidentialityAudit())->toHaveCount(2);
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>'Office memo OSS-2026-041'],$headers)->assertOk();
    expect(serviceConfidentialityAudit())->toHaveCount(3);
    // A repeated request that changes nothing writes no further entry.
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>'Office memo OSS-2026-041'],$headers)->assertOk();
    expect(serviceConfidentialityAudit())->toHaveCount(3);
    \Carbon\CarbonImmutable::setTestNow();
});

it('records a server-side audit entry when a Super Admin revokes Manage Service Confidentiality', function () {
    serviceConfidentialityAdmin(true);$headers=superAdminHeaders();
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>false,'manageServiceConfidentialityReason'=>'Reassigned to another office'],$headers)->assertOk()->assertJsonPath('user.manageServiceConfidentiality',false);
    $row=serviceConfidentialityAudit()->sole();
    expect($row->action)->toBe('Revoked Manage Service Confidentiality')->and($row->target)->toBe('u-scp')->and($row->actor_id)->toBe('u1')
        ->and(json_decode($row->changes,true)[0])->toBe(['field'=>'Manage Service Confidentiality','from'=>'granted','to'=>'not granted'])
        ->and(json_decode($row->changes,true)[2]['to'])->toBe('Reassigned to another office');
});

it('requires a reason before changing Manage Service Confidentiality', function () {
    serviceConfidentialityAdmin();$headers=superAdminHeaders();
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true],$headers)->assertUnprocessable()->assertJsonValidationErrors('manageServiceConfidentialityReason');
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>''],$headers)->assertUnprocessable();
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>'ab'],$headers)->assertUnprocessable();
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>'      x     '],$headers)->assertUnprocessable();
    expect((bool)DB::table('staff_users')->where('id','u-scp')->value('manage_service_confidentiality'))->toBeFalse()->and(serviceConfidentialityAudit())->toHaveCount(0);
});

it('refuses Manage Service Confidentiality changes from unauthorized actors and writes no audit entry', function () {
    serviceConfidentialityAdmin();$change=['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>'Office memo OSS-2026-041'];
    // Unauthenticated.
    $this->patchJson('/api/admins/u-scp',$change)->assertUnauthorized();
    // An Admin, including the affected Admin granting themselves.
    $admin=['Authorization'=>'Bearer '.\App\Support\StaffAuth::token(DB::table('staff_users')->where('id','u-scp')->first())];
    $this->patchJson('/api/admins/u-scp',$change,$admin)->assertForbidden();
    // A Super Admin without the recent password confirmation.
    $unconfirmed=['Authorization'=>'Bearer '.\App\Support\StaffAuth::token(DB::table('staff_users')->where('id','u1')->first())];
    $this->patchJson('/api/admins/u-scp',$change,$unconfirmed)->assertStatus(428);
    // Super Admin accounts cannot be targeted, and the permission cannot be set at creation.
    $headers=superAdminHeaders();
    $this->patchJson('/api/admins/u1',$change,$headers)->assertNotFound();
    $this->postJson('/api/admins',['fullName'=>'New Admin','email'=>'new.admin@example.com','password'=>'OriginalPassword123!']+$change,$headers)->assertUnprocessable();
    expect((bool)DB::table('staff_users')->where('id','u-scp')->value('manage_service_confidentiality'))->toBeFalse()->and(serviceConfidentialityAudit())->toHaveCount(0);
});

it('keeps the permission audit entry server-generated, credential-free and atomic with the change', function () {
    serviceConfidentialityAdmin();$headers=superAdminHeaders();
    // Browser-supplied identity, timestamp or source fields cannot shape the server record.
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>true,'manageServiceConfidentialityReason'=>'Office memo OSS-2026-041','actor_id'=>'forged','source'=>'browser','created_at'=>'2020-01-01 00:00:00','target'=>'someone-else'],$headers)->assertOk();
    $row=serviceConfidentialityAudit()->sole();
    expect($row->actor_id)->toBe('u1')->and($row->target)->toBe('u-scp')->and($row->source)->toBe('server')->and(substr((string)$row->created_at,0,4))->not->toBe('2020');
    // No credentials or account secrets are written.
    $stored=json_encode((array)$row);
    expect($stored)->not->toContain('password')->not->toContain('AdminFixturePassword')->not->toContain('scp.admin@example.com')->not->toContain(DB::table('staff_users')->where('id','u-scp')->value('password_hash'));
    // A browser-reported entry is stored separately and cannot overwrite or impersonate the server entry.
    $this->postJson('/api/audit',['id'=>$row->id,'category'=>'Accounts','action'=>'Revoked Manage Service Confidentiality','target'=>'u-scp','changes'=>[['field'=>'Reason','from'=>'','to'=>'forged']]],$headers)->assertOk();
    $fresh=DB::table('system_audit')->where('id',$row->id)->first();
    expect((array)$fresh)->toBe((array)$row)->and(serviceConfidentialityAudit())->toHaveCount(1)
        ->and(DB::table('system_audit')->where('action','Revoked Manage Service Confidentiality')->value('source'))->toBe('browser');
    // There is no route that edits or deletes audit records.
    $this->patchJson('/api/audit',['id'=>$row->id],$headers)->assertStatus(405);
    $this->deleteJson('/api/audit',['id'=>$row->id],$headers)->assertStatus(405);
    expect(DB::table('system_audit')->where('id',$row->id)->exists())->toBeTrue();
    // If the audit entry cannot be written, the permission change is rolled back.
    DB::unprepared("CREATE TRIGGER fail_permission_audit BEFORE INSERT ON system_audit WHEN NEW.action LIKE '%Manage Service Confidentiality%' BEGIN SELECT RAISE(ABORT, 'simulated audit failure'); END");
    $this->patchJson('/api/admins/u-scp',['manageServiceConfidentiality'=>false,'manageServiceConfidentialityReason'=>'Reassigned to another office'],$headers)->assertServerError();
    DB::unprepared('DROP TRIGGER fail_permission_audit');
    expect((bool)DB::table('staff_users')->where('id','u-scp')->value('manage_service_confidentiality'))->toBeTrue();
});
