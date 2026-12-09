<?php
namespace App\Support;
use Illuminate\Support\Facades\{DB,Schema};
use Carbon\CarbonImmutable;

final class ArtaSnapshot {
 public static function forService(string $key): ?array {
  if(!Schema::hasTable('service_catalog')) return null;
  $service=json_decode(DB::table('service_catalog')->where('key',$key)->value('payload')??'{}',true)??[];
  $a=$service['arta']??null;
  if(!is_array($a))return null;
  $localMock=ArtaReadiness::isLocalMockMode();
  $reference=$a['charterReference']??null;$verifiedAt=$a['standardsVerifiedAt']??null;
  $period=$a['processingTime']??null;
  if(is_int($period))$periodString=(string)$period;
  elseif(is_string($period)&&preg_match('/^[0-9]+$/',$period))$periodString=ltrim($period,'0')?:'0';
  else return null;
  $safeMaximum='9007199254740991';
  if(strlen($periodString)>strlen($safeMaximum)||(strlen($periodString)===strlen($safeMaximum)&&strcmp($periodString,$safeMaximum)>0)||(int)$periodString<1)return null;
  $officialStandards=($a['standardsVerified']??false)===true&&is_string($verifiedAt)&&$verifiedAt!=='';
  if((!$officialStandards&&!$localMock)||!is_string($reference)||mb_strlen(trim($reference))<10||!in_array($a['classification']??null,['Simple','Complex','Highly Technical'],true)||!in_array($a['processingUnit']??null,['Minutes','Hours','Working Days'],true))return null;
  $effectiveDate=$a['effectiveDate']??null;
  if(!is_string($effectiveDate)||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$effectiveDate)||!checkdate((int)substr($effectiveDate,5,2),(int)substr($effectiveDate,8,2),(int)substr($effectiveDate,0,4)))return null;
  if($effectiveDate>CarbonImmutable::now('Asia/Manila')->toDateString())return null;
  $snapshot=['serviceKey'=>$key,'classification'=>$a['classification'],'processingTime'=>(int)$periodString,'processingUnit'=>$a['processingUnit'],'charterReference'=>trim($reference),'standardsVerifiedAt'=>$officialStandards?$verifiedAt:null,'paymentRequirement'=>in_array($a['paymentRequirement']??null,['required','not_required'],true)?$a['paymentRequirement']:'unverified'];
  $snapshot['effectiveDate']=$effectiveDate;
  // Capture configuration at registration so later policy/calendar edits cannot
  // establish a different first deadline for an already registered visit.
  $settingsPayload=Schema::hasTable('shared_system_settings')
   ? json_decode(DB::table('shared_system_settings')->where('id',1)->value('payload')??'{}',true)
   : [];
  $settings=is_array($settingsPayload)?$settingsPayload:[];
  $charter=is_array($settings['citizensCharter']??null)?$settings['citizensCharter']:[];
  $charterStatus=ArtaReadiness::charterStatus($charter,CarbonImmutable::now('Asia/Manila')->toDateString());
  $charterVerified=$charterStatus['ready'];
  $charterUsable=$charterVerified||($localMock&&$charterStatus['localTestReady']);
  $document=$a['charterDocumentSnapshot']??null;
  $documentMatches=$charterUsable&&ArtaReadiness::charterSnapshotMatches($document,$charterStatus['document'],$localMock);
  if(!$charterUsable||!$documentMatches)return null;
  $calendar=[];
  if(Schema::hasTable('office_calendar')){
   $calendarPayload=json_decode(DB::table('office_calendar')->where('id',1)->value('payload')??'{}',true);
   $rawVersions=is_array($calendarPayload)?($calendarPayload['artaCalendars']??[]):[];
   if(is_array($rawVersions)&&!array_filter($rawVersions,fn($version)=>!is_array($version)))$calendar=PhilippineHolidayCalendar::applyToArtaVersions($rawVersions);
  }
  $snapshot['readinessVersion']=2;
  $snapshot['institutionalDataSource']=$localMock?'local_mock':'official';
  $snapshot['citizenCharterVerified']=$charterVerified;
  $snapshot['charterDocumentMatches']=$documentMatches;
  $snapshot['calendarVersions']=$calendar;
  // Counting rules are institution-wide and frozen into each new transaction.
  // Never trust legacy or per-service catalog values for deadline calculation.
  $snapshot['countingPolicy']=ArtaCountingPolicy::transactionSnapshot();
  if(isset($snapshot['countingPolicy']['deadlineCalculationVersion']))$snapshot['deadlineCalculationVersion']=$snapshot['countingPolicy']['deadlineCalculationVersion'];
  $eligibility=$a['extensionEligibility']??null;
  if(is_array($eligibility)&&($eligibility['eligible']??false)===true&&($eligibility['verified']??false)===true&&in_array($eligibility['noticeMethod']??null,['signed','alternative'],true)&&is_string($eligibility['charterReference']??null)&&mb_strlen(trim($eligibility['charterReference']))>=10&&is_string($eligibility['approvalReference']??null)&&mb_strlen(trim($eligibility['approvalReference']))>=8&&is_string($eligibility['effectiveDate']??null)&&preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$eligibility['effectiveDate'])&&checkdate((int)substr($eligibility['effectiveDate'],5,2),(int)substr($eligibility['effectiveDate'],8,2),(int)substr($eligibility['effectiveDate'],0,4))&&$eligibility['effectiveDate']<=CarbonImmutable::now('Asia/Manila')->toDateString()){
   $snapshot['extensionEligibility']=$eligibility;
  }
  return $snapshot;
 }
}
