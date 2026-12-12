<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Crypt, Schema};

class VisitProcess
{
    /** Queue one private notice for a recorded formal decision, within its database transaction. */
    public static function disapprovalNotice(string $key, string $reference, string $service, ?string $email, object $actor, string $reason, string $decidedAt): string
    {
        abort_unless(DB::transactionLevel()>0,500,'Disapproval notice requires a transaction.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            SystemAudit::record($actor,'Transactions','Disapproval notice unavailable',$reference,[['field'=>'Reason','from'=>'','to'=>'No usable applicant email']]);
            return 'unavailable';
        }
        $designation=match($actor->role??''){'ADMIN'=>'Admin','SUPER_ADMIN'=>'Super Admin',default=>'Staff'};
        $body="Your service request was disapproved.\n\nTransaction reference: ".$reference."\nRequested service: ".$service."\nStatus: Disapproved\nReason: ".$reason."\nDecision date and time: ".CarbonImmutable::parse($decidedAt)->setTimezone('Asia/Manila')->format('Y-m-d H:i:s P')."\nDecision-maker: ".$actor->full_name." (".$designation.")\n\nOffice of Student Services";
        [$deadline,$timingStatus]=self::disapprovalDeadline($key);
        $added=DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($email,'Service request disapproved',$body)+[
            'visit_id'=>$reference,'scheduled_at'=>now(),'send_at'=>now(),'kind'=>'service-disapproved',
            'dedup_key'=>hash('sha256','service-disapproved|'.$key),'actor_id'=>$actor->id,'compliance_deadline'=>$deadline,
            'compliance_timing_status'=>$timingStatus,'created_at'=>now(),'updated_at'=>now()
        ]);
        if($added){
            SystemAudit::record($actor,'Transactions','Disapproval email queued',$reference);
            if(config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password'))\App\Jobs\DeliverAppointmentNotifications::dispatch();
        }
        return $added?'queued':'already_queued';
    }
    private static function disapprovalDeadline(string $key): array
    {
        if(!Schema::hasColumn('personnel_assignments','receipt_evidence_payload'))return [null,'unavailable'];
        $assignment=DB::table('personnel_assignments')->where('id',$key)->first();if(!$assignment||!$assignment->receipt_evidence_payload)return [null,'unavailable'];
        try{$p=json_decode(Crypt::decryptString($assignment->receipt_evidence_payload),true,512,JSON_THROW_ON_ERROR);}catch(\Throwable){return [null,'unavailable'];}
        $base=$p['originalDeadline']??null;if(!is_array($base)||($base['result']['status']??null)!=='calculated'||!ArtaCountingPolicy::supports(is_array($base['input']['policy']??null)?$base['input']['policy']:[]))return [null,'unavailable'];
        if(($base['input']['service']['institutionalDataSource']??null)==='local_mock'&&!ArtaReadiness::isLocalMockMode())return [null,'unavailable'];
        $evidenceRevision=(int)($assignment->receipt_evidence_revision??0);if((int)($base['evidenceRevision']??-1)!==$evidenceRevision)return [null,'unavailable'];
        $deadline=$base['result']['deadline']??null;
        $corrections=$p['deadlineCorrections']??[];if($corrections){$latest=end($corrections);if(($latest['result']['status']??null)!=='calculated'||(int)($latest['evidenceRevision']??-1)!==$evidenceRevision||(int)($latest['correctionRevision']??-1)!==(int)($p['correctionRevision']??0))return [null,'unavailable'];$deadline=$latest['result']['deadline']??$deadline;}
        $extensions=$p['extensionHistory']??[];if($extensions){$latest=end($extensions);if(($latest['effective']??false)===true){if((int)($latest['request']['evidenceRevision']??-1)!==$evidenceRevision||(int)($latest['request']['correctionRevision']??-1)!==(int)($p['correctionRevision']??0))return [null,'unavailable'];$deadline=$latest['request']['proposedDeadline']??$deadline;}}
        if(!$deadline)return [null,'unavailable'];
        try{return [CarbonImmutable::parse($deadline)->utc(),'pending'];}catch(\Throwable){return [null,'unavailable'];}
    }
    public static function reviewDeadline(object $row): CarbonImmutable
    {
        $created = CarbonImmutable::parse($row->created_at, config('app.timezone'))->setTimezone('Asia/Manila');
        $deadline = $created->addHours(24);
        if ($row->date && $row->time) {
            $slot = CarbonImmutable::parse($row->date.' '.$row->time, 'Asia/Manila');
            if ($slot < $deadline) $deadline = $slot;
        }
        return $deadline;
    }

