<?php

namespace App\Http\Controllers;

use App\Support\StaffAuth;
use App\Support\SystemAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditController extends Controller
{
    public function store(Request $request)
    {
        $actor = StaffAuth::user($request);
        $data = $request->validate(['id'=>['required','string','max:80'], 'category'=>['required','in:Appointments,Transactions,Settings,Confidential,Data,System,Authentication,Accounts,Queue,Messages,Feedback,Announcements'],
            'action'=>['required','string','max:1000'], 'target'=>['nullable','string','max:200'], 'changes'=>['sometimes','array','max:30'],
            'changes.*.field'=>['required','string','max:100'], 'changes.*.from'=>['nullable','string','max:1000'], 'changes.*.to'=>['nullable','string','max:1000']]);
        SystemAudit::record($actor,$data['category'],$data['action'],$data['target'] ?? null,$data['changes'] ?? [],'browser',$actor->id.':'.$data['id']);
        return response()->json(['saved'=>true]);
    }
    public function index(Request $request)
    {
        StaffAuth::user($request,'SUPER_ADMIN');
        $data = $request->validate(['q'=>['nullable','string','max:100'],'category'=>['nullable','string','max:50'],'actor'=>['nullable','string','max:100'], 'role'=>['nullable','in:ADMIN,SUPER_ADMIN'],
            'from'=>['nullable','date_format:Y-m-d'],'to'=>['nullable','date_format:Y-m-d'],'page'=>['nullable','integer','min:1'],
            'review'=>['nullable','in:failed,structure'],'review_from'=>['nullable','date'],'review_to'=>['nullable','date'],
            'review_ids'=>['sometimes','array','max:30'],'review_ids.*'=>['string','max:80'],'review_locate'=>['sometimes','boolean']]);
        $query = DB::table('system_audit as a')->leftJoin('staff_users as staff','staff.id','=','a.actor_id')
            ->select('a.*')->selectRaw('COALESCE(a.actor_role, staff.role) AS resolved_actor_role')
            ->orderByDesc('a.created_at')->orderByDesc('a.id');
        // Retain raw old synchronization checks in storage; they are not new business actions.
        $query->whereNotIn('a.action',['Imported 0 legacy browser records','POST api/import-browser']);
        $allRecords=clone $query;
        if (!empty($data['review'])) {
            $until=isset($data['review_to'])?\Carbon\CarbonImmutable::parse($data['review_to'])->utc():now()->toImmutable();
            $query->where('a.created_at','<=',$until);
            if ($data['review']==='failed') {
                $since=isset($data['review_from'])?\Carbon\CarbonImmutable::parse($data['review_from'])->utc():$until->subDay();
                $query->where('a.source','server')->where('a.created_at','>=',$since)
                    ->where(fn($q)=>$q->where('a.action','like','%failed%')->orWhere('a.action','Access denied')->orWhere('a.action','like','%blocked%'));
            } else {
                $ids=DB::table('system_audit')->where('created_at','<=',$until)->orderByDesc('created_at')->orderByDesc('id')->limit(1000)->get(['id','changes'])
                    ->filter(fn($entry)=>!is_array(json_decode($entry->changes,true)))->pluck('id')->all();
                $query->whereIn('a.id',$ids);
            }
        }
        if (!empty($data['category'])) $query->where('a.category',$data['category']);
        if (!empty($data['actor'])) $query->where('a.actor_id',$data['actor']);
        if (!empty($data['role'])) $query->whereRaw('COALESCE(a.actor_role, staff.role) = ?',[$data['role']]);
        if (!empty($data['from'])) $query->where('a.created_at','>=',\Carbon\CarbonImmutable::parse($data['from'],'Asia/Manila')->utc());
        if (!empty($data['to'])) $query->where('a.created_at','<',\Carbon\CarbonImmutable::parse($data['to'],'Asia/Manila')->addDay()->utc());
        // Same behavior as the portal list search: trimmed, case-insensitive, partial, and every word must match one of
        // the visible fields. Text is matched literally (% and _ are not wildcards) through bound parameters.
        if (!empty($data['q'])) {
            foreach (array_slice(preg_split('/\s+/u', trim($data['q']), -1, PREG_SPLIT_NO_EMPTY), 0, 8) as $term) {
                $like = '%'.addcslashes($term, '\\%_').'%';
                $legacy = self::legacyActionPatterns($term);
                $query->where(function ($q) use ($like, $legacy) {
                    $q->where('a.action', 'like', $like)->orWhere('a.target', 'like', $like)->orWhere('a.actor_name', 'like', $like)
                        ->orWhere('a.actor_id','like',$like)->orWhere('a.actor_email','like',$like)->orWhere('staff.email','like',$like)
                        ->orWhereRaw('COALESCE(a.actor_role, staff.role) LIKE ?',[$like])->orWhere('a.changes','like',$like);
                    foreach ($legacy as $pattern) $q->orWhere('a.action', 'like', $pattern);
                });
            }
        }
        if (!empty($data['review']) && isset($data['review_ids'])) $query->whereIn('a.id',$data['review_ids']);
        $page = $query->paginate(30); $page->getCollection()->transform(function($row){$changes=json_decode($row->changes,true);$row->changes=is_array($changes)?$changes:[];$row->actor_role=$row->resolved_actor_role;unset($row->resolved_actor_role);return $row;});
        $response=$page->toArray();
        $counts=DB::table('system_audit')->select('actor_id')->selectRaw('COUNT(*) AS activity_count')->whereNotNull('actor_id')
            ->whereNotIn('action',['Imported 0 legacy browser records','POST api/import-browser'])->groupBy('actor_id');
        $response['actors']=DB::table('staff_users as staff')->leftJoinSub($counts,'audit_counts',fn($join)=>$join->on('audit_counts.actor_id','=','staff.id'))
            ->whereIn('staff.role',['ADMIN','SUPER_ADMIN'])->orderBy('staff.full_name')->get(['staff.id','staff.full_name as name','staff.email','staff.role','audit_counts.activity_count'])
            ->map(fn($user)=>['id'=>$user->id,'name'=>$user->name,'email'=>$user->email,'role'=>$user->role,'activityCount'=>(int)($user->activity_count??0),'currentAccount'=>true])->values();
        $knownIds=DB::table('staff_users')->pluck('id')->all();
        $historical=DB::table('system_audit')->whereNotNull('actor_id')->whereNotIn('action',['Imported 0 legacy browser records','POST api/import-browser'])->when($knownIds,fn($q)=>$q->whereNotIn('actor_id',$knownIds))
            ->select('actor_id')->selectRaw('MAX(actor_name) AS name, MAX(actor_email) AS email, MAX(actor_role) AS role, COUNT(*) AS activity_count')
            ->groupBy('actor_id')->get()->map(fn($user)=>['id'=>$user->actor_id,'name'=>$user->name,'email'=>$user->email,'role'=>$user->role,'activityCount'=>(int)$user->activity_count,'currentAccount'=>false]);
        $response['actors']=$response['actors']->concat($historical)->values();
        if (!empty($data['review'])) {
            $response['reviewScope']=['kind'=>$data['review'],'from'=>$data['review']==='failed'?$since->toIso8601String():null,'to'=>$until->toIso8601String()];
            if (!empty($data['review_locate'])) {
                $first=(clone $query)->first();
                $response['reviewScope']['page']=$first?intdiv((clone $allRecords)->where(fn($q)=>$q->where('a.created_at','>',$first->created_at)->orWhere(fn($q)=>$q->where('a.created_at',$first->created_at)->where('a.id','>',$first->id)))->count(),30)+1:null;
            }
        }
        return response()->json($response);
    }

    /**
     * Older entries were stored as raw requests (for example "POST api/login") and are shown with friendly names in the
     * Audit Trail. Searching a word from a friendly name also finds those older entries. The patterns are fixed server
     * constants; only the comparison with the typed word uses user input.
     */
    private const LEGACY_ACTIONS = [
        'Signed in' => ['%api/login'], 'Signed out' => ['%api/logout'], 'Password changed' => ['%api/password'], 'Profile updated' => ['%api/profile'],
        'Walk-in registered' => ['POST %api/visits'], 'Visitor feedback submitted' => ['%api/%/feedback%'], 'Appointment checked in' => ['%api/%/check-in%'],
        'Visit cancelled' => ['%api/%/cancel%', '%api/queue/% Cancelled'], 'Next visitor called' => ['%api/queue/call-next%'],
        'Visitor called' => ['%api/queue/% Called'], 'Service started' => ['%api/queue/% Serving'], 'Visitor skipped' => ['%api/queue/% Skipped'],
        'Visit completed' => ['%api/queue/% Completed'], 'Visitor returned to waiting' => ['%api/queue/% Waiting'],
        'Appointment requested' => ['% api/appointments', '% /api/appointments'], 'Appointment schedule updated' => ['%api/appointments/%'],
        'Admin account created' => ['POST %api/admins%'], 'Admin account removed' => ['DELETE %api/admins%'], 'Admin account updated' => ['PATCH %api/admins%', 'PUT %api/admins%'],
        'Office availability updated' => ['%api/calendar'], 'System settings updated' => ['%api/settings'],
        'Service removed' => ['DELETE %api/services%'], 'Service updated' => ['POST %api/services%', 'PUT %api/services%', 'PATCH %api/services%'],
        'Transaction updated' => ['%api/service-records%'], 'Message sent' => ['%api/chats/%/messages%'], 'Conversation deleted' => ['DELETE %api/chats%'],
        'Confidential case updated' => ['%api/confidential%'], 'Appointment email queued' => ['POST %api/notifications%'], 'Pending emails cancelled' => ['DELETE %api/notifications%'],
        'Saved records synchronized' => ['%api/import-browser%', 'Imported % legacy browser records'], 'Access denied' => ['Denied %'],
    ];

    private static function legacyActionPatterns(string $term): array
    {
        $patterns = [];
        foreach (self::LEGACY_ACTIONS as $label => $list) {
            if (mb_stripos($label, $term) !== false) array_push($patterns, ...$list);
        }
        return array_values(array_unique($patterns));
    }
}
