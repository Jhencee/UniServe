<?php
namespace App\Support;
use Illuminate\Support\Facades\{DB,Crypt,Schema};
class ServiceOutcome {
 /** $sessionStatus: the queue status before this update, when saved from an active queue session. */
 /**
  * Approve and Disapprove belong to the request's assigned personnel. The Admin serving the visit at the counter
  * accepts an unassigned request on completion, exactly as they could from Transactions (Admins may accept only for
  * themselves); a request assigned to someone else stays theirs to decide.
  */
 private static function decisionAssignment(string $key,array $q,object $actor,?string $sessionStatus): void {
  DB::table('personnel_assignments')->insertOrIgnore(['id'=>$key,'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
  $assignment=DB::table('personnel_assignments')->where('id',$key)->lockForUpdate()->first();
  if($assignment->staff_id===$actor->id)return;
  abort_if($assignment->staff_id,403,'Only '.($assignment->staff_name?:'the assigned personnel').', the assigned personnel for this request, can approve or disapprove it. Choose another outcome or ask them to decide.');
  $serving=$sessionStatus==='Serving'&&($actor->role??null)==='ADMIN';
  abort_unless($serving,403,'Accept this request from Transactions before approving or disapproving it.');
  if(ServicePrivacy::confidential($q['serviceKey']??''))abort_unless((bool)($actor->confidential_access??false),403,'Confidential access is required to decide this request.');
  $history=json_decode($assignment->history??'[]',true)?:[];
  $history[]=['at'=>now()->toIso8601String(),'assignedId'=>$actor->id,'assignedName'=>$actor->full_name,'assignedById'=>$actor->id,'assignedBy'=>$actor->full_name,'previousId'=>null,'previousName'=>null,'reason'=>'Accepted while serving the visit at the counter'];
  DB::table('personnel_assignments')->where('id',$key)->update(['staff_id'=>$actor->id,'staff_name'=>$actor->full_name,'revision'=>(int)$assignment->revision+1,'history'=>json_encode($history),'updated_at'=>now()]);
  SystemAudit::record($actor,'Transactions','Personnel assigned',$q['visitId']??$key,[['field'=>'Assigned personnel','from'=>'','to'=>$actor->full_name],['field'=>'Reason','from'=>'','to'=>'Accepted while serving the visit at the counter']]);
 }
 public static function save(array &$q,object $actor,?array $outcome=null,?string $sessionStatus=null): void {
  if(!Schema::hasTable('shared_transactions')){abort_if($outcome!==null,503,'Service records are unavailable.');return;}
  if($outcome!==null){
   abort_unless(config('services.appointment_lifecycle_integration',false)&&DB::transactionLevel()>0,503,'Service outcomes are not available yet.');
   $key=$q['assignmentKey']??(!empty($q['appointmentId'])?'appointment:'.$q['appointmentId']:'queue:'.$q['id']);
   $openSession=$sessionStatus!==null&&CaseAccess::openQueueSession(['status'=>$sessionStatus]+$q);
   if(ServicePrivacy::confidential($q['serviceKey']??''))abort_unless($openSession||CaseAccess::canEdit($actor,CaseAccess::queueCaseId($q)),403,'Assigned Admin and active confidential access are required.');
   $old=$q['requestStatus']??null;abort_unless($old!==null,409,'The previous transaction status is unknown and needs review.');
   $next=match($outcome['status']){'Awaiting Requirements'=>'Awaiting Compliance','Ready for Release'=>'For Release','Disapproved'=>'Declined',default=>$outcome['status']};$reason=trim($outcome['reason']??'');
   if(in_array($next,['Approved','Declined'],true))self::decisionAssignment($key,$q,$actor,$sessionStatus);
   if(in_array($next,['Declined','Awaiting Compliance'],true))abort_if(mb_strlen($reason)<5,422,'A reason of at least 5 characters is required.');
   $supervisorApproval=$next==='Declined'?ArtaAuthority::supervisorApproval($actor,$outcome):null;
   if($next==='Completed'){
    abort_unless($outcome['fulfillmentConfirmed']??false,422,'Confirm that the service has been fulfilled.');
    abort_if((($t['deliveryFormat']??$q['deliveryFormat']??null)==='digital')&&empty($t['serviceFulfilledAt']),409,'Record verified soft-copy fulfillment through the digital delivery action before completing this request.');
    abort_if(!empty($q['documentPreparation'])||(!empty($q['pickupStatus'])&&$q['pickupStatus']!=='Claimed'),409,'Release the document before completing this request.');
    abort_if(!empty($q['caseStatus'])&&!in_array($q['caseStatus'],['Resolved','Closed'],true),409,'Resolve the concern before completing this request.');
   }
   $record=DB::table('shared_transactions')->where('queue_id',$q['id'])->lockForUpdate()->first();
   $t=[];
   if($record){$t=json_decode(Crypt::decryptString($record->payload),true);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===$old,409,'The service record changed. Refresh and try again.');}
   if($next==='Completed'){
    abort_unless(($q['status']??null)==='Completed',409,'Complete the visit before confirming service fulfillment.');
    $visitCompletedAt=$q['completedAt']??null;
    try{$visitCompletedAt=$visitCompletedAt?\Carbon\CarbonImmutable::parse($visitCompletedAt,'Asia/Manila'):null;}catch(\Throwable $e){$visitCompletedAt=null;}
    abort_unless($visitCompletedAt&&$visitCompletedAt->lessThanOrEqualTo(now()),409,'The completed visit evidence is unavailable or invalid.');
    $requirements=QueueData::requirements($q);
    abort_unless($requirements['ready']??false,409,'Verify the applicable service requirements before confirming fulfillment.');
    abort_if(!empty($t['pickupStatus'])&&$t['pickupStatus']!=='Claimed',409,'Release the document before completing this request.');
    $caseStatus=$t['caseStatus']??$q['caseStatus']??null;
    abort_if((!empty($caseStatus)&&!in_array($caseStatus,['Resolved','Closed'],true))||(!$caseStatus&&in_array($q['serviceKey']??'',['incident_report','concern'],true)),409,'Resolve the concern before completing this request.');
   }
   if($next==='For Release')abort_unless(($t['pickupStatus']??$q['pickupStatus']??null)==='Ready',409,'The document is not ready for release.');
   $reference=$q['visitId']??$q['id'];$appointment=null;
   if(str_starts_with($key,'appointment:')){
    $appointment=DB::table('shared_appointments')->where('id',substr($key,12))->lockForUpdate()->first();
    if($appointment){$a=json_decode(Crypt::decryptString($appointment->payload),true);abort_unless(($a['assignmentKey']??$key)===$key&&($a['requestStatus']??null)===$old,409,'The appointment request status changed. Refresh and try again.');$reference=$a['requestReference']??$a['code']??$appointment->visit_id;}
   }
   $lifecycle=TransactionLifecycleService::change($key,$reference,$old,$next,$actor,$reason,null,$supervisorApproval);$reference=$lifecycle->reference;
   if($old!==$next){
    $entry=['from'=>$old,'to'=>$next,'by'=>$actor->full_name,'at'=>now()->toIso8601String(),'reason'=>$reason]+($supervisorApproval?['supervisorApproval'=>$supervisorApproval]:[]);
    // The visit keeps its own status history, so a decision made before the service record exists is not lost.
    $q['requestStatusHistory'][]=$entry;
    if($next==='Completed'){$evidence=['source'=>'admin_confirmed_service_fulfillment','queueId'=>$q['id'],'visitCompletedAt'=>$visitCompletedAt->toIso8601String(),'confirmedAt'=>$entry['at'],'confirmedBy'=>$actor->id,'requirementsReady'=>true];$q['serviceFulfilledAt']??=$entry['at'];$q['serviceFulfilledBy']??=$actor->id;$q['serviceFulfillmentEvidenceHistory'][]=$evidence;if($record){$t['serviceFulfilledAt']??=$q['serviceFulfilledAt'];$t['serviceFulfilledBy']??=$q['serviceFulfilledBy'];$t['serviceFulfillmentEvidenceHistory'][]=$evidence;}}
    if($record){$t['requestStatus']=$next;$t['requestStatusReason']=$reason;$t['requestStatusRevision']=(int)($t['requestStatusRevision']??0)+1;$t['requestStatusHistory'][]=$entry;DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}
    if($appointment){$a['requestStatus']=$next;$a['requestStatusReason']=$reason;$a['requestStatusHistory'][]=$entry;DB::table('shared_appointments')->where('id',$appointment->id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);}
    if($next==='Declined')VisitProcess::disapprovalNotice($key,$reference,$q['serviceLabel']??$q['serviceKey']??'Service',$q['email']??null,$actor,$reason,$entry['at']);
   }
   $q['requestStatus']=$next;if($old!==$next)$q['requestStatusReason']=$reason;
  }
  if(in_array($q['status'],['Serving','Completed','Cancelled'])||($q['status']==='Waiting'&&($q['source']??'')==='Appointment')){
   $row=DB::table('shared_visitor_log')->where('queue_id',$q['id'])->first();
   if($q['status']==='Cancelled'&&!$row)return;
   $log=$row?json_decode(Crypt::decryptString($row->payload),true):['id'=>'L'.bin2hex(random_bytes(8)),'visitId'=>$q['visitId'],'name'=>$q['name'],'type'=>$q['visitorType'],'guestClass'=>$q['guestClass']??'','idNumber'=>$q['idNumber']??'','idType'=>$q['idType']??'','contact'=>$q['contact']??'','email'=>$q['email']??'','source'=>$q['source'],'purpose'=>$q['serviceLabel'],'timeIn'=>$q['checkedInAt']??$q['servingAt']??now()->toIso8601String(),'timeOut'=>null,'shared'=>true];
   $log['guestClass']=$q['guestClass']??($log['guestClass']??'');
   if(!empty($log['timeOut'])&&in_array($q['status'],['Waiting','Serving'])){$log['timeIn']=$q['checkedInAt']??$q['servingAt']??now()->toIso8601String();$log['timeOut']=null;}
   $log['serviceHistory']=$q['serviceHistory']??[];
   $log['purpose']=$q['serviceLabel'];$log['outcome']=$q['status'];
   if(in_array($q['status'],['Completed','Cancelled']))$log['timeOut']=$q['completedAt']??now()->toIso8601String();
   DB::table('shared_visitor_log')->updateOrInsert(['queue_id'=>$q['id']],['id'=>$log['id'],'payload'=>Crypt::encryptString(json_encode($log)),'created_at'=>$row->created_at??now(),'updated_at'=>now()]);
  }
  if($q['status']==='Completed' && empty($q['pickupTransactionId'])){
   $existing=DB::table('shared_transactions')->where('queue_id',$q['id'])->first();
   $txn=$existing?json_decode(Crypt::decryptString($existing->payload),true):['id'=>'T'.bin2hex(random_bytes(8)),'code'=>TransactionCode::fromDatabase()->next(),'name'=>$q['name'],'type'=>$q['visitorType'],'guestClass'=>$q['guestClass']??'','service'=>$q['serviceKey'],'email'=>$q['email']??'','idNumber'=>$q['idNumber']??'','idType'=>$q['idType']??'','status'=>'Completed','queueId'=>$q['id'],'visitId'=>$q['visitId'],'appointmentId'=>$q['appointmentId']??null,'queueNumber'=>$q['number']??null,'entryMethod'=>$q['source'],'servedBy'=>$actor->full_name,'createdAt'=>$q['createdAt'],'completedAt'=>$q['completedAt']??now()->toIso8601String(),'shared'=>true];
   if(!isset($txn['guestClass']))$txn['guestClass']=$q['guestClass']??'';
   if(!$existing&&!isset($txn['requestStatusHistory']))$txn['requestStatusHistory']=$q['requestStatusHistory']??[];
   if(!$existing){$txn['assignmentKey']=$q['assignmentKey']??(!empty($q['appointmentId'])?'appointment:'.$q['appointmentId']:'queue:'.$q['id']);$txn['artaSnapshot']=$q['artaSnapshot']??null;$txn['documentOutputSnapshot']=$q['documentOutputSnapshot']??null;$txn['receivedAt']=$q['receivedAt']??$q['createdAt'];$txn['requirementsVerification']=array_merge(QueueData::requirements($q),$q['requirementsVerification']??[]);foreach(['requirementChecks','requirementsHistory','requirementsVerificationHistory','serviceFulfilledAt','serviceFulfilledBy'] as $field)if(array_key_exists($field,$q))$txn[$field]=$q[$field];}
   if(!$existing)$txn['requirementsSnapshot']=$q['requirementsSnapshot']??null;
   $txn['serviceHistory']=$q['serviceHistory']??[];$txn['artaTransferHistory']=$existing?($txn['artaTransferHistory']??$q['artaTransferHistory']??[]):($q['artaTransferHistory']??[]);$txn['transferRevision']=$q['transferRevision']??0;
   abort_if(!$existing&&!empty($q['documentPreparation'])&&!DocumentOutput::allowsPreparation(DocumentOutput::of($q)),409,'This service does not produce a document.');
   abort_if(!$existing&&!empty($q['documentPreparation'])&&($q['requestStatus']??null)==='Declined',409,'Document preparation and release are not available for a disapproved service request.');
   if(!$existing && !empty($q['documentPreparation'])){$txn['pickupStatus']='Preparing';$txn['pickupUpdatedAt']=now()->toIso8601String();$q['pickupStatus']='Preparing';}
   unset($q['documentPreparation']);
   $txn['caseStatus']??=in_array($q['serviceKey'],['incident_report','concern'])?'Open':null;$q['caseStatus']=$txn['caseStatus'];
   if(config('services.appointment_lifecycle_integration',false)){
    if($existing&&isset($txn['requestStatus'],$q['requestStatus']))abort_unless($txn['requestStatus']===$q['requestStatus'],409,'The service record changed. Refresh and try again.');
    if(!$existing&&array_key_exists('requestStatus',$q))$txn['requestStatus']=$q['requestStatus'];
   }else{if(!isset($txn['requestStatus'])&&isset($q['requestStatus']))$txn['requestStatus']=$q['requestStatus'];if(isset($txn['requestStatus']))$q['requestStatus']=$txn['requestStatus'];}
   if($txn['caseStatus']){$txn['caseOwnerId']??=$actor->id;$txn['caseOwnerName']??=$actor->full_name;$txn['caseDueDate']??=now('Asia/Manila')->addDays(3)->toDateString();$txn['caseNextAction']??='Review the concern and contact the visitor';}
   $elapsed=static function($a,$b){if(!$a||!$b)return null;$start=strtotime($a);$end=strtotime($b);return $start!==false&&$end!==false&&$end>=$start?($end-$start)/60:null;};$txn['waitingTimeMin']=$elapsed($q['checkedInAt']??null,$q['servingAt']??null);$txn['serviceTimeMin']=$elapsed($q['servingAt']??null,$q['completedAt']??null);$txn['totalTimeMin']=$elapsed($q['checkedInAt']??null,$q['completedAt']??null);
   DB::table('shared_transactions')->updateOrInsert(['queue_id'=>$q['id']],['id'=>$txn['id'],'payload'=>Crypt::encryptString(json_encode($txn)),'created_at'=>$existing->created_at??now(),'updated_at'=>now()]);$q['transactionId']=$txn['id'];
   if(!empty($q['appointmentId'])){
    $appointment=DB::table('shared_appointments')->where('id',$q['appointmentId'])->first();
    if($appointment){$txn['attachments']=\App\Http\Controllers\AppointmentController::present($appointment)['attachments']??[];DB::table('shared_transactions')->where('id',$txn['id'])->update(['payload'=>Crypt::encryptString(json_encode($txn))]);}
   }
   if(\App\Support\ServicePrivacy::confidential($txn['service'])) {
    $source=!empty($q['appointmentId'])?'appointment:'.$q['appointmentId']:'queue:'.$q['id'];
    $assigned=DB::table('confidential_cases')->where('id',$source)->value('assigned_admin_id');
    DB::table('confidential_cases')->insertOrIgnore(['id'=>$txn['id'],'code'=>$txn['code'],'assigned_admin_id'=>$assigned,'created_at'=>now(),'updated_at'=>now()]);
   }
   if(!empty($q['appointmentId']))DB::table('shared_appointments')->where('id',$q['appointmentId'])->update(['status'=>'Completed','updated_at'=>now()]);
  }
 }
}
