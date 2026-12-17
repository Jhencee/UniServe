<?php
use App\Support\{StaffAuth,VisitorAccess};
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema,Hash};
beforeEach(function(){
 Schema::create('staff_users',function(Blueprint $t){$t->string('id')->primary();$t->string('full_name');$t->string('role');$t->string('password_hash');$t->boolean('is_active');$t->boolean('confidential_access')->default(false);});
 DB::table('staff_users')->insert(['id'=>'admin','full_name'=>'Admin','role'=>'ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true]);
 Schema::create('queue_counters',function(Blueprint $t){$t->string('day_key');$t->string('prefix');$t->integer('last_seq')->default(0);$t->primary(['day_key','prefix']);});
 Schema::create('queues',function(Blueprint $t){$t->string('id')->primary();$t->string('queue_number')->nullable();$t->string('prefix')->nullable();$t->integer('seq')->nullable();$t->string('visitor_type');$t->string('visitor_name')->nullable();$t->string('service_label_text');$t->string('contact')->nullable();$t->string('id_number')->nullable();$t->string('source');$t->string('status');$t->json('portal_payload');$t->string('assigned_admin_id')->nullable();$t->string('assigned_admin_name')->nullable();$t->timestamp('called_at')->nullable();$t->timestamp('serving_at')->nullable();$t->timestamp('completed_at')->nullable();$t->timestamps();});
 foreach(['2026_10_12_000003_office_calendar.php','2026_10_12_000004_audit_and_notifications.php','2026_10_13_000005_confidential_access.php','2026_10_14_000006_shared_appointments.php','2026_10_14_000007_appointment_submission_key.php','2026_10_15_000008_remaining_flows.php','2026_10_15_000009_encrypt_queue_details.php','2026_12_04_000001_personnel_assignments.php','2026_12_04_000002_transaction_lifecycles.php','2026_12_06_000001_arta_authority_records.php','2026_12_06_000002_disapproval_notice_timing.php'] as $file)(require database_path('migrations/'.$file))->up();
 DB::table('staff_users')->insert(['id'=>'supervisor','full_name'=>'Designated Supervisor','role'=>'ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true,'arta_immediate_supervisor'=>true,'arta_authority_designation'=>'OSS Immediate Supervisor','arta_authority_reference'=>'Official designation ref 123','arta_authority_recorded_by'=>'admin','arta_authority_recorded_at'=>now()]);
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));
 installIntakeCapacitySchema();configureIntakeCapacity();
});
afterEach(function(){CarbonImmutable::setTestNow();foreach(['transaction_lifecycles','personnel_assignments','queue_counters','shared_chats','shared_system_settings','shared_transactions','shared_visitor_log','shared_appointments','service_catalog','confidential_requests','confidential_cases','notification_outbox','system_audit','calendar_audit','office_calendar','queues','staff_users'] as $t)Schema::dropIfExists($t);});
it('establishes a synthetic appointment deadline from recorded requirements and preserves it after check-in',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();
 config(['services.appointment_lifecycle_integration'=>true]);
 $policy=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true,'reference'=>'Synthetic fixture policy'];
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['arta']=['classification'=>'Simple','processingTime'=>1,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required','countingPolicy'=>$policy,'standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','effectiveDate'=>'2026-01-01','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $calendar=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];$closed=['open'=>false,'start'=>null,'end'=>null];$calendar['artaCalendars']=[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[],'days'=>[]]];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$h=appointmentHeaders();
 $this->postJson('/api/receipt-evidence/appointment/'.$a['id'],['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Appointment receiving ledger 123','revision'=>0],$h)->assertOk();
 $this->getJson('/api/personnel-assignments/appointment/'.$a['id'].'/timing',$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],$h)->assertOk();CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));$h=appointmentHeaders();
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],$h)->assertOk()->json('queue');
 $this->getJson('/api/personnel-assignments/queue/'.$q['id'].'/timing',$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
 $path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);$this->patchJson($path,['status'=>'Completed','serviceOutcome'=>'Completed','fulfillmentConfirmed'=>true],$h)->assertOk();
 $t=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();$this->getJson('/api/personnel-assignments/transaction/'.$t->id.'/timing',$h)->assertOk()->assertJsonPath('artaTiming.status','unavailable');
});
it('records appointment receipt evidence before a service record and keeps it private',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$h=appointmentHeaders();$url='/api/receipt-evidence/appointment/'.$a['id'];
 $input=['kind'=>'requirements','eventAt'=>now()->toIso8601String(),'evidence'=>'Original receiving log number 123','revision'=>0];
 expect(DB::table('shared_transactions')->count())->toBe(0);$this->postJson($url,$input,$h)->assertOk();
 $this->getJson($url,$h)->assertOk()->assertJsonPath('history.0.evidence','Original receiving log number 123');
 $this->getJson('/api/appointments/visit/'.$a['requestReference'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertDontSee('Original receiving log number 123');
 $this->getJson($url,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertUnauthorized();
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],$h)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));
 $h=appointmentHeaders();
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],$h)->assertOk()->json('queue');
 $this->getJson('/api/receipt-evidence/queue/'.$q['id'],$h)->assertOk()->assertJsonPath('history.0.evidence','Original receiving log number 123');
 $path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);$this->patchJson($path,['status'=>'Completed'],$h)->assertOk();
 $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();expect($record)->not->toBeNull();
 $this->getJson('/api/receipt-evidence/transaction/'.$record->id,$h)->assertOk()->assertJsonPath('history.0.evidence','Original receiving log number 123');
});
it('keeps the official ARTA calendar separate, versioned and restricted',function(){
 DB::table('staff_users')->insert(['id'=>'head','full_name'=>'Head','role'=>'SUPER_ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true]);$head=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','head')->first())];
 $weekly=array_fill(0,7,['open'=>false,'start'=>null,'end'=>null]);$data=['revision'=>0,'effectiveDate'=>'2026-11-01','verified'=>false,'weekly'=>$weekly,'breaks'=>[],'days'=>[]];
 $this->getJson('/api/calendar/arta',appointmentHeaders())->assertForbidden();$this->putJson('/api/calendar/arta',$data,appointmentHeaders())->assertForbidden();$this->getJson('/api/calendar/arta',$head)->assertOk()->assertJsonPath('revision',0)->assertJsonCount(0,'versions');
 $before=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);$this->putJson('/api/calendar/arta',$data,$head)->assertOk()->assertJsonPath('version.timezone','Asia/Manila')->assertJsonPath('version.verified',false);
 $this->putJson('/api/calendar/arta',$data,$head)->assertConflict();$data['revision']=1;$data['effectiveDate']='2026-12-01';$data['verified']=true;$this->putJson('/api/calendar/arta',$data,$head)->assertUnprocessable();
 $data['weekly'][1]=['open'=>true,'start'=>'09:00','end'=>'16:00'];$data['breaks']=[['start'=>'12:00','end'=>'13:00']];$data['days']=['2026-12-25'=>['type'=>'holiday','name'=>'Official holiday','start'=>null,'end'=>null,'basis'=>'Synthetic fixture proclamation']];$this->putJson('/api/calendar/arta',$data,$head)->assertOk()->assertJsonPath('version.verified',true);
 $saved=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);expect($saved['weekly'])->toBe($before['weekly'])->and($saved['days'])->toBe($before['days'])->and(count($saved['artaCalendars']))->toBe(2)->and(DB::table('system_audit')->where('action','Added ARTA working calendar version')->count())->toBe(2);
 $this->getJson('/api/calendar')->assertJsonMissingPath('calendar.artaCalendars');$appointmentCalendar=$this->getJson('/api/calendar')->json('calendar');unset($appointmentCalendar['workingCalendarDays']);/* read-only projection; the portal client (shared/office-calendar.js requestCalendar) never sends it back */$this->putJson('/api/calendar',['calendar'=>$appointmentCalendar,'effects'=>['affected'=>0,'decision'=>'keep']],appointmentHeaders())->assertOk();$after=json_decode(DB::table('office_calendar')->where('id',1)->value('payload'),true);expect($after['artaCalendars'])->toBe($saved['artaCalendars']);
});
it('accepts two files per requirement beyond the old five-file limit and rejects a third',function(){
 $d=appointmentInput();$pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 DB::table('service_catalog')->where('key',$d['serviceKey'])->update(['payload'=>json_encode(['requirements'=>['A','B','C']])]);
 $d['attachments']=[];foreach(['A','B','C'] as $req)foreach([1,2] as $n)$d['attachments'][]=['name'=>$req.$n.'.pdf','dataUrl'=>$pdf,'requirement'=>$req];
 $d['attachments'][]=['name'=>'A3.pdf','dataUrl'=>$pdf,'requirement'=>'A'];
 $this->verifiedPostJson('/api/appointments',$d)->assertUnprocessable();
 array_pop($d['attachments']);$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->assertJsonCount(6,'appointment.attachments');
});
it('supports verified institutional email without allowing mailbox impersonation',function(){
 // Policy (VisitorEmailPolicy): the PUP institutional domain is for Students only; Guests use Gmail.
 $d=appointmentInput();$d['type']='Student';$d['email']='student@iskolarngbayan.pup.edu.ph';
 $this->verifiedPostJson('/api/appointments',array_merge($d,['type'=>'Guest']))->assertUnprocessable()->assertJsonValidationErrors('email');
 $this->verifiedPostJson('/api/appointments',$d)->assertCreated();
 $this->postJson('/api/appointments',$d,['X-Visitor-Token'=>VisitorAccess::token('other@university.edu.ph')])->assertForbidden();
});
it('allows a student to use a verified personal email',function(){
 $d=appointmentInput();$d['type']='Student';
 $this->verifiedPostJson('/api/appointments',$d)->assertCreated();
});
it('releases an elapsed unconfirmed request once without classifying it as a no-show',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 CarbonImmutable::setTestNow(CarbonImmutable::parse($a['date'].' '.$a['time'],'Asia/Manila')->addMinute());
 expect(\App\Support\VisitProcess::expireRequests())->toBe(1);
 expect(\App\Support\VisitProcess::expireRequests())->toBe(0);
 $this->getJson('/api/appointments/visit/'.$a['requestReference'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.status','Requested')->assertJsonPath('appointment.date',null)->assertJsonPath('appointment.needsRescheduling',true);
 expect(DB::table('notification_outbox')->where('kind','request-expired')->count())->toBe(1);
});
it('rejects early arrival without an audited staff override and preserves scheduled call ordering',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');$h=appointmentHeaders();
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'15:00','revision'=>0],$h)->assertOk();
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',[],$h)->assertConflict();
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Visitor requires early assisted check-in'],$h)->assertOk();
 $this->postJson('/api/queue/call-next',[],$h)->assertConflict();
 expect(DB::table('system_audit')->where('action','like','Arrival window overridden:%')->count())->toBe(1);
});
it('lets only the verified visitor replace a rejected document and preserves its encrypted history',function(){
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $d=appointmentInput();$d['attachments'][0]=['name'=>'original.pdf','dataUrl'=>$pdf,'requirement'=>'Valid School ID'];
 $a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');$path='/api/appointments/'.$a['id'].'/documents/0';
 $this->patchJson($path,['status'=>'Needs correction','reason'=>'Upload a signed copy','revision'=>0],appointmentHeaders())->assertOk();
 $replacement=['name'=>'corrected.pdf','dataUrl'=>$pdf,'revision'=>1];
 $this->putJson($path,$replacement,['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $this->putJson($path,$replacement,appointmentHeaders())->assertForbidden();
 $this->putJson($path,$replacement,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.attachments.0.review.status','Pending review')->assertJsonPath('appointment.attachments.0.review.requirement','Valid School ID')->assertJsonPath('appointment.attachments.0.review.serviceKey','good_moral')->assertJsonMissingPath('appointment.attachments.0.review.reason')->assertJsonMissingPath('appointment.documentVersions');
 $this->putJson($path,$replacement,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertConflict();
 $payload=DB::table('shared_appointments')->where('id',$a['id'])->value('payload');expect($payload)->not->toContain('original.pdf');
 $raw=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($payload),true);expect($raw['documentVersions'][0][0]['name'])->toBe('original.pdf');
 $this->patchJson('/api/appointments/'.$a['id'].'/waitlist',['enabled'=>true,'revision'=>2],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk();
 $this->getJson('/api/appointments',appointmentHeaders())->assertOk()->assertJsonPath('appointments.0.documentVersions.0.0.name','original.pdf');
 $this->getJson('/api/appointments/'.$a['id'].'/document-history',['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertUnauthorized();
 $this->getJson('/api/appointments/'.$a['id'].'/document-history',appointmentHeaders())->assertOk()->assertJsonPath('versions.0.0.name','original.pdf');
});
it('accepts additional requirements only from the verified visitor and allows staff review',function(){
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $input=appointmentInput();$input['type']='Guest';
 $a=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $path='/api/appointments/'.$a['id'].'/documents';$file=['name'=>'missing.pdf','dataUrl'=>$pdf,'revision'=>$a['revision']];
 $this->postJson($path,$file)->assertUnauthorized();
 $this->postJson($path,$file,['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $this->postJson($path,$file,appointmentHeaders())->assertForbidden();
 $this->postJson($path,$file,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.attachments.1.review.status','Pending review');
 $this->postJson($path,$file,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertConflict();
 $this->patchJson($path.'/1',['status'=>'Accepted','revision'=>$a['revision']+1],appointmentHeaders())->assertOk()->assertJsonPath('appointment.attachments.1.review.status','Accepted');
});
it('queues and sends one follow-up reminder the day before the due date',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/follow-up-task',['text'=>'Bring the original','dueDate'=>'2026-10-20','completed'=>false,'revision'=>0],appointmentHeaders())->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-19 08:59','Asia/Manila'));
 expect(\App\Support\VisitProcess::queueFollowUpReminders())->toBe(0);
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-19 09:00','Asia/Manila'));
 expect(\App\Support\VisitProcess::queueFollowUpReminders())->toBe(1)->and(\App\Support\VisitProcess::queueFollowUpReminders())->toBe(0);
 $notice=DB::table('notification_outbox')->where('kind','follow-up-reminder')->first();
 expect(\App\Support\PrivateNotification::read($notice)['body'])->toContain('2026-10-20','Check My Visit');
 DB::table('notification_outbox')->where('kind','!=','follow-up-reminder')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andReturnNull();
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','follow-up-reminder')->value('status'))->toBe('sent');
});
it('skips a follow-up reminder when the task is completed',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$path='/api/appointments/'.$a['id'].'/follow-up-task';
 $task=['text'=>'Bring the original','dueDate'=>'2026-10-20','completed'=>false,'revision'=>0];
 $a=$this->patchJson($path,$task,appointmentHeaders())->assertOk()->json('appointment');$task['taskId']=$a['followUpTasks'][0]['id'];
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-19 09:00','Asia/Manila'));\App\Support\VisitProcess::queueFollowUpReminders();
 $task['revision']=1;$task['completed']=true;$task['completionNotes']='Completed';$this->patchJson($path,$task,appointmentHeaders())->assertOk();
 DB::table('notification_outbox')->where('kind','!=','follow-up-reminder')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','follow-up-reminder')->value('status'))->toBe('superseded');
});
it('skips an old follow-up reminder after the due date changes',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$path='/api/appointments/'.$a['id'].'/follow-up-task';
 $task=['text'=>'Bring the original','dueDate'=>'2026-10-20','completed'=>false,'revision'=>0];
 $a=$this->patchJson($path,$task,appointmentHeaders())->assertOk()->json('appointment');$task['taskId']=$a['followUpTasks'][0]['id'];
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-19 09:00','Asia/Manila'));\App\Support\VisitProcess::queueFollowUpReminders();
 $task['revision']=1;$task['dueDate']='2026-10-22';$this->patchJson($path,$task,appointmentHeaders())->assertOk();
 DB::table('notification_outbox')->where('kind','!=','follow-up-reminder')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','follow-up-reminder')->value('status'))->toBe('superseded');
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-21 09:00','Asia/Manila'));
 expect(\App\Support\VisitProcess::queueFollowUpReminders())->toBe(1);
});
it('skips a queued follow-up reminder if the visit is cancelled',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/follow-up-task',['text'=>'Bring the original','dueDate'=>'2026-10-20','completed'=>false,'revision'=>0],appointmentHeaders())->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-19 09:00','Asia/Manila'));\App\Support\VisitProcess::queueFollowUpReminders();
 DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Cancelled']);
 DB::table('notification_outbox')->where('kind','!=','follow-up-reminder')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','follow-up-reminder')->value('status'))->toBe('superseded');
});
it('skips a queued follow-up reminder if the appointment is declined',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/follow-up-task',['text'=>'Bring the original','dueDate'=>'2026-10-20','completed'=>false,'revision'=>0],appointmentHeaders())->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-19 09:00','Asia/Manila'));\App\Support\VisitProcess::queueFollowUpReminders();
 DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Declined']);
 DB::table('notification_outbox')->where('kind','!=','follow-up-reminder')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','follow-up-reminder')->value('status'))->toBe('superseded');
});
it('keeps multiple follow-up tasks with owners history and mandatory completion notes',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');$path='/api/appointments/'.$a['id'].'/follow-up-task';$h=appointmentHeaders();
 $task=['text'=>'Bring the original','dueDate'=>'2026-10-20','completed'=>false,'ownerId'=>'admin','revision'=>0];
 $a=$this->patchJson($path,$task,$h)->assertOk()->json('appointment');$taskId=$a['followUpTasks'][0]['id'];
 $task['text']='Attend follow-up consultation';$task['revision']=1;
 $this->patchJson($path,$task,$h)->assertOk()->assertJsonCount(2,'appointment.followUpTasks');
 $task['taskId']=$taskId;$task['revision']=2;$task['completed']=true;
 $this->patchJson($path,$task,$h)->assertUnprocessable();
 $task['completionNotes']='Original checked at the counter';
 $this->patchJson($path,$task,$h)->assertOk()->assertJsonCount(2,'appointment.followUpTasks')->assertJsonCount(2,'appointment.followUpTasks.0.history')->assertJsonPath('appointment.followUpTasks.0.completed',true)->assertJsonPath('appointment.followUpTasks.1.completed',false);
});
it('requires staff authentication and an identity check for no-email assisted intake',function(){
 $d=['assisted'=>true,'visitorType'=>'Guest','serviceKey'=>'good_moral','serviceLabel'=>'Good Moral','name'=>'Assisted Visitor','contact'=>'09123456789','email'=>null,'identityCheck'=>'Government ID checked at counter'];
 $this->postJson('/api/visits',$d)->assertUnauthorized();
 $this->postJson('/api/visits',array_merge($d,['identityCheck'=>'']),appointmentHeaders())->assertUnprocessable();
 $this->postJson('/api/visits',$d,appointmentHeaders())->assertCreated()->assertJsonPath('queue.assisted',true)->assertJsonMissingPath('visitToken');
 expect(DB::table('queues')->count())->toBe(1);
});
it('requires resolution and reopening notes and rejects conflicting case edits',function(){
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);
 $q=readyFlowVisit('incident_report')['queue'];$h=appointmentHeaders();assignQueueCase($q);
 foreach(['Called','Serving','Completed'] as $status){if($status==='Completed')$this->checkQueueRequirements($q['id'],$h);$q=$this->patchJson('/api/queue/'.$q['id'],['status'=>$status],$h)->assertOk()->json('queue');}
 \Illuminate\Support\Facades\Cache::put('conf-unlock:admin:'.$q['transactionId'].':view',true,300);
 $path='/api/service-records/'.$q['transactionId'];
 $change=['escalation'=>'Resolved','caseStatus'=>'Resolved','ownerId'=>'admin','dueDate'=>null,'nextAction'=>null,'revision'=>0];
 $this->patchJson($path,$change,$h)->assertUnprocessable();
 $change['notes']='Visitor confirmed the concern was addressed';$this->patchJson($path,$change,$h)->assertOk();
 $this->patchJson($path,$change,$h)->assertConflict();
 $change['revision']=1;$change['escalation']='For Review';$change['caseStatus']='In Progress';$change['dueDate']='2026-10-20';$change['nextAction']='Confirm outcome with visitor';$change['notes']='';$this->patchJson($path,$change,$h)->assertUnprocessable();
 $change['notes']='Visitor submitted new information';$this->patchJson($path,$change,$h)->assertOk();
 $record=collect($this->getJson('/api/service-records',$h)->json('transactions'))->firstWhere('id',$q['transactionId']);
 expect($record['caseStatus'])->toBe('In Progress');expect($record['caseHistory'])->toHaveCount(2);
 unset($change['caseStatus']);$change['revision']=2;$change['escalation']='Normal';$this->patchJson($path,$change,$h)->assertOk();
 $record=collect($this->getJson('/api/service-records',$h)->json('transactions'))->firstWhere('id',$q['transactionId']);expect($record['caseStatus'])->toBe('In Progress');
});
it('requires confidential capability and permanent assignment for confidential appointment access',function(){
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);
 $d=appointmentInput();$d['serviceKey']='incident_report';
 $requirements=json_decode(DB::table('service_catalog')->where('key',$d['serviceKey'])->value('payload'),true)['requirements']??[];
 $pdf=$d['attachments'][0]['dataUrl'];$d['attachments']=array_map(fn($requirement)=>['name'=>'supporting.pdf','dataUrl'=>$pdf,'requirement'=>$requirement],$requirements);
 $a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');$headers=appointmentHeaders();$id='appointment:'.$a['id'];
 $this->getJson('/api/appointments',$headers)->assertOk()->assertJsonPath('appointments.0.restricted',true);
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>0],$headers)->assertForbidden();
 DB::table('confidential_cases')->insert(['id'=>$id,'code'=>$a['requestReference'],'assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);
 $this->getJson('/api/appointments',$headers)->assertOk()->assertJsonMissingPath('appointments.0.restricted')->assertJsonPath('appointments.0.name',$a['name']);
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>0],$headers)->assertOk();
 DB::table('confidential_cases')->where('id',$id)->update(['assigned_admin_id'=>null]);
 $this->getJson('/api/appointments',$headers)->assertOk()->assertJsonPath('appointments.0.restricted',true);
 DB::table('confidential_cases')->where('id',$id)->update(['assigned_admin_id'=>'admin']);
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>false]);
 $this->getJson('/api/appointments',$headers)->assertOk()->assertJsonPath('appointments.0.restricted',true);
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>1],$headers)->assertForbidden();
});
it('allows active queue handling after confidential assignment is removed',function(){
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);
 $q=readyFlowVisit('incident_report')['queue'];$case='appointment:'.$q['appointmentId'];
 DB::table('confidential_cases')->where('id',$case)->update(['assigned_admin_id'=>null]);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],appointmentHeaders())->assertOk();
 expect(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Called');
});
it('lets staff serve a confidential walk-in without exposing its completed case',function(){
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>false]);
 $data=['visitorType'=>'Guest','serviceKey'=>'incident_report','serviceLabel'=>'Incident Reports','name'=>'Walkin Visitor','contact'=>'09123456789','email'=>'student@gmail.com'];
 $q=$this->verifiedPostJson('/api/visits',$data)->assertCreated()->json('queue');$h=appointmentHeaders();$path='/api/queue/'.$q['id'];
 $this->getJson('/api/queue',$h)->assertOk()->assertJsonFragment(['visitId'=>$q['visitId'],'name'=>'Walkin Visitor'])->assertJsonMissing(['email'=>'student@gmail.com']);
 $this->postJson('/api/queue/call-next',[],$h)->assertOk()->assertJsonPath('queue.id',$q['id'])->assertJsonMissingPath('queue.email');
 $this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 $this->patchJson($path,['status'=>'Completed'],$h)->assertOk()->assertJsonPath('queue.restricted',true)->assertJsonMissingPath('queue.email');
 $this->getJson('/api/service-records',$h)->assertOk()->assertJsonPath('transactions.0.restricted',true)->assertJsonMissingPath('transactions.0.email');
});
it('makes a confidential appointment available for Super Admin assignment',function(){
 $d=appointmentInput();$d['serviceKey']='incident_report';
 $requirements=json_decode(DB::table('service_catalog')->where('key',$d['serviceKey'])->value('payload'),true)['requirements']??[];
 $pdf=$d['attachments'][0]['dataUrl'];$d['attachments']=array_map(fn($requirement)=>['name'=>'supporting.pdf','dataUrl'=>$pdf,'requirement'=>$requirement],$requirements);
 $a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 DB::table('staff_users')->where('id','admin')->update(['role'=>'SUPER_ADMIN']);
 $cases=$this->getJson('/api/confidential',appointmentHeaders())->assertOk()->json('cases');
 expect(collect($cases)->firstWhere('id','appointment:'.$a['id'])['assigned_admin_id'])->toBeNull();
});
it('delivers document correction notices even when the associated time is past or closed',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 \App\Support\VisitProcess::notify(DB::table('shared_appointments')->where('id',$a['id'])->first(),'document-correction','A signed document is required.');
 DB::table('notification_outbox')->whereIn('kind',['request-received','appointment-ticket'])->update(['status'=>'sent']);
 DB::table('notification_outbox')->update(['scheduled_at'=>'2026-10-11 04:00:00','send_at'=>'2026-10-11 04:00:00']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andReturnNull();
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','document-correction')->value('status'))->toBe('sent');
});
it('labels pending and confirmed correction notice identifiers correctly',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/documents/0',['status'=>'Needs correction','reason'=>'Add a signature','revision'=>0],appointmentHeaders())->assertOk();
 $pending=DB::table('notification_outbox')->where('kind','document-correction')->first();
 $body=\App\Support\PrivateNotification::read($pending)['body'];
 expect($body)->toContain('Requirements to address:','Valid School ID (Needs correction): Add a signature','Request reference: '.$a['requestReference'])->not->toContain('Visit ID:');
 $booked=$this->patchJson('/api/appointments/'.$a['id'],['date'=>$a['date'],'time'=>$a['time'],'revision'=>1],appointmentHeaders())->assertOk()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/documents/0',['status'=>'Needs correction','reason'=>'Add a date','revision'=>2],appointmentHeaders())->assertOk();
 $notice=DB::table('notification_outbox')->where('kind','document-correction')->orderByDesc('id')->first();
 $body=\App\Support\PrivateNotification::read($notice)['body'];
 expect($body)->toContain('Requirements to address:','Valid School ID (Needs correction): Add a date','Request reference: '.$a['requestReference'],'Visit ID: '.$booked['visitId']);
});
function appointmentHeaders(){return ['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','admin')->first())];}
function assignQueueCase(array $queue){
 $id=empty($queue['appointmentId'])?'queue:'.$queue['id']:'appointment:'.$queue['appointmentId'];
 DB::table('confidential_cases')->insertOrIgnore(['id'=>$id,'code'=>$queue['visitId'],'assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);
 \Illuminate\Support\Facades\Cache::put('conf-unlock:admin:'.$id.':view',true,300);
}
function appointmentInput(){
 $day=CarbonImmutable::now('Asia/Manila')->startOfDay();$slots=[];
 while(!$slots){$slots=\App\Support\AppointmentSlots::slots($day->toDateString(),'Office of Student Services');if(!$slots)$day=$day->addDay();}
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 return ['office'=>'Office of Student Services','date'=>$day->toDateString(),'time'=>$slots[0],'type'=>'Guest','name'=>'Student Name','email'=>'student@gmail.com','contact'=>'09123456789','serviceKey'=>'good_moral','isPWD'=>true,'attachments'=>[['name'=>'id.pdf','dataUrl'=>$pdf,'requirement'=>'Valid School ID'],['name'=>'form.pdf','dataUrl'=>$pdf,'requirement'=>'Duly accomplished request form']]];}
function setAppointmentPaymentRequirement(string $id,string $requirement): void {
 $row=DB::table('shared_appointments')->where('id',$id)->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 $data['artaSnapshot']=['serviceKey'=>$row->service_key,'paymentRequirement'=>$requirement];
 DB::table('shared_appointments')->where('id',$id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);
}
it('requires an upload for each service requirement',function(){
 $input=appointmentInput();array_pop($input['attachments']);
 $this->verifiedPostJson('/api/appointments',$input)->assertUnprocessable()->assertJsonValidationErrors('attachments');
 $input=appointmentInput();$input['attachments'][1]['requirement']='Valid School ID';
 $this->verifiedPostJson('/api/appointments',$input)->assertUnprocessable()->assertJsonValidationErrors('attachments');
 $input=appointmentInput();$this->verifiedPostJson('/api/appointments',$input)->assertCreated();
});
it('requires at least one supporting document for an appointment request',function(){
 $input=appointmentInput();$input['attachments']=[];
 $this->verifiedPostJson('/api/appointments',$input)->assertUnprocessable()->assertJsonValidationErrors('attachments');
 unset($input['attachments']);$this->verifiedPostJson('/api/appointments',$input)->assertUnprocessable()->assertJsonValidationErrors('attachments');
});
it('links uploaded appointment files to a valid requirement for staff review',function(){
 $input=appointmentInput();$input['attachments'][0]['requirement']='Valid School ID';
 $saved=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment.attachments.0.review');
 expect($saved['status'])->toBe('Pending review')->and($saved['requirement'])->toBe('Valid School ID')->and($saved['serviceKey'])->toBe('good_moral');
 $input=appointmentInput();$input['attachments'][0]['requirement']='Not a requirement';
 $this->verifiedPostJson('/api/appointments',$input)->assertUnprocessable();
});
it('creates an appointment request when the runtime iconv cannot transliterate (Wasmer production)',function(){
 simulateWasmerIconv();
 $input=appointmentInput();$input['name']='José Peña';
 $appointment=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 expect(DB::table('shared_appointments')->where('id',$appointment['id'])->exists())->toBeTrue();
 $outbox=DB::table('notification_outbox')->where('visit_id',$appointment['id'])->where('kind','request-received')->first();
 $pdf=\App\Support\PrivateNotification::read($outbox)['attachment']['content'];
 expect($pdf)->toStartWith('%PDF-1.4')->toContain('(Jose P.)')->and(preg_match('/[^\x00-\x7F]/',$pdf))->toBe(0);
});
it('requires verification of the submitted Gmail when creating an appointment',function(){
 $this->postJson('/api/appointments',appointmentInput())->assertUnauthorized();
 $this->postJson('/api/appointments',appointmentInput(),['X-Visitor-Token'=>VisitorAccess::token('wrong@gmail.com')])->assertForbidden();
});
function readyFlowVisit(string $service='good_moral'):array{
 $d=appointmentInput();$d['serviceKey']=$service;
 if($service!=='good_moral'){$requirements=json_decode(DB::table('service_catalog')->where('key',$service)->value('payload'),true)['requirements']??[];$pdf=$d['attachments'][0]['dataUrl'];$d['attachments']=array_map(fn($requirement)=>['name'=>'supporting.pdf','dataUrl'=>$pdf,'requirement'=>$requirement],$requirements);if(!$d['attachments'])$d['attachments']=[['name'=>'supporting.pdf','dataUrl'=>$pdf]];}
 $a=test()->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 if(\App\Support\ServicePrivacy::confidential($service)){
  $id='appointment:'.$a['id'];DB::table('confidential_cases')->insert(['id'=>$id,'code'=>$a['requestReference'],'assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);
  \Illuminate\Support\Facades\Cache::put('conf-unlock:admin:'.$id.':view',true,300);
 }
 test()->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],appointmentHeaders())->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));
 if(\App\Support\ServicePrivacy::confidential($service))\Illuminate\Support\Facades\Cache::put('conf-unlock:admin:appointment:'.$a['id'].':view',true,300);
 return test()->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertOk()->json();
}
it('preserves the original appointment reference and snapshot for an explicit queue outcome',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];$h=appointmentHeaders();
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'admin','staff_name'=>'Admin','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Under Review'],$h)->assertOk();
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($saved['requestStatus'])->toBe('Under Review')->and($life->reference)->toBe($a['requestReference'])->and($saved['artaSnapshot'])->toEqual($a['artaSnapshot'])->and($saved['receivedAt'])->toBe($a['receivedAt']);
});
it('returns an unfinished appointment as a walk-in without creating another visit',function(){
 $q=readyFlowVisit()['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];$count=DB::table('queues')->count();
 $this->postJson($path.'/follow-up',['reason'=>'Bring the remaining requirements','returnMode'=>'walkin'],$h)->assertOk()->assertJsonPath('queue.returnPlan','walkin');
 expect(DB::table('shared_appointments')->where('visit_id',$q['visitId'])->value('status'))->toBe('Unfinished');
 $this->patchJson($path,['status'=>'Waiting'],$h)->assertConflict();
 $this->postJson($path.'/return-walkin',[])->assertUnauthorized();
 $returned=$this->postJson($path.'/return-walkin',[],$h)->assertOk()->assertJsonPath('queue.visitId',$q['visitId'])->assertJsonPath('queue.status','Waiting')->assertJsonPath('queue.source','Walk-in')->json('queue');
 expect($returned['number'])->not->toBeEmpty();expect(DB::table('queues')->count())->toBe($count);
 expect(DB::table('shared_appointments')->where('visit_id',$q['visitId'])->value('status'))->toBe('Checked-in');
 $this->postJson($path.'/return-walkin',[],$h)->assertConflict();
});
it('does not return a visitor when walk-in intake is closed or the appointment changes',function(){
 $q=readyFlowVisit()['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];
 $this->postJson($path.'/follow-up',['reason'=>'Bring the remaining requirements','returnMode'=>'walkin'],$h)->assertOk();
 DB::table('shared_appointments')->where('visit_id',$q['visitId'])->update(['status'=>'Booked']);
 $this->postJson($path.'/return-walkin',[],$h)->assertConflict();
 DB::table('shared_appointments')->where('visit_id',$q['visitId'])->update(['status'=>'Unfinished']);
 // Walk-in intake closed for the day (stored durably, as the Walk-in intake dialog does).
 DB::table('intake_capacity_days')->insert(['date'=>'2026-10-13','walk_in_mode'=>'closed','walk_in_cutoff_at'=>'2026-10-13T10:00:00+08:00']);
 $this->postJson($path.'/return-walkin',[],$h)->assertConflict();
 expect(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Unfinished');
 DB::table('intake_capacity_days')->where('date','2026-10-13')->delete();
});
function physicalLifecycleFixture(): array {
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];$h=appointmentHeaders();
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'admin','staff_name'=>'Admin','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);$path='/api/queue/'.$q['id'];
 test()->patchJson($path,['status'=>'Called'],$h)->assertOk();test()->patchJson($path,['status'=>'Serving','serviceOutcome'=>'In Progress'],$h)->assertOk();test()->checkQueueRequirements($q['id'],$h);
 $q=test()->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');return ['queue'=>$q,'appointment'=>$a,'headers'=>$h,'visitor'=>['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')]];
}
it('runs the synthetic lifecycle fixture through integrated queue and physical release states',function(){
 // The fixture's synthetic service standard and calendar are reused; the retired synthetic counting policy is not.
 // New transactions capture the current operational policy against a verified (synthetic) Charter.
 $testFixture=require base_path('tests/Fixtures/arta-lifecycle-fixture.php');config(['services.appointment_lifecycle_integration'=>true,'services.arta_counting_policy_version'=>'office-calendar-operational-v1','services.arta_local_mock_data'=>false]);$charter=verifiedSyntheticCharterFixture();
 $standard=$testFixture['serviceStandards'][0];$standard['arta']['charterDocumentSnapshot']=$charter;$standard['arta']['processingDuration']=['workingDays'=>$standard['arta']['processingTime'],'hours'=>0,'minutes'=>0];$standard['key']='good_moral';$standard['label']='[TEST] Sample Clearance';$standard['requirements']=['Valid School ID','Duly accomplished request form'];DB::table('service_catalog')->where('key','good_moral')->update(['label'=>$standard['label'],'payload'=>json_encode($standard)]);
 $calendar=\App\Support\OfficeCalendar::defaults();$calendar['artaCalendars']=$testFixture['countingPolicy']['calendarVersions'];DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
 $f=physicalLifecycleFixture();$q=$f['queue'];$pickup='/api/service-records/'.$q['transactionId'].'/pickup';$this->patchJson($pickup,['status'=>'Ready'],$f['headers'])->assertOk();$this->patchJson($pickup,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$f['headers'])->assertOk();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($q['status'])->toBe('Completed')->and($saved['requestStatus'])->toBe('Completed')->and($saved['artaSnapshot']['countingPolicy']['version'])->toBe('office-calendar-operational-v1')->and($saved['artaSnapshot']['countingPolicy']['policyActivation'])->toBe('operational')->and($life->reference)->toBe($f['appointment']['requestReference'])->and($life->status)->toBe('Completed')->and(array_column(json_decode($life->history,true),'to'))->toBe(['In Progress','For Release','Completed'])->and($saved['documentReleasedAt'])->not->toBeEmpty();
});
it('uses the lifecycle for document readiness and direct physical release',function(){
 $f=physicalLifecycleFixture();$q=$f['queue'];$h=$f['headers'];$path='/api/service-records/'.$q['transactionId'].'/pickup';
 $this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertConflict();
 DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->update(['staff_id'=>'other']);
 $this->patchJson($path,['status'=>'Ready'],$h)->assertOk();$raw=fn()=>json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);$ready=$raw();
 expect(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('staff_id'))->toBe('other');
 expect($ready['requestStatus'])->toBe('For Release')->and($ready['documentReadyAt'])->not->toBeEmpty()->and($ready['documentReleasedAt']??null)->toBeNull();
 $this->patchJson($path,['status'=>'Ready'],$h)->assertOk();expect($raw()['documentReadyAt'])->toBe($ready['documentReadyAt']);
 $this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertOk();$saved=$raw();$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();$queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
 expect($saved['requestStatus'])->toBe('Completed')->and($life->status)->toBe('Completed')->and($queue['requestStatus'])->toBe('Completed')->and($saved['documentReleasedBy'])->toBe('admin')->and($saved['documentReleasedAt'])->not->toBeEmpty()->and($saved['receivedAt'])->toBe($q['receivedAt'])->and($saved['artaSnapshot'])->toEqual($q['artaSnapshot'])->and(count(json_decode($life->history,true)))->toBe(3);
 $this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertConflict();
});
it('records physical release evidence with the lifecycle disabled',function(){
 $f=physicalLifecycleFixture();config(['services.appointment_lifecycle_integration'=>false]);$q=$f['queue'];$path='/api/service-records/'.$q['transactionId'].'/pickup';
 $this->patchJson($path,['status'=>'Ready'],$f['headers'])->assertOk();$this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$f['headers'])->assertOk();
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);$original=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
 expect($saved['documentReleasedAt'])->not->toBeEmpty()->and($saved['documentReleasedAt'])->toBe($original['documentReleasedAt'])->and($saved['serviceFulfilledAt'])->toBe($saved['documentReleasedAt'])->and($saved['documentReleasedBy'])->toBe('admin')->and($saved['receivedAt'])->toBe($q['receivedAt']);
 $this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$f['headers'])->assertConflict();
});
it('does not overwrite existing release evidence when records need review',function($integrated){
 $f=physicalLifecycleFixture();config(['services.appointment_lifecycle_integration'=>$integrated]);$q=$f['queue'];$path='/api/service-records/'.$q['transactionId'].'/pickup';$this->patchJson($path,['status'=>'Ready'],$f['headers'])->assertOk();
 $row=DB::table('shared_transactions')->where('id',$q['transactionId'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$saved['documentReleasedAt']='2026-10-13T02:01:00+00:00';DB::table('shared_transactions')->where('id',$row->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($saved))]);
 $this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$f['headers'])->assertConflict();$after=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$row->id)->value('payload')),true);expect($after['documentReleasedAt'])->toBe($saved['documentReleasedAt'])->and($after['pickupStatus'])->toBe('Ready');
})->with([false,true]);
it('allows actual readiness directly from pending without inventing preparation',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$h=appointmentHeaders();DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'admin','staff_name'=>'Admin','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);$q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');
 $path='/api/service-records/'.$q['transactionId'].'/pickup';$this->patchJson($path,['status'=>'Ready'],$h)->assertOk();$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();expect($life->status)->toBe('For Release')->and(array_column(json_decode($life->history,true),'from'))->toBe(['Pending']);
 expect(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('For Release');
});
it('retains pickup identity through a claiming appointment and releases only after identity confirmation',function(){
 $f=physicalLifecycleFixture();$q=$f['queue'];$h=$f['headers'];$path='/api/service-records/'.$q['transactionId'].'/pickup';$this->patchJson($path,['status'=>'Ready'],$h)->assertOk();
 $pickup=$this->postJson('/api/visits/'.$q['visitId'].'/pickup',[],$f['visitor'])->assertCreated()->json('queue');$follow=$this->postJson('/api/queue/'.$pickup['id'].'/follow-up',['reason'=>'Schedule document pickup','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 expect($follow['requestReference'])->toBe($q['visitId'])->and($follow['assignmentKey'])->toBe($q['assignmentKey'])->and($follow['pickupTransactionId'])->toBe($q['transactionId']);
 $follow=$this->patchJson('/api/appointments/'.$follow['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>$follow['revision']],$h)->assertOk()->json('appointment');
 $this->postJson('/api/visits/'.$q['visitId'].'/pickup',[],$f['visitor'])->assertOk()->assertJsonPath('queue.id',$pickup['id']);
 $this->patchJson('/api/appointments/'.$follow['id'],['date'=>'2026-10-13','time'=>'11:30','revision'=>$follow['revision']],$h)->assertOk();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 11:30','Asia/Manila'));$h=appointmentHeaders();
 $this->postJson('/api/appointments/'.$follow['id'].'/check-in',[],$h)->assertOk()->assertJsonPath('queue.pickupTransactionId',$q['transactionId']);
 expect(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('For Release');
 $path='/api/queue/'.$pickup['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$checks=$path.'/requirements';
 $d=['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Document claimed','checked'=>true,'identityCheck'=>'Student ID checked'];$this->patchJson($checks,$d,$h)->assertConflict();
 $this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Identity verified','checked'=>true],$h)->assertOk();
 DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->update(['staff_id'=>'other']);
 $this->patchJson($checks,$d,$h)->assertOk();$this->patchJson($checks,$d,$h)->assertOk();
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);
 $claimAppointment=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$follow['id'])->value('payload')),true);$pickupQueue=\App\Support\QueueData::read(DB::table('queues')->where('id',$pickup['id'])->value('portal_payload'));
 expect($life->status)->toBe('Completed')->and(count(json_decode($life->history,true)))->toBe(3)->and($saved['documentReleasedBy'])->toBe('admin')->and($claimAppointment['requestStatus'])->toBe('Completed')->and($pickupQueue['requestStatus'])->toBe('Completed')->and(DB::table('shared_transactions')->count())->toBe(1);
});
it('rolls back readiness after a failed original queue write',function(){
 $f=physicalLifecycleFixture();$q=$f['queue'];DB::statement("CREATE TRIGGER fail_ready_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$f['headers'])->assertStatus(500);
 $record=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);
 $appointment=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$f['appointment']['id'])->value('payload')),true);
 expect($record['pickupStatus'])->toBe('Preparing')->and($record['requestStatus'])->toBe('In Progress')->and($appointment['requestStatus'])->toBe('In Progress')->and(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('In Progress');
});
it('does not change the transaction when a claiming appointment is cancelled or missed',function(){
 $f=physicalLifecycleFixture();$q=$f['queue'];$h=$f['headers'];$this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$h)->assertOk();
 $pickup=$this->postJson('/api/visits/'.$q['visitId'].'/pickup',[],$f['visitor'])->assertCreated()->json('queue');$a=$this->postJson('/api/queue/'.$pickup['id'].'/follow-up',['reason'=>'Schedule document pickup','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 $a=$this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>$a['revision']],$h)->assertOk()->json('appointment');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 12:30','Asia/Manila'));$this->artisan('appointments:no-shows')->assertSuccessful();
 expect(DB::table('shared_appointments')->where('id',$a['id'])->value('status'))->toBe('No-show')->and(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('For Release');
 $h=appointmentHeaders();$this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'appointment'],$h)->assertOk();
 expect(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('For Release');
});
it('protects confidential pickup release and rolls back failed releases',function(){
 $f=physicalLifecycleFixture();$q=$f['queue'];$h=$f['headers'];$path='/api/service-records/'.$q['transactionId'].'/pickup';$this->patchJson($path,['status'=>'Ready'],$h)->assertOk();
 $catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);$this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertForbidden();
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);DB::table('confidential_cases')->insert(['id'=>$q['transactionId'],'code'=>$q['visitId'],'assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);\Illuminate\Support\Facades\Cache::put('conf-unlock:admin:'.$q['transactionId'].':view',true,300);
 DB::statement("CREATE TRIGGER fail_release_record BEFORE UPDATE ON shared_transactions BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");$this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertStatus(500);
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);
 expect($saved['requestStatus'])->toBe('For Release')->and($saved['pickupStatus'])->toBe('Ready')->and($saved['documentReleasedAt']??null)->toBeNull()->and(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('For Release');
});
it('rolls back pickup checklist release when a linked record write fails',function(){
 $f=physicalLifecycleFixture();$q=$f['queue'];$h=$f['headers'];$this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$h)->assertOk();
 $pickup=$this->postJson('/api/visits/'.$q['visitId'].'/pickup',[],$f['visitor'])->assertCreated()->json('queue');$path='/api/queue/'.$pickup['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $checks=$path.'/requirements';$this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Identity verified','checked'=>true],$h)->assertOk();
 DB::statement("CREATE TRIGGER fail_pickup_record BEFORE UPDATE ON shared_transactions BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");$this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Document claimed','checked'=>true,'identityCheck'=>'Student ID checked'],$h)->assertStatus(500);
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);$queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$pickup['id'])->value('portal_payload'));
 expect($saved['pickupStatus'])->toBe('Ready')->and($saved['requestStatus'])->toBe('For Release')->and($queue['pickupClaimed']??false)->toBeFalse()->and(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('For Release');
});
it('handles a verified document pickup without creating a second transaction',function(){
 Schema::table('queues',fn(Blueprint $table)=>$table->dropColumn('updated_at'));
 $q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();$this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$staff)->assertOk()->assertJsonPath('queue.pickupStatus','Preparing')->json('queue');$record='/api/service-records/'.$q['transactionId'].'/pickup';$join='/api/visits/'.$q['visitId'].'/pickup';
 $this->getJson('/api/service-records',$staff)->assertOk()->assertJsonPath('transactions.0.pickupStatus','Preparing');
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.pickupStatus','Preparing');
 $this->postJson($join,[],$visitor)->assertConflict();
 $this->patchJson($record,['status'=>'Ready'])->assertUnauthorized();$this->patchJson($record,['status'=>'Ready'],$staff)->assertOk()->assertJsonPath('emailQueued',true);
 $notice=DB::table('notification_outbox')->where('kind','document-ready')->first();expect($notice)->not->toBeNull();
 $this->getJson('/api/service-records',$staff)->assertOk()->assertJsonPath('transactions.0.pickupEmailStatus','pending');
 $mail=\App\Support\PrivateNotification::read($notice);expect($mail['recipient'])->toBe('student@gmail.com')->and($mail['subject'])->toBe('Document ready - choose delivery')->and($mail['body'])->toContain($q['visitId'],'Check My Visit','choose how you would like to receive it');
 expect($notice->body)->not->toContain('student@gmail.com',$q['visitId']);
 $this->patchJson($record,['status'=>'Ready'],$staff)->assertOk()->assertJsonPath('emailQueued',false);expect(DB::table('notification_outbox')->where('kind','document-ready')->count())->toBe(1);
 $this->postJson($join,[],['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $pickup=$this->postJson($join,[],$visitor)->assertCreated()->json('queue');
 expect($pickup['pickupOfVisitId'])->toBe($q['visitId']);expect($pickup['pickupTransactionId'])->toBe($q['transactionId']);
 $this->getJson('/api/service-records',$staff)->assertOk()->assertJsonPath('transactions.0.firstVisit.visitId',$q['visitId'])->assertJsonPath('transactions.0.pickupVisit.visitId',$pickup['visitId'])->assertJsonPath('transactions.0.pickupVisit.status','Waiting')->assertJsonMissingPath('transactions.0.pickupVisit.email');
 $this->getJson('/api/visits/'.$pickup['visitId'],$visitor)->assertOk()->assertJsonPath('queue.pickupProgress.original.visitId',$q['visitId'])->assertJsonPath('queue.pickupProgress.pickup.visitId',$pickup['visitId'])->assertJsonPath('queue.pickupProgress.documentStatus','Ready');
 $this->patchJson($record,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$staff)->assertConflict();
 $this->getJson('/api/queue',$staff)->assertOk()->assertJsonFragment(['required'=>2,'checked'=>0,'ready'=>false]);
 $this->postJson($join,[],$visitor)->assertOk()->assertJsonPath('queue.id',$pickup['id']);
 $this->patchJson('/api/queue/'.$pickup['id'],['status'=>'Called'],$staff)->assertOk();$this->patchJson('/api/queue/'.$pickup['id'],['status'=>'Serving'],$staff)->assertOk();$this->patchJson('/api/queue/'.$pickup['id'],['status'=>'Completed'],$staff)->assertConflict();
 $checks='/api/queue/'.$pickup['id'].'/requirements';
 $this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Document claimed','checked'=>true,'identityCheck'=>'Student ID checked'],$staff)->assertConflict();
 $this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Identity verified','checked'=>true],$staff)->assertOk()->assertJsonPath('queue.requirementReadiness.ready',false);
 $this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Document claimed','checked'=>true],$staff)->assertUnprocessable();
 $this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Document claimed','checked'=>true,'identityCheck'=>'Student ID checked'],$staff)->assertOk()->assertJsonPath('queue.requirementReadiness.ready',true);
 expect(DB::table('notification_outbox')->where('kind','document-ready')->value('status'))->toBe('cancelled');
 $this->getJson('/api/visits/'.$pickup['visitId'],$visitor)->assertOk()->assertJsonPath('queue.pickupStatus','Claimed');
 $this->patchJson($checks,['serviceKey'=>$pickup['serviceKey'],'requirement'=>'Document claimed','checked'=>false],$staff)->assertConflict();
 $this->patchJson('/api/queue/'.$pickup['id'],['status'=>'Completed'],$staff)->assertOk();
 $this->postJson('/api/queue/'.$q['id'].'/feedback',csmFeedback(),$visitor)->assertOk();
 $this->postJson('/api/queue/'.$pickup['id'].'/feedback',csmFeedback(),$visitor)->assertConflict();
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.feedback.questionnaireVersion',\App\Support\CsmSurvey::VERSION)->assertJsonMissingPath('queue.feedback.sqd');
 $this->getJson('/api/service-records',$staff)->assertOk()->assertJsonPath('transactions.0.pickupVisit.status','Completed')->assertJsonPath('transactions.0.pickupStatus','Claimed');
 expect(DB::table('shared_transactions')->count())->toBe(1);
 $this->patchJson($record,['status'=>'Claimed','identityCheck'=>'ID checked'],$staff)->assertConflict();
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.pickupStatus','Claimed');
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.pickupProgress.pickup.visitId',$pickup['visitId'])->assertJsonPath('queue.pickupProgress.documentStatus','Claimed');
 $this->postJson('/api/report-data',['kind'=>'transaction','id'=>$q['transactionId'],'includeConf'=>false],$staff)->assertOk()->assertJsonPath('transactions.0.pickupStatus','Claimed')->assertJsonPath('transactions.0.pickupIdentityCheck','Student ID checked')->assertJsonPath('transactions.0.pickupVisit.visitId',$pickup['visitId'])->assertJsonPath('transactions.0.pickupVisit.status','Completed')->assertJsonMissingPath('transactions.0.pickupVisit.email');
 $this->postJson($join,[],$visitor)->assertConflict();
});
it('allows joining the pickup queue only during office hours',function(){
 $q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();$this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$staff)->assertOk()->json('queue');
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$staff)->assertOk();
 $this->patchJson('/api/visits/'.$q['visitId'].'/delivery',['format'=>'hard'],$visitor)->assertOk();
 $join='/api/visits/'.$q['visitId'].'/pickup';$before=DB::table('queues')->count();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 18:00','Asia/Manila'));
 $visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson($join,[],$visitor)->assertConflict();expect(DB::table('queues')->count())->toBe($before);
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 09:00','Asia/Manila'));
 $visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson($join,[],$visitor)->assertCreated();
});
it('records the visitor delivery choice and queues a soft copy only for authorized staff',function(){
 \Illuminate\Support\Facades\Queue::fake();config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 $q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();$this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$staff)->assertOk()->json('queue');$record='/api/service-records/'.$q['transactionId'];
 $this->patchJson('/api/visits/'.$q['visitId'].'/delivery',['format'=>'digital'],['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $this->patchJson('/api/visits/'.$q['visitId'].'/delivery',['format'=>'digital'],$visitor)->assertOk()->assertJsonPath('queue.deliveryFormat','digital');
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.pickupStatus','Preparing');
 $this->patchJson($record.'/pickup',['status'=>'Ready'],$staff)->assertOk()->assertJsonPath('emailQueued',false);
 expect(DB::table('notification_outbox')->where('kind','document-ready')->count())->toBe(0);
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");$doc=['name'=>'document.pdf','dataUrl'=>$pdf];
 $this->postJson($record.'/digital-document',$doc)->assertUnauthorized();
 $this->postJson($record.'/digital-document',$doc,$staff)->assertAccepted()->assertJsonPath('queued',true);
 $this->postJson($record.'/digital-document',$doc,$staff)->assertConflict();
 $this->patchJson('/api/visits/'.$q['visitId'].'/delivery',['format'=>'hard'],$visitor)->assertConflict();
 \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendDigitalDocument::class,fn($job)=>$job->email==='student@gmail.com'&&$job instanceof \Illuminate\Contracts\Queue\ShouldBeEncrypted);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once();
 $job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->first();$job->handle();
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.digitalDeliveryStatus','Sent');
});
it('allows changing delivery after a pickup is cancelled but not while it is active',function(){
 $q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();$this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$staff)->assertOk()->json('queue');
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$staff)->assertOk();
 $delivery='/api/visits/'.$q['visitId'].'/delivery';$this->patchJson($delivery,['format'=>'hard'],$visitor)->assertOk();
 $pickup=$this->postJson('/api/visits/'.$q['visitId'].'/pickup',[],$visitor)->assertCreated()->json('queue');
 $this->patchJson($delivery,['format'=>'digital'],$visitor)->assertConflict();
 $this->patchJson('/api/queue/'.$pickup['id'],['status'=>'Cancelled'],$staff)->assertOk();
 $this->patchJson($delivery,['format'=>'digital'],$visitor)->assertOk()->assertJsonPath('queue.deliveryFormat','digital');
});
it('allows staff to retry a failed soft copy and clears failure after a delivery change',function(){
 \Illuminate\Support\Facades\Queue::fake();config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 $q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();$this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$staff)->assertOk()->json('queue');$record='/api/service-records/'.$q['transactionId'];$delivery='/api/visits/'.$q['visitId'].'/delivery';
 $this->patchJson($delivery,['format'=>'digital'],$visitor)->assertOk();$this->patchJson($record.'/pickup',['status'=>'Ready'],$staff)->assertOk();
 $doc=['name'=>'document.pdf','dataUrl'=>'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF")];
 $this->postJson($record.'/digital-document',$doc,$staff)->assertAccepted();
 $job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->first();$job->failed(new \RuntimeException('Fixture failure'));
 $this->getJson('/api/visits/'.$q['visitId'],$visitor)->assertOk()->assertJsonPath('queue.digitalDeliveryStatus','Failed');
 $this->postJson($record.'/digital-document',$doc,$staff)->assertAccepted();
 $this->patchJson($delivery,['format'=>'hard'],$visitor)->assertConflict();
 $jobs=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class);$jobs->last()->failed(new \RuntimeException('Fixture failure'));
 $this->patchJson($delivery,['format'=>'hard'],$visitor)->assertOk()->assertJsonMissingPath('queue.digitalDeliveryStatus');
 $this->patchJson($delivery,['format'=>'digital'],$visitor)->assertOk()->assertJsonMissingPath('queue.digitalDeliveryStatus');
});
function digitalDeliveryFixture(bool $integrated): array {
 \Illuminate\Support\Facades\Queue::fake();
 if($integrated){$f=physicalLifecycleFixture();$q=$f['queue'];$h=$f['headers'];$visitor=$f['visitor'];}
 else {config(['services.appointment_lifecycle_integration'=>false]);$q=readyFlowVisit()['queue'];$h=appointmentHeaders();$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];$path='/api/queue/'.$q['id'];test()->patchJson($path,['status'=>'Called'],$h)->assertOk();test()->patchJson($path,['status'=>'Serving'],$h)->assertOk();test()->checkQueueRequirements($q['id'],$h);$q=test()->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$h)->assertOk()->json('queue');}
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 $record='/api/service-records/'.$q['transactionId'];test()->patchJson('/api/visits/'.$q['visitId'].'/delivery',['format'=>'digital'],$visitor)->assertOk();test()->patchJson($record.'/pickup',['status'=>'Ready'],$h)->assertOk();
 $doc=['name'=>'document.pdf','dataUrl'=>'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF")];
 return compact('q','h','visitor','record','doc');
}
it('records digital sending without inferring service fulfillment in either switch setting',function($integrated){
  $f=digitalDeliveryFixture($integrated);$q=$f['q'];$raw=fn()=>json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);$before=$raw();
  $this->postJson($f['record'].'/digital-document',$f['doc'])->assertUnauthorized();$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertConflict();
  $queued=$raw();expect($queued['requestStatus'])->toBe('For Release')->and($queued['digitalDeliveryStatus'])->toBe('Queued')->and($queued['digitalDeliveryInitiatedBy'])->toBe('admin')->and($queued['documentReadyAt'])->not->toBeEmpty();
  $job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();\Illuminate\Support\Facades\Mail::shouldReceive('html')->once();$job->handle();$job->handle();$sent=$raw();
  expect($sent['digitalDeliveryStatus'])->toBe('Sent')->and($sent['digitalDeliverySentAt'])->not->toBeEmpty()->and($sent['digitalDeliveryProcessingAt'])->not->toBeEmpty()->and($sent['requestStatus'])->toBe('For Release')->and($sent['serviceFulfilledAt']??null)->toBeNull()->and($sent['receivedAt'])->toBe($before['receivedAt'])->and($sent['artaSnapshot'])->toEqual($before['artaSnapshot'])->and($sent['assignmentKey'])->toBe($before['assignmentKey']);
  if($integrated)expect(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('status'))->toBe('For Release');
})->with([false,true]);
it('marks an ambiguous digital send for review and blocks duplicate attempts',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andThrow(new \RuntimeException('transport outcome unknown'));$job->handle();$job->handle();
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);
 expect($saved['digitalDeliveryStatus'])->toBe('Uncertain')->and($saved['digitalDeliveryFailedAt'])->not->toBeEmpty()->and($saved['requestStatus'])->toBe('For Release')->and($saved['digitalDeliverySentAt']??null)->toBeNull();
 $this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertConflict();$this->patchJson('/api/visits/'.$f['q']['visitId'].'/delivery',['format'=>'hard'],$f['visitor'])->assertConflict();
});
it('sends a branded digital document with matching plain text and attachment',function(){
 $f=digitalDeliveryFixture(true);config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array']);
 $this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();
 $job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();$job->handle();
 $message=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 expect($message->getHtmlBody())->toContain('UniServe','Your requested document','Your requested document is attached')
  ->and($message->getTextBody())->toContain('UniServe','Your requested document','Your requested document is attached','Contact OSS')
  ->and($message->getAttachments())->toHaveCount(1)->and($message->getAttachments()[0]->getFilename())->toBe('document.pdf');
});
it('does not resend when delivery succeeded but its database update fails',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andReturnUsing(function(){DB::statement("CREATE TRIGGER fail_digital_finish BEFORE UPDATE ON shared_transactions BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");});
 try{$job->handle();$this->fail('Expected a database failure');}catch(\Illuminate\Database\QueryException $e){}
 DB::statement('DROP TRIGGER fail_digital_finish');$job->handle();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);
 expect($saved['digitalDeliveryStatus'])->toBe('Processing')->and($saved['digitalDeliverySentAt']??null)->toBeNull()->and($saved['requestStatus'])->toBe('For Release');
});
it('rejects an old delivery job after a safe pre-send failure and retry',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$old=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();$old->failed(new \RuntimeException('Worker failed before sending'));
 $this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$new=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once();$old->failed(new \RuntimeException('Late failure'));$old->handle();$new->handle();
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);
 expect($saved['digitalDeliveryStatus'])->toBe('Sent')->and($saved['digitalDeliveryAttemptId'])->toBe($new->attemptId)->and($saved['requestStatus'])->toBe('For Release')->and(array_column($saved['digitalDeliveryHistory'],'status'))->toBe(['Queued','Failed','Queued','Processing','Sent']);
});
it('does not send if the authoritative lifecycle changes before delivery',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();
 DB::table('transaction_lifecycles')->where('assignment_key',$f['q']['assignmentKey'])->update(['status'=>'Cancelled']);\Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$job->handle();
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);expect($saved['digitalDeliveryStatus'])->toBe('Uncertain')->and($saved['digitalDeliverySentAt']??null)->toBeNull();
});
it('flags conflicting delivery records without sending or overwriting either status',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();
 $row=DB::table('queues')->where('id',$f['q']['id'])->first();$queue=\App\Support\QueueData::read($row->portal_payload);$queue['digitalDeliveryStatus']='Sent';DB::table('queues')->where('id',$row->id)->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$job->handle();$record=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);
 expect($record['digitalDeliveryStatus'])->toBe('Queued')->and(\App\Support\QueueData::read(DB::table('queues')->where('id',$row->id)->value('portal_payload'))['digitalDeliveryStatus'])->toBe('Sent')->and(DB::table('system_audit')->where('action','Digital document delivery needs review')->count())->toBe(1);
});
it('keeps confidential digital documents restricted to authorized staff',function(){
 $f=digitalDeliveryFixture(true);$catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertForbidden();\Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SendDigitalDocument::class);
});
it('records the initiating Admin without changing the assigned personnel',function(){
 $f=digitalDeliveryFixture(true);DB::table('personnel_assignments')->where('id',$f['q']['assignmentKey'])->update(['staff_id'=>'other']);
 $this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);
 $reference=DB::table('transaction_lifecycles')->where('assignment_key',$f['q']['assignmentKey'])->value('reference');
 expect($saved['digitalDeliveryInitiatedBy'])->toBe('admin')->and($saved['digitalDeliveryReference'])->toBe($reference)->and(DB::table('personnel_assignments')->where('id',$f['q']['assignmentKey'])->value('staff_id'))->toBe('other')->and(DB::table('system_audit')->where('action','Queued digital document delivery')->where('target',$reference)->count())->toBe(1);
});
it('rolls back digital delivery initiation when the linked queue write fails',function(){
 $f=digitalDeliveryFixture(true);DB::statement("CREATE TRIGGER fail_digital_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertStatus(500);$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);
 expect($saved['digitalDeliveryStatus']??null)->toBeNull()->and($saved['requestStatus'])->toBe('For Release');\Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SendDigitalDocument::class);
});
function digitalReviewInput(array $record,string $action): array {return ['action'=>$action,'status'=>$record['digitalDeliveryStatus'],'attempt'=>$record['digitalDeliveryAttemptId']??null,'reason'=>'Verified office records','evidence'=>'Mail log reference 12345','confirmed'=>true,'eventAt'=>now()->toIso8601String()];}
function digitalReviewRecord(array $f): array {return json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$f['q']['transactionId'])->value('payload')),true);}
it('records evidenced digital service fulfillment without assuming receipt in either lifecycle setting',function($integrated){
 $f=digitalDeliveryFixture($integrated);$original=digitalReviewRecord($f);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();\Illuminate\Support\Facades\Mail::shouldReceive('html')->once();$job->handle();$sent=digitalReviewRecord($f);$path=$f['record'].'/digital-reconciliation';$data=digitalReviewInput($sent,'fulfill');
 $this->postJson($path,$data)->assertUnauthorized();$bad=$data;$bad['evidence']='';$this->postJson($path,$bad,$f['h'])->assertUnprocessable();$this->postJson($path,$data,$f['h'])->assertOk();$this->postJson($path,$data,$f['h'])->assertConflict();$saved=digitalReviewRecord($f);
 expect($saved['requestStatus'])->toBe('Completed')->and($saved['serviceFulfilledAt'])->not->toBeEmpty()->and($saved['digitalDeliveryReceivedAt']??null)->toBeNull()->and($saved['receivedAt'])->toBe($original['receivedAt'])->and($saved['artaSnapshot'])->toEqual($original['artaSnapshot'])->and($saved['assignmentKey'])->toBe($original['assignmentKey'])->and(end($saved['digitalDeliveryHistory'])['actorId'])->toBe('admin');
 if($integrated)expect(DB::table('transaction_lifecycles')->where('assignment_key',$saved['assignmentKey'])->value('status'))->toBe('Completed');
})->with([false,true]);
it('rejects digital fulfillment earlier than the verified transmission timestamp',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::now()->addMinutes(5));\Illuminate\Support\Facades\Mail::shouldReceive('html')->once();$job->handle();$sent=digitalReviewRecord($f);$sentAt=\Carbon\CarbonImmutable::parse($sent['digitalDeliverySentAt']);
 \Carbon\CarbonImmutable::setTestNow($sentAt->addMinutes(5));$path=$f['record'].'/digital-reconciliation';$data=digitalReviewInput($sent,'fulfill');$data['eventAt']=$sentAt->subMinute()->toIso8601String();
 $this->postJson($path,$data,$f['h'])->assertUnprocessable();
 $unchanged=digitalReviewRecord($f);expect($unchanged['requestStatus'])->toBe('For Release')->and($unchanged['serviceFulfilledAt']??null)->toBeNull()->and($unchanged['digitalDeliverySentAt'])->toBe($sent['digitalDeliverySentAt']);
 $data['eventAt']=$sentAt->addSecond()->toIso8601String();$this->postJson($path,$data,$f['h'])->assertOk();$saved=digitalReviewRecord($f);
 expect($saved['requestStatus'])->toBe('Completed')->and($saved['serviceFulfilledAt'])->toBe($data['eventAt']);
});
it('reconciles an uncertain send using evidence without inventing its transmission time',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();\Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andThrow(new \RuntimeException('Ambiguous'));$job->handle();
 $record=digitalReviewRecord($f);$data=digitalReviewInput($record,'sent');$data['eventAt']=null;$path=$f['record'].'/digital-reconciliation';$this->postJson($path,$data,$f['h'])->assertOk();$this->postJson($path,$data,$f['h'])->assertConflict();$saved=digitalReviewRecord($f);
 expect($saved['digitalDeliveryStatus'])->toBe('Sent')->and($saved['digitalDeliverySentAt']??null)->toBeNull()->and($saved['digitalDeliverySentVerifiedAt'])->not->toBeEmpty()->and($saved['requestStatus'])->toBe('For Release');
 $this->getJson('/api/visits/'.$f['q']['visitId'],$f['visitor'])->assertOk()->assertJsonMissing(['evidence'=>'Mail log reference 12345'])->assertJsonMissing(['reason'=>'Verified office records']);
 $receipt=digitalReviewInput($saved,'receipt');$this->postJson($path,$receipt,$f['h'])->assertOk();expect(digitalReviewRecord($f)['digitalDeliveryReceivedAt'])->not->toBeEmpty();
});
it('invalidates an undispatched or delayed queued job before preparing a retry',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$old=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();$record=digitalReviewRecord($f);$this->postJson($f['record'].'/digital-reconciliation',digitalReviewInput($record,'retry'),$f['h'])->assertOk();
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$old->handle();$saved=digitalReviewRecord($f);expect($saved['digitalDeliveryStatus'])->toBe('Failed')->and($saved['digitalDeliveryAttemptId'])->not->toBe($old->attemptId)->and($saved['requestStatus'])->toBe('For Release');
 $this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();
 $this->getJson('/api/visits/'.$f['q']['visitId'],$f['visitor'])->assertOk()->assertJsonMissing(['evidence'=>'Mail log reference 12345']);
});
it('requires an interrupted worker to stop before evidence-based review and retry',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$job=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendDigitalDocument::class)->last();
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andReturnUsing(function(){DB::statement("CREATE TRIGGER fail_reconcile_finish BEFORE UPDATE ON shared_transactions BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");});try{$job->handle();}catch(\Illuminate\Database\QueryException $e){}DB::statement('DROP TRIGGER fail_reconcile_finish');
 $data=digitalReviewInput(digitalReviewRecord($f),'retry');$path=$f['record'].'/digital-reconciliation';$this->postJson($path,$data,$f['h'])->assertConflict();CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));$this->postJson($path,$data,$f['h'])->assertOk();expect(digitalReviewRecord($f)['digitalDeliveryStatus'])->toBe('Failed');
});
it('protects confidential delivery reconciliation and rolls back failed updates',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$data=digitalReviewInput(digitalReviewRecord($f),'retry');$path=$f['record'].'/digital-reconciliation';$catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $this->postJson($path,$data,$f['h'])->assertForbidden();DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);DB::table('confidential_cases')->insert(['id'=>$f['q']['transactionId'],'code'=>$f['q']['visitId'],'assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);\Illuminate\Support\Facades\Cache::put('conf-unlock:admin:'.$f['q']['transactionId'].':view',true,300);
 DB::statement("CREATE TRIGGER fail_reconcile_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");$this->postJson($path,$data,$f['h'])->assertStatus(500);expect(digitalReviewRecord($f)['digitalDeliveryStatus'])->toBe('Queued')->and(DB::table('system_audit')->where('action','Digital delivery reconciled')->count())->toBe(0);
});
it('restricts digital reconciliation to authenticated active Admin accounts',function(){
 $f=digitalDeliveryFixture(true);$this->postJson($f['record'].'/digital-document',$f['doc'],$f['h'])->assertAccepted();$data=digitalReviewInput(digitalReviewRecord($f),'retry');$path=$f['record'].'/digital-reconciliation';
 $this->postJson($path,$data)->assertUnauthorized();DB::table('staff_users')->insert(['id'=>'super-test','full_name'=>'Super','role'=>'SUPER_ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true,'confidential_access'=>false]);$super=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','super-test')->first())];$this->postJson($path,$data,$super)->assertForbidden();
 DB::table('staff_users')->where('id','admin')->update(['is_active'=>false]);$this->postJson($path,$data,$f['h'])->assertUnauthorized();expect(digitalReviewRecord($f)['digitalDeliveryStatus'])->toBe('Queued');
});
it('keeps check-in, service and completion times consistent across visitor log and reports',function(){
 $q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$path='/api/queue/'.$q['id'];
 CarbonImmutable::setTestNow(CarbonImmutable::parse($q['checkedInAt'])->addMinutes(5));
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse($q['checkedInAt'])->addMinutes(10));
 $this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 CarbonImmutable::setTestNow(CarbonImmutable::parse($q['checkedInAt'])->addMinutes(25));
 $completed=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$staff)->assertOk()->json('queue');
 $record=$this->getJson('/api/service-records',$staff)->assertOk()->json();
 expect($record['visitorLog'][0]['timeIn'])->toBe($q['checkedInAt'])->and($record['transactions'][0]['waitingTimeMin'])->toEqual(10)->and($record['transactions'][0]['serviceTimeMin'])->toEqual(15)->and($record['transactions'][0]['totalTimeMin'])->toEqual(25)->and($record['transactions'][0]['firstVisit']['completedAt'])->toBe($completed['completedAt']);
 $log=DB::table('shared_visitor_log')->where('queue_id',$q['id'])->first();$stored=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($log->payload),true);$stored['timeIn']=$completed['servingAt'];DB::table('shared_visitor_log')->where('id',$log->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($stored))]);
 $this->getJson('/api/service-records',$staff)->assertOk()->assertJsonPath('visitorLog.0.timeIn',$q['checkedInAt']);
 $this->postJson('/api/report-data',['kind'=>'logbook','includeConf'=>false],$staff)->assertOk()->assertJsonPath('visitorLog.0.timeIn',$q['checkedInAt']);
});
it('sends a document ready email using the shared office template',function(){
 \Illuminate\Support\Facades\Queue::fake();$q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();$this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 $q=$this->patchJson($path,['status'=>'Completed','documentPreparation'=>true],$staff)->assertOk()->json('queue');
 DB::table('notification_outbox')->update(['status'=>'cancelled']);config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$staff)->assertOk()->assertJsonPath('emailQueued',true);
 \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\DeliverAppointmentNotifications::class);
 DB::table('notification_outbox')->where('kind','document-ready')->update(['status'=>'paused']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->withArgs(fn($html,$callback)=>str_contains($html,'Document ready - choose delivery')&&str_contains($html,'UniServe')&&str_contains($html,$q['visitId'])&&str_contains($html,'<ol')&&str_contains($html,'<strong>Check My Visit</strong>')&&str_contains($html,'<strong>Hard copy</strong>')&&str_contains($html,'<strong>Soft copy</strong>')&&str_contains($html,'<strong>valid ID</strong>')&&is_callable($callback))->andReturnNull();
 $this->artisan('notifications:send')->assertSuccessful();expect(DB::table('notification_outbox')->where('kind','document-ready')->value('status'))->toBe('sent');
 $this->getJson('/api/service-records',$staff)->assertOk()->assertJsonPath('transactions.0.pickupEmailStatus','sent');
});
it('does not send a stale pickup email after the document is claimed',function(){
 \Illuminate\Support\Facades\Queue::fake();$q=readyFlowVisit()['queue'];$staff=appointmentHeaders();$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$staff)->assertOk();$this->patchJson($path,['status'=>'Serving'],$staff)->assertOk();$this->checkQueueRequirements($q['id'],$staff);
 $q=$this->patchJson($path,['status'=>'Completed'],$staff)->assertOk()->json('queue');
 DB::table('notification_outbox')->update(['status'=>'cancelled']);config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->patchJson('/api/service-records/'.$q['transactionId'].'/pickup',['status'=>'Ready'],$staff)->assertOk();
 $row=DB::table('queues')->where('id',$q['id'])->first();$original=\App\Support\QueueData::read($row->portal_payload);$original['pickupStatus']='Claimed';DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($original)]);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();$this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','document-ready')->value('status'))->toBe('superseded');
});
it('logs arrival at appointment check-in and preserves it through service',function(){
 $r=readyFlowVisit();$q=$r['queue'];$h=appointmentHeaders();
 $readLog=fn()=>json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_visitor_log')->where('queue_id',$q['id'])->value('payload')),true);
 $arrival=$readLog()['timeIn'];
 expect($arrival)->toBe($q['checkedInAt']);expect($readLog()['timeOut'])->toBeNull();
 $this->postJson('/api/appointments/'.$r['appointment']['id'].'/check-in',[],$h)->assertOk();
 expect(DB::table('shared_visitor_log')->count())->toBe(1);
 CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$h)->assertOk();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$h)->assertOk();
 expect($readLog()['timeIn'])->toBe($arrival);
 $this->checkQueueRequirements($q['id'],$h);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$h)->assertOk();
 expect($readLog()['timeIn'])->toBe($arrival);expect($readLog()['timeOut'])->not->toBeNull();
 expect(DB::table('shared_visitor_log')->count())->toBe(1);
});

