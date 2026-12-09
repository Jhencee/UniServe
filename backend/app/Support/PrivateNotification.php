<?php
namespace App\Support;
use Illuminate\Support\Facades\Crypt;
class PrivateNotification {
 public static function fields(string $recipient,string $subject,string $body,?array $attachment=null):array{
  if(isset($attachment['content'])){$attachment['contentEncoding']='base64';$attachment['content']=base64_encode($attachment['content']);}
  return ['recipient'=>EmailIndex::key($recipient),'subject'=>'Private appointment notification','body'=>Crypt::encryptString(json_encode(compact('recipient','subject','body','attachment')))];
 }
 public static function read(object $row):array {
  try{$message=json_decode(Crypt::decryptString($row->body),true);if(($message['attachment']['contentEncoding']??null)==='base64'){$message['attachment']['content']=base64_decode($message['attachment']['content'],true)?:'';unset($message['attachment']['contentEncoding']);}return $message+['attachment'=>null];}
  catch(\Throwable $e){return ['recipient'=>$row->recipient,'subject'=>$row->subject,'body'=>$row->body,'attachment'=>null];}
 }
}
