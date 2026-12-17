<?php

use App\Support\StaffAuth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

/*
 * Processing timing starts from the counter checklist for every visit type: the requirement ticks give the
 * requirements receipt time and, when a fee applies, the "Payment received" tick gives the payment receipt time.
 */
beforeEach(function(){
 \Tests\Support\LegacySchema::create();
 DB::table('staff_users')->insert(['id'=>'pay-fixture-admin','username'=>'pay.fixture','full_name'=>'Payment Fixture','role'=>'ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true,'confidential_access'=>true]);
 config(['services.appointment_lifecycle_integration'=>true,'services.arta_counting_policy_version'=>'office-calendar-operational-v1','services.arta_local_mock_data'=>false,'services.arta_counting_policy_test_fixture'=>null]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 configureIntakeCapacity();
});
afterEach(function(){\Carbon\CarbonImmutable::setTestNow();});

function paymentTimingHeaders(): array {return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','pay-fixture-admin')->first())];}

/** A verified one-working-day service on a verified Monday–Friday 09:00–17:00 calendar. */
function paymentTimingService(array $walkin, array $appointment, string $payment): void {
 $document=['documentTitle'=>'Synthetic test Charter','edition'=>'Test edition','effectiveDate'=>'2026-01-01','officialUrl'=>'https://example.test/charter.pdf','verifiedAt'=>'2026-01-02T08:00:00+08:00'];
 $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true)?:[];$settings['citizensCharter']=$document+['verified'=>true];
 if(DB::table('shared_system_settings')->where('id',1)->exists())DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings)]);else DB::table('shared_system_settings')->insert(['id'=>1,'payload'=>json_encode($settings)]);
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);
 $catalog['walkinRequirements']=$walkin;$catalog['appointmentRequirements']=$appointment;
 $catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','processingDuration'=>['workingDays'=>1,'hours'=>0,'minutes'=>0],'paymentRequirement'=>$payment,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','charterDocumentSnapshot'=>$document];
 DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true)?:\App\Support\OfficeCalendar::defaults();$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];
 $calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'verificationSource'=>'official','timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];
 DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
}
function paymentTimingWalkIn(string $email='pay.walkin@iskolarngbayan.pup.edu.ph'): array {
 return ['visitorType'=>'Student','serviceKey'=>'good_moral','serviceLabel'=>'Good Moral','name'=>'Pay Walkin','idNumber'=>'PAY-123','contact'=>'09123456789','email'=>$email];
}
function paymentTimingTick($test,string $queueId,string $requirement,array $h,bool $checked=true): array {
 return $test->patchJson('/api/queue/'.$queueId.'/requirements',['serviceKey'=>'good_moral','requirement'=>$requirement,'checked'=>$checked,'physicalReceipt'=>$requirement!=='Payment received'],$h)->assertOk()->json('queue');
}
function manilaTime(?string $value): ?string {return $value?\Carbon\CarbonImmutable::parse($value)->setTimezone('Asia/Manila')->toIso8601String():null;}
function paymentTimingEvidence(string $key): array {
 $stored=DB::table('personnel_assignments')->where('id',$key)->value('receipt_evidence_payload');
 return $stored?json_decode(\Illuminate\Support\Facades\Crypt::decryptString($stored),true):[];
}