    public static function notify(object $row, string $kind, string $message): void
    {
        $a = json_decode(Crypt::decryptString($row->payload), true);
        if (empty($a['email'])) return;
        if (in_array($kind,['requirement-missing','document-correction'],true)) {
            $issues=[];
            foreach(array_values(array_unique($a['missingRequirements']??[])) as $requirement){
                $issues[]=['label'=>(string)$requirement,'status'=>'Missing','reason'=>'Upload this required document in Check My Visit.'];
            }
            foreach($a['attachments']??[] as $file){
                $review=$file['review']??[];
                if(!in_array($review['status']??null,['Needs correction','Invalid'],true))continue;
                $label=(string)($review['requirement']??$file['name']??'Submitted document');
                $issues[]=['label'=>$label,'status'=>(string)$review['status'],'reason'=>trim((string)($review['reason']??'Please upload a corrected document in Check My Visit.'))];
            }
            $issues=collect($issues)->unique(fn($issue)=>mb_strtolower($issue['label'].'|'.$issue['status'].'|'.$issue['reason']))->sortBy(fn($issue)=>mb_strtolower($issue['label']))->values()->all();
            if(!$issues){
                $reason=trim(preg_replace('/\s+/u',' ',preg_replace('/^A document needs correction:\s*/u','',$message)));
                $issues[]=['label'=>'Document review','status'=>'Needs correction','reason'=>$reason?:'Please review and correct the document in Check My Visit.'];
            }
            $lines=array_map(static fn($issue)=>'- '.$issue['label'].' ('.$issue['status'].'): '.$issue['reason'],$issues);
            $body='Hi '.($a['name']??'Visitor').",\n\nSome appointment requirements need your attention. Open Check My Visit to review the list and submit or correct the requested documents.\n\nRequirements to address:\n".implode("\n",$lines)."\n\n";
            $reference=$a['requestReference']??(str_starts_with($row->visit_id,'APT-')?$row->visit_id:null);
            if($reference)$body.="Request reference: ".$reference."\n";
            if(str_starts_with($row->visit_id,'VIS-'))$body.="Visit ID: ".$row->visit_id."\n";
            $body.="\nOffice of Student Services";
            $issueHash=hash('sha256',json_encode($issues,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            $dedup=hash('sha256','requirements-update|'.$row->id.'|'.$issueHash);
            DB::table('notification_outbox')->where('visit_id',$row->visit_id)->whereIn('kind',['requirement-missing','document-correction'])->whereIn('status',['pending','paused','failed'])->where('dedup_key','!=',$dedup)->update(['status'=>'superseded','updated_at'=>now()]);
        } else {
            $label=str_starts_with($row->visit_id,'APT-')?'Request reference':'Visit ID';
            $body="Hi ".$a['name'].",\n\n".$message."\nOpen My Visit for the latest details and next steps.\n\n".$label.": ".$row->visit_id."\n\nOffice of Student Services";
        }
        if(!isset($dedup))$dedup=$kind==='no-show'
            ?hash('sha256','no-show|'.$row->id.'|'.($a['noShowNotificationRevision']??''))
            :hash('sha256',$kind.'|'.$row->id.'|'.hash('sha256',preg_replace('/\s+/u',' ',trim($body))));
        if(!in_array($kind,['requirement-missing','document-correction'],true)){
            DB::table('notification_outbox')->where('visit_id',$row->visit_id)->where('kind',$kind)->whereIn('status',['pending','paused','failed'])->where('dedup_key','!=',$dedup)->update(['status'=>'superseded','updated_at'=>now()]);
        }
        DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields(
            $a['email'], 'Your OSS request: '.$message,
            $body
        ) + ['visit_id'=>$row->visit_id, 'scheduled_at'=>now(), 'send_at'=>now(), 'kind'=>$kind,
            'dedup_key'=>$dedup, 'actor_id'=>'system', 'created_at'=>now(), 'updated_at'=>now()]);
    }

    public static function followUpReminderKey(string $appointmentId, string $taskId, string $dueDate): string
    {
        return hash('sha256', 'follow-up-reminder|'.$appointmentId.'|'.$taskId.'|'.$dueDate);
    }

    public static function queueFollowUpReminders(): int
    {
        if (!Schema::hasTable('shared_appointments') || !Schema::hasTable('notification_outbox')) return 0;
        $now = CarbonImmutable::now('Asia/Manila');
        if ($now->hour < 9) return 0;
        $due = $now->addDay()->toDateString();
        $count = 0;
        DB::table('shared_appointments')->whereNotIn('status',['Cancelled','Declined'])->orderBy('id')->chunk(100, function ($rows) use ($due, &$count) {
            foreach ($rows as $row) {
                $appointment = json_decode(Crypt::decryptString($row->payload), true);
                if (empty($appointment['email'])) continue;
                $tasks = $appointment['followUpTasks'] ?? (empty($appointment['followUpTask']) ? [] : [$appointment['followUpTask']+['id'=>'legacy']]);
                foreach ($tasks as $task) {
                    if (!empty($task['completed']) || ($task['dueDate']??null)!==$due) continue;
                    $taskId = (string)($task['id']??'legacy');
                    $label=str_starts_with($row->visit_id,'APT-')?'Request reference':'Visit ID';
                    $message = "Hello,\n\nYou have an incomplete follow-up action due tomorrow (".$due."). Open Check My Visit or Visit History in UniServe to see the action and its details.\n\n".$label.": ".$row->visit_id."\n\nOffice of Student Services";
                    $count += DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($appointment['email'], 'Follow-up action reminder', $message) + [
                        'visit_id'=>$row->visit_id, 'scheduled_at'=>now(), 'send_at'=>now(), 'kind'=>'follow-up-reminder',
                        'dedup_key'=>self::followUpReminderKey($row->id,$taskId,$due), 'actor_id'=>'system', 'created_at'=>now(), 'updated_at'=>now()
                    ]);
                }
            }
        });
        return $count;
    }

