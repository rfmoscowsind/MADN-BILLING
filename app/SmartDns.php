<?php

namespace App;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SmartDns
{
    public const PROFILES = ['Resolve only','Adblock','Family','Security','Security + Adblock','Full recursion'];

    // Read only. Never trust a stored PPP address after session churn.
    public static function preview(): array
    {
        $router = DB::table('network_sources')->where('kind','router')->first();
        $sessions = null;
        if ($router && !$router->failed && $router->snapshot && $router->synced_at) {
            $age = time() - strtotime($router->synced_at);
            if ($age >= 0 && $age <= min(120, (int)$router->seconds + 25)) {
                try {
                    $sessions = Crypt::decrypt($router->snapshot);
                } catch (\Throwable) {
                    $sessions = null;
                }
            }
        }
        $devices = DB::table('devices')->whereNotNull('bound_at')
            ->get(['subscription_id','method','identity','wan_ip'])->all();
        return self::targets($devices, is_array($sessions) ? $sessions : null);
    }

    public static function targets(array $devices, ?array $sessions): array
    {
        $byUser = $owners = $byService = $bindings = $result = [];
        foreach ($sessions ?? [] as $row) {
            if (!is_array($row) || !is_string($row[0] ?? null) || !str_starts_with($row[0], 'PPPoE · ')) continue;
            $name = substr($row[0], strlen('PPPoE · '));
            $ip = (string)($row[1] ?? '');
            $byUser[$name][] = $ip;
            $owners[$ip][] = $name;
        }
        foreach ($devices as $d) {
            $byService[$d->subscription_id][] = $d;
            $bindings[strtolower(trim((string)$d->identity))][] = $d;
            if ($d->method !== 'PPPoE' && $d->wan_ip) $owners[explode('/', $d->wan_ip)[0]][] = 'reserved';
        }
        foreach ($byService as $id => $list) {
            $d = $list[0];
            $key = strtolower(trim((string)$d->identity));
            $ips = $byUser[$d->identity] ?? [];
            $ip = $ips[0] ?? '';
            $reason = match (true) {
                count($list)!==1 || !$key || count($bindings[$key])!==1 => 'Binding ambigu',
                $d->method !== 'PPPoE' => 'Verifikasi sumber IP',
                $sessions === null => 'Snapshot kedaluwarsa atau gagal',
                !$ips => 'Sesi tidak aktif',
                count($ips)!==1 => 'Sesi ganda',
                !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE)
                    || (int)explode('.', $ip)[0] >= 224 => 'IPv4 tidak valid',
                count($owners[$ip])!==1 => 'Konflik IP',
                default => null,
            };
            $result[$id] = $reason ?? $ip.'/32';
        }
        return $result;
    }

    // Compile only the managed delta. Refuse edits if another operator changed a key.
    public static function reconcile(array $config, array $managed, array $desired): array
    {
        $map = $config['networkGroupMap'] ?? null;
        if (!is_array($map) || ($config['enableBlocking'] ?? null)!==true) throw new \DomainException('Advanced Blocking unavailable');
        $groups = array_column($config['groups'] ?? [], 'name');
        foreach ([$managed,$desired] as $entries) {
            foreach ($entries as $cidr=>$group) {
                if (!str_ends_with($cidr,'/32') || !filter_var(substr($cidr,0,-3),FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
                    || !in_array($group,$groups,true)) throw new \DomainException('Invalid DNS target or group');
            }
        }
        foreach ($managed as $cidr=>$group) {
            if (($map[$cidr] ?? null)!==$group) throw new \DomainException('DNS mapping changed');
            unset($map[$cidr]);
        }
        if (array_intersect_key($map,$desired)) throw new \DomainException('Unmanaged DNS mapping');
        $config['networkGroupMap'] = $map + $desired;
        return $config;
    }
}
