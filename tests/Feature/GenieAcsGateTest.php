<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class GenieAcsGateTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public static function discoveryActions(): array
    {
        return [['discover'], ['bind']];
    }

    #[DataProvider('discoveryActions')]
    public function test_disabled_discovery_never_reads_acs_before_nas_gate(string $action): void
    {
        [$base, $input] = $this->fixture();
        // Record any attempted read so the old read-before-gate path fails this
        // assertion instead of being hidden by the stray-request exception.
        Http::fake(fn () => Http::response([]));
        $this->postJson($base.($action === 'discover' ? '/discover' : ''), $input)->assertStatus(503);
        Http::assertNothingSent();
        $this->assertDatabaseCount('observed_network_bindings', 0);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
    }

    public static function allowedReadGates(): array
    {
        return [[false, true], [true, false]];
    }

    #[DataProvider('allowedReadGates')]
    public function test_explicit_read_gate_preserves_get_only_discovery(bool $provisioning, bool $discovery): void
    {
        [$base, $input] = $this->fixture();
        config(['network.enabled' => $provisioning, 'network.discovery_enabled' => $discovery]);
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method());
            if (str_starts_with($request->url(), 'https://acs.qa.test/devices')) {
                $stamp = now()->toIso8601String();

                return Http::response([['_id' => 'synthetic-gate-device', '_lastInform' => $stamp, 'Device' => [
                    'Serial' => ['_value' => 'QA-GATE-SERIAL', '_timestamp' => $stamp],
                    'Username' => ['_value' => 'qa-gate-user', '_timestamp' => $stamp],
                    'IP' => ['_value' => '192.0.2.33', '_timestamp' => $stamp],
                ]]]);
            }
            $this->assertStringStartsWith('https://nas.qa.test/rest/ppp/active', $request->url());

            return Http::response([['name' => 'qa-gate-user', 'address' => '192.0.2.33', 'service' => 'pppoe']]);
        });

        $this->postJson($base.'/discover', $input)->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.serial', 'QA-GATE-SERIAL')->assertJsonPath('data.username', 'qa-gate-user');
        Http::assertSentCount(2);
        $this->assertDatabaseCount('observed_network_bindings', 0);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
    }

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic gate owner', 'phone' => '+6286200000953', 'password' => Hash::make('synthetic-long-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic gate organization', 'slug' => 'gate-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
        // A bind first validates the caller's real service scope. An absent
        // subscription correctly returns 404 before any integration gate.
        [, , $subscription] = $this->serviceFixture($org);
        $domain = (string) Str::uuid();
        $nas = (string) Str::uuid();
        DB::table('routing_domains')->insert(['id' => $domain, 'organization_id' => $org, 'name' => 'Synthetic gate domain', 'created_at' => now()]);
        DB::table('nas_devices')->insert(['id' => $nas, 'organization_id' => $org, 'domain_id' => $domain,
            'name' => 'Synthetic gate NAS', 'auth_authority' => 'local', 'created_at' => now()]);
        config(['network.enabled' => false, 'network.discovery_enabled' => false, 'network.organization_id' => $org,
            'network.targets' => [$nas => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic']],
            'network.acs' => ['url' => 'https://acs.qa.test', 'paths' => ['serial' => 'Device.Serial', 'username' => 'Device.Username', 'ip_address' => 'Device.IP']],
        ]);

        return ["/api/v1/organizations/$org/network/bindings", [
            'nas_id' => $nas, 'kind' => 'serial', 'value' => 'QA-GATE-SERIAL', 'subscription_id' => $subscription,
            'note' => 'Synthetic gate evidence', 'confirmed' => true,
            'expected_serial' => 'QA-GATE-SERIAL', 'expected_username' => 'qa-gate-user', 'expected_ip' => '192.0.2.33',
        ]];
    }
}
