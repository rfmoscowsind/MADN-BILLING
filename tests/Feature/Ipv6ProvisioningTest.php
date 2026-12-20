<?php

namespace Tests\Feature;

use App\Domain\Network\Ipv6Delegation;
use App\Domain\Network\Provisioning;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class Ipv6ProvisioningTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected $connectionsToTransact = ['pgsql', 'aaa'];

    public function test_radius_delegation_waits_for_fresh_ppp_and_actual_dhcpv6_binding(): void
    {
        [$org, $sub, $id, $nas] = $this->fixture();
        $base = "/api/v1/organizations/$org";
        $path = "$base/network/intents/$id";
        $secret = null;
        $online = false;
        $delegated = false;
        $uptime = '0s';
        $writes = 0;
        $this->router($secret, $online, $delegated, $uptime, $writes);
        $this->postJson("$path/ipv6", ['expected_version' => 1, 'reason' => 'Synthetic delegated prefix'])->assertOk()
            ->assertJsonPath('data.ipv6_pd_prefix', '2001:db8:100:100::/56')->assertJsonPath('data.version', 1);
        $this->assertSame(0, $writes);
        $this->postJson("$path/queue", ['expected_version' => 1])->assertOk();
        $worker = new Provisioning;
        $this->assertSame(1, $worker->sync($org)['applied']);
        $this->assertDatabaseHas('radreply', ['username' => 'synthetic-v6', 'attribute' => 'Delegated-IPv6-Prefix', 'value' => '2001:db8:100:100::/56'], 'aaa');
        $this->assertDatabaseHas('radreply', ['username' => 'synthetic-v6', 'attribute' => 'Mikrotik-Group', 'value' => 'synthetic-v6-profile'], 'aaa');
        $this->assertSame('true', $secret['disabled']);
        $this->postJson("$path/confirm-installation", ['expected_version' => 1, 'note' => 'Synthetic IPv6 installation', 'first_period' => 'prorata'])->assertOk();
        $this->assertSame(1, $worker->sync($org)['applied']);
        $this->assertNotNull(DB::table('network_intents')->where('id', $id)->value('session_not_before'));
        $online = true;
        $this->assertSame(0, $worker->sync($org)['activated']);
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation']);
        $delegated = true;
        // A valid IPv6 binding alone cannot make an old PPP session new.
        $uptime = '1h';
        $this->assertSame(0, $worker->sync($org)['activated']);
        $uptime = '0s';
        $this->assertSame(1, $worker->sync($org)['activated']);
        $this->assertNotNull(DB::table('network_intents')->where('id', $id)->value('ipv6_observed_at'));
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'active']);
        $this->assertSame(0, $worker->sync($org)['activated']);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_prefix_application_requires_approved_capability_and_service_lifecycle(): void
    {
        [$org, $sub, $id, $nas] = $this->fixture();
        Http::preventStrayRequests();
        Http::fake();
        $path = "/api/v1/organizations/$org/network/intents/$id/ipv6";
        config(["network.targets.$nas.ipv6_pd_verified" => false]);
        $this->postJson($path, ['expected_version' => 1, 'reason' => 'Synthetic request'])->assertConflict();
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'ipv6_pd_prefix' => null]);
        config(["network.targets.$nas.ipv6_pd_verified" => true]);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'cancelled']);
        $this->postJson($path, ['expected_version' => 1, 'reason' => 'Closed service'])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_prefix_comparison_handles_non_byte_boundaries(): void
    {
        $this->assertTrue(Ipv6Delegation::contains('2001:db8::/33', '2001:db8:100::/56'));
        $this->assertFalse(Ipv6Delegation::contains('2001:db8::/33', '2001:db8:8000::/56'));
        $this->assertTrue(Ipv6Delegation::overlaps('2001:db8:100::/48', '2001:db8:100:100::/56'));
        $this->assertFalse(Ipv6Delegation::overlaps('2001:db8:100:100::/56', '2001:db8:100:200::/56'));
    }

    private function fixture(): array
    {
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $this->assertSame('madn_aaa_test', DB::connection('aaa')->getDatabaseName());
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [, , $sub, $product] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'Synthetic free installation'])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $this->putJson("$base/settings/billing", ['anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'expected_version' => 0])->assertOk();
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic IPv6 domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic RADIUS NAS', 'domain_id' => $domain, 'auth_authority' => 'radius'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic IPv4 pool', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-v6-profile', 'radius_group' => 'synthetic-v6-group'])->assertCreated()->json('data.id');
        $id = $this->postJson("$base/subscriptions/$sub/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => '192.0.2.5', 'pppoe_username' => 'synthetic-v6'])->assertCreated()->json('data.id');
        $v6pool = $this->postJson("$base/network/ipv6-pools", ['name' => 'Synthetic delegated space', 'domain_id' => $domain, 'network' => '2001:db8:100::/48', 'delegation_length' => 56])->assertCreated()->json('data.id');
        $this->postJson("$base/network/ipv6-reservations", ['pool_id' => $v6pool, 'network' => '2001:db8:100:100::/56', 'kind' => 'delegated', 'intent_id' => $id, 'reason' => 'Synthetic reserved prefix'])->assertCreated();
        DB::connection('aaa')->table('radgroupreply')->insert(['groupname' => 'synthetic-v6-group', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '5M/10M']);
        config(['network.enabled' => true, 'network.organization_id' => $org, 'network.targets' => [$nas => [
            'url' => 'https://synthetic.qa.test', 'username' => 'synthetic', 'password' => 'synthetic',
            'radius_authority_verified' => true, 'ipv6_pd_verified' => true, 'ipv6_pd_networks' => ['2001:db8:100::/48'],
        ]]]);

        return [$org, $sub, $id, $nas];
    }

    private function router(?array &$secret, bool &$online, bool &$delegated, string &$uptime, int &$writes): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$secret, &$online, &$delegated, &$uptime, &$writes) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $interface = '<pppoe-synthetic-v6>';
            if ($request->method() === 'GET') {
                return Http::response(match ($path) {
                    '/rest/ppp/profile' => [['name' => 'synthetic-v6-profile']],
                    '/rest/ppp/secret' => $secret ? [$secret] : [],
                    '/rest/ppp/active' => $online ? [['.id' => '*B', 'name' => 'synthetic-v6', 'address' => '192.0.2.5', 'service' => 'pppoe', 'uptime' => $uptime]] : [],
                    '/rest/interface/pppoe-server' => $online ? [['name' => $interface, 'user' => 'synthetic-v6', 'dynamic' => 'true', 'running' => 'true']] : [],
                    '/rest/ipv6/dhcp-server' => $online ? [['name' => $interface, 'interface' => $interface, 'dynamic' => 'true', 'disabled' => 'false']] : [],
                    '/rest/ipv6/dhcp-server/binding' => $delegated ? [['server' => $interface, 'address' => '2001:db8:100:100::/56', 'status' => 'bound', 'dynamic' => 'true']] : [],
                    default => throw new RuntimeException('Unexpected synthetic route '.$path),
                });
            }
            $writes++;
            if ($request->method() === 'DELETE') {
                $this->assertSame('/rest/ppp/active/*B', $path);
                $online = false;
                $delegated = false;

                return Http::response([]);
            }
            $this->assertStringStartsWith('/rest/ppp/secret', $path);
            $secret = ['.id' => '*A', ...$request->data()];

            return Http::response($secret);
        });
    }
}