it('accepts appointment requests at night but keeps maintenance intake blocked',function(){
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-18 23:00','Asia/Manila'));
 $this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated();
 // Turn maintenance on within the existing settings (as the Settings page does), keeping the capacity configuration.
 DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode(['maintenanceMode'=>true]+json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload'),true))]);
 $this->verifiedPostJson('/api/appointments',appointmentInput())->assertStatus(503);
});
it('protects reschedule requests and retains details when recovering a no-show',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'No-show']);
 $path='/api/appointments/'.$a['id'];
 $this->postJson($path.'/reschedule-request',['reason'=>'Please arrange another day'])->assertUnauthorized();
 $this->postJson($path.'/reschedule-request',['reason'=>'Please arrange another day'],['X-Visitor-Token'=>VisitorAccess::token('wrong@gmail.com')])->assertForbidden();
 $this->postJson($path.'/reschedule-request',['reason'=>'Please arrange another day'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.rescheduleRequested',true);
 expect(collect($this->getJson('/api/attention',appointmentHeaders())->assertOk()->json('notifications'))->pluck('title')->all())->toContain('Schedule change requested');
 $this->patchJson($path,['date'=>'2026-10-14','time'=>'10:00','revision'=>1],appointmentHeaders())->assertOk()->assertJsonPath('appointment.status','Booked')->assertJsonPath('appointment.rescheduleRequested',false)->assertJsonPath('appointment.name','Student Name')->assertJsonPath('appointment.scheduleHistory.0.status','No-show');
});
it('sends the missed appointment notice after the appointment time',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],appointmentHeaders())->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:31','Asia/Manila'));$this->artisan('appointments:no-shows')->assertSuccessful();
 DB::table('notification_outbox')->where('kind','!=','no-show')->where('status','pending')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->withArgs(fn($html,$callback)=>str_contains($html,'request a new schedule')&&str_contains($html,'Missed appointment')&&is_callable($callback))->andReturnNull();
 $this->artisan('notifications:send')->assertSuccessful();expect(DB::table('notification_outbox')->where('kind','no-show')->value('status'))->toBe('sent');
});
it('does not mark a checked-in visitor as a no-show after the threshold',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],appointmentHeaders())->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',[],appointmentHeaders())->assertOk()->assertJsonPath('appointment.status','Checked-in');
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:31','Asia/Manila'));
 $this->artisan('appointments:no-shows')->assertSuccessful();
 expect(DB::table('shared_appointments')->where('id',$a['id'])->value('status'))->toBe('Checked-in');
 expect(DB::table('notification_outbox')->where('kind','no-show')->count())->toBe(0);
});
it('shows late status at the grace boundary and preserves the actual arrival time',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],appointmentHeaders())->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:44','Asia/Manila'));
 $this->getJson('/api/appointments',appointmentHeaders())->assertOk()->assertJsonMissingPath('appointments.0.arrivalStatus');
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:45','Asia/Manila'));
 $this->getJson('/api/appointments',appointmentHeaders())->assertOk()->assertJsonPath('appointments.0.arrivalStatus','Late')->assertJsonPath('appointments.0.lateMinutes',15);
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',[],appointmentHeaders())->assertOk()->assertJsonPath('appointment.arrivalStatus','Late')->assertJsonPath('appointment.lateMinutes',15);
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:05','Asia/Manila'));
 $this->getJson('/api/appointments',appointmentHeaders())->assertOk()->assertJsonPath('appointments.0.lateMinutes',15);
});
it('enforces slot capacity without changing the conflicting request',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $b=$this->verifiedPostJson('/api/appointments',['email'=>'second.visitor@gmail.com']+appointmentInput())->json('appointment');
 foreach([$a,$b] as $index=>$item)$this->patchJson('/api/appointments/'.$item['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>0],appointmentHeaders())->assertStatus($index?409:200);
 expect(DB::table('shared_appointments')->where('id',$b['id'])->value('status'))->toBe('Requested');
});
it('allows an Admin to call two visitors including an appointment',function(){
 $q=readyFlowVisit()['queue'];$headers=appointmentHeaders();
 $a=$this->verifiedPostJson('/api/appointments',['email'=>'second.visitor@gmail.com']+appointmentInput())->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>0],$headers)->assertOk();
 $other=$this->postJson('/api/appointments/'.$a['id'].'/check-in',[],$headers)->assertOk()->json('queue');
 $this->postJson('/api/queue/call-next',[],$headers)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:00','Asia/Manila'));
 $headers=appointmentHeaders(); // A new staff session is required after the simulated idle/day boundary.
 $this->postJson('/api/queue/call-next',[],$headers)->assertOk()->assertJsonPath('queue.id',$other['id']);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$headers)->assertOk();
 $this->checkQueueRequirements($q['id'],$headers);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Completed'],$headers)->assertOk();
 $this->patchJson('/api/queue/'.$other['id'],['status'=>'Serving'],$headers)->assertOk();
});
it('records transfer stages and keeps the appointment service aligned',function(){
 $r=readyFlowVisit();$q=$r['queue'];$path='/api/queue/'.$q['id'];$h=appointmentHeaders();
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:40','Asia/Manila'));
 $this->patchJson($path,['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Visitor requested correction','transferRevision'=>0],$h)->assertOk()->assertJsonPath('queue.serviceHistory.0.serviceKey','good_moral')->assertJsonPath('queue.serviceHistory.0.outcome','Transferred')->assertJsonPath('queue.servingAt',null);
 $this->getJson('/api/appointments', $h)->assertJsonPath('appointments.0.service','Student ID-Related Requests');
 $log=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_visitor_log')->value('payload')),true);
 expect($log['timeOut'])->toBeNull();expect($log['serviceHistory'][0]['serviceKey'])->toBe('good_moral');
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);$this->patchJson($path,['status'=>'Completed'],$h)->assertOk();
 $this->getJson('/api/service-records',$h)->assertJsonPath('transactions.0.serviceHistory.0.serviceKey','good_moral');
});
it('returns absent visitors with a new ordering timestamp',function(){
 $q=readyFlowVisit()['queue'];$path='/api/queue/'.$q['id'];$h=appointmentHeaders();
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Skipped'],$h)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:00','Asia/Manila'));
 $h=appointmentHeaders(); // A new staff session is required after the simulated idle/day boundary.
 $returned=$this->patchJson($path,['status'=>'Waiting'],$h)->assertOk()->json('queue.queueEnteredAt');
 expect(CarbonImmutable::parse($returned)->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-10-13 11:00');
});
it('recovers unfinished appointments without duplicating the queue or losing history',function(){
 $r=readyFlowVisit();$q=$r['queue'];$h=appointmentHeaders();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$h)->assertOk();$this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$h)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 09:00','Asia/Manila'));
 $h=appointmentHeaders(); // A new staff session is required after the simulated idle/day boundary.
 \App\Support\QueueDayClosure::run();
 $a=DB::table('shared_appointments')->first();
 $this->patchJson('/api/appointments/'.$a->id,['date'=>'2026-10-14','time'=>'10:00','revision'=>$a->revision],$h)->assertOk();
 $this->getJson('/api/appointments/visit/'.$a->visit_id,$h)->assertJsonPath('queue',null);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Waiting'],$h)->assertConflict();
 $this->postJson('/api/appointments/'.$a->id.'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],$h)->assertOk()->assertJsonPath('queue.id',$q['id'])->assertJsonPath('queue.serviceHistory.0.outcome','Unfinished');
 expect(DB::table('queues')->count())->toBe(1);
});
it('arranges a follow-up under the same Visit ID and retains uploads',function(){
 $r=readyFlowVisit();$q=$r['queue'];$h=appointmentHeaders();
 $a=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Bring the remaining requirements tomorrow'],$h)->assertOk()->assertJsonPath('appointment.visitId',$q['visitId'])->assertJsonPath('queue.status','Unfinished')->assertJsonPath('appointment.status','Requested')->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>$a['revision']],$h)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 10:00','Asia/Manila'));
 $h=appointmentHeaders(); // A new staff session is required after the simulated idle/day boundary.
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],$h)->assertOk()->assertJsonPath('queue.id',$q['id']);
 expect(DB::table('queues')->count())->toBe(1);
});
it('blocks transferring a confidential visit through a public target service',function(){
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);
 $q=readyFlowVisit('incident_report')['queue'];assignQueueCase($q);
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>false]);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Waiting','serviceKey'=>'other'],appointmentHeaders())->assertConflict();
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Waiting','serviceKey'=>'other'],appointmentHeaders())->assertConflict();
});
it('flags calendar conflicts and queues a closure notice while retaining the booking',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>0],appointmentHeaders())->assertOk();
 $calendar=\App\Support\OfficeCalendar::get();$calendar['days']['2026-10-14']=['type'=>'closed','name'=>'Office meeting'];
 $this->putJson('/api/calendar',['calendar'=>$calendar,'effects'=>['affected'=>1,'decision'=>'review']],appointmentHeaders())->assertOk();
 $this->getJson('/api/appointments',appointmentHeaders())->assertJsonPath('appointments.0.status','Booked')->assertJsonPath('appointments.0.rescheduleRequested',true)->assertJsonPath('appointments.0.calendarReview',true);
 expect(DB::table('notification_outbox')->where('kind','calendar-change')->count())->toBe(1);
});
it('keeps case resolution separate from a completed visit and preserves it on completion retries',function(){
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);
 $q=readyFlowVisit('incident_report')['queue'];$h=appointmentHeaders();assignQueueCase($q);$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $this->checkQueueRequirements($q['id'],$h);
 $q=$this->patchJson($path,['status'=>'Completed'],$h)->assertOk()->assertJsonPath('queue.caseStatus','Open')->json('queue');
 $record='/api/service-records/'.$q['transactionId'];
 $this->patchJson($record,['escalation'=>'Resolved','caseStatus'=>'Resolved','ownerId'=>'admin','dueDate'=>'2026-10-20','nextAction'=>'Confirm resolution with visitor','notes'=>'Concern resolved after review','revision'=>0],$h)->assertOk();
 $this->getJson('/api/visits/'.$q['visitId'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('queue.status','Completed')->assertJsonPath('queue.caseStatus','Resolved');
 $this->patchJson($path,['status'=>'Completed'],$h)->assertOk()->assertJsonPath('queue.caseStatus','Resolved');
});
it('reserves a slot for one appointment even when an older configuration allows more',function(){
 $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload'),true);$settings['appointmentSlotCapacity']=2;
 DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings)]);
 $d=appointmentInput();$query='/api/appointment-slots?'.http_build_query(['date'=>$d['date'],'office'=>$d['office']]);
 $this->verifiedPostJson('/api/appointments',$d)->assertCreated();
 expect($this->getJson($query)->assertOk()->json('slots'))->not->toContain($d['time']);
 $this->verifiedPostJson('/api/appointments',$d)->assertConflict();
});
it('enforces one appointment per slot while saving parallel-service settings',function(){
 DB::table('staff_users')->where('id','admin')->update(['role'=>'SUPER_ADMIN']);
 $settings=['maintenanceMode'=>false,'sessionTimeout'=>30,'gracePeriodMinutes'=>15,'noShowThresholdMinutes'=>60,'appointmentSlotCapacity'=>1,'allowParallelService'=>true];
 $this->putJson('/api/settings',['settings'=>$settings,'revision'=>0],appointmentHeaders())->assertOk()->assertJsonPath('settings.appointmentSlotCapacity',1)->assertJsonPath('settings.allowParallelService',true);
 $settings['appointmentSlotCapacity']=2;
 $this->putJson('/api/settings',['settings'=>$settings,'revision'=>1],appointmentHeaders())->assertUnprocessable();
});
it('marks a recovered but missed booking as no-show and allows another reschedule',function(){
 $r=readyFlowVisit();$q=$r['queue'];$h=appointmentHeaders();
 $a=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Return with additional documents'],$h)->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>$a['revision']],$h)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-14 11:01','Asia/Manila'));
 $h=appointmentHeaders(); // A new staff session is required after the simulated idle/day boundary.
 $this->artisan('appointments:no-shows')->assertSuccessful();
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();expect($row->status)->toBe('No-show');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-15','time'=>'10:00','revision'=>$row->revision],$h)->assertOk();
});
it('records why a visit was not served without creating a completed transaction',function(){
 $q=readyFlowVisit()['queue'];
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','closureReason'=>'Visitor left before service.'],appointmentHeaders())->assertOk()->assertJsonPath('queue.closureReason','Visitor left before service.')->assertJsonPath('queue.requestStatus','Pending')->assertJsonPath('queue.cancelledBy','Admin')->assertJsonPath('queue.cancelledByName','Admin');
 expect(DB::table('shared_transactions')->count())->toBe(0);expect(DB::table('shared_visitor_log')->count())->toBe(1);
 $log=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_visitor_log')->value('payload')),true);expect($log['timeOut'])->not->toBeNull();
});
it('does not let completion retries change the service or owning Admin',function(){
 $q=readyFlowVisit()['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];
 foreach(['Called','Serving','Completed'] as $status){if($status==='Completed')$this->checkQueueRequirements($q['id'],$h);$this->patchJson($path,['status'=>$status],$h)->assertOk();}
 $this->patchJson($path,['status'=>'Completed','serviceKey'=>'student_id'],$h)->assertConflict();
 $this->patchJson($path,['status'=>'Completed'],$h)->assertOk()->assertJsonPath('queue.assignedAdminId','admin');
 expect(DB::table('shared_transactions')->count())->toBe(1);
});
it('shares submitted requests with Admin and protects visitor retrieval',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->getJson('/api/appointments',appointmentHeaders())->assertOk()->assertJsonPath('appointments.0.visitId',$a['visitId']);
 $this->getJson('/api/appointments/visit/'.($a['visitId']??$a['requestReference']))->assertUnauthorized();
 $this->getJson('/api/appointments/visit/'.($a['visitId']??$a['requestReference']),['X-Visitor-Token'=>VisitorAccess::token('wrong@gmail.com')])->assertForbidden();
 $this->getJson('/api/appointments/visit/'.($a['visitId']??$a['requestReference']),['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk();
 expect(DB::table('shared_appointments')->value('payload'))->not->toContain('student@gmail.com');
});
it('accepts closed-hour requests while rejecting invalid services or file contents',function(){
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 12:30','Asia/Manila'));
 $this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:00','Asia/Manila'));
 $d=appointmentInput();$d['serviceKey']='invented';$this->verifiedPostJson('/api/appointments',$d)->assertUnprocessable();
 $d=appointmentInput();$d['attachments']=[['name'=>'bad.pdf','dataUrl'=>'data:application/pdf;base64,'.base64_encode('not a PDF')]];$this->verifiedPostJson('/api/appointments',$d)->assertUnprocessable();
});
it('validates schedules and creates reminder outbox atomically',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');$path='/api/appointments/'.$a['id'];
 $this->patchJson($path,['date'=>'2026-10-14','time'=>'12:30','revision'=>0],appointmentHeaders())->assertUnprocessable();
 $this->patchJson($path,['date'=>'2026-10-14','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk()->assertJsonPath('appointment.status','Booked');
 expect(DB::table('notification_outbox')->whereIn('kind',['confirmation','reminder'])->count())->toBe(2);
 $this->patchJson($path,['date'=>'2026-10-14','time'=>'11:30','revision'=>0],appointmentHeaders())->assertConflict();
 $this->patchJson($path,['date'=>'2026-10-14','time'=>'11:30','revision'=>1],appointmentHeaders())->assertOk();
 expect(DB::table('notification_outbox')->where('status','superseded')->count())->toBe(2);
});
it('schedules a reminder for an appointment confirmed within one day',function(){
 $d=appointmentInput();$a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>$d['date'],'time'=>$d['time'],'revision'=>0],appointmentHeaders())->assertOk();
 $reminder=DB::table('notification_outbox')->where('kind','reminder')->first();
 expect($reminder)->not->toBeNull();
 expect(CarbonImmutable::parse($reminder->send_at,'UTC')->isFuture())->toBeTrue();
 expect(CarbonImmutable::parse($reminder->send_at,'UTC')->lessThan(CarbonImmutable::parse($reminder->scheduled_at,'UTC')))->toBeTrue();
});
it('does not require an appointment visitor to upload proof of payment',function(){
 $service=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);
 $service['requirements']=['Proof of Payment','Valid School ID'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $input=appointmentInput();$input['attachments']=array_slice($input['attachments'],0,1);$input['attachments'][0]['requirement']='Valid School ID';
 $this->verifiedPostJson('/api/appointments',$input)->assertCreated()->assertJsonPath('appointment.requirementsSnapshot.requirements',['Valid School ID']);
 $service['requirements']=['Proof of Payment'];DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 // A different visitor: one visitor may hold only one active request per service and date.
 $input=appointmentInput();$input['email']='second.visitor@gmail.com';$input['attachments']=[];$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->assertJsonPath('appointment.requirementsSnapshot.requirements',[]);
 expect(\App\Support\ServiceRequirements::forVisit($service,'walkin'))->toContain('Proof of Payment');
});
it('blocks payment-required appointment check-in until a current payment receipt is recorded',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();
 $a=appointmentInput();$appointment=$this->verifiedPostJson('/api/appointments',$a)->assertCreated()->json('appointment');
 setAppointmentPaymentRequirement($appointment['id'],'required');$h=appointmentHeaders();
 $this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],$h)->assertOk();
 $this->postJson('/api/appointments/'.$appointment['id'].'/check-in',[],$h)->assertConflict()->assertJsonPath('message','Payment must first be received and recorded by OSS personnel before check-in.');
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:10','Asia/Manila'));
 $this->postJson('/api/receipt-evidence/appointment/'.$appointment['id'],['kind'=>'payment','eventAt'=>'2026-10-13T10:05:00+08:00','evidence'=>'Official payment receipt 456','revision'=>0],$h)->assertOk()->assertJsonPath('emailQueued',true);
 $this->getJson('/api/receipt-evidence/appointment/'.$appointment['id'],$h)->assertOk()->assertJsonPath('paymentStatus','received')->assertJsonPath('paymentReceivedAt','2026-10-13T10:05:00+08:00');
 $this->postJson('/api/receipt-evidence/appointment/'.$appointment['id'],['kind'=>'payment','eventAt'=>'2026-10-13T10:06:00+08:00','evidence'=>'Corrected official payment receipt 456','revision'=>1,'correctionOf'=>0,'reason'=>'Correct the receipt timestamp'], $h)->assertOk()->assertJsonPath('emailQueued',false);
 $this->getJson('/api/receipt-evidence/appointment/'.$appointment['id'],$h)->assertOk()->assertJsonPath('paymentStatus','received')->assertJsonPath('paymentReceivedAt','2026-10-13T10:06:00+08:00');
 expect(DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->count())->toBe(1);
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));
 $h=appointmentHeaders();
 $this->postJson('/api/appointments/'.$appointment['id'].'/check-in',[],$h)->assertOk()->assertJsonPath('appointment.status','Checked-in');
});
it('allows no-fee check-in without recording payment',function(){
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 setAppointmentPaymentRequirement($appointment['id'],'not_required');$h=appointmentHeaders();
 $this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],$h)->assertOk();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 10:30','Asia/Manila'));
 $h=appointmentHeaders();
 $this->postJson('/api/appointments/'.$appointment['id'].'/check-in',[],$h)->assertOk()->assertJsonPath('appointment.status','Checked-in');
});
it('does not accept another appointment or service period payment evidence for check-in',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();$h=appointmentHeaders();
 $other=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 setAppointmentPaymentRequirement($other['id'],'required');
 $this->patchJson('/api/appointments/'.$other['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],$h)->assertOk();
 $this->postJson('/api/receipt-evidence/appointment/'.$other['id'],['kind'=>'payment','eventAt'=>'2026-10-13T10:00:00+08:00','evidence'=>'Receipt for another visit 456','revision'=>0],$h)->assertOk();
 $target=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');setAppointmentPaymentRequirement($target['id'],'required');
 $this->patchJson('/api/appointments/'.$target['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],$h)->assertOk();
 $this->postJson('/api/appointments/'.$target['id'].'/check-in',[],$h)->assertConflict();
 $targetRow=DB::table('shared_appointments')->where('id',$target['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($targetRow->payload),true);
 $key='appointment:'.$target['id'];$entry=['kind'=>'payment','eventAt'=>'2026-10-13T10:00:00+08:00','recordedAt'=>'2026-10-13T10:00:00+08:00','recordedBy'=>'admin','evidence'=>'Old service period receipt 987','serviceKey'=>'good_moral','transferRevision'=>1,'requirementsSnapshot'=>$data['requirementsSnapshot']];
 DB::table('personnel_assignments')->insert(['id'=>$key,'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','receipt_evidence_payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['version'=>1,'key'=>$key,'history'=>[$entry]])),'receipt_evidence_revision'=>1,'created_at'=>now(),'updated_at'=>now()]);
 $this->postJson('/api/appointments/'.$target['id'].'/check-in',[],$h)->assertConflict();
});
it('queues payment reminders only for confirmed fee-required appointments and refreshes rescheduled details',function(){
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');setAppointmentPaymentRequirement($appointment['id'],'required');$h=appointmentHeaders();
 $first=$this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],$h)->assertOk()->json('appointment');
 $confirmation=DB::table('notification_outbox')->where('kind','confirmation')->first();$message=\App\Support\PrivateNotification::read($confirmation);
 $payment=DB::table('notification_outbox')->where('kind','payment-reminder')->where('status','pending')->first();$paymentMessage=\App\Support\PrivateNotification::read($payment);
 expect($message['subject'])->toBe('Appointment Ticket Pass')->and($message['body'])->not->toContain('Payment reminder','authorized OSS payment process','proof of payment');
 expect($payment)->not->toBeNull()->and($paymentMessage['subject'])->toBe('Payment Reminder – Your UniServe Appointment')->and($paymentMessage['body'])->toContain('Hi Student Name','Good Moral Character','Oct 14, 2026','11:00 AM','Payment is required','authorized OSS payment process','OSS personnel will record your payment','does not process online payments','do not need to upload proof of payment');
 $ticketHtml=\App\Support\OfficeMail::html('Appointment Ticket Pass',$message['body']);$ticketText=html_entity_decode(strip_tags($ticketHtml),ENT_QUOTES|ENT_HTML5,'UTF-8');
 preg_match('/<h2[^>]*>Arrival Guidelines<\/h2>\s*<ul[^>]*>(.*?)<\/ul>/s',$ticketHtml,$guidelines);
 expect($ticketHtml)->toContain('Appointment Ticket Pass','Status','Service','Appointment date','Appointment time','Visit ID','Office of Student Services')->and($ticketText)->not->toContain('payment','online payment','proof of payment');
 expect($guidelines[1]??'')->not->toBe('')->and(preg_match_all('/<li\b/',$guidelines[1]))->toBe(5);
 $paymentHtml=\App\Support\OfficeMail::html('Payment Reminder',$paymentMessage['body']);$paymentText=html_entity_decode(strip_tags($paymentHtml),ENT_QUOTES|ENT_HTML5,'UTF-8');
 expect($paymentHtml)->toContain('<h1 style="margin:0 0 12px;font-family:Georgia,serif;font-size:21px;color:#600000">Payment Reminder</h1>')->and($paymentText)->toContain('Student Name','Good Moral Character','Oct 14, 2026','11:00 AM','authorized OSS payment process','OSS personnel will record your payment','does not process online payments','do not need to upload proof of payment');
 DB::table('notification_outbox')->where('kind','payment-reminder')->update(['status'=>'sent']);
 $this->postJson('/api/notifications',['visitId'=>$first['visitId'],'email'=>'student@gmail.com','name'=>'Student Visitor','service'=>'Good Moral Character','date'=>'2026-10-14','time'=>'11:00','kind'=>'confirmation'],$h)->assertAccepted();
 expect(DB::table('notification_outbox')->where('kind','payment-reminder')->count())->toBe(1)->and(DB::table('notification_outbox')->where('kind','payment-reminder')->value('status'))->toBe('sent')->and(DB::table('notification_outbox')->where('kind','confirmation')->count())->toBe(1);
 DB::table('notification_outbox')->where('kind','payment-reminder')->update(['status'=>'pending']);
 $second=$this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-15','time'=>'11:30','revision'=>$first['revision']],$h)->assertOk()->json('appointment');
 $latest=DB::table('notification_outbox')->where('visit_id',$second['visitId'])->where('kind','rescheduled')->where('status','pending')->first();
 expect($latest)->not->toBeNull()->and(\App\Support\PrivateNotification::read($latest)['body'])->toContain('Oct 15, 2026','11:30 AM');
 expect(\App\Support\PrivateNotification::read($latest)['body'])->not->toContain('Payment reminder','proof of payment')->and(DB::table('notification_outbox')->where('kind','confirmation')->where('status','superseded')->exists())->toBeTrue();
 expect(DB::table('notification_outbox')->where('kind','payment-reminder')->where('status','superseded')->exists())->toBeTrue()->and(DB::table('notification_outbox')->where('kind','payment-reminder')->where('status','pending')->count())->toBe(1);
});
it('does not send payment reminders for services that do not require payment',function(){
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');setAppointmentPaymentRequirement($appointment['id'],'not_required');
 $this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 $confirmation=DB::table('notification_outbox')->where('kind','confirmation')->first();
 expect(\App\Support\PrivateNotification::read($confirmation)['body'])->not->toContain('Payment reminder')->and(DB::table('notification_outbox')->where('kind','payment-reminder')->count())->toBe(0);
});
it('retries failed payment reminder delivery through the notification outbox',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');setAppointmentPaymentRequirement($appointment['id'],'required');
 $this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 DB::table('notification_outbox')->where('kind','!=','payment-reminder')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andThrow(new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('SMTP temporary rejection',451));
 $this->artisan('notifications:send')->assertSuccessful();
 $failed=DB::table('notification_outbox')->where('kind','payment-reminder')->first();
 expect($failed->status)->toBe('pending')->and($failed->attempts)->toBe(1)->and($failed->last_error)->toBe('SMTP explicitly rejected the message.');
});
it('delivers the payment reminder with its own subject and rendered heading',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');setAppointmentPaymentRequirement($appointment['id'],'required');
 $this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 DB::table('notification_outbox')->where('kind','!=','payment-reminder')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->artisan('notifications:send')->assertSuccessful();
 $message=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages()->first(fn($queued)=>$queued->getOriginalMessage()->getSubject()==='Payment Reminder – Your UniServe Appointment')?->getOriginalMessage();
 expect($message)->not->toBeNull();
 expect($message->getHtmlBody())->toContain('Visit ID',$appointment['visitId'])->and($message->getTextBody())->toContain('Visit ID',$appointment['visitId'],'authorized OSS payment process','does not process online payments','do not need to upload proof of payment');
 expect($message->getSubject())->toBe('Payment Reminder – Your UniServe Appointment')->and($message->getHtmlBody())->toContain('>Payment Reminder</h1>','Payment is required','authorized OSS payment process','OSS personnel will record your payment','does not process online payments','do not need to upload proof of payment');
});
it('supersedes payment reminders on receipt and rejects a stale reminder in the worker',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();$h=appointmentHeaders();
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');setAppointmentPaymentRequirement($appointment['id'],'required');
 $this->patchJson('/api/appointments/'.$appointment['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],$h)->assertOk();
 $reminder=DB::table('notification_outbox')->where('kind','payment-reminder')->first();expect($reminder)->not->toBeNull();
 $this->postJson('/api/receipt-evidence/appointment/'.$appointment['id'],['kind'=>'payment','eventAt'=>now()->toIso8601String(),'evidence'=>'Official receipt reference 945','revision'=>0],$h)->assertOk()->assertJsonPath('emailQueued',true);
 expect(DB::table('notification_outbox')->where('id',$reminder->id)->value('status'))->toBe('superseded');
 DB::table('notification_outbox')->where('id',$reminder->id)->update(['status'=>'pending','send_at'=>now(),'attempts'=>0]);
 DB::table('notification_outbox')->where('id','!=',$reminder->id)->where('status','pending')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->artisan('notifications:send')->assertSuccessful();
 $messageStore=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages();
 expect(DB::table('notification_outbox')->where('id',$reminder->id)->value('status'))->toBe('superseded')
  ->and($messageStore->filter(fn($queued)=>$queued->getOriginalMessage()->getSubject()==='Payment Reminder â€“ Your UniServe Appointment'))->toHaveCount(0)
  ->and(DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->value('status'))->toBe('sent');
});
it('renders the configured visitor Check My Visit link in HTML and plain text',function(){
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$appointment['id'])->first();
 \App\Support\VisitProcess::notify($row,'request-expired','Your unconfirmed request needs a new schedule. Open My Visit to request another time.');
 config(['services.uniserve.login_url'=>'https://oss.uniserve.vercel.app/Landing/landing.html','mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->artisan('notifications:send')->assertSuccessful();
 $message=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 $url='https://oss.uniserve.vercel.app/User/user.html?flow=checkvisit';
 expect($message->getHtmlBody())->toContain('href="'.$url.'"','Open Check My Visit')
  ->and($message->getTextBody())->toContain('Open Check My Visit ('.$url.')')
  ->and($message->getHtmlBody())->not->toContain('/Admin/','/api/appointments/');
});
it('marks ambiguous SMTP outcomes uncertain and permits an audited staff retry',function(){
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $notice=DB::table('notification_outbox')->where('kind','request-received')->first();
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('SMTP connection closed after DATA'));
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('id',$notice->id)->value('status'))->toBe('uncertain')
  ->and(DB::table('system_audit')->where('action','Appointment email outcome uncertain')->exists())->toBeTrue();
 \Illuminate\Support\Facades\Queue::fake();
 $this->postJson('/api/notifications/retry-uncertain',['id'=>$notice->id,'reason'=>'Reviewed provider logs; retrying accepted by OSS.'],appointmentHeaders())->assertAccepted();
 expect(DB::table('notification_outbox')->where('id',$notice->id)->value('status'))->toBe('pending')->and(DB::table('notification_outbox')->where('id',$notice->id)->value('attempts'))->toBe(0);
});
it('marks stale email sends uncertain and exposes an audited explicit retry',function(){
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $notice=DB::table('notification_outbox')->where('kind','request-received')->first();
 DB::table('notification_outbox')->where('id',$notice->id)->update(['status'=>'sending','updated_at'=>now()->subMinutes(11)]);
 config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('id',$notice->id)->value('status'))->toBe('uncertain')
  ->and(DB::table('system_audit')->where('action','Email delivery outcome uncertain')->exists())->toBeTrue();
 \Illuminate\Support\Facades\Queue::fake();
 $this->postJson('/api/notifications/retry-uncertain',['id'=>$notice->id,'reason'=>'Reviewed delivery logs; retrying requested by OSS.'],appointmentHeaders())->assertAccepted()->assertJsonPath('queued',true);
 expect(DB::table('notification_outbox')->where('id',$notice->id)->value('status'))->toBe('pending')
  ->and(DB::table('notification_outbox')->where('id',$notice->id)->value('attempts'))->toBe(0)
  ->and(DB::table('system_audit')->where('action','Uncertain email queued for explicit retry')->exists())->toBeTrue();
 \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\DeliverAppointmentNotifications::class);
});
it('queues one private payment receipt confirmation only after a successful staff receipt record',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();$h=appointmentHeaders();
 $appointment=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');setAppointmentPaymentRequirement($appointment['id'],'required');
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 20:00','Asia/Manila'));$receiptTime=now()->toIso8601String();$h=appointmentHeaders();
 $path='/api/receipt-evidence/appointment/'.$appointment['id'];
 $this->postJson($path,['kind'=>'payment','eventAt'=>$receiptTime,'evidence'=>'bad','revision'=>0],$h)->assertUnprocessable();
 expect(DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->count())->toBe(0);
 $this->postJson($path,['kind'=>'payment','eventAt'=>$receiptTime,'evidence'=>'official receipt reference 765','revision'=>0],$h)->assertOk()->assertJsonPath('emailQueued',true);
 $this->postJson($path,['kind'=>'payment','eventAt'=>$receiptTime,'evidence'=>'official receipt reference 765','revision'=>0],$h)->assertConflict();
 expect(DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->count())->toBe(1);
 $notice=DB::table('notification_outbox')->where('kind','payment-receipt-confirmed')->first();$body=\App\Support\PrivateNotification::read($notice)['body'];
 expect($body)->toContain('recorded your payment','Good Moral Character','Appointment date:')->not->toContain('Admin');
 DB::table('notification_outbox')->where('id','!=',$notice->id)->where('status','pending')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->artisan('notifications:send')->assertSuccessful();
 $sent=DB::table('notification_outbox')->where('id',$notice->id)->first();$mail=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 expect($sent->status)->toBe('sent')->and($mail->getSubject())->toBe('Payment received and recorded')->and($mail->getHtmlBody())->toContain('Payment received and recorded','recorded your payment')->and($mail->getTextBody())->toContain('Payment received and recorded','Good Moral Character');
 $this->postJson($path,['kind'=>'payment','eventAt'=>$receiptTime,'evidence'=>'bad','revision'=>1],[])->assertUnauthorized();
 $this->postJson($path,['kind'=>'payment','eventAt'=>$receiptTime,'evidence'=>'visitor cannot record this','revision'=>1],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertUnauthorized();
 DB::table('staff_users')->insert(['id'=>'super','full_name'=>'Super Admin','role'=>'SUPER_ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true]);
 $super=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','super')->first())];
 $this->postJson($path,['kind'=>'payment','eventAt'=>$receiptTime,'evidence'=>'unauthorized staff cannot record','revision'=>1],$super)->assertForbidden();
});
it('checks in once and completes log and transaction together',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 $visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',[],$visitor)->assertForbidden();
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertOk()->json('queue');
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertOk()->assertJsonPath('queue.id',$q['id']);
 expect(DB::table('queues')->count())->toBe(1);expect($q['number'])->toMatch('/^A-\d{3}$/');expect($q['isPWD'])->toBeTrue();
 $path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],appointmentHeaders())->assertConflict();
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:00','Asia/Manila'));
 $this->patchJson($path,['status'=>'Completed'],appointmentHeaders())->assertConflict();
 $this->patchJson($path,['status'=>'Called'],appointmentHeaders())->assertOk();
 $this->patchJson($path,['status'=>'Serving'],appointmentHeaders())->assertOk();
 $this->checkQueueRequirements($q['id'],appointmentHeaders());
 $this->patchJson($path,['status'=>'Completed'],appointmentHeaders())->assertOk();
 $this->patchJson($path,['status'=>'Completed'],appointmentHeaders())->assertOk();
 expect(DB::table('shared_transactions')->count())->toBe(1);expect(DB::table('shared_visitor_log')->count())->toBe(1);
 $this->getJson('/api/service-records',appointmentHeaders())->assertOk()->assertJsonPath('visitorLog.0.name','Student Name');
 expect(DB::table('shared_appointments')->value('status'))->toBe('Completed');
});
it('cancels requests and prevents check-in after cancellation',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');$v=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',[],$v)->assertOk()->assertJsonPath('status','Cancelled');
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertConflict();
});
it('reuses submission keys instead of creating duplicate requests on retry',function(){
 $d=appointmentInput();$d['submissionKey']=(string)\Illuminate\Support\Str::uuid();
 $a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 $this->verifiedPostJson('/api/appointments',$d)->assertCreated()->assertJsonPath('appointment.id',$a['id'])->assertJsonPath('ticketEmailStatus','queued');
 expect(DB::table('shared_appointments')->count())->toBe(1)->and(DB::table('notification_outbox')->where('kind','request-received')->count())->toBe(1)->and(DB::table('notification_outbox')->where('kind','appointment-ticket')->count())->toBe(0);
});
it('sends the request-received email with one appointment pass attachment and records delivery',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','request-received')->value('status'))->toBe('sent')->and(DB::table('notification_outbox')->where('kind','appointment-ticket')->count())->toBe(0);
 $messages=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages();
 $message=$messages->last()->getOriginalMessage();
 $attachment=$message->getAttachments()[0];expect($message->getSubject())->toBe('Appointment request received')->and(array_values($message->getTo())[0]->getAddress())->toBe('student@gmail.com')->and($message->getAttachments())->toHaveCount(1)->and($attachment->getFilename())->toBe('UniServe-'.$a['requestReference'].'-ticket.pdf')->and($attachment->getContentType())->toBe('application/pdf')->and($attachment->getBody())->toStartWith('%PDF-1.4')->toContain($a['requestReference'],'Pending approval','AWAITING SCHEDULE CONFIRMATION')->and($message->getTextBody())->toContain('Appointment request received','We received your appointment request');
});
it('sends one confirmed appointment pass with its PDF, current Visit ID, and five arrival guidelines',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $booked=$this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk()->json('appointment');
 DB::table('notification_outbox')->where('kind','request-received')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $this->artisan('notifications:send')->assertSuccessful();
 $message=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 $attachment=$message->getAttachments()[0];$html=$message->getHtmlBody();
 preg_match('/<h2[^>]*>Arrival Guidelines<\/h2>\s*<ul[^>]*>(.*?)<\/ul>/s',$html,$guidelines);
 expect($message->getSubject())->toBe('Appointment Ticket Pass')->and(array_values($message->getTo())[0]->getAddress())->toBe('student@gmail.com')->and($message->getAttachments())->toHaveCount(1)->and($attachment->getFilename())->toBe('UniServe-'.$booked['visitId'].'-ticket.pdf')->and($attachment->getBody())->toStartWith('%PDF-1.4')->toContain($booked['visitId'],'Confirmed appointment')->and($html)->toContain($booked['visitId'],'Appointment Ticket Pass','Appointment date','Appointment time')->and(preg_match_all('/<li\b/',$guidelines[1]??''))->toBe(5);
});
it('keeps a saved appointment when ticket email delivery fails',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andThrow(new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('SMTP temporary rejection',451));
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('shared_appointments')->where('id',$a['id'])->exists())->toBeTrue()->and(DB::table('notification_outbox')->where('kind','request-received')->value('status'))->toBe('pending');
});
it('protects chat ownership and rejects forged chat tokens',function(){
 \Illuminate\Support\Facades\Queue::fake();
 $data=['visitorName'=>'Visitor Name','visitorType'=>'Guest','email'=>'student@gmail.com','text'=>'Hello office'];
 $first=$this->postJson('/api/chats',$data,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertCreated()->json();
 $second=$this->postJson('/api/chats',$data,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertCreated()->json();
 $path='/api/chats/'.$first['chat']['id'];
 $this->getJson($path)->assertUnauthorized();
 $this->getJson($path,['X-Chat-Token'=>$second['chatToken']])->assertUnauthorized();
 $this->getJson($path,['X-Chat-Token'=>$first['chatToken']])->assertOk();
 $this->postJson($path.'/messages',['text'=>'Staff reply'],appointmentHeaders())->assertOk()->assertJsonPath('chat.messages.1.sender','staff');
 $this->getJson('/api/chats',['X-Visitor-Token'=>VisitorAccess::token('wrong@gmail.com')])->assertJsonCount(0,'chats');
 expect(DB::table('shared_chats')->value('payload'))->not->toContain('Hello office');
});
it('keeps personal details off the public queue and protects visit endpoints',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 $a=\App\Http\Controllers\AppointmentController::present(DB::table('shared_appointments')->where('id',$a['id'])->first());
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->json('queue');
 $public=$this->getJson('/api/public-queue')->assertOk()->json('queues.0');
 expect($public)->not->toHaveKeys(['name','email','contact','idNumber','attachments','serviceLabel','isSenior','isPWD'])->toHaveKey('isPriority');
 $this->getJson('/api/visits/'.$a['visitId'])->assertUnauthorized();
 $this->postJson('/api/visits/'.$a['visitId'].'/cancel')->assertUnauthorized();
 $this->getJson('/api/visits/'.$a['visitId'],['X-Visitor-Token'=>VisitorAccess::token('wrong@gmail.com')])->assertForbidden();
 $this->getJson('/api/visits/'.$a['visitId'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertHeader('Cache-Control','no-store, private');
});
it('requires staff authorization for chat management and settings changes',function(){
 \Illuminate\Support\Facades\Queue::fake();
 $c=$this->postJson('/api/chats',['visitorName'=>'Visitor Name','visitorType'=>'Guest','email'=>'student@gmail.com','text'=>'Hello'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->json('chat');
 $this->deleteJson('/api/chats/'.$c['id'])->assertUnauthorized();
 $this->patchJson('/api/chats/'.$c['id'],['status'=>'Closed'],appointmentHeaders())->assertOk();
 $this->putJson('/api/settings',['settings'=>[],'revision'=>0],appointmentHeaders())->assertForbidden();
});
it('requires verified chat email and queues the private code without returning it',function(){
 \Illuminate\Support\Facades\Queue::fake();
 $d=['visitorName'=>'Visitor Name','visitorType'=>'Guest','email'=>'student@gmail.com','text'=>'Hello'];
 $this->postJson('/api/chats',$d)->assertUnauthorized();
 $this->postJson('/api/chats',$d,['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $headers=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $result=$this->postJson('/api/chats',$d,$headers)->assertCreated()->assertJsonMissingPath('chatCode');
 $id=$result->json('chat.id'); $token=$result->json('chatToken');
 $this->getJson('/api/chats/'.$id)->assertUnauthorized();
 $this->getJson('/api/chats/'.$id,['X-Chat-Token'=>$token])->assertOk();
 $jobs=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendChatCode::class);expect($jobs)->toHaveCount(1);
 $code=$jobs->first()->code;expect($jobs->first()->email)->toBe('student@gmail.com');
 $this->postJson('/api/chats/resume',['code'=>$code])->assertOk()->assertJsonPath('chat.id',$id)->assertJsonStructure(['chatToken']);
 $this->postJson('/api/chats/resume',['code'=>str_repeat('A',32)])->assertNotFound();
 $d['attachments']=[['name'=>'test.html','dataUrl'=>'javascript:alert(1)']];
 $this->postJson('/api/chats',$d,$headers)->assertUnprocessable();
});
/** A complete ARTA CSM (Annex A v2) response; feedback rejects the retired rating payload. */
function csmFeedback(array $overrides=[]):array{return $overrides+['cc1'=>1,'cc2'=>1,'cc3'=>1,'sqd'=>array_fill(0,9,5)];}
it('allows feedback once only after completion and for the correct visitor',function(){
 $q=['id'=>'feedback-q','visitId'=>'VIS-FEEDBACK','email'=>'student@gmail.com','name'=>'Student','status'=>'Completed'];
 DB::table('queues')->insert(['id'=>$q['id'],'queue_number'=>'G-001','visitor_type'=>'Student','service_label_text'=>'Good Moral','source'=>'Walk-in','status'=>'Completed','visit_id'=>$q['visitId'],'email_hash'=>\App\Support\EmailIndex::key($q['email']),'portal_payload'=>\App\Support\QueueData::write($q)]);
 $path='/api/queue/'.$q['id'].'/feedback';
 $this->postJson($path,csmFeedback())->assertUnauthorized();
 $this->postJson($path,csmFeedback(),['X-Visitor-Token'=>VisitorAccess::token('wrong@gmail.com')])->assertForbidden();
 $v=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson($path,csmFeedback(['suggestions'=>'Helpful office']),$v)->assertOk();
 $this->postJson($path,csmFeedback(['sqd'=>array_fill(0,9,1)]),$v)->assertConflict();
});
it('identifies and authorizes the visitor before validating feedback fields',function(){
 $q=['id'=>'feedback-order','visitId'=>'VIS-ORDER','email'=>'student@gmail.com','name'=>'Student','status'=>'Completed'];
 DB::table('queues')->insert(['id'=>$q['id'],'queue_number'=>'G-002','visitor_type'=>'Student','service_label_text'=>'Good Moral','source'=>'Walk-in','status'=>'Completed','visit_id'=>$q['visitId'],'email_hash'=>\App\Support\EmailIndex::key($q['email']),'portal_payload'=>\App\Support\QueueData::write($q)]);
 $path='/api/queue/'.$q['id'].'/feedback';$invalid=['cc1'=>9];
 // Unauthenticated: 401 even when the body is invalid or empty.
 $this->postJson($path,$invalid)->assertUnauthorized();
 $this->postJson($path,[])->assertUnauthorized();
 $this->postJson($path,$invalid,['X-Visitor-Token'=>'not-a-token'])->assertUnauthorized();
 $this->postJson($path,$invalid+['feedbackToken'=>'forged-link'])->assertUnauthorized();
 $this->postJson($path,$invalid+['feedbackToken'=>['array']])->assertUnauthorized();
 // Authenticated but not the owner, or a staff session: 403 before validation.
 $this->postJson($path,$invalid,['X-Visitor-Token'=>VisitorAccess::token('wrong@gmail.com')])->assertForbidden();
 $this->postJson($path,$invalid,['Authorization'=>'Bearer staff-token'])->assertForbidden();
 // Unknown transaction for an authenticated visitor: 404.
 $v=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson('/api/queue/missing-queue/feedback',$invalid,$v)->assertNotFound();
 // The owner receives validation errors, then a successful single submission (past the 10-per-minute throttle window).
 \Carbon\CarbonImmutable::setTestNow(now()->addSeconds(61));
 $this->postJson($path,$invalid,$v)->assertUnprocessable();
 expect(\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload')))->not->toHaveKey('feedback');
 $this->postJson($path,csmFeedback(),$v)->assertOk();
 $this->postJson($path,csmFeedback(),$v)->assertConflict();
});
it('allows a new visit while feedback remains available',function(){
 $q=['id'=>'feedback-gate','visitId'=>'VIS-GATE','email'=>'student@gmail.com','status'=>'Completed'];
 DB::table('queues')->insert(['id'=>$q['id'],'queue_number'=>'G-001','visitor_type'=>'Guest','service_label_text'=>'Good Moral','source'=>'Walk-in','status'=>'Completed','visit_id'=>$q['visitId'],'email_hash'=>\App\Support\EmailIndex::key($q['email']),'portal_payload'=>\App\Support\QueueData::write($q)]);
 $headers=['X-Visitor-Token'=>VisitorAccess::token($q['email'])];
 $this->getJson('/api/feedback-required')->assertUnauthorized();
 $this->getJson('/api/feedback-required',$headers)->assertOk()->assertJsonPath('pending.visitId',$q['visitId']);
 $this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated();
 $this->postJson('/api/queue/'.$q['id'].'/feedback',csmFeedback(),$headers)->assertOk();
 $this->getJson('/api/feedback-required',$headers)->assertOk()->assertJsonPath('pending',null);
});
it('imports legacy records without overwriting existing records and refuses unsafe files',function(){
 $data=['origin'=>(string)\Illuminate\Support\Str::uuid(),'transactions'=>[['id'=>'legacy-t','code'=>'OSS-OLD','name'=>'Old Visitor','service'=>'good_moral','status'=>'Completed','createdAt'=>'2026-10-01T00:00:00Z']]];
 $this->postJson('/api/import-browser',$data)->assertUnauthorized();
 $this->postJson('/api/import-browser',$data,appointmentHeaders())->assertOk()->assertJsonPath('imported',1);
 $this->postJson('/api/import-browser',$data,appointmentHeaders())->assertOk()->assertJsonPath('imported',0);
 $other=$data;$other['origin']=(string)\Illuminate\Support\Str::uuid();$other['transactions'][0]['name']='Another Visitor';
 $this->postJson('/api/import-browser',$other,appointmentHeaders())->assertOk()->assertJsonPath('imported',1);
 expect(DB::table('shared_transactions')->count())->toBe(2);
 $data['transactions'][0]['id']='unsafe-t';$data['transactions'][0]['attachments']=[['name'=>'bad','dataUrl'=>'javascript:alert(1)']];
 $this->postJson('/api/import-browser',$data,appointmentHeaders())->assertUnprocessable();
});
it('accepts feedback from a scoped visit token without requiring another Gmail verification',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertOk()->json('queue');
 $q['status']='Completed';$q['feedback']=null;
 DB::table('queues')->where('id',$q['id'])->update(['status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($q)]);
 $visitor=VisitorAccess::token($q['email']);$session=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($visitor),true)['session'];
 $token=\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['purpose'=>'visit','visitId'=>$q['visitId'],'expires'=>time()+3600,'session'=>$session]));
 $this->postJson('/api/queue/'.$q['id'].'/feedback',csmFeedback(),['X-Visit-Token'=>$token])->assertOk();
});
it('protects private WebSocket subscriptions and excludes personal records from socket messages',function(){
 config(['reverb.public.host'=>'updates.example.com','reverb.public.port'=>443,'reverb.public.scheme'=>'wss']);
 $this->getJson('/api/realtime/config')->assertOk()->assertJsonPath('host','updates.example.com')->assertJsonPath('port',443)->assertJsonPath('scheme','wss')->assertJsonMissingPath('secret');
 config(['broadcasting.connections.reverb.key'=>'test-key','broadcasting.connections.reverb.secret'=>'test-secret']);
 $data=['socket_id'=>'123.456','channel_name'=>'private-office'];
 $this->postJson('/api/realtime/auth',$data)->assertUnauthorized();
 $this->postJson('/api/realtime/auth',$data,appointmentHeaders())->assertOk()->assertJsonPath('auth','test-key:'.hash_hmac('sha256','123.456:private-office','test-secret'));
 $data['channel_name']='private-unrecognized';$this->postJson('/api/realtime/auth',$data,appointmentHeaders())->assertForbidden();
 expect((new \App\Events\PortalChanged('queue',['public-queue']))->broadcastWith())->toBe(['resource'=>'queue']);
});
it('audits the appointment lifecycle once per change and records rejected visitor actions',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 expect(DB::table('system_audit')->where('action','Appointment request received')->count())->toBe(1);
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 expect(DB::table('system_audit')->where('action','Appointment scheduled')->count())->toBe(1);
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',[],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertForbidden();
 expect(DB::table('system_audit')->where('action','Access denied')->count())->toBe(1);
 $q=$this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertOk()->json('queue');
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertOk();
 expect(DB::table('system_audit')->where('action','Appointment checked in')->count())->toBe(1);
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:00','Asia/Manila'));
 foreach(['Called','Serving','Completed','Completed'] as $status){if($status==='Completed')$this->checkQueueRequirements($q['id'],appointmentHeaders());$this->patchJson('/api/queue/'.$q['id'],['status'=>$status],appointmentHeaders())->assertOk();}
 expect(DB::table('system_audit')->where('action','Visit completed')->count())->toBe(1);
 expect(DB::table('system_audit')->where('action','Service started')->count())->toBe(1);
 $count=DB::table('system_audit')->count();$this->getJson('/api/queue',appointmentHeaders())->assertOk();expect(DB::table('system_audit')->count())->toBe($count);
});
it('queues one private cancellation email and stops the old appointment reminders',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['reason'=>'Visitor schedule conflict'],appointmentHeaders())->assertOk();
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['reason'=>'Visitor schedule conflict'],appointmentHeaders())->assertOk();
 expect(DB::table('notification_outbox')->where('kind','cancelled')->count())->toBe(1);
 expect(DB::table('notification_outbox')->where('kind','!=','cancelled')->where('status','cancelled')->count())->toBe(2);
 $mail=\App\Support\PrivateNotification::read(DB::table('notification_outbox')->where('kind','cancelled')->first());
 expect($mail['subject'])->toBe('Appointment cancelled');expect($mail['body'])->toContain($a['visitId'])->toContain('11:00 AM')->toContain('Cancellation reason: Visitor schedule conflict');
 expect(DB::table('notification_outbox')->where('kind','cancelled')->value('body'))->not->toContain('student@gmail.com');
});

it('restricts service privacy changes to the OSS Head and protects existing appointments',function(){
 $this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated();
 $data=['label'=>'Good Moral Character','icon'=>'cap','requirements'=>[],'confidential'=>true];
 $this->putJson('/api/services/good_moral',$data,appointmentHeaders())->assertForbidden();
 // Confidential access or approver status alone does not authorize the change; it needs the dedicated permission.
 (require database_path('migrations/2026_12_11_000001_add_manage_service_confidentiality_permission.php'))->up();
 DB::table('staff_users')->where('id','admin')->update(['confidential_approver'=>true,'confidential_access'=>true]);
 $this->putJson('/api/services/good_moral',$data,appointmentHeaders())->assertForbidden();
 DB::table('staff_users')->where('id','admin')->update(['manage_service_confidentiality'=>true]);
 $this->putJson('/api/services/good_moral',$data,appointmentHeaders())->assertOk();
 expect(\App\Support\ServicePrivacy::confidential('good_moral'))->toBeTrue();
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>false]);
 $this->getJson('/api/appointments',appointmentHeaders())->assertOk()->assertJsonPath('appointments.0.restricted',true);
 expect(DB::table('system_audit')->where('action','Service marked confidential')->count())->toBe(1);
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);
 // Confidentiality cannot be removed while records exist for the service (safeguard added in ff8e3c0).
 $data['confidential']=false;$this->putJson('/api/services/good_moral',$data,appointmentHeaders())->assertConflict();
 expect(\App\Support\ServicePrivacy::confidential('good_moral'))->toBeTrue();
});

