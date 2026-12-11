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
