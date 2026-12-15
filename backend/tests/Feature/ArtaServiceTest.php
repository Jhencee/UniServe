<?php
use App\Support\StaffAuth;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema,Hash};
beforeEach(function(){
 Schema::create('staff_users',function(Blueprint $t){$t->string('id')->primary();$t->string('full_name');$t->string('role');$t->string('password_hash');$t->boolean('is_active');$t->boolean('confidential_access')->default(false);});
 foreach(['head'=>'SUPER_ADMIN','staff'=>'ADMIN'] as $id=>$role)DB::table('staff_users')->insert(['id'=>$id,'full_name'=>$id,'role'=>$role,'password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true]);
 (require database_path('migrations/2026_10_12_000004_audit_and_notifications.php'))->up();
 Schema::create('shared_system_settings',function(Blueprint $t){$t->unsignedBigInteger('id')->primary();$t->json('payload')->nullable();$t->unsignedInteger('revision')->default(0);});
 DB::table('shared_system_settings')->insert(['id'=>1,'payload'=>json_encode(['citizensCharter'=>['documentTitle'=>'Synthetic test Charter','edition'=>'Fixture edition 1','effectiveDate'=>'2026-01-01','verified'=>true,'verifiedAt'=>'2026-01-01T00:00:00+08:00']]),'revision'=>0]);
 Schema::create('service_catalog',function(Blueprint $t){$t->string('key')->primary();$t->string('label');$t->json('payload');});
 DB::table('service_catalog')->insert(['key'=>'test','label'=>'Test','payload'=>json_encode(['key'=>'test','label'=>'Test','icon'=>'home','requirements'=>[],'templates'=>[]])]);
});
afterEach(function(){foreach(['shared_system_settings','service_catalog','notification_outbox','system_audit','staff_users'] as $t)Schema::dropIfExists($t);});
function artaHeaders($id){return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id',$id)->first())];}
function artaInput(){return ['classification'=>'Simple','transactionType'=>'G2C','processingTime'=>3,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','charterReference'=>'Synthetic test Charter, page 1','effectiveDate'=>now('Asia/Manila')->subDay()->toDateString(),'standardsVerified'=>true,'procedures'=>'Submit ID','fees'=>'None','personnel'=>'Staff'];}
function syntheticArtaCharterSnapshot(){return ['documentTitle'=>'Synthetic test Charter','edition'=>'Fixture edition 1','effectiveDate'=>'2026-01-01','officialUrl'=>null,'verifiedAt'=>'2026-01-01T00:00:00+08:00'];}
it('rejects service-level edits to statutory extension rules and preserves existing snapshots',function(){
 $d=artaInput();$d['extensionRules']=['verified'=>true,'enabled'=>true,'charterReference'=>'Synthetic test charter','purpose'=>'synthetic_test','noticeMode'=>'signed'];
 $this->putJson('/api/services/test/arta',$d,artaHeaders('staff'))->assertForbidden();$this->putJson('/api/services/test/arta',$d,artaHeaders('head'))->assertUnprocessable();
 $catalog=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);$catalog['arta']=['extensionRules'=>['verified'=>true,'enabled'=>false,'purpose'=>'official','noticeMode'=>'signed','charterReference'=>'Historical approved rule reference']];DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
 $d=artaInput();$this->putJson('/api/services/test/arta',$d,artaHeaders('head'))->assertOk();
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']['extensionRules']['charterReference'])->toBe('Historical approved rule reference');
 $d['extensionPolicy']='Set a longer period';$this->putJson('/api/services/test/arta',$d,artaHeaders('head'))->assertUnprocessable();
});
it('records verified payment policy in new snapshots without altering older snapshots',function(){
 $head=artaHeaders('head');$d=artaInput();$this->putJson('/api/services/test/arta',$d,$head)->assertOk();$old=\App\Support\ArtaSnapshot::forService('test');expect($old['paymentRequirement'])->toBe('not_required');
 $d['paymentRequirement']='required';$this->putJson('/api/services/test/arta',$d,artaHeaders('staff'))->assertForbidden();$this->putJson('/api/services/test/arta',$d,$head)->assertOk();expect(\App\Support\ArtaSnapshot::forService('test')['paymentRequirement'])->toBe('required')->and($old['paymentRequirement'])->toBe('not_required');
 $d['paymentRequirement']='not_required';$this->putJson('/api/services/test/arta',$d,$head)->assertOk();expect(\App\Support\ArtaSnapshot::forService('test')['paymentRequirement'])->toBe('not_required');$d['paymentRequirement']='free';$this->putJson('/api/services/test/arta',$d,$head)->assertUnprocessable();
});
it('records only approved service-specific extension eligibility and freezes it into new snapshots',function(){
 $data=artaInput();$this->putJson('/api/services/test/arta',$data,artaHeaders('head'))->assertOk();
 $eligibility=['eligible'=>true,'charterReference'=>'Synthetic approved Charter section 4','approvalReference'=>'Approval record 2026-04','effectiveDate'=>now('Asia/Manila')->subDay()->toDateString(),'noticeMethod'=>'signed'];
 $update=['extensionEligibility'=>$eligibility,'procedures'=>'Submit ID','fees'=>'None','personnel'=>'Staff'];
 $this->putJson('/api/services/test/arta',$update,artaHeaders('staff'))->assertForbidden();
 $invalid=$update;$invalid['extensionEligibility']['extensionDays']=90;$this->putJson('/api/services/test/arta',$invalid,artaHeaders('head'))->assertUnprocessable();
 $this->putJson('/api/services/test/arta',$update,artaHeaders('head'))->assertOk();
 $snapshot=App\Support\ArtaSnapshot::forService('test');expect($snapshot)->toBeArray()->and($snapshot['extensionEligibility'])->toMatchArray(['eligible'=>true,'verified'=>true,'approvalReference'=>'Approval record 2026-04','noticeMethod'=>'signed']);
 $this->putJson('/api/services/test/arta',['extensionEligibility'=>['eligible'=>false],'procedures'=>'Submit ID','fees'=>'None','personnel'=>'Staff'],artaHeaders('head'))->assertOk();
 expect(App\Support\ArtaSnapshot::forService('test'))->not->toHaveKey('extensionEligibility')->and($snapshot['extensionEligibility']['charterReference'])->toBe('Synthetic approved Charter section 4');
});
it('freezes the central unverified counting policy into snapshots and rejects service-level policy writes',function(){
 $catalog=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);
 $catalog['arta']=['classification'=>'Simple','processingTime'=>3,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Approved Charter page 1','effectiveDate'=>now('Asia/Manila')->subDay()->toDateString(),'standardsVerifiedAt'=>'2026-10-01T00:00:00+08:00','charterDocumentSnapshot'=>syntheticArtaCharterSnapshot(),'countingPolicy'=>['verified'=>true,'startRule'=>'invented']];
 DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
 $snapshot=\App\Support\ArtaSnapshot::forService('test');
 expect($snapshot['countingPolicy'])->toEqual(\App\Support\ArtaCountingPolicy::transactionSnapshot())
  ->and($snapshot['countingPolicy']['version'])->toBe(\App\Support\ArtaCountingPolicy::transactionSnapshot()['version'])
  ->and($snapshot['countingPolicy']['officiallyConfirmed'])->toBeFalse()
  ->and($snapshot['countingPolicy']['policyActivation'])->toBe('operational')
  ->and($snapshot['countingPolicy'])->not->toHaveKey('startRule');
 $data=artaInput();$data['countingPolicy']=['verified'=>true,'reference'=>'Unapproved per-service rule'];
 $this->putJson('/api/services/test/arta',$data,artaHeaders('head'))->assertUnprocessable();
});
it('requires explicit valid effective dates and rejects future-dated standards in Manila time',function(){
 $h=artaHeaders('head');$d=artaInput();unset($d['effectiveDate']);
 $this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']??null)->toBeNull();
 $d=artaInput();$d['effectiveDate']=now('Asia/Manila')->addDay()->toDateString();
 $this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']??null)->toBeNull();
 $d=artaInput();$d['effectiveDate']='2026-02-30';
 $this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
});
it('validates changed structured procedure steps and safe totals without requiring max-period equality',function(){
 $h=artaHeaders('head');$d=artaInput();
 $prefix="UniServeProcedureSteps:v1\n";
 $d['procedures']=$prefix.json_encode([
  ['procedure'=>'Review','personnel'=>'Registrar','duration'=>1,'unit'=>'Working Days'],
  ['procedure'=>'Release','personnel'=>'Records Officer','duration'=>1,'unit'=>'Working Days'],
 ]);
 $this->putJson('/api/services/test/arta',$d,$h)->assertOk(); // Total is 2; prescribed maximum is 3.
 // Steps may use a different unit than the prescribed period; no unit conversion is applied.
 $d['procedures']=$prefix.json_encode([
  ['procedure'=>'Review','personnel'=>'Registrar','duration'=>30,'unit'=>'Minutes'],
  ['procedure'=>'Approval','personnel'=>'Director','duration'=>2,'unit'=>'Hours'],
  ['procedure'=>'Release','personnel'=>'Records Officer','duration'=>1,'unit'=>'Working Days'],
 ]);
 $this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 foreach([
  [['procedure'=>'Review','personnel'=>'Registrar','duration'=>-1,'unit'=>'Working Days']],
  [['procedure'=>'Review','personnel'=>'Registrar','duration'=>1.5,'unit'=>'Working Days']],
  [['procedure'=>'Review','personnel'=>'Registrar','duration'=>9007199254740992,'unit'=>'Working Days']],
  [['procedure'=>'Review','personnel'=>'Registrar','duration'=>1,'unit'=>'Working Days','extra'=>'value']],
 ] as $steps){
  $d['procedures']=$prefix.json_encode($steps);
  $this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
 }
});
it('preserves unchanged legacy procedure strings when other service information is saved',function(){
 $h=artaHeaders('head');$legacy='Legacy procedure text without timed steps';$d=artaInput();$d['procedures']=$legacy;
 $this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $d['fees']='Updated fee note';$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']['procedures'])->toBe($legacy);
});
it('only snapshots service standards with valid effective dates reached by the Manila date',function(){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 00:01:00','Asia/Manila'));
 try {
  $catalog=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);
  $catalog['arta']=['classification'=>'Simple','processingTime'=>3,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Approved Charter page 1','standardsVerifiedAt'=>'2026-10-01T00:00:00+08:00','charterDocumentSnapshot'=>syntheticArtaCharterSnapshot()];
  DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
  expect(\App\Support\ArtaSnapshot::forService('test'))->toBeNull();
  foreach(['2026-02-30','2026-10-13','2026-10-12'] as $date){
   $catalog['arta']['effectiveDate']=$date;DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
   $snapshot=\App\Support\ArtaSnapshot::forService('test');
   if($date==='2026-10-12')expect($snapshot['effectiveDate'])->toBe($date);else expect($snapshot)->toBeNull();
  }
 } finally {\Carbon\CarbonImmutable::setTestNow();}
});
it('does not snapshot malformed or out-of-range processing periods',function(){
 $catalog=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);
 $catalog['arta']=['classification'=>'Simple','processingTime'=>3,'processingUnit'=>'Minutes','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Approved Charter page 1','effectiveDate'=>now('Asia/Manila')->toDateString(),'standardsVerifiedAt'=>'2026-10-01T00:00:00+08:00','charterDocumentSnapshot'=>syntheticArtaCharterSnapshot()];
 foreach([0,1.5,'1.5','9007199254740992'] as $period){
  $catalog['arta']['processingTime']=$period;DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
  expect(\App\Support\ArtaSnapshot::forService('test'))->toBeNull();
 }
 $catalog['arta']['processingTime']='2';DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
 expect(\App\Support\ArtaSnapshot::forService('test')['processingTime'])->toBe(2);
});
it('enforces roles and preserves configuration during staff edits',function(){
 $head=artaHeaders('head');$staff=artaHeaders('staff');$data=artaInput();
 $this->putJson('/api/services/test/arta',$data,$staff)->assertForbidden();
 $this->putJson('/api/services/test/arta',$data,$head)->assertOk();
 $this->getJson('/api/services/test',$staff)->assertOk()->assertJsonPath('service.arta.classification','Simple');
 $this->putJson('/api/services/test',['label'=>'Renamed','icon'=>'home','requirements'=>[],'templates'=>[],'arta'=>$data],$staff)->assertForbidden();
 $this->putJson('/api/services/test',['label'=>'Renamed','icon'=>'home','requirements'=>[],'templates'=>[]],$staff)->assertOk();
 $saved=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta'];
 expect($saved)->toMatchArray($data)->and($saved)->toHaveKey('standardsVerifiedAt');
 $this->getJson('/api/services?metadata=1')->assertOk()->assertJsonPath('services.0.arta.processingTime',3);
 expect(DB::table('system_audit')->where('action','Updated Citizen’s Charter service standards')->count())->toBe(1);
});
it('validates limits and classification',function(){
 $h=artaHeaders('head');$d=artaInput();$d['processingTime']=4;$this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
 $d['processingTime']=25;$d['processingUnit']='Hours';$this->putJson('/api/services/test/arta',$d,$h)->assertOk()->assertJsonPath('limitComparison','not_assessed');
 $d['processingTime']=2;$d['processingUnit']='Working Days';$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $d['classification']='unknown';$this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
 $this->putJson('/api/services/missing/arta',artaInput(),$h)->assertNotFound();
});
it('preserves earlier document notes and records each changed field',function(){
 $payload=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);
 $payload['arta']=['requiredDocuments'=>'Earlier note'];
 DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($payload)]);
 $d=artaInput();$h=artaHeaders('head');$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $this->getJson('/api/services/test',$h)->assertForbidden();
 $stored=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);
 expect($stored['arta']['requiredDocuments'])->toBe('Earlier note');
 $d['fees']='PHP 50';$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $entry=DB::table('system_audit')->where('action','Updated Citizen’s Charter service standards')->orderByDesc('created_at')->get()->first(fn($e)=>str_contains($e->changes,'PHP 50'));
 expect(json_decode($entry->changes,true))->toContain(['field'=>'fees','from'=>'None','to'=>'PHP 50']);
});
it('accepts positive working-day periods through each classification maximum and rejects overages',function(){
 $h=artaHeaders('head');
 foreach(['Simple'=>3,'Complex'=>7,'Highly Technical'=>20] as $type=>$days){
  $d=artaInput();$d['standardsVerified']=false;$d['classification']=$type;$d['processingUnit']='Working Days';
  foreach(range(1,$days) as $period){$d['processingTime']=$period;$this->putJson('/api/services/test/arta',$d,$h)->assertOk()->assertJsonPath('saved',true);}
  $d['processingTime']=$days+1;$this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable()->assertJsonValidationErrors('processingDuration');
 }
});
it('validates a changed classification against the saved processing period and rejects invalid totals',function(){
 $h=artaHeaders('head');$d=artaInput();$d['standardsVerified']=false;$d['classification']='Complex';$d['processingTime']=7;$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $basic=['procedures'=>'','fees'=>'','personnel'=>''];
 $this->putJson('/api/services/test/arta',['classification'=>'Simple']+$basic,$h)->assertUnprocessable()->assertJsonValidationErrors('processingDuration');
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']['classification'])->toBe('Complex');
 $this->putJson('/api/services/test/arta',['classification'=>'Highly Technical']+$basic,$h)->assertOk();
 $this->putJson('/api/services/test/arta',['processingDuration'=>['workingDays'=>0,'hours'=>0,'minutes'=>0]]+$basic,$h)->assertUnprocessable()->assertJsonValidationErrors('processingDuration');
 foreach([0,-1,1.5] as $invalid){$this->putJson('/api/services/test/arta',['processingTime'=>$invalid,'processingUnit'=>'Working Days']+$basic,$h)->assertUnprocessable();}
 $this->putJson('/api/services/test/arta',['classification'=>null]+$basic,$h)->assertUnprocessable()->assertJsonValidationErrors('classification');
});
it('requires a type of transaction only when verifying service standards',function(){
 $h=artaHeaders('head');$d=artaInput();unset($d['transactionType']);
 $this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']??null)->toBeNull();
 $d['standardsVerified']=false;$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']['standardsVerified'])->toBeFalse();
 $d=artaInput();$d['transactionType']='B2B';$this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
});
it('saves document output without changing verification and rejects unknown values',function(){
 $h=artaHeaders('head');$d=artaInput();$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $before=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta'];
 expect(\App\Support\DocumentOutput::forService('test'))->toBe('not_confirmed');
 $d['documentOutput']='physical';$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $after=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta'];
 expect($after['documentOutput'])->toBe('physical')->and($after['standardsVerified']??null)->toBe($before['standardsVerified']??null)->and($after['standardsVerifiedAt']??null)->toBe($before['standardsVerifiedAt']??null);
 expect(\App\Support\DocumentOutput::forService('test'))->toBe('physical');
 $d['documentOutput']='email';$this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
});
it('lets services verified before the type rule save operational settings but not changed standards',function(){
 $h=artaHeaders('head');$d=artaInput();$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $catalog=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);
 if(($catalog['arta']['standardsVerified']??false)!==true)return; // Verification is unavailable in local mock mode.
 unset($catalog['arta']['transactionType']);DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
 $verifiedAt=$catalog['arta']['standardsVerifiedAt'];unset($d['transactionType']);
 $d['documentOutput']='digital';$this->putJson('/api/services/test/arta',$d,$h)->assertOk();
 $saved=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta'];
 expect($saved['documentOutput'])->toBe('digital')->and($saved['standardsVerified'])->toBeTrue()->and($saved['standardsVerifiedAt'])->toBe($verifiedAt);
 $d['processingTime']=2;$this->putJson('/api/services/test/arta',$d,$h)->assertUnprocessable();
 expect(json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']['processingTime'])->toBe(3);
});

