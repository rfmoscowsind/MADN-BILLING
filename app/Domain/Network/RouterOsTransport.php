<?php

namespace App\Domain\Network;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

abstract class RouterOsTransport
{
    private const MAX_RESPONSE_BYTES = 1048576;

    private float $deadline;

    public function __construct(protected array $config)
    {
        $this->deadline = microtime(true) + 60;
    }

    protected function client(): PendingRequest
    {
        $url = $this->config['url'] ?? '';
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true) || empty($this->config['username']) || empty($this->config['password'])
            || (isset($this->config['ca_file']) && (! is_string($this->config['ca_file']) || ! is_readable($this->config['ca_file'])))) {
            throw new RuntimeException('invalid_nas_config');
        }

        $timeout = min(5, $this->deadline - microtime(true));
        if ($timeout <= 0) {
            throw new RuntimeException('router_operation_deadline');
        }
        $sink = Utils::streamFor(fopen('php://temp/maxmemory:1048576', 'w+'));
        $bytes = 0;
        $bounded = FnStream::decorate($sink, ['write' => function (string $data) use ($sink, &$bytes): int {
            $bytes += strlen($data);
            if ($bytes > self::MAX_RESPONSE_BYTES) {
                throw new RuntimeException('router_response_limit');
            }

            return $sink->write($data);
        }]);

        return Http::baseUrl(rtrim($url, '/').'/rest')->withBasicAuth($this->config['username'], $this->config['password'])
            ->acceptJson()->asJson()->connectTimeout(min(2, $timeout))->timeout($timeout)->withOptions([
                'allow_redirects' => false, 'verify' => $this->config['ca_file'] ?? true, 'sink' => $bounded,
                'on_headers' => function (ResponseInterface $response): void {
                    $length = $response->getHeaderLine('Content-Length');
                    if ($length !== '' && (! ctype_digit($length) || (float) $length > self::MAX_RESPONSE_BYTES)) {
                        throw new RuntimeException('router_response_limit');
                    }
                },
            ]);
    }

    protected function rows(string $path, array $query): array
    {
        try {
            $response = $this->client()->get($path, $query);
        } catch (Throwable) {
            throw new RuntimeException('router_read_unavailable');
        }
        if (strlen($response->body()) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('router_response_limit');
        }
        $rows = $response->json();
        if (! $response->successful() || ! is_array($rows) || ! array_is_list($rows) || count($rows) > 10000) {
            throw new RuntimeException('router_read_failed');
        }
        foreach ($rows as $row) {
            if (! is_array($row) || array_is_list($row)
                || array_any($row, fn ($value) => ! is_scalar($value) && $value !== null)) {
                throw new RuntimeException('router_read_failed');
            }
        }

        return $rows;
    }

    protected function singleton(string $path, array $query): array
    {
        try {
            $response = $this->client()->get($path, $query);
        } catch (Throwable) {
            throw new RuntimeException('router_read_unavailable');
        }
        if (! $response->successful() || strlen($response->body()) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('router_read_failed');
        }
        $row = $response->json();
        if (is_array($row) && array_is_list($row) && count($row) === 1) {
            $row = $row[0];
        }
        if (! is_array($row) || array_is_list($row) || array_any($row, fn ($value) => ! is_scalar($value) && $value !== null)) {
            throw new RuntimeException('router_read_failed');
        }

        return $row;
    }

    protected function assertDeviceEvidence(array $evidence): void
    {
        VerifiedAdapter::evidence($evidence);
        $resource = $this->singleton('/system/resource', ['.proplist' => 'version']);
        if (($resource['version'] ?? null) !== $evidence['routeros_version']) {
            throw new RuntimeException('adapter_device_version_changed');
        }
    }
}
