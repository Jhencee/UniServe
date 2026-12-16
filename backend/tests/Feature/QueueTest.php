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
 configureIntakeCapacity();
});
afterEach(function(){\Carbon\CarbonImmutable::setTestNow();});


function walkInData(): array
{
    return ['visitorType' => 'Student', 'serviceKey' => 'good_moral', 'serviceLabel' => 'Good Moral',
        'name' => 'Queue Test', 'idNumber' => 'TEST-123', 'contact' => '09123456789', 'email' => 'queue.test@iskolarngbayan.pup.edu.ph'];
}

function outcomeQueueHeaders(): array {return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','queue-fixture-admin')->first())];}
function assignOutcomeQueue(array $q): void {DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'queue-fixture-admin','staff_name'=>'Queue Fixture','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);}
/** Written approval of the designated immediate supervisor, required for every disapproval (IRR Rule VII §4). */
function outcomeDisapprovalApproval(): array {DB::table('staff_users')->insertOrIgnore(['id'=>'outcome-supervisor','username'=>'outcome.supervisor','full_name'=>'Outcome Supervisor','role'=>'ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true,'arta_immediate_supervisor'=>true,'arta_authority_designation'=>'OSS Immediate Supervisor','arta_authority_reference'=>'Office order ref 2026-01']);return ['supervisorId'=>'outcome-supervisor','supervisorApprovalReference'=>'Signed approval memo 77'];}
it('registers a walk-in when the runtime iconv cannot transliterate (Wasmer production)',function(){
 simulateWasmerIconv();
 $data=walkInData();$data['name']='José Peña';
 // The ticket error is caught here, so the failure showed as a silently missing ticket email.
 $this->verifiedPostJson('/api/visits',$data)->assertCreated()->assertJsonPath('ticketEmailStatus','queued');
});
it('reports assigned dashboard transactions and excludes unreliable completions',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');assignOutcomeQueue($q);$admin=outcomeQueueHeaders();$this->getJson('/api/arta-dashboard')->assertUnauthorized();$this->getJson('/api/arta-dashboard?from=2026-10-13&to=2026-10-13&service=good_moral',$admin)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.myAssigned',1)->assertJsonPath('counts.pendingInProgress',1)->assertJsonPath('counts.unavailable',1)->assertJsonPath('onTimeRate',null)->assertJsonPath('csat.count',0)->assertJsonStructure(['currentCounts'=>['due_today','overdue','review_required']]);
 $this->getJson('/api/arta-dashboard?from=2026-10-14',$admin)->assertOk()->assertJsonPath('counts.total',0);$this->getJson('/api/arta-dashboard?to=2026-10-13',$admin)->assertOk()->assertJsonPath('counts.total',1);$this->getJson('/api/arta-dashboard?classification=Complex',$admin)->assertOk()->assertJsonPath('counts.total',0);$this->getJson('/api/arta-dashboard?from=2026-10-15&to=2026-10-13',$admin)->assertUnprocessable();
 $q['status']='Completed';$q['requestStatus']='Completed';$q['feedback']=['quality'=>5,'timeliness'=>3,'courtesy'=>4,'rating'=>4,'comment'=>'Helpful office','originalReference'=>$q['visitId'],'service'=>'Good Moral','serviceKey'=>'good_moral','submittedAt'=>now()->toIso8601String()];DB::table('queues')->where('id',$q['id'])->update(['status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($q)]);$this->getJson('/api/arta-dashboard',$admin)->assertOk()->assertJsonPath('counts.excludedCompleted',1)->assertJsonPath('reliableCompleted',0)->assertJsonPath('csat.count',0)->assertJsonPath('csat.overallScore',null)->assertJsonPath('csat.legacy.count',1)->assertJsonPath('csat.legacy.average',4);
 $this->postJson('/api/arta-report',['format'=>'preview'])->assertUnauthorized();$this->postJson('/api/arta-report',['format'=>'preview'],$admin)->assertOk()->assertJsonPath('counts.excludedCompleted',1)->assertJsonPath('records.0.reference',$q['visitId'])->assertJsonPath('records.0.timingStatus','review_required')->assertJsonPath('csat.count',0)->assertJsonPath('csat.legacy.average',4)->assertJsonPath('feedback.0.comment','Helpful office')->assertJsonMissingPath('feedback.0.email')->assertJsonMissingPath('records.0.email')->assertJsonMissingPath('records.0.evidence');$this->postJson('/api/arta-report',['format'=>'excel','timing'=>'overdue'],$admin)->assertOk()->assertJsonPath('counts.total',0);expect(DB::table('system_audit')->where('action','Generated ARTA report preview')->count())->toBe(1)->and(DB::table('system_audit')->where('action','Prepared ARTA report for Excel export')->count())->toBe(1);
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
function queueCsm(array $overrides=[]):array{return $overrides+['cc1'=>1,'cc2'=>1,'cc3'=>1,'sqd'=>[5,4,4,5,5,4,5,5,'na'],'suggestions'=>'Helpful service'];}
it('accepts one voluntary criterion evaluation for the original transaction',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$path='/api/queue/'.$q['id'].'/feedback';$visitor=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];$rating=queueCsm();
 // Identity and ownership are checked before the survey fields; eligibility after them.
 $this->postJson($path,$rating)->assertUnauthorized();$this->postJson($path,$rating,outcomeQueueHeaders())->assertForbidden();$this->postJson($path,$rating,$visitor)->assertConflict();$this->postJson($path,['cc1'=>1],$visitor)->assertUnprocessable();$this->postJson($path,queueCsm(['sqd'=>[6,4,4,5,5,4,5,5,5]]),$visitor)->assertUnprocessable();
 $q['status']='Completed';DB::table('queues')->where('id',$q['id'])->update(['status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($q)]);
 config(['services.appointment_lifecycle_integration'=>true]);$this->postJson($path,$rating,$visitor)->assertConflict();config(['services.appointment_lifecycle_integration'=>false]);$q['pickupStatus']='Preparing';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($q)]);$this->postJson($path,$rating,$visitor)->assertConflict();unset($q['pickupStatus']);DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($q)]);
 $wrong=['X-Visitor-Token'=>\App\Support\VisitorAccess::token('other@example.com')];$this->postJson($path,$rating,$wrong)->assertForbidden();
 \Carbon\CarbonImmutable::setTestNow(now()->addSeconds(61));
 // The applicant gets back only the submission receipt, never the answers.
 $receipt=$this->postJson($path,$rating,$visitor)->assertOk()->json('queue.feedback');expect(array_keys($receipt))->toEqualCanonicalizing(['submittedAt','questionnaireVersion']);$this->postJson($path,$rating,$visitor)->assertConflict();
 $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['feedback'];expect($stored['cc1'])->toBe(1)->and($stored['sqd'][8])->toBe('na')->and($stored['originalReference'])->toBe($q['visitId']);
 $this->getJson('/api/service-evaluations')->assertUnauthorized();$this->getJson('/api/service-evaluations',outcomeQueueHeaders())->assertOk()->assertJsonCount(1,'csmResponses')->assertJsonPath('csmResponses.0.sqd.0',5)->assertJsonPath('csmResponses.0.suggestions','Helpful service')->assertJsonMissing(['email'=>walkInData()['email']]);
 DB::table('staff_users')->insert(['id'=>'evaluation-head','username'=>'evaluation.head','full_name'=>'Evaluation Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','evaluation-head')->first())];$this->getJson('/api/service-evaluations',$head)->assertOk()->assertJsonCount(1,'csmResponses');
 // Staff cannot overwrite a submitted evaluation through the queue update.
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed','feedback'=>['cc1'=>4,'sqd'=>array_fill(0,9,1)]],outcomeQueueHeaders())->assertOk();$this->getJson('/api/service-evaluations',outcomeQueueHeaders())->assertJsonPath('csmResponses.0.cc1',1)->assertJsonPath('csmResponses.0.sqd.0',5);
 // Evaluations for a confidential service are withheld from both roles.
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);$this->getJson('/api/service-evaluations',outcomeQueueHeaders())->assertOk()->assertJsonCount(0,'csmResponses');$this->getJson('/api/service-evaluations',$head)->assertOk()->assertJsonCount(0,'csmResponses');
});
it('deduplicates an evaluation across a follow-up and service transfer',function(){
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$q['status']='Unfinished';DB::table('queues')->where('id',$q['id'])->update(['status'=>'Unfinished','portal_payload'=>\App\Support\QueueData::write($q)]);
 $root=DB::table('queues')->where('id',$q['id'])->first();$copy=(array)$root;$copy['id']='followup-evaluation';$copy['queue_number']='FOLLOWUP-CSAT';$copy['visit_id']='VIS-CSATFOLLOW';$copy['status']='Completed';$follow=$q;$follow['status']='Completed';$follow['id']=$copy['id'];$follow['visitId']=$copy['visit_id'];$follow['serviceKey']='transferred_service';$follow['serviceLabel']='Transferred service';$copy['portal_payload']=\App\Support\QueueData::write($follow);DB::table('queues')->insert($copy);
 $visitor=['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])];
 $this->postJson('/api/queue/'.$follow['id'].'/feedback',queueCsm(),$visitor)->assertOk()->assertJsonMissingPath('queue.feedback.sqd');
 // One evaluation per original transaction: neither the follow-up nor the original visit accepts a second one.
 $this->postJson('/api/queue/'.$follow['id'].'/feedback',queueCsm(),$visitor)->assertConflict();$this->postJson('/api/queue/'.$q['id'].'/feedback',queueCsm(),$visitor)->assertConflict();
 $this->getJson('/api/visits/'.$follow['visitId'],$visitor)->assertOk()->assertJsonMissingPath('queue.feedback.sqd');
 // The evaluation is stored once, on the original transaction, labelled with the transferred service.
 $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['feedback'];
 expect($stored['originalReference'])->toBe($q['visitId'])->and($stored['service'])->toBe('Transferred service');
 DB::table('staff_users')->insert(['id'=>'dashboard-head','username'=>'dashboard.head','full_name'=>'Dashboard Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','dashboard-head')->first())];
 $this->getJson('/api/arta-dashboard?scope=summary',$head)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.unassigned',1)->assertJsonCount(0,'services');
 $this->getJson('/api/service-evaluations',$head)->assertOk()->assertJsonCount(1,'csmResponses')->assertJsonPath('csmResponses.0.reference',$q['visitId']);
});
it('requires extension notice evidence before changing the applicable deadline',function($mode){
 // Current operational policy with official, verified extension eligibility (no synthetic rules).
 // Receipt on Monday 10:00 with the receipt date excluded gives the Tuesday 17:00 deadline used throughout.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);lifecycleExtensionEligibility('good_moral',$mode==='signed_recovery'?'signed':$mode);
 DB::table('staff_users')->insert(['id'=>'extension-head','username'=>'extension.head','full_name'=>'Extension Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');DB::table('notification_outbox')->where('kind','walkin-ticket')->update(['status'=>'sent']);$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];$path='/api/arta-extensions/queue/'.$q['id'];
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 123','revision'=>0],$admin)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 18:00','Asia/Manila'));$late=outcomeQueueHeaders();$this->postJson($path,['revision'=>0,'reason'=>'Additional service review needed','evidence'=>'Synthetic review ledger 123'],$late)->assertConflict();\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','extension-head')->first())];
 $input=['revision'=>0,'reason'=>'Additional service review needed','evidence'=>'Synthetic review ledger 123'];$this->postJson($path,$input,$head)->assertForbidden();$this->postJson($path,array_merge($input,['days'=>99]),$admin)->assertUnprocessable();$this->postJson($path,$input,$admin)->assertOk()->assertJsonPath('request.proposedDeadline','2026-10-14T17:00:00+08:00');$this->postJson($path,$input,$admin)->assertConflict();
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

 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();lifecycleExtensionEligibility('good_moral','signed');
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

 config(['services.arta_reminder_working_minutes'=>960]);\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 // Receipt-exclusive: 1 working day from Monday 10:00 ends Tuesday 17:00, the same instant as the former receipt-inclusive 2-day fixture.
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

 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 // Current operational policy excludes the receipt date: a Monday 10:00 receipt keeps the original Tuesday 17:00 deadline.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 DB::table('staff_users')->insert(['id'=>'timing-head','username'=>'timing.head','full_name'=>'Timing Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();$receipt='/api/receipt-evidence/queue/'.$q['id'];$url='/api/deadline-corrections/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->postJson($receipt,['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Original receiving ledger 123','revision'=>0],$admin)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','timing-head')->first())];
 $this->artisan('arta:monitor')->assertExitCode(0);$this->getJson('/api/arta-monitor',$head)->assertJsonPath('notifications.0.event','overdue_unassigned');
 $this->postJson($receipt,['kind'=>'requirements','eventAt'=>'2026-10-13T02:00:00+00:00','evidence'=>'Corrected receiving ledger 456','revision'=>1,'correctionOf'=>0,'reason'=>'Receipt date corrected'],$admin)->assertOk();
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
 $this->postJson('/api/arta-report',['format'=>'preview','from'=>'2026-10-12','to'=>'2026-10-12'],$head)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('counts.active',1)->assertJsonPath('counts.completed',0)->assertJsonPath('counts.activeOriginalBeyond',1)->assertJsonPath('records.0.originalDeadlineOutcome','past_original_deadline')->assertJsonPath('records.0.currentlyOverdue',false)->assertJsonPath('records.0.applicableDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('records.0.deadlineCorrectionHistory.0.decision','authorize')->assertJsonPath('records.0.deadlineCorrectionHistory.0.previousDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('records.0.deadlineCorrectionHistory.0.resultingDeadline','2026-10-14T17:00:00+08:00')->assertJsonMissingPath('records.0.deadlineCorrectionHistory.0.supportingEvidence');
 $storedQueue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$storedQueue['serviceFulfilledAt']='2026-10-14T18:00:00+08:00';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($storedQueue)]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-15 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','timing-head')->first())];
 $this->getJson($timing,$admin)->assertOk()->assertJsonPath('artaTiming.completedAt','2026-10-14T18:00:00+08:00')->assertJsonPath('artaTiming.overdue',true)->assertJsonPath('artaTiming.overdueWorkingSeconds',0);
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.completed_beyond_deadline',1)->assertJsonPath('counts.originalBeyond',1)->assertJsonPath('onTimeRate',0);
 $this->postJson('/api/arta-report',['format'=>'preview','timing'=>'completed_beyond_deadline','from'=>'2026-10-12','to'=>'2026-10-12'],$head)->assertOk()->assertJsonPath('counts.completed_beyond_deadline',1)->assertJsonPath('records.0.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('records.0.correctedDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('records.0.requirementsReceivedAt','2026-10-13T02:00:00+00:00')->assertJsonPath('records.0.overdueWorkingSeconds',0)->assertJsonPath('records.0.originalDeadlineOutcome','late_at_completion')->assertJsonPath('records.0.currentlyOverdue',null)->assertJsonPath('counts.measurableCompleted',1)->assertJsonPath('onTimeDenominator',1);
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

 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[['start'=>'12:00','end'=>'13:00']],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 // Current operational policy excludes the receipt date: a Monday 10:00 receipt keeps the original Tuesday 17:00 deadline.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$url='/api/receipt-evidence/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->getJson($timing)->assertUnauthorized();$this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 $d=['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Requirements receipt ledger 123','revision'=>0];$this->postJson($url,$d,$h)->assertOk();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 $d=['kind'=>'payment','eventAt'=>now()->toIso8601String(),'evidence'=>'Payment receipt reference 456','revision'=>1];$this->postJson($url,$d,$h)->assertOk();
 $receiptNotice=DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->first();
 expect($receiptNotice)->not->toBeNull()->and(\App\Support\PrivateNotification::read($receiptNotice)['body'])->toContain('recorded your payment')->not->toContain('Appointment date:','Appointment time:');
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','calculated')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 $row=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->receipt_evidence_payload),true);expect($saved['originalDeadline']['input']['policy'])->toMatchArray(['version'=>'office-calendar-operational-v1','policyActivation'=>'operational','receiptDayRule'=>'exclude_receipt_date','suspensionRule'=>'qualifying_statutory_intervals_only'])->and($saved['originalDeadline']['requirementsSnapshot'])->toBe($q['requirementsSnapshot']);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$calendar['artaCalendars'][0]['weekly'][2]['end']='15:00';DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);$catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']['processingTime']=2;$catalog['arta']['processingDuration']['workingDays']=2;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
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

 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 // Current operational policy excludes the receipt date: a Monday 10:00 receipt keeps the original Tuesday 17:00 deadline.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>'2026-10-12T10:00:00+08:00','evidence'=>'Synthetic receiving ledger entry 123','revision'=>0],$h)->assertOk();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 $saved=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$saved['requestStatus']=$status;$saved['requestStatusReason']='Synthetic terminal outcome';$saved['requestStatusHistory'][]=['from'=>'Pending','to'=>$status,'by'=>'Queue Fixture','at'=>$terminalAt,'reason'=>$saved['requestStatusReason']];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($saved)]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse($nowAt,'Asia/Manila'));$h=outcomeQueueHeaders();$response=$this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','calculated')->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('artaTiming.completedAt',null)->assertJsonPath('artaTiming.terminalStatus',$status)->assertJsonPath('artaTiming.terminalAt',$terminalAt)->assertJsonPath('artaTiming.timingStopped',true)->assertJsonPath('artaTiming.overdue',$isOverdue)->assertJsonPath('artaTiming.originalOverdue',$isOverdue)->assertJsonPath('artaTiming.monitorState',$isOverdue?'overdue':'within_deadline');
 expect($response->json('artaTiming.overdueWorkingSeconds'))->toBe($isOverdue?3600:0)->and($response->json('artaTiming.elapsedWorkingSeconds'))->toBe($isOverdue?57600:7200);
})->with([
 // Elapsed from the Monday 10:00 receipt: 10:00-12:00 Mon = 7200s; to Wed 10:00 = 7h Mon + 8h Tue + 1h Wed = 57600s (3600s past Tue 17:00).
 ['Cancelled','2026-10-12T12:00:00+08:00','2026-10-12 18:00',false],
 ['Declined','2026-10-12T12:00:00+08:00','2026-10-12 18:00',false],
 ['Cancelled','2026-10-14T10:00:00+08:00','2026-10-14 11:00',true],
 ['Declined','2026-10-14T10:00:00+08:00','2026-10-14 11:00',true],
]);
it('does not invent a timestamp to stop timing for a legacy terminal transaction',function(){
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 // Current operational policy excludes the receipt date: a Monday 10:00 receipt keeps the original Tuesday 17:00 deadline.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';$this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>'2026-10-12T10:00:00+08:00','evidence'=>'Synthetic receiving ledger entry 123','revision'=>0],$h)->assertOk();$this->getJson($timing,$h)->assertOk();
 $saved=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$saved['requestStatus']='Cancelled';$saved['requestStatusHistory'][]=['from'=>'Pending','to'=>'Cancelled','by'=>'Queue Fixture','reason'=>'Legacy cancellation'];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($saved)]);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','review_required')->assertJsonPath('artaTiming.completedAt',null)->assertJsonPath('artaTiming.terminalStatus','Cancelled')->assertJsonPath('artaTiming.terminalAt',null)->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
});
it('derives a deadline from accepted physical receipts and flags later disputed evidence',function(){

 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['walkinRequirements']=['Identity document'];$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 // Current operational policy excludes the receipt date: a Monday 10:00 receipt keeps the original Tuesday 17:00 deadline.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Identity document','checked'=>true,'physicalReceipt'=>true],$h)->assertOk();
 $stored=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload');
 expect($stored)->not->toBeNull()->and(json_decode(\Illuminate\Support\Facades\Crypt::decryptString($stored),true)['originalDeadline']['result']['deadline'])->toBe('2026-10-13T17:00:00+08:00');
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$calendar['artaCalendars'][0]['weekly'][2]['end']='15:00';DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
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
 $service['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'required','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','charterDocumentSnapshot'=>queueVerifiedCharterFixture()];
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

it('adds a payment checkbox to the counter checklist only when the service has an applicable fee',function(){
 $row=DB::table('service_catalog')->where('key','good_moral')->first();$catalog=json_decode($row->payload,true);$catalog['walkinRequirements']=['Identity document','Official receipt'];
 $catalog['arta']=array_merge($catalog['arta']??[],['paymentRequirement'=>'not_required']);DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $h=outcomeQueueHeaders();$free=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
 expect(array_column(\App\Support\QueueData::requirements(\App\Support\QueueData::read(DB::table('queues')->where('id',$free['id'])->value('portal_payload')))['items'],'label'))->toBe(['Identity document','Official receipt']);
 $catalog['arta']['paymentRequirement']='required';DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $data=walkInData();$data['email']='queue.paid@iskolarngbayan.pup.edu.ph';$data['idNumber']='TEST-456';$data['name']='Queue Paid';
 $q=$this->verifiedPostJson('/api/visits',$data)->assertCreated()->json('queue');$path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $result=$this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Identity document','checked'=>true,'physicalReceipt'=>true],$h)->assertOk()->json('queue.requirementReadiness');
 expect(array_column($result['items'],'label'))->toBe(['Identity document','Payment received'])->and($result['ready'])->toBeFalse();
 $this->patchJson($path,['status'=>'Completed'],$h)->assertStatus(409);
 $result=$this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Payment received','checked'=>true,'physicalReceipt'=>true],$h)->assertOk()->json('queue');
 expect($result['requirementReadiness']['ready'])->toBeTrue()->and(collect($result['requirementChecks'])->firstWhere('requirement','Payment received'))->not->toHaveKey('physicalReceivedAt');
 $this->patchJson($path,['status'=>'Completed'],$h)->assertOk();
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
it('preserves a Guest subtype from registration through its visitor log and service transaction',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$data=walkInData();$data['visitorType']='Guest';$data['email']='queue.guest@gmail.com';$data['guestClass']='Alumni';
 $q=$this->verifiedPostJson('/api/visits',$data)->assertCreated()->assertJsonPath('queue.visitorType','Guest')->assertJsonPath('queue.guestClass','Alumni')->json('queue');
 $headers=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$headers)->assertOk();$this->patchJson($path,['status'=>'Serving'],$headers)->assertOk();$this->checkQueueRequirements($q['id'],$headers);
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$headers)->assertOk();
 $transaction=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('queue_id',$q['id'])->value('payload')),true);
 $log=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_visitor_log')->where('queue_id',$q['id'])->value('payload')),true);
 expect($transaction['type'])->toBe('Guest')->and($transaction['guestClass'])->toBe('Alumni')->and($transaction['visitId'])->toBe($q['visitId'])->and($transaction['queueId'])->toBe($q['id'])
  ->and($log['type'])->toBe('Guest')->and($log['guestClass'])->toBe('Alumni')->and($log['visitId'])->toBe($q['visitId']);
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
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible']+outcomeDisapprovalApproval(),$h)->assertForbidden();assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Ready for Release'],$h)->assertConflict();
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved'],$h)->assertUnprocessable();
 // A disapproval without the immediate supervisor's written approval is refused (IRR Rule VII §4).
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible'],$h)->assertUnprocessable()->assertJsonValidationErrors(['supervisorId','supervisorApprovalReference']);
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible','supervisorId'=>'queue-fixture-admin','supervisorApprovalReference'=>'Signed approval memo 77'],$h)->assertUnprocessable();
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible']+outcomeDisapprovalApproval(),$h)->assertOk()->assertJsonPath('queue.requestStatus','Declined');
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();$history=json_decode($life->history,true);
 expect($life->status)->toBe('Declined')->and($history[0]['actorId'])->toBe('queue-fixture-admin')->and($history[0]['reason'])->toBe('Request is ineligible')->and($history[0]['at'])->not->toBeEmpty();
 $notice=DB::table('notification_outbox')->where('kind','service-disapproved')->first();$message=\App\Support\PrivateNotification::read($notice);
 expect($notice->status)->toBe('pending')->and($notice->actor_id)->toBe('queue-fixture-admin')->and($message['body'])->toContain($q['visitId'])->toContain($q['serviceLabel'])->toContain('Request is ineligible')->toContain('Queue Fixture (Admin)')->toContain('Decision date and time:');
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible']+outcomeDisapprovalApproval(),$h)->assertOk();expect(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(1);
 $this->patchJson($path,['status'=>'Cancelled','scope'=>'queue'],$h)->assertOk();expect(DB::table('notification_outbox')->where('kind','service-disapproved')->value('status'))->toBe('pending');
});
it('rolls back queue disapproval and its notice when the queue write fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];assignOutcomeQueue($q);
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 DB::statement("CREATE TRIGGER fail_disapproval_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Request is ineligible']+outcomeDisapprovalApproval(),$h)->assertStatus(500);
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
it('requires confidential access for an explicit service outcome on a visit linked to an existing record',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();assignOutcomeQueue($q);
 // A new walk-in in an open queue session no longer needs the case; a visit linked to an existing record still does.
 $row=DB::table('queues')->where('id',$q['id'])->first();$payload=\App\Support\QueueData::read($row->portal_payload);$payload['serviceKey']='concern';$payload['transactionId']='T0000000000000099';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($payload)]);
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
it('lets the serving Admin check requirements and complete a confidential queue visit without a case assignment',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$svc=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$svc['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($svc)]);$d=walkInData();$q=$this->verifiedPostJson('/api/visits',$d)->assertCreated()->json('queue');$h=outcomeQueueHeaders();assignOutcomeQueue($q);$path='/api/queue/'.$q['id'];
 // No confidential access and no case assignment at all.
 DB::table('staff_users')->where('id','queue-fixture-admin')->update(['confidential_access'=>false]);$h=outcomeQueueHeaders();
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $items=\App\Support\QueueData::requirements($q)['items'];if(!$items){$catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['walkinRequirements']=['Identification'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);$items=\App\Support\QueueData::requirements($q)['items'];}
 foreach($items as $item)$this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>$item['label'],'checked'=>true,'physicalReceipt'=>true],$h)->assertOk();
 $this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$h)->assertOk();
 expect(DB::table('shared_transactions')->where('queue_id',$q['id'])->exists())->toBeTrue();
 // Once the record exists, it is protected: the same Admin sees only a restricted entry.
 $listed=collect($this->getJson('/api/queue',$h)->assertOk()->json('queues'))->firstWhere('id',$q['id']);
 expect($listed['restricted']??false)->toBeTrue()->and($listed['name'])->toBe('Restricted record')->and($listed)->not->toHaveKey('email');
});
it('still requires the case assignment for a returning confidential visitor linked to an existing record',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$d=walkInData();$d['serviceKey']='concern';$d['serviceLabel']='Concern';$q=$this->verifiedPostJson('/api/visits',$d)->assertCreated()->json('queue');$h=outcomeQueueHeaders();assignOutcomeQueue($q);$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 // Link the queue visit to an existing service record, as a returning visit or document pickup is.
 $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$stored['transactionId']='T0000000000000099';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($stored)]);
 $items=\App\Support\QueueData::requirements($q)['items'];if(!$items){$catalog=json_decode(DB::table('service_catalog')->where('key','concern')->value('payload'),true);$catalog['walkinRequirements']=['Identification'];DB::table('service_catalog')->where('key','concern')->update(['payload'=>json_encode($catalog)]);$items=\App\Support\QueueData::requirements($q)['items'];}
 $request=['serviceKey'=>'concern','requirement'=>$items[0]['label'],'checked'=>true,'physicalReceipt'=>true];
 $this->patchJson($path.'/requirements',$request,$h)->assertForbidden();
 DB::table('confidential_cases')->insert(['id'=>'T0000000000000099','code'=>$q['visitId'],'assigned_admin_id'=>'queue-fixture-admin','created_at'=>now(),'updated_at'=>now()]);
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
 $service['arta']=['classification'=>'Simple','processingTime'=>2,'processingUnit'=>'Working Days','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','charterDocumentSnapshot'=>queueVerifiedCharterFixture()];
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

