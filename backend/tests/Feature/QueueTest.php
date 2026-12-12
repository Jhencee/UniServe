<?php

use App\Support\StaffAuth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

beforeEach(function(){
 \Tests\Support\LegacySchema::create();
 DB::table('staff_users')->insert(['id'=>'queue-fixture-admin','username'=>'queue.fixture','full_name'=>'Queue Fixture','role'=>'ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true,'confidential_access'=>true]);
 DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode(\App\Support\OfficeCalendar::defaults())]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));
});
afterEach(function(){\Carbon\CarbonImmutable::setTestNow();});


function walkInData(): array
{
    return ['visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral',
        'name' => 'Queue Test', 'idNumber' => 'TEST-123', 'contact' => '09123456789', 'email' => 'queue.test@iskolarngbayan.pup.edu.ph'];
}

function outcomeQueueHeaders(): array {return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','queue-fixture-admin')->first())];}
function assignOutcomeQueue(array $q): void {DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'queue-fixture-admin','staff_name'=>'Queue Fixture','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);}
function useSyntheticArtaCountingPolicy(): void {config(['services.arta_counting_policy_test_fixture'=>['syntheticFixture'=>true,'verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true]]);}
it('reports assigned dashboard transactions and excludes unreliable completions',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');assignOutcomeQueue($q);$admin=outcomeQueueHeaders();$this->getJson('/api/arta-dashboard')->assertUnauthorized();$this->getJson('/api/arta-dashboard?from=2026-10-13&to=2026-10-13&service=good_moral',$admin)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.myAssigned',1)->assertJsonPath('counts.pendingInProgress',1)->assertJsonPath('counts.unavailable',1)->assertJsonPath('onTimeRate',null)->assertJsonPath('csat.count',0)->assertJsonStructure(['currentCounts'=>['due_today','overdue','review_required']]);
 $this->getJson('/api/arta-dashboard?from=2026-10-14',$admin)->assertOk()->assertJsonPath('counts.total',0);$this->getJson('/api/arta-dashboard?to=2026-10-13',$admin)->assertOk()->assertJsonPath('counts.total',1);$this->getJson('/api/arta-dashboard?classification=Complex',$admin)->assertOk()->assertJsonPath('counts.total',0);$this->getJson('/api/arta-dashboard?from=2026-10-15&to=2026-10-13',$admin)->assertUnprocessable();
 $q['status']='Completed';$q['requestStatus']='Completed';$q['feedback']=['quality'=>5,'timeliness'=>3,'courtesy'=>4,'rating'=>4,'comment'=>'Helpful office','originalReference'=>$q['visitId'],'service'=>'Good Moral','serviceKey'=>'good_moral','submittedAt'=>now()->toIso8601String()];DB::table('queues')->where('id',$q['id'])->update(['status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($q)]);$this->getJson('/api/arta-dashboard',$admin)->assertOk()->assertJsonPath('counts.excludedCompleted',1)->assertJsonPath('reliableCompleted',0)->assertJsonPath('csat.count',1)->assertJsonPath('csat.average',4);
 $this->postJson('/api/arta-report',['format'=>'preview'])->assertUnauthorized();$this->postJson('/api/arta-report',['format'=>'preview'],$admin)->assertOk()->assertJsonPath('counts.excludedCompleted',1)->assertJsonPath('records.0.reference',$q['visitId'])->assertJsonPath('records.0.timingStatus','review_required')->assertJsonPath('csat.average',4)->assertJsonPath('feedback.0.comment','Helpful office')->assertJsonMissingPath('feedback.0.email')->assertJsonMissingPath('records.0.email')->assertJsonMissingPath('records.0.evidence');$this->postJson('/api/arta-report',['format'=>'excel','timing'=>'overdue'],$admin)->assertOk()->assertJsonPath('counts.total',0);expect(DB::table('system_audit')->where('action','Generated ARTA report preview')->count())->toBe(1)->and(DB::table('system_audit')->where('action','Prepared ARTA report for Excel export')->count())->toBe(1);
});
it('keeps dashboard database reads bounded as the accessible queue grows',function(){
 for($i=1;$i<=8;$i++){$data=walkInData();$data['idNumber']='PERF-'.$i;$data['email']='queue.performance.'.$i.'@iskolarngbayan.pup.edu.ph';$data['name']='Queue Test Perf '.chr(64+$i);$q=$this->verifiedPostJson('/api/visits',$data)->assertCreated()->json('queue');assignOutcomeQueue($q);}
 $admin=outcomeQueueHeaders();DB::connection()->flushQueryLog();DB::connection()->enableQueryLog();$summary=$this->getJson('/api/arta-dashboard?scope=summary',$admin);$summaryQueries=count(DB::connection()->getQueryLog());DB::connection()->flushQueryLog();$performance=$this->getJson('/api/arta-dashboard?scope=performance',$admin);$performanceQueries=count(DB::connection()->getQueryLog());DB::connection()->disableQueryLog();$summary->assertOk()->assertJsonPath('counts.total',8)->assertJsonCount(0,'services')->assertJsonStructure(['currentCounts'=>['due_today','overdue','review_required']]);$performance->assertOk()->assertJsonPath('counts.total',8);expect($summaryQueries)->toBeLessThan($performanceQueries)->and($performanceQueries)->toBeLessThan(45);
});
it('separates terminal outcomes and accounts for unknown cohort dates outside date ranges',function(){
 $queues=[];foreach(['Cancelled','Disapproved','Completed','In Progress'] as $i=>$status){$visitor=walkInData();$suffix=chr(65+$i);$visitor['name']='Queue Test '.$suffix;$visitor['idNumber']='TEST-123-'.$suffix;$visitor['email']='arta.cohort.'.$suffix.'@iskolarngbayan.pup.edu.ph';$queues[]=$this->verifiedPostJson('/api/visits',$visitor)->assertCreated()->json('queue');}
 foreach(array_slice($queues,0,3) as $i=>$q){$data=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$data['requestStatus']=$i===0?'Cancelled':($i===1?'Declined':'Completed');$data['receivedAt']='not-a-date';$data['createdAt']='not-a-date';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($data)]);}
 $fallback=$queues[3];$data=\App\Support\QueueData::read(DB::table('queues')->where('id',$fallback['id'])->value('portal_payload'));$data['receivedAt']='not-a-date';$data['createdAt']='2026-10-13T09:00:00+08:00';DB::table('queues')->where('id',$fallback['id'])->update(['portal_payload'=>\App\Support\QueueData::write($data)]);
 DB::table('staff_users')->insert(['id'=>'cohort-report-head','username'=>'cohort.report.head','full_name'=>'Cohort Report Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);$admin=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','cohort-report-head')->first())];$this->getJson('/api/arta-dashboard',$admin)->assertOk()->assertJsonPath('counts.total',4)->assertJsonPath('counts.cancelled',1)->assertJsonPath('counts.disapproved',1)->assertJsonPath('counts.completed',1)->assertJsonPath('counts.measurableCompleted',0)->assertJsonPath('counts.unknownCohortDate',3);
 $this->postJson('/api/arta-report',['format'=>'preview','from'=>'2026-10-13','to'=>'2026-10-13'],$admin)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.excludedUnknownDate',3)->assertJsonPath('records.0.cohortDate','2026-10-13')->assertJsonPath('records.0.cohortDateSource','creation');
});
it('accepts one voluntary criterion evaluation for the original transaction',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$path='/api/queue/'.$q['id'].'/feedback';$visitor=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];$rating=['quality'=>5,'timeliness'=>3,'courtesy'=>4,'comment'=>'Helpful service'];
 $this->postJson($path,$rating)->assertUnauthorized();$this->postJson($path,$rating,outcomeQueueHeaders())->assertForbidden();$this->postJson($path,$rating,$visitor)->assertConflict();$this->postJson($path,['quality'=>5],$visitor)->assertUnprocessable();$this->postJson($path,array_merge($rating,['quality'=>6]),$visitor)->assertUnprocessable();
 $q['status']='Completed';DB::table('queues')->where('id',$q['id'])->update(['status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($q)]);
 config(['services.appointment_lifecycle_integration'=>true]);$this->postJson($path,$rating,$visitor)->assertConflict();config(['services.appointment_lifecycle_integration'=>false]);$q['pickupStatus']='Preparing';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($q)]);$this->postJson($path,$rating,$visitor)->assertConflict();unset($q['pickupStatus']);DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($q)]);
 $wrong=['X-Visitor-Token'=>\App\Support\VisitorAccess::token('other@example.com')];$this->postJson($path,$rating,$wrong)->assertForbidden();$this->postJson($path,$rating,$visitor)->assertOk()->assertJsonPath('queue.feedback.rating',4);$this->postJson($path,$rating,$visitor)->assertConflict();
 $this->getJson('/api/service-evaluations')->assertUnauthorized();$this->getJson('/api/service-evaluations',outcomeQueueHeaders())->assertOk()->assertJsonPath('services.0.average',4)->assertJsonPath('responses.0.quality',5)->assertJsonMissing(['email'=>walkInData()['email']]);
 DB::table('staff_users')->insert(['id'=>'evaluation-head','username'=>'evaluation.head','full_name'=>'Evaluation Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','evaluation-head')->first())];$this->getJson('/api/service-evaluations',$head)->assertOk()->assertJsonCount(1,'responses');
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed','feedback'=>['quality'=>1,'rating'=>1]],outcomeQueueHeaders())->assertOk();$this->getJson('/api/service-evaluations',outcomeQueueHeaders())->assertJsonPath('responses.0.quality',5);
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);$this->getJson('/api/service-evaluations',outcomeQueueHeaders())->assertOk()->assertJsonCount(0,'responses');$this->getJson('/api/service-evaluations',$head)->assertOk()->assertJsonCount(0,'responses');
});
it('deduplicates an evaluation across a follow-up and service transfer',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$q['status']='Unfinished';DB::table('queues')->where('id',$q['id'])->update(['status'=>'Unfinished','portal_payload'=>\App\Support\QueueData::write($q)]);
 $root=DB::table('queues')->where('id',$q['id'])->first();$copy=(array)$root;$copy['id']='followup-evaluation';$copy['queue_number']='FOLLOWUP-CSAT';$copy['visit_id']='VIS-CSATFOLLOW';$copy['status']='Completed';$follow=$q;$follow['status']='Completed';$follow['id']=$copy['id'];$follow['visitId']=$copy['visit_id'];$follow['serviceKey']='transferred_service';$follow['serviceLabel']='Transferred service';$copy['portal_payload']=\App\Support\QueueData::write($follow);DB::table('queues')->insert($copy);
 $visitor=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];$ratings=['quality'=>5,'timeliness'=>4,'courtesy'=>4];$this->postJson('/api/queue/'.$follow['id'].'/feedback',$ratings,$visitor)->assertOk()->assertJsonPath('queue.feedback.rating',4.33)->assertJsonPath('queue.feedback.originalReference',$q['visitId']);$this->postJson('/api/queue/'.$follow['id'].'/feedback',$ratings,$visitor)->assertConflict();$this->getJson('/api/visits/'.$follow['visitId'],$visitor)->assertOk()->assertJsonPath('queue.feedback.service','Transferred service');
 DB::table('staff_users')->insert(['id'=>'dashboard-head','username'=>'dashboard.head','full_name'=>'Dashboard Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','dashboard-head')->first())];$this->getJson('/api/arta-dashboard?scope=summary',$head)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.unassigned',1)->assertJsonPath('csat.count',0)->assertJsonCount(0,'services');$this->getJson('/api/arta-dashboard?scope=performance',$head)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('csat.count',1)->assertJsonPath('csat.average',4.33);
});
it('requires synthetic extension notice evidence before changing the applicable deadline',function($mode){
 useSyntheticArtaCountingPolicy();
 config(['services.arta_test_extension_fixture_enabled'=>true]);
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $rules=['verified'=>true,'enabled'=>true,'charterReference'=>'Synthetic test charter','purpose'=>'synthetic_test','noticeMode'=>$mode==='signed_recovery'?'signed':$mode];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'extensionRules'=>$rules,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 DB::table('staff_users')->insert(['id'=>'extension-head','username'=>'extension.head','full_name'=>'Extension Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');DB::table('notification_outbox')->where('kind','walkin-ticket')->update(['status'=>'sent']);$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];$path='/api/arta-extensions/queue/'.$q['id'];
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 123','revision'=>0],$admin)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 18:00','Asia/Manila'));$late=outcomeQueueHeaders();$this->postJson($path,['revision'=>0,'reason'=>'Additional service review needed','evidence'=>'Synthetic review ledger 123'],$late)->assertConflict();\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];
 $input=['revision'=>0,'reason'=>'Additional service review needed','evidence'=>'Synthetic review ledger 123'];$this->postJson($path,$input,$head)->assertForbidden();$this->postJson($path,array_merge($input,['days'=>99]),$admin)->assertUnprocessable();config(['services.arta_test_extension_fixture_enabled'=>false]);$this->postJson($path,$input,$admin)->assertConflict();config(['services.arta_test_extension_fixture_enabled'=>true]);$this->postJson($path,$input,$admin)->assertOk()->assertJsonPath('request.proposedDeadline','2026-10-14T17:00:00+08:00');$this->postJson($path,$input,$admin)->assertConflict();
 $decision=['revision'=>1,'decision'=>'reject','reason'=>'Reviewed synthetic justification'];$this->postJson($path.'/decision',$decision,$admin)->assertForbidden();$this->postJson($path.'/decision',array_merge($decision,['revision'=>0]),$head)->assertConflict();$this->postJson($path.'/decision',$decision,$head)->assertOk()->assertJsonPath('decision.effective',false);
 $this->postJson($path,array_merge($input,['revision'=>2]),$admin)->assertOk();$decision['revision']=3;$decision['decision']='approve';$this->postJson($path.'/decision',$decision,$head)->assertOk()->assertJsonPath('decision.noticeStatus','not_sent');
 $this->postJson($path,array_merge($input,['revision'=>4]),$admin)->assertConflict();$this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$admin)->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('artaTiming.extendedDeadline',null);
 $visitor=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];$this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.processingDeadline.status','calculated')->assertJsonPath('queue.processingDeadline.deadline','2026-10-13T17:00:00+08:00')->assertJsonPath('queue.processingDeadline.extended',false);
 if($mode==='signed'||$mode==='signed_recovery'){
  $this->postJson($path.'/notice-evidence',['revision'=>4,'proof'=>'Signed notice reference 123'],$head)->assertConflict();
  $this->postJson($path.'/notice',['revision'=>4],$admin)->assertOk()->assertJsonPath('noticeStatus','queued');$this->postJson($path.'/notice-evidence',['revision'=>5,'proof'=>'Signed notice reference 123'],$head)->assertConflict();
  config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);$attempt=0;if($mode==='signed')\Illuminate\Support\Facades\Mail::shouldReceive('html')->twice()->andReturnUsing(function()use(&$attempt){if(++$attempt===1)throw new \RuntimeException('Synthetic transport failure');return null;});
  DB::table('notification_outbox')->where('kind','arta-extension')->update(['status'=>'sending','updated_at'=>now()->subMinutes(11)]);$this->artisan('notifications:send')->assertExitCode(0);expect(DB::table('notification_outbox')->where('kind','arta-extension')->value('status'))->toBe('uncertain');$this->postJson($path.'/notice',['revision'=>5],$admin)->assertConflict();
  $review=['revision'=>5,'resolution'=>'retry','reason'=>'Delivery logs reviewed carefully','evidence'=>'Worker stopped; synthetic mail log confirms no transmission'];$this->postJson($path.'/resolve-notice',$review,$admin)->assertForbidden();$this->postJson($path.'/resolve-notice',array_merge($review,['revision'=>4]),$head)->assertConflict();
  if($mode==='signed_recovery'){$review['resolution']='confirmed_sent';$review['evidence']='Worker stopped; synthetic delivery log confirms transmission';$this->postJson($path.'/resolve-notice',$review,$head)->assertUnprocessable();$review['transmittedAt']=now()->toIso8601String();$this->postJson($path.'/resolve-notice',$review,$head)->assertOk()->assertJsonPath('noticeStatus','sent');$this->postJson($path.'/notice-evidence',['revision'=>6,'proof'=>'Signed notice reference 123','acknowledgmentAt'=>now()->toIso8601String(),'acknowledgmentEvidence'=>'Synthetic applicant signature acknowledgment 123'],$head)->assertOk()->assertJsonPath('extension.effective',true);}
  else {$this->postJson($path.'/resolve-notice',$review,$head)->assertOk()->assertJsonPath('noticeStatus','queued');
  $this->artisan('notifications:send')->assertExitCode(0);expect(DB::table('notification_outbox')->where('kind','arta-extension')->value('status'))->toBe('uncertain');$this->postJson($path.'/notice-evidence',['revision'=>6,'proof'=>'Signed notice reference 123'],$head)->assertConflict();
  $review['revision']=6;$this->postJson($path.'/resolve-notice',$review,$head)->assertOk();$this->artisan('notifications:send')->assertExitCode(0);expect(DB::table('notification_outbox')->where('kind','arta-extension')->value('status'))->toBe('sent')->and(DB::table('notification_outbox')->where('kind','arta-extension')->count())->toBe(1);$this->postJson($path.'/notice-evidence',['revision'=>7,'proof'=>'Signed notice reference 123','acknowledgmentAt'=>now()->toIso8601String(),'acknowledgmentEvidence'=>'Synthetic applicant signature acknowledgment 123'],$head)->assertOk()->assertJsonPath('extension.effective',true);$this->getJson($path,$head)->assertJsonCount(2,'history.1.noticeResolutions');}
 }else{
  $this->postJson($path.'/notice-evidence',['revision'=>4,'proof'=>'Synthetic SMS transmission evidence'],$head)->assertUnprocessable();
  \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 18:00','Asia/Manila'));$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];$this->postJson($path.'/notice-evidence',['revision'=>4,'proof'=>'Synthetic SMS transmission evidence','transmittedAt'=>'2026-10-13T10:00:00+08:00','channel'=>'sms','infeasibility'=>'Signed notice unavailable; SMS was sent'],$head)->assertConflict();
  \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];$admin=outcomeQueueHeaders();
  $this->postJson($path.'/notice-evidence',['revision'=>4,'proof'=>'Synthetic SMS transmission evidence','transmittedAt'=>now()->toIso8601String(),'channel'=>'sms','infeasibility'=>'Signed notice unavailable; SMS was sent'],$head)->assertOk()->assertJsonPath('extension.noticeStatus','alternative_proof')->assertJsonPath('extension.effective',true);
 }
 $effectiveNotice=DB::table('notification_outbox')->where('kind','arta-extension-effective')->first();expect($effectiveNotice)->not->toBeNull();$effectiveMessage=\App\Support\PrivateNotification::read($effectiveNotice);expect($effectiveMessage['body'])->toContain('Reason for extension: Additional service review needed')->toContain('Updated service-processing deadline: 2026-10-14T17:00:00+08:00');
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.processingDeadline.status','calculated')->assertJsonPath('queue.processingDeadline.deadline','2026-10-14T17:00:00+08:00')->assertJsonPath('queue.processingDeadline.extended',true);
 $this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$admin)->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('artaTiming.extendedDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('artaTiming.applicableDeadline','2026-10-14T17:00:00+08:00');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 18:00','Asia/Manila'));$admin=outcomeQueueHeaders();$this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$admin)->assertJsonPath('artaTiming.originalOverdue',true)->assertJsonPath('artaTiming.overdue',false);$this->artisan('arta:monitor')->assertExitCode(0);$this->getJson('/api/arta-monitor',$admin)->assertJsonPath('transactions.0.state','approaching');
 $head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];$temporary=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$temporary['serviceFulfilledAt']=now()->toIso8601String();DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($temporary)]);$this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.completed_within_deadline',1)->assertJsonPath('counts.originalBeyond',1)->assertJsonPath('onTimeRate',100);unset($temporary['serviceFulfilledAt']);DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($temporary)]);
 $this->postJson('/api/arta-delays/queue/'.$q['id'],['revision'=>0,'reason'=>'Further service review required','evidence'=>'Synthetic review evidence 123'],$admin)->assertOk()->assertJsonPath('delay.extendedDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('delay.overdueAtRecord',false);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-15 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$queue['serviceFulfilledAt']=now()->toIso8601String();DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);$this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$admin)->assertJsonPath('artaTiming.overdue',true)->assertJsonPath('artaTiming.overdueWorkingSeconds',3600)->assertJsonPath('artaTiming.originalOverdue',true);
 $head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];$this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.completed_beyond_deadline',1)->assertJsonPath('counts.originalBeyond',1)->assertJsonPath('counts.effectiveExtensions',1)->assertJsonPath('counts.documentedDelays',1)->assertJsonPath('onTimeRate',0);$this->postJson('/api/arta-report',['format'=>'pdf'],$head)->assertOk()->assertJsonPath('counts.completed_beyond_deadline',1)->assertJsonPath('records.0.extensions.1.effective',true)->assertJsonPath('records.0.delays.0.reason','Further service review required')->assertJsonMissingPath('records.0.extensions.1.evidence')->assertJsonMissingPath('records.0.delays.0.evidence');
 $service=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$service['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);$this->getJson($path,$admin)->assertForbidden();$this->getJson($path)->assertUnauthorized();$this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.total',0);$this->postJson('/api/arta-report',['format'=>'preview'],$head)->assertOk()->assertJsonCount(0,'records');
})->with(['signed','signed_recovery','alternative']);
it('rejects every extension continuation after cancellation or disapproval, including queued notices',function($terminalStatus,$stage){
 useSyntheticArtaCountingPolicy();config(['services.arta_test_extension_fixture_enabled'=>true]);
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $rules=['verified'=>true,'enabled'=>true,'charterReference'=>'Synthetic test charter','purpose'=>'synthetic_test','noticeMode'=>'signed'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'extensionRules'=>$rules,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 if(!DB::table('staff_users')->where('id','extension-terminal-head')->exists())DB::table('staff_users')->insert(['id'=>'extension-terminal-head','username'=>'extension.terminal.head','full_name'=>'Extension Terminal Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-terminal-head')->first())];$path='/api/arta-extensions/queue/'.$q['id'];
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 456','revision'=>0],$admin)->assertOk();$this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$admin)->assertOk();
 $request=['revision'=>0,'reason'=>'Synthetic additional processing review','evidence'=>'Synthetic extension support record'];$this->postJson($path,$request,$admin)->assertOk();
 if($stage!=='requested')$this->postJson($path.'/decision',['revision'=>1,'decision'=>'approve','reason'=>'Synthetic authorization review completed'],$head)->assertOk();
 if($stage==='queued')$this->postJson($path.'/notice',['revision'=>2],$admin)->assertOk();
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$queue['requestStatus']=$terminalStatus;$queue['requestStatusHistory'][]=['from'=>'Under Review','to'=>$terminalStatus,'by'=>'Synthetic test','at'=>now()->toIso8601String()];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);
 $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();if($record){$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);$data['requestStatus']=$terminalStatus;$data['requestStatusHistory'][]=['from'=>'Under Review','to'=>$terminalStatus,'by'=>'Synthetic test','at'=>now()->toIso8601String()];DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);}
 $this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$admin)->assertOk()->assertJsonPath('artaTiming.timingStopped',true);
 $next=$stage==='requested'?1:($stage==='approved'?2:3);
 $this->postJson($path,['revision'=>$next,'reason'=>'Synthetic follow-up extension request','evidence'=>'Synthetic follow-up support record'],$admin)->assertConflict();
 if($stage==='requested')$this->postJson($path.'/decision',['revision'=>1,'decision'=>'approve','reason'=>'Synthetic authorization review completed'],$head)->assertConflict();
 if($stage!=='requested'){
  $notice=DB::table('notification_outbox')->where('kind','arta-extension')->first();if($notice)DB::table('notification_outbox')->where('id',$notice->id)->update(['status'=>'uncertain']);
  $this->postJson($path.'/notice',['revision'=>$next],$admin)->assertConflict();
  $review=['revision'=>$next,'resolution'=>'retry','reason'=>'Synthetic delivery review completed','evidence'=>'Synthetic transport evidence reviewed'];$this->postJson($path.'/resolve-notice',$review,$head)->assertConflict();
  $review['resolution']='confirmed_sent';$review['transmittedAt']=now()->toIso8601String();$this->postJson($path.'/resolve-notice',$review,$head)->assertConflict();
  $this->postJson($path.'/notice-evidence',['revision'=>$next,'proof'=>'Synthetic signed notice evidence'],$head)->assertConflict();
  if($notice)expect(app(\App\Http\Controllers\PersonnelAssignmentController::class)->extensionNoticeValid($notice))->toBeFalse();
 }
 $history=$this->getJson($path,$head)->assertOk();if($stage==='requested')$history->assertJsonPath('request.status','pending_review');else $history->assertJsonPath('history.0.effective',false);
 expect(DB::table('system_audit')->where('action','Requested ARTA processing extension')->count())->toBe(1);if($stage==='queued'){
  expect(DB::table('notification_outbox')->where('kind','arta-extension')->value('status'))->toBe('uncertain');
  DB::table('notification_outbox')->where('kind','arta-extension')->update(['status'=>'pending']);config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
  $this->artisan('notifications:send')->assertExitCode(0);expect(DB::table('notification_outbox')->where('kind','arta-extension')->value('status'))->toBe('superseded');
 }
})->with([['Cancelled','requested'],['Disapproved','requested'],['Cancelled','approved'],['Disapproved','approved'],['Cancelled','queued'],['Disapproved','queued']]);
it('monitors deadline events once per recipient and keeps overdue work actionable',function(){
 useSyntheticArtaCountingPolicy();
 config(['services.arta_reminder_working_minutes'=>960]);\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>2,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 foreach(['monitor-head'=>'SUPER_ADMIN','monitor-admin'=>'ADMIN'] as $id=>$role)DB::table('staff_users')->insert(['id'=>$id,'username'=>$id,'full_name'=>$id,'role'=>$role,'password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','monitor-head')->first())];
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$admin)->assertOk();$this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 123','revision'=>0],$admin)->assertOk();
 DB::unprepared("CREATE TRIGGER fail_arta_monitor BEFORE UPDATE ON personnel_assignments BEGIN SELECT RAISE(ABORT, 'simulated notification persistence failure'); END");$this->artisan('arta:monitor')->assertExitCode(1);DB::unprepared('DROP TRIGGER fail_arta_monitor');
 $this->artisan('arta:monitor')->assertExitCode(0);$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$admin)->assertOk()->assertJsonPath('transactions.0.state','approaching')->assertJsonCount(1,'notifications')->assertJsonPath('notifications.0.event','approaching');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','monitor-head')->first())];$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$admin)->assertJsonPath('transactions.0.state','due_today')->assertJsonCount(2,'notifications');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 18:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','monitor-head')->first())];$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$admin)->assertJsonPath('transactions.0.state','overdue')->assertJsonPath('transactions.0.timing.overdueWorkingSeconds',0)->assertJsonCount(3,'notifications');$this->getJson('/api/arta-monitor',$head)->assertJsonPath('notifications.0.event','overdue');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','monitor-head')->first())];$this->artisan('arta:monitor')->assertExitCode(0);$this->getJson('/api/arta-monitor',$admin)->assertJsonPath('transactions.0.timing.overdueWorkingSeconds',3600)->assertJsonCount(3,'notifications');
 $delay='/api/arta-delays/queue/'.$q['id'];$input=['revision'=>0,'reason'=>'Document needs further review','evidence'=>'File review ledger entry 123'];
 $this->postJson($delay,$input,$head)->assertForbidden();$this->postJson($delay,$input,$admin)->assertOk()->assertJsonPath('delay.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('delay.overdueWorkingSecondsAtRecord',3600);$this->postJson($delay,$input,$admin)->assertConflict();
 $this->getJson($delay,$head)->assertOk()->assertJsonCount(1,'history')->assertJsonPath('timing.overdue',true);$this->getJson('/api/arta-monitor',$admin)->assertJsonPath('transactions.0.state','overdue');
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['personnelId'=>'monitor-admin','revision'=>1,'reason'=>'Workload reassigned'],$head)->assertOk();$this->artisan('arta:monitor')->assertExitCode(0);
 $other=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','monitor-admin')->first())];$this->getJson('/api/arta-monitor',$other)->assertJsonCount(1,'notifications')->assertJsonPath('notifications.0.event','overdue');$this->getJson('/api/arta-monitor',$admin)->assertJsonCount(0,'notifications');
 expect(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Waiting');
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$queue['serviceFulfilledAt']=now()->toIso8601String();DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$other)->assertJsonPath('transactions.0.state','completed_beyond_deadline')->assertJsonPath('notifications.0.current',false);
 $this->getJson($delay,$head)->assertJsonPath('history.0.actualCompletionAt',now()->toIso8601String())->assertJsonPath('history.0.actualOverdueWorkingSeconds',3600);
 unset($queue['serviceFulfilledAt']);$queue['requestStatus']='Completed';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$other)->assertJsonPath('transactions.0.state','review_required')->assertJsonCount(1,'notifications');
});
it('registers the ARTA monitor in the minute scheduler',function(){
 $events=app(\Illuminate\Console\Scheduling\Schedule::class)->events();$event=collect($events)->first(fn($item)=>str_contains($item->command??'','arta:monitor'));
 expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *')->and($event->withoutOverlapping)->toBeTrue();
});
it('audits evidence-based corrections without hiding the original overdue deadline',function(){
 useSyntheticArtaCountingPolicy();
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 DB::table('staff_users')->insert(['id'=>'timing-head','username'=>'timing.head','full_name'=>'Timing Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();$receipt='/api/receipt-evidence/queue/'.$q['id'];$url='/api/deadline-corrections/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->postJson($receipt,['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Original receiving ledger 123','revision'=>0],$admin)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','timing-head')->first())];
 $this->artisan('arta:monitor')->assertExitCode(0);$this->getJson('/api/arta-monitor',$head)->assertJsonPath('notifications.0.event','overdue_unassigned');
 $this->postJson($receipt,['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Corrected receiving ledger 456','revision'=>1,'correctionOf'=>0,'reason'=>'Receipt date corrected'],$admin)->assertOk();
 expect(json_decode(DB::table('system_audit')->where('action','Recorded complete requirements receipt')->where('changes','like','%Corrects evidence index%')->value('changes'),true))->toContain(['field'=>'Corrects evidence index','from'=>'','to'=>'0']);
 $report=['revision'=>0,'evidenceRevision'=>2,'evidenceIndex'=>1,'reason'=>'Original receipt date incorrect','supportingEvidence'=>'Verified receiving ledger entry 456'];
 $this->postJson($url,$report,$head)->assertForbidden();$this->postJson($url,$report,$admin)->assertOk();$this->postJson($url,$report,$admin)->assertConflict();
 $this->artisan('arta:monitor')->assertExitCode(0);$this->getJson('/api/arta-monitor',$head)->assertJsonPath('transactions.0.state','review_required')->assertJsonFragment(['event'=>'review_required']);
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.review_required',1)->assertJsonPath('counts.unassigned',1)->assertJsonPath('onTimeRate',null);
 $decision=['revision'=>1,'evidenceRevision'=>2,'decision'=>'authorize','reason'=>'Verified corrected receipt date','supportingEvidence'=>'Signed receiving ledger entry 456'];
 $this->postJson($url.'/decision',$decision,$admin)->assertForbidden();$this->postJson($url.'/decision',array_merge($decision,['revision'=>0]),$head)->assertConflict();$this->postJson($url.'/decision',$decision,$head)->assertOk()->assertJsonPath('decision.previousDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('decision.result.deadline','2026-10-14T17:00:00+08:00');
 $this->artisan('arta:monitor')->assertExitCode(0);$this->getJson('/api/arta-monitor',$head)->assertJsonPath('transactions.0.state','due_today')->assertJsonCount(2,'notifications');
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.due_today',1)->assertJsonPath('counts.review_required',0)->assertJsonPath('currentCounts.due_today',1)->assertJsonPath('currentCounts.review_required',0);
 $this->postJson($url.'/decision',$decision,$head)->assertConflict();
 $this->getJson($timing,$admin)->assertOk()->assertJsonPath('artaTiming.status','calculated')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('artaTiming.correctedDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('artaTiming.originalOverdue',true)->assertJsonPath('artaTiming.overdue',false);
 $this->postJson('/api/arta-report',['format'=>'preview','from'=>'2026-10-13','to'=>'2026-10-13'],$head)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.active',1)->assertJsonPath('counts.completed',0)->assertJsonPath('counts.activeOriginalBeyond',1)->assertJsonPath('records.0.originalDeadlineOutcome','past_original_deadline')->assertJsonPath('records.0.currentlyOverdue',false)->assertJsonPath('records.0.applicableDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('records.0.deadlineCorrectionHistory.0.decision','authorize')->assertJsonPath('records.0.deadlineCorrectionHistory.0.previousDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('records.0.deadlineCorrectionHistory.0.resultingDeadline','2026-10-14T17:00:00+08:00')->assertJsonMissingPath('records.0.deadlineCorrectionHistory.0.supportingEvidence');
 $storedQueue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$storedQueue['serviceFulfilledAt']='2026-10-14T18:00:00+08:00';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($storedQueue)]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-15 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','timing-head')->first())];
 $this->getJson($timing,$admin)->assertOk()->assertJsonPath('artaTiming.completedAt','2026-10-14T18:00:00+08:00')->assertJsonPath('artaTiming.overdue',true)->assertJsonPath('artaTiming.overdueWorkingSeconds',0);
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.completed_beyond_deadline',1)->assertJsonPath('counts.originalBeyond',1)->assertJsonPath('onTimeRate',0);
 $this->postJson('/api/arta-report',['format'=>'preview','timing'=>'completed_beyond_deadline','from'=>'2026-10-13','to'=>'2026-10-13'],$head)->assertOk()->assertJsonPath('counts.completed_beyond_deadline',1)->assertJsonPath('records.0.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('records.0.correctedDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('records.0.requirementsReceivedAt','2026-10-14T02:00:00+00:00')->assertJsonPath('records.0.overdueWorkingSeconds',0)->assertJsonPath('records.0.originalDeadlineOutcome','late_at_completion')->assertJsonPath('records.0.currentlyOverdue',null)->assertJsonPath('counts.measurableCompleted',1)->assertJsonPath('onTimeDenominator',1);
 $this->getJson($url,$head)->assertOk()->assertJsonCount(1,'history')->assertJsonPath('history.0.request.reportedById','queue-fixture-admin')->assertJsonPath('history.0.authorizedById','timing-head');
 expect(DB::table('system_audit')->where('action','Authorized ARTA deadline calculation correction')->count())->toBe(1);
 $this->postJson($url,array_merge($report,['revision'=>2,'evidenceIndex'=>0]),$admin)->assertOk();
 $this->postJson($receipt,['kind'=>'requirements','eventAt'=>$q['receivedAt'],'evidence'=>'Another receiving ledger 789','revision'=>2,'correctionOf'=>0,'reason'=>'New evidence found'],$admin)->assertOk();
 $this->postJson($url.'/decision',array_merge($decision,['revision'=>3,'evidenceRevision'=>3]),$head)->assertConflict();
 $this->postJson($url.'/decision',array_merge($decision,['revision'=>3,'evidenceRevision'=>3,'decision'=>'reject']),$head)->assertOk();
 $this->getJson($url,$head)->assertOk()->assertJsonCount(2,'history')->assertJsonPath('history.1.decision','reject');
 $service=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$service['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $this->getJson($url,$head)->assertForbidden();$this->getJson($url,$admin)->assertForbidden();$this->getJson($url)->assertUnauthorized();
 $this->getJson('/api/arta-monitor',$head)->assertJsonCount(0,'transactions')->assertJsonCount(0,'notifications');$this->getJson('/api/arta-monitor',$admin)->assertJsonCount(0,'notifications');
 $this->getJson('/api/arta-delays/queue/'.$q['id'],$head)->assertForbidden();$this->postJson('/api/arta-delays/queue/'.$q['id'],['revision'=>0,'reason'=>'Document needs further review','evidence'=>'Private ledger entry 123'],$admin)->assertForbidden();
});
it('retries monitoring safely after a protected record cannot be read',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$h)->assertOk();$this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 123','revision'=>0],$h)->assertOk();
 $stored=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload');DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->update(['receipt_evidence_payload'=>'unreadable']);
 $this->artisan('arta:monitor')->assertExitCode(1);DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->update(['receipt_evidence_payload'=>$stored]);$this->artisan('arta:monitor')->assertExitCode(0);$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$h)->assertJsonPath('transactions.0.state','unavailable')->assertJsonCount(0,'notifications');
});
it('automatically freezes an evidenced synthetic deadline for the original walk-in',function(){
 useSyntheticArtaCountingPolicy();
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'required','countingPolicy'=>$policy,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[['start'=>'12:00','end'=>'13:00']],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$url='/api/receipt-evidence/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->getJson($timing)->assertUnauthorized();$this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 $d=['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Requirements receipt ledger 123','revision'=>0];$this->postJson($url,$d,$h)->assertOk();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 $d=['kind'=>'payment','eventAt'=>now()->toIso8601String(),'evidence'=>'Payment receipt reference 456','revision'=>1];$this->postJson($url,$d,$h)->assertOk();
 $receiptNotice=DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->first();
 expect($receiptNotice)->not->toBeNull()->and(\App\Support\PrivateNotification::read($receiptNotice)['body'])->toContain('recorded your payment')->not->toContain('Appointment date:','Appointment time:');
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','calculated')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 $row=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->receipt_evidence_payload),true);expect($saved['originalDeadline']['input']['policy'])->toMatchArray(['version'=>'arta-counting-test-synthetic-v1','verified'=>true,'startRule'=>$policy['startRule'],'outsideHours'=>$policy['outsideHours'],'workingDayRule'=>$policy['workingDayRule'],'timeUnitRule'=>$policy['timeUnitRule'],'periodLimitVerified'=>true])->and($saved['originalDeadline']['requirementsSnapshot'])->toBe($q['requirementsSnapshot']);
 $calendar['artaCalendars'][0]['weekly'][2]['end']='15:00';DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);$catalog['arta']['processingTime']=2;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 expect(DB::table('system_audit')->where('action','Established original ARTA deadline')->count())->toBe(1);
 $follow=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Additional office visit','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 $this->getJson('/api/personnel-assignments/appointment/'.$follow['id'].'/timing',$h)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));$h=outcomeQueueHeaders();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.overdue',true)->assertJsonPath('artaTiming.overdueWorkingSeconds',3600);
 $this->postJson($url,['kind'=>'requirements','eventAt'=>$q['receivedAt'],'evidence'=>'Corrected receipt ledger 123','revision'=>2,'correctionOf'=>0,'reason'=>'Correct receipt evidence'],$h)->assertOk();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','review_required')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
});
it('confirms recorded payment for a non-appointment visit without inventing appointment details',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
 $payload=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
 $payload['artaSnapshot']=['serviceKey'=>'good_moral','paymentRequirement'=>'required'];
 DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($payload)]);
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'payment','eventAt'=>now()->toIso8601String(),'evidence'=>'Official payment receipt 345','revision'=>0],outcomeQueueHeaders())->assertOk()->assertJsonPath('emailQueued',true);
 $notice=DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->first();$body=\App\Support\PrivateNotification::read($notice)['body'];
 expect($body)->toContain('recorded your payment','Good Moral')->not->toContain('Appointment date:','Appointment time:');
});
it('freezes ARTA timing at recorded cancellation and disapproval timestamps',function($status,$terminalAt,$nowAt,$isOverdue){
 useSyntheticArtaCountingPolicy();
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>'2026-10-13T10:00:00+08:00','evidence'=>'Synthetic receiving ledger entry 123','revision'=>0],$h)->assertOk();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 $saved=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$saved['requestStatus']=$status;$saved['requestStatusReason']='Synthetic terminal outcome';$saved['requestStatusHistory'][]=['from'=>'Pending','to'=>$status,'by'=>'Queue Fixture','at'=>$terminalAt,'reason'=>$saved['requestStatusReason']];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($saved)]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse($nowAt,'Asia/Manila'));$h=outcomeQueueHeaders();$response=$this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','calculated')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('artaTiming.completedAt',null)->assertJsonPath('artaTiming.terminalStatus',$status)->assertJsonPath('artaTiming.terminalAt',$terminalAt)->assertJsonPath('artaTiming.timingStopped',true)->assertJsonPath('artaTiming.overdue',$isOverdue)->assertJsonPath('artaTiming.originalOverdue',$isOverdue)->assertJsonPath('artaTiming.monitorState',$isOverdue?'overdue':'within_deadline');
 expect($response->json('artaTiming.overdueWorkingSeconds'))->toBe($isOverdue?3600:0)->and($response->json('artaTiming.elapsedWorkingSeconds'))->toBe($isOverdue?28800:7200);
})->with([
 ['Cancelled','2026-10-13T12:00:00+08:00','2026-10-13 18:00',false],
 ['Declined','2026-10-13T12:00:00+08:00','2026-10-13 18:00',false],
 ['Cancelled','2026-10-14T10:00:00+08:00','2026-10-14 11:00',true],
 ['Declined','2026-10-14T10:00:00+08:00','2026-10-14 11:00',true],
]);
it('does not invent a timestamp to stop timing for a legacy terminal transaction',function(){
 useSyntheticArtaCountingPolicy();$policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';$this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>'2026-10-13T10:00:00+08:00','evidence'=>'Synthetic receiving ledger entry 123','revision'=>0],$h)->assertOk();$this->getJson($timing,$h)->assertOk();
 $saved=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$saved['requestStatus']='Cancelled';$saved['requestStatusHistory'][]=['from'=>'Pending','to'=>'Cancelled','by'=>'Queue Fixture','reason'=>'Legacy cancellation'];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($saved)]);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','review_required')->assertJsonPath('artaTiming.completedAt',null)->assertJsonPath('artaTiming.terminalStatus','Cancelled')->assertJsonPath('artaTiming.terminalAt',null)->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
});
it('derives a deadline from accepted physical receipts and flags later disputed evidence',function(){
 useSyntheticArtaCountingPolicy();
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['walkinRequirements']=['Identity document'];$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Identity document','checked'=>true,'physicalReceipt'=>true],$h)->assertOk();
 $stored=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload');
 expect($stored)->not->toBeNull()->and(json_decode(\Illuminate\Support\Facades\Crypt::decryptString($stored),true)['originalDeadline']['result']['deadline'])->toBe('2026-10-13T17:00:00+08:00');
 $calendar['artaCalendars'][0]['weekly'][2]['end']='15:00';DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 $this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Identity document','checked'=>false],$h)->assertOk();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','review_required')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
});
it('preserves identity assignment receipt and transfer history across an integrated walk-in workflow',function($integrated){
 config(['services.appointment_lifecycle_integration'=>$integrated]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$receipt='/api/receipt-evidence/queue/'.$q['id'];$path='/api/queue/'.$q['id'];
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$h)->assertOk()->assertJsonPath('transaction.assignedId','queue-fixture-admin');
 $this->postJson($receipt,['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Original receipt ledger 123','revision'=>0],$h)->assertOk();
 $transfer=$this->patchJson($path,['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct visitor request','transferRevision'=>0],$h)->assertOk()->json('queue');
 expect($transfer['assignmentKey'])->toBe($q['assignmentKey'])->and($transfer['receivedAt'])->toBe($q['receivedAt'])->and($transfer['artaTransferHistory'][0]['fromRequirementsSnapshot'])->toBe($q['requirementsSnapshot']);
 $this->postJson($receipt,['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Destination receipt ledger 456','revision'=>1,'transferRevision'=>1],$h)->assertOk();
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 $completion=['status'=>'Completed'];if($integrated)$completion+=['serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true];
 $this->patchJson($path,$completion,$h)->assertOk();$record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();expect($record)->not->toBeNull();
 $t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);expect($t['assignmentKey'])->toBe($q['assignmentKey'])->and($t['receivedAt'])->toBe($q['receivedAt'])->and($t['transferRevision'])->toBe(1)->and($t['requirementsSnapshot'])->toBe($transfer['requirementsSnapshot'])->and(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('staff_id'))->toBe('queue-fixture-admin');
 $this->getJson('/api/receipt-evidence/transaction/'.$record->id,$h)->assertOk()->assertJsonCount(2,'history')->assertJsonPath('history.0.evidence','Original receipt ledger 123')->assertJsonPath('history.1.evidence','Destination receipt ledger 456');
 expect(DB::table('system_audit')->where('action','Recorded complete requirements receipt')->count())->toBe(2);
 if($integrated)expect(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('Completed');
})->with([false,true]);
it('stores private canonical walk-in receipt evidence before and after service record creation',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$url='/api/receipt-evidence/queue/'.$q['id'];
 expect(DB::table('shared_transactions')->count())->toBe(0);
 $input=['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Counter receipt ledger 123','revision'=>0];
 $this->postJson($url,$input)->assertUnauthorized();$this->postJson($url,$input,$h)->assertOk()->assertJsonPath('revision',1);
 $stored=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->first();expect($stored->staff_id)->toBeNull()->and($stored->receipt_evidence_payload)->not->toContain('Counter receipt ledger');
 $this->postJson($url,$input,$h)->assertConflict();$input['revision']=1;$this->postJson($url,$input,$h)->assertConflict();
 $this->getJson($url,$h)->assertOk()->assertJsonPath('history.0.evidence','Counter receipt ledger 123');
 $path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);$this->patchJson($path,['status'=>'Completed'],$h)->assertOk();
 $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();expect($record)->not->toBeNull();
 $this->getJson('/api/receipt-evidence/transaction/'.$record->id,$h)->assertOk()->assertJsonPath('history.0.evidence','Counter receipt ledger 123');
 expect(DB::table('system_audit')->where('action','Recorded complete requirements receipt')->count())->toBe(1);
});
it('requires a verified payment policy and protects confidential queue receipt evidence',function(){
 config(['services.appointment_lifecycle_integration'=>true]);
 $catalog=DB::table('service_catalog')->where('key','good_moral')->first();$service=json_decode($catalog->payload,true);
 $service['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'required','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];
 DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$url='/api/receipt-evidence/queue/'.$q['id'];
 $data=['kind'=>'payment','eventAt'=>now()->toIso8601String(),'evidence'=>'Official payment receipt 987','revision'=>0];
 $this->postJson($url,$data,$h)->assertOk();$this->getJson($url,$h)->assertOk()->assertJsonPath('history.0.kind','payment');
 $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$stored['serviceKey']='incident_report';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($stored)]);
 $this->getJson($url,$h)->assertForbidden();
 $this->postJson($url.'/reconcile',['revision'=>1],$h)->assertForbidden();
});
it('does not overwrite legacy service-record evidence',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();
 $record=['id'=>'Tlegacy-receipt','service'=>'good_moral','assignmentKey'=>$q['assignmentKey'],'artaEvidenceHistory'=>[['kind'=>'requirements','eventAt'=>'2026-10-13T01:00:00Z','evidence'=>'Legacy ledger reference']]];
 DB::table('shared_transactions')->insert(['id'=>$record['id'],'queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($record)),'created_at'=>now(),'updated_at'=>now()]);
 $this->getJson('/api/receipt-evidence/queue/'.$q['id'],$h)->assertOk()->assertJsonPath('legacyPending',true);
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'New ledger reference','revision'=>0],$h)->assertConflict();
 expect(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->exists())->toBeFalse();
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'].'/reconcile',['revision'=>0],$h)->assertOk()->assertJsonPath('added',1);
 $this->getJson('/api/receipt-evidence/transaction/'.$record['id'],$h)->assertOk()->assertJsonPath('history.0.evidence','Legacy ledger reference')->assertJsonPath('history.0.unverified',true);
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'].'/reconcile',['revision'=>1],$h)->assertOk()->assertJsonPath('added',0);
});
it('reconciles matching and conflicting legacy evidence without selecting a value',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$url='/api/receipt-evidence/queue/'.$q['id'];
 $input=['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Counter receipt ledger 123','revision'=>0];$this->postJson($url,$input,$h)->assertOk();
 $canonical=$this->getJson($url,$h)->json('history.0');$legacy=$canonical;unset($legacy['reference'],$legacy['requirementsSnapshot']);$different=$legacy;$different['evidence']='Different receipt ledger 456';
 $record=['id'=>'Tlegacy-conflict','service'=>'good_moral','assignmentKey'=>$q['assignmentKey'],'artaEvidenceHistory'=>[$legacy,$different]];
 DB::table('shared_transactions')->insert(['id'=>$record['id'],'queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($record)),'created_at'=>now(),'updated_at'=>now()]);
 $this->postJson($url.'/reconcile',['revision'=>0],$h)->assertConflict();$this->postJson($url.'/reconcile',['revision'=>1],$h)->assertOk()->assertJsonPath('added',1)->assertJsonCount(1,'conflicts');
 $this->getJson($url,$h)->assertOk()->assertJsonCount(2,'history')->assertJsonPath('legacyPending',false)->assertJsonPath('history.1.evidence','Different receipt ledger 456');
 $this->postJson($url.'/reconcile',['revision'=>2],$h)->assertOk()->assertJsonPath('added',0);
});
it('preserves service-period evidence and reasoned corrections across a transfer',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$url='/api/receipt-evidence/queue/'.$q['id'];
 $input=['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Original service ledger 123','revision'=>0];$this->postJson($url,$input,$h)->assertOk();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct visitor request','transferRevision'=>0],$h)->assertOk();
 $input['revision']=1;$input['evidence']='Destination service ledger 456';$this->postJson($url,$input,$h)->assertConflict();$input['transferRevision']=1;$this->postJson($url,$input,$h)->assertOk();
 $input['revision']=2;$input['correctionOf']=1;$input['reason']='Correct receipt time';$input['evidence']='Corrected destination ledger 456';$this->postJson($url,$input,$h)->assertOk();
 $this->getJson($url,$h)->assertOk()->assertJsonCount(3,'history')->assertJsonPath('history.0.serviceKey','good_moral')->assertJsonPath('history.1.serviceKey','student_id')->assertJsonPath('history.2.correctionOf',1)->assertJsonPath('history.2.correctionReason','Correct receipt time');
});
it('uses the same evidence for a walk-in follow-up appointment',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Counter receiving ledger 111','revision'=>0],$h)->assertOk();
 $follow=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Return for further assessment','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 $this->getJson('/api/receipt-evidence/appointment/'.$follow['id'],$h)->assertOk()->assertJsonPath('history.0.evidence','Counter receiving ledger 111');
 expect(DB::table('personnel_assignments')->count())->toBe(1);
});
it('preserves the requirements applicable at walk-in receipt when the catalog changes',function(){
 $service=DB::table('service_catalog')->where('key','good_moral')->first();$catalog=json_decode($service->payload,true);$catalog['walkinRequirements']=['Identity document'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');expect($q['requirementsSnapshot']['requirements'])->toBe(['Identity document']);
 $catalog['walkinRequirements']=['Different document'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);$stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));expect($stored['requirementsSnapshot'])->toBe($q['requirementsSnapshot']);
});
it('exposes a derived receipt only after the required physical evidence is present',function(){
 $row=DB::table('service_catalog')->where('key','good_moral')->first();$catalog=json_decode($row->payload,true);$catalog['walkinRequirements']=['Identity document'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Identity document','checked'=>true,'physicalReceipt'=>true],$h)->assertOk();$this->patchJson($path,['status'=>'Completed'],$h)->assertOk();
 $record=collect($this->getJson('/api/service-records',$h)->assertOk()->json('transactions'))->firstWhere('queueId',$q['id']);expect($record['derivedRequirementsReceivedAt'])->not->toBeNull();
});

it('reports the lifecycle interface capability to authorized staff',function($enabled){
 config(['services.appointment_lifecycle_integration'=>$enabled]);$h=outcomeQueueHeaders();
 $this->getJson('/api/queue',$h)->assertOk()->assertJsonPath('lifecycleIntegration',$enabled);
 $this->getJson('/api/service-records',$h)->assertOk()->assertJsonPath('lifecycleIntegration',$enabled);
})->with([false,true]);

it('preserves walk-in identity and pending configuration on transfer',function($integrated){
 config(['services.appointment_lifecycle_integration'=>$integrated]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();assignOutcomeQueue($q);$path='/api/queue/'.$q['id'];
 $bad=['status'=>'Waiting','serviceKey'=>'student_id','transferRevision'=>0];$this->patchJson($path,$bad,$h)->assertUnprocessable();$bad['transferReason']='Correct visitor request';$bad['transferRevision']=4;$this->patchJson($path,$bad,$h)->assertConflict();
 $bad['transferRevision']=0;$result=$this->patchJson($path,$bad,$h)->assertOk()->json('queue');expect($result['visitId'])->toBe($q['visitId'])->and($result['receivedAt'])->toBe($q['receivedAt'])->and($result['assignmentKey'])->toBe($q['assignmentKey'])->and($result['requestStatus'])->toBe($q['requestStatus'])->and($result['artaTransferHistory'][0]['fromRequirementsSnapshot'])->toBe($q['requirementsSnapshot'])->and($result['artaTransferHistory'][0]['toRequirementsSnapshot'])->toBe($result['requirementsSnapshot'])->and($result['artaTransferHistory'][0]['type'])->toBe('unclassified')->and($result['artaTransferHistory'][0]['periodPolicy'])->toBe('requires_policy_confirmation')->and($result['artaTransferHistory'][0]['actorId'])->toBe('queue-fixture-admin')->and(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('staff_id'))->toBe('queue-fixture-admin');
})->with([false,true]);
it('rejects a transfer when the stored lifecycle conflicts with the visit',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');\App\Support\TransactionLifecycleService::create($q['assignmentKey'],$q['visitId']);DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->update(['status'=>'Under Review']);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct visitor request','transferRevision'=>0],outcomeQueueHeaders())->assertConflict();expect(\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['serviceKey'])->toBe('good_moral');
});

