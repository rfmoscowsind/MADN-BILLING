<?php

namespace App\Domain\Network;

use Carbon\CarbonImmutable;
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
            $topology = ($input['operation'] ?? null) === 'topology';
            if (strlen($json) > ($topology ? 131072 : 8192) || ($topology && ! $this->validTopologyInput($input))) {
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
            if ($overflow || ! $process->isSuccessful() || ($topology && strlen($output) > 262144)) {
                throw new RuntimeException;
            }
            $result = json_decode($output, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (! is_array($result) || array_keys($result) !== ['data'] || ! is_array($result['data'])
                || ! $this->validOutput($input, $result['data'])) {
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

    private function validOutput(array $input, array $data): bool
    {
        $operation = $input['operation'] ?? '';
        if ($operation === 'topology') {
            return $this->validTopologyOutput($input, $data);
        }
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
            'traffic', 'rollups' => [
                'data' => ['required', 'array:buckets,interval_seconds'],
                'data.interval_seconds' => ['required', 'integer', 'in:'.($operation === 'rollups' ? ($input['resolution_seconds'] ?? 0) : 300)],
                'data.buckets' => ['present', 'array', 'list', $operation === 'rollups' ? 'max:500' : 'max:290'],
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

    private function topologyTime(bool $nullable = true): array
    {
        return [$nullable ? 'present' : 'required', ...($nullable ? ['nullable'] : []), 'string', 'max:40', 'date',
            'regex:/^[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])$/D'];
    }

    private function validTopologyInput(array $input): bool
    {
        $uuid = ['required', 'string', 'regex:/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D'];
        if (! Validator::make(['input' => $input], [
            'input' => ['required', 'array:operation,organization_id,source,as_of,bindings'],
            'input.operation' => ['required', 'in:topology'],
            'input.organization_id' => ['required', 'integer', 'min:1'],
            'input.source' => ['required', 'in:radius,routeros'], 'input.as_of' => $this->topologyTime(false),
            'input.bindings' => ['required', 'array', 'list', 'min:1', 'max:256'],
            'input.bindings.*' => ['required', 'array:ref,nas_id,username,ownership_start,evidence_start'],
            'input.bindings.*.ref' => $uuid, 'input.bindings.*.nas_id' => $uuid,
            'input.bindings.*.username' => ['required', 'string', 'max:64', 'not_regex:/[\x00-\x1f\x7f]/'],
            'input.bindings.*.ownership_start' => $this->topologyTime(false),
            'input.bindings.*.evidence_start' => $this->topologyTime(false),
        ])->passes() || ! is_int($input['organization_id'])) {
            return false;
        }
        $asOf = CarbonImmutable::parse($input['as_of']);
        $refs = $identities = [];
        foreach ($input['bindings'] as $binding) {
            $identity = $binding['nas_id']."\0".$binding['username'];
            $ownership = CarbonImmutable::parse($binding['ownership_start']);
            $start = CarbonImmutable::parse($binding['evidence_start']);
            if (isset($refs[$binding['ref']]) || isset($identities[$identity]) || strlen($binding['username']) > 64
                || $ownership->year < 2000 || $ownership->greaterThan($start) || $start->greaterThan($asOf)) {
                return false;
            }
            $refs[$binding['ref']] = $identities[$identity] = true;
        }

        return true;
    }

    private function validTopologyOutput(array $input, array $data): bool
    {
        $time = $this->topologyTime();
        $reasons = 'session_observed,session_end_reported,missing_poll,stale_poll,incomplete_poll,error_poll,invalid_poll,missing_session_evidence,stale_session_evidence,invalid_session_evidence,pre_identity_evidence,conflicting_session_evidence,evidence_limit_exceeded';
        $causes = 'unknown,other,user-request,lost-carrier,lost-service,idle-timeout,session-timeout,admin-reset,admin-reboot,port-error,nas-error,nas-request,nas-reboot,port-unneeded,port-preempted,port-suspended,service-unavailable,callback,user-error,host-request,supplicant-restart,reauthentication-failure,port-reinit,port-disabled';
        if (! Validator::make(['data' => $data], [
            'data' => ['required', 'array:as_of,polls,items'], 'data.as_of' => $this->topologyTime(false),
            'data.polls' => ['required', 'array', 'list', 'min:1', 'max:256'],
            'data.polls.*' => ['required', 'array:nas_id,state,reason,freshness,observation_status,observed_at,received_at,reported_rows'],
            'data.polls.*.nas_id' => ['required', 'string', 'uuid'],
            'data.polls.*.state' => ['required', 'in:missing,complete,partial,error'],
            'data.polls.*.reason' => ['present', 'string', 'in:,timeout,unavailable,invalid,incomplete'],
            'data.polls.*.freshness' => ['required', 'in:missing,fresh,stale'],
            'data.polls.*.observation_status' => ['required', 'in:observed,unknown'],
            'data.polls.*.observed_at' => $time, 'data.polls.*.received_at' => $time,
            'data.polls.*.reported_rows' => ['present', 'nullable', 'integer', 'min:0', 'max:10000'],
            'data.items' => ['required', 'array', 'list', 'min:1', 'max:256'],
            'data.items.*' => ['required', 'array:ref,signal,quality,reason,freshness,observed_at,received_at,evidence_id,terminate_cause'],
            'data.items.*.ref' => ['required', 'string', 'uuid'],
            'data.items.*.signal' => ['required', 'in:session_observed,session_end_reported,unknown'],
            'data.items.*.quality' => ['required', 'in:observed,reported,unknown,conflict'],
            'data.items.*.reason' => ['required', 'in:'.$reasons],
            'data.items.*.freshness' => ['required', 'in:fresh,stale,missing,invalid'],
            'data.items.*.observed_at' => $time, 'data.items.*.received_at' => $time,
            'data.items.*.evidence_id' => ['present', 'nullable', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'data.items.*.terminate_cause' => ['present', 'nullable', 'string', 'in:'.$causes],
        ])->passes()) {
            return false;
        }
        $asOf = CarbonImmutable::parse($input['as_of']);
        if (! $asOf->equalTo(CarbonImmutable::parse($data['as_of'])) || count($data['items']) !== count($input['bindings'])) {
            return false;
        }
        $requested = array_column($input['bindings'], null, 'ref');
        $nas = array_fill_keys(array_unique(array_column($input['bindings'], 'nas_id')), true);
        $polls = [];
        foreach ($data['polls'] as $poll) {
            if (! isset($nas[$poll['nas_id']]) || isset($polls[$poll['nas_id']])) {
                return false;
            }
            $polls[$poll['nas_id']] = $poll;
            if ($poll['state'] === 'missing') {
                if ($poll['freshness'] !== 'missing' || $poll['observation_status'] !== 'unknown' || $poll['reason'] !== ''
                    || $poll['observed_at'] !== null || $poll['received_at'] !== null || $poll['reported_rows'] !== null) {
                    return false;
                }

                continue;
            }
            if ($poll['observed_at'] === null || $poll['received_at'] === null || ! is_int($poll['reported_rows'])
                || $poll['freshness'] === 'missing'
                || CarbonImmutable::parse($poll['received_at'])->greaterThan($asOf)
                || ($poll['state'] === 'complete' && $poll['reason'] !== '')
                || ($poll['state'] === 'partial' && $poll['reason'] !== 'incomplete')
                || ($poll['state'] === 'error' && (! in_array($poll['reason'], ['timeout', 'unavailable', 'invalid'], true) || $poll['reported_rows'] !== 0))) {
                return false;
            }
            $observed = CarbonImmutable::parse($poll['observed_at']);
            if ($poll['freshness'] === 'fresh' && ($observed->greaterThan($asOf)
                || $observed->greaterThan(CarbonImmutable::parse($poll['received_at']))
                || $observed->lessThan($asOf->subSeconds(TopologyTelemetry::FRESHNESS_SECONDS)))) {
                return false;
            }
            if ($poll['observation_status'] !== ($poll['state'] === 'complete' && $poll['freshness'] === 'fresh' ? 'observed' : 'unknown')) {
                return false;
            }
        }
        if (count($polls) !== count($nas)) {
            return false;
        }
        $seen = [];
        foreach ($data['items'] as $item) {
            if (! isset($requested[$item['ref']]) || isset($seen[$item['ref']])) {
                return false;
            }
            $seen[$item['ref']] = true;
            $binding = $requested[$item['ref']];
            $received = $item['received_at'] === null ? null : CarbonImmutable::parse($item['received_at']);
            $observed = $item['observed_at'] === null ? null : CarbonImmutable::parse($item['observed_at']);
            if ($received?->greaterThan($asOf)) {
                return false;
            }
            if ($item['signal'] === 'unknown') {
                if (! in_array($item['quality'], ['unknown', 'conflict'], true) || $item['evidence_id'] !== null
                    || $item['terminate_cause'] !== null || in_array($item['reason'], ['session_observed', 'session_end_reported'], true)
                    || ($item['quality'] === 'conflict' && $item['reason'] !== 'conflicting_session_evidence')
                    || ($observed !== null && ($observed->greaterThan($asOf) || ($received !== null && $observed->greaterThan($received))) && $item['freshness'] !== 'invalid')
                    || ($item['reason'] === 'pre_identity_evidence' && ($observed !== null || $received !== null))) {
                    return false;
                }

                continue;
            }
            $poll = $polls[$binding['nas_id']];
            if ($observed === null || $received === null || $item['freshness'] !== 'fresh' || $item['evidence_id'] === null
                || $item['reason'] !== $item['signal'] || $observed->greaterThan($asOf) || $observed->greaterThan($received)
                || $observed->lessThan(CarbonImmutable::parse($binding['evidence_start']))
                || $observed->lessThan($asOf->subSeconds(TopologyTelemetry::FRESHNESS_SECONDS))
                || $poll['state'] !== 'complete' || $poll['freshness'] !== 'fresh' || $poll['observation_status'] !== 'observed') {
                return false;
            }
            if (($item['signal'] === 'session_observed' && ($item['quality'] !== 'observed' || $item['terminate_cause'] !== null))
                || ($item['signal'] === 'session_end_reported' && ($input['source'] !== 'radius' || $item['quality'] !== 'reported' || $item['terminate_cause'] === null))) {
                return false;
            }
        }

        return true;
    }
}
