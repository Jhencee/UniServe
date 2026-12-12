<?php
namespace App\Support;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;
class AppointmentNotifications
{
 public static function calendarChange(object $row):void{
  $a=\App\Http\Controllers\AppointmentController::present($row);
  $label=str_starts_with($row->visit_id,'APT-')?'Request reference':'Visit ID';
  $body='Hi '.$a['name'].",\n\nOffice hours changed and your appointment time is no longer available. Your request has not been cancelled. OSS will review your booking; please check My Visit or request a new schedule before travelling.\n\n".$label.': '.$row->visit_id."\n\nOffice of Student Services";
  DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($a['email'],'Appointment needs rescheduling',$body)+['visit_id'=>$row->visit_id,'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'calendar-change','dedup_key'=>hash('sha256','calendar-change|'.$row->id.'|'.$row->revision),'actor_id'=>'system','created_at'=>now(),'updated_at'=>now()]);
 }
 public static function cancellation(object $row,?object $actor=null,?string $reason=null):void{
  $a=\App\Http\Controllers\AppointmentController::present($row);
  DB::table('notification_outbox')->where('visit_id',$row->visit_id)->whereNotIn('kind',['cancelled','service-disapproved'])->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
  $word='cancelled';
  $body='Hi '.$a['name'].",\n\nYour appointment ".($row->date?'':'request ')."has been ".$word.".\n\nService: ".$a['service'];
  if($row->date&&$row->time){$at=CarbonImmutable::parse($row->date.' '.$row->time,'Asia/Manila');$body.="\nDate: ".$at->format('l, F j, Y')."\nTime: ".$at->format('g:i A');}
  $reason=trim((string)$reason);if($reason!=='')$body.="\nCancellation reason: ".$reason;
  $label=str_starts_with($row->visit_id,'APT-')?'Request reference':'Visit ID';
  $body.="\n".$label.': '.$row->visit_id."\n\nYou do not need to come for this appointment. If you still need the service, start a new visit or contact OSS.\n\nOffice of Student Services";
  $added=DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($a['email'],'Appointment '. $word,$body)+['visit_id'=>$row->visit_id,'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'cancelled','dedup_key'=>hash('sha256','cancelled|'.$row->visit_id),'actor_id'=>$actor?->id??'visitor','created_at'=>now(),'updated_at'=>now()]);
  if($added){SystemAudit::record($actor,'Appointments','Cancellation email queued',$row->visit_id);if(config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))\App\Jobs\DeliverAppointmentNotifications::dispatch();}
 }
}
