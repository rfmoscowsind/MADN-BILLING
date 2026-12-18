<?php

namespace Tests\Feature;

use App\Domain\Network\CpeSnapshot;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

final class CpeSnapshotTest extends TestCase
{
    private const NAS = '00000000-0000-4000-8000-000000000815';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(extension_loaded('curl'), 'CPE transport requires the real cURL extension, including during fixture tests.');
        $this->travelTo(CarbonImmutable::parse('2026-12-18T00:00:00Z'));
        Http::preventStrayRequests();
        config([
            'network.enabled' => false,
            'network.discovery_enabled' => false,
            'network.organization_id' => 815,
            'network.acs' => ['url' => 'https://acs.qa.test', 'username' => 'qa-reader', 'password' => 'synthetic-private-password'],
            'cpe.enabled' => true,
            'cpe.freshness_seconds' => 900,
            'cpe.profiles' => [self::NAS => ['wan_scope' => 'single_pppoe', 'paths' => $this->paths()]],
        ]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_exact_bound_device_get_is_projected_read_only_and_redacted_with_dynamic_ip(): void
    {
        $captured = null;
        Http::fake(function (Request $request, array $options) use (&$captured) {
            $captured = [$request, $options];

            return Http::response([$this->row()]);
        });
        $result = (new CpeSnapshot)->read(815, $this->binding());
        $this->assertSame('observed', $result['state']);
        $this->assertSame('matched', $result['correlation']);
        $this->assertSame('fresh', $result['freshness']);
        $this->assertSame('genieacs_cache', $result['source']);
        $this->assertSame(now()->toISOString(), $result['read_at']);
        $this->assertSame('QA Model', $result['fields']['model']['value']);
        $this->assertSame(3600, $result['fields']['uptime_seconds']['value']);
        $this->assertSame('routed_pppoe', $result['fields']['wan_mode']['value']);
        $this->assertSame('connected', $result['fields']['wan_status']['value']);
        $this->assertSame(now()->subSeconds(30)->toISOString(), $result['fields']['model']['observed_at']);
        $encoded = json_encode($result, JSON_THROW_ON_ERROR);
        foreach (['qa%2DDevice', 'QA-SERIAL-PRIVATE', 'qa-identity-private', '192.0.2.', 'synthetic-private-password', 'never-project-password'] as $private) {
            $this->assertStringNotContainsString($private, $encoded);
        }
        [$request, $options] = $captured;
        $this->assertSame('GET', $request->method());
        $this->assertSame('/devices', parse_url($request->url(), PHP_URL_PATH));
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['_id' => 'qa%2DDevice'], json_decode($query['query'], true, 16, JSON_THROW_ON_ERROR));
        $this->assertSame('2', $query['limit']);
        $this->assertCount(18, explode(',', $query['projection']));
        $this->assertStringContainsString('Device.Info.Serial._value', $query['projection']);
        $this->assertStringContainsString('Device.WAN.Username._timestamp', $query['projection']);
        $this->assertStringNotContainsString('Password', $query['projection']);
        $this->assertStringNotContainsString('IPAddress', $query['projection']);
        $this->assertTrue($options['verify']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertFalse($options['decode_content']);
        $this->assertFalse($options['stream']);
        $this->assertSame(2, $options['connect_timeout']);
        $this->assertSame(5, $options['timeout']);
        $this->assertArrayNotHasKey('read_timeout', $options);
        Http::assertSentCount(1);
    }

    public static function invalidConfigurations(): array
    {
        return array_map(fn (string $case): array => [$case], [
            'disabled', 'wrong_config_org', 'wrong_binding_org', 'released', 'missing_release_marker',
            'wrong_nas_profile', 'invalid_nas', 'missing_identity', 'http', 'credentials_in_url',
            'url_path', 'url_query', 'url_fragment', 'bad_ca', 'missing_auth_password',
            'missing_wan_scope', 'guessed_wan_scope', 'missing_serial_path', 'duplicate_identity_path',
            'wildcard_path', 'secret_path', 'unknown_field', 'invalid_ttl',
        ]);
    }

    #[DataProvider('invalidConfigurations')]
    public function test_invalid_config_or_inactive_scope_never_contacts_acs(string $case): void
    {
        $binding = $this->binding();
        $profile = config('cpe.profiles')[self::NAS];
        switch ($case) {
            case 'disabled': config(['cpe.enabled' => false]);
                break;
            case 'wrong_config_org': config(['network.organization_id' => 999]);
                break;
            case 'wrong_binding_org': $binding->organization_id = 999;
                break;
            case 'released': $binding->released_at = now()->toISOString();
                break;
            case 'missing_release_marker': unset($binding->released_at);
                break;
            case 'wrong_nas_profile': $binding->nas_id = '00000000-0000-4000-8000-000000000999';
                break;
            case 'invalid_nas': $binding->nas_id = 'arbitrary';
                break;
            case 'missing_identity': $binding->acs_device_id = '';
                break;
            case 'http': config(['network.acs.url' => 'http://acs.qa.test']);
                break;
            case 'credentials_in_url': config(['network.acs.url' => 'https://user:password@acs.qa.test']);
                break;
            case 'url_path': config(['network.acs.url' => 'https://acs.qa.test/tasks']);
                break;
            case 'url_query': config(['network.acs.url' => 'https://acs.qa.test?query=x']);
                break;
            case 'url_fragment': config(['network.acs.url' => 'https://acs.qa.test#devices']);
                break;
            case 'bad_ca': config(['network.acs.ca_file' => '/nonexistent/qa-cpe-certificate.pem']);
                break;
            case 'missing_auth_password': config(['network.acs' => ['url' => 'https://acs.qa.test', 'username' => 'qa-reader']]);
                break;
            case 'missing_wan_scope': unset($profile['wan_scope']);
                break;
            case 'guessed_wan_scope': $profile['wan_scope'] = 'first_available';
                break;
            case 'missing_serial_path': unset($profile['paths']['serial']);
                break;
            case 'duplicate_identity_path': $profile['paths']['username'] = $profile['paths']['serial'];
                break;
            case 'wildcard_path': $profile['paths']['username'] = 'Device.WAN.*.Username';
                break;
            case 'secret_path': $profile['paths']['model'] = 'Device.WAN.Password';
                break;
            case 'unknown_field': $profile['paths']['raw'] = 'Device.Info';
                break;
            case 'invalid_ttl': config(['cpe.freshness_seconds' => 86400]);
                break;
        }
        config(['cpe.profiles' => [self::NAS => $profile]]);
        Http::fake(fn () => Http::response([$this->row()]));
        $this->assertUnavailable(fn () => (new CpeSnapshot)->read(815, $binding));
        Http::assertNothingSent();
    }

    public static function snapshotQualityCases(): array
    {
        return [
            ['stale_inform', 'stale', 'unknown', 'model', 'unverified', null],
            ['missing_inform', 'unknown', 'unknown', 'model', 'unverified', null],
            ['relative_inform', 'unknown', 'unknown', 'model', 'unverified', null],
            ['future_inform', 'unknown', 'unknown', 'model', 'unverified', null],
            ['invalid_calendar', 'unknown', 'unknown', 'model', 'unverified', null],
            ['stale_serial', 'unknown', 'unknown', 'model', 'unverified', null],
            ['future_username', 'unknown', 'unknown', 'model', 'unverified', null],
            ['serial_mismatch', 'identity_mismatch', 'mismatch', 'model', 'unverified', null],
            ['username_mismatch', 'identity_mismatch', 'mismatch', 'model', 'unverified', null],
            ['stale_model', 'observed', 'matched', 'model', 'stale', null],
            ['relative_model', 'observed', 'matched', 'model', 'invalid', null],
            ['future_model', 'observed', 'matched', 'model', 'invalid', null],
            ['missing_model', 'observed', 'matched', 'model', 'missing', null],
            ['invalid_model', 'observed', 'matched', 'model', 'invalid', null],
            ['zero_uptime', 'observed', 'matched', 'uptime_seconds', 'fresh', 0],
            ['max_uptime', 'observed', 'matched', 'uptime_seconds', 'fresh', 4294967295],
            ['negative_uptime', 'observed', 'matched', 'uptime_seconds', 'invalid', null],
            ['excess_uptime', 'observed', 'matched', 'uptime_seconds', 'invalid', null],
            ['fractional_uptime', 'observed', 'matched', 'uptime_seconds', 'invalid', null],
            ['bridge_mode', 'observed', 'matched', 'wan_status', 'unsupported', null],
            ['unknown_mode', 'observed', 'matched', 'wan_mode', 'unsupported', null],
            ['stale_mode', 'observed', 'matched', 'wan_status', 'unverified', null],
            ['stale_status', 'observed', 'matched', 'wan_status', 'stale', null],
            ['unknown_status', 'observed', 'matched', 'wan_status', 'unsupported', null],
        ];
    }

    #[DataProvider('snapshotQualityCases')]
    public function test_snapshot_freshness_identity_and_capabilities_are_explicit(
        string $case, string $state, string $correlation, string $field, string $quality, mixed $value,
    ): void {
        $row = $this->row();
        switch ($case) {
            case 'stale_inform': $row['_lastInform'] = now()->subMinutes(16)->toISOString();
                break;
            case 'missing_inform': unset($row['_lastInform']);
                break;
            case 'relative_inform': $row['_lastInform'] = 'now';
                break;
            case 'future_inform': $row['_lastInform'] = now()->addSecond()->toISOString();
                break;
            case 'invalid_calendar': $row['_lastInform'] = '2026-02-30T00:00:00Z';
                break;
            case 'stale_serial': $row['Device']['Info']['Serial']['_timestamp'] = now()->subMinutes(16)->toISOString();
                break;
            case 'future_username': $row['Device']['WAN']['Username']['_timestamp'] = now()->addSecond()->toISOString();
                break;
            case 'serial_mismatch': $row['Device']['Info']['Serial']['_value'] = 'QA-OTHER-SERIAL';
                break;
            case 'username_mismatch': $row['Device']['WAN']['Username']['_value'] = 'qa-other-private';
                break;
            case 'stale_model': $row['Device']['Info']['Model']['_timestamp'] = now()->subMinutes(16)->toISOString();
                break;
            case 'relative_model': $row['Device']['Info']['Model']['_timestamp'] = 'today';
                break;
            case 'future_model': $row['Device']['Info']['Model']['_timestamp'] = now()->addSecond()->toISOString();
                break;
            case 'missing_model': unset($row['Device']['Info']['Model']);
                break;
            case 'invalid_model': $row['Device']['Info']['Model']['_value'] = ['unexpected' => true];
                break;
            case 'zero_uptime': $row['Device']['Info']['UpTime']['_value'] = 0;
                break;
            case 'max_uptime': $row['Device']['Info']['UpTime']['_value'] = 4294967295;
                break;
            case 'negative_uptime': $row['Device']['Info']['UpTime']['_value'] = -1;
                break;
            case 'excess_uptime': $row['Device']['Info']['UpTime']['_value'] = 4294967296;
                break;
            case 'fractional_uptime': $row['Device']['Info']['UpTime']['_value'] = 1.5;
                break;
            case 'bridge_mode': $row['Device']['WAN']['ConnectionType']['_value'] = 'PPPoE_Bridged';
                break;
            case 'unknown_mode': $row['Device']['WAN']['ConnectionType']['_value'] = 'vendor-unknown';
                break;
            case 'stale_mode': $row['Device']['WAN']['ConnectionType']['_timestamp'] = now()->subMinutes(16)->toISOString();
                break;
            case 'stale_status': $row['Device']['WAN']['ConnectionStatus']['_timestamp'] = now()->subMinutes(16)->toISOString();
                break;
            case 'unknown_status': $row['Device']['WAN']['ConnectionStatus']['_value'] = 'Up';
                break;
        }
        Http::fake(fn () => Http::response([$row]));
        $result = (new CpeSnapshot)->read(815, $this->binding());
        $this->assertSame($state, $result['state']);
        $this->assertSame($correlation, $result['correlation']);
        $this->assertSame($quality, $result['fields'][$field]['quality']);
        $this->assertSame($value, $result['fields'][$field]['value']);
        if ($correlation !== 'matched') {
            foreach ($result['fields'] as $entry) {
                $this->assertNull($entry['value']);
            }
        }
        if ($quality === 'stale') {
            $this->assertSame(now()->subMinutes(16)->toISOString(), $result['fields'][$field]['observed_at']);
        }
        Http::assertSentCount(1);
    }

    public function test_unsupported_wan_profile_is_not_guessed_and_optional_fields_are_capabilities(): void
    {
        $profile = ['wan_scope' => 'unsupported', 'paths' => $this->paths()];
        unset($profile['paths']['firmware']);
        config(['cpe.profiles' => [self::NAS => $profile]]);
        $projection = null;
        Http::fake(function (Request $request) use (&$projection) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $projection = $query['projection'];

            return Http::response([$this->row()]);
        });
        $result = (new CpeSnapshot)->read(815, $this->binding());
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('matched', $result['correlation']);
        $this->assertSame('QA Model', $result['fields']['model']['value']);
        foreach (['firmware', 'wan_mode', 'wan_status'] as $name) {
            $this->assertNull($result['fields'][$name]['value']);
            $this->assertSame('unsupported', $result['fields'][$name]['quality']);
        }
        $this->assertStringNotContainsString('Device.WAN.Connection', $projection);
        $this->assertStringNotContainsString('Device.Info.Firmware', $projection);
    }

