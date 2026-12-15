<?php
namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB};

final class StaffSessions
{
    public static function register(string $token, object $user): void
    {
        $key=hash('sha256',$token);
        Cache::put('staff-session:'.$key,['user'=>$user->id,'last'=>now()->timestamp,'expires'=>now()->timestamp+3600],3700);
        $sessions=Cache::get('staff-sessions:'.$user->id,[]);
        $sessions[$key]=['id'=>$key,'started'=>now()->toIso8601String(),'expires'=>now()->timestamp+3600];
        Cache::put('staff-sessions:'.$user->id,array_filter($sessions,fn($s)=>$s['expires']>now()->timestamp),3700);
    }

    public static function check(Request $request, object $user): void
    {
        $key=hash('sha256',$request->bearerToken()??'');
        $session=Cache::get('staff-session:'.$key);
        // Pre-upgrade tokens must sign in again. Missing cache state cannot reset an idle clock.
        abort_unless($session&&$session['user']===$user->id,401,'Please sign in again.');
        $minutes=Cache::remember('staff-session-timeout-minutes',60,function(){
            $settings=\Illuminate\Support\Facades\Schema::hasTable('shared_system_settings')?json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true):[];
            return max(5,min(120,(int)($settings['sessionTimeout']??30)));
        });
        abort_if(now()->timestamp-$session['last']>=$minutes*60,401,'Your session ended after inactivity. Please sign in again.');
        // Polling does not keep a session alive. Only the activity endpoint records user interaction.
        if($request->is('api/session/activity')){
            $session['last']=now()->timestamp;
            Cache::put('staff-session:'.$key,$session,max(1,$session['expires']-now()->timestamp));
        }
    }

    /** Invalidate a session for good: the token is revoked and its server-side session record removed. */
    public static function end(string $token, object $user): void
    {
        $key=hash('sha256',$token);
        Cache::put('revoked-token:'.$key,true,86400);
        Cache::forget('staff-session:'.$key);
        Cache::forget('staff-confirmed:'.$key);
        $sessions=Cache::get('staff-sessions:'.$user->id,[]);
        unset($sessions[$key]);
        Cache::put('staff-sessions:'.$user->id,array_filter($sessions,fn($s)=>$s['expires']>now()->timestamp),3700);
    }

    public static function isActive(string $key, string $userId): bool
    {
        if ($key === '' || Cache::get('revoked-token:'.$key)) return false;
        $session = Cache::get('staff-session:'.$key);
        if (!$session || ($session['user'] ?? null) !== $userId || ($session['expires'] ?? 0) <= now()->timestamp) return false;
        $settings=\Illuminate\Support\Facades\Schema::hasTable('shared_system_settings')?json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true):[];
        $minutes=max(5,min(120,(int)($settings['sessionTimeout']??30)));
        return now()->timestamp-(int)($session['last']??0) < $minutes*60;
    }

    public static function requireConfirmation(Request $request): void
    {
        abort_unless(Cache::get('staff-confirmed:'.hash('sha256',$request->bearerToken()??'')),428,'Confirm your Super Admin password before continuing.');
    }
}
