<?php
namespace App\Http\Controllers;

use App\Support\{StaffAuth,SystemAudit};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ArtaServiceController extends Controller {
 private const PROCEDURE_STEPS_PREFIX_V1="UniServeProcedureSteps:v1\n";
 private const PROCEDURE_STEPS_PREFIX_V2="UniServeProcedureSteps:v2\n";
 private const SAFE_INTEGER_MAX=9007199254740991;

 public function update(Request $request, string $key) {
  $user=StaffAuth::user($request,'SUPER_ADMIN');
  $data=$request->validate([
   'classification'=>'sometimes|nullable|in:Simple,Complex,Highly Technical',
   // Citizen's Charter "Type of Transaction"; recorded only from the official charter, never inferred.
   'transactionType'=>'sometimes|nullable|in:G2C,G2B,G2G',
   // Citizen's Charter "Who may avail"; free text copied from the official charter. Optional for verification.
   'whoMayAvail'=>'sometimes|nullable|string|max:1000',
   'processingTime'=>'sometimes|nullable|integer|min:1|max:9007199254740991',
   'processingUnit'=>'sometimes|nullable|in:Minutes,Hours,Working Days',
   'processingDuration'=>'sometimes|array:workingDays,hours,minutes',
   'processingDuration.workingDays'=>'required_with:processingDuration|integer|min:0|max:9007199254740991',
   'processingDuration.hours'=>'required_with:processingDuration|integer|min:0|max:9007199254740991',
   'processingDuration.minutes'=>'required_with:processingDuration|integer|min:0|max:9007199254740991',
   'charterReference'=>'sometimes|nullable|string|max:1000',
   'charterPageReference'=>'sometimes|nullable|string|max:300',
   'effectiveDate'=>'sometimes|nullable|date_format:Y-m-d',
   'standardsVerified'=>'sometimes|boolean',
   'procedures'=>'present|nullable|string|max:5000',
   'fees'=>'present|nullable|string|max:2000',
   'personnel'=>'present|nullable|string|max:2000',
   'paymentRequirement'=>'sometimes|in:unverified,required,not_required',
   // Operational setting confirmed by the office; not a Citizen's Charter standard, so it does not affect verification.
   'documentOutput'=>'sometimes|in:not_confirmed,none,physical,digital,both',
   // RA 11032 §10 / IRR Rule VIII coverage. The Super Admin only records a determination already made and documented
   // by the OSS/legal authority; it is informational and never approves anything.
   'automaticApprovalCoverage'=>'sometimes|array:status,category,authorityName,authorityDesignation,validationReference,determinationDate,basis',
   'automaticApprovalCoverage.status'=>'required_with:automaticApprovalCoverage|in:not_determined,covered_original_application,not_covered',
   'automaticApprovalCoverage.category'=>'nullable|required_if:automaticApprovalCoverage.status,covered_original_application|in:license,clearance,permit,certification,authorization',
   'automaticApprovalCoverage.authorityName'=>'nullable|required_if:automaticApprovalCoverage.status,covered_original_application,not_covered|string|min:3|max:200',
   'automaticApprovalCoverage.authorityDesignation'=>'nullable|required_if:automaticApprovalCoverage.status,covered_original_application,not_covered|string|min:3|max:200',
   'automaticApprovalCoverage.validationReference'=>'nullable|required_if:automaticApprovalCoverage.status,covered_original_application,not_covered|string|min:8|max:300',
   'automaticApprovalCoverage.determinationDate'=>'nullable|required_if:automaticApprovalCoverage.status,covered_original_application,not_covered|date_format:Y-m-d|before_or_equal:today',
   'automaticApprovalCoverage.basis'=>'nullable|required_if:automaticApprovalCoverage.status,covered_original_application,not_covered|string|min:10|max:1000',
   'extensionEligibility'=>'sometimes|array:eligible,ineligibleConfirmed,charterReference,approvalReference,effectiveDate,noticeMethod',
   'extensionEligibility.eligible'=>'required_with:extensionEligibility|boolean',
   'extensionEligibility.ineligibleConfirmed'=>'sometimes|boolean',
   'extensionEligibility.charterReference'=>'nullable|string|min:10|max:1000',
   'extensionEligibility.approvalReference'=>'nullable|string|min:8|max:500',
   'extensionEligibility.effectiveDate'=>'nullable|date_format:Y-m-d',
   'extensionEligibility.noticeMethod'=>'nullable|in:signed,alternative',
   'countingPolicy'=>'prohibited',
   // Statutory extension rules are enforced in transaction workflow code. They
   // cannot be changed through the service catalog API.
   'extensionPolicy'=>'prohibited',
   'extensionRules'=>'prohibited',
  ]);
  if(isset($data['extensionEligibility'])&&(($data['extensionEligibility']['eligible']??false)||($data['extensionEligibility']['ineligibleConfirmed']??false))){
   $eligibility=$data['extensionEligibility'];$date=$eligibility['effectiveDate'];
   abort_if(($eligibility['eligible']??false)&&($eligibility['ineligibleConfirmed']??false),422,'Select either eligible or confirmed ineligible extension status.');
   foreach(['charterReference'=>'Provide the Citizen’s Charter reference confirming extension eligibility.','approvalReference'=>'Provide the approving reference.','effectiveDate'=>'Provide the effective date.'] as $field=>$message)if(empty($eligibility[$field]))throw ValidationException::withMessages(['extensionEligibility.'.$field=>$message]);
   if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw ValidationException::withMessages(['extensionEligibility.effectiveDate'=>'Enter a valid effective date.']);
   if($date>now('Asia/Manila')->toDateString())throw ValidationException::withMessages(['extensionEligibility.effectiveDate'=>'Future-effective extension eligibility cannot be recorded as current.']);
   if($eligibility['eligible']??false){abort_unless(in_array($eligibility['noticeMethod']??null,['signed','alternative'],true),422,'Choose the required notice route.');$data['extensionEligibility']=['eligible'=>true,'charterReference'=>trim($eligibility['charterReference']),'approvalReference'=>trim($eligibility['approvalReference']),'effectiveDate'=>$date,'noticeMethod'=>$eligibility['noticeMethod'],'verified'=>true,'recordedById'=>$user->id,'recordedBy'=>$user->full_name,'recordedAt'=>now()->toIso8601String()];}
   else $data['extensionEligibility']=['eligible'=>false,'ineligibleConfirmed'=>true,'charterReference'=>trim($eligibility['charterReference']),'approvalReference'=>trim($eligibility['approvalReference']),'effectiveDate'=>$date,'verified'=>true,'recordedById'=>$user->id,'recordedBy'=>$user->full_name,'recordedAt'=>now()->toIso8601String()];
  }elseif(isset($data['extensionEligibility']))$data['extensionEligibility']=['eligible'=>false,'verified'=>false,'recordedById'=>$user->id,'recordedBy'=>$user->full_name,'recordedAt'=>now()->toIso8601String()];
  if(isset($data['automaticApprovalCoverage'])){
   $c=$data['automaticApprovalCoverage'];$status=$c['status'];
   $data['automaticApprovalCoverage']=$status==='not_determined'?['status'=>'not_determined']:['status'=>$status,'category'=>$status==='covered_original_application'?$c['category']:null]+array_map(static fn($v)=>is_string($v)?trim($v):$v,array_intersect_key($c,array_flip(['authorityName','authorityDesignation','validationReference','determinationDate','basis'])));
   $data['automaticApprovalCoverage']+=['recordedById'=>$user->id,'recordedBy'=>$user->full_name,'recordedAt'=>now()->toIso8601String()];
  }
  if(array_key_exists('whoMayAvail',$data)){$who=trim((string)($data['whoMayAvail']??''));$data['whoMayAvail']=$who===''?null:$who;}
  if(array_key_exists('processingDuration',$data)){
   $components=\App\Support\ArtaDuration::normalize($data['processingDuration']);
   if($components===null)throw ValidationException::withMessages(['processingDuration'=>'Enter whole-number duration components of zero or more.']);
   $data['processingDuration']=$components;
   [$data['processingTime'],$data['processingUnit']]=\App\Support\ArtaDuration::legacyPair($components);
  }elseif(array_key_exists('processingTime',$data)||array_key_exists('processingUnit',$data)){
   $components=\App\Support\ArtaDuration::normalize(null,$data['processingTime']??null,$data['processingUnit']??null);
   if($components!==null){$data['processingDuration']=$components;[$data['processingTime'],$data['processingUnit']]=\App\Support\ArtaDuration::legacyPair($components);}
  }
  $standardFields=['classification','transactionType','whoMayAvail','processingTime','processingUnit','processingDuration','charterReference','charterPageReference','effectiveDate','standardsVerified'];
  $hasStandards=(bool)array_intersect(array_keys($data),$standardFields);
  $verificationRequested=($data['standardsVerified']??false)===true;
  if($hasStandards){
   if($verificationRequested)foreach(['classification','processingDuration','effectiveDate'] as $field)if(!isset($data[$field]))throw ValidationException::withMessages([$field=>'Provide the approved service standards and effective date before verifying.']);
   if(array_key_exists('charterReference',$data)&&$data['charterReference']!==null){$data['charterReference']=trim($data['charterReference']);if($verificationRequested&&mb_strlen($data['charterReference'])<10)throw ValidationException::withMessages(['charterReference'=>'Provide a specific Citizen’s Charter title, page or section.']);}
   if(array_key_exists('charterPageReference',$data))$data['charterPageReference']=trim((string)$data['charterPageReference']);
   $effectiveDate=$data['effectiveDate']??null;
   if($effectiveDate!==null&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$effectiveDate)||!checkdate((int)substr($effectiveDate,5,2),(int)substr($effectiveDate,8,2),(int)substr($effectiveDate,0,4))))throw ValidationException::withMessages(['effectiveDate'=>'Enter a valid effective date.']);
   if($effectiveDate!==null&&$effectiveDate>now('Asia/Manila')->toDateString())throw ValidationException::withMessages(['effectiveDate'=>'Future-effective standards cannot be recorded yet. Enter the date when they take effect.']);
  }
  foreach(['procedures','fees','personnel'] as $field) $data[$field]=$data[$field]??'';
  if($hasStandards&&$verificationRequested){
   if(!\App\Support\ArtaDuration::isPositive($data['processingDuration']??[]))throw ValidationException::withMessages(['processingDuration'=>'The total processing duration must be greater than zero before verification.']);
  }
  DB::transaction(function()use($key,&$data,$user,$hasStandards,$verificationRequested){
   $settingsRow=DB::table('shared_system_settings')->where('id',1)->lockForUpdate()->first();
   $settings=json_decode($settingsRow->payload??'{}',true)??[];
   $charter=is_array($settings['citizensCharter']??null)?$settings['citizensCharter']:[];
   if($hasStandards&&$verificationRequested){
    $charterStatus=\App\Support\ArtaReadiness::charterStatus($charter,now('Asia/Manila')->toDateString());
    abort_if(!$charterStatus['configured'],422,'Configure the Citizen’s Charter in System Settings before verifying service standards.');
    abort_if(!$charterStatus['ready']&&!($charterStatus['localTestReady']&&\App\Support\ArtaReadiness::isLocalMockMode()),422,$charterStatus['reason']??'Verify the current approved Citizen’s Charter in System Settings before verifying service standards.');
    $documentTitle=trim($charter['documentTitle']);$edition=trim($charter['edition']);
    if(!array_key_exists('charterReference',$data)){
     $page=trim((string)($data['charterPageReference']??''));
     $data['charterReference']=$documentTitle.' — '.$edition.($page!==''?'; '.$page:'');
    }
    $data['charterDocumentSnapshot']=['documentTitle'=>$documentTitle,'edition'=>$edition,'effectiveDate'=>$charter['effectiveDate'],'officialUrl'=>$charter['officialUrl']??null,'verifiedAt'=>$charter['verifiedAt']];
   }
   if($verificationRequested&&mb_strlen(trim((string)($data['charterReference']??'')))<10)throw ValidationException::withMessages(['charterPageReference'=>'The configured Citizen’s Charter title and edition are required.']);
   $row=DB::table('service_catalog')->where('key',$key)->lockForUpdate()->first();
   abort_unless($row,404,'Service not found.');
   $payload=json_decode($row->payload,true)??[];$old=$payload['arta']??[];
   if($hasStandards){
    // The editor always sends the classification and duration. Enforce them only when standards are being
    // verified or when either value actually changes, so an unrelated edit to a service whose classification
    // or duration has not been recorded yet saves without requiring (or inventing) official values.
    $classification=array_key_exists('classification',$data)?$data['classification']:($old['classification']??null);
    $durationFields=['processingDuration','processingTime','processingUnit'];
    $durationProvided=(bool)array_intersect($durationFields,array_keys($data));
    $oldDuration=\App\Support\ArtaDuration::normalize($old['processingDuration']??null,$old['processingTime']??null,$old['processingUnit']??null);
    $duration=$durationProvided
     ? \App\Support\ArtaDuration::normalize($data['processingDuration']??null,$data['processingTime']??null,$data['processingUnit']??null)
     : $oldDuration;
    $positiveDuration=$duration!==null&&\App\Support\ArtaDuration::isPositive($duration);
    $classificationChanged=array_key_exists('classification',$data)&&$data['classification']!==($old['classification']??null);
    $durationChanged=$durationProvided&&($positiveDuration?$duration:null)!==($oldDuration!==null&&\App\Support\ArtaDuration::isPositive($oldDuration)?$oldDuration:null);
    $validClassification=in_array($classification,['Simple','Complex','Highly Technical'],true);
    $oldPositiveDuration=$oldDuration!==null&&\App\Support\ArtaDuration::isPositive($oldDuration);
    $oldValidClassification=in_array($old['classification']??null,['Simple','Complex','Highly Technical'],true);
    // A recorded classification or duration cannot be blanked by a save, and an explicit legacy period must be valid.
    $explicitInvalidLegacyPeriod=$durationProvided&&!array_key_exists('processingDuration',$data)&&($data['processingTime']??null)!==null&&!$positiveDuration;
    if(($verificationRequested||($classificationChanged&&$oldValidClassification))&&!$validClassification)throw ValidationException::withMessages(['classification'=>'Select a valid service classification.']);
    if(($verificationRequested||($durationProvided&&$oldPositiveDuration)||$explicitInvalidLegacyPeriod)&&!$positiveDuration)throw ValidationException::withMessages(['processingDuration'=>'Enter a positive whole-number processing time.']);
    // An empty duration that was already empty is not an edit: leave the stored record untouched.
    if($durationProvided&&!$durationChanged&&!$positiveDuration)foreach($durationFields as $field)unset($data[$field]);
    if($validClassification&&$positiveDuration&&($verificationRequested||$classificationChanged||$durationChanged)){
     $maximum=\App\Support\ArtaReadiness::STATUTORY_LIMITS[$classification];
     if(($duration['workingDays']??0)>$maximum)throw ValidationException::withMessages(['processingDuration'=>"The maximum processing time for {$classification} services is {$maximum} working days."]);
    }
   }
   $this->validateStructuredProcedures($data,$old,$verificationRequested);
   $materialChanged=$this->materialConfigurationChanged($data,$old);
   // Type of transaction is required to verify standards; drafts may leave it blank. A service verified before
   // this rule may still save operational settings (such as document output) while its standards are unchanged;
   // any change to a service-standard field requires the type before verification.
   $alreadyVerified=($old['standardsVerified']??false)===true&&!empty($old['standardsVerifiedAt']);
   if($hasStandards&&$verificationRequested&&!isset($data['transactionType'])&&($materialChanged||!$alreadyVerified))throw ValidationException::withMessages(['transactionType'=>'Select the type of transaction from the Citizen’s Charter before verifying.']);
   if($hasStandards&&$verificationRequested){
    if(!in_array($data['paymentRequirement']??$old['paymentRequirement']??'unverified',['required','not_required'],true))throw ValidationException::withMessages(['paymentRequirement'=>'Confirm the service payment requirement before verifying these standards.']);
    if(($data['paymentRequirement']??$old['paymentRequirement']??null)==='required'&&!trim((string)($data['fees']??$old['fees']??'')))throw ValidationException::withMessages(['fees'=>'Record the applicable fee or payment details before verifying these standards.']);
    if(\App\Support\ArtaReadiness::isLocalMockMode()){
     $data['standardsVerified']=false;$data['standardsVerifiedAt']=null;$data['standardsVerificationSource']='local_mock';
    }else{
     $data['standardsVerified']=true;
     $data['standardsVerifiedAt']=(!$materialChanged&&($old['standardsVerified']??false)===true&&!empty($old['standardsVerifiedAt']))?$old['standardsVerifiedAt']:now()->toIso8601String();
     $data['standardsVerificationSource']='official';
    }
   }elseif($materialChanged||($hasStandards&&array_key_exists('standardsVerified',$data)&&$data['standardsVerified']!==true)){
    $data['standardsVerified']=false;$data['standardsVerifiedAt']=null;
    $data['standardsVerificationSource']=\App\Support\ArtaReadiness::isLocalMockMode()?'local_mock':'unverified';
   }
   // Every coverage determination is appended to its own history; earlier determinations are never overwritten.
   if(isset($data['automaticApprovalCoverage'])){$prior=is_array($old['automaticApprovalCoverage']??null)?$old['automaticApprovalCoverage']:null;$same=$prior&&array_diff_key($prior,array_flip(['recordedById','recordedBy','recordedAt']))==array_diff_key($data['automaticApprovalCoverage'],array_flip(['recordedById','recordedBy','recordedAt']));if($same)unset($data['automaticApprovalCoverage']);else $data['automaticApprovalCoverageHistory']=array_merge(is_array($old['automaticApprovalCoverageHistory']??null)?$old['automaticApprovalCoverageHistory']:[],[$data['automaticApprovalCoverage']]);}
   $changes=[];
   $labels=['classification'=>'Classification','transactionType'=>'Type of transaction','whoMayAvail'=>'Who may avail','processingTime'=>'Processing time','processingUnit'=>'Time unit','processingDuration'=>'Processing time','charterReference'=>'Approved Citizen’s Charter reference','charterPageReference'=>'Citizen’s Charter page or section','charterDocumentSnapshot'=>'Citizen’s Charter document snapshot','standardsVerified'=>'Charter verification','standardsVerifiedAt'=>'Verification recorded at','documentOutput'=>'Document output','automaticApprovalCoverage'=>'Section 10 automatic approval coverage','automaticApprovalCoverageHistory'=>'Section 10 coverage history'];
   $labels['effectiveDate']='Standards effective date';
   foreach($data as $field=>$value)if(($old[$field]??null)!==$value)$changes[]=['field'=>$labels[$field]??$field,'from'=>is_array($old[$field]??null)?json_encode($old[$field]):(string)($old[$field]??''),'to'=>is_array($value)?json_encode($value):(string)$value];
   if(!$changes)return;
   $payload['arta']=array_merge($old,$data);
   DB::table('service_catalog')->where('key',$key)->update(['payload'=>json_encode($payload)]);\App\Support\ServiceCatalog::flush();
   SystemAudit::record($user,'Settings',$hasStandards?'Updated Citizen’s Charter service standards':'Updated ARTA service configuration',$key,$changes);
  });
  $comparison=$hasStandards&&$verificationRequested?\App\Support\ArtaReadiness::statutoryLimitStatus($data['classification'],$data['processingDuration']??null):null;
  return response()->json(['saved'=>true,'verified'=>($data['standardsVerified']??false)===true&&($data['standardsVerificationSource']??'')==='official','limitComparison'=>$comparison['comparison']??($comparison&&!$comparison['ready']?'requires_authoritative_review':null),'localMock'=>\App\Support\ArtaReadiness::isLocalMockMode()]);
 }

 private function materialConfigurationChanged(array $data,array $old): bool {
  $beforeDuration=\App\Support\ArtaDuration::normalize($old['processingDuration']??null,$old['processingTime']??null,$old['processingUnit']??null);
  $durationFields=['processingDuration','processingTime','processingUnit'];
  if(array_intersect($durationFields,array_keys($data))){
   $afterDuration=array_key_exists('processingDuration',$data)
    ? \App\Support\ArtaDuration::normalize($data['processingDuration'])
    : \App\Support\ArtaDuration::normalize(null,$data['processingTime']??$old['processingTime']??null,$data['processingUnit']??$old['processingUnit']??null);
   if($beforeDuration!==$afterDuration)return true;
  }
  foreach(['classification','transactionType','whoMayAvail','charterReference','charterPageReference','charterDocumentSnapshot','effectiveDate','procedures','fees','personnel','paymentRequirement'] as $field){
   if(!array_key_exists($field,$data))continue;
   $before=$old[$field]??null;$after=$data[$field];
   if($before===''&&$after===null||$before===null&&$after==='')continue;
   if($before!==$after)return true;
  }
  return false;
 }

 private function validateStructuredProcedures(array $data,array $old,bool $requireComplete): void {
  $raw=$data['procedures']??'';
  if(!is_string($raw))return; // Request validation handles type and size.
  $oldRaw=$old['procedures']??'';
  $standardFields=['classification','transactionType','processingTime','processingUnit','processingDuration','effectiveDate','charterReference','charterPageReference','charterDocumentSnapshot'];
  $standardsChanged=false;
  foreach($standardFields as $field)if(array_key_exists($field,$data)&&($old[$field]??null)!==$data[$field]){$standardsChanged=true;break;}
  if($raw===$oldRaw&&!$standardsChanged&&!$requireComplete)return; // Verify unchanged structured steps before confirming.
  $prefix=str_starts_with($raw,self::PROCEDURE_STEPS_PREFIX_V2)?self::PROCEDURE_STEPS_PREFIX_V2:(str_starts_with($raw,self::PROCEDURE_STEPS_PREFIX_V1)?self::PROCEDURE_STEPS_PREFIX_V1:null);
  if($prefix===null){
   if(str_starts_with((string)$oldRaw,self::PROCEDURE_STEPS_PREFIX_V1)||str_starts_with((string)$oldRaw,self::PROCEDURE_STEPS_PREFIX_V2))throw ValidationException::withMessages(['procedures'=>'Changed structured procedure steps must remain structured and pass validation.']);
   return; // Legacy free-text remains supported.
  }
  $steps=json_decode(substr($raw,strlen($prefix)),true);
  if(!is_array($steps)||!array_is_list($steps))throw ValidationException::withMessages(['procedures'=>'Structured procedure steps are malformed.']);
  $allowed=['clientAction','procedure','personnel','duration','unit','durationComponents'];
  foreach($steps as $index=>$step){
   $stepNumber=$index+1;
   if(!is_array($step)||array_diff(array_keys($step),$allowed)||($requireComplete&&(!isset($step['procedure'],$step['personnel'])||(!array_key_exists('durationComponents',$step)&&(!array_key_exists('duration',$step)||!array_key_exists('unit',$step))))))throw ValidationException::withMessages(['procedures'=>"Procedure step {$stepNumber} is malformed or incomplete."]);
   if(isset($step['clientAction'])&&(!is_string($step['clientAction'])||mb_strlen($step['clientAction'])>1000))throw ValidationException::withMessages(['procedures'=>"Client action in step {$stepNumber} must be no more than 1,000 characters."]);
   $procedure=$step['procedure']??null;$personnel=$step['personnel']??null;$duration=$step['duration']??null;$unit=$step['unit']??null;
   if($procedure!==null&&(!is_string($procedure)||mb_strlen($procedure)>1000))throw ValidationException::withMessages(['procedures'=>"Agency action in step {$stepNumber} must be no more than 1,000 characters."]);
   if($personnel!==null&&(!is_string($personnel)||mb_strlen($personnel)>300))throw ValidationException::withMessages(['procedures'=>"Responsible designation in step {$stepNumber} must be no more than 300 characters."]);
   if($requireComplete&&(!is_string($procedure)||trim($procedure)===''))throw ValidationException::withMessages(['procedures'=>"Step {$stepNumber} needs an agency action."]);
   if($requireComplete&&(!is_string($personnel)||trim($personnel)===''))throw ValidationException::withMessages(['procedures'=>"Step {$stepNumber} needs a responsible designation."]);
   if(array_key_exists('durationComponents',$step)){
    $parts=$step['durationComponents'];
    if(!is_array($parts)||array_diff(array_keys($parts),\App\Support\ArtaDuration::COMPONENTS)||array_diff(\App\Support\ArtaDuration::COMPONENTS,array_keys($parts)))throw ValidationException::withMessages(['procedures'=>"Duration in step {$stepNumber} must include working days, hours, and minutes."]);
    $components=\App\Support\ArtaDuration::normalize($parts);
    if($components===null)throw ValidationException::withMessages(['procedures'=>"Duration components in step {$stepNumber} must be non-negative whole numbers."]);
    if($requireComplete&&!\App\Support\ArtaDuration::isPositive($components))throw ValidationException::withMessages(['procedures'=>"Step {$stepNumber} needs a positive total duration."]);
   }else{
    if($duration!==null&&(!is_int($duration)||$duration<1||$duration>self::SAFE_INTEGER_MAX))throw ValidationException::withMessages(['procedures'=>"Duration in step {$stepNumber} must be a positive whole number."]);
    if($requireComplete&&$duration===null)throw ValidationException::withMessages(['procedures'=>"Step {$stepNumber} needs a processing time."]);
    if(($unit!==null&&!in_array($unit,['Minutes','Hours','Working Days'],true))||($requireComplete&&!in_array($unit,['Minutes','Hours','Working Days'],true)))throw ValidationException::withMessages(['procedures'=>"Step {$stepNumber} needs a valid time unit."]);
   }
  }
 }
}
