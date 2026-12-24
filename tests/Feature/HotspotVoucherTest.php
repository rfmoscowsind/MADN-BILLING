<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class HotspotVoucherTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    private int $organization;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        Http::fake();
        $user = $this->identityUser();
        $this->organization = $this->identityOrg($user);
        $this->identitySignIn($user);
        $this->base = '/api/v1/organizations/'.$this->organization.'/hotspot';
    }

    public function test_product_crud_permission_scope_and_cross_organization_isolation(): void
    {
        $this->postJson($this->base.'/voucher-products', ['name' => 'Tidak lengkap'])->assertUnprocessable()
            ->assertJsonPath('error.fields.code.0', 'code wajib diisi.');
        $product = $this->product(['code' => 'daily']);
        $this->getJson($this->base.'/voucher-products')->assertOk()->assertJsonPath('data.data.0.code', 'daily');
        $this->patchJson($this->base.'/voucher-products/'.$product, ['name' => 'Updated'])->assertOk()->assertJsonPath('data.name', 'Updated');
        $unused = $this->product(['code' => 'unused-delete']);
        $this->deleteJson($this->base.'/voucher-products/'.$unused)->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertDatabaseMissing('voucher_products', ['id' => $unused]);

        $reader = $this->identityUser();
        $this->memberFixture($this->organization, $reader, ['hotspot.read'], ['all' => true]);
        $noAccess = $this->identityUser();
        $this->memberFixture($this->organization, $noAccess, ['organization.read'], ['all' => true]);
        $this->identitySignIn($reader);
        $this->getJson($this->base.'/voucher-products')->assertOk();
        $this->postJson($this->base.'/voucher-products', $this->productData(['code' => 'denied']))->assertForbidden();
        $this->identitySignIn($noAccess);
        $this->getJson($this->base.'/voucher-products')->assertForbidden();

        $other = $this->identityUser();
        $otherOrg = $this->identityOrg($other);
        $this->identitySignIn($other);
        $otherBase = '/api/v1/organizations/'.$otherOrg.'/hotspot';
        $this->getJson($otherBase.'/voucher-products')->assertOk()->assertJsonPath('data.total', 0);
        $this->patchJson($otherBase.'/voucher-products/'.$product, ['name' => 'Cross tenant'])->assertNotFound();
        $this->deleteJson($otherBase.'/voucher-products/'.$product)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_restricted_nas_scope_cannot_view_or_write_other_nas_and_null_nas_products(): void
    {
        $domain = $this->postJson('/api/v1/organizations/'.$this->organization.'/network/domains', ['name' => 'Synthetic hotspot domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson('/api/v1/organizations/'.$this->organization.'/network/nas', ['name' => 'Synthetic hotspot NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $nasProduct = $this->product(['code' => 'scoped-nas', 'nas_id' => $nas]);
        $unscopedProduct = $this->product(['code' => 'scoped-null']);
        $operator = $this->identityUser();
        $this->memberFixture($this->organization, $operator, ['hotspot.manage'], ['all' => false, 'nas_ids' => [$nas]]);
        $this->identitySignIn($operator);
        $rows = $this->getJson($this->base.'/voucher-products')->assertOk()->json('data.data');
        $this->assertSame([$nasProduct], array_column($rows, 'id'));
        $this->postJson($this->base.'/voucher-products', $this->productData(['code' => 'denied-null']))->assertForbidden();
        $this->postJson($this->base.'/vouchers/batches', ['product_id' => $unscopedProduct, 'quantity' => 1])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_batch_codes_are_unique_and_duplicate_redemption_never_grants_twice(): void
    {
        $product = $this->product();
        $batch = $this->postJson($this->base.'/vouchers/batches', ['product_id' => $product, 'quantity' => 40])->assertCreated()->json('data');
        $this->assertCount(40, $batch['codes']);
        $this->assertCount(40, array_unique($batch['codes']));
        $this->assertSame(40, DB::table('vouchers')->where('organization_id', $this->organization)->where('batch_id', $batch['batch_id'])->count());

        $code = $batch['codes'][0];
        $first = $this->postJson($this->base.'/redemptions', ['code' => $code, 'client_ref' => 'device-A'])->assertCreated()->json('data.id');
        $this->postJson($this->base.'/redemptions', ['code' => $code, 'client_ref' => 'device-A'])->assertStatus(409);
        $this->assertDatabaseCount('voucher_redemptions', 1);
        $this->assertSame($first, DB::table('voucher_redemptions')->where('organization_id', $this->organization)->value('id'));
        Http::assertNothingSent();
    }

    public function test_accumulated_reconnect_preserves_usage_and_reconcile_is_monotonic_capped_and_revocable(): void
    {
        $product = $this->product(['validity_minutes' => 20, 'quota_mb' => 2]);
        $voucher = $this->voucher($product);
        $id = $this->redeem($voucher, 'device-B');
        $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 120, 'delta_bytes' => 500000])->assertOk()
            ->assertJsonPath('data.consumed_seconds', 120)->assertJsonPath('data.consumed_bytes', 500000);
        $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 60, 'delta_bytes' => 300000])->assertOk()
            ->assertJsonPath('data.consumed_seconds', 180)->assertJsonPath('data.consumed_bytes', 800000);
        $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => -1, 'delta_bytes' => 0])->assertUnprocessable();
        $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 0, 'delta_bytes' => -1])->assertUnprocessable();
        $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 999999, 'delta_bytes' => 999999999])->assertOk()
            ->assertJsonPath('data.state', 'exhausted')->assertJsonPath('data.consumed_seconds', 1200)->assertJsonPath('data.consumed_bytes', 2097152);
        $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 1, 'delta_bytes' => 1])->assertOk()
            ->assertJsonPath('data.consumed_seconds', 1200)->assertJsonPath('data.consumed_bytes', 2097152);
        $this->postJson($this->base.'/redemptions/'.$id.'/revoke', [])->assertOk()->assertJsonPath('data.state', 'exhausted');
        $activeId = $this->redeem($this->voucher($this->product(['code' => 'revoke-active', 'quota_mb' => null])), 'device-revoke');
        $this->postJson($this->base.'/redemptions/'.$activeId.'/revoke', [])->assertOk()->assertJsonPath('data.state', 'revoked');
        Http::assertNothingSent();
    }

    public function test_continuous_mode_counts_elapsed_wall_clock_time(): void
    {
        $product = $this->product(['mode' => 'continuous', 'validity_minutes' => 5, 'quota_mb' => null]);
        $id = $this->redeem($this->voucher($product), 'device-C');
        $this->travel(180)->seconds();
        $first = $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 0, 'delta_bytes' => 10])->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(180, $first['consumed_seconds']);
        $this->assertLessThanOrEqual(182, $first['consumed_seconds']);
        $this->assertSame(10, $first['consumed_bytes']);
        $this->assertSame('active', $first['state']);
        $this->travel(120)->seconds();
        $last = $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 0, 'delta_bytes' => 0])->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(300, $last['consumed_seconds']);
        $this->assertLessThanOrEqual(302, $last['consumed_seconds']);
        $this->assertSame('expired', $last['state']);
        Http::assertNothingSent();
    }

    public function test_quota_time_and_first_redemption_validity_end_access(): void
    {
        $quotaProduct = $this->product(['code' => 'quota-first', 'quota_mb' => 1, 'validity_minutes' => 30]);
        $quotaId = $this->redeem($this->voucher($quotaProduct), 'quota-client');
        $this->postJson($this->base.'/redemptions/'.$quotaId.'/reconcile', ['delta_seconds' => 2, 'delta_bytes' => 1048576])->assertOk()->assertJsonPath('data.state', 'exhausted');

        $timeProduct = $this->product(['code' => 'time-first', 'quota_mb' => 10, 'validity_minutes' => 2]);
        $timeId = $this->redeem($this->voucher($timeProduct), 'time-client');
        $this->travel(120)->seconds();
        $this->postJson($this->base.'/redemptions/'.$timeId.'/reconcile', ['delta_seconds' => 0, 'delta_bytes' => 10])->assertOk()->assertJsonPath('data.state', 'expired');

        $validityProduct = $this->product(['code' => 'validity', 'quota_mb' => null, 'validity_minutes' => 2]);
        $voucher = $this->voucher($validityProduct);
        $validityId = $this->redeem($voucher, 'validity-client');
        $this->travel(121)->seconds();
        $this->postJson($this->base.'/redemptions/'.$validityId.'/reconcile', ['delta_seconds' => 0, 'delta_bytes' => 0])->assertOk()->assertJsonPath('data.state', 'expired');
        $voucherId = DB::table('vouchers')->where('code', $voucher)->value('id');
        $this->assertDatabaseHas('vouchers', ['id' => $voucherId, 'state' => 'expired']);
        Http::assertNothingSent();
    }

    public function test_trial_client_caps_cooldown_idempotency_and_shared_pool_refusal(): void
    {
        $this->postJson($this->base.'/redemptions', ['trial' => true, 'client_ref' => 'before-enable'])->assertStatus(409);
        $this->putJson($this->base.'/trial-policy', ['duration_minutes' => 10, 'quota_mb' => 1, 'rate_kbps' => 10000, 'cooldown_hours' => 24, 'pool_rate_kbps' => 15000, 'enabled' => true])->assertOk();
        $this->putJson($this->base.'/trial-policy', ['duration_minutes' => 10, 'quota_mb' => 1, 'rate_kbps' => 10000, 'cooldown_hours' => 24, 'pool_rate_kbps' => 15000, 'enabled' => true])->assertOk();
        $this->assertDatabaseCount('trial_policies', 1);
        $id = $this->postJson($this->base.'/redemptions', ['trial' => true, 'client_ref' => 'trial-device'])->assertCreated()->json('data.id');
        $this->postJson($this->base.'/redemptions', ['trial' => true, 'client_ref' => 'trial-device'])->assertOk()->assertJsonPath('idempotent', true)->assertJsonPath('data.id', $id)->assertJsonPath('data.consumed_seconds', 0);
        $this->postJson($this->base.'/redemptions', ['trial' => true, 'client_ref' => 'other-device'])->assertStatus(409);
        $this->postJson($this->base.'/redemptions/'.$id.'/reconcile', ['delta_seconds' => 60, 'delta_bytes' => 1048576])->assertOk()->assertJsonPath('data.state', 'exhausted');
        $this->postJson($this->base.'/redemptions', ['trial' => true, 'client_ref' => 'trial-device'])->assertOk()->assertJsonPath('idempotent', true)->assertJsonPath('data.state', 'exhausted')->assertJsonPath('data.consumed_bytes', 1048576);
        $this->assertDatabaseCount('voucher_redemptions', 1);
        Http::assertNothingSent();
    }

    public function test_voucher_revoke_prevents_redemption_and_no_network_requests_are_sent(): void
    {
        $product = $this->product(); $code = $this->voucher($product);
        $voucher = DB::table('vouchers')->where('organization_id', $this->organization)->where('code', $code)->value('id');
        $this->postJson($this->base.'/vouchers/'.$voucher.'/revoke', [])->assertOk()->assertJsonPath('data.state', 'revoked');
        $this->postJson($this->base.'/redemptions', ['code' => $code, 'client_ref' => 'blocked-device'])->assertStatus(409);
        Http::assertNothingSent();
    }

    private function product(array $overrides = []): string
    {
        return $this->postJson($this->base.'/voucher-products', $this->productData($overrides))->assertCreated()->json('data.id');
    }

    private function productData(array $overrides = []): array
    {
        return array_replace(['code' => 'product-'.Str::lower(Str::random(8)), 'name' => 'Synthetic voucher', 'mode' => 'accumulated', 'rate_kbps' => 10000,
            'quota_mb' => 5, 'validity_minutes' => 60, 'price_idr' => 2500, 'available' => true], $overrides);
    }

    private function voucher(string $product): string
    {
        return $this->postJson($this->base.'/vouchers/batches', ['product_id' => $product, 'quantity' => 1])->assertCreated()->json('data.codes.0');
    }

    private function redeem(string $code, string $client): string
    {
        return $this->postJson($this->base.'/redemptions', ['code' => $code, 'client_ref' => $client])->assertCreated()->json('data.id');
    }

    public function test_contract_capture_reads_hotspot_policy_redemptions_and_vouchers(): void
    {
        $this->putJson($this->base.'/trial-policy', [
            'duration_minutes' => 10, 'quota_mb' => 5, 'rate_kbps' => 10000,
            'cooldown_hours' => 24, 'pool_rate_kbps' => 15000, 'enabled' => true,
        ])->assertOk();
        $this->getJson($this->base.'/trial-policy')->assertOk()->assertJsonPath('data.enabled', true);

        $product = $this->product();
        $code = $this->voucher($product);
        $redemption = $this->redeem($code, 'coverage-client');
        $this->getJson($this->base.'/redemptions')->assertOk()->assertJsonFragment(['id' => $redemption]);
        $this->getJson($this->base.'/vouchers')->assertOk()->assertJsonFragment(['code' => $code]);
        Http::assertNothingSent();
    }

}
