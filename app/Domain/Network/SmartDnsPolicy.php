<?php

namespace App\Domain\Network;

final class SmartDnsPolicy
{
    public const MODES = ['nonblocking_forwarding', 'adblock', 'security_adblock', 'security_only', 'nonblocking_recursion'];

    public static function forMode(string $mode): array
    {
        abort_unless(in_array($mode, self::MODES, true), 422, 'Mode DNS tidak dikenal.');
        $ads = in_array($mode, ['adblock', 'security_adblock'], true);
        $security = in_array($mode, ['security_adblock', 'security_only'], true);

        return [
            'mode' => $mode,
            'block_ads' => $ads,
            'block_security' => $security,
            'safe_search' => false,
            'recursion' => $mode === 'nonblocking_recursion',
            'blocklists' => array_values(array_filter(['ads' => $ads ? 'ads' : null, 'security' => $security ? 'security' : null])),
        ];
    }

    public static function digest(array $policy): string
    {
        $mode = $policy['mode'] ?? '';
        $canonical = self::forMode($mode);
        abort_unless(count($policy) === count($canonical) && $policy == $canonical, 422, 'Kebijakan DNS tidak sesuai dengan mode.');

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function sourceIdentity(int $organization, string $subscription): string
    {
        $intent = \Illuminate\Support\Facades\DB::table('network_intents')
            ->where('organization_id', $organization)->where('subscription_id', $subscription)->whereNull('released_at')->first(['pppoe_username', 'ip_address']);
        if ($intent) {
            return $intent->pppoe_username !== null ? 'pppoe:'.$intent->pppoe_username : 'ip:'.$intent->ip_address;
        }
        $binding = \Illuminate\Support\Facades\DB::table('observed_network_bindings')->where('organization_id', $organization)
            ->where('subscription_id', $subscription)->whereNull('released_at')->latest('created_at')->first(['pppoe_username', 'observed_ip']);
        if ($binding) {
            return $binding->pppoe_username !== null ? 'pppoe:'.$binding->pppoe_username : 'ip:'.$binding->observed_ip;
        }

        return 'subscription:'.$subscription;
    }
}
