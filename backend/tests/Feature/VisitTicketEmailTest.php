<?php
use App\Jobs\SendVisitTicket;
use App\Support\OfficeMail;
use Illuminate\Support\Facades\Mail;

it('discards previously queued ticket emails',function(){
 Mail::fake();
 (new SendVisitTicket(['email'=>'visitor@gmail.com','source'=>'Walk-in']))->handle();
 (new SendVisitTicket(['email'=>'visitor@gmail.com','source'=>'Appointment']))->handle();
 Mail::assertNothingSent();Mail::assertNothingQueued();
});
it('uses the cancellation email layout for appointment updates and preserves guidelines',function(){
 foreach(['Appointment confirmation','Appointment rescheduled','Appointment reminder','Appointment cancelled'] as $title){
  $body="Hi Visitor,\n\nYour appointment update.\n\nService: Good Moral\nDate: October 21, 2026\nTime: 10:00 AM\nVisit ID: VIS-TEST\n\nBring required documents.\n\nArrival guidelines\nArrive on time.\nBring <original> documents.\n\nOffice of Student Services";
  $html=OfficeMail::html($title,$body);
  expect($html)->toContain($title,'Good Moral','10:00 AM','VIS-TEST','Arrival guidelines','Bring &lt;original&gt; documents.')->not->toContain('ticket-number','ticket-stub','ticket-v2','Bring <original>');
 }
});
it('retains browser appointment ticket rendering',function(){
 $ticket=['visitId'=>null,'code'=>'APT-TEST','name'=>'Visitor','service'=>'Good Moral','status'=>'Requested','createdAt'=>'2026-10-21T08:00:00+08:00'];
 $html=view('tickets.appointment',['ticket'=>$ticket,'logoSrc'=>'../Landing/uniserve.png'])->render();
 expect($html)->toContain('ticket-v2-card','APT-TEST','Pending','Requested');
});

it('loads the UniServe logo from HTTPS without attaching it to emails',function(){
 config(['mail.default'=>'array']);
 \App\Support\OfficeMail::send('visitor@gmail.com','Your verification code','Enter your code.','123456');
 $message=Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 expect($message->getHtmlBody())->toContain('https://oss.uniserve.vercel.app/Landing/uniserve.png')->not->toContain('cid:');
 expect($message->getAttachments())->toHaveCount(0);
});
it('uses a readable email brand block with the original UniServe logo',function(){
 $html=OfficeMail::html('Appointment confirmation','Your appointment is confirmed.');
 expect($html)->toContain('Landing/uniserve.png','width="64" height="64"','font-size:12px;line-height:18px','color:#475467','Office of Student Services')->not->toContain('uniserve-outlined');
});
it('shows the request reference as a simple bold value in appointment request emails',function(){
 $html=OfficeMail::html('Appointment request received',"Hi Visitor,\n\nYour request is not confirmed yet.\n\nService: Test\nDate: Tomorrow\nTime: 10 AM\nRequest reference: APT-TEST1234\n\nOffice of Student Services");
 expect($html)->toContain('>Request reference</td>','>APT-TEST1234</td>','Your request is not confirmed yet.')->not->toContain('Request reference:', 'border-left:3px solid #800000')->and(substr_count($html,'APT-TEST1234'))->toBe(1);
});
it('highlights the correction and request reference safely',function(){
 $html=OfficeMail::html('Document correction required',"Hi Visitor,\n\nYour document needs a correction. Open Check My Visit to upload a corrected file.\n\nCorrection needed: Add the <required> signature.\nRequest reference: APT-TEST1234\n\nOffice of Student Services");
 expect($html)->toContain('Correction needed: <strong>Add the &lt;required&gt; signature.</strong>','>Request reference</td>','>APT-TEST1234</td>')->not->toContain('Request reference:', 'Add the <required>','border-left:3px solid #a16207','border-left:3px solid #800000');
});
it('formats named greetings consistently and escapes names',function(){
 foreach(['Appointment confirmation','Appointment cancelled','Document ready - choose delivery'] as $title){
  $html=OfficeMail::html($title,"Hi <Visitor>,\n\nYour update.\n\nVisit ID: VIS-TEST");
  expect($html)->toContain('Hi <strong>&lt;Visitor&gt;</strong>,','margin:0 0 10px','Your update.')->not->toContain('<strong><Visitor></strong>');
 }
});
