<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NetworkRateLimitTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->freezeTime();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_noc_and_optical_have_independent_declared_limits_and_expire(): void
    {
        $base = $this->signedInOrganization();
        for ($i = 0; $i < 60; $i++) {
            $this->get($base.'/noc/nas', ['Accept' => 'application/json'])->assertOk();
        }
        $this->get($base.'/noc/nas', ['Accept' => 'application/json'])->assertStatus(429)->assertHeader('Retry-After');

        // Exhausting NOC must not consume the optical group's allowance.
        for ($i = 0; $i < 30; $i++) {
            $this->postJson($base.'/network/optical/calculate', $this->scenario())->assertOk();
        }
        $this->postJson($base.'/network/optical/calculate', $this->scenario())->assertStatus(429)->assertHeader('Retry-After');
        $this->get('/api/v1/me', ['Accept' => 'application/json'])->assertOk();

        $this->travel(61)->seconds();
        $this->get($base.'/noc/nas', ['Accept' => 'application/json'])->assertOk();
        $this->postJson($base.'/network/optical/calculate', $this->scenario())->assertOk();
        Http::assertNothingSent();
    }

    public function test_distinct_network_groups_still_share_the_outer_120_request_limit(): void
    {
        $base = $this->signedInOrganization();
        for ($i = 0; $i < 60; $i++) {
            $this->get($base.'/noc/nas', ['Accept' => 'application/json'])->assertOk();
        }
        for ($i = 0; $i < 30; $i++) {
            $this->postJson($base.'/network/optical/calculate', $this->scenario())->assertOk();
        }
        for ($i = 0; $i < 30; $i++) {
            $this->get($base.'/network/topologies', ['Accept' => 'application/json'])->assertOk();
        }

        // A route without a child limiter proves the aggregate ceiling remains.
        $this->get('/api/v1/me', ['Accept' => 'application/json'])->assertStatus(429)->assertHeader('Retry-After');
        $this->travel(61)->seconds();
        $this->get('/api/v1/me', ['Accept' => 'application/json'])->assertOk();
        Http::assertNothingSent();
    }

    private function signedInOrganization(): string
    {
        $user = User::create([
            'name' => 'Synthetic rate-limit operator',
            'phone' => '+62864'.random_int(10000000, 99999999),
            'password' => Hash::make('synthetic-rate-limit-password'),
        ]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $organization = DB::table('organizations')->insertGetId([
            'name' => 'Synthetic rate-limit organization',
            'slug' => 'rate-limit-'.Str::lower(Str::random(12)),
        ]);
        DB::table('organization_memberships')->insert([
            'organization_id' => $organization, 'user_id' => $user->id, 'is_owner' => true,
        ]);
        $this->actingAs($user)->withSession([
            'auth_version' => $user->auth_version, 'mfa_authenticated' => false,
        ]);

        return "/api/v1/organizations/$organization";
    }

    private function scenario(): array
    {
        return [
            'wavelength_nm' => 1490, 'direction' => 'downstream', 'tx_dbm' => 0,
            'receiver_min_dbm' => -30, 'receiver_max_dbm' => -8, 'required_margin_db' => 3, 'root' => 'olt',
            'nodes' => [['id' => 'olt', 'kind' => 'root'], ['id' => 'onu', 'kind' => 'terminal']],
            'links' => [['from' => 'olt', 'port' => 'out', 'to' => 'onu', 'loss_db' => 20]],
        ];
    }
}