it('starts walk-in processing timing from the counter payment check when a fee applies',function(bool $listsPaymentProof){
 paymentTimingService($listsPaymentProof?['Identity document','Official receipt']:['Identity document'],['Identity document'],'required');
 $h=paymentTimingHeaders();$q=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');$path='/api/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $queue=paymentTimingTick($this,$q['id'],'Identity document',$h);
 expect(array_column($queue['requirementReadiness']['items'],'label'))->toBe(['Identity document','Payment received']);
 // Documents alone do not start timing while the fee is unpaid; the visitor sees "waiting for document checking".
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 expect(paymentTimingEvidence($q['assignmentKey']))->not->toHaveKey('originalDeadline');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:30','Asia/Manila'));$h=paymentTimingHeaders();
 $queue=paymentTimingTick($this,$q['id'],'Payment received',$h);
 $check=collect($queue['requirementChecks'])->firstWhere('requirement','Payment received');
 expect(manilaTime($check['paymentReceivedAt']))->toBe('2026-10-12T10:30:00+08:00')->and($check)->not->toHaveKey('physicalReceivedAt');
 $evidence=paymentTimingEvidence($q['assignmentKey']);
 expect($evidence['originalDeadline']['evidence']['payment'])->toMatchArray(['kind'=>'payment','source'=>'derived'])->and(manilaTime($evidence['originalDeadline']['evidence']['payment']['eventAt']))->toBe('2026-10-12T10:30:00+08:00')
  ->and(manilaTime($evidence['originalDeadline']['evidence']['requirements']['eventAt']))->toBe('2026-10-12T10:00:00+08:00')
  ->and($evidence['originalDeadline']['result']['deadline'])->toBe('2026-10-13T17:00:00+08:00');
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','calculated')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$h)->assertOk();
 $visit=$this->getJson('/api/visits/'.$q['visitId'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token('pay.walkin@iskolarngbayan.pup.edu.ph')])->assertOk()->json();
 expect(data_get($visit,'queue.processingDeadline.status')??data_get($visit,'transaction.processingDeadline.status')??data_get($visit,'processingDeadline.status'))->toBe('calculated');
})->with(['payment proof listed as a walk-in requirement'=>[true],'no payment proof listed'=>[false]]);

it('flags derived payment timing for review when the payment check is removed',function(){
 paymentTimingService(['Identity document'],['Identity document'],'required');
 $h=paymentTimingHeaders();$q=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');$path='/api/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 paymentTimingTick($this,$q['id'],'Identity document',$h);paymentTimingTick($this,$q['id'],'Payment received',$h);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','calculated');
 paymentTimingTick($this,$q['id'],'Payment received',$h,false);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','review_required')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
});

it('keeps fee-free walk-in timing on the requirement ticks alone',function(){
 paymentTimingService(['Identity document','Official receipt'],['Identity document'],'not_required');
 $h=paymentTimingHeaders();$q=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $queue=paymentTimingTick($this,$q['id'],'Identity document',$h);
 expect(array_column($queue['requirementReadiness']['items'],'label'))->toBe(['Identity document','Official receipt']);
 expect(paymentTimingEvidence($q['assignmentKey']))->not->toHaveKey('originalDeadline');
 paymentTimingTick($this,$q['id'],'Official receipt',$h);
 $evidence=paymentTimingEvidence($q['assignmentKey']);
 expect($evidence['originalDeadline']['evidence'])->not->toHaveKey('payment')->and($evidence['originalDeadline']['result']['deadline'])->toBe('2026-10-13T17:00:00+08:00');
});

it('starts processing timing for a returning walk-in visitor the same way',function(){
 paymentTimingService(['Identity document'],['Identity document'],'required');$h=paymentTimingHeaders();
 $first=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');$path='/api/queue/'.$first['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 paymentTimingTick($this,$first['id'],'Identity document',$h);paymentTimingTick($this,$first['id'],'Payment received',$h);
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$h)->assertOk();
 $q=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');expect($q['id'])->not->toBe($first['id']);$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 paymentTimingTick($this,$q['id'],'Identity document',$h);
 expect(paymentTimingEvidence($q['assignmentKey']))->not->toHaveKey('originalDeadline');
 paymentTimingTick($this,$q['id'],'Payment received',$h);
 expect(paymentTimingEvidence($q['assignmentKey'])['originalDeadline']['evidence']['payment']['source'])->toBe('derived');
});

