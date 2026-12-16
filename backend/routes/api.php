<?php

use App\Http\Controllers\StaffLoginController;
use App\Http\Controllers\AdminManagementController;
use App\Http\Controllers\QueueController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\VisitorHistoryController;
use App\Http\Controllers\ConfidentialAccessController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\SharedFlowController;
use App\Http\Controllers\AcademicYearController;
use App\Http\Controllers\AnnouncementController;
Route::get('/announcements',[AnnouncementController::class,'publicIndex'])->middleware('throttle:60,1,public-announcements');
Route::get('/announcements/{id}/image',[AnnouncementController::class,'publicImage'])->whereUuid('id')->middleware('throttle:60,1,public-announcement-image');
Route::get('/admin/announcements',[AnnouncementController::class,'index'])->middleware('throttle:60,1,announcement-list');
Route::post('/admin/announcements',[AnnouncementController::class,'store'])->middleware('throttle:20,1,announcement-write');
Route::put('/admin/announcements/{id}',[AnnouncementController::class,'update'])->whereUuid('id')->middleware('throttle:20,1,announcement-write');
Route::post('/admin/announcements/{id}/action',[AnnouncementController::class,'action'])->whereUuid('id')->middleware('throttle:20,1,announcement-action');
Route::get('/admin/announcements/{id}/image',[AnnouncementController::class,'managementImage'])->whereUuid('id')->middleware('throttle:60,1,announcement-image');
Route::get('/realtime/config',[\App\Http\Controllers\RealtimeController::class,'config'])->middleware('throttle:60,1,realtime-config');
Route::get('/realtime/changes',[\App\Http\Controllers\RealtimeController::class,'changes'])->middleware('throttle:20,1,realtime-changes');
Route::post('/realtime/auth',[\App\Http\Controllers\RealtimeController::class,'auth'])->middleware('throttle:60,1,realtime-auth');
Route::post('/import-browser',[\App\Http\Controllers\LegacyImportController::class,'store'])->middleware('throttle:5,1,api-route-1');
Route::get('/public-queue',[SharedFlowController::class,'publicQueue'])->middleware('throttle:120,1,api-route-2');
Route::get('/settings',[SharedFlowController::class,'settings']);
Route::get('/attention',[\App\Http\Controllers\AttentionController::class,'index'])->middleware('throttle:60,1,attention');
Route::get('/reports',[SharedFlowController::class,'reports'])->middleware('throttle:30,1,api-route-3');
Route::post('/report-data',[\App\Http\Controllers\ReportDataController::class,'snapshot'])->middleware('throttle:30,1,report-output');
Route::get('/academic-years',[AcademicYearController::class,'index'])->middleware('throttle:60,1,academic-year-read');
Route::post('/academic-years',[AcademicYearController::class,'store'])->middleware('throttle:20,1,academic-year-write');
Route::put('/academic-years/{id}',[AcademicYearController::class,'update'])->middleware('throttle:20,1,academic-year-write');
Route::delete('/academic-years/{id}',[AcademicYearController::class,'destroy'])->middleware('throttle:10,1,academic-year-write');
Route::get('/backup',[\App\Http\Controllers\BackupController::class,'export'])->middleware('throttle:5,1,api-route-4');
Route::post('/backup/preview',[\App\Http\Controllers\BackupController::class,'preview'])->middleware('throttle:5,1');
Route::post('/backup/restore',[\App\Http\Controllers\BackupController::class,'restore'])->middleware('throttle:5,1');
Route::put('/settings',[SharedFlowController::class,'saveSettings'])->middleware('throttle:20,1,api-route-5');
Route::put('/settings/citizens-charter',[SharedFlowController::class,'saveCitizensCharter'])->middleware('throttle:20,1,citizens-charter-settings');
Route::get('/chats',[SharedFlowController::class,'chats'])->middleware('throttle:120,1,api-route-6');
Route::post('/chats',[SharedFlowController::class,'createChat'])->middleware('throttle:10,1,api-route-7');
Route::post('/chats/resume',[SharedFlowController::class,'resumeChat'])->middleware('throttle:10,1');
Route::get('/chats/{id}',[SharedFlowController::class,'chat'])->middleware('throttle:120,1,api-route-8');
Route::post('/chats/{id}/messages',[SharedFlowController::class,'message'])->middleware('throttle:30,1,api-route-9');
Route::post('/chats/{id}/read',[SharedFlowController::class,'readChat'])->middleware('throttle:120,1,api-route-10');
Route::patch('/chats/{id}',[SharedFlowController::class,'manageChat'])->middleware('throttle:30,1,api-route-11');
Route::delete('/chats/{id}',[SharedFlowController::class,'deleteChat'])->middleware('throttle:10,1,api-route-12');
Route::post('/queue/{id}/feedback',[SharedFlowController::class,'feedback'])->middleware('throttle:10,1,api-route-13');
Route::post('/feedback-link',[SharedFlowController::class,'feedbackLink'])->middleware('throttle:20,1,feedback-link');
Route::get('/service-evaluations',[SharedFlowController::class,'evaluationSummary'])->middleware('throttle:60,1,service-evaluations');
Route::get('/services', [AppointmentController::class,'services']);
Route::get('/arta-readiness',[\App\Http\Controllers\ArtaReadinessController::class,'index'])->middleware('throttle:60,1,arta-readiness');
Route::get('/arta-authorities/immediate-supervisors', [AdminManagementController::class,'immediateSupervisors'])->middleware('throttle:30,1,arta-authority-list');
Route::put('/services/{key}/arta', [\App\Http\Controllers\ArtaServiceController::class,'update']);
Route::get('/services/{key}', [AppointmentController::class,'serviceDetails']);
Route::put('/services/{key}', [AppointmentController::class,'saveService']);
Route::delete('/services/{key}', [AppointmentController::class,'deleteService']);
Route::get('/personnel-assignments', [\App\Http\Controllers\PersonnelAssignmentController::class,'index']);
Route::get('/arta-monitor', [\App\Http\Controllers\PersonnelAssignmentController::class,'monitorIndex'])->middleware('throttle:60,1,arta-monitor');
Route::get('/arta-dashboard', [\App\Http\Controllers\PersonnelAssignmentController::class,'dashboard'])->middleware('throttle:60,1,arta-dashboard');
Route::post('/arta-report', [\App\Http\Controllers\PersonnelAssignmentController::class,'dashboard'])->middleware('throttle:30,1,arta-report');
Route::get('/arta-delays/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'delayHistory'])->middleware('throttle:60,1,arta-delay-read');
Route::post('/arta-delays/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'recordDelay'])->middleware('throttle:30,1,arta-delay-write');
Route::get('/arta-suspensions/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'suspensionHistory'])->middleware('throttle:60,1,arta-suspension-read');
Route::post('/arta-suspensions/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'recordSuspension'])->middleware('throttle:10,1,arta-suspension-write');
Route::get('/arta-extensions/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'extensionHistory'])->middleware('throttle:60,1,arta-extension-read');
Route::post('/arta-extensions/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'requestExtension'])->middleware('throttle:30,1,arta-extension-write');
Route::post('/arta-extensions/{kind}/{id}/decision', [\App\Http\Controllers\PersonnelAssignmentController::class,'decideExtension'])->middleware('throttle:30,1,arta-extension-decision');
Route::post('/arta-extensions/{kind}/{id}/notice', [\App\Http\Controllers\PersonnelAssignmentController::class,'queueExtensionNotice'])->middleware('throttle:30,1,arta-extension-notice');
Route::post('/arta-extensions/{kind}/{id}/notice-evidence', [\App\Http\Controllers\PersonnelAssignmentController::class,'confirmExtensionNotice'])->middleware('throttle:30,1,arta-extension-evidence');
Route::post('/arta-extensions/{kind}/{id}/resolve-notice', [\App\Http\Controllers\PersonnelAssignmentController::class,'resolveExtensionNotice'])->middleware('throttle:30,1,arta-extension-resolution');
Route::post('/personnel-assignments/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'assign']);
Route::post('/personnel-assignments/{kind}/{id}/forward', [\App\Http\Controllers\PersonnelAssignmentController::class,'forward'])->whereIn('kind',['appointment','queue','transaction'])->middleware('throttle:30,1,assignment-forward');
Route::post('/personnel-assignments/{kind}/{id}/take-over', [\App\Http\Controllers\PersonnelAssignmentController::class,'takeOver'])->whereIn('kind',['appointment','queue','transaction'])->middleware('throttle:30,1,assignment-take-over');
Route::get('/personnel-assignments/{kind}/{id}/timing', [\App\Http\Controllers\PersonnelAssignmentController::class,'transactionTiming'])->middleware('throttle:60,1,arta-timing');
Route::get('/deadline-corrections/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'deadlineCorrectionInfo']);
Route::post('/deadline-corrections/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'reportDeadlineCorrection'])->middleware('throttle:30,1,arta-correction-report');
Route::post('/deadline-corrections/{kind}/{id}/decision', [\App\Http\Controllers\PersonnelAssignmentController::class,'decideDeadlineCorrection'])->middleware('throttle:30,1,arta-correction-decision');
Route::get('/receipt-evidence/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'evidence'])->middleware('throttle:60,1,receipt-evidence-read');
Route::post('/receipt-evidence/{kind}/{id}', [\App\Http\Controllers\PersonnelAssignmentController::class,'recordEvidence'])->middleware('throttle:30,1,receipt-evidence-write');
Route::post('/receipt-evidence/{kind}/{id}/reconcile', [\App\Http\Controllers\PersonnelAssignmentController::class,'reconcileEvidence'])->middleware('throttle:30,1,receipt-evidence-reconcile');
Route::get('/service-records', [\App\Http\Controllers\ServiceRecordController::class,'index']);
Route::post('/service-records/{id}/arta-evidence', [\App\Http\Controllers\ServiceRecordController::class,'recordArtaEvidence'])->middleware('throttle:30,1,arta-evidence');
Route::patch('/service-records/{id}/request-status', [\App\Http\Controllers\ServiceRecordController::class,'requestStatusUpdate'])->middleware('throttle:30,1,service-request-status');
Route::patch('/service-records/{id}', [\App\Http\Controllers\ServiceRecordController::class,'update'])->middleware('throttle:30,1,api-route-14');
Route::patch('/service-records/{id}/pickup', [\App\Http\Controllers\PickupController::class,'status'])->middleware('throttle:30,1,pickup-status');
Route::post('/service-records/{id}/issuance', [\App\Http\Controllers\PickupController::class,'issue'])->middleware('throttle:30,1,document-issuance');
Route::post('/service-records/{id}/issuance-reconciliation', [\App\Http\Controllers\PickupController::class,'reconcileIssuance'])->middleware('throttle:20,1,document-issuance-reconciliation');
Route::post('/service-records/{id}/digital-document', [\App\Http\Controllers\PickupController::class,'sendDigital'])->middleware('throttle:10,1,digital-document');
Route::post('/service-records/{id}/digital-reconciliation', [\App\Http\Controllers\PickupController::class,'reconcileDigital'])->middleware('throttle:10,1,digital-reconciliation');
Route::post('/visits/{visitId}/pickup', [\App\Http\Controllers\PickupController::class,'join'])->middleware('throttle:10,1,pickup-join');
Route::patch('/visits/{visitId}/delivery', [\App\Http\Controllers\PickupController::class,'preference'])->middleware('throttle:10,1,delivery-preference');
Route::get('/appointment-offices', [AppointmentController::class,'offices']);
Route::get('/appointment-slots', [AppointmentController::class,'slots'])->middleware('throttle:60,1,appointment-slots');
Route::get('/appointments', [AppointmentController::class,'index']);
Route::post('/appointments', [AppointmentController::class,'store'])->middleware('throttle:10,1,api-route-15');
Route::post('/appointments/bulk-approve', [AppointmentController::class,'bulkApprove'])->middleware('throttle:10,1,appointment-bulk');
Route::post('/appointments/approval-preview', [AppointmentController::class,'approvalPreview'])->middleware('throttle:60,1,appointment-preview');
Route::get('/appointments/visit/{visitId}', [AppointmentController::class,'show'])->middleware('throttle:30,1,api-route-16');
Route::patch('/appointments/{id}/documents/{index}', [AppointmentController::class,'reviewDocument'])->middleware('throttle:30,1,document-review');
Route::patch('/appointments/{id}', [AppointmentController::class,'update'])->middleware('throttle:30,1,api-route-17');
Route::post('/appointments/{id}/check-in', [AppointmentController::class,'checkIn'])->middleware('throttle:20,1,api-route-18');
Route::post('/appointments/{id}/reschedule-request', [AppointmentController::class,'requestReschedule'])->middleware('throttle:10,1,reschedule-request');
Route::post('/appointments/{id}/missing-requirement', [AppointmentController::class,'markRequirementMissing'])->middleware('throttle:30,1,missing-requirement');
Route::post('/appointments/{id}/decline', [AppointmentController::class,'decline'])->middleware('throttle:20,1,appointment-decline');
Route::patch('/appointments/{id}/request-status', [AppointmentController::class,'requestStatusUpdate'])->middleware('throttle:30,1,appointment-request-status');
Route::post('/appointments/{id}/cancel', [AppointmentController::class,'cancel'])->middleware('throttle:20,1,api-route-19');
Route::get('/confidential', [ConfidentialAccessController::class,'index']);
Route::get('/confidential/notifications', [ConfidentialAccessController::class,'notifications'])->middleware('throttle:60,1,head-access-notifications');
Route::get('/confidential/approvals', [ConfidentialAccessController::class,'approvals'])->middleware('throttle:60,1,admin-access-approvals');
Route::get('/confidential/cases/{id}/status', [ConfidentialAccessController::class,'status']);
Route::get('/confidential/cases/{id}/history', [ConfidentialAccessController::class,'history']);
Route::post('/confidential/cases/{id}/viewed', [ConfidentialAccessController::class,'recordView'])->middleware('throttle:60,1,confidential-case-view');
Route::post('/confidential/cases', [ConfidentialAccessController::class,'register'])->middleware('throttle:60,1,api-route-20');
Route::patch('/confidential/cases/{id}', [ConfidentialAccessController::class,'assign']);
Route::post('/confidential/requests', [ConfidentialAccessController::class,'store'])->middleware('throttle:20,1,api-route-21');
Route::patch('/confidential/requests/{id}', [ConfidentialAccessController::class,'review']);
Route::post('/confidential/cases/{id}/unlock', [ConfidentialAccessController::class,'unlock'])->middleware('throttle:10,1,api-route-22');
Route::get('/confidential/files', [\App\Http\Controllers\ConfidentialFileAccessController::class,'catalog'])->middleware('throttle:60,1,confidential-file-list');
Route::get('/confidential/file-requests', [\App\Http\Controllers\ConfidentialFileAccessController::class,'index'])->middleware('throttle:60,1,confidential-file-requests');
Route::post('/confidential/file-requests', [\App\Http\Controllers\ConfidentialFileAccessController::class,'store'])->middleware('throttle:20,1,confidential-file-request');
Route::patch('/confidential/file-requests/{id}', [\App\Http\Controllers\ConfidentialFileAccessController::class,'review'])->middleware('throttle:30,1,confidential-file-review');
Route::delete('/confidential/file-requests/{id}', [\App\Http\Controllers\ConfidentialFileAccessController::class,'cancel'])->middleware('throttle:20,1,confidential-file-cancel');
Route::patch('/confidential/file-permissions/{id}/revoke', [\App\Http\Controllers\ConfidentialFileAccessController::class,'revoke'])->middleware('throttle:20,1,confidential-file-revoke');
Route::get('/confidential/file-permissions/{id}/content/{operation}', [\App\Http\Controllers\ConfidentialFileAccessController::class,'serve'])->middleware('throttle:60,1,confidential-file-content');

Route::post('/history/code', [VisitorHistoryController::class,'send'])->middleware('throttle:5,1,api-route-23');
Route::post('/history/verify', [VisitorHistoryController::class,'verify'])->middleware('throttle:15,1,api-route-24');

Route::get('/audit', [AuditController::class, 'index'])->middleware('throttle:120,1,api-route-25');
Route::post('/audit', [AuditController::class, 'store'])->middleware('throttle:120,1,api-route-26');
Route::get('/notifications', [NotificationController::class, 'index'])->middleware('throttle:60,1,api-route-27');
Route::post('/notifications', [NotificationController::class, 'store'])->middleware('throttle:20,1,api-route-28');
Route::post('/notifications/retry-uncertain', [NotificationController::class, 'retryUncertain'])->middleware('throttle:10,1,notification-retry');
Route::delete('/notifications', [NotificationController::class, 'cancel'])->middleware('throttle:20,1,api-route-29');
Route::post('/notifications/cancel-token', [NotificationController::class,'cancelToken'])->middleware('throttle:20,1,api-route-30');

Route::get('/calendar', [CalendarController::class, 'index']);
Route::get('/calendar/arta', [CalendarController::class, 'artaIndex']);
Route::put('/calendar/arta', [CalendarController::class, 'artaUpdate'])->middleware('throttle:30,1,arta-calendar');
Route::put('/calendar', [CalendarController::class, 'update'])->middleware('throttle:60,1,api-route-31');
Route::get('/calendar/audit', [CalendarController::class, 'audit'])->middleware('throttle:60,1,api-route-32');

Route::post('/login', StaffLoginController::class)->middleware('throttle:60,1,staff-login-ip');
Route::get('/staff/service-confidentiality-permission', [StaffLoginController::class, 'serviceConfidentialityPermission'])->middleware('throttle:60,1,service-confidentiality-permission');
Route::get('/login/challenge',[StaffLoginController::class,'challenge'])->middleware('throttle:60,1');
Route::post('/logout',[StaffLoginController::class,'logout'])->middleware('throttle:30,1,api-route-34');
Route::get('/session',[StaffLoginController::class,'session'])->middleware('throttle:120,1,staff-session-check');
Route::post('/password', [StaffLoginController::class, 'changePassword'])->middleware('throttle:10,1,api-route-35');
Route::post('/password/confirm', [StaffLoginController::class, 'confirmPassword'])->middleware('throttle:5,1,staff-password-confirm');
Route::patch('/profile', [StaffLoginController::class, 'profile'])->middleware('throttle:10,1,api-route-36');
Route::match(['GET', 'POST'], '/admins', [AdminManagementController::class, 'handle'])->middleware('throttle:60,1,api-route-37');
Route::match(['PATCH', 'DELETE'], '/admins/{id}', [AdminManagementController::class, 'handle'])->middleware('throttle:60,1,api-route-38');
Route::post('/visits', [QueueController::class, 'create'])->middleware('throttle:20,1,api-route-39');
Route::get('/visits/active', [QueueController::class, 'activeVisit'])->middleware('throttle:120,1,api-route-40');
Route::get('/visits/{visitId}', [QueueController::class, 'visit'])->middleware('throttle:120,1,api-route-40');
Route::post('/visits/{visitId}/cancel', [QueueController::class, 'cancel'])->middleware('throttle:20,1,api-route-41');
Route::get('/queue', [QueueController::class, 'index'])->middleware('throttle:120,1,api-route-42');
Route::post('/queue/call-next', [QueueController::class,'callNext'])->middleware('throttle:30,1,api-route-43');
Route::patch('/queue/{id}/requirements', [QueueController::class,'checkRequirement'])->middleware('throttle:60,1,queue-requirements');
Route::post('/queue/{id}/follow-up', [QueueController::class,'followUp'])->middleware('throttle:20,1,queue-follow-up');
Route::post('/queue/{id}/return-walkin', [QueueController::class,'returnWalkIn'])->middleware('throttle:20,1,queue-return-walkin');
Route::patch('/queue/{id}', [QueueController::class, 'update'])->middleware('throttle:120,1,api-route-44');

Route::post('/password/reset-code', [\App\Http\Controllers\StaffPasswordResetController::class,'send'])->middleware('throttle:5,1,staff-reset-send');
Route::post('/password/verify-reset-code', [\App\Http\Controllers\StaffPasswordResetController::class,'verify'])->middleware('throttle:10,1,staff-reset-verify');
Route::post('/password/reset', [\App\Http\Controllers\StaffPasswordResetController::class,'reset'])->middleware('throttle:10,1,staff-reset-verify');

Route::get('/public-feedback',[SharedFlowController::class,'publicFeedback'])->middleware('throttle:60,1,public-feedback');

Route::get('/walk-in-capacity',[\App\Http\Controllers\WalkInCapacityController::class,'show'])->middleware('throttle:60,1,walkin-capacity');
Route::post('/walk-in-capacity/override',[\App\Http\Controllers\WalkInCapacityController::class,'override'])->middleware('throttle:10,1,walkin-override');
Route::get('/capacity-limits',[\App\Http\Controllers\CapacityController::class,'show'])->middleware('throttle:60,1,capacity-limits-read');
Route::put('/capacity-limits',[\App\Http\Controllers\CapacityController::class,'update'])->middleware('throttle:20,1,capacity-limits-write');
Route::put('/capacity-day',[\App\Http\Controllers\CapacityController::class,'updateDay'])->middleware('throttle:30,1,capacity-day-write');
Route::put('/capacity-appointment-booking',[\App\Http\Controllers\CapacityController::class,'appointmentBooking'])->middleware('throttle:20,1,capacity-booking-write');
Route::put('/capacity-config',[\App\Http\Controllers\CapacityController::class,'updateConfig'])->middleware('throttle:20,1,capacity-config-write');
Route::get('/appointment-dates',[\App\Http\Controllers\CapacityController::class,'appointmentDates'])->middleware('throttle:60,1,appointment-dates');

Route::post('/history/session', function(\Illuminate\Http\Request $request) {
 $data=$request->validate(['email'=>'required|email|max:120']);
 \App\Support\VisitorAccess::requireEmail($request,$data['email']);
 return response()->json(['verified'=>true]);
})->middleware('throttle:30,1,visitor-email-session');
Route::get('/feedback-required', function(\Illuminate\Http\Request $request) {
 $email=\App\Support\VisitorAccess::email($request);
 return response()->json(['pending'=>\App\Support\RequiredFeedback::pending($email)])->header('Cache-Control','no-store, private');
})->middleware('throttle:30,1,feedback-required');

Route::patch('/appointments/{id}/waitlist', [\App\Http\Controllers\VisitEnhancementController::class,'preferences'])->middleware('throttle:20,1,visit-waitlist');
Route::patch('/appointments/{id}/follow-up-task', [\App\Http\Controllers\VisitEnhancementController::class,'task'])->middleware('throttle:30,1,visit-task');

Route::get('/history', [VisitorHistoryController::class,'records'])->middleware('throttle:30,1,visitor-history-records');
Route::get('/visitor/sessions',function(\Illuminate\Http\Request $r){
    $email=\App\Support\VisitorAccess::email($r);$current=\App\Support\VisitorAccess::sessionId($r);$index='visitor-sessions:'.\App\Support\EmailIndex::key($email);
    $sessions=array_values(array_filter(\Illuminate\Support\Facades\Cache::get($index,[]),fn($s)=>$s['expires']>time()&&\Illuminate\Support\Facades\Cache::has('visitor-session:'.$s['id'])));
    return response()->json(['sessions'=>array_map(fn($s)=>$s+['current'=>$s['id']===$current],$sessions)]);
})->middleware('throttle:30,1,visitor-sessions');
Route::post('/visitor/logout',function(\Illuminate\Http\Request $r){
    \App\Support\VisitorAccess::end($r);
    return response()->json(['loggedOut'=>true])->header('Cache-Control','no-store, private');
})->middleware('throttle:30,1,visitor-logout');
Route::delete('/visitor/sessions/{id}',function(\Illuminate\Http\Request $r,string $id){
    $email=\App\Support\VisitorAccess::email($r);$index='visitor-sessions:'.\App\Support\EmailIndex::key($email);
    \Illuminate\Support\Facades\Cache::lock($index.':lock',10)->block(5,function()use($index,$id){$sessions=\Illuminate\Support\Facades\Cache::get($index,[]);abort_unless(isset($sessions[$id]),404);\Illuminate\Support\Facades\Cache::forget('visitor-session:'.$id);unset($sessions[$id]);\Illuminate\Support\Facades\Cache::put($index,$sessions,3600);});
    return response()->json(['revoked'=>true]);
})->middleware('throttle:10,1,visitor-revoke');

Route::put('/appointments/{id}/documents/{index}', [AppointmentController::class,'replaceDocument'])->middleware('throttle:10,1,document-replacement');
Route::post('/appointments/{id}/documents', [AppointmentController::class,'addDocument'])->middleware('throttle:10,1,document-upload');
Route::get('/appointments/{id}/document-history', function(\Illuminate\Http\Request $request,string $id) {
 \App\Support\StaffAuth::user($request,'ADMIN');
 $row=\Illuminate\Support\Facades\DB::table('shared_appointments')->where('id',$id)->first();abort_unless($row,404);
 (new AppointmentController)->access($request,$row);
 $a=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);
 $versions=$a['documentVersions']??[];
 if(\App\Support\ServicePrivacy::confidential($row->service_key)){
  $resolved=\App\Support\ConfidentialFileAccess::resolve('appointment',(string)$row->id,'');
  foreach($versions as $index=>$items)foreach($items as $versionIndex=>$file){
   unset($versions[$index][$versionIndex]['dataUrl']);
   $meta=$resolved?\App\Support\ConfidentialFileAccess::findFile($resolved,'version:'.$index.':'.$versionIndex):null;
   if($meta){$versions[$index][$versionIndex]['confidentialFile']=true;$versions[$index][$versionIndex]['confidentialFileId']=$meta['fileId'];}
  }
 }
 return response()->json(['versions'=>$versions])->header('Cache-Control','private, no-store');
})->middleware('throttle:30,1,document-history');

Route::get('/task-owners', function(\Illuminate\Http\Request $request) {
 \App\Support\StaffAuth::user($request,'ADMIN');
 return response()->json(['owners'=>\Illuminate\Support\Facades\DB::table('staff_users')->where('role','ADMIN')->where('is_active',true)->orderBy('full_name')->get(['id','full_name'])]);
})->middleware('throttle:60,1,task-owners');

Route::get('/system/oversight',[\App\Http\Controllers\SystemOversightController::class,'index'])->middleware('throttle:30,1,system-oversight');
Route::post('/system/health-report',[\App\Http\Controllers\SystemOversightController::class,'reportHealth'])->middleware('throttle:20,1,system-health-report');
Route::get('/backup/history',[\App\Http\Controllers\BackupController::class,'history'])->middleware('throttle:20,1,backup-history');
Route::get('/backup/files/{id}',[\App\Http\Controllers\BackupController::class,'download'])->middleware('throttle:5,1,backup-file');

Route::post('/session/activity',[\App\Http\Controllers\StaffSecurityController::class,'activity'])->middleware('throttle:10,1,staff-activity');
Route::get('/security/sessions',[\App\Http\Controllers\StaffSecurityController::class,'sessions'])->middleware('throttle:30,1,staff-sessions');
Route::delete('/security/sessions',[\App\Http\Controllers\StaffSecurityController::class,'revoke'])->middleware('throttle:10,1,staff-revoke');
Route::post('/system/test-email',[\App\Http\Controllers\StaffSecurityController::class,'testEmail'])->middleware('throttle:2,10,system-test-email');

Route::match(['GET','POST'],'/security/mfa',[\App\Http\Controllers\StaffSecurityController::class,'mfa'])->middleware('throttle:5,1,staff-mfa');