it('keeps queue call skip start and completion independent of transaction status',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Pending');
 $this->patchJson($path,['status'=>'Skipped'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Pending');
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Pending');
 $this->patchJson($path,['status'=>'Serving'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Pending');$this->checkQueueRequirements($q['id'],$h);
 $this->patchJson($path,['status'=>'Completed'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Pending');
 $t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('queue_id',$q['id'])->value('payload')),true);
 expect($t['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('persists explicit service outcomes atomically and treats a retry as a no-op',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Under Review'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Under Review');
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Under Review'],$h)->assertOk();
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Approved');$this->checkQueueRequirements($q['id'],$h);
 $data=['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true];$this->patchJson($path,$data,$h)->assertOk();$this->patchJson($path,$data,$h)->assertOk();
 $t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('queue_id',$q['id'])->value('payload')),true);$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($t['requestStatus'])->toBe('Completed')->and($t['serviceFulfilledAt'])->not->toBeEmpty()->and($t['serviceFulfilledBy'])->toBe('queue-fixture-admin')->and($t['assignmentKey'])->toBe($q['assignmentKey'])->and($t['receivedAt'])->toBe($q['receivedAt'])->and($t['artaSnapshot'])->toEqual($q['artaSnapshot'])->and($life->reference)->toBe($q['visitId'])->and(count(json_decode($life->history,true)))->toBe(3)->and(DB::table('shared_transactions')->where('queue_id',$q['id'])->count())->toBe(1);
});
it('rejects completion without fulfillment and refuses unready document release',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'In Progress'],$h)->assertOk();
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Completed'],$h)->assertUnprocessable();
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Ready for Release'],$h)->assertConflict();
 $this->checkQueueRequirements($q['id'],$h);$this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true,'documentPreparation'=>true],$h)->assertConflict();
 expect(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('In Progress');
});
it('rejects invalid and unauthorized service outcomes and requires disapproval reason',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible'],$h)->assertForbidden();assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Ready for Release'],$h)->assertConflict();
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved'],$h)->assertUnprocessable();
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Declined');
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();$history=json_decode($life->history,true);
 expect($life->status)->toBe('Declined')->and($history[0]['actorId'])->toBe('queue-fixture-admin')->and($history[0]['reason'])->toBe('Request is ineligible')->and($history[0]['at'])->not->toBeEmpty();
 $notice=DB::table('notification_outbox')->where('kind','service-disapproved')->first();$message=\App\Support\PrivateNotification::read($notice);
 expect($notice->status)->toBe('pending')->and($notice->actor_id)->toBe('queue-fixture-admin')->and($message['body'])->toContain($q['visitId'])->toContain($q['serviceLabel'])->toContain('Request is ineligible')->toContain('Queue Fixture (Admin)')->toContain('Decision date and time:');
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible'],$h)->assertOk();expect(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(1);
 $this->patchJson($path,['status'=>'Cancelled','scope'=>'queue'],$h)->assertOk();expect(DB::table('notification_outbox')->where('kind','service-disapproved')->value('status'))->toBe('pending');
});
it('rolls back queue disapproval and its notice when the queue write fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 DB::statement("CREATE TRIGGER fail_disapproval_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible'],$h)->assertStatus(500);
 expect(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(0)->and(DB::table('transaction_lifecycles')->count())->toBe(0)->and(\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['requestStatus'])->toBe('Pending');
});
it('allows an authorized Admin to record directly fulfilled service without changing assignment',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'other','staff_name'=>'Other','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$h)->assertOk()->assertJsonPath('queue.requestStatus','Completed');
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();$history=json_decode($life->history,true);
 expect($history)->toHaveCount(1)->and($history[0]['from'])->toBe('Pending')->and($history[0]['actorId'])->toBe('queue-fixture-admin')->and($life->reference)->toBe($q['visitId'])->and(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('staff_id'))->toBe('other');
});
it('requires confidential access for an explicit service outcome',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();assignOutcomeQueue($q);
 $row=DB::table('queues')->where('id',$q['id'])->first();$payload=\App\Support\QueueData::read($row->portal_payload);$payload['serviceKey']='concern';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($payload)]);
 $path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Under Review'],$h)->assertForbidden();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('rolls back queue outcome lifecycle and service record on a failed record write',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 DB::statement("CREATE TRIGGER fail_outcome_record BEFORE INSERT ON shared_transactions BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Under Review'],$h)->assertStatus(500);
 $row=DB::table('queues')->where('id',$q['id'])->first();$saved=\App\Support\QueueData::read($row->portal_payload);
 expect($row->status)->toBe('Serving')->and($saved['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0)->and(DB::table('shared_transactions')->count())->toBe(0);
});
it('rolls back an outcome and created service record if the queue write fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 DB::statement("CREATE TRIGGER fail_outcome_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture queue write failure'); END");
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Under Review'],$h)->assertStatus(500);
 expect(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Serving')->and(DB::table('transaction_lifecycles')->count())->toBe(0)->and(DB::table('shared_transactions')->count())->toBe(0);
});
it('keeps explicit queue service outcomes disabled by default',function(){
 expect(config('services.appointment_lifecycle_integration'))->toBeFalse();$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Under Review'],$h)->assertStatus(503);
 expect(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Called');
});
it('records hard-copy receipt and verification on the original follow-up lifecycle',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $labels=array_column(\App\Support\QueueData::requirements($q)['items'],'label');expect($labels)->not->toBeEmpty();
 $this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>$labels[0],'checked'=>false],$h)->assertOk()->assertJsonPath('queue.requestStatus','Awaiting Compliance');
 $a=$this->postJson($path.'/follow-up',['reason'=>'Bring missing documents','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 expect($a['requestReference'])->toBe($q['visitId'])->and($a['assignmentKey'])->toBe($q['assignmentKey']);
 $this->postJson($path.'/follow-up',['reason'=>'Bring missing documents','returnMode'=>'appointment'],$h)->assertConflict();
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>$a['revision']],$h)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));
 $h=outcomeQueueHeaders();
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',[],$h)->assertOk()->assertJsonPath('queue.requestStatus','Awaiting Compliance');
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));expect($queue['requirementsHistory'])->not->toBeEmpty();
 foreach($labels as $label)$this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>$label,'checked'=>true,'physicalReceipt'=>true],$h)->assertOk();
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($queue['requestStatus'])->toBe('Under Review')->and($queue['requirementsVerification']['complete'])->toBeTrue()->and($queue['requirementChecks'][0]['physicalReceivedAt'])->not->toBeEmpty()->and($queue['receivedAt'])->toBe($q['receivedAt'])->and($life->reference)->toBe($q['visitId'])->and(count(json_decode($life->history,true)))->toBe(2)->and(DB::table('shared_transactions')->count())->toBe(0);
});
it('rolls back counter verification and missing-requirement writes on failure',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$label=\App\Support\QueueData::requirements($q)['items'][0]['label'];$d=['serviceKey'=>'good_moral','requirement'=>$label,'checked'=>false];
 DB::statement("CREATE TRIGGER fail_requirement_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->patchJson($path.'/requirements',$d,$h)->assertStatus(500);expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('requires unlocked confidential access to verify physical requirements',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$d=walkInData();$d['serviceKey']='concern';$d['serviceLabel']='Concern';$q=$this->verifiedPostJson('/api/visits',$d)->assertCreated()->json('queue');$h=outcomeQueueHeaders();assignOutcomeQueue($q);$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $items=\App\Support\QueueData::requirements($q)['items'];if(!$items){$catalog=json_decode(DB::table('service_catalog')->where('key','concern')->value('payload'),true);$catalog['walkinRequirements']=['Identification'];DB::table('service_catalog')->where('key','concern')->update(['payload'=>json_encode($catalog)]);$items=\App\Support\QueueData::requirements($q)['items'];}
 $request=['serviceKey'=>'concern','requirement'=>$items[0]['label'],'checked'=>true,'physicalReceipt'=>true];$this->patchJson($path.'/requirements',$request,$h)->assertForbidden();
 DB::table('confidential_cases')->insert(['id'=>'queue:'.$q['id'],'code'=>$q['visitId'],'assigned_admin_id'=>'queue-fixture-admin','created_at'=>now(),'updated_at'=>now()]);\Illuminate\Support\Facades\Cache::put('conf-unlock:queue-fixture-admin:queue:'.$q['id'].':view',true,300);
 $this->patchJson($path.'/requirements',$request,$h)->assertOk();
});
it('keeps the lifecycle when a requirements follow-up is rescheduled and cancelled',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();assignOutcomeQueue($q);$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$label=\App\Support\QueueData::requirements($q)['items'][0]['label'];
 $this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>$label,'checked'=>false],$h)->assertOk();
 $a=$this->postJson($path.'/follow-up',['reason'=>'Bring missing documents','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 $a=$this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>$a['revision']],$h)->assertOk()->json('appointment');
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'appointment'],$h)->assertOk();$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($life->status)->toBe('Awaiting Compliance')->and($life->reference)->toBe($q['visitId'])->and(count(json_decode($life->history,true)))->toBe(1)->and(DB::table('shared_appointments')->where('queue_id',$q['id'])->count())->toBe(1);
});

