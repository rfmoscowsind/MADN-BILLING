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
        $ip=self::hostIp($a['ip']??'');
        $identity = $ppp ? ($a['unique_user'] ? $a['username'] : null)
            : ($a['unique_ip'] && $ip && count(array_filter(self::profiles(),fn($other)=>self::hostIp($other['ip']??'')===$ip))===1 ? $ip : null);
        $month = now('Asia/Jakarta')->format('Y-m');
        $previous = now('Asia/Jakarta')->startOfMonth()->subMonth()->format('Y-m');
        $days = [];
        if ($ppp && $identity) foreach ($a['daily'] ?? [] as $d) {
            if (in_array(substr($d['day'],0,7),[$month,$previous],true)) $days[$d['day']]=$d+['source'=>'Billing lama'];
        }
        $sample = $session = $ont = null;
        $errors = [];
        $sources=DB::table('network_sources')->get()->keyBy('kind');
        if (!$identity) $errors[]='Identitas jaringan belum unik';
        $lease=null;
        if (($ppp || $a['method']==='ipoe') && $identity) try {
            $s=$sources['router'];
            if (!in_array("$s->host:$s->port",config('network.router'),true)) throw new \RuntimeException;
            $client=new Client(['host'=>$s->host,'port'=>$s->port,'user'=>$s->username,
                'pass'=>decrypt($s->password,false),'attempts'=>1,'timeout'=>3,'socket_timeout'=>4]);
            if (!$ppp) {
                $leases=$client->query((new Query('/ip/dhcp-server/lease/print'))
                    ->equal('.proplist','status,active-address,active-mac-address'))->read();
                $lease=self::checkLease($leases,$identity,$a['mac']??'');
                if ($lease!=='verified') {
                    $identity=null;
                    $errors[]=match($lease){
                        'other'=>'MAC aktif berbeda dari billing. Trafik disembunyikan.',
                        'changed'=>'IP aktif berbeda dari billing. Trafik disembunyikan.',
                        default=>'Pasangan IP dan MAC belum terverifikasi. Trafik disembunyikan.'
                    };
                }
            } else {
            $matches=collect($client->query((new Query('/ppp/active/print'))
                ->equal('.proplist','service,name,address,caller-id,uptime')->where('name',$identity))->read())
                ->whereStrict('service','pppoe')->whereStrict('name',$identity);
            if ($matches->count()===1) {
                $m=$matches->first();
                $session=['ip'=>$m['address']??null,'mac'=>$m['caller-id']??null,'uptime'=>$m['uptime']??null,'nas'=>$s->host];
            } elseif ($matches->count()>1) $errors[]='Beberapa sesi aktif';
            }
        } catch (Throwable) {
            if (!$ppp) $identity=null;
            $errors[]='Sesi MikroTik tidak tersedia';
        }
        $optical=null;
        $disconnects=null;
        if ($a['serial']) try {
            $db=new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
            $db->exec("SET statement_timeout='3s'");
            $q=$db->prepare("WITH latest AS (
                SELECT DISTINCT ON (olt_id,pon_id,onu_id) serial,sampled_at,quality,status,tx_onu_dbm,rx_onu_dbm
                FROM olt_samples WHERE sampled_at BETWEEN now()-interval '15 minutes' AND now()
                ORDER BY olt_id,pon_id,onu_id,sampled_at DESC)
                SELECT * FROM latest WHERE upper(btrim(serial))=?");
            $q->execute([$a['serial']]);
            $hits=$q->fetchAll(PDO::FETCH_ASSOC);
            if (count($hits)===1 && $hits[0]['quality']==='ok' && strtolower($hits[0]['status'])==='online') {
                $optical=array_intersect_key($hits[0],array_flip(['sampled_at','rx_onu_dbm','tx_onu_dbm']));
            }
            if (count($hits)<=1) {
                $q=$db->prepare("WITH observations AS (
                SELECT olt_id,pon_id,onu_id,status,reason,sampled_at,
                    lag(status) OVER w AS prev,lag(sampled_at) OVER w AS seen
                FROM olt_samples
                WHERE sampled_at BETWEEN now()-interval '30 days' AND now()
                    AND upper(btrim(serial))=?
                WINDOW w AS (PARTITION BY olt_id,pon_id,onu_id ORDER BY sampled_at))
                SELECT upper(olt_id) AS olt,pon_id,onu_id,reason,sampled_at FROM observations
                WHERE status='offline' AND prev='online' AND sampled_at-seen<=interval '15 minutes'
                ORDER BY sampled_at DESC LIMIT 3");
                $q->execute([$a['serial']]);
                $disconnects=$q->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable) { $errors[]='Data OLT tidak lengkap'; }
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

        if ($a['serial']) try {
            $ont=Cache::remember('gis-ont-v2:'.hash('sha256',$a['serial']),60,fn()=>self::ont($sources['acs'],$a['serial']));
        } catch (Throwable) { $errors[]='Detail ACS tidak tersedia'; }
        $history=null;
        $file=storage_path('app/private/gis-session-history.jsonl');
        if ($ppp && $identity && is_readable($file)) {
            foreach (file($file,FILE_SKIP_EMPTY_LINES|FILE_IGNORE_NEW_LINES) as $line) {
                $row=json_decode($line,true);
                if (($row['id']??null)!==$id || ($row['username']??null)!==$identity) continue;
                $history=['asof'=>$row['asof'],'ends'=>array_slice($row['ends']??[],0,3)];
                break;
            }
        }
        ksort($days);
        unset($a['daily'],$a['coords']);
        return ['account'=>$a,'daily'=>array_values($days),'previous'=>$previous,'month'=>$month,'sample'=>$sample,
            'history'=>$history,'disconnects'=>$disconnects,'lease'=>$lease,'optical'=>$optical,'session'=>$session,'ont'=>$ont,'errors'=>$errors,'read_at'=>time()];
    }

    public static function hostIp(string $value): ?string
    {
        $host=preg_replace('~/32$~','',trim($value));
        return filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ?: null;
    }

    public static function checkLease(array $leases,string $ip,string $mac): string
    {
        if (!filter_var($mac,FILTER_VALIDATE_MAC) || !filter_var($ip,FILTER_VALIDATE_IP)) return 'unknown';
        $bound=collect($leases)->filter(fn($r)=>is_array($r) && ($r['status']??null)==='bound');
        $same=$bound->filter(fn($r)=>strcasecmp($r['active-mac-address']??'',$mac)===0);
        if ($same->count()!==1) return $same->isEmpty() && $bound->whereStrict('active-address',$ip)->isNotEmpty()?'other':'unknown';
        $active=$same->first()['active-address']??null;
        if (!$active) return 'unknown';
        if ($active!==$ip) return 'changed';
        return $bound->whereStrict('active-address',$ip)->count()===1?'verified':'unknown';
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
        $sensors=['VirtualParameters.gettemp',$root.'WANDevice.1.X_GponInterafceConfig.TransceiverTemperature',
            $root.'DeviceInfo.TemperatureStatus.TemperatureSensor.1.Value'];
        $rows=$http->get("http://$s->host:$s->port/devices",[
            'query'=>json_encode(['_deviceId._SerialNumber'=>$sn]),'limit'=>2,
            'projection'=>'_deviceId,_lastInform,'.implode(',',$sensors).','.implode(',',array_map(fn($k)=>$root.$k,$keys))
        ])->throw()->json();
        if (count($rows)!==1 || data_get($rows[0],'_deviceId._SerialNumber')!==$sn) return null;
        $result=['vendor'=>data_get($rows[0],'_deviceId._Manufacturer'),'model'=>data_get($rows[0],'_deviceId._ProductClass'),
            'inform'=>$rows[0]['_lastInform']??null];
        foreach ($keys as $k=>$path) $result[$k]=data_get($rows[0],$root.$path.'._value');
        foreach ($sensors as $path) {
            $value=data_get($rows[0],$path.'._value');
            if (!is_numeric($value) || $value < -50 || $value > 150) continue;
            $result['temperature']=(float)$value;
            $result['temperature_at']=data_get($rows[0],$path.'._timestamp');
            break;
        }
        return $result;
    }
}
