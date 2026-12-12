<?php
namespace App\Support;

class OfficeMail
{
    public static function send(string $recipient,string $subject,string $body,?string $code=null,?string $codeNotice=null,?array $attachment=null,?array $actionLink=null,?string $heading=null):void
    {
        $title=$heading??$subject;
        $html=self::html($title,$body,$code,$codeNotice,$actionLink);
        $text=self::text($title,$body,$code,$codeNotice,$actionLink);
        \Illuminate\Support\Facades\Mail::html($html,function($mail)use($recipient,$subject,$attachment,$text){
            $mail->to($recipient)->subject($subject)->text($text);
            if($attachment&&isset($attachment['name'],$attachment['content'],$attachment['mime']))$mail->attachData($attachment['content'],$attachment['name'],['mime'=>$attachment['mime']]);
        });
    }

    public static function text(string $title,string $body,?string $code=null,?string $codeNotice=null,?array $actionLink=null):string
    {
        $html=self::html($title,$body,$code,$codeNotice,$actionLink);
        $text=preg_replace_callback('/<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is',static function($match){
            $label=trim(html_entity_decode(strip_tags($match[2]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            return $label.' ('.$match[1].')';
        },$html)??$html;
        $text=preg_replace('/<li\b[^>]*>/i',"\n• ",$text)??$text;
        $text=preg_replace('/<\/(?:h[1-6]|p|div|tr|table|ul|ol|li|header|footer|section)>/i',"\n",$text)??$text;
        $text=preg_replace('/<br\s*\/?>/i',"\n",$text)??$text;
        $text=preg_replace('/<\/t[dh]>/i',"  ",$text)??$text;
        $text=html_entity_decode(strip_tags($text),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $text=preg_replace('/[\t ]+/', ' ', $text)??$text;
        $text=preg_replace('/\n[ \t]+/',"\n",$text)??$text;
        $text=preg_replace('/\n{3,}/',"\n\n",$text)??$text;
        return trim(str_replace("\r",'', $text));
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
        $requirementItems=[];
        if(preg_match('/Requirements to address:\n((?:- .+(?:\n|$))+)/',$intro,$match)){
            $requirementItems=array_map(static fn($line)=>trim(substr($line,2)),array_filter(explode("\n",trim($match[1]))));
            $intro=trim(str_replace($match[0],'',$intro));
        }
        $intro=preg_replace('/\n{3,}/',"\n\n",$intro);
        $pickup=in_array($title,['Document ready - choose delivery','Hard copy ready for pickup'],true);
        $pickupHard=$title==='Hard copy ready for pickup';
        $ticketPass=in_array($title,['Walk-in Ticket Pass','Appointment Request Pass','Appointment Ticket Pass'],true);
        $feedbackRequest=$title==='Feedback requested';
        if($pickup)$closing='';
        return view('emails.office',['title'=>$title,'body'=>$intro,'closing'=>$closing,'code'=>$code,'codeNotice'=>$codeNotice ?? 'This code expires in five minutes. Never share it with anyone.','details'=>$details,'rules'=>$rules,'requirementItems'=>$requirementItems,'pickup'=>$pickup,'pickupHard'=>$pickupHard,'ticketPass'=>$ticketPass,'feedbackRequest'=>$feedbackRequest,'actionLink'=>$actionLink])->render();
    }
}