it('rejects new walk-ins without verification of the same email',function(){
    $this->postJson('/api/visits',walkInData())->assertUnauthorized();
    $this->postJson('/api/visits',walkInData(),['X-Visitor-Token'=>\App\Support\VisitorAccess::token('wrong@iskolarngbayan.pup.edu.ph')])->assertForbidden();
});

it('shares a started visit with the Admin Queue and updates the visitor ticket', function () {
    $q = $this->verifiedPostJson('/api/visits', walkInData())->assertCreated()->json('queue');
    expect($q['status'])->toBe('Waiting');
    $admin = DB::table('staff_users')->where('username', 'queue.fixture')->first();
    $headers = ['Authorization' => 'Bearer '.StaffAuth::token($admin)];
    $this->getJson('/api/queue', $headers)->assertOk()->assertJsonFragment(['visitId' => $q['visitId']]);
    $this->patchJson('/api/queue/'.$q['id'], ['status' => 'Called', 'calledAt' => now()->toIso8601String()], $headers)->assertOk();
    $this->getJson('/api/visits/'.$q['visitId'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token('queue.test@iskolarngbayan.pup.edu.ph')])->assertOk()->assertJsonPath('queue.status', 'Called')->assertJsonMissingPath('queue.assignedAdminId');
    $this->patchJson('/api/queue/'.$q['id'], ['status' => 'Serving'], $headers)->assertOk();
    $this->patchJson('/api/queue/'.$q['id'], ['status'=>'Serving'], $headers)->assertOk();
    $this->checkQueueRequirements($q['id'],$headers);
    $this->patchJson('/api/queue/'.$q['id'], ['status' => 'Completed'], $headers)->assertOk();
    $this->getJson('/api/visits/'.$q['visitId'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token('queue.test@iskolarngbayan.pup.edu.ph')])->assertJsonPath('queue.status', 'Completed');
});

