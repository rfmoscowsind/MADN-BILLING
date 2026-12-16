<?php

namespace App\Domain\Network;

final class AddressMode
{
    public static function usableRange(string $network): array
    {
        [$ip, $prefix] = explode('/', $network);
        $first = ip2long($ip) + 1;
        $last = ip2long($ip) + (1 << (32 - (int) $prefix)) - 2;

        return [$first, $last];
    }

    public static function contains(string $network, string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        [$first, $last] = self::usableRange($network);
        $address = ip2long($ip);

        return $address >= $first && $address <= $last;
    }

    public static function matches(object $intent, string $ip): bool
    {
        return ($intent->access_mode ?? 'pppoe_fixed') === 'pppoe_dynamic'
            ? self::contains($intent->dynamic_network, $ip)
            : $intent->ip_address === $ip;
    }
}
