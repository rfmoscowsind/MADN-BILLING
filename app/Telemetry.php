<?php

namespace App;

use Illuminate\Support\Facades\DB;
use PDO;

final class Telemetry
{
    public static function read(string $action): array
    {
        $db = new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
        $db->exec("SET statement_timeout='3s'");
        $sources = $db->query("SELECT name, row_count, last_success_at, last_error_code
            FROM collector_status")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        if ($action === 'olt') {
            $sql = "SELECT upper(olt_id) AS olt, pon_id AS pon, onu_id AS onu, serial,
                initcap(status) AS status, rx_onu_dbm AS rx, reason, sampled_at AS time
                FROM olt_samples o JOIN (
                    SELECT olt_id, max(sampled_at) AS sampled_at FROM olt_samples
                    WHERE sampled_at > now()-interval '2 hours' GROUP BY olt_id
                ) latest USING (olt_id,sampled_at) ORDER BY olt,pon,onu";
            return ['sources'=>$sources,'rows'=>$db->query($sql)->fetchAll(PDO::FETCH_ASSOC)];
        }
        $devices = DB::table('devices')->whereNotNull('identity')->whereNotNull('method')->get(['identity','method']);
        $sql = "SELECT source_key, identity, method, sampled_at, tx_bps AS up_bps, rx_bps AS down_bps,
            tx_delta AS up_delta, rx_delta AS down_delta, quality,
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
        foreach ($samples as $key=>$sample) {
            $sample['linked'] = isset($bound[$key]);
            if ($sample['linked']) $sample['method'] = $bound[$key]->method;
            $rows[] = $sample;
        }
        return ['sources'=>$sources,'rows'=>$rows,'state'=>['time'=>$samples->first()['sampled_at'] ?? null,
            'matched'=>count($bound),'queues'=>$samples->count(),'bound'=>$devices->count()]];
    }
}