it('allocates unique queue numbers and synchronizes visitor cancellation', function () {
    $a = $this->verifiedPostJson('/api/visits', walkInData())->assertCreated()->json('queue');
    $b = $this->verifiedPostJson('/api/visits', array_replace(walkInData(), ['email'=>'second@iskolarngbayan.pup.edu.ph']))->assertCreated()->json('queue');
    expect($a['number'])->not->toBe($b['number']);
    $this->postJson('/api/visits/'.$a['visitId'].'/cancel',[],['X-Visitor-Token'=>\App\Support\VisitorAccess::token('queue.test@iskolarngbayan.pup.edu.ph')])->assertOk()->assertJsonPath('queue.status', 'Cancelled');
    expect(DB::table('queues')->where('id', $a['id'])->value('status'))->toBe('Cancelled');
});

it('reports the current queue status on the public board even if the stored payload is stale', function () {
    $q = $this->verifiedPostJson('/api/visits', walkInData())->assertCreated()->json('queue');
    $payload = \App\Support\QueueData::read(DB::table('queues')->where('id', $q['id'])->value('portal_payload'));
    $payload['status'] = 'Called';
    DB::table('queues')->where('id', $q['id'])->update(['portal_payload' => \App\Support\QueueData::write($payload)]);
    $this->getJson('/api/public-queue')->assertOk()->assertJsonFragment(['id' => $q['id'], 'status' => 'Waiting']);
});

