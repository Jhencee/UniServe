<?php
namespace App\Http\Controllers;

use App\Support\{CaseAccess,DocumentOutput,PrivateNotification,QueueData,ServicePrivacy,StaffAuth,SystemAudit,VisitorAccess};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt,DB};

class PickupController extends Controller {
 /** The caller holds the original record and queue locks and persists both in its transaction. */
 public static function transitionPhysical(object $actor,object $row,array &$record,array &$original,string $next): void {
  $key=$record['assignmentKey']??(!empty($record['appointmentId'])?'appointment:'.$record['appointmentId']:'queue:'.$row->queue_id);
  if(ServicePrivacy::confidential($record['service']??''))abort_unless(CaseAccess::canEdit($actor,$row->id),403,'Assigned Admin and active confidential access are required.');
  $old=$record['requestStatus']??null;abort_unless($old!==null,409,'The previous transaction status is unknown and needs review.');
  abort_unless(($original['assignmentKey']??$key)===$key&&($original['requestStatus']??null)===$old,409,'The original visit status changed. Refresh and try again.');
  if(isset($record['pickupStatus'],$original['pickupStatus']))abort_unless($record['pickupStatus']===$original['pickupStatus'],409,'The document status changed. Refresh and try again.');
  $appointment=null;$reference=$original['visitId']??$record['visitId']??$record['code']??$row->id;
  if(str_starts_with($key,'appointment:')){
   $appointment=DB::table('shared_appointments')->where('id',substr($key,12))->lockForUpdate()->first();
   if($appointment){$a=json_decode(Crypt::decryptString($appointment->payload),true);abort_unless(($a['assignmentKey']??$key)===$key&&($a['requestStatus']??null)===$old,409,'The appointment request status changed.');$reference=$a['requestReference']??$a['code']??$appointment->visit_id;}
  }
  $pickup=null;$pickupAppointment=null;
  if(!empty($original['pickupQueueId'])){
   $pickup=DB::table('queues')->where('id',$original['pickupQueueId'])->lockForUpdate()->first();
   if($pickup){$p=QueueData::read($pickup->portal_payload);abort_unless(($p['pickupTransactionId']??null)===$row->id&&($p['assignmentKey']??$key)===$key&&($p['requestStatus']??null)===$old,409,'The pickup visit status changed.');
    if(!empty($p['appointmentId'])&&(!$appointment||$p['appointmentId']!==$appointment->id)){$pickupAppointment=DB::table('shared_appointments')->where('id',$p['appointmentId'])->lockForUpdate()->first();if($pickupAppointment){$pa=json_decode(Crypt::decryptString($pickupAppointment->payload),true);abort_unless(($pa['assignmentKey']??$key)===$key&&($pa['requestStatus']??null)===$old,409,'The pickup appointment status changed.');}}
   }
  }
  $reason=match($next){'In Progress'=>'Document preparation started.','For Release'=>'Document prepared for release.','Completed'=>'Document physically released.',default=>''};
  \App\Support\TransactionLifecycleService::change($key,$reference,$old,$next,$actor,$reason);
  if($old===$next)return;
  $history=['from'=>$old,'to'=>$next,'by'=>$actor->full_name,'at'=>now()->toIso8601String(),'reason'=>$reason];
  $record['requestStatus']=$next;$record['requestStatusReason']=$reason;$record['requestStatusRevision']=(int)($record['requestStatusRevision']??0)+1;$record['requestStatusHistory'][]=$history;
  $original['requestStatus']=$next;$original['requestStatusReason']=$reason;
  if($appointment){$a['requestStatus']=$next;$a['requestStatusReason']=$reason;$a['requestStatusHistory'][]=$history;DB::table('shared_appointments')->where('id',$appointment->id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);}
  if($pickup){$p['requestStatus']=$next;$p['requestStatusReason']=$reason;DB::table('queues')->where('id',$pickup->id)->update(['portal_payload'=>QueueData::write($p)]);}
  if($pickupAppointment){$pa['requestStatus']=$next;$pa['requestStatusReason']=$reason;$pa['requestStatusHistory'][]=$history;DB::table('shared_appointments')->where('id',$pickupAppointment->id)->update(['payload'=>Crypt::encryptString(json_encode($pa)),'revision'=>$pickupAppointment->revision+1,'updated_at'=>now()]);}
 }
 /** Safe availability indicator only; never exposes mail settings. Mirrors the check used before sending. */
 public static function digitalDeliveryAvailable(): bool {
  return config('mail.default')==='smtp'&&(bool)config('mail.mailers.smtp.username')&&(bool)config('mail.mailers.smtp.password');
 }
 public function sendDigital(Request $r,string $id) {
  $actor=StaffAuth::user($r,'ADMIN');
  $d=$r->validate(['name'=>'required|string|max:200','dataUrl'=>'required|string|max:7000000']);
  abort_unless(preg_match('~^data:(application/pdf|image/png|image/jpeg);base64,([A-Za-z0-9+/=]+)$~',$d['dataUrl'],$m),422,'Upload a PDF, PNG or JPEG.');
  $bytes=base64_decode($m[2],true);abort_unless($bytes!==false&&strlen($bytes)<=5*1024*1024&&(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)===$m[1],422,'Invalid file or file larger than 5 MB.');
  abort_unless(self::digitalDeliveryAvailable(),503,'Email delivery is unavailable.');
  DB::transaction(function()use($actor,$id,$d,$m){
   $row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   $record=json_decode(Crypt::decryptString($row->payload),true);
   if(ServicePrivacy::confidential($record['service']??''))abort_unless(CaseAccess::canEdit($actor,$id),403,'Confidential edit access is required.');
   abort_unless(($record['pickupStatus']??'')==='Ready'&&($record['deliveryFormat']??'')==='digital',409,'The visitor must select soft copy and the document must be ready.');
   abort_if(($record['requestStatus']??null)==='Declined',409,'Document preparation and release are not available for a disapproved service request.');
   abort_unless(DocumentOutput::allowsDigital(DocumentOutput::of($record)),409,'This service does not provide a digital copy.');
   abort_if(in_array($record['digitalDeliveryStatus']??'',['Queued','Processing','Uncertain','Sent']),409,'This document is already queued, sent or needs delivery review.');
   $queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();abort_unless($queue,409,'Visit not found.');$q=QueueData::read($queue->portal_payload);
   abort_unless(filter_var($q['email']??'',FILTER_VALIDATE_EMAIL),422,'No verified delivery email is available.');
   abort_unless(($q['digitalDeliveryStatus']??null)===($record['digitalDeliveryStatus']??null)&&($q['deliveryFormat']??null)==='digital'&&($q['pickupStatus']??null)==='Ready',409,'The delivery record changed. Refresh and try again.');
   $key=$record['assignmentKey']??(!empty($record['appointmentId'])?'appointment:'.$record['appointmentId']:'queue:'.$queue->id);$reference=$record['requestReference']??$q['requestReference']??$record['visitId']??$q['visitId'];
   if(str_starts_with($key,'appointment:')){$appointment=DB::table('shared_appointments')->where('id',substr($key,12))->first();if($appointment){$a=json_decode(Crypt::decryptString($appointment->payload),true);$reference=$a['requestReference']??$a['code']??$appointment->visit_id;}}
   if(config('services.appointment_lifecycle_integration',false)){
    abort_unless(($q['assignmentKey']??$key)===$key&&($record['requestStatus']??null)==='For Release'&&($q['requestStatus']??null)==='For Release',409,'The transaction is not ready for digital release.');
    $life=\App\Support\TransactionLifecycleService::read($key);if($life){abort_unless($life->status==='For Release',409,'The transaction status changed. Refresh and try again.');$reference=$life->reference;}
   }
   $attempt=(string)\Illuminate\Support\Str::uuid();$at=now()->toIso8601String();
   $record['digitalDeliveryStatus']=$q['digitalDeliveryStatus']='Queued';$record['digitalDeliveryQueuedAt']=$q['digitalDeliveryQueuedAt']=$at;
   $record['digitalDeliveryAttemptId']=$q['digitalDeliveryAttemptId']=$attempt;$record['digitalDeliveryInitiatedBy']=$q['digitalDeliveryInitiatedBy']=$actor->id;$record['digitalDeliveryInitiatedByName']=$q['digitalDeliveryInitiatedByName']=$actor->full_name;
   $record['digitalDeliveryReference']=$q['digitalDeliveryReference']=$reference;
   $record['digitalDeliveryHistory'][]=['status'=>'Queued','at'=>$at,'actorId'=>$actor->id,'actor'=>$actor->full_name,'attempt'=>$attempt];$q['digitalDeliveryHistory']=QueueData::publicDeliveryHistory($record['digitalDeliveryHistory']);
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);
   DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>QueueData::write($q)]);
   \App\Jobs\SendDigitalDocument::dispatch($id,$queue->id,$q['email'],$d['name'],$m[1],$m[2],$attempt)->afterCommit();
   SystemAudit::record($actor,'Transactions','Queued digital document delivery',$reference);
  });
  return response()->json(['queued'=>true],202);
 }
 public function reconcileDigital(Request $r,string $id) {
  $actor=StaffAuth::user($r,'ADMIN');
  $d=$r->validate(['action'=>'required|in:retry,sent,receipt,fulfill','status'=>'required|in:Queued,Processing,Uncertain,Failed,Sent','attempt'=>'present|nullable|string|max:80','reason'=>'required|string|min:10|max:1000','evidence'=>'required|string|min:10|max:1000','confirmed'=>'accepted','eventAt'=>'nullable|date|before_or_equal:now']);
  $reason=trim($d['reason']);$evidence=trim($d['evidence']);abort_if(mb_strlen($reason)<10||mb_strlen($evidence)<10,422,'Enter a reason and a specific evidence reference.');
  if(in_array($d['action'],['receipt','fulfill'],true))abort_unless(!empty($d['eventAt']),422,'Enter the actual event date and time.');
  DB::transaction(function()use($actor,$d,$id,$reason,$evidence){
   $row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   $record=json_decode(Crypt::decryptString($row->payload),true);if(ServicePrivacy::confidential($record['service']??''))abort_unless(CaseAccess::canEdit($actor,$id),403,'Confidential edit access is required.');
   abort_unless(($record['deliveryFormat']??'')==='digital',409,'This is not a digital delivery.');
   $queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();abort_unless($queue,409,'Original visit not found.');$q=QueueData::read($queue->portal_payload);$wasFeedbackEligible=\App\Support\FeedbackRequestNotification::capture($queue);
   $status=$record['digitalDeliveryStatus']??null;$attempt=$record['digitalDeliveryAttemptId']??null;
   abort_unless($status===$d['status']&&$attempt===($d['attempt']??null)&&($q['digitalDeliveryStatus']??null)===$status&&($q['digitalDeliveryAttemptId']??null)===$attempt,409,'Delivery changed or records conflict. Refresh and review.');
   if(!empty($d['eventAt'])&&!empty($record['receivedAt'])){$submitted=\Carbon\CarbonImmutable::parse($record['receivedAt']);abort_if(\Carbon\CarbonImmutable::parse($d['eventAt'])->lessThan($submitted->startOfMinute()),422,'The event time cannot be earlier than when the request was submitted ('.$submitted->setTimezone('Asia/Manila')->format('M j, Y · g:i A').'). Enter that time or later.');if(\Carbon\CarbonImmutable::parse($d['eventAt'])->lessThan($submitted))$d['eventAt']=$submitted->toIso8601String();}
   if($status==='Processing'){$started=$record['digitalDeliveryProcessingAt']??null;abort_unless($started&&\Carbon\CarbonImmutable::parse($started)->addMinutes(10)->isPast(),409,'The worker may still be sending. Review after it has stopped.');}
   $action=$d['action'];$at=now()->toIso8601String();$reference=$record['digitalDeliveryReference']??$record['visitId']??$q['visitId']??$id;
   if($action==='retry'){
    abort_unless(in_array($status,['Queued','Processing','Uncertain','Failed'],true),409,'This delivery cannot be prepared for retry.');
    $record['digitalDeliveryStatus']=$q['digitalDeliveryStatus']='Failed';$record['digitalDeliveryAttemptId']=$q['digitalDeliveryAttemptId']=(string)\Illuminate\Support\Str::uuid();
   }elseif($action==='sent'){
    abort_unless(in_array($status,['Processing','Uncertain'],true),409,'Only an uncertain attempt can be confirmed sent.');
    $record['digitalDeliveryStatus']=$q['digitalDeliveryStatus']='Sent';$record['digitalDeliverySentVerifiedAt']=$q['digitalDeliverySentVerifiedAt']=$at;
    if(!empty($d['eventAt']))$record['digitalDeliverySentAt']=$q['digitalDeliverySentAt']=\Carbon\CarbonImmutable::parse($d['eventAt'])->toIso8601String();
   }elseif($action==='receipt'){
    abort_unless($status==='Sent'&&empty($record['digitalDeliveryReceivedAt']),409,'Receipt must relate to a sent delivery and may only be recorded once.');
    if(!empty($record['digitalDeliverySentAt']))abort_if(\Carbon\CarbonImmutable::parse($d['eventAt'])->lessThan(\Carbon\CarbonImmutable::parse($record['digitalDeliverySentAt'])),422,'Receipt cannot precede transmission.');
    $record['digitalDeliveryReceivedAt']=$q['digitalDeliveryReceivedAt']=\Carbon\CarbonImmutable::parse($d['eventAt'])->toIso8601String();
   }else{
    abort_unless($status==='Sent'&&empty($record['serviceFulfilledAt']),409,'A sent document and an unfulfilled service are required.');
    if(!empty($record['digitalDeliverySentAt'])){
     try{$sentAt=\Carbon\CarbonImmutable::parse($record['digitalDeliverySentAt']);}catch(\Throwable){abort(409,'The verified transmission time needs review.');}
     abort_if(\Carbon\CarbonImmutable::parse($d['eventAt'])->lessThan($sentAt),422,'Fulfillment cannot precede the verified transmission.');
    }
    $old=$record['requestStatus']??null;abort_unless($old==='For Release'&&($q['requestStatus']??null)===$old,409,'The transaction status needs review before fulfillment.');
    abort_if(!empty($record['caseStatus'])&&!in_array($record['caseStatus'],['Resolved','Closed'],true),409,'Resolve the concern before recording fulfillment.');
    $key=$record['assignmentKey']??(!empty($record['appointmentId'])?'appointment:'.$record['appointmentId']:'queue:'.$queue->id);$appointment=null;
    if(config('services.appointment_lifecycle_integration',false)){
     abort_unless(($q['assignmentKey']??$key)===$key,409,'Transaction identity changed.');
     if(str_starts_with($key,'appointment:')){$appointment=DB::table('shared_appointments')->where('id',substr($key,12))->lockForUpdate()->first();if($appointment){$a=json_decode(Crypt::decryptString($appointment->payload),true);abort_unless(($a['assignmentKey']??$key)===$key&&($a['requestStatus']??null)===$old,409,'Appointment transaction status changed.');}}
     $life=\App\Support\TransactionLifecycleService::change($key,$reference,$old,'Completed',$actor,$reason);$reference=$life->reference;
    }
    $eventAt=\Carbon\CarbonImmutable::parse($d['eventAt'])->toIso8601String();
    $entry=['from'=>$old,'to'=>'Completed','by'=>$actor->full_name,'at'=>$at,'reason'=>$reason];$record['requestStatus']=$q['requestStatus']='Completed';$record['requestStatusReason']=$q['requestStatusReason']=$reason;$record['requestStatusRevision']=(int)($record['requestStatusRevision']??0)+1;$record['requestStatusHistory'][]=$entry;
    $record['serviceFulfilledAt']=$q['serviceFulfilledAt']=$eventAt;$record['transactionCompletedAt']=$q['transactionCompletedAt']=$at;
    if($appointment){$a['requestStatus']='Completed';$a['requestStatusReason']=$reason;$a['requestStatusHistory'][]=$entry;DB::table('shared_appointments')->where('id',$appointment->id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);}
   }
   $entry=['status'=>'Reconciled','action'=>$action,'from'=>$status,'at'=>$at,'actorId'=>$actor->id,'actor'=>$actor->full_name,'attempt'=>$attempt,'reason'=>$reason,'evidence'=>$evidence];$record['digitalDeliveryHistory'][]=$entry;$q['digitalDeliveryHistory']=QueueData::publicDeliveryHistory($record['digitalDeliveryHistory']);
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>QueueData::write($q)]);\App\Support\FeedbackRequestNotification::reevaluate((string)$queue->id,$wasFeedbackEligible);
   SystemAudit::record($actor,'Transactions','Digital delivery reconciled',$reference,[['field'=>'Action','from'=>$status,'to'=>$action],['field'=>'Details','from'=>'','to'=>'Reason and evidence recorded in the service record']]);
  });
  return response()->json(['saved'=>true]);
 }
 public function preference(Request $r,string $visitId) {
  $data=$r->validate(['format'=>'required|in:hard,digital']);
  $queue=DB::transaction(function()use($r,$visitId,$data){
   $row=DB::table('queues')->where('visit_id',strtoupper($visitId))->lockForUpdate()->first();abort_unless($row,404,'Visit not found.');
   $q=QueueData::read($row->portal_payload);VisitorAccess::requireEmail($r,$q['email']??'');
   abort_unless($row->status==='Completed'&&in_array($q['pickupStatus']??'',['Preparing','Ready']),409,'Document delivery is not available for this visit.');
   if(!empty($q['pickupQueueId'])){
    $pickup=DB::table('queues')->where('id',$q['pickupQueueId'])->lockForUpdate()->first();
    abort_if($pickup&&in_array($pickup->status,['Waiting','Called','Serving','Skipped'],true),409,'A pickup visit is already active.');
   }
   $id=$q['transactionId']??DB::table('shared_transactions')->where('queue_id',$row->id)->value('id');
   $transaction=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($transaction,409,'The service record is unavailable.');
   $record=json_decode(Crypt::decryptString($transaction->payload),true);$previous=$record['deliveryFormat']??null;
   abort_if(in_array($record['digitalDeliveryStatus']??'',['Queued','Processing','Uncertain','Sent']),409,'The soft-copy delivery is queued, sent or needs review.');
   abort_if(($record['requestStatus']??null)==='Declined',409,'Document delivery is not available for this request.');
   $output=DocumentOutput::of($record);
   abort_unless($data['format']==='hard'?DocumentOutput::allowsPhysical($output):DocumentOutput::allowsDigital($output),409,$data['format']==='hard'?'A hard copy is not offered for this service.':'A soft copy is not offered for this service.');
   $record['deliveryFormat']=$q['deliveryFormat']=$data['format'];
   if($previous!==$data['format']&&($record['digitalDeliveryStatus']??'')==='Failed'){
    unset($record['digitalDeliveryStatus'],$record['digitalDeliveryFailedAt'],$record['digitalDeliveryQueuedAt'],$q['digitalDeliveryStatus'],$q['digitalDeliveryFailedAt'],$q['digitalDeliveryQueuedAt']);
   }
   if($previous!==$data['format']){$changedAt=now()->format('Y-m-d\\TH:i:s.uP');$record['deliveryFormatUpdatedAt']=$q['deliveryFormatUpdatedAt']=$changedAt;}
   if($data['format']==='digital') DB::table('notification_outbox')->where('visit_id',$q['visitId'])->where('kind','document-ready')->whereIn('status',['pending','paused','failed'])->update(['status'=>'superseded','updated_at'=>now()]);
   $pickupEmailQueued=false;
   if($previous!==$data['format']&&$data['format']==='hard'&&($q['pickupStatus']??'')==='Ready'&&DB::table('notification_outbox')->where('visit_id',$q['visitId'])->where('kind','document-ready')->where('status','sent')->exists()){
    $name=trim((string)($q['name']??''));$greeting=$name!==''?'Hi '.$name.',':'Hello,';
    $body=$greeting."\n\nYour hard copy is ready for pickup at OSS. Open Check My Visit using your Visit ID and join the pickup queue before coming. Bring your Visit ID and a valid ID.\n\nVisit ID: ".$q['visitId']."\n\nOffice of Student Services";
    $pickupEmailQueued=(bool)DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($q['email'],'Hard copy ready for pickup',$body)+['visit_id'=>$q['visitId'],'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'pickup-ready','dedup_key'=>hash('sha256','pickup-ready|'.$id),'actor_id'=>'visitor','created_at'=>now(),'updated_at'=>now()]);
   }
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);
   DB::table('queues')->where('id',$row->id)->update(['portal_payload'=>QueueData::write($q)]);
   if($previous!==$data['format'])SystemAudit::record(null,'Transactions','Document delivery preference updated',$q['visitId'],[['field'=>'Format','from'=>$previous??'Not selected','to'=>$data['format']==='digital'?'Soft copy':'Hard copy']]);
   return ['queue'=>$q,'pickupEmailQueued'=>$pickupEmailQueued];
  });
  if($queue['pickupEmailQueued']&&config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))\App\Jobs\DeliverAppointmentNotifications::dispatch();
  return response()->json(['queue'=>\App\Support\ApplicantResponse::queue($queue['queue'])]);
 }
 public function status(Request $r,string $id) {
  $actor=StaffAuth::user($r,'ADMIN');
  $data=$r->validate(['status'=>'required|in:Preparing,Ready,Claimed','identityCheck'=>'required_if:status,Claimed|nullable|string|min:5|max:500']);
  $notification=DB::transaction(function()use($actor,$data,$id){
   $row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   $record=json_decode(Crypt::decryptString($row->payload),true);
   abort_unless(($record['status']??'')==='Completed'&&!empty($record['service']),422,'Only completed service records can be marked for document pickup.');
   if(ServicePrivacy::confidential($record['service']))abort_unless(CaseAccess::canEdit($actor,$id),403,'Assigned Admin and active confidential access are required.');
   // A disapproved service request (requestStatus Declined) cannot prepare, mark ready or hand over a document,
   // including one marked ready before the disapproval. Existing records are kept unchanged.
   abort_if(($record['requestStatus']??null)==='Declined',409,'Document preparation and release are not available for a disapproved service request.');
   $output=DocumentOutput::of($record);
   abort_if(in_array($data['status'],['Preparing','Ready'],true)&&!DocumentOutput::allowsPreparation($output),409,'This service does not produce a document.');
   abort_if($data['status']==='Claimed'&&!DocumentOutput::allowsPhysical($output),409,'This service does not provide a physical copy.');
   $old=$record['pickupStatus']??null;
   if($data['status']==='Preparing')abort_if(in_array($old,['Ready','Claimed'],true),409,'This document is already ready or claimed.');
   elseif($data['status']==='Ready')abort_if($old==='Claimed',409,'This document was already claimed.');
   else {abort_unless($old==='Ready',409,'Mark the document ready before recording its release.');abort_if(in_array($record['digitalDeliveryStatus']??'',['Queued','Processing','Uncertain','Sent'],true),409,'The soft-copy delivery must be resolved before recording release.');abort_if(mb_strlen(trim($data['identityCheck']??''))<5,422,'Describe the identity check using at least 5 characters.');}
   $queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();$wasFeedbackEligible=\App\Support\FeedbackRequestNotification::capture($queue);
   abort_unless($queue,409,'The original visit is unavailable.');$original=QueueData::read($queue->portal_payload);
   if($data['status']==='Claimed')abort_if(!empty($record['documentReleasedAt'])||!empty($original['documentReleasedAt']),409,'This document has already been released or its release record needs review.');
   if($data['status']==='Claimed'&&!empty($original['pickupQueueId'])&&DB::table('queues')->where('id',$original['pickupQueueId'])->whereIn('status',['Waiting','Called','Serving','Skipped'])->exists())abort(409,'Record the document release in the pickup queue checklist.');
   if(config('services.appointment_lifecycle_integration',false)&&$data['status']==='Claimed'&&!empty($original['pickupQueueId'])&&DB::table('shared_appointments')->where('queue_id',$original['pickupQueueId'])->whereIn('status',['Requested','Booked'])->exists())abort(409,'Record the release during the scheduled pickup visit.');
   if(config('services.appointment_lifecycle_integration',false)){
    if($data['status']==='Claimed')abort_if(in_array($record['digitalDeliveryStatus']??'',['Queued','Processing','Uncertain','Sent'],true),409,'The soft-copy delivery is queued, sent or needs review.');
    if($data['status']==='Claimed')abort_if(!empty($record['caseStatus'])&&!in_array($record['caseStatus'],['Resolved','Closed'],true),409,'Resolve the concern before completing this request.');
    self::transitionPhysical($actor,$row,$record,$original,match($data['status']){'Preparing'=>'In Progress','Ready'=>'For Release','Claimed'=>'Completed'});
   }else{$record['requestStatus']=match($data['status']){'Preparing'=>'In Progress','Ready'=>'For Release','Claimed'=>'Released'};$record['requestStatusRevision']=(int)($record['requestStatusRevision']??0)+1;$original['requestStatus']=$record['requestStatus'];unset($original['requestStatusReason']);}
   $record['pickupStatus']=$original['pickupStatus']=$data['status'];
   if($old!==$data['status'])$record['pickupUpdatedAt']=now()->toIso8601String();
   if($old!==$data['status']&&$data['status']==='Ready'){$at=$record['documentReadyAt']??$original['documentReadyAt']??now()->toIso8601String();$record['documentReadyAt']??=$at;$original['documentReadyAt']??=$at;}
   if($data['status']==='Claimed'){$record['pickupClaimedBy']=$actor->full_name;$record['pickupIdentityCheck']=trim($data['identityCheck']);$at=now()->toIso8601String();$record['documentReleasedAt']=$original['documentReleasedAt']=$at;$record['documentReleasedBy']=$original['documentReleasedBy']=$actor->id;$record['serviceFulfilledAt']??=$at;$original['serviceFulfilledAt']??=$record['serviceFulfilledAt'];$record['transactionCompletedAt']??=$at;$original['transactionCompletedAt']??=$record['transactionCompletedAt'];}
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);
   DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>QueueData::write($original)]);\App\Support\FeedbackRequestNotification::reevaluate((string)$queue->id,$wasFeedbackEligible);
   $queued=false;$email=trim((string)($original['email']??''));
   if($data['status']==='Ready' && $old!=='Ready' && ($record['deliveryFormat']??'')!=='digital' && filter_var($email,FILTER_VALIDATE_EMAIL)) {
    $name=trim((string)($original['name']??''));$greeting=$name!==''?'Hi '.$name.',':'Hello,';
    $body=$greeting."\n\nYour document is ready. Open Check My Visit using your Visit ID and choose how you would like to receive it.\n\nVisit ID: ".$original['visitId']."\n\nOffice of Student Services";
    $queued=(bool)DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($email,'Document ready - choose delivery',$body)+['visit_id'=>$original['visitId'],'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'document-ready','dedup_key'=>hash('sha256','document-ready|'.$id),'actor_id'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
   }
   if($data['status']==='Claimed')DB::table('notification_outbox')->where('visit_id',$original['visitId'])->where('kind','document-ready')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
   SystemAudit::record($actor,'Transactions',match($data['status']){'Preparing'=>'Marked document for preparation','Ready'=>'Marked document ready for pickup',default=>'Recorded document release'},$record['code']??$id);
   return ['emailQueued'=>$queued,'emailAvailable'=>(bool)filter_var($email,FILTER_VALIDATE_EMAIL)];
  });
  if($notification['emailQueued']&&config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))\App\Jobs\DeliverAppointmentNotifications::dispatch();
  return response()->json(['saved'=>true]+$notification);
 }
 /**
  * Records the official issuance of a signed physical document (RA 11032 §4(j), IRR Rule I §4(yy)).
  * Marking a document Ready does not stop ARTA processing time; this server-timestamped event does.
  * It is recorded once, cannot be backdated or edited, and is kept apart from release to the client.
  */
 public function issue(Request $r,string $id) {
  $actor=StaffAuth::user($r,'ADMIN');
  $data=$r->validate(['confirmSigned'=>'required|accepted','issuanceReference'=>'nullable|string|max:120']);
  DB::transaction(function()use($actor,$data,$id){
   $row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   $record=json_decode(Crypt::decryptString($row->payload),true);
   abort_unless(($record['status']??'')==='Completed'&&!empty($record['service']),422,'Only completed service records have a document to issue.');
   if(ServicePrivacy::confidential($record['service']))abort_unless(CaseAccess::canEdit($actor,$id),403,'Assigned Admin and active confidential access are required.');
   abort_if(($record['requestStatus']??null)==='Declined',409,'A disapproved request has no document to issue. Its written disapproval ends processing time.');
   abort_unless(DocumentOutput::allowsPhysical(DocumentOutput::of($record)),409,'This service does not provide a physical copy.');
   abort_if(($record['deliveryFormat']??null)==='digital',409,'The visitor chose a soft copy. Its successful sending is the issuance.');
   abort_unless(($record['pickupStatus']??null)==='Ready',409,'Mark the document ready before recording its official issuance.');
   abort_if(!empty($record['documentIssuedAt']),409,'The official issuance of this document is already recorded.');
   $queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();abort_unless($queue,409,'The original visit is unavailable.');
   $original=QueueData::read($queue->portal_payload);
   abort_if(!empty($original['documentIssuedAt']),409,'The official issuance of this document is already recorded.');
   $at=now()->toIso8601String();$reference=trim((string)($data['issuanceReference']??''));
   foreach(['record','original'] as $target){${$target}['documentIssuedAt']=$at;${$target}['documentIssuedBy']=$actor->id;${$target}['documentIssuedByName']=$actor->full_name;${$target}['documentIssuanceSource']='recorded_at_issuance';if($reference!=='')${$target}['documentIssuanceReference']=$reference;}
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);
   DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>QueueData::write($original)]);
   SystemAudit::record($actor,'Transactions','Recorded official document issuance',$record['code']??$id,[['field'=>'Official issuance','from'=>'Not recorded','to'=>$at]]);
  });
  return response()->json(['saved'=>true]);
 }
 /**
  * Controlled reconciliation of a past official issuance for a physical document that was prepared or released
  * before UniServe recorded issuance separately. Super Admin only, with documentary evidence, the actual historical
  * date and time and the staff member who issued it. Recorded once and audited. It adds a dated issuance entry and
  * never edits the Ready mark, the release record, the status history or the stored original deadline. Without
  * verifiable evidence nothing is recorded and the transaction stays under review.
  */
 public function reconcileIssuance(Request $r,string $id) {
  $actor=StaffAuth::user($r,'SUPER_ADMIN');
  $data=$r->validate(['issuedAt'=>'required|date|before_or_equal:now','responsibleStaffName'=>'required|string|min:3|max:200','responsibleStaffId'=>'nullable|string|max:80','evidenceReference'=>'required|string|min:5|max:300','evidence'=>'required|string|min:10|max:1000','confirmVerified'=>'required|accepted']);
  $issuedAt=\Carbon\CarbonImmutable::parse($data['issuedAt'])->setTimezone('Asia/Manila');
  if(!empty($data['responsibleStaffId']))abort_unless(DB::table('staff_users')->where('id',$data['responsibleStaffId'])->exists(),422,'The responsible staff member was not found.');
  DB::transaction(function()use($actor,$data,$id,$issuedAt){
   $row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   $record=json_decode(Crypt::decryptString($row->payload),true);
   abort_unless(($record['status']??'')==='Completed'&&!empty($record['service']),422,'Only completed service records have a document to reconcile.');
   if(ServicePrivacy::confidential($record['service']))abort_unless(CaseAccess::canView($actor,$id),403,'Active confidential access is required.');
   abort_if(($record['requestStatus']??null)==='Declined',409,'A disapproved request has no document to issue. Its written disapproval ends processing time.');
   abort_unless(DocumentOutput::allowsPhysical(DocumentOutput::of($record)),409,'This service does not provide a physical copy.');
   abort_if(($record['deliveryFormat']??null)==='digital',409,'The visitor chose a soft copy. Its recorded sending time is the issuance.');
   abort_unless(in_array($record['pickupStatus']??null,['Ready','Claimed'],true),409,'Only a prepared or released physical document can have a historical issuance reconciled.');
   abort_if(!empty($record['documentIssuedAt']),409,'The official issuance of this document is already recorded and cannot be replaced.');
   $queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();abort_unless($queue,409,'The original visit is unavailable.');
   $original=QueueData::read($queue->portal_payload);abort_if(!empty($original['documentIssuedAt']),409,'The official issuance of this document is already recorded and cannot be replaced.');
   $registered=$original['createdAt']??null;
   if(is_string($registered)&&$registered!=='')abort_if($issuedAt->lt(\Carbon\CarbonImmutable::parse($registered)),422,'The issuance cannot be earlier than the visit registration.');
   $released=$record['documentReleasedAt']??$original['documentReleasedAt']??null;
   if(is_string($released)&&$released!=='')abort_if($issuedAt->gt(\Carbon\CarbonImmutable::parse($released)),422,'The issuance cannot be later than the recorded release to the client.');
   $entry=['issuedAt'=>$issuedAt->toIso8601String(),'responsibleStaff'=>trim($data['responsibleStaffName']),'responsibleStaffId'=>$data['responsibleStaffId']??null,'evidenceReference'=>trim($data['evidenceReference']),'evidence'=>trim($data['evidence']),'recordedById'=>$actor->id,'recordedBy'=>$actor->full_name,'recordedAt'=>now()->toIso8601String()];
   foreach(['record','original'] as $target){${$target}['documentIssuedAt']=$entry['issuedAt'];${$target}['documentIssuedBy']=$entry['responsibleStaffId'];${$target}['documentIssuedByName']=$entry['responsibleStaff'];${$target}['documentIssuanceSource']='historical_reconciliation';${$target}['documentIssuanceReconciliation']=$entry;}
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);
   DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>QueueData::write($original)]);
   SystemAudit::record($actor,'Transactions','Reconciled historical document issuance',$record['code']??$id,[['field'=>'Official issuance','from'=>'Not recorded','to'=>$entry['issuedAt']],['field'=>'Issued by','from'=>'','to'=>$entry['responsibleStaff']],['field'=>'Evidence','from'=>'','to'=>$entry['evidenceReference'].' — '.$entry['evidence']]]);
  });
  return response()->json(['saved'=>true]);
 }
 public function join(Request $r,string $visitId) {
  return DB::transaction(function()use($r,$visitId){
   $row=DB::table('queues')->where('visit_id',strtoupper($visitId))->lockForUpdate()->first();abort_unless($row,404,'Visit not found.');
   $original=QueueData::read($row->portal_payload);VisitorAccess::requireEmail($r,$original['email']??'');
   abort_if(($original['deliveryFormat']??null)==='digital',409,'You selected a soft copy. Contact OSS if you need to change your choice.');
   abort_unless(($original['pickupStatus']??'')==='Ready',409,'This document is not ready for pickup.');
   abort_if(($original['requestStatus']??null)==='Declined',409,'Document pickup is not available for this request.');
   abort_unless(DocumentOutput::allowsPhysical(DocumentOutput::of($original)),409,'A hard copy is not offered for this service.');
   if(!empty($original['pickupQueueId'])){$existing=DB::table('queues')->where('id',$original['pickupQueueId'])->first();$scheduled=$existing&&$existing->status==='Unfinished'&&DB::table('shared_appointments')->where('queue_id',$existing->id)->whereIn('status',['Requested','Booked'])->exists();if($existing&&(in_array($existing->status,['Waiting','Called','Serving','Skipped'])||$scheduled))return response()->json(['queue'=>\App\Support\ApplicantResponse::queue(QueueData::read($existing->portal_payload))]);}
   \App\Support\Availability::requireOpen();
   $input=array_intersect_key($original,array_flip(['visitorType','serviceKey','serviceLabel','name','idNumber','idType','guestClass','contact','email','isSenior','isPWD']));
   $new=Request::create('/api/visits','POST',$input);$new->headers->set('X-Visitor-Token',$r->header('X-Visitor-Token',''));$new->headers->set('Accept','application/json');
   $new->attributes->set('document_pickup',true);
   $response=app(QueueController::class)->create($new);$payload=$response->getData(true);
   abort_if($payload['existing']??false,409,'You already have an active walk-in visit. Finish or cancel it before joining the pickup queue.');
   $queue=$payload['queue'];
   $queue['pickupOfVisitId']=$original['visitId'];$queue['pickupTransactionId']=$original['transactionId']??DB::table('shared_transactions')->where('queue_id',$row->id)->value('id');
   abort_unless($queue['pickupTransactionId'],409,'The original transaction could not be found.');
   if(config('services.appointment_lifecycle_integration',false)){
    $recordRow=DB::table('shared_transactions')->where('id',$queue['pickupTransactionId'])->lockForUpdate()->first();abort_unless($recordRow,409,'The original transaction could not be found.');$record=json_decode(Crypt::decryptString($recordRow->payload),true);
    abort_unless(($record['requestStatus']??null)==='For Release'&&($original['requestStatus']??null)==='For Release',409,'The service request is not ready for release.');
    $queue['assignmentKey']=$record['assignmentKey']??(!empty($record['appointmentId'])?'appointment:'.$record['appointmentId']:'queue:'.$row->id);$queue['requestStatus']=$record['requestStatus']??null;$queue['artaSnapshot']=$record['artaSnapshot']??null;$queue['receivedAt']=$record['receivedAt']??null;
    $lifecycle=DB::table('transaction_lifecycles')->where('assignment_key',$queue['assignmentKey'])->lockForUpdate()->first();if($lifecycle)abort_unless($lifecycle->status==='For Release',409,'The transaction status changed. Refresh and try again.');
   }
   $queue['serviceLabel']='Document pickup · '.($queue['serviceLabel']??'Good Moral Certificate');
   DB::table('queues')->where('id',$queue['id'])->update(['service_label_text'=>$queue['serviceLabel'],'portal_payload'=>QueueData::write($queue)]);
   $original['pickupQueueId']=$queue['id'];DB::table('queues')->where('id',$row->id)->update(['portal_payload'=>QueueData::write($original)]);
   return response()->json(['queue'=>\App\Support\ApplicantResponse::queue($queue),'visitToken'=>$payload['visitToken']],201);
  });
 }
}
