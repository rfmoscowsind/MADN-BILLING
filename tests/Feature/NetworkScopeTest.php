<?php

namespace Tests\Feature;

use App\Domain\Network\NocClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class NetworkScopeTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    public function test_area_scope_filters_shared_nas_services_and_rechecks_changed_membership(): void
    {
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $base = "/api/v1/organizations/$org";
        $areaA = $this->areaFixture($org);
        $areaB = $this->areaFixture($org);
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic shared'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic pool', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $services = [];
        foreach ([$areaA, $areaB] as $i => $area) {
            [, , $subscription, $product] = $this->serviceFixture($org, $area);
            $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
                'local_profile' => 'synthetic-profile', 'radius_group' => 'synthetic-group'])->assertCreated()->json('data.id');
            $intent = (string) Str::uuid();
            DB::table('network_intents')->insert(['id' => $intent, 'organization_id' => $org, 'subscription_id' => $subscription, 'nas_id' => $nas,
                'domain_id' => $domain, 'pool_id' => $pool, 'mapping_id' => $mapping, 'pppoe_username' => 'synthetic-scope-'.$i,
                'ip_address' => '192.0.2.'.(10 + $i), 'auth_authority' => 'local', 'created_at' => now()]);
            foreach (['mikrotik_local', 'radius'] as $target) {
                DB::table('provisioning_outbox')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org,
                    'intent_id' => $intent, 'version' => 1, 'target' => $target, 'created_at' => now()]);
            }
            $binding = (string) Str::uuid();
            DB::table('observed_network_bindings')->insert(['id' => $binding, 'organization_id' => $org, 'subscription_id' => $subscription,
                'nas_id' => $nas, 'pppoe_username' => 'synthetic-scope-'.$i, 'serial' => 'SCOPE'.$i, 'acs_device_id' => 'synthetic-scope-'.$i,
                'observed_ip' => '192.0.2.'.(10 + $i), 'note' => 'Synthetic fixture', 'bound_by' => $owner->id,
                'observed_at' => now(), 'created_at' => now()->subDays(60), 'updated_at' => now()]);
            $services[] = compact('intent', 'binding', 'subscription');
        }
        $reader = $this->identityUser();
        [$membership] = $this->memberFixture($org, $reader, ['network.read', 'network.manage', 'network.provision', 'subscriptions.read', 'telemetry.read'],
            ['all' => false, 'area_ids' => [$areaA]]);
        $this->identitySignIn($reader);
        $this->getJson("$base/network/nas")->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson("$base/network/intents")->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $services[0]['intent']);
        $this->getJson("$base/network/outbox")->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson("$base/noc/nas/$nas/bindings")->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $services[0]['binding']);
        $this->postJson("$base/network/domains", ['name' => 'Denied shared write'])->assertForbidden();
        $this->getJson("$base/network/intents/{$services[1]['intent']}/manifest")->assertNotFound();
        $this->postJson("$base/network/intents/{$services[1]['intent']}/queue", ['expected_version' => 1])->assertNotFound();
        config(['network.enabled' => true, 'network.organization_id' => $org,
            'network.targets' => [$nas => ['url' => 'https://synthetic.qa.test', 'username' => 'synthetic', 'password' => 'synthetic']]]);
        $this->postJson("$base/network/intents/{$services[0]['intent']}/queue", ['expected_version' => 1])->assertOk();
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->withArgs(function (array $input): bool {
            return $input['operation'] === 'rollups' && $input['resolution_seconds'] === 86400 && $input['username'] === 'synthetic-scope-0';
        })->andReturnUsing(function () use ($membership, $areaB): array {
            DB::table('organization_memberships')->where('id', $membership)->update(['access_scope' => json_encode([
                'all' => false, 'area_ids' => [$areaB], 'pop_ids' => [], 'nas_ids' => [], 'assignee_ids' => [],
            ], JSON_THROW_ON_ERROR)]);

            return ['buckets' => [], 'interval_seconds' => 86400];
        });
        $this->app->instance(NocClient::class, $client);
        $window = http_build_query(['source' => 'routeros', 'from' => now()->subDays(50)->toISOString(), 'until' => now()->subDay()->toISOString(), 'resolution_seconds' => 86400]);
        $this->getJson("$base/noc/nas/$nas/bindings/{$services[0]['binding']}/traffic/rollups?$window")->assertNotFound();
        Http::assertNothingSent();
    }
}