it('protects queue details and modifications from unauthenticated visitors', function () {
    $this->getJson('/api/queue')->assertUnauthorized();
    $this->patchJson('/api/queue/unknown', ['status' => 'Completed'])->assertUnauthorized();
    $this->verifiedPostJson('/api/visits', [])->assertUnprocessable();
});

it('uses a valid verified email when the visit token is expired or invalid', function () {
    $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
    $url='/api/visits/'.$q['visitId'];
    $expired=\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['purpose'=>'visit','visitId'=>$q['visitId'],'expires'=>time()-1]));
    $valid=\App\Support\VisitorAccess::token('queue.test@iskolarngbayan.pup.edu.ph');
    $this->getJson($url,['X-Visit-Token'=>$expired,'X-Visitor-Token'=>$valid])->assertOk()->assertJsonPath('queue.id',$q['id']);
    $this->getJson($url,['X-Visit-Token'=>'invalid','X-Visitor-Token'=>$valid])->assertOk()->assertJsonPath('queue.id',$q['id']);
    $this->getJson($url,['X-Visit-Token'=>$expired])->assertUnauthorized();
    $this->getJson($url,['X-Visit-Token'=>$expired,'X-Visitor-Token'=>\App\Support\VisitorAccess::token('other@iskolarngbayan.pup.edu.ph')])->assertForbidden();
    $this->getJson($url,['X-Visit-Token'=>$expired,'X-Visitor-Token'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['purpose'=>'visitor','email'=>'queue.test@iskolarngbayan.pup.edu.ph','expires'=>time()-1]))])->assertUnauthorized();
});

