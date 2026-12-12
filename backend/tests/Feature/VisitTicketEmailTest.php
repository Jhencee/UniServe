<?php
use App\Support\OfficeMail;
use App\Support\VisitTicketPdf;
use Illuminate\Support\Facades\Mail;

it('attaches the generated pass to the existing office email service',function(){
 config(['mail.default'=>'array']);
 OfficeMail::send('visitor@university.edu.ph','Walk-in ticket pass','Your pass is ready.','',null,['name'=>'UniServe-VIS-TEST-ticket.pdf','mime'=>'application/pdf','content'=>VisitTicketPdf::walkIn(['visitId'=>'VIS-TEST','number'=>'A-001','serviceLabel'=>'Good Moral Character','status'=>'Waiting','createdAt'=>'2026-10-21T08:00:00+08:00'])]);
 $message=Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 $attachment=$message->getAttachments()[0];$pdf=$attachment->getBody();
 expect(array_values($message->getTo())[0]->getAddress())->toBe('visitor@university.edu.ph')->and($message->getAttachments())->toHaveCount(1)->and($attachment->getFilename())->toBe('UniServe-VIS-TEST-ticket.pdf')->and($attachment->getContentType())->toBe('application/pdf')->and($pdf)->toStartWith('%PDF-1.4')->toContain('VIS-TEST','A-001','Good Moral Character','QUEUE','OSS counter','xref','startxref');
 $offset=(int)substr($pdf,strpos($pdf,"startxref\n")+10);expect(substr($pdf,$offset,4))->toBe('xref');
 $xrefEnd=strpos($pdf,'trailer',$offset);$xrefLines=preg_split('/\r?\n/',substr($pdf,$offset,$xrefEnd-$offset));
 for($object=1;$object<=6;$object++){$objectOffset=(int)substr($xrefLines[$object+2],0,10);expect(substr($pdf,$objectOffset))->toStartWith($object.' 0 obj');}
});
it('generates visibly different pending and confirmed appointment ticket PDFs',function(){
 $pending=VisitTicketPdf::appointment(['visitId'=>null,'requestReference'=>'APT-PENDING-42','name'=>'Sample Visitor','service'=>'Good Moral','status'=>'Requested','date'=>'2026-10-22','time'=>'10:30','createdAt'=>'2026-10-21T08:00:00+08:00']);
 $confirmed=VisitTicketPdf::appointment(['visitId'=>'VIS-42','requestReference'=>'APT-42','name'=>'Sample Visitor','service'=>'Good Moral','status'=>'Booked','date'=>'2026-10-22','time'=>'10:30','createdAt'=>'2026-10-21T08:00:00+08:00']);
 expect($pending)->toContain('AWAITING SCHEDULE CONFIRMATION','Pending approval','APT-PENDING-42','Oct 22, 2026','pending staff approval')->not->toContain('Confirmed appointment')
  ->and($confirmed)->toContain('Confirmed appointment','SCHEDULED','VIS-42','APT-42')->not->toContain('AWAITING SCHEDULE CONFIRMATION','Pending approval');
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

it('loads the UniServe logo from HTTPS without inline embedding',function(){
 config(['mail.default'=>'array']);
 \App\Support\OfficeMail::send('visitor@gmail.com','Your verification code','Enter your code.','123456');
 $message=Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 expect($message->getHtmlBody())->toContain('https://oss.uniserve.vercel.app/Landing/uniserve.png')->not->toContain('cid:');
 expect($message->getAttachments())->toHaveCount(0);
});
it('sends a readable plain-text alternative with the same content and footer',function(){
 config(['mail.default'=>'array']);
 OfficeMail::send('visitor@gmail.com','Appointment update',"Hi Visitor,\n\nYour appointment is confirmed.\n\nService: Student ID\n\nArrival Guidelines\nArrive on time.\nBring your valid ID.\n\nOffice of Student Services");
 $message=Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
 expect($message->getTextBody())->toContain('Appointment update','Hi Visitor','Student ID','Arrival Guidelines','• Arrive on time.','• Bring your valid ID.','Office of Student Services')->not->toContain('<html','<li');
});
it('uses a readable email brand block with the original UniServe logo',function(){
 $html=OfficeMail::html('Appointment confirmation','Your appointment is confirmed.');
 expect($html)->toContain('Landing/uniserve.png','width="64" height="64"','font-size:12px;line-height:18px','color:#475467','Office of Student Services')->not->toContain('uniserve-outlined');
});
it('renders the three ticket pass emails with the same aligned label and value structure',function(){
 $cases=[
  ['Walk-in Ticket Pass',"Your walk-in visit is registered. Keep this pass and present it at the OSS counter when your queue number is called.\n\nService: Good Moral Character\nVisit ID: VIS-123456\nQueue number: A-014\n\nOffice of Student Services",['Walk-in Ticket Pass','Service','Good Moral Character','Visit ID','VIS-123456','Queue number','A-014']],
  ['Appointment Request Pass',"Your appointment request has been received. Please wait for confirmation before visiting the OSS.\n\nStatus: Pending Confirmation\nService: Good Moral Character\nRequested date: Dec 10, 2026\nRequested time: 2:00 PM\nRequest reference: APT-ABC234",['Appointment Request Pass','Pending Confirmation','Requested date','Dec 10, 2026','Requested time','2:00 PM','Request reference','APT-ABC234','wait for confirmation before visiting the OSS']],
  ['Appointment Ticket Pass',"Your appointment has been confirmed. Please present this pass when visiting the OSS at your scheduled date and time.\n\nStatus: Confirmed\nService: Good Moral Character\nAppointment date: Dec 10, 2026\nAppointment time: 2:00 PM\nVisit ID: VIS-654321\nRequest reference: APT-ABC234\n\nOffice of Student Services",['Appointment Ticket Pass','Confirmed','Appointment date','Dec 10, 2026','Appointment time','2:00 PM','Visit ID','VIS-654321','Request reference','APT-ABC234','Your appointment has been confirmed']],
 ];
 foreach($cases as [$title,$body,$expected]){
  $html=OfficeMail::html($title,$body);
  foreach($expected as $text)expect($html)->toContain($text);
  expect($html)->toContain('width:40%;','width:60%;','text-align:right','font-weight:normal','font-weight:bold','Office of Student Services','This is an automated UniServe email. If you did not request it, you can ignore it.');
 }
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
