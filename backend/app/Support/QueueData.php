<?php
namespace App\Support;
use Illuminate\Support\Facades\{Crypt,Schema};
class QueueData {
 public static function publicDeliveryHistory(array $history):array {
  return array_map(static fn($entry)=>array_intersect_key($entry,array_flip(['status','action','at'])),$history);
 }
 public const PAYMENT_REQUIREMENT='Payment received';
 /** Payment is checked at the counter only when the service has an applicable fee. */
 public static function paymentRequired(array $q,array $service):bool {
  $snapshot=$q['artaSnapshot']??null;
  $value=is_array($snapshot)&&($snapshot['serviceKey']??null)===($q['serviceKey']??null)&&in_array($snapshot['paymentRequirement']??null,['required','not_required'],true)?$snapshot['paymentRequirement']:($service['arta']['paymentRequirement']??null);
  return $value==='required';
 }
 /** The counter checklist: the service's listed requirements, plus a payment check when a fee applies. */
 public static function requirementLabels(array $q,array $service):array {
  $labels=array_values(array_unique(array_filter(array_map('trim',ServiceRequirements::forVisit($service,!empty($q['appointmentId'])?'appointment':'walkin')))));
  if(!self::paymentRequired($q,$service))return $labels;
  $labels=array_values(array_filter($labels,fn($label)=>!ServiceRequirements::isVisitorPaymentProofRequirement($label)&&$label!==self::PAYMENT_REQUIREMENT));
  $labels[]=self::PAYMENT_REQUIREMENT;
  return $labels;
 }
 public static function requirements(array $q):array {
  if(!empty($q['pickupTransactionId'])){$identity=(bool)($q['pickupIdentityVerified']??false);$claimed=(bool)($q['pickupClaimed']??false);return ['items'=>[['label'=>'Identity verified','checked'=>$identity,'source'=>$identity?'counter':null],['label'=>'Document claimed','checked'=>$claimed,'source'=>$claimed?'counter':null]],'required'=>2,'checked'=>(int)$identity+(int)$claimed,'ready'=>$identity&&$claimed];}
  $payload=Schema::hasTable('service_catalog')?\Illuminate\Support\Facades\DB::table('service_catalog')->where('key',$q['serviceKey']??'')->value('payload'):null;
  $labels=self::requirementLabels($q,json_decode($payload??'{}',true)??[]);
  $accepted=[];
  if(!empty($q['appointmentId'])&&Schema::hasTable('shared_appointments')){
   $row=\Illuminate\Support\Facades\DB::table('shared_appointments')->where('id',$q['appointmentId'])->first();
   if($row&&$row->service_key===($q['serviceKey']??'')){
    $a=json_decode(Crypt::decryptString($row->payload),true);
    foreach($a['attachments']??[] as $file)if(($file['review']['status']??'')==='Accepted'&&($file['review']['serviceKey']??'')===($q['serviceKey']??'')&&!empty($file['review']['requirement']))$accepted[]=$file['review']['requirement'];
   }
  }
  // A payment receipt already on record (for example, recorded before appointment check-in) satisfies the payment check.
  $paymentRecorded=in_array(self::PAYMENT_REQUIREMENT,$labels,true)&&!empty($q['assignmentKey'])&&(\App\Support\PaymentReceiptEvidence::state($q['assignmentKey'],(string)($q['serviceKey']??''),$q)['status']??null)==='received';
  $items=[];$count=0;
  foreach($labels as $label){
   $source=in_array($label,$accepted,true)?'upload':($label===self::PAYMENT_REQUIREMENT&&$paymentRecorded?'recorded':null);
   if(!$source)foreach($q['requirementChecks']??[] as $check)if(($check['serviceKey']??'')===($q['serviceKey']??'')&&($check['requirement']??'')===$label&&!empty($check['checked'])){$source='counter';break;}
   $items[]=['label'=>$label,'checked'=>$source!==null,'source'=>$source];if($source)$count++;
  }
  return ['items'=>$items,'required'=>count($labels),'checked'=>$count,'ready'=>$count===count($labels)];
 }
 public static function forStaff(array $q,object $u,bool $queueIntake=false,?array $servicePrivacy=null):array {
  $confidential=static fn(?string $key):bool=>$servicePrivacy!==null?(array_key_exists((string)$key,$servicePrivacy)?(bool)$servicePrivacy[(string)$key]:in_array($key,ServicePrivacy::DEFAULTS,true)):ServicePrivacy::confidential($key);
  if(!empty($q['feedback']['serviceKey'])&&$confidential($q['feedback']['serviceKey'])&&!CaseAccess::canView($u,CaseAccess::queueCaseId($q)))unset($q['feedback']);
  if(!$confidential($q['serviceKey']??''))return array_replace($q,['requirementReadiness'=>self::requirements($q)]);
  $allowed=false;
  $caseId=$q['pickupTransactionId']??$q['transactionId']??null;
  if(!$caseId&&($q['status']??'')==='Completed'&&Schema::hasTable('shared_transactions'))$caseId=\Illuminate\Support\Facades\DB::table('shared_transactions')->where('queue_id',$q['id']??'')->value('id');
  if($caseId){
   $q['transactionId']=$caseId;
   $allowed=CaseAccess::canView($u,$caseId);
  }else $allowed=($q['status']??'')!=='Completed'&&CaseAccess::canView($u,CaseAccess::queueCaseId($q));
  if(!$allowed&&$queueIntake&&CaseAccess::activeQueue($q)){
   $visible=array_intersect_key($q,array_flip(['id','visitId','number','prefix','seq','status','source','serviceKey','serviceLabel','visitorType','guestClass','name','isSenior','isPWD','possibleDuplicate','scheduledAt','appointmentId','transactionId','pickupTransactionId','queueEnteredAt','checkedInAt','createdAt','calledAt','servingAt','recalledAt','recallCount','assignedAdminId','assignedAdminName','requirementChecks','pickupIdentityVerified','pickupClaimed','returnPlan','shared']));
   return $visible+['requirementReadiness'=>self::requirements($q)];
  }
  if(!$allowed)$q=array_intersect_key($q,array_flip(['id','visitId','number','status','caseStatus','source','serviceKey','serviceLabel','scheduledAt','queueEnteredAt','checkedInAt','createdAt','calledAt','servingAt','completedAt','recalledAt','recallCount','assignedAdminId','assignedAdminName','transactionId','pickupTransactionId','appointmentId','visitorLogId','isSenior','isPWD','shared']))+['name'=>'Restricted record','restricted'=>true];
  if(empty($q['restricted'])){
   $q['confidentialRecordAuthorized']=true;
   $q['requirementReadiness']=self::requirements($q);
    $files=ConfidentialFileAccess::resolve('queue',(string)($q['id']??''),'');
    if($files&&!empty($files['confidential'])){
     foreach($q['attachments']??[] as $index=>&$file){unset($file['dataUrl']);$meta=ConfidentialFileAccess::findFile($files,'attachment:'.$index);if($meta){$file['confidentialFile']=true;$file['confidentialFileId']=$meta['fileId'];}}
     unset($file);
    }
  }
  return $q;
 }
 public static function read(?string $value):array {if(!$value)return [];$data=json_decode($value,true)??[];return isset($data['_encrypted'])?json_decode(Crypt::decryptString($data['_encrypted']),true):$data;}
 public static function write(array $q):string{return Schema::hasColumn('queues','visit_id')?json_encode(['_encrypted'=>Crypt::encryptString(json_encode($q))]):json_encode($q);}
 public static function index(array $q):array{return Schema::hasColumn('queues','visit_id')?['visit_id'=>$q['visitId']??null,'email_hash'=>\App\Support\EmailIndex::key(strtolower($q['email']??''))]:[];}
}
