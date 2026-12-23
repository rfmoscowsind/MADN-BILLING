<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class GenieAcsSerialFreshnessTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_acs_only_discovery_accepts_aged_serial_timestamp_with_fresh_inform(): void
    {
        $base = $this->fixture();
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method());
            $this->assertStringStartsWith('https://acs.qa.test/devices', $request->url());

            return Http::response([[
                '_id' => 'synthetic-aged-serial-device',
                '_lastInform' => now()->toIso8601String(),
                'Device' => ['Serial' => ['_value' => 'QA-AGED-SERIAL', '_timestamp' => now()->subHours(6)->toIso8601String()]],
            ]]);
        });

        $this->postJson($base.'/discover', ['pppoe_source' => 'none', 'device_source' => 'acs', 'kind' => 'serial', 'value' => 'QA-AGED-SERIAL'])
            ->assertOk()
            ->assertJsonPath('data.serial', 'QA-AGED-SERIAL')
            ->assertJsonPath('data.acs_device_id', 'synthetic-aged-serial-device');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('observed_network_bindings', 0);
    }

    public function test_acs_only_discovery_rejects_stale_inform_even_with_matching_serial(): void
    {
        $base = $this->fixture();
        Http::fake(fn () => Http::response([[
            '_id' => 'synthetic-stale-device',
            '_lastInform' => now()->subHours(2)->toIso8601String(),
            'Device' => ['Serial' => ['_value' => 'QA-AGED-SERIAL', '_timestamp' => now()->toIso8601String()]],
        ]]));

        $this->postJson($base.'/discover', ['pppoe_source' => 'none', 'device_source' => 'acs', 'kind' => 'serial', 'value' => 'QA-AGED-SERIAL'])
            ->assertStatus(503);
        Http::assertSentCount(1);
    }

    public function test_acs_only_discovery_rejects_future_serial_timestamp(): void
    {
        $base = $this->fixture();
        Http::fake(fn () => Http::response([[
            '_id' => 'synthetic-future-device',
            '_lastInform' => now()->toIso8601String(),
            'Device' => ['Serial' => ['_value' => 'QA-AGED-SERIAL', '_timestamp' => now()->addMinutes(5)->toIso8601String()]],
        ]]));

        $this->postJson($base.'/discover', ['pppoe_source' => 'none', 'device_source' => 'acs', 'kind' => 'serial', 'value' => 'QA-AGED-SERIAL'])
            ->assertStatus(503);
    }

    private function fixture(): string
    {
        $user = User::create(['name' => 'Synthetic freshness owner', 'phone' => '+6286200000954', 'password' => Hash::make('synthetic-long-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic freshness organization', 'slug' => 'fresh-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
        $this->serviceFixture($org);
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org,
            'network.acs' => ['url' => 'https://acs.qa.test', 'paths' => ['serial' => 'Device.Serial', 'username' => 'Device.Username', 'ip_address' => 'Device.IP']],
        ]);

        return "/api/v1/organizations/$org/network/bindings";
    }
}