it('publishes rating totals without exposing feedback identities or comments',function(){
 foreach([5,3] as $i=>$rating)DB::table('queues')->insert(['id'=>'feedback-'.$i,'queue_number'=>'FB-'.$i,'visitor_type'=>'Student','source'=>'Walk-in','status'=>'Completed','service_label_text'=>'Service','portal_payload'=>\App\Support\QueueData::write(['name'=>'Private Name','email'=>'private@example.com','feedback'=>['rating'=>$rating,'comment'=>'Private comment']]),'created_at'=>now(),'updated_at'=>now()]);
 $response=$this->getJson('/api/public-feedback')->assertOk()->assertJsonPath('total',2)->assertJsonPath('average',4)->assertJsonPath('satisfied',50);
 expect($response->getContent())->not->toContain('Private Name')->not->toContain('private@example.com')->not->toContain('Private comment');
});

it('redacts confidential visitor log data before a completed transaction exists and keeps creation timestamps stable',function(){
 $actor=DB::table('staff_users')->where('id','admin')->first();
 $q=['id'=>'privacy-queue','visitId'=>'VIS-PRIVATE','name'=>'Private Student','visitorType'=>'Student','serviceKey'=>'incident_report','serviceLabel'=>'Incident Reports','source'=>'Walk-in','status'=>'Serving','email'=>'private@example.com','contact'=>'09123456789','createdAt'=>now()->toIso8601String(),'servingAt'=>now()->toIso8601String(),'assignedAdminId'=>'other'];
 DB::table('queues')->insert(['id'=>$q['id'],'queue_number'=>'P-001','visitor_type'=>'Student','source'=>'Walk-in','status'=>'Serving','service_label_text'=>'Incident Reports','portal_payload'=>\App\Support\QueueData::write($q),'created_at'=>now(),'updated_at'=>now()]);
 \App\Support\ServiceOutcome::save($q,$actor);$created=DB::table('shared_visitor_log')->value('created_at');
 $result=$this->getJson('/api/service-records',appointmentHeaders())->assertOk();expect($result->getContent())->not->toContain('Private Student')->not->toContain('private@example.com')->not->toContain('09123456789');
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::now()->addMinute());$q['status']='Completed';$q['completedAt']=now()->toIso8601String();\App\Support\ServiceOutcome::save($q,$actor);
 expect(DB::table('shared_visitor_log')->value('created_at'))->toBe($created);expect(DB::table('shared_visitor_log')->count())->toBe(1);expect(DB::table('shared_transactions')->count())->toBe(1);
});

