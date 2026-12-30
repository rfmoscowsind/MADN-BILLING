<?php
namespace App;

use Illuminate\Support\Facades\{DB,Cache};
use RouterOS\{Client,Query};

class BillingNetwork
{
    private Client $client;

    public function read(string $path,string $fields): array
    {
        if (!isset($this->client)) {
            $s=DB::table('network_sources')->where('kind','router')->first();
            if (!$s || !in_array("$s->host:$s->port",config('network.router'),true)) throw new \RuntimeException();
            $this->client=new Client(['host'=>$s->host,'port'=>$s->port,'user'=>$s->username,
                'pass'=>decrypt($s->password,false),'attempts'=>1,'timeout'=>4,'socket_timeout'=>6]);
        }
        $list=$this->client->query((new Query($path))->equal('.proplist',$fields))->read();
        if (!is_array($list)||isset($list['after'])) throw new \RuntimeException();
        return $list;
    }

    public function profiles(): array
    {
        $names=array_column($this->read('/ppp/profile/print','name'),'name');
        natcasesort($names);
        return array_values($names);
    }

    public function sample(): void
    {
        Cache::lock('traffic-batch',50)->get(function(){
            if (disk_free_space(storage_path()) < 536870912) throw new \RuntimeException('Collector paused: low disk space');
            $devices=DB::table('devices')->whereNotNull('method')->get();
            $sessions=collect($this->read('/ppp/active/print','service,name,uptime,address'))->whereStrict('service','pppoe')->groupBy('name');
            $queues=collect($this->read('/queue/simple/print','.id,name,target,bytes,rate'));
            $byName=$queues->groupBy('name');
            $byIp=$queues->groupBy(fn($q)=>preg_replace('~/32$~','',$q['target']??''));
            $stamp=now()->utc()->toIso8601String();
            $previous=collect(DB::select('SELECT last_sample.* FROM devices d CROSS JOIN LATERAL
                (SELECT * FROM traffic_samples WHERE device_id=d.id ORDER BY sampled_at DESC LIMIT 1) last_sample'))->keyBy('device_id');
            $batch=[];
            foreach($devices as $d){
                $ppp=$d->method==='PPPoE';
                $session=$sessions->get($d->identity);
                if($ppp && $session?->count()!==1) continue;
                $match=$ppp?$byName->get('<pppoe-'.$d->identity.'>'):$byIp->get($d->identity);
                if($match?->count()!==1) continue;
                $q=$match->first();
                if(!preg_match('~^(\d+)/(\d+)$~',$q['bytes']??'',$bytes) || !preg_match('~^(\d+)/(\d+)$~',$q['rate']??'',$rate)) continue;
                $old=$previous->get($d->id);
                $row=['device_id'=>$d->id,'source'=>$q['.id'],'sampled_at'=>$stamp,'uptime'=>$ppp?$session->first()['uptime']:null];
                foreach([1=>'up',2=>'down'] as $i=>$key){
                    $row[$key]=(int)$bytes[$i];
                    $row[$key.'_bps']=(int)$rate[$i];
                    $row[$key.'_delta']=$old && time()-strtotime($old->sampled_at)<=30 && $old->source===$q['.id'] && $row[$key]>=$old->$key ? $row[$key]-$old->$key : null;
                }
                $batch[]=$row;
            }
            if($batch) DB::table('traffic_samples')->insertOrIgnore($batch);
            if(Cache::add('traffic-retention',true,3600)) DB::table('traffic_samples')->where('sampled_at','<',now()->subMonthsNoOverflow(6)->toIso8601String())->delete();
            Cache::put('traffic-state',['time'=>$stamp,'queues'=>$queues->count(),'matched'=>count($batch),'bound'=>$devices->count()],3600);
        });
    }
}
