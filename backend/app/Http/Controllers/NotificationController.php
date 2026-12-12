<?php

namespace App\Http\Controllers;

use App\Support\StaffAuth;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function store(Request $request)
    {
        $actor = StaffAuth::user($request,'ADMIN');
        $data = $request->validate(['visitId'=>['required','string','max:80'], 'email'=>['required','email','max:120'],
            'name'=>['required','string','max:150'],'service'=>['required','string','max:150'],
            'date'=>['required','date_format:Y-m-d'],'time'=>['required','date_format:H:i'],
            'kind'=>['required','in:confirmation,rescheduled,reminder']]);
        $scheduled = CarbonImmutable::parse($data['date'].' '.$data['time'],'Asia/Manila');
        $paymentRequired=false;$a=[];
        if(\Illuminate\Support\Facades\Schema::hasTable('shared_appointments')){
            $row=DB::table('shared_appointments')->where('visit_id',$data['visitId'])->first();abort_unless($row,404,'Appointment not found.');
            (new AppointmentController)->access($request,$row);
            $a=AppointmentController::present($row);
            abort_unless($row->status==='Booked'&&$row->date===$data['date']&&$row->time===$data['time']&&$a['email']===$data['email'],409,'Refresh the appointment before sending its pass.');
            $data['name']=$a['name'];$data['service']=$a['service'];$data['office']=$a['office']??'Office of Student Services';
            $paymentRequired=($a['artaSnapshot']['serviceKey']??null)===$row->service_key&&($a['artaSnapshot']['paymentRequirement']??null)==='required';
        }
        abort_unless($scheduled->isFuture(),422,'Choose an upcoming appointment time.');
        $calendar = \App\Support\OfficeCalendar::status($scheduled);
        abort_unless($calendar['open'],422,'The appointment falls outside available calendar hours.');
        $snapshot = $data['visitId'].'|'.$scheduled->toIso8601String().'|'.strtolower($data['email']).'|'.($row->revision??0);
        $settings=\Illuminate\Support\Facades\Schema::hasTable('shared_system_settings')?json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload'),true):[];
        $grace=(int)($settings['gracePeriodMinutes']??15);$threshold=(int)($settings['noShowThresholdMinutes']??60);
        $rules=[
            'Arrive on time and bring the required documents and your Visit ID.',
            'Present your Visit ID at the OSS counter. An Admin will check you in; having a booked appointment alone does not add you to the waiting queue.',
            $grace>0&&$grace<$threshold?'If you are more than '.$grace.' minutes late, speak with OSS staff so they can review your arrival.':'If you arrive late, speak with OSS staff so they can review your arrival.',
            'If you have not been checked in '.$threshold.' minutes after your scheduled time, your appointment may be marked as No-Show. Contact OSS to arrange a new schedule.',
            'If you cannot attend, cancel through Check My Visit before check-in, or contact OSS to request rescheduling.',
        ];
        $confirmationFlow=in_array($data['kind'],['confirmation','rescheduled'],true);
        $queuePaymentReminder=$confirmationFlow&&$paymentRequired;
        $queued=DB::transaction(function() use($data,$actor,$scheduled,$snapshot,$rules,$paymentRequired,$confirmationFlow,$queuePaymentReminder) {
            $count=0;
            $currentKeys=array_map(fn($kind)=>hash('sha256',$snapshot.'|'.$kind),[$data['kind'],'reminder']);
            if($queuePaymentReminder)$currentKeys[]=hash('sha256',$snapshot.'|payment-reminder');
            $supersededKinds=['confirmation','rescheduled','reminder'];
            if($confirmationFlow)$supersededKinds[]='payment-reminder';
            DB::table('notification_outbox')->where('visit_id',$data['visitId'])->whereIn('kind',$supersededKinds)->whereIn('status',['pending','paused','failed'])->whereNotIn('dedup_key',$currentKeys)->update(['status'=>'superseded','updated_at'=>now()]);
            foreach ([$data['kind'], 'reminder'] as $kind) {
                $now = CarbonImmutable::now();
                $sendAt = $kind === 'reminder' ? $scheduled->subDay() : $now;
                if ($kind === 'reminder' && $sendAt <= $now) {
                    $minutes = (int) $now->diffInMinutes($scheduled);
                    if ($minutes < 10) continue;
                    $sendAt = $minutes > 120 ? $scheduled->subHour() : $now->addMinutes(max(1, intdiv($minutes, 2)));
                }
                $ticketUpdate=in_array($kind,['confirmation','rescheduled'],true);
                $subject=match($kind){'reminder'=>'Appointment reminder','rescheduled'=>'Appointment Ticket Pass','confirmation'=>'Appointment Ticket Pass',default=>'Appointment confirmation'};
                if($ticketUpdate){
                    $status=$kind==='rescheduled'?'Rescheduled':'Confirmed';
                    $intro=$kind==='rescheduled'?'Your appointment has been confirmed for its updated date and time. Please present this pass when visiting the OSS.':'Your appointment has been confirmed. Please present this pass when visiting the OSS at your scheduled date and time.';
                    $officeName=trim((string)($data['office']??''));
                    $officeRow=$officeName!==''&&strcasecmp($officeName,'Office of Student Services')!==0?"\nOffice: ".$officeName:'';
                    $body='Hi '.$data['name']."\n\n".$intro."\n\nStatus: ".$status.$officeRow."\nService: ".$data['service']."\nAppointment date: ".$scheduled->format('M j, Y')."\nAppointment time: ".$scheduled->format('g:i A')."\nVisit ID: ".$data['visitId']."\n\nOffice of Student Services";
                    $appointmentTicket=['visitId'=>$data['visitId'],'requestReference'=>$data['visitId'],'code'=>$data['visitId'],'name'=>$data['name'],'type'=>$a['type']??'Guest','guestClass'=>$a['guestClass']??'','isSenior'=>$a['isSenior']??false,'isPWD'=>$a['isPWD']??false,'service'=>$data['service'],'status'=>'Booked','date'=>$data['date'],'time'=>$data['time'],'office'=>$data['office']??'Office of Student Services','scheduledConfirmedAt'=>now()->toIso8601String()];
                    $attachment=['name'=>'UniServe-'.$data['visitId'].'-ticket.pdf','mime'=>'application/pdf','content'=>\App\Support\VisitTicketPdf::appointment($appointmentTicket)];
                } else {
                $body = 'Hi '.$data['name'].",\n\nYour appointment ".($kind==='rescheduled'?'has been rescheduled.':($kind==='reminder'?'is coming up.':'is confirmed.'))."\n\nOffice: ".($data['office']??'Office of Student Services')."\nService: ".$data['service']."\nDate: ".$scheduled->format('l, F j, Y')."\nTime: ".$scheduled->format('g:i A')."\nVisit ID: ".$data['visitId']."\n\nBring your required documents and show your Visit ID at the OSS counter. An Admin will check you in when you arrive.\n\nOffice of Student Services";
                }
                $body=str_replace("\n\nOffice of Student Services","\n\nArrival Guidelines\n".implode("\n",$rules)."\n\nOffice of Student Services",$body);
                $count+=DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($data['email'],$subject,$body,$ticketUpdate?$attachment:null)+['visit_id'=>$data['visitId'],
                    'scheduled_at'=>$scheduled->utc(),'send_at'=>$sendAt->utc(),'kind'=>$kind,'dedup_key'=>hash('sha256',$snapshot.'|'.$kind),'actor_id'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
                $count+=DB::table('notification_outbox')->where('dedup_key',hash('sha256',$snapshot.'|'.$kind))->where('status','failed')->update(['status'=>'pending','attempts'=>0,'last_error'=>null,'updated_at'=>now()]);
            }
            if($queuePaymentReminder){
                $paymentBody='Hi '.$data['name']."\n\nPayment is required for your UniServe appointment. Please settle the payment through the authorized OSS payment process before check-in. OSS personnel will record your payment when they receive it. UniServe does not process online payments, and you do not need to upload proof of payment.\n\nService: ".$data['service']."\nAppointment date: ".$scheduled->format('M j, Y')."\nAppointment time: ".$scheduled->format('g:i A')."\n\nOffice of Student Services";
                    if (!empty($row->visit_id)) $paymentBody=str_replace("\n\nOffice of Student Services", "\nVisit ID: ".$row->visit_id."\n\nOffice of Student Services", $paymentBody);
                $paymentKey=hash('sha256',$snapshot.'|payment-reminder');
                $count+=DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($data['email'],'Payment Reminder – Your UniServe Appointment',$paymentBody)+['visit_id'=>$data['visitId'],
                    'scheduled_at'=>$scheduled->utc(),'send_at'=>CarbonImmutable::now(),'kind'=>'payment-reminder','dedup_key'=>$paymentKey,'actor_id'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
                $count+=DB::table('notification_outbox')->where('dedup_key',$paymentKey)->where('status','failed')->update(['status'=>'pending','attempts'=>0,'last_error'=>null,'updated_at'=>now()]);
            }
            return $count;
        });
        if($queued)\App\Support\SystemAudit::record($actor,'Appointments','Appointment emails queued',$data['visitId'],[['field'=>'Emails','from'=>'','to'=>(string)$queued]]);
        $request->attributes->set('system_audit_recorded',true);
        if(config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))\App\Jobs\DeliverAppointmentNotifications::dispatch();
        $token=\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['visitId'=>$data['visitId'],'expires'=>$scheduled->addDays(30)->timestamp,'purpose'=>'cancel-notifications']));
        return response()->json(['queued'=>true,'cancelToken'=>$token,'mailConfigured'=>config('mail.default') === 'smtp' && !empty(config('mail.mailers.smtp.username')) && !empty(config('mail.mailers.smtp.password'))],202);
    }
    public function index(Request $request)
    {
        StaffAuth::user($request,'ADMIN');
        $data = $request->validate(['visitId'=>['required','string','max:80']]);
        $row=DB::table('shared_appointments')->where('visit_id',$data['visitId'])->first();
        abort_unless($row,404,'Appointment not found.');
        (new AppointmentController)->access($request,$row);
        return response()->json(['notifications'=>DB::table('notification_outbox')->where('visit_id',$data['visitId'])->orderByDesc('id')->get(['id','kind','status','send_at','sent_at','attempts'])]);
    }
    public function retryUncertain(Request $request)
    {
        $actor=StaffAuth::user($request,'ADMIN');
        $data=$request->validate(['id'=>['required','integer'],'reason'=>['required','string','min:10','max:500']]);
        $result=DB::transaction(function()use($request,$actor,$data){
            $notice=DB::table('notification_outbox')->where('id',$data['id'])->lockForUpdate()->first();
            abort_unless($notice&&$notice->status==='uncertain',409,'Only an uncertain email can be retried.');
            abort_unless(in_array($notice->kind,['request-received','confirmation','rescheduled','reminder','payment-reminder','payment-receipt-confirmed','cancelled','calendar-change','request-expired','no-show','no-show-corrected','appointment-declined','request-compliance','requirement-missing','document-correction','service-disapproved','walkin-ticket','appointment-ticket','follow-up-task','follow-up-reminder','document-ready','pickup-ready','feedback-required','arta-extension-effective','arta-suspension'],true),409,'This email type must be reviewed through its workflow.');
            $appointment=DB::table('shared_appointments')->where('visit_id',$notice->visit_id)->orWhere('id',$notice->visit_id)->first();
            if($appointment){
                (new AppointmentController)->access($request,$appointment);
            } else {
                $queue=DB::table('queues')->where('visit_id',$notice->visit_id)->first();
                abort_unless($queue,404,'Visit not found.');
                $queueData=\App\Support\QueueData::read($queue->portal_payload);
                abort_unless(\App\Support\CaseAccess::canHandleQueue($actor,$queueData),403,'An assigned confidential case is required.');
            }
            $message=\App\Support\PrivateNotification::read($notice);
            abort_unless(filter_var($message['recipient']??'',FILTER_VALIDATE_EMAIL),409,'The saved email recipient cannot be verified.');
            if($notice->kind==='payment-reminder'){
                $appointmentData=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($appointment->payload),true);
                $paymentState=\App\Support\PaymentReceiptEvidence::state('appointment:'.$appointment->id,$appointment->service_key,$appointmentData);
                if($paymentState['status']==='received'){
                    DB::table('notification_outbox')->where('id',$notice->id)->update(['status'=>'superseded','last_error'=>null,'updated_at'=>now()]);
                    return ['superseded'=>true,'id'=>$notice->id];
                }
                abort_unless($paymentState['status']==='pending',409,'Payment evidence needs review; the reminder cannot be retried.');
            }
            DB::table('notification_outbox')->where('id',$notice->id)->where('status','uncertain')->update(['status'=>'pending','send_at'=>now(),'attempts'=>0,'last_error'=>'Explicit staff retry; duplicate delivery is possible.','updated_at'=>now()]);
            \App\Support\SystemAudit::record($actor,'Appointments','Uncertain email queued for explicit retry',$notice->visit_id,[['field'=>'Email type','from'=>'uncertain','to'=>$notice->kind],['field'=>'Reason','from'=>'','to'=>trim($data['reason'])]]);
            return ['superseded'=>false,'id'=>$notice->id];
        });
        if(!$result['superseded']&&config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))\App\Jobs\DeliverAppointmentNotifications::dispatch();
        return response()->json(['queued'=>!$result['superseded'],'superseded'=>$result['superseded'],'id'=>$result['id']],$result['superseded']?200:202);
    }
    public function cancel(Request $request)
    {
        StaffAuth::user($request,'ADMIN');
        $data = $request->validate(['visitId'=>['required','string','max:80']]);
        $row=DB::table('shared_appointments')->where('visit_id',$data['visitId'])->first();
        abort_unless($row,404,'Appointment not found.');
        (new AppointmentController)->access($request,$row);
        $count = DB::table('notification_outbox')->where('visit_id',$data['visitId'])->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
        return response()->json(['cancelled'=>$count]);
    }
    public function cancelToken(Request $request)
    {
        $data=$request->validate(['token'=>['required','string','max:5000']]);
        try{$payload=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($data['token']),true,512,JSON_THROW_ON_ERROR);}catch(\Throwable $e){abort(403,'Invalid cancellation token.');}
        abort_unless(($payload['purpose']??'')==='cancel-notifications' && ($payload['expires']??0)>now()->timestamp,403,'Cancellation token expired.');
        $count=DB::table('notification_outbox')->where('visit_id',$payload['visitId'])->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
        return response()->json(['cancelled'=>$count]);
    }
}