it('returns the existing active walk-in instead of creating another', function () {
    $first=$this->verifiedPostJson('/api/visits',walkInData()+['possibleDuplicate'=>true])->assertCreated()->json('queue');
    expect($first['possibleDuplicate'])->toBeFalse();
    $this->verifiedPostJson('/api/visits',walkInData()+['possibleDuplicate'=>false])->assertOk()->assertJsonPath('existing',true)->assertJsonPath('queue.id',$first['id']);
    expect(DB::table('queues')->count())->toBe(1);
    $this->getJson('/api/visits/active',['X-Visitor-Token'=>\App\Support\VisitorAccess::token('queue.test@iskolarngbayan.pup.edu.ph')])->assertOk()->assertJsonPath('queue.id',$first['id']);
    $this->getJson('/api/visits/active',['X-Visitor-Token'=>\App\Support\VisitorAccess::token('other@iskolarngbayan.pup.edu.ph')])->assertOk()->assertJsonPath('queue',null);
    $this->getJson('/api/visits/active')->assertUnauthorized();
});

it('does not flag completed visits as active duplicates', function () {
    $first=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
    $first['status']='Completed';$first['feedback']=['rating'=>5,'submittedAt'=>now()->toIso8601String()];
    DB::table('queues')->where('id',$first['id'])->update(['status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($first)]);
    $this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->assertJsonPath('queue.possibleDuplicate',false);
});

function servingChecklistVisit($test): array
{
    $service=DB::table('service_catalog')->where('key','good_moral')->first();
    $payload=json_decode($service->payload,true);$payload['requirements']=['Clearance','Student ID'];
    DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($payload)]);
    $q=$test->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
    $admin=DB::table('staff_users')->where('username','queue.fixture')->first();
    $headers=['Authorization'=>'Bearer '.StaffAuth::token($admin)];
    $test->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$headers)->assertOk();
    $test->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$headers)->assertOk();
    return [$q,$headers];
}

