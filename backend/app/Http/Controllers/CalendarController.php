<?php

namespace App\Http\Controllers;

use App\Support\OfficeCalendar;
use App\Support\StaffAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CalendarController extends Controller
{
    public function artaIndex(Request $request)
    {
        StaffAuth::user($request, 'SUPER_ADMIN');
        $calendar = OfficeCalendar::get();
        $years=range(now('Asia/Manila')->year-1,now('Asia/Manila')->year+3);
        $holidays=\Illuminate\Support\Facades\Schema::hasTable('philippine_national_holidays')
            ? DB::table('philippine_national_holidays')->where('active',true)->orderBy('holiday_date')->get()->map(fn($row)=>[
                'date'=>$row->holiday_date,'name'=>$row->name,'classification'=>$row->classification,
                'proclamationReference'=>$row->proclamation_reference,'sourceUrl'=>$row->source_url,'verifiedAt'=>$row->verified_at,
            ])->all() : [];
        return response()->json([
            'revision' => $calendar['artaRevision'] ?? 0,
            'versions' => $calendar['artaCalendars'] ?? [],
            'localMockMode' => \App\Support\ArtaReadiness::isLocalMockMode(),
            'nationalHolidays' => $holidays,
            'regularHolidayCoverage' => \App\Support\PhilippineHolidayCalendar::regularHolidayCoverage($years),
        ]);
    }

    public function artaUpdate(Request $request)
    {
        $actor = StaffAuth::user($request, 'SUPER_ADMIN');
        $data = $request->validate([
            'revision' => 'required|integer|min:0', 'effectiveDate' => 'required|date_format:Y-m-d',
            'editRevision' => 'nullable|integer|min:1',
            'verified' => 'required|boolean', 'weekly' => 'required|array|size:7',
            'weekly.*' => 'required|array:open,start,end', 'weekly.*.open' => 'required|boolean',
            'weekly.*.start' => 'nullable|date_format:H:i', 'weekly.*.end' => 'nullable|date_format:H:i',
            'breaks' => 'present|array|max:10', 'breaks.*' => 'required|array:start,end',
            'breaks.*.start' => 'required|date_format:H:i', 'breaks.*.end' => 'required|date_format:H:i',
            'days' => 'present|array|max:5000', 'days.*' => 'required|array:type,name,start,end,basis',
            'days.*.type' => 'required|in:holiday,closed,open,special', 'days.*.name' => 'nullable|string|max:200',
            'days.*.start' => 'nullable|date_format:H:i', 'days.*.end' => 'nullable|date_format:H:i',
            'days.*.basis' => 'required|string|min:5|max:500',
        ]);
        if (!array_is_list($data['weekly']) || !array_is_list($data['breaks'])) throw ValidationException::withMessages(['calendar'=>'Weekly days and breaks must be ordered lists.']);
        if ($data['verified'] && !array_filter($data['weekly'], fn($day)=>$day['open'])) throw ValidationException::withMessages(['weekly'=>'A verified calendar must specify at least one working day.']);
        foreach ($data['weekly'] as $day) if ($day['open'] && (empty($day['start']) || empty($day['end']) || $day['start'] >= $day['end'])) throw ValidationException::withMessages(['weekly'=>'Every working day needs valid working hours.']);
        foreach ($data['breaks'] as $break) if ($break['start'] >= $break['end']) throw ValidationException::withMessages(['breaks'=>'Break end must be after its start.']);
        foreach ($data['breaks'] as $i=>$break) foreach ($data['breaks'] as $j=>$other) if($i<$j && $break['start']<$other['end'] && $other['start']<$break['end']) throw ValidationException::withMessages(['breaks'=>'Breaks cannot overlap.']);
        foreach ($data['days'] as $date => $day) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))) throw ValidationException::withMessages(['days'=>'Invalid exception date.']);
            if (in_array($day['type'],['holiday','closed'],true) && empty(trim($day['name']??''))) throw ValidationException::withMessages(['days'=>'Holiday and closure names are required.']);
            if (in_array($day['type'],['open','special'],true) && (empty($day['start']) || empty($day['end']) || $day['start'] >= $day['end'])) throw ValidationException::withMessages(['days'=>'Working exceptions need valid hours.']);
        }
        $workingRanges=[];
        foreach ($data['weekly'] as $day) if ($day['open']) $workingRanges[]=['start'=>$day['start'],'end'=>$day['end']];
        foreach ($data['days'] as $day) if (in_array($day['type'],['open','special'],true)) $workingRanges[]=['start'=>$day['start'],'end'=>$day['end']];
        foreach ($data['breaks'] as $break) {
            $fitsWorkingHours=false;
            foreach ($workingRanges as $range) if ($range['start'] <= $break['start'] && $range['end'] >= $break['end']) { $fitsWorkingHours=true; break; }
            if (!$fitsWorkingHours) throw ValidationException::withMessages(['breaks'=>'Each break must fit within recorded working hours.']);
        }
        return DB::transaction(function () use ($data, $actor) {
            $row=DB::table('office_calendar')->where('id',1)->lockForUpdate()->first();abort_unless($row,404);
            $calendar=json_decode($row->payload,true)??[];$revision=(int)($calendar['artaRevision']??0);
            abort_unless($data['revision']===$revision,409,'The ARTA calendar changed. Reload it before saving.');
            $versions=is_array($calendar['artaCalendars']??null)?$calendar['artaCalendars']:[];
            $editIndex=null;$editing=null;
            if(isset($data['editRevision'])){
                foreach($versions as $index=>$candidate)if(is_array($candidate)&&(int)($candidate['revision']??0)===(int)$data['editRevision']){$editIndex=$index;$editing=$candidate;break;}
                abort_unless($editing,409,'The calendar version you opened is no longer available. Reload the Working Calendar and try again.');
            }
            foreach($versions as $index=>$candidate){
                if(!is_array($candidate)||($candidate['effectiveDate']??null)!==$data['effectiveDate'])continue;
                if($editIndex===$index)continue;
                $occupiedDate=\Carbon\CarbonImmutable::createFromFormat('!Y-m-d',$data['effectiveDate'],'Asia/Manila')?->format('F j, Y')??$data['effectiveDate'];
                throw ValidationException::withMessages(['effectiveDate'=>"A calendar version already applies on {$occupiedDate}. Edit that version or choose an unoccupied effective date."]);
            }
            $isRevision=$editing!==null&&$editing['effectiveDate']===$data['effectiveDate'];
            if($editing!==null&&!$isRevision&&$data['effectiveDate']<=max(array_map(fn($candidate)=>is_array($candidate)?(string)($candidate['effectiveDate']??''):'',$versions))){
                throw ValidationException::withMessages(['effectiveDate'=>'A new calendar version must take effect after the latest saved version. To correct the current version, keep its existing effective date.']);
            }
            if($isRevision){
                $canonicalize=static function($value)use(&$canonicalize){
                    if(!is_array($value))return $value;
                    if(array_is_list($value))return array_map($canonicalize,$value);
                    ksort($value);
                    foreach($value as $key=>$item)$value[$key]=$canonicalize($item);
                    return $value;
                };
                $source=\App\Support\ArtaReadiness::isLocalMockMode()?'local_mock':($data['verified']?'official':'unverified');
                $existingConfiguration=[
                    'effectiveDate'=>$editing['effectiveDate']??null,
                    'timezone'=>$editing['timezone']??null,
                    'verified'=>($editing['verified']??false)===true,
                    'verificationSource'=>$editing['verificationSource']??null,
                    'weekly'=>$editing['weekly']??[],
                    'breaks'=>$editing['breaks']??[],
                    'days'=>$editing['days']??[],
                ];
                $requestedConfiguration=[
                    'effectiveDate'=>$data['effectiveDate'],
                    'timezone'=>'Asia/Manila',
                    'verified'=>$data['verified'],
                    'verificationSource'=>$source,
                    'weekly'=>$data['weekly'],
                    'breaks'=>$data['breaks'],
                    'days'=>$data['days'],
                ];
                if($canonicalize($existingConfiguration)===$canonicalize($requestedConfiguration)){
                    return response()->json(['revision'=>$revision,'version'=>$editing,'revised'=>true,'unchanged'=>true]);
                }
            }
            $version=['revision'=>$revision+1,'effectiveDate'=>$data['effectiveDate'],'timezone'=>'Asia/Manila','verified'=>$data['verified'],'verificationSource'=>\App\Support\ArtaReadiness::isLocalMockMode()?'local_mock':($data['verified']?'official':'unverified'),'weekly'=>$data['weekly'],'breaks'=>$data['breaks'],'days'=>$data['days'],'recordedAt'=>now()->toIso8601String(),'recordedBy'=>$actor->id];
            if($isRevision){
                $history=is_array($calendar['artaCalendarRevisionHistory']??null)?$calendar['artaCalendarRevisionHistory']:[];
                $history[]=array_merge($editing,['supersededAt'=>now()->toIso8601String(),'supersededByRevision'=>$revision+1,'supersededBy'=>$actor->id]);
                $calendar['artaCalendarRevisionHistory']=$history;$versions[$editIndex]=$version;
            }else $versions[]=$version;
            usort($versions,fn($a,$b)=>strcmp((string)($a['effectiveDate']??''),(string)($b['effectiveDate']??'')));
            $calendar['artaCalendars']=$versions;$calendar['artaRevision']=$revision+1;
            DB::table('office_calendar')->where('id',1)->update(['payload'=>json_encode($calendar)]);
            \App\Support\SystemAudit::record($actor,'Settings',$isRevision?'Revised ARTA working calendar version':'Added ARTA working calendar version',$data['effectiveDate'],[
                ['field'=>'Version','from'=>$editing?'Revision '.($editing['revision']??'unknown'):'','to'=>($isRevision?'Revised':'Added').' as revision '.($revision+1)],
                ['field'=>'Verification','from'=>$editing?(($editing['verificationSource']??null)==='local_mock'?'Local testing only':(($editing['verified']??false)?'Verified':'Unverified')):'','to'=>\App\Support\ArtaReadiness::isLocalMockMode()?'Local testing only':($data['verified']?'Verified':'Unverified')],
                ['field'=>'Calendar exceptions','from'=>$editing?count($editing['days']??[]).' manually recorded exception(s)':'','to'=>count($data['days']).' manually recorded exception(s) with official basis'],
            ]);
            return response()->json(['revision'=>$calendar['artaRevision'],'version'=>$version,'revised'=>$isRevision]);
        });
    }
    public function index()
    {
        $calendar=OfficeCalendar::get();$public=$calendar;unset($public['artaCalendars'],$public['artaRevision'],$public['artaCalendarRevisionHistory']);
        // Read-only holidays and closures from the Super Admin working calendar, for display and scheduling.
        $public['workingCalendarDays']=OfficeCalendar::workingCalendarDays($calendar);
        return response()->json(['calendar' => $public, 'status' => OfficeCalendar::status(null,$calendar)]);
    }

    public function update(Request $request)
    {
        $actor = StaffAuth::user($request, 'ADMIN');
        $data = $request->validate([
            'calendar' => ['required', 'array:revision,weekly,lunch,days,officersOnDuty,officerStatuses,studentIdSlots'],
            'calendar.revision' => ['required', 'integer', 'min:0'],
            'calendar.weekly' => ['required', 'array', 'size:7'],
            'calendar.weekly.*' => ['required', 'array:open,start,end'],
            'calendar.weekly.*.open' => ['required', 'boolean'],
            'calendar.weekly.*.start' => ['required', 'date_format:H:i'],
            'calendar.weekly.*.end' => ['required', 'date_format:H:i'],
            'calendar.lunch' => ['required', 'array:enabled,start,end'],
            'calendar.lunch.enabled' => ['required', 'boolean'],
            'calendar.lunch.start' => ['required', 'date_format:H:i'],
            'calendar.lunch.end' => ['required', 'date_format:H:i'],
            'calendar.officersOnDuty' => ['sometimes', 'array', 'max:30'],
            'calendar.officersOnDuty.*' => ['required', 'string', 'max:150', 'distinct'],
            'calendar.officerStatuses' => ['sometimes', 'array', 'max:30'],
            'calendar.officerStatuses.*' => ['required', 'in:On Duty,Off Duty,On Break,Unavailable'],
            'calendar.studentIdSlots' => ['sometimes', 'nullable', 'array', 'max:48'],
            'calendar.studentIdSlots.*' => ['required', 'date_format:H:i', 'distinct'],
            'calendar.days' => ['present', 'array', 'max:5000'],
            'calendar.days.*' => ['required', 'array:type,name,start,end'],
            'calendar.days.*.type' => ['required', 'in:open,closed,holiday,special'],
            'calendar.days.*.name' => ['nullable', 'string', 'max:200'],
            'calendar.days.*.start' => ['required_if:calendar.days.*.type,special', 'date_format:H:i'],
            'calendar.days.*.end' => ['required_if:calendar.days.*.type,special', 'date_format:H:i'],
            'effects' => ['required', 'array:affected,decision'],
            'effects.affected' => ['required', 'integer', 'min:0'],
            'effects.decision' => ['required', 'in:keep,review'],
        ]);
        $calendar = $data['calendar'];
        if (isset($calendar['officerStatuses']) && (!array_is_list($calendar['officerStatuses']) || count($calendar['officerStatuses']) !== count($calendar['officersOnDuty'] ?? []))) throw ValidationException::withMessages(['calendar.officerStatuses' => 'Each admin must have an availability status.']);
        if (!array_is_list($calendar['weekly'])) throw ValidationException::withMessages(['calendar' => 'Weekly schedule must be ordered Sunday through Saturday.']);
        foreach (array_merge($calendar['weekly'], [$calendar['lunch']], array_values($calendar['days'])) as $range) {
            if (isset($range['start'], $range['end']) && $range['start'] >= $range['end']) throw ValidationException::withMessages(['calendar' => 'Closing time must be after opening time.']);
            if (in_array($range['type'] ?? '', ['closed', 'holiday']) && empty(trim($range['name'] ?? ''))) throw ValidationException::withMessages(['calendar' => 'A closure reason or holiday name is required.']);
        }
        foreach (array_keys($calendar['days']) as $date) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) throw ValidationException::withMessages(['calendar' => 'Invalid calendar date.']);
        }
        $result = DB::transaction(function () use ($calendar, $data, $actor) {
            $row = DB::table('office_calendar')->where('id', 1)->lockForUpdate()->first();
            $before = json_decode($row->payload, true);
            // Server-managed ARTA working-calendar data is never edited here; keep all of it, including its history.
            foreach (['artaCalendars','artaRevision','artaCalendarRevisionHistory'] as $key) if (array_key_exists($key,$before)) $calendar[$key]=$before[$key];
            foreach (['officersOnDuty', 'studentIdSlots'] as $key) if (!array_key_exists($key, $calendar) && array_key_exists($key, $before)) $calendar[$key] = $before[$key];
            if (!array_key_exists('officerStatuses',$calendar)) $calendar['officerStatuses'] = ($calendar['officersOnDuty'] ?? []) === ($before['officersOnDuty'] ?? []) ? ($before['officerStatuses'] ?? array_fill(0,count($calendar['officersOnDuty'] ?? []),'On Duty')) : array_fill(0,count($calendar['officersOnDuty'] ?? []),'On Duty');
            if (($calendar['studentIdSlots'] ?? null) !== ($before['studentIdSlots'] ?? null) && isset($calendar['studentIdSlots'])) {
                $future = DB::table('shared_appointments')->where('service_key','student_id')->whereIn('status',['Requested','Booked'])->whereNotNull('date')->where('date','>=',now('Asia/Manila')->toDateString())->get();
                $slotMinutes = \App\Support\IntakeCapacity::config()['appointmentSlotMinutes'] ?? 30;
                foreach ($future as $booking) if (\Carbon\CarbonImmutable::parse($booking->date.' '.$booking->time,'Asia/Manila')->isFuture() && !\App\Support\IntakeCapacity::withinStudentIdHours($calendar['studentIdSlots'], substr($booking->time,0,5), $slotMinutes)) abort(409, 'Existing student ID appointments use a time outside this list. Reschedule them before changing the available times.');
            }
            abort_unless($calendar['revision'] === $before['revision'], 409, 'Another Admin changed the calendar. Reload it and try again.');
            if(\Illuminate\Support\Facades\Schema::hasTable('shared_appointments')){
                $affected=0;$affectedRows=[];
                foreach(DB::table('shared_appointments')->whereIn('status',['Requested','Booked'])->whereNotNull('date')->get() as $appointment){
                    $at=\Carbon\CarbonImmutable::parse($appointment->date.' '.$appointment->time,'Asia/Manila');
                    if($at->isPast())continue;
                    if(OfficeCalendar::status($at,$before)['open']&&!OfficeCalendar::status($at,$calendar)['open']){$affected++;$affectedRows[]=$appointment;}
                }
                abort_unless($data['effects']['affected']===$affected,409,'Affected bookings changed. Reload Calendar before confirming this change.');
                $data['effects']['affected']=$affected;
                foreach($affectedRows as $appointment){
                    $payload=AppointmentController::present($appointment);$payload['calendarReview']=true;
                    if($data['effects']['decision']==='review'){$payload['rescheduleRequested']=true;$payload['rescheduleReason']='Office calendar changed; confirm a new open time.';}
                    DB::table('shared_appointments')->where('id',$appointment->id)->update(['payload'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload)),'revision'=>$appointment->revision+1,'updated_at'=>now()]);
                    \App\Support\AppointmentNotifications::calendarChange(DB::table('shared_appointments')->where('id',$appointment->id)->first());
                }
            }
            $calendar['revision']++;
            DB::table('office_calendar')->where('id', 1)->update(['payload' => json_encode($calendar)]);
            $id = DB::table('calendar_audit')->insertGetId(['actor_id' => $actor->id, 'actor_name' => $actor->full_name,
                'before' => json_encode($before), 'after' => json_encode($calendar), 'effects' => json_encode($data['effects']), 'created_at' => now()]);
            // Return the same public shape as index() so clients never send server-managed keys back.
            $public=$calendar;unset($public['artaCalendars'],$public['artaRevision'],$public['artaCalendarRevisionHistory']);
            $public['workingCalendarDays']=OfficeCalendar::workingCalendarDays($calendar);
            return ['calendar' => $public, 'auditId' => $id];
        });
        return response()->json($result);
    }

    public function audit(Request $request)
    {
        StaffAuth::user($request, 'SUPER_ADMIN');
        return response()->json(['entries' => DB::table('calendar_audit')->orderByDesc('id')->limit(500)->get()->map(function ($row) {
            foreach (['before', 'after', 'effects'] as $key) $row->$key = json_decode($row->$key, true);
            return $row;
        })]);
    }
}