    public function test_missing_bound_device_is_unknown_without_fabricated_offline(): void
    {
        Http::fake(fn () => Http::response([]));
        $result = (new CpeSnapshot)->read(815, $this->binding());
        $this->assertSame('missing', $result['state']);
        $this->assertSame('unknown', $result['freshness']);
        $this->assertNull($result['last_inform_at']);
        $this->assertSame('missing', $result['fields']['wan_status']['quality']);
        foreach ($result['fields'] as $entry) {
            $this->assertNull($entry['value']);
        }
    }

    public static function badResponses(): array
    {
        return [['redirect'], ['error'], ['unexpected_success'], ['malformed'], ['object'], ['empty_object'], ['numeric_object'], ['duplicate'], ['wrong_id'], ['compressed'], ['connection']];
    }

    #[DataProvider('badResponses')]
    public function test_bad_nbi_responses_fail_without_private_errors_or_redirects(string $case): void
    {
        Http::fake(function (Request $request, array $options) use ($case) {
            if ($case === 'connection') {
                throw new ConnectionException('private-origin and credential must not escape');
            }

            return match ($case) {
                'redirect' => Http::response('', 302, ['Location' => 'https://unrelated.qa.test/']),
                'error' => Http::response(['private' => 'upstream diagnostic'], 500),
                'unexpected_success' => Http::response([$this->row()], 202),
                'malformed' => Http::response('{invalid', 200),
                'object' => Http::response(['unexpected' => 'object']),
                'empty_object' => Http::response('{}', 200),
                'numeric_object' => Http::response('{"0":'.json_encode($this->row(), JSON_THROW_ON_ERROR).'}', 200),
                'duplicate' => Http::response([$this->row(), $this->row()]),
                'wrong_id' => Http::response([['_id' => 'different-device', ...array_diff_key($this->row(), ['_id' => true])]]),
                'compressed' => Http::response('compressed bytes', 200, ['Content-Encoding' => 'gzip']),
            };
        });
        $this->assertUnavailable(fn () => (new CpeSnapshot)->read(815, $this->binding()));
        if ($case !== 'connection') {
            Http::assertSentCount(1);
        }
    }