/** Stores a verified synthetic Charter (not institutional data) and returns the document a service snapshot must match. */
function queueVerifiedCharterFixture(): array {
 $document=['documentTitle'=>'Synthetic test Charter','edition'=>'Test edition','effectiveDate'=>'2026-01-01','officialUrl'=>'https://example.test/charter.pdf','verifiedAt'=>'2026-01-02T08:00:00+08:00'];
 $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true)?:[];$settings['citizensCharter']=$document+['verified'=>true];
 if(DB::table('shared_system_settings')->where('id',1)->exists())DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings)]);else DB::table('shared_system_settings')->insert(['id'=>1,'payload'=>json_encode($settings)]);
 return $document;
}

/** Synthetic records under the registered office operational policy used in production (not institutional data). */
function operationalizeArtaFixture(string $serviceKey='good_moral'): void {
 // Moves a test's own catalog/calendar fixture onto the current operational counting policy
 // (receipt date excluded) without changing its service-specific settings.
 config(['services.arta_counting_policy_version'=>'office-calendar-operational-v1','services.arta_local_mock_data'=>false,'services.arta_counting_policy_test_fixture'=>null]);
 $document=['documentTitle'=>'Synthetic test Charter','edition'=>'Test edition','effectiveDate'=>'2026-01-01','officialUrl'=>'https://example.test/charter.pdf','verifiedAt'=>'2026-01-02T08:00:00+08:00'];
 $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true)?:[];$settings['citizensCharter']=$document+['verified'=>true];
 if(DB::table('shared_system_settings')->where('id',1)->exists())DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings)]);else DB::table('shared_system_settings')->insert(['id'=>1,'payload'=>json_encode($settings)]);
 $catalog=json_decode(DB::table('service_catalog')->where('key',$serviceKey)->value('payload'),true);unset($catalog['arta']['countingPolicy'],$catalog['arta']['extensionRules']);
 $catalog['arta']['processingDuration']=['workingDays'=>(int)$catalog['arta']['processingTime'],'hours'=>0,'minutes'=>0];$catalog['arta']['charterDocumentSnapshot']=$document;
 DB::table('service_catalog')->where('key',$serviceKey)->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);foreach($calendar['artaCalendars'] as &$version)$version['verificationSource']='official';unset($version);
 DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
}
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