    public static function expireRequests(): int
    {
        $count = 0;
        foreach (DB::table('shared_appointments')->where('status', 'Requested')->whereNotNull('date')->get(['id']) as $candidate) {
            $count += DB::transaction(function () use ($candidate) {
                DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
                $row = DB::table('shared_appointments')->where('id', $candidate->id)->lockForUpdate()->first();
                if (!$row || $row->status !== 'Requested' || !$row->date || !$row->time) return 0;
                $slot = CarbonImmutable::parse($row->date.' '.$row->time, 'Asia/Manila');
                if ($slot > CarbonImmutable::now('Asia/Manila')) return 0;
                $a = json_decode(Crypt::decryptString($row->payload), true);
                $a['scheduleHistory'][] = ['date'=>$row->date, 'time'=>$row->time, 'status'=>'Requested', 'changedAt'=>now()->toIso8601String(), 'changedBy'=>'System scheduler'];
                $a['rescheduleRequested'] = true;
                $a['rescheduleReason'] = 'The requested time passed before staff confirmation. Please arrange a new schedule.';
                $a['reviewExpiredAt'] = now()->toIso8601String();
                // Keep the existing supported Requested state, but release the expired slot.
                DB::table('shared_appointments')->where('id', $row->id)->update(['date'=>null, 'time'=>null, 'revision'=>$row->revision+1, 'payload'=>Crypt::encryptString(json_encode($a)), 'updated_at'=>now()]);
                self::notify(DB::table('shared_appointments')->where('id', $row->id)->first(), 'request-expired', 'Your unconfirmed request needs a new schedule. You have not been marked as No-Show.');
                SystemAudit::record((object)['id'=>null,'full_name'=>'System'], 'Appointments', 'Unconfirmed appointment needs rescheduling', $row->visit_id);
                return 1;
            });
        }
        return $count;
    }
}
