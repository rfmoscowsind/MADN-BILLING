<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CatalogSubscriptionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_revision_snapshot_and_idempotent_pending_subscription(): void
    {
        $owner = $this->user('+6286200000201');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$customer, $location] = $this->locationFixture($base);
        $product = $this->postJson("$base/products", ['code' => 'TEST-10', ...$this->terms()])
            ->assertCreated()->assertJsonPath('data.code', 'test-10')->json('data.id');
        $path = "$base/customers/$customer/locations/$location/subscriptions";
        $input = ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1];
        $id = $this->postJson($path, [...$input, 'status' => 'active', 'activated_at' => now()->toISOString()])
            ->assertCreated()->assertJsonPath('data.status', 'pending_installation')
            ->assertJsonPath('data.activated_at', null)->assertJsonPath('data.monthly_price_idr', 150000)
            ->assertJsonPath('data.postpaid_issuance', null)->assertJsonPath('data.upgrade_mode', 'pay_first')->json('data.id');
        $this->postJson($path, [...$input, 'request_id' => strtoupper($input['request_id']), 'product_id' => strtoupper($input['product_id'])])
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("$base/products/$product/revisions", [...$this->terms(), 'monthly_price_idr' => 200000, 'expected_revision' => 1])
            ->assertCreated()->assertJsonPath('data.revision', 2);
        $this->postJson("$base/products/$product/revisions", [...$this->terms(), 'expected_revision' => 1])->assertConflict();
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.monthly_price_idr', 150000);
        $this->postJson($path, [...$input, 'product_revision' => 2])->assertConflict();
        $this->postJson($path, [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->postJson($path, ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 2])
            ->assertCreated()->assertJsonPath('data.monthly_price_idr', 200000);
        $this->getJson("$base/products/$product/revisions")->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'data.data');
        $this->postJson("$base/products/$product/revisions", [...$this->terms(), 'available' => false, 'expected_revision' => 2])->assertCreated();
        $this->getJson("$base/products?available=1")->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson($path, ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 3])->assertConflict();
        $this->assertDatabaseCount('subscriptions', 2);
        $this->assertSame(2, DB::table('audit_events')->where('event', 'subscription.requested')->count());
    }

    public function test_subscription_responses_keep_billing_terms_from_the_pinned_revision(): void
    {
        $owner = $this->user('+6286200000206');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$customer, $location] = $this->locationFixture($base);
        $terms = [...$this->terms(), 'billing_mode' => 'postpaid', 'postpaid_issuance' => 'earned', 'upgrade_mode' => 'next_bill'];
        $product = $this->postJson("$base/products", ['code' => 'pinned-billing-terms', ...$terms])->assertCreated()->json('data.id');
        $path = "$base/customers/$customer/locations/$location/subscriptions";
        $input = ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1];
        $first = $this->postJson($path, $input)->assertCreated()
            ->assertJsonPath('data.postpaid_issuance', 'earned')->assertJsonPath('data.upgrade_mode', 'next_bill')->json('data.id');

        $this->postJson("$base/products/$product/revisions", [...$terms, 'postpaid_issuance' => 'lead',
            'upgrade_mode' => 'next_period', 'expected_revision' => 1])->assertCreated()->assertJsonPath('data.revision', 2);
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $first)
            ->assertJsonPath('data.product_revision', 1)->assertJsonPath('data.postpaid_issuance', 'earned')
            ->assertJsonPath('data.upgrade_mode', 'next_bill');
        $second = $this->postJson($path, ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 2])
            ->assertCreated()->assertJsonPath('data.postpaid_issuance', 'lead')->assertJsonPath('data.upgrade_mode', 'next_period')->json('data.id');
        $listed = collect($this->getJson($path)->assertOk()->assertJsonCount(2, 'data.data')->json('data.data'))->keyBy('id');
        $this->assertSame(['earned', 'next_bill'], [$listed[$first]['postpaid_issuance'], $listed[$first]['upgrade_mode']]);
        $this->assertSame(['lead', 'next_period'], [$listed[$second]['postpaid_issuance'], $listed[$second]['upgrade_mode']]);
    }

    public function test_catalog_validation_and_cross_scope_guards(): void
    {
        $owner = $this->user('+6286200000202');
        $foreignOwner = $this->user('+6286200000203');
        $reader = $this->user('+6286200000204');
        $a = $this->organization($owner);
        $b = $this->organization($foreignOwner);
        $base = "/api/v1/organizations/$a";
        $this->signIn($foreignOwner);
        $foreign = $this->postJson("/api/v1/organizations/$b/products", ['code' => 'test', ...$this->terms()])->assertCreated()->json('data.id');
        $this->signIn($owner);
        [$customer, $location] = $this->locationFixture($base);
        [$otherCustomer] = $this->locationFixture($base);
        $path = "$base/customers/$customer/locations/$location/subscriptions";
        $this->postJson("$base/products", ['code' => 'invalid', ...$this->terms(), 'installation_fee_idr' => 0])->assertUnprocessable();
        $this->postJson("$base/products", ['code' => 'invalid', ...$this->terms(), 'monthly_price_idr' => -1])->assertUnprocessable();
        $this->postJson("$base/products", ['code' => 'invalid', ...$this->terms(), 'download_kbps' => 0])->assertUnprocessable();
        $product = $this->postJson("$base/products", ['code' => 'test', ...$this->terms()])->assertCreated()->json('data.id');
        $this->postJson("$base/products", ['code' => 'TEST', ...$this->terms()])->assertConflict();
        $this->getJson("$base/products/$foreign/revisions")->assertNotFound();
        $this->postJson($path, ['request_id' => (string) Str::uuid(), 'product_id' => $foreign, 'product_revision' => 1])->assertNotFound();
        $input = ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1];
        $this->postJson("$base/customers/$otherCustomer/locations/$location/subscriptions", $input)->assertNotFound();
        $role = $this->postJson("$base/roles", ['name' => 'Catalog viewer', 'permissions' => ['catalog.read', 'customers.read', 'subscriptions.read']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $reader->id, 'role_ids' => [$role]])->assertCreated();
        $this->signIn($reader);
        $this->getJson("$base/products")->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson($path)->assertOk();
        $this->postJson($path, $input)->assertForbidden();
        $this->postJson("$base/products", ['code' => 'no', ...$this->terms()])->assertForbidden();
        $this->getJson("/api/v1/organizations/$b/products")->assertNotFound();
    }

    public function test_database_rejects_location_from_different_customer(): void
    {
        $owner = $this->user('+6286200000205');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$customer, $location] = $this->locationFixture($base);
        [$other] = $this->locationFixture($base);
        $product = $this->postJson("$base/products", ['code' => 'test', ...$this->terms()])->assertCreated()->json('data.id');

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('subscriptions')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $org, 'customer_id' => $other, 'location_id' => $location,
            'product_id' => $product, 'product_revision' => 1, 'request_id' => (string) Str::uuid(),
        ]));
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
