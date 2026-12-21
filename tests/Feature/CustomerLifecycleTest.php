<?php

namespace Tests\Feature;

use App\Domain\Billing\RecurringBilling;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $this->getJson($path)->assertOk()->assertJsonPath('data', null)->assertJsonPath('meta.subscription_status', 'legacy_unbound');
        $input = ['request_id' => (string) Str::uuid(), 'expected_status' => 'legacy_unbound', 'expected_intent_version' => null,
            'reason' => 'Permanent termination approved', 'confirmed' => true];
        $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.status', 'pending_deprovision');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'pending_deprovision')
            ->assertJsonPath('meta.subscription_status', 'terminating')->assertJsonPath('meta.network_intent', null);
        $this->postJson($path, $input)->assertOk();
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'terminating']);
        $this->postJson("$path/complete", ['confirmed' => true])->assertOk()->assertJsonPath('data.status', 'terminated');
        $this->postJson("$path/complete", ['confirmed' => true])->assertOk();
        $this->postJson("$path/ont-return", ['status' => 'returned', 'reference' => 'ont-receipt-synthetic', 'confirmed' => true])->assertOk()->assertJsonPath('data.ont_return_status', 'returned');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'terminated')
            ->assertJsonPath('data.ont_return_status', 'returned')->assertJsonPath('meta.subscription_status', 'terminated');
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

    public function test_cancelled_unprojected_reservation_keeps_its_original_evidence_and_releases_without_device_calls(): void
    {
        Http::preventStrayRequests();
        $f = $this->networkLifecycleFixture();
        $cancellation = $this->postJson($f['base'].'/installation-orders/'.$f['order'].'/cancel-approved', [
            'request_id' => (string) Str::uuid(), 'expected_version' => 2, 'approved_refund_idr' => 0,
            'installation_cost_idr' => 0, 'reason' => 'Unused synthetic reservation cancelled', 'confirmed' => true,
        ])->assertCreated()->assertJsonPath('data.network_intent.version', 1)->json('data.id');
        $jobs = DB::table('provisioning_outbox')->where('intent_id', $f['intent'])->orderBy('target')->get();
        $this->assertCount(2, $jobs);
        foreach ($jobs as $job) {
            $this->assertSame(1, $job->version);
            $this->assertSame('blocked', $job->status);
            $this->assertSame(0, $job->attempts);
            $this->assertNull($job->applied_at);
        }
        $path = $f['base'].'/installation-cancellations/'.$cancellation.'/release-network';
        $result = $this->postJson($path, ['expected_intent_version' => 1, 'confirmed' => true])
            ->assertOk()->assertJsonPath('data.status', 'released')->assertJsonMissingPath('data.disabled_applied_at')->json('data');
        $this->postJson($path, ['expected_intent_version' => 1, 'confirmed' => true])->assertOk()->assertExactJson(['data' => $result]);
        $resources = json_decode(DB::table('network_release_events')->where('id', $result['release_id'])->value('released_resources'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('never_projected', $resources['verification']);
        $this->assertNull($resources['disabled_applied_at']);
        $this->assertDatabaseHas('network_intents', ['id' => $f['intent'], 'version' => 1, 'applied_version' => 0, 'applied_at' => null]);
        Http::assertNothingSent();
    }

    public function test_termination_queues_a_fresh_disabled_version_for_a_previously_suspended_service(): void
    {
        Http::preventStrayRequests();
        $f = $this->networkLifecycleFixture();
        $old = CarbonImmutable::parse('2027-01-10 08:00:00', 'Asia/Jakarta');
        DB::table('network_intents')->where('id', $f['intent'])->update([
            'desired_state' => 'disabled', 'applied_state' => 'disabled', 'applied_version' => 1,
            'applied_at' => $old, 'activation_verified_at' => $old, 'installation_confirmed_at' => $old,
        ]);
        DB::table('subscriptions')->where('id', $f['sub'])->update(['status' => 'active', 'activated_at' => $old, 'activation_intent_id' => $f['intent']]);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 08:00:00', 'Asia/Jakarta'));
        $path = $f['base'].'/subscriptions/'.$f['sub'].'/termination';
        $this->postJson($path, ['request_id' => (string) Str::uuid(), 'expected_status' => 'active', 'expected_intent_version' => 1,
            'reason' => 'Permanent retirement after temporary suspension', 'confirmed' => true])->assertCreated()->assertJsonPath('data.expected_intent_version', 2);
        $this->assertDatabaseHas('network_intents', ['id' => $f['intent'], 'version' => 2, 'applied_version' => 1, 'desired_state' => 'disabled']);
        $this->assertSame(2, DB::table('provisioning_outbox')->where('intent_id', $f['intent'])->where('version', 2)->count());
        $this->postJson($path.'/complete', ['confirmed' => true])->assertConflict();
        $this->assertDatabaseHas('subscriptions', ['id' => $f['sub'], 'status' => 'terminating']);
        $this->assertDatabaseMissing('network_release_events', ['subscription_id' => $f['sub']]);
        Http::assertNothingSent();
    }

    public function test_delayed_completion_uses_immutable_shutdown_time_and_finalizes_earned_postpaid_once(): void
    {
        Http::preventStrayRequests();
        $f = $this->networkLifecycleFixture();
        $this->putJson($f['base'].'/settings/billing', ['anchor_day' => 1, 'lead_days' => 7, 'grace_days' => 3,
            'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'expected_version' => 0])->assertOk();
        DB::table('network_intents')->where('id', $f['intent'])->update([
            'desired_state' => 'enabled', 'applied_state' => 'enabled', 'applied_version' => 1, 'applied_at' => now(),
            'activation_verified_at' => now(), 'installation_confirmed_at' => now(), 'installation_confirmed_by' => $f['owner']->id,
            'installation_note' => 'Synthetic verified adapter fixture', 'first_period' => 'prorata',
        ]);
        RecurringBilling::enroll(DB::table('subscriptions')->where('id', $f['sub'])->first(), DB::table('network_intents')->where('id', $f['intent'])->first());
        DB::table('subscriptions')->where('id', $f['sub'])->update(['status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $f['intent']]);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 00:10:00', 'Asia/Jakarta'));
        $path = $f['base'].'/subscriptions/'.$f['sub'].'/termination';
        $termination = $this->postJson($path, ['request_id' => (string) Str::uuid(), 'expected_status' => 'active', 'expected_intent_version' => 1,
            'reason' => 'Synthetic permanent retirement', 'confirmed' => true])->assertCreated()->json('data.id');
        $shutdown = CarbonImmutable::parse('2027-01-20 00:15:00', 'Asia/Jakarta')->utc();
        DB::table('network_intents')->where('id', $f['intent'])->update(['applied_version' => 2, 'applied_state' => 'disabled', 'applied_at' => $shutdown]);
        DB::table('provisioning_outbox')->where('intent_id', $f['intent'])->where('version', 2)
            ->update(['status' => 'applied', 'reason' => 'readback_verified', 'applied_at' => $shutdown]);
        // Recovered lifecycle completion uses the authoritative immutable release
        // event. Fresh adapter/AAA readbacks are covered by NetworkReleaseTest.
        $release = (string) Str::uuid();
        $storedShutdown = DB::table('network_intents')->where('id', $f['intent'])->value('applied_at');
        DB::table('network_release_events')->insert(['id' => $release, 'organization_id' => $f['org'], 'subscription_id' => $f['sub'],
            'intent_id' => $f['intent'], 'intent_version' => 2, 'termination_id' => $termination, 'confirmed_by' => $f['owner']->id,
            'released_resources' => json_encode(['ipv4' => '192.0.2.10', 'ipv6' => [], 'mode' => 'pppoe',
                'verification' => 'live_disabled_readback', 'disabled_applied_at' => $storedShutdown], JSON_THROW_ON_ERROR), 'verified_at' => $shutdown]);
        DB::table('network_intents')->where('id', $f['intent'])->update(['released_at' => $shutdown, 'release_reference' => $release]);
        $this->travelTo(CarbonImmutable::parse('2027-01-23 18:00:00', 'Asia/Jakarta'));
        $result = $this->postJson($path.'/complete', ['confirmed' => true])->assertOk()->assertJsonPath('data.status', 'terminated')->json('data');
        $this->assertTrue(CarbonImmutable::parse($result['terminated_at'])->equalTo($shutdown));
        $invoice = DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->sole();
        $this->assertSame(91935, $invoice->amount_idr);
        $cycle = DB::table('billing_cycles')->where('invoice_id', $invoice->id)->sole();
        $calculation = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(19, $calculation['chargeable_days']);
        $this->assertSame('2027-01-20', $calculation['termination_cutoff_on']);
        $this->postJson($path.'/complete', ['confirmed' => true])->assertOk()->assertExactJson(['data' => $result]);
        $this->assertSame(1, DB::table('invoices')->where('subscription_id', $f['sub'])->where('kind', 'recurring')->count());
        $this->assertSame(1, DB::table('network_release_events')->where('subscription_id', $f['sub'])->count());
        Http::assertNothingSent();
    }

    private function networkLifecycleFixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00', 'Asia/Jakarta'));
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, $location] = $this->customerFixture($org);
        $base = "/api/v1/organizations/$org";
        $product = $this->postJson($base.'/products', ['code' => 'lifecycle-'.Str::random(6), 'name' => 'Synthetic postpaid service',
            'billing_mode' => 'postpaid', 'access_type' => 'pppoe', 'monthly_price_idr' => 150000, 'download_kbps' => 10000,
            'upload_kbps' => 5000, 'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(),
            'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free'])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $domain = $this->postJson($base.'/network/domains', ['name' => 'Synthetic lifecycle domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson($base.'/network/nas', ['name' => 'Synthetic lifecycle NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson($base.'/network/pools', ['name' => 'Synthetic lifecycle pool', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson($base.'/network/mappings', ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-lifecycle', 'radius_group' => 'synthetic-lifecycle'])->assertCreated()->json('data.id');
        $intent = $this->postJson("$base/subscriptions/$sub/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => '192.0.2.10', 'pppoe_username' => 'synthetic-lifecycle'])->assertCreated()->json('data.id');

        return compact('owner', 'org', 'base', 'sub', 'order', 'intent');
    }
}
