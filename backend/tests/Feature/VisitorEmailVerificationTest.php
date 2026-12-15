<?php

use App\Support\VisitorAccess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

it('requires an unexpired verified token for the submitted email', function () {
    $this->postJson('/api/history/session', ['email'=>'visitor@gmail.com'])->assertUnauthorized();
    $headers=['X-Visitor-Token'=>VisitorAccess::token('visitor@gmail.com')];
    $this->postJson('/api/history/session', ['email'=>'visitor@gmail.com'], $headers)->assertOk();
    $this->postJson('/api/history/session', ['email'=>'other@gmail.com'], $headers)->assertForbidden();
    $expired=Crypt::encryptString(json_encode(['purpose'=>'visitor','email'=>'visitor@gmail.com','expires'=>time()-1]));
    $this->postJson('/api/history/session', ['email'=>'visitor@gmail.com'], ['X-Visitor-Token'=>$expired])->assertUnauthorized();
});

it('queues Gmail codes and prevents immediate resend', function () {
    Cache::flush();
    Queue::fake();
    config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    $this->postJson('/api/history/code', ['email'=>'verify@gmail.com'])->assertOk()->assertJsonPath('expiresIn',300);
    Queue::assertPushed(\App\Jobs\SendVerificationCode::class, fn($job)=>$job->email==='verify@gmail.com' && preg_match('/^\d{6}$/',$job->code));
    $this->postJson('/api/history/code', ['email'=>'verify@gmail.com'])->assertStatus(429);
    Cache::flush();
});

