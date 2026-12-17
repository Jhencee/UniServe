<?php
namespace App\Http\Controllers;
use App\Support\{StaffAuth,CaseAccess,ServicePrivacy,QueueData,SystemAudit};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt};

class PersonnelAssignmentController extends Controller {
 private function subject(string $kind,string $id,bool $lock=false,?object $preloaded=null,?array $serviceLabels=null): array {
  if($kind==='appointment'){
   $query=DB::table('shared_appointments')->where('id',$id);$row=$preloaded??($lock?$query->lockForUpdate():$query)->first();abort_unless($row,404);
   $data=json_decode(Crypt::decryptString($row->payload),true);
   return ['key'=>$data['assignmentKey']??'appointment:'.$row->id,'kind'=>$kind,'id'=>$id,'reference'=>$data['requestReference']??$data['code']??$row->visit_id,'serviceKey'=>$row->service_key,'service'=>$data['service']??$row->service_key,'source'=>'Appointment','status'=>$row->status,'transactionStatus'=>\App\Support\TransactionStatus::label($data['requestStatus']??null),'snapshot'=>$data['artaSnapshot']??null,'data'=>$data,'row'=>$row];
  }
  if($kind==='queue'){
   $query=DB::table('queues')->where('id',$id);$row=$preloaded??($lock?$query->lockForUpdate():$query)->first();abort_unless($row&&$row->portal_payload,404);
   $data=QueueData::read($row->portal_payload);
   $key=$data['assignmentKey']??(!empty($data['appointmentId'])?'appointment:'.$data['appointmentId']:'queue:'.$id);
   return ['key'=>$key,'kind'=>$kind,'id'=>$id,'reference'=>$data['visitId']??$id,'serviceKey'=>$data['serviceKey']??'','service'=>$data['serviceLabel']??'','source'=>$data['source']??'Walk-in','status'=>$row->status,'transactionStatus'=>\App\Support\TransactionStatus::label($data['requestStatus']??null),'snapshot'=>$data['artaSnapshot']??null,'data'=>$data,'row'=>$row,'queue'=>$data];
  }
  if($kind==='transaction'){
   $query=DB::table('shared_transactions')->where('id',$id);$row=$preloaded??($lock?$query->lockForUpdate():$query)->first();abort_unless($row,404);
   $data=json_decode(Crypt::decryptString($row->payload),true);
   $key=$data['assignmentKey']??(!empty($data['appointmentId'])?'appointment:'.$data['appointmentId']:'queue:'.$row->queue_id);
   $status=ServiceRecordController::requestStatus($data);
   $serviceKey=$data['service']??'';$serviceLabel=$serviceLabels!==null?($serviceLabels[$serviceKey]??$serviceKey):(DB::table('service_catalog')->where('key',$serviceKey)->value('label')??$serviceKey);
   return ['key'=>$key,'kind'=>$kind,'id'=>$id,'reference'=>$data['code']??$id,'serviceKey'=>$serviceKey,'service'=>$serviceLabel,'source'=>$data['entryMethod']??'','status'=>$status,'transactionStatus'=>\App\Support\TransactionStatus::label($status),'snapshot'=>$data['artaSnapshot']??null,'data'=>$data,'row'=>$row];
  }
  abort(404);
 }
 private function allowed(object $actor,array $s): bool {
  if($actor->role==='SUPER_ADMIN')return true;
  if(!ServicePrivacy::confidential($s['serviceKey']))return true;
  return match($s['kind']){'appointment'=>CaseAccess::canEditAppointment($actor,$s['row']),'queue'=>CaseAccess::canHandleQueue($actor,$s['queue']),'transaction'=>CaseAccess::canEdit($actor,$s['id'])};
 }
 /**
  * Whether normal assignment still applies. Closed only on a recorded outcome:
  * - a terminal request status (TransactionLifecycleService::EDGES with no exits). Legacy records
  *   also carry requestStatus (Completed/Cancelled are written without lifecycle integration);
  * - a resolved or closed concern;
  * - recorded service-fulfillment evidence.
  * A completed visit, a declined or cancelled appointment, a claimed document or a missing
  * status is not treated as proof that the service request is closed.
  */
 private function operationallyActive(array $s): bool {
  $data=$s['data']??[];
  if(in_array($data['requestStatus']??null,['Released','Resolved','Completed','Declined','Cancelled'],true))return false;
  if(in_array($data['caseStatus']??null,['Resolved','Closed'],true))return false;
  if(!empty($data['serviceFulfilledAt']))return false;
  return true;
 }
 private function present(array $s,?object $assignment): array {
  $snapshot=$s['snapshot'];
  return ['key'=>$s['key'],'kind'=>$s['kind'],'id'=>$s['id'],'reference'=>$s['reference'],'service'=>$s['service'],'serviceKey'=>$s['serviceKey'],'source'=>$s['source'],'status'=>$s['status'],'transactionStatus'=>$s['transactionStatus'],'artaSnapshot'=>is_array($snapshot)&&($snapshot['serviceKey']??null)===$s['serviceKey']?$snapshot:null,'assignedId'=>$assignment?->staff_id,'assignedName'=>$assignment?->staff_name,'revision'=>$assignment?->revision??0,'history'=>$assignment?json_decode($assignment->history,true):[],'confidential'=>ServicePrivacy::confidential($s['serviceKey']),'active'=>$this->operationallyActive($s),
   'assignedRole'=>$assignment?->staff_id?($assignment->staff_role??'ADMIN'):null,'assignmentStatus'=>$assignment?->staff_id?($assignment->assignment_status??'Assigned'):'Unassigned',
   'createdAt'=>!empty($s['row']->created_at)?\Carbon\CarbonImmutable::parse($s['row']->created_at)->toIso8601String():null];
 }
 private function evidenceSubject(object $actor,string $kind,string $id,bool $lock=false,bool $trustedEvent=false): array {
  abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_payload') && \Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_revision'),503,'Receipt evidence storage is not available.');
  $s=$this->subject($kind,$id,$lock);
  abort_if(!empty($s['queue']['pickupTransactionId']),409,'Use the original transaction for receipt evidence.');
  if(!$trustedEvent && ServicePrivacy::confidential($s['serviceKey'])) {
   $allowed=match($kind){'appointment'=>CaseAccess::canEditAppointment($actor,$s['row']),'queue'=>CaseAccess::canEdit($actor,CaseAccess::queueCaseId($s['queue'])),'transaction'=>CaseAccess::canEdit($actor,$id)};
   abort_unless($allowed,403,'Confidential edit access is required.');
  }
  return $s;
 }
 private function legacyRecords(array $s): array {
  $queueId=$s['kind']==='transaction'?$s['row']->queue_id:($s['kind']==='queue'?$s['id']:$s['row']->queue_id);
  if(str_starts_with($s['key'],'queue:'))$queueId=substr($s['key'],6);
  if(str_starts_with($s['key'],'appointment:'))$queueId=DB::table('shared_appointments')->where('id',substr($s['key'],12))->value('queue_id')??$queueId;
  $rows=$queueId?DB::table('shared_transactions')->where('queue_id',$queueId)->get():collect();
  if($s['kind']==='transaction'&&!$rows->contains('id',$s['id']))$rows->push($s['row']);
  $records=[];foreach($rows as $row){$data=json_decode(Crypt::decryptString($row->payload),true);$key=$data['assignmentKey']??(!empty($data['appointmentId'])?'appointment:'.$data['appointmentId']:'queue:'.$row->queue_id);if($key!==$s['key'])continue;if(!empty($data['artaEvidenceHistory']))$records[$row->id]=$data['artaEvidenceHistory'];}
  return $records;
 }
 private function evidenceFingerprint(array $entry): string {
  $fields=[];foreach(['kind','eventAt','evidence','recordedAt','recordedBy','serviceKey','transferRevision'] as $field)$fields[$field]=$entry[$field]??null;
  return hash('sha256',json_encode($fields,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
 }
 private function evidenceConflicts(array $history): array {
  $groups=[];foreach($history as $i=>$entry){if(!is_array($entry)||empty($entry['kind'])||empty($entry['serviceKey'])||!isset($entry['transferRevision']))continue;$key=json_encode([$entry['kind'],$entry['serviceKey'],$entry['transferRevision']]);$groups[$key][]=$i;}
  return array_values(array_filter($groups,fn($indices)=>count($indices)>1));
 }
 private function hasNoDocumentaryRequirements(array $data,string $serviceKey): bool {
  $snapshot=$data['requirementsSnapshot']??null;
  return is_array($snapshot)&&($snapshot['serviceKey']??null)===$serviceKey&&is_array($snapshot['requirements']??null)&&count($snapshot['requirements'])===0;
 }
 private function evidencePayload(?object $row,string $key): array {
  if(!$row || !$row->receipt_evidence_payload)return ['version'=>1,'key'=>$key,'history'=>[]];
  try {$payload=json_decode(Crypt::decryptString($row->receipt_evidence_payload),true,512,JSON_THROW_ON_ERROR);}catch(\Throwable $e){abort(409,'Receipt evidence cannot be read; review is required.');}
  abort_unless(is_array($payload)&&($payload['version']??null)===1&&($payload['key']??null)===$key&&is_array($payload['history']??null),409,'Receipt evidence requires review.');
  return $payload;
 }
 /** The counter checklist ticks for this subject, or null when the linked visit no longer matches it. */
 private function derivedChecks(array $s): ?array {
  $data=$s['data'];$queue=$s['kind']==='queue'?$data:null;
  $queueId=$s['kind']==='transaction'?$s['row']->queue_id:($s['kind']==='appointment'?$s['row']->queue_id:null);
  if(!$queue&&$queueId){$row=DB::table('queues')->where('id',$queueId)->first();if($row&&$row->portal_payload)$queue=QueueData::read($row->portal_payload);}
  if($queue&&(($queue['assignmentKey']??null)!==$s['key']||($queue['serviceKey']??null)!==$s['serviceKey']||($queue['requirementsSnapshot']??null)!==($data['requirementsSnapshot']??null)))return null;
  return ['queue'=>$queue,'checks'=>$queue['requirementChecks']??$data['requirementChecks']??[]];
 }
 private function paymentApplies(array $s): bool {
  $snapshot=$s['snapshot']??null;
  return is_array($snapshot)&&($snapshot['serviceKey']??null)===$s['serviceKey']&&($snapshot['paymentRequirement']??null)==='required';
 }
 /** Payment receipt from the counter's "Payment received" tick, for services with an applicable fee. */
 private function derivedPayment(array $s): array {
  if(!$this->paymentApplies($s))return [];
  $derived=$this->derivedChecks($s);if(!$derived)return [];
  foreach($derived['checks'] as $check)if(($check['serviceKey']??null)===$s['serviceKey']&&($check['requirement']??null)===QueueData::PAYMENT_REQUIREMENT&&!empty($check['checked'])&&!empty($check['paymentReceivedAt']))return ['kind'=>'payment','eventAt'=>$check['paymentReceivedAt'],'source'=>'derived'];
  return [];
 }
 private function derivedRequirements(array $s): array {
  $data=$s['data'];$derived=$this->derivedChecks($s);if(!$derived)return [];$queue=$derived['queue'];
  $checks=$derived['checks'];$attachments=$s['kind']==='appointment'?($data['attachments']??[]):[];
  $appointmentId=$queue['appointmentId']??$data['appointmentId']??null;
  if($appointmentId){$row=DB::table('shared_appointments')->where('id',$appointmentId)->first();if($row){$appointment=json_decode(Crypt::decryptString($row->payload),true);if(($appointment['assignmentKey']??null)===$s['key'])$attachments=$appointment['attachments']??[];}}
  $files=array_map(fn($f)=>['uploadedAt'=>$f['uploadedAt']??null,'review'=>$f['review']??[]],$attachments);
  $snapshot=$data['requirementsSnapshot']??null;
  // When a fee applies, the counter's payment check replaces listed payment-proof documents (QueueData::requirementLabels),
  // so those labels are proven by the payment receipt instead of a document tick.
  if($this->paymentApplies($s)&&is_array($snapshot)&&is_array($snapshot['requirements']??null)){
   $documents=array_values(array_filter($snapshot['requirements'],fn($label)=>!\App\Support\ServiceRequirements::isVisitorPaymentProofRequirement($label)));
   if(count($documents)!==count($snapshot['requirements'])){
    if(!$documents){$payment=$this->derivedPayment($s);return $payment?['kind'=>'requirements','eventAt'=>$payment['eventAt'],'source'=>'derived','checks'=>$checks,'attachments'=>$files]:[];}
    $snapshot['requirements']=$documents;
   }
  }
  $received=\App\Support\ServiceRequirements::completeReceipt($snapshot,$s['serviceKey'],$checks,$files);
  return $received?['kind'=>'requirements','eventAt'=>$received,'source'=>'derived','checks'=>$checks,'attachments'=>$files]:[];
 }
 private function timing(array $s,array &$payload,int $revision): array {
  $data=$s['data'];$service=$s['snapshot'];$stored=$payload['originalDeadline']??null;$terminal=$this->subjectTerminalEvent($s);
  if($terminal&&empty($terminal['at']))return ['status'=>'review_required','reason'=>'The terminal transaction timestamp is unavailable; timing cannot be frozen reliably.','originalDeadline'=>$stored['result']['deadline']??null,'correctedDeadline'=>null,'extendedDeadline'=>null,'completedAt'=>null,'terminalAt'=>null,'terminalStatus'=>$terminal['status'],'timingStopped'=>true];
  // RA 11032 §4(j): processing time runs until issuance of the document approving or disapproving the request.
  // A client's later collection (serviceFulfilledAt) is release, recorded separately; it does not extend processing time.
  $observedAt=$terminal['at']??($this->processingEnd($this->endData($s))['at']??null);
  if($stored){
   $originalInput=$stored['input'];$originalInput['legacyDeadlineEstablished']=($stored['result']['status']??null)==='calculated';$originalInput['asOf']=now()->toIso8601String();$originalInput['completedAt']=$observedAt;
   $originalLive=\App\Support\ArtaDeadlineCalculator::calculate($originalInput);
   $corrections=$payload['deadlineCorrections']??[];$current=$corrections?end($corrections):null;
   $input=$current['input']??$originalInput;$legacyResultStatus=$current['result']['status']??$stored['result']['status']??null;$input['legacyDeadlineEstablished']=$legacyResultStatus==='calculated';$input['asOf']=$originalInput['asOf'];$input['completedAt']=$originalInput['completedAt'];
   $live=\App\Support\ArtaDeadlineCalculator::calculate($input);
   $baseline=$current??$stored;
   $review=(int)($baseline['evidenceRevision']??-1)!==$revision||(int)($data['transferRevision']??0)!==(int)($stored['transferRevision']??0)||($live['status']??null)!=='calculated'||($live['deadline']??null)!==($baseline['result']['deadline']??null)||!empty($payload['deadlineRequest']);
   if(($baseline['evidence']['requirements']['source']??null)==='derived'&&$this->derivedRequirements($s)!==$baseline['evidence']['requirements'])$review=true;
   if(($baseline['evidence']['payment']['source']??null)==='derived'&&$this->derivedPayment($s)!==$baseline['evidence']['payment'])$review=true;
   // After the deadline is saved, an earlier server-recorded receipt than the manual time it used is never applied
   // silently: the deadline stays as saved and the transaction needs a reviewed correction.
   $reviewReason=null;
   foreach(['requirements'=>'requirementsReceivedAt','payment'=>'paymentReceivedAt'] as $kind=>$field)
    if(($baseline['evidence'][$kind]['source']??null)!=='derived'&&($baseline['evidence'][$kind]['kind']??null)===$kind){$derived=$kind==='payment'?$this->derivedPayment($s):$this->derivedRequirements($s);if($this->recordedEarlier($derived['eventAt']??null,$baseline['input'][$field]??null)){$review=true;$reviewReason='The office records show an earlier receipt than the manual time used for this deadline. Report it for a reviewed correction.';}}
   $suspensionDeadline=null;$suspended=null;$suspensionHistory=$payload['suspensionHistory']??[];$policy=$input['policy']??[];
    if($suspensionHistory&&($policy['suspensionRule']??null)==='qualifying_statutory_intervals_only'){
    $suspendedInput=$input;$suspendedInput['suspensionIntervals']=array_map(fn($entry)=>['startAt'=>$entry['startAt']??null,'endAt'=>$entry['endAt']??null],$suspensionHistory);
    $suspended=\App\Support\ArtaDeadlineCalculator::calculate($suspendedInput);
    if(($suspended['status']??null)==='calculated')$suspensionDeadline=$suspended['deadline'];else $review=true;
   }
   if($suspensionDeadline!==null)$live=$suspended;
   $extensions=$payload['extensionHistory']??[];$extension=$extensions?end($extensions):null;$extended=null;
   if(($extension['effective']??false)===true){
    $extended=$extension['request']['proposedDeadline'];
    if((int)($extension['request']['evidenceRevision']??-1)!==$revision||(int)($extension['request']['correctionRevision']??-1)!==(int)($payload['correctionRevision']??0))$review=true;
    $extendedInput=$input;if($suspensionDeadline!==null)$extendedInput['suspensionIntervals']=array_map(fn($entry)=>['startAt'=>$entry['startAt']??null,'endAt'=>$entry['endAt']??null],$suspensionHistory);
    $extendedLive=\App\Support\ArtaDeadlineCalculator::extendedTiming($extendedInput,$live['processingStart']??$stored['result']['processingStart']??'',(string)$extended);
    if(($extendedLive['status']??null)!=='calculated')$review=true;else $live=array_merge($live,$extendedLive);
   }
   $countingScope=$live['countingPolicyScope']??$stored['result']['countingPolicyScope']??null;
   return ['status'=>$review?'review_required':'calculated','reason'=>$review?($reviewReason??'The transaction evidence or calculation needs review.'):null,'originalDeadline'=>$stored['result']['deadline']??null,'prescribedDeadlineStatus'=>'calculated','correctedDeadline'=>$current['result']['deadline']??null,'suspensionAdjustedDeadline'=>$suspensionDeadline,'extendedDeadline'=>$extended,'applicableDeadline'=>$extended??$suspensionDeadline??($current['result']['deadline']??$stored['result']['deadline']??null),'originalOverdue'=>$originalLive['overdue']??null,'originalOverdueWorkingSeconds'=>$originalLive['overdueWorkingSeconds']??null,'statutoryLimitAssessment'=>$live['statutoryLimitAssessment']??$stored['result']['statutoryLimitAssessment']??null,'countingPolicyScope'=>$countingScope,'deadlineBasis'=>$countingScope==='operational'?'office_operational_policy':null,'processingStart'=>$live['processingStart']??$stored['result']['processingStart']??null,'classification'=>$stored['input']['service']['classification']??null,'processingTime'=>$stored['input']['service']['processingTime']??null,'processingUnit'=>$stored['input']['service']['processingUnit']??null,'processingDuration'=>$stored['input']['service']['processingDuration']??null,'completedAt'=>$terminal?null:$observedAt,'terminalAt'=>$terminal['at']??null,'terminalStatus'=>$terminal['status']??null,'timingStopped'=>(bool)$terminal,'elapsedWorkingSeconds'=>$live['elapsedWorkingSeconds']??null,'remainingWorkingSeconds'=>$live['remainingWorkingSeconds']??null,'overdueWorkingSeconds'=>$live['overdueWorkingSeconds']??null,'overdue'=>$live['overdue']??null];
  }
  if((int)($data['transferRevision']??0)>0)return ['status'=>'review_required','reason'=>'Transfer processing rules require confirmation.'];
  if(!is_array($service)||($service['serviceKey']??null)!==$s['serviceKey'])return ['status'=>'unavailable','reason'=>'Service configuration is unverified.'];
  $requirements=$data['requirementsSnapshot']??null;
  if(!is_array($requirements)||($requirements['serviceKey']??null)!==$s['serviceKey'])return ['status'=>'unavailable','reason'=>'Applicable requirements are unverified.'];
  $legacy=$this->legacyRecords($s);foreach($legacy as $entries)foreach($entries as $entry)if(!is_array($entry)||!in_array($this->evidenceFingerprint($entry),$payload['legacyFingerprints']??[],true))return ['status'=>'review_required','reason'=>'Legacy evidence requires reconciliation.'];
  if($this->evidenceConflicts($payload['history']))return ['status'=>'review_required','reason'=>'Conflicting receipt evidence requires review.'];
  $events=[];foreach($payload['history'] as $entry){
   if(!is_array($entry)||!empty($entry['unverified']))return ['status'=>'review_required','reason'=>'Receipt evidence requires verification.'];
   if(($entry['serviceKey']??null)!==$s['serviceKey']||($entry['transferRevision']??null)!==0)continue;
   if(($entry['requirementsSnapshot']??null)!==$requirements)return ['status'=>'review_required','reason'=>'Receipt evidence does not match the requirements snapshot.'];
   if(($entry['kind']??null)==='acceptance'){
    if(!$this->hasNoDocumentaryRequirements($data,$s['serviceKey']))return ['status'=>'review_required','reason'=>'A no-requirement acceptance record does not match the captured service requirements.'];
    $events['requirements']=$entry;
   }elseif(in_array($entry['kind']??null,['requirements','payment'],true))$events[$entry['kind']]=$entry;
  }
  if(empty($events['requirements']['eventAt'])&&!$this->hasNoDocumentaryRequirements($data,$s['serviceKey']))$events['requirements']=$this->derivedRequirements($s);
  if(empty($events['payment']['eventAt'])&&($payment=$this->derivedPayment($s)))$events['payment']=$payment;
  // Revalidated when the original deadline is first calculated: a manual entry never stands in place of an earlier
  // receipt the server recorded itself (for example an upload accepted again after a correction request).
  $superseded=[];foreach(['requirements'=>$this->derivedRequirements($s),'payment'=>$this->derivedPayment($s)] as $kind=>$derived)
   if(($events[$kind]['source']??null)!=='derived'&&($events[$kind]['kind']??null)===$kind&&$this->recordedEarlier($derived['eventAt']??null,$events[$kind]['eventAt']??null)){$superseded[$kind]=$events[$kind];$events[$kind]=$derived;}
  if(empty($events['requirements']['eventAt']))return ['status'=>'unavailable','reason'=>$this->hasNoDocumentaryRequirements($data,$s['serviceKey'])?'An explicit service acceptance event is required because no documents are listed.':'Complete requirements receipt evidence is unavailable.'];
  $input=['service'=>$service,'policy'=>$service['countingPolicy']??null,'evidenceStatus'=>'verified','requirementsReceivedAt'=>$events['requirements']['eventAt'],'paymentReceivedAt'=>$events['payment']['eventAt']??null,'calendarVersions'=>$service['calendarVersions']??[],'deadlineCalculationVersion'=>(int)($service['deadlineCalculationVersion']??$service['countingPolicy']['deadlineCalculationVersion']??2),'asOf'=>now()->toIso8601String(),'completedAt'=>$observedAt];
  $result=\App\Support\ArtaDeadlineCalculator::calculate($input);
  if(($result['status']??null)!=='calculated')return $result;
  $payload['originalDeadline']=['input'=>$input,'result'=>$result,'evidence'=>$events,'requirementsSnapshot'=>$requirements,'evidenceRevision'=>$revision,'transferRevision'=>0,'establishedAt'=>now()->toIso8601String()]+($superseded?['supersededManualEvidence'=>$superseded]:[]);
  return ['status'=>'calculated','reason'=>null,'originalDeadline'=>$result['deadline'],'prescribedDeadlineStatus'=>$result['prescribedDeadlineStatus']??'calculated','statutoryLimitAssessment'=>$result['statutoryLimitAssessment']??null,'countingPolicyScope'=>$result['countingPolicyScope']??null,'deadlineBasis'=>($result['countingPolicyScope']??null)==='operational'?'office_operational_policy':null,'processingStart'=>$result['processingStart'],'classification'=>$service['classification'],'processingTime'=>$service['processingTime'],'processingUnit'=>$service['processingUnit'],'processingDuration'=>$service['processingDuration']??null,'completedAt'=>$terminal?null:$result['completedAt'],'terminalAt'=>$terminal['at']??null,'terminalStatus'=>$terminal['status']??null,'timingStopped'=>(bool)$terminal,'elapsedWorkingSeconds'=>$result['elapsedWorkingSeconds'],'remainingWorkingSeconds'=>$result['remainingWorkingSeconds'],'overdueWorkingSeconds'=>$result['overdueWorkingSeconds'],'overdue'=>$result['overdue']];
 }
 /** Disapproval or cancellation of a subject. The service record is authoritative when it exists (the staff request-status action writes its history there); the visit copy is the fallback. */
 private function subjectTerminalEvent(array $s): ?array {
  $record=$this->endData($s);$fromRecord=$record!==$s['data']?$this->terminalEvent($record):null;
  return ($fromRecord&&$fromRecord['at'])?$fromRecord:($this->terminalEvent($s['data'])??$fromRecord);
 }
 private function terminalEvent(array $data): ?array {
  $status=$data['requestStatus']??null;if(!in_array($status,['Cancelled','Declined','Disapproved'],true))return null;
  $at=null;$entry=null;$history=$data['requestStatusHistory']??[];
  if(is_array($history))foreach(array_reverse($history) as $event)if(is_array($event)&&in_array($event['to']??null,['Cancelled','Declined','Disapproved'],true)){if(($event['to']??null)===$status){$entry=$event;$candidate=$event['at']??null;if(is_string($candidate)&&$candidate!=='')try{$parsed=\Carbon\CarbonImmutable::parse($candidate);if(!$parsed->isFuture())$at=$parsed->toIso8601String();}catch(\Throwable){} }break;}
  $kind=$status==='Cancelled'?'cancelled':'disapproved';
  return ['status'=>$status,'at'=>$at,'kind'=>$kind,'reason'=>$kind==='disapproved'?(string)($entry['reason']??$data['requestStatusReason']??''):null,'by'=>$kind==='disapproved'?($entry['by']??null):null,'supervisorApproval'=>$kind==='disapproved'&&is_array($entry['supervisorApproval']??null)?$entry['supervisorApproval']:null];
 }
 /**
  * The event that ends ARTA processing time (RA 11032 §4(j): issuance of the document approving or disapproving the
  * request). Disapproval and cancellation are handled by terminalEvent(). Read only from server-recorded events:
  *  - physical document: documentIssuedAt, recorded once by the issuance action (marking Ready is only preparation);
  *  - soft copy: digitalDeliverySentAt, set when the email was actually sent (never approval or the Ready mark);
  *  - service set to produce no document: the final written approval (an approval later reopened does not count);
  *  - anything else: the recorded service completion, with no backdating.
  * A missing issuance or sending time is never invented: the end stays empty and the transaction needs review.
  * Release to the client (documentReleasedAt, or serviceFulfilledAt) is a separate, later event.
  */
 private function processingEnd(array $data): array {
  $history=is_array($data['requestStatusHistory']??null)?$data['requestStatusHistory']:[];
  $fulfilled=$this->recordedInstant($data['serviceFulfilledAt']??null);
  $result=['at'=>null,'event'=>null,'route'=>null,'decisionAt'=>$this->finalStatusEvent($history,['Approved']),'documentReadyAt'=>null,'documentIssuedAt'=>null,'releasedAt'=>$this->recordedInstant($data['documentReleasedAt']??null)??$fulfilled,'missing'=>null];
  $result['endEventConfirmed']=true;$result['endEventNote']=null;$result['issuanceSource']=null;
  $issued=$this->recordedInstant($data['documentIssuedAt']??null);
  if(!empty($data['pickupStatus'])||$issued){
   // A document is produced. Its preparation moves the request to In Progress after approval, which is not a reopening.
   $result['decisionAt']=$this->finalStatusEvent($history,['Approved'],false);
   $result['documentReadyAt']=$this->recordedInstant($data['documentReadyAt']??null)??$this->finalStatusEvent($history,['For Release','Ready for Release'],false);
   // A recorded official issuance of the signed document ends processing even if the visitor later asks for a soft copy.
   if(!$issued&&($data['deliveryFormat']??null)==='digital'){
    $sent=$this->recordedInstant($data['digitalDeliverySentAt']??null);
    return array_merge($result,['at'=>$sent,'event'=>$sent?'document_sent':null,'route'=>'digital','documentIssuedAt'=>$sent,'missing'=>$sent?null:'The soft-copy sending time is not recorded.']);
   }
   // Marking a document Ready is preparation, not issuance: only the recorded official issuance stops the clock.
   return array_merge($result,['at'=>$issued,'event'=>$issued?'document_issued':null,'route'=>'physical','documentIssuedAt'=>$issued,'issuanceSource'=>$issued?(in_array($data['documentIssuanceSource']??null,['recorded_at_issuance','historical_reconciliation'],true)?$data['documentIssuanceSource']:'recorded_at_issuance'):null,'missing'=>$issued?null:'The official issuance of the signed document is not recorded.']);
  }
  if(\App\Support\DocumentOutput::of($data)==='none'){
   if($result['decisionAt'])return array_merge($result,['at'=>$result['decisionAt'],'event'=>'approved','route'=>'no_document']);
   return array_merge($result,['at'=>$fulfilled,'event'=>$fulfilled?'service_fulfilled':null,'route'=>'no_document','endEventConfirmed'=>false,'endEventNote'=>'No written final decision is recorded. The recorded service completion is shown for reference only.']);
  }
  return array_merge($result,['at'=>$fulfilled,'event'=>$fulfilled?'service_fulfilled':null,'route'=>'service_completion','endEventConfirmed'=>false,'endEventNote'=>'The service\'s official output is not confirmed in its settings, so the legal completion event cannot be determined. The recorded service completion is shown for reference only.']);
 }
 private function recordedEarlier(?string $candidate,?string $than): bool {
  if(!$candidate||!$than)return false;
  try{return \Carbon\CarbonImmutable::parse($candidate)->lessThan(\Carbon\CarbonImmutable::parse($than));}catch(\Throwable){return false;}
 }
 private const REOPENED_STATUSES=['Pending','Under Review','Awaiting Compliance','Awaiting Requirements','In Progress'];
 private function recordedInstant(mixed $value): ?string {
  if(!is_string($value)||$value==='')return null;
  try{$parsed=\Carbon\CarbonImmutable::parse($value);}catch(\Throwable){return null;}
  return $parsed->isFuture()?null:$parsed->toIso8601String();
 }
 /** The latest move to one of $statuses; with $reopenable, a later move back to processing cancels it. */
 private function finalStatusEvent(array $history,array $statuses,bool $reopenable=true): ?string {
  $at=null;
  foreach($history as $event){
   if(!is_array($event))continue;$to=$event['to']??null;
   if(in_array($to,$statuses,true)){if($time=$this->recordedInstant($event['at']??null))$at=$time;}
   elseif($reopenable&&in_array($to,self::REOPENED_STATUSES,true))$at=null;
  }
  return $at;
 }
 private ?array $recordDataByQueue=null;
 /** Document and delivery events live on the service record once it exists: every view of a transaction reads them there. */
 private function endData(array $s): array {
  if($s['kind']==='transaction')return $s['data'];
  $queueId=$s['kind']==='queue'?$s['id']:($s['row']->queue_id??null);
  if(!$queueId)return $s['data'];
  if($this->recordDataByQueue!==null)$record=$this->recordDataByQueue[$queueId]??null;
  else{$row=DB::table('shared_transactions')->where('queue_id',$queueId)->orderBy('created_at')->first();$record=$row?json_decode(Crypt::decryptString($row->payload),true):null;}
  return is_array($record)&&($record['assignmentKey']??$s['key'])===$s['key']?$record:$s['data'];
 }
 /** Eligibility shared by the ARTA action endpoints, their read responses and the monitor. */
 private function actionEligibility(array $s,array $payload,array $timing): array {
  return ['documentDelay'=>$this->delayDocumentationBlock($payload,$timing)===null,'reportTiming'=>$this->correctionReportBlock($payload)===null,'correctionPending'=>!empty($payload['deadlineRequest']),'requestExtension'=>$this->extensionRequestBlock($s,$payload,$timing)===null,'extensionPending'=>!empty($payload['extensionRequest'])];
 }
 private function delayDocumentationBlock(array $payload,array $timing): ?string {
  if(!isset($payload['originalDeadline']))return 'An established original deadline is required.';
  if(($timing['status']??null)!=='calculated')return 'Deadline evidence requires review before documenting a delay.';
  if(!empty($timing['completedAt'])&&empty($timing['overdue']))return 'This transaction was completed within its deadline.';
  return null;
 }
 /** @return array{0:int,1:string}|null */
 private function correctionEvidenceBlock(mixed $entry,array $payload): ?array {
  $original=$payload['originalDeadline']??null;
  if(!is_array($original)||!is_array($entry)||!empty($entry['unverified'])||!in_array($entry['kind']??null,['requirements','payment','acceptance'],true)||($entry['serviceKey']??null)!==($original['input']['service']['serviceKey']??null)||($entry['transferRevision']??null)!==($original['transferRevision']??0)||($entry['requirementsSnapshot']??null)!==($original['requirementsSnapshot']??null)||empty($entry['eventAt']))return [422,'Select verified receipt evidence from the original service period.'];
  if(($entry['kind']??null)==='acceptance'&&!(is_array($entry['requirementsSnapshot']['requirements']??null)&&count($entry['requirementsSnapshot']['requirements'])===0))return [422,'A no-documentary-requirements acceptance must match an empty captured checklist.'];
  $previous=$payload['deadlineCorrections']??[];$base=$previous?end($previous):$original;$field=$entry['kind']==='payment'?'paymentReceivedAt':'requirementsReceivedAt';
  if(($base['input'][$field]??null)===$entry['eventAt'])return [409,'This evidence is already used by the current calculation.'];
  return null;
 }
 private function correctionEligibleIndexes(array $payload): array {
  if(!isset($payload['originalDeadline']))return [];
  $indexes=[];foreach(($payload['history']??[]) as $index=>$entry)if($this->correctionEvidenceBlock($entry,$payload)===null)$indexes[]=$index;
  return $indexes;
 }
 private function correctionReportBlock(array $payload): ?string {
  if(!isset($payload['originalDeadline']))return 'An original deadline is required.';
  if(!empty($payload['deadlineRequest']))return 'A correction request is already pending.';
  if(!$this->correctionEligibleIndexes($payload))return 'No recorded receipt evidence is available to report.';
  return null;
 }
 private function extensionRulesFor(array $original): ?array {
  $eligibility=$original['input']['service']['extensionEligibility']??null;
  if(is_array($eligibility)&&($eligibility['verified']??false)===true&&($eligibility['eligible']??false)===true&&in_array($eligibility['noticeMethod']??null,['signed','alternative'],true)&&mb_strlen(trim($eligibility['charterReference']??''))>=10&&mb_strlen(trim($eligibility['approvalReference']??''))>=8){$rules=['verified'=>true,'enabled'=>true,'purpose'=>'official','noticeMode'=>$eligibility['noticeMethod'],'charterReference'=>$eligibility['charterReference'],'approvalReference'=>$eligibility['approvalReference'],'effectiveDate'=>$eligibility['effectiveDate']??null];}
  elseif(app()->environment('testing')&&is_array($original['input']['service']['extensionRules']??null))$rules=$original['input']['service']['extensionRules'];
  else return null;
  $testExtension=($rules['purpose']??null)==='synthetic_test'&&app()->environment('testing')&&config('services.arta_test_extension_fixture_enabled',false);
  return is_array($rules)&&($rules['verified']??false)===true&&($rules['enabled']??false)===true&&(($rules['purpose']??null)==='official'||$testExtension)&&in_array($rules['noticeMode']??null,['signed','alternative'],true)&&mb_strlen(trim($rules['charterReference']??''))>=10?$rules:null;
 }
 private function extensionRequestBlock(array $s,array $payload,array $timing): ?string {
  if(!isset($payload['originalDeadline']))return 'An established original deadline is required.';
  if(!empty($timing['timingStopped'])||in_array($timing['terminalStatus']??null,['Cancelled','Declined','Disapproved'],true)||in_array($s['transactionStatus']??null,['Cancelled','Declined','Disapproved'],true)||in_array($s['status']??null,['Cancelled','Declined'],true))return 'Extensions are unavailable after transaction cancellation or disapproval.';
  if(!empty($timing['completedAt']))return 'Processing time has already ended for this transaction, so an extension no longer applies.';
  if(($timing['status']??null)!=='calculated')return 'The transaction requires review.';
  if(!empty($payload['extensionRequest']))return 'An extension request is already pending.';
  foreach($payload['extensionHistory']??[] as $prior)if(($prior['decision']??null)==='approve')return 'The permitted extension has already been approved.';
  $original=$payload['originalDeadline'];
  $eligibility=$original['input']['service']['extensionEligibility']??null;
  if(is_array($eligibility)&&($eligibility['verified']??false)===true&&($eligibility['eligible']??false)===false&&($eligibility['ineligibleConfirmed']??false)===true)return 'The verified Citizen’s Charter confirms that this service is not eligible for extension.';
  if(!$this->extensionRulesFor($original))return 'Verified service-specific extension eligibility is unavailable in this transaction snapshot.';
  $base=$timing['suspensionAdjustedDeadline']??$timing['correctedDeadline']??$timing['originalDeadline']??null;
  try{
   if(empty($original['result']['deadline'])||!$base||now()->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($original['result']['deadline']))||now()->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($base)))return 'The processing period has expired.';
  }catch(\Throwable){return 'The transaction requires review.';}
  return null;
 }
 /** Office-friendly wording for the calculator's existing refusal reasons; the calculation itself is unchanged. */
 private function extensionProposalMessage(?string $reason): string {
  return match($reason){
   'Extension counting for this unit requires a verified rule.'=>'An extended deadline can only be calculated for services measured in working days. Ask the Super Admin to review this service.',
   'The captured counting policy is not active for this environment.'=>'The working-day calendar recorded for this transaction is no longer active, so an extended deadline cannot be calculated. Ask the Super Admin to review the office calendar.',
   'The extension deadline is invalid.'=>'The extended deadline would not fall after the current deadline. Ask the Super Admin to review the office calendar.',
   default=>'The extended deadline could not be calculated from the office calendar. Ask the Super Admin to review the working days and holidays.',
  };
 }
 private function assertExtensionTimingActive(array $s,array $timing): void {
  abort_if(!empty($timing['timingStopped'])||in_array($timing['terminalStatus']??null,['Cancelled','Declined','Disapproved'],true),409,'Extensions are unavailable after transaction cancellation or disapproval.');
  abort_if(in_array($s['transactionStatus']??null,['Cancelled','Declined','Disapproved'],true)||in_array($s['status']??null,['Cancelled','Declined'],true),409,'Extensions are unavailable after transaction cancellation or disapproval.');
 }
 private function lockExtensionSubject(object $actor,string $kind,string $id): array {
  $before=$this->evidenceSubject($actor,$kind,$id,false);
  // Always acquire the originating queue row first. Cancellation and disapproval
  // update this row (and linked records) in the same order.
  $queueId=str_starts_with($before['key'],'queue:')?substr($before['key'],6):($before['row']->queue_id??null);
  if($queueId)DB::table('queues')->where('id',$queueId)->lockForUpdate()->first();
  if(str_starts_with($before['key'],'appointment:'))DB::table('shared_appointments')->where('id',substr($before['key'],12))->lockForUpdate()->first();
  $fresh=$this->subject($kind,$id,true);
  abort_unless($fresh['key']===$before['key'],409,'The transaction identity changed. Refresh and try again.');
  if($actor->role!=='SUPER_ADMIN')abort_unless($this->allowed($actor,$fresh),403,'Confidential edit access is required.');
  return $fresh;
 }
 private function activeExtensionTiming(array $s,object $row,array &$payload): array {
  $timing=$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision);
  $this->assertExtensionTimingActive($s,$timing);
  abort_if(!empty($timing['completedAt']),409,'Processing time has already ended for this transaction, so an extension no longer applies.');
  abort_unless(($timing['status']??null)==='calculated',409,'The transaction requires review.');
  return $timing;
 }
 public function transactionTiming(Request $r,string $kind,string $id,bool $trustedEvent=false){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);
  if($r->boolean('establishedOnly')){
   $s=$this->evidenceSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->first();
   if(!$row)return response()->json(['artaTiming'=>['status'=>'unavailable','reason'=>'No established processing deadline is available.']])->header('Cache-Control','no-store, private');
   $payload=$this->evidencePayload($row,$s['key']);
   if(!isset($payload['originalDeadline']))return response()->json(['artaTiming'=>['status'=>'unavailable','reason'=>'No established processing deadline is available.']])->header('Cache-Control','no-store, private');
   $timing=$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision);
   if(is_array($s['snapshot']))$timing+=['classification'=>$s['snapshot']['classification']??null,'transactionType'=>$s['snapshot']['transactionType']??null,'processingTime'=>$s['snapshot']['processingTime']??null,'processingUnit'=>$s['snapshot']['processingUnit']??null];
   $timing['monitorState']=$this->monitoringState($timing);
   return response()->json(['artaTiming'=>$timing])->header('Cache-Control','no-store, private');
  }
  $result=DB::transaction(function()use($actor,$kind,$id,$trustedEvent){
   $s=$this->evidenceSubject($actor,$kind,$id,true,$trustedEvent);
   $existing=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();
   if(!$existing){$draft=$this->evidencePayload(null,$s['key']);$preview=$this->subjectTiming($s,$draft,0);if(!isset($draft['originalDeadline'])){if(is_array($s['snapshot']))$preview+=['classification'=>$s['snapshot']['classification']??null,'transactionType'=>$s['snapshot']['transactionType']??null,'processingTime'=>$s['snapshot']['processingTime']??null,'processingUnit'=>$s['snapshot']['processingUnit']??null];return $preview;}}
   DB::table('personnel_assignments')->insertOrIgnore(['id'=>$s['key'],'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
   $row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);$had=isset($payload['originalDeadline']);$result=$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision);
   if(!$had&&isset($payload['originalDeadline'])){DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);SystemAudit::record($actor,'Transactions','Established original ARTA deadline',$s['reference'],[['field'=>'Deadline','from'=>'','to'=>$result['originalDeadline']]]);}
   if(is_array($s['snapshot']))$result+=['classification'=>$s['snapshot']['classification']??null,'transactionType'=>$s['snapshot']['transactionType']??null,'processingTime'=>$s['snapshot']['processingTime']??null,'processingUnit'=>$s['snapshot']['processingUnit']??null];
   return $result;
  });$result['monitorState']=$this->monitoringState($result);return response()->json(['artaTiming'=>$result])->header('Cache-Control','no-store, private');
 }
 private function monitoringSubject(string $key,bool $lock=false): ?array {
  // Only the identifying columns are read here; subject() then loads each full record once (with its lock when asked).
  if(str_starts_with($key,'queue:')){$kind='queue';$id=substr($key,6);$origin=DB::table('queues')->where('id',$id)->first(['id']);$queueId=$origin?->id;}
  elseif(str_starts_with($key,'appointment:')){$kind='appointment';$id=substr($key,12);$origin=DB::table('shared_appointments')->where('id',$id)->first(['id','queue_id']);$queueId=$origin?->queue_id;}
  else return null;
  if(!$origin)return null;
  if($queueId)foreach(DB::table('shared_transactions')->where('queue_id',$queueId)->orderBy('created_at')->pluck('id') as $transactionId){$s=$this->subject('transaction',$transactionId,$lock);if($s['key']===$key)return $s;}
  $s=$this->subject($kind,$id,$lock);return $s['key']===$key?$s:null;
 }
 private function subjectTiming(array $s,array &$payload,int $revision): array {
  $timing=$this->timing($s,$payload,$revision);
  if(!isset($timing['prescribedDeadlineStatus']))$timing['prescribedDeadlineStatus']=!empty($timing['originalDeadline'])?((($timing['status']??null)==='review_required')?'review_required':'calculated'):'unavailable';
  if(is_array($s['snapshot'])){
   $timing['processingDuration']=$s['snapshot']['processingDuration']??\App\Support\ArtaDuration::normalize(null,$s['snapshot']['processingTime']??null,$s['snapshot']['processingUnit']??null);
   $timing['processingTime']=$s['snapshot']['processingTime']??null;$timing['processingUnit']=$s['snapshot']['processingUnit']??null;
   if(!is_array($timing['statutoryLimitAssessment']??null))$timing['statutoryLimitAssessment']=\App\Support\ArtaReadiness::statutoryAssessmentForService($s['snapshot']['classification']??null,$timing['processingDuration']);
  }
  if(($s['transactionStatus']??null)==='Completed'&&empty($s['data']['serviceFulfilledAt'])){$timing['status']='review_required';$timing['reason']='The transaction is completed but its service fulfillment time is unavailable.';}
  // Processing completion, document issuance and release to the client are separate recorded events.
  $end=$this->processingEnd($this->endData($s));$terminal=$this->subjectTerminalEvent($s);
  $timing['processingEndEvent']=$terminal?($terminal['at']?($terminal['kind']==='cancelled'?'cancelled':'written_disapproval'):null):($end['event']??null);
  if($terminal&&$terminal['kind']==='disapproved')$timing['disapproval']=['at'=>$terminal['at'],'reason'=>$terminal['reason'],'by'=>$terminal['by'],'supervisorApproval'=>$terminal['supervisorApproval']];
  $timing['endEventConfirmed']=$terminal?true:$end['endEventConfirmed'];$timing['endEventNote']=$terminal?null:$end['endEventNote'];
  $timing['processingRoute']=$terminal?null:$end['route'];
  foreach(['decisionAt','documentReadyAt','documentIssuedAt','releasedAt','issuanceSource'] as $field)$timing[$field]=$end[$field];
  $closed=in_array($s['transactionStatus']??null,['Completed'],true);
  if(!$terminal&&$closed&&$end['missing']&&($timing['status']??null)==='calculated'){$timing['status']='review_required';$timing['reason']=$end['missing'];}
  // Issued but not yet released: ARTA processing has ended while the operational status is still open.
  $timing['awaitingRelease']=!$terminal&&!empty($timing['completedAt'])&&!$closed;
  $timing['automaticApproval']=$this->automaticApprovalAssessment($s,$timing,$terminal);
  // A prepared or released physical document without a recorded issuance stays under review. A Super Admin may
  // reconcile the actual historical issuance from documentary evidence; nothing is inferred from Ready or release times.
  if(!$terminal&&($end['route']??null)==='physical'&&empty($end['documentIssuedAt'])){
   $endData=$this->endData($s);
   if(in_array($endData['pickupStatus']??null,['Ready','Claimed'],true)&&($endData['deliveryFormat']??null)!=='digital'){
    $recordId=$s['kind']==='transaction'?$s['id']:DB::table('shared_transactions')->where('queue_id',$s['kind']==='queue'?$s['id']:($s['row']->queue_id??''))->orderBy('created_at')->value('id');
    if($recordId)$timing['issuanceReconciliation']=['available'=>true,'recordId'=>(string)$recordId,'released'=>($endData['pickupStatus']??null)==='Claimed'];
   }
  }
  return $timing;
 }
 /**
  * Eligibility assessment only. Under RA 11032 §10 and IRR Rule VIII §1(a), an original application for a license,
  * clearance, permit, certification or authorization is deemed approved by operation of law when the office fails to
  * approve or disapprove it within the prescribed time, all required documents were submitted and all fees paid. Under
  * Rule VIII §4, upon the applicant's complaint with the acknowledgement and official receipts, ARTA verifies, issues
  * a declaration of completeness and orders issuance. UniServe neither grants nor declares that approval: it reports
  * whether a lapsed request appears to meet the conditions, using only coverage validated by the OSS/legal authority.
  */
 private function automaticApprovalAssessment(array $s,array $timing,?array $terminal): array {
  $basis='RA 11032 §10; IRR Rule VIII §§1(a), 4';
  $note='System eligibility assessment only. Any automatic approval arises under RA 11032 §10 and is declared by ARTA under IRR Rule VIII §4; UniServe does not grant or declare it.';
  $out=static fn(string $status,string $reason)=>['status'=>$status,'reason'=>$reason,'basis'=>$basis,'note'=>$note];
  if($terminal)return $out('not_applicable','The office acted on the request (written disapproval) or the request was cancelled.');
  if(($timing['status']??null)!=='calculated'||!array_key_exists('overdue',$timing))return $out('not_assessed','No verified processing deadline is available.');
  if(!$timing['overdue'])return $out('not_applicable','The office acted, or can still act, within the prescribed processing time.');
  $coverage=is_array($s['snapshot']['automaticApprovalCoverage']??null)?$s['snapshot']['automaticApprovalCoverage']:null;
  if(($coverage['status']??null)==='not_covered')return $out('overdue_not_covered','Overdue. The validated coverage determination states this service is not an original application for a license, clearance, permit, certification or authorization.');
  if(($coverage['status']??null)!=='covered_original_application')return $out('overdue_undetermined','Overdue. Section 10 coverage of this service has not been validated by the OSS/legal authority, so eligibility cannot be assessed.');
  // A calculated deadline exists only after verified complete requirements and, when required, verified payment.
  return $out('potentially_eligible','Overdue, and the conditions in Rule VIII §1(a) appear to be met: validated coverage ('.($coverage['category']??'covered').'), complete requirements and any required fees received, and no decision within the prescribed time. Only ARTA can verify and declare it, upon the applicant\'s complaint.');
 }
 /** Return only a verified deadline for an already authorized applicant record. */
 public function applicantProcessingDeadline(string $kind,string $id): array {
  if(!in_array($kind,['appointment','queue'],true)
   || !\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_payload')
   || !\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_revision')) return ['status'=>'unavailable'];
  // A document-pickup visit has no processing of its own: show the original transaction's timing (same engine).
  if($kind==='queue'){
   $pickupRow=DB::table('queues')->where('id',$id)->first(['portal_payload']);
   $pickupData=$pickupRow&&$pickupRow->portal_payload?QueueData::read($pickupRow->portal_payload):[];
   if(!empty($pickupData['pickupTransactionId'])){
    $original=DB::table('shared_transactions')->where('id',$pickupData['pickupTransactionId'])->first(['queue_id']);
    return $original&&$original->queue_id&&$original->queue_id!==$id?$this->applicantProcessingDeadline('queue',$original->queue_id):['status'=>'unavailable','prescribedDeadlineStatus'=>'unavailable','unavailableReason'=>'not_available'];
   }
  }
  return DB::transaction(function()use($kind,$id){
   $s=$this->subject($kind,$id);
   $duration=is_array($s['snapshot']??null)?($s['snapshot']['processingDuration']??\App\Support\ArtaDuration::normalize(null,$s['snapshot']['processingTime']??null,$s['snapshot']['processingUnit']??null)):null;
   $assessment=is_array($s['snapshot']??null)?\App\Support\ArtaReadiness::statutoryAssessmentForService($s['snapshot']['classification']??null,$duration):null;
   $row=DB::table('personnel_assignments')->where('id',$s['key'])->first();
   if(!$row)return ['status'=>'unavailable','prescribedDeadlineStatus'=>'unavailable','unavailableReason'=>'not_started','statutoryLimitAssessment'=>$assessment];
   try{$payload=$this->evidencePayload($row,$s['key']);$timing=$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision);}
   catch(\Throwable){return ['status'=>'unavailable','unavailableReason'=>'not_available'];}
   $assessment=$timing['statutoryLimitAssessment']??$assessment;
   if(($timing['status']??null)!=='calculated'||in_array($timing['terminalStatus']??null,['Cancelled','Declined','Disapproved'],true))return ['status'=>'unavailable','prescribedDeadlineStatus'=>'unavailable','unavailableReason'=>$this->applicantUnavailableReason($s,$timing),'statutoryLimitAssessment'=>$assessment];
   $deadline=$timing['applicableDeadline']??$timing['correctedDeadline']??$timing['originalDeadline']??null;
   if(!is_string($deadline)||$deadline==='')return ['status'=>'unavailable','prescribedDeadlineStatus'=>'unavailable','unavailableReason'=>'not_available','statutoryLimitAssessment'=>$assessment];
   return ['status'=>'calculated','deadline'=>$deadline,'extended'=>!empty($timing['extendedDeadline'])&&$deadline===$timing['extendedDeadline'],'prescribedDeadlineStatus'=>'calculated','countingPolicyScope'=>$timing['countingPolicyScope']??null,'deadlineBasis'=>$timing['deadlineBasis']??null,'statutoryLimitAssessment'=>$assessment];
  });
 }
 /**
  * A fixed, applicant-safe explanation code. Internal staff reasons are never sent to visitors.
  * not_started: complete requirements (and any required payment) have not been recorded as received.
  */
 private function applicantUnavailableReason(array $s,array $timing): string {
  if(in_array($timing['terminalStatus']??null,['Cancelled','Declined','Disapproved'],true)||in_array($s['transactionStatus']??null,['Cancelled','Declined','Disapproved'],true))return 'ended';
  if(($timing['status']??null)==='review_required')return 'under_review';
  $reason=(string)($timing['reason']??'');
  if(preg_match('/requirements receipt evidence is unavailable|payment receipt evidence is unavailable|awaiting establishment|No established processing deadline/i',$reason))return 'not_started';
  return 'not_available';
 }
 /**
  * Completed, cancelled and disapproved work is never currently due or overdue; reports keep its historical outcome.
  * current: not completed and not ended. Matches the scheduled monitor's notification rule, so records saved before
  * lifecycle statuses existed still count while open. active: also has a recognised open lifecycle status (report totals).
  */
 private function lifecycleFlags(array $s,array $timing): array {
  $completed=!empty($timing['completedAt'])||($s['transactionStatus']??null)==='Completed';
  $terminal=in_array($s['transactionStatus']??null,['Cancelled','Declined','Disapproved'],true)||in_array($s['status']??null,['Cancelled','Declined'],true)||!empty($timing['timingStopped']);
  $active=!$completed&&!$terminal&&in_array($s['transactionStatus']??null,['Pending','Awaiting Requirements','Under Review','In Progress','Approved','Ready for Release'],true);
  return ['completed'=>$completed,'terminal'=>$terminal,'active'=>$active,'current'=>!$completed&&!$terminal];
 }
 private function monitoringState(array $timing): string {
  if(($timing['status']??null)==='review_required')return 'review_required';
  if(($timing['status']??null)!=='calculated')return 'unavailable';
  if(!empty($timing['completedAt']))return !empty($timing['overdue'])?'completed_beyond_deadline':'completed_within_deadline';
  if(!empty($timing['timingStopped']))return !empty($timing['overdue'])?'overdue':'within_deadline';
  if(!empty($timing['overdue']))return 'overdue';
  $deadline=$timing['applicableDeadline']??$timing['correctedDeadline']??$timing['originalDeadline']??null;
  if($deadline&&\Carbon\CarbonImmutable::parse($deadline)->setTimezone('Asia/Manila')->isSameDay(now()->setTimezone('Asia/Manila')))return 'due_today';
  $threshold=max(0,(int)config('services.arta_reminder_working_minutes',480));
  if($threshold>0&&isset($timing['remainingWorkingSeconds'])&&$timing['remainingWorkingSeconds']<=$threshold*60)return 'approaching';
  return 'within_deadline';
 }
 private function monitorVersion(array $payload): string {
  $stored=$payload['originalDeadline']??[];$corrections=$payload['deadlineCorrections']??[];$latest=$corrections?end($corrections):null;
  $extensions=$payload['extensionHistory']??[];$extension=$extensions?end($extensions):null;
  return hash('sha256',json_encode([$stored['establishedAt']??null,$stored['result']['deadline']??null,count($corrections),$latest['authorizedAt']??null,$latest['result']['deadline']??null,array_map(fn($entry)=>[$entry['startAt']??null,$entry['endAt']??null],$payload['suspensionHistory']??[]),($extension['effective']??false)?($extension['activatedAt']??null):null,($extension['effective']??false)?($extension['request']['proposedDeadline']??null):null],JSON_THROW_ON_ERROR));
 }
 public function monitorDeadlines(): array {
  if(!\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_payload')||!\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_revision'))throw new \RuntimeException('Receipt evidence storage is unavailable.');
  $checked=0;$created=0;$failed=0;
  // Ensure original visits without personnel or receipt evidence remain visible as unavailable.
  // Runs every minute: decrypt a record only while its own assignment row is still missing. Once that row exists the
  // insertOrIgnore below cannot change anything, so the stored payload (with its uploaded files) is not read again.
  $tracked=DB::table('personnel_assignments')->pluck('id')->flip();
  foreach(DB::table('shared_appointments')->pluck('id') as $appointmentId){if(\App\Support\SampleData::isId($appointmentId)||isset($tracked['appointment:'.$appointmentId]))continue;$row=DB::table('shared_appointments')->where('id',$appointmentId)->first(['id','payload']);if(!$row)continue;try{$data=json_decode(Crypt::decryptString($row->payload),true,512,JSON_THROW_ON_ERROR);$key=$data['assignmentKey']??'appointment:'.$row->id;if($key==='appointment:'.$row->id)DB::table('personnel_assignments')->insertOrIgnore(['id'=>$key,'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);}catch(\Throwable $e){$failed++;report($e);}}
  foreach(DB::table('queues')->whereNotNull('portal_payload')->pluck('id') as $queueId){if(\App\Support\SampleData::isId($queueId)||isset($tracked['queue:'.$queueId]))continue;$row=DB::table('queues')->where('id',$queueId)->first(['id','portal_payload']);if(!$row||!$row->portal_payload)continue;try{$data=QueueData::read($row->portal_payload);$key=$data['assignmentKey']??(!empty($data['appointmentId'])?'appointment:'.$data['appointmentId']:'queue:'.$row->id);if(empty($data['pickupTransactionId'])&&$key==='queue:'.$row->id)DB::table('personnel_assignments')->insertOrIgnore(['id'=>$key,'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);}catch(\Throwable $e){$failed++;report($e);}}
  foreach(DB::table('personnel_assignments')->orderBy('id')->pluck('id') as $key){
   if(\App\Support\SampleData::isId($key))continue; // Demonstration records are never ARTA-monitored.
   try{$result=DB::transaction(function()use($key){
    $s=$this->monitoringSubject($key,true);if(!$s)return ['checked'=>0,'created'=>0];
    $row=DB::table('personnel_assignments')->where('id',$key)->lockForUpdate()->first();if(!$row)return ['checked'=>0,'created'=>0];
    $payload=$this->evidencePayload($row,$key);$had=isset($payload['originalDeadline']);$timing=$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision);
    if(!$had&&isset($payload['originalDeadline']))SystemAudit::record((object)['id'=>null,'full_name'=>'System'],'Transactions','Established original ARTA deadline',$s['reference'],[['field'=>'Deadline','from'=>'','to'=>$timing['originalDeadline']]]);
    $state=$this->monitoringState($timing);$version=$this->monitorVersion($payload);$events=$payload['monitorEvents']??[];$created=0;
    $terminal=in_array($s['transactionStatus'],['Cancelled','Declined','Disapproved'],true)||in_array($s['status'],['Cancelled','Declined'],true);
    $targets=[];
    if(!$terminal&&in_array($state,['approaching','due_today','overdue'],true)&&$row->staff_id)$targets[]=[$row->staff_id,$state];
    if(!$terminal&&in_array($state,['overdue','review_required'],true))foreach(DB::table('staff_users')->where('role','SUPER_ADMIN')->where('is_active',true)->pluck('id') as $head)$targets[]=[$head,$state==='overdue'&&empty($row->staff_id)?'overdue_unassigned':$state];
    foreach($targets as [$recipient,$event]){
     $eventVersion=$state==='review_required'?$version.':'.$row->receipt_evidence_revision.':'.($payload['correctionRevision']??0):$version;
     $dedup=hash('sha256',$key.'|'.$eventVersion.'|'.$event.'|'.$recipient);
     if(isset($events[$dedup]))continue;
     $events[$dedup]=['id'=>$dedup,'recipientId'=>$recipient,'event'=>$event,'deadlineVersion'=>$version,'evidenceRevision'=>(int)$row->receipt_evidence_revision,'correctionRevision'=>(int)($payload['correctionRevision']??0),'at'=>now()->toIso8601String()];$created++;
    }
    if($created||(!$had&&isset($payload['originalDeadline']))){$payload['monitorEvents']=$events;
     DB::table('personnel_assignments')->where('id',$key)->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);}
    return ['checked'=>1,'created'=>$created];
   });$checked+=$result['checked'];$created+=$result['created'];}catch(\Throwable $e){$failed++;report($e);}
  }
  return ['checked'=>$checked,'events'=>$created,'failed'=>$failed];
 }
 /**
  * Demonstration records only (uniserve:sample-data extend). Establishes the original deadline from the sample's own
  * recorded evidence with the same calculation genuine records use, but creates no monitor notifications or alerts and never
  * touches a genuine record. Returns the monitoring state, or null when no deadline can be established.
  */
 public function establishDemonstrationDeadline(string $key): ?string {
  if(!\App\Support\SampleData::isId($key))throw new \InvalidArgumentException('Only demonstration records can be established here.');
  return DB::transaction(function()use($key){
   $s=$this->monitoringSubject($key,true);if(!$s||!\App\Support\SampleData::isId($s['id']))return null;
   $existing=DB::table('personnel_assignments')->where('id',$key)->lockForUpdate()->first();
   $payload=$this->evidencePayload($existing,$key);$had=isset($payload['originalDeadline']);
   $timing=$this->subjectTiming($s,$payload,(int)($existing->receipt_evidence_revision??0));
   if(!$had&&isset($payload['originalDeadline'])){
    if(!$existing)DB::table('personnel_assignments')->insert(['id'=>$key,'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
    DB::table('personnel_assignments')->where('id',$key)->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);
   }
   return isset($payload['originalDeadline'])?$this->monitoringState($timing):null;
  });
 }
 public function monitorIndex(Request $r){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);$items=[];$notifications=[];
  if(!\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_payload'))return response()->json(['transactions'=>[],'notifications'=>[]],503);
  foreach(DB::table('personnel_assignments')->orderBy('id')->get() as $row){
   try{
    $s=$this->monitoringSubject($row->id);if(!$s)continue;
    $this->evidenceSubject($actor,$s['kind'],$s['id']);
    $payload=$this->evidencePayload($row,$row->id);$had=isset($payload['originalDeadline']);$timing=$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision);if(!$had&&isset($payload['originalDeadline'])){$timing=['status'=>'unavailable','reason'=>'The original deadline is awaiting establishment.'];unset($payload['originalDeadline']);}$state=$this->monitoringState($timing);$version=$this->monitorVersion($payload);
    $items[]=['key'=>$row->id,'kind'=>$s['kind'],'id'=>$s['id'],'reference'=>$s['reference'],'state'=>$state,'current'=>$this->lifecycleFlags($s,$timing)['current'],'timing'=>$timing,'assignedId'=>$row->staff_id,'actions'=>$this->actionEligibility($s,$payload,$timing)];
    foreach($payload['monitorEvents']??[] as $event){if(($event['recipientId']??null)!==$actor->id)continue;if($actor->role==='ADMIN'&&$row->staff_id!==$actor->id)continue;
     $eventCurrent=empty($timing['timingStopped'])&&(($event['event']??null)===$state||(($event['event']??null)==='overdue_unassigned'&&$state==='overdue'&&!$row->staff_id));
     if(($event['event']??null)==='review_required')$eventCurrent=$eventCurrent&&($event['evidenceRevision']??-1)===(int)$row->receipt_evidence_revision&&($event['correctionRevision']??-1)===(int)($payload['correctionRevision']??0);
     $notifications[]=['id'=>$event['id'],'kind'=>$s['kind'],'transactionId'=>$s['id'],'reference'=>$s['reference'],'event'=>$event['event'],'at'=>$event['at'],'current'=>($event['deadlineVersion']??null)===$version&&$eventCurrent];
    }
   }catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){if(!in_array($e->getStatusCode(),[403,404,409],true))throw $e;}
  }
  usort($notifications,fn($a,$b)=>strcmp($b['at'],$a['at']));
  return response()->json(['transactions'=>$items,'notifications'=>$notifications])->header('Cache-Control','no-store, private');
 }
 public function dashboard(Request $r){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);
  $report=$r->isMethod('post');$filters=$r->validate(['from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d|after_or_equal:from','classification'=>'nullable|in:Simple,Complex,Highly Technical','service'=>'nullable|string|max:150','personnel'=>'nullable|string|max:80','transactionType'=>'nullable|in:walk-in,appointment','timing'=>'nullable|in:within_deadline,approaching,due_today,overdue,completed_within_deadline,completed_beyond_deadline,review_required,unavailable','scope'=>'nullable|in:summary,performance','format'=>$report?'required|in:preview,pdf,excel':'prohibited']);$summaryOnly=!$report&&($filters['scope']??null)==='summary';
  if(!\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_payload')||!\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_revision'))abort(503,'ARTA evidence storage is unavailable.');
  // Preload the encrypted source rows once. The former subject() calls re-read each row,
  // then the loop re-read its origin again, multiplying database round trips by record count.
  $serviceLabels=DB::table('service_catalog')->get(['key','payload'])->mapWithKeys(function($row){$data=json_decode($row->payload,true)??[];return [$row->key=>$data['label']??$row->key];})->all();
  $subjects=[];$originDataByKey=[];$queueDataByKey=[];foreach(DB::table('shared_appointments')->orderBy('created_at')->orderBy('id')->get() as $row){$s=$this->subject('appointment',$row->id,false,$row,$serviceLabels);$originDataByKey['appointment:'.$row->id]=$s['data'];if(empty($s['data']['pickupTransactionId'])&&empty($s['data']['pickupOfVisitId']))$subjects[$s['key']]=$s;}
  foreach(DB::table('queues')->whereNotNull('portal_payload')->orderBy('created_at')->orderBy('id')->get() as $row){$s=$this->subject('queue',$row->id,false,$row,$serviceLabels);$originDataByKey['queue:'.$row->id]=$s['data'];$queueDataByKey[$s['key']]=$s['data'];if(empty($s['queue']['pickupTransactionId'])&&empty($s['queue']['pickupOfVisitId']))$subjects[$s['key']]=$s;}
  $recordDataByQueue=[];foreach(DB::table('shared_transactions')->orderBy('created_at')->orderBy('id')->get() as $row){$s=$this->subject('transaction',$row->id,false,$row,$serviceLabels);$subjects[$s['key']]=$s;$recordDataByQueue[(string)$row->queue_id]??=$s['data'];}
  $this->recordDataByQueue=$recordDataByQueue;
  $assignments=DB::table('personnel_assignments')->get()->keyBy('id');$counts=['total'=>0,'active'=>0,'completed'=>0,'measurableCompleted'=>0,'assigned'=>0,'unassigned'=>0,'myAssigned'=>0,'pendingInProgress'=>0,'approaching'=>0,'due_today'=>0,'overdue'=>0,'cancelled'=>0,'disapproved'=>0,'activeOriginalBeyond'=>0,'completed_within_deadline'=>0,'completed_beyond_deadline'=>0,'review_required'=>0,'unavailable'=>0,'excludedCompleted'=>0,'unknownReceivedDate'=>0,'unknownCohortDate'=>0,'excludedUnknownDate'=>0,'pendingExtensions'=>0,'effectiveExtensions'=>0,'documentedDelays'=>0,'originalWithin'=>0,'originalBeyond'=>0,'statutoryLimitWithin'=>0,'statutoryLimitExceeds'=>0,'statutoryLimitNotAssessed'=>0,'localTestLimitComparisons'=>0];$currentCounts=['due_today'=>0,'overdue'=>0,'review_required'=>0];$services=[];$personnel=[];$availableServices=[];$availablePersonnel=[];$refs=[];$records=[];
  $counts+=['walkIn'=>0,'appointment'=>0,'awaitingRequirements'=>0,'awaitingRelease'=>0,'officiallyIssued'=>0,'endEventUnconfirmed'=>0,'automaticApprovalReview'=>0,'automaticApprovalPotential'=>0];
  // Four separate measurements (never mixed). Appointment waiting, queue waiting and on-site time are calendar time
  // between recorded visit events; ARTA processing time is working time from complete receipt to the end of processing.
  $measures=['appointmentWaiting'=>[0,0],'queueWaiting'=>[0,0],'artaProcessing'=>[0,0],'onSiteTime'=>[0,0],'documentCollection'=>[0,0]];
  $instant=static function($value){if(!is_string($value)||$value==='')return null;try{return \Carbon\CarbonImmutable::parse($value);}catch(\Throwable){return null;}};
  $privacy=[];foreach($subjects as $key=>$s){try{
   $confidential=$privacy[$s['serviceKey']]??=ServicePrivacy::confidential($s['serviceKey']);
   if($confidential){$allowed=match($s['kind']){'appointment'=>CaseAccess::canEditAppointment($actor,$s['row']),'queue'=>CaseAccess::canEdit($actor,CaseAccess::queueCaseId($s['queue'])),'transaction'=>CaseAccess::canEdit($actor,$s['id'])};abort_unless($allowed,403,'Confidential edit access is required.');}
   $assignment=$assignments->get($key);
   if($actor->role==='ADMIN'&&($assignment?->staff_id??null)!==$actor->id)continue;
   $availableServices[$s['serviceKey']]??=['serviceKey'=>$s['serviceKey'],'service'=>$s['service']?:$s['serviceKey']];
   if($actor->role==='SUPER_ADMIN'&&$assignment?->staff_id)$availablePersonnel[$assignment->staff_id]??=['id'=>$assignment->staff_id,'name'=>$assignment->staff_name??''];
   if(!empty($filters['personnel'])&&($assignment?->staff_id??null)!==$filters['personnel'])continue;
   $originData=$originDataByKey[$key]??$s['data'];
   $cohortInstant=null;$cohortDateSource=null;foreach([['receivedAt','receipt'],['createdAt','creation']] as [$field,$source]){if(empty($originData[$field]))continue;try{$cohortInstant=\Carbon\CarbonImmutable::parse($originData[$field])->setTimezone('Asia/Manila');$cohortDateSource=$source;break;}catch(\Throwable $e){}}
   $date=$cohortInstant?->toDateString();$unknownCohortDate=$date===null;
   $classification=$s['snapshot']['classification']??null;if(!empty($filters['classification'])&&$classification!==$filters['classification'])continue;if(!empty($filters['service'])&&$s['serviceKey']!==$filters['service'])continue;
   $intakeType=str_starts_with($key,'appointment:')?'appointment':'walk-in';if(!empty($filters['transactionType'])&&$intakeType!==$filters['transactionType'])continue;
   $payload=$this->evidencePayload($assignment,$key);$had=isset($payload['originalDeadline']);$timing=$this->subjectTiming($s,$payload,(int)($assignment->receipt_evidence_revision??0));if(!$had&&isset($payload['originalDeadline']))$timing=['status'=>'unavailable'];$state=$this->monitoringState($timing);['completed'=>$completed,'terminal'=>$terminal,'active'=>$active,'current'=>$current]=$this->lifecycleFlags($s,$timing);
   // Cancelled, disapproved and completed transactions keep their historical timing outcome in report rows,
   // but they are never currently due or overdue: the dashboard counters and their filtered lists share this rule.
   $currentTimingState=in_array($state,['approaching','due_today','overdue'],true);
   if(!empty($filters['timing'])&&($state!==$filters['timing']||($currentTimingState&&!$current)))continue;
   // Current deadline attention spans the selected reporting period. Build it during
   // this same deadline pass instead of rescanning every transaction in a second API call.
   if($state==='review_required'||($current&&in_array($state,['due_today','overdue'],true)))$currentCounts[$state]++;
   if($unknownCohortDate){$counts['unknownReceivedDate']++;$counts['unknownCohortDate']++;if(!empty($filters['from'])||!empty($filters['to'])){$counts['excludedUnknownDate']++;continue;}}
   if(!empty($filters['from'])&&$date<$filters['from']||!empty($filters['to'])&&$date>$filters['to'])continue;
   $cancelled=($s['transactionStatus']??null)==='Cancelled';$disapproved=in_array($s['transactionStatus']??null,['Declined','Disapproved'],true);$measurableCompleted=$completed&&in_array($state,['completed_within_deadline','completed_beyond_deadline'],true);$originalOutcomeAvailable=($timing['status']??null)==='calculated'&&array_key_exists('originalOverdue',$timing)&&$timing['originalOverdue']!==null;
   $statutoryAssessment=$timing['statutoryLimitAssessment']??null;
   if(!is_array($statutoryAssessment))$counts['statutoryLimitNotAssessed']++;
   elseif(($statutoryAssessment['scope']??null)==='local_test_only')$counts['localTestLimitComparisons']++;
   elseif(($statutoryAssessment['scope']??null)==='statutory_rule'||($statutoryAssessment['scope']??null)==='officially_confirmed'){
    if(($statutoryAssessment['status']??null)==='within_limit'||($statutoryAssessment['status']??null)==='within_cap')$counts['statutoryLimitWithin']++;
    elseif(($statutoryAssessment['status']??null)==='exceeds_cap')$counts['statutoryLimitExceeds']++;
    else $counts['statutoryLimitNotAssessed']++;
   }else $counts['statutoryLimitNotAssessed']++;
   $counts['total']++;$counts[$intakeType==='appointment'?'appointment':'walkIn']++;if(!$completed&&!$terminal&&($s['transactionStatus']??null)==='Awaiting Requirements')$counts['awaitingRequirements']++;if($completed&&!$terminal&&!empty($timing['awaitingRelease']))$counts['awaitingRelease']++;if(!$terminal&&in_array($timing['processingEndEvent']??null,['document_issued','document_sent'],true))$counts['officiallyIssued']++;if(!$terminal&&!empty($timing['completedAt'])&&($timing['endEventConfirmed']??true)===false)$counts['endEventUnconfirmed']++;if(in_array($timing['automaticApproval']['status']??null,['potentially_eligible','overdue_undetermined'],true))$counts['automaticApprovalReview']++;if(($timing['automaticApproval']['status']??null)==='potentially_eligible')$counts['automaticApprovalPotential']++;
   $addMeasure=static function(string $name,$from,$to)use(&$measures){if($from&&$to&&$to>=$from){$measures[$name][0]+=$to->getTimestamp()-$from->getTimestamp();$measures[$name][1]++;}};
   $queueData=$queueDataByKey[$key]??null;
   if($queueData){$arrivedAt=$instant($queueData['checkedInAt']??($intakeType==='walk-in'?($queueData['createdAt']??null):null));$addMeasure('queueWaiting',$arrivedAt,$instant($queueData['calledAt']??null));$addMeasure('onSiteTime',$arrivedAt,$instant($queueData['completedAt']??null));}
   if($intakeType==='appointment')$addMeasure('appointmentWaiting',$instant($originData['createdAt']??null),$instant($queueData['checkedInAt']??null));
   if(($timing['processingEndEvent']??null)==='document_issued')$addMeasure('documentCollection',$instant($timing['documentIssuedAt']??null),$instant($timing['releasedAt']??null));
   if($measurableCompleted&&is_int($timing['elapsedWorkingSeconds']??null)){$measures['artaProcessing'][0]+=$timing['elapsedWorkingSeconds'];$measures['artaProcessing'][1]++;}
   if($completed)$counts['completed']++;if($measurableCompleted)$counts['measurableCompleted']++;if($cancelled)$counts['cancelled']++;if($disapproved)$counts['disapproved']++;if($active)$counts['active']++;if($active&&$originalOutcomeAvailable&&$timing['originalOverdue'])$counts['activeOriginalBeyond']++;if(!$completed&&in_array($s['transactionStatus']??null,['Pending','In Progress'],true))$counts['pendingInProgress']++;if($assignment?->staff_id){$counts['assigned']++;if($assignment->staff_id===$actor->id)$counts['myAssigned']++;}else $counts['unassigned']++;
   if(in_array($state,['review_required','unavailable'],true))$counts[$state]++;elseif($completed&&in_array($state,['completed_within_deadline','completed_beyond_deadline'],true)){$counts[$state]++;if($originalOutcomeAvailable&&$timing['originalOverdue'])$counts['originalBeyond']++;elseif($originalOutcomeAvailable&&$timing['originalOverdue']===false)$counts['originalWithin']++;}elseif($active&&in_array($state,['approaching','due_today','overdue'],true))$counts[$state]++;
   if($completed&&!$measurableCompleted)$counts['excludedCompleted']++;
   if(!empty($payload['extensionRequest']))$counts['pendingExtensions']++;if(($timing['status']??null)==='calculated'&&!empty($timing['extendedDeadline']))$counts['effectiveExtensions']++;if(!empty($payload['delayHistory']))$counts['documentedDelays']++;
   if(!$summaryOnly){$name=$s['service']?:$s['serviceKey'];$services[$s['serviceKey']]??=['serviceKey'=>$s['serviceKey'],'service'=>$name,'total'=>0,'active'=>0,'completed'=>0,'measurable'=>0,'cancelled'=>0,'disapproved'=>0,'within'=>0,'beyond'=>0,'excluded'=>0];$group=&$services[$s['serviceKey']];$group['total']++;if($active)$group['active']++;if($completed)$group['completed']++;if($cancelled)$group['cancelled']++;if($disapproved)$group['disapproved']++;if($measurableCompleted)$group['measurable']++;if($completed){if($state==='completed_within_deadline')$group['within']++;elseif($state==='completed_beyond_deadline')$group['beyond']++;else $group['excluded']++;}unset($group);
    $staffId=$assignment?->staff_id??'';$personnel[$staffId]??=['id'=>$staffId,'name'=>$assignment?->staff_name??'Unassigned','total'=>0,'active'=>0,'completed'=>0,'measurable'=>0,'cancelled'=>0,'disapproved'=>0,'within'=>0,'beyond'=>0,'excluded'=>0];$group=&$personnel[$staffId];$group['total']++;if($active)$group['active']++;if($completed)$group['completed']++;if($cancelled)$group['cancelled']++;if($disapproved)$group['disapproved']++;if($measurableCompleted)$group['measurable']++;if($completed){if($state==='completed_within_deadline')$group['within']++;elseif($state==='completed_beyond_deadline')$group['beyond']++;else $group['excluded']++;}unset($group);}
   $ref=$originData['requestReference']??$originData['visitId']??$originData['code']??null;if($ref)$refs[$ref]=true;
   if($report){$corrections=$payload['deadlineCorrections']??[];$latest=$corrections?end($corrections):null;$input=$latest['input']??$payload['originalDeadline']['input']??[];$extensions=[];foreach($payload['extensionHistory']??[] as $extension){$notice=$extension['noticeStatus']??null;if(empty($extension['effective'])&&!empty($extension['noticeDedup'])){$n=DB::table('notification_outbox')->where('dedup_key',$extension['noticeDedup'])->first();$notice=$n?->status==='pending'?'queued':($n?->status??$notice);}$extensions[]=['decision'=>$extension['decision']??null,'reason'=>$extension['request']['reason']??null,'requestedBy'=>$extension['request']['requestedBy']??null,'decidedBy'=>$extension['decidedBy']??null,'decidedAt'=>$extension['decidedAt']??null,'effective'=>(bool)($extension['effective']??false),'noticeStatus'=>$notice,'originalDeadline'=>$extension['request']['originalDeadline']??null,'proposedDeadline'=>$extension['request']['proposedDeadline']??null];}if(!empty($payload['extensionRequest']))$extensions[]=['decision'=>'pending','reason'=>$payload['extensionRequest']['reason']??null,'requestedBy'=>$payload['extensionRequest']['requestedBy']??null,'effective'=>false,'noticeStatus'=>'not_sent','originalDeadline'=>$payload['extensionRequest']['originalDeadline']??null,'proposedDeadline'=>$payload['extensionRequest']['proposedDeadline']??null];$delays=array_map(fn($e)=>['reason'=>$e['reason']??null,'recordedBy'=>$e['recordedBy']??null,'recordedAt'=>$e['recordedAt']??null],$payload['delayHistory']??[]);
    $correctionHistory=[];$priorDeadline=$payload['originalDeadline']['result']['deadline']??null;foreach($payload['deadlineCorrectionHistory']??[] as $correction){$resultingDeadline=$correction['result']['deadline']??$priorDeadline;$correctionHistory[]=['decision'=>$correction['decision']??'unknown','decisionAt'=>$correction['authorizedAt']??null,'previousDeadline'=>$correction['previousDeadline']??$priorDeadline,'resultingDeadline'=>$resultingDeadline];$priorDeadline=$resultingDeadline;}
    $originalOutcome=$originalOutcomeAvailable?($completed?($timing['originalOverdue']?'late_at_completion':'within_at_completion'):($active?($timing['originalOverdue']?'past_original_deadline':'within_original_deadline'):null)):null;
    $records[]=['reference'=>$ref??$s['reference'],'intakeType'=>$intakeType,'service'=>$name,'serviceKey'=>$s['serviceKey'],'classification'=>$classification,'transactionType'=>$s['snapshot']['transactionType']??null,'personnel'=>$assignment?->staff_name,'receivedAt'=>$originData['receivedAt']??null,'cohortDate'=>$date,'cohortDateSource'=>$cohortDateSource,'unknownCohortDate'=>$unknownCohortDate,'requirementsReceivedAt'=>$input['requirementsReceivedAt']??null,'processingStart'=>$timing['processingStart']??null,'processingDuration'=>$s['snapshot']['processingDuration']??null,'processingTime'=>$timing['processingTime']??$s['snapshot']['processingTime']??null,'processingUnit'=>$timing['processingUnit']??$s['snapshot']['processingUnit']??null,'originalDeadline'=>$timing['originalDeadline']??null,'applicableDeadline'=>$timing['extendedDeadline']??$timing['correctedDeadline']??$timing['originalDeadline']??null,'correctedDeadline'=>$timing['correctedDeadline']??null,'extendedDeadline'=>$timing['extendedDeadline']??null,'prescribedDeadlineStatus'=>$timing['prescribedDeadlineStatus']??null,'countingPolicyScope'=>$timing['countingPolicyScope']??null,'deadlineBasis'=>$timing['deadlineBasis']??null,'statutoryLimitAssessment'=>$statutoryAssessment,'originalDeadlineOutcome'=>$originalOutcome,'originalDeadlineOverdueWorkingSeconds'=>$originalOutcomeAvailable?($timing['originalOverdueWorkingSeconds']??null):null,'currentlyOverdue'=>$active&&($timing['status']??null)==='calculated'?(bool)($timing['overdue']??false):null,'deadlineCorrectionHistory'=>$correctionHistory,'completedAt'=>$timing['completedAt']??null,'documentIssuedAt'=>$timing['documentIssuedAt']??null,'releasedAt'=>$timing['releasedAt']??null,'processingEndEvent'=>$timing['processingEndEvent']??null,'transactionStatus'=>$s['transactionStatus']??null,'timingStatus'=>$state,'timingReason'=>$timing['reason']??null,'elapsedWorkingSeconds'=>($timing['status']??null)==='calculated'?($timing['elapsedWorkingSeconds']??null):null,'overdueWorkingSeconds'=>($timing['status']??null)==='calculated'?($timing['overdueWorkingSeconds']??null):null,'extensions'=>$extensions,'delays'=>$delays];}
  }catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){if(!in_array($e->getStatusCode(),[403,404,409],true))throw $e;}}
  // Client satisfaction uses the current ARTA CSM questionnaire (CsmSurvey::summary, the same rule as the
  // Super Admin CSM report): percentage of SQD1-SQD8 answers rated 4 or 5 among answers that are not N/A.
  // Only complete current-version responses for transactions in this filtered, access-scoped cohort count,
  // once per original transaction. Historical star ratings are reported separately under "legacy" and never mixed in.
  $legacy=['count'=>0,'quality'=>null,'timeliness'=>null,'courtesy'=>null,'average'=>null,'services'=>[]];$sums=['quality'=>0,'timeliness'=>0,'courtesy'=>0,'average'=>0];$legacyServices=[];$feedback=[];$csmInScope=[];
  if(!$summaryOnly){$evaluation=app(SharedFlowController::class)->evaluationSummary($r)->getData(true);
   foreach($evaluation['csmResponses']??[] as $response){$ref=(string)($response['reference']??'');if($ref===''||empty($refs[$ref]))continue;$csmInScope[]=['questionnaireVersion'=>\App\Support\CsmSurvey::VERSION,'originalReference'=>$ref]+$response;}
   foreach($evaluation['responses'] as $response){if(empty($refs[$response['originalReference']??'']))continue;$legacy['count']++;foreach(['quality','timeliness','courtesy'] as $field)$sums[$field]+=$response[$field];$sums['average']+=$response['rating'];$name=$response['service']??'Service';$legacyServices[$name]??=['service'=>$name,'count'=>0,'sum'=>0];$legacyServices[$name]['count']++;$legacyServices[$name]['sum']+=$response['rating'];if($report)$feedback[]=$response;}}
  if($legacy['count'])foreach($sums as $field=>$sum)$legacy[$field]=round($sum/$legacy['count'],2);foreach($legacyServices as $item)$legacy['services'][]=['service'=>$item['service'],'count'=>$item['count'],'average'=>round($item['sum']/$item['count'],2)];
  $csm=\App\Support\CsmSurvey::summary($csmInScope);
  $csat=['questionnaireVersion'=>\App\Support\CsmSurvey::VERSION,'scoreBasis'=>'Share of SQD1-SQD8 answers rated Agree or Strongly Agree (4-5), excluding N/A','count'=>$csm['responses'],'overallScore'=>$csm['overallScore'],'overallRating'=>$csm['overallRating'],'overallValidAnswers'=>$csm['overallValidAnswers'],'overallAgreeAnswers'=>$csm['overallAgreeAnswers'],'services'=>array_map(static fn($service)=>['serviceKey'=>$service['serviceKey'],'service'=>$service['service'],'count'=>$service['responses'],'overallScore'=>$service['overallScore']],$csm['services']),'legacy'=>$legacy];
  $average=static fn(array $m)=>$m[1]?intdiv($m[0],$m[1]):null;
  $timeMeasures=['documentCollection'=>['averageSeconds'=>$average($measures['documentCollection']),'count'=>$measures['documentCollection'][1],'basis'=>'Calendar time from official issuance of a physical document to its release to the client. Not ARTA processing time.'],'appointmentWaiting'=>['averageSeconds'=>$average($measures['appointmentWaiting']),'count'=>$measures['appointmentWaiting'][1],'basis'=>'Calendar time from booking to the appointment check-in'],'queueWaiting'=>['averageSeconds'=>$average($measures['queueWaiting']),'count'=>$measures['queueWaiting'][1],'basis'=>'Calendar time from check-in (or walk-in registration at the office) to being called'],'artaProcessing'=>['averageWorkingSeconds'=>$average($measures['artaProcessing']),'count'=>$measures['artaProcessing'][1],'basis'=>'Working time from complete-application receipt to the end of processing (decision, document issuance or soft-copy sending), measurable completed transactions only'],'onSiteTime'=>['averageSeconds'=>$average($measures['onSiteTime']),'count'=>$measures['onSiteTime'][1],'basis'=>'Calendar time from check-in (or walk-in registration at the office) to the end of the visit']];
  $denominator=$counts['completed_within_deadline']+$counts['completed_beyond_deadline'];$result=['period'=>['basis'=>'Original request receipt or creation date, Philippine time','from'=>$filters['from']??null,'to'=>$filters['to']??null],'counts'=>$counts,'timeMeasures'=>$timeMeasures,'currentCounts'=>$currentCounts,'onTimeRate'=>$denominator?round(100*$counts['completed_within_deadline']/$denominator,1):null,'reliableCompleted'=>$denominator,'onTimeDenominator'=>$denominator,'onTimeDenominatorLabel'=>'Measurable completed transactions with calculable prescribed service deadlines and verified fulfillment evidence','services'=>array_values($services),'personnel'=>($actor->role==='SUPER_ADMIN'||$report)?array_values($personnel):[],'availableServices'=>array_values($availableServices),'availablePersonnel'=>array_values($availablePersonnel),'csat'=>$csat];
  if($report){$result+=['records'=>$records,'feedback'=>$feedback,'filters'=>array_intersect_key($filters,array_flip(['from','to','classification','service','personnel','timing','transactionType'])),'generatedAt'=>now()->toIso8601String(),'generatedBy'=>$actor->full_name];$changes=[['field'=>'Reporting period','from'=>$filters['from']??'All dates','to'=>$filters['to']??'All dates']];foreach(['classification','service','personnel','timing','transactionType'] as $field)if(!empty($filters[$field]))$changes[]=['field'=>ucfirst($field),'from'=>'All','to'=>$filters[$field]];SystemAudit::record($actor,'Transactions',match($filters['format']){'preview'=>'Generated ARTA report preview','pdf'=>'Prepared ARTA report for printing','excel'=>'Prepared ARTA report for Excel export'},null,$changes);}
  return response()->json($result)->header('Cache-Control','no-store, private');
 }
 public function extensionHistory(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);$s=$this->evidenceSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->first();$payload=$this->evidencePayload($row,$s['key']);
  $history=$payload['extensionHistory']??[];foreach($history as &$entry)if(!empty($entry['noticeDedup'])&&empty($entry['effective'])){$notice=DB::table('notification_outbox')->where('dedup_key',$entry['noticeDedup'])->first();$entry['noticeStatus']=$notice?->status==='pending'?'queued':($notice?->status??'not_sent');$entry['noticeSentAt']=$notice?->sent_at;}unset($entry);
  $timing=$row?$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision):['status'=>'unavailable'];$block=$this->extensionRequestBlock($s,$payload,$timing);
  return response()->json(['revision'=>(int)($payload['extensionRevision']??0),'request'=>$payload['extensionRequest']??null,'history'=>$history,'canRequest'=>$block===null,'unavailableReason'=>$block])->header('Cache-Control','no-store, private');
 }
 private function extensionReady(array $s,object $row,array &$payload,array $entry): void {
  $this->activeExtensionTiming($s,$row,$payload);
  $request=$entry['request'];abort_unless(($entry['decision']??null)==='approve'&&empty($entry['effective']),409,'An approved extension awaiting notice is required.');
   abort_if(($request['rules']['purpose']??null)==='synthetic_test'&&(!app()->environment('testing')||!config('services.arta_test_extension_fixture_enabled',false)),409,'Synthetic extension rules are disabled.');
  abort_if(now()->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($request['originalDeadline']))||now()->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($request['baseDeadline'])),409,'The processing period has expired.');
  abort_unless((int)$row->receipt_evidence_revision===(int)$request['evidenceRevision']&&(int)($payload['correctionRevision']??0)===(int)$request['correctionRevision'],409,'The evidence or deadline changed.');
 }
 public function queueExtensionNotice(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0']);
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d){
   $s=$this->lockExtensionSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);$history=$payload['extensionHistory']??[];$index=count($history)-1;$entry=$history[$index]??null;
   abort_unless($row&&$entry&&(int)($payload['extensionRevision']??0)===(int)$d['revision'],409,'Extension history changed. Refresh and try again.');$this->extensionReady($s,$row,$payload,$entry);
   $origin=$this->monitoringSubject($s['key']);$email=$origin['data']['email']??$s['data']['email']??null;
   if(!filter_var($email,FILTER_VALIDATE_EMAIL)&&str_starts_with($s['key'],'queue:')){$originRow=DB::table('queues')->where('id',substr($s['key'],6))->first();$originData=$originRow?QueueData::read($originRow->portal_payload):[];$email=$originData['email']??null;}
   if(!filter_var($email,FILTER_VALIDATE_EMAIL)&&str_starts_with($s['key'],'appointment:')){$originRow=DB::table('shared_appointments')->where('id',substr($s['key'],12))->first();$originData=$originRow?json_decode(Crypt::decryptString($originRow->payload),true):[];$email=$originData['email']??null;}
   abort_unless(filter_var($email,FILTER_VALIDATE_EMAIL),409,'A verified applicant email is unavailable; use the applicable alternative notice procedure.');
   abort_if(strlen($s['key'])>80,409,'The transaction reference is too long for notification storage.');
   $request=$entry['request'];$dedup=hash('sha256','arta-extension|'.$s['key'].'|'.$entry['decidedAt']);
   $body="A processing-period extension has been proposed for your request. It is not effective unless OSS confirms the required notice.\n\nRequest reference: ".$s['reference']."\nService: ".$s['service']."\nReason for extension: ".$request['reason']."\nOriginal deadline: ".$request['originalDeadline']."\nProposed extended deadline: ".$request['proposedDeadline']."\n\nPlease contact the Office of Student Services regarding acknowledgment of this written notice.";
   DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($email,'Processing-period extension notice',$body)+['visit_id'=>$s['key'],'scheduled_at'=>\Carbon\CarbonImmutable::parse($request['originalDeadline'])->utc(),'send_at'=>now(),'kind'=>'arta-extension','dedup_key'=>$dedup,'actor_id'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
   $notice=DB::table('notification_outbox')->where('dedup_key',$dedup)->lockForUpdate()->first();abort_unless($notice,409,'The notice could not be queued.');
   abort_if(in_array($notice->status,['sending','uncertain','superseded','cancelled'],true),409,'The notice transmission requires review before retrying.');
   if($notice->status==='failed')DB::table('notification_outbox')->where('id',$notice->id)->update(['status'=>'pending','attempts'=>0,'last_error'=>null,'updated_at'=>now()]);
   $history[$index]['noticeDedup']=$dedup;$history[$index]['noticeStatus']='queued';$payload['extensionHistory']=$history;$payload['extensionRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);SystemAudit::record($actor,'Transactions','Queued ARTA extension notice',$s['reference'],[]);
   return ['revision'=>$payload['extensionRevision'],'noticeStatus'=>$notice->status==='sent'?'sent':'queued'];
  }))->header('Cache-Control','no-store, private');
 }
 public function extensionNoticeValid(object $notice): bool {
  try{return DB::transaction(function()use($notice){$s=$this->monitoringSubject($notice->visit_id);if(!$s)return false;$s=$this->lockExtensionSubject((object)['role'=>'SUPER_ADMIN'],$s['kind'],$s['id']);$row=DB::table('personnel_assignments')->where('id',$notice->visit_id)->lockForUpdate()->first();if(!$row)return false;$payload=$this->evidencePayload($row,$s['key']);$history=$payload['extensionHistory']??[];$entry=$history?end($history):null;if(!$entry||($entry['noticeDedup']??null)!==$notice->dedup_key)return false;$this->extensionReady($s,$row,$payload,$entry);return true;});}catch(\Throwable $e){return false;}
 }
 public function effectiveExtensionNoticeValid(object $notice): bool {
  try{$row=DB::table('personnel_assignments')->where('id',$notice->visit_id)->first();if(!$row)return false;$payload=$this->evidencePayload($row,$notice->visit_id);$history=$payload['extensionHistory']??[];$entry=$history?end($history):null;return is_array($entry)&&($entry['effective']??false)===true&&hash_equals((string)($entry['effectiveNoticeDedup']??''),(string)$notice->dedup_key);}catch(\Throwable){return false;}
 }
 public function resolveExtensionNotice(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'SUPER_ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0','resolution'=>'required|in:retry,confirmed_sent','reason'=>'required|string|min:10|max:500','evidence'=>'required|string|min:10|max:1000','transmittedAt'=>'required_if:resolution,confirmed_sent|date|before_or_equal:now']);
  abort_if(mb_strlen(trim($d['reason']))<10||mb_strlen(trim($d['evidence']))<10,422,'Provide the review reason and supporting evidence.');
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d){
   $s=$this->lockExtensionSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);$history=$payload['extensionHistory']??[];$index=count($history)-1;$entry=$history[$index]??null;
   abort_unless($row&&$entry&&(int)($payload['extensionRevision']??0)===(int)$d['revision'],409,'Extension history changed. Refresh and try again.');$this->extensionReady($s,$row,$payload,$entry);
   $notice=empty($entry['noticeDedup'])?null:DB::table('notification_outbox')->where('dedup_key',$entry['noticeDedup'])->lockForUpdate()->first();abort_unless($notice&&$notice->status==='uncertain',409,'Only an uncertain transmission can be resolved.');
   $resolution=['resolution'=>$d['resolution'],'reason'=>trim($d['reason']),'evidence'=>trim($d['evidence']),'resolvedById'=>$actor->id,'resolvedBy'=>$actor->full_name,'resolvedAt'=>now()->toIso8601String()];
   if($d['resolution']==='confirmed_sent'){$transmitted=\Carbon\CarbonImmutable::parse($d['transmittedAt']);abort_unless($transmitted->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($entry['decidedAt']))&&$transmitted->lessThan(\Carbon\CarbonImmutable::parse($entry['request']['originalDeadline']))&&$transmitted->lessThan(\Carbon\CarbonImmutable::parse($entry['request']['baseDeadline'])),409,'Transmission must follow approval and precede the deadline.');$resolution['transmittedAt']=$transmitted->toIso8601String();$update=['status'=>'sent','sent_at'=>$transmitted->utc(),'last_error'=>null,'updated_at'=>now()];}
   else {$update=['status'=>'pending','attempts'=>0,'sent_at'=>null,'last_error'=>null,'updated_at'=>now()];}
   DB::table('notification_outbox')->where('id',$notice->id)->update($update);$entry['noticeResolutions'][]=$resolution;$entry['noticeStatus']=$d['resolution']==='retry'?'queued':'sent';$history[$index]=$entry;$payload['extensionHistory']=$history;$payload['extensionRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);SystemAudit::record($actor,'Transactions','Resolved uncertain ARTA notice',$s['reference'],[['field'=>'Resolution','from'=>'uncertain','to'=>$d['resolution']]]);
   return ['revision'=>$payload['extensionRevision'],'noticeStatus'=>$entry['noticeStatus']];
  }))->header('Cache-Control','no-store, private');
 }
 public function confirmExtensionNotice(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'SUPER_ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0','proof'=>'required|string|min:10|max:1000','transmittedAt'=>'sometimes|date|before_or_equal:now','channel'=>'sometimes|in:email,sms,other','infeasibility'=>'sometimes|string|min:10|max:1000','acknowledgmentAt'=>'sometimes|date|before_or_equal:now','acknowledgmentEvidence'=>'sometimes|string|min:10|max:1000']);$proof=trim($d['proof']);abort_if(mb_strlen($proof)<10,422,'Provide a specific notice evidence reference.');
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d,$proof){
   $s=$this->evidenceSubject($actor,$kind,$id,true);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);$history=$payload['extensionHistory']??[];$index=count($history)-1;$entry=$history[$index]??null;
   abort_unless($row&&$entry&&(int)($payload['extensionRevision']??0)===(int)$d['revision'],409,'Extension history changed. Refresh and try again.');$this->extensionReady($s,$row,$payload,$entry);
   $mode=$entry['request']['rules']['noticeMode']??null;
   if($mode==='signed'){$notice=empty($entry['noticeDedup'])?null:DB::table('notification_outbox')->where('dedup_key',$entry['noticeDedup'])->lockForUpdate()->first();abort_unless($notice&&$notice->status==='sent'&&$notice->sent_at,409,'Actual notice transmission must be recorded first.');abort_unless(!empty($d['acknowledgmentAt'])&&mb_strlen(trim($d['acknowledgmentEvidence']??''))>=10,422,'Record applicant acknowledgment time and signature evidence.');$transmitted=\Carbon\CarbonImmutable::parse($notice->sent_at,'UTC');$acknowledged=\Carbon\CarbonImmutable::parse($d['acknowledgmentAt']);abort_unless($acknowledged->greaterThanOrEqualTo($transmitted),422,'Applicant acknowledgment must follow notice transmission.');abort_unless($acknowledged->lessThan(\Carbon\CarbonImmutable::parse($entry['request']['originalDeadline']))&&$acknowledged->lessThan(\Carbon\CarbonImmutable::parse($entry['request']['baseDeadline'])),409,'Applicant acknowledgment must be recorded before the processing period expires.');$entry['noticeStatus']='acknowledged';$entry['noticeChannel']='email';$entry['applicantAcknowledgedAt']=$acknowledged->toIso8601String();$entry['applicantAcknowledgmentEvidence']=trim($d['acknowledgmentEvidence']);}
   else {abort_unless($mode==='alternative'&&!empty($d['transmittedAt'])&&!empty($d['channel'])&&mb_strlen(trim($d['infeasibility']??''))>=10,422,'Record the transmission, channel, and why a signed acknowledgment was not feasible.');$transmitted=\Carbon\CarbonImmutable::parse($d['transmittedAt']);$entry['noticeStatus']='alternative_proof';$entry['noticeChannel']=$d['channel'];$entry['acknowledgmentInfeasibility']=trim($d['infeasibility']);}
   abort_unless($transmitted->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($entry['decidedAt']))&&$transmitted->lessThan(\Carbon\CarbonImmutable::parse($entry['request']['originalDeadline']))&&$transmitted->lessThan(\Carbon\CarbonImmutable::parse($entry['request']['baseDeadline'])),409,'The notice transmission must follow approval and precede the deadline.');
   $entry['noticeTransmittedAt']=$transmitted->toIso8601String();$entry['noticeEvidence']=$proof;$entry['noticeConfirmedById']=$actor->id;$entry['noticeConfirmedBy']=$actor->full_name;$entry['activatedAt']=now()->toIso8601String();$entry['effective']=true;$history[$index]=$entry;$payload['extensionHistory']=$history;$payload['extensionRevision']=(int)$d['revision']+1;
   $requestData=$entry['request'];$email=$s['data']['email']??null;
   if(filter_var($email,FILTER_VALIDATE_EMAIL)){
    $dedup=hash('sha256','arta-extension-effective|'.$s['key'].'|'.$entry['decidedAt']);
    $entry['effectiveNoticeDedup']=$dedup;$history[$index]=$entry;$payload['extensionHistory']=$history;
    $body="Your service-processing deadline has been updated following notice of the approved extension.\n\nRequest reference: ".$s['reference']."\nService: ".$s['service']."\nReason for extension: ".$requestData['reason']."\nUpdated service-processing deadline: ".$requestData['proposedDeadline']."\n\nOffice of Student Services";
    DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($email,'Updated service-processing deadline',$body)+['visit_id'=>$s['key'],'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'arta-extension-effective','dedup_key'=>$dedup,'actor_id'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
   }
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);SystemAudit::record($actor,'Transactions','Confirmed ARTA extension notice evidence',$s['reference'],[['field'=>'Extended deadline','from'=>$entry['request']['baseDeadline'],'to'=>$entry['request']['proposedDeadline']]]);
   return ['revision'=>$payload['extensionRevision'],'extension'=>$entry];
  }))->header('Cache-Control','no-store, private');
 }
 public function requestExtension(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0','reason'=>'required|string|min:10|max:500','evidence'=>'required|string|min:10|max:1000','deadline'=>'prohibited','proposedDeadline'=>'prohibited','duration'=>'prohibited','days'=>'prohibited']);$reason=trim($d['reason']);$evidence=trim($d['evidence']);abort_if(mb_strlen($reason)<10||mb_strlen($evidence)<10,422,'Provide a specific reason and supporting evidence.');
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d,$reason,$evidence){
   $s=$this->lockExtensionSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);
   abort_unless($row&&isset($payload['originalDeadline']),409,'An established original deadline is required.');abort_unless((int)($payload['extensionRevision']??0)===(int)$d['revision'],409,'Extension history changed. Refresh and try again.');
   $timing=$this->activeExtensionTiming($s,$row,$payload);
   if($block=$this->extensionRequestBlock($s,$payload,$timing))abort(409,$block);
   $base=$timing['suspensionAdjustedDeadline']??$timing['correctedDeadline']??$timing['originalDeadline'];$original=$payload['originalDeadline'];$rules=$this->extensionRulesFor($original);
   $corrections=$payload['deadlineCorrections']??[];$current=$corrections?end($corrections):$original;$proposal=\App\Support\ArtaDeadlineCalculator::extension($current['input'],$base);abort_unless(($proposal['status']??null)==='calculated',409,$this->extensionProposalMessage($proposal['reason']??null));
   $payload['extensionRequest']=['status'=>'pending_review','reason'=>$reason,'evidence'=>$evidence,'requestedById'=>$actor->id,'requestedBy'=>$actor->full_name,'requestedAt'=>now()->toIso8601String(),'originalDeadline'=>$original['result']['deadline'],'baseDeadline'=>$base,'proposedDeadline'=>$proposal['deadline'],'rules'=>$rules,'evidenceRevision'=>(int)$row->receipt_evidence_revision,'correctionRevision'=>(int)($payload['correctionRevision']??0)];$payload['extensionRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);SystemAudit::record($actor,'Transactions','Requested ARTA processing extension',$s['reference'],[['field'=>'Reason','from'=>'','to'=>$reason]]);
   return ['revision'=>$payload['extensionRevision'],'request'=>$payload['extensionRequest']];
  }))->header('Cache-Control','no-store, private');
 }
 public function decideExtension(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'SUPER_ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0','decision'=>'required|in:approve,reject','reason'=>'required|string|min:10|max:500']);$reason=trim($d['reason']);abort_if(mb_strlen($reason)<10,422,'Provide a specific decision reason.');
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d,$reason){
   $s=$this->lockExtensionSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);$request=$payload['extensionRequest']??null;
   abort_unless($row&&$request,409,'There is no pending extension request.');abort_unless((int)($payload['extensionRevision']??0)===(int)$d['revision'],409,'Extension history changed. Refresh and try again.');
   if($d['decision']==='approve'){
    $this->activeExtensionTiming($s,$row,$payload);
    abort_if(now()->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($request['originalDeadline']))||now()->greaterThanOrEqualTo(\Carbon\CarbonImmutable::parse($request['baseDeadline'])),409,'The processing period has expired.');
    abort_unless((int)$row->receipt_evidence_revision===$request['evidenceRevision']&&(int)($payload['correctionRevision']??0)===$request['correctionRevision'],409,'Evidence or deadline changed. Reject this request and submit a new one.');
   }
   $decision=['decision'=>$d['decision'],'reason'=>$reason,'decidedById'=>$actor->id,'decidedBy'=>$actor->full_name,'decidedAt'=>now()->toIso8601String(),'request'=>$request,'noticeStatus'=>$d['decision']==='approve'?'not_sent':null,'effective'=>false];$payload['extensionHistory'][]=$decision;unset($payload['extensionRequest']);$payload['extensionRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);SystemAudit::record($actor,'Transactions',$d['decision']==='approve'?'Approved ARTA extension pending notice':'Rejected ARTA extension request',$s['reference'],[['field'=>'Reason','from'=>'','to'=>$reason]]);
   return ['revision'=>$payload['extensionRevision'],'decision'=>$decision];
  }))->header('Cache-Control','no-store, private');
 }
 public function delayHistory(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);
  $s=$this->evidenceSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->first();$payload=$this->evidencePayload($row,$s['key']);$timing=$this->subjectTiming($s,$payload,(int)($row->receipt_evidence_revision??0));
  $history=array_map(fn($entry)=>$entry+['actualCompletionAt'=>$timing['completedAt']??null,'actualOverdueWorkingSeconds'=>$timing['overdueWorkingSeconds']??null],$payload['delayHistory']??[]);
  $block=$this->delayDocumentationBlock($payload,$timing);
  return response()->json(['revision'=>(int)($payload['delayRevision']??0),'history'=>$history,'timing'=>$timing,'canDocument'=>$block===null,'unavailableReason'=>$block])->header('Cache-Control','no-store, private');
 }
 public function recordDelay(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0','reason'=>'required|string|min:10|max:500','evidence'=>'required|string|min:10|max:1000']);
  $reason=trim($d['reason']);$evidence=trim($d['evidence']);abort_if(mb_strlen($reason)<10||mb_strlen($evidence)<10,422,'Provide a specific delay reason and supporting evidence.');
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d,$reason,$evidence){
   $s=$this->evidenceSubject($actor,$kind,$id,true);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);
   abort_unless($row&&isset($payload['originalDeadline']),409,'An established original deadline is required.');
   abort_unless((int)($payload['delayRevision']??0)===(int)$d['revision'],409,'Delay history changed. Refresh and try again.');
   $timing=$this->subjectTiming($s,$payload,(int)$row->receipt_evidence_revision);
   if($block=$this->delayDocumentationBlock($payload,$timing))abort(409,$block);
   $record=['reference'=>$s['reference'],'originalDeadline'=>$timing['originalDeadline'],'correctedDeadline'=>$timing['correctedDeadline']??null,'extendedDeadline'=>$timing['extendedDeadline']??null,'applicableDeadline'=>$timing['applicableDeadline']??($timing['correctedDeadline']??$timing['originalDeadline']),'reason'=>$reason,'evidence'=>$evidence,'recordedById'=>$actor->id,'recordedBy'=>$actor->full_name,'recordedAt'=>now()->toIso8601String(),'overdueAtRecord'=>$timing['overdue']??null,'overdueWorkingSecondsAtRecord'=>$timing['overdueWorkingSeconds']??null];
   $payload['delayHistory'][]=$record;$payload['delayRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);
   SystemAudit::record($actor,'Transactions','Documented ARTA processing delay',$s['reference'],[['field'=>'Reason','from'=>'','to'=>$reason]]);
   return ['revision'=>$payload['delayRevision'],'delay'=>$record];
  }))->header('Cache-Control','no-store, private');
 }
 public function suspensionHistory(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);
  $s=$this->evidenceSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->first();$payload=$this->evidencePayload($row,$s['key']);
  $history=$payload['suspensionHistory']??[];foreach($history as &$entry)if(!empty($entry['notificationDedup'])){$notice=DB::table('notification_outbox')->where('dedup_key',$entry['notificationDedup'])->first();if($notice){$entry['notificationStatus']=$notice->status;$entry['notificationSentAt']=$notice->sent_at;}}unset($entry);
  return response()->json(['revision'=>(int)($payload['suspensionRevision']??0),'history'=>$history,'deadlineAdjustmentApplied'=>collect($history)->contains(fn($entry)=>!empty($entry['deadlineAdjustmentApplied']))])->header('Cache-Control','no-store, private');
 }
 public function recordSuspension(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r);abort_unless((bool)($actor->arta_agency_head??false)&&mb_strlen(trim($actor->arta_authority_reference??''))>=8&&mb_strlen(trim($actor->arta_authority_designation??''))>=3,403,'Only the specifically designated agency head may authorize a processing suspension.');
  $d=$r->validate(['revision'=>'required|integer|min:0','circumstance'=>'required|in:disaster_document_damage,system_failure','startAt'=>'required|date|before_or_equal:now','endAt'=>'required|date|after:startAt|before_or_equal:now','supportingEvidence'=>'required|string|min:10|max:1000','authorizationReference'=>'required|string|min:8|max:500','agencyHeadCertificationReference'=>'required_if:circumstance,system_failure|string|min:8|max:500']);
  foreach(['supportingEvidence','authorizationReference','agencyHeadCertificationReference'] as $field)if(isset($d[$field]))$d[$field]=trim($d[$field]);
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d){
   $s=$this->evidenceSubject($actor,$kind,$id,true);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);
   abort_unless($row&&(int)($payload['suspensionRevision']??0)===(int)$d['revision'],409,'Suspension history changed. Refresh and try again.');
   $start=\Carbon\CarbonImmutable::parse($d['startAt']);$end=\Carbon\CarbonImmutable::parse($d['endAt']);
   foreach($payload['suspensionHistory']??[] as $prior)abort_if($start->lt(\Carbon\CarbonImmutable::parse($prior['endAt']))&&$end->gt(\Carbon\CarbonImmutable::parse($prior['startAt'])),409,'Suspension intervals cannot overlap.');
   $record=['circumstance'=>$d['circumstance'],'startAt'=>$start->toIso8601String(),'endAt'=>$end->toIso8601String(),'supportingEvidence'=>$d['supportingEvidence'],'authorizationReference'=>$d['authorizationReference'],'agencyHeadCertificationReference'=>$d['agencyHeadCertificationReference']??null,'authorizedById'=>$actor->id,'authorizedBy'=>$actor->full_name,'authorizedDesignation'=>$actor->arta_authority_designation,'authorityRecordReference'=>$actor->arta_authority_reference,'recordedAt'=>now()->toIso8601String(),'deadlineAdjustmentApplied'=>false];
   $candidate=$payload;$candidate['suspensionHistory'][]=$record;$candidateTiming=$this->subjectTiming($s,$candidate,(int)$row->receipt_evidence_revision);
   if(($candidateTiming['status']??null)==='calculated'&&!empty($candidateTiming['suspensionAdjustedDeadline'])){$record['deadlineAdjustmentApplied']=true;$record['adjustedDeadline']=$candidateTiming['suspensionAdjustedDeadline'];}
   $email=$s['data']['email']??null;abort_unless(filter_var($email,FILTER_VALIDATE_EMAIL),409,'A usable applicant email is required to record the suspension notice.');
   $deadlineNotice=!empty($record['deadlineAdjustmentApplied'])?"The applicable processing deadline is now ".$record['adjustedDeadline']." under the captured statutory rule version.":"The applicable processing deadline is not adjusted because the transaction does not have sufficient verified inputs for a calculation.";
   $body="The Office of Student Services recorded a temporary processing suspension for a qualifying system circumstance.\n\nTransaction reference: ".$s['reference']."\nCircumstance: ".($d['circumstance']==='system_failure'?'Computerized processing failure':'Disaster-related document damage or destruction')."\nRecorded interval: ".$record['startAt']." to ".$record['endAt']."\n".$deadlineNotice."\n\nOffice of Student Services";$dedup=hash('sha256','arta-suspension|'.$s['key'].'|'.$record['startAt'].'|'.$record['endAt']);DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($email,'Processing interruption notice',$body)+['visit_id'=>$s['key'],'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'arta-suspension','dedup_key'=>$dedup,'actor_id'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);$record['notificationDedup']=$dedup;$record['notificationStatus']=DB::table('notification_outbox')->where('dedup_key',$dedup)->value('status');abort_unless($record['notificationStatus'],500,'Applicant notice could not be queued.');
   $payload['suspensionHistory'][]=$record;$payload['suspensionRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);SystemAudit::record($actor,'Transactions','Recorded qualifying processing suspension',$s['reference'],[['field'=>'Circumstance','from'=>'','to'=>$d['circumstance']]]);
   return ['revision'=>$payload['suspensionRevision'],'suspension'=>$record,'deadlineAdjustmentApplied'=>$record['deadlineAdjustmentApplied']];
  }))->header('Cache-Control','no-store, private');
 }
 public function deadlineCorrectionInfo(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);
  $s=$this->evidenceSubject($actor,$kind,$id);$row=DB::table('personnel_assignments')->where('id',$s['key'])->first();$payload=$this->evidencePayload($row,$s['key']);
  $block=$this->correctionReportBlock($payload);
  return response()->json(['revision'=>(int)($payload['correctionRevision']??0),'evidenceRevision'=>(int)($row->receipt_evidence_revision??0),'evidence'=>$payload['history'],'original'=>$payload['originalDeadline']??null,'request'=>$payload['deadlineRequest']??null,'history'=>$payload['deadlineCorrectionHistory']??[],'eligibleEvidence'=>$this->correctionEligibleIndexes($payload),'canReport'=>$block===null,'unavailableReason'=>$block])->header('Cache-Control','no-store, private');
 }
 public function reportDeadlineCorrection(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0','evidenceRevision'=>'required|integer|min:0','evidenceIndex'=>'required|integer|min:0','reason'=>'required|string|min:10|max:500','supportingEvidence'=>'required|string|min:10|max:1000']);
  abort_if(mb_strlen(trim($d['reason']))<10||mb_strlen(trim($d['supportingEvidence']))<10,422,'Provide a specific reason and supporting evidence.');
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d){
   $s=$this->evidenceSubject($actor,$kind,$id,true);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);
   abort_unless($row&&isset($payload['originalDeadline']),409,'An original deadline is required.');
   abort_unless((int)($payload['correctionRevision']??0)===(int)$d['revision']&&(int)$row->receipt_evidence_revision===(int)$d['evidenceRevision'],409,'Evidence or correction history changed. Refresh and try again.');
   abort_if(!empty($payload['deadlineRequest']),409,'A correction request is already pending.');
   $entry=$payload['history'][$d['evidenceIndex']]??null;$original=$payload['originalDeadline'];
   if($block=$this->correctionEvidenceBlock($entry,$payload))abort($block[0],$block[1]);
   $payload['deadlineRequest']=['evidenceIndex'=>(int)$d['evidenceIndex'],'evidence'=>$entry,'evidenceRevision'=>(int)$row->receipt_evidence_revision,'reason'=>trim($d['reason']),'supportingEvidence'=>trim($d['supportingEvidence']),'reportedById'=>$actor->id,'reportedBy'=>$actor->full_name,'reportedAt'=>now()->toIso8601String()];
   $payload['correctionRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);
   SystemAudit::record($actor,'Transactions','Reported ARTA deadline calculation evidence',$s['reference'],[['field'=>'Reason','from'=>'','to'=>trim($d['reason'])]]);
   return ['revision'=>$payload['correctionRevision'],'request'=>$payload['deadlineRequest']];
  }))->header('Cache-Control','no-store, private');
 }
 public function decideDeadlineCorrection(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'SUPER_ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0','evidenceRevision'=>'required|integer|min:0','decision'=>'required|in:authorize,reject','reason'=>'required|string|min:10|max:500','supportingEvidence'=>'required|string|min:10|max:1000']);
  abort_if(mb_strlen(trim($d['reason']))<10||mb_strlen(trim($d['supportingEvidence']))<10,422,'Provide a specific decision reason and supporting evidence.');
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d){
   $s=$this->evidenceSubject($actor,$kind,$id,true);$row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();$payload=$this->evidencePayload($row,$s['key']);$pending=$payload['deadlineRequest']??null;$original=$payload['originalDeadline']??null;
   abort_unless($row&&$pending&&$original,409,'There is no pending correction request.');
   abort_unless((int)($payload['correctionRevision']??0)===(int)$d['revision'],409,'Correction history changed. Refresh and try again.');
   $record=['decision'=>$d['decision'],'request'=>$pending,'reason'=>trim($d['reason']),'supportingEvidence'=>trim($d['supportingEvidence']),'authorizedById'=>$actor->id,'authorizedBy'=>$actor->full_name,'authorizedAt'=>now()->toIso8601String()];
   if($d['decision']==='authorize'){
    abort_unless((int)$row->receipt_evidence_revision===(int)$d['evidenceRevision']&&(int)$pending['evidenceRevision']===(int)$row->receipt_evidence_revision,409,'Evidence changed. Reject this request and submit a new one.');
    abort_unless(($payload['history'][$pending['evidenceIndex']]??null)===$pending['evidence'],409,'The referenced evidence changed.');
    abort_if((int)($s['data']['transferRevision']??0)!==(int)$original['transferRevision'],409,'Transferred services require separate review.');
     $history=$payload['deadlineCorrections']??[];$base=$history?end($history):$original;$entry=$pending['evidence'];$input=$base['input'];$field=$entry['kind']==='payment'?'paymentReceivedAt':'requirementsReceivedAt';
    $resolvedKinds=[$entry['kind']];foreach($history as $prior)$resolvedKinds[]=$prior['request']['evidence']['kind']??null;
    foreach($this->evidenceConflicts($payload['history']) as $group){$conflict=$payload['history'][$group[0]];abort_if(($conflict['serviceKey']??null)===($original['input']['service']['serviceKey']??null)&&($conflict['transferRevision']??null)===($original['transferRevision']??0)&&!in_array($conflict['kind']??null,$resolvedKinds,true),409,'Other conflicting receipt evidence requires review first.');}
    foreach($payload['history'] as $item)abort_if(!is_array($item)||!empty($item['unverified']),409,'Unverified receipt evidence requires review first.');
    foreach($this->legacyRecords($s) as $entries)foreach($entries as $legacy)abort_unless(is_array($legacy)&&in_array($this->evidenceFingerprint($legacy),$payload['legacyFingerprints']??[],true),409,'Reconcile legacy receipt evidence first.');
    abort_if($entry['kind']==='payment'&&($input['service']['paymentRequirement']??null)!=='required',422,'Payment is not required for this calculation.');
    $input[$field]=$entry['eventAt'];$input['legacyDeadlineEstablished']=($base['result']['status']??null)==='calculated';$input['asOf']=now()->toIso8601String();$input['completedAt']=($t=$this->subjectTerminalEvent($s))?$t['at']:($this->processingEnd($this->endData($s))['at']??null);
    $result=\App\Support\ArtaDeadlineCalculator::calculate($input);abort_unless(($result['status']??null)==='calculated',422,$result['reason']??'The correction cannot be calculated.');
    abort_if($result['deadline']===$base['result']['deadline'],409,'The evidence does not change the deadline.');
    $evidence=$base['evidence'];$evidence[$entry['kind']]=$entry;
    $record+=['previousDeadline'=>$base['result']['deadline'],'input'=>$input,'result'=>$result,'evidence'=>$evidence,'evidenceRevision'=>(int)$row->receipt_evidence_revision];$payload['deadlineCorrections'][]=$record;
   }
   $payload['deadlineCorrectionHistory'][]=$record;unset($payload['deadlineRequest']);$payload['correctionRevision']=(int)$d['revision']+1;
   DB::table('personnel_assignments')->where('id',$s['key'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()]);
   SystemAudit::record($actor,'Transactions',$d['decision']==='authorize'?'Authorized ARTA deadline calculation correction':'Rejected ARTA deadline calculation correction',$s['reference'],[['field'=>'Deadline','from'=>$record['previousDeadline']??'','to'=>$record['result']['deadline']??''],['field'=>'Reason','from'=>'','to'=>trim($d['reason'])]]);
   return ['revision'=>$payload['correctionRevision'],'decision'=>$record];
  }))->header('Cache-Control','no-store, private');
 }
 /** The original request's reference and submission time: the earliest moment any receipt event can have happened. */
 private function originalRequest(array $s): array {
  $reference=$s['reference'];$receivedAt=$s['data']['receivedAt']??null;
  if(str_starts_with($s['key'],'appointment:')){$origin=DB::table('shared_appointments')->where('id',substr($s['key'],12))->first();if($origin){$original=json_decode(Crypt::decryptString($origin->payload),true);$reference=$original['requestReference']??$original['code']??$reference;$receivedAt=$original['receivedAt']??$receivedAt;}}
  elseif(str_starts_with($s['key'],'queue:')){$origin=DB::table('queues')->where('id',substr($s['key'],6))->first();if($origin&&$origin->portal_payload){$original=QueueData::read($origin->portal_payload);$reference=$original['visitId']??$reference;$receivedAt=$original['receivedAt']??$receivedAt;}}
  return ['reference'=>$reference,'receivedAt'=>is_string($receivedAt)&&$receivedAt!==''?$receivedAt:null];
 }
 public function evidence(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');$s=$this->evidenceSubject($actor,$kind,$id);
  $row=DB::table('personnel_assignments')->where('id',$s['key'])->first();$payload=$this->evidencePayload($row,$s['key']);
  $legacy=$this->legacyRecords($s);$pending=false;foreach($legacy as $entries)foreach($entries as $entry)if(!is_array($entry)||!in_array($this->evidenceFingerprint($entry),$payload['legacyFingerprints']??[],true))$pending=true;
  $conflicts=$this->evidenceConflicts($payload['history']);
  $needsReview=$pending||!empty($conflicts)||collect($payload['history'])->contains(fn($entry)=>!is_array($entry)||!empty($entry['unverified']));
  $timing=$this->transactionTiming($r,$kind,$id)->getData(true)['artaTiming'];
   $requirementsSnapshot=$s['data']['requirementsSnapshot']??null;
   $requirementsCount=is_array($requirementsSnapshot)&&is_array($requirementsSnapshot['requirements']??null)?count($requirementsSnapshot['requirements']):null;
   $paymentRequirement=($s['snapshot']['serviceKey']??null)===$s['serviceKey']?($s['snapshot']['paymentRequirement']??'unverified'):'unverified';
   $paymentState=$paymentRequirement==='required'?\App\Support\PaymentReceiptEvidence::state($s['key'],$s['serviceKey'],$s['data']):['status'=>$paymentRequirement==='not_required'?'not_required':'unverified','receivedAt'=>null];
   return response()->json(['revision'=>(int)($row->receipt_evidence_revision??0),'history'=>$payload['history'],'legacyPending'=>$pending,'conflicts'=>$conflicts,'needsReview'=>$needsReview,'transferRevision'=>(int)($s['data']['transferRevision']??0),'serviceKey'=>$s['serviceKey'],'paymentRequirement'=>$paymentRequirement,'paymentStatus'=>$paymentState['status'],'paymentReceivedAt'=>$paymentState['receivedAt'],'requirementsCount'=>$requirementsCount,'requestSubmittedAt'=>$this->originalRequest($s)['receivedAt'],'artaTiming'=>$timing])->header('Cache-Control','no-store, private');
 }
 public function reconcileEvidence(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');$d=$r->validate(['revision'=>'required|integer|min:0']);
  return response()->json(DB::transaction(function()use($actor,$kind,$id,$d){
   $s=$this->evidenceSubject($actor,$kind,$id,true);$legacy=$this->legacyRecords($s);
   DB::table('personnel_assignments')->insertOrIgnore(['id'=>$s['key'],'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
   $row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();abort_unless((int)$row->receipt_evidence_revision===(int)$d['revision'],409,'Evidence changed. Refresh before reconciling.');
   $payload=$this->evidencePayload($row,$s['key']);$seen=$payload['legacyFingerprints']??[];$added=0;
   foreach($legacy as $recordId=>$entries)foreach($entries as $entry){
    abort_unless(is_array($entry),409,'Legacy evidence is malformed and requires review.');
    $fingerprint=$this->evidenceFingerprint($entry);if(in_array($fingerprint,$seen,true))continue;
    $matching=false;foreach($payload['history'] as $existing)if(is_array($existing)&&$this->evidenceFingerprint($existing)===$fingerprint){$matching=true;break;}
    if(!$matching){$entry['legacyRecordId']=$recordId;$entry['unverified']=empty($entry['eventAt'])||empty($entry['recordedBy'])||empty($entry['serviceKey'])||!isset($entry['transferRevision'])||!is_array($entry['requirementsSnapshot']??null);$payload['history'][]=$entry;$added++;}
    $seen[]=$fingerprint;
   }
   if($seen!==($payload['legacyFingerprints']??[])){$payload['legacyFingerprints']=$seen;$updated=DB::table('personnel_assignments')->where('id',$s['key'])->where('receipt_evidence_revision',$d['revision'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'receipt_evidence_revision'=>$d['revision']+1,'updated_at'=>now()]);abort_unless($updated===1,409,'Evidence changed. Refresh before reconciling.');SystemAudit::record($actor,'Transactions','Reconciled receipt evidence',$s['reference'],[['field'=>'Legacy entries preserved','from'=>'','to'=>(string)$added]]);$d['revision']++;}
   return ['revision'=>$d['revision'],'added'=>$added,'conflicts'=>$this->evidenceConflicts($payload['history'])];
  }));
 }
 public function recordEvidence(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');
  $d=$r->validate(['kind'=>'required|in:requirements,payment,acceptance','eventAt'=>'required|date|before_or_equal:now','evidence'=>'required|string|min:10|max:1000','revision'=>'required|integer|min:0','transferRevision'=>'sometimes|integer|min:0','correctionOf'=>'sometimes|integer|min:0','reason'=>'required_with:correctionOf|string|min:5|max:500']);
  $evidence=trim($d['evidence']);abort_if(mb_strlen($evidence)<10,422,'Provide a specific evidence reference.');
  $result=DB::transaction(function()use($actor,$kind,$id,$d,$evidence){
   $s=$this->evidenceSubject($actor,$kind,$id,true);$data=$s['data'];$snapshot=$s['snapshot'];
   $transferRevision=(int)($data['transferRevision']??0);
   $queueId=$kind==='queue'?$id:($kind==='transaction'?$s['row']->queue_id:$s['row']->queue_id);
   if($queueId&&$kind!=='queue'){$queueRow=DB::table('queues')->where('id',$queueId)->lockForUpdate()->first();if($queueRow&&$queueRow->portal_payload){$queue=QueueData::read($queueRow->portal_payload);abort_unless(($queue['assignmentKey']??$s['key'])===$s['key']&&($queue['serviceKey']??null)===$s['serviceKey']&&(int)($queue['transferRevision']??0)===$transferRevision,409,'The linked service changed. Refresh before saving.');}}
   abort_if($transferRevision>0&&!isset($d['transferRevision']),409,'Refresh the service transfer information before recording evidence.');
   abort_if(isset($d['transferRevision'])&&(int)$d['transferRevision']!==$transferRevision,409,'The service changed. Refresh before saving.');
   if($transferRevision>0){$transfers=$data['artaTransferHistory']??[];$requirements=$data['requirementsSnapshot']??null;abort_unless(count($transfers)===$transferRevision&&($transfers[$transferRevision-1]['toService']??null)===$s['serviceKey']&&is_array($requirements)&&($requirements['serviceKey']??null)===$s['serviceKey']&&($transfers[$transferRevision-1]['toRequirementsSnapshot']??null)===$requirements,409,'The destination requirements need review.');}
   abort_if(count($this->legacyRecords($s))>0&&empty(DB::table('personnel_assignments')->where('id',$s['key'])->value('receipt_evidence_payload')),409,'Reconcile legacy evidence before recording new evidence.');
   abort_unless(!empty($s['serviceKey']),409,'The applicable service needs review.');
   abort_if(is_array($snapshot)&&($snapshot['serviceKey']??null)!==$s['serviceKey'],409,'The applicable service configuration needs review.');
   $requirementsSnapshot=$data['requirementsSnapshot']??null;
   abort_unless(is_array($requirementsSnapshot)&&($requirementsSnapshot['serviceKey']??null)===$s['serviceKey']&&is_array($requirementsSnapshot['requirements']??null),409,'The captured service requirements need review.');
   if($d['kind']==='acceptance')abort_unless(count($requirementsSnapshot['requirements'])===0,409,'Record an explicit no-documentary-requirements acceptance only when the captured checklist is empty.');
   if($d['kind']==='requirements')abort_unless(count($requirementsSnapshot['requirements'])>0,409,'For a service with no listed documents, record the explicit service acceptance event.');
   if($d['kind']==='payment')abort_unless(($snapshot['paymentRequirement']??'unverified')==='required',409,'Payment evidence requires a verified payment requirement in this transaction snapshot.');
   $eventAt=\Carbon\CarbonImmutable::parse($d['eventAt']);
   ['reference'=>$reference,'receivedAt'=>$receivedAt]=$this->originalRequest($s);
   // A manual entry may never place the start of processing time after a receipt the server already recorded itself
   // (checklist ticks, accepted uploads, the counter payment check); otherwise staff could delay the ARTA start and deadline.
   $serverRecorded=match($d['kind']){'requirements'=>$this->derivedRequirements($s)['eventAt']??null,'payment'=>$this->derivedPayment($s)['eventAt']??null,default=>null};
   if($serverRecorded){try{$recordedReceipt=\Carbon\CarbonImmutable::parse($serverRecorded);}catch(\Throwable){$recordedReceipt=null;}
    abort_if($recordedReceipt&&$eventAt->greaterThan($recordedReceipt),422,'The office records already show this '.($d['kind']==='payment'?'payment':'complete set of requirements').' as received on '.$recordedReceipt->setTimezone('Asia/Manila')->format('M j, Y · g:i A').'. A later receipt time cannot be recorded; enter that time or earlier, with the supporting evidence.');}
   if($receivedAt){$submitted=\Carbon\CarbonImmutable::parse($receivedAt);abort_if($eventAt->lessThan($submitted->startOfMinute()),422,'The receipt time cannot be earlier than when the request was submitted ('.$submitted->setTimezone('Asia/Manila')->format('M j, Y · g:i A').'). Enter that time or later.');if($eventAt->lessThan($submitted))$eventAt=$submitted;}
   DB::table('personnel_assignments')->insertOrIgnore(['id'=>$s['key'],'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
   $row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();
   abort_unless((int)$row->receipt_evidence_revision===(int)$d['revision'],409,'Evidence changed. Refresh before saving.');
   $payload=$this->evidencePayload($row,$s['key']);
   foreach($this->legacyRecords($s) as $entries)foreach($entries as $entry)abort_unless(is_array($entry)&&in_array($this->evidenceFingerprint($entry),$payload['legacyFingerprints']??[],true),409,'Reconcile legacy evidence before recording new evidence.');
    if(isset($d['correctionOf'])){abort_if(mb_strlen(trim($d['reason']))<5,422,'Enter a reason for the correction.');$previous=$payload['history'][$d['correctionOf']]??null;abort_unless(is_array($previous)&&($previous['kind']??null)===$d['kind']&&($previous['serviceKey']??null)===$s['serviceKey']&&($previous['transferRevision']??null)===$transferRevision,422,'Select evidence from the current service period to correct.');}
   else foreach($payload['history'] as $entry)abort_if(($entry['kind']??null)===$d['kind']&&($entry['serviceKey']??null)===$s['serviceKey']&&($entry['transferRevision']??null)===$transferRevision,409,'Evidence is already recorded for this service period.');
   $payload['history'][]=['kind'=>$d['kind'],'eventAt'=>$eventAt->toIso8601String(),'evidence'=>$evidence,'recordedAt'=>now()->toIso8601String(),'recordedBy'=>$actor->id,'reference'=>$reference,'serviceKey'=>$s['serviceKey'],'transferRevision'=>$transferRevision,'requirementsSnapshot'=>$data['requirementsSnapshot']??null];
   if(isset($d['correctionOf'])){$last=count($payload['history'])-1;$payload['history'][$last]['correctionOf']=$d['correctionOf'];$payload['history'][$last]['correctionReason']=trim($d['reason']);}
   $hadDeadline=isset($payload['originalDeadline']);$timing=$this->timing($s,$payload,$d['revision']+1);
   $updated=DB::table('personnel_assignments')->where('id',$s['key'])->where('receipt_evidence_revision',$d['revision'])->update(['receipt_evidence_payload'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),'receipt_evidence_revision'=>$d['revision']+1,'updated_at'=>now()]);
   abort_unless($updated===1,409,'Evidence changed. Refresh before saving.');
   if(!$hadDeadline&&isset($payload['originalDeadline']))SystemAudit::record($actor,'Transactions','Established original ARTA deadline',$reference,[['field'=>'Deadline','from'=>'','to'=>$timing['originalDeadline']]]);
   $auditChanges=[['field'=>'Event time','from'=>'','to'=>$eventAt->toIso8601String()]];if(isset($d['correctionOf']))$auditChanges[]=['field'=>'Corrects evidence index','from'=>'','to'=>(string)$d['correctionOf']];
    $auditAction=match($d['kind']){'payment'=>'Recorded payment evidence','acceptance'=>'Recorded acceptance for a service with no documentary requirements',default=>'Recorded complete requirements receipt'};
    SystemAudit::record($actor,'Transactions',$auditAction,$reference,$auditChanges);
   $emailQueued=false;
   if($d['kind']==='payment'&&!isset($d['correctionOf']))$emailQueued=$this->queuePaymentReceiptConfirmation($s,$data,$d['kind'],$transferRevision);
   return ['saved'=>true,'revision'=>$d['revision']+1,'emailQueued'=>$emailQueued];
  });
  if($result['emailQueued']&&config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))try{\App\Jobs\DeliverAppointmentNotifications::dispatch();}catch(\Throwable $e){report($e);}
  return response()->json($result);
 }
 private function queuePaymentReceiptConfirmation(array $s,array $data,string $kind,int $transferRevision): bool {
  $appointment=null;
  $appointmentId=$data['appointmentId']??(str_starts_with($s['key'],'appointment:')?substr($s['key'],12):null);
  if($appointmentId){
   $row=DB::table('shared_appointments')->where('id',$appointmentId)->first();
   if($row){
    $appointment=json_decode(Crypt::decryptString($row->payload),true);
    DB::table('notification_outbox')->where('visit_id',$row->visit_id)->where('kind','payment-reminder')->whereIn('status',['pending','paused','failed','uncertain'])->update(['status'=>'superseded','updated_at'=>now()]);
   }
  }
  $email=strtolower(trim((string)($appointment['email']??$data['email']??'')));
  if(!filter_var($email,FILTER_VALIDATE_EMAIL))return false;
  $reference=$appointment['visitId']??$appointment['requestReference']??$appointment['code']??$data['visitId']??$data['code']??$s['reference'];
  $appointmentDetails='';
  if(is_array($appointment)&&!empty($appointment['date'])&&!empty($appointment['time'])){
   try{$scheduled=\Carbon\CarbonImmutable::parse($appointment['date'].' '.$appointment['time'],'Asia/Manila');$appointmentDetails="\nAppointment date: ".$scheduled->format('M j, Y')."\nAppointment time: ".$scheduled->format('g:i A');}catch(\Throwable){}
  }
  $name=trim((string)($appointment['name']??$data['name']??'Visitor'));
  $service=$appointment['service']??$s['service']??$data['service']??'the requested service';
  $body='Hi '.$name.",\n\nOSS has received and recorded your payment for ".$service.".\n".$appointmentDetails."\nReference: ".$reference."\n\nOffice of Student Services";
  $key=hash('sha256','payment-receipt-confirmed|'.$s['key'].'|'.$s['serviceKey'].'|'.$transferRevision);
  return (bool)DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($email,'Payment received and recorded',$body)+[
   'visit_id'=>$reference,'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'payment-receipt-confirmed','dedup_key'=>$key,'actor_id'=>'system','created_at'=>now(),'updated_at'=>now()
  ]);
 }
 public function index(Request $r){
  $u=StaffAuth::user($r);abort_unless(in_array($u->role,['ADMIN','SUPER_ADMIN'],true),403);
  $rows=[];$assignments=DB::table('personnel_assignments')->get()->keyBy('id');
  // An Admin keeps seeing a transaction they forwarded to, or that was taken over by, the Super Admin.
  $visible=fn(array $s)=>$this->allowed($u,$s)||$this->handedOverBy($u,$assignments->get($s['key']));
  // Pass the loaded rows to subject() so it does not re-read every record one at a time.
  foreach(DB::table('shared_appointments')->get() as $row){$s=$this->subject('appointment',$row->id,false,$row);if($visible($s))$rows[$s['key']]=$s;}
  foreach(DB::table('queues')->whereNotNull('portal_payload')->get() as $row){$s=$this->subject('queue',$row->id,false,$row);if(empty($s['queue']['pickupTransactionId'])&&$visible($s))$rows[$s['key']]=$s;}
  foreach(DB::table('shared_transactions')->get() as $row){$s=$this->subject('transaction',$row->id,false,$row);if($visible($s))$rows[$s['key']]=$s;}
  $items=[];foreach($rows as $key=>$s){$entry=$this->present($s,$assignments->get($key));$items[]=$entry;}
  $staff=$u->role==='SUPER_ADMIN'?DB::table('staff_users')->where('role','ADMIN')->where('is_active',true)->orderBy('full_name')->get(['id','full_name','confidential_access']):[];
  $heads=DB::table('staff_users')->where('role','SUPER_ADMIN')->where('is_active',true)->orderBy('full_name')->get(['id','full_name']);
  // Newest first, like the other staff tables.
  usort($items,fn($a,$b)=>strcmp((string)$b['createdAt'],(string)$a['createdAt'])?:strcmp($b['key'],$a['key']));
  return response()->json(['transactions'=>$items,'personnel'=>$staff,'superAdmins'=>$heads]);
 }
 /** Whether this Admin handed the transaction to the Super Admin (forwarded it, or held it when it was taken over). */
 private function handedOverBy(object $u,?object $assignment): bool {
  if($u->role!=='ADMIN'||!$assignment||!in_array($assignment->assignment_status??null,['Forwarded to Super Admin','Taken over by Super Admin'],true))return false;
  foreach(json_decode($assignment->history??'[]',true)?:[] as $event){
   if(!is_array($event))continue;
   if(($event['action']??null)==='forwarded'&&($event['assignedById']??null)===$u->id)return true;
   if(($event['action']??null)==='taken over'&&($event['previousId']??null)===$u->id)return true;
  }
  return false;
 }
 private function hasOwnershipColumns(): bool {
  return \Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','assignment_status');
 }
 /** Locks and returns the assignment row for a transaction, creating an unassigned row when needed. */
 private function lockAssignment(array $s): object {
  DB::table('personnel_assignments')->insertOrIgnore(['id'=>$s['key'],'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
  return DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();
 }
 private function recordOwnership(array $s,object $row,object $actor,object $target,string $action,string $status,string $reason): object {
  $history=json_decode($row->history,true)??[];
  $history[]=['at'=>now()->toIso8601String(),'action'=>$action,'status'=>$status,'assignedId'=>$target->id,'assignedName'=>$target->full_name,'assignedRole'=>$target->role,'assignedById'=>$actor->id,'assignedBy'=>$actor->full_name,'assignedByRole'=>$actor->role,'previousId'=>$row->staff_id,'previousName'=>$row->staff_name,'previousRole'=>$row->staff_id?($row->staff_role??'ADMIN'):null,'reason'=>$reason];
  $update=['staff_id'=>$target->id,'staff_name'=>$target->full_name,'revision'=>$row->revision+1,'history'=>json_encode($history),'updated_at'=>now()];
  if($this->hasOwnershipColumns())$update+=['assignment_status'=>$status,'staff_role'=>$target->role];
  DB::table('personnel_assignments')->where('id',$s['key'])->update($update);
  return DB::table('personnel_assignments')->where('id',$s['key'])->first();
 }
 /**
  * When a confidential transaction changes hands (forwarded, taken over, assigned, reassigned or returned
  * to an Admin), the new handler becomes the case's assigned handler so it can act on the case.
  * The previous holder loses access.
  */
 private function handOverConfidentialCase(array $s,object $actor,object $target): void {
  if(!ServicePrivacy::confidential($s['serviceKey']))return;
  $caseId=match($s['kind']){'appointment'=>CaseAccess::appointmentCaseId($s['row']),'queue'=>CaseAccess::queueCaseId($s['queue']),'transaction'=>$s['id']};
  $case=DB::table('confidential_cases')->where('id',$caseId)->lockForUpdate()->first();
  if($case?->assigned_admin_id===$target->id)return;
  if($case)DB::table('confidential_cases')->where('id',$caseId)->update(['assigned_admin_id'=>$target->id,'updated_at'=>now()]);
  else DB::table('confidential_cases')->insert(['id'=>$caseId,'code'=>$s['reference'],'assigned_admin_id'=>$target->id,'created_at'=>now(),'updated_at'=>now()]);
  DB::table('confidential_requests')->where('case_id',$caseId)->where('status','Approved')->update(['status'=>'Revoked','updated_at'=>now()]);
  SystemAudit::record($actor,'Confidential','Confidential case assigned',$caseId,[['field'=>'Assigned Admin','from'=>$case?->assigned_admin_id??'','to'=>$target->full_name.($target->role==='SUPER_ADMIN'?' (Super Admin)':'')]]);
 }
 private function ownershipReason(Request $r,string $message): string {
  $d=$r->validate(['reason'=>'required|string|min:5|max:500','revision'=>'required|integer|min:0'],['reason.required'=>$message,'reason.min'=>$message]);
  return trim($d['reason']);
 }
 /**
  * An Admin forwards a transaction to the Super Admin (Head Administrator). Only an unassigned
  * transaction, or one the Admin currently holds, can be forwarded.
  */
 public function forward(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'ADMIN');
  $reason=$this->ownershipReason($r,'Enter the reason for forwarding (at least 5 characters).');
  $d=$r->validate(['superAdminId'=>'nullable|string|max:80']);
  $s=$this->subject($kind,$id);abort_if(!empty($s['queue']['pickupTransactionId']),409,'Forward the original transaction instead.');
  abort_unless($this->allowed($actor,$s),403,'Access to this transaction is required.');
  abort_unless($this->operationallyActive($s),409,'This transaction is already closed. Its assignment history remains available.');
  $heads=DB::table('staff_users')->where('role','SUPER_ADMIN')->where('is_active',true)->when($d['superAdminId']??null,fn($q,$value)=>$q->where('id',$value))->get();
  abort_unless($heads->count()===1,422,empty($d['superAdminId'])&&$heads->count()>1?'Select the Super Admin to forward this transaction to.':'No active Super Admin is available to receive this transaction.');
  $target=$heads->first();
  $result=DB::transaction(function()use($s,$r,$actor,$target,$reason){
   $row=$this->lockAssignment($s);
   abort_unless((int)$row->revision===(int)$r->input('revision'),409,'Assignment changed. Refresh and try again.');
   abort_if($row->staff_id&&$row->staff_id!==$actor->id,403,'Only the assigned Admin can forward this transaction.');
   $record=$this->recordOwnership($s,$row,$actor,$target,'forwarded','Forwarded to Super Admin',$reason);
   $this->handOverConfidentialCase($s,$actor,$target);
   SystemAudit::record($actor,'Transactions','Transaction forwarded to Super Admin',$s['reference'],[['field'=>'Assigned personnel','from'=>$row->staff_name??'Unassigned','to'=>$target->full_name.' (Super Admin)'],['field'=>'Reason','from'=>'','to'=>$reason]]);
   return $record;
  });
  return response()->json(['transaction'=>$this->present($s,$result)]);
 }
 /** The Super Admin, as Head Administrator, takes ownership of a transaction from anyone. */
 public function takeOver(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r,'SUPER_ADMIN');
  $reason=$this->ownershipReason($r,'Enter the reason for taking over (at least 5 characters).');
  $s=$this->subject($kind,$id);abort_if(!empty($s['queue']['pickupTransactionId']),409,'Take over the original transaction instead.');
  abort_unless($this->operationallyActive($s),409,'This transaction is already closed. Its assignment history remains available.');
  $result=DB::transaction(function()use($s,$r,$actor,$reason){
   $row=$this->lockAssignment($s);
   abort_unless((int)$row->revision===(int)$r->input('revision'),409,'Assignment changed. Refresh and try again.');
   $forwardedToMe=$row->staff_id===$actor->id&&($row->assignment_status??null)==='Forwarded to Super Admin';
   abort_if($row->staff_id===$actor->id&&!$forwardedToMe,409,'You already handle this transaction.');
   $record=$this->recordOwnership($s,$row,$actor,$actor,$forwardedToMe?'accepted forwarded':'taken over','Taken over by Super Admin',$reason);
   $this->handOverConfidentialCase($s,$actor,$actor);
   SystemAudit::record($actor,'Transactions',$forwardedToMe?'Forwarded transaction accepted by Super Admin':'Transaction taken over by Super Admin',$s['reference'],[['field'=>'Assigned personnel','from'=>$row->staff_name??'Unassigned','to'=>$actor->full_name.' (Super Admin)'],['field'=>'Reason','from'=>'','to'=>$reason]]);
   return $record;
  });
  return response()->json(['transaction'=>$this->present($s,$result)]);
 }
 public function assign(Request $r,string $kind,string $id){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);
  $d=$r->validate(['personnelId'=>'nullable|string|max:80','reason'=>'nullable|string|max:500','revision'=>'required|integer|min:0']);
  $s=$this->subject($kind,$id);abort_if(!empty($s['queue']['pickupTransactionId']),409,'Assign the original transaction instead.');abort_unless($this->allowed($actor,$s),403,'Access to this transaction is required.');
  abort_unless($this->operationallyActive($s),409,'This transaction is already closed. Its assignment history remains available.');
  $staffId=$actor->role==='ADMIN'?$actor->id:($d['personnelId']??null);
  abort_if($actor->role==='ADMIN'&&isset($d['personnelId'])&&$d['personnelId']!==$actor->id,403,'Admins may only accept transactions for themselves.');
  $target=DB::table('staff_users')->where('id',$staffId)->where('role','ADMIN')->where('is_active',true)->first();abort_unless($target,422,'Select an active Admin.');
  if(ServicePrivacy::confidential($s['serviceKey']))abort_unless((bool)($target->confidential_access??false),422,'Select an Admin authorized for confidential services.');
  $result=DB::transaction(function()use($s,$d,$actor,$target){
   abort_unless(DB::table('staff_users')->where('id',$target->id)->where('role','ADMIN')->where('is_active',true)->lockForUpdate()->exists(),422,'Select an active Admin.');
   DB::table('personnel_assignments')->insertOrIgnore(['id'=>$s['key'],'staff_id'=>null,'staff_name'=>null,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
   $row=DB::table('personnel_assignments')->where('id',$s['key'])->lockForUpdate()->first();
   abort_unless((int)$row->revision===(int)$d['revision'],409,'Assignment changed. Refresh and try again.');
   abort_if($actor->role==='ADMIN'&&$row->staff_id,409,'This transaction is already assigned.');
   abort_if($row->staff_id===$target->id,409,'This person is already assigned.');
   $reason=trim($d['reason']??'');abort_if($row->staff_id&&mb_strlen($reason)<5,422,'Enter a reason for reassignment (at least 5 characters).');
   $action=$actor->role==='ADMIN'?'accepted':($row->staff_id?(($row->staff_role??'ADMIN')==='SUPER_ADMIN'?'returned to Admin':'reassigned'):'assigned');
   $result=$this->recordOwnership($s,$row,$actor,$target,$action,'Assigned',$reason);
   // The chosen Admin must be able to open and act on a confidential case they now handle.
   $this->handOverConfidentialCase($s,$actor,$target);
   SystemAudit::record($actor,'Transactions',$row->staff_id?'Personnel reassigned':'Personnel assigned',$s['reference'],[['field'=>'Assigned personnel','from'=>$row->staff_name??'','to'=>$target->full_name],['field'=>'Reason','from'=>'','to'=>$reason]]);
   return $result;
  });
  return response()->json(['transaction'=>$this->present($s,$result)]);
 }
}