it('saves requirement checks per visit and preserves independent items across reloads',function(){
    [$q,$headers]=servingChecklistVisit($this);
    $other=$this->verifiedPostJson('/api/visits',array_replace(walkInData(),['email'=>'other@iskolarngbayan.pup.edu.ph']))->assertCreated()->json('queue');
    $url='/api/queue/'.$q['id'].'/requirements';
    foreach(['Clearance','Student ID'] as $label)$this->patchJson($url,['serviceKey'=>'good_moral','requirement'=>$label,'checked'=>true],$headers)->assertOk();
    $this->patchJson($url,['serviceKey'=>'good_moral','requirement'=>'Clearance','checked'=>false],$headers)->assertOk();
    $this->getJson('/api/queue',$headers)->assertOk();
    $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
    expect($stored['requirementChecks'][0]['checked'])->toBeFalse()->and($stored['requirementChecks'][1]['checked'])->toBeTrue();
    $untouched=\App\Support\QueueData::read(DB::table('queues')->where('id',$other['id'])->value('portal_payload'));
    expect($untouched)->not->toHaveKey('requirementChecks');
    expect(DB::table('system_audit')->where('action','Requirement checklist updated')->count())->toBe(3);
    $this->patchJson($url,['serviceKey'=>'good_moral','requirement'=>'Student ID','checked'=>true],$headers)->assertOk();
    expect(DB::table('system_audit')->where('action','Requirement checklist updated')->count())->toBe(3);
});

it('rejects visitor and other staff checklist edits',function(){
    [$q,$headers]=servingChecklistVisit($this);$url='/api/queue/'.$q['id'].'/requirements';
    $data=['serviceKey'=>'good_moral','requirement'=>'Clearance','checked'=>true];
    $this->patchJson($url,$data)->assertUnauthorized();
    $admin=(array)DB::table('staff_users')->where('username','queue.fixture')->first();$admin['id']='checklist-other';$admin['username']='checklist.other';$admin['email']=null;
    DB::table('staff_users')->insert($admin);$other=DB::table('staff_users')->where('id','checklist-other')->first();
    $this->patchJson($url,$data,['Authorization'=>'Bearer '.StaffAuth::token($other)])->assertForbidden();
    DB::table('staff_users')->where('id','checklist-other')->update(['role'=>'SUPER_ADMIN']);
    $other=DB::table('staff_users')->where('id','checklist-other')->first();
    $this->patchJson($url,$data,['Authorization'=>'Bearer '.StaffAuth::token($other)])->assertForbidden();
});

it('validates checklist entries against the current service and refuses ended visits',function(){
    [$q,$headers]=servingChecklistVisit($this);$url='/api/queue/'.$q['id'].'/requirements';
    $this->patchJson($url,['serviceKey'=>'wrong-service','requirement'=>'Clearance','checked'=>true],$headers)->assertConflict();
    $this->patchJson($url,['serviceKey'=>'good_moral','requirement'=>'Invented requirement','checked'=>true],$headers)->assertUnprocessable();
    $this->patchJson($url,['serviceKey'=>'good_moral','requirement'=>'Clearance','checked'=>'invalid'],$headers)->assertUnprocessable();
    $this->patchJson($url,['serviceKey'=>'good_moral','requirement'=>'Clearance','checked'=>true],$headers)->assertOk();
    $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$headers)->assertConflict();
    $this->checkQueueRequirements($q['id'],$headers);
    $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$headers)->assertOk();
    $this->patchJson($url,['serviceKey'=>'good_moral','requirement'=>'Clearance','checked'=>false],$headers)->assertConflict();
    $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
    expect($stored['requirementChecks'][0]['checked'])->toBeTrue();
});

it('allows the serving Admin to check requirements for a confidential walk-in without general confidential access',function(){
    [$q,$headers]=servingChecklistVisit($this);
    $service=DB::table('service_catalog')->where('key','good_moral')->first();$payload=json_decode($service->payload,true);$payload['confidential']=true;
    DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($payload)]);
    DB::table('staff_users')->where('username','queue.fixture')->update(['confidential_access'=>false]);
    $this->patchJson('/api/queue/'.$q['id'].'/requirements',['serviceKey'=>'good_moral','requirement'=>'Clearance','checked'=>true],$headers)->assertOk()->assertJsonPath('queue.requirementChecks.0.checked',true);
});

it('saves checklist items on existing queue tables without an updated timestamp column',function(){
    [$q,$headers]=servingChecklistVisit($this);
    \Illuminate\Support\Facades\Schema::table('queues',function(\Illuminate\Database\Schema\Blueprint $table){$table->dropColumn('updated_at');});
    try {
        $this->patchJson('/api/queue/'.$q['id'].'/requirements',['serviceKey'=>'good_moral','requirement'=>'Clearance','checked'=>true],$headers)
            ->assertOk()->assertJsonPath('queue.requirementChecks.0.checked',true);
        $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
        expect($stored['requirementChecks'][0]['requirement'])->toBe('Clearance');
    } finally {
        \Illuminate\Support\Facades\Schema::table('queues',function(\Illuminate\Database\Schema\Blueprint $table){$table->timestamp('updated_at')->nullable();});
    }
});

