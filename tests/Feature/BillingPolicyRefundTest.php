<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BillingPolicyRefundTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_explicit_billing_policy_customer_override_and_stale_edit(): void
    {
        $owner = $this->user('+6286200000601');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$customer] = $this->locationFixture($base);
        $this->getJson("$base/settings/billing")->assertOk()->assertJsonPath('data', null);
        $override = ['anchor_day' => 20, 'resume_mode' => 'rolling', 'expected_version' => 0];
        $this->putJson("$base/customers/$customer/billing-policy", $override)->assertConflict();
        $policy = ['anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'expected_version' => 0];
        $this->putJson("$base/settings/billing", [...$policy, 'resume_mode' => 'unsupported_resume'])->assertUnprocessable();
        $this->putJson("$base/settings/billing", $policy)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson("$base/settings/billing", $policy)->assertConflict();
        $this->putJson("$base/customers/$customer/billing-policy", $override)->assertOk()->assertJsonPath('data.version', 1);
        $this->getJson("$base/customers/$customer/billing-policy")->assertOk()
            ->assertJsonPath('data.effective.anchor_day', 20)->assertJsonPath('data.effective.resume_mode', 'rolling')
            ->assertJsonPath('data.effective.grace_days', 3);
        $this->putJson("$base/customers/$customer/billing-policy", ['anchor_day' => null, 'resume_mode' => null, 'expected_version' => 1])->assertOk();
        $this->getJson("$base/customers/$customer/billing-policy")->assertOk()
            ->assertJsonPath('data.effective.anchor_day', 10)->assertJsonPath('data.effective.resume_mode', 'fixed_prorata');
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_subscription_preview_uses_pinned_price_and_effective_policy_not_client_terms(): void
    {
        $owner = $this->user('+6286200000606');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $customer = DB::table('subscriptions')->where('id', $sub)->value('customer_id');
        $path = "$base/subscriptions/$sub/billing-preview";
        $input = [
            'cycle_month' => '2027-01', 'activation_date' => '2027-01-20',
            'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0,
            'monthly_price_idr' => 1, 'anchor_day' => 1, 'billing_mode' => 'postpaid',
        ];
        $this->postJson($path, $input)->assertConflict();
        $this->putJson("$base/settings/billing", [
            'anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'resume_mode' => 'fixed_prorata', 'expected_version' => 0,
        ])->assertOk();
        $this->putJson("$base/customers/$customer/billing-policy", [
            'anchor_day' => 20, 'resume_mode' => 'rolling', 'expected_version' => 0,
        ])->assertOk();
        $this->postJson("$base/products/$product/revisions", [
            ...$this->terms(), 'monthly_price_idr' => 200000, 'expected_revision' => 1,
        ])->assertCreated();
        $this->postJson($path, $input)->assertOk()
            ->assertJsonPath('data.period_start', '2027-01-20')->assertJsonPath('data.due_on', '2027-01-20')
            ->assertJsonPath('data.total_idr', 150000)->assertJsonPath('data.product_revision', 1)
            ->assertJsonPath('data.configured_resume_mode', 'rolling')->assertJsonPath('data.resume_policy_applied', false)
            ->assertJsonPath('data.hypothetical_activation', true);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_excess_and_duplicate_receipt_refunds_preserve_valid_invoice(): void
    {
        $owner = $this->user('+6286200000602');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub] = $this->subscriptionFixture($base);
        $customer = DB::table('subscriptions')->where('id', $sub)->value('customer_id');
        $invoice = $this->invoiceFixture($base, $sub);
        $receipt = [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'transfer',
            'reference' => 'QA-EXCESS', 'amount_idr' => 125000, 'confirmed' => true,
        ];
        $this->postJson("$base/payments/verify", $receipt)->assertConflict();
        $receipt['excess_reason'] = 'Verified excess receipt';
        $payment = $this->postJson("$base/payments/verify", $receipt)->assertCreated()
            ->assertJsonPath('data.unallocated_idr', 25000)->json('data.id');
        $this->postJson("$base/payments/verify", $receipt)->assertOk()->assertJsonPath('data.id', $payment);
        $this->assertDatabaseHas('payment_allocations', ['invoice_id' => $invoice, 'amount_idr' => 100000]);
        $duplicate = [
            'request_id' => (string) Str::uuid(), 'customer_id' => $customer, 'method' => 'transfer',
            'reference' => 'QA-DUPLICATE', 'amount_idr' => 100000, 'reason' => 'Separate duplicate receipt', 'confirmed' => true,
        ];
        $this->postJson("$base/payments/exceptions", [...$duplicate, 'reference' => 'QA-EXCESS'])->assertConflict();
        $other = $this->postJson("$base/payments/exceptions", $duplicate)->assertCreated()
            ->assertJsonPath('data.unallocated_idr', 100000)->json('data.id');
        $this->postJson("$base/payments/exceptions", $duplicate)->assertOk()->assertJsonPath('data.id', $other);
        $this->getJson("$base/payments/exceptions")->assertOk()->assertJsonCount(2, 'data.data');

        $refund = ['amount_idr' => 25000, 'reference' => 'QA-RETURN-1', 'reason' => 'Actual return verified',
            'returned_on' => now('Asia/Jakarta')->toDateString(), 'confirmed' => true];
        $this->postJson("$base/payments/$payment/refund", [...$refund, 'amount_idr' => 125000])->assertConflict();
        $this->postJson("$base/payments/$payment/refund", [...$refund, 'confirmed' => false])->assertUnprocessable();
        $id = $this->postJson("$base/payments/$payment/refund", $refund)->assertCreated()->json('data.id');
        $this->postJson("$base/payments/$payment/refund", $refund)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("$base/payments/$payment/refund", [...$refund, 'reference' => 'different'])->assertConflict();
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.received_idr', 225000)
            ->assertJsonPath('data.allocated_idr', 100000)->assertJsonPath('data.unallocated_open_idr', 100000)
            ->assertJsonPath('data.refunded_idr', 25000)->assertJsonPath('data.net_received_idr', 200000)
            ->assertJsonPath('data.outstanding_idr', 0);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseCount('payment_refunds', 1);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseHas('installation_orders', ['subscription_id' => $sub, 'status' => 'ready_for_provisioning']);
    }

    public function test_refund_permission_and_cross_organization_scope(): void
    {
        $owner = $this->user('+6286200000603');
        $outsider = $this->user('+6286200000604');
        $clerk = $this->user('+6286200000605');
        $org = $this->organization($owner);
        $otherOrg = $this->organization($outsider);
        $base = "/api/v1/organizations/$org";
        $this->signIn($owner);
        [$customer] = $this->locationFixture($base);
        $receipt = $this->postJson("$base/payments/exceptions", [
            'request_id' => (string) Str::uuid(), 'customer_id' => $customer, 'method' => 'cash',
            'reference' => 'QA-OTHER', 'amount_idr' => 10000, 'reason' => 'Unmatched receipt', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $role = $this->postJson("$base/roles", ['name' => 'Clerk', 'permissions' => ['payments.read', 'payments.verify']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $clerk->id, 'role_ids' => [$role]])->assertCreated();
        $refund = ['amount_idr' => 10000, 'reference' => 'RETURN', 'reason' => 'Manual return',
            'returned_on' => now('Asia/Jakarta')->toDateString(), 'confirmed' => true];
        $this->signIn($clerk);
        $this->getJson("$base/payments/$receipt/refunds")->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson("$base/payments/$receipt/refund", $refund)->assertForbidden();
        $this->signIn($outsider);
        $this->getJson("/api/v1/organizations/$otherOrg/payments/$receipt/refunds")->assertNotFound();
        $this->postJson("/api/v1/organizations/$otherOrg/payments/$receipt/refund", $refund)->assertNotFound();
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_postpaid_issuance_policy_permission_default_audit_and_customer_effective(): void
    {
        $owner = $this->user('+6286200000607');
        $clerk = $this->user('+6286200000608');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$customer] = $this->locationFixture($base);
        $role = $this->postJson("$base/roles", ['name' => 'Policy reader', 'permissions' => ['billing.read']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $clerk->id, 'role_ids' => [$role]])->assertCreated();
        $policy = ['anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'resume_mode' => 'fixed_prorata', 'expected_version' => 0];
        $this->signIn($clerk);
        $this->putJson("$base/settings/billing", [...$policy, 'postpaid_issuance' => 'lead'])->assertForbidden();
        $this->signIn($owner);
        $this->putJson("$base/settings/billing", $policy)->assertOk()
            ->assertJsonPath('data.postpaid_issuance', 'earned')->assertJsonPath('data.version', 1);
        $this->putJson("$base/settings/billing", [...$policy, 'postpaid_issuance' => 'advance', 'expected_version' => 1])->assertUnprocessable();
        $this->putJson("$base/settings/billing", [...$policy, 'postpaid_issuance' => 'lead', 'expected_version' => 1])->assertOk()
            ->assertJsonPath('data.postpaid_issuance', 'lead')->assertJsonPath('data.version', 2);
        $events = DB::table('audit_events')->where('organization_id', $org)->where('event', 'billing.policy_updated')->get();
        $this->assertTrue($events->contains(function ($event): bool {
            $details = json_decode($event->details, true, 512, JSON_THROW_ON_ERROR);

            return ($details['settings']['postpaid_issuance'] ?? null) === 'lead';
        }));
        $this->getJson("$base/customers/$customer/billing-policy")->assertOk()
            ->assertJsonPath('data.effective.postpaid_issuance', 'lead');
        $this->putJson("$base/customers/$customer/billing-policy", [
            'anchor_day' => 20, 'resume_mode' => 'rolling', 'expected_version' => 0,
        ])->assertOk();
        $this->getJson("$base/customers/$customer/billing-policy")->assertOk()
            ->assertJsonPath('data.effective.postpaid_issuance', 'lead')->assertJsonPath('data.effective.anchor_day', 20);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_multiple_verified_partial_returns_cap_replay_and_history(): void
    {
        $owner = $this->user('+6286200000607');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub] = $this->subscriptionFixture($base);
        $customer = DB::table('subscriptions')->where('id', $sub)->value('customer_id');
        $invoice = $this->invoiceFixture($base, $sub);
        $receipt = $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'transfer',
            'reference' => 'QA-PARTIAL-EXCESS', 'amount_idr' => 125000,
            'excess_reason' => 'Verified excess receipt', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $today = now('Asia/Jakarta')->toDateString();
        $first = ['amount_idr' => 10000, 'reference' => 'QA-PARTIAL-1', 'reason' => 'First verified return',
            'returned_on' => $today, 'confirmed' => true];
        $firstId = $this->postJson("$base/payments/$receipt/refund", $first)->assertCreated()
            ->assertJsonPath('data.amount_idr', 10000)->json('data.id');
        $this->postJson("$base/payments/$receipt/refund", $first)->assertOk()->assertJsonPath('data.id', $firstId);
        $this->postJson("$base/payments/$receipt/refund", [...$first, 'amount_idr' => 9000])->assertConflict();
        $this->getJson("$base/payments/$receipt/refunds")->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.current_page', 1)
            ->assertJsonPath('data.data.0.reference', 'qa-partial-1');
        $this->getJson("$base/payments/exceptions")->assertOk()
            ->assertJsonPath('data.data.0.refunded_idr', 10000)
            ->assertJsonPath('data.data.0.remaining_idr', 15000)
            ->assertJsonPath('data.data.0.refund_count', 1);

        $second = ['amount_idr' => 15000, 'reference' => 'QA-PARTIAL-2', 'reason' => 'Second verified return',
            'returned_on' => $today, 'confirmed' => true];
        $secondId = $this->postJson("$base/payments/$receipt/refund", $second)->assertCreated()
            ->assertJsonPath('data.amount_idr', 15000)->json('data.id');
        $this->postJson("$base/payments/$receipt/refund", $second)->assertOk()->assertJsonPath('data.id', $secondId);
        $this->postJson("$base/payments/$receipt/refund", [...$second, 'reference' => 'QA-PARTIAL-3', 'amount_idr' => 1])->assertConflict();
        $this->postJson("$base/payments/$receipt/refund", [...$second, 'reference' => 'QA-PARTIAL-4'])->assertConflict();
        $history = $this->getJson("$base/payments/$receipt/refunds")->assertOk()
            ->assertJsonPath('data.total', 2)->assertJsonPath('data.per_page', 50)
            ->assertJsonPath('data.last_page', 1)->json('data.data');
        $this->assertEqualsCanonicalizing(['qa-partial-1', 'qa-partial-2'], array_column($history, 'reference'));
        $this->getJson("$base/payments/$receipt/refunds?page=2")->assertOk()->assertJsonPath('data.data', []);
        $this->getJson("$base/payments/exceptions")->assertOk()
            ->assertJsonPath('data.data.0.refunded_idr', 25000)
            ->assertJsonPath('data.data.0.remaining_idr', 0)
            ->assertJsonPath('data.data.0.refund_count', 2);
        $this->getJson("$base/finance/summary")->assertOk()
            ->assertJsonPath('data.received_idr', 125000)
            ->assertJsonPath('data.allocated_idr', 100000)
            ->assertJsonPath('data.unallocated_open_idr', 0)
            ->assertJsonPath('data.refunded_idr', 25000)
            ->assertJsonPath('data.net_received_idr', 100000)
            ->assertJsonPath('data.outstanding_idr', 0);
        $this->assertDatabaseCount('payment_refunds', 2);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseHas('installation_orders', ['subscription_id' => $sub, 'status' => 'ready_for_provisioning']);

        $other = $this->postJson("$base/payments/exceptions", [
            'request_id' => (string) Str::uuid(), 'customer_id' => $customer, 'method' => 'transfer',
            'reference' => 'QA-SECOND-RECEIPT', 'amount_idr' => 5000,
            'reason' => 'Second unmatched receipt', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/payments/$other/refund", [...$first, 'reference' => 'QA-PARTIAL-1'])->assertConflict();
        $this->postJson("$base/payments/$other/refund", [
            'amount_idr' => 5000, 'reference' => 'QA-CROSS-RECEIPT', 'reason' => 'Return second receipt',
            'returned_on' => $today, 'confirmed' => true,
        ])->assertCreated();

        $migration = require database_path('migrations/2026_12_16_000021_allow_multiple_payment_refunds.php');
        try {
            $migration->down();
            $this->fail('Downgrade must refuse when a receipt has multiple refund events.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Multiple refund events', $e->getMessage());
        }
        $this->assertDatabaseCount('payment_refunds', 3);
    }

    public function test_postpaid_policy_migration_rollback_refuses_when_lead_policy_pinned(): void
    {
        $owner = $this->user('+628****0610');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        $this->putJson("$base/settings/billing", [
            'anchor_day' => 10, 'lead_days' => 30, 'grace_days' => 3, 'rounding' => 'floor',
            'resume_mode' => 'fixed_prorata', 'postpaid_issuance' => 'lead', 'expected_version' => 0,
        ])->assertOk()->assertJsonPath('data.postpaid_issuance', 'lead');
        $this->assertDatabaseCount('billing_accounts', 0);
        $this->assertDatabaseCount('invoices', 0);
        $migration = require database_path('migrations/2026_12_16_000021_add_postpaid_issuance_policy.php');
        try {
            $migration->down();
            $this->fail('Downgrade must refuse while a pinned lead policy exists.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('postpaid lead policies', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('billing_policies', 'postpaid_issuance'));
        $this->assertDatabaseHas('billing_policies', ['organization_id' => $org, 'postpaid_issuance' => 'lead', 'lead_days' => 30, 'rounding' => 'floor']);
    }

    public function test_exception_aggregate_is_organization_scoped_and_integer_typed(): void
    {
        $owner = $this->user('+628****0611');
        $outsider = $this->user('+628****0612');
        $org = $this->organization($owner);
        $otherOrg = $this->organization($outsider);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$customer] = $this->locationFixture($base);
        $today = now('Asia/Jakarta')->toDateString();
        $receipt = $this->postJson("$base/payments/exceptions", [
            'request_id' => (string) Str::uuid(), 'customer_id' => $customer, 'method' => 'cash',
            'reference' => 'QA-SCOPE-A', 'amount_idr' => 10000, 'reason' => 'Org A unmatched', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/payments/$receipt/refund", [
            'amount_idr' => 3000, 'reference' => 'QA-SCOPE-A-REFUND', 'reason' => 'Org A partial return',
            'returned_on' => $today, 'confirmed' => true,
        ])->assertCreated();

        $this->signIn($outsider);
        $otherBase = "/api/v1/organizations/$otherOrg";
        [$otherCustomer] = $this->locationFixture($otherBase);
        $otherReceipt = $this->postJson("$otherBase/payments/exceptions", [
            'request_id' => (string) Str::uuid(), 'customer_id' => $otherCustomer, 'method' => 'transfer',
            'reference' => 'QA-SCOPE-B', 'amount_idr' => 20000, 'reason' => 'Org B unmatched', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $this->postJson("$otherBase/payments/$otherReceipt/refund", [
            'amount_idr' => 7000, 'reference' => 'QA-SCOPE-B-REFUND', 'reason' => 'Org B partial return',
            'returned_on' => $today, 'confirmed' => true,
        ])->assertCreated();

        $this->signIn($owner);
        $row = $this->getJson("$base/payments/exceptions")->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $receipt)
            ->assertJsonPath('data.data.0.refunded_idr', 3000)
            ->assertJsonPath('data.data.0.remaining_idr', 7000)
            ->assertJsonPath('data.data.0.refund_count', 1)
            ->json('data.data.0');
        $this->assertIsInt($row['refunded_idr']);
        $this->assertIsInt($row['remaining_idr']);
        $this->assertIsInt($row['refund_count']);
        $this->assertNotSame($otherReceipt, $row['id']);

        $this->signIn($outsider);
        $this->getJson("$otherBase/payments/exceptions")->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $otherReceipt)
            ->assertJsonPath('data.data.0.refunded_idr', 7000)
            ->assertJsonPath('data.data.0.remaining_idr', 13000)
            ->assertJsonPath('data.data.0.refund_count', 1);
    }

    public function test_parallel_migration_original_filenames_are_preserved_and_policy_up_is_idempotent(): void
    {
        $this->assertFileExists(database_path('migrations/2026_12_16_000021_add_postpaid_issuance_policy.php'));
        $this->assertFileExists(database_path('migrations/2026_12_16_000021_allow_multiple_payment_refunds.php'));
        $this->assertFileDoesNotExist(database_path('migrations/2026_12_16_000022_add_postpaid_issuance_policy.php'));

        $owner = $this->user('+628****0613');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        $this->putJson("$base/settings/billing", [
            'anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'floor',
            'resume_mode' => 'fixed_prorata', 'postpaid_issuance' => 'lead', 'expected_version' => 0,
        ])->assertOk()->assertJsonPath('data.postpaid_issuance', 'lead');
        $migration = require database_path('migrations/2026_12_16_000021_add_postpaid_issuance_policy.php');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('billing_policies', 'postpaid_issuance'));
        $this->assertTrue(Schema::hasColumn('billing_accounts', 'postpaid_issuance'));
        $this->assertTrue(Schema::hasColumn('invoices', 'issuance_basis'));
        $this->assertDatabaseHas('billing_policies', ['organization_id' => $org, 'postpaid_issuance' => 'lead', 'lead_days' => 7]);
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
