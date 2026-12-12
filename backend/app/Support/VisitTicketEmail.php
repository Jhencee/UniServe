<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

class VisitTicketEmail
{
    public static function queueWalkIn(array $queue): string
    {
        $visitId=(string)($queue['visitId']??'');
        if($visitId===''||empty($queue['email']))return 'unavailable';
        $body='Hi '.($queue['name']??'Visitor').",\n\nYour walk-in visit is registered. Keep this pass and present it at the OSS counter when your queue number is called.\n\nService: ".($queue['serviceLabel']??'')."\nVisit ID: ".$visitId."\nQueue number: ".($queue['number']??'')."\n\nOffice of Student Services";
        $attachment=['name'=>'UniServe-'.$visitId.'-ticket.pdf','mime'=>'application/pdf','content'=>VisitTicketPdf::walkIn($queue)];
        return self::insert($visitId,$queue['email'],'Walk-in Ticket Pass',$body,'walkin-ticket',$attachment);
    }

    public static function queueAppointment(array $appointment): string
    {
        $visitId=(string)($appointment['visitId']??$appointment['requestReference']??'');
        if($visitId===''||empty($appointment['email']))return 'unavailable';
        $scheduled=in_array($appointment['status']??'Requested',['Booked','Checked-in','Rescheduled'],true);
        $date=!empty($appointment['date'])?\Carbon\CarbonImmutable::parse($appointment['date'],'Asia/Manila')->format('M j, Y'):'';
        $time=(!empty($appointment['date'])&&!empty($appointment['time']))?\Carbon\CarbonImmutable::parse($appointment['date'].' '.$appointment['time'],'Asia/Manila')->format('g:i A'):'';
        $status=match($appointment['status']??'Requested'){'Booked'=>'Confirmed','Checked-in'=>'Checked in','Rescheduled'=>'Rescheduled',default=>'Pending Confirmation'};
        $intro=match($appointment['status']??'Requested'){
            'Booked'=>'Your appointment has been confirmed. Please present this pass when visiting the OSS at your scheduled date and time.',
            'Checked-in'=>'Your appointment is checked in. Please follow the OSS staff instructions for your visit.',
            'Rescheduled'=>'Your appointment has been confirmed for its updated date and time. Please present this pass when visiting the OSS.',
            default=>'Your appointment request has been received. Please wait for confirmation before visiting the OSS.',
        };
        $details=$scheduled
            ? "Status: ".$status."\nService: ".($appointment['service']??'')."\nAppointment date: ".($date?:'Not provided')."\nAppointment time: ".($time?:'Not provided')
            : "Status: Pending Confirmation\nService: ".($appointment['service']??'')."\nRequested date: ".($date?:'Not provided')."\nRequested time: ".($time?:'Not provided');
        if(!$scheduled){
            if(!empty($appointment['requestReference']))$details.="\nRequest reference: ".$appointment['requestReference'];
            elseif(!empty($appointment['visitId']))$details.="\nVisit ID: ".$appointment['visitId'];
        }
        else {
            if(!empty($appointment['visitId']))$details.="\nVisit ID: ".$appointment['visitId'];
            if(!empty($appointment['requestReference']))$details.="\nRequest reference: ".$appointment['requestReference'];
        }
        $body='Hi '.($appointment['name']??'Visitor').",\n\n".$intro."\n\n".$details."\n\nOffice of Student Services";
        $attachment=['name'=>'UniServe-'.$visitId.'-ticket.pdf','mime'=>'application/pdf','content'=>VisitTicketPdf::appointment($appointment)];
        return self::insert($visitId,$appointment['email'],$scheduled?'Appointment Ticket Pass':'Appointment Request Pass',$body,'appointment-ticket',$attachment);
    }

    private static function insert(string $visitId,string $email,string $subject,string $body,string $kind,?array $attachment=null): string
    {
        $dedup=hash('sha256',$kind.'|'.$visitId);
        DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($email,$subject,$body,$attachment)+[
            'visit_id'=>$visitId,'scheduled_at'=>now(),'send_at'=>now(),'kind'=>$kind,'dedup_key'=>$dedup,'actor_id'=>'visitor','created_at'=>now(),'updated_at'=>now(),
        ]);
        return self::status($kind,$visitId);
    }

    public static function status(string $kind,string $visitId): string
    {
        $status=DB::table('notification_outbox')->where('dedup_key',hash('sha256',$kind.'|'.$visitId))->value('status');
        return in_array($status,['pending','sending'],true)?'queued':($status==='sent'?'sent':($status==='failed'?'failed':'unavailable'));
    }
}
