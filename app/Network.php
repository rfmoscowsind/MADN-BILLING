<?php

namespace App;

use Illuminate\Support\Facades\{Cache, Crypt, DB, Http};
use RouterOS\{Client, Query};

class Network
{
    public static function collect(string $kind, bool $force = false): void
    {
        Cache::lock("inventory-$kind", 90)->get(function () use ($kind, $force) {
            $q = DB::table('network_sources')->where('kind', $kind);
            $s = $q->first();
            if (!$s || (!$force && $s->attempted_at && strtotime($s->attempted_at)+$s->seconds > time())) return;
            $q->update(['attempted_at'=>now()->utc()->toIso8601String()]);
            try {
                if (!in_array("$s->host:$s->port", config("network.$kind"), true)) throw new \Exception();
                $password = $s->password ? Crypt::decryptString($s->password) : '';
                $rows = [];
                if ($kind === 'acs') {
                    $http = Http::withoutRedirecting()->timeout(8);
                    if ($s->username) $http = $http->withBasicAuth($s->username, $password);
                    $response = $http->get("http://$s->host:$s->port/devices", [
                        'projection'=>'_deviceId,_lastInform','limit'=>1000,
                    ]);
                    $items = $response->json();
                    if (!$response->ok() || !is_array($items) || !array_is_list($items)) throw new \Exception();
                    foreach ($items as $item) {
                        $id = $item['_deviceId'] ?? [];
                        $rows[] = [$id['_ProductClass'] ?? 'ONT', $id['_SerialNumber'] ?? $item['_id'], $item['_lastInform'] ?? null];
                    }
                } else {
                    $client = new Client(['host'=>$s->host,'port'=>$s->port,'user'=>$s->username,
                        'pass'=>$password,'attempts'=>1,'timeout'=>5,'socket_timeout'=>8]);
                    foreach (['/ppp/active/print'=>'name,address,uptime,service','/queue/simple/print'=>'name,target,rate'] as $path=>$fields) {
                        $items = $client->query((new Query($path))->equal('.proplist',$fields))->read();
                        if (!is_array($items) || isset($items['after'])) throw new \Exception();
                        foreach ($items as $item) {
                            if (!isset($item['name'])) throw new \Exception();
                            if (isset($item['service']) && $item['service'] !== 'pppoe') continue;
                            $rows[] = isset($item['target'])
                                ? ['Queue · '.$item['name'],$item['target'],$item['rate'] ?? '—']
                                : ['PPPoE · '.$item['name'],$item['address'] ?? '—',$item['uptime'] ?? '—'];
                        }
                    }
                }
                $q->update(['snapshot'=>Crypt::encrypt($rows),'synced_at'=>now()->utc()->toIso8601String(),'failed'=>false]);
            } catch (\Throwable $e) {
                logger()->warning('Inventory unavailable', ['kind'=>$kind,'type'=>$e::class]);
                $q->update(['failed'=>true]);
            }
        });
    }

    public static function matchSerials($rows): void
    {
        $source = DB::table('network_sources')->where('kind','acs')->first();
        if (!$source?->snapshot) return;
        $devices = collect(Crypt::decrypt($source->snapshot))->groupBy(fn ($device) => $device[1]);
        foreach ($rows as $row) {
            $matches = $row->serial ? $devices->get($row->serial) : null;
            if ($matches?->count() !== 1) continue;
            [$row->model, , $row->observed_at] = $matches->first();
            $row->online = null;
            $row->inform = true;
        }
    }

    public static function data(): array
    {
        $data = [];
        foreach (DB::table('network_sources')->get() as $s) {
            $data[$s->kind] = [
                'host'=>$s->host,'port'=>$s->port,'username'=>$s->username,'seconds'=>$s->seconds,
                'failed'=>$s->failed,'time'=>$s->synced_at,
                'rows'=>$s->snapshot ? Crypt::decrypt($s->snapshot) : [],
            ];
        }
        return $data;
    }
}
