<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CircuitAccess
{
    public static function applies(object $intent): bool
    {
        return in_array($intent->access_mode, ['ipoe_fixed', 'static_fixed'], true);
    }

    public static function configuration(object $intent): array
    {
        $target = config('network.targets')[$intent->nas_id] ?? [];
        $policy = $target['circuit_access'] ?? [];
        $circuit = $policy['circuits'][$intent->circuit_id] ?? [];
        VerifiedAdapter::evidence($policy['evidence'] ?? []);
        if (! config('network.enabled') || (int) config('network.organization_id') !== $intent->organization_id
            || $intent->auth_authority !== 'local' || ($policy['verified'] ?? false) !== true
            || ($circuit['dedicated_vlan_verified'] ?? false) !== true
            || ! is_int($circuit['vlan_id'] ?? null) || $circuit['vlan_id'] < 1 || $circuit['vlan_id'] > 4094
            || ! preg_match('/^(?:[0-9]{1,3}\.){3}[0-9]{1,3}\/(?:[89]|[12][0-9]|30)$/D', $circuit['network'] ?? '')
            || ! AddressMode::contains($circuit['network'] ?? '0.0.0.0/32', $intent->ip_address)) {
            throw new RuntimeException('circuit_capability_not_verified');
        }
        [$network, $bits] = explode('/', $circuit['network']);
        $mask = 0xFFFFFFFF << (32 - (int) $bits);
        if (! filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || (ip2long($network) & $mask) !== ip2long($network)
            || ! AddressMode::contains($circuit['network'], $circuit['gateway'] ?? '')
            || $circuit['gateway'] === $intent->ip_address) {
            throw new RuntimeException('circuit_gateway_not_configured');
        }
        foreach (['interface', 'parent_interface'] as $key) {
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $circuit[$key] ?? '')) {
                throw new RuntimeException('circuit_interface_not_configured');
            }
        }
        if ($intent->access_mode === 'ipoe_fixed' && ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $circuit['dhcp_server'] ?? '')) {
            throw new RuntimeException('circuit_dhcp_not_configured');
        }
        if (! is_array($policy['support_endpoints'] ?? null) || $policy['support_endpoints'] === [] || count($policy['support_endpoints']) > 16) {
            throw new RuntimeException('circuit_support_policy_not_configured');
        }
        foreach ($policy['support_endpoints'] as $endpoint) {
            if (! filter_var($endpoint['address'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || ! in_array($endpoint['protocol'] ?? '', ['tcp', 'udp'], true)
                || ! in_array($endpoint['port'] ?? null, [53, 80, 443], true)) {
                throw new RuntimeException('circuit_support_policy_invalid');
            }
        }

        return $target;
    }

    public static function capability(array $target): bool
    {
        return ($target['circuit_access']['verified'] ?? false) === true
            && VerifiedAdapter::available($target['circuit_access']['evidence'] ?? []);
    }

    public static function router(object $intent): RouterOsCircuit
    {
        return new RouterOsCircuit(self::configuration($intent));
    }

    public static function applyMirror(object $intent): void
    {
        $aaa = DB::connection('aaa');
        if ($aaa->getDatabaseName() === DB::connection()->getDatabaseName()) {
            throw new RuntimeException('aaa_must_be_separate_database');
        }
        $fields = self::fields($intent);
        $aaa->transaction(function () use ($aaa, $intent, $fields): void {
            $aaa->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['madn-circuit:'.$intent->id]);
            $old = $aaa->table('madn_managed_circuits')->where('intent_id', $intent->id)->lockForUpdate()->first();
            if ($old && ($old->organization_id !== $intent->organization_id || $old->nas_id !== $intent->nas_id || $old->version > $intent->version)) {
                throw new RuntimeException('circuit_mirror_ownership_conflict');
            }
            if (($intent->applied_version ?? 0) === $intent->version && (! $old || $old->version !== $intent->version)) {
                throw new RuntimeException('circuit_mirror_drift');
            }
            if ($old && $old->version === $intent->version) {
                self::matches($old, $fields);

                return;
            }
            $aaa->table('madn_managed_circuits')->updateOrInsert(['intent_id' => $intent->id], [...$fields, 'updated_at' => now()]);
            self::matches($aaa->table('madn_managed_circuits')->where('intent_id', $intent->id)->first(), $fields);
        });
    }

    public static function assertMirrorDisabled(object $intent): void
    {
        if ($intent->desired_state !== 'disabled') {
            throw new RuntimeException('circuit_not_disabled');
        }
        self::matches(DB::connection('aaa')->table('madn_managed_circuits')->where('intent_id', $intent->id)->first(), self::fields($intent));
    }

    private static function fields(object $intent): array
    {
        return ['organization_id' => $intent->organization_id, 'nas_id' => $intent->nas_id, 'version' => $intent->version,
            'access_mode' => $intent->access_mode, 'circuit_id' => $intent->circuit_id, 'mac_address' => $intent->mac_address,
            'ip_address' => $intent->ip_address, 'desired_state' => $intent->desired_state, 'authentication' => 'non_authoritative_reject'];
    }

    private static function matches(?object $actual, array $fields): void
    {
        foreach ($fields as $key => $value) {
            if (! $actual || $actual->{$key} !== $value) {
                throw new RuntimeException('circuit_mirror_readback_mismatch');
            }
        }
    }
}