it('reports saved ARTA snapshots and deadline assessments from /api/arta-report and keeps existing records consistent',function(){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',3);
 DB::table('staff_users')->insert(['id'=>'report-head','username'=>'report.head','full_name'=>'Report Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','report-head')->first())];$admin=outcomeQueueHeaders();
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$admin)->assertOk();
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 789','revision'=>0],$admin)->assertOk();
 $storedPayload=fn()=>json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload')),true);
 $stored=$storedPayload();$saved=$stored['originalDeadline']['result'];
 // Simple / 3 working days, receipt Monday 10:00: Tuesday to Thursday under the operational convention.
 expect($saved['deadline'])->toBe('2026-10-15T17:00:00+08:00')->and($saved['service']['classification'])->toBe('Simple')
  ->and($saved['service']['processingDuration'])->toBe(['workingDays'=>3,'hours'=>0,'minutes'=>0])
  ->and($saved['statutoryLimitAssessment'])->toMatchArray(['status'=>'within_limit','maximumWorkingDays'=>3,'scope'=>'statutory_rule']);
 $this->postJson('/api/arta-report',['format'=>'preview'])->assertUnauthorized();
 $report=fn(array $filters=[])=>$this->postJson('/api/arta-report',['format'=>'preview']+$filters,$head)->assertOk()->json();
 $first=$report();$record=collect($first['records'])->firstWhere('reference',$q['visitId']);
 expect($record)->toMatchArray(['classification'=>'Simple','processingDuration'=>['workingDays'=>3,'hours'=>0,'minutes'=>0],'processingTime'=>3,'processingUnit'=>'Working Days',
  'originalDeadline'=>$saved['deadline'],'applicableDeadline'=>$saved['deadline'],'processingStart'=>$saved['processingStart'],'statutoryLimitAssessment'=>$saved['statutoryLimitAssessment'],
  'countingPolicyScope'=>'operational','prescribedDeadlineStatus'=>'calculated','timingStatus'=>'within_deadline','currentlyOverdue'=>false])
  ->and($first['counts'])->toMatchArray(['total'=>1,'statutoryLimitWithin'=>1,'statutoryLimitExceeds'=>0]);
 // Later configuration changes, including an over-limit period stored outside the editor, never rewrite the report row.
 foreach([['Complex',7],['Simple',5]] as [$classification,$days]){
  $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);
  $catalog['arta']=array_merge($catalog['arta'],['classification'=>$classification,'processingTime'=>$days,'processingDuration'=>['workingDays'=>$days,'hours'=>0,'minutes'=>0]]);
  DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
  expect(collect($report()['records'])->firstWhere('reference',$q['visitId']))->toBe($record)->and($storedPayload()['originalDeadline'])->toBe($stored['originalDeadline']);
 }
 // A request received while the period exceeds the classification maximum is not snapshotted, so no deadline or assessment is invented.
 $second=$this->verifiedPostJson('/api/visits',['email'=>'second.visitor@gmail.com']+walkInData())->assertCreated()->json('queue');
 expect($second['artaSnapshot']??null)->toBeNull();
 $rows=collect($report()['records'])->keyBy('reference');
 expect($rows[$second['visitId']])->toMatchArray(['classification'=>null,'originalDeadline'=>null,'statutoryLimitAssessment'=>null])
  ->and($rows[$second['visitId']]['timingStatus'])->not->toBeIn(['within_deadline','approaching','due_today','overdue'])
  ->and($rows[$q['visitId']])->toBe($record);
 $all=$report();expect($all['counts'])->toMatchArray(['total'=>2,'statutoryLimitWithin'=>1,'statutoryLimitExceeds'=>0]);
 // The classification filter uses the saved snapshot, not the current configuration.
 expect($report(['classification'=>'Simple'])['records'])->toHaveCount(1)->and($report(['classification'=>'Simple'])['records'][0]['reference'])->toBe($q['visitId'])
  ->and($report(['classification'=>'Complex'])['counts']['total'])->toBe(0);
 \Carbon\CarbonImmutable::setTestNow();
});

// ARTA lifecycle coverage under the current operational counting policy
// (office-calendar-operational-v1). These tests use only the official
// extension-eligibility route recorded through the service editor contract;
// they never enable the retired synthetic policy or synthetic extension rules.
function lifecycleExtensionEligibility(string $serviceKey,string $noticeMethod): void {
 $catalog=json_decode(DB::table('service_catalog')->where('key',$serviceKey)->value('payload'),true);
 $catalog['arta']['extensionEligibility']=['eligible'=>true,'verified'=>true,'charterReference'=>'Synthetic test Charter, extension clause','approvalReference'=>'Synthetic approval 001','effectiveDate'=>'2026-01-01','noticeMethod'=>$noticeMethod,'recordedById'=>'lifecycle-head','recordedBy'=>'Lifecycle Head','recordedAt'=>'2026-01-03T08:00:00+08:00'];
 DB::table('service_catalog')->where('key',$serviceKey)->update(['payload'=>json_encode($catalog)]);
}
function lifecycleStaff(string $id,string $role,array $extra=[]): array {
 if(!DB::table('staff_users')->where('id',$id)->exists())DB::table('staff_users')->insert(['id'=>$id,'username'=>$id,'full_name'=>ucwords(str_replace('-',' ',$id)),'role'=>$role,'password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]+$extra);
 return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id',$id)->first())];
}
function lifecycleTerminal(string $queueId,string $status): void {
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$queueId)->value('portal_payload'));$queue['requestStatus']=$status;$queue['requestStatusHistory'][]=['from'=>'Under Review','to'=>$status,'by'=>'Synthetic test','at'=>now()->toIso8601String()];DB::table('queues')->where('id',$queueId)->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);
 $record=DB::table('shared_transactions')->where('queue_id',$queueId)->first();if($record){$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);$data['requestStatus']=$status;$data['requestStatusHistory'][]=['from'=>'Under Review','to'=>$status,'by'=>'Synthetic test','at'=>now()->toIso8601String()];DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);}
}
function lifecycleOriginal(string $assignmentKey): array {
 $payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('personnel_assignments')->where('id',$assignmentKey)->value('receipt_evidence_payload')),true);
 return $payload['originalDeadline'];
}
function lifecycleReceipt($test,array $q,array $admin): void {
 $test->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$admin)->assertOk();
 $test->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 321','revision'=>0],$admin)->assertOk();
}

it('counts working days under the operational policy and preserves the transaction snapshot',function(){
 // Monday 10:00 receipt; the receipt date is excluded, so counting starts Tuesday 09:00.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',3);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();lifecycleReceipt($this,$q,$admin);
 $timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->getJson($timing,$admin)->assertOk()->assertJsonPath('artaTiming.status','calculated')->assertJsonPath('artaTiming.originalDeadline','2026-10-15T17:00:00+08:00')->assertJsonPath('artaTiming.applicableDeadline','2026-10-15T17:00:00+08:00')->assertJsonPath('artaTiming.deadlineBasis','office_operational_policy')->assertJsonPath('artaTiming.statutoryLimitAssessment.status','within_limit');
 $original=lifecycleOriginal($q['assignmentKey']);
 expect($original['input']['policy']['countingPolicyVersion']??$original['input']['policy']['version']??null)->not->toBeNull()
  ->and($original['input']['service']['classification'])->toBe('Simple')
  ->and($original['input']['service']['processingDuration']['workingDays'])->toBe(3);
 // Later configuration changes (period, classification, calendar) never rewrite the frozen snapshot or deadline.
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']['classification']='Complex';$catalog['arta']['processingDuration']=['workingDays'=>7,'hours'=>0,'minutes'=>0];$catalog['arta']['processingTime']=7;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$calendar['artaCalendars'][0]['weekly'][3]=['open'=>false,'start'=>null,'end'=>null];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();
 $this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson($timing,$admin)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-15T17:00:00+08:00')->assertJsonPath('artaTiming.overdue',false);
 expect(lifecycleOriginal($q['assignmentKey']))->toBe($original);
 // A Friday receipt rolls over the closed weekend: Monday is the first counted working day.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-16 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);
 $data=walkInData();$data['idNumber']='TEST-LATE';$data['email']='queue.late@iskolarngbayan.pup.edu.ph';$data['name']='Queue Test Late';
 $late=$this->verifiedPostJson('/api/visits',$data)->assertCreated()->json('queue');$admin=outcomeQueueHeaders();
 $this->postJson('/api/personnel-assignments/queue/'.$late['id'],['revision'=>0],$admin)->assertOk();
 $this->postJson('/api/receipt-evidence/queue/'.$late['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 654','revision'=>0],$admin)->assertOk();
 $this->getJson('/api/personnel-assignments/queue/'.$late['id'].'/timing',$admin)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-19T17:00:00+08:00');
 \Carbon\CarbonImmutable::setTestNow();
});

