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
}
