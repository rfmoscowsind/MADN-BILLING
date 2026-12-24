<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BillingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_calendar_clamps_original_anchor_and_unions_excluded_days(): void
    {
        $owner = $this->user('+6286200000401');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $path = "/api/v1/organizations/$org/billing/preview";
        $input = [
            'cycle_month' => '2028-02', 'anchor_day' => 31, 'billing_mode' => 'prepaid',
            'activation_date' => '2028-02-29', 'monthly_price_idr' => 310000,
            'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'excluded_intervals' => [['start' => '2028-03-02', 'end' => '2028-03-05'], ['start' => '2028-03-03', 'end' => '2028-03-07']],
            'discount_kind' => 'percent_bps', 'discount_value' => 1000,
        ];
        $this->postJson($path, $input)->assertOk()
            ->assertJsonPath('data.period_start', '2028-02-29')->assertJsonPath('data.period_end_exclusive', '2028-03-31')
            ->assertJsonPath('data.issue_on', '2028-02-22')->assertJsonPath('data.isolation_eligible_on', '2028-03-04')
            ->assertJsonPath('data.chargeable_days', 26)->assertJsonPath('data.total_idr', 234000);
        $this->postJson($path, [...$input, 'billing_mode' => 'postpaid'])->assertOk()->assertJsonPath('data.total_idr', 0);
        $this->postJson($path, [...$input, 'discount_value' => 10001])->assertUnprocessable();
        $this->postJson($path, [...$input, 'excluded_intervals' => [['start' => '2028-03-07', 'end' => '2028-03-02']]])->assertUnprocessable();
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_exact_manual_payment_is_atomic_and_unlocks_only_installation_gate(): void
    {
        $owner = $this->user('+6286200000402');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $row = DB::table('subscriptions')->where('id', $sub)->first();
        $second = $this->postJson("$base/customers/$row->customer_id/locations/$row->location_id/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');
        $a = $this->invoiceFixture($base, $sub);
        $b = $this->invoiceFixture($base, $second);
        $input = [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$b, $a], 'amount_idr' => 200000,
            'method' => 'transfer', 'reference' => 'BANK-QA-1', 'confirmed' => true,
        ];
        $this->postJson("$base/payments/verify", [...$input, 'amount_idr' => 100000])->assertConflict();
        $this->postJson("$base/payments/verify", [...$input, 'amount_idr' => 200001])->assertConflict();
        $this->postJson("$base/payments/verify", [...$input, 'confirmed' => false])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $id = $this->postJson("$base/payments/verify", $input)->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", [...$input, 'invoice_ids' => [$a, $b]])->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("$base/payments/verify", [...$input, 'amount_idr' => 199999])->assertConflict();
        $this->postJson("$base/payments/verify", [...$input, 'request_id' => (string) Str::uuid(), 'reference' => 'another'])->assertConflict();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 2);
        $this->assertSame(2, DB::table('installation_orders')->where('status', 'ready_for_provisioning')->where('version', 3)->count());
        $this->assertSame(2, DB::table('subscriptions')->where('status', 'pending_installation')->whereNull('activated_at')->count());
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.received_idr', 200000)
            ->assertJsonPath('data.invoiced_idr', 200000)->assertJsonPath('data.outstanding_idr', 0);
        $this->getJson("$base/invoices?status=paid")->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson("$base/payments")->assertOk()->assertJsonCount(1, 'data.data');
    }

    public function test_cross_customer_and_organization_payments_rejected(): void
    {
        $owner = $this->user('+6286200000403');
        $other = $this->user('+6286200000404');
        $org = $this->organization($owner);
        $foreignOrg = $this->organization($other);
        $base = "/api/v1/organizations/$org";
        $otherBase = "/api/v1/organizations/$foreignOrg";
        $this->signIn($other);
        [$sub] = $this->subscriptionFixture($otherBase);
        $foreign = $this->invoiceFixture($otherBase, $sub);
        $this->signIn($owner);
        [$one] = $this->subscriptionFixture($base);
        [$two] = $this->subscriptionFixture($base, 'second');
        $a = $this->invoiceFixture($base, $one);
        $b = $this->invoiceFixture($base, $two);
        $input = ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$a, $b], 'amount_idr' => 200000, 'method' => 'cash', 'reference' => 'QA-CASH', 'confirmed' => true];
        $this->postJson("$base/payments/verify", $input)->assertConflict();
        $this->postJson("$base/payments/verify", [...$input, 'invoice_ids' => [$a, $foreign]])->assertNotFound();
        $this->postJson("$base/payments/verify", [...$input, 'invoice_ids' => [$a, strtoupper($a)]])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(0, DB::table('invoices')->whereNotNull('paid_at')->count());
    }

    public function test_postpaid_preview_reflects_issuance_mode_and_activation_clamp(): void
    {
        $owner = $this->user('+6286200000405');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $path = "/api/v1/organizations/$org/billing/preview";
        $input = [
            'cycle_month' => '2027-03', 'anchor_day' => 10, 'billing_mode' => 'postpaid',
            'activation_date' => '2027-01-10', 'monthly_price_idr' => 150000,
            'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0,
        ];
        $this->postJson($path, $input)->assertOk()
            ->assertJsonPath('data.period_start', '2027-02-10')
            ->assertJsonPath('data.due_on', '2027-03-10')
            ->assertJsonPath('data.issue_on', '2027-03-10');
        $this->postJson($path, [...$input, 'postpaid_issuance' => 'lead'])->assertOk()
            ->assertJsonPath('data.issue_on', '2027-03-03');
        $this->postJson($path, [...$input, 'postpaid_issuance' => 'lead', 'lead_days' => 30, 'activation_date' => '2027-02-20'])->assertOk()
            ->assertJsonPath('data.issue_on', '2027-02-20');
        $this->postJson($path, [...$input, 'activation_date' => '2027-03-15'])->assertOk()
            ->assertJsonPath('data.issue_on', '2027-03-15');
    }

    private function invoiceFixture(string $base, string $sub): string
    {
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $path = "$base/installation-orders/$order/invoice";
        $body = ['due_on' => now('Asia/Jakarta')->addDays(3)->toDateString()];
        $id = $this->postJson($path, $body)->assertCreated()->assertJsonPath('data.amount_idr', 100000)->json('data.id');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.id', $id);

        return $id;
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
