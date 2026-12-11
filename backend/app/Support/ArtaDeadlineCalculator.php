<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Calendar arithmetic against immutable transaction snapshots. Local testing
 * conventions and officially activated policy versions share this calculator.
 */
final class ArtaDeadlineCalculator
{
    /** Calculate one additional equal working-day period from an established deadline. */
    public static function extension(array $originalInput, string $baseDeadline): array
    {
        $service=$originalInput['service']??[];
        if(($service['processingUnit']??null)!=='Working Days')return ['status'=>'unavailable','reason'=>'Extension counting for this unit requires a verified rule.'];
        try {
            $base=self::instant($baseDeadline);
            $allowLocalMock=($service['institutionalDataSource']??null)==='local_mock'&&ArtaReadiness::isLocalMockMode();
            $versions=$originalInput['calendarVersions']??[];
            $duration=ArtaDuration::normalize($service['processingDuration']??null,$service['processingTime']??null,$service['processingUnit']??null);
            if(!$duration||($duration['workingDays']??0)<1||($duration['hours']??0)!==0||($duration['minutes']??0)!==0)return ['status'=>'unavailable','reason'=>'Extension calculation is supported only for a positive working-day service period.'];
            $extensionStart=self::nextWorkingStart($base,$versions,true,$allowLocalMock);
            $calendar=ArtaReadiness::calendarStatus($versions,$extensionStart->toDateString(),$allowLocalMock);
            if(!$calendar['ready']&&!$calendar['localTestReady'])return ['status'=>'unavailable','reason'=>$calendar['reason']??'The captured working calendar is not verified.'];
            $date=$extensionStart->startOfDay();$days=0;$deadline=null;
            for($i=0;$i<3660&&!$deadline;$i++,$date=$date->addDay()){
                $countable=self::intervalsAfterReceipt($date,$extensionStart,self::intervals($date,$versions,true,[],$allowLocalMock));
                if(!$countable)continue;
                if(++$days===$duration['workingDays'])$deadline=end($countable)[1];
            }
            if(!$deadline||$deadline<=$base)return ['status'=>'unavailable','reason'=>'The extension deadline is invalid for the captured working calendar.'];
            return ['status'=>'calculated','deadline'=>$deadline->toIso8601String(),'processingStart'=>$extensionStart->toIso8601String(),'countingPolicyScope'=>'working_day_extension'];
        } catch(InvalidArgumentException $e){return ['status'=>'unavailable','reason'=>$e->getMessage()];}
    }

    /** Measure the original processing interval against an authorized extended deadline. */
    public static function extendedTiming(array $input,string $start,string $deadline): array
    {
        try {
            $from=self::instant($start);$limit=self::instant($deadline);$now=self::instant($input['asOf']??null);
            $completion=isset($input['completedAt'])?self::instant($input['completedAt']):null;
            if($completion&&($completion>$now||$completion<$from))throw new InvalidArgumentException('Completion time requires review.');
            $end=$completion??$now;$versions=$input['calendarVersions']??[];
            $localMock=($input['service']['institutionalDataSource']??null)==='local_mock'&&ArtaReadiness::isLocalMockMode();
            $capturedPolicy=is_array($input['policy']??null)?$input['policy']:[];
            $profile=ArtaCountingPolicy::calculationProfile($capturedPolicy, $localMock, (int)($input['deadlineCalculationVersion']??1));
            if(!$profile)return ['status'=>'unavailable','reason'=>'The captured counting policy is not active for this environment.'];
            $excludeBreaks=($profile['breakTreatment']??null)==='exclude_configured_breaks';
            $suspensions=[];foreach($input['suspensionIntervals']??[] as $interval){$suspensions[]=[self::instant($interval['startAt']??null),self::instant($interval['endAt']??null)];}
            if($suspensions&&(($input['policy']['suspensionRule']??null)!=='qualifying_statutory_intervals_only'))throw new InvalidArgumentException('Suspension deadline treatment requires a supported regulatory rule version.');
            $allowLocalMock=$localMock;
            $durationMetricsSupported=self::durationMetricsSupported($versions,$excludeBreaks);
            return ['status'=>'calculated','elapsedWorkingSeconds'=>$durationMetricsSupported?self::workingSeconds($from,$end,$versions,$excludeBreaks,$suspensions,$allowLocalMock):null,'remainingWorkingSeconds'=>$durationMetricsSupported?($end<$limit?self::workingSeconds($end>$from?$end:$from,$limit,$versions,$excludeBreaks,$suspensions,$allowLocalMock):0):null,'overdueWorkingSeconds'=>$durationMetricsSupported?($end>$limit?self::workingSeconds($limit,$end,$versions,$excludeBreaks,$suspensions,$allowLocalMock):0):null,'durationMetricsStatus'=>$durationMetricsSupported?'available':'unavailable_break_interpretation','overdue'=>$end>$limit];
        } catch(InvalidArgumentException $e){return ['status'=>'unavailable','reason'=>$e->getMessage()];}
    }

