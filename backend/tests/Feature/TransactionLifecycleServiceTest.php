<?php
use App\Support\TransactionLifecycleService as Lifecycle;
use Illuminate\Support\Facades\{DB,Schema};
beforeEach(function(){
 (require database_path('migrations/2026_10_12_000004_audit_and_notifications.php'))->up();
 (require database_path('migrations/2026_12_04_000002_transaction_lifecycles.php'))->up();
});
afterEach(function(){foreach(['transaction_lifecycles','notification_outbox','system_audit'] as $table)Schema::dropIfExists($table);});
it('serializes transitions and persists the original reference and history',function(){
 Lifecycle::create('queue:1','VIS-1');Lifecycle::create('queue:1','VIS-2');
 $actor=(object)['id'=>'admin','full_name'=>'Admin'];
 $row=Lifecycle::change('queue:1','VIS-2','Pending','Under Review',$actor,null,0);
 expect($row->reference)->toBe('VIS-1')->and($row->status)->toBe('Under Review')->and($row->revision)->toBe(1);
 $history=json_decode($row->history,true);expect($history)->toHaveCount(1)->and($history[0]['from'])->toBe('Pending')->and($history[0]['to'])->toBe('Under Review')->and($history[0]['actorId'])->toBe('admin');
 expect(DB::table('system_audit')->where('action','Transaction status changed')->count())->toBe(1);
});
it('rejects stale and invalid transitions',function(){
 Lifecycle::create('queue:1','VIS-1');$actor=(object)['id'=>'admin','full_name'=>'Admin'];
 Lifecycle::change('queue:1','VIS-1','Pending','Under Review',$actor,null,0);
 try{Lifecycle::change('queue:1','VIS-1','Pending','In Progress',$actor,null,0);$this->fail('Stale revision accepted');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getStatusCode())->toBe(409);}
 try{Lifecycle::change('queue:1','VIS-1','Pending','Released',$actor,null,1);$this->fail('Invalid transition accepted');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getStatusCode())->toBe(409);}
 expect(Lifecycle::read('queue:1')->status)->toBe('Under Review');
});
it('does not invent a previous status or historical transition for older records',function(){
 try{Lifecycle::change('queue:1','VIS-1',null,'Under Review',null);$this->fail('Unknown status accepted');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getStatusCode())->toBe(409);}
 expect(Lifecycle::read('queue:1'))->toBeNull();
});
it('rejects a stale record status even when no lifecycle revision is supplied',function(){
 Lifecycle::create('queue:1','VIS-1');$actor=(object)['id'=>'admin','full_name'=>'Admin'];
 Lifecycle::change('queue:1','VIS-1','Pending','Under Review',$actor);
 try{Lifecycle::change('queue:1','VIS-1','Pending','In Progress',$actor);$this->fail('Stale status accepted');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getStatusCode())->toBe(409);}
 expect(Lifecycle::read('queue:1')->status)->toBe('Under Review');
});
it('accepts documented readiness and fulfillment without invented intermediate events and protects terminal states',function(){
 $actor=(object)['id'=>'admin','full_name'=>'Admin'];
 foreach(['Pending','Under Review'] as $i=>$old){
  $key='queue:direct'.$i;$row=Lifecycle::change($key,'VIS-'.$i,$old,'For Release',$actor,'Document prepared');
  expect($row->revision)->toBe(1)->and(json_decode($row->history,true)[0]['from'])->toBe($old);
  Lifecycle::change($key,'VIS-'.$i,'For Release','Completed',$actor,'Document released');
  try{Lifecycle::change($key,'VIS-'.$i,'Completed','Under Review',$actor);$this->fail('Terminal transition accepted');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){expect($e->getStatusCode())->toBe(409);}
  $direct=Lifecycle::change('queue:fulfilled'.$i,'VIS-F'.$i,$old,'Completed',$actor,'Service fulfilled');expect($direct->status)->toBe('Completed')->and($direct->revision)->toBe(1);
 }
});