it('uses the payment recorded before appointment check-in and marks the counter payment check as done',function(){
 paymentTimingService(['Identity document'],['Identity document'],'required');$h=paymentTimingHeaders();
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $day=\Carbon\CarbonImmutable::now('Asia/Manila')->startOfDay();$slots=[];while(!$slots){$slots=\App\Support\AppointmentSlots::slots($day->toDateString(),'Office of Student Services');if(!$slots)$day=$day->addDay();}
 $a=$this->verifiedPostJson('/api/appointments',['office'=>'Office of Student Services','date'=>$day->toDateString(),'time'=>$slots[0],'type'=>'Guest','name'=>'Pay Appointment','email'=>'pay.appointment@gmail.com','contact'=>'09123456789','serviceKey'=>'good_moral','isPWD'=>true,'attachments'=>[['name'=>'id.pdf','dataUrl'=>$pdf,'requirement'=>'Identity document']]])->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],$h)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));$h=paymentTimingHeaders();
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],$h)->assertConflict();
 $this->postJson('/api/receipt-evidence/appointment/'.$a['id'],['kind'=>'payment','eventAt'=>now()->toIso8601String(),'evidence'=>'Official receipt number 12345','revision'=>0],$h)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));$h=paymentTimingHeaders();
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],$h)->assertOk()->json('queue');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $queue=paymentTimingTick($this,$q['id'],'Identity document',$h);
 expect($queue['requirementReadiness']['items'])->toBe([['label'=>'Identity document','checked'=>true,'source'=>'counter'],['label'=>'Payment received','checked'=>true,'source'=>'recorded']])->and($queue['requirementReadiness']['ready'])->toBeTrue();
 $evidence=paymentTimingEvidence($q['assignmentKey']);
 expect($evidence['originalDeadline']['evidence']['payment'])->not->toHaveKey('source')->and(manilaTime($evidence['originalDeadline']['evidence']['payment']['eventAt']))->toBe('2026-10-13T10:00:00+08:00')
  ->and(manilaTime($evidence['originalDeadline']['evidence']['requirements']['eventAt']))->toBe('2026-10-13T10:30:00+08:00')
  ->and($evidence['originalDeadline']['result']['deadline'])->toBe('2026-10-14T17:00:00+08:00');
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$h)->assertOk();
});

it('shows a walk-in payment recorded under receipt records as done on the counter checklist',function(){
 paymentTimingService(['Identity document'],['Identity document'],'required');$h=paymentTimingHeaders();
 $q=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');$path='/api/queue/'.$q['id'];
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'payment','eventAt'=>now()->toIso8601String(),'evidence'=>'Official receipt number 67890','revision'=>0],$h)->assertOk();
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $queue=paymentTimingTick($this,$q['id'],'Identity document',$h);
 expect(collect($queue['requirementReadiness']['items'])->firstWhere('label','Payment received')['source'])->toBe('recorded')->and($queue['requirementReadiness']['ready'])->toBeTrue();
 expect(paymentTimingEvidence($q['assignmentKey'])['originalDeadline']['result']['deadline'])->toBe('2026-10-13T17:00:00+08:00');
});

it('tells staff the request submission time when a receipt time is too early',function(){
 paymentTimingService(['Identity document'],['Identity document'],'required');$h=paymentTimingHeaders();
 $q=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');$url='/api/receipt-evidence/queue/'.$q['id'];
 expect(manilaTime($this->getJson($url,$h)->assertOk()->json('requestSubmittedAt')))->toBe('2026-10-12T10:00:00+08:00');
 $this->postJson($url,['kind'=>'payment','eventAt'=>'2026-10-11T13:04:00+08:00','evidence'=>'Official receipt number 11111','revision'=>0],$h)
  ->assertUnprocessable()->assertJsonPath('message','The receipt time cannot be earlier than when the request was submitted (Oct 12, 2026 · 10:00 AM). Enter that time or later.');
 $this->postJson($url,['kind'=>'payment','eventAt'=>'2026-10-12T10:00:00+08:00','evidence'=>'Official receipt number 11111','revision'=>0],$h)->assertOk();
});

it('accepts a receipt in the same minute the request was submitted, though the picker has no seconds',function(){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00:37','Asia/Manila'));
 paymentTimingService(['Identity document'],['Identity document'],'required');$h=paymentTimingHeaders();
 $q=$this->verifiedPostJson('/api/visits',paymentTimingWalkIn())->assertCreated()->json('queue');$url='/api/receipt-evidence/queue/'.$q['id'];
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:05','Asia/Manila'));
 $this->postJson($url,['kind'=>'payment','eventAt'=>'2026-10-12T09:59:00+08:00','evidence'=>'Official receipt number 22222','revision'=>0],$h)->assertUnprocessable();
 $this->postJson($url,['kind'=>'payment','eventAt'=>'2026-10-12T10:00:00+08:00','evidence'=>'Official receipt number 22222','revision'=>0],$h)->assertOk();
 expect(manilaTime(collect(paymentTimingEvidence($q['assignmentKey'])['history'])->last()['eventAt']))->toBe('2026-10-12T10:00:37+08:00');
});
