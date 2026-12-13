<?php
use App\Support\ArtaCountingPolicy;
use App\Support\ArtaDeadlineCalculator;

// The calculator reads configuration and readiness services, so it needs the application container.
uses(Tests\TestCase::class);

/**
 * Calculator contract tests.
 *
 * The retired unversioned synthetic policy is no longer accepted. These cases now cover the two policy
 * profiles the calculator honours today:
 *  - legacy snapshots (ArtaCountingPolicy::snapshot() without policyActivation), which must keep the
 *    receipt-day-inclusive counting they were captured under so existing transaction deadlines never move;
 *  - the registered operational policy office-calendar-operational-v1 used for new transactions.
 * Calendar values are synthetic: Mon-Fri 09:00-17:00, 12:00-13:00 break, Wednesday 2026-10-14 a holiday.
 * 2026-10-12 is a Monday.
 */
function deadlineFixture(string $profile = 'operational'): array {
 config(['services.arta_counting_policy_version'=>'office-calendar-operational-v1','services.arta_local_mock_data'=>false]);
 $closed=['open'=>false,'start'=>null,'end'=>null];$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];
 return ['service'=>['classification'=>'Simple','processingDuration'=>['workingDays'=>3,'hours'=>0,'minutes'=>0],'processingTime'=>3,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required'],
  'policy'=>$profile==='legacy'?ArtaCountingPolicy::snapshot():ArtaCountingPolicy::transactionSnapshot(),
  'evidenceStatus'=>'verified','requirementsReceivedAt'=>'2026-10-12T10:00:00+08:00','asOf'=>'2026-10-12T11:00:00+08:00',
  'calendarVersions'=>[['effectiveDate'=>'2026-01-01','verified'=>true,'verificationSource'=>'official','timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[['start'=>'12:00','end'=>'13:00']],'days'=>['2026-10-14'=>['type'=>'holiday','name'=>'Synthetic holiday']]]]];
}
function deadlinePeriod(array $d,string $unit,int $value,string $classification='Simple'): array {
 $key=['Working Days'=>'workingDays','Hours'=>'hours','Minutes'=>'minutes'][$unit];
 $d['service']['classification']=$classification;$d['service']['processingTime']=$value;$d['service']['processingUnit']=$unit;
 $d['service']['processingDuration']=['workingDays'=>0,'hours'=>0,'minutes'=>0];$d['service']['processingDuration'][$key]=$value;
 return $d;
}

it('keeps receipt-day-inclusive counting for legacy transaction snapshots without assuming eight-hour conversions',function($classification,$period,$expected){
 $d=deadlinePeriod(deadlineFixture('legacy'),'Working Days',$period,$classification);
 // A legacy snapshot with no previously established deadline is never recalculated under a newer convention.
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['status'=>'unavailable','reason'=>'This legacy snapshot has no previously established deadline and cannot be recalculated under a newer convention.']);
 // An established legacy deadline is reproduced exactly as captured.
 $d['legacyDeadlineEstablished']=true;
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['status'=>'calculated','countingPolicyScope'=>'legacy_snapshot','processingStart'=>'2026-10-12T10:00:00+08:00','deadline'=>$expected]);
})->with([['Simple',3,'2026-10-15T17:00:00+08:00'],['Complex',7,'2026-10-21T17:00:00+08:00'],['Highly Technical',20,'2026-11-09T17:00:00+08:00'],['Simple',1,'2026-10-12T17:00:00+08:00']]);

it('excludes the receipt date for new operational transactions and skips holidays',function($classification,$period,$expected){
 $result=ArtaDeadlineCalculator::calculate(deadlinePeriod(deadlineFixture(),'Working Days',$period,$classification));
 expect($result)->toMatchArray(['status'=>'calculated','deadline'=>$expected]);
})->with([['Simple',3,'2026-10-16T17:00:00+08:00'],['Complex',7,'2026-10-22T17:00:00+08:00'],['Highly Technical',20,'2026-11-10T17:00:00+08:00'],['Simple',1,'2026-10-13T17:00:00+08:00']]);

it('calculates one equal working-day extension and rejects unverified units',function(){
 $d=deadlineFixture();$base=ArtaDeadlineCalculator::calculate($d)['deadline'];
 expect($base)->toBe('2026-10-16T17:00:00+08:00');
 expect(ArtaDeadlineCalculator::extension($d,$base))->toMatchArray(['status'=>'calculated','processingStart'=>'2026-10-19T09:00:00+08:00','deadline'=>'2026-10-21T17:00:00+08:00']);
 expect(ArtaDeadlineCalculator::extension(deadlinePeriod($d,'Hours',2),$base)['status'])->toBe('unavailable');
});

it('counts working hours across weekends and outside office hours',function(){
 $d=deadlinePeriod(deadlineFixture(),'Hours',2);$d['requirementsReceivedAt']='2026-10-16T16:00:00+08:00';$d['asOf']='2026-10-16T20:00:00+08:00';
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['status'=>'calculated','deadline'=>'2026-10-19T10:00:00+08:00']);
 $d=deadlinePeriod($d,'Minutes',30);$d['requirementsReceivedAt']='2026-10-16T19:00:00+08:00';
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['processingStart'=>'2026-10-19T09:00:00+08:00','deadline'=>'2026-10-19T09:30:00+08:00']);
});