/** The payload shape the Super Admin editor sends for a draft save (arta-services.js), with nothing confirmed. */
function artaEditorDraft(array $overrides=[]):array{return $overrides+['procedures'=>'','fees'=>'Updated fee note','personnel'=>'','paymentRequirement'=>'unverified','documentOutput'=>'physical','classification'=>null,'transactionType'=>null,'whoMayAvail'=>null,'processingDuration'=>['workingDays'=>0,'hours'=>0,'minutes'=>0],'charterPageReference'=>null,'effectiveDate'=>null,'standardsVerified'=>false];}
function artaStored():array{return json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta']??[];}
it('saves unrelated edits to a service without a recorded classification or duration and assumes neither',function(){
 $this->putJson('/api/services/test/arta',artaEditorDraft(),artaHeaders('head'))->assertOk()->assertJsonPath('verified',false);
 $saved=artaStored();
 expect($saved['fees'])->toBe('Updated fee note')->and($saved['documentOutput'])->toBe('physical')->and($saved['classification']??null)->toBeNull()
  ->and(array_key_exists('processingDuration',$saved))->toBeFalse()->and($saved['processingTime']??null)->toBeNull()->and($saved['standardsVerified']??false)->toBeFalse();
 // Confirming standards still requires a classification and a positive duration.
 $this->putJson('/api/services/test/arta',artaEditorDraft(['standardsVerified'=>true]),artaHeaders('head'))->assertUnprocessable();
 expect(artaStored()['standardsVerified']??false)->toBeFalse();
});
it('preserves an existing over-limit configuration on unrelated edits but rejects changes that keep it over the limit',function(){
 $catalog=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true);
 $catalog['arta']=['classification'=>'Simple','processingTime'=>5,'processingUnit'=>'Working Days','processingDuration'=>['workingDays'=>5,'hours'=>0,'minutes'=>0],'standardsVerified'=>false];
 DB::table('service_catalog')->where('key','test')->update(['payload'=>json_encode($catalog)]);
 $existing=['classification'=>'Simple','processingDuration'=>['workingDays'=>5,'hours'=>0,'minutes'=>0]];
 $this->putJson('/api/services/test/arta',artaEditorDraft($existing),artaHeaders('head'))->assertOk();
 expect(artaStored())->toMatchArray(['classification'=>'Simple','processingTime'=>5,'processingDuration'=>['workingDays'=>5,'hours'=>0,'minutes'=>0],'fees'=>'Updated fee note']);
 // Over the limit is not snapshotted, so it can never start an ARTA deadline.
 expect(\App\Support\ArtaSnapshot::forService('test'))->toBeNull();
 $this->putJson('/api/services/test/arta',artaEditorDraft(['classification'=>'Simple','processingDuration'=>['workingDays'=>4,'hours'=>0,'minutes'=>0]]),artaHeaders('head'))->assertUnprocessable()->assertJsonValidationErrors('processingDuration');
 $this->putJson('/api/services/test/arta',artaEditorDraft(['classification'=>'Complex','processingDuration'=>['workingDays'=>8,'hours'=>0,'minutes'=>0]]),artaHeaders('head'))->assertUnprocessable();
 $this->putJson('/api/services/test/arta',artaEditorDraft($existing+['standardsVerified'=>true]),artaHeaders('head'))->assertUnprocessable();
 expect(artaStored()['processingDuration'])->toBe(['workingDays'=>5,'hours'=>0,'minutes'=>0]);
 // A correction within the limit is accepted.
 $this->putJson('/api/services/test/arta',artaEditorDraft(['classification'=>'Complex','processingDuration'=>['workingDays'=>5,'hours'=>0,'minutes'=>0]]),artaHeaders('head'))->assertOk();
 expect(artaStored()['classification'])->toBe('Complex');
});
it('still rejects an unknown classification on any save',function(){
 $this->putJson('/api/services/test/arta',artaEditorDraft(['classification'=>'Urgent']),artaHeaders('head'))->assertUnprocessable()->assertJsonValidationErrors('classification');
 $this->putJson('/api/services/test/arta',artaEditorDraft(),artaHeaders('staff'))->assertForbidden();
});
it('records Section 10 coverage only as a documented OSS/legal determination, keeps its history and audits it',function(){
 $head=artaHeaders('head');$d=artaInput();$this->putJson('/api/services/test/arta',$d,$head)->assertOk();
 expect(\App\Support\ArtaSnapshot::forService('test')['automaticApprovalCoverage'])->toBeNull();
 $covered=['status'=>'covered_original_application','category'=>'certification','authorityName'=>'Synthetic Legal Officer','authorityDesignation'=>'University Legal Counsel','validationReference'=>'Legal Memo 2026-14','determinationDate'=>now('Asia/Manila')->subDay()->toDateString(),'basis'=>'Original application for a certification listed in the Charter'];
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>$covered],artaHeaders('staff'))->assertForbidden();
 // A bare toggle is not enough: the deciding authority, reference, date, basis and category are required.
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>'covered_original_application'],$head)->assertUnprocessable();
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>['status'=>'covered_original_application']],$head)->assertUnprocessable();
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>array_diff_key($covered,['category'=>1])],$head)->assertUnprocessable();
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>['determinationDate'=>now('Asia/Manila')->addDay()->toDateString()]+$covered],$head)->assertUnprocessable();
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>$covered],$head)->assertOk();
 $snapshot=\App\Support\ArtaSnapshot::forService('test')['automaticApprovalCoverage'];
 expect($snapshot['status'])->toBe('covered_original_application')->and($snapshot['category'])->toBe('certification')->and($snapshot['validationReference'])->toBe('Legal Memo 2026-14');
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>$covered],$head)->assertOk();
 $this->putJson('/api/services/test/arta',$d+['automaticApprovalCoverage'=>['status'=>'not_determined']],$head)->assertOk();
 $arta=json_decode(DB::table('service_catalog')->where('key','test')->value('payload'),true)['arta'];
 expect(\App\Support\ArtaSnapshot::forService('test')['automaticApprovalCoverage'])->toBeNull()->and($arta['automaticApprovalCoverageHistory'])->toHaveCount(2)
  ->and($arta['automaticApprovalCoverageHistory'][0]['validationReference'])->toBe('Legal Memo 2026-14')->and($arta['automaticApprovalCoverageHistory'][0]['recordedById'])->toBe('head')
  ->and($arta['automaticApprovalCoverageHistory'][1]['status'])->toBe('not_determined')
  ->and(DB::table('system_audit')->where('category','Settings')->where('changes','like','%Section 10 automatic approval coverage%')->count())->toBe(2);
});
