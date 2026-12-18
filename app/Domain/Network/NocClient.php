<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class NocClient
{
    /** A trusted, one-shot bridge. No shell, HTTP service or caller-supplied configuration. */
    public function query(array $input): array
    {
        $process = null;
        try {
            $binary = config('noc.binary');
            $dsn = config('noc.dsn');
            $key = config('noc.identity_key');
            if (! config('noc.enabled') || ! is_string($binary) || ! str_starts_with($binary, '/')
                || str_contains($binary, "\0") || ! is_file($binary) || ! is_executable($binary)
                || ! is_string($dsn) || $dsn === '' || ! is_string($key)
                || strlen(base64_decode($key, true) ?: '') !== 32) {
                throw new RuntimeException;
            }
            $json = json_encode($input, JSON_THROW_ON_ERROR);
            if (strlen($json) > 8192) {
                throw new RuntimeException;
            }
            // Symfony otherwise inherits application and provisioning secrets.
            $names = array_unique(array_merge(array_keys(getenv()), array_keys($_ENV), array_keys($_SERVER)));
            $env = array_fill_keys($names, false);
            $env['PATH'] = '/usr/bin:/bin';
            $env['MADN_NOC_DSN'] = $dsn;
            $env['MADN_TELEMETRY_ID_KEY'] = $key;
            $process = new Process([$binary], base_path(), $env, $json, 6.0);
            $output = '';
            $bytes = 0;
            $overflow = false;
            $process->start(function (string $type, string $chunk) use (&$output, &$bytes, &$overflow, $process): void {
                $bytes += strlen($chunk);
                $overflow = $overflow || $bytes > 524288;
                if (! $overflow && $type === Process::OUT) {
                    $output .= $chunk;
                }
                $process->clearOutput();
                $process->clearErrorOutput();
            });
            while ($process->isRunning()) {
                if ($overflow) {
                    $process->stop(0);
                    throw new RuntimeException;
                }
                $process->checkTimeout();
                usleep(10000);
            }
            if ($overflow || ! $process->isSuccessful()) {
                throw new RuntimeException;
            }
            $result = json_decode($output, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (! is_array($result) || array_keys($result) !== ['data'] || ! is_array($result['data'])
                || ! $this->validOutput($input['operation'] ?? '', $result['data'])) {
                throw new RuntimeException;
            }

            return $result['data'];
        } catch (Throwable) {
            try {
                if ($process?->isRunning()) {
                    $process->stop(0);
                }
            } catch (Throwable) {
                // Cleanup errors must not replace the sanitized result.
            }
            // Do not log or chain a Process exception: it may include its environment.
            throw new RuntimeException('NOC query unavailable.');
        }
    }

    private function validOutput(string $operation, array $data): bool
    {
        if ($operation === 'history' && isset($data['next'])
            && (! is_array($data['next']) || count($data['next']) !== 2
                || ! array_key_exists('last_reported_stop', $data['next']) || ! array_key_exists('record_key', $data['next']))) {
            return false;
        }
        $time = ['present', 'nullable', 'string', 'max:40', 'date'];
        $count = ['required', 'integer', 'min:0'];
        $bytes = ['present', 'nullable', 'string', 'regex:/^(0|[1-9][0-9]{0,39})$/D'];
        $key = ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'];
        $rules = match ($operation) {
            'health' => [
                'data' => ['required', 'array:state,reason,freshness,observation_status,observed_at,received_at,reported_rows'],
                'data.state' => ['required', 'in:missing,complete,partial,error'],
                'data.reason' => ['present', 'string', 'in:,timeout,unavailable,invalid,incomplete'],
                'data.freshness' => ['required', 'in:missing,fresh,stale'],
                'data.observation_status' => ['required', 'in:observed,unknown'],
                'data.observed_at' => $time, 'data.received_at' => $time,
                'data.reported_rows' => ['present', 'nullable', 'integer', 'min:0', 'max:10000'],
            ],
            'traffic' => [
                'data' => ['required', 'array:buckets,interval_seconds'],
                'data.interval_seconds' => ['required', 'integer', 'in:300'],
                'data.buckets' => ['present', 'array', 'list', 'max:290'],
                'data.buckets.*' => ['array:bucket_utc,samples,valid_intervals,repeated,first,gap,reset,unknown,boundary_excluded,download_bytes,upload_bytes'],
                'data.buckets.*.bucket_utc' => ['required', 'string', 'max:40', 'date'],
                'data.buckets.*.samples' => $count, 'data.buckets.*.valid_intervals' => $count,
                'data.buckets.*.repeated' => $count, 'data.buckets.*.first' => $count,
                'data.buckets.*.gap' => $count, 'data.buckets.*.reset' => $count,
                'data.buckets.*.unknown' => $count, 'data.buckets.*.boundary_excluded' => $count,
                'data.buckets.*.download_bytes' => $bytes, 'data.buckets.*.upload_bytes' => $bytes,
            ],
            'history' => [
                'data' => ['required', 'array:items,next'],
                'data.items' => ['present', 'array', 'list', 'max:100'],
                'data.items.*' => ['array:record_key,last_reported_stop,quality,evidence_versions,started_at,stopped_at,duration_seconds,download_bytes,upload_bytes,terminate_cause'],
                'data.items.*.record_key' => $key,
                'data.items.*.last_reported_stop' => ['required', 'string', 'max:40', 'date'],
                'data.items.*.quality' => ['required', 'in:reported,conflict'],
                'data.items.*.evidence_versions' => ['required', 'integer', 'min:1'],
                'data.items.*.started_at' => $time, 'data.items.*.stopped_at' => $time,
                'data.items.*.duration_seconds' => ['present', 'nullable', 'integer', 'min:0'],
                'data.items.*.download_bytes' => $bytes, 'data.items.*.upload_bytes' => $bytes,
                'data.items.*.terminate_cause' => ['present', 'nullable', 'string', 'regex:/^[a-z-]{1,40}$/D'],
                'data.next' => ['present', 'nullable', 'array:last_reported_stop,record_key'],
                'data.next.last_reported_stop' => ['required_with:data.next', 'string', 'max:40', 'date'],
                'data.next.record_key' => ['required_with:data.next', ...array_slice($key, 1)],
            ],
            default => null,
        };

        return $rules !== null && Validator::make(['data' => $data], $rules)->passes();
    }
}
