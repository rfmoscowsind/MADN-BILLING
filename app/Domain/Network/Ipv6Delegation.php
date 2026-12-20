<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class Ipv6Delegation
{
    public static function configured(object $intent): void
    {
        if (empty($intent->ipv6_pd_prefix)) {
            return;
        }
        $target = config('network.targets')[$intent->nas_id] ?? [];
        if ($intent->auth_authority !== 'radius' || ! self::capability($target) || CircuitAccess::applies($intent)) {
            throw new RuntimeException('ipv6_pd_capability_not_verified');
        }
        $contract = $target['ipv6_pd_contract'];
        $service = $contract['services'][$intent->pppoe_username] ?? [];
        if (! is_string($service['interface'] ?? null) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $service['interface'])
            || ($service['prefix'] ?? null) !== $intent->ipv6_pd_prefix) {
            throw new RuntimeException('ipv6_service_contract_not_verified');
        }
        $mapping = DB::table('network_profile_mappings')->where('organization_id', $intent->organization_id)->where('id', $intent->mapping_id)->first();
        if (($mapping->local_profile ?? null) === ($target['restricted_local_profile'] ?? null)) {
            throw new RuntimeException('ipv6_distinct_restricted_profile_required');
        }
        foreach ([$mapping->local_profile ?? '', $target['restricted_local_profile'] ?? ''] as $profile) {
            if ($profile === '') {
                throw new RuntimeException('ipv6_profile_not_mapped');
            }
            VerifiedAdapter::fingerprint($contract['profile_sha256'][$profile] ?? null);
        }
        $approved = false;
        foreach ($target['ipv6_pd_networks'] ?? [] as $network) {
            if (self::contains($network, $intent->ipv6_pd_prefix)) {
                $approved = true;
            }
        }
        if (! $approved || ! DB::table('ipv6_reservations')->where('organization_id', $intent->organization_id)->where('intent_id', $intent->id)
            ->where('network', $intent->ipv6_pd_prefix)->where('kind', 'delegated')->whereNull('released_at')->exists()) {
            throw new RuntimeException('ipv6_pd_reservation_not_approved');
        }
    }

    public static function capability(array $target): bool
    {
        $contract = $target['ipv6_pd_contract'] ?? [];

        return ($target['ipv6_pd_verified'] ?? false) === true && ($target['radius_authority_verified'] ?? false) === true
            && VerifiedAdapter::available($contract['evidence'] ?? [])
            && is_string($contract['policy_sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $contract['policy_sha256']) === 1;
    }

    public static function contains(string $network, string $prefix): bool
    {
        $a = self::parts($network);
        $b = self::parts($prefix);
        if (! $a || ! $b || $a[1] > $b[1]) {
            return false;
        }

        return self::sameBits($a[0], $b[0], $a[1]);
    }

    public static function overlaps(string $left, string $right): bool
    {
        $a = self::parts($left);
        $b = self::parts($right);
        if (! $a || ! $b) {
            throw new RuntimeException('ipv6_prefix_evidence_invalid');
        }

        return self::sameBits($a[0], $b[0], min($a[1], $b[1]));
    }

    private static function sameBits(string $left, string $right, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        $remaining = $bits % 8;

        return substr($left, 0, $bytes) === substr($right, 0, $bytes)
            && ($remaining === 0 || ((ord($left[$bytes]) ^ ord($right[$bytes])) & (255 << (8 - $remaining))) === 0);
    }

    private static function parts(string $value): ?array
    {
        if (! preg_match('/^([0-9a-fA-F:]+)\/(\d{1,3})$/D', $value, $parts)
            || ! filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) || (int) $parts[2] > 128) {
            return null;
        }

        $packed = inet_pton($parts[1]);
        $prefix = (int) $parts[2];
        for ($i = 0; $i < 16; $i++) {
            $bits = max(0, min(8, $prefix - 8 * $i));
            if ((ord($packed[$i]) & ((1 << (8 - $bits)) - 1)) !== 0) {
                return null;
            }
        }

        return [$packed, $prefix];
    }
}
