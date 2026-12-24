<?php

namespace Tests\Feature;

use App\Domain\Network\NetworkRelease;
use App\Domain\Network\Provisioning;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class CircuitProvisioningTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected $connectionsToTransact = ['pgsql', 'aaa'];

    public static function modes(): array
    {
        return [['ipoe'], ['static']];
    }

    #[DataProvider('modes')]
    public function test_circuit_dual_projection_requires_observation_before_activation_and_release(string $mode): void
    {
        [$owner, $org, $sub, $id, $nas] = $this->fixture($mode);
        $base = "/api/v1/organizations/$org";
        $path = "$base/network/intents/$id";
        $online = false;
        $writes = [];
        $state = $this->infrastructure();
        $this->router($state, $online, $writes);
        $this->getJson("$base/network/nas/$nas/capabilities")->assertOk()->assertJsonPath('data.circuit_access_configured', true)
            ->assertJsonPath('data.live_state_verified', false);
        $this->getJson("$path/manifest")->assertOk()->assertJsonPath('data.blocked_reason', null)->assertJsonCount(2, 'data.targets');
        $this->postJson("$path/queue", ['expected_version' => 1])->assertOk();
        $worker = new Provisioning;
        $this->assertSame(['applied' => 1, 'failed' => 0, 'activated' => 0, 'restored' => 0], $worker->sync($org));
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'applied_version' => 1, 'applied_state' => 'disabled']);
        $this->assertDatabaseHas('madn_managed_circuits', ['intent_id' => $id, 'version' => 1, 'authentication' => 'non_authoritative_reject'], 'aaa');
        $this->assertDatabaseCount('network_credentials', 0);
        $this->postJson("$path/credentials")->assertNotFound();
        $this->postJson("$path/confirm-installation", ['expected_version' => 1, 'note' => 'Synthetic dedicated circuit installed', 'first_period' => 'prorata'])->assertOk();
        $result = $worker->sync($org);
        $this->assertSame(1, $result['applied']);
        $this->assertSame(0, $result['activated']);
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation']);
        $this->assertSame('5000000/10000000', $state['/queue/simple'][0]['max-limit']);
        $online = true;
        $this->assertSame(1, $worker->sync($org)['activated']);
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'active']);
        $count = count($writes);
        $this->assertSame(['applied' => 0, 'failed' => 0, 'activated' => 0, 'restored' => 0], $worker->sync($org));
        $this->assertCount($count, $writes);
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'Synthetic approved leave'])->assertCreated()->json('data.id');
        $this->assertSame(1, $worker->sync($org)['applied']);
        $guards = array_values(array_filter($state['/ip/firewall/filter'], fn ($row) => ($row['chain'] ?? '') === 'madn-access-in'));
        $this->assertSame('madn-access-restricted', $guards[0]['jump-target']);
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'end_on' => null]);
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'Synthetic return'])->assertOk();
        $restored = $worker->sync($org);
        $this->assertSame(1, $restored['applied']);
        $this->assertSame(1, $restored['restored']);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'terminating']);
        $version = DB::table('network_intents')->where('id', $id)->value('version') + 1;
        DB::table('network_intents')->where('id', $id)->update(['desired_state' => 'disabled', 'version' => $version]);
        Provisioning::queue(DB::table('network_intents')->where('id', $id)->first());
        $this->assertSame(1, $worker->sync($org)['applied']);
        $online = false;
        $reference = (string) Str::uuid();
        $release = NetworkRelease::confirmAndRelease($org, $sub, $version, $reference, $owner->id);
        $this->assertSame('released', $release['status']);
        $this->assertSame($release, NetworkRelease::confirmAndRelease($org, $sub, $version, $reference, $owner->id));
        $this->assertDatabaseCount('network_release_events', 1);
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'release_reference' => $release['release_id']]);
        foreach ($writes as [$method, $resource]) {
            $this->assertContains($resource, ['/queue/simple', '/ip/dhcp-server/lease', '/ip/firewall/filter']);
            $this->assertContains($method, ['PUT', 'PATCH']);
        }
    }

    public function test_circuit_remains_unwritten_without_verified_capability(): void
    {
        [, $org, , $id, $nas] = $this->fixture('ipoe');
        Http::preventStrayRequests();
        Http::fake();
        config(["network.targets.$nas.circuit_access.verified" => false]);
        $this->postJson("/api/v1/organizations/$org/network/intents/$id/queue", ['expected_version' => 1])->assertConflict();
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'version' => 1, 'applied_version' => 0]);
        $this->assertDatabaseCount('madn_managed_circuits', 0, 'aaa');
        Http::assertNothingSent();
    }

    public function test_independent_approval_and_fresh_gateway_readback_are_required(): void
    {
        [, $org, , $id, $nas] = $this->fixture('ipoe');
        $online = false;
        $writes = [];
        $state = $this->infrastructure();
        $this->router($state, $online, $writes);
        $path = "/api/v1/organizations/$org/network/intents/$id/queue";
        config(["network.targets.$nas.circuit_access.evidence.independent_chr_approved" => false]);
        $this->postJson($path, ['expected_version' => 1])->assertConflict();
        Http::assertNothingSent();
        config(["network.targets.$nas.circuit_access.evidence.independent_chr_approved" => true]);
        $this->postJson($path, ['expected_version' => 1])->assertOk();
        $state['/ip/address'][0]['address'] = '192.0.2.2/24';
        $this->assertSame(1, (new Provisioning)->sync($org)['failed']);
        $this->assertSame([], $writes);
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'applied_version' => 0]);
        $state['/ip/address'][0]['address'] = '192.0.2.1/24';
        DB::table('provisioning_outbox')->where('intent_id', $id)->update(['available_at' => now()]);
        $this->assertSame(1, (new Provisioning)->sync($org)['applied']);
        $this->assertNotEmpty($writes);
    }

    private function fixture(string $mode): array
    {
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $this->assertSame('madn_aaa_test', DB::connection('aaa')->getDatabaseName());
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, $location] = $this->customerFixture($org);
        $base = "/api/v1/organizations/$org";
        $product = $this->postJson("$base/products", ['code' => 'circuit-'.Str::random(6), 'name' => 'Synthetic circuit', 'billing_mode' => 'prepaid', 'access_type' => $mode,
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000, 'installation_fee_idr' => 0,
            'installation_timing' => 'free', 'available' => true])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free'])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $this->putJson("$base/settings/billing", ['anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'expected_version' => 0])->assertOk();
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic circuit domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic circuit NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic circuit subnet', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1, 'local_profile' => 'synthetic-circuit', 'radius_group' => 'synthetic-circuit'])->assertCreated()->json('data.id');
        $id = $this->postJson("$base/subscriptions/$sub/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping, 'access_mode' => $mode.'_fixed',
            'ip_address' => '192.0.2.5', 'pppoe_username' => null, 'mac_address' => '02:00:00:00:00:05', 'circuit_id' => 'synthetic-circuit'])->assertCreated()->json('data.id');
        config(['network.enabled' => true, 'network.organization_id' => $org, 'network.targets' => [$nas => [
            'url' => 'https://synthetic.qa.test', 'username' => 'synthetic', 'password' => 'synthetic',
            'circuit_access' => ['verified' => true, 'evidence' => ['contract_version' => 1, 'reference' => 'synthetic:isolated-circuit', 'routeros_version' => '7.20.6',
                'independent_chr_approved' => true, 'trusted_ingress_verified' => true, 'source_validation_verified' => true, 'restricted_policy_verified' => true],
                'support_endpoints' => [['address' => '192.0.2.53', 'protocol' => 'udp', 'port' => 53]],
                'circuits' => ['synthetic-circuit' => ['dedicated_vlan_verified' => true, 'interface' => 'vlan105', 'parent_interface' => 'ether2', 'vlan_id' => 105,
                    'network' => '192.0.2.0/24', 'gateway' => '192.0.2.1', 'dhcp_server' => 'dhcp105']]],
        ]]]);

        return [$owner, $org, $sub, $id, $nas];
    }

    private function infrastructure(): array
    {
        $rules = [
            ['chain' => 'forward', 'action' => 'jump', 'in-interface-list' => 'madn-access-circuits', 'jump-target' => 'madn-access-in', 'comment' => 'madn-infrastructure:access-in'],
            ['chain' => 'forward', 'action' => 'jump', 'out-interface-list' => 'madn-access-circuits', 'jump-target' => 'madn-access-out', 'comment' => 'madn-infrastructure:access-out'],
            ['chain' => 'madn-access-enabled', 'action' => 'return', 'comment' => 'madn-infrastructure:enabled'],
            ['chain' => 'madn-access-restricted', 'action' => 'return', 'dst-address' => '192.0.2.53/32', 'protocol' => 'udp', 'dst-port' => '53', 'comment' => 'madn-infrastructure:support-0-dst'],
            ['chain' => 'madn-access-restricted', 'action' => 'return', 'src-address' => '192.0.2.53/32', 'protocol' => 'udp', 'src-port' => '53', 'comment' => 'madn-infrastructure:support-0-src'],
            ['chain' => 'madn-access-restricted', 'action' => 'drop', 'comment' => 'madn-infrastructure:support-drop'],
            ['chain' => 'madn-access-in', 'action' => 'drop', 'comment' => 'madn-infrastructure:in-drop'],
            ['chain' => 'madn-access-out', 'action' => 'drop', 'comment' => 'madn-infrastructure:out-drop'],
        ];
        foreach ($rules as $index => &$rule) {
            $rule['.id'] = '*'.strtoupper(dechex($index + 100));
        }
        unset($rule);

        return ['/system/resource' => [['version' => '7.20.6']], '/ip/firewall/filter' => $rules, '/ipv6/firewall/filter' => [
            ['.id' => '*D1', 'chain' => 'forward', 'action' => 'drop', 'in-interface-list' => 'madn-access-circuits', 'comment' => 'madn-infrastructure:access-ipv6-in'],
            ['.id' => '*D2', 'chain' => 'forward', 'action' => 'drop', 'out-interface-list' => 'madn-access-circuits', 'comment' => 'madn-infrastructure:access-ipv6-out'],
        ], '/interface/vlan' => [['.id' => '*E1', 'name' => 'vlan105', 'interface' => 'ether2', 'vlan-id' => '105', 'disabled' => 'false']],
            '/interface/list/member' => [['.id' => '*E2', 'list' => 'madn-access-circuits', 'interface' => 'vlan105']],
            '/ip/address' => [['.id' => '*E4', 'address' => '192.0.2.1/24', 'interface' => 'vlan105', 'disabled' => 'false', 'dynamic' => 'false']],
            '/ip/dhcp-server/network' => [['.id' => '*E5', 'address' => '192.0.2.0/24', 'gateway' => '192.0.2.1']],
            '/interface/bridge/port' => [], '/ip/dhcp-server' => [['.id' => '*E3', 'name' => 'dhcp105', 'interface' => 'vlan105', 'address-pool' => 'static-only', 'disabled' => 'false', 'use-radius' => 'false']],
            '/ip/dhcp-server/lease' => [], '/queue/simple' => [], '/ip/arp' => []];
    }

    private function router(array &$state, bool &$online, array &$writes): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$state, &$online, &$writes) {
            $path = substr(parse_url($request->url(), PHP_URL_PATH), 5);
            $query = [];
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            unset($query['_proplist']);
            if ($request->method() === 'GET') {
                $this->assertArrayHasKey($path, $state);
                $rows = $state[$path];
                if ($path === '/ip/dhcp-server/lease') {
                    $rows = array_map(fn ($row) => [...$row, 'status' => $online ? 'bound' : 'waiting',
                        'active-address' => $online ? $row['address'] : '', 'active-mac-address' => $online ? $row['mac-address'] : '',
                        'active-server' => $online ? $row['server'] : ''], $rows);
                } elseif ($path === '/ip/arp' && $online) {
                    $rows = [['.id' => '*F1', 'interface' => 'vlan105', 'address' => '192.0.2.5', 'mac-address' => '02:00:00:00:00:05', 'dynamic' => 'true', 'status' => 'reachable']];
                }

                return Http::response(array_values(array_filter($rows, function ($row) use ($query): bool {
                    foreach ($query as $key => $value) {
                        if (($row[$key] ?? null) !== $value) {
                            return false;
                        }
                    }

                    return true;
                })));
            }
            $resource = preg_replace('~/\*[0-9A-Fa-f]+$~', '', $path);
            $writes[] = [$request->method(), $resource];
            $data = $request->data();
            if ($request->method() === 'PATCH') {
                $id = substr($path, strrpos($path, '/') + 1);
                foreach ($state[$resource] as &$row) {
                    if ($row['.id'] === $id) {
                        $row = [...$row, ...$data];
                    }
                }
                unset($row);
            } else {
                $this->assertSame('PUT', $request->method());
                $before = $data['place-before'] ?? null;
                unset($data['place-before']);
                $row = ['.id' => '*'.strtoupper(dechex(1000 + count($writes))), ...$data];
                if ($before) {
                    $position = array_search($before, array_column($state[$resource], '.id'), true);
                    $this->assertNotFalse($position);
                    array_splice($state[$resource], $position, 0, [$row]);
                } else {
                    $state[$resource][] = $row;
                }
            }

            return Http::response([]);
        });
    }
}