    public function test_chunked_body_is_bounded_even_without_content_length(): void
    {
        $produced = 0;
        $stream = new PumpStream(function (int $length) use (&$produced): string {
            $produced += $length;

            return str_repeat('x', $length);
        });
        Http::fake(fn () => Http::response($stream, 200, ['Content-Type' => 'application/json']));
        $this->assertUnavailable(fn () => (new CpeSnapshot)->read(815, $this->binding()));
        $this->assertSame(CpeSnapshot::MAX_BODY_BYTES + 1, $produced);
        Http::assertSentCount(1);
    }

    public function test_transfer_sink_accepts_the_exact_limit_and_rejects_another_byte_before_writing_it(): void
    {
        // Exercise the same writer cURL receives. HTTP fakes only validate the
        // post-transfer decoder; they cannot prove a real network deadline.
        $sink = (new ReflectionMethod(CpeSnapshot::class, 'boundedSink'))->invoke(null);
        try {
            for ($i = 0; $i < CpeSnapshot::MAX_BODY_BYTES / 8192; $i++) {
                $this->assertSame(8192, $sink->write(str_repeat('x', 8192)));
            }
            $this->assertSame(CpeSnapshot::MAX_BODY_BYTES, $sink->getSize());
            $this->assertUnavailable(fn () => $sink->write('x'));
            $this->assertSame(CpeSnapshot::MAX_BODY_BYTES, $sink->getSize());
            $sink->rewind();
            $this->assertSame(str_repeat('x', CpeSnapshot::MAX_BODY_BYTES), $sink->getContents());
            // Rewinding the sink cannot reset the transfer-byte budget.
            $sink->rewind();
            $this->assertUnavailable(fn () => $sink->write('x'));
        } finally {
            $sink->close();
        }
    }

