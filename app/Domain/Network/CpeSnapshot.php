<?php

namespace App\Domain\Network;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

class CpeSnapshot
{
    public const MAX_BODY_BYTES = 262144;

    private const FIELDS = ['manufacturer', 'model', 'firmware', 'uptime_seconds', 'wan_mode', 'wan_status'];

    // The controller owns membership/NAS/subscription authorization and must
    // recheck the active binding after this bounded external read completes.
    public function read(int $organization, object $binding, ?string $profileNas = null): array
    {
        $sink = null;
        try {
            [$transport, $profile, $ttl] = $this->configuration($organization, $binding, $profileNas);
            $deadline = hrtime(true) + 5_000_000_000;
            $paths = $profile['paths'];
            if ($profile['wan_scope'] !== 'single_pppoe') {
                unset($paths['wan_mode'], $paths['wan_status']);
            }
            $projection = ['_id', '_lastInform'];
            foreach ($paths as $path) {
                $projection[] = $path.'._value';
                $projection[] = $path.'._timestamp';
            }
            $client = Http::acceptJson()->connectTimeout(2)->timeout(5)
                // Keep Laravel's fake/recorder middleware, while pinning the
                // actual transfer to cURL's whole-operation timeout. PHP's
                // streaming handler does not bound slowly trickled headers.
                ->setHandler(function (RequestInterface $request, array $options) use (&$sink, $deadline) {
                    $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
                    if ($remaining <= 0) {
                        throw new RuntimeException('CPE snapshot unavailable');
                    }
                    $sink = self::boundedSink();
                    $options['sink'] = $sink;
                    $options['timeout'] = $remaining;
                    $options['connect_timeout'] = min(2, $remaining);
                    $options['stream'] = false;

                    return (new CurlHandler)($request, $options);
                })
                ->withHeaders(['Accept-Encoding' => 'identity'])
                ->withOptions([
                    'allow_redirects' => false,
                    'verify' => $transport['ca_file'] ?? true,
                    'stream' => false,
                    'decode_content' => false,
                    'on_headers' => function (ResponseInterface $response) use ($deadline): void {
                        $length = $response->getHeaderLine('Content-Length');
                        if (hrtime(true) >= $deadline || $response->getStatusCode() !== 200
                            || ! in_array(strtolower($response->getHeaderLine('Content-Encoding')), ['', 'identity'], true)
                            || ($length !== '' && (! ctype_digit($length) || (float) $length > self::MAX_BODY_BYTES))) {
                            throw new RuntimeException('CPE snapshot unavailable');
                        }
                    },
                ]);
            if (isset($transport['username'], $transport['password'])) {
                $client = $client->withBasicAuth($transport['username'], $transport['password']);
            }
            $response = $client->get(rtrim($transport['url'], '/').'/devices', [
                'query' => json_encode(['_id' => $binding->acs_device_id], JSON_THROW_ON_ERROR),
                'projection' => implode(',', array_unique($projection)),
                'limit' => 2,
            ]);
            $body = $response->toPsrResponse()->getBody();
            try {
                if ($response->status() !== 200 || ! in_array(strtolower($response->header('Content-Encoding')), ['', 'identity'], true)) {
                    throw new RuntimeException('CPE snapshot unavailable');
                }
                $raw = '';
                while (! $body->eof()) {
                    if (hrtime(true) >= $deadline) {
                        throw new RuntimeException('CPE snapshot unavailable');
                    }
                    $chunk = $body->read(min(8192, self::MAX_BODY_BYTES + 1 - strlen($raw)));
                    if ($chunk === '' && ! $body->eof()) {
                        throw new RuntimeException('CPE snapshot unavailable');
                    }
                    $raw .= $chunk;
                    if (strlen($raw) > self::MAX_BODY_BYTES) {
                        throw new RuntimeException('CPE snapshot unavailable');
                    }
                }
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('CPE snapshot unavailable');
                }
                if (! str_starts_with(ltrim($raw), '[')) {
                    throw new RuntimeException('CPE snapshot unavailable');
                }
                $rows = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            } finally {
                $body->close();
            }
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 1
                || (count($rows) === 1 && (! is_array($rows[0]) || ($rows[0]['_id'] ?? null) !== $binding->acs_device_id))) {
                throw new RuntimeException('CPE snapshot unavailable');
            }

