<?php
namespace App\Support;

class OfficeMail
{
    public static function send(string $recipient,string $subject,string $body,?string $code=null,?string $codeNotice=null,?array $attachment=null,?array $actionLink=null,?string $heading=null):void
    {
        $html=self::html($heading??$subject,$body,$code,$codeNotice,$actionLink);
        \Illuminate\Support\Facades\Mail::html($html,function($mail)use($recipient,$subject,$attachment){
            $mail->to($recipient)->subject($subject);
            if($attachment&&isset($attachment['name'],$attachment['content'],$attachment['mime']))$mail->attachData($attachment['content'],$attachment['name'],['mime'=>$attachment['mime']]);
        });
    }
    public static function html(string $title,string $body,?string $code=null,?string $codeNotice=null,?array $actionLink=null):string
    {
        $details=[];$intro=$body;$closing='';
        if(preg_match_all('/^(Status|Office|Queue number|Service|Requested date|Requested time|Appointment date|Appointment time|Scheduled date|Scheduled time|Date|Time|Visit ID|Appointment reference|Request reference|Reference|Correction needed):[ \t]*(.+)$/mi',$body,$matches,PREG_OFFSET_CAPTURE)){
            foreach($matches[1] as $index=>$label)$details[$label[0]]=trim($matches[2][$index][0]);
            $first=$matches[0][0];$last=$matches[0][count($matches[0])-1];
            $intro=trim(substr($body,0,$first[1]));
            $closing=trim(substr($body,$last[1]+strlen($last[0])));
        }
        $rules=[];
        if(preg_match('/\A\s*Arrival Guidelines\n(.+?)\n\nOffice of Student Services/is',$closing,$match)){
            $rules=explode("\n",$match[1]);$closing=str_replace($match[0],'',$closing);
        }
        $intro=preg_replace('/\n{3,}/',"\n\n",$intro);
        $pickup=in_array($title,['Document ready - choose delivery','Hard copy ready for pickup'],true);
        $pickupHard=$title==='Hard copy ready for pickup';
        $ticketPass=in_array($title,['Walk-in Ticket Pass','Appointment Request Pass','Appointment Ticket Pass'],true);
        $feedbackRequest=$title==='Feedback requested';
        if($pickup)$closing='';
        return view('emails.office',['title'=>$title,'body'=>$intro,'closing'=>$closing,'code'=>$code,'codeNotice'=>$codeNotice ?? 'This code expires in five minutes. Never share it with anyone.','details'=>$details,'rules'=>$rules,'pickup'=>$pickup,'pickupHard'=>$pickupHard,'ticketPass'=>$ticketPass,'feedbackRequest'=>$feedbackRequest,'actionLink'=>$actionLink])->render();
    }
}