it('applies an approved working-day extension only after the required notice evidence',function($mode){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);lifecycleExtensionEligibility('good_moral',$mode);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');DB::table('notification_outbox')->where('kind','walkin-ticket')->update(['status'=>'sent']);
 $admin=outcomeQueueHeaders();$head=lifecycleStaff('lifecycle-head','SUPER_ADMIN');lifecycleReceipt($this,$q,$admin);
 $path='/api/arta-extensions/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->getJson($timing,$admin)->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');$original=lifecycleOriginal($q['assignmentKey']);
 $input=['revision'=>0,'reason'=>'Additional document verification','evidence'=>'Synthetic review ledger 777'];
 // Only the Admin requests; the length is never caller-supplied.
 $this->postJson($path,$input)->assertUnauthorized();
 $this->postJson($path,$input,$head)->assertForbidden();
 foreach(['days'=>9,'proposedDeadline'=>'2026-12-31T17:00:00+08:00','duration'=>5] as $field=>$value)$this->postJson($path,$input+[$field=>$value],$admin)->assertUnprocessable();
 $this->postJson($path,['revision'=>0,'reason'=>'short','evidence'=>'Synthetic review ledger 777'],$admin)->assertUnprocessable();
 $this->postJson($path,['revision'=>0,'reason'=>'Additional document verification','evidence'=>'short'],$admin)->assertUnprocessable();
 // One equal Charter period, counted from the next working interval after the base deadline.
 $this->postJson($path,$input,$admin)->assertOk()->assertJsonPath('request.proposedDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('request.baseDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('request.rules.purpose','official')->assertJsonPath('request.rules.noticeMode',$mode);
 $this->postJson($path,array_merge($input,['revision'=>1]),$admin)->assertConflict();
 $decision=['revision'=>1,'decision'=>'approve','reason'=>'Reviewed extension justification'];
 $this->postJson($path.'/decision',$decision,$admin)->assertForbidden();
 $this->postJson($path.'/decision',array_merge($decision,['revision'=>0]),$head)->assertConflict();
 $this->postJson($path.'/decision',$decision,$head)->assertOk()->assertJsonPath('decision.noticeStatus','not_sent')->assertJsonPath('decision.effective',false);
 // Approval alone does not change the applicable deadline, and only one extension is permitted.
 $this->getJson($timing,$admin)->assertJsonPath('artaTiming.extendedDeadline',null)->assertJsonPath('artaTiming.applicableDeadline','2026-10-13T17:00:00+08:00');
 $this->postJson($path,array_merge($input,['revision'=>2]),$admin)->assertConflict();
 if($mode==='signed'){
  $this->postJson($path.'/notice-evidence',['revision'=>2,'proof'=>'Signed notice reference 777'],$head)->assertConflict();
  $this->postJson($path.'/notice',['revision'=>2],$admin)->assertOk()->assertJsonPath('noticeStatus','queued');
  $this->postJson($path.'/notice-evidence',['revision'=>3,'proof'=>'Signed notice reference 777'],$head)->assertConflict();
  DB::table('notification_outbox')->where('kind','arta-extension')->update(['status'=>'sent','sent_at'=>now()->utc()]);
  $this->postJson($path.'/notice-evidence',['revision'=>3,'proof'=>'Signed notice reference 777'],$head)->assertUnprocessable();
  $this->postJson($path.'/notice-evidence',['revision'=>3,'proof'=>'Signed notice reference 777','acknowledgmentAt'=>now()->toIso8601String(),'acknowledgmentEvidence'=>'Synthetic applicant signature 777'],$admin)->assertForbidden();
  $this->postJson($path.'/notice-evidence',['revision'=>3,'proof'=>'Signed notice reference 777','acknowledgmentAt'=>now()->toIso8601String(),'acknowledgmentEvidence'=>'Synthetic applicant signature 777'],$head)->assertOk()->assertJsonPath('extension.noticeStatus','acknowledged')->assertJsonPath('extension.effective',true);
 }else{
  $this->postJson($path.'/notice-evidence',['revision'=>2,'proof'=>'Synthetic SMS transmission 777'],$head)->assertUnprocessable();
  $alt=['revision'=>2,'proof'=>'Synthetic SMS transmission 777','transmittedAt'=>now()->toIso8601String(),'channel'=>'sms','infeasibility'=>'Signed acknowledgment unavailable; SMS sent'];
  $this->postJson($path.'/notice-evidence',$alt,$admin)->assertForbidden();
  $this->postJson($path.'/notice-evidence',array_merge($alt,['transmittedAt'=>'2026-10-12T08:00:00+08:00']),$head)->assertConflict();
  $this->postJson($path.'/notice-evidence',$alt,$head)->assertOk()->assertJsonPath('extension.noticeStatus','alternative_proof')->assertJsonPath('extension.effective',true);
 }
 $this->getJson($timing,$admin)->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00')->assertJsonPath('artaTiming.extendedDeadline','2026-10-14T17:00:00+08:00')->assertJsonPath('artaTiming.applicableDeadline','2026-10-14T17:00:00+08:00');
 expect(lifecycleOriginal($q['assignmentKey']))->toBe($original);
 // The original deadline stays visible as missed; the extended deadline governs current state.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 18:00','Asia/Manila'));$admin=outcomeQueueHeaders();
 $this->getJson($timing,$admin)->assertJsonPath('artaTiming.originalOverdue',true)->assertJsonPath('artaTiming.overdue',false);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-15 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();
 $this->getJson($timing,$admin)->assertJsonPath('artaTiming.overdue',true)->assertJsonPath('artaTiming.overdueWorkingSeconds',3600);
 \Carbon\CarbonImmutable::setTestNow();
})->with(['alternative','signed']);

it('refuses extensions for services without verified eligibility or with confirmed ineligibility',function($eligibility){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);
 if($eligibility==='ineligible')$catalog['arta']['extensionEligibility']=['eligible'=>false,'ineligibleConfirmed'=>true,'verified'=>true,'charterReference'=>'Synthetic test Charter, extension clause','approvalReference'=>'Synthetic approval 002','effectiveDate'=>'2026-01-01'];
 if($eligibility==='unverified')$catalog['arta']['extensionEligibility']=['eligible'=>true,'verified'=>false,'noticeMethod'=>'signed'];
 if($eligibility==='future')$catalog['arta']['extensionEligibility']=['eligible'=>true,'verified'=>true,'charterReference'=>'Synthetic test Charter, extension clause','approvalReference'=>'Synthetic approval 003','effectiveDate'=>'2027-01-01','noticeMethod'=>'signed'];
 DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();lifecycleReceipt($this,$q,$admin);
 $this->postJson('/api/arta-extensions/queue/'.$q['id'],['revision'=>0,'reason'=>'Additional document verification','evidence'=>'Synthetic review ledger 888'],$admin)->assertConflict();
 expect(DB::table('system_audit')->where('action','Requested ARTA processing extension')->count())->toBe(0);
 \Carbon\CarbonImmutable::setTestNow();
})->with(['missing','unverified','ineligible','future']);

it('records suspensions only for designated authority with qualifying evidence',function(){
 (require database_path('migrations/2026_12_06_000001_arta_authority_records.php'))->up();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',3);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();lifecycleReceipt($this,$q,$admin);
 $original=lifecycleOriginal($q['assignmentKey']);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();
 $plain=lifecycleStaff('suspension-plain-head','SUPER_ADMIN');
 $agency=lifecycleStaff('suspension-agency-head','SUPER_ADMIN',['arta_agency_head'=>true,'arta_authority_designation'=>'Agency Head','arta_authority_reference'=>'Institutional designation 456']);
 $url='/api/arta-suspensions/queue/'.$q['id'];
 $entry=['revision'=>0,'circumstance'=>'disaster_document_damage','startAt'=>'2026-10-13T08:00:00+08:00','endAt'=>'2026-10-13T18:00:00+08:00','supportingEvidence'=>'Synthetic damage incident report 456','authorizationReference'=>'Synthetic authorization 456'];
 $this->postJson($url,$entry)->assertUnauthorized();
 $this->postJson($url,$entry,$admin)->assertForbidden();
 $this->postJson($url,$entry,$plain)->assertForbidden();
 // Evidence requirements (batched across the 10-per-minute write throttle).
 foreach(['supportingEvidence','authorizationReference','startAt','endAt','circumstance'] as $field){$missing=$entry;unset($missing[$field]);$this->postJson($url,$missing,$agency)->assertUnprocessable();}
 \Carbon\CarbonImmutable::setTestNow(now()->addSeconds(61));
 $this->postJson($url,array_merge($entry,['circumstance'=>'staff_shortage']),$agency)->assertUnprocessable();
 $this->postJson($url,array_merge($entry,['supportingEvidence'=>'short']),$agency)->assertUnprocessable();
 $this->postJson($url,array_merge($entry,['endAt'=>'2026-10-14T11:00:00+08:00']),$agency)->assertUnprocessable();
 $this->postJson($url,array_merge($entry,['endAt'=>'2026-10-13T07:00:00+08:00']),$agency)->assertUnprocessable();
 $this->postJson($url,array_merge($entry,['circumstance'=>'system_failure']),$agency)->assertUnprocessable();
 $this->postJson($url,array_merge($entry,['revision'=>1]),$agency)->assertConflict();
 expect(DB::table('notification_outbox')->where('kind','arta-suspension')->count())->toBe(0);
 \Carbon\CarbonImmutable::setTestNow(now()->addSeconds(61));
 $result=$this->postJson($url,$entry,$agency)->assertOk()->assertJsonPath('deadlineAdjustmentApplied',true)->assertJsonPath('suspension.authorizedDesignation','Agency Head')->json();
 // Suspending all of Tuesday removes one counted working day: Thursday 17:00 becomes Friday 17:00.
 expect($result['suspension']['adjustedDeadline'])->toBe('2026-10-16T17:00:00+08:00');
 $this->postJson($url,array_merge($entry,['revision'=>1,'startAt'=>'2026-10-13T17:00:00+08:00','endAt'=>'2026-10-13T19:00:00+08:00']),$agency)->assertConflict();
 // Under the whole-working-day convention a partial-day interval leaves the day counted, so the deadline is unchanged.
 $this->postJson($url,array_merge($entry,['revision'=>1,'circumstance'=>'system_failure','agencyHeadCertificationReference'=>'Synthetic certification 456','startAt'=>'2026-10-14T09:00:00+08:00','endAt'=>'2026-10-14T09:30:00+08:00']),$agency)->assertOk()->assertJsonPath('suspension.adjustedDeadline','2026-10-16T17:00:00+08:00');
 $this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$admin)->assertJsonPath('artaTiming.originalDeadline','2026-10-15T17:00:00+08:00')->assertJsonPath('artaTiming.suspensionAdjustedDeadline','2026-10-16T17:00:00+08:00')->assertJsonPath('artaTiming.applicableDeadline','2026-10-16T17:00:00+08:00');
 $this->getJson($url,$admin)->assertOk()->assertJsonCount(2,'history')->assertJsonPath('deadlineAdjustmentApplied',true);
 expect(DB::table('notification_outbox')->where('kind','arta-suspension')->count())->toBe(2)->and(lifecycleOriginal($q['assignmentKey']))->toBe($original);
 \Carbon\CarbonImmutable::setTestNow();
});

it('freezes the deadline at cancellation and blocks further lifecycle actions',function($status){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);lifecycleExtensionEligibility('good_moral','alternative');
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();$head=lifecycleStaff('freeze-head','SUPER_ADMIN');lifecycleReceipt($this,$q,$admin);
 $timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';$original=lifecycleOriginal($q['assignmentKey']);
 // Terminal decision before the deadline.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 11:00','Asia/Manila'));$admin=outcomeQueueHeaders();
 lifecycleTerminal($q['id'],$status);
 $this->getJson($timing,$admin)->assertOk()->assertJsonPath('artaTiming.timingStopped',true)->assertJsonPath('artaTiming.terminalStatus',$status)->assertJsonPath('artaTiming.overdue',false);
 $this->postJson('/api/arta-extensions/queue/'.$q['id'],['revision'=>0,'reason'=>'Additional document verification','evidence'=>'Synthetic review ledger 999'],$admin)->assertConflict();
 // Long after the original deadline the frozen transaction is still not overdue.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-20 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=lifecycleStaff('freeze-head','SUPER_ADMIN');
 $this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson($timing,$admin)->assertOk()->assertJsonPath('artaTiming.timingStopped',true)->assertJsonPath('artaTiming.overdue',false)->assertJsonPath('artaTiming.originalDeadline','2026-10-13T17:00:00+08:00');
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('currentCounts.overdue',0)->assertJsonPath('counts.overdue',0);
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.current',false);
 expect(DB::table('notification_outbox')->where('kind','like','arta-%')->whereIn('kind',['arta-overdue','arta-deadline'])->count())->toBe(0)->and(lifecycleOriginal($q['assignmentKey']))->toBe($original);
 \Carbon\CarbonImmutable::setTestNow();
})->with(['Cancelled','Disapproved']);

it('monitors operational deadlines once per event and recipient',function(){
 config(['services.arta_reminder_working_minutes'=>960]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();$head=lifecycleStaff('monitor-op-head','SUPER_ADMIN');lifecycleReceipt($this,$q,$admin);
 $this->getJson('/api/arta-monitor')->assertUnauthorized();
 $this->artisan('arta:monitor')->assertExitCode(0);$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$admin)->assertOk()->assertJsonPath('transactions.0.state','approaching')->assertJsonCount(1,'notifications');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();
 $this->artisan('arta:monitor')->assertExitCode(0);$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$admin)->assertJsonPath('transactions.0.state','due_today')->assertJsonCount(2,'notifications');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();$head=lifecycleStaff('monitor-op-head','SUPER_ADMIN');
 $this->artisan('arta:monitor')->assertExitCode(0);$this->artisan('arta:monitor')->assertExitCode(0);
 $this->getJson('/api/arta-monitor',$admin)->assertJsonPath('transactions.0.state','overdue')->assertJsonPath('transactions.0.timing.overdueWorkingSeconds',3600)->assertJsonCount(3,'notifications');
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('currentCounts.overdue',1);
 \Carbon\CarbonImmutable::setTestNow();
});

