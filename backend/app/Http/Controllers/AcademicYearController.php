<?php

namespace App\Http\Controllers;

use App\Support\{StaffAuth, SystemAudit};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB, Schema};
use Illuminate\Support\Str;

class AcademicYearController extends Controller
{
    private function present(object $row): array
    {
        return ['id'=>$row->id,'label'=>$row->label,'startDate'=>$row->start_date,'endDate'=>$row->end_date,
            'isCurrent'=>(bool)$row->is_current,'revision'=>(int)$row->revision];
    }

    public function index(Request $request)
    {
        $user=StaffAuth::user($request);
        abort_unless(in_array($user->role,['ADMIN','SUPER_ADMIN'],true),403,'Staff access required.');
        abort_unless(Schema::hasTable('academic_years'),503,'Academic year configuration is unavailable until the database migration is applied.');
        return response()->json(['academicYears'=>DB::table('academic_years')->orderByDesc('is_current')->orderByDesc('start_date')->get()->map(fn($row)=>$this->present($row))])->header('Cache-Control','no-store, private');
    }

    private function values(Request $request): array
    {
        $data=$request->validate(['label'=>'required|string|min:4|max:80','startDate'=>'required|date_format:Y-m-d','endDate'=>'required|date_format:Y-m-d','isCurrent'=>'required|boolean']);
        abort_if($data['startDate']>$data['endDate'],422,'The academic year start date must be on or before its end date.');
        $data['label']=trim($data['label']);
        abort_if($data['label']==='',422,'Enter an academic year label.');
        return $data;
    }

    private function lockSettings(): void
    {
        DB::table('shared_system_settings')->where('id',1)->lockForUpdate()->first();
    }

    private function validateUniqueAndRange(array $data, ?string $exceptId=null): void
    {
        $labels=DB::table('academic_years')->whereRaw('LOWER(label) = ?', [mb_strtolower($data['label'])]);
        if($exceptId)$labels->where('id','!=',$exceptId);
        abort_if($labels->exists(),422,'That academic year label already exists.');
        $overlap=DB::table('academic_years')->where('start_date','<=',$data['endDate'])->where('end_date','>=',$data['startDate']);
        if($exceptId)$overlap->where('id','!=',$exceptId);
        abort_if($overlap->exists(),422,'Academic year date ranges cannot overlap.');
    }

    private function hasRecordedRequests(object $year, ?string $proposedStart=null, ?string $proposedEnd=null): bool
    {
        foreach(DB::table('shared_transactions')->select('payload')->cursor() as $row){
            try{$record=json_decode(Crypt::decryptString($row->payload),true,512,JSON_THROW_ON_ERROR);}catch(\Throwable $error){abort(409,'A stored transaction could not be read, so academic-year history cannot be safely changed.');}
            $received=$record['receivedAt']??null;if(!$received)continue;
            try{$day=CarbonImmutable::parse($received)->setTimezone('Asia/Manila')->toDateString();}catch(\Throwable $error){abort(409,'A stored request date could not be read, so academic-year history cannot be safely changed.');}
            $inStoredRange=$day>=$year->start_date&&$day<=$year->end_date;
            $inProposedRange=$proposedStart!==null&&$proposedEnd!==null&&$day>=$proposedStart&&$day<=$proposedEnd;
            if($inStoredRange||$inProposedRange)return true;
        }
        return false;
    }

    public function store(Request $request)
    {
        $actor=StaffAuth::user($request,'SUPER_ADMIN');$data=$this->values($request);$id=(string)Str::uuid();
        DB::transaction(function()use($data,$id,$actor){$this->lockSettings();$this->validateUniqueAndRange($data);$now=now();if($data['isCurrent'])DB::table('academic_years')->where('is_current',true)->update(['is_current'=>false,'updated_at'=>$now]);DB::table('academic_years')->insert(['id'=>$id,'label'=>$data['label'],'start_date'=>$data['startDate'],'end_date'=>$data['endDate'],'is_current'=>$data['isCurrent'],'revision'=>0,'created_at'=>$now,'updated_at'=>$now]);SystemAudit::record($actor,'Settings','Added academic year',$id,[['field'=>'Academic year','from'=>'','to'=>$data['label'].' ('.$data['startDate'].' – '.$data['endDate'].')'],['field'=>'Current year','from'=>'','to'=>$data['isCurrent']?'Yes':'No']]);});
        return response()->json(['academicYear'=>$this->present(DB::table('academic_years')->where('id',$id)->first())],201);
    }

    public function update(Request $request,string $id)
    {
        $actor=StaffAuth::user($request,'SUPER_ADMIN');$data=$this->values($request);
        DB::transaction(function()use($data,$id,$actor){$this->lockSettings();$year=DB::table('academic_years')->where('id',$id)->lockForUpdate()->first();abort_unless($year,404,'Academic year not found.');
            $rangeChanged=$data['label']!==$year->label||$data['startDate']!==$year->start_date||$data['endDate']!==$year->end_date;
            abort_if($rangeChanged&&$this->hasRecordedRequests($year,$data['startDate'],$data['endDate']),409,'This academic year contains recorded requests in its current or proposed date range. Its label and dates are locked to protect historical reports.');
            $this->validateUniqueAndRange($data,$id);if($data['isCurrent'])DB::table('academic_years')->where('is_current',true)->where('id','!=',$id)->update(['is_current'=>false,'updated_at'=>now()]);
            DB::table('academic_years')->where('id',$id)->update(['label'=>$data['label'],'start_date'=>$data['startDate'],'end_date'=>$data['endDate'],'is_current'=>$data['isCurrent'],'revision'=>$year->revision+1,'updated_at'=>now()]);
            SystemAudit::record($actor,'Settings','Updated academic year',$id,[['field'=>'Label','from'=>$year->label,'to'=>$data['label']],['field'=>'Date range','from'=>$year->start_date.' – '.$year->end_date,'to'=>$data['startDate'].' – '.$data['endDate']],['field'=>'Current year','from'=>$year->is_current?'Yes':'No','to'=>$data['isCurrent']?'Yes':'No']]);
        });
        return response()->json(['academicYear'=>$this->present(DB::table('academic_years')->where('id',$id)->first())]);
    }

    public function destroy(Request $request,string $id)
    {
        $actor=StaffAuth::user($request,'SUPER_ADMIN');
        DB::transaction(function()use($id,$actor){$this->lockSettings();$year=DB::table('academic_years')->where('id',$id)->lockForUpdate()->first();abort_unless($year,404,'Academic year not found.');abort_if($this->hasRecordedRequests($year),409,'This academic year contains recorded requests and cannot be deleted.');DB::table('academic_years')->where('id',$id)->delete();SystemAudit::record($actor,'Settings','Deleted academic year',$id,[['field'=>'Academic year','from'=>$year->label,'to'=>'']]);});
        return response()->json(['deleted'=>true]);
    }
}
