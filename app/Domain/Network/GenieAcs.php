<?php

namespace App\Domain\Network;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GenieAcs
{
    public function find(int $organization, string $kind, string $value, bool $includePppoe = true): array
    {
        $config = config('network.acs');
        $paths = $config['paths'] ?? [];
        $url = $config['url'] ?? '';
        $parsed = parse_url($url);
        if ((! config('network.enabled') && ! config('network.discovery_enabled'))
            || (int) config('network.organization_id') !== $organization || ! is_array($parsed)
            || ($parsed['scheme'] ?? null) !== 'https' || empty($parsed['host']) || isset($parsed['user']) || isset($parsed['pass'])
            || isset($parsed['query']) || isset($parsed['fragment']) || ! in_array($parsed['path'] ?? '', ['', '/'], true)
            || (isset($config['ca_file']) && (! is_string($config['ca_file']) || ! is_readable($config['ca_file'])))) {
            throw new RuntimeException('acs_not_configured');
        }
        foreach ($includePppoe ? ['serial', 'username', 'ip_address'] : ['serial'] as $field) {
            if (! is_string($paths[$field] ?? null) || ! preg_match('/^[A-Za-z][A-Za-z0-9_.-]+$/D', $paths[$field])) {
                throw new RuntimeException('acs_paths_not_configured');
            }
        }
        $client = Http::acceptJson()->connectTimeout(2)->timeout(5)->withOptions(['allow_redirects' => false, 'verify' => $config['ca_file'] ?? true]);
        if (isset($config['username'], $config['password'])) {
            $client = $client->withBasicAuth($config['username'], $config['password']);
        }
        $response = $client->get(rtrim($url, '/').'/devices', [
            'query' => json_encode([$paths[$kind].'._value' => $value], JSON_THROW_ON_ERROR),
            'projection' => implode(',', ['_id', '_lastInform', ...($includePppoe ? array_values($paths) : [$paths['serial']])]),
            'limit' => 2,
        ]);
        $rows = $response->json();
        if (! $response->successful() || ! is_array($rows) || ! array_is_list($rows) || count($rows) !== 1) {
            throw new RuntimeException('acs_observation_not_unique');
        }
        $row = $rows[0];
        $result = ['acs_device_id' => $row['_id'] ?? null];
        if (! is_string($result['acs_device_id']) || strlen($result['acs_device_id']) > 255 || ! $this->fresh($row['_lastInform'] ?? null)) {
            throw new RuntimeException('acs_stale');
        }
        $timestamps = [strtotime($row['_lastInform'])];
        $fields = $includePppoe ? ['serial', 'username', 'ip_address'] : ['serial'];
        foreach ($fields as $field) {
            $param = data_get($row, $paths[$field]);
            if (! is_array($param) || ! is_string($param['_value'] ?? null)) {
                throw new RuntimeException('acs_parameter_stale');
            }
            $stamp = is_string($param['_timestamp'] ?? null) ? strtotime($param['_timestamp']) : false;
            // ponytail: serial is an immutable identity anchor and many CPEs report it
            // once, so its parameter timestamp ages out. Accept any past timestamp for
            // serial and rely on the fresh _lastInform above for liveness.
            $current = $field === 'serial'
                ? ($stamp !== false && $stamp <= now()->timestamp)
                : $this->fresh($param['_timestamp'] ?? null);
            if (! $current) {
                throw new RuntimeException('acs_parameter_stale');
            }
            $result[$field] = $param['_value'];
            if ($field !== 'serial') {
                $timestamps[] = $stamp;
            }
        }
        if ($result[$kind] !== $value || ! preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $result['serial'])
            || ($includePppoe && (! preg_match('/^[a-z0-9][a-z0-9._@-]{0,63}$/D', $result['username'])
                || ! filter_var($result['ip_address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)))) {
            throw new RuntimeException('acs_identity_mismatch');
        }
        $result['username'] ??= null;
        $result['ip_address'] ??= null;
        // Keep the oldest source evidence timestamp across reads and lock waits.
        $result['observed_at'] = CarbonImmutable::createFromTimestampUTC(min($timestamps))->toIso8601String();

        return $result;
    }

    private function fresh(mixed $value): bool
    {
        $stamp = is_string($value) ? strtotime($value) : false;

        return $stamp !== false && $stamp <= now()->timestamp && $stamp >= now()->timestamp - 900;
    }
}