    public static function calculate(array $input): array
    {
        $unavailable=static fn(string $reason)=>['status'=>'unavailable','reason'=>$reason];
        $snapshot=$input['service']??null;
        if(!is_array($snapshot)||!isset(ArtaReadiness::STATUTORY_LIMITS[$snapshot['classification']??'']))return $unavailable('Service classification or prescribed period is unverified.');
        $duration=ArtaDuration::normalize($snapshot['processingDuration']??null,$snapshot['processingTime']??null,$snapshot['processingUnit']??null);
        if($duration===null||!ArtaDuration::isPositive($duration))return $unavailable('Service classification or prescribed period is unverified.');
        [$snapshot['processingTime'],$snapshot['processingUnit']]=ArtaDuration::legacyPair($duration);
        $input['service']=$snapshot;
        $units=array_keys(array_filter($duration,static fn($value)=>$value>0));
        $isCompound=count($units)>1;
        $policy=$input['policy']??null;
        $allowLocalMock=($snapshot['institutionalDataSource']??null)==='local_mock'&&ArtaReadiness::isLocalMockMode();
        $calculationVersion=(int)($input['deadlineCalculationVersion']??$snapshot['deadlineCalculationVersion']??1);
        $profile=is_array($policy)?ArtaCountingPolicy::calculationProfile($policy,$allowLocalMock,$calculationVersion):null;
        if(!$profile)return $unavailable('The captured counting policy is not active for this environment.');
        if((!$isCompound&&(!in_array($snapshot['processingUnit']??null,['Minutes','Hours','Working Days'],true)||!is_int($snapshot['processingTime']??null)||$snapshot['processingTime']<1))
            ||($isCompound&&(($profile['assessmentScope']??null)!=='operational'||($profile['durationOrder']??null)!=='working_days_then_hours_then_minutes')))
            return $unavailable('The captured policy does not support this prescribed duration format.');
        $readinessBlockers=ArtaReadiness::deadlineBlockers($input);
        if($readinessBlockers)return $unavailable($readinessBlockers[0]);
            if(!in_array($profile['afterHoursRule']??null,['next_working_interval','legacy'],true))return $unavailable('The captured after-hours counting rule is unsupported.');
        $suspensions=$input['suspensionIntervals']??[];
        if(!is_array($suspensions))return $unavailable('Recorded suspension intervals require review.');
        if($suspensions&&(($policy['suspensionRule']??null)!=='qualifying_statutory_intervals_only'))return $unavailable('Suspension intervals require a supported regulatory rule version.');
        try{$normalized=[];foreach($suspensions as $interval){if(!is_array($interval))throw new InvalidArgumentException('A suspension interval is malformed.');$from=self::instant($interval['startAt']??null);$to=self::instant($interval['endAt']??null);if($to<=$from)throw new InvalidArgumentException('A suspension interval is invalid.');$normalized[]=[$from,$to];}usort($normalized,fn($a,$b)=>$a[0]<=>$b[0]);for($i=1;$i<count($normalized);$i++)if($normalized[$i][0]<$normalized[$i-1][1])throw new InvalidArgumentException('Suspension intervals overlap.');}catch(InvalidArgumentException $e){return $unavailable($e->getMessage());}
        if(($input['evidenceStatus']??null)!=='verified')return $unavailable('Requirements or payment evidence requires review.');
        $payment=$snapshot['paymentRequirement']??'unverified';
        if(!in_array($payment,['required','not_required'],true))return $unavailable('Payment requirement is unverified.');
        try {
            $receipt=self::instant($input['requirementsReceivedAt']??null);
            if($payment==='required'){$paid=self::instant($input['paymentReceivedAt']??null);if($paid>$receipt)$receipt=$paid;}
            $now=self::instant($input['asOf']??null);
            $completion=isset($input['completedAt'])?self::instant($input['completedAt']):null;
            if($receipt>$now||($completion&&$completion>$now))return $unavailable('A recorded event occurs after the observation time.');
            if($completion&&$completion<$receipt)return $unavailable('Completion precedes receipt evidence.');
            $versions=$input['calendarVersions']??[];
            if(!is_array($versions)||!$versions)return $unavailable('A verified working calendar is required.');
            foreach($versions as $version)if(!is_array($version))return $unavailable('Working calendar versions require review.');
            usort($versions,fn($a,$b)=>strcmp($a['effectiveDate']??'',$b['effectiveDate']??''));
            $excludeBreaks=($profile['breakTreatment']??null)==='exclude_configured_breaks';
            $dates=[];foreach($versions as $version){$effective=$version['effectiveDate']??'';if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$effective)||!checkdate((int)substr($effective,5,2),(int)substr($effective,8,2),(int)substr($effective,0,4))||isset($dates[$effective]))return $unavailable('Working calendar effective dates require review.');$dates[$effective]=true;}
            $legacyWorkingDay=($profile['afterHoursRule']??null)==='legacy'&&($duration['workingDays']??0)>0&&($duration['hours']??0)===0&&($duration['minutes']??0)===0;
            $start=$legacyWorkingDay?$receipt:self::firstWorkingInstantOnOrAfter($receipt,$versions,$excludeBreaks,$normalized,$allowLocalMock);
            $deadline=null;
            $cursor=$start;
            if(($duration['workingDays']??0)>0){
                $excludeReceiptDate=($profile['assessmentScope']??null)==='operational'
                    ||(($profile['receiptDayRule']??null)==='exclude_receipt_date'&&empty($input['countReceiptDateForPeriod']));
                $date=$receipt->startOfDay();if($excludeReceiptDate)$date=$date->addDay();$days=0;
                for($i=0;$i<3660&&!$deadline;$i++,$date=$date->addDay()){
                    $intervals=self::intervals($date,$versions,$excludeBreaks,$normalized,$allowLocalMock);
                    $intervals=self::intervalsAfterReceipt($date,$receipt,$intervals);
                    if(!$intervals)continue;
                    if(++$days===$duration['workingDays'])$deadline=end($intervals)[1];
                }
                if(!$deadline)return $unavailable('No deadline can be established from the configured working calendar.');
                $cursor=$deadline;
            }
            $remaining=(($duration['hours']??0)*3600)+(($duration['minutes']??0)*60);
            if($remaining>0)$deadline=self::advanceWorkingSeconds($cursor,$remaining,$versions,$excludeBreaks,$normalized,$allowLocalMock);
            elseif(!$deadline)$deadline=$cursor;
            if(!$start||!$deadline)return $unavailable('No deadline can be established from the configured calendar.');
            if($deadline<$receipt)return $unavailable('The configured counting policy would place the deadline before complete-request receipt.');
            $statutoryAssessment=self::statutoryLimitAssessment($snapshot,$receipt,$deadline,$versions,$profile,$allowLocalMock,$normalized,$input);
            $durationMetricsSupported=self::durationMetricsSupported($versions,$excludeBreaks);
            $end=$completion??$now;
            $elapsed=$durationMetricsSupported?self::workingSeconds($start,$end,$versions,$excludeBreaks,$normalized,$allowLocalMock):null;
            $remainingSeconds=$durationMetricsSupported?($end<$deadline?self::workingSeconds($end>$start?$end:$start,$deadline,$versions,$excludeBreaks,$normalized,$allowLocalMock):0):null;
            $overdueSeconds=$durationMetricsSupported?($end>$deadline?self::workingSeconds($deadline,$end,$versions,$excludeBreaks,$normalized,$allowLocalMock):0):null;
            return ['status'=>'calculated','prescribedDeadlineStatus'=>'calculated','countingPolicyScope'=>$profile['assessmentScope']??'unavailable','processingStart'=>$start->toIso8601String(),'receiptAt'=>$receipt->toIso8601String(),'deadline'=>$deadline->toIso8601String(),'statutoryLimitAssessment'=>$statutoryAssessment,'completedAt'=>$completion?->toIso8601String(),'elapsedWorkingSeconds'=>$durationMetricsSupported?$elapsed:null,'remainingWorkingSeconds'=>$durationMetricsSupported?$remainingSeconds:null,'overdueWorkingSeconds'=>$durationMetricsSupported?$overdueSeconds:null,'durationMetricsStatus'=>$durationMetricsSupported?'available':'unavailable_break_interpretation','overdue'=>$end>$deadline,'service'=>$snapshot,'policy'=>$policy,'calendarVersions'=>$versions];
        } catch(InvalidArgumentException $e){return $unavailable($e->getMessage());}
    }

    private static function instant(?string $value): CarbonImmutable
    {
        if(!$value)throw new InvalidArgumentException('A required event timestamp is unavailable.');
        try{return CarbonImmutable::parse($value)->setTimezone('Asia/Manila');}catch(\Throwable $e){throw new InvalidArgumentException('An event timestamp is invalid.');}
    }

    private static function intervals(CarbonImmutable $date,array $versions,bool $excludeBreaks=true,array $suspensions=[],bool $allowLocalMock=false): array
    {
        $ymd=$date->toDateString();$calendar=null;
        foreach($versions as $version)if(($version['effectiveDate']??'9999-99-99')<=$ymd)$calendar=$version;
        if(!$calendar||((($calendar['verified']??false)!==true)&&!$allowLocalMock)||($calendar['timezone']??null)!=='Asia/Manila')throw new InvalidArgumentException('The applicable working calendar is unverified.');
        if(!is_array($calendar['weekly']??null)||count($calendar['weekly'])!==7||!is_array($calendar['breaks']??null)||!is_array($calendar['days']??null))throw new InvalidArgumentException('The applicable working calendar is incomplete.');
        $day=$calendar['days'][$ymd]??null;
        if(in_array($day['type']??null,['holiday','closed'],true))return [];
        $weekly=$calendar['weekly']??[];$entry=in_array($day['type']??null,['open','special'],true)?$day:($weekly[$date->dayOfWeek]??null);
        if(!$entry||(!isset($day['type'])&&empty($entry['open'])))return [];
        $parse=static function($time)use($date){if(!is_string($time)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$time))throw new InvalidArgumentException('Working hours are incomplete.');return $date->setTimeFromTimeString($time);};
        $start=$parse($entry['start']??null);$end=$parse($entry['end']??null);if($start>=$end)throw new InvalidArgumentException('Working hours are invalid.');
        $intervals=[[$start,$end]];
        // Saved version-1 deadline inputs retain their prior break treatment.
        // New calculations use version 2 and count breaks as part of working time.
        if($excludeBreaks)foreach($calendar['breaks']??[] as $break){$bs=$parse($break['start']??null);$be=$parse($break['end']??null);if($bs>=$be)throw new InvalidArgumentException('Working breaks are invalid.');$next=[];foreach($intervals as [$a,$b]){if($be<=$a||$bs>=$b){$next[]=[$a,$b];continue;}if($bs>$a)$next[]=[$a,$bs];if($be<$b)$next[]=[$be,$b];}$intervals=$next;}
        foreach($suspensions as [$suspensionStart,$suspensionEnd]){$next=[];foreach($intervals as [$a,$b]){if($suspensionEnd<=$a||$suspensionStart>=$b){$next[]=[$a,$b];continue;}if($suspensionStart>$a)$next[]=[$a,$suspensionStart];if($suspensionEnd<$b)$next[]=[$suspensionEnd,$b];}$intervals=$next;}
        return $intervals;
    }

    /** Remove receipt-day intervals that had already ended when evidence arrived. */
    private static function intervalsAfterReceipt(CarbonImmutable $date,CarbonImmutable $receipt,array $intervals): array
    {
        if($date->toDateString()!==$receipt->toDateString())return $intervals;
        return array_values(array_filter($intervals,static fn(array $interval):bool=>$interval[1]>$receipt));
    }

    private static function firstWorkingInstantOnOrAfter(CarbonImmutable $instant,array $versions,bool $excludeBreaks,array $suspensions,bool $allowLocalMock): CarbonImmutable
    {
        $date=$instant->startOfDay();
        for($i=0;$i<3660;$i++,$date=$date->addDay())foreach(self::intervals($date,$versions,$excludeBreaks,$suspensions,$allowLocalMock) as [$start,$end]){
            if($end<=$instant)continue;
            return $start>$instant?$start:$instant;
        }
        throw new InvalidArgumentException('No next working interval is available on the captured calendar.');
    }

    private static function workingSeconds(CarbonImmutable $from,CarbonImmutable $to,array $versions,bool $excludeBreaks=true,array $suspensions=[],bool $allowLocalMock=false): int
    {
        if($to<=$from)return 0;$date=$from->startOfDay();$total=0;
        for($i=0;$date<=$to->startOfDay()&&$i<3660;$i++,$date=$date->addDay())foreach(self::intervals($date,$versions,$excludeBreaks,$suspensions,$allowLocalMock) as [$a,$b]){$start=$a>$from?$a:$from;$end=$b<$to?$b:$to;if($end>$start)$total+=$end->getTimestamp()-$start->getTimestamp();}
        if($date<=$to->startOfDay())throw new InvalidArgumentException('Calendar range exceeds the supported calculation interval.');
        return $total;
    }

    /** Advance a duration only through the captured open intervals, excluding configured breaks. */
    private static function advanceWorkingSeconds(CarbonImmutable $from,int $seconds,array $versions,bool $excludeBreaks,array $suspensions,bool $allowLocalMock): CarbonImmutable
    {
        if($seconds<1)return $from;
        $date=$from->startOfDay();
        for($i=0;$i<3660;$i++,$date=$date->addDay())foreach(self::intervals($date,$versions,$excludeBreaks,$suspensions,$allowLocalMock) as [$open,$close]){
            $begin=$open>$from?$open:$from;
            if($begin>=$close)continue;
            $available=$close->getTimestamp()-$begin->getTimestamp();
            if($seconds<=$available)return $begin->addSeconds($seconds);
            $seconds-=$available;
        }
        throw new InvalidArgumentException('No deadline can be established from the configured working calendar.');
    }

    private static function durationMetricsSupported(array $versions,bool $excludeBreaks): bool
    {
        if($excludeBreaks)return true; // Historical version 1 excludes configured breaks.
        foreach($versions as $version)if(!empty($version['breaks']))return false;
        return true;
    }

    private static function statutoryLimitAssessment(array $service,CarbonImmutable $receipt,CarbonImmutable $deadline,array $versions,array $profile,bool $allowLocalMock,array $suspensions,array $input): array
    {
        $unit=$service['processingUnit']??null;$maximum=ArtaReadiness::STATUTORY_LIMITS[$service['classification']??'']??null;
        if($unit==='Working Days'){
            $scope=$profile['assessmentScope']??'unresolved';
            if($scope==='local_test_only')return ['status'=>($service['processingTime']??PHP_INT_MAX)<=$maximum?'within_cap':'exceeds_cap','basis'=>'prescribed_working_days','maximumWorkingDays'=>$maximum,'scope'=>'local_test_only','reason'=>'Local testing comparison only; this is not an official statutory assessment.'];
            $within=($service['processingTime']??PHP_INT_MAX)<=$maximum;
            if($within&&($service['classification']??null)==='Highly Technical')return ['status'=>'not_assessed','basis'=>'agency_limit_unverified','maximumWorkingDays'=>$maximum,'scope'=>'unresolved','reason'=>'The agency-prescribed Highly Technical limit may be shorter than 20 working days and has not been verified.'];
            return ['status'=>$within?'within_limit':'exceeds_cap','basis'=>'prescribed_working_days','maximumWorkingDays'=>$maximum,'scope'=>$scope==='officially_confirmed'?'officially_confirmed':'statutory_rule','reason'=>$within?null:'The prescribed Charter period exceeds the statutory working-day limit.'];
        }
        $comparison=$profile['hourMinuteStatutoryComparison']??null;
        if(!$maximum||$comparison!=='deadline_instant_against_working_day_cap'||!in_array($profile['receiptDayRule']??null,['include_receipt_date','exclude_receipt_date'],true))return ['status'=>'not_assessed','basis'=>'unresolved_policy','maximumWorkingDays'=>$maximum,'scope'=>'unresolved','reason'=>'No supported statutory comparison and receipt-day rule are active for this hour or minute deadline.'];
        try{
            $cap=self::workingDayDeadline($receipt,$maximum,$versions,$profile,$allowLocalMock,$suspensions,!empty($input['countReceiptDateForPeriod']));
            $within=$deadline<=$cap;
            return ['status'=>$within?'within_cap':'exceeds_cap','basis'=>$comparison,'maximumWorkingDays'=>$maximum,'statutoryCapDeadline'=>$cap->toIso8601String(),'scope'=>$profile['assessmentScope']??'unknown'];
        }catch(InvalidArgumentException $e){return ['status'=>'not_assessed','basis'=>$comparison,'maximumWorkingDays'=>$maximum,'scope'=>'unresolved','reason'=>$e->getMessage()];}
    }

    private static function workingDayDeadline(CarbonImmutable $receipt,int $days,array $versions,array $profile,bool $allowLocalMock,array $suspensions=[],bool $countReceiptDate=false): CarbonImmutable
    {
        if(!in_array($profile['afterHoursRule']??null,['next_working_interval','legacy'],true))throw new InvalidArgumentException('The captured after-hours counting rule is unsupported.');
        $excludeBreaks=($profile['breakTreatment']??null)==='exclude_configured_breaks';
        $date=$receipt->startOfDay();
        if(($profile['receiptDayRule']??null)==='exclude_receipt_date'&&!$countReceiptDate)$date=$date->addDay();
        $count=0;
        for($i=0;$i<3660;$i++,$date=$date->addDay()){
            $intervals=self::intervals($date,$versions,$excludeBreaks,$suspensions,$allowLocalMock);
            $intervals=self::intervalsAfterReceipt($date,$receipt,$intervals);
            if(!$intervals)continue;
            $count++;
            if($count===$days)return end($intervals)[1];
        }
        throw new InvalidArgumentException('The statutory working-day cap cannot be placed on the captured calendar.');
    }

    private static function nextWorkingStart(CarbonImmutable $after,array $versions,bool $excludeBreaks,bool $allowLocalMock): CarbonImmutable
    {
        $date=$after->startOfDay();
        for($i=0;$i<3660;$i++,$date=$date->addDay())foreach(self::intervals($date,$versions,$excludeBreaks,[],$allowLocalMock) as [$start,$end])if($end>$after&&$start>=$after)return $start;
        throw new InvalidArgumentException('The extension period cannot be placed on the verified working calendar.');
    }
}
