<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendVisitNotifications extends Command
{
    protected $signature = 'notifications:send {--limit=50 : Maximum messages to process}';
    protected $description = 'Send pending visit and document notifications';
    public function handle(): int
    {
        try { \App\Support\VisitProcess::queueFollowUpReminders(); }
        catch (\Throwable $exception) { report($exception); }
        if(\Illuminate\Support\Facades\Schema::hasColumn('staff_users','temporary_password_expires_at')){
            DB::table('notification_outbox')->where('kind','admin-credentials')->whereIn('status',['pending','failed','paused'])
                ->whereExists(fn($query)=>$query->selectRaw('1')->from('staff_users')->whereColumn('staff_users.id','notification_outbox.visit_id')->whereNotNull('staff_users.temporary_password_expires_at')->where('staff_users.temporary_password_expires_at','<=',now()))
                ->update(['status'=>'superseded','body'=>'','updated_at'=>now()]);
            DB::table('notification_outbox')->where('kind','admin-credentials')->whereIn('status',['pending','failed','paused'])
                ->whereNotExists(fn($query)=>$query->selectRaw('1')->from('staff_users')->whereColumn('staff_users.id','notification_outbox.visit_id')->where('staff_users.role','ADMIN')->where('staff_users.is_active',true)->where('staff_users.is_temporary_password',true)->where('staff_users.temporary_password_expires_at','>',now()))
                ->update(['status'=>'superseded','body'=>'','updated_at'=>now()]);
        }
        if (config('mail.default') !== 'smtp' || !config('mail.mailers.smtp.username') || !config('mail.mailers.smtp.password')) {
            $this->warn('Configure SMTP credentials before sending notifications.'); return self::FAILURE;
        }
        DB::table('notification_outbox')->where('status','sending')->whereNotIn('kind',['arta-extension','admin-credentials'])->where('updated_at','<',now()->subMinutes(10))->update(['status'=>'pending','updated_at'=>now()]);
        DB::table('notification_outbox')->where('status','sending')->where('kind','admin-credentials')->where('updated_at','<',now()->subMinutes(10))->update(['status'=>'uncertain','body'=>'','last_error'=>'Delivery outcome could not be confirmed.','updated_at'=>now()]);
        DB::table('notification_outbox')->where('status','sending')->where('kind','arta-extension')->where('updated_at','<',now()->subMinutes(10))->update(['status'=>'uncertain','last_error'=>'Transmission outcome requires review.','updated_at'=>now()]);
        // Pickup notices do not depend on an appointment time and should not remain paused.
        DB::table('notification_outbox')->where('kind','document-ready')->where('status','paused')->update(['status'=>'pending','updated_at'=>now()]);
        // These updates are independent of appointment hours; recover messages paused by older workers.
        DB::table('notification_outbox')->whereIn('kind',['appointment-declined','request-compliance','service-disapproved','arta-suspension'])->where('status','paused')->update(['status'=>'pending','updated_at'=>now()]);
        $limit=max(1,min(50,(int)$this->option('limit')));
        $rows = DB::table('notification_outbox')->where('status','pending')->where('send_at','<=',now())->where('attempts','<',5)->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            $scheduled = \Carbon\CarbonImmutable::parse($row->scheduled_at, 'UTC')->setTimezone('Asia/Manila');
            // Admin credentials are account-security mail, never appointment mail. Keep this
            // explicit guard independent from office hours, calendars, and scheduling policy.
            $usesOfficeSchedule = $row->kind !== 'admin-credentials'
                && !in_array($row->kind,['arta-extension','arta-extension-effective','arta-suspension','cancelled','calendar-change','request-expired','document-correction','follow-up-task','follow-up-reminder','document-ready','pickup-ready','feedback-required','request-received','no-show','no-show-corrected','appointment-declined','request-compliance','service-disapproved','walkin-ticket','appointment-ticket'],true);
            if ($usesOfficeSchedule && ($scheduled->isPast() || !\App\Support\OfficeCalendar::status($scheduled)['open'])) {
                DB::table('notification_outbox')->where('id',$row->id)->where('status','pending')->update(['status'=>'paused','updated_at'=>now()]);
                \App\Support\SystemAudit::record((object)['id'=>null,'full_name'=>'System'],'Appointments','Appointment email paused',$row->visit_id,[['field'=>'Reason','from'=>'','to'=>$scheduled->isPast()?'Appointment time has passed':'Scheduled time is outside office hours']]);
                continue;
            }
            if (!DB::table('notification_outbox')->where('id',$row->id)->where('status','pending')->update(['status'=>'sending','attempts'=>$row->attempts+1,'updated_at'=>now()])) continue;
            try {
                $message=\App\Support\PrivateNotification::read($row);
                $actionLink=null;
                $pendingTicket=str_contains(mb_strtolower($message['body']),'status: pending confirmation')||str_contains(mb_strtolower($message['body']),'this is not a confirmed appointment');
                $message['subject']=match($row->kind){'admin-credentials'=>'Your UniServe Admin Account','arta-extension'=>'Processing-period extension notice','arta-extension-effective'=>'Updated service-processing deadline','arta-suspension'=>'Processing interruption notice','service-disapproved'=>'Service request disapproved','calendar-change'=>'Appointment needs rescheduling','cancelled'=>'Appointment cancelled','appointment-declined'=>'Appointment declined','request-compliance'=>'Action required: request awaiting compliance','reminder'=>'Appointment reminder','rescheduled'=>'Appointment Ticket Pass','confirmation'=>'Appointment Ticket Pass','payment-reminder'=>'Payment Reminder – Your UniServe Appointment','request-expired'=>'Appointment request needs rescheduling','request-received'=>'Appointment request received','document-correction'=>'Document correction required','follow-up-task'=>'Follow-up action updated','follow-up-reminder'=>'Follow-up action reminder','document-ready'=>'Document ready - choose delivery','pickup-ready'=>'Hard copy ready for pickup','feedback-required'=>'Feedback requested','no-show'=>'Missed appointment - request a new schedule','no-show-corrected'=>'Missed appointment record corrected','walkin-ticket'=>'Walk-in Ticket Pass','appointment-ticket'=>$pendingTicket?'Appointment Request Pass':'Appointment Ticket Pass',default=>'Appointment confirmation'};
                if($row->kind==='admin-credentials'){
                    $account=DB::table('staff_users')->where('id',$row->visit_id)->where('role','ADMIN')->first();
                    $valid=$account&&$account->is_active&&!empty($account->is_temporary_password)&&!empty($account->temporary_password_expires_at)
                        &&\Carbon\CarbonImmutable::parse($account->temporary_password_expires_at)->isFuture()
                        &&preg_match('/^Temporary password: ([^\\r\\n]+)$/m',$message['body'],$credentialMatch)
                        &&\Illuminate\Support\Facades\Hash::check($credentialMatch[1],$account->password_hash)
                        &&hash_equals(mb_strtolower(trim((string)$account->email)),mb_strtolower(trim((string)$message['recipient'])));
                    if(!$valid){DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','body'=>'','updated_at'=>now()]);continue;}
                    $actionLink=['label'=>'Sign in to UniServe','url'=>config('services.uniserve.login_url')];
                }
                if($row->kind==='arta-extension'&&!app(\App\Http\Controllers\PersonnelAssignmentController::class)->extensionNoticeValid($row)){DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','updated_at'=>now()]);continue;}
                if($row->kind==='arta-extension-effective'&&!app(\App\Http\Controllers\PersonnelAssignmentController::class)->effectiveExtensionNoticeValid($row)){DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','updated_at'=>now()]);continue;}
                if($row->kind==='follow-up-reminder'){
                    $appointment=DB::table('shared_appointments')->where('visit_id',$row->visit_id)->first();
                    $data=$appointment?json_decode(\Illuminate\Support\Facades\Crypt::decryptString($appointment->payload),true):[];
                    $tasks=$data['followUpTasks']??(empty($data['followUpTask'])?[]:[$data['followUpTask']+['id'=>'legacy']]);
                    $due=\Carbon\CarbonImmutable::now('Asia/Manila')->addDay()->toDateString();
                    $valid=$appointment&&!in_array($appointment->status,['Cancelled','Declined'],true)&&collect($tasks)->contains(fn($task)=>empty($task['completed'])&&($task['dueDate']??null)===$due&&hash_equals($row->dedup_key,\App\Support\VisitProcess::followUpReminderKey($appointment->id,(string)($task['id']??'legacy'),$due)));
                    if(!$valid){DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','updated_at'=>now()]);continue;}
                }
                if($row->kind==='no-show'){
                    $appointment=DB::table('shared_appointments')->where('visit_id',$row->visit_id)->first();
                    $data=$appointment?json_decode(\Illuminate\Support\Facades\Crypt::decryptString($appointment->payload),true):[];
                    if(!$appointment||$appointment->status!=='No-show'||!hash_equals($row->dedup_key,hash('sha256','no-show|'.$appointment->id.'|'.($data['noShowNotificationRevision']??'')))){DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','updated_at'=>now()]);continue;}
                }
                if($row->kind==='feedback-required'){
                    $queue=DB::table('queues')->where('visit_id',$row->visit_id)->first();
                    $visit=$queue?\App\Support\QueueData::read($queue->portal_payload):[];
                    if(!$queue||!\App\Support\FeedbackEligibility::eligible($visit,$queue->status,(string)$queue->id)){
                        DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','updated_at'=>now()]);continue;
                    }
                    $feedbackToken=\App\Support\FeedbackLink::issue((string)$queue->id,$visit);
                    $feedbackUrl=\App\Support\FeedbackLink::visitorUrl($feedbackToken);
                    if(!$feedbackUrl){
                        DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'failed','last_error'=>'The visitor feedback URL is not configured.','updated_at'=>now()]);continue;
                    }
                    $message['body']="You may share feedback about your completed service transaction. Participation is voluntary. Personal information shared will be kept confidential, and you may choose not to answer the form.\n\nService: ".($visit['serviceLabel']??$visit['serviceKey']??'Service')."\nVisit ID: ".$row->visit_id."\n\nYour feedback link expires in ".(int)config('feedback.email_link_days',7)." days.\n\nOffice of Student Services";
                    $actionLink=['label'=>'Share Feedback','url'=>$feedbackUrl];
                }
                if(in_array($row->kind,['document-ready','pickup-ready'])){
                    $queue=DB::table('queues')->where('visit_id',$row->visit_id)->first();
                    $visit=$queue?\App\Support\QueueData::read($queue->portal_payload):[];
                    if(!$queue||($visit['pickupStatus']??'')!=='Ready'||($row->kind==='pickup-ready'&&($visit['deliveryFormat']??'')!=='hard')||($row->kind==='document-ready'&&($visit['deliveryFormat']??'')==='digital')){
                        DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','updated_at'=>now()]);continue;
                    }
                    if(($visit['deliveryFormat']??'')==='hard'){
                        $greeting=trim((string)($visit['name']??''));$message['subject']='Hard copy ready for pickup';
                        $message['body']=($greeting!==''?'Hi '.$greeting.',':'Hello,')."\n\nYour hard copy is ready for pickup at OSS. Open Check My Visit using your Visit ID and join the pickup queue before coming. Bring your Visit ID and a valid ID.\n\nVisit ID: ".$row->visit_id."\n\nOffice of Student Services";
                    }
                }
                if(in_array($row->kind,['confirmation','rescheduled','reminder','payment-reminder']) && \Illuminate\Support\Facades\Schema::hasTable('shared_appointments')){
                    $appointment=DB::table('shared_appointments')->where('visit_id',$row->visit_id)->first();
                    if(!$appointment || $appointment->status!=='Booked' || $appointment->date!==$scheduled->format('Y-m-d') || $appointment->time!==$scheduled->format('H:i')){
                        DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>'superseded','updated_at'=>now()]);
                        continue;
                    }

                }
                $attachment=in_array($row->kind,['walkin-ticket','appointment-ticket'],true)?null:($message['attachment']??null);
                $heading=$row->kind==='payment-reminder'?'Payment Reminder':null;
                \App\Support\OfficeMail::send($message['recipient'],$message['subject'],$message['body'],null,null,$attachment,$actionLink,$heading);
                $sentAt=now();$sentUpdate=['status'=>'sent','sent_at'=>$sentAt,'last_error'=>null,'updated_at'=>now()];
                if($row->kind==='admin-credentials')$sentUpdate['body']='';
                if($row->kind==='service-disapproved'&&\Illuminate\Support\Facades\Schema::hasColumn('notification_outbox','compliance_timing_status')){
                    $timeliness=!empty($row->compliance_deadline)?($sentAt->lessThanOrEqualTo(\Carbon\CarbonImmutable::parse($row->compliance_deadline,'UTC'))?'sent_within_period':'sent_after_period'):'deadline_unavailable';
                    $sentUpdate['compliance_timing_status']=$timeliness;
                }
                DB::table('notification_outbox')->where('id',$row->id)->update($sentUpdate);
                $category=match($row->kind){'admin-credentials'=>'Accounts','arta-extension','arta-extension-effective','arta-suspension','service-disapproved','document-ready','pickup-ready'=>'Transactions','feedback-required'=>'Feedback',default=>'Appointments'};
                $action=match($row->kind){'admin-credentials'=>'Admin credentials email sent','arta-extension'=>'ARTA extension notice sent','arta-extension-effective'=>'Effective ARTA deadline update sent','arta-suspension'=>'ARTA processing interruption notice sent','service-disapproved'=>'Disapproval email sent','document-ready','pickup-ready'=>'Document pickup email sent','feedback-required'=>'Feedback reminder sent',default=>'Appointment email sent'};
                \App\Support\SystemAudit::record((object)['id'=>null,'full_name'=>'System'],$category,$action,$row->visit_id,[['field'=>'Email type','from'=>'','to'=>$row->kind]]);
            } catch (\Throwable $e) {
                $failed=$row->attempts>=4;
                $deliveryUncertain=in_array($row->kind,['arta-extension','admin-credentials'],true);
                DB::table('notification_outbox')->where('id',$row->id)->update(['status'=>$deliveryUncertain?'uncertain':($failed?'failed':'pending'),'last_error'=>$deliveryUncertain?'Delivery outcome could not be confirmed.':'Mail transport failed. Check SMTP configuration.','body'=>$row->kind==='admin-credentials'?'':$row->body,'updated_at'=>now()]);
                $category=match($row->kind){'admin-credentials'=>'Accounts','arta-extension','arta-extension-effective','arta-suspension','service-disapproved','document-ready','pickup-ready'=>'Transactions','feedback-required'=>'Feedback',default=>'Appointments'};
                $action=match($row->kind){'admin-credentials'=>'Admin credentials email outcome uncertain','arta-extension'=>'ARTA extension notice delivery failed','arta-extension-effective'=>'Effective ARTA deadline update delivery failed','arta-suspension'=>'ARTA processing interruption notice delivery failed','service-disapproved'=>'Disapproval email delivery failed','document-ready','pickup-ready'=>'Document pickup email delivery failed','feedback-required'=>'Feedback reminder delivery failed',default=>'Appointment email delivery failed'};
                \App\Support\SystemAudit::record((object)['id'=>null,'full_name'=>'System'],$category,$action,$row->visit_id,[['field'=>'Email type','from'=>'','to'=>$row->kind]]);
            }
        }
        return self::SUCCESS;
    }
}
