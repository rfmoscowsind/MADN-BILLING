<?php

namespace Tests\Feature;

use App\Domain\Network\NetworkRelease;
use App\Domain\Network\Provisioning;
use App\Domain\Network\RadiusProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class NetworkReleaseTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['pgsql', 'aaa'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $this->assertSame('madn_aaa_test', DB::connection('aaa')->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_unused_cancelled_reservation_releases_without_claiming_device_execution(): void
    {
        [$user,$org,$base,$sub,$intent] = $this->fixture();
        $reference = (string) Str::uuid();
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'cancelled']);
        $this->getJson("$base/network/pools/$intent->pool_id/availability")->assertOk()->assertJsonPath('data.known_used', 1);
        $release = NetworkRelease::confirmAndRelease($org, $sub, 1, $reference, $user->id);
        $this->assertSame('released', $release['status']);
        $this->assertNull($release['disabled_applied_at']);
        $this->assertSame($release, NetworkRelease::confirmAndRelease($org, $sub, 1, $reference, $user->id));
        $this->assertDatabaseCount('network_release_events', 1);
        $this->assertDatabaseHas('network_intents', ['id' => $intent->id, 'ip_address' => '192.0.2.10', 'applied_version' => 0]);
        $event = DB::table('network_release_events')->where('id', $release['release_id'])->first();
        $this->assertSame('never_projected', json_decode($event->released_resources, true)['verification']);
        $this->getJson("$base/network/pools/$intent->pool_id/availability")->assertOk()->assertJsonPath('data.known_used', 0);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_release_requires_fresh_disabled_readbacks_and_preserves_ip_on_failure(): void
    {
        [$user,$org,$base,$sub,$intent] = $this->fixture();
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'terminating']);
        DB::connection('aaa')->table('radgroupreply')->insert(['groupname' => 'release-qa', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '5M/10M']);
        (new RadiusProjection)->apply($intent, 'synthetic-release-password', 'release-qa', true);
        DB::table('network_intents')->where('id', $intent->id)->update(['applied_version' => 1, 'applied_state' => 'disabled', 'applied_at' => now()]);
        DB::table('provisioning_outbox')->where('intent_id', $intent->id)->update(['status' => 'applied', 'reason' => 'readback_verified', 'applied_at' => now()]);
        config(['network.enabled' => true, 'network.organization_id' => $org, 'network.targets' => [$intent->nas_id => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic']]]);
        $disabled = false;
        Http::fake(function ($request) use ($intent, &$disabled) {
            $this->assertSame('GET', $request->method());

            return Http::response(str_contains($request->url(), '/ppp/secret') ? [['.id' => '*A', 'name' => $intent->pppoe_username,
                'service' => 'pppoe', 'remote-address' => $intent->ip_address, 'disabled' => $disabled ? 'true' : 'false', 'comment' => 'madn:'.$intent->id.':v1']] : []);
        });
        $reference = (string) Str::uuid();
        try {
            NetworkRelease::confirmAndRelease($org, $sub, 1, $reference, $user->id);
            $this->fail('Enabled network identity released.');
        } catch (RuntimeException $error) {
            $this->assertSame('router_disabled_readback_failed', $error->getMessage());
        }
        $this->assertDatabaseHas('network_intents', ['id' => $intent->id, 'released_at' => null]);
        $this->assertDatabaseCount('network_release_events', 0);
        $disabled = true;
        $shutdown = DB::table('network_intents')->where('id', $intent->id)->value('applied_at');
        $this->travel(2)->days();
        $release = NetworkRelease::confirmAndRelease($org, $sub, 1, $reference, $user->id);
        $this->assertSame('released', $release['status']);
        $this->assertSame($shutdown, $release['disabled_applied_at']);
        $this->assertSame($release, NetworkRelease::confirmAndRelease($org, $sub, 1, $reference, $user->id));
        $event = DB::table('network_release_events')->where('id', $release['release_id'])->first();
        $this->assertSame($shutdown, json_decode($event->released_resources, true)['disabled_applied_at']);
        $this->assertDatabaseCount('network_release_events', 1);
        $this->getJson("$base/network/pools/$intent->pool_id/availability")->assertOk()->assertJsonPath('data.known_used', 0);
        $next = clone $intent;
        $next->id = (string) Str::uuid();
        $next->pppoe_username = 'next-synthetic';
        Http::fake(fn ($request) => Http::response(str_contains($request->url(), '/ppp/secret')
            ? [['name' => $intent->pppoe_username, 'remote-address' => $intent->ip_address, 'service' => 'pppoe',
                'disabled' => 'true', 'comment' => 'madn:'.$intent->id.':v1']] : []));
        Provisioning::router($org, $intent->nas_id)->assertAddressAvailable($next);
        (new RadiusProjection)->apply($next, 'synthetic-next-password', 'release-qa', true);
        $this->assertDatabaseHas('radreply', ['username' => $next->pppoe_username, 'value' => $intent->ip_address], 'aaa');
        $this->assertDatabaseHas('radcheck', ['username' => $intent->pppoe_username, 'attribute' => 'Auth-Type', 'value' => 'Reject'], 'aaa');
    }

    public function test_ordinary_service_or_unconfirmed_projection_cannot_release(): void
    {
        [$user,$org,,$sub,$intent] = $this->fixture();
        try {
            NetworkRelease::confirmAndRelease($org, $sub, 1, (string) Str::uuid(), $user->id);
            $this->fail('Lifecycle approval required.');
        } catch (RuntimeException $e) {
            $this->assertSame('approved_lifecycle_required', $e->getMessage());
        }
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'terminating']);
        DB::table('provisioning_outbox')->where('intent_id', $intent->id)->update(['status' => 'failed', 'attempts' => 1]);
        try {
            NetworkRelease::confirmAndRelease($org, $sub, 1, (string) Str::uuid(), $user->id);
            $this->fail('Unknown partial projection must retain IP.');
        } catch (RuntimeException $e) {
            $this->assertSame('network_deprovision_not_verified', $e->getMessage());
        }
        $this->assertDatabaseHas('network_intents', ['id' => $intent->id, 'released_at' => null]);
        Http::assertNothingSent();
    }

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic release', 'phone' => '+6286700000001', 'password' => Hash::make('synthetic-long-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic release', 'slug' => 'release-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson("$base/customers", ['name' => 'Synthetic customer', 'segment' => 'residential', 'phone' => null, 'email' => 'synthetic@example.test'])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'QA', 'address' => 'Synthetic address'])->assertCreated()->json('data.id');
        $product = $this->postJson("$base/products", ['code' => 'release-qa', 'name' => 'QA', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe', 'monthly_price_idr' => 100000,
            'download_kbps' => 10000, 'upload_kbps' => 5000, 'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free'])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $domain = $this->postJson("$base/network/domains", ['name' => 'QA'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'QA', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'QA', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1, 'local_profile' => 'release-qa', 'radius_group' => 'release-qa'])->assertCreated()->json('data.id');
        $id = $this->postJson("$base/subscriptions/$sub/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping, 'ip_address' => '192.0.2.10', 'pppoe_username' => 'release-qa'])->assertCreated()->json('data.id');

        return [$user, $org, $base, $sub, DB::table('network_intents')->where('id', $id)->first()];
    }
}
