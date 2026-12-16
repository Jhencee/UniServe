<?php

use App\Support\StaffAuth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

beforeEach(function(){
 \Tests\Support\LegacySchema::create();
 foreach([['decision-admin','decision.admin','Decision Admin'],['other-admin','other.admin','Other Admin']] as [$id,$username,$name])
  DB::table('staff_users')->insert(['id'=>$id,'username'=>$username,'full_name'=>$name,'role'=>'ADMIN','password_hash'=>\Illuminate\Support\Facades\Hash::make('FixturePassword123'),'is_active'=>true,'confidential_access'=>true]);
 config(['services.appointment_lifecycle_integration'=>true]);
 DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode(\App\Support\OfficeCalendar::defaults())]);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));
 configureIntakeCapacity();
});
afterEach(function(){\Carbon\CarbonImmutable::setTestNow();});

function decisionHeaders(string $id='decision-admin'): array {return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id',$id)->first())];}
function decisionServedVisit($test): array {
 $q=$test->verifiedPostJson('/api/visits',['visitorType'=>'Student','serviceKey'=>'good_moral','serviceLabel'=>'Good Moral','name'=>'Decision Visitor','idNumber'=>'DEC-123','contact'=>'09123456789','email'=>'decision.visitor@iskolarngbayan.pup.edu.ph'])->assertCreated()->json('queue');
 $h=decisionHeaders();$path='/api/queue/'.$q['id'];$test->patchJson($path,['status'=>'Called'],$h)->assertOk();$test->patchJson($path,['status'=>'Serving'],$h)->assertOk();$queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));foreach(\App\Support\QueueData::requirements($queue)['items'] as $item)$test->patchJson($path.'/requirements',['serviceKey'=>'good_moral','requirement'=>$item['label'],'checked'=>true,'physicalReceipt'=>true],$h)->assertOk();
 expect(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status')??\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['requestStatus'])->toBe('Under Review');
 return $q;
}

it('accepts an unassigned request for the serving Admin when they approve it at completion',function(){
 $q=decisionServedVisit($this);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed','serviceOutcome'=>'Approved'],decisionHeaders())->assertOk();
 $assignment=DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->first();
 expect($assignment->staff_id)->toBe('decision-admin')->and(json_decode($assignment->history,true)[0]['reason'])->toBe('Accepted while serving the visit at the counter');
 expect(DB::table('shared_transactions')->where('queue_id',$q['id'])->exists())->toBeTrue();
});

it('keeps the decision with personnel already assigned to someone else',function(){
 $q=decisionServedVisit($this);
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'other-admin','staff_name'=>'Other Admin','revision'=>1,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed','serviceOutcome'=>'Approved'],decisionHeaders())->assertForbidden()
  ->assertJsonPath('message','Only Other Admin, the assigned personnel for this request, can approve or disapprove it. Choose another outcome or ask them to decide.');
 expect(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('staff_id'))->toBe('other-admin');
});

it('lets the assigned personnel approve while serving without changing the assignment',function(){
 $q=decisionServedVisit($this);
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'decision-admin','staff_name'=>'Decision Admin','revision'=>1,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed','serviceOutcome'=>'Approved'],decisionHeaders())->assertOk();
 expect(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('revision'))->toBe(1);
});

it('notifies the assigned Admin when a request served by someone else is ready for their decision',function(){
 $q=decisionServedVisit($this);
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'other-admin','staff_name'=>'Other Admin','revision'=>1,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $notices=fn($id)=>collect($this->getJson('/api/attention',decisionHeaders($id))->assertOk()->json('notifications'))->where('title','Request ready for your decision')->values();
 expect($notices('other-admin'))->toHaveCount(0);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],decisionHeaders())->assertOk();
 $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();
 $notice=$notices('other-admin');
 expect($notice)->toHaveCount(1)->and($notice[0]['kind'])->toBe('case')->and($notice[0]['target'])->toBe($record->id);
 expect($notices('decision-admin'))->toHaveCount(0);
 $t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);
 $this->patchJson('/api/service-records/'.$record->id.'/request-status',['status'=>'Approved','revision'=>(int)($t['requestStatusRevision']??0)],decisionHeaders('other-admin'))->assertOk();
 expect($notices('other-admin'))->toHaveCount(0);
});
