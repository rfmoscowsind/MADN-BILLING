<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class CustomerLifecycleTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_paid_installation_cancellation_and_partial_manual_refunds_preserve_the_ledger(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $fixture = $this->paidInstallFixture($org);
        $base = "/api/v1/organizations/$org";
        $invoiceBefore = (array) DB::table('invoices')->where('id', $fixture['invoice'])->first();
        $allocationBefore = (array) DB::table('payment_allocations')->where('invoice_id', $fixture['invoice'])->first();
        $input = ['request_id' => (string) Str::uuid(), 'expected_version' => 3, 'approved_refund_idr' => 80000,
            'installation_cost_idr' => 20000, 'reason' => 'Owner-reviewed synthetic installation costs', 'confirmed' => true];
        $path = "$base/installation-orders/{$fixture['order']}/cancel-approved";
        $this->postJson($path, [...$input, 'approved_refund_idr' => 100001])->assertConflict();
        $cancellation = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.refund_remaining_idr', 80000)->json('data.id');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $cancellation);
        $this->postJson($path, [...$input, 'reason' => 'Conflicting replay'])->assertConflict();
        $refund = ['amount_idr' => 30000, 'reference' => 'cancel-refund-1', 'returned_on' => now('Asia/Jakarta')->toDateString(), 'reason' => 'External return recorded', 'funds_returned_manually' => true];
        $refundPath = "$base/installation-cancellations/$cancellation/refunds";
        $this->postJson($refundPath, $refund)->assertCreated();
        $this->postJson($refundPath, $refund)->assertOk();
        $this->postJson($refundPath, [...$refund, 'reference' => 'cancel-refund-2', 'amount_idr' => 50000])->assertCreated();
        $this->postJson($refundPath, [...$refund, 'reference' => 'cancel-refund-3', 'amount_idr' => 1])->assertConflict();
        $this->assertSame($invoiceBefore, (array) DB::table('invoices')->where('id', $fixture['invoice'])->first());
        $this->assertSame($allocationBefore, (array) DB::table('payment_allocations')->where('invoice_id', $fixture['invoice'])->first());
        $this->assertDatabaseHas('subscriptions', ['id' => $fixture['sub'], 'status' => 'cancelled', 'activated_at' => null]);
        $this->assertSame(80000, (int) DB::table('installation_cancellation_refunds')->sum('amount_idr'));
        $this->getJson("$base/installation-orders/{$fixture['order']}/cancellation")->assertOk()->assertJsonPath('data.refund_remaining_idr', 0);
    }

    public function test_unpaid_cancellation_records_formal_credit_and_preserves_agreed_cost_receivable(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $fixture = $this->paidInstallFixture($org, false);
        $base = "/api/v1/organizations/$org";
        $this->postJson("$base/installation-orders/{$fixture['order']}/cancel-approved", ['request_id' => (string) Str::uuid(), 'expected_version' => 2,
            'approved_refund_idr' => 0, 'installation_cost_idr' => 20000, 'reason' => 'Approved sunk cost', 'confirmed' => true])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $fixture['invoice'], 'amount_idr' => 100000, 'credited_idr' => 80000, 'net_idr' => 20000, 'paid_at' => null]);
        $this->assertDatabaseHas('invoice_adjustments', ['invoice_id' => $fixture['invoice'], 'kind' => 'credit', 'amount_idr' => 80000]);
        $this->postJson("$base/payments/verify", ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$fixture['invoice']],
            'amount_idr' => 20000, 'method' => 'cash', 'reference' => 'cancelled-debt', 'confirmed' => true])->assertCreated();
        $this->assertDatabaseHas('subscriptions', ['id' => $fixture['sub'], 'status' => 'cancelled']);
        $this->assertDatabaseHas('installation_orders', ['id' => $fixture['order'], 'status' => 'cancelled']);
    }

    public function test_cancellation_requires_explicit_approval_permission_and_current_unactivated_order(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $fixture = $this->paidInstallFixture($org);
        $clerk = $this->identityUser();
        $this->memberFixture($org, $clerk, ['orders.read', 'orders.manage', 'payments.refund']);
        $this->identitySignIn($clerk);
        $path = "/api/v1/organizations/$org/installation-orders/{$fixture['order']}/cancel-approved";
        $input = ['request_id' => (string) Str::uuid(), 'expected_version' => 3, 'approved_refund_idr' => 100000,
            'installation_cost_idr' => 0, 'reason' => 'Synthetic', 'confirmed' => true];
        $this->postJson($path, $input)->assertForbidden();
        $this->identitySignIn($owner);
        $this->postJson($path, [...$input, 'expected_version' => 2])->assertConflict();
        $this->postJson($path, [...$input, 'confirmed' => false])->assertUnprocessable();
        $this->assertDatabaseCount('installation_cancellations', 0);
    }

    public function test_approved_termination_preserves_customer_and_debt_and_tracks_ont_return(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, $location, $sub, $product] = $this->serviceFixture($org);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'legacy_unbound']);
        $invoice = (string) Str::uuid();
        DB::table('invoices')->insert(['id' => $invoice, 'organization_id' => $org, 'subscription_id' => $sub, 'kind' => 'legacy_opening',
            'issued_on' => now('Asia/Jakarta')->toDateString(), 'due_on' => now('Asia/Jakarta')->toDateString(), 'amount_idr' => 120000, 'created_at' => now(), 'updated_at' => now()]);
        $path = "/api/v1/organizations/$org/subscriptions/$sub/termination";
        $input = ['request_id' => (string) Str::uuid(), 'expected_status' => 'legacy_unbound', 'expected_intent_version' => null,
            'reason' => 'Permanent termination approved', 'confirmed' => true];
        $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.status', 'pending_deprovision');
        $this->postJson($path, $input)->assertOk();
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'terminating']);
        $this->postJson("$path/complete", ['confirmed' => true])->assertOk()->assertJsonPath('data.status', 'terminated');
        $this->postJson("$path/complete", ['confirmed' => true])->assertOk();
        $this->postJson("$path/ont-return", ['status' => 'returned', 'reference' => 'ont-receipt-synthetic', 'confirmed' => true])->assertOk()->assertJsonPath('data.ont_return_status', 'returned');
        $this->postJson("$path/ont-return", ['status' => 'not_applicable', 'reference' => 'changed', 'confirmed' => true])->assertConflict();
        $this->assertDatabaseHas('customer_accounts', ['id' => $customer]);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'amount_idr' => 120000, 'paid_at' => null]);
        $this->postJson("/api/v1/organizations/$org/customers/$customer/locations/$location/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->assertJsonPath('data.status', 'pending_installation');
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'terminated']);
    }

    public function test_external_binding_blocks_termination_completion_without_network_evidence(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [, , $sub] = $this->serviceFixture($org);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'legacy_unbound']);
        DB::table('observed_network_bindings')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'subscription_id' => $sub,
            'nas_id' => (string) Str::uuid(), 'pppoe_username' => 'synthetic-bound', 'serial' => 'SYNTHETIC123', 'acs_device_id' => 'synthetic-acs',
            'observed_ip' => '192.0.2.20', 'note' => 'Synthetic external binding', 'bound_by' => $owner->id, 'observed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $path = "/api/v1/organizations/$org/subscriptions/$sub/termination";
        $this->postJson($path, ['request_id' => (string) Str::uuid(), 'expected_status' => 'legacy_unbound', 'expected_intent_version' => null,
            'reason' => 'No readback evidence', 'confirmed' => true])->assertCreated();
        $this->postJson("$path/complete", ['confirmed' => true])->assertConflict();
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'terminating']);
        $this->assertDatabaseHas('observed_network_bindings', ['subscription_id' => $sub, 'released_at' => null]);
        $this->assertDatabaseMissing('service_terminations', ['subscription_id' => $sub, 'status' => 'terminated']);
    }
}
