<?php

namespace App\Http\Controllers;

use App\Support\StaffAuth;
use Illuminate\Validation\Rule;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class StaffLoginController extends Controller
{
    public function session(Request $request): JsonResponse
    {
        // Page entry validation still permits staff to reach My Profile and replace a temporary/default password.
        $user = StaffAuth::user($request, null, true);
        return response()->json(['user' => StaffAuth::present($user)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function serviceConfidentialityPermission(Request $request): JsonResponse
    {
        $user = StaffAuth::user($request, 'ADMIN');
        return response()->json(['manageServiceConfidentiality' => (bool) ($user->manage_service_confidentiality ?? false)])
            ->header('Cache-Control', 'no-store');
    }

    public function confirmPassword(Request $request): JsonResponse
    {
        $user=StaffAuth::user($request);
        $data=$request->validate(['password'=>'required|string|max:255']);
        abort_unless(Hash::check($data['password'],$user->password_hash),422,'Incorrect password.');
        \Illuminate\Support\Facades\Cache::put('staff-confirmed:'.hash('sha256',$request->bearerToken()),true,300);
        return response()->json(['confirmed'=>true]);
    }
    public function challenge():JsonResponse {
        $enabled=(bool)config('services.turnstile.enabled');
        abort_if($enabled&&(!config('services.turnstile.site_key')||!config('services.turnstile.secret_key')),503,'Sign-in verification is not configured. Contact the office.');
        return response()->json(['enabled'=>$enabled,'siteKey'=>$enabled?config('services.turnstile.site_key'):null]);
    }
    public function logout(Request $request):JsonResponse {
        $user=StaffAuth::user($request,null,true);
        \App\Support\StaffSessions::end((string)$request->bearerToken(),$user);
        return response()->json(['loggedOut'=>true])->header('Cache-Control','no-store, private')->header('Clear-Site-Data','"cache"');
    }
    public function profile(Request $request): JsonResponse
    {
        $user = StaffAuth::user($request, 'SUPER_ADMIN');
        // The username is internal and no longer edited here; it is kept unchanged. Email rules apply only when it changes.
        $emailChanged = mb_strtolower(trim((string) $request->input('email'))) !== mb_strtolower(trim((string) ($user->email ?? '')));
        $data = $request->validate([
            'fullName' => ['required', 'string', 'max:120'],
            'email' => $emailChanged ? ['required', 'email', 'max:120', Rule::unique('staff_users', 'email')->ignore($user->id, 'id'), function ($attribute, $value, $fail) use ($user) { if (is_string($value) && StaffAuth::emailInUse($value, $user->id)) $fail('That email address is already in use.'); }] : ['required', 'string'],
            'current_password' => ['nullable', 'string', 'max:255'],
            'new_password' => ['nullable', ...\App\Support\AccountPassword::rules(), 'confirmed'],
        ], ['new_password.regex' => \App\Support\AccountPassword::HINT, 'email.required' => 'Enter an email address.', 'email.email' => 'Enter a valid email address.', 'email.unique' => 'That email address is already in use.']);
        // A full-name change needs no password. The sign-in email address and the password are sensitive and
        // always require the current password; a supplied password is always verified.
        if (! $emailChanged) $data['email'] = (string) ($user->email ?? '');
        $sensitive = $emailChanged || ! empty($data['new_password']);
        if ($sensitive && empty($data['current_password'])) {
            return response()->json(['message' => 'Enter your current password to change your email address or password.', 'errors' => ['current_password' => ['Enter your current password to change your email address or password.']]], 422);
        }
        if (! empty($data['current_password']) && ! Hash::check($data['current_password'], $user->password_hash)) {
            return response()->json(['message' => 'Incorrect current password.'], 422);
        }
        abort_if(StaffAuth::needsPasswordChange($user) && empty($data['new_password']),422,'Set a new password to replace the default password.');
        $values = ['full_name' => $data['fullName'], 'email' => $data['email'], 'updated_at' => now()];
        if (! empty($data['new_password'])) {
            $values['password_hash'] = Hash::make($data['new_password']);
            $values['is_temporary_password'] = false;
            $values['temporary_password_expires_at'] = null;
        }
        DB::table('staff_users')->where('id', $user->id)->update($values);
        $user = DB::table('staff_users')->where('id', $user->id)->first();
        return response()->json(['user' => StaffAuth::present($user), 'token' => StaffAuth::token($user)]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = StaffAuth::user($request);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'new_password' => ['required', ...\App\Support\AccountPassword::rules(), 'confirmed'],
        ], ['new_password.regex' => \App\Support\AccountPassword::HINT]);
        if (! Hash::check($data['current_password'], $user->password_hash)) {
            return response()->json(['message' => 'Incorrect current password.'], 422);
        }
        $updated = DB::transaction(function () use ($user, $data) {
            DB::table('staff_users')->where('id', $user->id)->update([
                'password_hash' => Hash::make($data['new_password']),
                'is_temporary_password' => false,
                'temporary_password_expires_at' => null,
            ]);
            DB::table('notification_outbox')->where('visit_id', $user->id)->where('kind', 'admin-credentials')->whereIn('status', ['pending', 'sending', 'failed', 'paused'])->update(['status' => 'superseded', 'body' => '', 'updated_at' => now()]);
            return DB::table('staff_users')->where('id', $user->id)->first();
        });
        return response()->json(['message' => 'Password updated.','user'=>StaffAuth::present($updated),'token'=>StaffAuth::token($updated)]);
    }

    public function __invoke(Request $request): JsonResponse
    {
        if(config('services.turnstile.enabled')){
            abort_unless(config('services.turnstile.secret_key')&&config('services.turnstile.site_key'),503,'Sign-in verification is not configured. Contact the office.');
            $request->validate(['turnstileToken'=>'required|string|max:2048'],['turnstileToken.required'=>'Complete the security check before signing in.']);
            try {
                $response=\Illuminate\Support\Facades\Http::asForm()->timeout(10)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify',[
                    'secret'=>config('services.turnstile.secret_key'),'response'=>$request->input('turnstileToken'),'remoteip'=>$request->ip(),
                ]);
            }catch(\Throwable $e){abort(503,'Security verification is unavailable. Please try again.');}
            abort_unless($response->successful(),503,'Security verification is unavailable. Please try again.');
            $check=$response->json();
            // Dummy keys return test metadata rather than the requested action.
            $testingKeys=app()->environment(['local','testing'])
                && config('services.turnstile.site_key')==='1x00000000000000000000AA'
                && config('services.turnstile.secret_key')==='1x0000000000000000000000000000000AA';
            abort_unless(($check['success']??false)===true&&($testingKeys||($check['action']??'')==='staff-login'),422,'Security check failed or expired. Please try again.');
            $hostnames=config('services.turnstile.hostnames',[]);
            // Cloudflare's documented test secret always reports example.com as hostname.
            // Permit that synthetic hostname only with the paired test keys in local/testing.
            abort_if(!$testingKeys&&$hostnames&&!in_array($check['hostname']??'',$hostnames,true),422,'Security check did not match this site.');
        }
        $input = $request->validate([
            'mfaCode' => ['nullable','string','max:80'],
            // Staff sign in with their email address. "username" is still accepted for older clients.
            'email' => ['required_without:username', 'nullable', 'string', 'max:120'],
            'username' => ['required_without:email', 'nullable', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:255'],
        ], ['email.required_without' => 'Enter your email address.', 'username.required_without' => 'Enter your email address.']);
        $identifier = trim((string) ($input['email'] ?? $input['username'] ?? ''));
        $attemptKey='staff-login-failed:'.hash('sha256',strtolower($identifier).'|'.$request->ip());
        if(\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($attemptKey,5)){
            $wait=\Illuminate\Support\Facades\RateLimiter::availableIn($attemptKey);
            return response()->json(['message'=>'Too many incorrect attempts. Try again in '.$wait.' seconds.'],429)->header('Retry-After',$wait);
        }
        $user = StaffAuth::findForSignIn($identifier);

        if (! $user || ! Hash::check($input['password'], $user->password_hash)) {
            \Illuminate\Support\Facades\RateLimiter::hit($attemptKey,60);
            return response()->json(['message' => 'Invalid email address or password.'], 401);
        }
        if (! $user->is_active) {
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }
        if (StaffAuth::temporaryPasswordExpired($user)) {
            return response()->json(['passwordExpired'=>true,'message'=>'This temporary password has expired. Use Forgot password to request a reset code.'],403);
        }

        if($user->role==='SUPER_ADMIN' && !empty($user->mfa_secret)){
            if(!$request->filled('mfaCode'))return response()->json(['mfaRequired'=>true,'message'=>'Enter your authenticator code or a recovery code.'],422);
            if(!\App\Support\StaffMfa::verify($user,(string)$request->input('mfaCode'))){\Illuminate\Support\Facades\RateLimiter::hit($attemptKey,60);return response()->json(['message'=>'Invalid or already used authenticator code.'],422);}
        }
        return response()->json(['user' => StaffAuth::present($user), 'token' => StaffAuth::token($user)]);
    }
}
