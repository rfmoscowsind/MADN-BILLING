<?php

namespace Tests\Feature;

use App\Domain\Billing\TriPay;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TriPayTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_va_callback_checks_signature_and_detail_then_allocates_once(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000701');
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$status, &$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
                $this->assertSame(hash_hmac('sha256', 'QA'.$checkoutId.'100000', 'synthetic-private-key'), $request['signature']);
                $this->assertSame(100000, $request['amount']);
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'unpaid')->assertJsonPath('data.total_idr', 104000)->json('data.id');
        $this->postJson("$base/payments/tripay", $input)->assertOk()->assertJsonPath('data.id', $id);
        Http::assertSentCount(1);
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->signedCallback($id, false)->assertForbidden();
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseCount('payments', 0);
        $status = 'PAID';
        $this->signedCallback($id)->assertOk()->assertJsonPath('success', true);
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseHas('payments', ['method' => 'tripay', 'amount_idr' => 100000, 'gateway_fee_idr' => 4000, 'verified_by' => null]);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.allocated_idr', 100000)
            ->assertJsonPath('data.gateway_fee_idr', 4000)->assertJsonPath('data.customer_paid_idr', 104000);
        $this->assertSame(1, DB::table('installation_orders')->where('organization_id', $org)->where('status', 'ready_for_provisioning')->count());
    }

    public function test_late_va_receipt_after_manual_payment_is_unallocated(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000702');
        $checkoutId = null;
        $status = 'UNPAID';
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-qa', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertCreated();
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'exception']);
        $this->assertDatabaseHas('payments', ['organization_id' => $org, 'method' => 'tripay', 'unallocated_idr' => 100000]);
    }

    public function test_unknown_create_outcome_is_not_retried_and_amount_mismatch_does_not_settle(): void
    {
        [, $base, , $input] = $this->checkoutFixture('+6286200000703');
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/create' => Http::response([], 503)]);
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'review_required')->json('data.id');
        $this->postJson("$base/payments/tripay", $input)->assertOk();
        Http::assertSentCount(1);
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/detail*' => Http::response([
            'success' => true, 'data' => [...$this->providerData($id, 'PAID'), 'amount_received' => 99999],
        ])]);
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'review_reason' => 'provider_terms_mismatch']);
    }

    public function test_paid_provider_reversal_keeps_ledger_and_blocks_until_provider_reconfirms(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+628****0704');
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $sub = DB::table('invoices')->where('id', $invoice)->value('subscription_id');
        $payment = DB::table('payments')->where('request_id', $id)->first();
        $paidAt = DB::table('invoices')->where('id', $invoice)->value('paid_at');
        $this->assertNotNull($paidAt);
        $this->assertFalse(TriPay::disputed($org, $sub));
        $this->assertFalse(TriPay::disputedInvoice($org, $invoice));

        $status = 'REFUND';
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal']);
        $this->assertSame($paidAt, DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertTrue(TriPay::disputed($org, $sub));
        $this->assertTrue(TriPay::disputedInvoice($org, $invoice));
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_reversal_detected', 'subject_id' => $payment->id]);
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-after-reversal', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertConflict();

        $status = 'PAID';
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.review_reason', null);
        $this->assertFalse(TriPay::disputed($org, $sub));
        $this->assertFalse(TriPay::disputedInvoice($org, $invoice));
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_reversal_cleared', 'subject_id' => $payment->id]);
        $this->assertSame($paidAt, DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_unknown_create_review_recovers_by_provider_reference(): void
    {
        [, $base, , $input] = $this->checkoutFixture('+628****0705');
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/create' => Http::response([], 503)]);
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'create_outcome_unknown')->json('data.id');
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/detail*' => Http::response([
            'success' => true, 'data' => $this->providerData($id, 'UNPAID'),
        ])]);
        $this->postJson("$base/payments/tripay/$id/refresh", ['reference' => 'QA-VA-001'])->assertOk()
            ->assertJsonPath('data.status', 'unpaid')->assertJsonPath('data.provider_reference', 'QA-VA-001')
            ->assertJsonPath('data.review_reason', null);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unknown_create_review_can_be_abandoned_for_new_checkout(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+628****0706');
        $status = 'UNPAID';
        $checkoutId = null;
        $fail = true;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$fail) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
                if ($fail) {
                    return Http::response([], 503);
                }
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'create_outcome_unknown')->json('data.id');
        $abandon = ['note' => 'Checked provider dashboard: no transaction', 'confirmed' => true];
        $this->postJson("$base/payments/tripay/$id/abandon", [...$abandon, 'confirmed' => false])->assertUnprocessable();
        $this->postJson("$base/payments/tripay/$id/abandon", $abandon)->assertOk()
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.review_reason', null);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'tripay.create_outcome_abandoned']);
        $this->assertDatabaseCount('payments', 0);

        $fail = false;
        $newId = $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.status', 'unpaid')->json('data.id');
        $this->assertNotSame($id, $newId);
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_abandoned_unknown_create_still_accepts_late_verified_callback(): void
    {
        [, $base, $invoice, $input] = $this->checkoutFixture('+628****0708');
        $status = 'UNPAID';
        $checkoutId = null;
        $fail = true;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$fail) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
                if ($fail) {
                    return Http::response([], 503);
                }
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $this->postJson("$base/payments/tripay/$id/abandon", [
            'note' => 'Checked provider dashboard: no transaction', 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.status', 'failed');
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'paid']);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_reversed_unallocated_receipt_blocks_manual_refund(): void
    {
        [, $base, $invoice, $input] = $this->checkoutFixture('+628****0707');
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-before-reversal', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertCreated();
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'exception']);
        $payment = DB::table('payments')->where('request_id', $id)->first();
        $status = 'REFUND';
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal']);
        $this->postJson("$base/payments/{$payment->id}/refund", [
            'amount_idr' => 100000, 'reference' => 'qa-reversal-refund', 'reason' => 'Attempt after reversal',
            'returned_on' => now('Asia/Jakarta')->toDateString(), 'confirmed' => true,
        ])->assertConflict();
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    private function signedCallback(string $id, bool $valid = true)
    {
        $body = json_encode(['merchant_ref' => $id, 'reference' => 'QA-VA-001', 'status' => 'PAID', 'is_closed_payment' => 1], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/payments/tripay/callback', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => $valid ? hash_hmac('sha256', $body, 'synthetic-private-key') : 'invalid',
        ], $body);
    }

    private function providerData(string $id, string $status): array
    {
        return [
            'merchant_ref' => $id, 'reference' => 'QA-VA-001', 'payment_method' => 'BRIVA',
            'amount' => 104000, 'fee_customer' => 4000, 'fee_merchant' => 0, 'total_fee' => 4000, 'amount_received' => 100000,
            'pay_code' => '1234567890', 'status' => $status, 'paid_at' => now()->timestamp,
        ];
    }

    private function checkoutFixture(string $phone): array
    {
        $owner = $this->user($phone);
        $org = $this->organization($owner);
        $this->signIn($owner);
        config(['tripay.enabled' => true, 'tripay.sandbox' => true, 'tripay.organization_id' => $org,
            'tripay.merchant_code' => 'QA', 'tripay.api_key' => 'synthetic-api-key',
            'tripay.private_key' => 'synthetic-private-key', 'tripay.channels' => ['BRIVA']]);
        $base = "/api/v1/organizations/$org";
        [$sub] = $this->subscriptionFixture($base);
        $customer = DB::table('subscriptions')->where('id', $sub)->value('customer_id');
        DB::table('customer_accounts')->where('id', $customer)->update(['email' => 'qa@example.test']);
        $invoice = $this->invoiceFixture($base, $sub);

        return [$org, $base, $invoice, ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'channel' => 'BRIVA']];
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