// --- ARTA dashboard client satisfaction: current CSM questionnaire ---------------------------------
// Score rule (CsmSurvey::summary): share of SQD1-SQD8 answers rated 4 or 5 among answers that are not N/A.
function csmDashboardVisit(string $date,string $email,?array $sqd=null,string $staffId='queue-fixture-admin'): array {
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse($date.' 10:00','Asia/Manila'));
 $q=test()->verifiedPostJson('/api/visits',['email'=>$email]+walkInData())->assertCreated()->json('queue');
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>$staffId,'staff_name'=>$staffId,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $q['status']='Completed';DB::table('queues')->where('id',$q['id'])->update(['status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($q)]);
 if($sqd!==null){\Carbon\CarbonImmutable::setTestNow(now()->addMinutes(2));test()->postJson('/api/queue/'.$q['id'].'/feedback',queueCsm(['sqd'=>$sqd]),['X-Visitor-Token'=>\App\Support\VisitorAccess::token($email)])->assertOk();}
 return $q;
}
function csmStoredFeedback(array $q): ?array {return \App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['feedback']??null;}
function csmWriteFeedback(array $q,array $feedback): void {$data=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$data['feedback']=$feedback;DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($data)]);}

it('reports no CSM score, without dividing by zero, when no current survey responses exist',function(){
 csmDashboardVisit('2026-10-12','csm.none@iskolarngbayan.pup.edu.ph');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-20 10:00','Asia/Manila'));
 $this->getJson('/api/arta-dashboard',outcomeQueueHeaders())->assertOk()->assertJsonPath('counts.total',1)
  ->assertJsonPath('csat.count',0)->assertJsonPath('csat.overallScore',null)->assertJsonPath('csat.overallRating',null)
  ->assertJsonPath('csat.overallValidAnswers',0)->assertJsonPath('csat.services',[])->assertJsonPath('csat.legacy.count',0)->assertJsonPath('csat.questionnaireVersion',\App\Support\CsmSurvey::VERSION);
});

it('scores the ARTA dashboard from stored CSM responses and keeps date filters and report totals consistent',function(){
 // A (Mon 12 Oct): SQD1-8 = 4,4,5,5,4,5,5,N/A -> 7 valid, 7 agree.
 $a=csmDashboardVisit('2026-10-12','csm.a@iskolarngbayan.pup.edu.ph',[5,4,4,5,5,4,5,5,'na']);
 // B (Tue 13 Oct): SQD1-8 = 2,3,4,N/A,1,5,2,3 -> 7 valid, 2 agree. SQD0 is excluded from the overall score.
 $b=csmDashboardVisit('2026-10-13','csm.b@iskolarngbayan.pup.edu.ph',[3,2,3,4,'na',1,5,2,3]);
 // The dashboard reads what the questionnaire endpoint actually stored.
 expect(csmStoredFeedback($a)['sqd'])->toBe([5,4,4,5,5,4,5,5,'na'])->and(csmStoredFeedback($b)['sqd'])->toBe([3,2,3,4,'na',1,5,2,3])->and(csmStoredFeedback($a)['questionnaireVersion'])->toBe(\App\Support\CsmSurvey::VERSION);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-20 10:00','Asia/Manila'));$admin=outcomeQueueHeaders();
 // Combined: 9 agree / 14 valid = 64.29% (Fair).
 $this->getJson('/api/arta-dashboard',$admin)->assertOk()->assertJsonPath('csat.count',2)->assertJsonPath('csat.overallValidAnswers',14)->assertJsonPath('csat.overallAgreeAnswers',9)
  ->assertJsonPath('csat.overallScore',64.29)->assertJsonPath('csat.overallRating','Fair')->assertJsonPath('csat.services.0.serviceKey','good_moral')->assertJsonPath('csat.services.0.count',2)->assertJsonPath('csat.services.0.overallScore',64.29)
  ->assertJsonMissingPath('csat.average')->assertJsonMissingPath('csat.services.0.suggestions');
 // Date filters follow the transaction cohort, as for every other dashboard figure.
 $this->getJson('/api/arta-dashboard?from=2026-10-12&to=2026-10-12',$admin)->assertOk()->assertJsonPath('counts.total',1)->assertJsonPath('csat.count',1)->assertJsonPath('csat.overallScore',100)->assertJsonPath('csat.overallRating','Outstanding');
 $this->getJson('/api/arta-dashboard?from=2026-10-13&to=2026-10-13',$admin)->assertOk()->assertJsonPath('csat.count',1)->assertJsonPath('csat.overallScore',28.57)->assertJsonPath('csat.overallRating','Poor');
 $this->getJson('/api/arta-dashboard?from=2026-10-14',$admin)->assertOk()->assertJsonPath('csat.count',0)->assertJsonPath('csat.overallScore',null);
 $this->getJson('/api/arta-dashboard?service=other_service',$admin)->assertOk()->assertJsonPath('csat.count',0);
 // The ARTA report and the Super Admin CSM report use the same rule and arrive at the same figures.
 $this->postJson('/api/arta-report',['format'=>'preview'],$admin)->assertOk()->assertJsonPath('csat.count',2)->assertJsonPath('csat.overallScore',64.29);
 $head=lifecycleStaff('csm-dashboard-head','SUPER_ADMIN');
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('csat.count',2)->assertJsonPath('csat.overallScore',64.29);
 $reports=$this->getJson('/api/reports',$head)->assertOk();expect($reports->json('csmSummary.responses'))->toBe(2)->and($reports->json('csmSummary.overallScore'))->toBe(64.29);
});

it('never counts legacy ratings, incomplete, invalid or duplicate submissions as current CSM responses',function(){
 $valid=csmDashboardVisit('2026-10-12','csm.valid@iskolarngbayan.pup.edu.ph',[5,4,4,5,5,4,5,5,'na']);
 $legacy=csmDashboardVisit('2026-10-12','csm.legacy@iskolarngbayan.pup.edu.ph');
 csmWriteFeedback($legacy,['quality'=>5,'timeliness'=>3,'courtesy'=>4,'rating'=>4,'comment'=>'Former form','originalReference'=>$legacy['visitId'],'service'=>'Good Moral','serviceKey'=>'good_moral','submittedAt'=>now()->toIso8601String()]);
 $base=csmStoredFeedback($valid);
 $short=csmDashboardVisit('2026-10-12','csm.short@iskolarngbayan.pup.edu.ph');csmWriteFeedback($short,['sqd'=>[1,1,1,1,1]]+['originalReference'=>$short['visitId']]+$base);
 $outOfRange=csmDashboardVisit('2026-10-12','csm.range@iskolarngbayan.pup.edu.ph');csmWriteFeedback($outOfRange,['sqd'=>[1,1,1,1,1,1,1,1,7]]+['originalReference'=>$outOfRange['visitId']]+$base);
 $noCharter=csmDashboardVisit('2026-10-12','csm.cc@iskolarngbayan.pup.edu.ph');$missing=$base;unset($missing['cc2']);csmWriteFeedback($noCharter,['sqd'=>[1,1,1,1,1,1,1,1,1],'originalReference'=>$noCharter['visitId']]+$missing);
 $oldVersion=csmDashboardVisit('2026-10-12','csm.version@iskolarngbayan.pup.edu.ph');csmWriteFeedback($oldVersion,['questionnaireVersion'=>'arta-csm-2022-v1','sqd'=>[1,1,1,1,1,1,1,1,1],'originalReference'=>$oldVersion['visitId']]+$base);
 // A second copy of the valid transaction's response must not be counted twice.
 $duplicate=csmDashboardVisit('2026-10-12','csm.duplicate@iskolarngbayan.pup.edu.ph');csmWriteFeedback($duplicate,['sqd'=>[1,1,1,1,1,1,1,1,1]]+$base);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-20 10:00','Asia/Manila'));
 // Only the valid response counts: 7 agree / 7 valid. The legacy rating is reported separately.
 $this->getJson('/api/arta-dashboard',outcomeQueueHeaders())->assertOk()->assertJsonPath('counts.total',7)->assertJsonPath('csat.count',1)->assertJsonPath('csat.overallValidAnswers',7)->assertJsonPath('csat.overallScore',100)
  ->assertJsonPath('csat.legacy.count',1)->assertJsonPath('csat.legacy.average',4)->assertJsonPath('csat.legacy.quality',5);
 $head=lifecycleStaff('csm-filter-head','SUPER_ADMIN');$this->getJson('/api/reports',$head)->assertOk()->assertJsonPath('csmSummary.responses',1)->assertJsonPath('csmSummary.overallScore',100);
 // A complete response whose SQD1-8 answers are all N/A is a response, but the score is not measurable.
 expect(\App\Support\CsmSurvey::summary([['sqd'=>[5,'na','na','na','na','na','na','na','na']]+$base]))->toMatchArray(['responses'=>1,'overallScore'=>null,'overallRating'=>null,'overallValidAnswers'=>0]);
});

it('limits CSM dashboard scores to the Admin\'s assigned transactions and to staff',function(){
 csmDashboardVisit('2026-10-12','csm.mine@iskolarngbayan.pup.edu.ph',[5,5,5,5,5,5,5,5,5]);
 lifecycleStaff('csm-other-admin','ADMIN');
 csmDashboardVisit('2026-10-12','csm.theirs@iskolarngbayan.pup.edu.ph',[1,1,1,1,1,1,1,1,1],'csm-other-admin');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-20 10:00','Asia/Manila'));
 $this->getJson('/api/arta-dashboard')->assertUnauthorized();
 $this->getJson('/api/arta-dashboard',['X-Visitor-Token'=>\App\Support\VisitorAccess::token('csm.mine@iskolarngbayan.pup.edu.ph')])->assertUnauthorized();
 // Each Admin sees only the responses for transactions assigned to them.
 $this->getJson('/api/arta-dashboard',outcomeQueueHeaders())->assertOk()->assertJsonPath('csat.count',1)->assertJsonPath('csat.overallScore',100);
 $this->getJson('/api/arta-dashboard',lifecycleStaff('csm-other-admin','ADMIN'))->assertOk()->assertJsonPath('csat.count',1)->assertJsonPath('csat.overallScore',0)->assertJsonPath('csat.overallRating','Poor');
 // Super Admin sees both: 8 agree / 16 valid = 50%; the personnel filter narrows it again.
 $head=lifecycleStaff('csm-scope-head','SUPER_ADMIN');
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('csat.count',2)->assertJsonPath('csat.overallScore',50);
 $this->getJson('/api/arta-dashboard?personnel=csm-other-admin',$head)->assertOk()->assertJsonPath('csat.count',1)->assertJsonPath('csat.overallScore',0);
 // The summary scope used for the Admin header never computes survey data.
 $this->getJson('/api/arta-dashboard?scope=summary',outcomeQueueHeaders())->assertOk()->assertJsonPath('csat.count',0);
 // An inactive Admin cannot read the dashboard.
 DB::table('staff_users')->where('id','csm-other-admin')->update(['is_active'=>false]);$this->getJson('/api/arta-dashboard',lifecycleStaff('csm-other-admin','ADMIN'))->assertUnauthorized();
});

it('keeps the recorded service completion as the end when no document or decision event is recorded, without backdating',function(){
 // RA 11032 §4(j): processing time ends at issuance of the document approving or disapproving the request.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);
 DB::table('staff_users')->insert(['id'=>'issuance-head','username'=>'issuance.head','full_name'=>'Issuance Head','role'=>'SUPER_ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$admin=outcomeQueueHeaders();
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$admin)->assertOk();
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Synthetic receipt ledger 789','revision'=>0],$admin)->assertOk();
 // Received Monday 10:00; one working day, receipt day excluded: due Tuesday at close of office.
 $edit=function(callable $change)use($q){
  $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$change($queue);DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);
  $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();if($record){$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);$change($data);DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);}
 };
 $issuedAt=\Carbon\CarbonImmutable::parse('2026-10-13 11:00','Asia/Manila');
 \Carbon\CarbonImmutable::setTestNow($issuedAt);
 // The client collects the document on Thursday, after the processing deadline.
 $collectedAt=\Carbon\CarbonImmutable::parse('2026-10-15 10:00','Asia/Manila');
 \Carbon\CarbonImmutable::setTestNow($collectedAt);
 $edit(function(&$d)use($collectedAt){$d['requestStatus']='Completed';$d['serviceFulfilledAt']=$collectedAt->toIso8601String();$d['requestStatusHistory'][]=['from'=>'For Release','to'=>'Completed','by'=>'Synthetic test','at'=>$collectedAt->toIso8601String()];});
 $head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','issuance-head')->first())];
 $timing=$this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$head)->assertOk()->json('artaTiming');
  // Without a recorded issuance, the recorded fulfillment remains the only end event (unchanged behaviour).
  expect($timing['processingEndEvent'])->toBe('service_fulfilled')->and($timing['processingRoute'])->toBe('service_completion')->and($timing['overdue'])->toBeTrue()
   ->and($timing['endEventConfirmed'])->toBeFalse()->and($timing['endEventNote'])->toContain('not confirmed');
  $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.endEventUnconfirmed',1);
  $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.state','completed_beyond_deadline');
});

