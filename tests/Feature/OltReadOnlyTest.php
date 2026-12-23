<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class OltReadOnlyTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    public function test_scoped_read_only_olt_inventory_and_onu_routes(): void
    {
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        [, $org] = $this->fixture();
        $this->fakeFacade();
        $this->getJson("/api/v1/organizations/$org/olts")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 'hsgq')->assertJsonPath('data.0.total', 68)
            ->assertJsonPath('data.0.capacity', null);
        $this->getJson("/api/v1/organizations/$org/olts/hsgq/ons")->assertOk()
            ->assertJsonPath('data.device.id', 'hsgq')->assertJsonPath('data.ons.0.serial', 'ALCL1234ABCD')
            ->assertJsonMissingPath('data.credentials');
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
        }
    }

    public function test_olt_binding_discovery_reads_both_devices_without_503(): void
    {
        [, $org] = $this->fixture();
        $this->fakeFacade();
        $this->postJson("/api/v1/organizations/$org/network/bindings/discover", [
            'pppoe_source' => 'none', 'device_source' => 'olt', 'kind' => 'serial', 'value' => 'ALCL1234ABCD',
        ])->assertOk()->assertJsonPath('data.serial', 'ALCL1234ABCD')
            ->assertJsonPath('data.acs_device_id', null)->assertJsonPath('data.username', null);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
        }
    }

    public function test_olt_routes_require_network_read_and_are_get_only(): void
    {
        Http::preventStrayRequests();
        [, $org] = $this->fixture();
        $reader = $this->identityUser();
        $role = DB::table('organization_roles')->insertGetId(['organization_id' => $org, 'name' => 'OLT denied reader',
            'permissions' => json_encode(['subscriptions.read']), 'created_at' => now(), 'updated_at' => now()]);
        $membership = DB::table('organization_memberships')->insertGetId(['organization_id' => $org, 'user_id' => $reader->id, 'is_owner' => false]);
        DB::table('membership_roles')->insert(['organization_id' => $org, 'membership_id' => $membership, 'role_id' => $role]);
        $this->identitySignIn($reader);
        $this->getJson("/api/v1/organizations/$org/olts")->assertForbidden();
        $this->postJson("/api/v1/organizations/$org/olts")->assertStatus(405);
        Http::assertNothingSent();
    }

    private function fixture(): array
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org,
            'network.olt' => ['url' => 'https://olt.qa.test', 'username' => 'facade-reader', 'password' => 'synthetic-secret', 'ca_file' => true]]);
        return [$owner, $org];
    }

    private function fakeFacade(): void
    {
        Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
            '/olts' => ['data' => [
                ['id' => 'hsgq', 'model' => 'HSGQ-G01ID', 'uptime_ticks' => 1234, 'observed_at' => now('UTC')->toIso8601String(), 'total' => 68, 'online' => 44, 'offline' => 24, 'distinct_serials' => 68],
                ['id' => 'global', 'model' => 'V1600GS', 'uptime_ticks' => 5678, 'observed_at' => now('UTC')->toIso8601String(), 'total' => 21, 'online' => 20, 'offline' => 1, 'distinct_serials' => 20],
            ]],
            '/olts/hsgq/ons' => ['data' => ['device' => ['id' => 'hsgq', 'model' => 'HSGQ-G01ID', 'uptime_ticks' => 1234, 'observed_at' => now('UTC')->toIso8601String(), 'total' => 1, 'online' => 1, 'offline' => 0, 'distinct_serials' => 1], 'ons' => [['serial' => 'ALCL1234ABCD', 'online' => true]]]],
            '/olts/global/ons' => ['data' => ['device' => ['id' => 'global', 'model' => 'V1600GS', 'uptime_ticks' => 5678, 'observed_at' => now('UTC')->toIso8601String(), 'total' => 1, 'online' => 1, 'offline' => 0, 'distinct_serials' => 1], 'ons' => [['serial' => 'ZTEG1234ABCD', 'online' => true]]]],
            default => ['error' => 'not found'],
        }, 200));
    }
}
