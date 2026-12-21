<?php
namespace App\Http\Controllers;
use App\Support\{StaffAuth,VisitorAccess,OfficeCalendar,SystemAudit,ApplicantResponse};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt};
use Illuminate\Support\Str;
class AppointmentController extends Controller {
 private function requirementsTransition(object $row,array &$a,string $next,?object $actor,string $reason): void {
  if(!config('services.appointment_lifecycle_integration',false))return;
  $key=$a['assignmentKey']??('appointment:'.$row->id);$old=$a['requestStatus']??null;
  abort_unless($old!==null,409,'The previous transaction status is unknown and needs review.');
  $queue=$row->queue_id?DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first():null;
  if($queue){$q=\App\Support\QueueData::read($queue->portal_payload);abort_unless(($q['assignmentKey']??$key)===$key&&($q['requestStatus']??null)===$old,409,'The visit request status changed. Refresh and try again.');}
  $record=$row->queue_id?DB::table('shared_transactions')->where('queue_id',$row->queue_id)->lockForUpdate()->first():null;
  if($record){$t=json_decode(Crypt::decryptString($record->payload),true);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===$old,409,'The service record changed. Refresh and try again.');}
  $reference=str_starts_with($key,'queue:')?($q['visitId']??$row->visit_id):($a['requestReference']??$a['code']??$row->visit_id);
  $who=$actor??(object)['id'=>null,'full_name'=>'Visitor'];
  \App\Support\TransactionLifecycleService::change($key,$reference,$old,$next,$who,$reason);
  if($old===$next)return;
  $entry=['from'=>$old,'to'=>$next,'by'=>$who->full_name,'at'=>now()->toIso8601String(),'reason'=>$reason];
  $a['requestStatus']=$next;$a['requestStatusReason']=$reason;$a['requestStatusHistory'][]=$entry;
  if($queue){$q['requestStatus']=$next;$q['requestStatusReason']=$reason;DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>\App\Support\QueueData::write($q)]);}
  if($record){$t['requestStatus']=$next;$t['requestStatusReason']=$reason;$t['requestStatusRevision']=(int)($t['requestStatusRevision']??0)+1;$t['requestStatusHistory'][]=$entry;DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}
 }
 private function submissionsReady(array $a): bool {
  if(!empty($a['missingRequirements']))return false;
  foreach($a['attachments']??[] as $file)if(in_array($file['review']['status']??null,['Needs correction','Invalid'],true))return false;
  return true;
 }
 public static function present(object $row, ?array $settings=null, ?object $staff=null, ?array $queueRows=null): array {
  $a=json_decode(Crypt::decryptString($row->payload),true);
  foreach(['checkedInAt','calledAt','servingAt','completedAt'] as $field)unset($a[$field]);
  if($row->queue_id&&in_array($row->status,['Checked-in','Completed','Cancelled','Declined'])){
   $queue=$queueRows!==null?($queueRows[$row->queue_id]??null):DB::table('queues')->where('id',$row->queue_id)->first();
   if($queue)$a=array_merge($a,array_intersect_key(\App\Support\QueueData::read($queue->portal_payload),array_flip(['checkedInAt','calledAt','servingAt','completedAt','requestStatus','requestStatusReason'])));
  }
  $a['requestStatus']??=null;
  $record=array_merge($a,['id'=>$row->id,'requestReference'=>$a['requestReference']??$a['code']??$row->visit_id,'visitId'=>str_starts_with($row->visit_id,'VIS-')?$row->visit_id:null,'status'=>$row->status,'date'=>$row->date,'time'=>$row->time,'queueId'=>$row->queue_id,'revision'=>$row->revision,'shared'=>true]);
  $record['transactionStatus']=\App\Support\TransactionStatus::label($record['requestStatus']??null);
  $record['queueNumber']=($row->date===now('Asia/Manila')->toDateString()&&in_array($row->status,['Booked','Checked-in','Completed','No-show'],true))
   ? ((($row->queue_day??null)===$row->date?($row->queue_number??null):null)?:((($a['queueDay']??null)===$row->date)?($a['queueNumber']??null):null)) : null;
  unset($record['arrivalStatus'],$record['lateMinutes']);
  if($row->date&&$row->time&&in_array($row->status,['Booked','Checked-in','Completed'],true)){
   $scheduled=CarbonImmutable::parse($row->date.' '.$row->time,'Asia/Manila');
   $arrival=!empty($record['checkedInAt'])?CarbonImmutable::parse($record['checkedInAt']):($row->status==='Booked'?CarbonImmutable::now('Asia/Manila'):null);
   $grace=max(0,(int)(($settings??\App\Support\VisitFlow::settings())['gracePeriodMinutes']??15));
   if($arrival&&$arrival->greaterThanOrEqualTo($scheduled->addMinutes($grace))&&$arrival->greaterThan($scheduled)){
    $record['arrivalStatus']='Late';$record['lateMinutes']=(int)$scheduled->diffInMinutes($arrival);
   }
  }
  $record['reviewDueAt']=\App\Support\VisitProcess::reviewDeadline($row)->toIso8601String();
  $record['needsRescheduling']=!empty($a['reviewExpiredAt'])&&$row->status==='Requested'&&!$row->date;
  $record['arrivalPolicy']=['earlyMinutes'=>30,'lateMinutes'=>max(1,(int)(($settings??\App\Support\VisitFlow::settings())['noShowThresholdMinutes']??60))];
  if(request()->bearerToken()&&\App\Support\ServicePrivacy::confidential($row->service_key)){
   $files=\App\Support\ConfidentialFileAccess::resolve('appointment',(string)$row->id,'');
   $record['attachments']=array_map(function($file,$index)use($files){
    $copy=$file;unset($copy['dataUrl']);$meta=$files?\App\Support\ConfidentialFileAccess::findFile($files,'attachment:'.$index):null;
    if($meta){$copy['confidentialFile']=true;$copy['confidentialFileId']=$meta['fileId'];}
    return $copy;
   },$record['attachments']??[],array_keys($record['attachments']??[]));
   foreach($record['documentVersions']??[] as $index=>$versions)foreach($versions as $versionIndex=>$file){unset($record['documentVersions'][$index][$versionIndex]['dataUrl']);$meta=$files?\App\Support\ConfidentialFileAccess::findFile($files,'version:'.$index.':'.$versionIndex):null;if($meta){$record['documentVersions'][$index][$versionIndex]['confidentialFile']=true;$record['documentVersions'][$index][$versionIndex]['confidentialFileId']=$meta['fileId'];}}
  }
  if(!request()->bearerToken())unset($record['documentVersions']);
  $record['ticketHtml']= view('tickets.appointment',['ticket'=>$record,'logoSrc'=>'../Landing/uniserve.png'])->render();
  unset($record['permissions']);
  if(request()->bearerToken()){
   $staff=$staff??StaffAuth::user(request(),'ADMIN');
   if(\App\Support\ServicePrivacy::confidential($row->service_key))$record['confidentialRecordAuthorized']=\App\Support\CaseAccess::canViewAppointment($staff,$row);
   $canEdit=\App\Support\CaseAccess::canEditAppointment($staff,$row);
   $record['permissions']=['editAppointment'=>$canEdit,'editFollowUp'=>!in_array($row->status,['Cancelled','Declined'],true)&&$canEdit];
  } else {
   $record=ApplicantResponse::appointment($record);
   $record['processingDeadline']=app(PersonnelAssignmentController::class)->applicantProcessingDeadline('appointment',$row->id);
  }
  return $record;
 }
 public function access(Request $r,object $row): void {
  if($r->bearerToken()){$u=StaffAuth::user($r,'ADMIN');abort_unless(\App\Support\CaseAccess::canViewAppointment($u,$row),403,'Confidential case assignment is required.');if(!$r->isMethod('GET')&&\App\Support\ServicePrivacy::confidential($row->service_key))abort_unless(\App\Support\CaseAccess::canEditAppointment($u,$row),403,'An assigned confidential case with edit access is required.');return;}
  abort_unless(\App\Support\EmailIndex::key(VisitorAccess::email($r))===$row->email,403,'This visit belongs to another visitor.');
 }
 private function open(): void { \App\Support\Availability::requireOpen(); }
 /** One active appointment per verified visitor email, service and date. Call under the office_calendar lock. */
 private static function requireNoDuplicateAppointment(string $emailKey,string $serviceKey,string $date,?string $except=null): void {
  $duplicate=DB::table('shared_appointments')->where('email',$emailKey)->where('service_key',$serviceKey)->where('date',$date)
   ->whereIn('status',\App\Support\IntakeCapacity::ACTIVE_APPOINTMENT)->when($except,fn($q)=>$q->where('id','!=',$except))->exists();
  abort_if($duplicate,409,'An active appointment for this service on this date already exists for this visitor. Check or cancel the existing request in Check My Visit instead of submitting another.');
 }
 public function services(Request $request) {
  // A bearer token selects the staff projection, so validate it before returning
  // fields intentionally omitted from the visitor projection.
  if($request->bearerToken()){
   $staff=StaffAuth::user($request);
   abort_unless(in_array($staff->role,['ADMIN','SUPER_ADMIN'],true),403,'Staff access required.');
  }
  // Resolve the current Citizen's Charter once; applicants only see its public details
  // when it is officially verified (never local mock data).
  $currentCharter=null;
  if(!$request->bearerToken()){
   $settings=json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true);
   $charter=is_array($settings)&&is_array($settings['citizensCharter']??null)?$settings['citizensCharter']:[];
   $status=\App\Support\ArtaReadiness::charterStatus($charter,now('Asia/Manila')->toDateString());
   if($status['ready']&&is_array($status['document']))$currentCharter=$status['document'];
  }
  return response()->json(['services'=>DB::table('service_catalog')->get()->sortBy([['label', 'asc'], ['key', 'asc']], SORT_NATURAL | SORT_FLAG_CASE)->values()->map(function($s)use($request,$currentCharter){
  $service=json_decode($s->payload,true)+['confidential'=>\App\Support\ServicePrivacy::confidential($s->key)];
  if(!$request->bearerToken())$service=ApplicantResponse::service($service,$currentCharter);
  if($request->boolean('metadata'))foreach(['templates','examples'] as $field)if(isset($service[$field])&&is_array($service[$field]))$service[$field]=array_map(function($file){unset($file['dataUrl']);return $file;},$service[$field]);
  return $service;
 })]);}
 public function serviceDetails(Request $request,string $key) {
  StaffAuth::user($request,'ADMIN');
  $row=DB::table('service_catalog')->where('key',$key)->first();abort_unless($row,404,'Service not found.');
  return response()->json(['service'=>json_decode($row->payload,true)+['confidential'=>\App\Support\ServicePrivacy::confidential($row->key)]]);
 }
 public function saveService(Request $r,string $key) {
  $u=StaffAuth::user($r,'ADMIN');abort_if($r->exists('arta'),403,'Only the Super Admin can change ARTA configuration.');abort_unless(preg_match('/^[a-z0-9_\-]{1,50}$/',$key),422,'Invalid service key.');
  $d=$r->validate(['confidential'=>'sometimes|boolean','label'=>'required|string|max:150','desc'=>'nullable|string|max:1000','announcement'=>'nullable|string|max:1000','icon'=>'required|string|max:30','requirements'=>'array|max:30','requirements.*'=>'string|max:200','walkinRequirements'=>'sometimes|array|max:30','walkinRequirements.*'=>'string|max:200','appointmentRequirements'=>'sometimes|array|max:30','appointmentRequirements.*'=>'string|max:200','walkinOptionalRequirements'=>'sometimes|array|max:30','walkinOptionalRequirements.*'=>'string|max:200','appointmentOptionalRequirements'=>'sometimes|array|max:30','appointmentOptionalRequirements.*'=>'string|max:200','templates'=>'array|max:10','templates.*.name'=>'required|string|max:200','templates.*.dataUrl'=>'required|string|max:3000000','templates.*.visitType'=>'sometimes|in:both,walkin,appointment','examples'=>'sometimes|array|max:10','examples.*.name'=>'required|string|max:200','examples.*.dataUrl'=>'required|string|max:3000000','examples.*.visitType'=>'sometimes|in:both,walkin,appointment']);
  $before=\App\Support\ServicePrivacy::confidential($key);
  if(array_key_exists('confidential',$d)&&$d['confidential']!==$before)abort_unless($u->manage_service_confidentiality??false,403,'Manage Service Confidentiality permission is required to change this setting.');
  $d['confidential']=$d['confidential']??$before;
  foreach($d['templates']??[] as $file)abort_unless(preg_match('~^data:(application/pdf|image/png|image/jpeg|application/msword|application/vnd\.[a-z0-9.+-]+);base64,[A-Za-z0-9+/=]+$~',$file['dataUrl']),422,'Use a PDF, Office document, PNG or JPEG template.');
  foreach($d['examples']??[] as &$file){
   abort_unless(preg_match('~^data:(application/pdf|application/vnd\.openxmlformats-officedocument\.wordprocessingml\.document|image/png|image/jpeg);base64,([A-Za-z0-9+/=]+)$~',$file['dataUrl'],$match),422,'Use a PDF, DOCX, PNG or JPEG example.');
   $bytes=base64_decode($match[2],true);
   abort_unless($bytes!==false&&strlen($bytes)<=2*1024*1024,422,'An example is invalid or larger than 2 MB.');
   if($match[1]==='application/vnd.openxmlformats-officedocument.wordprocessingml.document'){
    abort_unless(preg_match('/\.docx$/i',$file['name'])&&class_exists(\ZipArchive::class),422,'An example is not a valid DOCX file.');
    $tmp=tmpfile();abort_unless($tmp!==false,422,'Could not validate the DOCX example.');
    try{
     $written=fwrite($tmp,$bytes);$zip=new \ZipArchive();
     $opened=$written===strlen($bytes)&&$zip->open(stream_get_meta_data($tmp)['uri'],\ZipArchive::RDONLY)===true;
     $valid=$opened&&$zip->locateName('[Content_Types].xml')!==false&&$zip->locateName('word/document.xml')!==false&&$zip->locateName('word/vbaProject.bin')===false;
     if($opened)$zip->close();
    }finally{fclose($tmp);}
    abort_unless($valid,422,'An example is not a valid DOCX file.');
   }else abort_unless((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)===$match[1],422,'An example is invalid or larger than 2 MB.');
   $file=['name'=>$file['name'],'dataUrl'=>$file['dataUrl'],'type'=>$match[1],'size'=>strlen($bytes)]+(isset($file['visitType'])?['visitType'=>$file['visitType']]:[]);
  }unset($file);
  DB::transaction(function()use($u,$key,$d,$before){
  $existing=DB::table('service_catalog')->where('key',$key)->lockForUpdate()->first();$old=$existing?json_decode($existing->payload,true):[];
  if($before&&!$d['confidential']){
   $hasHistory=DB::table('shared_appointments')->where('service_key',$key)->exists();
   if(!$hasHistory)foreach(DB::table('shared_transactions')->get(['payload']) as $row){$transaction=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);if(($transaction['service']??'')===$key){$hasHistory=true;break;}}
   abort_if($hasHistory,409,'Confidentiality cannot be removed while records exist for this service.');
  }
  if(array_key_exists('arta',$old))$d['arta']=$old['arta'];
  if(!array_key_exists('examples',$d))$d['examples']=$old['examples']??[];
  foreach(['templates','examples'] as $field)foreach($d[$field]??[] as $index=>$file)if(!isset($file['visitType'])){ $previous=collect($old[$field]??[])->first(fn($item)=>($item['name']??null)===($file['name']??null));$d[$field][$index]['visitType']=$previous['visitType']??'both'; }
  foreach(['walkinRequirements','appointmentRequirements','walkinOptionalRequirements','appointmentOptionalRequirements'] as $field)if(!array_key_exists($field,$d)&&array_key_exists($field,$old))$d[$field]=$old[$field];
  // An optional document already listed as required stays required only.
  foreach(['walkin','appointment'] as $type){$field=$type.'OptionalRequirements';if(!array_key_exists($field,$d))continue;$required=array_map('trim',$d[$type.'Requirements']??$d['requirements']??[]);$d[$field]=array_values(array_unique(array_filter(array_map('trim',$d[$field]),fn($value)=>$value!==''&&!in_array($value,$required,true))));}
  $changes=[];
  foreach(['label'=>'Name','desc'=>'Description','announcement'=>'Announcement','icon'=>'Icon'] as $field=>$label)if(($old[$field]??'')!==($d[$field]??''))$changes[]=['field'=>$label,'from'=>$field==='label'?($old[$field]??''):'','to'=>$field==='label'?($d[$field]??''):'Updated'];
  foreach(['requirements'=>'Requirements','walkinRequirements'=>'Walk-in requirements','appointmentRequirements'=>'Appointment requirements','walkinOptionalRequirements'=>'Walk-in supporting documents (optional)','appointmentOptionalRequirements'=>'Appointment supporting documents (optional)','templates'=>'Blank forms','examples'=>'Filled-out examples'] as $field=>$label)if(($old[$field]??[])!==($d[$field]??[]))$changes[]=['field'=>$label,'from'=>count($old[$field]??[]).' items','to'=>count($d[$field]??[]).' items; updated'];
  DB::table('service_catalog')->updateOrInsert(['key'=>$key],['label'=>$d['label'],'payload'=>json_encode($d+['key'=>$key])]);\App\Support\ServiceCatalog::flush();SystemAudit::record($u,'Settings','Saved service '.$d['label'],$key,$changes);
  if($before!==$d['confidential']){
   if($d['confidential'])foreach(DB::table('shared_transactions')->get() as $row){$t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);if(($t['service']??'')===$key)DB::table('confidential_cases')->insertOrIgnore(['id'=>$t['id'],'code'=>$t['code']??$t['id'],'created_at'=>now(),'updated_at'=>now()]);}
   if(!$d['confidential']&&\App\Support\ConfidentialFileAccess::ready()){
    $pending=DB::table('confidential_file_requests')->where('service_key',$key)->where('status','Pending Approval')->lockForUpdate()->get(['id','file_id','reference']);
    foreach($pending as $accessRequest){$changed=DB::table('confidential_file_requests')->where('id',$accessRequest->id)->where('status','Pending Approval')->update(['status'=>'Cancelled','pending_key'=>null,'decision_at'=>now(),'decision_reason'=>'The service is no longer marked confidential.','updated_at'=>now()]);if($changed)\App\Support\SystemAudit::record($u,'Confidential','Confidential file request cancelled after service authorization changed',$accessRequest->reference,[['field'=>'Access request','from'=>'','to'=>$accessRequest->id],['field'=>'File identifier','from'=>'','to'=>$accessRequest->file_id],['field'=>'Outcome','from'=>'Pending Approval','to'=>'Cancelled']]);}
    $grants=DB::table('confidential_file_permissions as p')->join('confidential_file_requests as r','r.id','=','p.request_id')->where('r.service_key',$key)->whereNull('p.revoked_at')->where('p.expires_at','>',now())->lockForUpdate()->get(['p.id','p.file_id','r.id as request_id','r.reference']);
    foreach($grants as $grant){$changed=DB::table('confidential_file_permissions')->where('id',$grant->id)->whereNull('revoked_at')->update(['revoked_at'=>now(),'revocation_reason'=>'The service is no longer marked confidential.','updated_at'=>now()]);if($changed)\App\Support\SystemAudit::record($u,'Confidential','File access revoked after service authorization changed',$grant->reference,[['field'=>'Access request','from'=>'','to'=>$grant->request_id],['field'=>'File identifier','from'=>'','to'=>$grant->file_id],['field'=>'Reason','from'=>'','to'=>'The service is no longer marked confidential.']]);}
   }
   SystemAudit::record($u,'Confidential',$d['confidential']?'Service marked confidential':'Service confidentiality removed',$key,[['field'=>'Confidential','from'=>$before?'Yes':'No','to'=>$d['confidential']?'Yes':'No']]);
  }
});return response()->json(['saved'=>true]);
 }
 public function deleteService(Request $r,string $key) {
  $u=StaffAuth::user($r,'ADMIN');abort_if(\App\Support\ServicePrivacy::confidential($key),409,'This confidential service cannot be deleted by an Admin.');abort_if(DB::table('shared_appointments')->where('service_key',$key)->whereIn('status',['Requested','Booked','Checked-in'])->exists(),409,'This service has active appointments.');DB::table('service_catalog')->where('key',$key)->delete();\App\Support\ServiceCatalog::flush();SystemAudit::record($u,'Settings','Removed service',$key);return response()->json(['saved'=>true]);
 }
 public function index(Request $r) {
  $u=StaffAuth::user($r,'ADMIN');\App\Support\QueueDayClosure::run();\App\Support\QueueNumber::assignAppointmentsForDay(\App\Support\QueueNumber::today());
  $appointments=DB::table('shared_appointments')->orderByDesc('created_at')->get();
  $queueRows=[];foreach($appointments->pluck('queue_id')->filter()->unique()->values()->chunk(500) as $ids)foreach(DB::table('queues')->whereIn('id',$ids->all())->get() as $queue)$queueRows[$queue->id]=$queue;
  $settings=\App\Support\VisitFlow::settings();
  return response()->json(['appointments'=>$appointments->map(function($a)use($u,$settings,$queueRows,$r){$record=self::present($a,$settings,$u,$queueRows);if(!\App\Support\CaseAccess::canViewAppointment($u,$a)){$caseId=null;if($a->queue_id){$queue=$queueRows[$a->queue_id]??null;$data=$queue?\App\Support\QueueData::read($queue->portal_payload):[];$caseId=$data['transactionId']??DB::table('shared_transactions')->where('queue_id',$a->queue_id)->value('id');} $case=$caseId?DB::table('confidential_cases')->where('id',$caseId)->first(['id','code']):null;$record=array_intersect_key($record,array_flip(['id','visitId','code','service','serviceKey','status','date','time','revision','shared','createdAt']))+['name'=>'Restricted record','type'=>'','attachments'=>[],'restricted'=>true,'confidentialCase'=>$case?['id'=>$case->id,'code'=>$case->code]:null];}if($r->boolean('metadata')){unset($record['ticketHtml'],$record['documentVersions']);foreach($record['attachments']??[] as $index=>$file)unset($record['attachments'][$index]['dataUrl']);$record['detailsIncomplete']=true;}return $record;})]);
 }
 public function show(Request $r,string $visitId) {
  \App\Support\QueueNumber::assignAppointmentsForDay(\App\Support\QueueNumber::today());
  \App\Support\QueueDayClosure::run();
  $compact=preg_replace('/[^A-Z0-9]/','',strtoupper($visitId));$candidates=[strtoupper($visitId)];
  if(preg_match('/^VIS[A-Z0-9]{8}$/',$compact)){$suffix=substr($compact,3);$candidates[]='VIS-'.$suffix;$candidates[]='VIS-'.substr($suffix,0,4).'-'.substr($suffix,4);}
  $row=DB::table('shared_appointments')->where(fn($q)=>$q->whereIn('visit_id',$candidates)->orWhere('id',$visitId))->first();
  // Older follow-up appointments keep their reference inside the encrypted payload.
  if(!$row&&preg_match('/^APT-[A-Z0-9]{6,8}$/',strtoupper($visitId))){
   $query=DB::table('shared_appointments');
   if($r->bearerToken())StaffAuth::user($r,'ADMIN');else $query->where('email',\App\Support\EmailIndex::key(VisitorAccess::email($r)));
   $matches=[];foreach($query->cursor() as $candidate){
    $payload=json_decode(Crypt::decryptString($candidate->payload),true);
    if(hash_equals(strtoupper((string)($payload['code']??'')),strtoupper($visitId)))$matches[]=$candidate;
    if(count($matches)>1)break;
   }
   abort_if(count($matches)>1,409,'More than one visit matches this reference. Use your Visit ID or contact OSS.');
   $row=$matches[0]??null;
  }
  abort_unless($row,404,'Appointment not found.');$this->access($r,$row);
  $queue=$row->queue_id&&in_array($row->status,['Checked-in','Completed','Cancelled'])?DB::table('queues')->where('id',$row->queue_id)->first():null;
  $queueData=$queue?($r->bearerToken()?\App\Support\QueueData::forStaff(\App\Support\QueueData::read($queue->portal_payload),StaffAuth::user($r,'ADMIN')):\App\Support\QueueData::read($queue->portal_payload)):null;
  if($queueData&&!$r->bearerToken()){$queueData['processingDeadline']=app(PersonnelAssignmentController::class)->applicantProcessingDeadline('queue',$queue->id);$queueData=ApplicantResponse::queue($queueData);}
  return response()->json(['appointment'=>self::present($row),'queue'=>$queueData]);
 }
 public function slots(Request $r) {
  $d=$r->validate(['date'=>'required|date_format:Y-m-d','office'=>'required|string|max:150','exclude'=>'nullable|string|max:80','serviceKey'=>'nullable|string|max:100']);
  $except=null;
  if(!empty($d['exclude'])){$row=DB::table('shared_appointments')->where('id',$d['exclude'])->first();abort_unless($row,404);$this->access($r,$row);$except=$row->id;}
  $serviceKey=$except ? $row->service_key : ($d['serviceKey'] ?? null);
  $capacity=\App\Support\IntakeCapacity::appointment($d['date'],$except);
  $availability=\App\Support\AppointmentSlots::availability($d['date'],$d['office'],$except,$serviceKey,$capacity);
  // Visitors cannot submit new requests during a global pause, so they see no slots; staff keep scheduling.
  $visitorPaused=!$r->bearerToken()&&!$except&&$capacity['globalPaused'];
  $result=['offices'=>\App\Support\AppointmentSlots::offices(),'slots'=>$visitorPaused?[]:array_values(array_map(fn($slot)=>$slot['time'],array_filter($availability,fn($slot)=>$slot['available']))),'slotMinutes'=>$capacity['slotMinutes'],
   'dailyCapacity'=>['limit'=>$capacity['limit'],'remaining'=>$capacity['remaining'],'full'=>$capacity['full'],'configured'=>$capacity['configured'],'paused'=>$visitorPaused||$capacity['datePaused']]+($r->bearerToken()?['booked'=>$capacity['booked']]:[])];
  if($r->bearerToken()){
   StaffAuth::user($r,'ADMIN');$result['availability']=$availability;
   if($except&&in_array($row->status,['Requested','Booked','Checked-in'])&&$row->date===$d['date']){
    $editing=self::present($row);
    if(($editing['office']??'Office of Student Services')===$d['office'])$result['currentReservation']=['time'=>$row->time,'status'=>$row->status];
   }
  }
  return response()->json($result);
 }
 public function offices() { return response()->json(['offices'=>\App\Support\AppointmentSlots::offices()]); }
 public function store(Request $r) {
  $r->merge(['contact'=>\App\Support\PhilippineContact::normalize($r->input('contact','')),'email'=>strtolower(trim((string)$r->input('email','')))]);
  $d=$r->validate(['office'=>'required|string|max:150','date'=>'required|date_format:Y-m-d','time'=>'required|date_format:H:i','submissionKey'=>'nullable|uuid','type'=>'required|in:Student,Guest','name'=>['required','string','max:150','regex:/^[\p{L}\p{M}][\p{L}\p{M}\x{27}\x{2019}\x{2018} .-]*$/u'],'email'=>['required','email','max:120'],'contact'=>['required','regex:/^09[0-9]{9}$/'],'serviceKey'=>'required|string|exists:service_catalog,key','idNumber'=>'nullable|string|max:50','idType'=>'nullable|string|max:100','guestClass'=>'nullable|string|max:100','isSenior'=>'boolean','isPWD'=>'boolean','attachments'=>'present|array|max:60','attachments.*.name'=>'required|string|max:200','attachments.*.dataUrl'=>'required|string|max:7000000','attachments.*.requirement'=>'nullable|string|max:200']);
  \App\Support\VisitorEmailPolicy::assertAllowed($d['type'],$d['email']);
  VisitorAccess::requireEmail($r,$d['email']);
  $result=DB::transaction(function()use($d){
   DB::table('office_calendar')->where('id',1)->lockForUpdate()->first();\App\Support\VisitFlow::requireIntake();
   if(!empty($d['submissionKey'])){
    $existing=DB::table('shared_appointments')->where('submission_key',$d['submissionKey'])->first();
    if($existing){request()->attributes->set('system_audit_recorded',true);return ['appointment'=>self::present($existing),'emailQueued'=>false];}
   }
   abort_if(\App\Support\IntakeCapacity::config()['appointmentBookingPaused'],409,'New appointment requests are paused at the moment. Please try again later.');
   \App\Support\AppointmentSlots::reserve($d['date'],$d['time'],$d['office'],null,$d['serviceKey']);
   $svc=DB::table('service_catalog')->where('key',$d['serviceKey'])->first();
   $catalog=json_decode($svc->payload,true)??[];
   $requirements=array_map('trim',\App\Support\ServiceRequirements::forVisit($catalog,'appointment'));
   if(!array_key_exists('appointmentRequirements',$catalog)&&empty($d['attachments'])&&!\App\Support\ServiceRequirements::onlyPaymentProofRequirements($catalog,'appointment'))throw \Illuminate\Validation\ValidationException::withMessages(['attachments'=>'Upload at least one supporting document.']);
   $files=[];$totalBytes=0;$requirementCounts=[];
   foreach($d['attachments']??[] as $f){
    abort_unless(preg_match('~^data:(application/pdf|image/png|image/jpeg);base64,([A-Za-z0-9+/=]+)$~',$f['dataUrl'],$m),422,'Upload PDF, PNG or JPEG files only.');
    $bytes=base64_decode($m[2],true);abort_unless($bytes!==false && strlen($bytes)<=5*1024*1024,422,'Each file must be at most 5 MB.');
    $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);abort_unless($mime===$m[1],422,'File contents do not match its type.');
    $requirement=trim($f['requirement']??'');abort_if($requirement!==''&&!in_array($requirement,$requirements,true),422,'Select a requirement listed for this service.');
    if($requirement!==''){ $requirementCounts[$requirement]=($requirementCounts[$requirement]??0)+1;abort_if($requirementCounts[$requirement]>2,422,'Upload at most two files per requirement.'); }
    $totalBytes+=strlen($bytes);abort_if($totalBytes>40*1024*1024,422,'Files must be no more than 40 MB in total.');
    $file=['name'=>$f['name'],'dataUrl'=>$f['dataUrl'],'size'=>strlen($bytes),'type'=>$mime];
    if($requirement!=='')$file['review']=['status'=>'Pending review','requirement'=>$requirement,'serviceKey'=>$d['serviceKey']];
    $files[]=$file;
   }
   $missing=array_values(array_filter(array_unique(array_filter($requirements)),fn($requirement)=>empty($requirementCounts[$requirement])));
   if($missing)throw \Illuminate\Validation\ValidationException::withMessages(['attachments'=>'Upload a file for each requirement: '.implode(', ',$missing).'.']);
   // Input errors are reported first; then one active request per visitor, service and date (still under the lock).
   self::requireNoDuplicateAppointment(\App\Support\EmailIndex::key($d['email']),$d['serviceKey'],$d['date']);
   do{$visitId='APT-'.strtoupper(Str::random(6));}while(DB::table('shared_appointments')->where('visit_id',$visitId)->orWhere('id',$visitId)->exists());
   $receivedAt=now()->toIso8601String();foreach($files as &$file)$file['uploadedAt']=$receivedAt;unset($file);
   $a=array_merge($d,['id'=>$visitId,'code'=>$visitId,'requestReference'=>$visitId,'visitId'=>null,'email'=>strtolower($d['email']),'service'=>$svc->label,'status'=>'Requested','requestStatus'=>'Pending','date'=>$d['date'],'time'=>$d['time'],'preferredDate'=>$d['date'],'preferredTime'=>$d['time'],'queueId'=>null,'attachments'=>$files,'createdAt'=>$receivedAt,'shared'=>true,'revision'=>0]);
   $a['assignmentKey']='appointment:'.$a['id'];$a['artaSnapshot']=\App\Support\ArtaSnapshot::forService($d['serviceKey']);$a['documentOutputSnapshot']=\App\Support\DocumentOutput::forService($d['serviceKey']);$a['requirementsSnapshot']=\App\Support\ServiceRequirements::snapshot($d['serviceKey'],'appointment');$a['receivedAt']=$a['createdAt'];
   $a['possibleDuplicate']=DB::table('shared_appointments')->where('email',\App\Support\EmailIndex::key($a['email']))->where('service_key',$d['serviceKey'])->whereIn('status',['Requested','Booked','Checked-in'])->exists();
   DB::table('shared_appointments')->insert(['id'=>$a['id'],'visit_id'=>$visitId,'email'=>\App\Support\EmailIndex::key($a['email']),'service_key'=>$d['serviceKey'],'submission_key'=>$d['submissionKey']??null,'status'=>'Requested','date'=>$d['date'],'time'=>$d['time'],'payload'=>Crypt::encryptString(json_encode($a)),'created_at'=>now(),'updated_at'=>now()]);
   $body='Hi '.$a['name'].",\n\nWe received your appointment request. OSS will review it and email you when it is confirmed or if you need to take another step. This is not a confirmed appointment; please wait for a confirmation email before travelling.\n\nService: ".$a['service']."\nDate: ".CarbonImmutable::parse($d['date'],'Asia/Manila')->format('l, F j, Y')."\nTime: ".CarbonImmutable::parse($d['date'].' '.$d['time'],'Asia/Manila')->format('g:i A')."\nRequest reference: ".$visitId."\n\nOffice of Student Services";
   $requestPass=['name'=>$a['name'],'email'=>$a['email'],'type'=>$a['type']??'Guest','guestClass'=>$a['guestClass']??'','isSenior'=>$a['isSenior']??false,'isPWD'=>$a['isPWD']??false,'service'=>$a['service'],'status'=>'Requested','date'=>$a['date'],'time'=>$a['time'],'requestReference'=>$visitId,'createdAt'=>$a['createdAt']];
   $attachment=['name'=>'UniServe-'.$visitId.'-ticket.pdf','mime'=>'application/pdf','content'=>\App\Support\VisitTicketPdf::appointment($requestPass)];
   $emailQueued=(bool)DB::table('notification_outbox')->insertOrIgnore(\App\Support\PrivateNotification::fields($a['email'],'Appointment request received',$body,$attachment)+['visit_id'=>$visitId,'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'request-received','dedup_key'=>hash('sha256','request-received|'.$visitId),'actor_id'=>'visitor','created_at'=>now(),'updated_at'=>now()]);
   SystemAudit::record(null,'Appointments','Appointment request received',$visitId,[['field'=>'Supporting files','from'=>'','to'=>(string)count($files)]]);

   return ['appointment'=>self::present(DB::table('shared_appointments')->where('id',$a['id'])->first()),'emailQueued'=>$emailQueued];
  });
  $result['ticketEmailStatus']=\App\Support\VisitTicketEmail::status('request-received',$result['appointment']['visitId']??$result['appointment']['requestReference']);
  // Mailbox ownership is verified before accepting the request.
  if(($result['emailQueued']||$result['ticketEmailStatus']==='queued')&&config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password')){
   try{\App\Jobs\DeliverAppointmentNotifications::dispatch();$result['ticketEmailStatus']=\App\Support\VisitTicketEmail::status('request-received',$result['appointment']['visitId']??$result['appointment']['requestReference']);}catch(\Throwable $e){report($e);}
  }
  return response()->json(['appointment'=>$result['appointment'],'ticketEmailStatus'=>$result['ticketEmailStatus']],201);
 }
 public function approvalPreview(Request $r) {
  StaffAuth::user($r,'ADMIN');
  $d=$r->validate(['date'=>'required|date_format:Y-m-d','ids'=>'required|array|min:1|max:100','ids.*'=>'required|string|max:80|distinct']);
  $results=[];
  foreach($d['ids'] as $id){
   try {
    $row=DB::table('shared_appointments')->where('id',$id)->first();abort_unless($row,404);$this->access($r,$row);
    abort_unless($row->status==='Requested'&&$row->date===$d['date'],409);
    $slots=\App\Support\AppointmentSlots::slots($row->date,'Office of Student Services',$row->id,$row->service_key);
    $results[]=['id'=>$id,'time'=>in_array($row->time,$slots,true)?$row->time:($slots[0]??null)];
   } catch (\Throwable $e) { if(!$e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface)report($e);$results[]=['id'=>$id,'unavailable'=>true]; }
  }
  return response()->json(['results'=>$results]);
 }
 public function bulkApprove(Request $r) {
  StaffAuth::user($r,'ADMIN');
  $d=$r->validate(['requests'=>'required|array|min:1|max:100','requests.*.id'=>'required|string|max:80|distinct','requests.*.revision'=>'required|integer|min:0']);
  $results=[];$day=null;
  foreach($d['requests'] as $item){
   try{
    $row=DB::table('shared_appointments')->where('id',$item['id'])->first();abort_unless($row,404,'Request not found.');$this->access($r,$row);
    abort_unless($row->status==='Requested'&&$row->revision===$item['revision'],409,'Request changed or is no longer pending.');
    abort_unless($row->date,409,'The request needs a new date.');
    if($day===null)$day=$row->date;
    abort_unless($row->date===$day,422,'Select requests for the same date.');
    $record=json_decode(Crypt::decryptString($row->payload),true);$office='Office of Student Services';
    $slots=\App\Support\AppointmentSlots::slots($row->date,$office,$row->id,$row->service_key);
    $time=in_array($row->time,$slots,true)?$row->time:($slots[0]??null);abort_unless($time,409,'No available time remains on this date.');
    $request=Request::create('/','PATCH',['date'=>$row->date,'time'=>$time,'revision'=>$row->revision]);$request->headers->set('Authorization','Bearer '.$r->bearerToken());
    $response=$this->update($request,$row->id);$results[]=['id'=>$row->id,'approved'=>true,'appointment'=>$response->getData(true)['appointment']];
   }catch(\Throwable $e){if(!$e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface)report($e);$results[]=['id'=>$item['id'],'approved'=>false,'message'=>$e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface?$e->getMessage():'Unable to approve this request.'];}
  }
  return response()->json(['results'=>$results]);
 }
 public function update(Request $r,string $id) {
  $u=StaffAuth::user($r,'ADMIN');$d=$r->validate(['date'=>'required|date_format:Y-m-d','time'=>'required|date_format:H:i','revision'=>'required|integer|min:0']);
  $a=DB::transaction(function()use($id,$d,$u,$r){
   DB::table('office_calendar')->where('id',1)->lockForUpdate()->first();
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   $this->access($r,$row);
   abort_unless($row->revision===$d['revision'],409,'Another Admin changed this request. Refresh it.');
   $recoverable=$row->queue_id&&DB::table('queues')->where('id',$row->queue_id)->where('status','Unfinished')->exists();
   abort_unless(in_array($row->status,['Requested','Booked','No-show','Unfinished'])&&(!$row->queue_id||$recoverable),409,'This appointment can no longer be scheduled.');
   // The global pause stops new placements by staff too: confirming a request or moving to another date. A time change on the current date stays allowed.
   abort_if(\App\Support\IntakeCapacity::config()['appointmentBookingPaused']&&($row->status==='Requested'||$row->date!==$d['date']),409,'Appointment booking is paused for all dates. Resume it in Daily Intake Capacity before scheduling a request or moving an appointment to another date.');
   $at=CarbonImmutable::parse($d['date'].' '.$d['time'],'Asia/Manila');abort_unless($at>CarbonImmutable::now('Asia/Manila'),422,'Choose a future appointment time.');
   $original=json_decode(Crypt::decryptString($row->payload),true);
   $availability=OfficeCalendar::status($at);abort_unless($availability['open'],422,$availability['reason']);
   if($row->email&&$row->service_key)self::requireNoDuplicateAppointment($row->email,$row->service_key,$d['date'],$id);
   \App\Support\AppointmentSlots::reserve($d['date'],$d['time'],'Office of Student Services',$id,$row->service_key);
   if(!str_starts_with($row->visit_id,'VIS-')){
    $issuedVisitId=\App\Support\VisitId::next();
    DB::table('shared_appointments')->where('id',$id)->update(['visit_id'=>$issuedVisitId]);
    $row->visit_id=$issuedVisitId;
   }
   $payload=self::present($row);
   unset($payload['ticketHtml']);
   $payload['scheduleHistory'][]=['date'=>$row->date,'time'=>$row->time,'status'=>$row->status,'changedAt'=>now()->toIso8601String(),'changedBy'=>$u->full_name];
   unset($payload['reviewExpiredAt']);
   // Moving to another operating day takes the next A-number of that day; the old number stays in history, never reused.
   $queueNumberColumns=[];$current=\App\Support\QueueNumber::forAppointment($row,$original);
   if($d['date']===\App\Support\QueueNumber::today()){
    if($current['number']&&$current['day']===$d['date']){$payload['queueNumber']=$current['number'];$payload['queueDay']=$d['date'];}
    else{$issued=\App\Support\QueueNumber::issue('Appointment',$d['date']);$payload['queueNumber']=$issued['number'];$payload['queueDay']=$issued['day'];$queueNumberColumns=\App\Support\QueueNumber::appointmentColumns($issued);}
   }else{unset($payload['queueNumber'],$payload['queueDay']);if(\Illuminate\Support\Facades\Schema::hasColumn('shared_appointments','queue_number'))$queueNumberColumns=['queue_number'=>null,'queue_day'=>null];}
   $payload['office']='Office of Student Services';$payload['scheduledConfirmedAt']=now()->toIso8601String();$payload['earlierSlotOptIn']=false;$payload['rescheduleRequested']=false;$payload['calendarReview']=false;unset($payload['rescheduleReason']);
   if($row->queue_id){$previous=DB::table('queues')->where('id',$row->queue_id)->first();if($previous)$payload['serviceHistory']=\App\Support\QueueData::read($previous->portal_payload)['serviceHistory']??[];}
   DB::table('shared_appointments')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($payload))]);
   DB::table('shared_appointments')->where('id',$id)->update($queueNumberColumns+['date'=>$d['date'],'time'=>$d['time'],'status'=>'Booked','revision'=>$row->revision+1,'updated_at'=>now()]);
   SystemAudit::record($u,'Appointments',$row->status==='Requested'?'Appointment scheduled':'Appointment rescheduled',$row->visit_id,[['field'=>'Schedule','from'=>$row->date?CarbonImmutable::parse($row->date.' '.$row->time,'Asia/Manila')->format('M j, Y, g:i A'):'Not set','to'=>$at->format('M j, Y, g:i A')]]);
   $a=self::present(DB::table('shared_appointments')->where('id',$id)->first());
   $notify=Request::create('/','POST',['visitId'=>$a['visitId'],'email'=>$a['email'],'name'=>$a['name'],'service'=>$a['service'],'date'=>$a['date'],'time'=>$a['time'],'kind'=>$row->status==='Requested'?'confirmation':'rescheduled']);$notify->headers->set('Authorization','Bearer '.$r->bearerToken());
   (new NotificationController)->store($notify);
   return $a;
  });
  return response()->json(['appointment'=>$a]);
 }
 public function requestStatusUpdate(Request $r,string $id) {
  $u=StaffAuth::user($r,'ADMIN');$d=$r->validate(['status'=>'required|in:Under Review,Approved,Awaiting Compliance,In Progress,Declined','reason'=>'nullable|string|max:1000','revision'=>'required|integer|min:0','supervisorId'=>'required_if:status,Declined|string|max:80','supervisorApprovalReference'=>'required_if:status,Declined|string|min:8|max:500']);
  $appointment=DB::transaction(function()use($r,$id,$u,$d){
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   abort_unless(\App\Support\CaseAccess::canEditAppointment($u,$row),403,'Appointment edit access required.');
   abort_unless((int)$row->revision===$d['revision'],409,'This request changed. Refresh and try again.');
   abort_unless(in_array($row->status,['Requested','Booked','Checked-in'],true),409,'This request can no longer be updated here.');
   $a=json_decode(Crypt::decryptString($row->payload),true);$old=$a['requestStatus']??'Pending';$next=$d['status'];
   abort_unless(in_array($old,['Pending','Under Review','Approved','Awaiting Compliance','In Progress'],true),409,'This request is already closed.');
   $reason=trim($d['reason']??'');abort_if(in_array($next,['Awaiting Compliance','Declined'],true)&&mb_strlen($reason)<5,422,'Enter a reason of at least 5 characters.');
   if($next==='Declined'){
    abort_unless($row->status==='Requested'&&!$row->queue_id,409,'Only a pending appointment request can be declined here.');
    $supervisorApproval=\App\Support\ArtaAuthority::supervisorApproval($u,$d);
   }
   $noticeReference=$a['requestReference']??$a['code']??$row->visit_id;
   if(config('services.appointment_lifecycle_integration',false)){
    $key=$a['assignmentKey']??('appointment:'.$row->id);
    $reference=$a['requestReference']??$a['code']??$row->visit_id;
    $lifecycle=\App\Support\TransactionLifecycleService::change($key,$reference,$a['requestStatus']??null,$next,$u,$reason,null,$supervisorApproval??null);$noticeReference=$lifecycle->reference;
   }
   $decidedAt=now()->toIso8601String();$a['requestStatus']=$next;$a['requestStatusReason']=$reason;$a['requestStatusHistory'][]=['from'=>$old,'to'=>$next,'by'=>$u->full_name,'at'=>$decidedAt,'reason'=>$reason];
   if($next==='Declined')$a['disapprovalApprovalHistory'][]=$supervisorApproval+['decisionMakerId'=>$u->id,'decisionMaker'=>$u->full_name,'reason'=>$reason,'decidedAt'=>$decidedAt,'approvedAt'=>$decidedAt];
   $values=['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$row->revision+1,'updated_at'=>now()];
   if($next==='Declined'){$values['status']='Declined';$a['declineReason']=$reason;$a['declinedAt']=now()->toIso8601String();$a['declinedBy']=$u->full_name;$values['payload']=Crypt::encryptString(json_encode($a));DB::table('notification_outbox')->where('visit_id',$row->visit_id)->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);}
   DB::table('shared_appointments')->where('id',$id)->update($values);
   if($row->queue_id){$queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();if($queue){$q=\App\Support\QueueData::read($queue->portal_payload);$q['requestStatus']=$next;$q['requestStatusReason']=$reason;DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>\App\Support\QueueData::write($q)]);}}
   $updated=DB::table('shared_appointments')->where('id',$id)->first();
   if($next==='Awaiting Compliance')\App\Support\VisitProcess::notify($updated,'request-compliance','Your request needs compliance. '.$reason);
   if($next==='Declined')\App\Support\VisitProcess::disapprovalNotice($a['assignmentKey']??('appointment:'.$row->id),$noticeReference,$a['service']??$row->service_key,$a['email']??null,$u,$reason,$decidedAt);
   SystemAudit::record($u,'Appointments','Service request status changed',$row->visit_id,[['field'=>'Status','from'=>$old,'to'=>$next]]);return self::present($updated);
  });return response()->json(['appointment'=>$appointment]);
 }
 public function decline(Request $r,string $id) {
  $u=StaffAuth::user($r,'ADMIN');$d=$r->validate(['reason'=>'required|string|min:5|max:1000','revision'=>'required|integer|min:0']);
  $appointment=DB::transaction(function()use($r,$id,$u,$d){
   DB::table('office_calendar')->where('id',1)->lockForUpdate()->first();
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   abort_unless(\App\Support\CaseAccess::canEditAppointment($u,$row),403,'Appointment edit access required.');
   abort_unless($row->revision===$d['revision'],409,'Another Admin changed this request. Refresh it.');
   abort_unless($row->status==='Requested'&&!$row->queue_id,409,'Only pending appointments can be declined.');
   $reason=trim($d['reason']);abort_if(mb_strlen($reason)<5,422,'Enter a reason for declining.');
   $payload=json_decode(Crypt::decryptString($row->payload),true);$payload['declineReason']=$reason;$payload['rescheduleRequested']=false;$payload['calendarReview']=false;unset($payload['reviewExpiredAt'],$payload['rescheduleReason']);$payload['declinedAt']=now()->toIso8601String();$payload['declinedBy']=$u->full_name;
   DB::table('shared_appointments')->where('id',$id)->update(['status'=>'Declined','payload'=>Crypt::encryptString(json_encode($payload)),'revision'=>$row->revision+1,'updated_at'=>now()]);
   $updated=DB::table('shared_appointments')->where('id',$id)->first();
   DB::table('notification_outbox')->where('visit_id',$row->visit_id)->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
   \App\Support\VisitProcess::notify($updated,'appointment-declined','Your appointment request was declined. Reason: '.$reason);
   SystemAudit::record($u,'Appointments','Appointment declined',$row->visit_id,[['field'=>'Status','from'=>'Pending','to'=>'Declined']]);return self::present($updated);
  });return response()->json(['appointment'=>$appointment]);
 }
 public function markRequirementMissing(Request $r,string $id) {
  $u=StaffAuth::user($r,'ADMIN');$d=$r->validate(['requirement'=>'required|string|max:200','revision'=>'required|integer|min:0']);
  $record=DB::transaction(function()use($r,$id,$u,$d){
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   abort_unless(\App\Support\CaseAccess::canEditAppointment($u,$row),403,'Appointment edit access required.');abort_unless($row->revision===$d['revision'],409,'This request changed. Refresh and try again.');
   abort_unless(in_array($row->status,['Requested','Booked','Checked-in','Completed'],true),409,'Requirements cannot be changed for this visit.');
   $catalog=json_decode(DB::table('service_catalog')->where('key',$row->service_key)->value('payload')??'{}',true)??[];
   $requirement=trim($d['requirement']);abort_unless(in_array($requirement,array_map('trim',\App\Support\ServiceRequirements::forVisit($catalog,'appointment')),true),422,'Choose a required document for this service.');
   $a=json_decode(Crypt::decryptString($row->payload),true);foreach($a['attachments']??[] as $file)abort_if(($file['review']['requirement']??'')===$requirement,409,'A file has already been submitted for this requirement. Review the file instead.');
   $missing=$a['missingRequirements']??[];abort_if(in_array($requirement,$missing,true),409,'This requirement is already marked missing.');$missing[]=$requirement;$a['missingRequirements']=$missing;
   $this->requirementsTransition($row,$a,'Awaiting Compliance',$u,'Missing requirement: '.$requirement);
   DB::table('shared_appointments')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$row->revision+1,'updated_at'=>now()]);
   $updated=DB::table('shared_appointments')->where('id',$id)->first();\App\Support\VisitProcess::notify($updated,'requirement-missing','A required document is missing: '.$requirement.'. Please upload it in Check My Visit.');SystemAudit::record($u,'Appointments','Requirement marked missing',$row->visit_id,[['field'=>'Requirement','from'=>'Not submitted','to'=>'Missing']]);return self::present($updated);
  });return response()->json(['appointment'=>$record]);
 }
 public function addDocument(Request $r,string $id) {
  abort_if($r->bearerToken(),403,'The visitor must submit the document.');
  $d=$r->validate(['revision'=>'required|integer|min:0','name'=>'required|string|max:200','dataUrl'=>'required|string|max:7000000','taskId'=>'nullable|string|max:80','requirement'=>'nullable|string|max:200']);
  $a=DB::transaction(function()use($r,$id,$d){
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   abort_unless(in_array($row->status,['Requested','Booked','Checked-in','Completed']),409,'Documents cannot be submitted for this visit.');
   abort_unless($row->revision===$d['revision'],409,'This request changed. Refresh and try again.');
   $a=json_decode(Crypt::decryptString($row->payload),true);$files=$a['attachments']??[];abort_if(count($files)>=60,422,'A visit can have at most 60 uploaded files.');
   abort_unless(preg_match('~^data:(application/pdf|image/png|image/jpeg);base64,([A-Za-z0-9+/=]+)$~',$d['dataUrl'],$m),422,'Upload a PDF, PNG or JPEG.');
   $bytes=base64_decode($m[2],true);abort_unless($bytes!==false&&strlen($bytes)<=5*1024*1024,422,'Each file must be at most 5 MB.');
   $storedBytes=array_sum(array_column($files,'size'));foreach($a['documentVersions']??[] as $versions)$storedBytes+=array_sum(array_column($versions,'size'));abort_if($storedBytes+strlen($bytes)>40*1024*1024,422,'This visit has reached the 40 MB document limit. Contact OSS for help.');
   abort_unless((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)===$m[1],422,'File contents do not match its type.');
   $requirement=trim($d['requirement']??'');if($requirement!=='')abort_unless(in_array($requirement,$a['missingRequirements']??[],true),409,'This requirement is no longer marked missing.');
   $review=['status'=>'Pending review'];if($requirement!==''){$review['requirement']=$requirement;$review['serviceKey']=$row->service_key;$a['missingRequirements']=array_values(array_diff($a['missingRequirements'],[$requirement]));}
   $files[]=['name'=>$d['name'],'dataUrl'=>$d['dataUrl'],'size'=>strlen($bytes),'type'=>$m[1],'review'=>$review,'uploadedAt'=>now()->toIso8601String(),'additional'=>true,'followUpTaskId'=>$d['taskId']??null];$a['attachments']=$files;
   if($requirement!==''&&($a['requestStatus']??null)==='Awaiting Compliance'&&$this->submissionsReady($a))$this->requirementsTransition($row,$a,'Under Review',null,'Required documents submitted for review.');
   DB::table('shared_appointments')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$row->revision+1,'updated_at'=>now()]);
   SystemAudit::record(null,'Appointments','Visitor submitted additional document',$row->visit_id);
   return self::present(DB::table('shared_appointments')->where('id',$id)->first());
  });return response()->json(['appointment'=>$a]);
 }
 public function replaceDocument(Request $r,string $id,string $index) {
  // Visitor-only: staff reviews replacements using the existing review action.
  abort_if($r->bearerToken(),403,'The visitor must submit the replacement.');
  $d=$r->validate(['revision'=>'required|integer|min:0','name'=>'required|string|max:200','dataUrl'=>'required|string|max:7000000']);
  abort_unless(ctype_digit($index),404);
  $a=DB::transaction(function()use($r,$id,$index,$d){
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   abort_unless(in_array($row->status,['Requested','Booked','Checked-in','Completed']),409,'Documents cannot be replaced for this visit.');
   abort_unless($row->revision===$d['revision'],409,'This request changed. Refresh before replacing the file.');
   $a=json_decode(Crypt::decryptString($row->payload),true);$i=(int)$index;
   abort_unless(isset($a['attachments'][$i])&&in_array(($a['attachments'][$i]['review']['status']??''),['Needs correction','Invalid'],true),409,'Only documents needing correction can be replaced.');
   abort_unless(preg_match('~^data:(application/pdf|image/png|image/jpeg);base64,([A-Za-z0-9+/=]+)$~',$d['dataUrl'],$m),422,'Upload a PDF, PNG or JPEG.');
   $bytes=base64_decode($m[2],true);abort_unless($bytes!==false&&strlen($bytes)<=5*1024*1024,422,'Each file must be at most 5 MB.');
   $storedBytes=array_sum(array_column($a['attachments']??[],'size'));foreach($a['documentVersions']??[] as $versions)$storedBytes+=array_sum(array_column($versions,'size'));abort_if($storedBytes+strlen($bytes)>40*1024*1024,422,'This visit has reached the 40 MB document limit. Contact OSS for help.');
   abort_unless((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)===$m[1],422,'File contents do not match its type.');
   $previous=$a['attachments'][$i];
   $a['documentVersions'][$i][]=array_merge($previous,['replacedAt'=>now()->toIso8601String()]);
   $review=['status'=>'Pending review'];
   foreach(['requirement','serviceKey'] as $field)if(!empty($previous['review'][$field]))$review[$field]=$previous['review'][$field];
   $a['attachments'][$i]=['name'=>$d['name'],'dataUrl'=>$d['dataUrl'],'size'=>strlen($bytes),'type'=>$m[1],'review'=>$review,'uploadedAt'=>now()->toIso8601String(),'version'=>count($a['documentVersions'][$i])+1];
   if(($a['requestStatus']??null)==='Awaiting Compliance'&&$this->submissionsReady($a))$this->requirementsTransition($row,$a,'Under Review',null,'Corrected documents submitted for review.');
   DB::table('shared_appointments')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$row->revision+1,'updated_at'=>now()]);
   SystemAudit::record(null,'Appointments','Visitor submitted corrected document',$row->visit_id);
   return self::present(DB::table('shared_appointments')->where('id',$id)->first());
  });return response()->json(['appointment'=>$a]);
 }
 public function reviewDocument(Request $r,string $id,string $index) {
  $u=StaffAuth::user($r,'ADMIN');
  $d=$r->validate(['status'=>'required|in:Pending review,Accepted,Needs correction,Invalid','reason'=>'nullable|string|max:1000','requirement'=>'nullable|string|max:200','revision'=>'required|integer|min:0']);
  abort_unless(ctype_digit($index),404);
  $a=DB::transaction(function()use($r,$id,$index,$d,$u){
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
   $this->access($r,$row);
   abort_unless($row->revision===$d['revision'],409,'Another Admin changed this request. Refresh it.');
   abort_unless(in_array($row->status,['Requested','Booked','Checked-in','Completed']),409,'Documents cannot be reviewed for this visit.');
   abort_unless(\App\Support\CaseAccess::canEditAppointment($u,$row),403,'Document review requires edit access to this visit.');
   $a=json_decode(Crypt::decryptString($row->payload),true);abort_unless(isset($a['attachments'][(int)$index]),404,'Document not found.');
   $reason=trim($d['reason']??'');abort_if(in_array($d['status'],['Needs correction','Invalid'],true)&&$reason==='' ,422,'Explain what the visitor needs to correct.');
   $file=&$a['attachments'][(int)$index];$before=$file['review']['status']??'Pending review';
   $requirement=trim(array_key_exists('requirement',$d)?($d['requirement']??''):($file['review']['requirement']??''));
   $catalog=json_decode(DB::table('service_catalog')->where('key',$row->service_key)->value('payload')??'{}',true);
   abort_if($requirement!==''&&!in_array($requirement,array_map('trim',\App\Support\ServiceRequirements::forVisit($catalog??[],'appointment')),true),422,'Select a requirement listed for this service.');
   $file['review']=['status'=>$d['status'],'reason'=>in_array($d['status'],['Needs correction','Invalid'],true)?$reason:'','requirement'=>$requirement,'serviceKey'=>$row->service_key,'reviewedAt'=>now()->toIso8601String()];
   if(in_array($d['status'],['Needs correction','Invalid'],true))$this->requirementsTransition($row,$a,'Awaiting Compliance',$u,'Document correction: '.$reason);
   if(config('services.appointment_lifecycle_integration',false)){
    $required=array_values(array_unique(array_filter(array_map('trim',\App\Support\ServiceRequirements::forVisit($catalog??[],'appointment')))));
    $accepted=[];foreach($a['attachments']??[] as $doc)if(($doc['review']['status']??null)==='Accepted'&&($doc['review']['serviceKey']??null)===$row->service_key)$accepted[]=$doc['review']['requirement']??'';
    $complete=(bool)$required&&!array_diff($required,$accepted)&&$this->submissionsReady($a);
    if($complete!==($a['requirementsVerification']['complete']??false)){$a['requirementsVerification']=['complete'=>$complete,'verifiedAt'=>now()->toIso8601String(),'verifiedBy'=>$u->id];$a['requirementsVerificationHistory'][]=$a['requirementsVerification'];}
    if($row->queue_id&&!empty($a['requirementsVerification'])){$record=DB::table('shared_transactions')->where('queue_id',$row->queue_id)->lockForUpdate()->first();if($record){$t=json_decode(Crypt::decryptString($record->payload),true);$key=$a['assignmentKey']??('appointment:'.$row->id);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===($a['requestStatus']??null),409,'The service record changed.');$t['requirementsVerification']=array_merge($t['requirementsVerification']??[],$a['requirementsVerification'],['ready'=>$complete]);$t['requirementsVerificationHistory']=$a['requirementsVerificationHistory']??[];DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}}
   }
   DB::table('shared_appointments')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$row->revision+1,'updated_at'=>now()]);
   if(\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_payload') && \Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','receipt_evidence_revision'))app(PersonnelAssignmentController::class)->transactionTiming($r,'appointment',$id);
   if(in_array($d['status'],['Needs correction','Invalid'],true))\App\Support\VisitProcess::notify(DB::table('shared_appointments')->where('id',$id)->first(),'document-correction','A document needs correction: '.$reason);
   SystemAudit::record($u,'Appointments','Document review updated',$row->visit_id,[['field'=>'Document '.((int)$index+1),'from'=>$before,'to'=>$d['status']]]);
   return self::present(DB::table('shared_appointments')->where('id',$id)->first());
  });
  return response()->json(['appointment'=>$a]);
 }
 public function checkIn(Request $r,string $id) {
  \App\Support\QueueNumber::assignAppointmentsForDay(\App\Support\QueueNumber::today());
  \App\Support\QueueDayClosure::run();
  abort_unless($r->bearerToken(),403,'Present your Visit ID at the OSS counter. An Admin will check you in when you arrive.');
  StaffAuth::user($r,'ADMIN');
  $result=DB::transaction(function()use($r,$id){
   DB::table('office_calendar')->where('id',1)->lockForUpdate()->first();$this->open();
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   if($row->queue_id&&$row->status==='Checked-in'){request()->attributes->set('system_audit_recorded',true);return ['appointment'=>self::present($row),'queue'=>\App\Support\QueueData::forStaff(\App\Support\QueueData::read(DB::table('queues')->where('id',$row->queue_id)->value('portal_payload')),StaffAuth::user($r,'ADMIN'))];}
   abort_unless($row->status==='Booked',409,'Only confirmed appointments can check in.');
   $capturedSnapshot = $a = self::present($row);
   $snapshot = $capturedSnapshot['artaSnapshot'] ?? null;
   if (is_array($snapshot) && ($snapshot['serviceKey'] ?? null) === $row->service_key && ($snapshot['paymentRequirement'] ?? null) === 'required') {
    $payment = \App\Support\PaymentReceiptEvidence::state($capturedSnapshot['assignmentKey'] ?? ('appointment:'.$row->id), $row->service_key, $capturedSnapshot);
    $paymentError=match($payment['status']){'review','unavailable'=>'Payment receipt records could not be verified. OSS personnel must review them before check-in.',default=>'Payment must first be received and recorded by OSS personnel before check-in.'};
    abort_unless($payment['status'] === 'received',409,$paymentError);
   }
   abort_unless($row->date===CarbonImmutable::now('Asia/Manila')->toDateString(),409,'Check in on your appointment day.');
   abort_unless(OfficeCalendar::status(CarbonImmutable::parse($row->date.' '.$row->time,'Asia/Manila'))['open'],409,'Your appointment needs rescheduling.');
   $at=CarbonImmutable::parse($row->date.' '.$row->time,'Asia/Manila');
   $now=CarbonImmutable::now('Asia/Manila');
   $outside=$now<$at->subMinutes(30)||$now>=$at->addMinutes(max(1,(int)(\App\Support\VisitFlow::settings()['noShowThresholdMinutes']??60)));
   $override=trim((string)$r->input('arrivalOverrideReason',''));
   abort_if($outside&&mb_strlen($override)<5,409,'Check-in opens 30 minutes before the appointment. Late arrivals need staff review. Enter an override reason or arrange another schedule.');
   abort_if(mb_strlen($override)>500,422,'Keep the arrival override reason within 500 characters.');
   if($outside)SystemAudit::record(StaffAuth::user($r,'ADMIN'),'Appointments','Arrival window overridden: '.$override,$row->visit_id);
   $a=self::present($row);
   if(config('services.appointment_lifecycle_integration',false)&&!empty($a['pickupTransactionId'])){
    $originalRecord=DB::table('shared_transactions')->where('id',$a['pickupTransactionId'])->lockForUpdate()->first();abort_unless($originalRecord,409,'The original service record is unavailable.');$originalPayload=json_decode(Crypt::decryptString($originalRecord->payload),true);
    abort_unless(($originalPayload['pickupStatus']??null)==='Ready'&&($originalPayload['assignmentKey']??null)===($a['assignmentKey']??null),409,'The document is no longer available for this pickup.');
   }
   $id=$row->queue_id?:'Q'.bin2hex(random_bytes(8));
   if($row->queue_id)abort_unless(DB::table('queues')->where('id',$id)->where('status','Unfinished')->exists(),409,'Review the linked visit before check-in.');
   // Keep the A-number issued for this appointment day; legacy requests without one receive the next number now.
   $current=\App\Support\QueueNumber::forAppointment($row,$a);
   if($current['number']&&$current['day']===$row->date){$number=$current+['prefix'=>\App\Support\QueueNumber::APPOINTMENT,'seq'=>(int)substr($current['number'],2)];}
   else{$number=\App\Support\QueueNumber::issue('Appointment',$row->date);DB::table('shared_appointments')->where('id',$row->id)->update(\App\Support\QueueNumber::appointmentColumns($number)+['updated_at'=>now()]);}
   $q=['id'=>$id,'number'=>$number['number'],'prefix'=>$number['prefix'],'seq'=>$number['seq'],'queueDay'=>$number['day'],'visitId'=>$row->visit_id,'visitorType'=>$a['type'],'name'=>$a['name'],'email'=>$a['email'],'contact'=>$a['contact'],'idNumber'=>$a['idNumber']??'','serviceKey'=>$row->service_key,'serviceLabel'=>$a['service'],'source'=>'Appointment','appointmentId'=>$row->id,'office'=>$a['office']??'Office of Student Services','scheduledAt'=>CarbonImmutable::parse($row->date.' '.$row->time,'Asia/Manila')->toIso8601String(),'status'=>'Waiting','isSenior'=>$a['isSenior']??false,'isPWD'=>$a['isPWD']??false,'createdAt'=>now()->toIso8601String(),'checkedInAt'=>now()->toIso8601String(),'assignedAdminId'=>null,'assignedAdminName'=>null,'shared'=>true];
   $q['serviceHistory']=$a['serviceHistory']??[];$q['artaTransferHistory']=$a['artaTransferHistory']??[];$q['transferRevision']=$a['transferRevision']??0;$q['requestStatus']=$a['requestStatus']??null;$q['requestStatusReason']=$a['requestStatusReason']??'';
   if(!empty($a['pickupTransactionId'])){$q['pickupTransactionId']=$a['pickupTransactionId'];$q['pickupOfVisitId']=$a['pickupOfVisitId']??null;}
   if($row->queue_id){$previous=DB::table('queues')->where('id',$row->queue_id)->first();if($previous){$oldQueue=\App\Support\QueueData::read($previous->portal_payload);foreach(['requirementChecks','requirementsHistory','requirementsVerification','requirementsVerificationHistory'] as $field)if(array_key_exists($field,$oldQueue))$q[$field]=$oldQueue[$field];}}
   $q['idType']=$a['idType']??'';$q['guestClass']=$a['guestClass']??'';
    \App\Support\ServiceOutcome::save($q,StaffAuth::user($r,'ADMIN'));
   $q['assignmentKey']=$a['assignmentKey']??('appointment:'.$a['id']);$q['artaSnapshot']=$a['artaSnapshot']??null;$q['documentOutputSnapshot']=$a['documentOutputSnapshot']??null;$q['requirementsSnapshot']=$a['requirementsSnapshot']??null;$q['receivedAt']=$a['receivedAt']??$a['createdAt']??$q['createdAt'];
   DB::table('queues')->updateOrInsert(['id'=>$id],\App\Support\QueueData::index($q)+\App\Support\QueueNumber::queueDayColumns($number['day'])+['queue_number'=>$number['number'],'prefix'=>$number['prefix'],'seq'=>$number['seq'],'visitor_type'=>$a['type'],'visitor_name'=>null,'service_label_text'=>$a['service'],'contact'=>null,'id_number'=>null,'source'=>'Appointment','status'=>'Waiting','assigned_admin_id'=>null,'assigned_admin_name'=>null,'called_at'=>null,'serving_at'=>null,'completed_at'=>null,'portal_payload'=>\App\Support\QueueData::write($q)]);
   DB::table('shared_appointments')->where('id',$row->id)->update(['queue_id'=>$id,'status'=>'Checked-in','revision'=>$row->revision+1,'updated_at'=>now()]);
   SystemAudit::record($r->bearerToken()?StaffAuth::user($r):null,'Appointments','Appointment checked in',$row->visit_id);
   return ['appointment'=>self::present(DB::table('shared_appointments')->where('id',$row->id)->first()),'queue'=>\App\Support\QueueData::forStaff($q,StaffAuth::user($r,'ADMIN'))];
  });return response()->json($result);
 }
 public function requestReschedule(Request $r,string $id) {
  $d=$r->validate(['reason'=>'required|string|min:5|max:500']);
  $a=DB::transaction(function()use($r,$id,$d){
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   abort_unless(in_array($row->status,['Requested','Booked','No-show','Unfinished']),409,'This visit can no longer request rescheduling.');
   $a=json_decode(Crypt::decryptString($row->payload),true);$a['rescheduleRequested']=true;$a['rescheduleReason']=$d['reason'];$a['rescheduleRequestedAt']=now()->toIso8601String();
   DB::table('shared_appointments')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($a)),'revision'=>$row->revision+1,'updated_at'=>now()]);
   SystemAudit::record(null,'Appointments','Visitor requested rescheduling',$row->visit_id);
   return self::present(DB::table('shared_appointments')->where('id',$id)->first());
  });return response()->json(['appointment'=>$a]);
 }
 public function cancel(Request $r,string $id) {
  $data=$r->validate(['scope'=>'sometimes|in:appointment,transaction','reason'=>'nullable|string|max:500']);$scope=$data['scope']??'appointment';
  DB::transaction(function()use($r,$id,$scope,$data){
   $row=DB::table('shared_appointments')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$this->access($r,$row);
   $actor=$r->bearerToken()?StaffAuth::user($r,'ADMIN'):null;
   abort_unless(in_array($row->status,['Requested','Booked','No-show','Unfinished','Cancelled','Declined']),409,'Checked-in visits must be cancelled through the queue.');
   if(in_array($row->status,['Cancelled','Declined'],true)&&$scope==='appointment'){$r->attributes->set('system_audit_recorded',true);return;}
   $appointment=json_decode(Crypt::decryptString($row->payload),true);
   if($scope==='transaction'){
    if($actor)abort_unless(\App\Support\CaseAccess::canEditAppointment($actor,$row),403,'Appointment edit access required.');
    $known=$appointment['requestStatus']??null;abort_if(in_array($known,['Completed','Released','Resolved','Declined','Cancelled'],true),409,'This service request is already closed.');
    $key=$appointment['assignmentKey']??('appointment:'.$row->id);$reference=str_starts_with($key,'queue:')?$row->visit_id:($appointment['requestReference']??$appointment['code']??$row->visit_id);
    if(config('services.appointment_lifecycle_integration',false))\App\Support\TransactionLifecycleService::change($key,$reference,$known,'Cancelled',$actor??(object)['id'=>null,'full_name'=>'Visitor'],$data['reason']??null);
    $appointment['requestStatus']='Cancelled';$appointment['requestStatusReason']=trim($data['reason']??'');
    $appointment['requestStatusHistory'][]=['from'=>$known,'to'=>'Cancelled','by'=>$actor?->full_name??'Visitor','at'=>now()->toIso8601String(),'reason'=>$appointment['requestStatusReason']];
    if(!config('services.appointment_lifecycle_integration',false))SystemAudit::record($actor,'Transactions','Transaction cancelled',$reference,[['field'=>'Status','from'=>$known,'to'=>'Cancelled'],['field'=>'Reason','from'=>'','to'=>$appointment['requestStatusReason']]]);
    if($row->queue_id){$record=DB::table('shared_transactions')->where('queue_id',$row->queue_id)->lockForUpdate()->first();if($record){$t=json_decode(Crypt::decryptString($record->payload),true);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===$known,409,'The service record changed. Refresh and try again.');$t['requestStatus']='Cancelled';$t['requestStatusReason']=$appointment['requestStatusReason'];$t['requestStatusRevision']=(int)($t['requestStatusRevision']??0)+1;$t['requestStatusHistory'][]=end($appointment['requestStatusHistory']);DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}}
   }
   $appointment['cancelledBy']=$actor?'Admin':'Visitor';$appointment['cancelledAt']=now()->toIso8601String();if($actor)$appointment['cancelledByName']=$actor->full_name;
   DB::table('shared_appointments')->where('id',$id)->update(['status'=>'Cancelled','payload'=>Crypt::encryptString(json_encode($appointment)),'revision'=>$row->revision+1,'updated_at'=>now()]);
   if($row->queue_id){
    $queue=DB::table('queues')->where('id',$row->queue_id)->lockForUpdate()->first();
    if($queue){
     $q=\App\Support\QueueData::read($queue->portal_payload);
     if($scope==='transaction'){abort_unless(($q['assignmentKey']??$key)===$key&&($q['requestStatus']??null)===$known,409,'The visit request status changed. Refresh and try again.');$q['requestStatus']='Cancelled';$q['requestStatusReason']=trim($data['reason']??'');}
     $updates=['portal_payload'=>\App\Support\QueueData::write($q)];
     if($queue->status==='Unfinished'){$q['status']='Cancelled';$q['cancelledBy']=$appointment['cancelledBy'];$q['cancelledAt']=$appointment['cancelledAt'];$updates=['status'=>'Cancelled','portal_payload'=>\App\Support\QueueData::write($q)];}
     DB::table('queues')->where('id',$queue->id)->update($updates);
    }
   }
   SystemAudit::record($actor,'Appointments','Appointment cancelled',$row->visit_id);
   \App\Support\AppointmentNotifications::cancellation($row,$actor,$data['reason']??null);
  });return response()->json(['cancelled'=>true,'status'=>DB::table('shared_appointments')->where('id',$id)->value('status')]);
 }
}