it('starts ARTA time at complete receipt, skips weekends and holidays, keeps Charter history and refuses a later manual start',function(){
 // Fixture: one-working-day Simple service with two documentary requirements, Mon-Fri 09:00-17:00, Monday 2026-10-19 a holiday.
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['walkinRequirements']=['Identity document','Request form'];$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>['2026-10-19'=>['type'=>'holiday','name'=>'Synthetic holiday']]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 // Scenario A/B: the queue number is issued Friday 09:00; that alone never starts processing time.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-16 09:00','Asia/Manila'));
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();$path='/api/queue/'.$q['id'];$timing='/api/personnel-assignments/queue/'.$q['id'].'/timing';
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-16 09:30','Asia/Manila'));$h=outcomeQueueHeaders();
 $this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Identity document','checked'=>true,'physicalReceipt'=>true],$h)->assertOk();
 // Incomplete: one listed requirement is still missing, so there is no processing start or deadline yet.
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 expect(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload'))->toBeNull();
 // The missing document arrives Friday 14:00: the application is complete and processing time starts then.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-16 14:00','Asia/Manila'));$h=outcomeQueueHeaders();
 $this->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>'Request form','checked'=>true,'physicalReceipt'=>true],$h)->assertOk();
 $t=$this->getJson($timing,$h)->assertOk()->json('artaTiming');
 expect($t['status'])->toBe('calculated')
  ->and(\Carbon\CarbonImmutable::parse($t['processingStart'])->equalTo(\Carbon\CarbonImmutable::parse('2026-10-16 14:00','Asia/Manila')))->toBeTrue()
  // Scenario G: receipt day excluded, Saturday/Sunday closed, Monday holiday: the one working day is Tuesday.
  ->and($t['originalDeadline'])->toBe('2026-10-20T17:00:00+08:00');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-16 17:00','Asia/Manila'));$h=outcomeQueueHeaders();
 // Scenario I: an Admin cannot record a later "complete requirements" time than the office's own checklist record.
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>'2026-10-16T16:30:00+08:00','evidence'=>'Logbook entry 4471, counter 2','revision'=>0],$h)
  ->assertStatus(422)->assertJsonFragment(['message'=>'The office records already show this complete set of requirements as received on Oct 16, 2026 · 2:00 PM. A later receipt time cannot be recorded; enter that time or earlier, with the supporting evidence.']);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.originalDeadline','2026-10-20T17:00:00+08:00');
 // Scenario H: the Charter period changes to 3 working days. The existing transaction keeps its captured 1-day standard;
 // a new transaction captures the updated configuration.
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']['processingTime']=3;if(isset($catalog['arta']['processingDuration']))$catalog['arta']['processingDuration']['workingDays']=3;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.processingTime',1)->assertJsonPath('artaTiming.originalDeadline','2026-10-20T17:00:00+08:00');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-20 10:00','Asia/Manila'));
 $q2r=$this->verifiedPostJson('/api/visits',array_merge(walkInData(),['name'=>'Second Visitor','idNumber'=>'TEST-456','contact'=>'09987654321','email'=>'second.visitor@gmail.com']));$q2=$q2r->assertCreated()->json('queue');
 expect($q2['artaSnapshot']['processingTime']??\App\Support\QueueData::read(DB::table('queues')->where('id',$q2['id'])->value('portal_payload'))['artaSnapshot']['processingTime'])->toBe(3);
});

it('starts ARTA time for a complete online application at its receipt, before the appointment date',function(){
 // Scenario D: documents uploaded with the booking and later accepted by OSS. RA 11032 §9(b)(1) counts from receipt of the
 // complete application, so processing time starts at the upload, not at the later appointment, check-in or review.
 config(['services.appointment_lifecycle_integration'=>true]);
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['appointmentRequirements']=['Valid School ID','Duly accomplished request form'];$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 $booked=\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila');\Carbon\CarbonImmutable::setTestNow($booked);
 $day=\Carbon\CarbonImmutable::parse('2026-10-15','Asia/Manila');$slots=[];for($i=0;$i<30&&!$slots;$i++){$slots=\App\Support\AppointmentSlots::slots($day->toDateString(),'Office of Student Services');if(!$slots)$day=$day->addDay();}
 expect($slots)->not->toBeEmpty();
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $a=$this->verifiedPostJson('/api/appointments',['office'=>'Office of Student Services','date'=>$day->toDateString(),'time'=>$slots[0],'type'=>'Guest','name'=>'Online Applicant','email'=>'online.applicant@gmail.com','contact'=>'09123456789','serviceKey'=>'good_moral','attachments'=>[['name'=>'id.pdf','dataUrl'=>$pdf,'requirement'=>'Valid School ID'],['name'=>'form.pdf','dataUrl'=>$pdf,'requirement'=>'Duly accomplished request form']]])->assertCreated()->json('appointment');
 $timing='/api/personnel-assignments/appointment/'.$a['id'].'/timing';
 // Booked but not yet reviewed: the documents are not yet accepted as complete, so there is no deadline yet.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 09:30','Asia/Manila'));$h=outcomeQueueHeaders();
 $this->getJson($timing,$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 foreach([0=>'Valid School ID',1=>'Duly accomplished request form'] as $index=>$requirement){
  $revision=(int)DB::table('shared_appointments')->where('id',$a['id'])->value('revision');
  $this->patchJson('/api/appointments/'.$a['id'].'/documents/'.$index,['status'=>'Accepted','requirement'=>$requirement,'revision'=>$revision],$h)->assertOk();
 }
 $t=$this->getJson($timing,$h)->assertOk()->json('artaTiming');
 expect($t['status'])->toBe('calculated')
  ->and(\Carbon\CarbonImmutable::parse($t['processingStart'])->equalTo($booked))->toBeTrue()
  ->and($t['originalDeadline'])->toBe('2026-10-13T17:00:00+08:00')
  // The deadline falls before the appointment date: booking a later visit does not postpone processing time.
  ->and(\Carbon\CarbonImmutable::parse($t['originalDeadline'])->lessThan($day))->toBeTrue();
});

// ---- ARTA end of processing: issuance, soft-copy sending, final approval and release, through the real endpoints ----
function artaEndFixture(string $documentOutput,array $arta=[]): array {
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 config(['services.appointment_lifecycle_integration'=>true]);useOperationalArtaPolicyFixture('good_moral',1);
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']['documentOutput']=$documentOutput;$catalog['arta']=array_merge($catalog['arta'],$arta);DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $q=test()->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();lifecycleReceipt(test(),$q,$h);
 test()->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$h)->assertOk();test()->patchJson('/api/queue/'.$q['id'],['status'=>'Serving','serviceOutcome'=>'In Progress'],$h)->assertOk();test()->checkQueueRequirements($q['id'],$h);
 // Received Monday 10:00; one working day with the receipt day excluded: due Tuesday 17:00.
 return [$q,$h,lifecycleStaff('arta-end-head','SUPER_ADMIN')];
}
function artaEndTiming(string $kind,string $id,array $head): array {return test()->getJson('/api/personnel-assignments/'.$kind.'/'.$id.'/timing',$head)->assertOk()->json('artaTiming');}
function artaEndAt(string $value): \Carbon\CarbonImmutable {return \Carbon\CarbonImmutable::parse($value,'Asia/Manila');}

it('ends ARTA processing at the recorded official issuance of a physical document, not when it is marked ready, and keeps release separate',function(){
 [$q,$h,$head]=artaEndFixture('physical');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');$pickup='/api/service-records/'.$q['transactionId'].'/pickup';
 expect(artaEndTiming('transaction',$q['transactionId'],$head)['completedAt'])->toBeNull();
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 09:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson($pickup,['status'=>'Ready'],$h)->assertOk();
 // Prepared and marked ready, but not yet signed and issued: processing continues.
 $ready=artaEndTiming('transaction',$q['transactionId'],$head);
 expect($ready['completedAt'])->toBeNull()->and($ready['documentReadyAt'])->not->toBeNull()->and($ready['documentIssuedAt'])->toBeNull()->and($ready['processingRoute'])->toBe('physical');
 $issuance='/api/service-records/'.$q['transactionId'].'/issuance';
 $this->postJson($issuance,['issuanceReference'=>'DOC-1'],$h)->assertStatus(422);
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 11:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 // Only an Admin may record issuance; Super Admin and visitor tokens are refused.
 $this->postJson($issuance,['confirmSigned'=>true],$head)->assertForbidden();
 $this->postJson($issuance,['confirmSigned'=>true],['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])])->assertUnauthorized();
 $this->postJson($issuance,['confirmSigned'=>true,'issuanceReference'=>'DOC-1','issuedAt'=>'2026-10-12 10:00'],$h)->assertOk();
 // Recorded once with the server time; a client-sent time is ignored and a second recording is refused.
 $this->postJson($issuance,['confirmSigned'=>true],$h)->assertStatus(409);
 expect(DB::table('system_audit')->where('action','Recorded official document issuance')->count())->toBe(1);
 // Issued, not yet collected: processing has ended, the transaction still awaits release.
 $issued=artaEndTiming('transaction',$q['transactionId'],$head);
 expect(artaEndAt($issued['completedAt'])->equalTo(artaEndAt('2026-10-13 11:00')))->toBeTrue()->and($issued['processingEndEvent'])->toBe('document_issued')->and($issued['processingRoute'])->toBe('physical')
  ->and($issued['documentIssuedAt'])->toBe($issued['completedAt'])->and($issued['releasedAt'])->toBeNull()->and($issued['awaitingRelease'])->toBeTrue();
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.awaitingRelease',1)->assertJsonPath('counts.active',0)->assertJsonPath('counts.officiallyIssued',1);
 // The visitor's deadline view comes from the same engine as staff timing.
 $visitorDeadline=$this->getJson('/api/visits/'.$q['visitId'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])])->assertOk()->json('queue.processingDeadline');
 expect($visitorDeadline['status'])->toBe('calculated')->and(artaEndAt($visitorDeadline['deadline'])->equalTo(artaEndAt($issued['originalDeadline'])))->toBeTrue();
 $this->postJson('/api/arta-extensions/transaction/'.$q['transactionId'],['reason'=>'Synthetic extension reason','evidence'=>'Synthetic extension evidence','revision'=>0],$h)->assertStatus(409)->assertJsonPath('message','Processing time has already ended for this transaction, so an extension no longer applies.');
 // The client collects it on Thursday, two days after the deadline: processing time does not grow.
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-15 10:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson($pickup,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertOk();
 $released=artaEndTiming('transaction',$q['transactionId'],$head);$viaQueue=artaEndTiming('queue',$q['id'],$head);
 expect($released['completedAt'])->toBe($issued['completedAt'])->and(artaEndAt($released['releasedAt'])->equalTo(artaEndAt('2026-10-15 10:00')))->toBeTrue()
  ->and($released['overdue'])->toBeFalse()->and($released['awaitingRelease'])->toBeFalse()->and($viaQueue['completedAt'])->toBe($released['completedAt']);
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.state','completed_within_deadline');
 $report=$this->postJson('/api/arta-report',['format'=>'preview'],$head)->assertOk();
 $report->assertJsonPath('records.0.completedAt',$released['completedAt'])->assertJsonPath('records.0.documentIssuedAt',$released['completedAt'])->assertJsonPath('records.0.intakeType','walk-in')->assertJsonPath('counts.awaitingRelease',0)
  ->assertJsonPath('timeMeasures.artaProcessing.averageWorkingSeconds',9*3600);
 expect(artaEndAt($report->json('records.0.releasedAt'))->equalTo(artaEndAt('2026-10-15 10:00')))->toBeTrue();
});

it('ends ARTA processing for a soft copy only when it is actually sent, never at approval or the ready mark',function(){
 \Illuminate\Support\Facades\Queue::fake();
 [$q,$h,$head]=artaEndFixture('digital');$path='/api/queue/'.$q['id'];
 // SMTP must be configured for soft-copy sending; keep it local so the test never contacts a real mail server.
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');$record='/api/service-records/'.$q['transactionId'];
 $this->patchJson('/api/visits/'.$q['visitId'].'/delivery',['format'=>'digital'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token('queue.test@iskolarngbayan.pup.edu.ph')])->assertOk();
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 11:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson($record.'/pickup',['status'=>'Ready'],$h)->assertOk();
 // Approved and marked ready, but not sent: still processing, and no completion time is invented.
 $ready=artaEndTiming('transaction',$q['transactionId'],$head);
 expect($ready['completedAt'])->toBeNull()->and($ready['processingRoute'])->toBe('digital')->and($ready['documentIssuedAt'])->toBeNull()->and($ready['documentReadyAt'])->not->toBeNull()->and($ready['awaitingRelease'])->toBeFalse();
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.active',1)->assertJsonPath('counts.completed',0);
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 15:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $this->postJson($record.'/digital-document',['name'=>'document.pdf','dataUrl'=>$pdf],$h)->assertAccepted();
 expect(artaEndTiming('transaction',$q['transactionId'],$head)['completedAt'])->toBeNull();
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once();\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->first()->handle();
 $sent=artaEndTiming('transaction',$q['transactionId'],$head);
 expect(artaEndAt($sent['completedAt'])->equalTo(artaEndAt('2026-10-13 15:00')))->toBeTrue()->and($sent['processingEndEvent'])->toBe('document_sent')->and($sent['documentIssuedAt'])->toBe($sent['completedAt'])
  ->and($sent['overdue'])->toBeFalse()->and($sent['releasedAt'])->toBeNull()->and($sent['awaitingRelease'])->toBeTrue();
});

it('needs review instead of inventing a time when a released soft copy has no recorded sending time',function(){
 [$q,$h,$head]=artaEndFixture('digital');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');
 // Legacy record shape: completed as a soft copy, but the sending time was never stored.
 $row=DB::table('shared_transactions')->where('id',$q['transactionId'])->first();$t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 $t+=['deliveryFormat'=>'digital'];$t['pickupStatus']='Ready';$t['digitalDeliveryStatus']='Sent';$t['requestStatus']='Completed';$t['serviceFulfilledAt']=now()->toIso8601String();
 DB::table('shared_transactions')->where('id',$row->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t))]);
 $timing=artaEndTiming('transaction',$q['transactionId'],$head);
 expect($timing['completedAt'])->toBeNull()->and($timing['status'])->toBe('review_required')->and($timing['reason'])->toBe('The soft-copy sending time is not recorded.');
});

