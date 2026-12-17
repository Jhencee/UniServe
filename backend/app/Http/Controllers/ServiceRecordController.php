<?php
namespace App\Http\Controllers;
use App\Support\StaffAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt};
class ServiceRecordController extends Controller {
 public function recordArtaEvidence(Request $r,string $id){
  $actor=StaffAuth::user($r,'ADMIN');
  $d=$r->validate(['kind'=>'required|in:requirements,payment,acceptance','eventAt'=>'required|date|before_or_equal:now','evidence'=>'required|string|min:10|max:1000','revision'=>'required|integer|min:0']);
  $evidence=trim($d['evidence']);abort_if(mb_strlen($evidence)<10,422,'Provide a specific evidence reference.');
  DB::transaction(function()use($actor,$d,$evidence,$id){
   $row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404,'Service record not found.');$t=json_decode(Crypt::decryptString($row->payload),true);
   if(\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_payload')){
    abort(409,'Use the transaction receipt evidence action.');
   }
   if(\App\Support\ServicePrivacy::confidential($t['service']??''))abort_unless(\App\Support\CaseAccess::canEdit($actor,$id),403,'Confidential edit access is required.');
   abort_unless((int)($t['artaEvidenceRevision']??0)===$d['revision'],409,'Evidence changed. Refresh before saving.');
   $eventAt=\Carbon\CarbonImmutable::parse($d['eventAt']);if(!empty($t['receivedAt'])){$submitted=\Carbon\CarbonImmutable::parse($t['receivedAt']);abort_if($eventAt->lessThan($submitted->startOfMinute()),422,'The receipt time cannot be earlier than when the request was submitted ('.$submitted->setTimezone('Asia/Manila')->format('M j, Y · g:i A').'). Enter that time or later.');if($eventAt->lessThan($submitted))$eventAt=$submitted;}
   abort_unless(!empty($t['service']),409,'The applicable service needs review.');$snapshot=$t['artaSnapshot']??null;abort_if(is_array($snapshot)&&($snapshot['serviceKey']??null)!==($t['service']??null),409,'The applicable service configuration needs review.');
   if($d['kind']==='payment')abort_unless(($snapshot['paymentRequirement']??'unverified')==='required',409,'Payment evidence requires a verified payment requirement in this transaction snapshot.');
   $requirements=$t['requirementsSnapshot']??null;abort_unless(is_array($requirements)&&($requirements['serviceKey']??null)===($t['service']??null)&&is_array($requirements['requirements']??null),409,'The captured service requirements need review.');
   if($d['kind']==='acceptance')abort_unless(count($requirements['requirements'])===0,409,'Record this acceptance only when the captured checklist is empty.');
   if($d['kind']==='requirements')abort_unless(count($requirements['requirements'])>0,409,'For a service with no listed documents, record the explicit service acceptance event.');
   $transferRevision=(int)($t['transferRevision']??0);
   foreach($t['artaEvidenceHistory']??[] as $entry)abort_if(($entry['kind']??null)===$d['kind']&&($entry['transferRevision']??0)===$transferRevision,409,'Evidence is already recorded for this service period.');
   $t['artaEvidenceHistory'][]=['kind'=>$d['kind'],'eventAt'=>$eventAt->toIso8601String(),'evidence'=>$evidence,'recordedAt'=>now()->toIso8601String(),'recordedBy'=>$actor->id,'serviceKey'=>$t['service'],'transferRevision'=>$transferRevision];$t['artaEvidenceRevision']=$d['revision']+1;
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);
   $action=match($d['kind']){'payment'=>'Recorded payment evidence','acceptance'=>'Recorded acceptance for a service with no documentary requirements',default=>'Recorded complete requirements receipt'};
   \App\Support\SystemAudit::record($actor,'Transactions',$action,$t['visitId']??$t['code']??$id,[['field'=>'Event time','from'=>'','to'=>$eventAt->toIso8601String()]]);
  });
  return response()->json(['saved'=>true]);
 }
 public static function requestStatus(array $record): ?string {
  $status=$record['requestStatus']??null;
  if($status!==null&&$status!=='Resolved')return $status;
  return match($record['pickupStatus']??null){'Claimed'=>'Released','Ready'=>'For Release',default=>null};
 }
 public function requestStatusUpdate(Request $r,string $id){
  $actor=StaffAuth::user($r,'ADMIN');
  $integrated=(bool)config('services.appointment_lifecycle_integration',false);
  $statuses=$integrated?'Under Review,Awaiting Compliance,Awaiting Requirements,In Progress,Approved,For Release,Ready for Release,Completed,Declined,Disapproved,Cancelled':'Under Review,Awaiting Compliance,In Progress,Completed';
  $d=$r->validate(['status'=>'required|in:'.$statuses,'reason'=>'nullable|string|max:1000','revision'=>'required|integer|min:0','fulfillmentConfirmed'=>'sometimes|boolean','supervisorId'=>'required_if:status,Declined,Disapproved|string|max:80','supervisorApprovalReference'=>'required_if:status,Declined,Disapproved|string|min:8|max:500']);
  DB::transaction(function()use($actor,$d,$id,$integrated){
   // Lock the visit before its linked transaction, matching queue completion's
   // lock order and allowing fulfillment evidence to be checked atomically.
   $identity=DB::table('shared_transactions')->where('id',$id)->first();abort_unless($identity,404);
   $queue=$identity->queue_id?DB::table('queues')->where('id',$identity->queue_id)->lockForUpdate()->first():null;
   $wasFeedbackEligible=\App\Support\FeedbackRequestNotification::capture($queue);
   $row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   abort_unless($row->queue_id===$identity->queue_id,409,'The linked visit changed. Refresh before saving.');
   $t=json_decode(Crypt::decryptString($row->payload),true);
   if(\App\Support\ServicePrivacy::confidential($t['service']??''))abort_unless(\App\Support\CaseAccess::canEdit($actor,$id),403,'Assigned confidential case edit access is required.');
   abort_unless((int)($t['requestStatusRevision']??0)===$d['revision'],409,'This request changed. Refresh before saving.');
   $old=$integrated?($t['requestStatus']??null):self::requestStatus($t);$historyOld=$t['requestStatus']??$old;
   $next=match($d['status']){'Awaiting Requirements'=>'Awaiting Compliance','Ready for Release'=>'For Release','Disapproved'=>'Declined',default=>$d['status']};
   $supervisorApproval=null;if($next==='Declined')$supervisorApproval=\App\Support\ArtaAuthority::supervisorApproval($actor,$d);
   if(!$integrated)abort_unless($old===null||in_array($old,['Pending','Under Review','Awaiting Compliance','In Progress'],true),409,'This request status is controlled by the completed visit, case or document release workflow.');
   abort_if($next==='Awaiting Compliance'&&mb_strlen(trim($d['reason']??''))<5,422,'Explain what the visitor needs to provide.');
   abort_if($next==='Declined'&&mb_strlen(trim($d['reason']??''))<5,422,'A reason for disapproval is required.');
   $fulfillmentEvidence=null;
   if($next==='Completed'){
    abort_unless((bool)($d['fulfillmentConfirmed']??false),422,'Confirm that the service has been fulfilled.');
    abort_if(($t['deliveryFormat']??null)==='digital'&&empty($t['serviceFulfilledAt']),409,'Record verified soft-copy fulfillment through the digital delivery action before completing this request.');
    abort_unless($queue&&$queue->status==='Completed',409,'Complete the service visit before confirming fulfillment.');
    $queuePayload=\App\Support\QueueData::read($queue->portal_payload);
    $assignmentKey=$t['assignmentKey']??(!empty($t['appointmentId'])?'appointment:'.$t['appointmentId']:'queue:'.$queue->id);
    abort_unless(($queuePayload['assignmentKey']??$assignmentKey)===$assignmentKey&&($queuePayload['serviceKey']??null)===($t['service']??null),409,'The completed visit does not match this service record.');
    $queueCompletedAt=$queuePayload['completedAt']??$queue->completed_at??null;
    try{$queueCompletedAt=$queueCompletedAt?\Carbon\CarbonImmutable::parse($queueCompletedAt,'Asia/Manila'):null;}catch(\Throwable $e){$queueCompletedAt=null;}
    abort_unless($queueCompletedAt&&$queueCompletedAt->lessThanOrEqualTo(now()),409,'The completed visit evidence is unavailable or invalid.');
    $requirements=\App\Support\QueueData::requirements($queuePayload);
    abort_unless($requirements['ready']??false,409,'Verify the applicable service requirements before confirming fulfillment.');
    $fulfillmentEvidence=['source'=>'admin_confirmed_service_fulfillment','queueId'=>$queue->id,'visitCompletedAt'=>$queueCompletedAt->toIso8601String(),'requirementsReady'=>true];
   }
   if($integrated&&$next==='For Release')abort_unless(($t['pickupStatus']??null)==='Ready',409,'The document is not ready for release.');
   abort_if($next==='Completed'&&!empty($t['pickupStatus'])&&$t['pickupStatus']!=='Claimed',409,'Release the document before completing this request.');
   abort_if($next==='Completed'&&!empty($t['caseStatus'])&&!in_array($t['caseStatus'],['Resolved','Closed'],true),409,'Resolve the concern before completing this request.');
   if($integrated){
    $key=$t['assignmentKey']??(!empty($t['appointmentId'])?'appointment:'.$t['appointmentId']:'queue:'.$row->queue_id);
    abort_unless($old!==null,409,'The previous transaction status is unknown and needs review.');
    abort_if($old===$next,409,'The transaction already has this status.');
    if(in_array($next,['Approved','Declined'],true)){$assignment=DB::table('personnel_assignments')->where('id',$key)->lockForUpdate()->first();abort_unless($assignment&&$assignment->staff_id===$actor->id,403,'Only assigned personnel can make this decision.');}
    $reference=$t['visitId']??$t['code']??$id;
    if(str_starts_with($key,'appointment:')){
     $appointment=DB::table('shared_appointments')->where('id',substr($key,12))->lockForUpdate()->first();
     if($appointment){$a=json_decode(Crypt::decryptString($appointment->payload),true);$reference=$a['requestReference']??$a['code']??$appointment->visit_id;abort_unless(($a['assignmentKey']??$key)===$key&&($a['requestStatus']??null)===$old,409,'The appointment request status changed. Refresh and try again.');}
    }
    $lifecycle=\App\Support\TransactionLifecycleService::change($key,$reference,$old,$next,$actor,$d['reason']??null,null,$supervisorApproval);$reference=$lifecycle->reference;
    if(isset($appointment)&&$appointment){$a['requestStatus']=$next;$a['requestStatusReason']=trim($d['reason']??'');$a['requestStatusHistory'][]=['from'=>$old,'to'=>$next,'by'=>$actor->full_name,'at'=>now()->toIso8601String(),'reason'=>$a['requestStatusReason']]+($next==='Declined'?['supervisorApproval'=>$supervisorApproval]:[]);DB::table('shared_appointments')->where('id',$appointment->id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);}
   }
   $t['requestStatus']=$next;$t['requestStatusRevision']=(int)($t['requestStatusRevision']??0)+1;$t['requestStatusReason']=trim($d['reason']??'');
   if($next==='Completed'&&$old!==$next){
    $confirmedAt=now()->toIso8601String();$fulfillmentEvidence+=['confirmedAt'=>$confirmedAt,'confirmedBy'=>$actor->id];
    $t['serviceFulfilledAt']??=$confirmedAt;$t['serviceFulfilledBy']??=$actor->id;
    $t['serviceFulfillmentEvidenceHistory'][]=$fulfillmentEvidence;
   }
   $t['requestStatusHistory'][]=['from'=>$historyOld,'to'=>$next,'by'=>$actor->full_name,'at'=>now()->toIso8601String(),'reason'=>$t['requestStatusReason']]+($next==='Declined'?['supervisorApproval'=>$supervisorApproval]:[]);
   DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);
   if($queue){$q=\App\Support\QueueData::read($queue->portal_payload);if($integrated){abort_unless(($q['assignmentKey']??$key)===$key,409,'The visit transaction identity changed.');abort_if(isset($q['requestStatus'])&&$q['requestStatus']!==$old,409,'The visit request status changed. Refresh and try again.');}$q['requestStatus']=$next;$q['requestStatusReason']=$t['requestStatusReason'];if(isset($t['serviceFulfilledAt'])){$q['serviceFulfilledAt']??=$t['serviceFulfilledAt'];$q['serviceFulfilledBy']??=$t['serviceFulfilledBy']??null;}if($next==='Completed'&&$old!==$next)$q['serviceFulfillmentEvidenceHistory']=$t['serviceFulfillmentEvidenceHistory'];DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>\App\Support\QueueData::write($q)]);}
   if($queue)\App\Support\FeedbackRequestNotification::reevaluate((string)$queue->id,$wasFeedbackEligible);
   if($next==='Declined'&&$old!==$next){$service=DB::table('service_catalog')->where('key',$t['service']??'')->value('label')??($q['serviceLabel']??$t['service']??'Service');\App\Support\VisitProcess::disapprovalNotice($key,$reference,$service,$t['email']??$q['email']??$a['email']??null,$actor,$t['requestStatusReason'],end($t['requestStatusHistory'])['at']);}
   $changes=[['field'=>'Status','from'=>$historyOld,'to'=>$next]];if($next==='Completed'&&$old!==$next)$changes[]=['field'=>'Fulfillment','from'=>'Unconfirmed','to'=>'Confirmed after completed visit and verified requirements'];
   \App\Support\SystemAudit::record($actor,'Transactions','Service request status changed',$t['code']??$id,$changes);
  });return response()->json(['saved'=>true]);
 }
 public function update(Request $r,string $id){
  $u=StaffAuth::user($r,'ADMIN');
  $visitId=DB::transaction(function()use($u,$r,$id){$row=DB::table('shared_transactions')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$t=json_decode(Crypt::decryptString($row->payload),true);
   if(\App\Support\ServicePrivacy::confidential($t['service']))abort_unless(\App\Support\CaseAccess::canEdit($u,$id),403,'Assigned confidential case edit access is required.');
   $d=$r->validate(['escalation'=>'required|in:Normal,For Review,Escalated,Resolved','caseStatus'=>'sometimes|in:Pending,Open,In Progress,Approval,On hold,Resolved,Closed','ownerId'=>'required|string|max:80','dueDate'=>'nullable|date_format:Y-m-d','nextAction'=>'nullable|string|max:500','notes'=>'nullable|string|max:2000','revision'=>'required|integer|min:0']);
   abort_unless(($t['caseRevision']??0)===$d['revision'],409,'This case changed. Refresh before saving.');
   $owner=DB::table('staff_users')->where('id',$d['ownerId'])->where('role','ADMIN')->where('is_active',true)->first();abort_unless($owner,422,'Choose an active Admin as case owner.');
   if(\App\Support\ServicePrivacy::confidential($t['service']))abort_unless(\App\Support\CaseAccess::canEdit($owner,$id),422,'Ask the Super Admin to assign confidential access before changing the case owner.');
   $notes=trim($d['notes']??'');$action=trim($d['nextAction']??'');
   $newStatus=$d['caseStatus']??($t['caseStatus']??match($d['escalation']){'Resolved'=>'Resolved','For Review','Escalated'=>'In Progress',default=>'Open'});
   if(!in_array($newStatus,['Resolved','Closed'],true)){abort_if($action==='',422,'Enter the next action.');abort_if(empty($d['dueDate']),422,'Enter the due date.');}
   abort_if((in_array($newStatus,['Resolved','Closed'],true)||in_array($t['caseStatus']??'',['Resolved','Closed'],true))&&$newStatus!==($t['caseStatus']??'')&&$notes==='',422,'Resolution, closure or reopening requires notes.');
   $t['caseHistory'][]=['at'=>now()->toIso8601String(),'by'=>$u->full_name,'from'=>$t['escalation']??'Normal','to'=>$d['escalation'],'ownerName'=>$owner->full_name,'dueDate'=>$d['dueDate']??null,'nextAction'=>$action,'notes'=>$notes];
   $t['caseOwnerId']=$owner->id;$t['caseOwnerName']=$owner->full_name;$t['caseDueDate']=$d['dueDate']??null;$t['caseNextAction']=$action;$t['caseNotes']=$notes;$t['caseRevision']=($t['caseRevision']??0)+1;
   $oldStatus=$t['caseStatus']??'Open';$t['caseStatus']=$newStatus;
   if($oldStatus!==$newStatus)\App\Support\SystemAudit::record($u,'Transactions','Case status changed',$t['code']??$id,[['field'=>'Status','from'=>$oldStatus,'to'=>$newStatus]]);
   $queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();$wasFeedbackEligible=\App\Support\FeedbackRequestNotification::capture($queue);if($queue){$q=\App\Support\QueueData::read($queue->portal_payload);$q['caseStatus']=$t['caseStatus'];DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>\App\Support\QueueData::write($q)]);\App\Support\FeedbackRequestNotification::reevaluate((string)$queue->id,$wasFeedbackEligible);}
   $beforeEscalation=$t['escalation']??'Normal';$t['escalation']=$d['escalation']==='Normal'?null:$d['escalation'];$t['escalatedBy']=$u->full_name;$t['updatedAt']=now()->toIso8601String();DB::table('shared_transactions')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);\App\Support\SystemAudit::record($u,'Transactions','Updated record escalation',$t['code']??$id,[['field'=>'Escalation','from'=>$beforeEscalation,'to'=>$d['escalation']]]);
   return $t['visitId']??null;
  });return response()->json(['saved'=>true,'visitId'=>$visitId]);
 }
 public function index(Request $r){$u=StaffAuth::user($r,'ADMIN');
  $transactions=DB::table('shared_transactions')->get()->map(fn($row)=>json_decode(Crypt::decryptString($row->payload),true));
  $pickupEmails=DB::table('notification_outbox')->where('kind','document-ready')->orderBy('id')->get(['visit_id','status','last_error'])->keyBy('visit_id');
  $restricted=[];
  $transactions=$transactions->map(function($t)use($u,&$restricted,$pickupEmails){
   $t['requestStatus']=self::requestStatus($t);
   $t['transactionStatus']=\App\Support\TransactionStatus::label($t['requestStatus']);
   if(!empty($t['queueId'])&&!empty($t['assignmentKey'])&&!empty($t['requirementsSnapshot'])&&(int)($t['transferRevision']??0)===0){
    $queueRow=DB::table('queues')->where('id',$t['queueId'])->first();$q=$queueRow?\App\Support\QueueData::read($queueRow->portal_payload):[];
    if(($q['requirementsSnapshot']??null)===$t['requirementsSnapshot']&&($q['assignmentKey']??null)===($t['assignmentKey']??null)&&(int)($q['transferRevision']??0)===0){
     $attachments=[];$key=$t['assignmentKey']??'';$appointmentId=str_starts_with($key,'appointment:')?substr($key,12):($q['appointmentId']??null);
     if($appointmentId){$row=DB::table('shared_appointments')->where('id',$appointmentId)->first();if($row&&$row->service_key===($t['service']??null)){$a=json_decode(Crypt::decryptString($row->payload),true);if(($a['assignmentKey']??null)===$key)$attachments=$a['attachments']??[];}}
     $t['derivedRequirementsReceivedAt']=\App\Support\ServiceRequirements::completeReceipt($t['requirementsSnapshot'],$t['service']??'', $q['requirementChecks']??[], $attachments);
    }
   }
   $confidential=\App\Support\ServicePrivacy::confidential($t['service']);
   $t['permissions']=['editCase'=>!$confidential||\App\Support\CaseAccess::canEdit($u,$t['id'])];
   if(!empty($t['pickupStatus']) && !empty($t['visitId'])){$notice=$pickupEmails->get($t['visitId']);if($notice)$t['pickupEmailStatus']=$notice->status==='pending'&&$notice->last_error?'retrying':$notice->status;}
   if(!$confidential)return $t;
   if(\App\Support\CaseAccess::canView($u,$t['id'])){
    $t['confidentialRecordAuthorized']=true;
    if(\Illuminate\Support\Facades\Cache::add('audit-case-view:'.$u->id.':'.$t['id'],true,300))\App\Support\SystemAudit::record($u,'Confidential','Confidential record viewed',$t['code']??$t['id']);
    $files=\App\Support\ConfidentialFileAccess::resolve('transaction',(string)$t['id'],'');
    foreach($t['attachments']??[] as $index=>&$file){unset($file['dataUrl']);$meta=$files?\App\Support\ConfidentialFileAccess::findFile($files,'attachment:'.$index):null;if($meta){$file['confidentialFile']=true;$file['confidentialFileId']=$meta['fileId'];}}
    unset($file,$t['documentVersions']);
    return $t;
   }
   $restricted[]=$t['visitId'];
   return array_intersect_key($t,array_flip(['id','code','service','status','requestStatus','transactionStatus','caseStatus','pickupStatus','createdAt','completedAt','waitingTimeMin','serviceTimeMin','totalTimeMin','shared']))+['name'=>'Restricted record','type'=>'','attachments'=>[],'restricted'=>true];
  });
  $transactions=$transactions->map(function($t){
   if(!empty($t['restricted'])||empty($t['pickupStatus'])||empty($t['queueId']))return $t;
   $first=DB::table('queues')->where('id',$t['queueId'])->first();if(!$first||!$first->portal_payload)return $t;
   $original=\App\Support\QueueData::read($first->portal_payload);
   $project=static function($row,$queue){$result=array_intersect_key($queue,array_flip(['visitId','number','checkedInAt','calledAt','servingAt','completedAt']));$result['status']=$row->status;if(empty($result['completedAt'])&&!empty($row->completed_at))$result['completedAt']=\Illuminate\Support\Carbon::parse($row->completed_at,'UTC')->toIso8601String();return $result;};
   $t['firstVisit']=$project($first,$original);
   $pickupRow=!empty($original['pickupQueueId'])?DB::table('queues')->where('id',$original['pickupQueueId'])->first():null;
   $pickup=$pickupRow&&$pickupRow->portal_payload?\App\Support\QueueData::read($pickupRow->portal_payload):[];
   if($pickupRow&&($pickup['pickupTransactionId']??null)===($t['id']??null)&&($pickup['pickupOfVisitId']??null)===($original['visitId']??null))$t['pickupVisit']=$project($pickupRow,$pickup);
   return $t;
  });
  $visitorRows=DB::table('shared_visitor_log')->get();
  $queueIds=$visitorRows->pluck('queue_id')->filter()->unique()->values();
  $visitorQueues=collect();$visitorTransactions=collect();
  foreach($queueIds->chunk(500) as $ids){
   foreach(DB::table('queues')->whereIn('id',$ids->all())->get() as $queue)$visitorQueues->put($queue->id,$queue);
   foreach(DB::table('shared_transactions')->whereIn('queue_id',$ids->all())->get() as $transaction)if(!$visitorTransactions->has($transaction->queue_id))$visitorTransactions->put($transaction->queue_id,$transaction);
  }
  return response()->json(['lifecycleIntegration'=>(bool)config('services.appointment_lifecycle_integration',false),'digitalDeliveryAvailable'=>\App\Http\Controllers\PickupController::digitalDeliveryAvailable(),'transactions'=>$transactions,'visitorLog'=>$visitorRows->map(function($row)use($restricted,$u,$visitorQueues,$visitorTransactions){$l=json_decode(Crypt::decryptString($row->payload),true);$queue=$visitorQueues->get($row->queue_id);$data=$queue?\App\Support\QueueData::read($queue->portal_payload):[];if(!empty($data['checkedInAt']))$l['timeIn']=$data['checkedInAt'];$masked=$queue?\App\Support\QueueData::forStaff($data,$u):null;if(in_array($l['visitId'],$restricted)||($masked['restricted']??false))$l=array_intersect_key($l,array_flip(['id','timeIn','timeOut','shared']))+['name'=>'Restricted record','type'=>'','restricted'=>true];$transaction=$visitorTransactions->get($row->queue_id);if($transaction){$t=json_decode(Crypt::decryptString($transaction->payload),true);if(\App\Support\ServicePrivacy::confidential($t['service']))$l['confidentialCaseId']=$transaction->id;}return $l;})]);
 }
}