it('verifies an encrypted backup without replacing database records',function(){
 $path=tempnam(sys_get_temp_dir(),'uniserve-verify-');
 try{$before=DB::table('service_catalog')->count();file_put_contents($path,json_encode(['format'=>'uniserve-encrypted-v1','encrypted'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['service_catalog'=>[]]))]));$this->artisan('backup:restore',['file'=>$path,'--verify'=>true])->assertSuccessful();expect(DB::table('service_catalog')->count())->toBe($before);}finally{unlink($path);}
});

it('stops walk-ins at fixed cutoff while preserving queued visits and allows Admin override',function(){
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 16:30','Asia/Manila'));
 $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting',false)->assertJsonPath('cutoff','4:30 PM');
 $this->postJson('/api/walk-in-capacity/override',['enabled'=>true,'counters'=>1,'reason'=>'Finish remaining visitors'])->assertUnauthorized();
 $this->postJson('/api/walk-in-capacity/override',['enabled'=>true,'counters'=>1,'reason'=>'Extra counter available'],appointmentHeaders())->assertOk()->assertJsonPath('accepting',true);
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 17:00','Asia/Manila'));
 $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting',false);
});
it('closes intake early when projected workload is too large and reopens once the workload clears',function(){
 // The projection is recalculated on every request (no permanent latch), so finished or cancelled visits can reopen intake.
 \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-10-13 16:00','Asia/Manila'));
 for($i=0;$i<5;$i++)DB::table('queues')->insert(['id'=>'capacity-'.$i,'queue_number'=>'CP-'.$i,'visitor_type'=>'Student','source'=>'Walk-in','status'=>'Waiting','service_label_text'=>'Service','portal_payload'=>\App\Support\QueueData::write(['status'=>'Waiting','source'=>'Walk-in']),'created_at'=>now(),'updated_at'=>now()]);
 $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting',false)->assertJsonPath('projectedFull',true);
 // Reading the status changes nothing.
 $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting',false);
 DB::table('queues')->where('id','like','capacity-%')->update(['status'=>'Completed']);
 $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('accepting',true)->assertJsonPath('projectedFull',false);
 expect(DB::table('queues')->count())->toBe(5);
});

