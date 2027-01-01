<?php
namespace App;

use Illuminate\Support\Facades\{DB,Http,Cache};
use RouterOS\{Client,Query};
use PDO;
use Throwable;

final class GisAccount
{
    public static function profiles(): array
    {
        $file = storage_path('app/private/gis-accounts.jsonl');
        if (!app()->environment('local') || !is_readable($file)) return [];
        $profiles = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $a = json_decode($line,true);
            if (!isset($a['id'],$a['coords']) || isset($profiles[$a['id']])) return [];
            $profiles[$a['id']] = $a;
        }
        return $profiles;
    }

    public static function match(object $point, array $profiles): ?array
    {
        $a = $profiles[$point->legacy_id] ?? null;
        if (!$a) return null;
        $xy = explode(',', $a['coords']);
        if (count($xy)!==2 || !is_numeric($xy[0]) || !is_numeric($xy[1])
            || abs($xy[0]-$point->lat)>0.00001 || abs($xy[1]-$point->lng)>0.00001) return null;
        $sn = strtoupper(trim($a['serial'] ?? ''));
        $old = strtoupper(trim($point->serial ?? ''));
        $a['conflict'] = ($old!=='' && $sn!==$old) || ($sn!=='' && !$a['unique_serial']);
        $a['serial'] = $a['conflict'] ? null : $sn;
        return $a;
    }

    public static function detail(int $id): array
    {
        abort_unless(app()->environment('local') && $id>0,404);
        $point = DB::table('gis_legacy_customers')->where('legacy_id',$id)->first();
        abort_unless($point && ($a=self::match($point,self::profiles())),404);
        $ppp = $a['method']==='pppoe';
        $identity = $ppp ? ($a['unique_user'] ? $a['username'] : null)
            : ($a['unique_ip'] ? filter_var($a['ip'],FILTER_VALIDATE_IP) : null);
        $month = now('Asia/Jakarta')->format('Y-m');
        $previous = now('Asia/Jakarta')->startOfMonth()->subMonth()->format('Y-m');
        $days = [];
        if ($ppp && $identity) foreach ($a['daily'] ?? [] as $d) {
            if (in_array(substr($d['day'],0,7),[$month,$previous],true)) $days[$d['day']]=$d+['source'=>'Billing lama'];
        }
        $sample = $session = $ont = null;
        $errors = [];
        if ($identity) try {
            $db = new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
            $db->exec("SET statement_timeout='3s'");
            $key = ($ppp?'router:pppoe:':'router:ip:').$identity;
            $q = $db->prepare("SELECT sampled_at,rx_bps,tx_bps,online,uptime_seconds,quality
                FROM traffic_samples WHERE source_key=? AND sampled_at BETWEEN now()-interval '30 seconds' AND now()
                ORDER BY sampled_at DESC LIMIT 1");
            $q->execute([$key]);
            $sample = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            $q = $db->prepare("SELECT (sampled_at AT TIME ZONE 'Asia/Jakarta')::date as day,
                sum(rx_delta) as down,sum(tx_delta) as up,count(*) as samples
                FROM traffic_samples WHERE source_key=? AND sampled_at>=?::timestamptz AND sampled_at<=now()
                AND quality='ok' AND rx_delta IS NOT NULL AND tx_delta IS NOT NULL GROUP BY 1");
            $q->execute([$key,$previous.'-01 00:00:00+07']);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) {
                if (!isset($days[$d['day']]) || $d['day']===now('Asia/Jakarta')->toDateString())
                    $days[$d['day']]=$d+['source'=>'Collector'];
            }
        } catch (Throwable) { $errors[]='Telemetri tidak tersedia'; }
        if (!$identity) $errors[]='Identitas jaringan belum unik';
        $sources=DB::table('network_sources')->get()->keyBy('kind');
        if ($ppp && $identity) try {
            $s=$sources['router'];
            if (!in_array("$s->host:$s->port",config('network.router'),true)) throw new \RuntimeException;
            $client=new Client(['host'=>$s->host,'port'=>$s->port,'user'=>$s->username,
                'pass'=>decrypt($s->password,false),'attempts'=>1,'timeout'=>3,'socket_timeout'=>4]);
            $matches=collect($client->query((new Query('/ppp/active/print'))
                ->equal('.proplist','service,name,address,caller-id,uptime')->where('name',$identity))->read())
                ->whereStrict('service','pppoe')->whereStrict('name',$identity);
            if ($matches->count()===1) {
                $m=$matches->first();
                $session=['ip'=>$m['address']??null,'mac'=>$m['caller-id']??null,'uptime'=>$m['uptime']??null,'nas'=>$s->host];
            } elseif ($matches->count()>1) $errors[]='Beberapa sesi aktif';
        } catch (Throwable) { $errors[]='Sesi MikroTik tidak tersedia'; }
        if ($a['serial']) try {
            $ont=Cache::remember('gis-ont:'.hash('sha256',$a['serial']),60,fn()=>self::ont($sources['acs'],$a['serial']));
        } catch (Throwable) { $errors[]='Detail ACS tidak tersedia'; }
        ksort($days);
        unset($a['daily'],$a['coords']);
        return ['account'=>$a,'daily'=>array_values($days),'previous'=>$previous,'month'=>$month,'sample'=>$sample,
            'session'=>$session,'ont'=>$ont,'errors'=>$errors,'read_at'=>time()];
    }

    private static function ont(object $s,string $sn): ?array
    {
        if (!in_array("$s->host:$s->port",config('network.acs'),true)) throw new \RuntimeException;
        $http=Http::withoutRedirecting()->timeout(4);
        if ($s->username) $http=$http->withBasicAuth($s->username,decrypt($s->password,false));
        $root='InternetGatewayDevice.';
        $keys=['hardware'=>'DeviceInfo.HardwareVersion','firmware'=>'DeviceInfo.SoftwareVersion',
            'uptime'=>'DeviceInfo.UpTime','ssid'=>'LANDevice.1.WLANConfiguration.1.SSID',
            'clients'=>'LANDevice.1.WLANConfiguration.1.TotalAssociations'];
        $rows=$http->get("http://$s->host:$s->port/devices",[
            'query'=>json_encode(['_deviceId._SerialNumber'=>$sn]),'limit'=>2,
            'projection'=>'_deviceId,_lastInform,'.implode(',',array_map(fn($k)=>$root.$k,$keys))
        ])->throw()->json();
        if (count($rows)!==1 || data_get($rows[0],'_deviceId._SerialNumber')!==$sn) return null;
        $result=['vendor'=>data_get($rows[0],'_deviceId._Manufacturer'),'model'=>data_get($rows[0],'_deviceId._ProductClass'),
            'inform'=>$rows[0]['_lastInform']??null];
        foreach ($keys as $k=>$path) $result[$k]=data_get($rows[0],$root.$path.'._value');
        return $result;
    }
}