it('ends processing for a service without a document at the final approval, never an approval that was reopened',function(){
 [$q,$h,$head]=artaEndFixture('none');$path='/api/queue/'.$q['id'];
 // First approval Monday 11:00, reopened 11:30, approved again 16:00 (the visit stays within its operating day).
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 11:00'));$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],outcomeQueueHeaders())->assertOk();
 $first=artaEndTiming('queue',$q['id'],lifecycleStaff('arta-end-head','SUPER_ADMIN'));expect($first['processingEndEvent'])->toBe('approved')->and($first['processingRoute'])->toBe('no_document');
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 11:30'));$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'In Progress'],outcomeQueueHeaders())->assertOk();
 $reopened=artaEndTiming('queue',$q['id'],lifecycleStaff('arta-end-head','SUPER_ADMIN'));expect($reopened['completedAt'])->toBeNull()->and($reopened['processingEndEvent'])->toBeNull();
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 16:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $live=artaEndTiming('queue',$q['id'],$head);expect(artaEndAt($live['completedAt'])->equalTo(artaEndAt('2026-10-12 16:00')))->toBeTrue()->and($live['overdue'])->toBeFalse()->and($live['awaitingRelease'])->toBeTrue();
 // Live, before the visit is completed: processing is already complete, not active (no later backdating needed).
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.active',0)->assertJsonPath('counts.completed',1);
 // Completing the visit later does not move the end of processing.
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 16:45'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $q=$this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$h)->assertOk()->json('queue');
 $final=artaEndTiming('transaction',$q['transactionId'],$head);
 expect($final['completedAt'])->toBe($live['completedAt'])->and($final['overdue'])->toBeFalse()->and(artaEndAt($final['releasedAt'])->equalTo(artaEndAt('2026-10-12 16:45')))->toBeTrue()
  ->and(artaEndAt($final['decisionAt'])->equalTo(artaEndAt('2026-10-12 16:00')))->toBeTrue()->and($final['awaitingRelease'])->toBeFalse();
 // Days later the saved result is unchanged.
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-15 10:00'));$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 expect(artaEndTiming('transaction',$q['transactionId'],$head)['completedAt'])->toBe($live['completedAt']);
 // The visit history was carried onto the record created at completion, so both views agree.
 $t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);
 expect(array_column($t['requestStatusHistory'],'to'))->toBe(['In Progress','Approved','In Progress','Approved','Completed']);
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.state','completed_within_deadline');
});

it('uses the earlier server-recorded receipt over a later manual time when the deadline is first saved',function(){
 // A fee applies, so no deadline can be saved until the payment is received. Meanwhile the requirement tick (10:00) is
 // removed, a later manual receipt time (14:00) is recorded, and the tick is restored before the payment arrives.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);$catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['walkinRequirements']=['Identity document'];$catalog['arta']['paymentRequirement']='required';DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$h)->assertOk();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$h)->assertOk();$this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$h)->assertOk();
 $tick=fn(string $item,bool $on)=>$this->patchJson('/api/queue/'.$q['id'].'/requirements',['serviceKey'=>'good_moral','requirement'=>$item,'checked'=>$on,'physicalReceipt'=>true],outcomeQueueHeaders())->assertOk();
 $tick('Identity document',true);$tick('Identity document',false);
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 14:30'));
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>artaEndAt('2026-10-12 14:00')->toIso8601String(),'evidence'=>'Synthetic manual ledger 555','revision'=>0],outcomeQueueHeaders())->assertOk();
 expect(isset(json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload')),true)['originalDeadline']))->toBeFalse();
 $tick('Identity document',true);
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 15:00'));$tick(\App\Support\QueueData::PAYMENT_REQUIREMENT,true);
 artaEndTiming('queue',$q['id'],lifecycleStaff('arta-end-head','SUPER_ADMIN'));
 $original=lifecycleOriginal($q['assignmentKey']);
 expect(artaEndAt($original['input']['requirementsReceivedAt'])->equalTo(artaEndAt('2026-10-12 10:00')))->toBeTrue()->and($original['evidence']['requirements']['source'])->toBe('derived')
  ->and(artaEndAt($original['supersededManualEvidence']['requirements']['eventAt'])->equalTo(artaEndAt('2026-10-12 14:00')))->toBeTrue()
  ->and(artaEndAt($original['input']['paymentReceivedAt'])->equalTo(artaEndAt('2026-10-12 15:00')))->toBeTrue();
 // The manual entry itself stays in the evidence history.
 $payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload')),true);
 expect(collect($payload['history'])->contains(fn($e)=>($e['evidence']??null)==='Synthetic manual ledger 555'))->toBeTrue();
});

it('flags a deadline saved from a manual time when an earlier server receipt is restored afterwards',function(){
 // A fee applies. The requirement tick (10:00) is removed, a later manual time (14:00) is recorded, and the payment (15:00)
 // lets the deadline be saved from that manual time. Restoring the 10:00 tick afterwards is never applied silently.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-12 10:00','Asia/Manila'));
 useOperationalArtaPolicyFixture('good_moral',1);$catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['walkinRequirements']=['Identity document'];$catalog['arta']['paymentRequirement']='required';DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $q=$this->verifiedPostJson('/api/visits',walkInData())->assertCreated()->json('queue');$h=outcomeQueueHeaders();
 $this->postJson('/api/personnel-assignments/queue/'.$q['id'],['revision'=>0],$h)->assertOk();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$h)->assertOk();$this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$h)->assertOk();
 $tick=fn(string $item,bool $on)=>$this->patchJson('/api/queue/'.$q['id'].'/requirements',['serviceKey'=>'good_moral','requirement'=>$item,'checked'=>$on,'physicalReceipt'=>true],outcomeQueueHeaders())->assertOk();
 $tick('Identity document',true);$tick('Identity document',false);
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 14:30'));
 $this->postJson('/api/receipt-evidence/queue/'.$q['id'],['kind'=>'requirements','eventAt'=>artaEndAt('2026-10-12 14:00')->toIso8601String(),'evidence'=>'Synthetic manual ledger 556','revision'=>0],outcomeQueueHeaders())->assertOk();
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 15:00'));$tick(\App\Support\QueueData::PAYMENT_REQUIREMENT,true);
 $head=lifecycleStaff('arta-end-head','SUPER_ADMIN');artaEndTiming('queue',$q['id'],$head);
 $saved=lifecycleOriginal($q['assignmentKey']);expect(artaEndAt($saved['input']['requirementsReceivedAt'])->equalTo(artaEndAt('2026-10-12 14:00')))->toBeTrue();
 $tick('Identity document',true);
 $timing=artaEndTiming('queue',$q['id'],$head);
 expect($timing['status'])->toBe('review_required')->and($timing['reason'])->toBe('The office records show an earlier receipt than the manual time used for this deadline. Report it for a reviewed correction.')
  ->and($timing['originalDeadline'])->toBe($saved['result']['deadline']);
 // The saved deadline and its inputs are unchanged; only a reviewed correction can change them.
 expect(lifecycleOriginal($q['assignmentKey']))->toEqual($saved);
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.review_required',1);
});

it('flags a deadline saved from a manual time when an uploaded requirement marked for correction is accepted again',function(){
 // An online upload is marked "Needs correction", a later manual receipt time is recorded (saving the deadline), and the
 // same upload is then accepted again: its earlier upload time is never applied silently.
 config(['services.appointment_lifecycle_integration'=>true]);
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['appointmentRequirements']=['Valid School ID','Duly accomplished request form'];$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 operationalizeArtaFixture();
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 10:00'));
 $day=\Carbon\CarbonImmutable::parse('2026-10-15','Asia/Manila');$slots=[];for($i=0;$i<30&&!$slots;$i++){$slots=\App\Support\AppointmentSlots::slots($day->toDateString(),'Office of Student Services');if(!$slots)$day=$day->addDay();}
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $a=$this->verifiedPostJson('/api/appointments',['office'=>'Office of Student Services','date'=>$day->toDateString(),'time'=>$slots[0],'type'=>'Guest','name'=>'Online Applicant','email'=>'online.applicant@gmail.com','contact'=>'09123456789','serviceKey'=>'good_moral','attachments'=>[['name'=>'id.pdf','dataUrl'=>$pdf,'requirement'=>'Valid School ID'],['name'=>'form.pdf','dataUrl'=>$pdf,'requirement'=>'Duly accomplished request form']]])->assertCreated()->json('appointment');
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 09:30'));$h=outcomeQueueHeaders();
 $review=function(int $index,string $requirement,string $status)use($a){$revision=(int)DB::table('shared_appointments')->where('id',$a['id'])->value('revision');$this->patchJson('/api/appointments/'.$a['id'].'/documents/'.$index,['status'=>$status,'requirement'=>$requirement,'revision'=>$revision,'reason'=>'Synthetic review note'],outcomeQueueHeaders())->assertOk();};
 $review(0,'Valid School ID','Accepted');$review(1,'Duly accomplished request form','Needs correction');
 $this->postJson('/api/personnel-assignments/appointment/'.$a['id'],['revision'=>0],$h)->assertOk();
 $this->postJson('/api/receipt-evidence/appointment/'.$a['id'],['kind'=>'requirements','eventAt'=>artaEndAt('2026-10-13 09:15')->toIso8601String(),'evidence'=>'Synthetic manual ledger 557','revision'=>0],$h)->assertOk();
 $saved=lifecycleOriginal('appointment:'.$a['id']);expect(artaEndAt($saved['input']['requirementsReceivedAt'])->equalTo(artaEndAt('2026-10-13 09:15')))->toBeTrue();
 // The same upload (sent Monday 10:00) is accepted again.
 $review(1,'Duly accomplished request form','Accepted');
 $timing=artaEndTiming('appointment',$a['id'],lifecycleStaff('arta-end-head','SUPER_ADMIN'));
 expect($timing['status'])->toBe('review_required')->and($timing['reason'])->toBe('The office records show an earlier receipt than the manual time used for this deadline. Report it for a reviewed correction.')
  ->and(lifecycleOriginal('appointment:'.$a['id']))->toEqual($saved);
});

it('measures appointment waiting, queue waiting and on-site time separately from ARTA processing time',function(){
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 10:00'));
 $day=\Carbon\CarbonImmutable::parse('2026-10-15','Asia/Manila');$slots=[];for($i=0;$i<30&&!$slots;$i++){$slots=\App\Support\AppointmentSlots::slots($day->toDateString(),'Office of Student Services');if(!$slots)$day=$day->addDay();}
 $a=$this->verifiedPostJson('/api/appointments',['office'=>'Office of Student Services','date'=>$day->toDateString(),'time'=>$slots[0],'type'=>'Guest','name'=>'Timed Applicant','email'=>'timed.applicant@gmail.com','contact'=>'09123456789','serviceKey'=>'good_moral','attachments'=>[['name'=>'id.pdf','dataUrl'=>'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),'requirement'=>'Valid School ID'],['name'=>'form.pdf','dataUrl'=>'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),'requirement'=>'Duly accomplished request form']]])->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],outcomeQueueHeaders())->assertOk();
 // Booked Monday 10:00, checked in Tuesday 10:30, called 10:50, visit ended 11:20.
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 10:30'));$h=outcomeQueueHeaders();
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],$h)->assertOk()->json('queue');
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 10:50'));$this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],outcomeQueueHeaders())->assertOk();$this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],outcomeQueueHeaders())->assertOk();$this->checkQueueRequirements($q['id'],outcomeQueueHeaders());
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 11:20'));$this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],outcomeQueueHeaders())->assertOk();
 $measures=$this->getJson('/api/arta-dashboard',lifecycleStaff('arta-end-head','SUPER_ADMIN'))->assertOk()->assertJsonPath('counts.appointment',1)->json('timeMeasures');
 expect($measures['appointmentWaiting'])->toMatchArray(['averageSeconds'=>24*3600+1800,'count'=>1])
  ->and($measures['queueWaiting'])->toMatchArray(['averageSeconds'=>20*60,'count'=>1])
  ->and($measures['onSiteTime'])->toMatchArray(['averageSeconds'=>50*60,'count'=>1])
  ->and($measures)->not->toHaveKey('totalClientTime');
 $this->getJson('/api/arta-dashboard?transactionType=walk-in',lifecycleStaff('arta-end-head','SUPER_ADMIN'))->assertOk()->assertJsonPath('counts.total',0)->assertJsonPath('timeMeasures.appointmentWaiting.count',0);
});

