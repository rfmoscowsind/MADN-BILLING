<?php

namespace App\Domain\Network;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class RouterOsTransport
{
    public function __construct(protected array $config) {}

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

        return Http::baseUrl(rtrim($url, '/').'/rest')->withBasicAuth($this->config['username'], $this->config['password'])
            ->acceptJson()->asJson()->connectTimeout(2)->timeout(5)->withOptions(['allow_redirects' => false, 'verify' => $this->config['ca_file'] ?? true]);
    }

    protected function rows(string $path, array $query): array
    {
        $response = $this->client()->get($path, $query);
        $rows = $response->json();
        if (! $response->successful() || ! is_array($rows) || ! array_is_list($rows) || count($rows) > 10000) {
            throw new RuntimeException('router_read_failed');
        }

        return $rows;
    }
}
