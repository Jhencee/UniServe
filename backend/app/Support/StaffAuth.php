<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class StaffAuth
{
    public static function needsPasswordChange(object $user): bool {
        if (!empty($user->is_temporary_password)) return true;
        return \Illuminate\Support\Facades\Cache::remember('default-password:'.hash('sha256',$user->password_hash),3600,function()use($user){
            foreach(['1234','admin','password','admin123'] as $password)if(password_verify($password,$user->password_hash))return true;
            return false;
        });
    }
    public static function temporaryPasswordExpired(object $user): bool {
        return !empty($user->is_temporary_password)
            && !empty($user->temporary_password_expires_at)
            && \Carbon\CarbonImmutable::parse($user->temporary_password_expires_at)->isPast();
    }
    public static function token(object $user): string
    {
        $token=Crypt::encryptString(json_encode([
            'nonce'=>bin2hex(random_bytes(16)), 'id' => $user->id, 'expires' => now()->timestamp + 3600,
            'credential' => hash('sha256', $user->password_hash.($user->mfa_secret??'').($user->mfa_version??'')),
            'epoch' => \Illuminate\Support\Facades\Cache::get('system:credential-epoch','initial'),
        ]));
        StaffSessions::register($token,$user);
        return $token;
    }

    public static function user(Request $request, ?string $role = null, bool $allowPasswordChange = false): object
    {
        abort_if(\Illuminate\Support\Facades\Cache::get('revoked-token:'.hash('sha256',$request->bearerToken()??'')),401,'Please sign in again.');
        try {
            $payload = json_decode(Crypt::decryptString($request->bearerToken() ?? ''), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            abort(401, 'Please sign in again.');
        }
        $user = DB::table('staff_users')->where('id', $payload['id'] ?? '')->first();
        abort_unless(hash_equals((string)\Illuminate\Support\Facades\Cache::get('system:credential-epoch','initial'), (string)($payload['epoch']??'initial')),401,'Data was restored. Please sign in again.');
        abort_unless($user && $user->is_active && ($payload['expires'] ?? 0) > now()->timestamp
            && hash_equals(hash('sha256', $user->password_hash.($user->mfa_secret??'').($user->mfa_version??'')), $payload['credential'] ?? ''), 401, 'Please sign in again.');
        StaffSessions::check($request,$user);
        abort_if($role !== null && $user->role !== $role, 403, $role === 'ADMIN' ? 'Admin access required.' : 'Super Admin access required.');
        abort_if(!$allowPasswordChange && self::needsPasswordChange($user) && !$request->is('api/profile') && !$request->is('api/password') && !$request->is('api/logout'),403,'Change your default password in My Profile first.');
        return $user;
    }

    /**
     * Staff sign in with their email address. The username column is kept for existing accounts, history and
     * relationships; new accounts get a unique internal value derived from the email address, never entered by staff.
     */
    public static function internalUsername(string $email, ?string $ignoreId = null): string
    {
        $base = preg_replace('/[^A-Za-z0-9_.-]+/', '', strstr($email, '@', true) ?: $email) ?: 'staff';
        $base = substr(ucfirst($base), 0, 40);
        $candidate = $base;
        for ($suffix = 2; DB::table('staff_users')->where('username', $candidate)->when($ignoreId, fn ($q) => $q->where('id', '<>', $ignoreId))->exists(); $suffix++) {
            $candidate = $base.'-'.$suffix;
        }
        return $candidate;
    }

    /** Case-insensitive email uniqueness, excluding the account being edited. */
    public static function emailInUse(string $email, ?string $ignoreId = null): bool
    {
        return DB::table('staff_users')->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])
            ->when($ignoreId, fn ($q) => $q->where('id', '<>', $ignoreId))->exists();
    }

    /**
     * Finds the staff account for a sign-in identifier. The registered email address is matched first
     * (case-insensitive); the legacy username is only a fallback so accounts without an email address are not locked out.
     */
    public static function findForSignIn(string $identifier): ?object
    {
        $identifier = trim($identifier);
        if ($identifier === '') return null;
        $staff = fn () => DB::table('staff_users')->whereIn('role', ['ADMIN', 'SUPER_ADMIN']);
        return $staff()->whereRaw('LOWER(email) = ?', [mb_strtolower($identifier)])->first()
            ?? $staff()->where('username', $identifier)->first();
    }

    public static function present(object $user): array
    {
        return ['id' => $user->id, 'username' => $user->username, 'email' => $user->email,
            'fullName' => $user->full_name, 'role' => $user->role, 'active' => (bool) $user->is_active,
            'confidentialAccess' => (bool) $user->confidential_access,
            'manageServiceConfidentiality' => (bool) ($user->manage_service_confidentiality ?? false),
            'confidentialApprover' => false,
            'requiresPasswordChange'=>self::needsPasswordChange($user)];
    }
}
