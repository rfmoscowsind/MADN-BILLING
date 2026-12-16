<?php

namespace App\Http\Controllers;

use App\Domain\Billing\InvoiceSettlement;
use App\Domain\Billing\TriPay;
use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

final class TriPayController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('tripay_checkouts')->where('organization_id', $organization)
            ->orderByDesc('created_at')->orderBy('id')->paginate(50), 'meta' => [
                'enabled' => config('tripay.enabled') && (int) config('tripay.organization_id') === $organization,
                'sandbox' => (bool) config('tripay.sandbox'), 'channels' => array_values(config('tripay.channels')),
            ]]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        foreach (['billing.read', 'payments.read', 'payments.verify'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        abort_unless(TriPay::organization() === $organization, 403);
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'invoice_ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'invoice_ids.*' => ['required', 'uuid'],
            'channel' => ['required', 'string', 'regex:/^[A-Z0-9]+VA$/D', Rule::in(config('tripay.channels'))],
        ]);
        $ids = array_map('strtolower', $input['invoice_ids']);
        sort($ids);
        abort_unless(count(array_unique($ids)) === count($ids), 422);
        $key = strtolower($input['request_id']);
        [$checkout, $customer, $items] = DB::transaction(function () use ($request, $organization, $input, $ids, $key): array {
            $this->lock($organization);
            $old = DB::table('tripay_checkouts')->where('organization_id', $organization)->where('request_id', $key)->first();
            if ($old) {
                $previous = DB::table('tripay_checkout_items')->where('organization_id', $organization)->where('checkout_id', $old->id)
                    ->orderBy('invoice_id')->pluck('invoice_id')->all();
                abort_unless($previous === $ids && $old->channel === $input['channel'], 409);

                return [$old, null, []];
            }
            $invoices = DB::table('invoices')->where('organization_id', $organization)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($invoices->count() === count($ids), 404);
            abort_unless(InvoiceSettlement::eligible($organization, $invoices), 409);
            abort_if(DB::table('tripay_checkout_items as i')->join('tripay_checkouts as c', function ($join): void {
                $join->on('c.organization_id', '=', 'i.organization_id')->on('c.id', '=', 'i.checkout_id');
            })->where('i.organization_id', $organization)->whereIn('i.invoice_id', $ids)
                ->whereIn('c.status', ['creating', 'unpaid', 'review_required'])->exists(), 409);
            $customers = DB::table('subscriptions')->where('organization_id', $organization)
                ->whereIn('id', $invoices->pluck('subscription_id'))->pluck('customer_id')->unique();
            abort_unless($customers->count() === 1, 409);
            $customer = DB::table('customer_accounts')->where('organization_id', $organization)->where('id', $customers->first())->first();
            abort_unless($customer && filter_var($customer->email, FILTER_VALIDATE_EMAIL), 422);
            $id = (string) Str::uuid();
            DB::table('tripay_checkouts')->insert([
                'id' => $id, 'organization_id' => $organization, 'customer_id' => $customer->id,
                'request_id' => $key, 'channel' => $input['channel'], 'principal_idr' => (int) $invoices->sum('net_idr'),
                'status' => 'creating', 'expires_at' => now()->addDay(), 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $items = [];
            foreach ($invoices as $invoice) {
                DB::table('tripay_checkout_items')->insert([
                    'organization_id' => $organization, 'checkout_id' => $id, 'invoice_id' => $invoice->id, 'amount_idr' => $invoice->net_idr,
                ]);
                $items[] = ['sku' => $invoice->id, 'name' => 'Invoice '.$invoice->id, 'price' => $invoice->net_idr, 'quantity' => 1];
            }
            Audit::record('tripay.checkout_reserved', $request->user()->id, $organization, $id);

            return [$this->checkout($organization, $id), $customer, $items];
        });
        if ($customer === null) {
            return response()->json(['data' => $checkout]);
        }
        try {
            $data = TriPay::create($checkout, $customer, $items);
            $reference = $data['reference'] ?? null;
            abort_unless(is_string($reference) && preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $reference)
                && TriPay::matches($checkout, $data, $reference) && ($data['status'] ?? null) === 'UNPAID'
                && is_scalar($data['pay_code'] ?? null) && preg_match('/^[0-9]{1,100}$/D', (string) $data['pay_code']), 409);
            DB::transaction(function () use ($organization, $checkout, $reference, $data): void {
                $this->lock($organization);
                $row = $this->checkout($organization, $checkout->id);
                if ($row->status === 'creating') {
                    DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $row->id)->update([
                        'provider_reference' => $reference, 'fee_customer_idr' => (int) $data['fee_customer'],
                        'total_idr' => (int) $data['amount'], 'pay_code' => (string) $data['pay_code'],
                        'status' => 'unpaid', 'updated_at' => now(),
                    ]);
                }
            });
        } catch (Throwable) {
            // Do not retry a create with unknown outcome. A signed callback or explicit detail reconciliation can recover it.
            DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $checkout->id)->where('status', 'creating')
                ->update(['status' => 'review_required', 'review_reason' => 'create_outcome_unknown', 'updated_at' => now()]);
        }

        return response()->json(['data' => $this->checkout($organization, $checkout->id)], 201);
    }

    public function callback(Request $request): JsonResponse
    {
        $organization = TriPay::organization();
        $body = $request->getContent();
        abort_unless(strlen($body) <= 16384 && $request->header('X-Callback-Event') === 'payment_status'
            && TriPay::signatureValid($body, (string) $request->header('X-Callback-Signature')), 403);
        $input = $request->validate([
            'merchant_ref' => ['required', 'uuid'],
            'reference' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,120}$/D'],
            'status' => ['required', Rule::in(['PAID', 'FAILED', 'EXPIRED', 'REFUND'])],
            'is_closed_payment' => ['required', 'in:1'],
        ]);
        $checkout = $this->checkout($organization, $input['merchant_ref']);
        abort_unless($checkout->provider_reference === null || $checkout->provider_reference === $input['reference'], 409);
        $this->reconcile($organization, $checkout->id, $input['reference']);

        return response()->json(['success' => true]);
    }

    public function refresh(Request $request, int $organization, string $checkout): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        Access::requirePermission($request->user(), $organization, 'payments.verify');
        abort_unless(TriPay::organization() === $organization, 403);
        $row = $this->checkout($organization, $checkout);
        $input = $request->validate(['reference' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,120}$/D']]);
        $reference = $row->provider_reference ?? ($input['reference'] ?? null);
        abort_unless($reference, 422);
        abort_unless(! isset($input['reference']) || $input['reference'] === $reference, 409);
        $this->reconcile($organization, $row->id, $reference);

        return response()->json(['data' => $this->checkout($organization, $row->id)]);
    }

    public function abandon(Request $request, int $organization, string $checkout): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        Access::requirePermission($request->user(), $organization, 'payments.verify');
        abort_unless(TriPay::organization() === $organization, 403);
        $input = $request->validate([
            'note' => ['required', 'string', 'max:500'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $row = DB::transaction(function () use ($request, $organization, $checkout, $input): object {
            $this->lock($organization);
            $row = $this->checkout($organization, $checkout);
            abort_unless($row->status === 'review_required' && $row->review_reason === 'create_outcome_unknown'
                && $row->payment_id === null && $row->provider_reference === null, 409,
                'Only an unknown create without a provider reference can be abandoned.');
            DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $row->id)
                ->update(['status' => 'failed', 'review_reason' => null, 'updated_at' => now()]);
            Audit::record('tripay.create_outcome_abandoned', $request->user()->id, $organization, $row->id, ['note' => $input['note']]);

            return $this->checkout($organization, $checkout);
        });

        return response()->json(['data' => $row]);
    }

    private function reconcile(int $organization, string $id, string $reference): void
    {
        // Authoritative detail is fetched outside the ledger transaction, never inferred from callback status.
        $data = TriPay::detail($reference);
        DB::transaction(function () use ($organization, $id, $reference, $data): void {
            $this->lock($organization);
            $row = $this->checkout($organization, $id);
            $query = DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $id);
            if (! TriPay::matches($row, $data, $reference)) {
                $query->update(['status' => 'review_required', 'review_reason' => 'provider_terms_mismatch', 'updated_at' => now()]);

                return;
            }
            $status = $data['status'] ?? null;
            $terms = ['provider_reference' => $reference, 'fee_customer_idr' => (int) $data['fee_customer'],
                'total_idr' => (int) $data['amount'], 'updated_at' => now()];
            if ($row->payment_id !== null) {
                if ($status === 'REFUND') {
                    if ($row->status !== 'review_required' || $row->review_reason !== 'provider_reversal') {
                        $query->update(['status' => 'review_required', 'review_reason' => 'provider_reversal', 'updated_at' => now()]);
                        Audit::record('tripay.provider_reversal_detected', null, $organization, $row->payment_id, ['checkout_id' => $id]);
                    }
                } elseif ($status === 'PAID' && $row->status === 'review_required') {
                    // Provider detail again confirms the original receipt; clear the review without touching the ledger.
                    $payment = DB::table('payments')->where('organization_id', $organization)->where('id', $row->payment_id)->first();
                    $restored = $payment && (int) $payment->unallocated_idr > 0 ? 'exception' : 'paid';
                    $query->update([...$terms, 'status' => $restored,
                        'review_reason' => $restored === 'exception' ? 'allocation_conflict' : null]);
                    Audit::record('tripay.provider_reversal_cleared', null, $organization, $row->payment_id, [
                        'checkout_id' => $id, 'status' => $restored,
                    ]);
                }

                return;
            }
            if ($status !== 'PAID') {
                $query->update([...$terms, 'status' => match ($status) {
                    'UNPAID' => in_array($row->status, ['expired', 'failed'], true) ? $row->status : 'unpaid',
                    'EXPIRED' => 'expired',
                    'FAILED' => 'failed',
                    default => 'review_required',
                }, 'review_reason' => in_array($status, ['UNPAID', 'EXPIRED', 'FAILED'], true) ? null : 'provider_status_review']);

                return;
            }
            $paidAt = filter_var($data['paid_at'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => now()->timestamp + 300]]);
            if ($paidAt === false || $paidAt < strtotime($row->created_at) - 300) {
                $query->update([...$terms, 'status' => 'review_required', 'review_reason' => 'invalid_paid_timestamp']);

                return;
            }
            $items = DB::table('tripay_checkout_items')->where('organization_id', $organization)->where('checkout_id', $id)->get()->keyBy('invoice_id');
            $invoices = DB::table('invoices')->where('organization_id', $organization)->whereIn('id', $items->keys())->orderBy('id')->lockForUpdate()->get();
            $subs = DB::table('subscriptions')->where('organization_id', $organization)->whereIn('id', $invoices->pluck('subscription_id'))
                ->orderBy('id')->lockForUpdate()->get();
            DB::table('installation_orders')->where('organization_id', $organization)->whereIn('subscription_id', $subs->pluck('id'))
                ->orderBy('subscription_id')->lockForUpdate()->get();
            $eligible = $items->isNotEmpty() && $invoices->count() === $items->count() && $subs->pluck('customer_id')->unique()->values()->all() === [$row->customer_id]
                && $invoices->sum('net_idr') === $row->principal_idr
                && $invoices->every(fn ($invoice) => $invoice->net_idr === $items[$invoice->id]->amount_idr)
                && InvoiceSettlement::eligible($organization, $invoices);
            $payment = (string) Str::uuid();
            DB::table('payments')->insert([
                'id' => $payment, 'organization_id' => $organization, 'request_id' => $id, 'method' => 'tripay', 'reference' => $reference,
                'customer_id' => $row->customer_id, 'amount_idr' => $row->principal_idr, 'gateway_fee_idr' => (int) $data['fee_customer'],
                'verified_by' => null, 'verified_at' => now(), 'unallocated_idr' => $eligible ? 0 : $row->principal_idr,
                'exception_reason' => $eligible ? null : 'Late or conflicting gateway receipt; manual review required.',
            ]);
            if ($eligible) {
                InvoiceSettlement::allocate($organization, $payment, $invoices, null);
            }
            $query->update([...$terms, 'payment_id' => $payment, 'status' => $eligible ? 'paid' : 'exception',
                'review_reason' => $eligible ? null : 'allocation_conflict']);
            Audit::record('tripay.receipt_verified', null, $organization, $payment, ['checkout_id' => $id, 'allocated' => $eligible]);
        });
    }

    private function checkout(int $organization, string $id): object
    {
        $row = DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function lock(int $organization): void
    {
        DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
    }
}
