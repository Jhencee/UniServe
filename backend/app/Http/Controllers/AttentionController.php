<?php
namespace App\Http\Controllers;

use App\Support\{StaffAuth,CaseAccess};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt};

class AttentionController extends Controller
{
    public function index(Request $request)
    {
        $items=[];
        $add=function($id,$title,$detail,$kind,$target,$occurredAt=null)use(&$items){$items[] = compact('id','title','detail','kind','target','occurredAt');};
        $staff=StaffAuth::user($request);
        if($staff)$this->ownershipNotices($staff,$add);
        $failed=fn()=>DB::table('notification_outbox')->where(fn($q)=>$q->where('status','failed')->orWhere(fn($q)=>$q->where('status','pending')->where('attempts','>=',5)));
        if($staff && $staff->role==='SUPER_ADMIN'){
            $count=$failed()->count();
            if($count)$add('delivery-failures:'.$count,'Email delivery needs attention',$count.' appointment emails failed delivery.','system','');
            return response()->json(['notifications'=>$items]);
        }
        if($staff){
            abort_unless($staff->role==='ADMIN',403);
            foreach(DB::table('confidential_requests as r')->join('confidential_cases as c','c.id','=','r.case_id')->where('r.requester_id',$staff->id)->whereIn('r.status',['Approved','Denied','Revoked','Expired'])->get(['r.*','c.code']) as $r){
                $status=$r->status==='Approved'&&$r->expires_at&&strtotime($r->expires_at)<=time()?'Expired':$r->status;
                if($status!=='Approved')$add('access:'.$r->id.':'.$status,'Access request '.strtolower($status),$r->code,'access',$r->id,$status==='Expired'&&$r->expires_at?$r->expires_at:$r->updated_at);
            }
            foreach(DB::table('confidential_cases')->where('assigned_admin_id',$staff->id)->get(['id','code','updated_at']) as $case)
                $add('assignment:'.$case->id.':'.$case->updated_at,'Confidential case assigned to you',$case->code,'case',$case->id,$case->updated_at);
            // Requests assigned to this Admin whose counter visit is done and that are waiting for their approve/disapprove decision.
            // Derived on every read, so the notice clears as soon as the request leaves Under Review.
            if(\Illuminate\Support\Facades\Schema::hasTable('personnel_assignments'))foreach(DB::table('personnel_assignments')->where('staff_id',$staff->id)->pluck('id') as $key){
                $queueId=str_starts_with($key,'queue:')?substr($key,6):(str_starts_with($key,'appointment:')?DB::table('shared_appointments')->where('id',substr($key,12))->value('queue_id'):null);
                if(!$queueId)continue;
                foreach(DB::table('shared_transactions')->where('queue_id',$queueId)->get() as $row){
                    $t=json_decode(Crypt::decryptString($row->payload),true);
                    if(($t['assignmentKey']??$key)!==$key||($t['requestStatus']??null)!=='Under Review')continue;
                    if(\App\Support\ServicePrivacy::confidential($t['serviceKey']??$t['service']??'')&&!CaseAccess::canView($staff,$row->id))continue;
                    $add('decision:'.$row->id.':'.(int)($t['requestStatusRevision']??0),'Request ready for your decision',($t['code']??$t['visitId']??$row->id).' — Review and approve or disapprove this request.','case',$row->id,$row->updated_at);
                }
            }
            foreach($failed()->get(['id','visit_id']) as $mail){
                $a=DB::table('shared_appointments')->where('visit_id',$mail->visit_id)->first();
                if($a&&CaseAccess::canViewAppointment($staff,$a))$add('delivery:'.$mail->id,'Appointment email failed',$a->visit_id.' — Review delivery and resend.','appointment',$a->id);
            }
        }
        foreach(DB::table('shared_appointments')->get() as $row){
            if(!CaseAccess::canViewAppointment($staff,$row))continue;
            $a=json_decode(Crypt::decryptString($row->payload),true);
            if(!empty($a['rescheduleRequested'])&&in_array($row->status,['Requested','Booked','No-show','Unfinished'],true))
                $add('reschedule:'.$row->id.':'.$row->revision,'Schedule change requested',$row->visit_id.' — Review the visitor’s request and arrange a new time.','appointment',$row->id,$a['rescheduleRequestedAt']??null);
            if($row->status==='Requested'&&\App\Support\VisitProcess::reviewDeadline($row)->isPast())
                $add('review-due:'.$row->id,'Appointment review overdue',$row->visit_id.' — Confirm a schedule or contact the visitor.','appointment',$row->id);
            foreach($a['attachments']??[] as $i=>$file)if(!empty($file['uploadedAt'])&&($file['review']['status']??'')==='Pending review'&&in_array($row->status,['Requested','Booked','Checked-in','Completed']))
                $add('corrected:'.$row->id.':'.$i.':'.$row->revision,!empty($file['additional'])?'Additional document ready for review':'Corrected document ready for review',$row->visit_id,'appointment',$row->id,$file['uploadedAt']);
            $tasks=$a['followUpTasks']??(empty($a['followUpTask'])?[]:[$a['followUpTask']]);
            foreach($tasks as $i=>$task){
                if($row->status==='Cancelled'||!empty($task['completed'])||($task['dueDate']??'9999')>=now('Asia/Manila')->toDateString())continue;
                if(($task['ownerId']??$staff->id)===$staff->id)$add('task-due:'.$row->id.':'.$i,'Your follow-up is overdue',$row->visit_id.' — '.$task['dueDate'],'appointment',$row->id);
            }
        }
        foreach(DB::table('shared_transactions')->get() as $row){
            $t=json_decode(Crypt::decryptString($row->payload),true);
            if(\App\Support\ServicePrivacy::confidential($t['service'])&&!CaseAccess::canView($staff,$row->id))continue;
            if(in_array($t['caseStatus']??'',['Resolved','Closed'],true))continue;
            if(($t['caseOwnerId']??'')===$staff->id&& !empty($t['caseDueDate'])&&$t['caseDueDate']<now('Asia/Manila')->toDateString())
                $add('case-due:'.$row->id,'Your case action is overdue',$t['code']??$row->id,'case',$row->id);
        }
        $chats=DB::table('shared_chats');
        foreach($chats->orderByDesc('updated_at')->limit(100)->get() as $row){
            $chat=json_decode(Crypt::decryptString($row->payload),true);$count=$chat['staffUnread']??0;
            if($count)$add('chat:'.$row->id.':'.$row->updated_at,'Unread conversation messages',$count.' unread '.($count===1?'message':'messages').'.','chat',$row->id,$row->updated_at);
        }
        return response()->json(['notifications'=>array_values(collect($items)->unique('id')->all())]);
    }

