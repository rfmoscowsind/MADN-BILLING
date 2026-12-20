<?php

namespace App\Domain\Network;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class RouterOs
{
    public function __construct(private array $config) {}

    private function client(): PendingRequest
    {
        $url = $this->config['url'] ?? '';
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true) || empty($this->config['username']) || empty($this->config['password'])
            || (isset($this->config['ca_file']) && (! is_string($this->config['ca_file']) || ! is_readable($this->config['ca_file'])))) {
            throw new RuntimeException('invalid_nas_config');
        }

        return Http::baseUrl(rtrim($url, '/').'/rest')->withBasicAuth($this->config['username'], $this->config['password'])
            ->acceptJson()->asJson()->connectTimeout(2)->timeout(5)->withOptions(['allow_redirects' => false, 'verify' => $this->config['ca_file'] ?? true]);
    }

    private function rows(string $path, array $query): array
    {
        $response = $this->client()->get($path, $query);
        $rows = $response->json();
        if (! $response->successful() || ! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('router_read_failed');
        }

        return $rows;
    }

    public function apply(object $intent, string $password, string $profile, bool $disabled): void
    {
        $this->assertAddressAvailable($intent);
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
            $rows = $this->rows($path, [$field => $intent->ip_address, '.proplist' => 'name,'.$field]);
            foreach ($rows as $row) {
                if (($row[$field] ?? null) !== $intent->ip_address || ($row['name'] ?? null) !== $intent->pppoe_username) {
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
        $rows = $this->rows('/ppp/active', ['name' => $intent->pppoe_username, '.proplist' => '.id,name,address,service']);

        if (($intent->access_mode ?? 'pppoe_fixed') === 'pppoe_dynamic') {
            $this->assertAddressAvailable($intent);
        }

        return count($rows) === 1 && ($rows[0]['name'] ?? null) === $intent->pppoe_username
            && AddressMode::matches($intent, (string) ($rows[0]['address'] ?? '')) && ($rows[0]['service'] ?? null) === 'pppoe';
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
}