it('counts only accepted uploads matched to distinct requirements of the linked appointment service',function(){
    [$q,$headers]=servingChecklistVisit($this);
    $files=[['name'=>'clearance.pdf','review'=>['status'=>'Accepted','requirement'=>'Clearance','serviceKey'=>'good_moral']],['name'=>'duplicate.pdf','review'=>['status'=>'Accepted','requirement'=>'Clearance','serviceKey'=>'good_moral']],['name'=>'id.pdf','review'=>['status'=>'Pending review','requirement'=>'Student ID']],['name'=>'unmatched.pdf','review'=>['status'=>'Accepted']]];
    DB::table('shared_appointments')->insert(['id'=>'checklist-appointment','visit_id'=>'APT-CHECKLIST','email'=>\App\Support\EmailIndex::key('queue.test@iskolarngbayan.pup.edu.ph'),'service_key'=>'good_moral','status'=>'Checked-in','date'=>'2026-10-13','time'=>'10:00','queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['attachments'=>$files,'createdAt'=>now()->toIso8601String(),'service'=>'Good Moral Character','serviceKey'=>'good_moral','name'=>'Queue Test','type'=>'Student','email'=>'queue.test@iskolarngbayan.pup.edu.ph'])),'created_at'=>now(),'updated_at'=>now()]);
    $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$stored['appointmentId']='checklist-appointment';$stored['source']='Appointment';
    DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($stored)]);
    $readiness=\App\Support\QueueData::requirements($stored);
    expect($readiness['checked'])->toBe(1)->and($readiness['ready'])->toBeFalse()->and($readiness['items'][0]['source'])->toBe('upload');
    $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$headers)->assertConflict();
    expect(DB::table('shared_transactions')->count())->toBe(0);
    DB::table('shared_appointments')->where('id','checklist-appointment')->update(['service_key'=>'another-service']);
    expect(\App\Support\QueueData::requirements($stored)['checked'])->toBe(0);
    DB::table('shared_appointments')->where('id','checklist-appointment')->update(['service_key'=>'good_moral']);
    $this->patchJson('/api/queue/'.$q['id'].'/requirements',['serviceKey'=>'good_moral','requirement'=>'Student ID','checked'=>true],$headers)->assertOk()->assertJsonPath('queue.requirementReadiness.ready',true);
    $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$headers)->assertOk();
    expect(DB::table('shared_transactions')->count())->toBe(1);
});
it('retains the original ARTA snapshot and receipt time when a service changes before completion',function(){
 $row=DB::table('service_catalog')->where('key','good_moral')->first();$service=json_decode($row->payload,true);
 $service['arta']=['classification'=>'Simple','processingTime'=>2,'processingUnit'=>'Working Days','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];
 DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
 expect($q['artaSnapshot']['classification'])->toBe('Simple');
 $service['arta']['classification']='Complex';$service['arta']['processingTime']=5;
 DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $h=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('username','queue.fixture')->first())];
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$h)->assertOk();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$h)->assertOk();
 $this->checkQueueRequirements($q['id'],$h);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$h)->assertOk();
 $record=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('queue_id',$q['id'])->value('payload')),true);
 expect($record['artaSnapshot']['classification'])->toBe('Simple')->and($record['artaSnapshot']['processingTime'])->toBe(2)->and($record['receivedAt'])->toBe($q['receivedAt'])->and($record['requirementsVerification']['ready'])->toBeTrue();
});
it('retains a walk-in assignment when a follow-up appointment is created',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
 $h=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('username','queue.fixture')->first())];
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$h)->assertOk();
 $this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Bring missing documents','returnMode'=>'appointment'],$h)->assertOk();
 $a=DB::table('shared_appointments')->where('queue_id',$q['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($a->payload),true);
 expect($payload['assignmentKey'])->toBe('queue:'.$q['id']);
 $items=$this->getJson('/api/personnel-assignments',$h)->assertOk()->json('transactions');
 expect(collect($items)->firstWhere('key','queue:'.$q['id'])['assignedId'])->toBe('queue-fixture-admin');
});
it('keeps the service request open when the walk-in queue session completes',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
 $h=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('username','queue.fixture')->first())];
 $path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 $this->patchJson($path,['status'=>'Completed'],$h)->assertOk();
 $record=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('queue_id',$q['id'])->value('payload')),true);
 expect($record['status'])->toBe('Completed')->and($record['requestStatus'])->toBe('Pending');
});
it('cancels a walk-in queue entry without cancelling the service request',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
 $h=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];
 $this->postJson('/api/visits/'.$q['visitId'].'/cancel',['scope'=>'queue'],$h)->assertOk()->assertJsonPath('queue.status','Cancelled')->assertJsonPath('queue.requestStatus','Pending');
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('allows the verified walk-in client to cancel the service transaction',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];
 $this->postJson('/api/visits/'.$q['visitId'].'/cancel',['scope'=>'transaction','reason'=>'No longer needed'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Cancelled');
 $row=DB::table('queues')->where('id',$q['id'])->first();$saved=\App\Support\QueueData::read($row->portal_payload);$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($life->status)->toBe('Cancelled')->and($life->reference)->toBe($q['visitId'])->and($saved['receivedAt'])->toBe($q['receivedAt'])->and($saved['artaSnapshot'])->toEqual($q['artaSnapshot']);
});
it('allows staff to cancel the whole walk-in transaction and records the actor',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('username','queue.fixture')->first())];
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','scope'=>'transaction','closureReason'=>'Visitor requested cancellation'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Cancelled');
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();$event=json_decode($life->history,true)[0];expect($life->status)->toBe('Cancelled')->and($event['actorId'])->toBe('queue-fixture-admin')->and($event['reason'])->toBe('Visitor requested cancellation');
});
it('rejects unauthorized and terminal walk-in service cancellation',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$path='/api/visits/'.$q['visitId'].'/cancel';
 $this->postJson($path,['scope'=>'transaction'])->assertUnauthorized();$this->postJson($path,['scope'=>'transaction'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $row=DB::table('queues')->where('id',$q['id'])->first();$payload=\App\Support\QueueData::read($row->portal_payload);$payload['requestStatus']='Completed';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($payload)]);
 $this->postJson($path,['scope'=>'transaction'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])])->assertConflict();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('rolls back lifecycle cancellation if the queue write fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];
 DB::statement("CREATE TRIGGER fail_queue_cancel BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
 $this->postJson('/api/visits/'.$q['visitId'].'/cancel',['scope'=>'transaction'],$h)->assertStatus(500);DB::statement('DROP TRIGGER fail_queue_cancel');
 $row=DB::table('queues')->where('id',$q['id'])->first();$saved=\App\Support\QueueData::read($row->portal_payload);
 expect($row->status)->toBe('Waiting')->and($saved['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('retains the original walk-in reference and assignment identity when cancelling a follow-up transaction',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('username','queue.fixture')->first())];
 $a=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Bring missing documents','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'transaction','reason'=>'Client requested cancellation'],$h)->assertOk();
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();$queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
 expect($life->status)->toBe('Cancelled')->and($life->reference)->toBe($q['visitId'])->and($queue['requestStatus'])->toBe('Cancelled')->and($queue['receivedAt'])->toBe($q['receivedAt'])->and($queue['artaSnapshot'])->toEqual($q['artaSnapshot']);
});
it('requires assigned confidential access before staff cancel a confidential transaction',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$data=walkInData();$data['serviceKey']='concern';$data['serviceLabel']='Concern';
 $q=$this->verifiedPostJson('/api/visits',$data)->assertCreated()->json('queue');$h=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('username','queue.fixture')->first())];
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','scope'=>'transaction','closureReason'=>'Client requested cancellation'],$h)->assertForbidden();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0)->and(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Waiting');
});

/** Synthetic records under the registered office operational policy used in production (not institutional data). */
function useOperationalArtaPolicyFixture(string $serviceKey,int $workingDays): void {
 config(['services.arta_counting_policy_version'=>'office-calendar-operational-v1','services.arta_local_mock_data'=>false]);
 $document=['documentTitle'=>'Synthetic test Charter','edition'=>'Test edition','effectiveDate'=>'2026-01-01','officialUrl'=>'https://example.test/charter.pdf','verifiedAt'=>'2026-01-02T08:00:00+08:00'];
 $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true)?:[];$settings['citizensCharter']=$document+['verified'=>true];
 if(DB::table('shared_system_settings')->where('id',1)->exists())DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings)]);else DB::table('shared_system_settings')->insert(['id'=>1,'payload'=>json_encode($settings)]);
 $catalog=json_decode(DB::table('service_catalog')->where('key',$serviceKey)->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingDuration'=>['workingDays'=>$workingDays,'hours'=>0,'minutes'=>0],'processingTime'=>$workingDays,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'standardsVerifiedAt'=>'2026-01-03T08:00:00+08:00','charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','charterDocumentSnapshot'=>$document];DB::table('service_catalog')->where('key',$serviceKey)->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'verificationSource'=>'official','timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
}

it('never counts cancelled or disapproved transactions as currently overdue',function($terminalStatus){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);
 DB::table('staff_users')->insert(['id'=>'terminal-overdue-head','username'=>'terminal.overdue.head','full_name'=>'Terminal Overdue Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$admin)->assertOk();
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 789','revision'=>0],$admin)->assertOk();
 $this->artisan('arta:monitor')->assertExitCode(0);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-15 10:00','Asia/Manila'));
 $head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','terminal-overdue-head')->first())];
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.state','overdue')->assertJsonPath('transactions.0.current',true);
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('currentCounts.overdue',1)->assertJsonPath('counts.overdue',1);
 // Cancel or disapprove after the deadline has passed.
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$queue['requestStatus']=$terminalStatus;$queue['requestStatusHistory'][]=['from'=>'Under Review','to'=>$terminalStatus,'by'=>'Synthetic test','at'=>now()->toIso8601String()];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);
 $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();if($record){$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);$data['requestStatus']=$terminalStatus;$data['requestStatusHistory'][]=['from'=>'Under Review','to'=>$terminalStatus,'by'=>'Synthetic test','at'=>now()->toIso8601String()];DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);}
 $before=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload');
 $this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('currentCounts.overdue',0)->assertJsonPath('currentCounts.due_today',0)->assertJsonPath('counts.overdue',0);
 $this->getJson('/api/arta-dashboard?timing=overdue',$head)->assertOk()->assertJsonPath('counts.total',0);
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.current',false)->assertJsonPath('transactions.0.timing.timingStopped',true);
 // The historical timing outcome stays in the report record instead of being erased.
 $this->postJson('/api/arta-report',['format'=>'preview'],$head)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.overdue',0)->assertJsonPath('records.0.timingStatus','overdue');
 expect(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload'))->not->toBeNull()->and($before)->not->toBeNull();
})->with(['Cancelled','Disapproved']);

it('excludes completed work from current overdue counts but keeps open records saved without a lifecycle status',function($case){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);
 DB::table('staff_users')->insert(['id'=>'completion-overdue-head','username'=>'terminal.overdue.head','full_name'=>'Completion Overdue Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$admin)->assertOk();
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 789','revision'=>0],$admin)->assertOk();
 $this->artisan('arta:monitor')->assertExitCode(0);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-15 10:00','Asia/Manila'));
 $head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','completion-overdue-head')->first())];
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.state','overdue')->assertJsonPath('transactions.0.current',true);
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('currentCounts.overdue',1)->assertJsonPath('counts.overdue',1);
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
 if($case==='completed'){$queue['requestStatus']='Completed';$queue['serviceFulfilledAt']=now()->toIso8601String();}
 else unset($queue['requestStatus']);
 DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);
 $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();if($record){$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);if($case==='completed'){$data['requestStatus']='Completed';$data['serviceFulfilledAt']=now()->toIso8601String();}else unset($data['requestStatus']);DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);}
 $expected=$case==='completed'?0:1;
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('currentCounts.overdue',$expected);
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.current',$case!=='completed');
 if($case==='completed')$this->getJson('/api/arta-monitor',$head)->assertJsonPath('transactions.0.state','completed_beyond_deadline');
})->with(['completed','legacy-open']);

it('explains an unavailable visitor deadline with a fixed code and never sends staff reasons',function(){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();
 $visitor=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];
 // Before complete requirements are recorded: the period has not started.
 $before=$this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.processingDeadline.status','unavailable')->assertJsonPath('queue.processingDeadline.unavailableReason','not_started');
 expect($before->json('queue.processingDeadline'))->not->toHaveKey('reason');
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$admin)->assertOk();
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Private receipt ledger 4242','revision'=>0],$admin)->assertOk();
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.processingDeadline.status','calculated')->assertJsonPath('queue.processingDeadline.deadline','2026-10-13T17:00:00+08:00')
  ->assertJsonPath('queue.processingDeadline.deadlineBasis','office_operational_policy')->assertJsonPath('queue.processingDeadline.statutoryLimitAssessment.status','within_limit')->assertDontSee('Private receipt ledger 4242');
 // After cancellation the visitor sees that processing ended, not an internal reason.
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$queue['requestStatus']='Cancelled';$queue['requestStatusHistory'][]=['from'=>'Pending','to'=>'Cancelled','by'=>'Synthetic test','reason'=>'Private staff note 777','at'=>now()->toIso8601String()];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.processingDeadline.status','unavailable')->assertJsonPath('queue.processingDeadline.unavailableReason','ended')->assertDontSee('Private staff note 777')->assertDontSee('terminal transaction');
});
