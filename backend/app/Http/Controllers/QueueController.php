<?php

namespace App\Http\Controllers;

use App\Support\StaffAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class QueueController extends Controller
{
    private function cancelLinkedAppointment(array $queue,string $scope,?object $actor,?string $known): void
    {
        if(empty($queue['appointmentId']))return;
        $row=DB::table('shared_appointments')->where('id',$queue['appointmentId'])->lockForUpdate()->first();
        if(!$row||in_array($row->status,['Completed','Cancelled','Declined'],true))return;
        $a=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
        if($scope==='transaction'){
            abort_unless(($a['requestStatus']??null)===$known,409,'The appointment request status changed. Refresh and try again.');
            $a['requestStatus']='Cancelled';$a['requestStatusReason']=$queue['requestStatusReason']??'';
            $a['requestStatusHistory'][]=['from'=>$known,'to'=>'Cancelled','by'=>$actor?->full_name??'Visitor','at'=>now()->toIso8601String(),'reason'=>$a['requestStatusReason']];
        }
        $a['cancelledBy']=$actor?'Admin':'Visitor';$a['cancelledAt']=$queue['cancelledAt'];if($actor)$a['cancelledByName']=$actor->full_name;
        DB::table('shared_appointments')->where('id',$row->id)->update(['status'=>'Cancelled','payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($a)),'revision'=>$row->revision+1,'updated_at'=>now()]);
        \App\Support\AppointmentNotifications::cancellation($row,$actor);
    }
    private function activeWalkIn(string $email): ?array
    {
        if ($email === '') return null;
        foreach (DB::table('queues')->where('source', 'Walk-in')->whereIn('status', ['Waiting', 'Called', 'Serving', 'Skipped'])->orderByDesc('created_at')->get() as $row) {
            $queue = \App\Support\QueueData::read($row->portal_payload);
            if (strtolower(trim($queue['email'] ?? '')) === $email) {
                $queue['status'] = $row->status;
                return $queue;
            }
        }
        return null;
    }

    /** ID numbers compared without case, spaces or punctuation (for example "2026-00001-sm-0" equals "202600001SM0"). */
    public static function normalizeIdNumber(?string $id): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $id))) ?? '';
    }
    private function activeWalkInById(?string $idNumber): bool
    {
        $key = self::normalizeIdNumber($idNumber);
        if ($key === '') return false;
        foreach (DB::table('queues')->where('source', 'Walk-in')->whereIn('status', ['Waiting', 'Called', 'Serving', 'Skipped'])->get(['portal_payload']) as $row) {
            if (self::normalizeIdNumber(\App\Support\QueueData::read($row->portal_payload)['idNumber'] ?? '') === $key) return true;
        }
        return false;
    }
    public function activeVisit(Request $request)
    {
        $email = \App\Support\VisitorAccess::email($request);
        \App\Support\QueueDayClosure::run();
        $queue=$this->activeWalkIn($email);
        return response()->json(['queue' => $queue?\App\Support\ApplicantResponse::queue($queue):null]);
    }
    public function callNext(Request $r){
        $actor=StaffAuth::user($r,'ADMIN');\App\Support\QueueDayClosure::run();\App\Support\Availability::requireOpen();
        $queue=DB::transaction(function()use($actor){
            \App\Support\VisitFlow::requireCounter($actor);
            $rows=DB::table('queues')->where('status','Waiting')->lockForUpdate()->get()->map(fn($row)=>\App\Support\QueueData::read($row->portal_payload))->filter(fn($q)=>\App\Support\CaseAccess::canHandleQueue($actor,$q))->filter(fn($q)=>($q['source']??'')!=='Appointment'||empty($q['scheduledAt'])||!\Carbon\CarbonImmutable::parse($q['scheduledAt'])->isFuture())->all();
            usort($rows,function($a,$b){$key=fn($q)=>[empty($q['isSenior'])&&empty($q['isPWD'])?1:0,($q['source']??'')==='Appointment'?0:1,$q['queueEnteredAt']??$q['scheduledAt']??$q['createdAt']];return $key($a)<=>$key($b);});
            abort_unless(count($rows),409,'No visit is ready to be called.');$q=$rows[0];$q['status']='Called';$q['calledAt']=now()->toIso8601String();$q['assignedAdminId']=$actor->id;$q['assignedAdminName']=$actor->full_name;
            DB::table('queues')->where('id',$q['id'])->update(['status'=>'Called','assigned_admin_id'=>$actor->id,'assigned_admin_name'=>$actor->full_name,'called_at'=>now(),'portal_payload'=>\App\Support\QueueData::write($q)]);
            \App\Support\SystemAudit::record($actor,'Queue','Called next visitor',$q['visitId']);return $q;
        });return response()->json(['queue'=>\App\Support\QueueData::forStaff($queue,$actor,true)]);
    }
    public function create(Request $request)
    {
        $request->merge(['contact'=>\App\Support\PhilippineContact::normalize($request->input('contact','')),'email'=>strtolower(trim((string)$request->input('email','')))]);
        $assisted=$request->boolean('assisted');
        $actor=$assisted?StaffAuth::user($request,'ADMIN'):null;
        $data = $request->validate([
            'visitorType' => ['required', 'in:Student,Guest'],
            'serviceKey' => ['required', 'string', 'max:50'],
            'serviceLabel' => ['required', 'string', 'max:150'],
            'name' => ['required', 'string', 'max:150', 'regex:/^[\p{L}\p{M}][\p{L}\p{M}\x{27}\x{2019}\x{2018} .-]*$/u'],
            'idNumber' => ['nullable', 'string', 'max:50'],
            'idType' => ['nullable', 'string', 'max:100'],
            'guestClass' => ['nullable', 'string', 'max:100'],
            'contact' => ['required', 'regex:/^09[0-9]{9}$/'],
            'email' => [$assisted?'nullable':'required', 'email', 'max:120'],
            'isSenior' => ['boolean'], 'isPWD' => ['boolean'], 'possibleDuplicate' => ['boolean'],
        ]);
        \App\Support\VisitorEmailPolicy::assertAllowed($data['visitorType'],$data['email']??null);
        if($assisted){$d=$request->validate(['identityCheck'=>'required|string|min:5|max:500']);$data['email']=$data['email']??'';$data['assisted']=true;$data['assistedBy']=$actor->id;$data['identityCheck']=$d['identityCheck'];}
        else {\App\Support\VisitorAccess::requireEmail($request,$data['email']);}
        if(\Illuminate\Support\Facades\Schema::hasTable('service_catalog')){ $service=DB::table('service_catalog')->where('key',$data['serviceKey'])->first();abort_unless($service,422,'Unknown service.');$data['serviceLabel']=$service->label;}
        \App\Support\QueueDayClosure::run();
        $result = DB::transaction(function () use ($data, $assisted) {
            $calendar = DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
            $existing = $this->activeWalkIn($data['email']);
            if ($existing) {
                if ($assisted) abort(409, 'This visitor already has an active walk-in visit.');
                return ['queue' => $existing, 'existing' => true];
            }
            // Assisted visitors may have no email, so also match the normalized ID number. The message never
            // reveals the other visit's details.
            if ($assisted && $this->activeWalkInById($data['idNumber'] ?? '')) abort(409, 'This visitor already has an active walk-in visit. Find it in the queue instead of registering again.');
            $availability = \App\Support\OfficeCalendar::status(null, json_decode($calendar->payload, true));
            if (!$availability['open']) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => $availability['reason'], 'availability' => $availability], 409));
            }
            \App\Support\Availability::requireOpen();
            // Derive the warning from authoritative records, never the submitted flag.
            $identity = self::normalizeIdNumber($data['idNumber'] ?? '');
            $data['possibleDuplicate'] = DB::table('queues')->whereIn('status', ['Waiting','Called','Serving','Skipped','Unfinished'])->get()
                ->contains(function ($row) use ($data, $identity) {
                    $existing = \App\Support\QueueData::read($row->portal_payload);
                    return ($existing['serviceKey'] ?? '') === $data['serviceKey'] &&
                        (($data['email'] !== '' && strtolower(trim($existing['email'] ?? '')) === $data['email']) ||
                        ($identity !== '' && self::normalizeIdNumber($existing['idNumber'] ?? '') === $identity));
                });
            if (!$data['possibleDuplicate'] && \Illuminate\Support\Facades\Schema::hasTable('shared_appointments')) {
                $data['possibleDuplicate'] = DB::table('shared_appointments')->where('email', \App\Support\EmailIndex::key($data['email']))
                    ->where('service_key', $data['serviceKey'])->whereIn('status', ['Requested','Booked','Checked-in'])->exists();
            }
            $capacity=\App\Support\WalkInCapacity::status();abort_unless($capacity['accepting'],409,$capacity['message']);
            $day = \App\Support\QueueNumber::today();
            // Checked again under the office_calendar lock so simultaneous registrations cannot exceed the limit.
            \App\Support\DailyCapacity::requireWalkInSpace($day);
            ['prefix'=>$prefix,'seq'=>$seq,'number'=>$number] = \App\Support\QueueNumber::issue('Walk-in', $day);
            $visitId = \App\Support\VisitId::next();
            $queue = $data + ['id' => 'Q'.bin2hex(random_bytes(8)), 'visitId' => $visitId,
                'number' => $number, 'prefix' => $prefix, 'seq' => $seq, 'queueDay' => $day,
                'source' => 'Walk-in', 'status' => 'Waiting', 'requestStatus'=>'Pending', 'createdAt' => now()->toIso8601String(),
                'checkedInAt' => now()->toIso8601String(), 'assignedAdminId' => null, 'assignedAdminName' => null,
                'calledAt' => null, 'servingAt' => null, 'completedAt' => null, 'recallCount' => 0, 'shared' => true];
            $queue['assignmentKey']='queue:'.$queue['id'];
            $queue['artaSnapshot']=\App\Support\ArtaSnapshot::forService($data['serviceKey']);
            $queue['documentOutputSnapshot']=\App\Support\DocumentOutput::forService($data['serviceKey']);
            $queue['requirementsSnapshot']=\App\Support\ServiceRequirements::snapshot($data['serviceKey'],'walkin');
            $queue['receivedAt']=$queue['createdAt'];
            DB::table('queues')->insert(\App\Support\QueueData::index($queue) + \App\Support\QueueNumber::queueDayColumns($day) + [
                'id' => $queue['id'], 'queue_number' => $queue['number'], 'prefix' => $prefix, 'seq' => $seq,
                'visitor_type' => $data['visitorType'], 'service_label_text' => $data['serviceLabel'],
                'visitor_name' => null, 'id_number' => null, 'contact' => null,
                'source' => 'Walk-in', 'status' => 'Waiting', 'portal_payload' => \App\Support\QueueData::write($queue),
            ]);

            return ['queue' => $queue, 'existing' => false];
        });
        $queue = $result['queue'];
        if($assisted)\App\Support\SystemAudit::record($actor,'Queue','Assisted walk-in identity checked',$queue['visitId']);
        $token=$assisted?null:\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['purpose'=>'visit','visitId'=>$queue['visitId'],'expires'=>time()+3600,'session'=>\App\Support\VisitorAccess::sessionId($request)]));
        $internalPickup=(bool)$request->attributes->get('document_pickup');
        $ticketEmailStatus='not-sent';
        if(!$assisted&&!$internalPickup){
            try{$ticketEmailStatus=\App\Support\VisitTicketEmail::queueWalkIn($queue);}
            catch(\Throwable $e){report($e);$ticketEmailStatus='unavailable';}
        }
        if($ticketEmailStatus==='queued'&&config('mail.default')==='smtp'&&config('mail.mailers.smtp.username')&&config('mail.mailers.smtp.password')){
            try{\App\Jobs\DeliverAppointmentNotifications::dispatch();}catch(\Throwable $e){report($e);}
            try{$ticketEmailStatus=\App\Support\VisitTicketEmail::status('walkin-ticket',$queue['visitId']);}catch(\Throwable $e){report($e);}
        }
        if(!$assisted&&!$internalPickup){$queue['processingDeadline']=app(\App\Http\Controllers\PersonnelAssignmentController::class)->applicantProcessingDeadline('queue',$queue['id']);$queue=\App\Support\ApplicantResponse::queue($queue);}
        return response()->json(['queue' => $queue, 'existing' => $result['existing']]+($assisted?[]:['visitToken'=>$token,'ticketEmailStatus'=>$ticketEmailStatus]), $result['existing'] ? 200 : 201);
    }

    public function index(Request $request)
    {
        $actor=StaffAuth::user($request, 'ADMIN');\App\Support\QueueDayClosure::run();
        return response()->json(['queues' => DB::table('queues')->whereNotNull('portal_payload')->orderBy('created_at')->get()
            ->map(fn ($row) => \App\Support\QueueData::forStaff(\App\Support\QueueData::read($row->portal_payload),$actor,true)), 'lifecycleIntegration' => (bool) config('services.appointment_lifecycle_integration', false)]);
    }

    public function visit(Request $request,string $visitId)
    {
        \App\Support\QueueDayClosure::run();
        $compact = preg_replace('/[^A-Z0-9]/', '', strtoupper($visitId));
        $candidates = [strtoupper($visitId)];
        if (preg_match('/^VIS[A-Z0-9]{8}$/', $compact)) {
            $suffix = substr($compact, 3);
            $candidates[] = 'VIS-'.$suffix;
            $candidates[] = 'VIS-'.substr($suffix,0,4).'-'.substr($suffix,4);
        }
        $row = DB::table('queues')->orderByDesc('created_at')->orderByDesc('id')->whereIn(\Illuminate\Support\Facades\Schema::hasColumn('queues','visit_id')?'visit_id':'portal_payload->visitId', $candidates)->first();
        // Verified Visit History can carry the persisted queue ID when resolving
        // an older or aliased Visit ID. Resolve that linked queue, then apply the
        // same ownership check below before returning any visit details.
        if (!$row) $row = DB::table('queues')->where('id', $visitId)->first();
        abort_unless($row, 404, 'Visit not found.');
        $queue=\App\Support\QueueData::read($row->portal_payload);
        \App\Support\VisitorAccess::ownsQueue($request,$queue);
        $queue=\App\Support\FeedbackEligibility::visitorRecord($row,$queue);
        if (empty($queue['completedAt']) && !empty($row->completed_at)) $queue['completedAt']=\Illuminate\Support\Carbon::parse($row->completed_at,'UTC')->toIso8601String();
        $appointment=!empty($queue['appointmentId'])?DB::table('shared_appointments')->where('id',$queue['appointmentId'])->first():null;
        if($appointment){$a=AppointmentController::present($appointment);$queue['appointmentProgress']=array_intersect_key($a,array_flip(['createdAt','scheduledConfirmedAt']));$queue['followUpTask']=$a['followUpTask']??null;$queue['followUpTasks']=$a['followUpTasks']??(empty($a['followUpTask'])?[]:[$a['followUpTask']]);$queue['appointment']=$a;}
        $originalRow = !empty($queue['pickupOfVisitId']) ? DB::table('queues')->where('visit_id', $queue['pickupOfVisitId'])->first() : $row;
        if ($originalRow && $originalRow->portal_payload) {
            $original = \App\Support\QueueData::read($originalRow->portal_payload);
            $linked = empty($queue['pickupOfVisitId']) || (($original['pickupQueueId'] ?? null) === $row->id && strtolower(trim($original['email'] ?? '')) === strtolower(trim($queue['email'] ?? '')));
            if ($linked && (!empty($original['pickupStatus']) || !empty($queue['pickupOfVisitId']))) {
                $pickupRow = !empty($original['pickupQueueId']) ? DB::table('queues')->where('id', $original['pickupQueueId'])->first() : null;
                $pickup = $pickupRow && $pickupRow->portal_payload ? \App\Support\QueueData::read($pickupRow->portal_payload) : null;
                if ($pickup && (($pickup['pickupOfVisitId'] ?? null) !== ($original['visitId'] ?? null) || strtolower(trim($pickup['email'] ?? '')) !== strtolower(trim($original['email'] ?? '')))) $pickup = null;
                $project = static function ($data, $record) {
                    $progress = array_intersect_key($data, array_flip(['visitId','createdAt','checkedInAt','calledAt','servingAt','completedAt']));
                    $progress['status'] = $record->status ?? ($data['status'] ?? null);
                    if (empty($progress['completedAt']) && !empty($record->completed_at)) $progress['completedAt'] = \Illuminate\Support\Carbon::parse($record->completed_at,'UTC')->toIso8601String();
                    return $progress;
                };
                $queue['pickupProgress'] = ['original'=>$project($original,$originalRow),'documentStatus'=>$original['pickupStatus'] ?? null,'pickup'=>$pickup ? $project($pickup,$pickupRow) : null];
            }
        }
        $queue['transactionStatus']=\App\Support\TransactionStatus::label($queue['requestStatus']??null);
        if(!$request->bearerToken()){
            $queue['processingDeadline']=app(\App\Http\Controllers\PersonnelAssignmentController::class)->applicantProcessingDeadline('queue',$row->id);
            $queue=\App\Support\ApplicantResponse::queue($queue);
        }
        return response()->json(['queue' => $queue]);
    }

    public function checkRequirement(Request $request, string $id)
    {
        $actor = StaffAuth::user($request, 'ADMIN');
        \App\Support\QueueDayClosure::run();
        $data = $request->validate([
            'serviceKey' => 'required|string|max:50',
            'requirement' => 'required|string|max:200',
            'checked' => 'required|boolean',
            'identityCheck' => 'nullable|string|max:500',
            'physicalReceipt' => 'sometimes|boolean',
        ]);
        $queue = DB::transaction(function () use ($id, $actor, $data, $request) {
            $row = DB::table('queues')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->portal_payload, 404, 'Queue entry not found.');
            abort_unless($row->status === 'Serving', 409, 'Requirements can only be checked while serving this visit.');
            abort_unless($row->assigned_admin_id === $actor->id, 403, 'Only the Admin serving this visit can check its requirements.');
            $queue = \App\Support\QueueData::read($row->portal_payload);
            abort_if(\App\Support\QueueData::forStaff($queue, $actor,true)['restricted'] ?? false, 403, 'Confidential access required to check these requirements.');
            abort_unless(($queue['serviceKey'] ?? '') === $data['serviceKey'], 409, 'The visit service changed. Refresh the checklist.');
            if(!empty($queue['pickupTransactionId'])) {
                abort_unless(in_array($data['requirement'],['Identity verified','Document claimed'],true),422,'Invalid pickup requirement.');
                $field=$data['requirement']==='Identity verified'?'pickupIdentityVerified':'pickupClaimed';$previous=(bool)($queue[$field]??false);$checked=(bool)$data['checked'];
                if($field==='pickupIdentityVerified'&&!$checked)abort_if(!empty($queue['pickupClaimed']),409,'The identity check cannot be removed after the document is claimed.');
                if($field==='pickupClaimed'&&$previous&&!$checked)abort(409,'A recorded release cannot be unchecked.');
                if($field==='pickupClaimed'&&$checked&&!$previous){
                    abort_unless(!empty($queue['pickupIdentityVerified']),409,'Check the visitor’s identity first.');
                    $identity=trim($data['identityCheck']??'');abort_unless(in_array($identity,['Student ID checked','Government-issued ID checked','Authorized representative ID and authorization checked'],true),422,'Select the ID checked.');
                    $recordRow=DB::table('shared_transactions')->where('id',$queue['pickupTransactionId'])->lockForUpdate()->first();abort_unless($recordRow,404,'Original record not found.');
                    $record=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($recordRow->payload),true);
                    abort_unless(($record['pickupStatus']??'')==='Ready',409,'This document is not ready for pickup.');
                    abort_if(($record['requestStatus']??null)==='Declined',409,'Document preparation and release are not available for a disapproved service request.');
                    abort_unless(\App\Support\DocumentOutput::allowsPhysical(\App\Support\DocumentOutput::of($record)),409,'This service does not provide a physical copy.');
                    $originalRow=DB::table('queues')->where('id',$recordRow->queue_id)->lockForUpdate()->first();abort_unless($originalRow,409,'Original visit not found.');
                    $original=\App\Support\QueueData::read($originalRow->portal_payload);$wasFeedbackEligible=\App\Support\FeedbackRequestNotification::capture($originalRow);abort_unless(($original['pickupQueueId']??'')===$id,409,'This pickup is no longer active.');
                    abort_if(in_array($record['digitalDeliveryStatus']??'',['Queued','Processing','Uncertain','Sent'],true),409,'The soft-copy delivery must be resolved before recording release.');
                    abort_if(!empty($record['documentReleasedAt'])||!empty($original['documentReleasedAt']),409,'This document has already been released or its release record needs review.');
                    if(config('services.appointment_lifecycle_integration',false)){
                        abort_if(in_array($record['digitalDeliveryStatus']??'',['Queued','Processing','Uncertain','Sent'],true),409,'The soft-copy delivery is queued, sent or needs review.');
                        abort_if(!empty($record['caseStatus'])&&!in_array($record['caseStatus'],['Resolved','Closed'],true),409,'Resolve the concern before completing this request.');
                        PickupController::transitionPhysical($actor,$recordRow,$record,$original,'Completed');
                        $queue['requestStatus']=$record['requestStatus'];$queue['requestStatusReason']=$record['requestStatusReason']??'';
                    }else{$record['requestStatus']='Released';$record['requestStatusRevision']=(int)($record['requestStatusRevision']??0)+1;$original['requestStatus']='Released';unset($original['requestStatusReason']);}
                    $at=now()->toIso8601String();$record['documentReleasedAt']=$original['documentReleasedAt']=$at;$record['documentReleasedBy']=$original['documentReleasedBy']=$actor->id;$record['serviceFulfilledAt']??=$at;$original['serviceFulfilledAt']??=$record['serviceFulfilledAt'];$record['transactionCompletedAt']??=$at;$original['transactionCompletedAt']??=$record['transactionCompletedAt'];$queue['documentReleasedAt']=$at;$queue['documentReleasedBy']=$actor->id;
                    $record['pickupStatus']='Claimed';$record['pickupUpdatedAt']=now()->toIso8601String();$record['pickupClaimedBy']=$actor->full_name;$record['pickupIdentityCheck']=$identity;
                    DB::table('shared_transactions')->where('id',$recordRow->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);
                    $original['pickupStatus']='Claimed';DB::table('queues')->where('id',$originalRow->id)->update(['portal_payload'=>\App\Support\QueueData::write($original)]);\App\Support\FeedbackRequestNotification::reevaluate((string)$originalRow->id,$wasFeedbackEligible);$queue['pickupIdentityCheck']=$identity;$queue['pickupStatus']='Claimed';
                    DB::table('notification_outbox')->where('visit_id',$original['visitId'])->where('kind','document-ready')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
                }
                if($previous!==$checked){$queue[$field]=$checked;DB::table('queues')->where('id',$id)->update(['portal_payload'=>\App\Support\QueueData::write($queue)]);\App\Support\SystemAudit::record($actor,'Queue',$field==='pickupClaimed'?'Recorded document release':'Pickup identity check updated',$queue['visitId'],[['field'=>$data['requirement'],'from'=>$previous?'Checked':'Unchecked','to'=>$checked?'Checked':'Unchecked']]);}
                request()->attributes->set('system_audit_recorded',true);return $queue;
            }
            if(config('services.appointment_lifecycle_integration',false)){
                $key=$queue['assignmentKey']??(!empty($queue['appointmentId'])?'appointment:'.$queue['appointmentId']:'queue:'.$id);
                if(\App\Support\ServicePrivacy::confidential($queue['serviceKey']??''))abort_unless(\App\Support\CaseAccess::openQueueSession($queue)||\App\Support\CaseAccess::canEdit($actor,\App\Support\CaseAccess::queueCaseId($queue)),403,'Assigned Admin and active confidential access are required.');
            }
            $service = DB::table('service_catalog')->where('key', $queue['serviceKey'])->first();
            $requirements = \App\Support\QueueData::requirementLabels($queue, json_decode($service->payload ?? '{}', true) ?? []);
            abort_unless(in_array($data['requirement'], $requirements, true), 422, 'This requirement is no longer listed for this service. Refresh the checklist.');
            $checks = $queue['requirementChecks'] ?? [];
            $index = null;
            foreach ($checks as $i => $check) {
                if (($check['serviceKey'] ?? '') === $data['serviceKey'] && ($check['requirement'] ?? '') === $data['requirement']) {$index = $i; break;}
            }
            $previous = $index === null ? false : (bool) $checks[$index]['checked'];
            $checked = (bool) $data['checked'];
            $receipt=!empty($data['physicalReceipt'])&&$data['requirement']!==\App\Support\QueueData::PAYMENT_REQUIREMENT&&empty($index===null?null:($checks[$index]['physicalReceivedAt']??null));
            $missingTransition=config('services.appointment_lifecycle_integration',false)&&!$checked&&($queue['requestStatus']??null)!=='Awaiting Compliance';
            if ($previous !== $checked || $receipt || ($index===null&&!$checked) || $missingTransition) {
                $entry = $index===null?['serviceKey'=>$data['serviceKey'],'requirement'=>$data['requirement']]:$checks[$index];
                if($previous!==$checked){$entry['checked']=$checked;$entry['checkedAt']=now()->toIso8601String();$entry['checkedBy']=$actor->id;}
                else $entry['checked']=$checked;
                if($receipt){$entry['physicalReceivedAt']=now()->toIso8601String();$entry['physicalReceivedBy']=$actor->id;}
                // The first tick of the payment check is the payment receipt time used to start processing timing.
                if($data['requirement']===\App\Support\QueueData::PAYMENT_REQUIREMENT&&$checked&&empty($entry['paymentReceivedAt'])){$entry['paymentReceivedAt']=now()->toIso8601String();$entry['paymentReceivedBy']=$actor->id;}
                if ($index === null) $checks[] = $entry; else $checks[$index] = $entry;
                $queue['requirementChecks'] = array_values($checks);
                $queue['requirementsHistory'][]=['requirement'=>$data['requirement'],'checked'=>$checked,'physicalReceipt'=>$receipt,'at'=>now()->toIso8601String(),'by'=>$actor->id];
                if(config('services.appointment_lifecycle_integration',false)){$complete=\App\Support\QueueData::requirements($queue)['ready'];if($complete!==($queue['requirementsVerification']['complete']??false)){$queue['requirementsVerification']=['complete'=>$complete,'verifiedAt'=>now()->toIso8601String(),'verifiedBy'=>$actor->id];$queue['requirementsVerificationHistory'][]=$queue['requirementsVerification'];}}
                if(config('services.appointment_lifecycle_integration',false)){
                    $old=$queue['requestStatus']??null;$next=!$checked?'Awaiting Compliance':((!empty($entry['physicalReceivedAt'])||$data['requirement']===\App\Support\QueueData::PAYMENT_REQUIREMENT)&&\App\Support\QueueData::requirements($queue)['ready']&&in_array($old,['Awaiting Compliance','Pending'],true)?'Under Review':null);
                    if($next!==null){
                        abort_unless($old!==null,409,'The previous transaction status is unknown and needs review.');
                        $appointment=!empty($queue['appointmentId'])?DB::table('shared_appointments')->where('id',$queue['appointmentId'])->lockForUpdate()->first():null;
                        if($appointment){$a=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($appointment->payload),true);abort_unless(($a['assignmentKey']??$key)===$key&&($a['requestStatus']??null)===$old,409,'The appointment request status changed.');}
                        $record=DB::table('shared_transactions')->where('queue_id',$id)->lockForUpdate()->first();
                        if($record){$t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===$old,409,'The service record changed.');}
                        $reference=str_starts_with($key,'appointment:')?($a['requestReference']??$a['code']??$queue['visitId']):$queue['visitId'];$reason=$checked?'Physical requirements received for review.':'Missing requirement: '.$data['requirement'];
                        \App\Support\TransactionLifecycleService::change($key,$reference,$old,$next,$actor,$reason);
                        if($old!==$next){$history=['from'=>$old,'to'=>$next,'by'=>$actor->full_name,'at'=>now()->toIso8601String(),'reason'=>$reason];$queue['requestStatus']=$next;$queue['requestStatusReason']=$reason;$queue['requestStatusHistory'][]=$history;
                            if($appointment){$a['requestStatus']=$next;$a['requestStatusReason']=$reason;$a['requestStatusHistory'][]=$history;DB::table('shared_appointments')->where('id',$appointment->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($a)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);}
                            if($record){$t['requestStatus']=$next;$t['requestStatusReason']=$reason;$t['requestStatusRevision']=(int)($t['requestStatusRevision']??0)+1;$t['requestStatusHistory'][]=$history;DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}
                        }
                    }
                    $record=DB::table('shared_transactions')->where('queue_id',$id)->lockForUpdate()->first();
                    if($record){$t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===($queue['requestStatus']??null),409,'The service record changed.');$t['requirementChecks']=$queue['requirementChecks'];$t['requirementsHistory']=$queue['requirementsHistory'];$t['requirementsVerification']=array_merge(\App\Support\QueueData::requirements($queue),$queue['requirementsVerification']??[]);if(isset($queue['requirementsVerificationHistory']))$t['requirementsVerificationHistory']=$queue['requirementsVerificationHistory'];DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}
                }
                DB::table('queues')->where('id', $id)->update(['portal_payload' => \App\Support\QueueData::write($queue)]);
                if (\Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments', 'receipt_evidence_payload') && \Illuminate\Support\Facades\Schema::hasColumn('personnel_assignments', 'receipt_evidence_revision')) {
                    app(PersonnelAssignmentController::class)->transactionTiming($request, 'queue', $id, true);
                }
                \App\Support\SystemAudit::record($actor, 'Queue', 'Requirement checklist updated', $queue['visitId'], [['field' => $data['requirement'], 'from' => $previous ? 'Checked' : 'Unchecked', 'to' => $checked ? 'Checked' : 'Unchecked']]);
                if($receipt)\App\Support\SystemAudit::record($actor,'Queue','Physical requirement received',$queue['visitId'],[['field'=>'Requirement','from'=>'','to'=>$data['requirement']]]);
            }
            request()->attributes->set('system_audit_recorded', true);
            return $queue;
        });
        return response()->json(['queue' => \App\Support\QueueData::forStaff($queue, $actor,true)]);
    }

    public function update(Request $request, string $id)
    {
        $actor = StaffAuth::user($request, 'ADMIN');\App\Support\QueueDayClosure::run();
        $data = $request->validate([
            'status' => ['required', 'in:Waiting,Called,Serving,Completed,Skipped,Cancelled'],
            'serviceKey' => ['sometimes', 'string', 'min:1', 'max:50'],
            'serviceLabel' => ['sometimes', 'string', 'max:150'],
            'calledAt' => ['sometimes', 'nullable', 'date'], 'servingAt' => ['sometimes', 'nullable', 'date'],
            'completedAt' => ['sometimes', 'nullable', 'date'], 'recalledAt' => ['sometimes', 'nullable', 'date'],
            'transferredAt' => ['sometimes', 'nullable', 'date'], 'recallCount' => ['sometimes', 'integer', 'min:0'],
            'transferReason' => ['sometimes','string','min:5','max:500'], 'transferType'=>['sometimes','in:correction,same_transaction,different_service,unclassified'], 'transferRevision'=>['sometimes','integer','min:0'],
            'closureReason' => ['sometimes', 'string', 'min:5', 'max:500'],
            'documentPreparation' => ['sometimes', 'boolean'],
            'scope' => ['sometimes', 'in:queue,transaction'],
            'serviceOutcome' => ['sometimes', 'in:Awaiting Requirements,Awaiting Compliance,Under Review,In Progress,Approved,Ready for Release,For Release,Completed,Disapproved,Declined'],
            'outcomeReason' => ['nullable', 'string', 'max:1000'],
            // A disapproval needs the immediate supervisor's written approval (IRR Rule VII §4), as on the service-record route.
            'supervisorId' => ['required_if:serviceOutcome,Disapproved,Declined', 'string', 'max:80'],
            'supervisorApprovalReference' => ['required_if:serviceOutcome,Disapproved,Declined', 'string', 'min:8', 'max:500'],
            'fulfillmentConfirmed' => ['sometimes', 'boolean'],
        ]);
        if(in_array($data['status'],['Called','Serving']))\App\Support\Availability::requireOpen();
        $queue = DB::transaction(function () use ($id, $data, $actor) {
            DB::table('staff_users')->where('id',$actor->id)->lockForUpdate()->first();
            $row = DB::table('queues')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->portal_payload, 404, 'Queue entry not found.');
            abort_if($row->assigned_admin_id && $row->assigned_admin_id !== $actor->id && in_array($row->status, ['Called', 'Serving']), 409, 'Another Admin is handling this visit.');
            $queue = array_replace(\App\Support\QueueData::read($row->portal_payload), $data);
            unset($queue['scope'],$queue['transferReason'],$queue['transferType']);
            abort_if(isset($data['scope'])&&$data['status']!=='Cancelled',422,'Cancellation scope requires a cancelled queue entry.');
            $transitions=['Unfinished'=>['Waiting','Cancelled'],'Waiting'=>['Waiting','Called','Cancelled'],'Called'=>['Called','Serving','Waiting','Skipped','Cancelled'],'Serving'=>['Serving','Completed','Waiting','Cancelled'],'Skipped'=>['Skipped','Waiting','Called','Cancelled'],'Completed'=>['Completed'],'Cancelled'=>['Cancelled']];
            if($row->status==='Called'&&$data['status']==='Waiting')abort_unless(isset($data['serviceKey']),409,'Choose a service to transfer this called visit.');
            abort_unless(in_array($data['status'],$transitions[$row->status]??[]),409,'This queue transition is not allowed.');
            $stored=\App\Support\QueueData::read($row->portal_payload);
            $wasFeedbackEligible=\App\Support\FeedbackEligibility::eligible($stored,$row->status,(string)$id);
            if(array_key_exists('transferredAt',$stored))$queue['transferredAt']=$stored['transferredAt'];else unset($queue['transferredAt']);
            if(array_key_exists('transferRevision',$stored))$queue['transferRevision']=$stored['transferRevision'];else unset($queue['transferRevision']);
            if(isset($data['serviceOutcome'])){
                abort_unless(config('services.appointment_lifecycle_integration',false),503,'Service outcomes are not available yet.');
                abort_unless(in_array($data['status'],['Serving','Completed'],true),422,'A service outcome requires an active service session.');
                abort_if(!empty($stored['pickupTransactionId']),409,'Update the original service request instead.');
            }
            unset($queue['serviceOutcome'],$queue['outcomeReason'],$queue['fulfillmentConfirmed'],$queue['supervisorId'],$queue['supervisorApprovalReference']);
            abort_if($row->status==='Unfinished'&&$data['status']==='Waiting'&&($stored['returnPlan']??null)==='walkin',409,'Use Return visitor to add this visit to the walk-in queue.');
            abort_if(!empty($data['documentPreparation'])&&($data['status']!=='Completed'||!empty($stored['pickupTransactionId'])),422,'Document preparation can only be set when completing the original visit.');
            if($row->status==='Unfinished'&&!empty($stored['appointmentId'])){
                $appointment=DB::table('shared_appointments')->where('id',$stored['appointmentId'])->first();
                abort_if($appointment&&in_array($appointment->status,['Requested','Booked']),409,'Another visit is already being arranged. Use the appointment to schedule or check in this visitor.');
            }
            if(\App\Support\ServicePrivacy::confidential($stored['serviceKey']??''))abort_unless(\App\Support\CaseAccess::canHandleQueue($actor,$stored),403,'An assigned confidential case is required.');
            if(!empty($stored['transactionId'])&&\App\Support\ServicePrivacy::confidential($stored['serviceKey']??'')&&!\App\Support\CaseAccess::activeQueue($stored))abort_unless(\App\Support\CaseAccess::canView($actor,$stored['transactionId']),403,'Confidential case assignment is required.');
            if(in_array($row->status,['Completed','Cancelled'])){
                if(isset($data['serviceOutcome'])){$expected=match($data['serviceOutcome']){'Awaiting Requirements'=>'Awaiting Compliance','Ready for Release'=>'For Release','Disapproved'=>'Declined',default=>$data['serviceOutcome']};abort_unless(($stored['requestStatus']??null)===$expected,409,'The completed session cannot be changed.');}
                abort_if(($data['scope']??'queue')==='transaction',409,'Cancel the service request from its active record.');
                abort_if(isset($data['serviceKey'])&&$data['serviceKey']!==($stored['serviceKey']??null),409,'An ended visit cannot change service.');
                request()->attributes->set('system_audit_recorded',true);
                return $stored;
            }
            if(isset($data['serviceKey'])&&\App\Support\ServicePrivacy::confidential($stored['serviceKey']??''))abort_unless(\App\Support\ServicePrivacy::confidential($data['serviceKey']),409,'Transfer confidential visits to a confidential service so their history remains protected.');
            $isTransfer=isset($data['serviceKey'])&&$data['serviceKey']!==($stored['serviceKey']??null);
            if($isTransfer){
                abort_if(!empty($stored['pickupTransactionId']),409,'Transfer the original service request instead of a pickup visit.');
                abort_if(isset($data['serviceOutcome']),422,'Record service outcomes separately from a transfer.');
                abort_unless(isset($data['transferRevision'])&&(int)$data['transferRevision']===(int)($stored['transferRevision']??0),409,'The service changed. Refresh before transferring.');
                abort_unless(mb_strlen(trim($data['transferReason']??''))>=5,422,'Enter the reason for the transfer.');
                if(config('services.appointment_lifecycle_integration',false)){
                    $key=$stored['assignmentKey']??(!empty($stored['appointmentId'])?'appointment:'.$stored['appointmentId']:'queue:'.$row->id);
                    $life=DB::table('transaction_lifecycles')->where('assignment_key',$key)->lockForUpdate()->first();
                    if($life){abort_unless(isset($stored['requestStatus'])&&$life->status===$stored['requestStatus'],409,'Transaction status needs review before transfer.');abort_if(in_array($life->status,['Completed','Released','Resolved','Declined','Cancelled'],true),409,'The service transaction is already closed.');}
                }
            }elseif(isset($data['serviceKey'])&&$data['status']==='Waiting'&&$row->status==='Waiting'){
                request()->attributes->set('system_audit_recorded',true);return $stored;
            }
            if(in_array($data['status'],['Called','Serving']))\App\Support\VisitFlow::requireCounter($actor,$id);
            if($row->status==='Unfinished'&&$data['status']==='Waiting'){
                \App\Support\Availability::requireOpen();
                $queue['checkedInAt']=now()->toIso8601String();
                $queue['recoveryHistory'][]=['previousStatus'=>$stored['previousStatus']??'Unfinished','recoveredAt'=>now()->toIso8601String(),'adminName'=>$actor->full_name];
                foreach(['calledAt','servingAt','completedAt'] as $field)$stored[$field]=null;
                if(!empty($queue['appointmentId']))DB::table('shared_appointments')->where('id',$queue['appointmentId'])->update(['status'=>'Checked-in','updated_at'=>now()]);
            }
            if(in_array($row->status,['Skipped','Unfinished'])&&$data['status']==='Waiting')$queue['queueEnteredAt']=now()->toIso8601String();
            if($data['status']==='Skipped')$queue['skippedAt']=now()->toIso8601String();
            foreach(['calledAt','servingAt','completedAt'] as $field)$queue[$field]=$stored[$field]??null;
            if($data['status']==='Waiting'&&isset($data['serviceKey'])){
                $step=$stored;
                \App\Support\VisitFlow::archiveStep($step,$actor,$isTransfer?'Transferred':'Returned to queue');
                $queue['serviceHistory']=$step['serviceHistory'];

                if(($queue['source']??'')!=='Appointment')\App\Support\VisitFlow::closeLog($queue,'Transferred');
                foreach(['calledAt','servingAt','completedAt'] as $field)$queue[$field]=null;
                $queue['queueEnteredAt']=now()->toIso8601String();
                if($isTransfer)$queue['transferredAt']=now()->toIso8601String();
            }
            if($isTransfer){
                if($data['status']!=='Waiting'){$step=$stored;\App\Support\VisitFlow::archiveStep($step,$actor,'Transferred');$queue['serviceHistory']=$step['serviceHistory'];}
                $queue['artaSnapshot']=\App\Support\ArtaSnapshot::forService($data['serviceKey']);
                $queue['documentOutputSnapshot']=\App\Support\DocumentOutput::forService($data['serviceKey']);
                $visitType=$stored['requirementsSnapshot']['visitType']??(!empty($stored['appointmentId'])?'appointment':'walkin');
                $queue['requirementsSnapshot']=\App\Support\ServiceRequirements::snapshot($data['serviceKey'],$visitType);
                $queue['transferRevision']=(int)($stored['transferRevision']??0)+1;
                $event=['at'=>now()->toIso8601String(),'by'=>$actor->full_name,'actorId'=>$actor->id,'reason'=>trim($data['transferReason']),'type'=>$data['transferType']??'unclassified','periodPolicy'=>'requires_policy_confirmation','statusReviewRequired'=>!isset($stored['requestStatus']),'fromService'=>$stored['serviceKey']??null,'fromSnapshot'=>$stored['artaSnapshot']??null,'toService'=>$data['serviceKey'],'toSnapshot'=>$queue['artaSnapshot'],'previousRequirementsVerification'=>$stored['requirementsVerification']??null];
                $event['fromRequirementsSnapshot']=$stored['requirementsSnapshot']??null;$event['toRequirementsSnapshot']=$queue['requirementsSnapshot'];$queue['transferredAt']=$event['at'];
                $queue['artaTransferHistory'][]=$event;unset($queue['requirementsVerification']);
            }
            if($data['status']==='Called'&&$row->status!=='Called')$queue['calledAt']=now()->toIso8601String();
            if(isset($data['recallCount'])&&$data['recallCount']>($stored['recallCount']??0)&&$data['status']==='Called'){$queue['recallCount']=($stored['recallCount']??0)+1;$queue['recalledAt']=now()->toIso8601String();}
            if($isTransfer){
                $sameHistory=static function($left,$right){if(!is_array($left)||!is_array($right))return false;foreach(array_merge($left,$right) as $item)if(!is_array($item))return false;$fields=array_flip(['at','fromService','toService','fromSnapshot','toSnapshot']);return array_map(static fn($item)=>array_intersect_key($item,$fields),$left)==array_map(static fn($item)=>array_intersect_key($item,$fields),$right);};
                $appointmentIds=array_filter([$queue['appointmentId']??null,str_starts_with($stored['assignmentKey']??'','appointment:')?substr($stored['assignmentKey'],12):null]);
                foreach(array_unique($appointmentIds) as $appointmentId){$appointment=DB::table('shared_appointments')->where('id',$appointmentId)->lockForUpdate()->first();
                if($appointment){$a=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($appointment->payload),true);abort_unless($appointment->service_key===($stored['serviceKey']??null)&&($a['assignmentKey']??$stored['assignmentKey']??null)===($stored['assignmentKey']??$a['assignmentKey']??null),409,'The linked appointment needs review before transfer.');if(array_key_exists('artaSnapshot',$a))abort_unless($a['artaSnapshot']===($stored['artaSnapshot']??null),409,'The appointment configuration needs review.');if(isset($a['receivedAt'],$stored['receivedAt']))abort_unless($a['receivedAt']===$stored['receivedAt'],409,'The original receipt time needs review.');abort_unless($sameHistory($a['artaTransferHistory']??[],$stored['artaTransferHistory']??[]),409,'The appointment transfer history needs review.');if(config('services.appointment_lifecycle_integration',false)&&isset($a['requestStatus'],$stored['requestStatus']))abort_unless($a['requestStatus']===$stored['requestStatus'],409,'The appointment transaction status needs review.');$appointmentEvent=$event;$appointmentEvent['previousRequirementsVerification']=$a['requirementsVerification']??null;$a['originalService']??=$a['service'];$a['serviceKey']=$data['serviceKey'];$a['serviceHistory']=$queue['serviceHistory']??[];$a['artaSnapshot']=$queue['artaSnapshot']??null;$a['documentOutputSnapshot']=$queue['documentOutputSnapshot']??null;$a['requirementsSnapshot']=$queue['requirementsSnapshot'];$a['artaTransferHistory'][]=$appointmentEvent;$a['transferRevision']=$queue['transferRevision'];unset($a['requirementsVerification']);
                $a['service']=DB::table('service_catalog')->where('key',$data['serviceKey'])->value('label')??$a['service'];
                DB::table('shared_appointments')->where('id',$appointment->id)->update(['service_key'=>$data['serviceKey'],'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($a)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);}}
            }
            if(isset($data['serviceKey'])&&\Illuminate\Support\Facades\Schema::hasTable('service_catalog')){$service=DB::table('service_catalog')->where('key',$data['serviceKey'])->first();abort_unless($service,422,'Unknown service.');$queue['serviceLabel']=$service->label;}
            if($isTransfer){
                $record=DB::table('shared_transactions')->where('queue_id',$row->id)->lockForUpdate()->first();
                if($record){$t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);$key=$stored['assignmentKey']??(!empty($stored['appointmentId'])?'appointment:'.$stored['appointmentId']:'queue:'.$row->id);abort_unless(($t['assignmentKey']??$key)===$key&&($t['service']??null)===($stored['serviceKey']??null),409,'The linked service record needs review before transfer.');if(array_key_exists('artaSnapshot',$t))abort_unless($t['artaSnapshot']===($stored['artaSnapshot']??null),409,'The service configuration history needs review.');if(isset($t['receivedAt'],$stored['receivedAt']))abort_unless($t['receivedAt']===$stored['receivedAt'],409,'The original receipt time needs review.');abort_unless($sameHistory($t['artaTransferHistory']??[],$stored['artaTransferHistory']??[]),409,'The service record transfer history needs review.');if(!empty($t['serviceHistory']))abort_unless($t['serviceHistory']===($stored['serviceHistory']??[]),409,'The service history needs review.');if(isset($t['requestStatus'],$stored['requestStatus']))abort_unless($t['requestStatus']===$stored['requestStatus'],409,'The linked transaction status needs review.');$recordEvent=$event;$recordEvent['previousRequirementsVerification']=$t['requirementsVerification']??null;$t['artaTransferHistory'][]=$recordEvent;$t['service']=$data['serviceKey'];$t['artaSnapshot']=$queue['artaSnapshot'];$t['documentOutputSnapshot']=$queue['documentOutputSnapshot']??null;$t['requirementsSnapshot']=$queue['requirementsSnapshot'];$t['transferRevision']=$queue['transferRevision'];$t['serviceHistory']=$queue['serviceHistory']??[];unset($t['requirementsVerification']);DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}
            }
            if($data['status']==='Cancelled'){
                $scope=$data['scope']??'queue';
                if($scope==='transaction'){
                    abort_if(!empty($stored['pickupTransactionId']),409,'Cancel the original service request instead.');
                    if(\App\Support\ServicePrivacy::confidential($stored['serviceKey']??''))abort_unless(\App\Support\CaseAccess::canEdit($actor,\App\Support\CaseAccess::queueCaseId($stored)),403,'Assigned Admin and active confidential access are required.');
                    $known=$stored['requestStatus']??null;abort_if(in_array($known,['Completed','Released','Resolved','Declined','Cancelled'],true),409,'This service request is already closed.');
                    $key=$stored['assignmentKey']??(!empty($stored['appointmentId'])?'appointment:'.$stored['appointmentId']:'queue:'.$row->id);$reference=$stored['visitId']??$row->id;
                    if(str_starts_with($key,'appointment:')&&!empty($stored['appointmentId'])){$ar=DB::table('shared_appointments')->where('id',$stored['appointmentId'])->first();if($ar){$ap=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($ar->payload),true);$reference=$ap['requestReference']??$ap['code']??$reference;}}
                    if(config('services.appointment_lifecycle_integration',false))\App\Support\TransactionLifecycleService::change($key,$reference,$known,'Cancelled',$actor,$data['closureReason']??null);
                    $queue['requestStatus']='Cancelled';$queue['requestStatusReason']=$data['closureReason']??'';
                    $queue['requestStatusHistory'][]=['from'=>$known,'to'=>'Cancelled','by'=>$actor->full_name,'at'=>now()->toIso8601String(),'reason'=>$queue['requestStatusReason']];
                    if(!config('services.appointment_lifecycle_integration',false))\App\Support\SystemAudit::record($actor,'Transactions','Transaction cancelled',$reference,[['field'=>'Status','from'=>$known,'to'=>'Cancelled'],['field'=>'Reason','from'=>'','to'=>$queue['requestStatusReason']]]);
                    $record=DB::table('shared_transactions')->where('queue_id',$row->id)->lockForUpdate()->first();if($record){$t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===$known,409,'The service record changed. Refresh and try again.');$t['requestStatus']='Cancelled';$t['requestStatusReason']=$queue['requestStatusReason'];$t['requestStatusRevision']=(int)($t['requestStatusRevision']??0)+1;$t['requestStatusHistory'][]=end($queue['requestStatusHistory']);DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}
                }
                $queue['cancelledAt']=now()->toIso8601String();$queue['cancelledBy']='Admin';$queue['cancelledByName']=$actor->full_name;
                if(\Illuminate\Support\Facades\Schema::hasTable('notification_outbox'))DB::table('notification_outbox')->where('visit_id',$queue['visitId'])->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
                $this->cancelLinkedAppointment($queue,$scope,$actor,$known??null);
            }
            if(\App\Support\ServicePrivacy::confidential($queue['serviceKey']??'')&&!\App\Support\CaseAccess::activeQueue($stored))abort_unless(\App\Support\CaseAccess::canHandleQueue($actor,$queue),403,'An assigned confidential case is required.');
            if ($data['status']==='Called' && $queue['source']==='Appointment' && !empty($queue['scheduledAt'])) abort_if(\Carbon\CarbonImmutable::parse($queue['scheduledAt'])->isFuture(),409,'This appointment is scheduled for a later time.');
            if (in_array($row->status,['Completed','Cancelled']) && $data['status']!==$row->status) abort(409,'This visit has already ended.');
            if ($data['status']==='Serving' && !in_array($row->status,['Called','Serving'])) abort(409,'Call the visitor before beginning service.');
            if ($data['status']==='Completed' && !in_array($row->status,['Serving','Completed'])) abort(409,'Begin service before completing this visit.');
            if ($data['status']==='Completed') {
                $requirements=\App\Support\QueueData::requirements($queue);
                abort_unless($requirements['ready'],409,'Complete the requirements checklist before completing this visit ('.$requirements['checked'].' of '.$requirements['required'].' checked).');
            }
            if ($data['status']==='Serving' && $row->status!=='Serving') $queue['servingAt']=now()->toIso8601String();
            if ($data['status']==='Completed' && $row->status!=='Completed') $queue['completedAt']=now()->toIso8601String();
            \App\Support\ServiceOutcome::save($queue,$actor,isset($data['serviceOutcome'])?['status'=>$data['serviceOutcome'],'reason'=>$data['outcomeReason']??null,'fulfillmentConfirmed'=>$data['fulfillmentConfirmed']??false,'supervisorId'=>$data['supervisorId']??null,'supervisorApprovalReference'=>$data['supervisorApprovalReference']??null]:null,(string)$row->status);
            $queue['assignedAdminId'] = $actor->id;
            $queue['assignedAdminName'] = $actor->full_name;
            DB::table('queues')->where('id', $id)->update([
                'status' => $queue['status'], 'assigned_admin_id' => $actor->id, 'assigned_admin_name' => $actor->full_name,
                'service_label_text' => $queue['serviceLabel'], 'portal_payload' => \App\Support\QueueData::write($queue),
                'called_at' => empty($queue['calledAt']) ? null : date('Y-m-d H:i:s', strtotime($queue['calledAt'])),
                'serving_at' => empty($queue['servingAt']) ? null : date('Y-m-d H:i:s', strtotime($queue['servingAt'])),
                'completed_at' => empty($queue['completedAt']) ? null : date('Y-m-d H:i:s', strtotime($queue['completedAt'])),
            ]);
            $changes=[];
            if(!empty($data['closureReason']))$changes[]=['field'=>'Reason not served','from'=>'','to'=>$data['closureReason']];
            if($stored['status']!==$queue['status'])$changes[]=['field'=>'Queue status','from'=>$stored['status'],'to'=>$queue['status']];
            if(($stored['serviceKey']??null)!==($queue['serviceKey']??null)){
                $changes[]=['field'=>'Service','from'=>$stored['serviceLabel']??'','to'=>$queue['serviceLabel']];
                $changes[]=['field'=>'Transfer type','from'=>'','to'=>$event['type']];$changes[]=['field'=>'Processing period','from'=>'','to'=>'Policy confirmation required'];
                $snapshotLabel=static fn($a)=>$a?($a['classification'].' / '.(\App\Support\ArtaDuration::format(\App\Support\ArtaDuration::normalize($a['processingDuration']??null,$a['processingTime']??null,$a['processingUnit']??null)??[])?:'Processing time unavailable')):'ARTA Configuration Pending';
                $changes[]=['field'=>'ARTA configuration','from'=>$snapshotLabel($stored['artaSnapshot']??null),'to'=>$snapshotLabel($queue['artaSnapshot']??null)];
            }
            if(($stored['recallCount']??0)!==($queue['recallCount']??0))$changes[]=['field'=>'Recall count','from'=>(string)($stored['recallCount']??0),'to'=>(string)$queue['recallCount']];
            if($changes){
                $action=isset($data['serviceKey'])&&($stored['serviceKey']??null)!==$queue['serviceKey']?'Visit transferred':(($stored['recallCount']??0)!==($queue['recallCount']??0)?'Visitor recalled':match($queue['status']){'Called'=>'Visitor called','Serving'=>'Service started','Completed'=>'Visit completed','Skipped'=>'Visitor skipped','Cancelled'=>'Visit cancelled',default=>'Visitor returned to waiting'});
                if($queue['status']==='Serving')$changes[]=['field'=>'Visitor log','from'=>'','to'=>'Time In recorded'];
                if($queue['status']==='Completed')$changes[]=['field'=>'Records','from'=>'','to'=>'Time Out and completed transaction recorded'];
                \App\Support\SystemAudit::record($actor,'Queue',$action,$queue['visitId'],$changes);
                if($queue['status']==='Completed' && $stored['status']!=='Completed') {
                    \App\Support\SystemAudit::record($actor,'Feedback','Visit ready for feedback',$queue['visitId']);
                }
            }
            $isFeedbackEligible=\App\Support\FeedbackEligibility::eligible($queue,$queue['status'],(string)$id);
            \App\Support\FeedbackRequestNotification::sync((object)['id'=>$id,'status'=>$queue['status']],$queue,$isFeedbackEligible&&!$wasFeedbackEligible);
            request()->attributes->set('system_audit_recorded',true);
            return $queue;
        });
        return response()->json(['queue' => \App\Support\QueueData::forStaff($queue,$actor,true)]);
    }

    public function cancel(Request $request,string $visitId)
    {
        $data=$request->validate(['scope'=>'sometimes|in:queue,transaction','reason'=>'nullable|string|max:500']);
        \App\Support\QueueDayClosure::run();
        $queue = DB::transaction(function () use ($visitId,$request,$data) {
            $row = DB::table('queues')->where(\Illuminate\Support\Facades\Schema::hasColumn('queues','visit_id')?'visit_id':'portal_payload->visitId', $visitId)->lockForUpdate()->first();
            abort_unless($row, 404, 'Visit not found.');
            \App\Support\VisitorAccess::ownsQueue($request,\App\Support\QueueData::read($row->portal_payload));
            abort_unless(in_array($row->status, ['Waiting', 'Called', 'Skipped']), 409, 'This visit can no longer be cancelled.');
            $queue = \App\Support\QueueData::read($row->portal_payload);
            $scope=$data['scope']??'queue';
            if($scope==='transaction'){
                abort_if(!empty($queue['pickupTransactionId']),409,'Cancel the original service request instead.');
                $known=$queue['requestStatus']??null;abort_if(in_array($known,['Completed','Released','Resolved','Declined','Cancelled'],true),409,'This service request is already closed.');
                $key=$queue['assignmentKey']??(!empty($queue['appointmentId'])?'appointment:'.$queue['appointmentId']:'queue:'.$row->id);$reference=$queue['visitId']??$row->id;
                if(str_starts_with($key,'appointment:')&&!empty($queue['appointmentId'])){$ar=DB::table('shared_appointments')->where('id',$queue['appointmentId'])->first();if($ar){$ap=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($ar->payload),true);$reference=$ap['requestReference']??$ap['code']??$reference;}}
                if(config('services.appointment_lifecycle_integration',false))\App\Support\TransactionLifecycleService::change($key,$reference,$known,'Cancelled',(object)['id'=>null,'full_name'=>'Visitor'],$data['reason']??null);
                $queue['requestStatus']='Cancelled';$queue['requestStatusReason']=trim($data['reason']??'');
                $queue['requestStatusHistory'][]=['from'=>$known,'to'=>'Cancelled','by'=>'Visitor','at'=>now()->toIso8601String(),'reason'=>$queue['requestStatusReason']];
                if(!config('services.appointment_lifecycle_integration',false))\App\Support\SystemAudit::record(null,'Transactions','Transaction cancelled',$reference,[['field'=>'Status','from'=>$known,'to'=>'Cancelled'],['field'=>'Reason','from'=>'','to'=>$queue['requestStatusReason']]]);
                $record=DB::table('shared_transactions')->where('queue_id',$row->id)->lockForUpdate()->first();if($record){$t=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->payload),true);abort_unless(($t['assignmentKey']??$key)===$key&&($t['requestStatus']??null)===$known,409,'The service record changed. Refresh and try again.');$t['requestStatus']='Cancelled';$t['requestStatusReason']=$queue['requestStatusReason'];$t['requestStatusRevision']=(int)($t['requestStatusRevision']??0)+1;$t['requestStatusHistory'][]=end($queue['requestStatusHistory']);DB::table('shared_transactions')->where('id',$record->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($t)),'updated_at'=>now()]);}
            }
            $queue['status']='Cancelled';$queue['cancelledBy']='Visitor';$queue['cancelledAt']=now()->toIso8601String();
            if (\Illuminate\Support\Facades\Schema::hasTable('notification_outbox')) {
                DB::table('notification_outbox')->where(\Illuminate\Support\Facades\Schema::hasColumn('queues','visit_id')?'visit_id':'portal_payload->visitId',$queue['visitId'])->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'cancelled','updated_at'=>now()]);
            }
            $this->cancelLinkedAppointment($queue,$scope,null,$known??null);
            DB::table('queues')->where('id', $row->id)->update(['status' => 'Cancelled', 'portal_payload' => \App\Support\QueueData::write($queue)]);
            \App\Support\SystemAudit::record(null,'Queue','Visit cancelled',$queue['visitId']);
            return $queue;
        });
        return response()->json(['queue' => \App\Support\ApplicantResponse::queue($queue)]);
    }

    public function followUp(Request $request, string $id)
    {
        $actor=StaffAuth::user($request,'ADMIN');
        $d=$request->validate(['reason'=>'required|string|min:5|max:500','returnMode'=>'sometimes|in:walkin,appointment']);
        $result=DB::transaction(function()use($request,$id,$actor,$d){
            $row=DB::table('queues')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
            abort_unless(in_array($row->status,['Waiting','Called','Serving','Skipped','Unfinished']),409,'This visit has already ended.');
            abort_if($row->assigned_admin_id&&$row->assigned_admin_id!==$actor->id&&in_array($row->status,['Called','Serving']),409,'Another Admin is handling this visit.');
            $q=\App\Support\QueueData::read($row->portal_payload);
            if(\App\Support\ServicePrivacy::confidential($q['serviceKey']))abort_unless(\App\Support\CaseAccess::canHandleQueue($actor,$q),403,'An assigned confidential case is required.');
            if($row->status!=='Unfinished')\App\Support\VisitFlow::archiveStep($q,$actor,'Another visit requested');
            \App\Support\VisitFlow::closeLog($q,'Another visit requested');
            $q['status']='Unfinished';$q['unfinishedAt']=now()->toIso8601String();$q['followUpReason']=$d['reason'];
            $appointment=DB::table('shared_appointments')->where('visit_id',$q['visitId'])->lockForUpdate()->first();
            abort_if($row->status==='Unfinished'&&$appointment&&in_array($appointment->status,['Requested','Booked'])&&($d['returnMode']??'appointment')!=='walkin',409,'Another visit is already arranged. Update its appointment instead.');
            if(($d['returnMode']??'appointment')==='walkin'){
                $q['returnPlan']='walkin';
                if($appointment){
                    $a=AppointmentController::present($appointment);unset($a['ticketHtml']);
                    $a['scheduleHistory'][]=['date'=>$appointment->date,'time'=>$appointment->time,'status'=>$row->status,'changedAt'=>now()->toIso8601String(),'changedBy'=>$actor->full_name];
                    $a['returnPlan']='walkin';$a['rescheduleRequested']=false;$a['rescheduleReason']=$d['reason'];
                    DB::table('shared_appointments')->where('id',$appointment->id)->update(['status'=>'Unfinished','date'=>null,'time'=>null,'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($a)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);
                }
                DB::table('queues')->where('id',$id)->update(['status'=>'Unfinished','portal_payload'=>\App\Support\QueueData::write($q)]);
                DB::table('notification_outbox')->where('visit_id',$q['visitId'])->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'superseded','updated_at'=>now()]);
                \App\Support\SystemAudit::record($actor,'Queue','Return as walk-in arranged',$q['visitId']);
                return ['queue'=>\App\Support\QueueData::forStaff($q,$actor,true)];
            }
            $q['returnPlan']='appointment';
            $a=$appointment?AppointmentController::present($appointment):[
                'id'=>'A'.bin2hex(random_bytes(8)),'code'=>'APT-'.strtoupper(bin2hex(random_bytes(4))),
                'visitId'=>$q['visitId'],'type'=>$q['visitorType'],'name'=>$q['name'],'email'=>$q['email'],'contact'=>$q['contact'],
                'serviceKey'=>$q['serviceKey'],'service'=>$q['serviceLabel'],'idNumber'=>$q['idNumber']??'',
                'idType'=>$q['idType']??'','guestClass'=>$q['guestClass']??'',
                'isSenior'=>$q['isSenior']??false,'isPWD'=>$q['isPWD']??false,'attachments'=>[],
                'createdAt'=>now()->toIso8601String(),'shared'=>true,
            ];
            if(!$appointment){$a['requestReference']=$q['pickupOfVisitId']??$q['visitId'];$a['assignmentKey']=$q['assignmentKey']??('queue:'.$q['id']);$a['artaSnapshot']=$q['artaSnapshot']??null;$a['documentOutputSnapshot']=$q['documentOutputSnapshot']??null;$a['receivedAt']=$q['receivedAt']??$q['createdAt'];if(array_key_exists('requestStatus',$q))$a['requestStatus']=$q['requestStatus'];if(array_key_exists('requestStatusReason',$q))$a['requestStatusReason']=$q['requestStatusReason'];}
            if(array_key_exists('requirementsSnapshot',$q))$a['requirementsSnapshot']=$q['requirementsSnapshot'];
            if(!empty($q['pickupTransactionId'])){$a['pickupTransactionId']=$q['pickupTransactionId'];$a['pickupOfVisitId']=$q['pickupOfVisitId'];}
            $a['scheduleHistory'][]=['date'=>$appointment->date??null,'time'=>$appointment->time??null,'status'=>$row->status,'changedAt'=>now()->toIso8601String(),'changedBy'=>$actor->full_name];
            $a['serviceHistory']=$q['serviceHistory']??[];$a['artaTransferHistory']=$q['artaTransferHistory']??[];$a['transferRevision']=$q['transferRevision']??0;$a['rescheduleRequested']=true;$a['rescheduleReason']=$d['reason'];
            unset($a['returnPlan']);
            DB::table('shared_appointments')->updateOrInsert(['id'=>$a['id']],['visit_id'=>$q['visitId'],'email'=>\App\Support\EmailIndex::key($a['email']),'service_key'=>$q['serviceKey'],'status'=>'Requested','date'=>null,'time'=>null,'queue_id'=>$id,'revision'=>($appointment->revision??0)+1,'payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($a)),'created_at'=>$appointment->created_at??now(),'updated_at'=>now()]);
            if(!$appointment){
                $case=DB::table('confidential_cases')->where('id','queue:'.$id)->first();
                if($case&&$case->assigned_admin_id)DB::table('confidential_cases')->insertOrIgnore(['id'=>'appointment:'.$a['id'],'code'=>$q['visitId'],'assigned_admin_id'=>$case->assigned_admin_id,'created_at'=>now(),'updated_at'=>now()]);
            }
            $q['appointmentId']=$a['id'];
            DB::table('queues')->where('id',$id)->update(['status'=>'Unfinished','portal_payload'=>\App\Support\QueueData::write($q)]);
            DB::table('notification_outbox')->where('visit_id',$q['visitId'])->where('kind','!=','service-disapproved')->whereIn('status',['pending','paused','failed'])->update(['status'=>'superseded','updated_at'=>now()]);
            \App\Support\SystemAudit::record($actor,'Queue','Another visit arranged; awaiting schedule',$q['visitId']);
            $appointmentRow=DB::table('shared_appointments')->where('id',$a['id'])->first();$presented=AppointmentController::present($appointmentRow);
            if(!\App\Support\CaseAccess::canViewAppointment($actor,$appointmentRow))$presented=array_intersect_key($presented,array_flip(['id','visitId','code','service','serviceKey','status','date','time','revision','shared','createdAt']))+['name'=>'Restricted record','type'=>'','attachments'=>[],'restricted'=>true];
            return ['queue'=>\App\Support\QueueData::forStaff($q,$actor,true),'appointment'=>$presented];
        });
        return response()->json($result);
    }

    public function returnWalkIn(Request $request,string $id)
    {
        $actor=StaffAuth::user($request,'ADMIN');
        \App\Support\QueueDayClosure::run();
        $queue=DB::transaction(function()use($id,$actor){
            DB::table('office_calendar')->where('id',1)->lockForUpdate()->first();
            $row=DB::table('queues')->where('id',$id)->lockForUpdate()->first();abort_unless($row&&$row->portal_payload,404,'Visit not found.');
            $q=\App\Support\QueueData::read($row->portal_payload);
            abort_unless($row->status==='Unfinished'&&($q['returnPlan']??null)==='walkin',409,'This visit is not waiting to return as a walk-in.');
            abort_unless(\App\Support\CaseAccess::canHandleQueue($actor,$q),403,'An assigned confidential case is required.');
            if(!empty($q['appointmentId'])){
                $appointment=DB::table('shared_appointments')->where('id',$q['appointmentId'])->lockForUpdate()->first();
                abort_unless($appointment&&$appointment->status==='Unfinished',409,'Review the linked appointment before returning this visitor as a walk-in.');
            }
            $email=strtolower(trim($q['email']??''));$active=$this->activeWalkIn($email);
            abort_if($active&&$active['id']!==$id,409,'This visitor already has an active walk-in visit.');
            \App\Support\Availability::requireOpen();$capacity=\App\Support\WalkInCapacity::status($id);abort_unless($capacity['accepting'],409,$capacity['message']);
            $day=\App\Support\QueueNumber::today();
            // A same-day returning walk-in already holds a place; only count it once.
            \App\Support\DailyCapacity::requireWalkInSpace($day,$id);
            ['prefix'=>$prefix,'seq'=>$seq,'number'=>$number]=\App\Support\QueueNumber::issue('Walk-in',$day);
            if(!empty($q['number']))$q['previousNumbers'][]=['number'=>$q['number'],'day'=>$q['queueDay']??null,'replacedAt'=>now()->toIso8601String()];
            $q['number']=$number;$q['prefix']=$prefix;$q['seq']=$seq;$q['queueDay']=$day;
            $q['source']='Walk-in';$q['status']='Waiting';$q['checkedInAt']=now()->toIso8601String();$q['queueEnteredAt']=$q['checkedInAt'];
            $q['recoveryHistory'][]=['previousStatus'=>'Unfinished','recoveredAt'=>$q['checkedInAt'],'adminName'=>$actor->full_name];
            foreach(['calledAt','servingAt','completedAt','scheduledAt','assignedAdminId','assignedAdminName'] as $field)$q[$field]=null;
            $q['returnPlan']=null;
            if(!empty($q['appointmentId'])&&isset($appointment)&&$appointment)DB::table('shared_appointments')->where('id',$appointment->id)->update(['status'=>'Checked-in','revision'=>$appointment->revision+1,'updated_at'=>now()]);
            DB::table('queues')->where('id',$id)->update(\App\Support\QueueNumber::queueDayColumns($day)+['status'=>'Waiting','queue_number'=>$q['number'],'prefix'=>$prefix,'seq'=>$seq,'source'=>'Walk-in','assigned_admin_id'=>null,'assigned_admin_name'=>null,'called_at'=>null,'serving_at'=>null,'completed_at'=>null,'portal_payload'=>\App\Support\QueueData::write($q)]);
            \App\Support\SystemAudit::record($actor,'Queue','Returning walk-in joined the queue',$q['visitId']);
            return \App\Support\QueueData::forStaff($q,$actor,true);
        });
        return response()->json(['queue'=>$queue]);
    }
}
