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
  $duration=ArtaDuration::normalize($a['processingDuration']??null,$a['processingTime']??null,$a['processingUnit']??null);
  if($duration===null||!ArtaDuration::isPositive($duration))return null;
  $officialStandards=($a['standardsVerified']??false)===true&&is_string($verifiedAt)&&$verifiedAt!=='';
  if((!$officialStandards&&!$localMock)||!is_string($reference)||mb_strlen(trim($reference))<10||!in_array($a['classification']??null,['Simple','Complex','Highly Technical'],true))return null;
  if((ArtaReadiness::statutoryLimitStatus($a['classification'],$duration)['assessment']??null)==='exceeds_cap')return null;
  $effectiveDate=$a['effectiveDate']??null;
  if(!is_string($effectiveDate)||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$effectiveDate)||!checkdate((int)substr($effectiveDate,5,2),(int)substr($effectiveDate,8,2),(int)substr($effectiveDate,0,4)))return null;
  if($effectiveDate>CarbonImmutable::now('Asia/Manila')->toDateString())return null;
  [$legacyTime,$legacyUnit]=ArtaDuration::legacyPair($duration);
  $snapshot=['serviceKey'=>$key,'classification'=>$a['classification'],'processingTime'=>$legacyTime,'processingUnit'=>$legacyUnit,'processingDuration'=>$duration,'charterReference'=>trim($reference),'standardsVerifiedAt'=>$officialStandards?$verifiedAt:null,'paymentRequirement'=>in_array($a['paymentRequirement']??null,['required','not_required'],true)?$a['paymentRequirement']:'unverified'];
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
  // Preserve the service procedure and public charter reference as configured at intake.
  // Informational only: deadlines continue to use the prescribed processing period above.
  // Copied forward with the snapshot, so later catalog edits never rewrite history.
  $snapshot['procedureSnapshotVersion']=1;
  $snapshot['transactionType']=in_array($a['transactionType']??null,['G2C','G2B','G2G'],true)?$a['transactionType']:null;
  // RA 11032 §10 coverage is a service-level determination by OSS; when not recorded it stays unknown (never assumed).
  // Only a determination documented by the OSS/legal authority (who, designation, reference, date, basis) is captured.
  $coverage=is_array($a['automaticApprovalCoverage']??null)?$a['automaticApprovalCoverage']:null;
  $documented=$coverage&&in_array($coverage['status']??null,['covered_original_application','not_covered'],true)
   &&mb_strlen(trim((string)($coverage['authorityName']??'')))>=3&&mb_strlen(trim((string)($coverage['authorityDesignation']??'')))>=3
   &&mb_strlen(trim((string)($coverage['validationReference']??'')))>=8&&is_string($coverage['determinationDate']??null)&&mb_strlen(trim((string)($coverage['basis']??'')))>=10
   &&(($coverage['status']==='not_covered')||in_array($coverage['category']??null,['license','clearance','permit','certification','authorization'],true));
  $snapshot['automaticApprovalCoverage']=$documented?array_intersect_key($coverage,array_flip(['status','category','authorityName','authorityDesignation','validationReference','determinationDate','basis','recordedBy','recordedAt'])):null;
  $snapshot['whoMayAvail']=is_string($a['whoMayAvail']??null)&&trim($a['whoMayAvail'])!==''?trim($a['whoMayAvail']):null;
  foreach(['procedures'=>5000,'fees'=>2000,'personnel'=>2000,'charterPageReference'=>300] as $field=>$max){
   $value=$a[$field]??'';
   $snapshot[$field]=is_string($value)?mb_substr($value,0,$max):'';
  }
  $snapshot['charterDocument']=array_intersect_key(is_array($document)?$document:[],array_flip(['documentTitle','edition','effectiveDate','officialUrl']));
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
  $eligibilityDate=is_array($eligibility)?($eligibility['effectiveDate']??null):null;
  $eligibilityDateValid=is_string($eligibilityDate)&&preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$eligibilityDate)&&checkdate((int)substr($eligibilityDate,5,2),(int)substr($eligibilityDate,8,2),(int)substr($eligibilityDate,0,4))&&$eligibilityDate<=CarbonImmutable::now('Asia/Manila')->toDateString();
  $eligibilityEvidence=is_array($eligibility)&&($eligibility['verified']??false)===true&&is_string($eligibility['charterReference']??null)&&mb_strlen(trim($eligibility['charterReference']))>=10&&is_string($eligibility['approvalReference']??null)&&mb_strlen(trim($eligibility['approvalReference']))>=8&&$eligibilityDateValid;
  $extensionEligible=$eligibilityEvidence&&($eligibility['eligible']??false)===true&&in_array($eligibility['noticeMethod']??null,['signed','alternative'],true);
  $extensionIneligible=$eligibilityEvidence&&($eligibility['eligible']??false)===false&&($eligibility['ineligibleConfirmed']??false)===true;
  if($extensionEligible||$extensionIneligible){
   $snapshot['extensionEligibility']=array_intersect_key($eligibility,array_flip(['eligible','ineligibleConfirmed','verified','charterReference','approvalReference','effectiveDate','noticeMethod','recordedById','recordedBy','recordedAt']));
  }
  return $snapshot;
 }
}
