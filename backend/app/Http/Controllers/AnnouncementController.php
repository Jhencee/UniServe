<?php

namespace App\Http\Controllers;

use App\Support\StaffAuth;
use App\Support\SystemAudit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AnnouncementController extends Controller
{
    private const ZONE = 'Asia/Manila';

    public function publicIndex(Request $request)
    {
        $this->activateDueScheduled();
        $now = now(self::ZONE)->utc()->format('Y-m-d H:i:s');
        $rows = DB::table('oss_announcements')->whereIn('status', ['published', 'scheduled'])
            ->where('publish_at', '<=', $now)->where(fn($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByDesc('is_pinned')->orderByDesc('publish_at')->orderByDesc('id')->paginate(1);

        return response()->json([
            'data' => collect($rows->items())->map(fn($row) => $this->publicRecord($row))->values(),
            'currentPage' => $rows->currentPage(), 'lastPage' => max(1, $rows->lastPage()), 'total' => $rows->total(),
        ])->header('Cache-Control', 'no-store, max-age=0');
    }

    public function index(Request $request)
    {
        $actor = $this->manager($request);
        $this->activateDueScheduled();
        $data = $request->validate(['q' => 'nullable|string|max:160', 'status' => 'nullable|in:all,draft,scheduled,published,unpublished,expired,archived', 'page' => 'nullable|integer|min:1', 'perPage' => 'nullable|integer|min:1|max:50']);
        $query = DB::table('oss_announcements as a')->leftJoin('staff_users as s', 's.id', '=', 'a.created_by')->leftJoin('staff_users as p', 'p.id', '=', 'a.published_by')
            ->select('a.*', 's.full_name as author_name', 'p.full_name as publisher_name');
        // Search text is matched literally (% and _ are not wildcards) through bound parameters.
        if (!empty($data['q'])) {
            // Every word must appear in the title or content, matching the portal list search.
            foreach (array_slice(preg_split('/\s+/u', trim($data['q']), -1, PREG_SPLIT_NO_EMPTY), 0, 8) as $term) {
                $like = '%'.addcslashes($term, '\\%_').'%';
                $query->where(fn($q) => $q->where('a.title', 'like', $like)->orWhere('a.content', 'like', $like));
            }
        }
        $status = $data['status'] ?? 'all';
        $now = now(self::ZONE)->utc()->format('Y-m-d H:i:s');
        if ($status === 'scheduled') $query->where('a.status', 'scheduled')->where('a.publish_at', '>', $now)->where(fn($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now));
        elseif ($status === 'published') $query->whereIn('a.status', ['published','scheduled'])->where('a.publish_at', '<=', $now)->where(fn($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now));
        elseif ($status === 'expired') $query->whereIn('a.status', ['published', 'scheduled'])->whereNotNull('a.expires_at')->where('a.expires_at', '<=', $now);
        elseif ($status !== 'all') $query->where('a.status', $status);
        $rows = $query->orderByDesc('a.created_at')->orderByDesc('a.id')->paginate($data['perPage'] ?? 10)->appends($request->query());
        return response()->json(['data' => collect($rows->items())->map(fn($row) => $this->managementRecord($row, $actor))->values(), 'total' => $rows->total(), 'currentPage' => $rows->currentPage(), 'lastPage' => max(1, $rows->lastPage())]);
    }

    public function store(Request $request)
    {
        $actor = $this->manager($request);
        $data = $this->validated($request, true);
        $status = $this->intentStatus($data['intent'], $data['publishAt'], $data['expiresAt'] ?? null);
        $id = (string) Str::uuid();
        $path = $this->storeImage($request);
        try {
            DB::transaction(function () use ($data, $actor, $id, $path, $status) {
                $now = now();
                DB::table('oss_announcements')->insert(['id'=>$id,'title'=>trim($data['title']),'content'=>$this->cleanContent($data['content']),'image_path'=>$path,'status'=>$status,'is_pinned'=>(bool)($data['isPinned']??false),'publish_at'=>$this->dateValue($data['publishAt']),'expires_at'=>empty($data['expiresAt'])?null:$this->dateValue($data['expiresAt']),'created_by'=>$actor->id,'published_by'=>$status==='draft'?null:$actor->id,'updated_by'=>$actor->id,'created_at'=>$now,'updated_at'=>$now]);
                $this->audit($actor, 'Created announcement', $id, [['field'=>'Status','from'=>'','to'=>ucfirst($status)],['field'=>'Pinned','from'=>'','to'=>!empty($data['isPinned'])?'Yes':'No']]);
                if ($status === 'published') $this->audit($actor, 'Published announcement', $id);
                if ($status === 'scheduled') $this->audit($actor, 'Scheduled announcement', $id, [['field'=>'Publication date','from'=>'','to'=>$data['publishAt']]]);
                if (!empty($data['isPinned'])) $this->audit($actor, 'Pinned announcement', $id);
            });
        } catch (\Throwable $error) { if ($path) $this->imageDisk()->delete($path); throw $error; }
        return response()->json(['announcement'=>$this->findManagement($id, $actor)], 201);
    }

    public function update(Request $request, string $id)
    {
        $actor = $this->manager($request);
        $before = $this->findRow($id, true);
        abort_if($before->status === 'archived', 409, 'Archived announcements are read-only.');
        $data = $this->validated($request, false);
        $intent = $data['intent'] ?? 'save';
        $status = $intent === 'save'
            ? (in_array($before->status,['published','scheduled'],true) ? ($this->dateValue($data['publishAt']) > now(self::ZONE)->utc()->format('Y-m-d H:i:s') ? 'scheduled' : 'published') : $before->status)
            : $this->intentStatus($intent, $data['publishAt'], $data['expiresAt'] ?? null);
        $newPath = $this->storeImage($request);
        $removeImage = filter_var($request->input('removeImage', false), FILTER_VALIDATE_BOOLEAN);
        $path = $newPath ?: ($removeImage ? null : $before->image_path);
        try {
            DB::transaction(function () use ($data, $actor, $id, $before, $path, $status, $intent) {
                DB::table('oss_announcements')->where('id', $id)->update(['title'=>trim($data['title']),'content'=>$this->cleanContent($data['content']),'image_path'=>$path,'status'=>$status,'is_pinned'=>(bool)($data['isPinned']??false),'publish_at'=>$this->dateValue($data['publishAt']),'expires_at'=>empty($data['expiresAt'])?null:$this->dateValue($data['expiresAt']),'published_by'=>$intent==='draft'?null:($intent==='publish'?$actor->id:($before->published_by??null)),'updated_by'=>$actor->id,'updated_at'=>now()]);
                $changes=[];
                foreach (['title'=>'Title','content'=>'Content','publish_at'=>'Publication date','expires_at'=>'Expiration date','is_pinned'=>'Pinned','status'=>'Status'] as $key=>$label) {
                    $old=$before->$key??null; $next=match($key){'title'=>trim($data['title']),'content'=>$this->cleanContent($data['content']),'publish_at'=>$this->dateValue($data['publishAt']),'expires_at'=>empty($data['expiresAt'])?null:$this->dateValue($data['expiresAt']),'is_pinned'=>(bool)($data['isPinned']??false),'status'=>$status};
                    if ((string)($old??'') !== (string)($next??'')) $changes[]=['field'=>$label,'from'=>(string)($old??''),'to'=>(string)($next??'')];
                }
                if ($before->image_path !== $path) $changes[]=['field'=>'Image','from'=>$before->image_path?'Attached':'Not attached','to'=>$path?'Attached':'Not attached'];
                $this->audit($actor, 'Edited announcement', $id, $changes);
                if (!$before->is_pinned && !empty($data['isPinned'])) $this->audit($actor, 'Pinned announcement', $id);
                if ($before->is_pinned && empty($data['isPinned'])) $this->audit($actor, 'Unpinned announcement', $id);
                if ($status === 'published' && $before->status !== 'published') $this->audit($actor, 'Published announcement', $id);
                if ($status === 'scheduled' && $before->status !== 'scheduled') $this->audit($actor, 'Scheduled announcement', $id, [['field'=>'Publication date','from'=>'','to'=>$data['publishAt']]]);
                if (in_array($before->status,['published','scheduled'],true) && $status === 'draft') $this->audit($actor, 'Unpublished announcement', $id);
            });
        } catch (\Throwable $error) { if ($newPath) $this->imageDisk()->delete($newPath); throw $error; }
        if ($before->image_path && $before->image_path !== $path) $this->imageDisk()->delete($before->image_path);
        return response()->json(['announcement'=>$this->findManagement($id, $actor)]);
    }

    public function action(Request $request, string $id)
    {
        $actor = $this->manager($request); $row = $this->findRow($id, true);
        $data = $request->validate(['action'=>'required|in:publish,unpublish,archive']);
        $status = match($data['action']) {
            'publish' => $this->intentStatus('publish', $this->inputDate($row->publish_at), $row->expires_at ? $this->inputDate($row->expires_at) : null),
            'unpublish' => 'unpublished', 'archive' => 'archived',
        };
        abort_if($row->status === 'archived' && $data['action'] !== 'archive', 409, 'Archived announcements are read-only.');
        $effective=$this->effectiveStatus($row);
        abort_if($data['action']==='publish' && in_array($effective,['published','scheduled'],true),409,'This announcement is already published or scheduled.');
        abort_if($data['action']==='unpublish' && !in_array($effective,['published','scheduled'],true),409,'Only published or scheduled announcements can be unpublished.');
        abort_if($data['action']==='archive' && $effective==='archived',409,'This announcement is already archived.');
        DB::transaction(function () use ($row, $status, $actor, $data, $id) {
            DB::table('oss_announcements')->where('id',$id)->update(['status'=>$status,'published_by'=>$data['action']==='publish'?$actor->id:($row->published_by??null),'updated_by'=>$actor->id,'updated_at'=>now()]);
            $label=match($data['action']){'publish'=>$status==='scheduled'?'Scheduled announcement':'Published announcement','unpublish'=>'Unpublished announcement','archive'=>'Archived announcement'};
            $this->audit($actor,$label,$id);
        });
        return response()->json(['announcement'=>$this->findManagement($id,$actor)]);
    }

    public function publicImage(string $id)
    {
        $now=now(self::ZONE)->utc()->format('Y-m-d H:i:s');
        $row=DB::table('oss_announcements')->where('id',$id)->whereIn('status',['published','scheduled'])->where('publish_at','<=',$now)->where(fn($q)=>$q->whereNull('expires_at')->orWhere('expires_at','>',$now))->first();
        abort_unless($row && $row->image_path,404);
        return $this->imageResponse($row->image_path);
    }

    public function managementImage(Request $request, string $id)
    {
        $this->manager($request);$row=$this->findRow($id,true);abort_unless($row->image_path,404);return $this->imageResponse($row->image_path);
    }

    private function manager(Request $request): object
    {
        $actor=StaffAuth::user($request);abort_unless(in_array($actor->role,['ADMIN','SUPER_ADMIN'],true),403,'Announcement management access required.');return $actor;
    }
    private function validated(Request $request, bool $creating): array
    {
        $rules=['title'=>'required|string|max:180','content'=>'required|string|min:1|max:12000','intent'=>($creating?'required':'nullable').'|in:draft,publish,save','publishAt'=>'required|date_format:Y-m-d\\TH:i','expiresAt'=>'nullable|date_format:Y-m-d\\TH:i','isPinned'=>'required|boolean','image'=>'nullable|file|mimes:jpg,jpeg,png,webp|max:5120','removeImage'=>'sometimes|boolean'];
        $data=$request->validate($rules);$data['title']=trim($data['title']);$data['content']=$this->cleanContent($data['content']);
        if ($data['content']==='') throw ValidationException::withMessages(['content'=>'Enter announcement content.']);
        if (!empty($data['expiresAt']) && $this->dateValue($data['expiresAt']) <= $this->dateValue($data['publishAt'])) throw ValidationException::withMessages(['expiresAt'=>'Expiration must be after publication.']);
        return $data;
    }
    private function cleanContent(string $content): string { return trim(strip_tags(str_replace("\0", '', $content))); }
    private function dateValue(string $value): string { return CarbonImmutable::createFromFormat('Y-m-d\\TH:i', $value, self::ZONE)->utc()->format('Y-m-d H:i:s'); }
    private function inputDate(string $value): string { return CarbonImmutable::parse($value, 'UTC')->setTimezone(self::ZONE)->format('Y-m-d\\TH:i'); }
    private function intentStatus(string $intent, string $publishAt, ?string $expiresAt): string
    {
        if ($intent==='draft') return 'draft';
        $now=now(self::ZONE)->utc()->format('Y-m-d H:i:s');
        abort_if($expiresAt && $expiresAt <= $now, 422, 'The expiration date has passed. Set a future expiration before publishing.');
        return $this->dateValue($publishAt) > $now ? 'scheduled' : 'published';
    }
    private function effectiveStatus(object $row): string
    {
        if (in_array($row->status,['draft','unpublished','archived'],true)) return $row->status;
        $now=now(self::ZONE)->utc()->format('Y-m-d H:i:s');
        if ($row->expires_at && $row->expires_at <= $now) return 'expired';
        return $row->publish_at > $now ? 'scheduled' : 'published';
    }
    private function activateDueScheduled(): void
    {
        $now=now(self::ZONE)->utc()->format('Y-m-d H:i:s');
        DB::transaction(function()use($now){
            $due=DB::table('oss_announcements')->where('status','scheduled')->where('publish_at','<=',$now)->lockForUpdate()->get(['id']);
            $system=(object)['id'=>null,'full_name'=>'System'];
            foreach($due as $row){
                $updated=DB::table('oss_announcements')->where('id',$row->id)->where('status','scheduled')->update(['status'=>'published','updated_at'=>now()]);
                if($updated)SystemAudit::record($system,'Announcements','Published scheduled announcement',$row->id,[['field'=>'Publication status','from'=>'Scheduled','to'=>'Published']]);
            }
        });
    }
    private function storeImage(Request $request): ?string
    {
        if (!$request->hasFile('image')) return null;
        $file=$request->file('image');
        $mime=$file->getMimeType();$image=@getimagesize($file->getRealPath());
        abort_unless($file->isValid() && in_array($mime,['image/jpeg','image/png','image/webp'],true) && is_array($image) && ($image['mime']??null)===$mime,422,'Choose a valid JPG, PNG, or WebP image.');
        $extension=match($file->getMimeType()){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'};
        $path='announcements/'.Str::uuid().'.'.$extension;
        abort_unless($this->imageDisk()->putFileAs('announcements',$file,basename($path)),500,'The announcement image could not be saved.');
        return $path;
    }
    private function findRow(string $id, bool $lock=false): object
    {
        $query=DB::table('oss_announcements')->where('id',$id);if($lock)$query->lockForUpdate();$row=$query->first();abort_unless($row,404,'Announcement not found.');return $row;
    }
    private function findManagement(string $id, object $actor): array
    {
        $row=DB::table('oss_announcements as a')->leftJoin('staff_users as s','s.id','=','a.created_by')->leftJoin('staff_users as p','p.id','=','a.published_by')->select('a.*','s.full_name as author_name','p.full_name as publisher_name')->where('a.id',$id)->first();return $this->managementRecord($row,$actor);
    }
    private function publicRecord(object $row): array
    {
        return ['id'=>$row->id,'title'=>$row->title,'content'=>$row->content,'publishedAt'=>CarbonImmutable::parse($row->publish_at,'UTC')->setTimezone(self::ZONE)->toIso8601String(),'imageUrl'=>$row->image_path?'/announcements/'.rawurlencode($row->id).'/image':null];
    }
    private function managementRecord(object $row, object $actor): array
    {
        return ['id'=>$row->id,'title'=>$row->title,'content'=>$row->content,'status'=>$this->effectiveStatus($row),'isPinned'=>(bool)$row->is_pinned,'publishAt'=>$this->inputDate($row->publish_at),'expiresAt'=>$row->expires_at?$this->inputDate($row->expires_at):null,'publishedBy'=>$row->publisher_name??null,'createdAt'=>$row->created_at,'imageUrl'=>$row->image_path?'/admin/announcements/'.rawurlencode($row->id).'/image':null];
    }
    private function audit(object $actor,string $action,string $id,array $changes=[]):void { SystemAudit::record($actor,'Announcements',$action,$id,$changes); }
    private function imageResponse(string $path)
    {
        $disk=$this->imageDisk();abort_unless($disk->exists($path),404);$mime=match(strtolower(pathinfo($path,PATHINFO_EXTENSION))){'jpg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp',default=>null};abort_unless($mime,404);$stream=$disk->readStream($path);abort_unless(is_resource($stream),404);
        return response()->stream(function()use($stream){fpassthru($stream);fclose($stream);},200,['Content-Type'=>$mime,'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'no-store, max-age=0']);
    }
    private function imageDisk() { $name=config('filesystems.announcements','local');abort_unless(in_array($name,['local','s3'],true),500,'Announcement image storage must use a private local or S3 disk.');return Storage::disk($name); }
}
