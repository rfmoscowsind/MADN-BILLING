<?php

namespace App;

use Illuminate\Support\Facades\DB;
use PDO;

final class Telemetry
{
    // Registration observations are not customer sessions. One fresh online
    // record can explain an older/offline registration on another OLT, but two
    // live records must remain a conflict rather than picking a winner.
    public static function reconcileOnus(array $rows, array $sources, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $groups=[];
        foreach ($rows as $i=>&$r) {
            $r['reported_status']=strtolower((string)($r['status']??'unknown'));
            $r['status']='Unknown';
            $r['counted']=false;
            $r['reconciliation']='stale';
            $key=self::normalizeOpticalSerial($r['serial']??'');
            $sourceKey=match(strtolower((string)($r['vendor']??''))){'hsgq'=>'olt_hsgq','global/vsol'=>'olt_global',default=>'olt_'.strtolower((string)($r['olt']??''))};
            $source=$sources[$sourceKey]??null;
            $fresh=false;
            try {
                $ts=new \DateTimeImmutable($r['time']);
                $success=$source && !empty($source['last_success_at']) ? new \DateTimeImmutable($source['last_success_at']) : null;
                $fresh=($r['quality']??'')==='ok' && $ts<=$now && $ts>=$now->modify('-15 minutes')
                    && $success && $success<=$now && $success>=$now->modify('-15 minutes') && empty($source['last_error_code']);
            } catch (\Throwable) {}
            if ($fresh) {
                $r['reconciliation']=$key!==''?'observed':'unidentified';
                $r['status']=$key!=='' && in_array($r['reported_status'],['online','offline'],true)?ucfirst($r['reported_status']):'Unknown';
            }
            $groups[$key!==''?'serial:'.$key:'slot:'.$i][]=$i;
            if ($r['status']!=='Online') {
                $r['rx']=$r['tx']=$r['upstream']=null;
            }
            // Optical age is independent of status freshness.
            $optical=$r['optical_time']??null;
            if ($optical) {
                try {
                    $opticalAt=new \DateTimeImmutable($optical);
                    if ($opticalAt>$now || $opticalAt<$now->modify('-15 minutes')) $r['rx']=$r['tx']=$r['upstream']=null;
                } catch (\Throwable) { $r['rx']=$r['tx']=$r['upstream']=null; }
            }
            $r['last_reason']=$r['reason']??null;
            $r['reason']=null;
        }
        unset($r);
        foreach ($groups as $indices) {
            $online=array_values(array_filter($indices,fn($i)=>$rows[$i]['status']==='Online'));
            $otherFreshUnknown=array_filter($indices,fn($i)=>$rows[$i]['status']==='Unknown' && $rows[$i]['reconciliation']!=='stale');
            if (count($indices)===1) {
                $i=$indices[0]; $rows[$i]['counted']=true;
            } elseif (count($online)===1 && !$otherFreshUnknown) {
                $i=$online[0]; $rows[$i]['counted']=true;
                foreach ($indices as $j) if ($j!==$i) {
                    $rows[$j]['status']='Unknown';
                    $rows[$j]['reconciliation']='duplicate_registration';
                }
            } else {
                // Do not attribute a down cause to an ambiguous serial.
                $i=$indices[0]; $rows[$i]['counted']=true;
                foreach ($indices as $j) {
                    $rows[$j]['status']='Unknown'; $rows[$j]['reconciliation']='identity_conflict';
                    $rows[$j]['rx']=$rows[$j]['tx']=$rows[$j]['upstream']=null;
                }
            }
            if ($rows[$i]['status']==='Offline') $rows[$i]['reason']=$rows[$i]['last_reason'];
        }
        return $rows;
    }