it('flags a physical document released without a recorded official issuance instead of using the release or ready time',function(){
 [$q,$h,$head]=artaEndFixture('physical');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');$pickup='/api/service-records/'.$q['transactionId'].'/pickup';
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 11:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson($pickup,['status'=>'Ready'],$h)->assertOk();$this->patchJson($pickup,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertOk();
 $this->postJson('/api/service-records/'.$q['transactionId'].'/issuance',['confirmSigned'=>true],$h)->assertStatus(409);
 $timing=artaEndTiming('transaction',$q['transactionId'],$head);
 expect($timing['completedAt'])->toBeNull()->and($timing['status'])->toBe('review_required')->and($timing['reason'])->toBe('The official issuance of the signed document is not recorded.')
  ->and($timing['releasedAt'])->not->toBeNull()->and($timing['documentReadyAt'])->not->toBeNull();
});
it('refuses to record physical issuance for a soft-copy request or without signed confirmation',function(){
 [$q,$h,$head]=artaEndFixture('both');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');$id=$q['transactionId'];
 $this->postJson('/api/service-records/'.$id.'/issuance',['confirmSigned'=>true],$h)->assertStatus(409);
 $this->patchJson('/api/service-records/'.$id.'/pickup',['status'=>'Ready'],$h)->assertOk();
 $row=DB::table('shared_transactions')->where('id',$id)->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$data['deliveryFormat']='digital';DB::table('shared_transactions')->where('id',$id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);
 $this->postJson('/api/service-records/'.$id.'/issuance',['confirmSigned'=>true],$h)->assertStatus(409)->assertJsonPath('message','The visitor chose a soft copy. Its successful sending is the issuance.');
 $this->postJson('/api/service-records/'.$id.'/issuance',['confirmSigned'=>true],[])->assertUnauthorized();
 expect(artaEndTiming('transaction',$id,$head)['completedAt'])->toBeNull();
});
it('ends processing at the written disapproval and keeps its reason and responsible staff',function(){
 [$q,$h,$head]=artaEndFixture('physical');
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 14:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving','serviceOutcome'=>'Disapproved','outcomeReason'=>'Applicant is not enrolled this term']+outcomeDisapprovalApproval(),$h)->assertOk();
 $timing=artaEndTiming('queue',$q['id'],$head);
 expect($timing['processingEndEvent'])->toBe('written_disapproval')->and($timing['disapproval']['reason'])->toBe('Applicant is not enrolled this term')
  ->and($timing['disapproval']['by'])->toBe('Queue Fixture')->and(artaEndAt($timing['disapproval']['at'])->equalTo(artaEndAt('2026-10-12 14:00')))->toBeTrue()
  ->and($timing['disapproval']['supervisorApproval']['immediateSupervisor'])->toBe('Outcome Supervisor')->and($timing['disapproval']['supervisorApproval']['approvalEvidenceReference'])->toBe('Signed approval memo 77')
  ->and($timing['automaticApproval']['status'])->toBe('not_applicable');
 // The system audit names the approving supervisor and the written approval reference.
 $audit=DB::table('system_audit')->where('action','Transaction status changed')->latest('created_at')->first();$changes=collect(json_decode($audit->changes,true))->pluck('to','field');
 expect($changes['Status'])->toBe('Declined')->and($changes['Approved by immediate supervisor'])->toBe('Outcome Supervisor (OSS Immediate Supervisor)')->and($changes['Written approval reference'])->toBe('Signed approval memo 77')
  ->and(collect(json_decode(DB::table('transaction_lifecycles')->value('history'),true))->last()['supervisorApproval']['immediateSupervisorId'])->toBe('outcome-supervisor');
});
it('shows a document-pickup visit the original transaction deadline instead of an unstarted clock',function(){
 [$q,$h,$head]=artaEndFixture('physical');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$h)->assertOk();
 $this->postJson('/api/service-records/'.$q['transactionId'].'/issuance',['confirmSigned'=>true],$h)->assertOk();
 $original=artaEndTiming('queue',$q['id'],$head);
 $pickup=$this->postJson('/api/visits/'.$q['visitId'].'/pickup',[],['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])])->assertCreated()->json('queue');
 $shown=$this->getJson('/api/visits/'.$pickup['visitId'],['X-Visitor-Token'=>\App\Support\VisitorAccess::token(walkInData()['email'])])->assertOk()->json('queue.processingDeadline');
 expect($shown['status'])->toBe('calculated')->and(artaEndAt($shown['deadline'])->equalTo(artaEndAt($original['originalDeadline'])))->toBeTrue();
 // Staff timing endpoints still refuse the pickup visit itself; the original transaction is the subject.
 $this->getJson('/api/receipt-evidence/queue/'.$pickup['id'],outcomeQueueHeaders())->assertStatus(409);
});
it('reads a disapproval recorded on the service record (the Admin transaction dialog) for the visit, dashboard and report alike',function(){
 [$q,$h,$head]=artaEndFixture('physical');
 $q=$this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$h)->assertOk()->json('queue');
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-12 15:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $record=DB::table('shared_transactions')->where('id',$q['transactionId'])->first();$revision=(int)(json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true)['requestStatusRevision']??0);
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/request-status',['status'=>'Declined','reason'=>'Applicant is not enrolled this term','revision'=>$revision],$h)->assertUnprocessable();
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/request-status',['status'=>'Declined','reason'=>'Applicant is not enrolled this term','revision'=>$revision]+outcomeDisapprovalApproval(),$h)->assertOk();
 // The visit copy carries only the status; the record holds the dated decision. Both views must agree.
 foreach([['queue',$q['id']],['transaction',$q['transactionId']]] as [$kind,$id]){$timing=artaEndTiming($kind,$id,$head);
  expect($timing['status'])->toBe('calculated')->and($timing['processingEndEvent'])->toBe('written_disapproval')->and(artaEndAt($timing['terminalAt'])->equalTo(artaEndAt('2026-10-12 15:00')))->toBeTrue()
   ->and($timing['disapproval']['reason'])->toBe('Applicant is not enrolled this term')->and($timing['disapproval']['supervisorApproval']['immediateSupervisor'])->toBe('Outcome Supervisor');}
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.disapproved',1)->assertJsonPath('counts.review_required',0);
 $report=$this->postJson('/api/arta-report',['format'=>'preview'],$head)->assertOk();$report->assertJsonPath('counts.disapproved',1);
});
it('never approves an overdue request automatically and only reports whether Section 10 needs a determination',function($coverage,$expected){
 [$q,$h,$head]=artaEndFixture('none',$coverage?['automaticApprovalCoverage'=>$coverage]:[]);$expectedReview=in_array($expected,['potentially_eligible','overdue_undetermined'],true)?1:0;
 // Due Tuesday 17:00; no decision by Wednesday 10:00.
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-14 10:00'));$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $timing=artaEndTiming('queue',$q['id'],$head);
 expect($timing['overdue'])->toBeTrue()->and($timing['completedAt'])->toBeNull()->and($timing['automaticApproval']['status'])->toBe($expected)->and($timing['automaticApproval']['basis'])->toContain('Rule VIII')
  ->and($timing['automaticApproval']['note'])->toContain('declared by ARTA under IRR Rule VIII §4');
 $queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
 expect($queue['requestStatus']??null)->not->toBe('Approved');
 $this->getJson('/api/arta-dashboard',$head)->assertOk()->assertJsonPath('counts.automaticApprovalReview',$expectedReview)->assertJsonPath('counts.automaticApprovalPotential',$expected==='potentially_eligible'?1:0)->assertJsonPath('counts.overdue',1);
})->with([
 'coverage not validated'=>[null,'overdue_undetermined'],
 'covered but undocumented'=>[['status'=>'covered_original_application','category'=>'certification'],'overdue_undetermined'],
 'validated as covered'=>[['status'=>'covered_original_application','category'=>'certification','authorityName'=>'Synthetic Legal Officer','authorityDesignation'=>'University Legal Counsel','validationReference'=>'Legal Memo 2026-14','determinationDate'=>'2026-10-01','basis'=>'Original application for a certification under the Charter'],'potentially_eligible'],
 'validated as not covered'=>[['status'=>'not_covered','authorityName'=>'Synthetic Legal Officer','authorityDesignation'=>'University Legal Counsel','validationReference'=>'Legal Memo 2026-15','determinationDate'=>'2026-10-01','basis'=>'Not a license, clearance, permit, certification or authorization'],'overdue_not_covered'],
]);
it('reconciles a historical physical issuance only from evidence by a Super Admin, once, without touching ready or release records',function(){
 [$q,$h,$head]=artaEndFixture('physical');$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Approved'],$h)->assertOk();
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');$id=$q['transactionId'];$pickup='/api/service-records/'.$id.'/pickup';
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-13 09:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson($pickup,['status'=>'Ready'],$h)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-15 10:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $this->patchJson($pickup,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(artaEndAt('2026-10-16 09:00'));$h=outcomeQueueHeaders();$head=lifecycleStaff('arta-end-head','SUPER_ADMIN');
 $before=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$id)->value('payload')),true);
 $stored=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload');
 $timing=artaEndTiming('transaction',$id,$head);
 expect($timing['status'])->toBe('review_required')->and($timing['issuanceReconciliation']['available'])->toBeTrue()->and($timing['issuanceReconciliation']['recordId'])->toBe($id);
 $url='/api/service-records/'.$id.'/issuance-reconciliation';
 $valid=['issuedAt'=>artaEndAt('2026-10-13 11:00')->toIso8601String(),'responsibleStaffName'=>'Records Officer A','evidenceReference'=>'Release logbook p. 14','evidence'=>'Logbook entry signed by the officer at 11:00 on 13 Oct','confirmVerified'=>true];
 $this->postJson($url,$valid,$h)->assertForbidden();
 $this->postJson($url,array_diff_key($valid,['evidence'=>1]),$head)->assertUnprocessable();
 $this->postJson($url,array_diff_key($valid,['confirmVerified'=>1]),$head)->assertUnprocessable();
 $this->postJson($url,['issuedAt'=>artaEndAt('2026-10-15 12:00')->toIso8601String()]+$valid,$head)->assertStatus(422)->assertJsonPath('message','The issuance cannot be later than the recorded release to the client.');
 $this->postJson($url,['issuedAt'=>artaEndAt('2026-10-11 12:00')->toIso8601String()]+$valid,$head)->assertStatus(422)->assertJsonPath('message','The issuance cannot be earlier than the visit registration.');
 expect(artaEndTiming('transaction',$id,$head)['status'])->toBe('review_required');
 $this->postJson($url,$valid,$head)->assertOk();
 $this->postJson($url,$valid,$head)->assertStatus(409);
 $this->postJson('/api/service-records/'.$id.'/issuance',['confirmSigned'=>true],$h)->assertStatus(409);
 $after=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$id)->value('payload')),true);
 foreach(['documentReadyAt','documentReleasedAt','requestStatusHistory','pickupStatus','serviceFulfilledAt'] as $field)expect($after[$field]??null)->toBe($before[$field]??null);
 expect($after['documentIssuanceSource'])->toBe('historical_reconciliation')->and($after['documentIssuanceReconciliation']['evidenceReference'])->toBe('Release logbook p. 14')->and($after['documentIssuanceReconciliation']['recordedById'])->toBe('arta-end-head');
 $reconciled=artaEndTiming('transaction',$id,$head);
 expect(artaEndAt($reconciled['completedAt'])->equalTo(artaEndAt('2026-10-13 11:00')))->toBeTrue()->and($reconciled['issuanceSource'])->toBe('historical_reconciliation')->and($reconciled['overdue'])->toBeFalse()
  ->and($reconciled)->not->toHaveKey('issuanceReconciliation')->and($reconciled['originalDeadline'])->toBe($timing['originalDeadline']);
 expect(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('receipt_evidence_payload'))->toBe($stored);
 $audit=DB::table('system_audit')->where('action','Reconciled historical document issuance')->get();
 expect($audit)->toHaveCount(1)->and($audit[0]->actor_id)->toBe('arta-end-head')->and($audit[0]->changes)->toContain('Release logbook p. 14');
 $this->getJson('/api/arta-monitor',$head)->assertOk()->assertJsonPath('transactions.0.state','completed_within_deadline');
 $this->postJson('/api/arta-report',['format'=>'preview'],$head)->assertOk()->assertJsonPath('records.0.completedAt',$reconciled['completedAt']);
});

it('applies the receipt-day convention from one policy function',function(){
 expect(\App\Support\ArtaCountingPolicy::excludesReceiptDate(['assessmentScope'=>'operational','receiptDayRule'=>'exclude_receipt_date'],true))->toBeTrue()
  ->and(\App\Support\ArtaCountingPolicy::excludesReceiptDate(['assessmentScope'=>'officially_confirmed','receiptDayRule'=>'include_receipt_date']))->toBeFalse()
  ->and(\App\Support\ArtaCountingPolicy::excludesReceiptDate(['assessmentScope'=>'officially_confirmed','receiptDayRule'=>'exclude_receipt_date']))->toBeTrue()
  ->and(\App\Support\ArtaCountingPolicy::excludesReceiptDate(['assessmentScope'=>'legacy_snapshot','receiptDayRule'=>'legacy_receipt_day_inclusive']))->toBeFalse();
});
