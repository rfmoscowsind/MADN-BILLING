<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class OltReadOnly
{
    public function olts(int $organization): array
    {
        $data = $this->get($organization, '/olts');
        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException('olt_response_invalid');
        }
        $devices = array_map(fn (mixed $row): array => $this->summary($row), $data);
        if (count($devices) !== 2 || count(array_unique(array_column($devices, 'id'))) !== 2
            || array_diff(['hsgq', 'global'], array_column($devices, 'id')) !== []) {
            throw new RuntimeException('olt_response_invalid');
        }
        return $devices;
    }

    public function ons(int $organization, string $id): array
    {
        if (! in_array($id, ['hsgq', 'global'], true)) {
            throw new RuntimeException('olt_not_found');
        }
        $data = $this->get($organization, '/olts/'.$id.'/ons');
        if (! is_array($data) || ! is_array($data['device'] ?? null) || ! is_array($data['ons'] ?? null)
            || ! array_is_list($data['ons'])) {
            throw new RuntimeException('olt_response_invalid');
        }
        $device = $this->summary($data['device']);
        if ($device['id'] !== $id || count($data['ons']) !== $device['total']) {
            throw new RuntimeException('olt_response_invalid');
        }
        $rows = $serials = [];
        $online = 0;
        foreach ($data['ons'] as $row) {
            if (! is_array($row) || ! is_bool($row['online'] ?? null)) {
                throw new RuntimeException('olt_response_invalid');
            }
            $serial = $row['serial'] ?? null;
            if ($serial !== null && (! is_string($serial) || ! preg_match('/^[A-Z0-9]{4}[0-9A-F]{8}$/D', $serial))) {
                throw new RuntimeException('olt_response_invalid');
            }
            if (($row['online'] && $serial === null) || ($serial !== null && isset($serials[$serial]))) {
                throw new RuntimeException('olt_response_invalid');
            }
            if ($serial !== null) {
                $serials[$serial] = true;
            }
            $online += $row['online'] ? 1 : 0;
            $optics = $this->normalizeOptics($row['optics'] ?? null);
            if ($serial === null && $optics !== null) {
                throw new RuntimeException('olt_response_invalid');
            }
            $normalized = ['serial' => $serial, 'online' => $row['online']];
            if ($optics !== null) {
                $normalized['optics'] = $optics;
            }
            $rows[] = $normalized;
        }
        if ($online !== $device['online'] || count($serials) !== $device['distinct_serials']) {
            throw new RuntimeException('olt_response_invalid');
        }
        return ['device' => $device, 'ons' => $rows];
    }

    public function findSerial(int $organization, string $serial): array
    {
        $matches = [];
        $observedAt = null;
        foreach (['hsgq', 'global'] as $id) {
            $snapshot = $this->ons($organization, $id);
            foreach ($snapshot['ons'] as $row) {
                if ($row['serial'] === $serial) {
                    $matches[] = $row;
                    $observedAt = $snapshot['device']['observed_at'];
                }
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException('olt_serial_not_unique');
        }
        return ['acs_device_id' => null, 'serial' => $serial, 'username' => null, 'ip_address' => null,
            'observed_at' => $observedAt];
    }

    public function isConfiguredFor(int $organization): bool
    {
        $config = config('network.olt');
        if (! is_array($config)) {
            return false;
        }
        $url = $config['url'] ?? '';
        $parsed = is_string($url) ? parse_url($url) : false;

        return (config('network.enabled') || config('network.discovery_enabled'))
            && (int) config('network.organization_id') === $organization && is_array($parsed)
            && ($parsed['scheme'] ?? null) === 'https' && ! empty($parsed['host'])
            && ! isset($parsed['user']) && ! isset($parsed['pass']) && ! isset($parsed['query']) && ! isset($parsed['fragment'])
            && in_array($parsed['path'] ?? '', ['', '/'], true)
            && is_string($config['username'] ?? null) && $config['username'] !== ''
            && is_string($config['password'] ?? null) && $config['password'] !== ''
            && (! isset($config['ca_file']) || $config['ca_file'] === true
                || (is_string($config['ca_file']) && is_readable($config['ca_file'])));
    }

    /** Read optics from the bounded ONU inventories; never issue a device write. */
    public function opticsForSerial(int $organization, string $serial): array
    {
        if (! preg_match('/^[A-Z0-9]{4}[0-9A-F]{8}$/D', $serial)) {
            throw new RuntimeException('olt_serial_not_found');
        }
        $matches = [];
        foreach (['hsgq', 'global'] as $id) {
            $snapshot = $this->ons($organization, $id);
            foreach ($snapshot['ons'] as $row) {
                if ($row['serial'] === $serial) {
                    $matches[] = [
                        'olt_id' => $id,
                        'serial' => $serial,
                        'online' => $row['online'],
                        'observed_at' => $snapshot['device']['observed_at'],
                        'optics' => $row['optics'] ?? null,
                    ];
                }
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException('olt_serial_not_found');
        }
        $match = $matches[0];
        if (! $match['online'] || ! is_array($match['optics']) || $match['optics'] === []) {
            throw new RuntimeException('olt_optics_unavailable');
        }

        return [
            'source' => 'authorized_olt_read_only',
            'olt_id' => $match['olt_id'],
            'serial' => $match['serial'],
            'observed_at' => $match['observed_at'],
            ...$match['optics'],
        ];
    }

    private function normalizeOptics(mixed $optics): ?array
    {
        if ($optics === null) {
            return null;
        }
        $allowed = ['onu_rx_dbm', 'olt_rx_dbm'];
        if (! is_array($optics) || $optics === [] || array_diff(array_keys($optics), $allowed) !== []) {
            throw new RuntimeException('olt_response_invalid');
        }
        $normalized = [];
        foreach ($allowed as $field) {
            if (! array_key_exists($field, $optics)) {
                continue;
            }
            $value = $optics[$field];
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < -100 || $value > 100) {
                throw new RuntimeException('olt_response_invalid');
            }
            $normalized[$field] = (float) $value;
        }

        return $normalized;
    }

    private function summary(mixed $row): array
    {
        if (! is_array($row) || ! in_array($row['id'] ?? null, ['hsgq', 'global'], true)
            || ! is_string($row['model'] ?? null) || $row['model'] === '' || strlen($row['model']) > 128
            || ! is_int($row['uptime_ticks'] ?? null) || $row['uptime_ticks'] < 0
            || ! is_string($row['observed_at'] ?? null) || strtotime($row['observed_at']) === false) {
            throw new RuntimeException('olt_response_invalid');
        }
        foreach (['total', 'online', 'offline', 'distinct_serials'] as $field) {
            if (! is_int($row[$field] ?? null) || $row[$field] < 0 || $row[$field] > 96) {
                throw new RuntimeException('olt_response_invalid');
            }
        }
        if ($row['total'] < 1 || $row['total'] !== $row['online'] + $row['offline']
            || $row['distinct_serials'] > $row['total']) {
            throw new RuntimeException('olt_response_invalid');
        }
        return ['id' => $row['id'], 'model' => $row['model'], 'uptime_ticks' => $row['uptime_ticks'],
            'observed_at' => $row['observed_at'], 'total' => $row['total'], 'online' => $row['online'],
            'offline' => $row['offline'], 'distinct_serials' => $row['distinct_serials'], 'capacity' => null];
    }

    private function get(int $organization, string $path): mixed
    {
        $config = config('network.olt');
        if (! $this->isConfiguredFor($organization)) {
            throw new RuntimeException('olt_not_configured');
        }
        $url = $config['url'];
        try {
            $response = Http::acceptJson()->connectTimeout(2)->timeout(20)
                ->withOptions(['allow_redirects' => false, 'verify' => $config['ca_file'] ?? true])
                ->withBasicAuth($config['username'], $config['password'])
                ->get(rtrim($url, '/').$path);
        } catch (Throwable) {
            throw new RuntimeException('olt_facade_unavailable');
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ! array_key_exists('data', $body)) {
            throw new RuntimeException('olt_facade_unavailable');
        }
        return $body['data'];
    }
}