    public static function currentOltRows(PDO $db, ?array $sources = null): array
    {
        $sources ??= $db->query("SELECT name,last_success_at,last_error_code FROM collector_status")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        $sql="SELECT upper(olt_id) AS olt,pon_id AS pon,onu_id AS onu,serial,vendor,status,reason,quality,
            rx_onu_dbm AS rx,tx_onu_dbm AS tx,rx_olt_dbm AS upstream,sampled_at AS time,
            coalesce(optical_sampled_at,CASE WHEN rx_onu_dbm IS NOT NULL OR tx_onu_dbm IS NOT NULL OR rx_olt_dbm IS NOT NULL THEN sampled_at END) AS optical_time,
            uptime_seconds,details
            FROM olt_samples JOIN (SELECT olt_id,max(sampled_at) AS sampled_at FROM olt_samples
              WHERE sampled_at BETWEEN now()-interval '2 hours' AND now() GROUP BY olt_id) latest USING(olt_id,sampled_at)
            ORDER BY olt,pon,onu";
        $rows=$db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) $row['details']=json_decode($row['details']??'{}',true)?:[];
        unset($row);
        return self::reconcileOnus($rows,$sources);
    }

    private static function bindingEvidence(PDO $db, string $serial): array
    {
        $acsSerial=SerialLinks::reverse($serial);
        $bound=DB::table('devices as d')->join('subscriptions as s','s.id','=','d.subscription_id')
            ->whereNotNull('d.bound_at')->whereRaw('upper(trim(d.serial))=?',[$acsSerial])
            ->get(['d.identity','d.method','d.bound_at'])->all();
        $archive=array_values(array_filter(GisAccount::directory(),fn($a)=>self::normalizeOpticalSerial($a['serial']??'')===$acsSerial && ($a['unique_user']??false)));
        $q=$db->prepare("SELECT last_inform,sampled_at,pppoe_candidates FROM acs_samples
            WHERE upper(btrim(serial))=? AND sampled_at BETWEEN now()-interval '15 minutes' AND now()
            ORDER BY sampled_at DESC LIMIT 2");
        $q->execute([$acsSerial]); $acsRows=$q->fetchAll(PDO::FETCH_ASSOC);
        $acs=$acsRows[0]??null;
        if ($acs && count($acsRows)>1 && $acsRows[0]['sampled_at']===$acsRows[1]['sampled_at']) $acs=null;
        $candidates=$acs?json_decode($acs['pppoe_candidates']??'[]',true):[];
        $candidates=is_array($candidates)?$candidates:[];
        $unique=isset($bound[0]) && count($bound)===1 && strtolower($bound[0]->method??'')==='pppoe' && $bound[0]->identity
            && DB::table('devices')->where('identity',$bound[0]->identity)->whereNotNull('bound_at')->count()===1;
        $session='unknown';
        if ($unique) {
            $q=$db->prepare("WITH fresh AS (SELECT max(sampled_at) AS at FROM traffic_samples
                WHERE sampled_at BETWEEN now()-interval '30 seconds' AND now()),
                complete AS (SELECT at FROM fresh JOIN collector_status ON name='routeros'
                WHERE last_error_code IS NULL AND last_success_at >= now()-interval '30 seconds')
                SELECT count(*) AS n,count(*) FILTER(WHERE method='PPPoE' AND identity=? AND online) AS active
                FROM traffic_samples JOIN complete ON sampled_at=at");
            $q->execute([$bound[0]->identity]); $r=$q->fetch(PDO::FETCH_ASSOC);
            if ($r && (int)$r['n']>0) $session=(int)$r['active']===1?'online':((int)$r['active']===0?'offline':'unknown');
        }
        return [
            'acs_serial'=>$acsSerial,'gpon_serial'=>$serial,'confirmed_pppoe'=>$unique?$bound[0]->identity:null,
            'binding_conflict'=>count($bound)>1 || (count($bound)===1 && strtolower($bound[0]->method??'')==='pppoe' && !$unique),
            'session_status'=>$session,
            'legacy_candidates'=>array_values(array_unique(array_filter(array_column($archive,'username')))),
            'acs_candidates'=>$candidates,
            'acs_last_inform'=>$acs['last_inform']??null,
        ];
    }

    public static function onu(array $input): ?array
    {
        $db=new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
        $db->exec("SET statement_timeout='3s'");
        $key=[$input['olt'],$input['pon'],$input['onu']];
        $serial=self::normalizeOpticalSerial($input['serial']??'');
        $rows=self::currentOltRows($db);
        $matches=array_values(array_filter($rows,fn($r)=>$r['olt']===$input['olt'] && (int)$r['pon']===(int)$input['pon']
            && (int)$r['onu']===(int)$input['onu'] && self::normalizeOpticalSerial($r['serial']??'')===$serial));
        $current=count($matches)===1?$matches[0]:null;
        if (!$current || $serial==='') return null;
        $key[]=$current['serial'];
        $q=$db->prepare("SELECT coalesce(optical_sampled_at,sampled_at) AS time,
            CASE WHEN status='online' AND quality='ok' THEN rx_onu_dbm END AS rx
            FROM olt_samples WHERE upper(olt_id)=? AND pon_id=? AND onu_id=? AND serial=?
            AND sampled_at BETWEEN now()-interval '24 hours' AND now()
            AND (optical_sampled_at IS NULL OR optical_sampled_at=sampled_at) ORDER BY sampled_at");
        $q->execute($key);
        $samples=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$db->prepare("WITH observations AS (
            SELECT sampled_at,status,reason,serial,lag(serial) OVER w AS prior_serial,
                lag(status) OVER w AS prev,lag(sampled_at) OVER w AS seen,quality,lag(quality) OVER w AS prev_quality
            FROM olt_samples WHERE upper(olt_id)=? AND pon_id=? AND onu_id=?
            AND sampled_at BETWEEN now()-interval '30 days' AND now() WINDOW w AS (ORDER BY sampled_at))
            SELECT sampled_at AS time,seen AS window_start,reason FROM observations WHERE upper(btrim(serial))=upper(?) AND upper(btrim(prior_serial))=upper(btrim(serial))
            AND prev='online' AND status='offline' AND quality='ok' AND prev_quality='ok' AND sampled_at-seen<=interval '15 minutes'
            ORDER BY sampled_at DESC LIMIT 3");
        $q->execute($key);
        $events=$q->fetchAll(PDO::FETCH_ASSOC);
        $binding=self::bindingEvidence($db,$serial);
        return compact('current','samples','events','binding');
    }

    private static function connections(): array
    {
        $active=null;
        $router=DB::table('network_sources')->where('kind','router')->first();
        if ($router && !$router->failed && $router->snapshot && $router->synced_at && abs(time()-strtotime($router->synced_at))<=min(120,(int)$router->seconds+25)) {
            try {
                $rows=\Illuminate\Support\Facades\Crypt::decrypt($router->snapshot);
                $active=[];
                foreach ($rows as $row) {
                    if (str_starts_with($row[0],'PPPoE · ')) $active[substr($row[0],strlen('PPPoE · '))]=true;
                }
            } catch (\Throwable) { $active=null; }
        }
        $rows=DB::table('users as u')->where('u.is_admin',false)
            ->leftJoin('subscriptions as s','s.user_id','=','u.id')
            ->leftJoin('devices as d','d.subscription_id','=','s.id')
            ->get(['u.id','d.method','d.identity','d.bound_at']);
        // A customer is offline only when every location is confirmed offline.
        $states=[];
        foreach ($rows as $row) {
            $known=$active!==null && $row->bound_at && $row->method==='PPPoE' && $row->identity!==null && $row->identity!=='';
            $state=$known ? (isset($active[$row->identity]) ? 2 : 0) : 1;
            $states[$row->id]=max($states[$row->id]??0,$state);
        }
        $n=array_count_values($states);
        return ['total'=>count($states),'online'=>$n[2]??0,'offline'=>$n[0]??0,'unknown'=>$n[1]??0,
            'at'=>$active===null?null:$router->synced_at];
    }

    public static function read(string $action): array
    {
        $db = new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
        $db->exec("SET statement_timeout='3s'");
        $sources = $db->query("SELECT name, row_count, last_success_at, last_error_code
            FROM collector_status")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        if ($action === 'noc') {
            $oltRows=self::currentOltRows($db,$sources);
            $events=$db->query("WITH observations AS (
                SELECT olt_id,pon_id,onu_id,serial,reason,status,sampled_at,quality,
                lag(status) OVER w AS prev,lag(sampled_at) OVER w AS seen,lag(quality) OVER w AS prev_quality,
                min(sampled_at) FILTER(WHERE status='online' AND quality='ok') OVER (w ROWS BETWEEN 1 FOLLOWING AND UNBOUNDED FOLLOWING) AS recovered
                FROM olt_samples WHERE sampled_at>now()-interval '24 hours'
                WINDOW w AS (PARTITION BY olt_id,pon_id,onu_id,upper(btrim(serial)) ORDER BY sampled_at))
                SELECT upper(olt_id) AS olt,pon_id,onu_id,serial,reason,sampled_at,seen AS window_start,recovered
                FROM observations WHERE status='offline' AND prev='online' AND quality='ok' AND prev_quality='ok'
                AND serial IS NOT NULL AND sampled_at-seen<=interval '15 minutes' ORDER BY sampled_at DESC LIMIT 50")
                ->fetchAll(PDO::FETCH_ASSOC);
            $excluded=[];
            foreach ($oltRows as $r) if (in_array($r['reconciliation'],['duplicate_registration','identity_conflict'],true)) {
                $excluded[$r['olt'].':'.$r['pon'].':'.$r['onu'].':'.self::normalizeOpticalSerial($r['serial'])]=true;
            }
            $events=array_slice(array_values(array_filter($events,fn($e)=>!isset($excluded[$e['olt'].':'.$e['pon_id'].':'.$e['onu_id'].':'.self::normalizeOpticalSerial($e['serial'])]))),0,5);
            $people=[]; $links=SerialLinks::all();
            foreach (GisAccount::directory() as $a) {
                if ($sn=SerialLinks::gpon($a['serial'],$links)) $people[$sn][]=$a['name']?:$a['code'];
            }
            foreach (DB::table('devices as d')->join('subscriptions as s','s.id','=','d.subscription_id')
                ->join('users as u','u.id','=','s.user_id')->whereNotNull('d.bound_at')->get(['d.serial','u.name']) as $device) {
                if ($sn=SerialLinks::gpon($device->serial,$links)) $people[$sn][]=$device->name;
            }
            foreach ($events as $i=>$event) {
                $matches=$people[strtoupper(trim($event['serial']??''))]??[];
                $events[$i]['customer']=count($matches)===1?$matches[0]:null;
            }
            $connections=self::connections();
            $wan=WanDashboard::chart();
            $sessions=$db->query("SELECT count(*) FILTER(WHERE method='PPPoE' AND online) AS active,
                count(*) FILTER(WHERE method='IPoE/Static') AS queues,max(sampled_at) AS at
                FROM traffic_samples WHERE sampled_at=(SELECT max(sampled_at) FROM traffic_samples)
                AND sampled_at>now()-interval '1 minute'")->fetch(PDO::FETCH_ASSOC);
            $olts=[]; $counts=['online'=>0,'offline'=>0,'unknown'=>0];
            foreach ($oltRows as $r) {
                $name=$r['olt']; $state=strtolower($r['status']);
                $olts[$name]??=['name'=>$name,'at'=>$r['time'],'online'=>0,'offline'=>0,'unknown'=>0,'weak'=>0,'duplicates'=>0,'registrations'=>0,'total'=>0];
                $olts[$name]['registrations']++;
                if ($r['reconciliation']==='duplicate_registration') $olts[$name]['duplicates']++;
                else { $olts[$name][$state]++; $olts[$name]['total']++; }
                if ($r['status']==='Online' && is_numeric($r['rx']) && (float)$r['rx'] < -27) $olts[$name]['weak']++;
                if ($r['counted']) $counts[$state]++;
            }
            $olts=array_values($olts);
            $money=DB::selectOne("SELECT coalesce(sum(i.amount) FILTER (WHERE p.invoice_id IS NULL),0) outstanding,
                (SELECT coalesce(sum(amount),0) FROM cash_lines WHERE (paid_at AT TIME ZONE 'Asia/Jakarta')::date=(now() AT TIME ZONE 'Asia/Jakarta')::date) received,
                count(*) FILTER (WHERE p.invoice_id IS NULL AND i.due_date+2 <= (now() AT TIME ZONE 'Asia/Jakarta')::date) eligible
                FROM invoices i LEFT JOIN manual_payments p ON p.invoice_id=i.id");
            $traffic=$db->query("SELECT sampled_at,round(sum(tx_bps)/1000000,2) AS up,
                round(sum(rx_bps)/1000000,2) AS down
                FROM traffic_samples WHERE sampled_at>now()-interval '10 minutes'
                AND method IN ('PPPoE','IPoE/Static') AND tx_bps IS NOT NULL AND rx_bps IS NOT NULL
                GROUP BY sampled_at ORDER BY sampled_at")->fetchAll(PDO::FETCH_ASSOC);
            return compact('connections','wan','sessions','olts','counts','events','money','sources','traffic');
        }
        if ($action === 'olt') {
            return ['sources'=>$sources,'rows'=>self::currentOltRows($db,$sources)];
        }
        $devices = DB::table('devices as d')->join('subscriptions as s','s.id','=','d.subscription_id')
            ->join('users as u','u.id','=','s.user_id')->whereNotNull('d.identity')->whereNotNull('d.method')
            ->get(['d.subscription_id','s.location','d.identity','d.method','d.serial','s.plan','s.speed','u.name as customer']);
        $sql = "SELECT source_key, identity, method, sampled_at, tx_bps AS up_bps, rx_bps AS down_bps,
            tx_bytes AS up_bytes, rx_bytes AS down_bytes, target, tx_delta AS up_delta, rx_delta AS down_delta, quality,
            (uptime_seconds * interval '1 second')::text AS uptime
            FROM traffic_samples WHERE sampled_at=(SELECT max(sampled_at) FROM traffic_samples)
            AND sampled_at > now()-interval '2 hours'";
        $samples = collect($db->query($sql)->fetchAll(PDO::FETCH_ASSOC))->keyBy('source_key');
        $rows = [];
        $bound = [];
        foreach ($devices as $device) {
            $key = ($device->method === 'PPPoE' ? 'router:pppoe:' : 'router:ip:').$device->identity;
            if ($samples->has($key)) {
                $bound[$key] = $device;
            }
        }
        $archive=[];
        $profiles=GisAccount::directory();
        $verified=$profiles?GisAccount::verifiedAddresses():[];
        $ipCounts=array_count_values(array_filter(array_map(fn($a)=>GisAccount::hostIp($a['ip']??''),$profiles)));
        foreach ($profiles as $a) {
            if ($a['method']==='pppoe' && $a['unique_user'] && $a['username']) {
                $archive['router:pppoe:'.$a['username']][]=$a;
            } elseif ($a['unique_ip'] && ($ip=GisAccount::hostIp($a['ip']??'')) && ($ipCounts[$ip]??0)===1
                && ($a['method']==='static' || ($a['method']==='ipoe' && ($verified[$a['id']]??null)===$ip))) {
                $archive['router:ip:'.$ip][]=$a;
            }
        }
        foreach ($samples as $key=>$sample) {
            $sample['linked'] = isset($bound[$key]);
            if ($sample['linked']) {
                $sample = array_merge($sample, (array) $bound[$key]);
            }
            if (!$sample['linked'] && count($archive[$key]??[])===1) {
                $a=$archive[$key][0];
                $sample['legacy_id']=$a['id'];
                $sample['customer']=$a['name'];
                $sample['plan']=$a['plan'];
            }
            $rows[] = $sample;
        }
        return ['sources'=>$sources,'rows'=>$rows,'state'=>['time'=>$samples->first()['sampled_at'] ?? null,
            'matched'=>count($bound),'queues'=>$samples->count(),'bound'=>$devices->count()]];
    }

    public static function opticalRx(PDO $db, array $gisDevices, ?\DateTimeImmutable $now = null): array
    {
        $serials = [];
        foreach ($gisDevices as $device) {
            $serial = self::normalizeOpticalSerial($device['serial'] ?? '');
            if ($serial !== '') {
                $serials[$serial] = $serial;
            }
        }
        if ($serials === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($serials), '?'));
        $sql = "WITH ranked AS (
            SELECT olt_id, pon_id, onu_id, serial, status, quality, rx_onu_dbm, optical_sampled_at, sampled_at,
                DENSE_RANK() OVER (
                    PARTITION BY olt_id, pon_id, onu_id ORDER BY sampled_at DESC
                ) AS newest
            FROM olt_samples
            WHERE sampled_at >= now()-interval '15 minutes'
        ), latest AS (
            SELECT *, COUNT(*) OVER (PARTITION BY olt_id, pon_id, onu_id) AS latest_count
            FROM ranked WHERE newest = 1
        )
        SELECT upper(btrim(serial, E' \t\n\r\013\f')) AS serial, status, quality, rx_onu_dbm, optical_sampled_at, sampled_at
        FROM latest
        WHERE latest_count = 1 AND serial IS NOT NULL AND btrim(serial, E' \t\n\r\013\f') <> ''
            AND upper(btrim(serial, E' \t\n\r\013\f')) IN ($placeholders)";
        try {
            $statement = $db->prepare($sql);
            $statement->execute(array_values($serials));

            return self::resolveOpticalRx(
                $gisDevices,
                $statement->fetchAll(PDO::FETCH_ASSOC),
                $now ?? new \DateTimeImmutable('now'),
            );
        } catch (\Throwable) {
            return [];
        }
    }

    public static function resolveOpticalRx(array $gisDevices, array $latestSamples, \DateTimeImmutable $now): array
    {
        $deviceCounts = $mapCounts = $serialByPoint = [];
        foreach ($gisDevices as $device) {
            $pointId = (int) ($device['id'] ?? 0);
            $serial = self::normalizeOpticalSerial($device['serial'] ?? '');
            if ($pointId < 1 || $serial === '') {
                continue;
            }
            $deviceCounts[$pointId] = ($deviceCounts[$pointId] ?? 0) + 1;
            $mapCounts[$serial] = ($mapCounts[$serial] ?? 0) + 1;
            $serialByPoint[$pointId] = $serial;
        }

        $sampleCounts = [];
        foreach ($latestSamples as $sample) {
            $serial = self::normalizeOpticalSerial($sample['serial'] ?? '');
            if ($serial !== '' && strtolower((string)($sample['status']??'online'))!=='offline') {
                $sampleCounts[$serial] = ($sampleCounts[$serial] ?? 0) + 1;
            }
        }

        $result = [];
        foreach ($serialByPoint as $pointId => $serial) {
            if (($deviceCounts[$pointId] ?? 0) !== 1 || ($mapCounts[$serial] ?? 0) !== 1
                || ($sampleCounts[$serial] ?? 0) !== 1) {
                continue;
            }
            foreach ($latestSamples as $sample) {
                if (self::normalizeOpticalSerial($sample['serial'] ?? '') !== $serial
                    || strtolower((string)($sample['status']??'online'))!=='online'
                    || ($sample['quality'] ?? null) !== 'ok' || ! is_numeric($sample['rx_onu_dbm'] ?? null)) {
                    continue;
                }
                $rx = (float) $sample['rx_onu_dbm'];
                if (! is_finite($rx) || $rx < -40 || $rx >= 0) {
                    continue;
                }
                $time = $sample['optical_sampled_at'] ?? $sample['sampled_at'] ?? null;
                if (! is_string($time) || trim($time) === '') {
                    continue;
                }
                try {
                    $sampledAt = new \DateTimeImmutable($time);
                } catch (\Throwable) {
                    continue;
                }
                if ($sampledAt > $now || $sampledAt < $now->sub(new \DateInterval('PT15M'))) {
                    continue;
                }
                $result[(int) $pointId] = [
                    'rx' => $rx,
                    'sampled_at' => (string) $time,
                ];
            }
        }

        return $result;
    }

    private static function normalizeOpticalSerial(mixed $serial): string
    {
        return strtoupper(trim(is_string($serial) ? $serial : '', " \t\n\r\013\f"));
    }
}
