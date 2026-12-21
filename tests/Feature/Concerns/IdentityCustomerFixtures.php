<?php

namespace Tests\Feature\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait IdentityCustomerFixtures
{
    private function identityUser(): User
    {
        $user = User::create(['name' => 'Synthetic test user', 'phone' => '+6287'.random_int(1000000000, 9999999999), 'password' => Hash::make('synthetic-test-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function identityOrg(User $owner): int
    {
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic scoped ISP', 'slug' => 'scope-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $owner->id, 'is_owner' => true]);

        return $org;
    }

    private function identitySignIn(User $user): void
    {
        $this->actingAs($user->fresh())->withSession(['auth_version' => $user->fresh()->auth_version, 'mfa_authenticated' => $user->mfa_secret !== null]);
    }

    private function customerFixture(int $org, ?string $area = null): array
    {
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson("$base/customers", ['name' => 'Synthetic customer', 'segment' => 'residential', 'phone' => null, 'email' => 'synthetic@example.test'])
            ->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic site', 'address' => 'Synthetic road', 'area_scope_id' => $area])
            ->assertCreated()->json('data.id');

        return [$customer, $location];
    }

    private function serviceFixture(int $org, ?string $area = null): array
    {
        [$customer, $location] = $this->customerFixture($org, $area);
        $base = "/api/v1/organizations/$org";
        $product = $this->postJson("$base/products", ['code' => 'plan-'.Str::random(6), 'name' => 'Synthetic internet', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000, 'installation_fee_idr' => 100000,
            'installation_timing' => 'before_install', 'available' => true])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])
            ->assertCreated()->json('data.id');

        return [$customer, $location, $sub, $product];
    }

    private function paidInstallFixture(int $org, bool $paid = true): array
    {
        [$customer, $location, $sub, $product] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 100000, 'installation_timing' => 'before_install'])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $invoice = $this->postJson("$base/installation-orders/$order/invoice", ['due_on' => now('Asia/Jakarta')->addDays(3)->toDateString()])->assertCreated()->json('data.id');
        $payment = null;
        if ($paid) {
            $payment = $this->postJson("$base/payments/verify", ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'amount_idr' => 100000,
                'method' => 'cash', 'reference' => 'synthetic-'.Str::uuid(), 'confirmed' => true])->assertCreated()->json('data.id');
        }

        return compact('customer', 'location', 'sub', 'product', 'order', 'invoice', 'payment');
    }

    private function areaFixture(int $org, string $kind = 'area'): string
    {
        return $this->postJson("/api/v1/organizations/$org/access-scopes", ['kind' => $kind, 'name' => 'Synthetic '.Str::random(6)])
            ->assertCreated()->json('data.id');
    }

    private function memberFixture(int $org, User $user, array $permissions, ?array $scope = null): array
    {
        $base = "/api/v1/organizations/$org";
        $role = $this->postJson("$base/roles", ['name' => 'Synthetic '.Str::random(6), 'permissions' => $permissions])->assertCreated()->json('data.id');
        $data = ['user_id' => $user->id, 'role_ids' => [$role]];
        if ($scope !== null) {
            $data['access_scope'] = $scope;
        }
        $member = $this->postJson("$base/members", $data)->assertCreated()->json('data.id');

        return [$member, $role];
    }
}
