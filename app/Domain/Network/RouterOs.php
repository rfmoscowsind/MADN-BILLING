<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RouterOs extends RouterOsTransport
{
    public function apply(object $intent, string $password, string $profile, bool $disabled): void
    {
        $this->assertAddressAvailable($intent);
        Ipv6Delegation::configured($intent);
        if (! empty($intent->ipv6_pd_prefix)) {
            $this->assertPrefixAvailable($intent);
        }
        $profiles = $this->rows('/ppp/profile', ['name' => $profile, '.proplist' => 'name']);
        if (count($profiles) !== 1 || ($profiles[0]['name'] ?? null) !== $profile) {
            throw new RuntimeException('profile_not_found');
        }
        $rows = $this->secrets($intent);
        $tag = 'madn:'.$intent->id.':v'.$intent->version;
        $fields = ['name' => $intent->pppoe_username, 'password' => $password, 'profile' => $profile,
            'service' => 'pppoe', 'remote-address' => $intent->dynamic_pool ?? $intent->ip_address, 'disabled' => $disabled ? 'true' : 'false', 'comment' => $tag];
        if (count($rows) > 1) {
            throw new RuntimeException('duplicate_router_identity');
        }
        if (! $rows && ($intent->applied_version ?? 0) === $intent->version) {
            throw new RuntimeException('router_projection_drift');
        }
        if ($rows) {
            $old = $rows[0];
            $owned = preg_match('/^madn:'.preg_quote($intent->id, '/').':v([0-9]+)$/D', $old['comment'] ?? '', $matches);
            if (! $owned || ($old['name'] ?? null) !== $intent->pppoe_username || (int) $matches[1] > $intent->version || ! preg_match('/^\*[0-9A-Fa-f]+$/D', $old['.id'] ?? '')) {
                throw new RuntimeException('unmanaged_or_newer_router_identity');
            }
            if (($intent->applied_version ?? 0) === $intent->version && (int) $matches[1] !== $intent->version) {
                throw new RuntimeException('router_projection_drift');
            }
            if ((int) $matches[1] === $intent->version) {
                foreach ($fields as $key => $value) {
                    if (($old[$key] ?? null) !== $value) {
                        throw new RuntimeException('router_projection_drift');
                    }
                }

                return;
            }
            $response = $this->client()->patch('/ppp/secret/'.$old['.id'], $fields);
        } else {
            $response = $this->client()->put('/ppp/secret', $fields);
        }
        if (! $response->successful()) {
            throw new RuntimeException('router_write_failed');
        }
        $actual = $this->secrets($intent);
        if (count($actual) !== 1) {
            throw new RuntimeException('router_readback_failed');
        }
        foreach ($fields as $key => $value) {
            if (($actual[0][$key] ?? null) !== $value) {
                throw new RuntimeException('router_readback_mismatch');
            }
        }
    }

    public function assertAddressAvailable(object $intent): void
    {
        if (($intent->access_mode ?? 'pppoe_fixed') === 'pppoe_dynamic') {
            // An existing exclusive pool must be explicitly approved per NAS; never modify its ranges.
            if (($this->config['dynamic_pools'][$intent->dynamic_pool] ?? null) !== $intent->dynamic_network) {
                throw new RuntimeException('dynamic_pool_not_approved');
            }
            [$first, $last] = AddressMode::usableRange($intent->dynamic_network);
            $rows = $this->rows('/ip/pool', ['name' => $intent->dynamic_pool, '.proplist' => 'name,ranges,next-pool']);
            if (count($rows) !== 1 || ($rows[0]['name'] ?? null) !== $intent->dynamic_pool
                || ($rows[0]['ranges'] ?? null) !== long2ip($first).'-'.long2ip($last)
                || ! in_array($rows[0]['next-pool'] ?? 'none', ['none', ''], true)) {
                throw new RuntimeException('dynamic_pool_drift');
            }

            return;
        }
        foreach ([['/ppp/secret', 'remote-address'], ['/ppp/active', 'address']] as [$path, $field]) {
            $rows = $this->rows($path, [$field => $intent->ip_address, '.proplist' => 'name,'.$field.($path === '/ppp/secret' ? ',comment,disabled,service' : '')]);
            foreach ($rows as $row) {
                if (($row[$field] ?? null) !== $intent->ip_address || ($row['name'] ?? null) !== $intent->pppoe_username) {
                    if ($path === '/ppp/secret' && ($row[$field] ?? null) === $intent->ip_address
                        && ($row['disabled'] ?? null) === 'true' && ($row['service'] ?? null) === 'pppoe'
                        && ($released = NetworkRelease::releasedProjection($intent, (string) ($row['name'] ?? '')))
                        && ($row['comment'] ?? null) === 'madn:'.$released->id.':v'.$released->version) {
                        continue;
                    }
                    throw new RuntimeException('router_address_conflict');
                }
            }
        }
    }

    public function observe(string $username): array
    {
        $rows = $this->rows('/ppp/active', ['name' => $username, '.proplist' => 'name,address,service']);
        if (count($rows) !== 1 || ($rows[0]['name'] ?? null) !== $username || ($rows[0]['service'] ?? null) !== 'pppoe'
            || ! filter_var($rows[0]['address'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new RuntimeException('pppoe_observation_not_unique');
        }

        return ['username' => $username, 'ip_address' => $rows[0]['address']];
    }

    private function secrets(object $intent): array
    {
        return $this->rows('/ppp/secret', ['name' => $intent->pppoe_username,
            '.proplist' => '.id,name,password,profile,service,remote-address,disabled,comment']);
    }

    public function online(object $intent): bool
    {
        $rows = $this->rows('/ppp/active', ['name' => $intent->pppoe_username, '.proplist' => '.id,name,address,service'.(! empty($intent->session_not_before) ? ',uptime' : '')]);

        if (($intent->access_mode ?? 'pppoe_fixed') === 'pppoe_dynamic') {
            $this->assertAddressAvailable($intent);
        }

        $online = count($rows) === 1 && ($rows[0]['name'] ?? null) === $intent->pppoe_username
            && AddressMode::matches($intent, (string) ($rows[0]['address'] ?? '')) && ($rows[0]['service'] ?? null) === 'pppoe';
        if ($online && ! empty($intent->session_not_before)) {
            $uptime = self::uptime($rows[0]['uptime'] ?? '');
            $age = max(0, now()->timestamp - strtotime($intent->session_not_before));
            $online = $uptime !== null && $uptime <= $age + 1;
        }

        return $online && (empty($intent->ipv6_pd_prefix) || $this->ipv6Online($intent));
    }

    public function disconnect(object $intent): void
    {
        $rows = $this->rows('/ppp/active', ['name' => $intent->pppoe_username, '.proplist' => '.id,name,address,service']);
        foreach ($rows as $row) {
            if (($row['name'] ?? null) !== $intent->pppoe_username || ($row['service'] ?? null) !== 'pppoe'
                || ! preg_match('/^\*[0-9A-Fa-f]+$/D', $row['.id'] ?? '')) {
                throw new RuntimeException('unexpected_session');
            }
            if (! $this->client()->delete('/ppp/active/'.$row['.id'])->successful()) {
                throw new RuntimeException('disconnect_failed');
            }
        }
    }

    public function disconnectVerified(object $intent): void
    {
        $this->disconnect($intent);
        if ($this->rows('/ppp/active', ['name' => $intent->pppoe_username, '.proplist' => '.id,name,address,service']) !== []) {
            throw new RuntimeException('session_disconnect_not_verified');
        }
    }

    private static function uptime(string $value): ?int
    {
        if (! preg_match('/^(?:(\d+)w)?(?:(\d+)d)?(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/D', $value, $parts) || $value === '') {
            return null;
        }
        $seconds = 0;
        foreach ([1 => 604800, 2 => 86400, 3 => 3600, 4 => 60, 5 => 1] as $i => $factor) {
            $seconds += (int) ($parts[$i] ?? 0) * $factor;
        }

        return $seconds;
    }

    public function assertDisabled(object $intent): void
    {
        $rows = $this->secrets($intent);
        $tag = 'madn:'.$intent->id.':v'.$intent->version;
        if (count($rows) !== 1 || ($rows[0]['name'] ?? null) !== $intent->pppoe_username
            || ($rows[0]['comment'] ?? null) !== $tag || ($rows[0]['disabled'] ?? null) !== 'true'
            || ($rows[0]['service'] ?? null) !== 'pppoe') {
            throw new RuntimeException('router_disabled_readback_failed');
        }
        $active = $this->rows('/ppp/active', ['name' => $intent->pppoe_username, '.proplist' => '.id,name,address,service']);
        if ($active !== []) {
            throw new RuntimeException('router_session_still_active');
        }
        if (! empty($intent->ipv6_pd_prefix)) {
            foreach ($this->rows('/ipv6/dhcp-server/binding', ['.proplist' => 'address,server,status']) as $binding) {
                if (Ipv6Delegation::overlaps($binding['address'] ?? '', $intent->ipv6_pd_prefix)) {
                    throw new RuntimeException('router_ipv6_delegation_still_present');
                }
            }
        }
    }

    public function assertPrefixAvailable(object $intent): void
    {
        Ipv6Delegation::configured($intent);
        foreach ($this->rows('/ipv6/dhcp-server/binding', ['.proplist' => 'address,server,status']) as $binding) {
            if (Ipv6Delegation::overlaps($binding['address'] ?? '', $intent->ipv6_pd_prefix)
                && (($binding['address'] ?? '') !== $intent->ipv6_pd_prefix || ($binding['server'] ?? '') !== '<pppoe-'.$intent->pppoe_username.'>')) {
                throw new RuntimeException('router_ipv6_prefix_conflict');
            }
        }
    }

    public function ipv6Online(object $intent): bool
    {
        Ipv6Delegation::configured($intent);
        $name = '<pppoe-'.$intent->pppoe_username.'>';
        $interfaces = $this->rows('/interface/pppoe-server', ['user' => $intent->pppoe_username, '.proplist' => 'name,user,running,dynamic']);
        if (count($interfaces) !== 1 || ($interfaces[0]['name'] ?? '') !== $name || ($interfaces[0]['user'] ?? '') !== $intent->pppoe_username
            || ($interfaces[0]['running'] ?? '') !== 'true' || ($interfaces[0]['dynamic'] ?? '') !== 'true') {
            return false;
        }
        $servers = $this->rows('/ipv6/dhcp-server', ['interface' => $name, '.proplist' => 'name,interface,dynamic,disabled']);
        if (count($servers) !== 1 || ($servers[0]['name'] ?? '') !== $name || ($servers[0]['interface'] ?? '') !== $name
            || ($servers[0]['dynamic'] ?? '') !== 'true' || ($servers[0]['disabled'] ?? '') !== 'false') {
            return false;
        }
        $bindings = $this->rows('/ipv6/dhcp-server/binding', ['server' => $name, '.proplist' => 'server,address,status,dynamic']);

        return count($bindings) === 1 && ($bindings[0]['server'] ?? '') === $name && ($bindings[0]['address'] ?? '') === $intent->ipv6_pd_prefix
            && ($bindings[0]['status'] ?? '') === 'bound' && ($bindings[0]['dynamic'] ?? '') === 'true';
    }

    public function profileSnapshot(string $profile): ?array
    {
        $profiles = $this->rows('/ppp/profile', ['name' => $profile, '.proplist' => '.id,name,rate-limit,local-address,comment']);
        if (count($profiles) > 1) {
            throw new RuntimeException('router_profile_not_unique');
        }
        if ($profiles === []) {
            return null;
        }
        $row = $profiles[0];
        if (($row['name'] ?? null) !== $profile || ! preg_match('/^\*[0-9A-Fa-f]+$/D', $row['.id'] ?? '')) {
            throw new RuntimeException('router_profile_invalid');
        }

        return ['.id' => $row['.id'], 'name' => $row['name'], 'rate-limit' => ManagedNetworkProfiles::rate($row['rate-limit'] ?? ''),
            'local-address' => $row['local-address'] ?? '', 'comment' => $row['comment'] ?? ''];
    }

    public function applyManagedProfile(object $mapping, object $operation, array $desired, ?array $preview): void
    {
        $actual = $this->profileSnapshot($mapping->local_profile);
        // A shared external profile is never edited through a managed operation.
        $users = $this->rows('/ppp/secret', ['profile' => $mapping->local_profile, '.proplist' => 'name,profile,comment']);
        foreach ($users as $user) {
            if (($user['profile'] ?? null) !== $mapping->local_profile
                || ! preg_match('/^madn:([0-9a-f-]{36}):v([1-9][0-9]*)$/D', $user['comment'] ?? '', $owner)
                || ! DB::table('network_intents')->where('organization_id', $mapping->organization_id)->where('id', $owner[1])
                    ->where('nas_id', $mapping->nas_id)->where('mapping_id', $mapping->id)->where('pppoe_username', $user['name'] ?? '')->exists()) {
                throw new RuntimeException('external_profile_has_unmanaged_users');
            }
        }
        if ($actual && $actual['comment'] === $desired['comment']) {
            foreach ($desired as $key => $value) {
                if ($actual[$key] !== $value) {
                    throw new RuntimeException('router_profile_readback_drift');
                }
            }

            return;
        }
        if (ManagedNetworkProfiles::digest(['value' => $actual]) !== ManagedNetworkProfiles::digest(['value' => $preview])
            || ($operation->mode === 'create') !== ($actual === null)) {
            throw new RuntimeException('router_profile_preview_changed');
        }
        $response = $actual === null ? $this->client()->put('/ppp/profile', $desired)
            : $this->client()->patch('/ppp/profile/'.$actual['.id'], $operation->mode === 'adopt' ? ['comment' => $desired['comment']] : $desired);
        if (! $response->successful()) {
            throw new RuntimeException('router_profile_write_failed');
        }
        $read = $this->profileSnapshot($mapping->local_profile);
        foreach ($desired as $key => $value) {
            if (($read[$key] ?? null) !== $value) {
                throw new RuntimeException('router_profile_readback_failed');
            }
        }
    }
}