            return $this->normalize($rows[0] ?? null, $binding, $profile, $ttl, CarbonImmutable::now('UTC'));
        } catch (Throwable) {
            // Transport/configuration errors can contain private NBI addresses
            // and Basic-auth options. Never propagate the original exception.
            throw new RuntimeException('CPE snapshot unavailable');
        } finally {
            $sink?->close();
        }
    }

    private static function boundedSink(): StreamInterface
    {
        $stream = Utils::streamFor('');
        $received = 0;

        return FnStream::decorate($stream, [
            'write' => function (string $chunk) use ($stream, &$received): int {
                $length = strlen($chunk);
                if ($length > self::MAX_BODY_BYTES - $received) {
                    throw new RuntimeException('CPE snapshot unavailable');
                }
                $written = $stream->write($chunk);
                $received += $written;
                if ($written !== $length) {
                    throw new RuntimeException('CPE snapshot unavailable');
                }

                return $written;
            },
        ]);
    }

    private function configuration(int $organization, object $binding, ?string $profileNas): array
    {
        $hasPppoe = ($binding->pppoe_source ?? 'nas') === 'nas';
        $profileNas = $binding->nas_id ?? $profileNas;
        if (config('cpe.enabled') !== true || $organization < 1
            || (int) config('network.organization_id') !== $organization
            || (int) ($binding->organization_id ?? 0) !== $organization
            || ! property_exists($binding, 'released_at') || $binding->released_at !== null
            || ! is_string($profileNas)
            || ! preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $profileNas)
            || ! $this->boundedString($binding->acs_device_id ?? null, 255)
            || ! $this->boundedString($binding->serial ?? null, 128)
            || ($hasPppoe && ! $this->boundedString($binding->pppoe_username ?? null, 64))) {
            throw new RuntimeException('CPE snapshot unavailable');
        }
        if (! extension_loaded('curl') || ! function_exists('curl_init') || ! function_exists('curl_exec')) {
            throw new RuntimeException('CPE snapshot unavailable');
        }
        $transport = config('network.acs');
        $url = is_array($transport) ? ($transport['url'] ?? null) : null;
        $parsed = is_string($url) ? parse_url($url) : false;
        if (! $this->boundedString($url, 2048) || ! is_array($parsed)
            || ($parsed['scheme'] ?? null) !== 'https' || empty($parsed['host'])
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['query']) || isset($parsed['fragment'])
            || ! in_array($parsed['path'] ?? '', ['', '/'], true)
            || (isset($transport['ca_file']) && (! is_string($transport['ca_file']) || ! is_readable($transport['ca_file'])))
            || (isset($transport['username']) !== isset($transport['password']))
            || (isset($transport['username']) && (! $this->boundedString($transport['username'], 255)
                || str_contains($transport['username'], ':') || ! $this->boundedString($transport['password'], 4096)))) {
            throw new RuntimeException('CPE snapshot unavailable');
        }
        $profile = config('cpe.profiles')[$profileNas] ?? null;
        // Mixed fleets use one explicitly approved WAN path per immutable binding.
        $bindingScoped = is_array($profile) && array_key_exists('bindings', $profile);
        if ($bindingScoped) {
            if (array_keys($profile) !== ['bindings'] || ! is_array($profile['bindings'])
                || ! is_string($binding->id ?? null)
                || ! preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $binding->id)) {
                throw new RuntimeException('CPE snapshot unavailable');
            }
            $profile = $profile['bindings'][$binding->id] ?? null;
            if (! is_array($profile)
                || array_diff(array_keys($profile), ['wan_scope', 'paths', 'expected_model', 'expected_firmware'])
                || ! $this->boundedString($profile['expected_model'] ?? null, 128)
                || ! $this->boundedString($profile['expected_firmware'] ?? null, 128)
                || ! isset($profile['paths']['model'], $profile['paths']['firmware'])) {
                throw new RuntimeException('CPE snapshot unavailable');
            }
        } elseif (is_array($profile) && (array_key_exists('expected_model', $profile) || array_key_exists('expected_firmware', $profile))) {
            throw new RuntimeException('CPE snapshot unavailable');
        }
        $ttl = config('cpe.freshness_seconds');
        if (! is_array($profile) || ! in_array($profile['wan_scope'] ?? null, ['single_pppoe', 'unsupported'], true)
            || ! is_array($profile['paths'] ?? null) || ! is_int($ttl) || $ttl < 60 || $ttl > 3600) {
            throw new RuntimeException('CPE snapshot unavailable');
        }
        $paths = $profile['paths'];
        if (! isset($paths['serial']) || ($hasPppoe && ! isset($paths['username'])) || count($paths) > 8
            || array_diff(array_keys($paths), ['serial', 'username', ...self::FIELDS])) {
            throw new RuntimeException('CPE snapshot unavailable');
        }
        foreach ($paths as $path) {
            if (! is_string($path) || strlen($path) > 200
                || ! preg_match('/^[A-Za-z][A-Za-z0-9_-]*(?:\.[A-Za-z0-9_-]+)+$/D', $path)
                || preg_match('/password|passphrase|preshared|secret|credential|token|privatekey/i', $path)) {
                throw new RuntimeException('CPE snapshot unavailable');
            }
        }
        if (count(array_unique($paths)) !== count($paths)) {
            throw new RuntimeException('CPE snapshot unavailable');
        }
        if ($bindingScoped && $profile['wan_scope'] === 'single_pppoe') {
            $wan = substr($paths['username'], 0, strrpos($paths['username'], '.'));
            foreach (['wan_mode', 'wan_status'] as $field) {
                if (isset($paths[$field]) && substr($paths[$field], 0, strrpos($paths[$field], '.')) !== $wan) {
                    throw new RuntimeException('CPE snapshot unavailable');
                }
            }
        }

        return [$transport, $profile, $ttl];
    }

    private function normalize(?array $row, object $binding, array $profile, int $ttl, CarbonImmutable $now): array
    {
        $result = [
            'source' => 'genieacs_cache', 'read_at' => $now->toISOString(),
            'last_inform_at' => null, 'freshness' => 'unknown', 'state' => $row === null ? 'missing' : 'unknown',
            'correlation' => 'unknown', 'fields' => [],
        ];
        foreach (self::FIELDS as $name) {
            $supported = isset($profile['paths'][$name])
                && (! str_starts_with($name, 'wan_') || $profile['wan_scope'] === 'single_pppoe');
            $result['fields'][$name] = ['value' => null, 'observed_at' => null,
                'quality' => $supported ? ($row === null ? 'missing' : 'unverified') : 'unsupported'];
        }
        if ($row === null) {
            return $result;
        }
        $inform = $this->timestamp($row['_lastInform'] ?? null);
        if ($inform === null || $inform->isAfter($now)) {
            return $result;
        }
        $result['last_inform_at'] = $inform->toISOString();
        $result['freshness'] = $inform->isBefore($now->subSeconds($ttl)) ? 'stale' : 'fresh';
        if ($result['freshness'] !== 'fresh') {
            $result['state'] = 'stale';

            return $result;
        }
        $hasPppoe = ($binding->pppoe_source ?? 'nas') === 'nas';
        $serial = $this->field($row, $profile['paths']['serial'], 'serial', $ttl, $now);
        $username = $hasPppoe ? $this->field($row, $profile['paths']['username'], 'username', $ttl, $now) : null;
        if (($serial['quality'] === 'fresh' && $serial['value'] !== $binding->serial)
            || ($hasPppoe && $username['quality'] === 'fresh' && $username['value'] !== $binding->pppoe_username)) {
            $result['state'] = 'identity_mismatch';
            $result['correlation'] = 'mismatch';

            return $result;
        }
        if ($serial['quality'] !== 'fresh' || ($hasPppoe && $username['quality'] !== 'fresh')) {
            return $result;
        }
        if (isset($profile['expected_model'])) {
            foreach (['model', 'firmware'] as $name) {
                $identity = $this->field($row, $profile['paths'][$name], $name, $ttl, $now);
                if ($identity['quality'] !== 'fresh' || $identity['value'] !== $profile['expected_'.$name]) {
                    return $result;
                }
            }
        }
        $result['correlation'] = 'matched';
        $result['state'] = $profile['wan_scope'] === 'single_pppoe' ? 'observed' : 'unknown';
        foreach (self::FIELDS as $name) {
            if ($result['fields'][$name]['quality'] !== 'unsupported') {
                $result['fields'][$name] = $this->field($row, $profile['paths'][$name], $name, $ttl, $now);
            }
        }
        $mode = $result['fields']['wan_mode'];
        if ($mode['quality'] !== 'fresh' || $mode['value'] !== 'routed_pppoe') {
            $result['fields']['wan_status']['value'] = null;
            $result['fields']['wan_status']['quality'] = $mode['quality'] === 'unsupported' || $mode['value'] === 'bridge'
                ? 'unsupported' : 'unverified';
        }

        return $result;
    }

    private function field(array $row, string $path, string $name, int $ttl, CarbonImmutable $now): array
    {
        $out = ['value' => null, 'observed_at' => null, 'quality' => 'missing'];
        $param = data_get($row, $path);
        if ($param === null) {
            return $out;
        }
        if (! is_array($param) || ! array_key_exists('_value', $param)) {
            $out['quality'] = 'invalid';

            return $out;
        }
        $stamp = $this->timestamp($param['_timestamp'] ?? null);
        if ($stamp === null || $stamp->isAfter($now)) {
            $out['quality'] = 'invalid';

            return $out;
        }
        $out['observed_at'] = $stamp->toISOString();
        if ($stamp->isBefore($now->subSeconds($ttl))) {
            $out['quality'] = 'stale';

            return $out;
        }
        $value = $param['_value'];
        if ($name === 'uptime_seconds') {
            if (! is_int($value) || $value < 0 || $value > 4294967295) {
                $out['quality'] = 'invalid';

                return $out;
            }
        } elseif (! $this->boundedString($value, $name === 'username' ? 64 : 128)) {
            $out['quality'] = 'invalid';

            return $out;
        }
        if ($name === 'wan_mode') {
            $value = match ($value) {
                'IP_Routed' => 'routed_pppoe',
                'PPPoE_Bridged', 'IP_Bridged' => 'bridge',
                default => null,
            };
        } elseif ($name === 'wan_status') {
            $value = match ($value) {
                'Connected' => 'connected',
                'Disconnected' => 'disconnected',
                'Connecting', 'Authenticating' => 'connecting',
                default => null,
            };
        }
        $out['quality'] = $value === null ? 'unsupported' : 'fresh';
        $out['value'] = $value;

        return $out;
    }

    private function timestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^([2-9][0-9]{3}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9])(?:\.([0-9]{1,6}))?(Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])$/D', $value, $parts)) {
            return null;
        }
        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0').($parts[3] === 'Z' ? '+00:00' : $parts[3]);
        $stamp = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if ($stamp === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return CarbonImmutable::instance($stamp)->utc();
    }

    private function boundedString(mixed $value, int $limit): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $limit
            && ! preg_match('/[\x00-\x1f\x7f]/', $value);
    }
}
