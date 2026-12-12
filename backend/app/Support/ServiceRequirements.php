<?php
namespace App\Support;

class ServiceRequirements {
 public static function snapshot(string $key, string $type): ?array {
  $payload=\Illuminate\Support\Facades\DB::table('service_catalog')->where('key',$key)->value('payload');
  if($payload===null)return null;$service=json_decode($payload,true);if(!is_array($service))return null;
  $field=$type==='appointment'?'appointmentRequirements':'walkinRequirements';
  if(!is_array($service[$field]??$service['requirements']??null))return null;
  $values=self::forVisit($service,$type);if(!is_array($values))return null;
  foreach($values as $value)if(!is_string($value))return null;
  return ['serviceKey'=>$key,'visitType'=>$type,'requirements'=>array_values(array_unique(array_filter(array_map('trim',$values),fn($value)=>$value!=='')))];
 }
 /** Derive only from accepted current documents or checked physical receipts. */
 public static function completeReceipt(?array $snapshot, string $serviceKey, array $checks, array $attachments): ?string {
  if(!$snapshot||($snapshot['serviceKey']??null)!==$serviceKey||!isset($snapshot['requirements'])||!is_array($snapshot['requirements'])||!count($snapshot['requirements']))return null;
  $times=[];
  foreach($snapshot['requirements'] as $requirement){
   $candidates=[];$disputed=false;
   foreach($attachments as $file){$review=$file['review']??[];if(($review['requirement']??null)!==$requirement||($review['serviceKey']??null)!==$serviceKey)continue;
    if(in_array($review['status']??null,['Invalid','Needs correction'],true))$disputed=true;
    if(($review['status']??null)==='Accepted'&&!empty($file['uploadedAt']))$candidates[]=$file['uploadedAt'];
   }
   if($disputed)return null;
   foreach($checks as $check)if(($check['serviceKey']??null)===$serviceKey&&($check['requirement']??null)===$requirement&&!empty($check['checked'])&&!empty($check['physicalReceivedAt']))$candidates[]=$check['physicalReceivedAt'];
   if(!$candidates)return null;
   try{$valid=array_map(fn($time)=>\Carbon\CarbonImmutable::parse($time),$candidates);}catch(\Throwable $e){return null;}
   usort($valid,fn($a,$b)=>$a->getTimestamp()<=>$b->getTimestamp());$times[]=$valid[0];
  }
  usort($times,fn($a,$b)=>$a->getTimestamp()<=>$b->getTimestamp());return end($times)->toIso8601String();
 }
 public static function forVisit(array $service, string $type): array {
  $field = $type === 'appointment' ? 'appointmentRequirements' : 'walkinRequirements';
  $requirements = $service[$field] ?? $service['requirements'] ?? [];
  if ($type !== 'appointment' || !is_array($requirements)) return $requirements;
  return array_values(array_filter($requirements, fn($label) => !self::isVisitorPaymentProofRequirement($label)));
 }
 public static function onlyPaymentProofRequirements(array $service, string $type): bool {
  if ($type !== 'appointment') return false;
  $field='appointmentRequirements';$requirements=$service[$field]??$service['requirements']??null;
  if (!is_array($requirements)) return false;
  $requirements=array_values(array_filter(array_map(fn($label)=>is_string($label)?trim($label):'', $requirements),fn($label)=>$label!==''));
  return count($requirements)>0&&!count(array_filter($requirements,fn($label)=>!self::isVisitorPaymentProofRequirement($label)));
 }
 /** Payment receipts are recorded by OSS staff, never uploaded by appointment visitors. */
 private static function isVisitorPaymentProofRequirement(mixed $label): bool {
  if (!is_string($label)) return false;
  $normalized = mb_strtolower(trim(preg_replace('/\\s+/u', ' ', $label)));
  return (bool) preg_match('/^(?:proof of (?:payment|fee payment)|payment (?:proof|receipt|confirmation)|receipt of payment|official receipt)(?:\\s*(?:\\(|:|-).*?)?$/u', $normalized);
 }
}
