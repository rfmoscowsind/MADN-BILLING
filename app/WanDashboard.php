<?php
namespace App;

use Illuminate\Support\Facades\DB;
use RouterOS\{Client,Query};

final class WanDashboard
{
    public static function rate(array $before,array $now,float $elapsed): ?array
    {
        if ($elapsed<1 || $elapsed>40 || empty($before['running']) || empty($now['running'])) return null;
        $point=[];
        foreach (['rx','tx'] as $key) {
            if (!isset($before[$key],$now[$key]) || $now[$key]<$before[$key]) return null;
            $point[$key]=round(($now[$key]-$before[$key])*8/$elapsed/1000000,3);
        }
        return $point;
    }

    public static function sample(): void
    {
        if (!config('billing.wan_monitor')) throw new \RuntimeException;
        $dir=storage_path('app/private/');
        $links=json_decode(file_get_contents($dir.'wan-links.json'),true,16,JSON_THROW_ON_ERROR);
        $s=DB::table('network_sources')->where('kind','router')->first();
        if (!$s || !in_array("$s->host:$s->port",config('network.router'),true)) throw new \RuntimeException;
        $client=new Client(['host'=>$s->host,'port'=>$s->port,'user'=>$s->username,
            'pass'=>decrypt($s->password,false),'attempts'=>1,'timeout'=>3,'socket_timeout'=>4]);
        $items=$client->query((new Query('/interface/print'))->equal('.proplist','name,running,rx-byte,tx-byte'))->read();
        $resource=null;
        try {
            $r=$client->query((new Query('/system/resource/print'))->equal('.proplist','cpu-load,total-memory,free-memory,uptime'))->read()[0]??[];
            if (isset($r['cpu-load'],$r['total-memory'],$r['free-memory'],$r['uptime']) && $r['total-memory']>0) {
                $resource=['cpu'=>(int)$r['cpu-load'],'ram'=>round(100*(1-$r['free-memory']/$r['total-memory']),1),'uptime'=>$r['uptime']];
            }
        } catch (\Throwable) { /* Keep WAN samples when resource access is unavailable. */ }
        $state=self::state();
        $time=microtime(true);
        $next=['resource'=>$resource,'time'=>$time,'links'=>[],'series'=>array_values(array_filter($state['series']??[],fn($p)=>$p['at']>$time-600))];
        $point=['at'=>$time,'rates'=>[]];
        foreach ($items as $item) {
            $name=$item['name']??'';
            if (!isset($links[$name])) continue;
            $label=$links[$name];
            $current=['running'=>($item['running']??'')==='true'];
            foreach (['rx','tx'] as $key) {
                if (is_numeric($item[$key.'-byte']??null)) $current[$key]=(int)$item[$key.'-byte'];
            }
            $next['links'][$label]=$current;
            $point['rates'][$label]=self::rate($state['links'][$label]??[],$current,$time-($state['time']??0));
        }
        if (!$next['links']) throw new \RuntimeException;
        foreach ($links as $label) $next['links'][$label]??=['running'=>null];
        $next['series'][]=$point;
        $file=$dir.'wan-state.json';
        if (!file_put_contents($file.'.tmp',json_encode($next,JSON_THROW_ON_ERROR)) || !rename($file.'.tmp',$file)) throw new \RuntimeException;
    }

    private static function state(): array
    {
        $file=storage_path('app/private/wan-state.json');
        return is_readable($file)?json_decode(file_get_contents($file),true)??[]:[];
    }

    public static function chart(): array
    {
        $s=self::state();
        return ['resource'=>$s['resource']??null,'time'=>$s['time']??null,'links'=>array_map(fn($l)=>$l['running'],$s['links']??[]),'series'=>$s['series']??[]];
    }
}
