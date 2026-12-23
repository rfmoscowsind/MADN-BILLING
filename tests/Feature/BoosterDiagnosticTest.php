<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class BoosterDiagnosticTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_booster_is_paid_first_and_catalog_is_admin_only(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $service = $this->activeService($org, 'boost-a', '192.0.2.31');
        $product = $this->boosterProduct($org, 'boost-10m', 10000, 5000, 15000, 24);

        $portal = $this->identityUser();
        $binding = $this->bind($org, $service['customer'], $portal->id);

        $outsider = $this->identityUser();
        $this->identitySignIn($outsider);
        $this->getJson("/api/v1/organizations/$org/booster-products")->assertNotFound();

        $this->identitySignIn($owner);
        $reader = $this->identityUser();
        $this->memberFixture($org, $reader, ['boosters.read']);
        $this->identitySignIn($reader);
        $this->getJson("/api/v1/organizations/$org/booster-products")->assertOk()->assertJsonPath('data.total', 1);
        $this->postJson("/api/v1/organizations/$org/booster-products", [])->assertForbidden();

        $this->identitySignIn($portal);
        $base = "/api/v1/me/portal/$binding/services/{$service['sub']}";
        $this->getJson("$base/booster-options")->assertOk()
            ->assertJsonPath('data.effective.download_kbps', 10000)
            ->assertJsonPath('data.effective.booster_id', null)
            ->assertJsonPath('data.products.0.id', $product);

        $requestId = (string) Str::uuid();
        $order = $this->postJson("$base/booster-orders", ['request_id' => $requestId, 'booster_product_id' => $product])
            ->assertCreated()->assertJsonPath('data.status', 'awaiting_payment')->json('data');
        $invoice = DB::table('invoices')->where('organization_id', $org)->where('id', $order['invoice_id'])->first();
        $this->assertSame('booster', $invoice->kind);
        $this->assertNull($invoice->paid_at);

        // Replay returns the same order, a second pending order is refused.
        $this->postJson("$base/booster-orders", ['request_id' => $requestId, 'booster_product_id' => $product])
            ->assertOk()->assertJsonPath('data.id', $order['id']);
        $this->postJson("$base/booster-orders", ['request_id' => (string) Str::uuid(), 'booster_product_id' => $product])
            ->assertStatus(409);
        // Unpaid booster never changes the effective speed.
        $this->getJson("$base/booster-options")->assertOk()->assertJsonPath('data.effective.download_kbps', 10000);

        // Another portal binding cannot read or order this subscription.
        $other = $this->identityUser();
        $this->identitySignIn($owner);
        $otherService = $this->serviceFixture($org);
        $otherBinding = $this->bind($org, $otherService[0], $other->id);
        $this->identitySignIn($other);
        $this->getJson("/api/v1/me/portal/$otherBinding/services/{$service['sub']}/booster-options")->assertNotFound();
        $this->postJson("/api/v1/me/portal/$otherBinding/services/{$service['sub']}/booster-orders",
            ['request_id' => (string) Str::uuid(), 'booster_product_id' => $product])->assertNotFound();

        // Verified payment through the normal path activates the booster.
        $this->identitySignIn($owner);
        $this->postJson("/api/v1/organizations/$org/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice->id], 'amount_idr' => 15000,
            'method' => 'cash', 'reference' => 'synthetic-'.Str::uuid(), 'confirmed' => true,
        ])->assertCreated();
        $active = DB::table('booster_orders')->where('organization_id', $org)->where('id', $order['id'])->first();
        $this->assertSame('active', $active->status);
        $this->assertNotNull($active->starts_at);
        $this->assertSame(24, (int) round(\Carbon\CarbonImmutable::parse($active->starts_at)->diffInHours(\Carbon\CarbonImmutable::parse($active->expires_at))));

        $this->identitySignIn($portal);
        $this->getJson("$base/booster-options")->assertOk()
            ->assertJsonPath('data.effective.download_kbps', 10000)
            ->assertJsonPath('data.effective.upload_kbps', 5000)
            ->assertJsonPath('data.effective.booster_id', $order['id']);
        Http::assertNothingSent();
    }

    public function test_booster_expiry_restores_the_current_base_policy(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $service = $this->activeService($org, 'boost-b', '192.0.2.32');
        $product = $this->boosterProduct($org, 'boost-40m', 40000, 20000, 25000, 12);
        $portal = $this->identityUser();
        $binding = $this->bind($org, $service['customer'], $portal->id);
        $this->identitySignIn($portal);
        $base = "/api/v1/me/portal/$binding/services/{$service['sub']}";
        $order = $this->postJson("$base/booster-orders", ['request_id' => (string) Str::uuid(), 'booster_product_id' => $product])
            ->assertCreated()->json('data');

        $this->identitySignIn($owner);
        $this->postJson("/api/v1/organizations/$org/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$order['invoice_id']], 'amount_idr' => 25000,
            'method' => 'cash', 'reference' => 'synthetic-'.Str::uuid(), 'confirmed' => true,
        ])->assertCreated();
        $effective = DB::table('booster_orders')->where('organization_id', $org)->where('id', $order['id'])->first();
        $this->assertSame('active', $effective->status);

        // Base package changes while the booster runs.
        $this->postJson("/api/v1/organizations/$org/products/{$service['product']}/revisions", [
            'expected_revision' => 1, 'name' => 'Synthetic internet v2', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 20000, 'upload_kbps' => 10000,
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install', 'available' => true,
        ])->assertCreated();

        $this->identitySignIn($portal);
        $this->getJson("$base/booster-options")->assertOk()
            ->assertJsonPath('data.effective.base_revision', 2)
            ->assertJsonPath('data.effective.download_kbps', 40000);

        // Expire the booster: the result follows the CURRENT base revision (20000), not the revision at purchase (10000).
        DB::table('booster_orders')->where('organization_id', $org)->where('id', $order['id'])
            ->update(['starts_at' => now()->subHours(25), 'expires_at' => now()->subHour()]);
        $this->identitySignIn($owner);
        $this->postJson("/api/v1/organizations/$org/subscriptions/{$service['sub']}/boosters/reconcile")->assertOk()
            ->assertJsonPath('data.base_revision', 2)
            ->assertJsonPath('data.download_kbps', 20000)
            ->assertJsonPath('data.upload_kbps', 10000)
            ->assertJsonPath('data.booster_id', null);
        $this->assertSame('expired', DB::table('booster_orders')->where('organization_id', $org)->where('id', $order['id'])->value('status'));
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'booster.expired', 'subject_id' => $order['id']]);
        Http::assertNothingSent();
    }

    public function test_booster_order_rejects_inactive_subscription_and_bad_input(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $service = $this->serviceFixture($org);
        $product = $this->boosterProduct($org, 'boost-10m', 10000, 5000, 15000, 24);
        $portal = $this->identityUser();
        $binding = $this->bind($org, $service[0], $portal->id);
        $this->identitySignIn($portal);
        $base = "/api/v1/me/portal/$binding/services/{$service[2]}";
        $this->postJson("$base/booster-orders", ['request_id' => (string) Str::uuid(), 'booster_product_id' => $product])->assertStatus(409);
        $this->postJson("$base/booster-orders", ['request_id' => 'not-a-uuid', 'booster_product_id' => $product])->assertUnprocessable();
        $this->postJson("$base/booster-orders", ['request_id' => (string) Str::uuid(), 'booster_product_id' => $product, 'discount' => 100])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_diagnostic_report_is_bounded_observation_without_optics_or_diagnosis(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $service = $this->activeService($org, 'diag-a', '192.0.2.41');
        $portal = $this->identityUser();
        $binding = $this->bind($org, $service['customer'], $portal->id);
        $this->identitySignIn($portal);
        $base = "/api/v1/me/portal/$binding/services/{$service['sub']}";

        $this->postJson("$base/diagnostic-reports", [
            'network_path' => 'wifi', 'ssid' => 'Synthetic-5G', 'signal_dbm' => -67,
            'speedtest_direction' => 'download', 'speedtest_bytes' => 5000000, 'speedtest_duration_ms' => 10000,
            'notes' => 'Synthetic observation',
        ])->assertCreated()
            ->assertJsonPath('data.network_path', 'wifi')
            ->assertJsonPath('data.network_path', 'wifi')
            ->assertJsonPath('data.cpe_optics', null)
            ->assertJsonPath('data.cpe_optics_reason', 'authorized_olt_acs_read_not_invoked_from_portal')
            ->assertJsonMissingPath('data.diagnosis');
        $row = DB::table('diagnostic_reports')->where('organization_id', $org)->where('subscription_id', $service['sub'])->first();
        $this->assertSame('4.000', (string) $row->speedtest_mbps);

        $this->getJson("$base/diagnostic-reports")->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $row->id);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'portal.diagnostic_reported', 'subject_id' => $row->id]);

        $this->postJson("$base/diagnostic-reports", ['network_path' => 'satellite'])->assertUnprocessable();
        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi', 'signal_dbm' => 5])->assertUnprocessable();
        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi', 'speedtest_bytes' => 1000])->assertUnprocessable();
        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi', 'speedtest_duration_ms' => 50])->assertUnprocessable();
        $this->postJson("$base/diagnostic-reports", ['network_path' => 'wifi', 'ssid' => 'x', 'speedtest_bytes' => 1000, 'speedtest_duration_ms' => 5000, 'speedtest_direction' => 'download', 'ip_address' => '10.0.0.9'])->assertUnprocessable();

        $other = $this->identityUser();
        $this->identitySignIn($owner);
        $otherService = $this->serviceFixture($org);
        $otherBinding = $this->bind($org, $otherService[0], $other->id);
        $this->identitySignIn($other);
        $this->getJson("/api/v1/me/portal/$otherBinding/services/{$service['sub']}/diagnostic-reports")->assertNotFound();
        $this->postJson("/api/v1/me/portal/$otherBinding/services/{$service['sub']}/diagnostic-reports", ['network_path' => 'wifi'])->assertNotFound();
        Http::assertNothingSent();
    }

    private function boosterProduct(int $org, string $code, int $download, int $upload, int $price, int $hours): string
    {
        return $this->postJson("/api/v1/organizations/$org/booster-products", [
            'code' => $code, 'name' => 'Synthetic booster '.$code, 'download_kbps' => $download, 'upload_kbps' => $upload,
            'price_idr' => $price, 'duration_hours' => $hours,
        ])->assertCreated()->json('data.id');
    }

    private function bind(int $org, string $customer, string $user): string
    {
        return $this->postJson("/api/v1/organizations/$org/customers/$customer/portal-bindings", [
            'request_id' => (string) Str::uuid(), 'user_id' => $user, 'expected_customer_version' => 1,
            'verification_reference' => 'case-'.Str::uuid(), 'identity_and_ownership_verified' => true,
        ])->assertCreated()->json('data.id');
    }

    private function activeService(int $org, string $tag, string $ip): array
    {
        [$customer, $location, $sub, $product] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'Synthetic free installation for activation fixture'])
            ->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $domain = $this->postJson("$base/network/domains", ['name' => $tag])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => $tag, 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => $tag, 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-'.$tag, 'radius_group' => 'synthetic-'.$tag])->assertCreated()->json('data.id');
        $intent = $this->postJson("$base/subscriptions/$sub/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => $ip, 'pppoe_username' => $tag])->assertCreated()->json('data.id');
        $owner = DB::table('organization_memberships')->where('organization_id', $org)->where('is_owner', true)->value('user_id');
        DB::transaction(function () use ($org, $sub, $intent, $owner): void {
            DB::table('organizations')->where('id', $org)->lockForUpdate()->first();
            DB::table('network_intents')->where('organization_id', $org)->where('id', $intent)->update([
                'desired_state' => 'enabled', 'applied_state' => 'enabled', 'applied_version' => 1, 'applied_at' => now(),
                'installation_confirmed_at' => now(), 'installation_confirmed_by' => $owner,
                'installation_note' => 'Synthetic verified installation', 'first_period' => 'prorata', 'activation_verified_at' => now(),
            ]);
            DB::table('subscriptions')->where('organization_id', $org)->where('id', $sub)->update([
                'status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $intent, 'updated_at' => now(),
            ]);
        });

        return ['customer' => $customer, 'location' => $location, 'sub' => $sub, 'product' => $product, 'base' => $base];
    }

    public function test_contract_capture_reads_booster_orders_and_updates_catalog_product(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $service = $this->activeService($org, 'coverage-boost', '192.0.2.81');
        $product = $this->boosterProduct($org, 'coverage-boost', 12000, 6000, 15000, 24);
        $this->patchJson("/api/v1/organizations/$org/booster-products/$product", ['price_idr' => 17500])
            ->assertOk()->assertJsonPath('data.price_idr', 17500);

        $portal = $this->identityUser();
        $binding = $this->bind($org, $service['customer'], $portal->id);
        $this->identitySignIn($portal);
        $portalBase = "/api/v1/me/portal/$binding/services/{$service['sub']}";
        $order = $this->postJson("$portalBase/booster-orders", [
            'request_id' => (string) Str::uuid(), 'booster_product_id' => $product,
        ])->assertCreated()->json('data');
        $this->getJson("$portalBase/booster-orders")->assertOk()
            ->assertJsonPath('data.data.0.id', $order['id']);

        $this->identitySignIn($owner);
        $this->getJson("/api/v1/organizations/$org/booster-orders")->assertOk()
            ->assertJsonFragment(['id' => $order['id']]);
        Http::assertNothingSent();
    }

}
