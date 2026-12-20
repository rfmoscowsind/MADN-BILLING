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
        if ($intent->auth_authority !== 'radius' || ($target['ipv6_pd_verified'] ?? false) !== true
            || ($target['radius_authority_verified'] ?? false) !== true || CircuitAccess::applies($intent)) {
            throw new RuntimeException('ipv6_pd_capability_not_verified');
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

        return [inet_pton($parts[1]), (int) $parts[2]];
    }
}