it('protects document reviews and exposes correction instructions to the visit owner',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();
 $payload=\App\Http\Controllers\AppointmentController::present($row);
 $payload['attachments']=[['name'=>'Requirement.pdf','dataUrl'=>'data:application/pdf;base64,JVBERg==']];
 DB::table('shared_appointments')->where('id',$a['id'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 $path='/api/appointments/'.$a['id'].'/documents/0';
 $review=['status'=>'Needs correction','reason'=>'Bring a readable signed copy.','revision'=>0];
 $this->patchJson($path,$review,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertUnauthorized();
 $this->patchJson($path,array_merge($review,['reason'=>'   ']),appointmentHeaders())->assertUnprocessable();
 $this->patchJson($path,$review,appointmentHeaders())->assertOk()->assertJsonPath('appointment.revision',1)->assertJsonPath('appointment.attachments.0.review.status','Needs correction');
 $this->patchJson($path,$review,appointmentHeaders())->assertConflict();
 $this->getJson('/api/appointments/visit/'.($a['visitId']??$a['requestReference']),['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.attachments.0.review.reason','Bring a readable signed copy.');
 $this->getJson('/api/appointments/visit/'.($a['visitId']??$a['requestReference']),['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Completed']);
 $this->patchJson($path,array_merge($review,['revision'=>1]),appointmentHeaders())->assertOk()->assertJsonPath('appointment.revision',2);
 DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Cancelled']);
 $this->patchJson($path,array_merge($review,['revision'=>2]),appointmentHeaders())->assertConflict();
});

it('keeps earlier-slot preferences owned, revisioned and cleared on schedule confirmation',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');$path='/api/appointments/'.$a['id'].'/waitlist';
 $visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->patchJson($path,['enabled'=>true,'revision'=>0])->assertUnauthorized();
 $this->patchJson($path,['enabled'=>true,'revision'=>0],['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $this->patchJson($path,['enabled'=>true,'revision'=>0],$visitor)->assertOk()->assertJsonPath('appointment.earlierSlotOptIn',true)->assertJsonPath('appointment.revision',1);
 $this->patchJson($path,['enabled'=>false,'revision'=>0],$visitor)->assertConflict();
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>1],appointmentHeaders())->assertOk()->assertJsonPath('appointment.earlierSlotOptIn',false);
 DB::table('shared_appointments')->where('id',$a['id'])->update(['status'=>'Cancelled']);
 $this->patchJson($path,['enabled'=>true,'revision'=>2],$visitor)->assertConflict();
});
it('allows authorized staff to assign dated follow-up tasks visible only to the owner',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');$path='/api/appointments/'.$a['id'].'/follow-up-task';
 $task=['text'=>'Bring a signed original.','dueDate'=>'2026-10-20','completed'=>false,'revision'=>0];
 $this->patchJson($path,$task,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertUnauthorized();
 $this->patchJson($path,array_merge($task,['text'=>'  ']),appointmentHeaders())->assertUnprocessable();
 $this->patchJson($path,array_merge($task,['dueDate'=>'invalid']),appointmentHeaders())->assertUnprocessable();
 $this->patchJson($path,$task,appointmentHeaders())->assertOk()->assertJsonPath('appointment.followUpTask.completed',false);
 $this->patchJson($path,$task,appointmentHeaders())->assertConflict();
 $this->getJson('/api/appointments/visit/'.($a['visitId']??$a['requestReference']),['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.followUpTask.text','Bring a signed original.');
 $this->patchJson($path,array_merge($task,['revision'=>1,'completed'=>true,'completionNotes'=>'Original documents checked']),appointmentHeaders())->assertOk()->assertJsonPath('appointment.followUpTask.completed',true);
 DB::table('shared_appointments')->where('id',$a['id'])->update(['service_key'=>'incident_report']);
 $this->patchJson($path,array_merge($task,['revision'=>2]),appointmentHeaders())->assertForbidden();
});
it('publishes service notices only after an authorized service update',function(){
 $service=['label'=>'Good Moral','desc'=>'Description','icon'=>'home','requirements'=>[],'templates'=>[],'announcement'=>'Bring your updated clearance.'];
 $this->putJson('/api/services/good_moral',$service)->assertUnauthorized();
 $this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertOk();
 $catalog=$this->getJson('/api/services')->assertOk()->json('services');
 expect(collect($catalog)->firstWhere('key','good_moral')['announcement'])->toBe('Bring your updated clearance.');
});
it('keeps separate requirements for walk-ins and appointments',function(){
 $service=['label'=>'Good Moral','icon'=>'home','requirements'=>['Online form'],'walkinRequirements'=>['Original ID'],'appointmentRequirements'=>['Online form'],'templates'=>[]];
 $this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertOk();
 $saved=collect($this->getJson('/api/services')->assertOk()->json('services'))->firstWhere('key','good_moral');
 expect(\App\Support\ServiceRequirements::forVisit($saved,'walkin'))->toBe(['Original ID'])->and(\App\Support\ServiceRequirements::forVisit($saved,'appointment'))->toBe(['Online form']);
 expect(\App\Support\ServiceRequirements::forVisit(['requirements'=>['Legacy']],'walkin'))->toBe(['Legacy'])->and(\App\Support\ServiceRequirements::forVisit(['requirements'=>['Legacy']],'appointment'))->toBe(['Legacy']);
 expect(\App\Support\ServiceRequirements::forVisit(['requirements'=>['Legacy'],'walkinRequirements'=>[]],'walkin'))->toBe([]);
});
it('audits service requirement and file changes without recording file contents',function(){
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $service=['label'=>'Good Moral','icon'=>'home','requirements'=>['Valid ID','Signed form'],'templates'=>[],'examples'=>[['name'=>'Example.pdf','dataUrl'=>$pdf]]];
 $this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertOk();
 $entry=DB::table('system_audit')->where('action','Saved service Good Moral')->first();
 expect($entry->changes)->toContain('Requirements','Filled-out examples')->not->toContain($pdf,'Example.pdf');
});
it('stores validated filled-out examples and preserves them on older service updates',function(){
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $service=['label'=>'Good Moral','desc'=>'Description','icon'=>'home','requirements'=>[],'templates'=>[],'examples'=>[['name'=>'Example.pdf','dataUrl'=>$pdf]]];
 $this->putJson('/api/services/good_moral',$service)->assertUnauthorized();
 $this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertOk();
 $saved=collect($this->getJson('/api/services')->assertOk()->json('services'))->firstWhere('key','good_moral');
 expect($saved['examples'][0]['name'])->toBe('Example.pdf')->and($saved['examples'][0]['dataUrl'])->toBe($pdf);
 unset($service['examples']);$this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertOk();
 expect(collect($this->getJson('/api/services')->json('services'))->firstWhere('key','good_moral')['examples'])->toHaveCount(1);
 $service['examples']=[['name'=>'bad.pdf','dataUrl'=>'data:application/pdf;base64,'.base64_encode('not a pdf')]];
 $this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertUnprocessable();
 $service['examples']=array_fill(0,11,['name'=>'Example.pdf','dataUrl'=>$pdf]);$this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertUnprocessable();
 $service['examples']=[];$this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertOk();
 expect(collect($this->getJson('/api/services')->json('services'))->firstWhere('key','good_moral')['examples'])->toBe([]);
});

it('accepts valid DOCX examples and rejects invalid files',function(){
 $path=tempnam(sys_get_temp_dir(),'docx');$zip=new \ZipArchive();
 expect($zip->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE))->toBeTrue();
 $zip->addFromString('[Content_Types].xml','<Types/>');$zip->addFromString('word/document.xml','<document/>');$zip->close();
 $docx='data:application/vnd.openxmlformats-officedocument.wordprocessingml.document;base64,'.base64_encode(file_get_contents($path));unlink($path);
 $service=['label'=>'Good Moral','desc'=>'Description','icon'=>'home','requirements'=>[],'templates'=>[],'examples'=>[['name'=>'Example.docx','dataUrl'=>$docx]]];
 $this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertOk();
 expect(collect($this->getJson('/api/services')->json('services'))->firstWhere('key','good_moral')['examples'][0]['dataUrl'])->toBe($docx);
 $service['examples'][0]['dataUrl']='data:application/vnd.openxmlformats-officedocument.wordprocessingml.document;base64,'.base64_encode('not a document');
 $this->putJson('/api/services/good_moral',$service,appointmentHeaders())->assertUnprocessable();
});

it('lists and revokes only sessions belonging to the verified visitor',function(){
 $one=VisitorAccess::token('student@gmail.com');$two=VisitorAccess::token('student@gmail.com');$other=VisitorAccess::token('other@gmail.com');
 $headers=['X-Visitor-Token'=>$one];$sessions=$this->getJson('/api/visitor/sessions',$headers)->assertOk()->json('sessions');
 expect($sessions)->toHaveCount(2);$target=collect($sessions)->firstWhere('current',false)['id'];
 $this->deleteJson('/api/visitor/sessions/'.$target,[],['X-Visitor-Token'=>$other])->assertNotFound();
 $this->deleteJson('/api/visitor/sessions/'.$target,[],$headers)->assertOk();
 $this->getJson('/api/visitor/sessions',['X-Visitor-Token'=>$two])->assertUnauthorized();
 $this->getJson('/api/visitor/sessions',$headers)->assertOk()->assertJsonCount(1,'sessions');
});
it('cancels a pending feedback reminder after feedback is submitted',function(){
 config(['services.appointment_lifecycle_integration'=>false]);
 $result=readyFlowVisit('good_moral');$q=$result['queue'];$headers=appointmentHeaders();
 foreach(['Called','Serving','Completed'] as $status){if($status==='Completed')$this->checkQueueRequirements($q['id'],$headers);$q=$this->patchJson('/api/queue/'.$q['id'],['status'=>$status],$headers)->assertOk()->json('queue');}
 expect(DB::table('notification_outbox')->where('visit_id',$q['visitId'])->where('kind','feedback-required')->count())->toBe(1);
 $this->postJson('/api/queue/'.$q['id'].'/feedback',['cc1'=>1,'cc2'=>1,'cc3'=>1,'sqd'=>array_fill(0,9,5)],['X-Visitor-Token'=>VisitorAccess::token($q['email'])])->assertOk();
 DB::table('notification_outbox')->where('kind','feedback-required')->update(['send_at'=>now()->subMinute()]);
 DB::table('notification_outbox')->where('kind','!=','feedback-required')->where('status','pending')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->never();
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','feedback-required')->value('status'))->toBe('superseded');
});
it('records a delivered feedback reminder under feedback rather than appointments',function(){
 config(['services.appointment_lifecycle_integration'=>false]);
 $q=readyFlowVisit('good_moral')['queue'];$headers=appointmentHeaders();
 foreach(['Called','Serving','Completed'] as $status){if($status==='Completed')$this->checkQueueRequirements($q['id'],$headers);$q=$this->patchJson('/api/queue/'.$q['id'],['status'=>$status],$headers)->assertOk()->json('queue');}
 DB::table('notification_outbox')->where('kind','feedback-required')->update(['send_at'=>now()->subMinute()]);
 DB::table('notification_outbox')->where('kind','!=','feedback-required')->where('status','pending')->update(['status'=>'sent']);
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'test','mail.mailers.smtp.password'=>'test']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andReturnNull();
 $this->artisan('notifications:send')->assertSuccessful();
 expect(DB::table('notification_outbox')->where('kind','feedback-required')->value('status'))->toBe('sent');
 expect(DB::table('system_audit')->where('category','Feedback')->where('action','Feedback reminder sent')->where('target',$q['visitId'])->exists())->toBeTrue();
});

it('reports priority queue positions consistently with the estimate order',function(){
 foreach([['id'=>'ordinary','isPWD'=>false],['id'=>'priority','isPWD'=>true]] as $q){$q+=['status'=>'Waiting','source'=>'Walk-in','createdAt'=>'2026-10-13T09:00:00+08:00'];DB::table('queues')->insert(['id'=>$q['id'],'visitor_type'=>'Student','source'=>'Walk-in','status'=>'Waiting','service_label_text'=>'Service','portal_payload'=>\App\Support\QueueData::write($q),'created_at'=>now(),'updated_at'=>now()]);}
 $this->getJson('/api/walk-in-capacity')->assertOk()->assertJsonPath('peopleAhead.priority',0)->assertJsonPath('peopleAhead.ordinary',1)->assertJsonPath('waitEstimates.priority',0)->assertJsonPath('waitEstimates.ordinary',10)->assertJsonPath('sampleCount',0);
});
it('refreshes follow-up tasks and appointment milestones on the authorized live queue',function(){
 $result=readyFlowVisit();$a=$result['appointment'];$q=$result['queue'];
 $first=$this->patchJson('/api/appointments/'.$a['id'].'/follow-up-task',['text'=>'Bring the original.','dueDate'=>'2026-10-20','completed'=>false,'revision'=>$a['revision']],appointmentHeaders())->assertOk()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/follow-up-task',['text'=>'Submit the form.','dueDate'=>'2026-10-21','completed'=>false,'revision'=>$first['revision']],appointmentHeaders())->assertOk();
 $this->getJson('/api/visits/'.$q['visitId'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('queue.followUpTask.text','Submit the form.')->assertJsonCount(2,'queue.followUpTasks')->assertJsonPath('queue.followUpTasks.0.text','Bring the original.')->assertJsonPath('queue.followUpTasks.1.text','Submit the form.')->assertJsonStructure(['queue'=>['appointmentProgress'=>['createdAt','scheduledConfirmedAt']]]);
 $this->getJson('/api/visits/'.$q['visitId'],['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
});

it('authorizes appointment-only realtime channels for their verified owner',function(){
 config(['broadcasting.connections.reverb.key'=>'test-key','broadcasting.connections.reverb.secret'=>'test-secret']);
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $data=['socket_id'=>'123.456','channel_name'=>'private-visit-'.($a['visitId']??$a['requestReference'])];
 $this->postJson('/api/realtime/auth',$data)->assertUnauthorized();
 $this->postJson('/api/realtime/auth',$data,['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $this->postJson('/api/realtime/auth',$data,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('auth','test-key:'.hash_hmac('sha256','123.456:'.$data['channel_name'],'test-secret'));
});
it('returns current queue milestones without reusing milestones after another visit is arranged',function(){
 $result=readyFlowVisit();$q=$result['queue'];$headers=appointmentHeaders();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Called'],$headers)->assertOk();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Serving'],$headers)->assertOk();
 $path='/api/appointments/visit/'.$q['visitId'];$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->getJson($path,$visitor)->assertOk()->assertJsonStructure(['appointment'=>['checkedInAt','calledAt','servingAt']]);
 $this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Bring another signed document'],$headers)->assertOk();
 $a=$this->getJson($path,$visitor)->assertOk()->json('appointment');
 expect($a['status'])->toBe('Requested');expect(array_key_exists('checkedInAt',$a))->toBeFalse();expect(array_key_exists('servingAt',$a))->toBeFalse();
});

it('loads history only after verification and only for the verified owner',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $this->getJson('/api/history')->assertUnauthorized();
 $this->getJson('/api/history',['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('email','student@gmail.com')->assertJsonPath('appointments.0.id',$a['id']);
 $this->getJson('/api/history',['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertOk()->assertJsonCount(0,'appointments')->assertJsonCount(0,'queues');
});
it('issues the Visit ID only on scheduling and preserves the request reference',function(){
 \Illuminate\Support\Facades\Queue::fake();
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->assertJsonPath('appointment.visitId',null)->json('appointment');
 expect($a['requestReference'])->toMatch('/^APT-[A-Z0-9]{6}$/');
 expect($a['ticketHtml'])->toContain('Request reference','Awaiting schedule confirmation')->not->toContain('VIS-');
 $booked=$this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'10:00','revision'=>0],appointmentHeaders())->assertOk()->json('appointment');
 expect($booked['visitId'])->toStartWith('VIS-');
 expect($booked['requestReference'])->toBe($a['requestReference']);
 $this->getJson('/api/appointments/visit/'.$a['requestReference'],['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.visitId',$booked['visitId']);
 $rescheduled=$this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-14','time'=>'11:00','revision'=>1],appointmentHeaders())->assertOk()->json('appointment');
 expect($rescheduled['visitId'])->toBe($booked['visitId']);
 $ticketMail=DB::table('notification_outbox')->where('kind','request-received')->first();
 $decrypted=\App\Support\PrivateNotification::read($ticketMail);
 expect($decrypted['recipient'])->toBe('student@gmail.com')->and($decrypted['body'])->toContain('This is not a confirmed appointment')->and($decrypted['attachment']['name'])->toBe('UniServe-'.$a['requestReference'].'-ticket.pdf')->and($decrypted['attachment']['mime'])->toBe('application/pdf')->and($decrypted['attachment']['content'])->toStartWith('%PDF-1.4')->toContain($a['requestReference'],'AWAITING SCHEDULE CONFIRMATION','Pending approval');
});

it('still finds existing eight-character appointment references',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $legacy='APT-K7M29QXA';
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();
 $payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 $payload['id']=$legacy;$payload['code']=$legacy;$payload['requestReference']=$legacy;
 DB::table('shared_appointments')->where('id',$a['id'])->update(['id'=>$legacy,'visit_id'=>$legacy,'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 $this->getJson('/api/appointments/visit/'.$legacy,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.requestReference',$legacy);
});
it('finds an older follow-up by its encrypted request reference only for its verified owner',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();
 $payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 $payload['code']='APT-24C3694E';$payload['requestReference']=$payload['code'];
 DB::table('shared_appointments')->where('id',$a['id'])->update(['id'=>'legacy-followup','visit_id'=>'VIS-597382','payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 $path='/api/appointments/visit/APT-24C3694E';
 $this->getJson($path,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.visitId','VIS-597382');
 $this->getJson($path,['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertNotFound();
 $this->getJson($path)->assertUnauthorized();
});

it('reserves requested slots and releases them on cancellation',function(){
 $d=appointmentInput();$query='/api/appointment-slots?'.http_build_query(['date'=>$d['date'],'office'=>$d['office']]);
 expect($this->getJson($query)->assertOk()->json('slots'))->toContain($d['time']);
 $a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->assertJsonPath('appointment.office',$d['office'])->assertJsonPath('appointment.date',$d['date'])->json('appointment');
 expect($this->getJson($query)->assertOk()->json('slots'))->not->toContain($d['time']);
 $this->verifiedPostJson('/api/appointments',$d)->assertConflict();
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',[],appointmentHeaders())->assertOk();
 expect($this->getJson($query)->assertOk()->json('slots'))->toContain($d['time']);
});
it('uses OSS as the only office and approves a request in its reserved slot',function(){
 DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode(['appointmentOffices'=>['Office of Student Services','Registrar']]+json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload'),true))]);
 $d=appointmentInput();$a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 $other=$d;$other['office']='Registrar';$this->verifiedPostJson('/api/appointments',$other)->assertUnprocessable();
 $this->getJson('/api/appointment-offices')->assertOk()->assertJsonPath('offices',['Office of Student Services']);
 $path='/api/appointments/'.$a['id'];
 $this->patchJson($path,['date'=>$d['date'],'time'=>$d['time'],'revision'=>0],appointmentHeaders())->assertOk()->assertJsonPath('appointment.status','Booked');
});
it('requires a valid office and future slot on the office calendar',function(){
 $d=appointmentInput();unset($d['office']);$this->verifiedPostJson('/api/appointments',$d)->assertUnprocessable();
 $d=appointmentInput();$d['office']='Invented';$this->verifiedPostJson('/api/appointments',$d)->assertUnprocessable();
 foreach([['2026-10-13','09:00'],['2026-10-14','12:00'],['2026-10-18','09:00'],['2026-10-14','09:15']] as [$date,$time]){
  $d=appointmentInput();$d['date']=$date;$d['time']=$time;$this->verifiedPostJson('/api/appointments',$d)->assertConflict();
 }
});
it('bulk approves same-day requests and reports stale requests individually',function(){
 $one=appointmentInput();$a=$this->verifiedPostJson('/api/appointments',$one)->assertCreated()->json('appointment');
 $two=appointmentInput();$two['email']='second.visitor@gmail.com';$two['time']=\App\Support\AppointmentSlots::slots($one['date'],$one['office'])[0];
 $b=$this->verifiedPostJson('/api/appointments',$two)->assertCreated()->json('appointment');
 $items=[['id'=>$a['id'],'revision'=>$a['revision']],['id'=>$b['id'],'revision'=>$b['revision']]];
 $this->postJson('/api/appointments/bulk-approve',['requests'=>$items])->assertUnauthorized();
 $this->postJson('/api/appointments/bulk-approve',['requests'=>$items],appointmentHeaders())->assertOk()->assertJsonPath('results.0.approved',true)->assertJsonPath('results.1.approved',true)->assertJsonPath('results.0.appointment.status','Booked')->assertJsonPath('results.1.appointment.status','Booked');
 $this->postJson('/api/appointments/bulk-approve',['requests'=>$items],appointmentHeaders())->assertOk()->assertJsonPath('results.0.approved',false)->assertJsonPath('results.1.approved',false);
});
it('previews an available approval time without changing the request',function(){
 $input=appointmentInput();$a=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $body=['date'=>$a['date'],'ids'=>[$a['id']]];
 $this->postJson('/api/appointments/approval-preview',$body)->assertUnauthorized();
 $this->postJson('/api/appointments/approval-preview',$body,appointmentHeaders())->assertOk()->assertJsonPath('results.0.id',$a['id'])->assertJsonPath('results.0.time',$a['time']);
 expect(DB::table('shared_appointments')->where('id',$a['id'])->value('status'))->toBe('Requested');
});
it('rescheduling releases the previous slot and cannot take another pending request slot',function(){
 $d=appointmentInput();$a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 $next=appointmentInput();$next['email']='second.visitor@gmail.com';$b=$this->verifiedPostJson('/api/appointments',$next)->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>$next['date'],'time'=>$next['time'],'revision'=>0],appointmentHeaders())->assertConflict();
 $free=appointmentInput();$this->patchJson('/api/appointments/'.$a['id'],['date'=>$free['date'],'time'=>$free['time'],'revision'=>0],appointmentHeaders())->assertOk();
 expect($this->getJson('/api/appointment-slots?'.http_build_query(['date'=>$d['date'],'office'=>$d['office']]))->json('slots'))->toContain($d['time']);
});

it('shows staff full slot counts and excludes the appointment being edited',function(){
 $d=appointmentInput();$a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 $query='/api/appointment-slots?'.http_build_query(['date'=>$d['date'],'office'=>$d['office']]);
 $this->getJson($query)->assertOk()->assertJsonMissingPath('availability');
 $staff=$this->getJson($query,appointmentHeaders())->assertOk()->json('availability');
 $slot=collect($staff)->firstWhere('time',$d['time']);
 expect($slot['status'])->toBe('full')->and($slot['occupied'])->toBe(1)->and($slot['remaining'])->toBe(0)->and($slot['available'])->toBeFalse();
 expect($slot['pending'])->toBe(1)->and($slot['confirmed'])->toBe(0);
 $edited=$this->getJson($query.'&exclude='.$a['id'],appointmentHeaders())->assertOk()->json('availability');
 $slot=collect($edited)->firstWhere('time',$d['time']);
 expect($slot['occupied'])->toBe(0)->and($slot['remaining'])->toBe(1)->and($slot['available'])->toBeTrue();
 $this->getJson($query.'&exclude='.$a['id'],appointmentHeaders())->assertOk()->assertJsonPath('currentReservation.time',$d['time']);
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>$d['date'],'time'=>$d['time'],'revision'=>0],appointmentHeaders())->assertOk();
 $confirmed=collect($this->getJson($query,appointmentHeaders())->assertOk()->json('availability'))->firstWhere('time',$d['time']);
 expect($confirmed['pending'])->toBe(0)->and($confirmed['confirmed'])->toBe(1);
});

it('matches document reviews only to requirements listed for the appointment service',function(){
 $data=appointmentInput();
 $a=$this->verifiedPostJson('/api/appointments',$data)->assertCreated()->json('appointment');
 $path='/api/appointments/'.$a['id'].'/documents/0';
 $this->patchJson($path,['status'=>'Accepted','requirement'=>'Invented requirement','revision'=>0],appointmentHeaders())->assertUnprocessable();
 $this->patchJson($path,['status'=>'Accepted','requirement'=>'Valid School ID','revision'=>0],appointmentHeaders())->assertOk()->assertJsonPath('appointment.attachments.0.review.requirement','Valid School ID');
 $this->patchJson($path,['status'=>'Needs correction','reason'=>'Bring a readable copy.','revision'=>1],appointmentHeaders())->assertOk()->assertJsonPath('appointment.attachments.0.review.requirement','Valid School ID');
});
it('applies student ID appointment times and protects existing bookings', function () {
 $cfg=\App\Support\OfficeCalendar::get();$cfg['officersOnDuty']=['Maria Santos'];$cfg['studentIdSlots']=['11:00'];
 $payload=['calendar'=>$cfg,'effects'=>['affected'=>0,'decision'=>'keep']];
 $this->putJson('/api/calendar',$payload)->assertUnauthorized();
 $this->putJson('/api/calendar',$payload,appointmentHeaders())->assertOk()->assertJsonPath('calendar.officersOnDuty.0','Maria Santos');
 $d=appointmentInput();$query=['date'=>$d['date'],'office'=>$d['office']];
 $idSlots=$this->getJson('/api/appointment-slots?'.http_build_query($query+['serviceKey'=>'student_id']))->assertOk()->json('slots');
 expect($idSlots)->toBe(['11:00']);
 expect($this->getJson('/api/appointment-slots?'.http_build_query($query+['serviceKey'=>'good_moral']))->assertOk()->json('slots'))->toContain('11:30');
 DB::table('service_catalog')->where('key','student_id')->update(['payload'=>json_encode(['appointmentRequirements'=>[]])]);
 $d['serviceKey']='student_id';$d['attachments']=[];$d['time']='11:30';
 $this->verifiedPostJson('/api/appointments',$d)->assertConflict();
 $d['time']='11:00';$this->verifiedPostJson('/api/appointments',$d)->assertCreated();
 $cfg['revision']=1;$cfg['studentIdSlots']=['11:30'];
 $this->putJson('/api/calendar',['calendar'=>$cfg,'effects'=>['affected'=>0,'decision'=>'keep']],appointmentHeaders())->assertConflict();
});
it('verifies and queues appointment notifications for Gmail and student email, and refuses other providers',function(){
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Queue::fake();
 // Policy (VisitorEmailPolicy): visitors verify a Gmail address, or a PUP student address; no code is sent elsewhere.
 $this->postJson('/api/history/code',['email'=>'person@outlook.com'])->assertUnprocessable()->assertJsonValidationErrors('email');
 \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SendVerificationCode::class);
 foreach(['person@gmail.com','person@iskolarngbayan.pup.edu.ph'] as $email){
  $challenge=$this->postJson('/api/history/code',['email'=>$email])->assertOk()->json('challengeId');
  $jobs=\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendVerificationCode::class,fn($job)=>$job->challengeId===$challenge);
  expect($jobs)->toHaveCount(1);
  $token=$this->postJson('/api/history/verify',['challengeId'=>$challenge,'code'=>$jobs->first()->code])->assertOk()->json('visitorToken');
  $input=appointmentInput();$input['type']='Student';$input['email']=$email;
  $this->postJson('/api/appointments',$input,['X-Visitor-Token'=>$token])->assertCreated();
  $notice=DB::table('notification_outbox')->where('kind','request-received')->orderByDesc('id')->first();
  expect(\App\Support\PrivateNotification::read($notice)['recipient'])->toBe($email);
 }
});
it('declines a pending appointment with a reason, releases its slot and notifies the visitor',function(){
 $input=appointmentInput();$appointment=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $path='/api/appointments/'.$appointment['id'].'/decline';
 $this->postJson($path,['reason'=>'Schedule unavailable','revision'=>0])->assertUnauthorized();
 $this->postJson($path,['reason'=>'Schedule unavailable','revision'=>0],appointmentHeaders())->assertOk()->assertJsonPath('appointment.status','Declined');
 $this->postJson($path,['reason'=>'Schedule unavailable','revision'=>0],appointmentHeaders())->assertConflict();
 $slots=$this->getJson('/api/appointment-slots?'.http_build_query(['date'=>$input['date'],'office'=>$input['office']]))->assertOk()->json('slots');expect($slots)->toContain($input['time']);
 expect(DB::table('notification_outbox')->where('kind','appointment-declined')->count())->toBe(1);
});
it('sends decline and compliance updates outside office hours and recovers previously paused messages',function(){
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-19 22:00','Asia/Manila'));
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 foreach(['appointment-declined'=>'paused','request-compliance'=>'pending'] as $kind=>$status){
  DB::table('notification_outbox')->insert(\App\Support\PrivateNotification::fields('student@gmail.com','Original subject','Please check your request.')+['visit_id'=>'APT-'.$kind,'scheduled_at'=>now()->subMinute(),'send_at'=>now()->subMinute(),'kind'=>$kind,'status'=>$status,'dedup_key'=>hash('sha256',$kind),'actor_id'=>'system','created_at'=>now(),'updated_at'=>now()]);
 }
 $subjects=[];
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->twice()->andReturnUsing(function($html,$callback)use(&$subjects){
 $message=new class($subjects){public function __construct(private array &$subjects){} public function to($recipient){return $this;} public function subject($subject){$this->subjects[]=$subject;return $this;} public function text($text){return $this;}};
  $callback($message);
 });
 $this->artisan('notifications:send')->assertSuccessful();
 expect($subjects)->toContain('Appointment declined','Action required: request awaiting compliance');
 expect(DB::table('notification_outbox')->whereIn('kind',['appointment-declined','request-compliance'])->where('status','sent')->count())->toBe(2);
});
it('allows an invalid document to be replaced after staff review',function(){
 $input=appointmentInput();$appointment=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $path='/api/appointments/'.$appointment['id'].'/documents/0';
 $this->patchJson($path,['status'=>'Invalid','reason'=>'Upload a valid document','revision'=>0],appointmentHeaders())->assertOk()->assertJsonPath('appointment.attachments.0.review.status','Invalid');
 $replacement=['name'=>'replacement.pdf','dataUrl'=>$input['attachments'][0]['dataUrl'],'revision'=>1];
 $this->putJson($path,$replacement,['X-Visitor-Token'=>VisitorAccess::token($input['email'])])->assertOk()->assertJsonPath('appointment.attachments.0.review.status','Pending review');
});
it('marks a missing requirement and clears it when the verified visitor submits that file',function(){
 $input=appointmentInput();$appointment=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$appointment['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$payload['attachments']=[];
 DB::table('shared_appointments')->where('id',$row->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 $path='/api/appointments/'.$row->id.'/missing-requirement';$data=['requirement'=>'Valid School ID','revision'=>0];
 $this->postJson($path,$data)->assertUnauthorized();$this->postJson($path,$data,appointmentHeaders())->assertOk()->assertJsonPath('appointment.missingRequirements.0','Valid School ID');
 $this->postJson('/api/appointments/'.$row->id.'/documents',['name'=>'id.pdf','dataUrl'=>$input['attachments'][0]['dataUrl'],'requirement'=>'Valid School ID','revision'=>1],['X-Visitor-Token'=>VisitorAccess::token($input['email'])])->assertOk()->assertJsonCount(0,'appointment.missingRequirements')->assertJsonPath('appointment.attachments.0.review.status','Pending review');
});
it('consolidates missing and incorrect appointment requirements into one updated notice',function(){
 $input=appointmentInput();$appointment=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$appointment['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$payload['attachments']=array_slice($payload['attachments'],0,1);
 DB::table('shared_appointments')->where('id',$row->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 $this->postJson('/api/appointments/'.$row->id.'/missing-requirement',['requirement'=>'Duly accomplished request form','revision'=>0],appointmentHeaders())->assertOk();
 $this->patchJson('/api/appointments/'.$row->id.'/documents/0',['status'=>'Needs correction','reason'=>'Upload a clear signed copy','revision'=>1],appointmentHeaders())->assertOk();
 $rows=DB::table('notification_outbox')->whereIn('kind',['requirement-missing','document-correction'])->orderBy('id')->get();
 expect($rows)->toHaveCount(2)->and($rows->last()->status)->toBe('pending')->and($rows->first()->status)->toBe('superseded');
 $message=\App\Support\PrivateNotification::read($rows->last());
 expect($message['body'])->toContain('Duly accomplished request form','Valid School ID','Upload this required document','Upload a clear signed copy')->and(substr_count($message['body'],'Requirements to address:'))->toBe(1);
 $html=\App\Support\OfficeMail::html('Action required: appointment requirements update',$message['body']);
 expect($html)->toContain('<h2 style="margin:16px 0 6px;font-size:15px;color:#600000">Requirements to address</h2>','<ul','<li','Duly accomplished request form','Valid School ID');
});
function requirementsLifecycleAppointment(): array {
 config(['services.appointment_lifecycle_integration'=>true]);
 $a=test()->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 DB::table('personnel_assignments')->insert(['id'=>$a['assignmentKey'],'staff_id'=>'admin','staff_name'=>'Admin','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 return $a;
}
it('routes missing and partial soft-copy submissions through the original lifecycle',function(){
 $a=requirementsLifecycleAppointment();$row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$payload['attachments']=[];DB::table('shared_appointments')->where('id',$row->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 $path='/api/appointments/'.$a['id'];$h=appointmentHeaders();$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson($path.'/missing-requirement',['requirement'=>'Valid School ID','revision'=>0],$h)->assertOk()->assertJsonPath('appointment.requestStatus','Awaiting Compliance');
 $this->postJson($path.'/missing-requirement',['requirement'=>'Duly accomplished request form','revision'=>1],$h)->assertOk();
 $pdf=appointmentInput()['attachments'][0]['dataUrl'];$d=['name'=>'id.pdf','dataUrl'=>$pdf,'requirement'=>'Valid School ID','revision'=>2];
 $this->postJson($path.'/documents',$d,$visitor)->assertOk()->assertJsonPath('appointment.requestStatus','Awaiting Compliance')->assertJsonPath('appointment.attachments.0.review.status','Pending review');
 $this->postJson($path.'/documents',$d,$visitor)->assertConflict();
 $d=['name'=>'form.pdf','dataUrl'=>$pdf,'requirement'=>'Duly accomplished request form','revision'=>3];$this->postJson($path.'/documents',$d,$visitor)->assertOk()->assertJsonPath('appointment.requestStatus','Under Review')->assertJsonPath('appointment.attachments.1.review.status','Pending review');
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$a['assignmentKey'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$a['id'])->value('payload')),true);
 expect($life->reference)->toBe($a['requestReference'])->and(count(json_decode($life->history,true)))->toBe(2)->and($saved['receivedAt'])->toBe($a['receivedAt'])->and($saved['artaSnapshot'])->toEqual($a['artaSnapshot'])->and($saved['assignmentKey'])->toBe($a['assignmentKey']);
 $this->patchJson($path.'/documents/0',['status'=>'Accepted','revision'=>4],$h)->assertOk();$this->patchJson($path.'/documents/1',['status'=>'Accepted','revision'=>5],$h)->assertOk()->assertJsonPath('appointment.requirementsVerification.complete',true)->assertJsonPath('appointment.requestStatus','Under Review');
});
it('allows authorized staff to assess documents without changing their assignment',function(){
 $a=requirementsLifecycleAppointment();$path='/api/appointments/'.$a['id'].'/documents/0';$h=appointmentHeaders();$d=['status'=>'Invalid','reason'=>'Please submit a clear scan','revision'=>0];
 DB::table('personnel_assignments')->where('id',$a['assignmentKey'])->update(['staff_id'=>'other']);
 $this->patchJson($path,$d,$h)->assertOk()->assertJsonPath('appointment.requestStatus','Awaiting Compliance');
 expect(DB::table('personnel_assignments')->where('id',$a['assignmentKey'])->value('staff_id'))->toBe('other');
 $replacement=['name'=>'clear.pdf','dataUrl'=>appointmentInput()['attachments'][0]['dataUrl'],'revision'=>1];$this->putJson($path,$replacement,['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')])->assertOk()->assertJsonPath('appointment.requestStatus','Under Review')->assertJsonPath('appointment.attachments.0.review.status','Pending review');
});
it('enforces confidential access for requirements review',function(){
 $a=requirementsLifecycleAppointment();$catalog=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);$catalog['confidential']=true;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($catalog)]);
 $path='/api/appointments/'.$a['id'].'/documents/0';$data=['status'=>'Accepted','revision'=>0];$this->patchJson($path,$data,appointmentHeaders())->assertForbidden();
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);DB::table('confidential_cases')->insert(['id'=>'appointment:'.$a['id'],'code'=>$a['requestReference'],'assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);\Illuminate\Support\Facades\Cache::put('conf-unlock:admin:appointment:'.$a['id'].':view',true,300);
 $this->patchJson($path,$data,appointmentHeaders())->assertOk();
});
it('rolls back a missing requirement transition if the encrypted appointment write fails',function(){
 $a=requirementsLifecycleAppointment();$row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$payload['attachments']=[];DB::table('shared_appointments')->where('id',$row->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 DB::statement("CREATE TRIGGER fail_missing_requirement BEFORE UPDATE ON shared_appointments BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->postJson('/api/appointments/'.$a['id'].'/missing-requirement',['requirement'=>'Valid School ID','revision'=>0],appointmentHeaders())->assertStatus(500);
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$a['id'])->value('payload')),true);expect($saved['requestStatus'])->toBe('Pending')->and($saved['missingRequirements']??[])->toBe([]);
});
it('synchronizes requirements status with the linked queue and service record',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];$row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$payload['attachments']=[];DB::table('shared_appointments')->where('id',$a['id'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'admin','staff_name'=>'Admin','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $record=['id'=>'T-requirements','code'=>'REC','requestStatus'=>'Pending','assignmentKey'=>$q['assignmentKey'],'receivedAt'=>$q['receivedAt'],'artaSnapshot'=>$q['artaSnapshot']];DB::table('shared_transactions')->insert(['id'=>$record['id'],'queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($record)),'created_at'=>now(),'updated_at'=>now()]);
 $this->postJson('/api/appointments/'.$a['id'].'/missing-requirement',['requirement'=>'Valid School ID','revision'=>$row->revision],appointmentHeaders())->assertOk();
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$record['id'])->value('payload')),true);$queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($saved['requestStatus'])->toBe('Awaiting Compliance')->and($queue['requestStatus'])->toBe($saved['requestStatus'])->and($life->status)->toBe($saved['requestStatus'])->and($saved['receivedAt'])->toBe($record['receivedAt'])->and($saved['artaSnapshot'])->toEqual($record['artaSnapshot']);
});

it('tracks service request progress separately from a completed queue visit',function(){
 $record=['id'=>'T-status','code'=>'TEST','service'=>'good_moral','status'=>'Completed','pickupStatus'=>'Preparing','visitId'=>'VIS-TEST'];
 DB::table('shared_transactions')->insert(['id'=>'T-status','queue_id'=>'q-status','payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($record)),'created_at'=>now(),'updated_at'=>now()]);
 $path='/api/service-records/T-status/request-status';$headers=appointmentHeaders();
 $this->patchJson($path,['status'=>'Awaiting Compliance','revision'=>0],$headers)->assertUnprocessable();
 $this->patchJson($path,['status'=>'Awaiting Compliance','reason'=>'Provide the signed form','revision'=>0],$headers)->assertOk();
 $this->patchJson($path,['status'=>'In Progress','revision'=>0],$headers)->assertConflict();
 // Completion always needs explicit fulfillment confirmation; a confirmed but stale request still conflicts.
 $this->patchJson($path,['status'=>'Completed','revision'=>1],$headers)->assertUnprocessable();
 $this->patchJson($path,['status'=>'Completed','revision'=>0,'fulfillmentConfirmed'=>true],$headers)->assertConflict();
 $this->patchJson($path,['status'=>'In Progress','revision'=>1],$headers)->assertOk();
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id','T-status')->value('payload')),true);
 expect($saved['status'])->toBe('Completed')->and($saved['requestStatus'])->toBe('In Progress')->and($saved['requestStatusRevision'])->toBe(2);
});

function lifecycleRecordFixture(array $extra=[]): array {
 $record=array_replace(['id'=>'T-life','code'=>'RECORD-1','service'=>'good_moral','status'=>'Completed','requestStatus'=>'Pending','requestStatusRevision'=>0,'assignmentKey'=>'queue:Q-life','visitId'=>'VIS-ORIGINAL','receivedAt'=>'2026-01-01T00:00:00Z','artaSnapshot'=>['type'=>'Simple'],'caseHistory'=>[['notes'=>'Earlier case note']]],$extra);
 DB::table('shared_transactions')->insert(['id'=>'T-life','queue_id'=>'Q-life','payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($record)),'created_at'=>now(),'updated_at'=>now()]);
 DB::table('personnel_assignments')->insert(['id'=>'queue:Q-life','staff_id'=>'admin','staff_name'=>'Admin','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 return $record;
}
function lifecycleRecordSaved(): array {return json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id','T-life')->value('payload')),true);}
it('records requirements and payment evidence with actual event times and rejects stale or duplicate writes',function($integrated){
 config(['services.appointment_lifecycle_integration'=>$integrated]);$snapshot=['serviceKey'=>'good_moral','classification'=>'Simple','processingTime'=>3,'processingUnit'=>'Working Days','paymentRequirement'=>'required'];// Since 1a93f60 the endpoint requires the captured requirements snapshot (pre-migration fallback path only).
 $original=lifecycleRecordFixture(['artaSnapshot'=>$snapshot,'requirementsSnapshot'=>['serviceKey'=>'good_moral','requirements'=>['Valid school ID']]]);$path='/api/service-records/T-life/arta-evidence';$d=['kind'=>'requirements','eventAt'=>'2026-10-13T01:00:00Z','evidence'=>'Received documents at counter','revision'=>0];
 $this->postJson($path,$d)->assertUnauthorized();$this->postJson($path,$d,appointmentHeaders())->assertOk();$this->postJson($path,$d,appointmentHeaders())->assertConflict();$d['revision']=1;$this->postJson($path,$d,appointmentHeaders())->assertConflict();
 $d['kind']='payment';$d['evidence']='Official receipt 123456';$this->postJson($path,$d,appointmentHeaders())->assertOk();$saved=lifecycleRecordSaved();expect($saved['artaEvidenceHistory'][0]['eventAt'])->toBe('2026-10-13T01:00:00+00:00')->and($saved['artaEvidenceHistory'][1]['kind'])->toBe('payment')->and($saved['artaEvidenceHistory'][1]['recordedBy'])->toBe('admin')->and($saved['receivedAt'])->toBe($original['receivedAt'])->and($saved['artaSnapshot'])->toBe($snapshot)->and($saved['assignmentKey'])->toBe($original['assignmentKey']);
})->with([false,true]);
it('rejects payment evidence for unverified and no-payment snapshots and protects confidential records',function($policy){
 lifecycleRecordFixture(['service'=>'concern','artaSnapshot'=>['serviceKey'=>'concern','paymentRequirement'=>$policy]]);$d=['kind'=>'payment','eventAt'=>'2026-10-13T01:00:00Z','evidence'=>'Official receipt 123456','revision'=>0];$path='/api/service-records/T-life/arta-evidence';$this->postJson($path,$d,appointmentHeaders())->assertForbidden();
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);DB::table('confidential_cases')->insert(['id'=>'T-life','code'=>'VIS-ORIGINAL','assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);\Illuminate\Support\Facades\Cache::put('conf-unlock:admin:T-life:view',true,300);
 $this->postJson($path,$d,appointmentHeaders())->assertConflict();expect(lifecycleRecordSaved()['artaEvidenceHistory']??[])->toBe([]);
})->with(['unverified','not_required']);
it('closes the legacy ARTA evidence endpoint once receipt evidence storage is migrated',function(){
 (require database_path('migrations/2026_12_05_000003_receipt_evidence_columns.php'))->up();
 $original=lifecycleRecordFixture(['artaSnapshot'=>['serviceKey'=>'good_moral','classification'=>'Simple','processingTime'=>3,'processingUnit'=>'Working Days','paymentRequirement'=>'required'],'requirementsSnapshot'=>['serviceKey'=>'good_moral','requirements'=>['Valid school ID']]]);
 $path='/api/service-records/T-life/arta-evidence';$d=['kind'=>'requirements','eventAt'=>'2026-10-13T01:00:00Z','evidence'=>'Received documents at counter','revision'=>0];
 $this->postJson($path,$d)->assertUnauthorized();
 $this->postJson($path,$d,appointmentHeaders())->assertConflict()->assertJsonPath('message','Use the transaction receipt evidence action.');
 expect(lifecycleRecordSaved())->toBe($original)->and(DB::table('system_audit')->where('action','Recorded complete requirements receipt')->count())->toBe(0);
});
it('rejects impossible evidence times and rolls back a failed evidence write',function(){
 lifecycleRecordFixture(['artaSnapshot'=>null,'requirementsSnapshot'=>['serviceKey'=>'good_moral','requirements'=>['Valid school ID']]]);$path='/api/service-records/T-life/arta-evidence';$d=['kind'=>'requirements','eventAt'=>'2025-01-01T00:00:00Z','evidence'=>'Counter receipt log entry','revision'=>0];$this->postJson($path,$d,appointmentHeaders())->assertUnprocessable();
 $d['eventAt']='2026-10-13T01:00:00Z';DB::statement("CREATE TRIGGER fail_arta_evidence BEFORE UPDATE ON shared_transactions BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");$this->postJson($path,$d,appointmentHeaders())->assertStatus(500);expect(lifecycleRecordSaved()['artaEvidenceHistory']??[])->toBe([])->and(DB::table('system_audit')->where('action','Recorded complete requirements receipt')->count())->toBe(0);
});

it('integrates service record status transitions and preserves identity and history',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$original=lifecycleRecordFixture();$path='/api/service-records/T-life/request-status';
 $this->patchJson($path,['status'=>'Under Review','revision'=>0],appointmentHeaders())->assertOk();
 $life=DB::table('transaction_lifecycles')->where('assignment_key','queue:Q-life')->first();$saved=lifecycleRecordSaved();
 expect($life->status)->toBe('Under Review')->and($life->reference)->toBe('VIS-ORIGINAL')->and(json_decode($life->history,true)[0]['from'])->toBe('Pending')->and($saved['requestStatus'])->toBe($life->status)->and($saved['code'])->toBe($original['code'])->and($saved['receivedAt'])->toBe($original['receivedAt'])->and($saved['artaSnapshot'])->toBe($original['artaSnapshot'])->and($saved['caseHistory'])->toBe($original['caseHistory']);
 expect(DB::table('system_audit')->where('action','Transaction status changed')->count())->toBe(1);
 $this->patchJson($path,['status'=>'Awaiting Requirements','reason'=>'Please provide the form','revision'=>1],appointmentHeaders())->assertOk();
 expect(lifecycleRecordSaved()['requestStatus'])->toBe('Awaiting Compliance');
});
it('keeps the original appointment and service record status synchronized',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $key=$a['assignmentKey'];$record=['id'=>'T-appointment-life','code'=>'RECORD-APPT','service'=>'good_moral','requestStatus'=>'Pending','assignmentKey'=>$key,'appointmentId'=>$a['id'],'visitId'=>$a['visitId']??$a['requestReference']];
 DB::table('shared_transactions')->insert(['id'=>$record['id'],'queue_id'=>'absent-queue','payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($record)),'created_at'=>now(),'updated_at'=>now()]);
 DB::table('personnel_assignments')->insert(['id'=>$key,'staff_id'=>'admin','staff_name'=>'Admin','history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 $this->patchJson('/api/service-records/'.$record['id'].'/request-status',['status'=>'Under Review','revision'=>0],appointmentHeaders())->assertOk();
 $appointment=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$a['id'])->value('payload')),true);
 expect($appointment['requestStatus'])->toBe('Under Review')->and(DB::table('transaction_lifecycles')->where('assignment_key',$key)->value('reference'))->toBe($a['requestReference']);
});
it('rejects invalid service record transitions and requires a formal disapproval reason',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture();$path='/api/service-records/T-life/request-status';$h=appointmentHeaders();
 $this->patchJson($path,['status'=>'Approved','revision'=>0],$h)->assertConflict();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
 $this->patchJson($path,['status'=>'Disapproved','revision'=>0],$h)->assertUnprocessable();
 $this->patchJson($path,['status'=>'Disapproved','reason'=>'Request is ineligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],$h)->assertOk();
 expect(lifecycleRecordSaved()['requestStatus'])->toBe('Declined')->and(DB::table('transaction_lifecycles')->value('status'))->toBe('Declined');
});
it('requires recorded document readiness before a service record can be marked for release',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture();
 $this->patchJson('/api/service-records/T-life/request-status',['status'=>'Ready for Release','revision'=>0],appointmentHeaders())->assertConflict();
 expect(lifecycleRecordSaved()['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('does not complete a service when an administrative case is closed',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture(['caseStatus'=>'Open','caseRevision'=>0]);
 $this->patchJson('/api/service-records/T-life',['escalation'=>'Resolved','caseStatus'=>'Closed','ownerId'=>'admin','notes'=>'Case administration closed','revision'=>0],appointmentHeaders())->assertOk();
 expect(lifecycleRecordSaved()['caseStatus'])->toBe('Closed')->and(lifecycleRecordSaved()['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('requires confidential access for service record status changes',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture(['service'=>'concern']);$path='/api/service-records/T-life/request-status';$data=['status'=>'Under Review','revision'=>0];
 $this->patchJson($path,$data)->assertUnauthorized();$this->patchJson($path,$data,appointmentHeaders())->assertForbidden();
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);DB::table('confidential_cases')->insert(['id'=>'T-life','code'=>'VIS-ORIGINAL','assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);
 \Illuminate\Support\Facades\Cache::put('conf-unlock:admin:T-life:view',true,300);
 DB::table('personnel_assignments')->where('id','queue:Q-life')->update(['staff_id'=>'other']);$this->patchJson($path,$data,appointmentHeaders())->assertOk();
 expect(DB::table('personnel_assignments')->where('id','queue:Q-life')->value('staff_id'))->toBe('other');
});
it('rolls back lifecycle and service record when an encrypted record write fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture();
 DB::statement("CREATE TRIGGER fail_service_lifecycle BEFORE UPDATE ON shared_transactions BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
 $this->patchJson('/api/service-records/T-life/request-status',['status'=>'Under Review','revision'=>0],appointmentHeaders())->assertStatus(500);
 expect(DB::table('transaction_lifecycles')->count())->toBe(0)->and(lifecycleRecordSaved()['requestStatus'])->toBe('Pending')->and(DB::table('system_audit')->where('action','Transaction status changed')->count())->toBe(0);
});
/** A completed visit for T-life (queue Q-life) with every applicable requirement verified at the counter. */
function lifecycleCompletedVisit(string $service='good_moral'): void {
 $catalog=json_decode(DB::table('service_catalog')->where('key',$service)->value('payload')??'{}',true)??[];
 $labels=array_values(array_unique(array_filter(array_map('trim',\App\Support\ServiceRequirements::forVisit($catalog,'walkin')))));
 $checks=array_map(fn($label)=>['serviceKey'=>$service,'requirement'=>$label,'checked'=>true],$labels);
 $completedAt=now()->subHour()->toIso8601String();
 $payload=['id'=>'Q-life','visitId'=>'VIS-ORIGINAL','status'=>'Completed','serviceKey'=>$service,'assignmentKey'=>'queue:Q-life','completedAt'=>$completedAt,'requirementChecks'=>$checks];
 DB::table('queues')->insert(['id'=>'Q-life','queue_number'=>'L-001','visitor_type'=>'Student','service_label_text'=>'Good Moral','source'=>'Walk-in','status'=>'Completed','portal_payload'=>\App\Support\QueueData::write($payload),'completed_at'=>now()->subHour(),'created_at'=>now(),'updated_at'=>now()]);
}
it('requires service fulfillment confirmation before an explicit completion',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture(['requestStatus'=>'In Progress']);$path='/api/service-records/T-life/request-status';
 $this->patchJson($path,['status'=>'Completed','revision'=>0],appointmentHeaders())->assertUnprocessable();
 // Confirmation is refused until the matching service visit is completed.
 $this->patchJson($path,['status'=>'Completed','revision'=>0,'fulfillmentConfirmed'=>true],appointmentHeaders())->assertConflict();
 expect(DB::table('transaction_lifecycles')->value('status'))->not->toBe('Completed')->and(lifecycleRecordSaved())->not->toHaveKey('serviceFulfilledAt');
 lifecycleCompletedVisit();
 $this->patchJson($path,['status'=>'Completed','revision'=>0,'fulfillmentConfirmed'=>true],appointmentHeaders())->assertOk();
 expect(DB::table('transaction_lifecycles')->value('status'))->toBe('Completed')->and(lifecycleRecordSaved()['serviceFulfilledAt'])->not->toBeEmpty()->and(lifecycleRecordSaved()['serviceFulfilledBy'])->toBe('admin');
});
it('records only explicitly confirmed fulfillment when the lifecycle is disabled',function($confirmed){
 config(['services.appointment_lifecycle_integration'=>false]);lifecycleRecordFixture(['requestStatus'=>'In Progress']);lifecycleCompletedVisit();
 $response=$this->patchJson('/api/service-records/T-life/request-status',['status'=>'Completed','revision'=>0,'fulfillmentConfirmed'=>$confirmed],appointmentHeaders());
 $saved=lifecycleRecordSaved();
 if($confirmed){$response->assertOk();expect($saved['requestStatus'])->toBe('Completed')->and($saved['serviceFulfilledBy'])->toBe('admin')->and($saved['serviceFulfilledAt'])->not->toBeEmpty();}
 else {$response->assertUnprocessable();expect($saved['requestStatus'])->toBe('In Progress')->and(isset($saved['serviceFulfilledAt']))->toBeFalse();}
})->with([false,true]);

it('records initial upload receipt without treating it as verification',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$a['id'])->value('payload')),true);
 expect($saved['attachments'][0]['uploadedAt'])->toBe($saved['receivedAt'])->and($saved['requirementsVerification']??null)->toBeNull()->and($saved['completeRequirementsReceivedAt']??null)->toBeNull();
});
it('keeps the original requirements snapshot through appointment check-in and follow-up',function(){
 $flow=readyFlowVisit();$a=$flow['appointment'];$q=$flow['queue'];$snapshot=$a['requirementsSnapshot'];expect($snapshot)->toBeArray()->and($q['requirementsSnapshot'])->toBe($snapshot);
 $result=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Submit outstanding requirements','returnMode'=>'appointment'],appointmentHeaders())->assertOk()->json('appointment');expect($result['requirementsSnapshot'])->toBe($snapshot)->and($result['assignmentKey'])->toBe($q['assignmentKey']);
});
it('derives complete receipt from valid individual receipt times rather than review time',function(){
 $snapshot=['serviceKey'=>'good_moral','visitType'=>'appointment','requirements'=>['ID','Form']];$files=[['uploadedAt'=>'2026-10-13T01:00:00Z','review'=>['status'=>'Accepted','serviceKey'=>'good_moral','requirement'=>'ID','reviewedAt'=>'2026-10-13T03:00:00Z']]];$checks=[['serviceKey'=>'good_moral','requirement'=>'Form','checked'=>true,'physicalReceivedAt'=>'2026-10-13T02:00:00Z']];
 expect(\App\Support\ServiceRequirements::completeReceipt($snapshot,'good_moral',$checks,$files))->toBe('2026-10-13T02:00:00+00:00');
 $files[0]['review']['status']='Pending review';expect(\App\Support\ServiceRequirements::completeReceipt($snapshot,'good_moral',$checks,$files))->toBeNull();$files[0]['review']['status']='Invalid';expect(\App\Support\ServiceRequirements::completeReceipt($snapshot,'good_moral',$checks,$files))->toBeNull();$files[0]['review']['status']='Accepted';unset($checks[0]['physicalReceivedAt']);expect(\App\Support\ServiceRequirements::completeReceipt($snapshot,'good_moral',$checks,$files))->toBeNull();
 expect(\App\Support\ServiceRequirements::completeReceipt($snapshot,'different',[],$files))->toBeNull();
});

it('records whether an appointment was cancelled by staff or the visitor',function(){
 $input=appointmentInput();$a=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',[],appointmentHeaders())->assertOk()->assertJsonPath('status','Cancelled');
 expect(DB::table('shared_appointments')->where('id',$a['id'])->value('status'))->toBe('Cancelled');
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$a['id'])->value('payload')),true);
 expect($saved['cancelledBy'])->toBe('Admin')->and($saved['cancelledByName'])->toBe('Admin')->and($saved['requestStatus'])->toBe('Pending');
});

it('tracks service request status before appointment check-in independently of its schedule',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->assertJsonPath('appointment.requestStatus','Pending')->json('appointment');$path='/api/appointments/'.$a['id'].'/request-status';$h=appointmentHeaders();
 $this->patchJson($path,['status'=>'Under Review','revision'=>0],$h)->assertOk()->assertJsonPath('appointment.requestStatus','Under Review')->assertJsonPath('appointment.status','Requested');
 $this->patchJson($path,['status'=>'Awaiting Compliance','revision'=>1],$h)->assertUnprocessable();
 $this->patchJson($path,['status'=>'Awaiting Compliance','reason'=>'Submit a signed form','revision'=>1],$h)->assertOk()->assertJsonPath('appointment.requestStatus','Awaiting Compliance');
 $this->patchJson($path,['status'=>'Approved','revision'=>1],$h)->assertConflict();
 $this->patchJson($path,['status'=>'Approved','revision'=>2],$h)->assertOk()->assertJsonPath('appointment.status','Requested')->assertJsonPath('appointment.requestStatus','Approved');
 expect(DB::table('notification_outbox')->where('kind','request-compliance')->count())->toBe(1);
});
it('declines a pending service request and its linked appointment',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $path='/api/appointments/'.$a['id'].'/request-status';$this->patchJson($path,['status'=>'Declined','reason'=>'Not eligible for this service','revision'=>0],appointmentHeaders())->assertUnprocessable();
 $result=$this->patchJson($path,['status'=>'Declined','reason'=>'Not eligible for this service','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],appointmentHeaders())->assertOk()->assertJsonPath('appointment.status','Declined')->assertJsonPath('appointment.requestStatus','Declined');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);expect($payload['disapprovalApprovalHistory'][0]['immediateSupervisorId'])->toBe('supervisor')->and($payload['disapprovalApprovalHistory'][0]['approvalEvidenceReference'])->toBe('Written approval record 123');
});
it('queues a private formal disapproval notice for appointment decisions with either lifecycle setting',function(){
 foreach([false,true] as $enabled){
  config(['services.appointment_lifecycle_integration'=>$enabled]);$input=appointmentInput();$input['email']=$enabled?'notice2@gmail.com':'notice1@gmail.com';
  $a=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');$path='/api/appointments/'.$a['id'].'/request-status';$data=['status'=>'Declined','reason'=>'Service eligibility not met','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'];
  $this->patchJson($path,$data)->assertUnauthorized();$this->patchJson($path,$data,appointmentHeaders())->assertOk();$this->patchJson($path,$data,appointmentHeaders())->assertConflict();
  $row=DB::table('notification_outbox')->where('visit_id',$a['requestReference'])->where('kind','service-disapproved')->first();expect($row)->not->toBeNull()->and($row->status)->toBe('pending')->and($row->actor_id)->toBe('admin');
  $message=\App\Support\PrivateNotification::read($row);foreach([$a['requestReference'],$a['service'],'Disapproved','Service eligibility not met','Decision date and time:','Admin (Admin)'] as $expected)expect($message['body'])->toContain($expected);
  expect($row->body)->not->toContain('Service eligibility not met')->and(DB::table('notification_outbox')->where('visit_id',$a['requestReference'])->where('kind','service-disapproved')->count())->toBe(1);
 }
});
it('queues a service record disapproval notice for the original transaction and preserves private data',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$original=lifecycleRecordFixture(['email'=>'student@gmail.com','notes'=>'Private internal case note']);
 $path='/api/service-records/T-life/request-status';$h=appointmentHeaders();
 $this->patchJson($path,['status'=>'Disapproved','reason'=>'Not eligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],$h)->assertOk();
 $this->patchJson($path,['status'=>'Disapproved','reason'=>'Not eligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],$h)->assertConflict();
 $row=DB::table('notification_outbox')->where('kind','service-disapproved')->first();$message=\App\Support\PrivateNotification::read($row);
 expect($message['body'])->toContain($original['visitId'])->toContain('Not eligible')->toContain('Admin (Admin)')->not->toContain('Private internal case note')->and($row->actor_id)->toBe('admin')->and(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(1);
 expect(lifecycleRecordSaved()['receivedAt'])->toBe($original['receivedAt'])->and(lifecycleRecordSaved()['artaSnapshot'])->toBe($original['artaSnapshot']);
});
it('requires confidential case access for a formal service record decision',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture(['service'=>'concern','email'=>'student@gmail.com','notes'=>'Internal confidential note']);$h=appointmentHeaders();$path='/api/service-records/T-life/request-status';$d=['status'=>'Disapproved','reason'=>'Not eligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'];
 $this->patchJson($path,$d,$h)->assertForbidden();expect(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(0);
 DB::table('staff_users')->where('id','admin')->update(['confidential_access'=>true]);DB::table('confidential_cases')->insert(['id'=>'T-life','code'=>'VIS-ORIGINAL','assigned_admin_id'=>'admin','created_at'=>now(),'updated_at'=>now()]);\Illuminate\Support\Facades\Cache::put('conf-unlock:admin:T-life:view',true,300);
 $this->patchJson($path,$d,$h)->assertOk();$notice=\App\Support\PrivateNotification::read(DB::table('notification_outbox')->where('kind','service-disapproved')->first());expect($notice['body'])->not->toContain('Internal confidential note');
});
it('rolls back service record disapproval when notice storage fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture(['email'=>'student@gmail.com']);
 DB::statement("CREATE TRIGGER fail_record_notice BEFORE INSERT ON notification_outbox WHEN NEW.kind = 'service-disapproved' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->patchJson('/api/service-records/T-life/request-status',['status'=>'Disapproved','reason'=>'Not eligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],appointmentHeaders())->assertStatus(500);
 expect(lifecycleRecordSaved()['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0)->and(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(0);
});
it('rolls back formal appointment disapproval if notice storage fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 DB::statement("CREATE TRIGGER fail_disapproval_notice BEFORE INSERT ON notification_outbox WHEN NEW.kind = 'service-disapproved' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->patchJson('/api/appointments/'.$a['id'].'/request-status',['status'=>'Declined','reason'=>'Not eligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],appointmentHeaders())->assertStatus(500);
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 expect($row->status)->toBe('Requested')->and($saved['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0)->and(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(0);
});
it('records failed and successful transport separately from applicant receipt',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/request-status',['status'=>'Declined','reason'=>'Not eligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],appointmentHeaders())->assertOk();
 config(['mail.default'=>'smtp','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->andThrow(new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('SMTP temporary rejection',451));
 $this->artisan('notifications:send')->assertSuccessful();$row=DB::table('notification_outbox')->where('kind','service-disapproved')->first();
 expect($row->status)->toBe('pending')->and($row->attempts)->toBe(1)->and($row->last_error)->toBe('SMTP explicitly rejected the message.')->and($row->sent_at)->toBeNull();
 \Illuminate\Support\Facades\Mail::shouldReceive('html')->once()->withArgs(fn($html,$callback)=>str_contains($html,'Service request disapproved')&&str_contains($html,'Not eligible')&&str_contains($html,$a['requestReference'])&&is_callable($callback))->andReturnNull();
 $this->artisan('notifications:send')->assertSuccessful();$row=DB::table('notification_outbox')->where('id',$row->id)->first();expect($row->status)->toBe('sent')->and($row->attempts)->toBe(2)->and($row->sent_at)->not->toBeNull()->and($row->compliance_deadline)->toBeNull()->and($row->compliance_timing_status)->toBe('deadline_unavailable');
});
it('audits a missing applicant email without inventing a notification',function(){
 config(['services.appointment_lifecycle_integration'=>true]);lifecycleRecordFixture();
 $this->patchJson('/api/service-records/T-life/request-status',['status'=>'Disapproved','reason'=>'Not eligible','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],appointmentHeaders())->assertOk();
 expect(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(0)->and(DB::table('system_audit')->where('action','Disapproval notice unavailable')->count())->toBe(1);
});
it('does not treat an appointment scheduling decline as a formal service decision',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->postJson('/api/appointments/'.$a['id'].'/decline',['reason'=>'Scheduling unavailable','revision'=>0],appointmentHeaders())->assertOk();
 expect(DB::table('notification_outbox')->where('kind','service-disapproved')->count())->toBe(0)->and(DB::table('notification_outbox')->where('kind','appointment-declined')->count())->toBe(1);
});

it('preserves visit types for service forms and examples including older clients',function(){
 $pdf='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
 $service=['label'=>'Good Moral','icon'=>'home','requirements'=>[],'templates'=>[['name'=>'Walk-in.pdf','dataUrl'=>$pdf,'visitType'=>'walkin'],['name'=>'Shared.pdf','dataUrl'=>$pdf]],'examples'=>[['name'=>'Appointment.pdf','dataUrl'=>$pdf,'visitType'=>'appointment']]];
 $path='/api/services/good_moral';$this->putJson($path,$service,appointmentHeaders())->assertOk();
 $saved=collect($this->getJson('/api/services')->json('services'))->firstWhere('key','good_moral');
 expect($saved['templates'][0]['visitType'])->toBe('walkin')->and($saved['templates'][1]['visitType'])->toBe('both')->and($saved['examples'][0]['visitType'])->toBe('appointment');
 unset($service['templates'][0]['visitType'],$service['examples'][0]['visitType']);$this->putJson($path,$service,appointmentHeaders())->assertOk();
 $saved=collect($this->getJson('/api/services')->json('services'))->firstWhere('key','good_moral');expect($saved['templates'][0]['visitType'])->toBe('walkin')->and($saved['examples'][0]['visitType'])->toBe('appointment');
 $service['templates'][0]['visitType']='wrong';$this->putJson($path,$service,appointmentHeaders())->assertUnprocessable();
});
it('preserves the ARTA configuration captured when an appointment request is received',function(){
 $d=appointmentInput();$row=DB::table('service_catalog')->where('key',$d['serviceKey'])->first();$service=json_decode($row->payload,true);
 $service['arta']=['classification'=>'Complex','processingTime'=>5,'processingUnit'=>'Working Days','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','charterDocumentSnapshot'=>verifiedSyntheticCharterFixture()];
 DB::table('service_catalog')->where('key',$d['serviceKey'])->update(['payload'=>json_encode($service)]);
 $a=$this->verifiedPostJson('/api/appointments',$d)->assertCreated()->json('appointment');
 $stored=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$a['id'])->value('payload')),true);expect($stored['artaSnapshot']['classification'])->toBe('Complex')->and($stored['receivedAt'])->toBe($stored['createdAt']);
 $service['arta']['classification']='Simple';$service['arta']['processingTime']=1;
 DB::table('service_catalog')->where('key',$d['serviceKey'])->update(['payload'=>json_encode($service)]);
 $this->getJson('/api/appointments/visit/'.$a['requestReference'],['X-Visitor-Token'=>VisitorAccess::token($d['email'])])->assertOk()->assertJsonMissingPath('appointment.artaSnapshot')->assertJsonMissingPath('appointment.receivedAt');
});
/** Stores a verified synthetic Charter (not institutional data) and returns the document a service snapshot must match. */
function verifiedSyntheticCharterFixture():array{
 $document=['documentTitle'=>'Synthetic test Charter','edition'=>'Test edition','effectiveDate'=>'2026-01-01','officialUrl'=>'https://example.test/charter.pdf','verifiedAt'=>'2026-01-02T08:00:00+08:00'];
 $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true)?:[];$settings['citizensCharter']=$document+['verified'=>true];
 if(DB::table('shared_system_settings')->where('id',1)->exists())DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings)]);else DB::table('shared_system_settings')->insert(['id'=>1,'payload'=>json_encode($settings)]);
 return $document;
}
it('retains both ARTA snapshots and receipt time when an appointment service is transferred',function(){
 foreach(['good_moral'=>['Simple',2],'student_id'=>['Complex',5]] as $key=>$config){
  $payload=json_decode(DB::table('service_catalog')->where('key',$key)->value('payload'),true);
  $payload['arta']=['classification'=>$config[0],'processingTime'=>$config[1],'processingUnit'=>'Working Days','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','charterDocumentSnapshot'=>verifiedSyntheticCharterFixture()];
  DB::table('service_catalog')->where('key',$key)->update(['payload'=>json_encode($payload)]);
 }
 $q=readyFlowVisit()['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];$received=$q['receivedAt'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 $result=$this->patchJson($path,['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct requested service','transferRevision'=>0],$h)->assertOk();
 $result->assertJsonPath('queue.serviceHistory.0.artaSnapshot.classification','Simple')->assertJsonPath('queue.artaSnapshot.classification','Complex')->assertJsonPath('queue.artaTransferHistory.0.fromSnapshot.classification','Simple')->assertJsonPath('queue.artaTransferHistory.0.toSnapshot.classification','Complex')->assertJsonPath('queue.receivedAt',$received);
 $this->getJson('/api/appointments',$h)->assertJsonPath('appointments.0.artaSnapshot.classification','Complex')->assertJsonPath('appointments.0.artaTransferHistory.0.fromSnapshot.classification','Simple')->assertJsonPath('appointments.0.receivedAt',$received);
 $event=DB::table('system_audit')->where('action','Visit transferred')->first();
 expect(collect(json_decode($event->changes,true))->firstWhere('field','ARTA configuration'))->toMatchArray(['from'=>'Simple / 2 working days','to'=>'Complex / 5 working days']);
});
it('transfers an existing transaction without resetting its lifecycle, assignment or evidence',function($integrated){
 config(['services.appointment_lifecycle_integration'=>$integrated]);foreach(['good_moral'=>['Simple',2],'student_id'=>['Complex',5]] as $key=>$config){$payload=json_decode(DB::table('service_catalog')->where('key',$key)->value('payload'),true);$payload['arta']=['classification'=>$config[0],'processingTime'=>$config[1],'processingUnit'=>'Working Days','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','charterDocumentSnapshot'=>verifiedSyntheticCharterFixture()];if($key==='student_id')$payload['appointmentRequirements']=['Valid School ID'];DB::table('service_catalog')->where('key',$key)->update(['payload'=>json_encode($payload)]);}
 $flow=readyFlowVisit();$q=$flow['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];$this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();
 DB::table('personnel_assignments')->insert(['id'=>$q['assignmentKey'],'staff_id'=>'admin','staff_name'=>'Admin','history'=>json_encode([['note'=>'Earlier assignment']]),'created_at'=>now(),'updated_at'=>now()]);
 if($integrated)$this->patchJson($path,['status'=>'Serving','serviceOutcome'=>'Under Review'],$h)->assertOk();
 $row=DB::table('queues')->where('id',$q['id'])->first();$stored=\App\Support\QueueData::read($row->portal_payload);$stored['requirementsVerification']=['complete'=>true,'verifiedAt'=>'2026-10-13T01:00:00Z'];$stored['requirementChecks']=[['serviceKey'=>'good_moral','requirement'=>'Valid School ID','checked'=>true]];$stored['requirementsHistory']=[['requirement'=>'Valid School ID','checked'=>true]];DB::table('queues')->where('id',$q['id'])->update(['portal_payload'=>\App\Support\QueueData::write($stored)]);
 $t=['id'=>'T-transfer','code'=>'REC-ORIGINAL','service'=>'good_moral','requestStatus'=>$stored['requestStatus'],'assignmentKey'=>$stored['assignmentKey'],'visitId'=>$stored['visitId'],'receivedAt'=>$stored['receivedAt'],'artaSnapshot'=>$stored['artaSnapshot'],'requirementsVerification'=>['complete'=>true],'requirementsHistory'=>$stored['requirementsHistory'],'digitalDeliveryHistory'=>[['status'=>'Earlier evidence']],'serviceHistory'=>[]];DB::table('shared_transactions')->insert(['id'=>$t['id'],'queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'created_at'=>now(),'updated_at'=>now()]);
 $life=$integrated?DB::table('transaction_lifecycles')->where('assignment_key',$stored['assignmentKey'])->first():null;$data=['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct the requested service','transferType'=>'correction','transferRevision'=>0];
 $this->patchJson($path,$data)->assertUnauthorized();$result=$this->patchJson($path,$data,$h)->assertOk()->json('queue');$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$t['id'])->value('payload')),true);$a=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_appointments')->where('id',$flow['appointment']['id'])->value('payload')),true);
 expect($result['requestStatus'])->toBe($stored['requestStatus'])->and($result['receivedAt'])->toBe($stored['receivedAt'])->and($result['artaTransferHistory'][0]['reason'])->toBe('Correct the requested service')->and($result['artaTransferHistory'][0]['actorId'])->toBe('admin')->and($result['artaTransferHistory'][0]['type'])->toBe('correction')->and($result['artaTransferHistory'][0]['periodPolicy'])->toBe('requires_policy_confirmation')->and($result['artaTransferHistory'][0]['fromSnapshot']['classification'])->toBe('Simple')->and($result['artaSnapshot']['classification'])->toBe('Complex')->and($result['requirementReadiness']['checked'])->toBe(0);
 expect($saved['code'])->toBe($t['code'])->and($saved['receivedAt'])->toBe($t['receivedAt'])->and($saved['service'])->toBe('student_id')->and($saved['artaTransferHistory'][0]['previousRequirementsVerification'])->toEqual($t['requirementsVerification'])->and($saved['requirementsHistory'])->toEqual($t['requirementsHistory'])->and($saved['digitalDeliveryHistory'])->toEqual($t['digitalDeliveryHistory'])->and($saved['requestStatus'])->toBe($stored['requestStatus'])->and($a['serviceKey'])->toBe('student_id')->and(DB::table('personnel_assignments')->where('id',$q['assignmentKey'])->value('history'))->toBe(json_encode([['note'=>'Earlier assignment']]));
 if($integrated){$after=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();expect($after->status)->toBe($life->status)->and($after->revision)->toBe($life->revision)->and($after->history)->toBe($life->history)->and($after->reference)->toBe($life->reference);}
 $this->patchJson($path,$data,$h)->assertOk();expect(count(\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['artaTransferHistory']))->toBe(1);
 $this->patchJson($path,['status'=>'Waiting','serviceKey'=>'other','transferReason'=>'Another service requested','transferRevision'=>0],$h)->assertConflict();
})->with([false,true]);
it('rolls back transfer changes to linked appointment and service record when the queue write fails',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$h=appointmentHeaders();$row=DB::table('queues')->where('id',$q['id'])->first();$stored=\App\Support\QueueData::read($row->portal_payload);
 $t=['id'=>'T-transfer-fail','code'=>'REC','service'=>'good_moral','requestStatus'=>$stored['requestStatus'],'assignmentKey'=>$stored['assignmentKey'],'receivedAt'=>$stored['receivedAt'],'artaSnapshot'=>$stored['artaSnapshot']];DB::table('shared_transactions')->insert(['id'=>$t['id'],'queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'created_at'=>now(),'updated_at'=>now()]);
 DB::statement("CREATE TRIGGER fail_transfer_queue BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");$this->patchJson('/api/queue/'.$q['id'],['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct requested service','transferRevision'=>0],$h)->assertStatus(500);
 $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$t['id'])->value('payload')),true);expect($saved)->toEqual($t)->and(DB::table('shared_appointments')->where('id',$flow['appointment']['id'])->value('service_key'))->toBe('good_moral')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('retains transfer history and revision through a follow-up appointment',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct requested service','transferRevision'=>0],$h)->assertOk();
 $a=$this->postJson($path.'/follow-up',['reason'=>'Bring remaining requirements','returnMode'=>'appointment'],$h)->assertOk()->json('appointment');
 expect($a['assignmentKey'])->toBe($q['assignmentKey'])->and($a['transferRevision'])->toBe(1)->and($a['artaTransferHistory'][0]['reason'])->toBe('Correct requested service');
 $a=$this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>$a['revision']],$h)->assertOk()->json('appointment');CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:00','Asia/Manila'));
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',[],appointmentHeaders())->assertOk()->assertJsonPath('queue.id',$q['id'])->assertJsonPath('queue.transferRevision',1)->assertJsonPath('queue.artaTransferHistory.0.reason','Correct requested service')->assertJsonPath('queue.receivedAt',$q['receivedAt']);
});
it('rejects a transfer with conflicting historical service snapshots',function(){
 $flow=readyFlowVisit();$q=$flow['queue'];$row=DB::table('queues')->where('id',$q['id'])->first();$stored=\App\Support\QueueData::read($row->portal_payload);$t=['id'=>'T-conflict','code'=>'REC','service'=>'good_moral','assignmentKey'=>$q['assignmentKey'],'artaSnapshot'=>['serviceKey'=>'good_moral','classification'=>'Complex'],'requestStatus'=>$stored['requestStatus']];
 DB::table('shared_transactions')->insert(['id'=>$t['id'],'queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'created_at'=>now(),'updated_at'=>now()]);$this->patchJson('/api/queue/'.$q['id'],['status'=>'Waiting','serviceKey'=>'student_id','transferReason'=>'Correct requested service','transferRevision'=>0],appointmentHeaders())->assertConflict();
 expect(DB::table('shared_appointments')->where('id',$flow['appointment']['id'])->value('service_key'))->toBe('good_moral')->and(\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'))['serviceKey'])->toBe('good_moral');
});
it('keeps the ARTA snapshot and receipt time when an appointment returns as a walk-in',function(){
 $service=json_decode(DB::table('service_catalog')->where('key','good_moral')->value('payload'),true);
 $service['arta']=['classification'=>'Simple','processingTime'=>2,'processingUnit'=>'Working Days','effectiveDate'=>'2026-01-01','standardsVerified'=>true,'charterReference'=>'Synthetic fixture Charter, page 1','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','charterDocumentSnapshot'=>verifiedSyntheticCharterFixture()];
 DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $q=readyFlowVisit()['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];
 $this->postJson($path.'/follow-up',['reason'=>'Bring the remaining requirements','returnMode'=>'walkin'],$h)->assertOk();
 $response=$this->postJson($path.'/return-walkin',[],$h)->assertOk();
 $response->assertJsonPath('queue.visitId',$q['visitId'])->assertJsonPath('queue.artaSnapshot.classification','Simple')->assertJsonPath('queue.receivedAt',$q['receivedAt']);
});
it('retains personnel assignment through a follow-up visit and service completion',function(){
 $q=readyFlowVisit()['queue'];$h=appointmentHeaders();$url='/api/personnel-assignments/queue/'.$q['id'];
 $this->postJson($url,['revision'=>0],$h)->assertOk()->assertJsonPath('transaction.assignedId','admin');
 $path='/api/queue/'.$q['id'];$this->postJson($path.'/follow-up',['reason'=>'Bring the remaining requirements','returnMode'=>'walkin'],$h)->assertOk();
 $this->postJson($path.'/return-walkin',[],$h)->assertOk();
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 $this->patchJson($path,['status'=>'Completed'],$h)->assertOk();
 $this->getJson('/api/personnel-assignments',$h)->assertOk()->assertJsonCount(1,'transactions')->assertJsonPath('transactions.0.assignedId','admin')->assertJsonPath('transactions.0.history.0.assignedById','admin')->assertJsonPath('transactions.0.kind','transaction');
});
it('keeps the service request pending when an appointment queue session ends',function(){
 $q=readyFlowVisit()['queue'];$h=appointmentHeaders();$path='/api/queue/'.$q['id'];
 $this->patchJson($path,['status'=>'Called'],$h)->assertOk();$this->patchJson($path,['status'=>'Serving'],$h)->assertOk();$this->checkQueueRequirements($q['id'],$h);
 $result=$this->patchJson($path,['status'=>'Completed'],$h)->assertOk()->json('queue');
 $record=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$result['transactionId'])->value('payload')),true);
 expect($record['requestStatus'])->toBe('Pending')->and($record['visitId'])->toBe($q['visitId'])->and($record['artaSnapshot'])->toEqual($q['artaSnapshot']);
});
it('keeps an ongoing request status when a scheduled appointment becomes no-show',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],appointmentHeaders())->assertOk();
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$payload['requestStatus']='In Progress';
 DB::table('shared_appointments')->where('id',$a['id'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 11:31','Asia/Manila'));
 $this->artisan('appointments:no-shows')->assertSuccessful();$row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 expect($row->status)->toBe('No-show')->and($payload['requestStatus'])->toBe('In Progress');
});
it('atomically records actual service review with the existing assignment identity and original reference',function(){
 config(['services.appointment_lifecycle_integration'=>true]);
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$key='appointment:'.$a['id'];
 $this->patchJson('/api/appointments/'.$a['id'].'/request-status',['status'=>'Under Review','revision'=>0],appointmentHeaders())->assertOk()->assertJsonPath('appointment.requestStatus','Under Review');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$life=DB::table('transaction_lifecycles')->where('assignment_key',$key)->first();
 expect($life->status)->toBe($data['requestStatus'])->and($life->reference)->toBe($a['requestReference'])->and($data['receivedAt'])->toBe($a['receivedAt'])->and($data['artaSnapshot'])->toEqual($a['artaSnapshot'])->and($data['assignmentKey'])->toBe($key);
 $history=json_decode($life->history,true);expect($history)->toHaveCount(1)->and($history[0]['from'])->toBe('Pending')->and($history[0]['to'])->toBe('Under Review')->and($history[0]['actorId'])->toBe('admin');
});
it('keeps appointment scheduling and appointment decline independent of service status',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$h=appointmentHeaders();
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'15:00','revision'=>0],$h)->assertOk()->assertJsonPath('appointment.status','Booked')->assertJsonPath('appointment.requestStatus','Pending');
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
 $input=appointmentInput();$input['email']='different@gmail.com';$b=$this->verifiedPostJson('/api/appointments',$input)->assertCreated()->json('appointment');
 $this->postJson('/api/appointments/'.$b['id'].'/decline',['reason'=>'Schedule unavailable','revision'=>0],$h)->assertOk()->assertJsonPath('appointment.status','Declined')->assertJsonPath('appointment.requestStatus','Pending');
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('rejects invalid service transitions and rolls back both records on a failed appointment update',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$h=appointmentHeaders();$path='/api/appointments/'.$a['id'].'/request-status';
 $this->patchJson($path,['status'=>'Approved','revision'=>0],$h)->assertConflict();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
 DB::statement("CREATE TRIGGER fail_appointment_update BEFORE UPDATE ON shared_appointments BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
 $this->patchJson($path,['status'=>'Under Review','revision'=>0],$h)->assertStatus(500);
 DB::statement('DROP TRIGGER fail_appointment_update');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 expect($payload['requestStatus'])->toBe('Pending')->and($row->revision)->toBe(0)->and(DB::table('transaction_lifecycles')->count())->toBe(0)->and(DB::table('system_audit')->where('action','Transaction status changed')->count())->toBe(0);
});
it('does not invent a previous service status for an older appointment',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);unset($data['requestStatus']);
 DB::table('shared_appointments')->where('id',$a['id'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);
 $this->patchJson('/api/appointments/'.$a['id'].'/request-status',['status'=>'Under Review','revision'=>0],appointmentHeaders())->assertConflict();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('records actual service disapproval separately from appointment scheduling',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/request-status',['status'=>'Declined','reason'=>'Not eligible for service','revision'=>0,'supervisorId'=>'supervisor','supervisorApprovalReference'=>'Written approval record 123'],appointmentHeaders())->assertOk()->assertJsonPath('appointment.requestStatus','Declined');
 $life=DB::table('transaction_lifecycles')->where('assignment_key','appointment:'.$a['id'])->first();
 expect($life->status)->toBe('Declined')->and(json_decode($life->history,true)[0]['reason'])->toBe('Not eligible for service');
});
it('uses the stored assignment identity of an appointment linked to an earlier visit',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$data['assignmentKey']='queue:earlier';$data['requestReference']='VIS-ORIGINAL';
 DB::table('shared_appointments')->where('id',$a['id'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);
 $this->patchJson('/api/appointments/'.$a['id'].'/request-status',['status'=>'Under Review','revision'=>0],appointmentHeaders())->assertOk();
 $life=DB::table('transaction_lifecycles')->where('assignment_key','queue:earlier')->first();expect($life->reference)->toBe('VIS-ORIGINAL')->and($life->status)->toBe('Under Review');
 expect(DB::table('transaction_lifecycles')->where('assignment_key','appointment:'.$a['id'])->exists())->toBeFalse();
});
it('leaves lifecycle integration inactive by default',function(){
 expect(config('services.appointment_lifecycle_integration'))->toBeFalse();$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'].'/request-status',['status'=>'Under Review','revision'=>0],appointmentHeaders())->assertOk();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('records service approval without booking the appointment',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$h=appointmentHeaders();$path='/api/appointments/'.$a['id'].'/request-status';
 $this->patchJson($path,['status'=>'Under Review','revision'=>0],$h)->assertOk();
 $this->patchJson($path,['status'=>'Approved','revision'=>1],$h)->assertOk()->assertJsonPath('appointment.status','Requested')->assertJsonPath('appointment.requestStatus','Approved');
 $life=DB::table('transaction_lifecycles')->where('assignment_key','appointment:'.$a['id'])->first();expect($life->status)->toBe('Approved')->and(json_decode($life->history,true))->toHaveCount(2);
});
it('cancels an appointment without cancelling its service request',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $h=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'appointment'],$h)->assertOk()->assertJsonPath('status','Cancelled');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 expect($data['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('allows the verified client to explicitly cancel the service request with consistent history',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$h=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'transaction','reason'=>'No longer needed'],$h)->assertOk();
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$life=DB::table('transaction_lifecycles')->where('assignment_key',$data['assignmentKey'])->first();$history=json_decode($life->history,true);
 expect($life->status)->toBe('Cancelled')->and($life->reference)->toBe($a['requestReference'])->and($history[0]['from'])->toBe('Pending')->and($history[0]['reason'])->toBe('No longer needed')->and($history[0]['actor'])->toBe('Visitor')->and($data['requestStatus'])->toBe('Cancelled')->and($data['receivedAt'])->toBe($a['receivedAt'])->and($data['artaSnapshot'])->toEqual($a['artaSnapshot']);
});
it('allows authorized staff to cancel the entire appointment service request',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'transaction','reason'=>'Requested by client'],appointmentHeaders())->assertOk();
 $life=DB::table('transaction_lifecycles')->where('assignment_key',$a['assignmentKey'])->first();$history=json_decode($life->history,true);
 expect($life->status)->toBe('Cancelled')->and($history[0]['actorId'])->toBe('admin');
});
it('cancels the linked follow-up visit without cancelling the lifecycle',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=readyFlowVisit()['queue'];$h=appointmentHeaders();
 $a=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Bring missing documents'],$h)->assertOk()->json('appointment');
 \App\Support\TransactionLifecycleService::create($a['assignmentKey'],$a['requestReference']??$a['code']);
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'appointment'],$h)->assertOk();
 expect(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Cancelled')->and(DB::table('transaction_lifecycles')->where('assignment_key',$a['assignmentKey'])->value('status'))->toBe('Pending');
});
it('rejects unauthorized and terminal service cancellation without modifying records',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$path='/api/appointments/'.$a['id'].'/cancel';
 $this->postJson($path,['scope'=>'transaction'])->assertUnauthorized();
 $this->postJson($path,['scope'=>'transaction'],['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$data['requestStatus']='Completed';DB::table('shared_appointments')->where('id',$a['id'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($data))]);
 $this->postJson($path,['scope'=>'transaction'],appointmentHeaders())->assertConflict();expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('rolls back lifecycle cancellation if the appointment cannot be written',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 DB::statement("CREATE TRIGGER fail_cancel_update BEFORE UPDATE ON shared_appointments BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'transaction'],appointmentHeaders())->assertStatus(500);DB::statement('DROP TRIGGER fail_cancel_update');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 expect($row->status)->toBe('Requested')->and($data['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('cancels the linked checked-in appointment without cancelling the service request',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$q=readyFlowVisit()['queue'];$h=appointmentHeaders();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','scope'=>'queue','closureReason'=>'Visitor cannot stay'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Pending');
 $appointment=DB::table('shared_appointments')->where('id',$q['appointmentId'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($appointment->payload),true);
 expect($appointment->status)->toBe('Cancelled')->and($data['requestStatus'])->toBe('Pending')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('cancels a checked-in appointment service through its existing lifecycle key and original reference',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];$h=appointmentHeaders();
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','scope'=>'transaction','closureReason'=>'Client requested cancellation'],$h)->assertOk()->assertJsonPath('queue.requestStatus','Cancelled');
 $appointment=DB::table('shared_appointments')->where('id',$q['appointmentId'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($appointment->payload),true);$life=DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->first();
 expect($data['requestStatus'])->toBe('Cancelled')->and($life->status)->toBe('Cancelled')->and($life->reference)->toBe($a['requestReference'])->and($data['receivedAt'])->toBe($a['receivedAt'])->and($data['artaSnapshot'])->toEqual($a['artaSnapshot']);
});
it('rolls back queue and lifecycle if the linked appointment status conflicts',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$row=DB::table('shared_appointments')->where('id',$q['appointmentId'])->first();$a=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$a['requestStatus']='Under Review';DB::table('shared_appointments')->where('id',$row->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($a))]);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','scope'=>'transaction','closureReason'=>'Client requested cancellation'],appointmentHeaders())->assertConflict();
 expect(DB::table('transaction_lifecycles')->count())->toBe(0)->and(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Waiting');
});
it('updates the existing service record when cancelling its checked-in queue transaction',function(){
 config(['services.appointment_lifecycle_integration'=>true]);$flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];
 $t=['id'=>'T-cancel-sync','code'=>'TR-CANCEL','assignmentKey'=>$q['assignmentKey'],'requestStatus'=>'Pending','receivedAt'=>$q['receivedAt'],'artaSnapshot'=>$q['artaSnapshot'],'status'=>'Completed'];
 DB::table('shared_transactions')->insert(['id'=>$t['id'],'queue_id'=>$q['id'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'created_at'=>now(),'updated_at'=>now()]);
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','scope'=>'transaction','closureReason'=>'Client requested cancellation'],appointmentHeaders())->assertOk();
 $record=json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$t['id'])->value('payload')),true);
 expect($record['requestStatus'])->toBe('Cancelled')->and($record['code'])->toBe($t['code'])->and($record['receivedAt'])->toBe($t['receivedAt'])->and($record['artaSnapshot'])->toEqual($t['artaSnapshot'])->and(DB::table('transaction_lifecycles')->where('assignment_key',$q['assignmentKey'])->value('reference'))->toBe($a['requestReference']);
});
it('allows explicit transaction cancellation while lifecycle integration is disabled',function(){
 config(['services.appointment_lifecycle_integration'=>false]);$a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',['scope'=>'transaction'],appointmentHeaders())->assertOk();
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$data=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 expect($row->status)->toBe('Cancelled')->and($data['requestStatus'])->toBe('Cancelled')->and(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('preserves linked appointment and notification when staff cancel a queue visit with lifecycle disabled',function(){
 expect(config('services.appointment_lifecycle_integration'))->toBeFalse();$flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','closureReason'=>'Visitor cannot stay'],appointmentHeaders())->assertOk()->assertJsonPath('queue.requestStatus','Pending');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$notice=DB::table('notification_outbox')->where('visit_id',$row->visit_id)->where('kind','cancelled')->first();
 expect($row->status)->toBe('Cancelled')->and($saved['requestStatus'])->toBe('Pending')->and($saved['assignmentKey'])->toBe($q['assignmentKey'])->and($saved['receivedAt'])->toBe($a['receivedAt'])->and($saved['artaSnapshot'])->toEqual($a['artaSnapshot'])->and(\App\Support\PrivateNotification::read($notice)['subject'])->toBe('Appointment cancelled');
});
it('preserves the request when a visitor cancels a linked queue visit',function(){
 $flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];$visitor=['X-Visitor-Token'=>VisitorAccess::token('student@gmail.com')];
 $this->postJson('/api/visits/'.$q['visitId'].'/cancel',[],$visitor)->assertOk()->assertJsonPath('queue.requestStatus','Pending');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 expect($row->status)->toBe('Cancelled')->and($saved['requestStatus'])->toBe('Pending')->and($saved['cancelledBy'])->toBe('Visitor')->and(DB::table('notification_outbox')->where('visit_id',$row->visit_id)->where('kind','cancelled')->count())->toBe(1);
});
it('cancels a linked unfinished follow-up without completing or cancelling the request',function(){
 $flow=readyFlowVisit();$q=$flow['queue'];$h=appointmentHeaders();$a=$this->postJson('/api/queue/'.$q['id'].'/follow-up',['reason'=>'Bring missing documents'],$h)->assertOk()->json('appointment');
 $this->postJson('/api/appointments/'.$a['id'].'/cancel',[],$h)->assertOk()->assertJsonPath('status','Cancelled');$queue=\App\Support\QueueData::read(DB::table('queues')->where('id',$q['id'])->value('portal_payload'));
 expect($queue['status'])->toBe('Cancelled')->and($queue['requestStatus'])->toBe('Pending')->and($queue['assignmentKey'])->toBe($q['assignmentKey'])->and($queue['receivedAt'])->toBe($q['receivedAt']);
});
it('rolls back linked cancellation and its notification if the queue write fails',function(){
 $flow=readyFlowVisit();$q=$flow['queue'];$a=$flow['appointment'];DB::statement("CREATE TRIGGER fail_linked_cancellation BEFORE UPDATE ON queues BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
 $this->patchJson('/api/queue/'.$q['id'],['status'=>'Cancelled','closureReason'=>'Visitor cannot stay'],appointmentHeaders())->assertStatus(500);
 expect(DB::table('queues')->where('id',$q['id'])->value('status'))->toBe('Waiting')->and(DB::table('shared_appointments')->where('id',$a['id'])->value('status'))->toBe('Checked-in')->and(DB::table('notification_outbox')->where('kind','cancelled')->count())->toBe(0);
});
it('allows an authorized visitor to explicitly cancel a walk-in transaction with the switch disabled',function(){
 $d=['visitorType'=>'Guest','serviceKey'=>'good_moral','serviceLabel'=>'Good Moral','name'=>'Walk In','contact'=>'09123456789','email'=>'walkin@gmail.com'];
 $q=$this->verifiedPostJson('/api/visits',$d)->assertCreated()->json('queue');$token=['X-Visitor-Token'=>VisitorAccess::token($d['email'])];
 $this->postJson('/api/visits/'.$q['visitId'].'/cancel',['scope'=>'transaction','reason'=>'No longer needed'],$token)->assertOk()->assertJsonPath('queue.requestStatus','Cancelled')->assertJsonPath('queue.status','Cancelled');
 expect(DB::table('transaction_lifecycles')->count())->toBe(0);
});
it('does not infer transaction completion from legacy case or queue completion',function(){
 expect(config('services.appointment_lifecycle_integration'))->toBeFalse();lifecycleRecordFixture(['requestStatus'=>null,'status'=>'Completed','caseStatus'=>'Closed']);
 $this->getJson('/api/service-records',appointmentHeaders())->assertOk()->assertJsonPath('transactions.0.requestStatus',null)->assertJsonPath('transactions.0.transactionStatus',null)->assertJsonPath('transactions.0.status','Completed');
 expect(\App\Http\Controllers\ServiceRecordController::requestStatus(['status'=>'Completed']))->toBeNull()->and(\App\Http\Controllers\ServiceRecordController::requestStatus(['requestStatus'=>'Resolved','caseStatus'=>'Closed']))->toBeNull()->and(\App\Http\Controllers\ServiceRecordController::requestStatus(['pickupStatus'=>'Claimed']))->toBe('Released');
});
it('reports the recorded status of a restricted service record without exposing confidential details',function(){
 lifecycleRecordFixture(['service'=>'concern','requestStatus'=>'Awaiting Compliance','name'=>'Private client','notes'=>'Private case details']);
 $this->getJson('/api/service-records',appointmentHeaders())->assertOk()->assertJsonPath('transactions.0.restricted',true)->assertJsonPath('transactions.0.name','Restricted record')->assertJsonPath('transactions.0.requestStatus','Awaiting Compliance')->assertJsonPath('transactions.0.transactionStatus','Awaiting Requirements')->assertJsonMissing(['notes'=>'Private case details']);
});
it('exposes transaction status separately from the operational status in assignment views',function(){
 $flow=readyFlowVisit();$q=$flow['queue'];$items=$this->getJson('/api/personnel-assignments',appointmentHeaders())->assertOk()->json('transactions');
 $entry=collect($items)->firstWhere('key',$q['assignmentKey']);
 expect($entry['status'])->toBe('Waiting')->and($entry['transactionStatus'])->toBe('Pending');
});
it('allows an authorized explicit fulfillment for a legacy service record without inventing prior status',function(){
 lifecycleRecordFixture(['requestStatus'=>null,'status'=>'Completed']);$path='/api/service-records/T-life/request-status';
 $this->patchJson($path,['status'=>'Completed','revision'=>0],appointmentHeaders())->assertUnprocessable();
 $this->patchJson($path,['status'=>'Completed','revision'=>0,'fulfillmentConfirmed'=>true])->assertUnauthorized();
 lifecycleCompletedVisit();
 $this->patchJson($path,['status'=>'Completed','revision'=>0,'fulfillmentConfirmed'=>true],appointmentHeaders())->assertOk();$saved=lifecycleRecordSaved();
 expect($saved['requestStatus'])->toBe('Completed')->and($saved['requestStatusHistory'][0]['from'])->toBeNull()->and($saved['receivedAt'])->toBe('2026-01-01T00:00:00Z')->and($saved['serviceFulfilledBy'])->toBe('admin');
});
it('projects only applicant-needed appointment data and denies another verified email',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');
 $row=DB::table('shared_appointments')->where('id',$a['id'])->first();$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 $payload['requestStatusHistory']=[['by'=>'Internal Admin','actorId'=>'admin','reason'=>'Private administrative note']];
 $payload['documentVersions']=[['dataUrl'=>'protected-evidence','review'=>['internalNote'=>'internal']]];
 $payload['internalAudit']=['secret'=>'internal'];
 $payload['attachments'][0]['review']['internalNote']='private reviewer metadata';
 DB::table('shared_appointments')->where('id',$a['id'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload))]);
 $token=VisitorAccess::token('student@gmail.com');
 $this->getJson('/api/appointments/visit/'.$a['requestReference'],['X-Visitor-Token'=>$token])->assertOk()
  ->assertJsonPath('appointment.requestReference',$a['requestReference'])
  ->assertJsonPath('appointment.attachments.0.dataUrl',$payload['attachments'][0]['dataUrl'])
  ->assertJsonMissingPath('appointment.requestStatusHistory')->assertJsonMissingPath('appointment.documentVersions')
  ->assertJsonMissingPath('appointment.internalAudit')->assertJsonMissingPath('appointment.attachments.0.review.internalNote')
  ->assertJsonPath('appointment.processingDeadline.status','unavailable');
 $this->getJson('/api/appointments/visit/'.$a['requestReference'],['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
});
it('returns the same appointment identity and references before and after schedule confirmation',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->assertCreated()->json('appointment');$h=appointmentHeaders();
 $confirmed=$this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'10:30','revision'=>0],$h)->assertOk()->json('appointment');
 $visitId=DB::table('shared_appointments')->where('id',$a['id'])->value('visit_id');
 expect($visitId)->toStartWith('VIS-')->and($confirmed['id'])->toBe($a['id'])->and($confirmed['requestReference'])->toBe($a['requestReference'])->and($confirmed['visitId'])->toBe($visitId);
 $token=VisitorAccess::token('student@gmail.com');
 foreach([$a['requestReference'],$visitId] as $reference)$this->getJson('/api/appointments/visit/'.$reference,['X-Visitor-Token'=>$token])->assertOk()->assertJsonPath('appointment.id',$a['id'])->assertJsonPath('appointment.requestReference',$a['requestReference'])->assertJsonPath('appointment.visitId',$visitId);
});
it('returns only visitor tracking fields for walk-in queue creation and lookup',function(){
 $token=VisitorAccess::token('student@gmail.com');
 $data=['visitorType'=>'Student','serviceKey'=>'good_moral','serviceLabel'=>'Good Moral Character','name'=>'Sample Visitor','idNumber'=>'20260001','contact'=>'09123456789','email'=>'student@gmail.com'];
 $response=$this->postJson('/api/visits',$data,['X-Visitor-Token'=>$token])->assertCreated()->assertJsonPath('ticketEmailStatus','queued')->assertJsonMissingPath('queue.email')->assertJsonMissingPath('queue.idNumber')->assertJsonMissingPath('queue.assignmentKey');$created=$response->json('queue');
 expect($created['visitId'])->not->toBeEmpty()->and($created['number'])->not->toBeEmpty();
 $this->postJson('/api/visits',$data,['X-Visitor-Token'=>$token])->assertOk()->assertJsonPath('existing',true);
 $walkInMail=DB::table('notification_outbox')->where('kind','walkin-ticket')->first();$walkInMessage=\App\Support\PrivateNotification::read($walkInMail);
 expect(DB::table('notification_outbox')->where('kind','walkin-ticket')->count())->toBe(1)->and($walkInMessage['recipient'])->toBe('student@gmail.com')->and($walkInMessage['body'])->toContain($created['number'],$created['visitId'])->and($walkInMessage['attachment']['name'])->toBe('UniServe-'.$created['visitId'].'-ticket.pdf')->and($walkInMessage['attachment']['mime'])->toBe('application/pdf')->and($walkInMessage['attachment']['content'])->toStartWith('%PDF-1.4')->toContain($created['number'],$created['visitId'],'QUEUE NUMBER','SERVICE','Show this pass');
 $stored=\App\Support\QueueData::read(DB::table('queues')->where('id',$created['id'])->value('portal_payload'));$stored['requestStatusHistory']=[['by'=>'Admin','reason'=>'Private audit']];$stored['missingRequirements']=['Signed application'];$stored['requirementsSnapshot']=['serviceKey'=>'good_moral','visitType'=>'walkin','requirements'=>['ID'],'privateMemo'=>'internal'];$stored['serviceHistory']=[['serviceLabel'=>'Good Moral','outcome'=>'Visited','adminName'=>'Private Admin']];DB::table('queues')->where('id',$created['id'])->update(['portal_payload'=>\App\Support\QueueData::write($stored)]);
 $this->getJson('/api/visits/'.$created['visitId'],['X-Visitor-Token'=>VisitorAccess::token('other@gmail.com')])->assertForbidden();
 $this->getJson('/api/visits/'.$created['visitId'],['X-Visitor-Token'=>$token])->assertOk()->assertJsonPath('queue.visitId',$created['visitId'])->assertJsonPath('queue.missingRequirements.0','Signed application')->assertJsonPath('queue.requirementsSnapshot.requirements.0','ID')->assertJsonMissingPath('queue.requirementsSnapshot.privateMemo')->assertJsonMissingPath('queue.requestStatusHistory')->assertJsonMissingPath('queue.serviceHistory.0.adminName')->assertJsonMissingPath('queue.email')->assertJsonMissingPath('queue.idNumber')->assertJsonMissingPath('queue.assignmentKey')->assertJsonPath('queue.processingDeadline.status','unavailable');
});
it('delivers a walk-in ticket email with its generated PDF attachment',function(){
 config(['mail.default'=>'smtp','mail.mailers.smtp.transport'=>'array','mail.mailers.smtp.username'=>'fixture','mail.mailers.smtp.password'=>'fixture']);
 $token=VisitorAccess::token('student@gmail.com');
 $response=$this->postJson('/api/visits',['visitorType'=>'Student','serviceKey'=>'good_moral','serviceLabel'=>'Good Moral','name'=>'Student Name','idType'=>'Student ID','idNumber'=>'2026-00123','contact'=>'09123456789','email'=>'student@gmail.com'],['X-Visitor-Token'=>$token])->assertCreated()->assertJsonPath('ticketEmailStatus','sent');
 $queue=$response->json('queue');$mail=\Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport()->messages()->last()->getOriginalMessage();$attachment=$mail->getAttachments()[0];
 expect($mail->getSubject())->toBe('Walk-in Ticket Pass')->and(array_values($mail->getTo())[0]->getAddress())->toBe('student@gmail.com')->and($mail->getAttachments())->toHaveCount(1)->and($attachment->getFilename())->toBe('UniServe-'.$queue['visitId'].'-ticket.pdf')->and($attachment->getContentType())->toBe('application/pdf')->and($attachment->getBody())->toStartWith('%PDF-1.4')->toContain($queue['visitId'],$queue['number']);
});
it('publishes only verified Citizen Charter service information',function(){
 $row=DB::table('service_catalog')->where('key','good_moral')->first();$service=json_decode($row->payload,true);
 $charter=['documentTitle'=>'OSS Citizen Charter','edition'=>'2026 edition','effectiveDate'=>'2026-01-01','verified'=>true,'verifiedAt'=>'2026-01-01T00:00:00+08:00','officialUrl'=>'https://oss.example.gov/charter'];
 $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true)?:[];$settings['citizensCharter']=$charter;
 DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings)]);
 $service['confidential']=true;
 $procedures="UniServeProcedureSteps:v2\n".json_encode([['procedure'=>'Apply at OSS','personnel'=>'OSS Records Officer','durationComponents'=>['workingDays'=>0,'hours'=>0,'minutes'=>20]],['procedure'=>'Receive the certificate','personnel'=>'Releasing Officer','durationComponents'=>['workingDays'=>0,'hours'=>0,'minutes'=>10]]]);
 $service['arta']=['standardsVerified'=>true,'standardsVerificationSource'=>'official','standardsVerifiedAt'=>'2026-01-01T00:00:00+08:00','classification'=>'Simple','processingTime'=>2,'processingUnit'=>'Working Days','charterReference'=>'Citizen Charter, page 4','effectiveDate'=>'2026-01-01','charterDocumentSnapshot'=>$charter,'procedures'=>$procedures,'fees'=>'No fee recorded','extensionRules'=>['evidence'=>'protected'],'personnel'=>'Internal staff metadata'];
 DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $publicResponse=$this->getJson('/api/services')->assertOk();$services=$publicResponse->json('services');$published=collect($services)->firstWhere('key','good_moral');
 expect($published['arta']['processingTime'])->toBe(2)->and($published['arta']['procedures'])->toBe($procedures)->and($published['arta']['personnel'])->toBe("1. OSS Records Officer\n2. Releasing Officer")->and(array_key_exists('extensionRules',$published['arta']))->toBeFalse()->and(array_key_exists('confidential',$published))->toBeFalse();
 expect($publicResponse->getContent())->not->toContain('Internal staff metadata');
 $staffServices=$this->getJson('/api/services',appointmentHeaders())->assertOk()->json('services');$staffService=collect($staffServices)->firstWhere('key','good_moral');
 expect($staffService['arta']['personnel'])->toBe('Internal staff metadata')->and($staffService['arta']['extensionRules'])->toBe(['evidence'=>'protected']);
 DB::table('staff_users')->insert(['id'=>'super-public','full_name'=>'Super Admin','role'=>'SUPER_ADMIN','password_hash'=>Hash::make('FixturePassword123'),'is_active'=>true]);
 $superHeaders=['Authorization'=>'Bearer '.StaffAuth::token(DB::table('staff_users')->where('id','super-public')->first())];
 $superServices=$this->getJson('/api/services',$superHeaders)->assertOk()->json('services');$superService=collect($superServices)->firstWhere('key','good_moral');
 expect($superService['arta']['personnel'])->toBe('Internal staff metadata');
 $this->getJson('/api/services',['Authorization'=>'Bearer not-a-valid-staff-token'])->assertUnauthorized();
 $service['arta']['standardsVerified']=false;DB::table('service_catalog')->where('key','good_moral')->update(['payload'=>json_encode($service)]);
 $services=$this->getJson('/api/services')->assertOk()->json('services');$published=collect($services)->firstWhere('key','good_moral');expect(array_key_exists('arta',$published))->toBeFalse();
});
it('applies the captured document output and blocks document handover for disapproved service requests',function(){
 $f=physicalLifecycleFixture();config(['services.appointment_lifecycle_integration'=>false]);$q=$f['queue'];$h=$f['headers'];$path='/api/service-records/'.$q['transactionId'].'/pickup';
 $read=fn()=>json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('shared_transactions')->where('id',$q['transactionId'])->value('payload')),true);
 $write=function(array $changes)use($q,$read){DB::table('shared_transactions')->where('id',$q['transactionId'])->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode(array_replace($read(),$changes)))]);};
 // Records captured before the setting existed keep the previous behaviour.
 expect(\App\Support\DocumentOutput::of($read()))->toBe('not_confirmed');
 $write(['documentOutputSnapshot'=>'none']);$this->patchJson($path,['status'=>'Ready'],$h)->assertConflict();
 $write(['documentOutputSnapshot'=>'digital']);$this->patchJson($path,['status'=>'Ready'],$h)->assertOk();
 $this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertConflict();
 expect($read()['documentReleasedAt']??null)->toBeNull();
 // A disapproved request cannot hand over a document marked ready earlier; the record is kept.
 $write(['documentOutputSnapshot'=>'both','requestStatus'=>'Declined']);
 $this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertConflict();
 expect($read()['pickupStatus'])->toBe('Ready')->and($read()['documentReleasedAt']??null)->toBeNull();
 $write(['requestStatus'=>'In Progress']);$this->patchJson($path,['status'=>'Claimed','identityCheck'=>'Student ID checked'],$h)->assertOk();
});
it('lists today\'s booked appointments on the public queue with only their number and time',function(){
 $a=$this->verifiedPostJson('/api/appointments',appointmentInput())->json('appointment');
 $this->patchJson('/api/appointments/'.$a['id'],['date'=>'2026-10-13','time'=>'11:00','revision'=>0],appointmentHeaders())->assertOk();
 $listed=$this->getJson('/api/public-queue')->assertOk()->assertJsonCount(1,'appointments')->json('appointments.0');
 expect(array_keys($listed))->toBe(['number','visitId','time'])->and($listed['time'])->toBe('11:00')->and($listed['number'])->not->toBeEmpty();
 $this->postJson('/api/appointments/'.$a['id'].'/check-in',['arrivalOverrideReason'=>'Fixture arrival reviewed by staff'],appointmentHeaders())->assertOk();
 $this->getJson('/api/public-queue')->assertOk()->assertJsonCount(0,'appointments')->assertJsonCount(1,'queues');
});
