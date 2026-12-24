<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class NasInventoryTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    public function test_read_only_inventory_retains_unknown_states_and_redacts_opaque_fields(): void
    {
        [, $org, $nas] = $this->fixture();
        $base = "/api/v1/organizations/$org/network/nas/$nas";
        $this->getJson("$base/inventory")->assertOk()->assertJsonPath('data', null);
        $this->router();
        $data = $this->postJson("$base/discovery")->assertCreated()->assertJsonPath('data.stale', false)
            ->assertJsonPath('data.capabilities.routeros_version', '7.20.6')
            ->assertJsonPath('data.capabilities.radius.status', 'unavailable')->assertJsonPath('data.capabilities.radius.use_radius', null)
            ->assertJsonPath('data.capabilities.dhcp.servers', 1)->assertJsonPath('data.capabilities.ipv6.disabled', false)
            ->assertJsonPath('data.profiles.0.local_references', 2)->assertJsonPath('data.profiles.0.has_scripts', true)->json('data');
        $this->assertSame($nas, $data['nas_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $data['digest']);
        $this->assertStringNotContainsString('private-synthetic-note', json_encode($data));
        $this->assertStringNotContainsString('synthetic-script-body', json_encode($data));
        $this->assertStringNotContainsString('password', json_encode($data));
        $this->getJson("$base/inventory")->assertOk()->assertJsonPath('data.id', $data['id']);
        $this->assertFalse(config('network.enabled'));
        $this->getJson("$base/capabilities")->assertOk()->assertJsonPath('data.execution_enabled', false)->assertJsonPath('data.live_state_verified', false);
        $this->assertDatabaseCount('nas_inventory_snapshots', 1);
        $this->assertDatabaseCount('network_profile_operations', 0);
        $this->travel(901)->seconds();
        $this->getJson("$base/inventory")->assertOk()->assertJsonPath('data.stale', true);
        $this->travelBack();
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
        }
    }

    public function test_shared_inventory_requires_full_scope_and_both_permissions(): void
    {
        [, $org, $nas] = $this->fixture();
        $reader = $this->identityUser();
        $this->memberFixture($org, $reader, ['network.read'], ['all' => true]);
        $limited = $this->identityUser();
        $this->memberFixture($org, $limited, ['network.read', 'network.manage'], ['all' => false, 'nas_ids' => [$nas]]);
        $base = "/api/v1/organizations/$org/network/nas/$nas";
        Http::fake();
        $this->identitySignIn($reader);
        $this->getJson("$base/inventory")->assertForbidden();
        $this->identitySignIn($limited);
        $this->getJson("$base/inventory")->assertForbidden();
        $this->postJson("$base/discovery")->assertForbidden();
        $this->assertDatabaseCount('nas_inventory_snapshots', 0);
        Http::assertNothingSent();
    }

    public function test_session_revocation_during_read_prevents_persistence_and_response(): void
    {
        [$owner, $org, $nas] = $this->fixture();
        $changed = false;
        $this->router(function () use ($owner, &$changed): void {
            if (! $changed) {
                DB::table('users')->where('id', $owner->id)->increment('auth_version');
                $changed = true;
            }
        });
        $this->postJson("/api/v1/organizations/$org/network/nas/$nas/discovery")->assertUnauthorized();
        $this->assertDatabaseCount('nas_inventory_snapshots', 0);
    }

    public function test_read_failure_and_unknown_nas_do_not_create_inventory(): void
    {
        [, $org, $nas] = $this->fixture();
        $base = "/api/v1/organizations/$org/network/nas";
        Http::fake(fn () => Http::response([], 503));
        $this->getJson($base.'/'.Str::uuid().'/inventory')->assertNotFound();
        Http::assertNothingSent();
        $this->postJson("$base/$nas/discovery")->assertStatus(503);
        $this->assertDatabaseCount('nas_inventory_snapshots', 0);
    }

    private function fixture(): array
    {
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $base = "/api/v1/organizations/$org";
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic inventory domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic inventory NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org,
            'network.targets' => [$nas => ['url' => 'https://synthetic.qa.test', 'username' => 'synthetic', 'password' => 'synthetic']]]);

        return [$owner, $org, $nas];
    }

    private function router(?callable $duringRead = null): void
    {
        Http::fake(function ($request) use ($duringRead) {
            $this->assertSame('GET', $request->method());
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/rest/system/resource' && $duringRead) {
                $duringRead();
            }

            return Http::response(match ($path) {
                '/rest/system/resource' => ['version' => '7.20.6', 'board-name' => 'CHR', 'architecture-name' => 'x86_64'],
                '/rest/ppp/profile' => [['.id' => '*A', 'name' => 'synthetic-external', 'rate-limit' => '5M/10M', 'local-address' => '192.0.2.1',
                    'parent-queue' => 'none', 'comment' => 'private-synthetic-note', 'on-up' => ':log info "synthetic-script-body"']],
                '/rest/ppp/secret' => [['profile' => 'synthetic-external'], ['profile' => 'synthetic-external']],
                '/rest/ppp/aaa' => [],
                '/rest/ip/dhcp-server' => [['.id' => '*B']],
                '/rest/ipv6/settings' => ['disable-ipv6' => 'false'],
                default => throw new \RuntimeException('Unexpected inventory menu'),
            }, $path === '/rest/ppp/aaa' ? 403 : 200);
        });
    }
}
