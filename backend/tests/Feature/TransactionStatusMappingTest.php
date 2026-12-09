<?php
use App\Support\TransactionStatus;
it('maps existing request states without inferring a transaction state from a queue or appointment state',function(){
 foreach(['Pending'=>'Pending','Awaiting Compliance'=>'Awaiting Requirements','Under Review'=>'Under Review','In Progress'=>'In Progress','Approved'=>'Approved','For Release'=>'Ready for Release','Released'=>'Completed','Completed'=>'Completed','Declined'=>'Disapproved','Cancelled'=>'Cancelled'] as $from=>$to)expect(TransactionStatus::label($from))->toBe($to);
 foreach([null,'Resolved','Closed by Admin','No-show','Checked-in','Serving','Waiting','Unfinished','Unrecognized'] as $state)expect(TransactionStatus::label($state))->toBeNull();
});
