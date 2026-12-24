<?php

namespace Tests\Feature;

use App\Domain\Billing\TriPay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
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
        DB::statement("SET LOCAL TIME ZONE 'Asia/Jakarta'");
        $this->signedCallback($id)->assertOk()->assertJsonPath('success', true);
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseHas('payments', ['method' => 'tripay', 'amount_idr' => 100000, 'gateway_fee_idr' => 4000, 'verified_by' => null]);
        $now = now('UTC')->timestamp;
        foreach ([DB::table('payments')->where('request_id', $id)->value('verified_at'),
            DB::table('tripay_checkouts')->where('id', $id)->value('updated_at'),
            DB::table('invoices')->where('id', $invoice)->value('paid_at')] as $timestamp) {
            $this->assertNotNull($timestamp);
            $this->assertLessThanOrEqual(5, abs(CarbonImmutable::parse($timestamp)->utc()->timestamp - $now));
        }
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
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000703');
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/create' => Http::response([], 503)]);
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'create_outcome_unknown')->json('data.id');
        $this->postJson("$base/payments/tripay", $input)->assertOk();
        Http::assertSentCount(1);
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->postJson("$base/payments/tripay/$id/abandon", ['note' => 'Unsafe', 'confirmed' => true])->assertNotFound();
        $this->assertTrue(TriPay::disputedInvoice($org, $invoice));
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-during-unknown-create', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertConflict();
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/detail*' => Http::response([
            'success' => true, 'data' => [...$this->providerData($id, 'PAID'), 'amount_received' => 99999],
        ])]);
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_terms_mismatch']);
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $org, 'event' => 'tripay.create_outcome_abandoned']);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_create_terms_mismatch_preserves_known_provider_reference_and_blocks_duplicate_va(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000709');
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => [
                    ...$this->providerData($checkoutId, 'UNPAID'), 'amount_received' => 99999,
                ]]);
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_terms_mismatch')
            ->assertJsonPath('data.provider_reference', 'QA-VA-001')->json('data.id');
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'provider_reference' => 'QA-VA-001', 'review_reason' => 'provider_terms_mismatch',
        ]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'tripay.create_review_required']);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();

        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_terms_mismatch');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_signed_refund_records_concern_before_detail_failure_and_never_auto_clears(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000710');
        $status = 'UNPAID';
        $checkoutId = null;
        $detail = null;
        $detailStatus = 200;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$detail, &$detailStatus) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
            }
            if ($detailStatus !== 200) {
                return Http::response([], $detailStatus);
            }

            return Http::response(['success' => true, 'data' => $detail ?? $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $payment = DB::table('payments')->where('request_id', $id)->first();
        $sub = DB::table('invoices')->where('id', $invoice)->value('subscription_id');
        $paidAt = DB::table('invoices')->where('id', $invoice)->value('paid_at');
        $this->assertNotNull($paidAt);

        $detailStatus = 503;
        $this->signedCallback($id, true, 'REFUND')->assertStatus(503);
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal_signed',
            'provider_reference' => 'QA-VA-001',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_reported', 'subject_id' => $payment->id,
        ]);
        $this->assertSame($paidAt, DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertTrue(TriPay::disputed($org, $sub));
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-after-signed-refund', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertConflict();

        $detailStatus = 200;
        $detail = $this->providerData($id, 'PAID');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reversal_signed');
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_reversal_cleared']);

        $detail = $this->providerData($id, 'REFUND');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_detected', 'subject_id' => $payment->id,
        ]);
        $this->assertSame($paidAt, DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_lagging_paid_after_signed_refund_stays_fail_closed(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000711');
        $status = 'UNPAID';
        $checkoutId = null;
        $detail = null;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$detail) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
            }

            return Http::response(['success' => true, 'data' => $detail ?? $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $payment = DB::table('payments')->where('request_id', $id)->first();
        $paidAt = DB::table('invoices')->where('id', $invoice)->value('paid_at');

        $detail = $this->providerData($id, 'PAID');
        $this->signedCallback($id, true, 'REFUND')->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal_signed',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_reported', 'subject_id' => $payment->id,
        ]);
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_reversal_cleared']);
        $this->assertSame($paidAt, DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);

        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reversal_signed');

        $detail = $this->providerData($id, 'REFUND');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_detected', 'subject_id' => $payment->id,
        ]);

        $detail = $this->providerData($id, 'PAID');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_reversal_cleared']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_out_of_order_signed_refund_before_payment_stays_fail_closed(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000712');
        $status = 'UNPAID';
        $checkoutId = null;
        $detail = null;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$detail) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
            }

            return Http::response(['success' => true, 'data' => $detail ?? $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');

        $detail = $this->providerData($id, 'PAID');
        $this->signedCallback($id, true, 'REFUND')->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal_signed',
            'provider_reference' => 'QA-VA-001',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_reported', 'subject_id' => $id,
        ]);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-out-of-order', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertConflict();

        $detail = $this->providerData($id, 'REFUND');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_detected', 'subject_id' => $id,
        ]);
        $this->assertDatabaseCount('payments', 0);

        $detail = $this->providerData($id, 'PAID');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_paid_provider_reversal_keeps_ledger_and_never_auto_clears(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000704');
        $status = 'UNPAID';
        $checkoutId = null;
        $detail = null;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$detail) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $detail ?? $this->providerData($checkoutId, $status)]);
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
        $this->signedCallback($id, true, 'REFUND')->assertOk();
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
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertTrue(TriPay::disputed($org, $sub));
        $this->assertTrue(TriPay::disputedInvoice($org, $invoice));
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_reversal_cleared']);
        $this->assertSame($paidAt, DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);

        $detail = [...$this->providerData($id, 'PAID'), 'amount_received' => 99999];
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_unknown_create_review_recovers_by_provider_reference(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000705');
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/create' => Http::response([], 503)]);
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'create_outcome_unknown')->json('data.id');
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/detail*' => Http::response([
            'success' => true, 'data' => $this->providerData($id, 'UNPAID'),
        ])]);
        $this->postJson("$base/payments/tripay/$id/refresh", ['reference' => 'QA-VA-001'])->assertOk()
            ->assertJsonPath('data.status', 'unpaid')->assertJsonPath('data.provider_reference', 'QA-VA-001')
            ->assertJsonPath('data.review_reason', null);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_late_callback_after_unknown_create_settles_once(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000706');
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/create' => Http::response([], 503)]);
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'create_outcome_unknown')->json('data.id');
        Http::fake(['https://tripay.co.id/api-sandbox/transaction/detail*' => Http::response([
            'success' => true, 'data' => $this->providerData($id, 'PAID'),
        ])]);
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'paid', 'review_reason' => null, 'provider_reference' => 'QA-VA-001',
        ]);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'tripay.receipt_verified']);
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_historical_failed_abandoned_checkout_still_settles_late_callback(): void
    {
        [, $base, $invoice, $input] = $this->checkoutFixture('+6286200000713');
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        DB::table('tripay_checkouts')->where('id', $id)->update([
            'status' => 'failed', 'review_reason' => null, 'provider_reference' => null,
            'fee_customer_idr' => null, 'total_idr' => null, 'pay_code' => null,
        ]);
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'paid', 'review_reason' => null, 'provider_reference' => 'QA-VA-001',
        ]);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_reversed_unallocated_receipt_blocks_manual_refund(): void
    {
        [, $base, $invoice, $input] = $this->checkoutFixture('+6286200000707');
        $status = 'UNPAID';
        $checkoutId = null;
        $detail = null;
        $detailStatus = 200;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$detail, &$detailStatus) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
            }
            if ($detailStatus !== 200) {
                return Http::response([], $detailStatus);
            }

            return Http::response(['success' => true, 'data' => $detail ?? $this->providerData($checkoutId, $status)]);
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
        $refund = [
            'amount_idr' => 100000, 'reference' => 'qa-reversal-refund', 'reason' => 'Attempt after reversal',
            'returned_on' => now('Asia/Jakarta')->toDateString(), 'confirmed' => true,
        ];

        $detailStatus = 503;
        $this->signedCallback($id, true, 'REFUND')->assertStatus(503);
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal_signed',
        ]);
        $this->postJson("$base/payments/{$payment->id}/refund", $refund)->assertConflict();
        $this->assertDatabaseCount('payment_refunds', 0);

        $detailStatus = 200;
        $detail = $this->providerData($id, 'REFUND');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->postJson("$base/payments/{$payment->id}/refund", $refund)->assertConflict();
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_terms_mismatch_on_paid_receipt_requires_review_and_never_auto_clears(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000714');
        $status = 'UNPAID';
        $checkoutId = null;
        $detail = null;
        Http::fake(function ($request) use (&$checkoutId, &$status, &$detail) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
            }

            return Http::response(['success' => true, 'data' => $detail ?? $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $paidAt = DB::table('invoices')->where('id', $invoice)->value('paid_at');
        $this->assertNotNull($paidAt);

        $detail = [...$this->providerData($id, 'PAID'), 'amount_received' => 99999];
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_terms_mismatch',
        ]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_terms_mismatch']);
        $this->assertSame($paidAt, DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();

        $detail = $this->providerData($id, 'PAID');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'provider_terms_mismatch');
        $this->assertDatabaseCount('payments', 1);

        $detail = $this->providerData($id, 'REFUND');
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_detected',
        ]);

        $detail = [...$this->providerData($id, 'REFUND'), 'amount_received' => 99999];
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.review_reason', 'provider_reversal');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_missing_payment_record_fails_closed(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000715');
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
        $missing = (string) Str::uuid();
        DB::statement('ALTER TABLE tripay_checkouts DROP CONSTRAINT tripay_checkouts_organization_id_payment_id_foreign');
        DB::table('tripay_checkouts')->where('id', $id)->update(['payment_id' => $missing]);

        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'payment_record_missing');
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.payment_record_missing', 'subject_id' => $missing,
        ]);
        $this->assertDatabaseCount('payments', 1);
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'payment_record_missing');
        $this->assertSame(1, DB::table('audit_events')->where('organization_id', $org)
            ->where('event', 'tripay.payment_record_missing')->count());
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_tripay_refresh_requires_permission_and_org_scope(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000716');
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $clerk = $this->user('+6286200000717');
        $outsider = $this->user('+6286200000718');
        $role = $this->postJson("$base/roles", ['name' => 'VA reader', 'permissions' => ['payments.read']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $clerk->id, 'role_ids' => [$role]])->assertCreated();
        $this->signIn($clerk);
        $this->postJson("$base/payments/tripay/$id/refresh")->assertForbidden();
        $this->signIn($outsider);
        $this->postJson("$base/payments/tripay/$id/refresh")->assertNotFound();
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'unpaid']);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_signed_refund_with_stale_reference_still_records_concern_without_touching_ledger(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000719');
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $this->signedCallback($id, true, 'REFUND', 'STALE-VA-001')->assertStatus(409);
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal_signed',
            'provider_reference' => 'QA-VA-001',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reversal_reported', 'subject_id' => $id,
        ]);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_refresh_race_with_changed_provider_reference_fails_closed_without_poisoning_terms(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000720');
        $checkoutId = null;
        $race = false;
        Http::fake(function ($request) use (&$checkoutId, &$race) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
            }
            if ($race) {
                DB::table('tripay_checkouts')->where('id', $checkoutId)->update([
                    'provider_reference' => 'QA-VA-RACE-001', 'updated_at' => now(),
                ]);
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'PAID')]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $race = true;
        $this->postJson("$base/payments/tripay/$id/refresh")->assertConflict();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'unpaid', 'review_reason' => null, 'provider_reference' => 'QA-VA-RACE-001',
        ]);
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $org, 'event' => 'tripay.provider_terms_mismatch']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_reconcile_provider_reference_conflict_fails_closed(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000721');
        $checkoutId = null;
        $reference = 'QA-VA-001';
        Http::fake(function ($request) use (&$checkoutId, &$reference) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => [
                    ...$this->providerData($checkoutId, 'UNPAID'), 'reference' => $reference,
                ]]);
            }

            return Http::response(['success' => true, 'data' => [
                ...$this->providerData($checkoutId, 'PAID'), 'reference' => 'QA-VA-001',
            ]]);
        });
        $first = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.provider_reference', 'QA-VA-001')->json('data.id');
        [$sub2] = $this->subscriptionFixture($base, 'test2');
        $customer2 = DB::table('subscriptions')->where('id', $sub2)->value('customer_id');
        DB::table('customer_accounts')->where('id', $customer2)->update(['email' => 'qa2@example.test']);
        $invoice2 = $this->invoiceFixture($base, $sub2);
        $reference = 'QA-VA-002';
        $second = $this->postJson("$base/payments/tripay", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice2], 'channel' => 'BRIVA',
        ])->assertCreated()->assertJsonPath('data.provider_reference', 'QA-VA-002')->json('data.id');
        DB::table('tripay_checkouts')->where('id', $second)->update([
            'provider_reference' => null, 'status' => 'unpaid', 'review_reason' => null,
        ]);
        $checkoutId = $second;
        $this->postJson("$base/payments/tripay/$second/refresh", ['reference' => 'QA-VA-001'])->assertOk()
            ->assertJsonPath('data.status', 'review_required')
            ->assertJsonPath('data.review_reason', 'provider_reference_conflict')
            ->assertJsonPath('data.provider_reference', null);
        $this->assertDatabaseHas('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reference_conflict', 'subject_id' => $second,
        ]);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice2)->value('paid_at'));
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $first, 'provider_reference' => 'QA-VA-001']);
    }

    #[DataProvider('mismatchedCallbackStatuses')]
    public function test_signed_callback_reference_mismatch_fails_closed_with_audit(string $status, string $phone): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture($phone);
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');

        $this->signedCallback($id, false, $status, 'QA-VA-CONFLICT')->assertForbidden();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'unpaid', 'review_reason' => null, 'provider_reference' => 'QA-VA-001',
        ]);
        $this->assertDatabaseMissing('audit_events', [
            'organization_id' => $org, 'event' => 'tripay.provider_reference_conflict',
        ]);

        $this->signedCallback($id, true, $status, 'QA-VA-CONFLICT')->assertStatus(409);
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reference_conflict',
            'provider_reference' => 'QA-VA-001', 'payment_id' => null,
        ]);
        $audit = DB::table('audit_events')->where('organization_id', $org)
            ->where('event', 'tripay.provider_reference_conflict')->where('subject_id', $id)->first();
        $this->assertNotNull($audit);
        $details = json_decode($audit->details, true);
        $this->assertSame($id, $details['checkout_id'] ?? null);
        $this->assertSame('QA-VA-CONFLICT', $details['reference'] ?? null);
        $this->assertSame('QA-VA-001', $details['stored_reference'] ?? null);
        $this->assertSame($status, $details['callback_status'] ?? null);
        $this->assertSame('signed_callback', $details['source'] ?? null);
        $this->assertCount(5, $details);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));

        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-after-reference-conflict-'.$status, 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertConflict();
        $this->postJson("$base/payments/tripay", [
            ...$input, 'request_id' => (string) Str::uuid(),
        ])->assertConflict();
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        Http::assertSentCount(1);
    }

    public static function mismatchedCallbackStatuses(): array
    {
        return [['PAID', '+6286200000731'], ['FAILED', '+6286200000732'], ['EXPIRED', '+6286200000733']];
    }

    public function test_creating_checkout_blocks_manual_collection_but_matching_callback_reconciles_own_checkout(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000734');
        $checkoutId = null;
        $status = 'UNPAID';
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        DB::table('tripay_checkouts')->where('id', $id)->update([
            'status' => 'creating', 'provider_reference' => null,
            'fee_customer_idr' => null, 'total_idr' => null, 'pay_code' => null,
        ]);

        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'cash',
            'reference' => 'manual-during-creating', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertConflict();
        $this->assertTrue(TriPay::disputedInvoice($org, $invoice));
        $this->assertFalse(TriPay::disputedInvoice($org, $invoice, $id));
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));

        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $id, 'status' => 'paid', 'review_reason' => null, 'provider_reference' => 'QA-VA-001',
        ]);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
    }

    public function test_signed_refund_reference_collision_is_audited_without_adopting_reference(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000735');
        $checkoutId = null;
        $reference = 'QA-VA-001';
        Http::fake(function ($request) use (&$checkoutId, &$reference) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];

                return Http::response(['success' => true, 'data' => [
                    ...$this->providerData($checkoutId, 'UNPAID'), 'reference' => $reference,
                ]]);
            }

            return Http::response([], 503);
        });
        $first = $this->postJson("$base/payments/tripay", $input)->assertCreated()
            ->assertJsonPath('data.provider_reference', 'QA-VA-001')->json('data.id');
        [$sub2] = $this->subscriptionFixture($base, 'test2');
        $customer2 = DB::table('subscriptions')->where('id', $sub2)->value('customer_id');
        DB::table('customer_accounts')->where('id', $customer2)->update(['email' => 'qa2@example.test']);
        $invoice2 = $this->invoiceFixture($base, $sub2);
        $reference = 'QA-VA-002';
        $second = $this->postJson("$base/payments/tripay", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice2], 'channel' => 'BRIVA',
        ])->assertCreated()->assertJsonPath('data.provider_reference', 'QA-VA-002')->json('data.id');
        DB::table('tripay_checkouts')->where('id', $second)->update([
            'provider_reference' => null, 'status' => 'unpaid', 'review_reason' => null,
        ]);

        $this->signedCallback($second, true, 'REFUND', 'QA-VA-001')->assertStatus(503);
        $this->assertDatabaseHas('tripay_checkouts', [
            'id' => $second, 'status' => 'review_required', 'review_reason' => 'provider_reversal_signed',
            'provider_reference' => null,
        ]);
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $first, 'provider_reference' => 'QA-VA-001']);
        $audit = DB::table('audit_events')->where('organization_id', $org)
            ->where('event', 'tripay.provider_reversal_reported')->where('subject_id', $second)->first();
        $this->assertNotNull($audit);
        $details = json_decode($audit->details, true);
        $this->assertTrue($details['reference_conflict'] ?? false);
        $this->assertDatabaseCount('payments', 0);
        $this->assertNull(DB::table('invoices')->where('id', $invoice2)->value('paid_at'));
        $this->assertNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
    }

    public function test_confirmed_full_principal_reversal_preserves_original_and_creates_one_manual_replacement(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000791');
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$status, &$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $original = DB::table('invoices')->where('id', $invoice)->first();
        $receipt = DB::table('payments')->where('request_id', $id)->first();
        $status = 'REFUND';
        $this->signedCallback($id, true, 'REFUND')->assertOk();
        $path = "$base/payments/tripay/$id/reversal";
        $today = now('Asia/Jakarta')->toDateString();
        $body = ['principal_idr' => 100000, 'evidence_reference' => 'qa-settlement-1', 'reversed_on' => $today,
            'replacement_due_on' => now('Asia/Jakarta')->addDays(7)->toDateString(), 'note' => 'Synthetic full principal evidence', 'confirmed' => true];
        $this->getJson($path)->assertOk()->assertJsonPath('data', null)->assertJsonPath('meta.enabled', false);
        $this->postJson($path, $body)->assertForbidden();
        config(['tripay.reversal_resolution_enabled' => true]);
        $status = 'PAID';
        $this->postJson($path, $body)->assertConflict();
        $status = 'REFUND';
        $this->postJson($path, [...$body, 'principal_idr' => 99999])->assertConflict();
        $this->postJson($path, [...$body, 'confirmed' => false])->assertUnprocessable();
        $this->assertDatabaseCount('tripay_reversals', 0);
        $reversal = $this->postJson($path, $body)->assertCreated()->assertJsonPath('data.principal_idr', 100000)
            ->assertJsonPath('data.unallocated_idr', 0)->assertJsonCount(1, 'data.replacements')->json('data');
        $replacement = $reversal['replacements'][0]['replacement_invoice_id'];
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'reversed']);
        $this->assertDatabaseHas('invoices', ['id' => $replacement, 'kind' => 'reversal_recovery', 'amount_idr' => 100000, 'isolation_eligible_on' => null]);
        $this->assertEquals($original, DB::table('invoices')->where('id', $invoice)->first());
        $this->assertEquals($receipt, DB::table('payments')->where('id', $receipt->id)->first());
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertTrue(TriPay::disputed($org, $original->subscription_id));
        $this->assertDatabaseCount('service_holds', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.invoiced_idr', 100000)
            ->assertJsonPath('data.new_billed_idr', 100000)->assertJsonPath('data.recovery_issued_idr', 100000)
            ->assertJsonPath('data.reversed_principal_idr', 100000)->assertJsonPath('data.effective_allocated_idr', 0)
            ->assertJsonPath('data.received_idr', 100000)->assertJsonPath('data.net_received_idr', 0)
            ->assertJsonPath('data.outstanding_idr', 100000);
        $this->postJson("$base/payments/tripay", [...$input, 'request_id' => (string) Str::uuid(), 'invoice_ids' => [$replacement]])->assertConflict();
        $replacementReceipt = ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$replacement], 'method' => 'cash',
            'reference' => 'qa-replacement-receipt', 'amount_idr' => 100000, 'confirmed' => true];
        $this->postJson("$base/payments/verify", $replacementReceipt)->assertCreated();
        $this->postJson("$base/payments/verify", $replacementReceipt)->assertOk();
        $this->assertFalse(TriPay::disputed($org, $original->subscription_id));
        $this->getJson($path)->assertOk()->assertJsonPath('data.id', $reversal['id']);
        $this->assertNotNull($this->getJson($path)->json('data.replacements.0.paid_at'));
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.invoiced_idr', 100000)
            ->assertJsonPath('data.effective_allocated_idr', 100000)->assertJsonPath('data.net_received_idr', 100000)
            ->assertJsonPath('data.outstanding_idr', 0);
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $this->signedCallback($id, true, 'REFUND')->assertOk();
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.id', $reversal['id']);
        $this->postJson($path, [...$body, 'note' => 'Changed evidence'])->assertConflict();
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'reversed']);
        $this->assertDatabaseCount('tripay_reversals', 1);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('payment_allocations', 2);
        $this->assertDatabaseCount('service_holds', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'tripay.reversal_reconciled', 'subject_id' => $reversal['id']]);
        $owner = auth()->user();
        $outsider = $this->user('+6286200000792');
        $otherOrg = $this->organization($outsider);
        $this->signIn($outsider);
        $this->getJson("$base/payments/tripay/$id/reversal")->assertNotFound();
        $this->getJson("/api/v1/organizations/$otherOrg/payments/tripay/$id/reversal")->assertNotFound();
        $this->signIn($owner);
    }

    public function test_full_reversal_of_unallocated_receipt_does_not_duplicate_invoice_or_allow_refund(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000793');
        config(['tripay.reversal_resolution_enabled' => true]);
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$status, &$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice],
            'method' => 'cash', 'reference' => 'qa-already-settled', 'amount_idr' => 100000, 'confirmed' => true])->assertCreated();
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $receipt = DB::table('payments')->where('request_id', $id)->first();
        $this->assertSame(100000, $receipt->unallocated_idr);
        $status = 'REFUND';
        $this->signedCallback($id, true, 'REFUND')->assertOk();
        $today = now('Asia/Jakarta')->toDateString();
        $body = ['principal_idr' => 100000, 'evidence_reference' => 'qa-settlement-2', 'reversed_on' => $today,
            'replacement_due_on' => null, 'note' => 'Synthetic unallocated reversal', 'confirmed' => true];
        $path = "$base/payments/tripay/$id/reversal";
        $this->getJson($path)->assertOk()->assertJsonPath('meta.replacement_required', false);
        $this->postJson($path, $body)->assertCreated()->assertJsonPath('data.unallocated_idr', 100000)->assertJsonCount(0, 'data.replacements');
        $this->getJson("$base/payments/exceptions")->assertOk()->assertJsonPath('data.data.0.reversed_idr', 100000)
            ->assertJsonPath('data.data.0.remaining_idr', 0)->assertJsonPath('data.data.0.refunded_idr', 0);
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.invoiced_idr', 100000)
            ->assertJsonPath('data.recovery_issued_idr', 0)->assertJsonPath('data.outstanding_idr', 0)
            ->assertJsonPath('data.received_idr', 200000)->assertJsonPath('data.net_received_idr', 100000)
            ->assertJsonPath('data.reversed_unallocated_idr', 100000)->assertJsonPath('data.unallocated_open_idr', 0);
        $this->postJson("$base/payments/{$receipt->id}/refund", ['amount_idr' => 100000, 'reference' => 'qa-extra-return',
            'reason' => 'Synthetic duplicate prevention', 'returned_on' => $today, 'confirmed' => true])->assertConflict();
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertEquals($receipt, DB::table('payments')->where('id', $receipt->id)->first());
    }

    public function test_reversal_with_previous_external_refund_stays_under_review(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000794');
        config(['tripay.reversal_resolution_enabled' => true]);
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$status, &$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice],
            'method' => 'cash', 'reference' => 'qa-prior-manual', 'amount_idr' => 100000, 'confirmed' => true])->assertCreated();
        $status = 'PAID';
        $this->signedCallback($id)->assertOk();
        $receipt = DB::table('payments')->where('request_id', $id)->first();
        $today = now('Asia/Jakarta')->toDateString();
        $this->postJson("$base/payments/{$receipt->id}/refund", ['amount_idr' => 10000, 'reference' => 'qa-prior-return',
            'reason' => 'Synthetic earlier partial return', 'returned_on' => $today, 'confirmed' => true])->assertCreated();
        $status = 'REFUND';
        $this->signedCallback($id, true, 'REFUND')->assertOk();
        $this->postJson("$base/payments/tripay/$id/reversal", ['principal_idr' => 100000,
            'evidence_reference' => 'qa-conflicting-evidence', 'reversed_on' => $today, 'replacement_due_on' => null,
            'note' => 'Synthetic overlapping return', 'confirmed' => true])->assertConflict();
        $this->assertDatabaseCount('tripay_reversals', 0);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseHas('tripay_checkouts', ['id' => $id, 'status' => 'review_required', 'review_reason' => 'provider_reversal']);
        $this->assertDatabaseCount('payment_refunds', 1);
    }

    public function test_bound_customer_creates_and_refreshes_only_own_sanitized_checkout(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000801');
        $owner = auth()->user();
        $portal = $this->user('+6286200000802');
        $binding = $this->portalBindingFixture($org, $invoice, $portal);
        [$otherSub] = $this->subscriptionFixture($base, 'portal-other');
        $otherInvoice = $this->invoiceFixture($base, $otherSub);
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$status, &$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $this->signIn($portal);
        $path = "/api/v1/me/portal/$binding/checkouts";
        $this->getJson($path)->assertOk()->assertJsonPath('meta.sandbox', true)->assertJsonPath('meta.enabled', true)->assertJsonCount(0, 'data.data');
        foreach (['api_key', 'private_key', 'merchant_code', 'channels'] as $setting) {
            $configured = config('tripay.'.$setting);
            config(['tripay.'.$setting => $setting === 'channels' ? [] : null]);
            $this->getJson($path)->assertOk()->assertJsonPath('meta.enabled', false);
            config(['tripay.'.$setting => $configured]);
        }
        $this->postJson($path, [...$input, 'invoice_ids' => [$otherInvoice]])->assertNotFound();
        Http::assertNothingSent();
        $response = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.status', 'unpaid')
            ->assertJsonMissingPath('data.created_by')->assertJsonMissingPath('data.provider_reference')
            ->assertJsonMissingPath('data.request_id')->assertJsonMissingPath('data.customer_id');
        $id = $response->json('data.id');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $id);
        Http::assertSentCount(1);
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.data')->assertJsonMissingPath('data.data.0.provider_reference');
        $status = 'PAID';
        $this->postJson("$path/$id/refresh", [])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->postJson("$path/$id/refresh", [])->assertOk();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertNull(DB::table('invoices')->where('id', $otherInvoice)->value('paid_at'));
        $this->postJson("$path/$id/refresh", ['reference' => 'NOT-ALLOWED'])->assertUnprocessable();
        $this->getJson("$base/payments/tripay")->assertNotFound();
        $this->signIn($owner);
        $customer = DB::table('customer_portal_bindings')->where('id', $binding)->value('customer_id');
        $this->postJson("$base/customers/$customer/portal-bindings/$binding/release", ['reason' => 'Verified account unlink', 'confirmed' => true])->assertOk();
        $this->signIn($portal);
        $this->getJson($path)->assertNotFound();
        $this->postJson("$path/$id/refresh", [])->assertNotFound();
    }

    public function test_portal_binding_revocation_during_checkout_never_returns_payment_details(): void
    {
        [$org, , $invoice, $input] = $this->checkoutFixture('+6286200000803');
        $owner = auth()->user();
        $portal = $this->user('+6286200000804');
        $binding = $this->portalBindingFixture($org, $invoice, $portal);
        Http::fake(function ($request) use ($binding, $owner) {
            DB::table('customer_portal_bindings')->where('id', $binding)->update(['released_at' => now(), 'released_by' => $owner->id, 'release_reason' => 'Synthetic concurrent reviewed unlink']);

            return Http::response(['success' => true, 'data' => $this->providerData($request['merchant_ref'], 'UNPAID')]);
        });
        $this->signIn($portal);
        $this->postJson("/api/v1/me/portal/$binding/checkouts", $input)->assertNotFound()->assertJsonMissingPath('data');
        $this->assertDatabaseCount('tripay_checkouts', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->getJson("/api/v1/me/portal/$binding/checkouts")->assertNotFound();
    }

    public function test_callback_public_alias_uses_same_verified_settlement_without_login(): void
    {
        [, $base, $invoice, $input] = $this->checkoutFixture('+6286200000805');
        $checkoutId = null;
        $status = 'UNPAID';
        Http::fake(function ($request) use (&$checkoutId, &$status) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, $status)]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        auth()->logout();
        $body = json_encode(['merchant_ref' => $id, 'reference' => 'QA-VA-001', 'status' => 'PAID', 'is_closed_payment' => 1], JSON_THROW_ON_ERROR);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CALLBACK_EVENT' => 'payment_status'];
        $this->call('POST', '/payment/tripay/callback', [], [], [], [...$headers, 'HTTP_X_CALLBACK_SIGNATURE' => 'invalid'], $body)->assertForbidden();
        $this->assertDatabaseCount('payments', 0);
        $status = 'PAID';
        for ($i = 0; $i < 2; $i++) {
            $response = $this->call('POST', '/payment/tripay/callback', [], [], [], [...$headers, 'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $body, 'synthetic-private-key')], $body)
                ->assertOk()->assertJsonPath('success', true);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertNotNull(DB::table('invoices')->where('id', $invoice)->value('paid_at'));
        $this->getJson('/payment/tripay/callback')->assertMethodNotAllowed();
    }

    public function test_scoped_finance_checkout_inventory_and_refresh_follow_service_assignment(): void
    {
        [$org, $base, $invoice, $input] = $this->checkoutFixture('+6286200000806');
        $owner = auth()->user();
        $area = $this->postJson("$base/access-scopes", ['kind' => 'area', 'name' => 'Synthetic selected area'])->assertCreated()->json('data.id');
        $subscription = DB::table('invoices')->where('id', $invoice)->value('subscription_id');
        $location = DB::table('subscriptions')->where('id', $subscription)->value('location_id');
        DB::table('service_locations')->where('id', $location)->update(['area_scope_id' => $area]);
        $checkoutId = null;
        Http::fake(function ($request) use (&$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => $this->providerData($checkoutId, 'UNPAID')]);
        });
        $id = $this->postJson("$base/payments/tripay", $input)->assertCreated()->json('data.id');
        $staff = $this->user('+6286200000807');
        $role = $this->postJson("$base/roles", ['name' => 'Scoped finance', 'permissions' => ['billing.read', 'payments.read', 'payments.verify']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $staff->id, 'role_ids' => [$role], 'access_scope' => ['all' => false, 'area_ids' => [$area]]])->assertCreated();
        $this->signIn($staff);
        $this->getJson("$base/payments/tripay")->assertOk()->assertJsonCount(1, 'data.data');
        $this->postJson("$base/payments/tripay/$id/refresh", [])->assertOk();
        DB::table('service_locations')->where('id', $location)->update(['area_scope_id' => null]);
        $this->getJson("$base/payments/tripay")->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson("$base/payments/tripay/$id/refresh", [])->assertNotFound();
        $this->postJson("$base/payments/tripay", $input)->assertNotFound();
        $this->signIn($owner);
        $this->getJson("$base/payments/tripay")->assertOk()->assertJsonCount(1, 'data.data');
    }

    private function portalBindingFixture(int $org, string $invoice, User $user): string
    {
        $sub = DB::table('invoices')->where('id', $invoice)->value('subscription_id');
        $customer = DB::table('subscriptions')->where('id', $sub)->value('customer_id');

        return $this->postJson("/api/v1/organizations/$org/customers/$customer/portal-bindings", [
            'request_id' => (string) Str::uuid(), 'user_id' => $user->id, 'expected_customer_version' => 1,
            'verification_reference' => 'synthetic-portal-payment', 'identity_and_ownership_verified' => true,
        ])->assertCreated()->json('data.id');
    }

    private function signedCallback(string $id, bool $valid = true, string $status = 'PAID', string $reference = 'QA-VA-001')
    {
        $body = json_encode(['merchant_ref' => $id, 'reference' => $reference, 'status' => $status, 'is_closed_payment' => 1], JSON_THROW_ON_ERROR);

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
