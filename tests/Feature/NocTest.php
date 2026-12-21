<?php

namespace Tests\Feature;

use App\Domain\Network\NocClient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class NocTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_noc_requires_session_permissions_and_each_object_scope(): void
    {
        $this->getJson('/api/v1/organizations/1/noc/nas')->assertUnauthorized();
        $f = $this->fixture();
        $this->getJson($f['base'].'/nas')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $f['nas'])->assertJsonMissingPath('data.data.0.auth_authority');
        $this->getJson($f['path'].'/bindings')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $f['binding'])->assertJsonMissingPath('data.data.0.pppoe_username')
            ->assertJsonMissingPath('data.data.0.observed_ip')->assertJsonMissingPath('data.data.0.serial');
        $this->getJson($f['path'].'/bindings?q=%25')->assertOk()->assertJsonCount(0, 'data.data');
        $foreign = $this->fixture();
        $this->getJson($f['base'].'/nas')->assertNotFound();
        $this->getJson($foreign['base'].'/nas/'.$f['nas'].'/health?source=radius')->assertNotFound();
        $this->getJson($foreign['path'].'/bindings/'.$f['binding'].'/traffic?'.$this->window())->assertNotFound();
        $this->signIn($f['user']);
        $this->getJson($f['path'].'/bindings/'.$foreign['binding'].'/traffic?'.$this->window())->assertNotFound();
        $reader = $this->user();
        $role = DB::table('organization_roles')->insertGetId([
            'organization_id' => $f['org'], 'name' => 'NOC reader', 'permissions' => json_encode(['network.read']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $membership = DB::table('organization_memberships')->insertGetId(['organization_id' => $f['org'], 'user_id' => $reader->id, 'is_owner' => false]);
        DB::table('membership_roles')->insert(['organization_id' => $f['org'], 'membership_id' => $membership, 'role_id' => $role]);
        $this->signIn($reader);
        $this->getJson($f['base'].'/nas')->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read', 'telemetry.read'])]);
        $this->getJson($f['base'].'/nas')->assertOk();
        $this->getJson($f['path'].'/bindings')->assertForbidden();
        $this->getJson($f['service'].'/traffic?'.$this->window())->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read', 'telemetry.read', 'subscriptions.read'])]);
        $this->getJson($f['path'].'/bindings')->assertOk();
    }

    public function test_traffic_uses_current_confirmed_binding_and_clamps_ownership(): void
    {
        $f = $this->fixture();
        $ownership = CarbonImmutable::now('UTC')->subHours(2)->startOfSecond();
        DB::table('observed_network_bindings')->where('id', $f['binding'])->update([
            'created_at' => $ownership, 'observed_at' => now()->subMinute(),
        ]);
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->withArgs(function (array $input) use ($f, $ownership): bool {
            $this->assertSame($f['org'], $input['organization_id']);
            $this->assertSame($f['nas'], $input['nas_id']);
            $this->assertSame($f['username'], $input['username']);
            $this->assertSame($ownership->toISOString(), $input['ownership_start']);
            $this->assertSame($input['ownership_start'], $input['from']);
            $this->assertArrayNotHasKey('subscriber_key', $input);

            return $input['operation'] === 'traffic' && $input['source'] === 'radius';
        })->andReturn(['buckets' => [], 'interval_seconds' => 300]);
        $this->app->instance(NocClient::class, $client);
        $this->getJson($f['service'].'/traffic?'.$this->window())->assertOk()->assertJsonCount(0, 'data.buckets')
            ->assertJsonPath('data.ownership_start', $ownership->toISOString());
        DB::table('observed_network_bindings')->where('id', $f['binding'])->update(['released_at' => now()]);
        $this->getJson($f['service'].'/traffic?'.$this->window())->assertNotFound();
        $this->getJson($f['path'].'/bindings')->assertOk()->assertJsonCount(0, 'data.data');
        DB::table('observed_network_bindings')->where('id', $f['binding'])->update(['released_at' => null]);
        DB::table('subscriptions')->where('id', $f['subscription'])->update(['status' => 'cancelled']);
        $this->getJson($f['service'].'/traffic?'.$this->window())->assertNotFound();
    }

    public function test_window_validation_blocks_untrusted_identity_source_and_invalid_dates(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(NocClient::class);
        $client->shouldNotReceive('query');
        $this->app->instance(NocClient::class, $client);
        foreach (['username=other', 'subscriber_key='.str_repeat('a', 64), 'organization_id=2', 'dsn=ignored', 'limit=5'] as $extra) {
            $this->getJson($f['service'].'/traffic?'.$this->window().'&'.$extra)->assertUnprocessable();
        }
        foreach ([
            ['source' => 'combined'], ['from' => '2026-02-30T00:00:00Z'], ['from' => '2026-12-01 00:00:00'],
            ['from' => now()->subHours(26)->toISOString()], ['until' => now()->addMinute()->toISOString()],
            ['until' => now()->subHours(7)->toISOString()], ['from' => '2026-01-01T00:00:00.123456789Z'],
        ] as $override) {
            $this->getJson($f['service'].'/traffic?'.$this->window($override))->assertUnprocessable();
        }
        $this->getJson($f['service'].'/history?'.$this->window(['source' => 'routeros']))->assertUnprocessable();
        $this->getJson($f['service'].'/history?'.$this->window(['from' => now()->subDays(8)->toISOString()]))->assertUnprocessable();
        $this->getJson($f['service'].'/history?'.$this->window().'&limit=101')->assertUnprocessable();
        $this->getJson($f['service'].'/traffic?'.$this->window(['from' => now()->subHours(8)->toISOString(), 'until' => now()->subHours(7)->toISOString()]))->assertUnprocessable();
    }

    public function test_history_cursor_is_bound_to_window_binding_and_limit_and_freezes_clock_tolerance(): void
    {
        $f = $this->fixture();
        $requestedEnd = CarbonImmutable::now('UTC')->addSeconds(2);
        $query = $this->window(['until' => $requestedEnd->toISOString()]);
        $next = ['last_reported_stop' => now()->subMinutes(30)->toISOString(), 'record_key' => str_repeat('c', 64)];
        $firstEnd = null;
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->ordered()->withArgs(function (array $input) use (&$firstEnd, $requestedEnd): bool {
            $firstEnd = $input['until'];
            $this->assertLessThan($requestedEnd, CarbonImmutable::parse($firstEnd));

            return ! isset($input['cursor']) && $input['limit'] === 25;
        })->andReturn(['items' => [], 'next' => $next]);
        $client->shouldReceive('query')->once()->ordered()->withArgs(function (array $input) use (&$firstEnd, $next): bool {
            $this->assertSame($firstEnd, $input['until']);

            return $input['cursor'] === $next;
        })->andReturn(['items' => [], 'next' => null]);
        $this->app->instance(NocClient::class, $client);
        $cursor = $this->getJson($f['service'].'/history?'.$query)->assertOk()->json('data.next');
        $this->assertIsString($cursor);
        $this->assertStringNotContainsString($next['record_key'], $cursor);
        $this->getJson($f['service'].'/history?'.$query.'&cursor='.rawurlencode($cursor))->assertOk()->assertJsonPath('data.next', null);
        $this->getJson($f['service'].'/history?'.$query.'&limit=10&cursor='.rawurlencode($cursor))->assertUnprocessable();
        $this->getJson($f['service'].'/history?'.$query.'&cursor='.rawurlencode($cursor.'x'))->assertUnprocessable();
        $this->getJson($f['service'].'/history?'.$this->window().'&cursor='.rawurlencode($cursor))->assertUnprocessable();
        DB::table('observed_network_bindings')->where('id', $f['binding'])->update(['created_at' => now()->subHour()]);
        $this->getJson($f['service'].'/history?'.$query.'&cursor='.rawurlencode($cursor))->assertUnprocessable();
    }

    public function test_a_binding_release_during_the_query_discards_the_result(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->andReturnUsing(function () use ($f): array {
            DB::table('observed_network_bindings')->where('id', $f['binding'])->update(['released_at' => now()]);

            return ['buckets' => [], 'interval_seconds' => 300];
        });
        $this->app->instance(NocClient::class, $client);
        $this->getJson($f['service'].'/traffic?'.$this->window())->assertNotFound();
    }

    public function test_disabled_or_failed_bridge_returns_unavailable_without_internal_details(): void
    {
        $f = $this->fixture();
        config(['noc.enabled' => false]);
        $this->getJson($f['path'].'/health?source=radius')->assertStatus(503)
            ->assertJsonPath('error.message', 'Service unavailable.');
    }

    public function test_failed_bridge_does_not_expose_internal_details(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->andThrow(new RuntimeException('private dsn must never be returned'));
        $this->app->instance(NocClient::class, $client);
        $this->getJson($f['path'].'/health?source=radius')->assertStatus(503)
            ->assertDontSee('private dsn')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_authenticated_http_reads_real_go_bridge_and_postgresql_with_exact_bytes(): void
    {
        if (! getenv('MADN_NOC_TEST_READER_DSN') || ! is_executable((string) config('noc.binary'))) {
            $this->markTestSkipped('Isolated compiled NOC bridge and telemetry fixture are required.');
        }
        $f = $this->fixture();
        $host = DB::connection()->getConfig('host');
        $this->assertStringStartsWith('/', $host);
        $pdo = new \PDO('pgsql:host='.$host.';port='.DB::connection()->getConfig('port').';dbname=madn_telemetry_test', 'madnqa');
        $this->assertSame('madn_telemetry_test', $pdo->query('SELECT current_database()')->fetchColumn());
        $key = base64_decode(config('noc.identity_key'), true);
        $this->assertSame(32, strlen($key));
        $subscriber = hash_hmac('sha256', json_encode([(string) $f['org'], $f['nas'], 'radius', 'subscriber', $f['username']], JSON_THROW_ON_ERROR), $key);
        $sample = CarbonImmutable::now('UTC')->subMinutes(90)->startOfSecond();
        $insert = function (string $sql, array $values) use ($pdo): void {
            $pdo->prepare($sql)->execute($values);
        };
        try {
            foreach ([0, 60] as $seconds) {
                $at = $sample->addSeconds($seconds)->toISOString();
                $insert('INSERT INTO telemetry.polls (organization_id,nas_id,source,observed_at,state,reason,freshness_ms,max_gap_ms,payload_sha256,session_count) VALUES (?,?,\'radius\',?,\'complete\',\'\',90000,90000,?,1)', [$f['org'], $f['nas'], $at, str_repeat('a', 64)]);
                $insert('INSERT INTO telemetry.session_samples (organization_id,nas_id,source,observed_at,session_key,subscriber_key,uptime_seconds,download_bytes,upload_bytes,sampled_at,started_at) VALUES (?,?,\'radius\',?,?,?,?,?,?,?,?)', [
                    $f['org'], $f['nas'], $at, 'qa-session', $subscriber, 120 + $seconds,
                    $seconds === 0 ? '0' : '9007199254740993', $seconds === 0 ? '0' : '1024', $at, $sample->subMinutes(2)->toISOString(),
                ]);
            }
            $fresh = CarbonImmutable::now('UTC')->subSecond()->toISOString();
            $insert('INSERT INTO telemetry.polls (organization_id,nas_id,source,observed_at,state,reason,freshness_ms,max_gap_ms,payload_sha256,session_count) VALUES (?,?,\'radius\',?,\'complete\',\'\',90000,90000,?,0)', [$f['org'], $f['nas'], $fresh, str_repeat('b', 64)]);
            for ($i = 1; $i <= 3; $i++) {
                $start = $i === 1 ? $sample->subHours(5) : $sample;
                $stop = $sample->addMinutes(10 + $i);
                $insert('INSERT INTO telemetry.closed_session_evidence (organization_id,nas_id,record_key,session_key,subscriber_key,evidence_sha256,started_at,stopped_at,duration_seconds,download_bytes,upload_bytes,terminate_cause) VALUES (?,?,?,?,?,?,?,?,60,?,?,\'user-request\')', [
                    $f['org'], $f['nas'], str_pad(dechex($i), 64, '0', STR_PAD_LEFT), str_repeat('d', 64), $subscriber,
                    str_pad(dechex($i + 10), 64, '0', STR_PAD_LEFT), $start->toISOString(), $stop->toISOString(), '9007199254740993', '1024',
                ]);
            }
            $this->getJson($f['path'].'/health?source=radius')->assertOk()
                ->assertJsonPath('data.freshness', 'fresh')->assertJsonPath('data.observation_status', 'observed')
                ->assertJsonPath('data.reported_rows', 0)->assertJsonMissingPath('data.username');
            $this->getJson($f['path'].'/health?source=routeros')->assertOk()
                ->assertJsonPath('data.freshness', 'missing')->assertJsonPath('data.observation_status', 'unknown')
                ->assertJsonPath('data.reported_rows', null);
            $traffic = $this->getJson($f['service'].'/traffic?'.$this->window())->assertOk()->json('data.buckets');
            $valid = array_values(array_filter($traffic, fn ($row) => $row['valid_intervals'] > 0));
            $this->assertCount(1, $valid);
            $this->assertSame('9007199254740993', $valid[0]['download_bytes']);
            $this->assertSame('1024', $valid[0]['upload_bytes']);
            $this->getJson($f['service'].'/traffic?'.$this->window(['source' => 'routeros']))->assertOk()->assertJsonCount(0, 'data.buckets');
            $bucket = $sample->startOfMinute();
            $insert('INSERT INTO telemetry.traffic_rollups
                (organization_id,nas_id,source,subscriber_key,resolution_seconds,bucket_utc,samples,valid_intervals,repeated,first,gap,reset,unknown,first_counter_at,last_counter_at,download_bytes,upload_bytes)
                VALUES (?,?,\'radius\',?,60,?,1,1,0,0,0,0,0,?,?,?,?)', [
                $f['org'], $f['nas'], $subscriber, $bucket->toISOString(), $bucket->toISOString(),
                $bucket->addSeconds(30)->toISOString(), '9007199254740993', '1024',
            ]);
            $rollupWindow = $this->window(['from' => $bucket->subMinute()->toISOString(),
                'until' => $bucket->addMinutes(2)->toISOString(), 'resolution_seconds' => 60]);
            $this->getJson($f['service'].'/traffic/rollups?'.$rollupWindow)->assertOk()->assertJsonCount(1, 'data.buckets')
                ->assertJsonPath('data.interval_seconds', 60)->assertJsonPath('data.buckets.0.valid_intervals', 1)
                ->assertJsonPath('data.buckets.0.download_bytes', '9007199254740993')->assertJsonPath('data.buckets.0.upload_bytes', '1024');
            $query = $this->window().'&limit=1';
            $first = $this->getJson($f['service'].'/history?'.$query)->assertOk()->assertJsonCount(1, 'data.items')
                ->assertJsonPath('data.items.0.download_bytes', '9007199254740993')->json('data');
            $this->assertNotNull($first['next']);
            $this->getJson($f['service'].'/history?'.$query.'&cursor='.rawurlencode($first['next']))->assertOk()
                ->assertJsonCount(1, 'data.items')->assertJsonPath('data.next', null);
            DB::table('observed_network_bindings')->where('id', $f['binding'])->update(['released_at' => now()]);
            $this->getJson($f['service'].'/history?'.$query)->assertNotFound();
        } finally {
            foreach (['traffic_rollups', 'session_samples', 'polls', 'closed_session_evidence'] as $table) {
                $pdo->prepare('DELETE FROM telemetry.'.$table.' WHERE organization_id=?')->execute([$f['org']]);
            }
        }
    }

    private function window(array $overrides = []): string
    {
        return http_build_query([...['source' => 'radius', 'from' => now()->subHours(6)->toISOString(), 'until' => now()->subMinute()->toISOString()], ...$overrides]);
    }

    private function user(): User
    {
        $user = User::create(['name' => 'Synthetic NOC', 'phone' => '+62862'.random_int(10000000, 99999999), 'password' => Hash::make('synthetic-noc-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }

    private function fixture(): array
    {
        $user = $this->user();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic NOC', 'slug' => 'noc-'.Str::random(10)]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->signIn($user);
        $root = "/api/v1/organizations/$org";
        $customer = $this->postJson($root.'/customers', ['name' => 'Private fixture customer', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson("$root/customers/$customer/locations", ['label' => 'QA site', 'address' => 'Synthetic site'])->assertCreated()->json('data.id');
        $product = $this->postJson($root.'/products', [
            'code' => 'noc-qa', 'name' => 'Synthetic 10 Mbps', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true,
        ])->assertCreated()->json('data.id');
        $subscription = $this->postJson("$root/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $domain = $this->postJson($root.'/network/domains', ['name' => 'Synthetic domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson($root.'/network/nas', ['name' => 'Synthetic NAS', 'domain_id' => $domain, 'auth_authority' => 'radius'])->assertCreated()->json('data.id');
        $binding = (string) Str::uuid();
        $username = 'qa-'.Str::lower(Str::random(12));
        DB::table('observed_network_bindings')->insert([
            'id' => $binding, 'organization_id' => $org, 'subscription_id' => $subscription, 'nas_id' => $nas,
            'pppoe_username' => $username, 'serial' => 'QA-SERIAL', 'acs_device_id' => 'QA-DEVICE',
            'observed_ip' => '192.0.2.10', 'note' => 'Synthetic confirmed binding fixture', 'bound_by' => $user->id,
            'observed_at' => now()->subHours(4), 'created_at' => now()->subHours(4), 'updated_at' => now()->subHours(4),
        ]);
        $base = $root.'/noc';
        $path = $base.'/nas/'.$nas;
        $service = $path.'/bindings/'.$binding;

        return compact('user', 'org', 'nas', 'subscription', 'binding', 'username', 'base', 'path', 'service');
    }
}
