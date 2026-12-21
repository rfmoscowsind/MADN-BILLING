<?php

namespace Tests\Feature;

use App\Domain\Network\ManagedNetworkProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class ManagedNetworkProfileTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected $connectionsToTransact = ['pgsql', 'aaa'];

    public function test_managed_create_readback_replay_and_explicit_reconcile(): void
    {
        [$owner, $org, $nas, $mapping] = $this->fixture();
        $remote = [];
        $writes = 0;
        $this->router($remote, $writes);
        $base = "/api/v1/organizations/$org";
        $op = (object) $this->postJson("$base/network/mappings/$mapping/profile-preview", [
            'request_id' => (string) Str::uuid(), 'mode' => 'create', 'reason' => 'Synthetic managed profile',
        ])->assertCreated()->json('data');
        $this->assertSame('preview', $op->status);
        $this->assertSame(0, $writes);
        $this->postJson("$base/network/profile-operations/$op->id/confirm", ['expected_preview_sha256' => $op->preview_sha256, 'confirmed' => true])
            ->assertOk()->assertJsonPath('data.status', 'queued');
        $this->getJson("$base/network/profile-operations")->assertOk()->assertJsonCount(1, 'data.data');
        $this->assertSame(['applied' => 1, 'failed' => 0], ManagedNetworkProfiles::sync($org, 5));
        $this->assertSame(1, $writes);
        $this->assertSame(['applied' => 0, 'failed' => 0], ManagedNetworkProfiles::sync($org, 5));
        $this->assertDatabaseHas('managed_network_profiles', ['mapping_id' => $mapping, 'version' => 1, 'applied_version' => 1]);
        $this->assertDatabaseHas('radgroupreply', ['groupname' => 'synthetic-profile', 'attribute' => 'Mikrotik-Rate-Limit', 'value' => '5000000/10000000'], 'aaa');
        $this->assertDatabaseHas('madn_managed_profiles', ['mapping_id' => $mapping, 'version' => 1], 'aaa');
        $remote[0]['rate-limit'] = '1M/1M';
        $repair = ManagedNetworkProfiles::preview($org, $mapping, 'reconcile', (string) Str::uuid(), 'Explicit reviewed profile correction', $owner->id);
        $this->assertSame(2, $repair->version);
        $this->assertSame(1, $writes);
        ManagedNetworkProfiles::confirm($org, $repair->id, $repair->preview_sha256, $owner->id);
        $this->assertSame(['applied' => 1, 'failed' => 0], ManagedNetworkProfiles::sync($org, 5));
        $this->assertSame(2, $writes);
        $this->assertSame('5000000/10000000', $remote[0]['rate-limit']);
        $this->assertDatabaseHas('managed_network_profiles', ['mapping_id' => $mapping, 'version' => 2, 'applied_version' => 2]);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_adoption_preserves_external_fields_and_requires_unchanged_preview(): void
    {
        [$owner, $org, $nas, $mapping] = $this->fixture();
        $remote = [['.id' => '*1', 'name' => 'synthetic-profile', 'rate-limit' => '5M/10M', 'local-address' => '192.0.2.1',
            'comment' => 'Existing external profile', 'dns-server' => '192.0.2.53']];
        DB::connection('aaa')->table('radgroupreply')->insert(['groupname' => 'synthetic-profile', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '5M/10M']);
        $writes = 0;
        $this->router($remote, $writes);
        $op = ManagedNetworkProfiles::preview($org, $mapping, 'adopt', (string) Str::uuid(), 'Explicit adoption', $owner->id);
        $remote[0]['rate-limit'] = '6M/10M';
        try {
            ManagedNetworkProfiles::confirm($org, $op->id, $op->preview_sha256, $owner->id);
            $this->fail('Changed preview accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('profile_preview_changed', $error->getMessage());
        }
        $this->assertSame(0, $writes);
        $remote[0]['rate-limit'] = '5M/10M';
        ManagedNetworkProfiles::confirm($org, $op->id, $op->preview_sha256, $owner->id);
        $this->assertSame(['applied' => 1, 'failed' => 0], ManagedNetworkProfiles::sync($org, 5));
        $this->assertSame('192.0.2.53', $remote[0]['dns-server']);
        $this->assertSame('5M/10M', $remote[0]['rate-limit']);
        $this->assertSame("Existing external profile\n".ManagedNetworkProfiles::tag($mapping, 1), $remote[0]['comment']);
        $this->assertDatabaseHas('radgroupreply', ['groupname' => 'synthetic-profile', 'value' => '5M/10M'], 'aaa');
        $this->assertSame(1, $writes);
    }

    public function test_profile_scripts_require_separate_review_before_any_adoption(): void
    {
        [$owner, $org, , $mapping] = $this->fixture();
        $remote = [['.id' => '*1', 'name' => 'synthetic-profile', 'rate-limit' => '5M/10M', 'local-address' => '192.0.2.1',
            'comment' => 'External note', 'on-up' => ':log info "synthetic profile script"']];
        $writes = 0;
        $this->router($remote, $writes);
        try {
            ManagedNetworkProfiles::preview($org, $mapping, 'adopt', (string) Str::uuid(), 'Synthetic external profile', $owner->id);
            $this->fail('Script-bearing profile requires a separate adapter contract.');
        } catch (RuntimeException $error) {
            $this->assertSame('router_profile_requires_separate_review', $error->getMessage());
        }
        $this->assertSame(0, $writes);
        $this->assertDatabaseCount('network_profile_operations', 0);
    }

    public function test_capability_gate_keeps_operation_durable_without_device_writes(): void
    {
        [$owner, $org, $nas, $mapping] = $this->fixture();
        $remote = [];
        $writes = 0;
        $this->router($remote, $writes);
        $op = ManagedNetworkProfiles::preview($org, $mapping, 'create', (string) Str::uuid(), 'Synthetic staged operation', $owner->id);
        ManagedNetworkProfiles::confirm($org, $op->id, $op->preview_sha256, $owner->id);
        config(["network.targets.$nas.profile_management_verified" => false]);
        $this->assertSame(['applied' => 0, 'failed' => 1], ManagedNetworkProfiles::sync($org, 5));
        $this->assertSame(0, $writes);
        $this->assertDatabaseHas('network_profile_operations', ['id' => $op->id, 'status' => 'failed', 'attempts' => 1]);
        $this->assertDatabaseHas('managed_network_profiles', ['mapping_id' => $mapping, 'applied_version' => 0]);
    }

    private function router(array &$remote, int &$writes): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$remote, &$writes) {
            if (str_contains($request->url(), '/ppp/secret')) {
                $this->assertSame('GET', $request->method());

                return Http::response([]);
            }
            $this->assertStringContainsString('/ppp/profile', $request->url());
            if ($request->method() === 'GET') {
                return Http::response($remote);
            }
            $writes++;
            if ($request->method() === 'PUT') {
                $remote = [['.id' => '*1', ...$request->data()]];
            } else {
                $this->assertSame('PATCH', $request->method());
                $remote[0] = [...$remote[0], ...$request->data()];
            }

            return Http::response($remote[0]);
        });
    }

    private function fixture(): array
    {
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $this->assertSame('madn_aaa_test', DB::connection('aaa')->getDatabaseName());
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [, , , $product] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic profiles'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-profile', 'radius_group' => 'synthetic-profile'])->assertCreated()->json('data.id');
        config(['network.enabled' => true, 'network.organization_id' => $org, 'network.targets' => [$nas => [
            'url' => 'https://synthetic.qa.test', 'username' => 'synthetic', 'password' => 'synthetic',
            'ppp_local_address' => '192.0.2.1', 'profile_management_verified' => true,
        ]]]);

        return [$owner, $org, $nas, $mapping];
    }
}
