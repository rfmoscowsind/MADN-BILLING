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
        if (!config('billing.legacy_gis') || !is_readable($file)) return [];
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

    public static function directory(): array
    {
        $profiles=self::profiles();
        if (!$profiles) return [];
        $rows=[];
        foreach (DB::table('gis_legacy_customers')->get() as $point) {
            $a=self::match($point,$profiles);
            if (!$a) continue;
            $rows[]=array_intersect_key($a,array_flip(['id','code','name','username','method','ip','plan','serial','expiry','conflict','unique_user','unique_ip','mac']));
        }
        return $rows;
    }

    public static function verifiedAddresses(): array
    {
        if (!config('billing.legacy_gis')) return [];
        try {
            return Cache::remember('gis-verified-ipoe',30,static function(){
                $s=DB::table('network_sources')->where('kind','router')->first();
                if (!$s || !in_array("$s->host:$s->port",config('network.router'),true)) return [];
                $client=new Client(['host'=>$s->host,'port'=>$s->port,'user'=>$s->username,
                    'pass'=>decrypt($s->password,false),'attempts'=>1,'timeout'=>2,'socket_timeout'=>3]);
                $leases=$client->query((new Query('/ip/dhcp-server/lease/print'))
                    ->equal('.proplist','status,active-address,active-mac-address'))->read();
                $verified=[];
                foreach (self::profiles() as $a) {
                    $ip=self::hostIp($a['ip']??'');
                    if ($ip && $a['method']==='ipoe' && $a['unique_ip']
                        && self::checkLease($leases,$ip,$a['mac']??'')==='verified') $verified[$a['id']]=$ip;
                }
                return $verified;
            });
        } catch (Throwable) { return []; }
    }

    public static function subscription(int $id): array
    {
        $s=DB::table('subscriptions as s')->join('users as u','s.user_id','=','u.id')
            ->where('s.id',$id)->where('u.is_admin',false)->first(['s.*','u.name']);
        abort_unless($s,404);
        $devices=DB::table('devices')->where('subscription_id',$id)->get();
        $d=$devices->count()===1?$devices->first():null;
        $method=strtolower($d->method??'');
        $serial=strtoupper(trim($d->serial??''));
        $conflict=$devices->count()>1 || ($serial!=='' && DB::table('devices')->whereRaw('upper(trim(serial))=?',[$serial])->count()!==1);
        $verified=$d && $d->identity && $d->bound_at && DB::table('devices')->where('identity',$d->identity)->count()===1;
        $payments=DB::table('manual_payments as p')->join('invoices as i','i.id','=','p.invoice_id')
            ->where('i.subscription_id',$id)->where('i.user_id',$s->user_id)->orderByDesc('p.paid_at')->limit(10)
            ->get(['p.amount','p.paid_at'])->map(fn($p)=>['amount'=>$p->amount,'date'=>strtotime($p->paid_at),'method'=>'Transfer','status'=>'Lunas']);
        return self::report($id,[
            'code'=>'#'.$s->user_id,'name'=>$s->name,'location'=>$s->location,'method'=>$method?:'—',
            'username'=>$method==='pppoe'?$d->identity:null,'unique_user'=>$verified,'unique_ip'=>$verified,
            'ip'=>$d->wan_ip??null,'mac'=>null,'serial'=>$verified&&!$conflict?$serial:null,'conflict'=>$conflict,
            'expiry'=>$s->due_date,'plan'=>$s->plan,'price'=>$s->price,'payments'=>$payments,
            'bound_at'=>$d->bound_at??null,'native'=>true
        ]);
    }

    public static function detail(int $id): array
    {
        abort_unless(config('billing.legacy_gis') && $id>0,404);
        $point = DB::table('gis_legacy_customers')->where('legacy_id',$id)->first();
        abort_unless($point && ($a=self::match($point,self::profiles())),404);
        return self::report($id,$a);
    }

    public static function ontForSerial(string $serial): ?array
    {
        $sn=strtoupper(trim($serial));
        if ($sn==='' || strlen($sn)>128 || preg_match('/[\x00-\x1F\x7F]/',$sn)) return null;
        $source=DB::table('network_sources')->where('kind','acs')->first();
        if (!$source) return null;
        return self::ont($source,$sn);
    }

    private static function report(int $id,array $a): array
    {
        $native=$a['native']??false;
        $a['acs_serial']=$a['serial'];
        $gpon=$a['gpon_serial']=SerialLinks::gpon($a['serial'],SerialLinks::all());
        $since=$a['bound_at']??'1970-01-01T00:00:00Z';
        $ppp = $a['method']==='pppoe';
        $ip=self::hostIp($a['ip']??'');
        $identity = $ppp ? ($a['unique_user'] ? $a['username'] : null)
            : ($a['unique_ip'] && $ip && ($native || count(array_filter(self::profiles(),fn($other)=>self::hostIp($other['ip']??'')===$ip))===1) ? $ip : null);
        $month = now('Asia/Jakarta')->format('Y-m');
        $previous = now('Asia/Jakarta')->startOfMonth()->subMonth()->format('Y-m');
        $days = [];
        if ($ppp && $identity) foreach ($a['daily'] ?? [] as $d) {
            if (in_array(substr($d['day'],0,7),[$month,$previous],true)) $days[$d['day']]=$d+['source'=>'Billing lama'];
        }
        $sample = $session = $ont = null;
        $errors = [];
        $sources=DB::table('network_sources')->get()->keyBy('kind');
        if (!$identity) $errors[]=$native?'Belum ada identitas jaringan terverifikasi.':'Identitas jaringan belum unik';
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
        $optical=null; $oltNote=$gpon?'Data OLT belum tersedia':'Serial GPON belum diikat';
        $disconnects=null;
        if ($gpon) try {
            $db=new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
            $db->exec("SET statement_timeout='3s'");
            $hits=array_values(array_filter(Telemetry::currentOltRows($db),fn($r)=>strtoupper(trim($r['serial']??''))===$gpon && $r['counted']));
            $hit=count($hits)===1?$hits[0]:null;
            $oltNote=!$hits?'Serial tidak ditemukan di inventaris OLT aktif':(!$hit?'Serial OLT tidak unik':($hit['status']==='Offline'?'ONU offline':'Belum ada sampel valid'));
            if ($hit && $hit['status']==='Online' && $hit['reconciliation']==='observed') {
                $optical=['sampled_at'=>$hit['optical_time'],'rx_onu_dbm'=>$hit['rx'],'tx_onu_dbm'=>$hit['tx']];
            }
            if ($hit && $hit['reconciliation']==='observed') {
                $q=$db->prepare("WITH observations AS (
                SELECT olt_id,pon_id,onu_id,status,reason,sampled_at,
                    lag(status) OVER w AS prev,lag(sampled_at) OVER w AS seen,quality,lag(quality) OVER w AS prev_quality
                FROM olt_samples
                WHERE sampled_at BETWEEN now()-interval '30 days' AND now()
                    AND upper(btrim(serial))=? AND sampled_at>=?::timestamptz AND upper(olt_id)=? AND pon_id=? AND onu_id=?
                WINDOW w AS (PARTITION BY olt_id,pon_id,onu_id ORDER BY sampled_at))
                SELECT upper(olt_id) AS olt,pon_id,onu_id,reason,sampled_at,seen AS window_start FROM observations
                WHERE status='offline' AND prev='online' AND quality='ok' AND prev_quality='ok' AND sampled_at-seen<=interval '15 minutes'
                ORDER BY sampled_at DESC LIMIT 3");
                $q->execute([$gpon,$since,$hit['olt'],$hit['pon'],$hit['onu']]);
                $disconnects=$q->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable) { $errors[]='Data OLT tidak lengkap'; }
        if ($identity) try {
            $db = new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
            $db->exec("SET statement_timeout='3s'");
            $key = ($ppp?'router:pppoe:':'router:ip:').$identity;
            $q = $db->prepare("SELECT sampled_at,target,rx_bps,tx_bps,online,uptime_seconds,quality
                FROM traffic_samples WHERE source_key=? AND sampled_at>=?::timestamptz AND sampled_at BETWEEN now()-interval '30 seconds' AND now()
                ORDER BY sampled_at DESC LIMIT 1");
            $q->execute([$key,$since]);
            $sample = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            $q = $db->prepare("SELECT (sampled_at AT TIME ZONE 'Asia/Jakarta')::date as day,
                sum(rx_delta) as down,sum(tx_delta) as up,count(*) as samples
                FROM traffic_samples WHERE source_key=? AND sampled_at>=greatest(?::timestamptz,?::timestamptz) AND sampled_at<=now()
                AND quality='ok' AND rx_delta IS NOT NULL AND tx_delta IS NOT NULL GROUP BY 1");
            $q->execute([$key,$previous.'-01 00:00:00+07',$since]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) {
                if (!isset($days[$d['day']]) || $d['day']===now('Asia/Jakarta')->toDateString())
                    $days[$d['day']]=$d+['source'=>'Collector'];
            }
        } catch (Throwable) { $errors[]='Telemetri tidak tersedia'; }

        if ($a['serial']) try {
            $ont=self::ont($sources['acs'],$a['serial']);
        } catch (Throwable) { $errors[]='Detail ACS tidak tersedia'; }
        $history=null;
        $file=storage_path('app/private/gis-session-history.jsonl');
        if (!$native && $ppp && $identity && is_readable($file)) {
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
            'history'=>$history,'disconnects'=>$disconnects,'lease'=>$lease,'optical'=>$optical,'olt_note'=>$oltNote,'session'=>$session,'ont'=>$ont,'errors'=>$errors,'read_at'=>time()];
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
        $ponPaths=["X_ALU_OntOpticalParam","WANDevice.1.X_ZTE-COM_WANPONInterfaceConfig","WANDevice.1.X_CMCC_GponInterfaceConfig","WANDevice.1.X_CT-COM_GponInterfaceConfig","WANDevice.1.X_FH_GponInterfaceConfig","WANDevice.1.X_GponInterafceConfig"];
        $ponFields=['RXPower','TXPower','BiasCurrent','SupplyVoltage','SupplyVottage','TransceiverTemperature',
            'Status','Enable','RXPowerLower','RXPowerUpper','LowerTransmitPowerThreshold','UpperTransmitPowerThreshold'];
        $keys=['hardware'=>'DeviceInfo.HardwareVersion','firmware'=>'DeviceInfo.SoftwareVersion',
            'uptime'=>'DeviceInfo.UpTime','ssid'=>'LANDevice.1.WLANConfiguration.1.SSID',
            'clients'=>'LANDevice.1.WLANConfiguration.1.TotalAssociations'];
        $projection=['_deviceId','_lastInform','VirtualParameters.gettemp','VirtualParameters.RXPower','VirtualParameters.TXPower',
            $root.'DeviceInfo.TemperatureStatus.TemperatureSensor.1.Value'];
        $sensors=[];
        foreach ($ponPaths as $pon) {
            $projection[]=$root.$pon;
            $sensors[]=$root.$pon.'.TransceiverTemperature';
        }
        $sensors[]='VirtualParameters.gettemp';
        $sensors[]=$root.'DeviceInfo.TemperatureStatus.TemperatureSensor.1.Value';
        foreach ($keys as $path) $projection[]=$root.$path;
        $rows=$http->get("http://$s->host:$s->port/devices",[
            'query'=>json_encode(['_deviceId._SerialNumber'=>$sn]),'limit'=>2,
            'projection'=>implode(',',$projection)
        ])->throw()->json();
        if (!is_array($rows) || count($rows)!==1 || data_get($rows[0],'_deviceId._SerialNumber')!==$sn) return null;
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
        $result['optical']=['native'=>[], 'virtual'=>[]];
        foreach ([...$ponPaths, 'VirtualParameters'] as $pon) {
            $virtual=$pon==='VirtualParameters';
            $prefix=$virtual?$pon:$root.$pon;
            $rawRx=data_get($rows[0],$prefix.'.RXPower._value');
            $rawTemp=data_get($rows[0],$prefix.'.TransceiverTemperature._value');
            // Only infer SFF counters for matching native power and temperature encodings.
            $scaled=!$virtual && is_numeric($rawRx) && $rawRx>0 && is_numeric($rawTemp) && $rawTemp>256;
            foreach ($virtual?['RXPower','TXPower']:$ponFields as $field) {
                $path=$prefix.'.'.$field;
                $leaf=data_get($rows[0],$path);
                $value=$leaf['_value']??null;
                if (!is_scalar($value) || trim((string)$value)==='' && !is_bool($value)) continue;
                if (!in_array($field,['Status','Enable'],true) && !is_numeric($value)) continue;
                $raw=$value;
                $converted=false;
                if (in_array($field,['RXPower','TXPower'],true)) {
                    if ($scaled) {
                        if ($value<=0 || $value>=65535) continue;
                        $value=round(10*log10($value/10000),2);
                        $converted=true;
                    }
                    if ($value < -60 || $value > 15 || ($field==='RXPower' && $value>0)) continue;
                }
                if ($field==='TransceiverTemperature' && $scaled && $value<65535) {
                    $value=round(($value>=32768?$value-65536:$value)/256,2);
                    $converted=true;
                    if (!isset($result['temperature']) && $value>=-50 && $value<=150) {
                        $result['temperature']=$value;
                        $result['temperature_at']=$leaf['_timestamp']??null;
                    }
                }
                if ($field==='TransceiverTemperature' && ($value < -50 || $value > 150)) continue;
                $result['optical'][$virtual?'virtual':'native'][]=[
                    'path'=>$path,'raw'=>$converted?$raw:null,'value'=>is_bool($value)?($value?'On':'Off'):$value,'timestamp'=>$leaf['_timestamp']??null];
            }
        }
        return $result;
    }
}
