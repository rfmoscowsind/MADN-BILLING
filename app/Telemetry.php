<?php

namespace App;

use Illuminate\Support\Facades\DB;
use PDO;

final class Telemetry
{
    public static function onu(array $input): ?array
    {
        $db=new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
        $db->exec("SET statement_timeout='3s'");
        $key=[$input['olt'],$input['pon'],$input['onu']];
        $q=$db->prepare("SELECT upper(olt_id) AS olt,pon_id AS pon,onu_id AS onu,serial,vendor,
            initcap(status) AS status,reason,quality,rx_onu_dbm AS rx,tx_onu_dbm AS tx,rx_olt_dbm AS upstream,sampled_at AS time
            FROM olt_samples WHERE upper(olt_id)=? AND pon_id=? AND onu_id=?
            AND sampled_at BETWEEN now()-interval '2 hours' AND now() ORDER BY sampled_at DESC LIMIT 1");
        $q->execute($key);
        $current=$q->fetch(PDO::FETCH_ASSOC);
        if (!$current || !$current['serial'] || $current['serial']!==$input['serial']) return null;
        $key[]=$current['serial'];
        $q=$db->prepare("SELECT sampled_at AS time,
            CASE WHEN status='online' AND quality='ok' THEN rx_onu_dbm END AS rx
            FROM olt_samples WHERE upper(olt_id)=? AND pon_id=? AND onu_id=? AND serial=?
            AND sampled_at BETWEEN now()-interval '24 hours' AND now() ORDER BY sampled_at");
        $q->execute($key);
        $samples=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$db->prepare("WITH observations AS (
            SELECT sampled_at,status,reason,serial,lag(serial) OVER w AS prior_serial,
                lag(status) OVER w AS prev,lag(sampled_at) OVER w AS seen
            FROM olt_samples WHERE upper(olt_id)=? AND pon_id=? AND onu_id=?
            AND sampled_at BETWEEN now()-interval '30 days' AND now() WINDOW w AS (ORDER BY sampled_at))
            SELECT sampled_at AS time,reason FROM observations WHERE serial=? AND prior_serial=serial
            AND prev='online' AND status='offline' AND sampled_at-seen<=interval '15 minutes'
            ORDER BY sampled_at DESC LIMIT 3");
        $q->execute($key);
        $events=$q->fetchAll(PDO::FETCH_ASSOC);
        return compact('current','samples','events');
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
            $events=$db->query("WITH observations AS (
                SELECT olt_id,pon_id,onu_id,serial,reason,status,sampled_at,
                lag(status) OVER w AS prev,lag(sampled_at) OVER w AS seen,
                min(sampled_at) FILTER(WHERE status='online') OVER (w ROWS BETWEEN 1 FOLLOWING AND UNBOUNDED FOLLOWING) AS recovered
                FROM olt_samples WHERE sampled_at>now()-interval '24 hours'
                WINDOW w AS (PARTITION BY olt_id,pon_id,onu_id,upper(serial) ORDER BY sampled_at))
                SELECT upper(olt_id) AS olt,pon_id,onu_id,serial,reason,sampled_at,recovered
                FROM observations WHERE status='offline' AND prev='online'
                AND sampled_at-seen<=interval '15 minutes' ORDER BY sampled_at DESC LIMIT 5")
                ->fetchAll(PDO::FETCH_ASSOC);
            $people=[];
            foreach (GisAccount::directory() as $a) {
                if ($a['serial']) $people[$a['serial']][]=$a['name']?:$a['code'];
            }
            foreach (DB::table('devices as d')->join('subscriptions as s','s.id','=','d.subscription_id')
                ->join('users as u','u.id','=','s.user_id')->whereNotNull('d.bound_at')->get(['d.serial','u.name']) as $device) {
                if ($device->serial) $people[strtoupper(trim($device->serial))][]=$device->name;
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
            $olts=$db->query("SELECT upper(olt_id) AS name,max(sampled_at) AS at,count(*) AS total,
                count(*) FILTER(WHERE status='online') AS online,count(*) FILTER(WHERE status='offline') AS offline,
                count(*) FILTER(WHERE quality='ok' AND status='online' AND rx_onu_dbm < -27) AS weak
                FROM olt_samples JOIN (SELECT olt_id,max(sampled_at) AS sampled_at FROM olt_samples
                WHERE sampled_at>now()-interval '15 minutes' GROUP BY olt_id) latest USING(olt_id,sampled_at)
                GROUP BY olt_id ORDER BY olt_id")->fetchAll(PDO::FETCH_ASSOC);
            $counts=$db->query("SELECT status,count(*) AS n FROM olt_samples JOIN
                (SELECT olt_id,max(sampled_at) sampled_at FROM olt_samples
                 WHERE sampled_at>now()-interval '15 minutes' GROUP BY olt_id) last USING(olt_id,sampled_at)
                GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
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
            $sql = "SELECT upper(olt_id) AS olt, pon_id AS pon, onu_id AS onu, serial,
                initcap(status) AS status, CASE WHEN quality='ok' AND status='online' THEN rx_onu_dbm END AS rx,
                CASE WHEN quality='ok' AND status='online' THEN tx_onu_dbm END AS tx, reason, sampled_at AS time
                FROM olt_samples o JOIN (
                    SELECT olt_id, max(sampled_at) AS sampled_at FROM olt_samples
                    WHERE sampled_at > now()-interval '2 hours' GROUP BY olt_id
                ) latest USING (olt_id,sampled_at) ORDER BY olt,pon,onu";
            return ['sources'=>$sources,'rows'=>$db->query($sql)->fetchAll(PDO::FETCH_ASSOC)];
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
            SELECT olt_id, pon_id, onu_id, serial, quality, rx_onu_dbm, sampled_at,
                DENSE_RANK() OVER (
                    PARTITION BY olt_id, pon_id, onu_id ORDER BY sampled_at DESC
                ) AS newest
            FROM olt_samples
            WHERE sampled_at >= now()-interval '15 minutes'
        ), latest AS (
            SELECT *, COUNT(*) OVER (PARTITION BY olt_id, pon_id, onu_id) AS latest_count
            FROM ranked WHERE newest = 1
        )
        SELECT upper(btrim(serial, E' \t\n\r\013\f')) AS serial, quality, rx_onu_dbm, sampled_at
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
            if ($serial !== '') {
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
                    || ($sample['quality'] ?? null) !== 'ok' || ! is_numeric($sample['rx_onu_dbm'] ?? null)) {
                    continue;
                }
                $rx = (float) $sample['rx_onu_dbm'];
                if (! is_finite($rx) || $rx < -40 || $rx >= 0) {
                    continue;
                }
                $time = $sample['sampled_at'] ?? null;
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
                    'sampled_at' => (string) $sample['sampled_at'],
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
