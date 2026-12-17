<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NetworkPlanTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_reserved_ip_and_blocked_dual_target_intent_require_commercial_gate(): void
    {
        $owner = $this->user('+6286200000501');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $network = $this->networkFixture($base, $product);
        $path = "$base/subscriptions/$sub/network-intent";
        $input = [...$network, 'ip_address' => '192.168.100.5', 'pppoe_username' => 'qa-new'];
        $this->postJson($path, $input)->assertConflict();

        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'Synthetic promotion',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $this->postJson($path, [...$input, 'ip_address' => '192.168.100.0'])->assertUnprocessable();
        $this->postJson($path, [...$input, 'ip_address' => '192.168.100.255'])->assertUnprocessable();
        $this->postJson($path, [...$input, 'ip_address' => '192.168.101.5'])->assertUnprocessable();
        $exclusion = ['pool_id' => $network['pool_id'], 'network' => '192.168.100.1/32', 'reason' => 'Gateway'];
        $this->postJson("$base/network/exclusions", $exclusion)->assertCreated();
        $this->postJson("$base/network/exclusions", $exclusion)->assertConflict();
        $this->postJson("$base/network/exclusions", [...$exclusion, 'network' => '192.168.101.1/32'])->assertUnprocessable();
        $this->postJson($path, [...$input, 'ip_address' => '192.168.100.1'])->assertConflict();
        $id = $this->postJson($path, [...$input, 'desired_state' => 'active'])->assertCreated()
            ->assertJsonPath('data.desired_state', 'disabled')->assertJsonPath('data.auth_authority', 'local')->json('data.id');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("$base/network/exclusions", [...$exclusion, 'network' => '192.168.100.4/30'])->assertConflict();
        $this->postJson($path, [...$input, 'ip_address' => '192.168.100.6'])->assertConflict();
        $manifest = $this->getJson("$base/network/intents/$id/manifest")->assertOk()->assertJsonPath('data.plan_only', true)->json('data.targets');
        $observed = array_map(fn ($target) => [...$target, 'observed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP')], $manifest);
        $this->postJson("$base/network/intents/$id/reconcile-preview", ['observations' => $observed])->assertOk()
            ->assertJsonPath('data.applied_verified', false)->assertJsonPath('data.rows.0.status', 'match')->assertJsonPath('data.rows.1.status', 'match');
        $observed[1]['disabled'] = false;
        $this->postJson("$base/network/intents/$id/reconcile-preview", ['observations' => $observed])->assertOk()
            ->assertJsonPath('data.rows.1.status', 'drift')->assertJsonPath('data.rows.1.different_fields.0', 'disabled');
        $this->postJson("$base/network/intents/$id/reconcile-preview", ['observations' => []])->assertOk()
            ->assertJsonPath('data.rows.0.status', 'unknown')->assertJsonPath('data.rows.1.status', 'unknown');
        $this->getJson("$base/network/outbox")->assertOk()->assertJsonCount(2, 'data.data');
        $this->assertSame(2, DB::table('provisioning_outbox')->where('status', 'blocked')->count());
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation', 'activated_at' => null]);

        $row = DB::table('subscriptions')->where('id', $sub)->first();
        $another = $this->postJson("$base/customers/$row->customer_id/locations/$row->location_id/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');
        $newOrder = $this->postJson("$base/subscriptions/$another/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'Synthetic promotion',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$newOrder/approve", ['expected_version' => 1])->assertOk();
        $otherPath = "$base/subscriptions/$another/network-intent";
        $this->postJson($otherPath, [...$input, 'pppoe_username' => 'qa-other'])->assertConflict();
        $this->postJson($otherPath, [...$input, 'ip_address' => '192.168.100.6'])->assertConflict();
        $this->assertDatabaseCount('network_intents', 1);
        $this->assertDatabaseCount('provisioning_outbox', 2);

        $observations = [
            ['nas_id' => $network['nas_id'], 'pppoe_username' => 'qa-new', 'ip_address' => '192.168.100.5', 'observed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP')],
            ['nas_id' => $network['nas_id'], 'pppoe_username' => 'other-name', 'ip_address' => '192.168.100.6', 'observed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP')],
            ['nas_id' => $network['nas_id'], 'pppoe_username' => 'duplicate-ip', 'ip_address' => '192.168.100.6', 'observed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP')],
            ['nas_id' => $network['nas_id'], 'pppoe_username' => 'unmapped', 'ip_address' => '192.168.100.7', 'observed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP')],
            ['nas_id' => $network['nas_id'], 'pppoe_username' => 'old', 'ip_address' => '192.168.100.8', 'observed_at' => now()->subHour()->format('Y-m-d\TH:i:sP')],
        ];
        $this->postJson("$base/network/migration-preview", ['observations' => $observations])->assertOk()
            ->assertJsonPath('data.preview_only', true)->assertJsonPath('data.rows.0.status', 'candidate')
            ->assertJsonPath('data.rows.0.candidate_intent_id', $id)->assertJsonPath('data.rows.1.status', 'conflict')
            ->assertJsonPath('data.rows.2.status', 'conflict')->assertJsonPath('data.rows.3.status', 'unbound')
            ->assertJsonPath('data.rows.4.status', 'stale');
        $snapshot = ['request_id' => (string) Str::uuid(), 'source' => 'Synthetic NAS inventory', 'observations' => [$observations[0]]];
        $batch = $this->postJson("$base/network/migration-batches", $snapshot)->assertCreated()
            ->assertJsonPath('data.preview.rows.0.status', 'candidate')->json('data.id');
        $this->postJson("$base/network/migration-batches", $snapshot)->assertOk()->assertJsonPath('data.id', $batch);
        $this->postJson("$base/network/migration-batches/$batch/review", ['note' => 'Checked supplied snapshot only'])->assertOk();
        $this->postJson("$base/network/migration-batches/$batch/review", ['note' => 'Different review'])->assertConflict();
        $this->getJson("$base/network/migration-batches")->assertOk()->assertJsonCount(1, 'data.data');
        $late = $this->postJson("$base/network/migration-batches", [...$snapshot, 'request_id' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $this->travel(16)->minutes();
        $this->postJson("$base/network/migration-batches/$late/review", ['note' => 'Too late'])->assertConflict();
        $this->travelBack();
        $this->assertDatabaseCount('network_intents', 1);
        $this->assertSame(2, DB::table('provisioning_outbox')->where('status', 'blocked')->count());
    }

    public function test_pool_overlap_and_scope_are_enforced(): void
    {
        $owner = $this->user('+6286200000502');
        $other = $this->user('+6286200000503');
        $org = $this->organization($owner);
        $foreignOrg = $this->organization($other);
        $base = "/api/v1/organizations/$org/network";
        $this->signIn($other);
        $foreign = $this->postJson("/api/v1/organizations/$foreignOrg/network/domains", ['name' => 'Foreign'])->assertCreated()->json('data.id');
        $this->signIn($owner);
        $domain = $this->postJson("$base/domains", ['name' => 'Default'])->assertCreated()->json('data.id');
        $second = $this->postJson("$base/domains", ['name' => 'Separate'])->assertCreated()->json('data.id');
        $this->postJson("$base/nas", ['name' => 'Foreign', 'domain_id' => $foreign, 'auth_authority' => 'local'])->assertNotFound();
        $this->postJson("$base/pools", ['name' => 'LAN', 'domain_id' => $domain, 'network' => '192.168.100.0/24'])->assertCreated();
        $this->postJson("$base/pools", ['name' => 'Overlap', 'domain_id' => $domain, 'network' => '192.168.100.128/25'])->assertConflict();
        $this->postJson("$base/pools", ['name' => 'Bad base', 'domain_id' => $domain, 'network' => '192.168.100.1/24'])->assertUnprocessable();
        $this->postJson("$base/pools", ['name' => 'Separate', 'domain_id' => $second, 'network' => '192.168.100.0/24'])->assertCreated();
        $this->getJson("$base/domains")->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson("/api/v1/organizations/$foreignOrg/network/domains")->assertNotFound();

        $reader = $this->user('+6286200000504');
        $orgBase = "/api/v1/organizations/$org";
        $role = $this->postJson("$orgBase/roles", ['name' => 'Network reader', 'permissions' => ['network.read']])->assertCreated()->json('data.id');
        $this->postJson("$orgBase/members", ['user_id' => $reader->id, 'role_ids' => [$role]])->assertCreated();
        $this->signIn($reader);
        $this->getJson("$base/pools")->assertOk();
        $this->postJson("$base/domains", ['name' => 'Denied'])->assertForbidden();
    }

    public function test_before_install_fee_requires_actual_verified_allocation_before_planning(): void
    {
        $owner = $this->user('+6286200000505');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $network = $this->networkFixture($base, $product);
        $path = "$base/subscriptions/$sub/network-intent";
        $plan = [...$network, 'ip_address' => '192.168.100.9', 'pppoe_username' => 'qa-paid'];
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $this->postJson($path, $plan)->assertConflict();
        $invoice = $this->postJson("$base/installation-orders/$order/invoice", [
            'due_on' => now('Asia/Jakarta')->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->postJson($path, $plan)->assertConflict();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'QA-NETWORK-PAID', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertCreated();
        $this->postJson($path, $plan)->assertCreated()->assertJsonPath('data.desired_state', 'disabled');
        $this->assertSame(2, DB::table('provisioning_outbox')->where('status', 'blocked')->count());
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'activated_at' => null, 'status' => 'pending_installation']);
    }

    public function test_ipv6_prefix_planning_enforces_domain_and_nonoverlap_without_network_writes(): void
    {
        $owner = $this->user('+6286200000506');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $network = $this->networkFixture($base, $product);
        $domain = DB::table('nas_devices')->where('id', $network['nas_id'])->value('domain_id');
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'Synthetic QA',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $intent = $this->postJson("$base/subscriptions/$sub/network-intent", [
            ...$network, 'ip_address' => '192.168.100.5', 'pppoe_username' => 'qa-ipv6',
        ])->assertCreated()->json('data.id');
        $path = "$base/network/ipv6-pools";
        $input = ['name' => 'QA IPv6', 'domain_id' => $domain, 'network' => '2001:0db8:100::/48', 'delegation_length' => 56];
        $pool = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.network', '2001:db8:100::/48')->json('data.id');
        $this->postJson($path, [...$input, 'name' => 'Overlap', 'network' => '2001:db8:100:100::/56'])->assertConflict();
        $this->postJson($path, [...$input, 'name' => 'Host bits', 'network' => '2001:db8:100::1/48'])->assertUnprocessable();
        $this->postJson($path, [...$input, 'name' => 'Multicast', 'network' => 'ff00::/48'])->assertUnprocessable();
        $this->postJson($path, [...$input, 'name' => 'Invalid length', 'network' => '2001:db8:200::/64'])->assertUnprocessable();
        $reserve = "$base/network/ipv6-reservations";
        $exclude = ['pool_id' => $pool, 'kind' => 'excluded', 'network' => '2001:db8:100:100::/56', 'reason' => 'External QA'];
        $this->postJson($reserve, $exclude)->assertCreated();
        $data = ['pool_id' => $pool, 'kind' => 'delegated', 'intent_id' => $intent, 'network' => '2001:db8:100:200::/56', 'reason' => 'QA'];
        $this->postJson($reserve, [...$data, 'network' => '2001:db8:100:100::/56'])->assertConflict();
        $this->postJson($reserve, [...$data, 'network' => '2001:db8:200::/56'])->assertUnprocessable();
        $this->postJson($reserve, [...$data, 'network' => '2001:db8:100:200::/64'])->assertUnprocessable();
        $this->postJson($reserve, $data)->assertCreated();
        $this->postJson($reserve, [...$data, 'network' => '2001:db8:100:300::/56'])->assertConflict();
        $this->postJson($reserve, [...$exclude, 'network' => '2001:db8:100:200::1/128'])->assertConflict();
        $anotherDomain = $this->postJson("$base/network/domains", ['name' => 'Separate IPv6'])->assertCreated()->json('data.id');
        $separate = $this->postJson($path, [...$input, 'domain_id' => $anotherDomain])->assertCreated()->json('data.id');
        $this->postJson($reserve, [...$data, 'pool_id' => $separate])->assertConflict();
        $this->getJson($reserve)->assertOk()->assertJsonCount(2, 'data.data');
        $this->assertDatabaseCount('provisioning_outbox', 2);
        $this->assertDatabaseHas('network_intents', ['id' => $intent, 'version' => 1, 'desired_state' => 'disabled']);
        $this->assertDatabaseCount('network_credentials', 0);
        $other = $this->user('+6286200000507');
        $otherOrg = $this->organization($other);
        $this->signIn($other);
        $this->getJson($reserve)->assertNotFound();
        $this->postJson("/api/v1/organizations/$otherOrg/network/ipv6-reservations", $data)->assertNotFound();
    }

    public function test_ipv4_availability_counts_union_and_suggests_only_inventory_addresses(): void
    {
        $owner = $this->user('+6286200000511');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $network = $this->networkFixture($base, $product);
        $pool = $network['pool_id'];
        $path = "$base/network/pools/$pool/availability";
        $this->getJson($path)->assertOk()->assertJsonPath('data.capacity', 254)->assertJsonPath('data.known_used', 0)
            ->assertJsonPath('data.remaining', 254)->assertJsonPath('data.next_ip', '192.168.100.1');
        $this->postJson("$base/network/exclusions", ['pool_id' => $pool, 'network' => '192.168.100.0/30', 'reason' => 'Reserved'])->assertCreated();
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'Synthetic QA',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $this->postJson("$base/subscriptions/$sub/network-intent", [
            ...$network, 'ip_address' => '192.168.100.5', 'pppoe_username' => 'qa-ipam',
        ])->assertCreated();
        $fixture = ['organization_id' => $org, 'nas_id' => $network['nas_id'], 'note' => 'Synthetic observed inventory',
            'bound_by' => $owner->id, 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('observed_network_bindings')->insert([...$fixture, 'id' => (string) Str::uuid(), 'subscription_id' => $sub,
            'pppoe_username' => 'qa-ipam', 'serial' => 'QA-S1', 'acs_device_id' => 'QA-D1', 'observed_ip' => '192.168.100.5']);
        $row = DB::table('subscriptions')->where('id', $sub)->first();
        $other = $this->postJson("$base/customers/$row->customer_id/locations/$row->location_id/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');
        $binding = (string) Str::uuid();
        DB::table('observed_network_bindings')->insert([...$fixture, 'id' => $binding, 'subscription_id' => $other,
            'pppoe_username' => 'qa-ipam-other', 'serial' => 'QA-S2', 'acs_device_id' => 'QA-D2', 'observed_ip' => '192.168.100.4']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.known_used', 5)->assertJsonPath('data.remaining', 249)
            ->assertJsonPath('data.next_ip', '192.168.100.6')->assertJsonPath('data.inventory_only', true);
        DB::table('observed_network_bindings')->where('id', $binding)->update(['released_at' => now()]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.known_used', 4)->assertJsonPath('data.next_ip', '192.168.100.4');
        $domain = DB::table('nas_devices')->where('id', $network['nas_id'])->value('domain_id');
        $wide = $this->postJson("$base/network/pools", ['name' => 'Wide', 'domain_id' => $domain, 'network' => '10.0.0.0/8'])->assertCreated()->json('data.id');
        $this->postJson("$base/network/exclusions", ['pool_id' => $wide, 'network' => '10.0.0.0/8', 'reason' => 'Full range excluded'])->assertCreated();
        $this->getJson("$base/network/pools/$wide/availability")->assertOk()->assertJsonPath('data.capacity', 16777214)
            ->assertJsonPath('data.remaining', 0)->assertJsonPath('data.next_ip', null);
        $dynamic = $this->postJson("$base/network/pools", ['name' => 'Dynamic', 'domain_id' => $domain, 'network' => '198.51.100.0/24',
            'allocation_mode' => 'dynamic_pppoe', 'dynamic_nas_id' => $network['nas_id'], 'external_pool_name' => 'qa-pool'])->assertCreated()->json('data.id');
        $this->getJson("$base/network/pools/$dynamic/availability")->assertOk()->assertJsonPath('data.capacity', 254)
            ->assertJsonPath('data.remaining', null)->assertJsonPath('data.next_ip', null)->assertJsonPath('data.known_used', null);
        $outsider = $this->user('+6286200000512');
        $foreign = $this->organization($outsider);
        $this->signIn($outsider);
        $this->getJson("/api/v1/organizations/$foreign/network/pools/$pool/availability")->assertNotFound();
        $this->assertDatabaseCount('network_intents', 1);
        $this->assertDatabaseCount('provisioning_outbox', 2);
    }

    private function networkFixture(string $base, string $product): array
    {
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic routing domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic pool', 'domain_id' => $domain, 'network' => '192.168.100.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", [
            'nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1, 'local_profile' => 'existing-qa-profile', 'radius_group' => 'existing-qa-group',
        ])->assertCreated()->json('data.id');

        return ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping];
    }

    private function subscriptionFixture(string $base, string $code = 'test'): array
    {
        [$customer, $location] = $this->locationFixture($base);
        $product = $this->postJson("$base/products", ['code' => $code, ...$this->terms()])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');

        return [$sub, $product];
    }

    private function terms(): array
    {
        return [
            'name' => 'Synthetic internet', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install', 'available' => true,
        ];
    }

    private function locationFixture(string $base): array
    {
        $customer = $this->postJson("$base/customers", [
            'name' => 'Synthetic', 'segment' => 'residential', 'phone' => null, 'email' => null,
        ])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", [
            'label' => 'Test site', 'address' => 'Synthetic address',
        ])->assertCreated()->json('data.id');

        return [$customer, $location];
    }

    private function user(string $phone): User
    {
        $user = User::create(['name' => 'Synthetic', 'phone' => $phone, 'password' => Hash::make('test-password-long')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function organization(User $owner): int
    {
        $id = DB::table('organizations')->insertGetId(['name' => 'Synthetic', 'slug' => 'customer-'.bin2hex(random_bytes(6))]);
        DB::table('organization_memberships')->insert(['organization_id' => $id, 'user_id' => $owner->id, 'is_owner' => true]);

        return $id;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }
}
