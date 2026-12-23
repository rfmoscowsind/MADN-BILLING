<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class PortalDiagnosticOpticsTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_missing_olt_configuration_stores_null_reason_without_http(): void
    {
        [$org, $subscription, $base, $portal, $owner] = $this->fixture();
        $this->observedSerial($org, $subscription, $owner->id);
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org, 'network.olt' => []]);
        $this->identitySignIn($portal);

        $response = $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi'])->assertCreated()
            ->assertJsonPath('data.cpe_optics', null)
            ->assertJsonPath('data.cpe_optics_reason', 'olt_not_configured');
        $this->assertDatabaseHas('diagnostic_reports', ['id' => $response->json('data.id'), 'cpe_optics' => null,
            'cpe_optics_reason' => 'olt_not_configured']);
        Http::assertNothingSent();
    }

    public function test_mapped_onu_optics_are_saved_from_the_read_only_facade(): void
    {
        [$org, $subscription, $base, $portal, $owner] = $this->fixture();
        $this->observedSerial($org, $subscription, $owner->id);
        $this->configureOlt($org);
        $this->fakeInventory([
            ['serial' => 'ALCL1234ABCD', 'online' => true, 'optics' => ['onu_rx_dbm' => -23.5, 'olt_rx_dbm' => -21.25]],
        ], [
            ['serial' => 'ZTEG1234ABCD', 'online' => true],
        ]);
        $this->identitySignIn($portal);

        $response = $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi'])->assertCreated()
            ->assertJsonPath('data.cpe_optics.source', 'authorized_olt_read_only')
            ->assertJsonPath('data.cpe_optics.olt_id', 'hsgq')
            ->assertJsonPath('data.cpe_optics.serial', 'ALCL1234ABCD')
            ->assertJsonPath('data.cpe_optics.onu_rx_dbm', -23.5)
            ->assertJsonPath('data.cpe_optics.olt_rx_dbm', -21.25)
            ->assertJsonPath('data.cpe_optics_reason', null)
            ->assertJsonMissingPath('data.diagnosis');
        $stored = DB::table('diagnostic_reports')->where('id', $response->json('data.id'))->value('cpe_optics');
        $this->assertSame(-23.5, json_decode($stored, true, 512, JSON_THROW_ON_ERROR)['onu_rx_dbm']);
        $this->assertSame(2, Http::recorded()->count());
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
        }
    }

    public function test_olt_failure_keeps_report_created_with_read_failed_reason(): void
    {
        [$org, $subscription, $base, $portal, $owner] = $this->fixture();
        $this->observedSerial($org, $subscription, $owner->id);
        $this->configureOlt($org);
        Http::fake(fn () => Http::response(['error' => 'synthetic unavailable'], 500));
        $this->identitySignIn($portal);

        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi'])->assertCreated()
            ->assertJsonPath('data.cpe_optics', null)
            ->assertJsonPath('data.cpe_optics_reason', 'olt_read_failed');
        $this->assertSame(1, Http::recorded()->count());
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
        }
    }

    public function test_olt_timeout_keeps_report_created_with_read_failed_reason(): void
    {
        [$org, $subscription, $base, $portal, $owner] = $this->fixture();
        $this->observedSerial($org, $subscription, $owner->id);
        $this->configureOlt($org);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('synthetic timeout'));
        $this->identitySignIn($portal);

        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi'])->assertCreated()
            ->assertJsonPath('data.cpe_optics', null)
            ->assertJsonPath('data.cpe_optics_reason', 'olt_read_failed');
    }

    public function test_bound_serial_not_found_in_olt_inventory_is_reported_as_unmapped(): void
    {
        [$org, $subscription, $base, $portal, $owner] = $this->fixture();
        $this->observedSerial($org, $subscription, $owner->id);
        $this->configureOlt($org);
        $this->fakeInventory([
            ['serial' => 'ALCL9999ABCD', 'online' => true],
        ], [
            ['serial' => 'ZTEG1234ABCD', 'online' => true],
        ]);
        $this->identitySignIn($portal);

        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi'])->assertCreated()
            ->assertJsonPath('data.cpe_optics', null)
            ->assertJsonPath('data.cpe_optics_reason', 'onu_not_mapped');
        $this->assertSame(2, Http::recorded()->count());
    }

    public function test_invalid_portal_binding_never_reads_olt(): void
    {
        [$org, $subscription, $base, $portal, $owner] = $this->fixture();
        $this->observedSerial($org, $subscription, $owner->id);
        $this->configureOlt($org);
        $outsider = $this->identityUser();
        $this->identitySignIn($outsider);

        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi'])->assertNotFound();
        Http::assertNothingSent();
    }

    private function fixture(): array
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, , $subscription] = $this->serviceFixture($org);
        $portal = $this->identityUser();
        $binding = $this->postJson("/api/v1/organizations/$org/customers/$customer/portal-bindings", [
            'request_id' => (string) Str::uuid(), 'user_id' => $portal->id, 'expected_customer_version' => 1,
            'verification_reference' => 'case-'.Str::uuid(), 'identity_and_ownership_verified' => true,
        ])->assertCreated()->json('data.id');

        return [$org, $subscription, "/api/v1/me/portal/$binding/services/$subscription", $portal, $owner];
    }

    private function observedSerial(int $org, string $subscription, string $actor): void
    {
        DB::table('observed_network_bindings')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $org, 'subscription_id' => $subscription,
            'nas_id' => null, 'pppoe_source' => 'none', 'device_source' => 'acs', 'pppoe_username' => null,
            'serial' => 'ALCL1234ABCD', 'acs_device_id' => 'synthetic-acs-device', 'observed_ip' => null,
            'note' => 'synthetic observed ONU binding', 'bound_by' => $actor, 'observed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function configureOlt(int $org): void
    {
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org,
            'network.olt' => ['url' => 'https://olt.qa.test', 'username' => 'facade-reader', 'password' => 'synthetic-secret', 'ca_file' => true]]);
    }

    private function fakeInventory(array $hsgq, array $global): void
    {
        Http::fake(function ($request) use ($hsgq, $global) {
            $id = match (parse_url($request->url(), PHP_URL_PATH)) {
                '/olts/hsgq/ons' => 'hsgq',
                '/olts/global/ons' => 'global',
                default => null,
            };
            if ($id === null) {
                return Http::response(['error' => 'not found'], 404);
            }
            $rows = $id === 'hsgq' ? $hsgq : $global;
            $online = count(array_filter($rows, fn (array $row): bool => $row['online']));
            $serials = count(array_filter($rows, fn (array $row): bool => is_string($row['serial'] ?? null)));

            return Http::response(['data' => [
                'device' => ['id' => $id, 'model' => $id === 'hsgq' ? 'HSGQ-G01ID' : 'V1600GS',
                    'uptime_ticks' => 1234, 'observed_at' => now('UTC')->toIso8601String(),
                    'total' => count($rows), 'online' => $online, 'offline' => count($rows) - $online,
                    'distinct_serials' => $serials],
                'ons' => $rows,
            ]], 200);
        });
    }
}
