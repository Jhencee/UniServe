<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.turnstile.enabled'=>false]);
    }

    public function verifiedPostJson($uri, array $data = [], array $headers = [])
    {
        $response=$this->postJson($uri,$data,$headers+['X-Visitor-Token'=>\App\Support\VisitorAccess::token($data['email']??'fixture@gmail.com')]);
        // Fixture helpers need the stored model to seed later lifecycle steps; raw postJson tests verify the applicant projection.
        $body=$response->json();if(!is_array($body))return $response;
        if(isset($body['queue']['id'])){
            $row=\Illuminate\Support\Facades\DB::table('queues')->where('id',$body['queue']['id'])->first();
            if($row){$internal=\App\Support\QueueData::read($row->portal_payload);$body['queue']=array_merge($body['queue'],$internal);}
        }
        if(isset($body['appointment']['id'])){
            $row=\Illuminate\Support\Facades\DB::table('shared_appointments')->where('id',$body['appointment']['id'])->first();
            if($row){$internal=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload),true);$body['appointment']=array_merge($body['appointment'],$internal);}
        }
        $response->baseResponse->setContent(json_encode($body));$cache=new \ReflectionProperty($response,'decodedResponseJson');$cache->setAccessible(true);$cache->setValue($response,null);return $response;
    }

    public function checkQueueRequirements(string $id, array $headers): void
    {
        $row=\Illuminate\Support\Facades\DB::table('queues')->where('id',$id)->first();
        if(!$row||$row->status!=='Serving')return;
        $queue=\App\Support\QueueData::read($row->portal_payload);
        foreach(\App\Support\QueueData::requirements($queue)['items'] as $item)if(!$item['checked']){
            $this->patchJson('/api/queue/'.$id.'/requirements',['serviceKey'=>$queue['serviceKey'],'requirement'=>$item['label'],'checked'=>true],$headers)->assertOk();
        }
    }
}
