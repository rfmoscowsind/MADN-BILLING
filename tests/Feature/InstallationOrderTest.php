<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class InstallationOrderTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_prepaid_installation_gate_is_idempotent_and_never_activates_service(): void
    {
        $owner = $this->user('+6286200000301');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $path = "$base/subscriptions/$sub/installation-order";
        $this->getJson($path)->assertOk()->assertJsonPath('data', null);
        $this->postJson("$base/products/$product/revisions", [...$this->terms(), 'installation_fee_idr' => 250000, 'expected_revision' => 1])->assertCreated();

        $terms = ['installation_fee_idr' => 100000, 'installation_timing' => 'before_install'];
        $id = $this->postJson($path, [...$terms, 'status' => 'ready_for_provisioning'])
            ->assertCreated()->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('data.override_reason', null)->json('data.id');
        $this->postJson($path, $terms)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($path, [...$terms, 'installation_fee_idr' => 90000])->assertUnprocessable();
        $this->postJson($path, [...$terms, 'installation_fee_idr' => 90000, 'override_reason' => 'Special'])->assertConflict();
        $approve = "$base/installation-orders/$id/approve";
        $this->postJson($approve, ['expected_version' => 1, 'paid' => true])->assertOk()
            ->assertJsonPath('data.status', 'awaiting_installation_payment')->assertJsonPath('data.version', 2);
        $this->postJson($approve, ['expected_version' => 1])->assertOk()->assertJsonPath('data.status', 'awaiting_installation_payment');
        $this->postJson($approve, ['expected_version' => 2])->assertConflict();
        $this->postJson("$base/installation-orders/$id/cancel", ['expected_version' => 2, 'reason' => 'Not allowed'])->assertConflict();
        $this->getJson("$base/installation-orders?status=awaiting_installation_payment")->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson("$base/installation-orders?status=ready_for_provisioning")->assertOk()->assertJsonCount(0, 'data.data');
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation', 'activated_at' => null]);
        $this->assertDatabaseCount('installation_orders', 1);
        $this->assertSame(1, DB::table('audit_events')->where('event', 'installation_order.approved')->count());
    }

    public function test_free_and_postpaid_installation_quotes_require_explicit_override_reason(): void
    {
        $owner = $this->user('+6286200000302');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        foreach ([['free', 0], ['after_install', 75000]] as $i => [$timing, $amount]) {
            [$sub] = $this->subscriptionFixture($base, 'test-'.$i);
            $path = "$base/subscriptions/$sub/installation-order";
            $quote = ['installation_fee_idr' => $amount, 'installation_timing' => $timing];
            $this->postJson($path, $quote)->assertUnprocessable();
            $this->postJson($path, [...$quote, 'installation_fee_idr' => 0, 'installation_timing' => 'after_install', 'override_reason' => 'Invalid'])->assertUnprocessable();
            $id = $this->postJson($path, [...$quote, 'override_reason' => 'Approved special installation offer'])
                ->assertCreated()->assertJsonPath('data.installation_fee_idr', $amount)->json('data.id');
            $this->postJson("$base/installation-orders/$id/approve", ['expected_version' => 1])->assertOk()
                ->assertJsonPath('data.status', 'ready_for_provisioning')->assertJsonPath('data.subscription_status', 'pending_installation');
            $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation', 'activated_at' => null]);
        }
        $this->assertDatabaseCount('installation_orders', 2);
    }

    public function test_cancellation_is_idempotent_and_preserves_history(): void
    {
        $owner = $this->user('+6286200000303');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub] = $this->subscriptionFixture($base);
        $quote = ['installation_fee_idr' => 100000, 'installation_timing' => 'before_install'];
        $path = "$base/subscriptions/$sub/installation-order";
        $id = $this->postJson($path, $quote)->assertCreated()->json('data.id');
        $cancel = "$base/installation-orders/$id/cancel";
        $payload = ['expected_version' => 1, 'reason' => 'Customer withdrew request'];
        $this->postJson($cancel, $payload)->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.subscription_status', 'cancelled');
        $this->postJson($cancel, $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($cancel, [...$payload, 'reason' => 'Different reason'])->assertConflict();
        $this->postJson("$base/installation-orders/$id/approve", ['expected_version' => 1])->assertConflict();
        $this->postJson($path, $quote)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(1, DB::table('audit_events')->where('event', 'installation_order.cancelled')->count());
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'cancelled', 'activated_at' => null]);
    }

    public function test_order_roles_and_cross_organization_scope(): void
    {
        $owner = $this->user('+6286200000304');
        $otherOwner = $this->user('+6286200000305');
        $clerk = $this->user('+6286200000306');
        $approver = $this->user('+6286200000307');
        $a = $this->organization($owner);
        $b = $this->organization($otherOwner);
        $base = "/api/v1/organizations/$a";
        $otherBase = "/api/v1/organizations/$b";
        $quote = ['installation_fee_idr' => 100000, 'installation_timing' => 'before_install'];
        $this->signIn($otherOwner);
        [$otherSub] = $this->subscriptionFixture($otherBase);
        $foreign = $this->postJson("$otherBase/subscriptions/$otherSub/installation-order", $quote)->assertCreated()->json('data.id');
        $this->signIn($owner);
        [$sub] = $this->subscriptionFixture($base);
        $this->getJson("$base/subscriptions/$otherSub/installation-order")->assertNotFound();
        $this->postJson("$base/subscriptions/$otherSub/installation-order", $quote)->assertNotFound();
        $this->postJson("$base/installation-orders/$foreign/approve", ['expected_version' => 1])->assertNotFound();
        $this->getJson("$base/installation-orders")->assertOk()->assertJsonCount(0, 'data.data');

        foreach ([[$clerk, 'orders.manage'], [$approver, 'orders.approve']] as [$user, $permission]) {
            $role = $this->postJson("$base/roles", [
                'name' => $permission, 'permissions' => ['customers.read', 'subscriptions.read', 'orders.read', $permission],
            ])->assertCreated()->json('data.id');
            $this->postJson("$base/members", ['user_id' => $user->id, 'role_ids' => [$role]])->assertCreated();
        }
        $this->signIn($clerk);
        $id = $this->postJson("$base/subscriptions/$sub/installation-order", $quote)->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$id/approve", ['expected_version' => 1])->assertForbidden();
        $this->getJson("$otherBase/installation-orders")->assertNotFound();
        $this->signIn($approver);
        $this->postJson("$base/subscriptions/$sub/installation-order", $quote)->assertForbidden();
        $this->postJson("$base/installation-orders/$id/cancel", ['expected_version' => 1, 'reason' => 'Denied'])->assertForbidden();
        $this->postJson("$base/installation-orders/$id/approve", ['expected_version' => 1])->assertOk();
        $this->getJson("$base/installation-orders")->assertOk()->assertJsonCount(1, 'data.data');
    }

    public function test_database_blocks_cross_org_order_and_manual_activation(): void
    {
        $owner = $this->user('+6286200000308');
        $otherOwner = $this->user('+6286200000309');
        $a = $this->organization($owner);
        $b = $this->organization($otherOwner);
        $this->signIn($owner);
        [$sub] = $this->subscriptionFixture("/api/v1/organizations/$a");
        try {
            DB::transaction(fn () => DB::table('installation_orders')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $b, 'subscription_id' => $sub,
                'installation_fee_idr' => 0, 'installation_timing' => 'free',
            ]));
            $this->fail('Cross-organization foreign key allowed');
        } catch (QueryException $e) {
            $this->assertSame('23503', $e->getCode());
        }

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('subscriptions')->where('id', $sub)->update(['status' => 'active', 'activated_at' => now()]));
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
