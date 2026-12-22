<?php

namespace Tests\Feature;

use App\Domain\Network\CpeSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class CpeApiTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame(getenv('PR8_TEST_DATABASE') ?: 'madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_cpe_requires_all_permissions_and_every_object_scope(): void
    {
        $f = null;
        // Same missing-device DTO as the real reader with no optional display paths.
        $missing = [
            'source' => 'genieacs_cache', 'state' => 'missing', 'read_at' => now('UTC')->toISOString(),
            'last_inform_at' => null, 'freshness' => 'unknown', 'correlation' => 'unknown',
            'fields' => array_fill_keys(['manufacturer', 'model', 'firmware', 'uptime_seconds', 'wan_mode', 'wan_status'], [
                'value' => null, 'observed_at' => null, 'quality' => 'unsupported',
            ]),
        ];
        $client = Mockery::mock(CpeSnapshot::class);
        $client->shouldReceive('read')->once()->withArgs(function (int $org, object $binding) use (&$f): bool {
            return $org === $f['org'] && $binding->id === $f['binding'] && $binding->acs_device_id === 'QA-DEVICE';
        })->andReturn($missing);
        $this->app->instance(CpeSnapshot::class, $client);
        $this->readCpe('/api/v1/organizations/1/noc/nas/'.Str::uuid().'/bindings/'.Str::uuid().'/cpe')->assertUnauthorized();
        $f = $this->fixture();
        $foreign = $this->fixture();
        $this->signIn($f['user']);
        $this->readCpe($foreign['service'].'/cpe')->assertNotFound();
        $this->readCpe($f['base'].'/nas/'.$foreign['nas'].'/bindings/'.$f['binding'].'/cpe')->assertNotFound();
        $this->readCpe($f['path'].'/bindings/'.$foreign['binding'].'/cpe')->assertNotFound();
        $member = $this->user();
        $role = DB::table('organization_roles')->insertGetId([
            'organization_id' => $f['org'], 'name' => 'CPE reader', 'permissions' => json_encode(['network.read']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $membership = DB::table('organization_memberships')->insertGetId(['organization_id' => $f['org'], 'user_id' => $member->id, 'is_owner' => false]);
        DB::table('membership_roles')->insert(['organization_id' => $f['org'], 'membership_id' => $membership, 'role_id' => $role]);
        $this->signIn($member);
        $this->readCpe($f['service'].'/cpe')->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read', 'telemetry.read'])]);
        $this->readCpe($f['service'].'/cpe')->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read', 'telemetry.read', 'subscriptions.read'])]);
        $this->readCpe($f['service'].'/cpe')->assertOk()->assertJsonPath('data.state', 'missing')
            ->assertJsonPath('data.read_at', $missing['read_at'])->assertJsonPath('data.last_inform_at', null)
            ->assertJsonPath('data.freshness', 'unknown')->assertJsonPath('data.correlation', 'unknown')
            ->assertJsonCount(6, 'data.fields')->assertJsonPath('data.fields.model.value', null)
            ->assertJsonPath('data.fields.model.quality', 'unsupported');
        Http::assertNothingSent();
    }

    public function test_raw_identity_queries_and_inactive_bindings_never_contact_acs(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(CpeSnapshot::class);
        $client->shouldNotReceive('read');
        $this->app->instance(CpeSnapshot::class, $client);
        foreach (['username=other', 'serial=other', 'acs_device_id=other', 'source=routeros', 'organization_id=99'] as $query) {
            $this->readCpe($f['service'].'/cpe?'.$query)->assertUnprocessable();
        }
        foreach (['{}', '[]', '{invalid', 'raw identity', ' '] as $body) {
            $this->call('GET', $f['service'].'/cpe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
                ->assertUnprocessable();
            $this->call('GET', $f['service'].'/cpe', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], $body)
                ->assertUnprocessable();
        }
        DB::table('observed_network_bindings')->where('id', $f['binding'])->update(['released_at' => now()]);
        $this->readCpe($f['service'].'/cpe')->assertNotFound();
        DB::table('observed_network_bindings')->where('id', $f['binding'])->update(['released_at' => null]);
        DB::table('subscriptions')->where('id', $f['subscription'])->update(['status' => 'cancelled']);
        $this->readCpe($f['service'].'/cpe')->assertNotFound();
        Http::assertNothingSent();
    }

    public static function bindingChanges(): array
    {
        return array_map(fn (string $column): array => [$column], ['released_at', 'serial', 'acs_device_id', 'pppoe_username', 'created_at']);
    }

    #[DataProvider('bindingChanges')]
    public function test_changed_binding_during_nbi_read_discards_previous_result(string $column): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(CpeSnapshot::class);
        $client->shouldReceive('read')->once()->andReturnUsing(function () use ($f, $column): array {
            DB::table('observed_network_bindings')->where('id', $f['binding'])->update([
                $column => in_array($column, ['released_at', 'created_at'], true) ? now() : 'replacement-value',
            ]);

            return ['state' => 'observed', 'must_not_escape' => 'previous-device-result'];
        });
        $this->app->instance(CpeSnapshot::class, $client);
        $this->readCpe($f['service'].'/cpe')->assertNotFound()->assertDontSee('previous-device-result');
    }

    public function test_acs_only_binding_is_visible_on_nas_scoped_cpe_route(): void
    {
        $f = $this->fixture();
        DB::table('observed_network_bindings')->where('id', $f['binding'])->update([
            'nas_id' => null, 'pppoe_source' => 'none', 'device_source' => 'acs',
            'pppoe_username' => null, 'observed_ip' => null, 'observed_at' => null,
        ]);
        config([
            'cpe.enabled' => true, 'cpe.freshness_seconds' => 900,
            'network.organization_id' => $f['org'], 'network.acs' => ['url' => 'https://acs.qa.test'],
            'cpe.profiles' => [$f['nas'] => ['wan_scope' => 'unsupported', 'paths' => [
                'serial' => 'Device.Info.Serial',
            ]]],
        ]);
        $stamp = now()->subSeconds(15)->toISOString();
        Http::fake(['https://acs.qa.test/*' => Http::response([[
            '_id' => 'QA-DEVICE', '_lastInform' => $stamp,
            'Device' => ['Info' => ['Serial' => ['_value' => 'QA-SERIAL', '_timestamp' => $stamp]]],
        ]])]);
        $this->readCpe($f['service'].'/cpe')->assertOk()
            ->assertJsonPath('data.correlation', 'matched')->assertJsonPath('data.state', 'unknown');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://acs.qa.test/devices?'));
    }

    public function test_disabled_cpe_is_unavailable_and_sends_no_request(): void
    {
        $f = $this->fixture();
        config(['cpe.enabled' => false]);
        $this->readCpe($f['service'].'/cpe')->assertStatus(503)->assertJsonPath('error.message', 'Service unavailable.');
        Http::assertNothingSent();
    }

    public function test_transport_error_is_generic_and_no_store(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(CpeSnapshot::class);
        $client->shouldReceive('read')->once()->andThrow(new RuntimeException('private upstream credential must not escape'));
        $this->app->instance(CpeSnapshot::class, $client);
        $this->readCpe($f['service'].'/cpe')->assertStatus(503)->assertDontSee('private upstream')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public static function profileModes(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('profileModes')]
    public function test_authenticated_http_uses_exact_bound_cached_nbi_and_returns_safe_dto(bool $bindingScoped): void
    {
        $f = $this->fixture();
        $profile = ['wan_scope' => 'single_pppoe', 'paths' => [
            'serial' => 'Device.Info.Serial', 'username' => 'Device.WAN.Username', 'model' => 'Device.Info.Model',
        ]];
        if ($bindingScoped) {
            $profile['paths']['firmware'] = 'Device.Info.Firmware';
            $profile = ['bindings' => [$f['binding'] => [
                ...$profile, 'expected_model' => 'Synthetic CPE', 'expected_firmware' => 'qa-1.0',
            ]]];
        }
        config([
            'cpe.enabled' => true, 'cpe.freshness_seconds' => 900,
            'network.organization_id' => $f['org'], 'network.acs' => ['url' => 'https://acs.qa.test'],
            'cpe.profiles' => [$f['nas'] => $profile],
        ]);
        $parameter = fn (string $value): array => ['_value' => $value, '_timestamp' => now()->subSeconds(20)->toISOString()];
        Http::fake(['https://acs.qa.test/*' => Http::response([[
            '_id' => 'QA-DEVICE', '_lastInform' => now()->subSeconds(10)->toISOString(),
            'Device' => ['Info' => ['Serial' => $parameter('QA-SERIAL'), 'Model' => $parameter('Synthetic CPE'), 'Firmware' => $parameter('qa-1.0')],
                'WAN' => ['Username' => $parameter($f['username']), 'IPAddress' => $parameter('192.0.2.20')]],
        ]])]);
        $this->readCpe($f['service'].'/cpe')->assertOk()->assertJsonPath('data.correlation', 'matched')
            ->assertJsonPath('data.fields.model.value', 'Synthetic CPE')->assertJsonPath('data.fields.model.quality', 'fresh')
            ->assertJsonPath('data.fields.wan_status.value', null)->assertJsonPath('data.fields.wan_status.quality', 'unsupported')
            ->assertDontSee($f['username'])->assertDontSee('QA-SERIAL')->assertDontSee('QA-DEVICE')->assertDontSee('192.0.2.20');
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET' && json_decode($query['query'], true) === ['_id' => 'QA-DEVICE'];
        });
    }

    private function readCpe(string $uri): TestResponse
    {
        return $this->get($uri, ['Accept' => 'application/json']);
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
