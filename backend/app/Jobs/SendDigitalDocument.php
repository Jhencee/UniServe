<?php
namespace App\Jobs;

use App\Support\{OfficeMail,QueueData,SystemAudit};
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeEncrypted};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\{Crypt,DB,Mail};

class SendDigitalDocument implements ShouldQueue,ShouldBeEncrypted
{
 use Queueable;
 public int $tries=3;
 public int $timeout=60;
 public ?string $attemptId=null;
 public function __construct(public string $transactionId,public string $queueId,public string $email,public string $name,public string $mime,public string $content,?string $attemptId=null){$this->attemptId=$attemptId;$this->onQueue('mail-verification');}

 public function handle():void {
  // Claim before the external operation. A second worker or a stale job cannot send.
  if(!$this->updateStatus('Processing',['Queued']))return;
  try {
   $body='Your requested document is attached. Contact OSS if you have questions.';
   $html=OfficeMail::html('Your requested document',$body);
   $text=OfficeMail::text('Your requested document',$body);
   Mail::html($html,function($mail)use($text){$mail->to($this->email)->subject('Your requested document')->text($text)->attachData(base64_decode($this->content,true),$this->name,['mime'=>$this->mime]);});
  } catch(\Throwable $error) {
   // An SMTP error cannot prove whether the remote server accepted the message.
   $this->updateStatus('Uncertain',['Processing'],true);
   return;
  }
  // Never repeat the external send if this database update fails: Processing remains for review.
  $this->updateStatus('Sent',['Processing']);
 }
 public function failed(?\Throwable $error):void {
  if(!$this->updateStatus('Failed',['Queued']))$this->updateStatus('Uncertain',['Processing']);
 }
 private function updateStatus(string $status,array $from,bool $transportFailed=false):bool {
  return DB::transaction(function()use($status,$from,$transportFailed){
   $row=DB::table('shared_transactions')->where('id',$this->transactionId)->lockForUpdate()->first();$queue=DB::table('queues')->where('id',$this->queueId)->lockForUpdate()->first();if(!$row||!$queue||$row->queue_id!==$queue->id)return false;
   $record=json_decode(Crypt::decryptString($row->payload),true);$q=QueueData::read($queue->portal_payload);
   if(!in_array($record['digitalDeliveryStatus']??null,$from,true))return false;
   // Null identifies legacy jobs queued before attempt identifiers existed.
   if(($record['digitalDeliveryAttemptId']??null)!==$this->attemptId||($q['digitalDeliveryAttemptId']??null)!==$this->attemptId)return false;
   if(($record['digitalDeliveryStatus']??null)!==($q['digitalDeliveryStatus']??null)){
    SystemAudit::record((object)['id'=>null,'full_name'=>'System worker'],'Transactions','Digital document delivery needs review',$record['digitalDeliveryReference']??$q['visitId']??null,[['field'=>'Reason','from'=>'','to'=>'Delivery record and visit status differ']]);
    return false;
   }
   if($status==='Processing'){
    $key=$record['assignmentKey']??(!empty($record['appointmentId'])?'appointment:'.$record['appointmentId']:'queue:'.$queue->id);
    $valid=($record['deliveryFormat']??'')==='digital'&&($record['pickupStatus']??'')==='Ready'&&($q['email']??'')===$this->email&&($q['assignmentKey']??$key)===$key;
    if(config('services.appointment_lifecycle_integration',false)){
     $life=DB::table('transaction_lifecycles')->where('assignment_key',$key)->lockForUpdate()->first();
     $valid=$valid&&($record['requestStatus']??null)==='For Release'&&($q['requestStatus']??null)==='For Release'&&(!$life||$life->status==='For Release');
    }
    if(!$valid)$status='Uncertain';
   }
   $at=now()->toIso8601String();$record['digitalDeliveryStatus']=$q['digitalDeliveryStatus']=$status;
   $field=match($status){'Processing'=>'digitalDeliveryProcessingAt','Sent'=>'digitalDeliverySentAt','Failed'=>'digitalDeliveryFailedAt','Uncertain'=>$transportFailed?'digitalDeliveryFailedAt':'digitalDeliveryReviewAt',default=>null};
   if($field)$record[$field]=$q[$field]=$at;
   $record['digitalDeliveryHistory'][]=['status'=>$status,'at'=>$at,'actor'=>'System worker','attempt'=>$this->attemptId];$q['digitalDeliveryHistory']=QueueData::publicDeliveryHistory($record['digitalDeliveryHistory']);
   DB::table('shared_transactions')->where('id',$row->id)->update(['payload'=>Crypt::encryptString(json_encode($record)),'updated_at'=>now()]);
   DB::table('queues')->where('id',$queue->id)->update(['portal_payload'=>QueueData::write($q)]);
   SystemAudit::record((object)['id'=>null,'full_name'=>'System worker'],'Transactions','Digital document delivery '.$status,$record['digitalDeliveryReference']??$q['visitId']??null);
   return $status==='Processing';
  });
 }
}
