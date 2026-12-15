<?php
namespace App\Support;
use Illuminate\Support\Facades\DB;

/** Serialized transaction status changes, keyed by the existing assignment identity. */
final class TransactionLifecycleService {
 private const EDGES=[
  'Pending'=>['Under Review','Awaiting Compliance','In Progress','For Release','Completed','Declined','Cancelled'],
  'Under Review'=>['Awaiting Compliance','In Progress','Approved','For Release','Completed','Declined','Cancelled'],
  'Awaiting Compliance'=>['Under Review','Declined','Cancelled'],
  'In Progress'=>['Awaiting Compliance','Approved','For Release','Completed','Resolved','Declined','Cancelled'],
  'Approved'=>['In Progress','For Release','Completed','Declined','Cancelled'],
  'For Release'=>['Released','Completed','Cancelled'],
  'Released'=>[], 'Resolved'=>[], 'Completed'=>[], 'Declined'=>[], 'Cancelled'=>[],
 ];
 public static function create(string $key,string $reference): void {
  DB::table('transaction_lifecycles')->insertOrIgnore(['assignment_key'=>$key,'reference'=>$reference,'status'=>'Pending','revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
 }
 public static function read(string $key): ?object { return DB::table('transaction_lifecycles')->where('assignment_key',$key)->first(); }
 public static function change(string $key,string $reference,?string $knownStatus,string $next,?object $actor,?string $reason=null,?int $revision=null,?array $supervisorApproval=null): object {
  return DB::transaction(function()use($key,$reference,$knownStatus,$next,$actor,$reason,$revision,$supervisorApproval){
   // Existing records are initialized from their recorded current state, without inventing a history.
   DB::table('transaction_lifecycles')->insertOrIgnore(['assignment_key'=>$key,'reference'=>$reference,'status'=>$knownStatus,'revision'=>0,'history'=>'[]','created_at'=>now(),'updated_at'=>now()]);
   $row=DB::table('transaction_lifecycles')->where('assignment_key',$key)->lockForUpdate()->first();
   abort_unless($row,404,'Transaction lifecycle not found.');
   if($revision!==null)abort_unless((int)$row->revision===$revision,409,'Transaction status changed. Refresh and try again.');
   $current=$row->status;
   abort_unless($current!==null,409,'The previous transaction status is unknown and needs review.');
   if($knownStatus!==null)abort_unless($current===$knownStatus,409,'Transaction status changed. Refresh and try again.');
   if($current===$next)return $row;
   abort_unless(in_array($next,self::EDGES[$current]??[],true),409,'This transaction status transition is not allowed.');
   $reason=trim($reason??'');
   if(in_array($next,['Declined','Awaiting Compliance'],true))abort_if(mb_strlen($reason)<5,422,'A reason of at least 5 characters is required.');
   if($next==='Declined')abort_unless($actor&&isset($actor->id)&&$actor->id!==null,403,'A responsible staff member is required for disapproval.');
   $history=json_decode($row->history,true)??[];
   $history[]=['reference'=>$row->reference,'from'=>$current,'to'=>$next,'actorId'=>$actor?->id,'actor'=>$actor?->full_name??'System','at'=>now()->toIso8601String(),'reason'=>$reason]+($supervisorApproval?['supervisorApproval'=>$supervisorApproval]:[]);
   DB::table('transaction_lifecycles')->where('assignment_key',$key)->update(['status'=>$next,'revision'=>$row->revision+1,'history'=>json_encode($history),'updated_at'=>now()]);
   SystemAudit::record($actor,'Transactions','Transaction status changed',$row->reference,array_merge([['field'=>'Status','from'=>$current,'to'=>$next],['field'=>'Reason','from'=>'','to'=>$reason]],$supervisorApproval?[['field'=>'Approved by immediate supervisor','from'=>'','to'=>trim(($supervisorApproval['immediateSupervisor']??'').' ('.($supervisorApproval['supervisorDesignation']??'').')')],['field'=>'Written approval reference','from'=>'','to'=>(string)($supervisorApproval['approvalEvidenceReference']??'')]]:[]));
   return DB::table('transaction_lifecycles')->where('assignment_key',$key)->first();
  });
 }
}