it('requires verified evidence payment policy calendar and counting rules',function(){
 $d=deadlineFixture();unset($d['policy']);expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['evidenceStatus']='conflicting';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['service']['paymentRequirement']='required';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 // Processing starts at the later payment receipt; the payment day is excluded and the Wednesday holiday skipped.
 $d['paymentReceivedAt']='2026-10-13T10:00:00+08:00';$d['asOf']='2026-10-13T11:00:00+08:00';expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-19T17:00:00+08:00');
 $d=deadlineFixture();$d['calendarVersions'][0]['verified']=false;expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['requirementsReceivedAt']='2026-10-13T10:00:00+08:00';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
});

it('keeps deadlines unavailable for an unregistered or altered counting policy',function(){
 $d=deadlineFixture();$d['policy']['version']='unregistered-policy-v9';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['policy']['receiptDayRule']='include_receipt_date';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 // The retired unversioned synthetic policy is no longer accepted.
 $d=deadlineFixture();$d['policy']=['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true];
 expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
});

it('applies suspensions only under the captured qualifying-interval rule',function(){
 $d=deadlinePeriod(deadlineFixture(),'Hours',2);$d['asOf']='2026-10-12T17:00:00+08:00';
 expect($d['policy']['suspensionRule'])->toBe('qualifying_statutory_intervals_only');
 $d['suspensionIntervals']=[['startAt'=>'2026-10-12T10:00:00+08:00','endAt'=>'2026-10-12T12:00:00+08:00']];
 // 10:00-12:00 suspended, 12:00-13:00 break, so two working hours end at 15:00.
 expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-12T15:00:00+08:00');
 $unsupported=$d;unset($unsupported['policy']['suspensionRule']);expect(ArtaDeadlineCalculator::calculate($unsupported)['status'])->toBe('unavailable');
 $other=$d;$other['policy']['suspensionRule']='pause_working_time_within_recorded_intervals';expect(ArtaDeadlineCalculator::calculate($other)['status'])->toBe('unavailable');
 $invalid=$d;$invalid['suspensionIntervals']=[['startAt'=>'2026-10-12T12:00:00+08:00','endAt'=>'2026-10-12T10:00:00+08:00']];expect(ArtaDeadlineCalculator::calculate($invalid)['status'])->toBe('unavailable');
});

it('reports early on-time and late completion without changing transaction status',function($completed,$overdue){
 $d=deadlineFixture();$d['completedAt']=$completed;$d['asOf']='2026-10-20T11:00:00+08:00';$result=ArtaDeadlineCalculator::calculate($d);
 expect($result['deadline'])->toBe('2026-10-16T17:00:00+08:00')->and($result['overdue'])->toBe($overdue)->and($result)->not->toHaveKey('transactionStatus');
})->with([['2026-10-16T16:59:00+08:00',false],['2026-10-16T17:00:00+08:00',false],['2026-10-19T10:00:00+08:00',true]]);

it('uses special days and calendar versions on their effective dates',function(){
 $d=deadlinePeriod(deadlineFixture(),'Hours',3);$d['requirementsReceivedAt']='2026-10-16T16:00:00+08:00';$d['asOf']='2026-10-16T16:00:00+08:00';
 $d['calendarVersions'][0]['days']['2026-10-17']=['type'=>'special','start'=>'10:00','end'=>'12:00'];
 expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-17T12:00:00+08:00');
 unset($d['calendarVersions'][0]['days']['2026-10-17']);$next=$d['calendarVersions'][0];$next['effectiveDate']='2026-10-19';$next['weekly'][1]=['open'=>true,'start'=>'10:00','end'=>'17:00'];$d['calendarVersions'][]=$next;
 expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-19T12:00:00+08:00');
});
