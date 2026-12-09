<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

class VisitTicketEmail
{
    public static function queueWalkIn(array $queue): string
    {
        $visitId=(string)($queue['visitId']??'');
        if($visitId===''||empty($queue['email']))return 'unavailable';
        $body='Hi '.($queue['name']??'Visitor').",\n\nYour walk-in visit is registered. Show your pass at the OSS counter when your queue number is called.\n\nQueue number: ".($queue['number']??'')."\nService: ".($queue['serviceLabel']??'')."\nVisit ID: ".$visitId."\n\nOffice of Student Services";
        return self::insert($visitId,$queue['email'],'Walk-in ticket pass',$body,'walkin-ticket');
    }

    public static function queueAppointment(array $appointment): string
    {
        $visitId=(string)($appointment['visitId']??$appointment['requestReference']??'');
        if($visitId===''||empty($appointment['email']))return 'unavailable';
        $scheduled=in_array($appointment['status']??'Requested',['Booked','Checked-in','Rescheduled'],true);
        $date=!empty($appointment['date'])?\Carbon\CarbonImmutable::parse($appointment['date'],'Asia/Manila')->format('l, F j, Y'):'';
        $time=(!empty($appointment['date'])&&!empty($appointment['time']))?\Carbon\CarbonImmutable::parse($appointment['date'].' '.$appointment['time'],'Asia/Manila')->format('g:i A'):'';
        $status=match($appointment['status']??'Requested'){'Booked'=>'Confirmed','Checked-in'=>'Checked in','Rescheduled'=>'Rescheduled',default=>'Pending confirmation'};
        $intro=$scheduled?'Your appointment is confirmed. Please bring the required documents.':'Your appointment request has been received. Please wait for confirmation before visiting the OSS.';
        $scheduleDetails=$scheduled?"Scheduled date: ".$date."\nScheduled time: ".$time:"Requested date: ".($date?:'Not provided')."\nRequested time: ".($time?:'Not provided');
        $body='Hi '.($appointment['name']??'Visitor').",\n\n".$intro."\n\nStatus: ".$status."\nService: ".($appointment['service']??'')."\n".$scheduleDetails."\nReference: ".$visitId."\n\nOffice of Student Services";
        return self::insert($visitId,$appointment['email'],$scheduled?'Appointment ticket pass':'Appointment request pass',$body,'appointment-ticket');
    }

    private static function insert(string $visitId,string $email,string $subject,string $body,string $kind): string
    {
        $dedup=hash('sha256',$kind.'|'.$visitId);
        DB::table('notification_outbox')->insertOrIgnore(PrivateNotification::fields($email,$subject,$body)+[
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
