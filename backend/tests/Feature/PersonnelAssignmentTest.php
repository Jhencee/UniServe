<?php
use App\Support\{StaffAuth,QueueData};
use Illuminate\Support\Facades\{DB,Hash,Crypt};
use Illuminate\Foundation\Testing\DatabaseTransactions;
uses(DatabaseTransactions::class);
beforeEach(function(){
 \Tests\Support\LegacySchema::create();
 foreach(['head'=>'SUPER_ADMIN','one'=>'ADMIN','two'=>'ADMIN','inactive'=>'ADMIN'] as $id=>$role)DB::table('staff_users')->insert(['id'=>$id,'username'=>'assignment.'.$id,'full_name'=>$id,'role'=>$role,'is_active'=>$id!=='inactive','password_hash'=>Hash::make('FixturePassword123')]);
 $q=['id'=>'Qassignment','visitId'=>'VIS-ASSIGN01','assignmentKey'=>'queue:Qassignment','serviceKey'=>'good_moral','serviceLabel'=>'Good Moral','source'=>'Walk-in','status'=>'Waiting','visitorType'=>'Student'];
 DB::table('queues')->insert(['id'=>$q['id'],'source'=>'Walk-in','status'=>'Waiting','portal_payload'=>QueueData::write($q),'created_at'=>now(),'updated_at'=>now()]);
});
function assignHeaders($id){return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id',$id)->first())];}
it('allows head assignment and reasoned reassignment and preserves audited history',function(){
 $head=assignHeaders('head');$url='/api/personnel-assignments/queue/Qassignment';
 $this->postJson($url,['personnelId'=>'one','revision'=>0],$head)->assertOk()->assertJsonPath('transaction.assignedId','one');
 $this->postJson($url,['personnelId'=>'two','revision'=>1],$head)->assertUnprocessable();
 $this->postJson($url,['personnelId'=>'two','revision'=>1,'reason'=>'Workload changed'],$head)->assertOk()->assertJsonPath('transaction.history.1.previousId','one')->assertJsonPath('transaction.history.1.assignedBy','head');
 expect(DB::table('system_audit')->where('action','Personnel reassigned')->count())->toBe(1);
});
it('accepts once and blocks stale acceptance and unauthorized reassignment',function(){
 $url='/api/personnel-assignments/queue/Qassignment';$one=assignHeaders('one');$two=assignHeaders('two');
 $this->postJson($url,['personnelId'=>'two','revision'=>0],$one)->assertForbidden();
 $this->postJson($url,['revision'=>0],$one)->assertOk()->assertJsonPath('transaction.assignedId','one');
 $this->postJson($url,['revision'=>0],$two)->assertConflict();
 $this->postJson($url,['revision'=>1],$two)->assertConflict();
 $this->postJson($url,['personnelId'=>'inactive','revision'=>1,'reason'=>'Other staff unavailable'],assignHeaders('head'))->assertUnprocessable();
});
it('shows assigned and unassigned records and joins completion by stable key',function(){
 $h=assignHeaders('head');$this->getJson('/api/personnel-assignments',$h)->assertOk()->assertJsonPath('transactions.0.assignedId',null);
 $this->postJson('/api/personnel-assignments/queue/Qassignment',['personnelId'=>'one','revision'=>0],$h)->assertOk();
 $txn=['id'=>'Tassignment','code'=>'TX123','service'=>'good_moral','assignmentKey'=>'queue:Qassignment','status'=>'Completed','entryMethod'=>'Walk-in'];
 DB::table('shared_transactions')->insert(['id'=>$txn['id'],'queue_id'=>'Qassignment','payload'=>Crypt::encryptString(json_encode($txn)),'created_at'=>now(),'updated_at'=>now()]);
 $this->getJson('/api/personnel-assignments',$h)->assertOk()->assertJsonCount(1,'transactions')->assertJsonPath('transactions.0.assignedId','one')->assertJsonPath('transactions.0.reference','TX123');
 $this->getJson('/api/personnel-assignments',assignHeaders('two'))->assertOk()->assertJsonPath('transactions.0.assignedId','one');
});
it('rejects personnel without confidential access for confidential services',function(){
 $row=DB::table('queues')->where('id','Qassignment')->first();$q=QueueData::read($row->portal_payload);$q['serviceKey']='concern';$q['serviceLabel']='Concern';
 DB::table('queues')->where('id',$row->id)->update(['portal_payload'=>QueueData::write($q)]);
 $this->postJson('/api/personnel-assignments/queue/Qassignment',['personnelId'=>'one','revision'=>0],assignHeaders('head'))->assertUnprocessable();
});
it('moves confidential case access to the Admin a confidential transaction is assigned, reassigned or returned to',function(){
 $row=DB::table('queues')->where('id','Qassignment')->first();$q=QueueData::read($row->portal_payload);$q['serviceKey']='concern';$q['serviceLabel']='Concern';
 DB::table('queues')->where('id',$row->id)->update(['portal_payload'=>QueueData::write($q)]);
 DB::table('staff_users')->whereIn('id',['one','two'])->update(['confidential_access'=>true]);
 $url='/api/personnel-assignments/queue/Qassignment';$head=assignHeaders('head');$holder=fn()=>DB::table('confidential_cases')->where('id','queue:Qassignment')->value('assigned_admin_id');
 $this->postJson($url,['personnelId'=>'one','revision'=>0],$head)->assertOk();
 expect($holder())->toBe('one');
 $this->postJson($url.'/take-over',['revision'=>1,'reason'=>'Needs head review'],$head)->assertOk();
 expect($holder())->toBe('head');
 $this->postJson($url,['personnelId'=>'two','revision'=>2,'reason'=>'Review finished'],$head)->assertOk()->assertJsonPath('transaction.history.2.action','returned to Admin');
 expect($holder())->toBe('two');
});
it('records qualifying suspension intervals with agency-head evidence and no deadline adjustment',function(){
 $queue=QueueData::read(DB::table('queues')->where('id','Qassignment')->value('portal_payload'));$queue['email']='applicant@example.edu';DB::table('queues')->where('id','Qassignment')->update(['portal_payload'=>QueueData::write($queue)]);
 DB::table('staff_users')->where('id','head')->update(['arta_agency_head'=>true,'arta_authority_designation'=>'Agency Head','arta_authority_reference'=>'Institutional designation 123']);
 $payload=['version'=>1,'key'=>'queue:Qassignment','history'=>[]];DB::table('personnel_assignments')->insert(['id'=>'queue:Qassignment','staff_id'=>'one','staff_name'=>'one','history'=>'[]','receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload)),'receipt_evidence_revision'=>0,'created_at'=>now(),'updated_at'=>now()]);
 $url='/api/arta-suspensions/queue/Qassignment';$start=now()->subHour()->toIso8601String();$end=now()->subMinutes(30)->toIso8601String();$base=['revision'=>0,'circumstance'=>'system_failure','startAt'=>$start,'endAt'=>$end,'supportingEvidence'=>'Incident report evidence reference 123','authorizationReference'=>'Emergency authorization reference 123'];
 $this->postJson($url,$base,assignHeaders('one'))->assertForbidden();$this->postJson($url,$base,assignHeaders('head'))->assertUnprocessable();
 $data=$base+['agencyHeadCertificationReference'=>'Agency head certification document 123'];$result=$this->postJson($url,$data,assignHeaders('head'))->assertOk()->assertJsonPath('deadlineAdjustmentApplied',false)->assertJsonPath('suspension.deadlineAdjustmentApplied',false)->assertJsonPath('suspension.notificationStatus','pending');
 $this->getJson($url,assignHeaders('head'))->assertOk()->assertJsonPath('revision',1)->assertJsonPath('history.0.deadlineAdjustmentApplied',false)->assertJsonPath('history.0.notificationStatus','pending');$notice=DB::table('notification_outbox')->where('kind','arta-suspension')->first();expect($notice)->not->toBeNull()->and(\App\Support\PrivateNotification::read($notice)['body'])->toContain('deadline is not adjusted');
 DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode(['revision'=>0,'weekly'=>array_map(fn()=>['open'=>false,'start'=>'','end'=>''],range(0,6)),'lunch'=>['enabled'=>false,'start'=>'','end'=>''],'days'=>[]])]);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andReturn(null);config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);$this->artisan('notifications:send')->assertSuccessful();
 $sentAt=DB::table('notification_outbox')->where('id',$notice->id)->value('sent_at');$this->getJson($url,assignHeaders('head'))->assertOk()->assertJsonPath('history.0.notificationStatus','sent')->assertJsonPath('history.0.notificationSentAt',$sentAt);expect($sentAt)->not->toBeNull();
});
it('applies a recorded suspension only under the explicit verified calculation rule and preserves the original deadline',function(){
 $now=\Carbon\CarbonImmutable::parse('2026-12-06 10:00','Asia/Manila');\Carbon\CarbonImmutable::setTestNow($now);
 try{
  $queue=QueueData::read(DB::table('queues')->where('id','Qassignment')->value('portal_payload'));$queue['email']='applicant@example.edu';
  // Current operational policy (the retired synthetic policy is no longer accepted); its captured suspension rule is qualifying_statutory_intervals_only.
  config(['services.arta_counting_policy_version'=>'office-calendar-operational-v1','services.arta_local_mock_data'=>false]);
  $service=['serviceKey'=>'good_moral','classification'=>'Simple','processingDuration'=>['workingDays'=>0,'hours'=>2,'minutes'=>0],'processingTime'=>2,'processingUnit'=>'Hours','paymentRequirement'=>'not_required','countingPolicy'=>\App\Support\ArtaCountingPolicy::transactionSnapshot()];
  expect($service['countingPolicy']['suspensionRule'])->toBe('qualifying_statutory_intervals_only');
  $queue['artaSnapshot']=$service;DB::table('queues')->where('id','Qassignment')->update(['portal_payload'=>QueueData::write($queue)]);
  $policy=$service['countingPolicy'];$calendar=['effectiveDate'=>'2026-01-01','verified'=>true,'verificationSource'=>'official','timezone'=>'Asia/Manila','weekly'=>[['open'=>false,'start'=>null,'end'=>null],['open'=>true,'start'=>'09:00','end'=>'17:00'],['open'=>true,'start'=>'09:00','end'=>'17:00'],['open'=>true,'start'=>'09:00','end'=>'17:00'],['open'=>true,'start'=>'09:00','end'=>'17:00'],['open'=>true,'start'=>'09:00','end'=>'17:00'],['open'=>false,'start'=>null,'end'=>null]],'breaks'=>[['start'=>'12:00','end'=>'13:00']],'days'=>[]];
  $input=['service'=>$service,'policy'=>$policy,'evidenceStatus'=>'verified','requirementsReceivedAt'=>'2026-10-12T10:00:00+08:00','paymentReceivedAt'=>null,'calendarVersions'=>[$calendar],'deadlineCalculationVersion'=>5,'asOf'=>'2026-10-12T10:00:00+08:00','completedAt'=>null];$original=\App\Support\ArtaDeadlineCalculator::calculate($input);
  $payload=['version'=>1,'key'=>'queue:Qassignment','history'=>[],'originalDeadline'=>['input'=>$input,'result'=>$original,'evidence'=>['requirements'=>['kind'=>'requirements','eventAt'=>$input['requirementsReceivedAt']]],'evidenceRevision'=>0,'transferRevision'=>0,'establishedAt'=>'2026-10-12T10:00:00+08:00']];
  DB::table('staff_users')->where('id','head')->update(['arta_agency_head'=>true,'arta_authority_designation'=>'Agency Head','arta_authority_reference'=>'Institutional designation 123']);
  DB::table('personnel_assignments')->insert(['id'=>'queue:Qassignment','staff_id'=>'one','staff_name'=>'one','revision'=>0,'history'=>'[]','receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload)),'receipt_evidence_revision'=>0,'created_at'=>now(),'updated_at'=>now()]);
  $entry=['circumstance'=>'disaster_document_damage','startAt'=>'2026-10-12T10:00:00+08:00','endAt'=>'2026-10-12T12:00:00+08:00','supportingEvidence'=>'Synthetic damage incident record 123','authorizationReference'=>'Synthetic authorization reference 123'];
  $result=$this->postJson('/api/arta-suspensions/queue/Qassignment',['revision'=>0]+$entry,assignHeaders('head'))->assertOk()->assertJsonPath('deadlineAdjustmentApplied',true)->assertJsonPath('suspension.adjustedDeadline','2026-10-12T15:00:00+08:00')->json();
  $timing=$this->getJson('/api/personnel-assignments/queue/Qassignment/timing',assignHeaders('head'))->assertOk()->json('artaTiming');
  $saved=json_decode(Crypt::decryptString(DB::table('personnel_assignments')->where('id','queue:Qassignment')->value('receipt_evidence_payload')),true);
  expect($timing['originalDeadline'])->toBe($original['deadline'])->and($timing['suspensionAdjustedDeadline'])->toBe('2026-10-12T15:00:00+08:00')->and($timing['applicableDeadline'])->toBe($timing['suspensionAdjustedDeadline'])->and($saved['originalDeadline']['result']['deadline'])->toBe($original['deadline'])->and($saved['suspensionHistory'][0]['deadlineAdjustmentApplied'])->toBeTrue();
 }finally{\Carbon\CarbonImmutable::setTestNow();}
});
it('limits assignment to operationally active transactions and keeps assignment history readable',function(){
 $url='/api/personnel-assignments/queue/Qassignment';$h=assignHeaders('head');
 $q=QueueData::read(DB::table('queues')->where('id','Qassignment')->value('portal_payload'));
 // No recorded outcome: still assignable.
 $this->getJson('/api/personnel-assignments',$h)->assertOk()->assertJsonPath('transactions.0.active',true);
 $this->postJson($url,['personnelId'=>'one','revision'=>0],$h)->assertOk();
 foreach([['requestStatus'=>'Completed'],['requestStatus'=>'Cancelled'],['requestStatus'=>'Declined'],['requestStatus'=>'Released'],['caseStatus'=>'Resolved']] as $closed){
  DB::table('queues')->where('id','Qassignment')->update(['portal_payload'=>QueueData::write(array_replace($q,$closed))]);
  $this->getJson('/api/personnel-assignments',$h)->assertOk()->assertJsonPath('transactions.0.active',false)->assertJsonPath('transactions.0.assignedId','one')->assertJsonCount(1,'transactions.0.history');
  $this->postJson($url,['personnelId'=>'two','revision'=>1,'reason'=>'Workload reassigned'],$h)->assertConflict();
 }
 // A completed visit alone does not close the service request.
 DB::table('queues')->where('id','Qassignment')->update(['status'=>'Completed','portal_payload'=>QueueData::write(array_replace($q,['status'=>'Completed','requestStatus'=>'In Progress']))]);
 $this->postJson($url,['personnelId'=>'two','revision'=>1,'reason'=>'Workload reassigned'],$h)->assertOk()->assertJsonPath('transaction.active',true);
 expect(DB::table('system_audit')->where('action','Personnel reassigned')->count())->toBe(1);
});
it('lists personnel records newest first',function(){
 foreach(['Qolder'=>now()->subDays(2),'Qnewer'=>now()->addMinute()] as $id=>$at){
  $q=['id'=>$id,'visitId'=>'VIS-'.$id,'assignmentKey'=>'queue:'.$id,'serviceKey'=>'good_moral','serviceLabel'=>'Good Moral','source'=>'Walk-in','status'=>'Waiting','visitorType'=>'Student'];
  DB::table('queues')->insert(['id'=>$id,'source'=>'Walk-in','status'=>'Waiting','portal_payload'=>QueueData::write($q),'created_at'=>$at,'updated_at'=>$at]);
 }
 $ids=collect($this->getJson('/api/personnel-assignments',assignHeaders('head'))->assertOk()->json('transactions'))->pluck('id')->all();
 expect($ids)->toBe(['Qnewer','Qassignment','Qolder']);
});
