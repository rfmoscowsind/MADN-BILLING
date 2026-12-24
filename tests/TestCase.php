<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;

abstract class TestCase extends BaseTestCase
{
    /** Capture synthetic API responses for the opt-in external contract validator. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $destination = getenv('MADN_CONTRACT_CAPTURE');
        $path = parse_url($uri, PHP_URL_PATH);
        if (! is_string($destination) || $destination === '' || ! is_string($path)
            || (! str_starts_with($path, '/api/v1/') && $path !== '/payment/tripay/callback')) {
            return $response;
        }

        // Raw synthetic responses may contain fixture identity data. Keep the
        // opt-in capture outside the public checkout in an existing private dir.
        $directory = realpath(dirname($destination));
        if (! $this->app->environment('testing') || config('database.default') !== 'pgsql'
            || config('database.connections.pgsql.database') !== 'madn_test'
            || ! str_starts_with($destination, '/') || $directory === false
            || $directory === base_path() || str_starts_with($directory.'/', base_path().'/')
            || (fileperms($directory) & 0077) !== 0 || is_link($destination)) {
            throw new \RuntimeException('Contract capture requires the private isolated PostgreSQL QA environment.');
        }
        $mediaType = strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'))[0]));
        if ($mediaType !== 'application/json') {
            return $response;
        }
        $body = $response->getContent();
        if ($body === false && $response->baseResponse instanceof StreamedResponse) {
            $body = $response->streamedContent();
        }
        if (! is_string($body) || strlen($body) > 8388608) {
            throw new \RuntimeException('Unexpected contract response size.');
        }
        $record = json_encode([
            'method' => strtolower($method), 'path' => str_starts_with($path, '/api/v1/') ? substr($path, strlen('/api/v1')) : $path,
            'status' => $response->getStatusCode(), 'media_type' => $mediaType,
            'body' => $mediaType === 'application/json' ? json_decode($body, false, 512, JSON_THROW_ON_ERROR)
                : (preg_match('//u', $body) === 1 && ! str_contains($body, "\0") ? $body : null),
        ], JSON_THROW_ON_ERROR)."\n";
        $handle = fopen($destination, 'ab');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open private contract capture.');
        }
        try {
            if (! chmod($destination, 0600) || ! flock($handle, LOCK_EX)
                || fwrite($handle, $record) !== strlen($record) || ! fflush($handle)) {
                throw new \RuntimeException('Cannot persist private contract capture.');
            }
        } finally {
            fclose($handle);
        }

        return $response;
    }
}