    private function assertUnavailable(callable $read): void
    {
        try {
            $read();
            $this->fail('Unavailable CPE read unexpectedly succeeded.');
        } catch (RuntimeException $e) {
            $this->assertSame('CPE snapshot unavailable', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_mixed_nas_profiles_select_only_the_bound_wan_on_each_device(): void
    {
        $bindings = [];
        $rows = [];
        foreach ([['4.1', 'QA Model A'], ['2.1', 'QA Model B'], ['1.2', 'QA Model C']] as $i => [$wan, $model]) {
            $binding = $this->binding();
            $binding->id = sprintf('00000000-0000-4000-8000-000000000%03d', $i + 816);
            $binding->acs_device_id = 'qa-device-'.$i;
            $binding->serial = 'qa-serial-'.$i;
            $binding->pppoe_username = 'qa-user-'.$i;
            $path = 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.'.str_replace('.', '.WANPPPConnection.', $wan);
            $paths = $this->paths();
            foreach (['username' => 'Username', 'wan_mode' => 'ConnectionType', 'wan_status' => 'ConnectionStatus'] as $field => $leaf) {
                $paths[$field] = $path.'.'.$leaf;
            }
            $bindings[$binding->id] = ['wan_scope' => 'single_pppoe', 'expected_model' => $model, 'expected_firmware' => 'qa-1.0', 'paths' => $paths];
            $row = $this->row();
            $row['_id'] = $binding->acs_device_id;
            $row['Device']['Info']['Serial']['_value'] = $binding->serial;
            $row['Device']['Info']['Model']['_value'] = $model;
            $param = fn ($value) => ['_value' => $value, '_timestamp' => now()->subSeconds(30)->toISOString()];
            data_set($row, $path.'.Username', $param($binding->pppoe_username));
            data_set($row, $path.'.ConnectionType', $param('IP_Routed'));
            data_set($row, $path.'.ConnectionStatus', $param('Connected'));
            // A different PPP instance may share a username, but its status is not this binding's evidence.
            $decoy = 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.9.WANPPPConnection.9';
            data_set($row, $decoy.'.Username', $param($binding->pppoe_username));
            data_set($row, $decoy.'.ConnectionType', $param('IP_Routed'));
            data_set($row, $decoy.'.ConnectionStatus', $param('Disconnected'));
            $rows[] = [$binding, $row, $path];
        }
        config(['cpe.profiles' => [self::NAS => ['bindings' => $bindings]]]);
        Http::fake(function (Request $request) use ($rows) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $id = json_decode($query['query'], true)['_id'];
            foreach ($rows as [$binding, $row, $path]) {
                if ($id !== $binding->acs_device_id) {
                    continue;
                }
                $this->assertSame('GET', $request->method());
                $this->assertStringContainsString($path.'.Username._value', $query['projection']);
                $this->assertStringContainsString($path.'.ConnectionStatus._timestamp', $query['projection']);
                $this->assertStringNotContainsString('Device.WAN.Username', $query['projection']);
                $this->assertStringNotContainsString('WANConnectionDevice.9.', $query['projection']);
                $this->assertCount(18, explode(',', $query['projection']));

                return Http::response([$row]);
            }

            $this->fail('Unexpected ACS device');
        });
        foreach ($rows as [$binding, $row, $path]) {
            $result = (new CpeSnapshot)->read(815, $binding);
            $this->assertSame('matched', $result['correlation']);
            $this->assertSame('connected', $result['fields']['wan_status']['value']);
            $this->assertStringNotContainsString($binding->serial, json_encode($result, JSON_THROW_ON_ERROR));
        }
    }

    public static function scopedProfileCases(): array
    {
        return array_map(fn ($case) => [$case], [
            'missing_binding', 'rebound', 'mixed_legacy', 'missing_firmware', 'cross_wan',
            'model_mismatch', 'firmware_mismatch', 'stale_model', 'stale_firmware', 'missing_model', 'stale_selected_username',
        ]);
    }

    #[DataProvider('scopedProfileCases')]
    public function test_binding_profiles_fail_closed_without_guessing(string $case): void
    {
        $binding = $this->binding();
        $binding->id = '00000000-0000-4000-8000-000000000816';
        $profile = ['wan_scope' => 'single_pppoe', 'paths' => $this->paths(), 'expected_model' => 'QA Model', 'expected_firmware' => 'qa-1.0'];
        $row = $this->row();
        $profiles = ['bindings' => [$binding->id => $profile]];
        $blocked = true;
        switch ($case) {
            case 'missing_binding': unset($binding->id);
                break;
            case 'rebound': $binding->id = '00000000-0000-4000-8000-000000000999';
                break;
            case 'mixed_legacy': $profiles['wan_scope'] = 'single_pppoe';
                break;
            case 'missing_firmware': unset($profiles['bindings'][$binding->id]['expected_firmware']);
                break;
            case 'cross_wan': $profiles['bindings'][$binding->id]['paths']['wan_status'] = 'Device.OtherWAN.ConnectionStatus';
                break;
            default:
                $blocked = false;
                match ($case) {
                    'model_mismatch' => $row['Device']['Info']['Model']['_value'] = 'QA Other',
                    'firmware_mismatch' => $row['Device']['Info']['Firmware']['_value'] = 'qa-2.0',
                    'stale_model' => $row['Device']['Info']['Model']['_timestamp'] = now()->subSeconds(901)->toISOString(),
                    'stale_firmware' => $row['Device']['Info']['Firmware']['_timestamp'] = now()->subSeconds(901)->toISOString(),
                    'missing_model' => $row['Device']['Info']['Model'] = null,
                    'stale_selected_username' => $row['Device']['WAN']['Username']['_timestamp'] = now()->subSeconds(901)->toISOString(),
                };
        }
        config(['cpe.profiles' => [self::NAS => $profiles]]);
        Http::fake(fn () => Http::response([$row]));
        if ($blocked) {
            $this->assertUnavailable(fn () => (new CpeSnapshot)->read(815, $binding));
            Http::assertNothingSent();

            return;
        }
        $result = (new CpeSnapshot)->read(815, $binding);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('unknown', $result['correlation']);
        foreach ($result['fields'] as $field) {
            $this->assertNull($field['value']);
        }
        Http::assertSentCount(1);
    }

    private function binding(): object
    {
        return (object) ['organization_id' => 815, 'nas_id' => self::NAS, 'acs_device_id' => 'qa%2DDevice',
            'serial' => 'QA-SERIAL-PRIVATE', 'pppoe_username' => 'qa-identity-private', 'released_at' => null,
            'observed_ip' => '192.0.2.10'];
    }

    private function paths(): array
    {
        return ['serial' => 'Device.Info.Serial', 'username' => 'Device.WAN.Username',
            'manufacturer' => 'Device.Info.Manufacturer', 'model' => 'Device.Info.Model',
            'firmware' => 'Device.Info.Firmware', 'uptime_seconds' => 'Device.Info.UpTime',
            'wan_mode' => 'Device.WAN.ConnectionType', 'wan_status' => 'Device.WAN.ConnectionStatus'];
    }

    private function row(): array
    {
        $param = fn (mixed $value): array => ['_value' => $value, '_timestamp' => now()->subSeconds(30)->toISOString()];

        return ['_id' => 'qa%2DDevice', '_lastInform' => now()->subSeconds(20)->toISOString(), 'Device' => [
            'Info' => ['Serial' => $param('QA-SERIAL-PRIVATE'), 'Manufacturer' => $param('QA Manufacturer'),
                'Model' => $param('QA Model'), 'Firmware' => $param('qa-1.0'), 'UpTime' => $param(3600)],
            'WAN' => ['Username' => $param('qa-identity-private'), 'ConnectionType' => $param('IP_Routed'),
                'ConnectionStatus' => $param('Connected'), 'IPAddress' => $param('192.0.2.20'),
                'Password' => $param('never-project-password')],
        ]];
    }
}
