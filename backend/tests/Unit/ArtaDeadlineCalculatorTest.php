<?php
use App\Support\ArtaDeadlineCalculator;

function deadlineFixture(): array {
 $closed=['open'=>false,'start'=>null,'end'=>null];$work=['open'=>true,'start'=>'09:00','end'=>'17:00'];
 return ['service'=>['classification'=>'Simple','processingTime'=>3,'processingUnit'=>'Working Days','paymentRequirement'=>'not_required'],
  'policy'=>['verified'=>true,'startRule'=>'latest_complete_receipt_and_payment','outsideHours'=>'next_working_interval','workingDayRule'=>'receipt_day_inclusive_end_of_day','timeUnitRule'=>'working_minutes','periodLimitVerified'=>true],
  'evidenceStatus'=>'verified','requirementsReceivedAt'=>'2026-10-12T10:00:00+08:00','asOf'=>'2026-10-12T11:00:00+08:00',
  'calendarVersions'=>[['effectiveDate'=>'2026-01-01','verified'=>true,'timezone'=>'Asia/Manila','weekly'=>[$closed,$work,$work,$work,$work,$work,$closed],'breaks'=>[['start'=>'12:00','end'=>'13:00']],'days'=>['2026-10-14'=>['type'=>'holiday','name'=>'Synthetic holiday']]]]];
}
it('calculates one equal synthetic working-day extension and rejects unverified units',function(){
 $d=deadlineFixture();$base=ArtaDeadlineCalculator::calculate($d)['deadline'];
 expect(ArtaDeadlineCalculator::extension($d,$base))->toMatchArray(['status'=>'calculated','processingStart'=>'2026-10-16T09:00:00+08:00','deadline'=>'2026-10-20T17:00:00+08:00']);
 $d['service']['processingUnit']='Hours';expect(ArtaDeadlineCalculator::extension($d,$base)['status'])->toBe('unavailable');
});
it('calculates synthetic inclusive working days without assuming eight-hour conversions',function($classification,$period,$expected){
 $d=deadlineFixture();$d['service']['classification']=$classification;$d['service']['processingTime']=$period;
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['status'=>'calculated','processingStart'=>'2026-10-12T10:00:00+08:00','deadline'=>$expected]);
})->with([['Simple',3,'2026-10-15T17:00:00+08:00'],['Complex',7,'2026-10-21T17:00:00+08:00'],['Highly Technical',20,'2026-11-09T17:00:00+08:00'],['Simple',1,'2026-10-12T17:00:00+08:00']]);
it('counts synthetic working hours across weekends and outside office hours',function(){
 $d=deadlineFixture();$d['service']['processingUnit']='Hours';$d['service']['processingTime']=2;$d['requirementsReceivedAt']='2026-10-16T16:00:00+08:00';
 $d['asOf']='2026-10-16T20:00:00+08:00';
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['status'=>'calculated','deadline'=>'2026-10-19T10:00:00+08:00']);
 $d['service']['processingUnit']='Minutes';$d['service']['processingTime']=30;$d['requirementsReceivedAt']='2026-10-16T19:00:00+08:00';
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['processingStart'=>'2026-10-19T09:00:00+08:00','deadline'=>'2026-10-19T09:30:00+08:00']);
});
it('requires verified evidence payment policy calendar and counting rules',function(){
 $d=deadlineFixture();unset($d['policy']);expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['evidenceStatus']='conflicting';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['service']['paymentRequirement']='required';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d['paymentReceivedAt']='2026-10-13T10:00:00+08:00';$d['asOf']='2026-10-13T11:00:00+08:00';expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-16T17:00:00+08:00');
 $d=deadlineFixture();$d['calendarVersions'][0]['verified']=false;expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['requirementsReceivedAt']='2026-10-13T10:00:00+08:00';expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['service']['processingUnit']='Hours';$d['policy']['periodLimitVerified']=false;expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
});
it('keeps deadlines unavailable for a centrally versioned but unverified policy',function(){
 $d=deadlineFixture();$d['policy']=\App\Support\ArtaCountingPolicy::snapshot();
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['status'=>'unavailable','reason'=>'Applicable processing and counting rules require verification.']);
});
it('applies only an explicitly versioned verified suspension rule and preserves unsupported-policy unavailability',function(){
 $d=deadlineFixture();$d['service']['processingUnit']='Hours';$d['service']['processingTime']=2;
 $d['policy']['suspensionRule']='pause_working_time_within_recorded_intervals';
 $d['requirementsReceivedAt']='2026-10-12T10:00:00+08:00';$d['asOf']='2026-10-12T17:00:00+08:00';
 $d['suspensionIntervals']=[['startAt'=>'2026-10-12T10:00:00+08:00','endAt'=>'2026-10-12T12:00:00+08:00']];
 expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-12T15:00:00+08:00');
 $d['policy']['verified']=false;expect(ArtaDeadlineCalculator::calculate($d)['status'])->toBe('unavailable');
 $d=deadlineFixture();$d['suspensionIntervals']=[['startAt'=>'2026-10-12T10:00:00+08:00','endAt'=>'2026-10-12T12:00:00+08:00']];
 expect(ArtaDeadlineCalculator::calculate($d))->toMatchArray(['status'=>'unavailable','reason'=>'Suspension deadline treatment requires an explicitly verified calculation rule.']);
});
it('reports early on-time and late completion without changing transaction status',function($completed,$overdue){
 $d=deadlineFixture();$d['completedAt']=$completed;$d['asOf']='2026-10-20T11:00:00+08:00';$result=ArtaDeadlineCalculator::calculate($d);
 expect($result['deadline'])->toBe('2026-10-15T17:00:00+08:00')->and($result['overdue'])->toBe($overdue);
})->with([['2026-10-15T16:59:00+08:00',false],['2026-10-15T17:00:00+08:00',false],['2026-10-16T10:00:00+08:00',true]]);
it('uses synthetic special days and calendar versions on their effective dates',function(){
 $d=deadlineFixture();$d['service']['processingUnit']='Hours';$d['service']['processingTime']=3;$d['requirementsReceivedAt']='2026-10-16T16:00:00+08:00';
 $d['asOf']='2026-10-16T16:00:00+08:00';
 $d['calendarVersions'][0]['days']['2026-10-17']=['type'=>'special','start'=>'10:00','end'=>'12:00'];
 expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-17T12:00:00+08:00');
 unset($d['calendarVersions'][0]['days']['2026-10-17']);$next=$d['calendarVersions'][0];$next['effectiveDate']='2026-10-19';$next['weekly'][1]=['open'=>true,'start'=>'10:00','end'=>'17:00'];$d['calendarVersions'][]=$next;
 expect(ArtaDeadlineCalculator::calculate($d)['deadline'])->toBe('2026-10-19T12:00:00+08:00');
});