it('requires a server-verified visitor Turnstile check before queuing Gmail codes',function(){
    Cache::flush(); Queue::fake();
    config(['services.turnstile.enabled'=>true,'services.turnstile.site_key'=>'public','services.turnstile.secret_key'=>'private','services.turnstile.hostnames'=>['campus.example'],'mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    \Illuminate\Support\Facades\Http::fake(['challenges.cloudflare.com/*'=>\Illuminate\Support\Facades\Http::response(['success'=>true,'action'=>'visitor-code','hostname'=>'campus.example'])]);
    $this->postJson('/api/history/code',['email'=>'secure@gmail.com'])->assertUnprocessable()->assertJsonValidationErrors('turnstileToken');
    Queue::assertNothingPushed();
    \Illuminate\Support\Facades\Http::assertNothingSent();
    $this->postJson('/api/history/code',['email'=>'secure@gmail.com','turnstileToken'=>'visitor-token'])->assertOk();
    Queue::assertPushed(\App\Jobs\SendVerificationCode::class);
    \Illuminate\Support\Facades\Http::assertSent(fn($request)=>$request['secret']==='private'&&$request['response']==='visitor-token');
    Cache::flush();
});

it('rejects failed expired reused or mismatched visitor security checks',function($check){
    Cache::flush(); Queue::fake();
    config(['services.turnstile.enabled'=>true,'services.turnstile.site_key'=>'public','services.turnstile.secret_key'=>'private','services.turnstile.hostnames'=>['campus.example'],'mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    \Illuminate\Support\Facades\Http::fake(['challenges.cloudflare.com/*'=>\Illuminate\Support\Facades\Http::response($check)]);
    $this->postJson('/api/history/code',['email'=>'secure@gmail.com','turnstileToken'=>'bad-token'])->assertUnprocessable();
    Queue::assertNothingPushed();
    // A failed check must not start the resend cooldown.
    expect(Cache::has('history-cooldown:'.hash('sha256','secure@gmail.com')))->toBeFalse();
})->with([
    [['success'=>false,'error-codes'=>['timeout-or-duplicate']]],
    [['success'=>true,'action'=>'staff-login','hostname'=>'campus.example']],
    [['success'=>true,'action'=>'visitor-code','hostname'=>'wrong.example']],
]);

it('does not send codes when visitor verification is unavailable',function(){
    Cache::flush(); Queue::fake();
    config(['services.turnstile.enabled'=>true,'services.turnstile.site_key'=>'public','services.turnstile.secret_key'=>null,'mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    $this->postJson('/api/history/code',['email'=>'secure@gmail.com','turnstileToken'=>'token'])->assertStatus(503);
    Queue::assertNothingPushed();
});

it('rejects malformed Gmail addresses before any code is sent',function($email){
    Cache::flush(); Queue::fake();
    config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    $this->postJson('/api/history/code',['email'=>$email])->assertUnprocessable()->assertJsonValidationErrors('email');
    Queue::assertNothingPushed();
})->with(['.visitor@gmail.com','visitor.@gmail.com','visi..tor@gmail.com','visi_tor@gmail.com','visitor@yahoo.com','thisusernameiswaytoolongforgmail1@gmail.com']);

it('accepts valid Gmail formats including dots and plus tags',function($email){
    expect(\App\Support\VisitorEmailPolicy::validGmail($email))->toBeTrue();
})->with(['juan.dela.cruz@gmail.com','juan@gmail.com','Juan123+oss@GMAIL.com']);

it('invalidates an earlier code once a newer one is issued and never accepts a code twice',function(){
    Cache::flush(); Queue::fake();
    config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    $codes=[];Queue::assertNothingPushed();
    $first=$this->postJson('/api/history/code',['email'=>'reuse@gmail.com'])->assertOk()->json('challengeId');
    Queue::assertPushed(\App\Jobs\SendVerificationCode::class,function($job)use(&$codes){$codes[$job->challengeId??'first']=$job->code;return true;});
    $firstCode=array_values($codes)[0];
    Cache::forget('history-cooldown:'.hash('sha256','reuse@gmail.com'));
    $this->postJson('/api/history/code',['email'=>'reuse@gmail.com'])->assertOk();
    $this->postJson('/api/history/verify',['challengeId'=>$first,'code'=>$firstCode])->assertUnprocessable();
    Cache::flush();
});

it('caps repeated code requests for one mailbox per hour',function(){
    Cache::flush(); Queue::fake();
    config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    // Space requests past the one-minute cooldown and route throttle; the hourly ceiling still applies.
    for($i=0;$i<6;$i++){$this->postJson('/api/history/code',['email'=>'often@gmail.com'])->assertOk();$this->travel(2)->minutes();}
    $this->postJson('/api/history/code',['email'=>'often@gmail.com'])->assertStatus(429)->assertJsonPath('message','Too many verification codes were requested. Please try again in an hour.');
    $this->travelBack();
    Cache::flush();
});

it('ends idle visitor sessions and cannot revive them',function(){
    Cache::flush();
    $headers=['X-Visitor-Token'=>VisitorAccess::token('idle@gmail.com')];
    $this->postJson('/api/history/session',['email'=>'idle@gmail.com'],$headers)->assertOk();
    $this->travel(VisitorAccess::IDLE_SECONDS+5)->seconds();
    $this->postJson('/api/history/session',['email'=>'idle@gmail.com'],$headers)->assertUnauthorized();
    $this->travelBack();
    $this->postJson('/api/history/session',['email'=>'idle@gmail.com'],$headers)->assertUnauthorized();
    Cache::flush();
});

it('signs a visitor out so the token cannot be reused',function(){
    Cache::flush();
    $headers=['X-Visitor-Token'=>VisitorAccess::token('leave@gmail.com')];
    $this->postJson('/api/visitor/logout',[],$headers)->assertOk();
    $this->postJson('/api/history/session',['email'=>'leave@gmail.com'],$headers)->assertUnauthorized();
    Cache::flush();
});

it('accepts Cloudflare dummy test keys for visitor codes only in local or testing',function(){
    Cache::flush(); Queue::fake();
    // Cloudflare's always-pass test secret replies without an action and with hostname example.com.
    config(['services.turnstile.enabled'=>true,'services.turnstile.site_key'=>'1x00000000000000000000AA','services.turnstile.secret_key'=>'1x0000000000000000000000000000000AA','services.turnstile.hostnames'=>['localhost'],'mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
    \Illuminate\Support\Facades\Http::fake(['challenges.cloudflare.com/*'=>\Illuminate\Support\Facades\Http::response(['success'=>true,'hostname'=>'example.com','error-codes'=>[]])]);
    $this->postJson('/api/history/code',['email'=>'dummy.keys@gmail.com','turnstileToken'=>'XXXX.DUMMY.TOKEN.XXXX'])->assertOk();
    Cache::flush();
    // In production the same test-key reply is rejected (checked directly, outside unrelated release middleware).
    $environment=app()['env'];app()['env']='production';
    try { \App\Support\VisitorChallenge::validate(\Illuminate\Http\Request::create('/api/history/code','POST',['turnstileToken'=>'XXXX.DUMMY.TOKEN.XXXX'])); $passed=true; }
    catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $passed=false; expect($e->getStatusCode())->toBe(422); }
    finally { app()['env']=$environment; }
    expect($passed)->toBeFalse();
    // Real keys still require the visitor-code action and a configured hostname.
    config(['services.turnstile.site_key'=>'public','services.turnstile.secret_key'=>'private']);
    $this->postJson('/api/history/code',['email'=>'real.keys@gmail.com','turnstileToken'=>'XXXX.DUMMY.TOKEN.XXXX'])->assertUnprocessable();
    Cache::flush();
});
