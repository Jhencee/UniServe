<?php
namespace App\Http\Controllers;

use App\Support\{StaffAuth,ServicePrivacy,QueueData,CaseAccess,SystemAudit};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Cache,Crypt,Schema};

class ReportDataController extends Controller
{
    private function canPrint(object $u,string $id):bool {
        return CaseAccess::canView($u,$id);
    }
    public function snapshot(Request $r){
        $u=StaffAuth::user($r,'ADMIN');
        // Authorization rules that depend only on the report kind run before field validation,
        // so a forbidden request is refused with 403 rather than a validation error.
        if(filter_var($r->input('includeConf'),FILTER_VALIDATE_BOOLEAN)&&in_array($r->input('kind'),['combined','service'],true))abort(403,'Print confidential records individually after approval.');
        $d=$r->validate(['kind'=>'required|in:combined,service,transaction,logbook,appointment','id'=>'nullable|string|max:80','serviceKey'=>'nullable|string|max:50','includeConf'=>'required|boolean','academicYearId'=>'required_if:kind,service|nullable|string|max:36','from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d']);
        $include=$d['includeConf'];$kind=$d['kind'];$id=$d['id']??'';
        if($include&&in_array($kind,['combined','service']))abort(403,'Print confidential records individually after approval.');
        $academicYear=null;
        if($kind==='service'){
            abort_unless(Schema::hasTable('academic_years'),503,'Academic year configuration is unavailable until the database migration is applied.');
            abort_if(!DB::table('academic_years')->exists(),422,'No academic year has been configured.');
            $academicYear=DB::table('academic_years')->where('id',$d['academicYearId'])->first();
            abort_unless($academicYear,422,'The selected academic year is no longer available.');
            abort_if(!empty($d['from'])&&($d['from']<$academicYear->start_date||$d['from']>$academicYear->end_date),422,'The date range must stay within the selected academic year.');
            abort_if(!empty($d['to'])&&($d['to']<$academicYear->start_date||$d['to']>$academicYear->end_date),422,'The date range must stay within the selected academic year.');
            abort_if(!empty($d['from'])&&!empty($d['to'])&&$d['from']>$d['to'],422,'The start date must be on or before the end date.');
        }
        $transactions=[];$caseByQueue=[];
        foreach(DB::table('shared_transactions')->get() as $row){
            $t=json_decode(Crypt::decryptString($row->payload),true);$private=ServicePrivacy::confidential($t['service']??'');
            if($private)$caseByQueue[$row->queue_id]=$row->id;
            if(!in_array($kind,['combined','service','transaction']))continue;
            if($kind==='transaction'&&$row->id!==$id)continue;
            if($kind==='service'&&($t['service']??'')!==($d['serviceKey']??''))continue;
            if($kind==='service'){
                if(empty($t['receivedAt']))continue;
                try{$requestDay=CarbonImmutable::parse($t['receivedAt'])->setTimezone('Asia/Manila')->toDateString();}catch(\Throwable $error){continue;}
                if($requestDay<$academicYear->start_date||$requestDay>$academicYear->end_date)continue;
                if(!empty($d['from'])&&$requestDay<$d['from']||!empty($d['to'])&&$requestDay>$d['to'])continue;
            }
            if($private&&$include&&$kind==='transaction')abort_unless($this->canPrint($u,$row->id),403,'Confidential case assignment is required for this report.');
            if($private&&!$include)$t=array_intersect_key($t,array_flip(['id','code','service','status','caseStatus','pickupStatus','createdAt','completedAt','waitingTimeMin','serviceTimeMin','totalTimeMin','shared']))+['name'=>'Restricted record','type'=>'','restricted'=>true];
            if(isset($t['attachments']))$t['attachments']=array_map(fn($f)=>array_intersect_key($f,array_flip(['name','size','type'])),$t['attachments']);
            $transactions[]=$t;
        }
        if($kind==='transaction')abort_unless(count($transactions),404,'Transaction not found.');
        $logs=[];
        if($kind==='logbook')foreach(DB::table('shared_visitor_log')->get() as $row){
            $l=json_decode(Crypt::decryptString($row->payload),true);$case=$caseByQueue[$row->queue_id]??null;
            $q=DB::table('queues')->where('id',$row->queue_id)->first();$queue=$q?QueueData::read($q->portal_payload):[];
            if(!empty($queue['checkedInAt']))$l['timeIn']=$queue['checkedInAt'];
            $private=$case||ServicePrivacy::confidential($queue['serviceKey']??'');
            if($private&&$include)abort_unless($case&&$this->canPrint($u,$case),403,'Confidential case assignment is required for this report.');
            if($private&&!$include)$l=array_intersect_key($l,array_flip(['id','timeIn','timeOut','source','shared']))+['name'=>'Restricted record','type'=>'','restricted'=>true];
            if($case)$l['confidentialCaseId']=$case;$logs[]=$l;
        }
        $appointments=[];$queues=[];
        foreach(DB::table('shared_appointments')->get() as $row){
            if($kind==='appointment'&&$row->id!==$id)continue;
            $private=ServicePrivacy::confidential($row->service_key);
            if($kind==='appointment'){
                if($private){
                    abort_unless($include,403,'Confidential appointment printing requires case assignment.');
                    $case=$caseByQueue[$row->queue_id]??null;
                    abort_unless($case?$this->canPrint($u,$case):CaseAccess::canViewAppointment($u,$row),403,'Confidential case assignment is required for this report.');
                }
            }
            // Combined reports need scheduling metrics, not appointment identities.
            if($kind==='appointment')$a=AppointmentController::present($row);
            else $a=['id'=>$row->id,'status'=>$row->status,'date'=>$row->date,'time'=>$row->time,'createdAt'=>$row->created_at,'shared'=>true];
            if(isset($a['attachments']))$a['attachments']=array_map(fn($f)=>array_intersect_key($f,array_flip(['name','size','type','review'])),$a['attachments']);
            $appointments[]=$a;
        }
        if($kind==='appointment')abort_unless(count($appointments),404,'Appointment not found.');
        foreach(DB::table('queues')->get() as $row){
            $q=QueueData::read($row->portal_payload);
            // Queue data is used only for references/timings in generated reports.
            $fields=['id','visitId','number','source','status','serviceKey','serviceLabel','scheduledAt','createdAt','checkedInAt','calledAt','servingAt','completedAt','shared'];
            $authorizedDetail=($kind==='appointment'&&collect($appointments)->contains(fn($a)=>($a['queueId']??null)===$row->id||(!empty($q['appointmentId'])&&$q['appointmentId']===($a['id']??null))))
                ||($kind==='transaction'&&collect($transactions)->contains(fn($t)=>empty($t['restricted'])&&($t['queueId']??null)===$row->id));
            if(ServicePrivacy::confidential($q['serviceKey']??'')&&(!$include||!isset($caseByQueue[$row->id])||!$this->canPrint($u,$caseByQueue[$row->id])))$authorizedDetail=false;
            if($authorizedDetail){
                $q['requirementReadiness']=QueueData::requirements($q);
                $fields=array_merge($fields,['appointmentId','assignedAdminName','requirementChecks','requirementReadiness','serviceHistory','notes','details','closeReason']);
            }
            $queues[]=array_intersect_key($q,array_flip($fields));
        }
        if($kind==='transaction' && !empty($transactions[0]) && empty($transactions[0]['restricted'])) {
            $record=$transactions[0];
            $first=DB::table('queues')->where('id',$record['queueId']??'')->first();
            $original=$first?QueueData::read($first->portal_payload):[];
            $pickupRow=!empty($original['pickupQueueId'])?DB::table('queues')->where('id',$original['pickupQueueId'])->first():null;
            $pickup=$pickupRow?QueueData::read($pickupRow->portal_payload):[];
            if($pickupRow && ($pickup['pickupTransactionId']??null)===($record['id']??null) && ($pickup['pickupOfVisitId']??null)===($original['visitId']??null)) {
                $progress=array_intersect_key($pickup,array_flip(['visitId','number','checkedInAt','createdAt','calledAt','servingAt','completedAt']));
                $progress['status']=$pickupRow->status;
                if(empty($progress['completedAt'])&&!empty($pickupRow->completed_at))$progress['completedAt']=\Illuminate\Support\Carbon::parse($pickupRow->completed_at,'UTC')->toIso8601String();
                $transactions[0]['pickupVisit']=$progress;
            }
        }
        SystemAudit::record($u,'Data','Authorized report output',$kind,[['field'=>'Confidential details','from'=>'','to'=>$include?'Included':'Redacted']]);
        return response()->json(['transactions'=>$transactions,'visitorLog'=>$logs,'appointments'=>$appointments,'queues'=>$queues,'confidentialIncluded'=>$include]);
    }
}
