<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SystemAudit
{

    public static function record(?object $actor, string $category, string $action, ?string $target = null, array $changes = [], string $source = 'server', ?string $id = null): void
    {
        if($category==='Confidential'&&$target&&\Illuminate\Support\Facades\Schema::hasTable('confidential_cases'))$target=DB::table('confidential_cases')->where('id',$target)->value('code')??$target;
        $entry=['id'=>$id ?? (string) Str::uuid(), 'actor_id'=>$actor?->id,
            'actor_name'=>$actor?->full_name ?? 'Visitor', 'category'=>$category, 'action'=>$action,
            'target'=>$target, 'changes'=>json_encode($changes), 'source'=>$source, 'created_at'=>now()];
        // Stand-in actors (failed sign-ins, unverified visitors) carry only id and name; ?? keeps missing properties null.
        // Cached per application instance (one request, job or test), never across schema changes.
        $app=app();if(!$app->bound('uniserve.system_audit_columns'))$app->instance('uniserve.system_audit_columns',\Illuminate\Support\Facades\Schema::getColumnListing('system_audit'));
        $auditColumns=$app->make('uniserve.system_audit_columns');
        if(in_array('actor_email',$auditColumns,true))$entry['actor_email']=$actor->email ?? null;
        if(in_array('actor_role',$auditColumns,true))$entry['actor_role']=$actor->role ?? null;
        DB::table('system_audit')->insertOrIgnore($entry);
        if(app()->bound('request'))request()->attributes->set('system_audit_recorded',true);
        if(config('broadcasting.default')==='reverb'){
            try{event(new \App\Events\PortalChanged('audit',['private-office']));}catch(\Throwable $exception){report($exception);}
        }
    }
}
