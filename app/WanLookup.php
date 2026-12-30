<?php

namespace App;

use Illuminate\Support\Facades\{DB,Http};
use RouterOS\{Client,Query};

class WanLookup
{
    public function find(string $serial): array
    {
        $sources = DB::table('network_sources')->get()->keyBy('kind');
        foreach (['acs','router'] as $kind) {
            $s = $sources[$kind] ?? null;
            if (!$s || !in_array("$s->host:$s->port", config("network.$kind"), true)) {
                throw new \RuntimeException();
            }
        }
        $a = $sources['acs'];
        $http = Http::withoutRedirecting()->timeout(10);
        if ($a->username) $http = $http->withBasicAuth($a->username, decrypt($a->password,false));
        $result = $http->get("http://$a->host:$a->port/devices", [
            'query'=>json_encode(['_deviceId._SerialNumber'=>$serial]),
            'projection'=>'_deviceId,_lastInform,InternetGatewayDevice.WANDevice.1.WANConnectionDevice',
            'limit'=>2,
        ])->throw()->json();
        if (count($result) !== 1) return [];
        $ont = $result[0];
        if (($ont['_deviceId']['_SerialNumber'] ?? '') !== $serial) return [];
        $s = $sources['router'];
        $client = new Client(['host'=>$s->host,'port'=>$s->port,'user'=>$s->username,
            'pass'=>decrypt($s->password,false),'attempts'=>1,'timeout'=>4,'socket_timeout'=>6]);
        $read = function ($path,$fields) use ($client) {
            $list = $client->query((new Query($path))->equal('.proplist',$fields))->read();
            if (!is_array($list) || isset($list['after'])) throw new \RuntimeException();
            return collect($list);
        };
        $sessions = $read('/ppp/active/print','service,name,address')->whereStrict('service','pppoe');
        $leases = $read('/ip/dhcp-server/lease/print','address,status')->whereStrict('status','bound');
        $queues = $read('/queue/simple/print','name,target,dynamic');
        $options = [];
        foreach ($ont['InternetGatewayDevice']['WANDevice'][1]['WANConnectionDevice'] ?? [] as $i=>$device) {
            if (!is_int($i)) continue;
            foreach (['WANPPPConnection','WANIPConnection'] as $type) {
                foreach ($device[$type] ?? [] as $j=>$wan) {
                    if (!is_int($j)) continue;
                    $get = fn ($key) => $wan[$key]['_value'] ?? '';
                    $name = $get('Name');
                    if (preg_match('/TR.?069|VOIP|IPTV|MGMT/i',$name) && !preg_match('/internet/i',$name)) continue;
                    $ip = $get('ExternalIPAddress');
                    if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) || $ip==='0.0.0.0') continue;
                    $ppp = $sessions->whereStrict('address',$ip);
                    $lease = $leases->whereStrict('address',$ip);
                    $queue = $queues->filter(fn ($q)=>in_array($q['target'] ?? '',[$ip,"$ip/32"],true));
                    $method = $type==='WANPPPConnection' ? 'PPPoE' : match(strtolower($get('AddressingType'))) {
                        'dhcp'=>'IPoE','static'=>'Statik',default=>null,
                    };
                    if (!$method) continue;
                    $identity = $method==='PPPoE' ? $get('Username') : $ip;
                    $ok = match($method) {
                        'PPPoE'=>$identity!=='' && $ppp->count()===1 && $ppp->first()['name']===$identity,
                        'IPoE'=>$ppp->isEmpty() && $lease->count()===1,
                        'Statik'=>$ppp->isEmpty() && $lease->isEmpty() && $queue->count()===1 && $queue->first()['dynamic']==='false',
                    };
                    $evidence = match($method) {
                        'PPPoE'=>'Sesi aktif · username dan IP',
                        'IPoE'=>'DHCP bound',
                        'Statik'=>'Simple queue /32',
                    };
                    $ok = $ok && $get('ConnectionStatus')==='Connected'
                        && strtotime($ont['_lastInform'] ?? '') >= time()-1800;
                    $options[] = compact('serial','method','identity','ip','name','ok','evidence') + [
                        'model'=>$ont['_deviceId']['_ProductClass'] ?? 'ONT',
                        'path'=>"$i.$j.$type",'inform'=>$ont['_lastInform'] ?? null,
                    ];
                }
            }
        }
        return $options;
    }
}
