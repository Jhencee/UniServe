<?php
namespace App\Http\Controllers;
use App\Support\{StaffAuth,VisitorAccess,SystemAudit,OfficeCalendar};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt};
class SharedFlowController extends Controller {
 public function reports(Request $r){StaffAuth::user($r,'SUPER_ADMIN');return response()->json(['feedbackSummary'=>$this->feedbackSummary(),'csmSummary'=>$this->csmSummary(),'activityLog'=>DB::table('system_audit')->orderBy('created_at')->get()->map(fn($e)=>['id'=>$e->id,'user'=>$e->actor_name,'role'=>'Staff','category'=>$e->category,'action'=>$e->action,'target'=>$e->target,'changes'=>json_decode($e->changes,true)??[],'ts'=>$e->created_at,'shared'=>true]),'transactions'=>DB::table('shared_transactions')->get()->map(function($row){$t=json_decode(Crypt::decryptString($row->payload),true);return array_intersect_key($t,array_flip(['id','code','service','status','caseStatus','escalation','createdAt','completedAt','waitingTimeMin','serviceTimeMin','shared']))+['name'=>'Restricted record','type'=>''];}),'appointments'=>DB::table('shared_appointments')->get()->map(function($a){$payload=json_decode(Crypt::decryptString($a->payload),true);return array_intersect_key($payload,array_flip(['arrivalStatus','checkedInAt']))+['id'=>$a->id,'status'=>$a->status,'date'=>$a->date,'time'=>$a->time,'createdAt'=>$a->created_at,'shared'=>true];}),'queues'=>DB::table('queues')->get()->map(fn($row)=>array_intersect_key(\App\Support\QueueData::read($row->portal_payload),array_flip(['id','number','visitId','status','source','serviceKey','serviceLabel','scheduledAt','queueEnteredAt','checkedInAt','createdAt','calledAt','servingAt','completedAt','isSenior','isPWD','shared'])))]);}
 private function chatAccess(Request $r,object $row):?object {
  if($r->bearerToken())return StaffAuth::user($r,'ADMIN');
  if($r->header('X-Chat-Token')){
   try{$d=json_decode(Crypt::decryptString($r->header('X-Chat-Token')),true);}catch(\Throwable $e){abort(401);}
   abort_unless(($d['purpose']??'')==='chat'&&($d['id']??'')===$row->id&&($d['expires']??0)>time(),401);return null;
  }
  abort_unless(\App\Support\EmailIndex::key(VisitorAccess::email($r))===$row->email,403);return null;
 }
 private function body(Request $r):array{
  $d=$r->validate(['text'=>'nullable|string|max:4000','attachments'=>'sometimes|array|max:5','attachments.*.name'=>'required|string|max:200','attachments.*.dataUrl'=>'required|string|max:3000000']);
  abort_unless(strlen(trim($d['text']??''))||count($d['attachments']??[]),422,'Enter a message.');
  foreach($d['attachments']??[] as $f){abort_unless(preg_match('~^data:(application/pdf|image/png|image/jpeg);base64,([A-Za-z0-9+/=]+)$~',$f['dataUrl'],$m),422,'Use PDF, PNG or JPEG attachments.');$bytes=base64_decode($m[2],true);abort_unless($bytes!==false&&strlen($bytes)<=2*1024*1024&&(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)===$m[1],422,'Invalid attachment.');}
  return $d;
 }
 public function chats(Request $r){
  $q=DB::table('shared_chats');if($r->bearerToken())StaffAuth::user($r,'ADMIN');else $q->where('email',\App\Support\EmailIndex::key(VisitorAccess::email($r)));
  return response()->json(['chats'=>$q->orderByDesc('updated_at')->get()->map(fn($c)=>json_decode(Crypt::decryptString($c->payload),true))]);
 }
 public function createChat(Request $r){
  $r->merge(['contact'=>\App\Support\PhilippineContact::normalize($r->input('contact',''))]);
  \App\Support\Availability::requireOpen();
  $d=$r->validate(['visitorName'=>'required|string|min:2|max:150','visitorType'=>'required|in:Student,Guest','email'=>'required|email|max:120']);
  $d['email']=strtolower(trim($d['email']));
  \App\Support\VisitorEmailPolicy::assertAllowed($d['visitorType'],$d['email']);
  VisitorAccess::requireEmail($r,$d['email']);
  $d+=['contact'=>''];$message=$this->body($r);$id='C'.bin2hex(random_bytes(8));$alphabet='ABCDEFGHJKLMNPQRSTUVWXYZ23456789';do{$code='';for($i=0;$i<6;$i++)$code.=$alphabet[random_int(0,strlen($alphabet)-1)];$codeHash=hash_hmac('sha256','chat-code:'.$code,config('app.key'));}while(DB::table('shared_chats')->where('email',$codeHash)->exists());
  $c=$d+['id'=>$id,'chatCodeEmailed'=>true,'status'=>'Open','messages'=>[['id'=>bin2hex(random_bytes(8)),'sender'=>'visitor','senderName'=>$d['visitorName'],'text'=>$message['text']??'','attachments'=>$message['attachments']??[],'ts'=>now()->toIso8601String()]],'staffUnread'=>1,'visitorUnread'=>0,'createdAt'=>now()->toIso8601String(),'updatedAt'=>now()->toIso8601String(),'shared'=>true];
  DB::transaction(function()use($id,$codeHash,$c,$d,$code){DB::table('shared_chats')->insert(['id'=>$id,'email'=>$codeHash,'payload'=>Crypt::encryptString(json_encode($c)),'created_at'=>now(),'updated_at'=>now()]);\App\Jobs\SendChatCode::dispatch($d['email'],$code);});
  return response()->json(['chat'=>$c,'chatToken'=>Crypt::encryptString(json_encode(['id'=>$id,'purpose'=>'chat','expires'=>time()+3600]))],201);
 }
 public function resumeChat(Request $r){
  $d=$r->validate(['code'=>'required|string|max:64']);$code=strtoupper(str_replace(['-',' '],'',$d['code']));
  abort_unless(preg_match('/^(?:[A-HJ-NP-Z2-9]{6}|[A-F0-9]{20}|[A-F0-9]{32})$/',$code),422,'Enter a valid chat code.');
  $hash=strlen($code)===6?hash_hmac('sha256','chat-code:'.$code,config('app.key')):hash('sha256','chat-code:'.$code);
  $row=DB::table('shared_chats')->where('email',$hash)->first();abort_unless($row,404,'Chat code not found.');
  $chat=json_decode(Crypt::decryptString($row->payload),true);
  return response()->json(['chat'=>$chat,'chatToken'=>Crypt::encryptString(json_encode(['id'=>$row->id,'purpose'=>'chat','expires'=>time()+3600]))]);
 }
 public function chat(Request $r,string $id){$row=DB::table('shared_chats')->where('id',$id)->first();abort_unless($row,404);$this->chatAccess($r,$row);return response()->json(['chat'=>json_decode(Crypt::decryptString($row->payload),true)]);}
 public function readChat(Request $r,string $id){$c=DB::transaction(function()use($r,$id){$row=DB::table('shared_chats')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$u=$this->chatAccess($r,$row);$c=json_decode(Crypt::decryptString($row->payload),true);$c[$u?'staffUnread':'visitorUnread']=0;DB::table('shared_chats')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($c))]);return $c;});return response()->json(['chat'=>$c]);}
 public function message(Request $r,string $id){
  $d=$this->body($r);$c=DB::transaction(function()use($r,$id,$d){$row=DB::table('shared_chats')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$u=$this->chatAccess($r,$row);abort_unless($row->status==='Open',409,'Conversation is closed.');if(!$u)\App\Support\Availability::requireOpen();$c=json_decode(Crypt::decryptString($row->payload),true);$c['messages'][]=['id'=>bin2hex(random_bytes(8)),'sender'=>$u?'staff':'visitor','senderName'=>$u?$u->full_name:$c['visitorName'],'text'=>$d['text']??'','attachments'=>$d['attachments']??[],'ts'=>now()->toIso8601String()];$c['updatedAt']=now()->toIso8601String();$c[$u?'visitorUnread':'staffUnread']=($c[$u?'visitorUnread':'staffUnread']??0)+1;DB::table('shared_chats')->where('id',$id)->update(['payload'=>Crypt::encryptString(json_encode($c)),'updated_at'=>now()]);return $c;});return response()->json(['chat'=>$c]);
 }
 public function manageChat(Request $r,string $id){$u=StaffAuth::user($r,'ADMIN');$d=$r->validate(['status'=>'required|in:Open,Closed']);$c=DB::transaction(function()use($id,$d,$u){$row=DB::table('shared_chats')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$c=json_decode(Crypt::decryptString($row->payload),true);$c['status']=$d['status'];$c['updatedAt']=now()->toIso8601String();DB::table('shared_chats')->where('id',$id)->update(['status'=>$d['status'],'payload'=>Crypt::encryptString(json_encode($c)),'updated_at'=>now()]);SystemAudit::record($u,'System','Changed conversation status',$id);return $c;});return response()->json(['chat'=>$c]);}
 public function deleteChat(Request $r,string $id){$u=StaffAuth::user($r,'ADMIN');DB::table('shared_chats')->where('id',$id)->delete();SystemAudit::record($u,'System','Deleted conversation',$id);return response()->json(['deleted'=>true]);}
 public function feedbackLink(Request $r){
  $d=$r->validate(['token'=>'required|string|max:8192']);$claims=\App\Support\FeedbackLink::open($d['token']);
  $row=DB::table('queues')->where('id',$claims['queueId']??'')->first();abort_unless($row,401,'This feedback link is invalid or expired.');
  $queue=\App\Support\QueueData::read($row->portal_payload);\App\Support\FeedbackLink::claims($d['token'],$row,$queue);
  abort_unless(\App\Support\FeedbackEligibility::eligible($queue,$row->status,(string)$row->id),409,'This transaction is not currently eligible for feedback, or feedback has already been submitted.');
  return response()->json(['queue'=>['id'=>$row->id,'visitId'=>$queue['visitId']??null,'service'=>$queue['serviceLabel']??$queue['serviceKey']??'Service']])->header('Cache-Control','no-store, private');
 }
 public function feedback(Request $r,string $id){
  abort_if($r->bearerToken(),403,'Only visitors may submit evaluations.');
  // Identify and authorize the visitor before validating the survey fields:
  // a missing or invalid credential is 401, another visitor's transaction is 403.
  $token=$r->input('feedbackToken');
  if($token!==null){abort_unless(is_string($token)&&$token!==''&&strlen($token)<=8192,401,'This feedback link is invalid or expired.');\App\Support\FeedbackLink::open($token);}
  elseif(!$r->header('X-Visit-Token'))VisitorAccess::email($r);
  $preflight=DB::table('queues')->where('id',$id)->first();abort_unless($preflight,404);$preflightQueue=\App\Support\QueueData::read($preflight->portal_payload);
  if(is_string($token)&&$token!=='')\App\Support\FeedbackLink::claims($token,$preflight,$preflightQueue);else VisitorAccess::ownsQueue($r,$preflightQueue);
  $d=\App\Support\CsmSurvey::validate($r);
  $queue=DB::transaction(function()use($r,$id,$d,$token){
   $row=DB::table('queues')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);$q=\App\Support\QueueData::read($row->portal_payload);
   if(is_string($token)&&$token!=='')\App\Support\FeedbackLink::claims($token,$row,$q);else VisitorAccess::ownsQueue($r,$q);
   abort_unless(\App\Support\FeedbackEligibility::eligible($q,$row->status,(string)$row->id),409,'This transaction is not currently eligible for feedback, or feedback has already been submitted.');
   $rootId=\App\Support\FeedbackEligibility::rootQueueId($q,(string)$row->id);abort_unless($rootId,409,'The original transaction requires review.');
   $root=DB::table('queues')->where('id',$rootId)->lockForUpdate()->first();abort_unless($root,409,'The original transaction requires review.');$original=\App\Support\QueueData::read($root->portal_payload);
   abort_if(isset($original['feedback']),409,'Feedback has already been submitted for this transaction.');
   $feedback=$d+['surveyDate'=>now('Asia/Manila')->toDateString(),'submittedAt'=>now()->toIso8601String(),'completedAt'=>$q['completedAt']??$row->completed_at,'originalReference'=>$original['visitId']??$rootId,'service'=>$q['serviceLabel']??$q['serviceKey']??'','serviceKey'=>$q['serviceKey']??''];
   $original['feedback']=$feedback;DB::table('queues')->where('id',$rootId)->update(['portal_payload'=>\App\Support\QueueData::write($original)]);$q['feedback']=$feedback;
   \App\Support\FeedbackRequestNotification::sync((object)['id'=>$row->id,'status'=>$row->status],$q);
   SystemAudit::record(null,'Feedback','CSM questionnaire submitted',$original['visitId']??null);return $q;
  });
  return response()->json(['queue'=>\App\Support\ApplicantResponse::queue($queue)])->header('Cache-Control','no-store, private');
 }
 public function evaluationSummary(Request $r){
  $actor=StaffAuth::user($r);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403);$services=[];$responses=[];$csmResponses=[];$csmTransactions=[];
  // Official mode (default) never includes sample data. Demonstration mode returns only the
  // labelled sample batch, so the two are never mixed in one result.
  $demonstration=$r->boolean('demonstration');
  // Use one request-local catalog snapshot for privacy classification. This preserves
  // the existing fail-closed defaults without issuing a service_catalog query per visit.
  $serviceMeta=DB::table('service_catalog')->get(['key','label','payload'])->mapWithKeys(function($row){$data=json_decode($row->payload,true)??[];return [$row->key=>['label'=>$row->label,'confidential'=>array_key_exists('confidential',$data)?(bool)$data['confidential']:in_array($row->key,\App\Support\ServicePrivacy::DEFAULTS,true)]];})->all();
  foreach(\App\Support\ServicePrivacy::DEFAULTS as $key)$serviceMeta[$key]??=['label'=>$key,'confidential'=>true];
  $servicePrivacy=array_map(static fn($meta)=>(bool)$meta['confidential'],$serviceMeta);
  $isConfidential=static fn($key)=>(bool)($servicePrivacy[(string)$key]??in_array($key,\App\Support\ServicePrivacy::DEFAULTS,true));
  $csmServices=[];foreach($serviceMeta as $key=>$meta)if(empty($meta['confidential']))$csmServices[]=['serviceKey'=>$key,'service'=>$meta['label']?:$key];
  $seenCsmTransactions=[];
  foreach(DB::table('queues')->whereNotNull('portal_payload')->get() as $row){
   $q=\App\Support\QueueData::read($row->portal_payload);$f=$q['feedback']??null;
   $sample=\App\Support\SampleData::isSampleQueue((string)$row->id,$q);if($sample!==$demonstration)continue;
   if($demonstration){
    if($row->status==='Completed'&&!$isConfidential($q['serviceKey']??'')&&!isset($seenCsmTransactions[$row->id])){$seenCsmTransactions[$row->id]=true;$serviceKey=(string)($q['serviceKey']??'');$csmTransactions[]=['serviceKey'=>$serviceKey,'service'=>$q['serviceLabel']??$serviceKey,'completedAt'=>$q['completedAt']??$row->completed_at];}
   }elseif(\App\Support\FeedbackEligibility::csmReportable($q,$row->status,(string)$row->id)&&!$isConfidential($q['serviceKey']??'')){
    $rootId=\App\Support\FeedbackEligibility::rootQueueId($q,(string)$row->id);
    if($rootId&&!isset($seenCsmTransactions[$rootId])){$seenCsmTransactions[$rootId]=true;$serviceKey=(string)($q['serviceKey']??'');$csmTransactions[]=['serviceKey'=>$serviceKey,'service'=>$q['serviceLabel']??$serviceKey,'completedAt'=>$q['completedAt']??$row->completed_at];}
   }
   if(!is_array($f))continue;
   $visible=\App\Support\QueueData::forStaff($q,$actor,false,$servicePrivacy);if(!empty($visible['restricted']))continue;
   $serviceKey=(string)($f['serviceKey']??$q['serviceKey']??'');if((bool)($servicePrivacy[$serviceKey]??false)&&!\App\Support\CaseAccess::canView($actor,\App\Support\CaseAccess::queueCaseId($q)))continue;
   $service=$f['service']??$q['serviceLabel']??'Service';
   if(($f['questionnaireVersion']??null)===\App\Support\CsmSurvey::VERSION){
    $csmResponses[]=['reference'=>$f['originalReference']??null,'service'=>$service,'serviceKey'=>$serviceKey,'completedAt'=>$f['completedAt']??$q['completedAt']??$row->completed_at,'submittedAt'=>$f['submittedAt']??null,'clientType'=>$f['clientType']??null,'sex'=>$f['sex']??null,'age'=>$f['age']??null,'region'=>$f['region']??null,'cc1'=>$f['cc1']??null,'cc2'=>$f['cc2']??null,'cc3'=>$f['cc3']??null,'sqd'=>$f['sqd']??[],'suggestions'=>$f['suggestions']??null];
    continue;
   }
   if(!isset($f['quality'],$f['timeliness'],$f['courtesy']))continue;
   $services[$service]??=['service'=>$service,'count'=>0,'quality'=>0,'timeliness'=>0,'courtesy'=>0,'average'=>0];$services[$service]['count']++;foreach(['quality','timeliness','courtesy'] as $field)$services[$service][$field]+=$f[$field];$services[$service]['average']+=$f['rating'];$responses[]=array_intersect_key($f,array_flip(['originalReference','service','quality','timeliness','courtesy','rating','comment','submittedAt']));
  }
  foreach($services as &$service)foreach(['quality','timeliness','courtesy','average'] as $field)$service[$field]=round($service[$field]/$service['count'],2);unset($service);
  return response()->json(['services'=>array_values($services),'responses'=>$responses,'csmResponses'=>$csmResponses,'csmTransactions'=>$csmTransactions,'csmServices'=>$csmServices]+($demonstration?['demonstration'=>true,'demonstrationBatch'=>\App\Support\SampleData::BATCH]:[]))->header('Cache-Control','no-store, private');
 }
 private function feedbackSummary():array {
  $counts=[1=>0,2=>0,3=>0,4=>0,5=>0];$completed=0;$withComment=0;$sum=0;$satisfied=0;
  foreach(DB::table('queues')->where('status','Completed')->get() as $row){
   $q=\App\Support\QueueData::read($row->portal_payload);if(\App\Support\SampleData::isSampleQueue((string)$row->id,$q))continue;if(($q['feedback']['questionnaireVersion']??null)===\App\Support\CsmSurvey::VERSION)continue;$completed++;if(isset($q['feedback']['quality'])&&(\App\Support\ServicePrivacy::confidential($q['serviceKey']??'')||\App\Support\ServicePrivacy::confidential($q['feedback']['serviceKey']??'')))continue;$rating=$q['feedback']['rating']??null;
   if(!is_numeric($rating)||$rating<1||$rating>5)continue;
   $counts[(int)round($rating)]++;$sum+=(float)$rating;if($rating>=4)$satisfied++;if(trim($q['feedback']['comment']??'')!=='')$withComment++;
  }
  $responses=array_sum($counts);
  return ['responses'=>$responses,'completed'=>$completed,'average'=>$responses?$sum/$responses:null,'satisfactionPercent'=>$responses?(int)round($satisfied/$responses*100):null,'responseRate'=>$completed?(int)round($responses/$completed*100):null,'withComment'=>$withComment,'distribution'=>array_map(fn($rating)=>['rating'=>$rating,'count'=>$counts[$rating]],[5,4,3,2,1])];
 }
 private function csmSummary():array {
  $responses=[];$transactions=[];$servicePrivacy=DB::table('service_catalog')->get(['key','payload'])->mapWithKeys(function($row){$data=json_decode($row->payload,true)??[];return [$row->key=>array_key_exists('confidential',$data)?(bool)$data['confidential']:in_array($row->key,\App\Support\ServicePrivacy::DEFAULTS,true)];})->all();foreach(\App\Support\ServicePrivacy::DEFAULTS as $key)$servicePrivacy[$key]??=true;
  foreach(DB::table('queues')->whereNotNull('portal_payload')->get() as $row){
   $q=\App\Support\QueueData::read($row->portal_payload);$key=(string)($q['serviceKey']??'');
   if((bool)($servicePrivacy[$key]??in_array($key,\App\Support\ServicePrivacy::DEFAULTS,true)))continue;
   if(\App\Support\FeedbackEligibility::csmReportable($q,$row->status,(string)$row->id)){$rootId=\App\Support\FeedbackEligibility::rootQueueId($q,(string)$row->id);if($rootId&&!isset($transactions[$rootId]))$transactions[$rootId]=['serviceKey'=>$key,'service'=>$q['serviceLabel']??$key];}
   // Demonstration responses never enter official CSM figures.
   if(($q['feedback']['questionnaireVersion']??null)===\App\Support\CsmSurvey::VERSION&&!\App\Support\SampleData::isSampleQueue((string)$row->id,$q))$responses[]=['feedback'=>$q['feedback']];
  }
  return \App\Support\CsmSurvey::summary($responses,$transactions);
 }
 public function publicFeedback(){
  $counts=[1=>0,2=>0,3=>0,4=>0,5=>0];$sum=0;$satisfied=0;
  foreach(DB::table('queues')->where('status','Completed')->get() as $row){$q=\App\Support\QueueData::read($row->portal_payload);if(\App\Support\SampleData::isSampleQueue((string)$row->id,$q))continue;if(isset($q['feedback']['quality'])&&(\App\Support\ServicePrivacy::confidential($q['serviceKey']??'')||\App\Support\ServicePrivacy::confidential($q['feedback']['serviceKey']??'')))continue;$rating=$q['feedback']['rating']??null;if(is_numeric($rating)&&$rating>=1&&$rating<=5){$counts[(int)round($rating)]++;$sum+=(float)$rating;if($rating>=4)$satisfied++;}}
  $total=array_sum($counts);
  return response()->json(['total'=>$total,'average'=>$total?round($sum/$total,1):0,'satisfied'=>$total?(int)round($satisfied/$total*100):0,'distribution'=>array_map(fn($rating)=>['s'=>$rating,'count'=>$counts[$rating]],[5,4,3,2,1])]);
 }
 public function publicQueue(){\App\Support\QueueDayClosure::run();\App\Support\QueueNumber::assignAppointmentsForDay(\App\Support\QueueNumber::today());return response()->json(['queues'=>DB::table('queues')->whereIn('status',['Waiting','Called','Serving','Skipped'])->get()->map(function($row){$q=\App\Support\QueueData::read($row->portal_payload)??[];$q['status']=$row->status;$q['isPriority']=!empty($q['isSenior'])||!empty($q['isPWD']);return array_intersect_key($q,array_flip(['id','number','visitId','status','source','scheduledAt','createdAt','calledAt','servingAt','recalledAt','recallCount','assignedAdminName','isPriority']));}),'appointments'=>self::publicAppointmentsToday()]);}
 // Today's booked appointments not yet checked in, for the public queue display: queue number (or Visit ID) and time only.
 private static function publicAppointmentsToday(): array {
  // The display must keep working from queue data alone if appointments cannot be read.
  try{$rows=DB::table('shared_appointments')->where('date',now('Asia/Manila')->toDateString())->where('status','Booked')->whereNull('queue_id')->orderBy('time')->get(['visit_id','time','payload']);}catch(\Throwable){return [];}
  return $rows->map(function($row){try{$a=json_decode(Crypt::decryptString($row->payload),true)??[];}catch(\Throwable){$a=[];}return ['number'=>$a['queueNumber']??null,'visitId'=>$row->visit_id,'time'=>$row->time];})->values()->all();
 }
 public function settings(){ $row=DB::table('shared_system_settings')->where('id',1)->first();return response()->json(['settings'=>json_decode($row->payload,true),'revision'=>$row->revision]);}
 public function saveSettings(Request $r){
  $u=StaffAuth::user($r,'SUPER_ADMIN');
  $d=$r->validate(['settings'=>'required|array','settings.maintenanceMode'=>'required|boolean','settings.sessionTimeout'=>'required|integer|min:5|max:120','settings.gracePeriodMinutes'=>'required|integer|min:0|max:180','settings.noShowThresholdMinutes'=>'required|integer|min:5|max:480','settings.allowParallelService'=>'sometimes|boolean','settings.appointmentOffices'=>'sometimes|array|min:1|max:20','settings.appointmentOffices.*'=>'required|string|max:150|distinct','settings.appointmentSlotCapacity'=>'sometimes|integer|in:1','settings.orgName'=>'sometimes|string|max:150','settings.supportEmail'=>'sometimes|nullable|email|max:120','settings.supportPhone'=>'sometimes|nullable|string|max:30','settings.queuePrefixStudent'=>'sometimes|regex:/^[A-Z]{1,2}$/','settings.queuePrefixGuest'=>'sometimes|regex:/^[A-Z]{1,2}$/','revision'=>'required|integer|min:0']);
  abort_unless($d['settings']['noShowThresholdMinutes']>$d['settings']['gracePeriodMinutes'],422,'No-show threshold must be later than the grace period.');
  DB::transaction(function()use($d,$u){
   DB::table('office_calendar')->where('id',1)->lockForUpdate()->first();
   $row=DB::table('shared_system_settings')->where('id',1)->lockForUpdate()->first();
   abort_unless($row&&(int)$row->revision===(int)$d['revision'],409,'Settings changed. Reload.');
   $previous=json_decode($row->payload,true)??[];
   // Citizen's Charter verification can only be changed through its dedicated,
   // audited endpoint. Generic settings saves must never set or clear it.
   if(array_key_exists('citizensCharter',$previous))$d['settings']['citizensCharter']=$previous['citizensCharter'];
   else unset($d['settings']['citizensCharter']);
   // Daily intake limits are changed only through the audited capacity endpoint.
   foreach(['walkInDailyLimit','appointmentDailyLimit','intakeCapacity'] as $key){if(array_key_exists($key,$previous))$d['settings'][$key]=$previous[$key];else unset($d['settings'][$key]);}
   $d['settings']['appointmentOffices']=['Office of Student Services'];
   DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($d['settings'],JSON_THROW_ON_ERROR),'revision'=>$row->revision+1]);
   $format=static fn($value)=>is_bool($value)?($value?'Yes':'No'):(is_array($value)?json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE):(string)($value??''));
   $changes=[];
   foreach($d['settings'] as $key=>$value)if(($previous[$key]??null)!==$value)$changes[]=['field'=>ucwords(preg_replace('/([A-Z])/',' $1',$key)),'from'=>$format($previous[$key]??null),'to'=>$format($value)];
   SystemAudit::record($u,'Settings','Updated system settings',null,$changes);
  });
  return $this->settings();
 }
 public function saveCitizensCharter(Request $r){
  $u=StaffAuth::user($r,'SUPER_ADMIN');
  $d=$r->validate([
   'revision'=>'required|integer|min:0',
   'documentTitle'=>'required|string|min:3|max:200',
   'edition'=>'required|string|min:1|max:80',
   'effectiveDate'=>'required|date_format:Y-m-d',
   'officialUrl'=>'nullable|url|max:1000',
   'verified'=>'required|boolean',
  ]);
  $date=$d['effectiveDate'];
  abort_unless(checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)),422,'Enter a valid Citizen’s Charter effective date.');
  $details=['documentTitle'=>trim($d['documentTitle']),'edition'=>trim($d['edition']),'effectiveDate'=>$date,'officialUrl'=>trim((string)($d['officialUrl']??''))?:null];
  abort_if(mb_strlen($details['documentTitle'])<3||$details['edition']==='',422,'Enter a Citizen’s Charter title and edition.');
  $result=DB::transaction(function()use($d,$u,$details){
   $row=DB::table('shared_system_settings')->where('id',1)->lockForUpdate()->first();
   abort_unless($row,404,'System settings are unavailable.');
   abort_unless((int)$row->revision===(int)$d['revision'],409,'System settings changed. Reload and try again.');
   $settings=json_decode($row->payload,true)??[];$previous=$settings['citizensCharter']??[];
   $unchanged=true;foreach($details as $field=>$value)if(($previous[$field]??null)!==$value){$unchanged=false;break;}
    $localMock=\App\Support\ArtaReadiness::isLocalMockMode();
    $verified=!$localMock&&(bool)$d['verified'];
    $charter=$details+['verified'=>$verified,'verifiedAt'=>$verified?($unchanged&&($previous['verified']??false)===true?($previous['verifiedAt']??now()->toIso8601String()):now()->toIso8601String()):null];
    if($localMock)$charter['localMockData']=true;
   $settings['citizensCharter']=$charter;
   if($previous!==$charter){
    DB::table('shared_system_settings')->where('id',1)->update(['payload'=>json_encode($settings,JSON_THROW_ON_ERROR),'revision'=>$row->revision+1]);
    $labels=['documentTitle'=>'Document title','edition'=>'Edition or year','effectiveDate'=>'Effective date','officialUrl'=>'Official document link','verified'=>'Verification status'];$changes=[];
    foreach($labels as $field=>$label)if(($previous[$field]??null)!==($charter[$field]??null))$changes[]=['field'=>$label,'from'=>is_bool($previous[$field]??null)?(($previous[$field]??false)?'Verified':'Not verified'):(string)($previous[$field]??''),'to'=>is_bool($charter[$field]??null)?(($charter[$field]??false)?'Verified':'Not verified'):(string)($charter[$field]??'')];
    SystemAudit::record($u,'Settings','Updated Citizen’s Charter configuration','Citizen’s Charter',$changes);
    return ['settings'=>$settings,'revision'=>$row->revision+1];
   }
   return ['settings'=>$settings,'revision'=>$row->revision];
  });
  return response()->json($result);
 }
}
