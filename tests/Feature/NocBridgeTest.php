<?php

namespace Tests\Feature;

use App\Domain\Network\NocClient;
use RuntimeException;
use Tests\TestCase;

final class NocBridgeTest extends TestCase
{
    private const DSN = 'postgresql://synthetic.invalid/madn_telemetry_test';

    public function test_process_accepts_missing_health_and_strips_parent_secrets(): void
    {
        $names = ['APP_KEY', 'SYNTHETIC_PARENT_SECRET', 'SYNTHETIC_ENV_ONLY_SECRET', 'SYNTHETIC_SERVER_ONLY_SECRET'];
        $previous = [];
        foreach ($names as $name) {
            $previous[$name] = [
                'process' => getenv($name),
                'env_exists' => array_key_exists($name, $_ENV), 'env' => $_ENV[$name] ?? null,
                'server_exists' => array_key_exists($name, $_SERVER), 'server' => $_SERVER[$name] ?? null,
            ];
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        putenv('APP_KEY=synthetic-parent-app-key');
        putenv('SYNTHETIC_PARENT_SECRET=synthetic-private-parent-value');
        $_ENV['SYNTHETIC_ENV_ONLY_SECRET'] = 'synthetic-private-env-value';
        $_SERVER['SYNTHETIC_SERVER_ONLY_SECRET'] = 'synthetic-private-server-value';

        try {
            $body = <<<'PHP'
$input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
if ($argc !== 1 || $input['operation'] !== 'health' || $input['organization_id'] !== 815) {
    exit(9);
}
foreach (['APP_KEY', 'SYNTHETIC_PARENT_SECRET', 'SYNTHETIC_ENV_ONLY_SECRET', 'SYNTHETIC_SERVER_ONLY_SECRET'] as $name) {
    if (getenv($name) !== false) {
        exit(10);
    }
}
if (getenv('MADN_NOC_DSN') !== 'postgresql://synthetic.invalid/madn_telemetry_test'
    || getenv('MADN_TELEMETRY_ID_KEY') !== base64_encode(str_repeat('k', 32))) {
    exit(11);
}
PHP;
            $this->withBridge($body."\n".$this->responseFixture($this->missingHealth()), function (): void {
                $this->assertSame($this->missingHealth(), (new NocClient)->query($this->request()));
            });
        } finally {
            foreach ($previous as $name => $values) {
                putenv($values['process'] === false ? $name : $name.'='.$values['process']);
                if ($values['env_exists']) {
                    $_ENV[$name] = $values['env'];
                } else {
                    unset($_ENV[$name]);
                }
                if ($values['server_exists']) {
                    $_SERVER[$name] = $values['server'];
                } else {
                    unset($_SERVER[$name]);
                }
            }
        }
    }

    public function test_process_preserves_empty_lists_null_history_and_exact_byte_strings(): void
    {
        $cases = [
            ['traffic', ['buckets' => [], 'interval_seconds' => 300]],
            ['history', ['items' => [], 'next' => null]],
            ['history', ['items' => [[
                'record_key' => str_repeat('a', 64), 'last_reported_stop' => '2026-01-01T02:00:00Z',
                'quality' => 'reported', 'evidence_versions' => 1,
                'started_at' => '2026-01-01T01:00:00Z', 'stopped_at' => '2026-01-01T02:00:00Z',
                'duration_seconds' => 3600, 'download_bytes' => '9007199254740993',
                'upload_bytes' => null, 'terminate_cause' => 'user-request',
            ]], 'next' => null]],
        ];
        foreach ($cases as [$operation, $expected]) {
            $this->withBridge($this->responseFixture($expected), function () use ($operation, $expected): void {
                $this->assertSame($expected, (new NocClient)->query($this->request($operation)));
            });
        }
    }

    public function test_malformed_json_and_unexpected_output_fields_fail_closed(): void
    {
        $bodies = [
            "echo '{invalid-json';",
            'echo '.var_export(json_encode(['data' => $this->missingHealth(), 'debug' => 'synthetic-private-detail'], JSON_THROW_ON_ERROR), true).';',
            $this->responseFixture([...$this->missingHealth(), 'debug' => 'synthetic-private-detail']),
            $this->responseFixture([...$this->missingHealth(), 'reported_rows' => -1]),
        ];
        foreach ($bodies as $body) {
            $this->withBridge($body, fn () => $this->assertUnavailable());
        }
    }

    public function test_non_null_history_cursor_requires_both_fields(): void
    {
        foreach ([[], ['record_key' => str_repeat('a', 64)], ['last_reported_stop' => '2026-01-01T02:00:00Z']] as $cursor) {
            $this->withBridge($this->responseFixture(['items' => [], 'next' => $cursor]), fn () => $this->assertUnavailable('history'));
        }
    }

    public function test_stdout_stderr_and_combined_output_limits_reject_otherwise_valid_json(): void
    {
        $prefixes = [
            "fwrite(STDOUT, str_repeat(' ', 524289));",
            "fwrite(STDERR, str_repeat('x', 524289));",
            "fwrite(STDOUT, str_repeat(' ', 300000)); fwrite(STDERR, str_repeat('x', 300000));",
        ];
        foreach ($prefixes as $prefix) {
            // Whitespace is valid before JSON; failure must come from the output cap.
            $this->withBridge($prefix."\n".$this->responseFixture($this->missingHealth()), fn () => $this->assertUnavailable());
        }
    }

    public function test_nonzero_exit_does_not_expose_child_stderr_or_environment(): void
    {
        $body = $this->responseFixture($this->missingHealth())."\nfwrite(STDERR, 'synthetic-private-child-detail'); exit(7);";
        $this->withBridge($body, fn () => $this->assertUnavailable());
    }

    public function test_child_that_exceeds_process_deadline_is_stopped(): void
    {
        $body = "usleep(10000000);\n".$this->responseFixture($this->missingHealth());
        $this->withBridge($body, function (): void {
            $started = hrtime(true);
            $this->assertUnavailable();
            $seconds = (hrtime(true) - $started) / 1000000000;
            $this->assertGreaterThanOrEqual(5.0, $seconds, 'The valid fixture must reach the process deadline.');
            $this->assertLessThan(10.0, $seconds, 'The child must stop before its delayed successful response.');
        });
    }

    public function test_topology_batch_accepts_more_than_the_legacy_envelope_and_matches_rows_by_ref(): void
    {
        $request = $this->topologyRequest(64);
        foreach ($request['bindings'] as $index => &$binding) {
            if ($index % 2 === 1) {
                $binding['nas_id'] = '00000000-0000-4000-8000-000000000816';
            }
        }
        unset($binding);
        $expected = $this->topologyReply($request);
        $expected['items'] = array_reverse($expected['items']);
        $expected['polls'] = array_reverse($expected['polls']);
        foreach (['evidence_limit_exceeded', 'conflicting_session_evidence'] as $index => $reason) {
            $expected['items'][$index] = ['ref' => $expected['items'][$index]['ref'], 'signal' => 'unknown',
                'quality' => $index === 0 ? 'unknown' : 'conflict', 'reason' => $reason, 'freshness' => 'invalid',
                'observed_at' => null, 'received_at' => null, 'evidence_id' => null, 'terminate_cause' => null];
        }
        // Go formats whole-second UTC instants without a fractional suffix.
        $expected['as_of'] = '2026-12-18T00:02:00Z';
        $body = <<<'PHP'
$raw = stream_get_contents(STDIN);
$input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
if ($argc !== 1 || strlen($raw) <= 8192 || $input['operation'] !== 'topology' || count($input['bindings']) !== 64) {
    exit(9);
}
PHP;
        $this->withBridge($body."\n".$this->responseFixture($expected), function () use ($request, $expected): void {
            $this->assertSame($expected, (new NocClient)->query($request));
        });
    }

    public function test_topology_batch_requires_exact_complete_binding_and_nas_sets(): void
    {
        $request = $this->topologyRequest();
        foreach (['missing_item', 'extra_item', 'duplicate_item', 'foreign_ref', 'object_items',
            'missing_poll', 'duplicate_poll', 'foreign_nas', 'object_polls'] as $change) {
            $data = $this->topologyReply($request);
            switch ($change) {
                case 'missing_item':
                    array_pop($data['items']);
                    break;
                case 'extra_item':
                    $extra = $data['items'][0];
                    $extra['ref'] = '00000000-0000-4000-8000-000000999999';
                    $data['items'][] = $extra;
                    break;
                case 'duplicate_item':
                    $data['items'][1] = $data['items'][0];
                    break;
                case 'foreign_ref':
                    $data['items'][0]['ref'] = '00000000-0000-4000-8000-000000999999';
                    break;
                case 'object_items':
                    $data['items'] = ['private' => $data['items'][0]];
                    break;
                case 'missing_poll':
                    $data['polls'] = [];
                    break;
                case 'duplicate_poll':
                    $data['polls'][] = $data['polls'][0];
                    break;
                case 'foreign_nas':
                    $data['polls'][0]['nas_id'] = '00000000-0000-4000-8000-000000999999';
                    break;
                case 'object_polls':
                    $data['polls'] = ['private' => $data['polls'][0]];
                    break;
            }
            $this->withBridge($this->responseFixture($data), fn () => $this->assertRequestUnavailable($request, $change));
        }
    }

    public function test_topology_batch_rejects_unknown_fields_enums_and_invalid_evidence_timestamps(): void
    {
        $request = $this->topologyRequest();
        $changes = [
            ['as_of', '2026-12-18T00:02:01.000000Z'],
            ['source', 'radius'],
            ['items.0.username', 'synthetic-private-username'],
            ['items.0.signal', 'offline'],
            ['items.0.quality', 'verified_fault'],
            ['items.0.reason', 'raw-private-vendor-reason'],
            ['items.0.freshness', 'live'],
            ['items.0.evidence_id', 'raw-private-record'],
            ['items.0.observed_at', '2026-02-30T00:00:00Z'],
            ['items.0.observed_at', '2026-12-18T00:02:00.000001Z'],
            ['items.0.received_at', '2026-12-18T00:02:00.000001Z'],
            ['items.0.received_at', '2026-12-18T00:01:29.999999Z'],
            ['items.0.terminate_cause', 'unvalidated-private-cause'],
            ['polls.0.username', 'synthetic-private-username'],
            ['polls.0.state', 'offline'],
            ['polls.0.reason', 'raw-private-error'],
            ['polls.0.reported_rows', -1],
            ['polls.0.reported_rows', 10001],
            ['polls.0.observed_at', '2026-12-18T00:02:00.000001Z'],
        ];
        foreach ($changes as [$path, $value]) {
            $data = $this->topologyReply($request);
            data_set($data, $path, $value);
            $this->withBridge($this->responseFixture($data), fn () => $this->assertRequestUnavailable($request, $path));
        }
        foreach (['as_of', 'polls', 'items'] as $missing) {
            $data = $this->topologyReply($request);
            unset($data[$missing]);
            $this->withBridge($this->responseFixture($data), fn () => $this->assertRequestUnavailable($request, 'missing '.$missing));
        }
    }

    public function test_topology_batch_cannot_promote_routeros_to_a_reported_session_end(): void
    {
        $request = $this->topologyRequest();
        $request['source'] = 'routeros';
        $data = $this->topologyReply($request);
        $data['items'][0]['signal'] = $data['items'][0]['reason'] = 'session_end_reported';
        $data['items'][0]['quality'] = 'reported';
        $data['items'][0]['terminate_cause'] = 'lost-carrier';
        $this->withBridge($this->responseFixture($data), fn () => $this->assertRequestUnavailable($request));
    }

    public function test_topology_and_legacy_process_input_limits_remain_bounded(): void
    {
        $tooMany = $this->topologyRequest(257);
        $this->withBridge($this->responseFixture($this->topologyReply($tooMany)), fn () => $this->assertRequestUnavailable($tooMany));
        $tooLarge = $this->topologyRequest(256);
        foreach ($tooLarge['bindings'] as &$binding) {
            $binding['username'] = str_repeat('x', 512);
        }
        unset($binding);
        $this->assertGreaterThan(128 * 1024, strlen(json_encode($tooLarge, JSON_THROW_ON_ERROR)));
        $this->withBridge($this->responseFixture($this->topologyReply($tooLarge)), fn () => $this->assertRequestUnavailable($tooLarge));
        $legacy = [...$this->request('traffic'), 'username' => str_repeat('x', 9000)];
        $this->withBridge($this->responseFixture(['buckets' => [], 'interval_seconds' => 300]), fn () => $this->assertRequestUnavailable($legacy));
    }

    private function topologyRequest(int $count = 2): array
    {
        $bindings = [];
        for ($i = 1; $i <= $count; $i++) {
            $bindings[] = ['ref' => sprintf('00000000-0000-4000-8000-%012d', 900 + $i),
                'nas_id' => '00000000-0000-4000-8000-000000000815', 'username' => 'synthetic-topology-service-'.$i,
                'ownership_start' => '2026-12-18T00:00:00.000000Z', 'evidence_start' => '2026-12-18T00:00:20.000000Z'];
        }

        return ['operation' => 'topology', 'organization_id' => 815, 'source' => 'radius',
            'as_of' => '2026-12-18T00:02:00.000000Z', 'bindings' => $bindings];
    }

    private function topologyReply(array $request): array
    {
        $polls = [];
        foreach (array_count_values(array_column($request['bindings'], 'nas_id')) as $nas => $count) {
            $polls[] = ['nas_id' => $nas, 'state' => 'complete', 'reason' => '',
                'freshness' => 'fresh', 'observation_status' => 'observed',
                'observed_at' => '2026-12-18T00:01:59.000000Z', 'received_at' => '2026-12-18T00:01:59.000000Z', 'reported_rows' => $count];
        }

        return ['as_of' => $request['as_of'], 'polls' => $polls, 'items' => array_map(fn (array $binding): array => [
            'ref' => $binding['ref'], 'signal' => 'session_observed', 'quality' => 'observed', 'reason' => 'session_observed', 'freshness' => 'fresh',
            'observed_at' => '2026-12-18T00:01:30.000000Z', 'received_at' => '2026-12-18T00:01:31.000000Z',
            'evidence_id' => hash('sha256', $binding['ref']), 'terminate_cause' => null,
        ], $request['bindings'])];
    }

    private function assertRequestUnavailable(array $request, string $case = ''): void
    {
        try {
            (new NocClient)->query($request);
            $this->fail('Malformed or failed batch must not return data: '.$case);
        } catch (RuntimeException $exception) {
            $this->assertSame('NOC query unavailable.', $exception->getMessage(), $case);
            $this->assertNull($exception->getPrevious());
        }
    }

    private function assertUnavailable(string $operation = 'health'): void
    {
        try {
            (new NocClient)->query($this->request($operation));
            $this->fail('Malformed or failed bridge execution must not return data.');
        } catch (RuntimeException $e) {
            $this->assertSame('NOC query unavailable.', $e->getMessage());
            $this->assertNull($e->getPrevious(), 'Do not retain a child exception carrying runtime details.');
        }
    }

    private function missingHealth(): array
    {
        return [
            'state' => 'missing', 'reason' => '', 'freshness' => 'missing', 'observation_status' => 'unknown',
            'observed_at' => null, 'received_at' => null, 'reported_rows' => null,
        ];
    }

    private function request(string $operation = 'health'): array
    {
        return [
            'operation' => $operation, 'organization_id' => 815,
            'nas_id' => '00000000-0000-4000-8000-000000000815', 'source' => 'radius',
        ];
    }

    private function responseFixture(array $data): string
    {
        return 'echo '.var_export(json_encode(['data' => $data], JSON_THROW_ON_ERROR), true).';';
    }

    private function withBridge(string $body, callable $assert): void
    {
        $directory = sys_get_temp_dir().'/madn-noc-boundary-'.bin2hex(random_bytes(8));
        $binary = $directory.'/noc bridge;fixture';
        $previous = config('noc');
        $this->assertTrue(mkdir($directory, 0700));
        try {
            $this->assertNotFalse(file_put_contents($binary, '#!'.PHP_BINARY."\n<?php\n".$body."\n"));
            $this->assertTrue(chmod($binary, 0700));
            config(['noc' => [
                'enabled' => true, 'binary' => $binary, 'dsn' => self::DSN,
                'identity_key' => base64_encode(str_repeat('k', 32)),
            ]]);
            $assert();
        } finally {
            config(['noc' => $previous]);
            if (is_file($binary)) {
                unlink($binary);
            }
            rmdir($directory);
        }
    }
}