    /**
     * Forwarding to the Super Admin and the Super Admin accepting or taking over a transaction notify both
     * sides: the Admin involved and the Super Admin. Derived from the assignment history (last 14 days).
     */
    private function ownershipNotices(object $staff,callable $add): void
    {
        if(!\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments','assignment_status'))return;
        $cutoff=now()->subDays(14);
        foreach(DB::table('personnel_assignments')->whereIn('assignment_status',['Forwarded to Super Admin','Taken over by Super Admin'])->get(['id','history']) as $row){
            $history=json_decode($row->history??'[]',true);if(!is_array($history))continue;
            $reference=null;$forwarder=null;
            foreach($history as $i=>$event){
                if(!is_array($event))continue;$action=$event['action']??null;
                if($action==='forwarded')$forwarder=['id'=>$event['assignedById']??null,'name'=>$event['assignedBy']??'An Admin'];
                if(!in_array($action,['forwarded','taken over','accepted forwarded'],true))continue;
                try{if(\Carbon\CarbonImmutable::parse($event['at']??'')->lessThan($cutoff))continue;}catch(\Throwable){continue;}
                $admin=$action==='forwarded'?($event['assignedById']??null):($action==='accepted forwarded'?($forwarder['id']??null):($event['previousId']??null));
                $head=$action==='forwarded'?($event['assignedId']??null):($event['assignedById']??null);
                if($staff->id!==$admin&&$staff->id!==$head)continue;
                $reference??=$this->ownershipReference($row->id);
                $reason=trim((string)($event['reason']??''));$note=$reference.($reason!==''?' — '.$reason:'');
                $headName=$action==='forwarded'?($event['assignedName']??'the Super Admin'):($event['assignedBy']??'the Super Admin');
                [$title,$detail]=match(true){
                    $action==='forwarded'&&$staff->id===$head=>['Transaction forwarded to you',$note.' (from '.($event['assignedBy']??'an Admin').')'],
                    $action==='forwarded'=>['Transaction forwarded to Super Admin',$reference.' — forwarded to '.$headName],
                    $action==='accepted forwarded'&&$staff->id===$head=>['You accepted a forwarded transaction',$reference.' (from '.($forwarder['name']??'an Admin').')'],
                    $action==='accepted forwarded'=>['Super Admin accepted your forwarded transaction',$reference.' — accepted by '.$headName],
                    $staff->id===$head=>['You took over a transaction',$note],
                    default=>['Transaction taken over by Super Admin',$note.' (by '.$headName.')'],
                };
                $add('ownership:'.$row->id.':'.$i,$title,$detail,'ownership',$row->id,$event['at']);
            }
        }
    }

    private function ownershipReference(string $key): string
    {
        try{
            if(str_starts_with($key,'appointment:')){$a=DB::table('shared_appointments')->where('id',substr($key,12))->first();if(!$a)return $key;$data=json_decode(Crypt::decryptString($a->payload),true)??[];return $data['requestReference']??$data['code']??$a->visit_id??$key;}
            if(str_starts_with($key,'queue:')){$q=DB::table('queues')->where('id',substr($key,6))->first();if(!$q||!$q->portal_payload)return $key;$data=\App\Support\QueueData::read($q->portal_payload);return $data['visitId']??$key;}
        }catch(\Throwable){}
        return $key;
    }
}
