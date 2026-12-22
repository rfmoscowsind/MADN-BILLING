<?php

namespace App\Http\Controllers;

use App\Domain\Billing\InvoiceSettlement;
use App\Domain\Billing\TriPay;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Identity\PortalAccess;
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

        $query = DB::table('tripay_checkouts')->where('organization_id', $organization);
        if (! MembershipScope::all($request->user(), $organization)) {
            $query->whereExists(fn ($items) => $items->selectRaw('1')->from('tripay_checkout_items as scope_items')
                ->whereColumn('scope_items.organization_id', 'tripay_checkouts.organization_id')->whereColumn('scope_items.checkout_id', 'tripay_checkouts.id'))
                ->whereNotExists(function ($items) use ($request, $organization): void {
                    $items->selectRaw('1')->from('tripay_checkout_items as scope_items')->join('invoices as scope_invoice', function ($join): void {
                        $join->on('scope_invoice.organization_id', '=', 'scope_items.organization_id')->on('scope_invoice.id', '=', 'scope_items.invoice_id');
                    })->whereColumn('scope_items.organization_id', 'tripay_checkouts.organization_id')->whereColumn('scope_items.checkout_id', 'tripay_checkouts.id')
                        ->whereNotIn('scope_invoice.subscription_id', MembershipScope::subscriptionIds($request->user(), $organization));
                });
        }

        return response()->json(['data' => $query->orderByDesc('created_at')->orderBy('id')->paginate(50), 'meta' => [
            'enabled' => config('tripay.enabled') && (int) config('tripay.organization_id') === $organization,
            'sandbox' => (bool) config('tripay.sandbox'), 'channels' => array_values(config('tripay.channels')),
        ]]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        foreach (['billing.read', 'payments.read', 'payments.verify'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }

        return $this->createCheckout($request, $organization);
    }

    public function portalIndex(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $rows = DB::table('tripay_checkouts')->where('organization_id', $account->organization_id)
            ->where('customer_id', $account->customer_id)->orderByDesc('created_at')->orderBy('id')->paginate(50, $this->portalFields());

        return response()->json(['data' => $rows, 'meta' => [
            'enabled' => (bool) (config('tripay.enabled') && config('tripay.api_key') && config('tripay.private_key')
                && config('tripay.merchant_code') && config('tripay.channels')
                && (int) config('tripay.organization_id') === (int) $account->organization_id),
            'sandbox' => (bool) config('tripay.sandbox'), 'channels' => array_values(config('tripay.channels')),
        ]]);
    }

    public function portalStore(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $response = $this->createCheckout($request, (int) $account->organization_id, $account->customer_id);
        PortalAccess::binding($request->user(), $binding);
        $data = $response->getData(true)['data'];

        return response()->json(['data' => array_intersect_key($data, array_flip($this->portalFields()))], $response->getStatusCode());
    }

    public function portalRefresh(Request $request, string $binding, string $checkout): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        abort_unless(TriPay::organization() === (int) $account->organization_id, 403);
        abort_unless($request->all() === [], 422);
        $row = DB::table('tripay_checkouts')->where('organization_id', $account->organization_id)
            ->where('customer_id', $account->customer_id)->where('id', $checkout)->first();
        abort_unless($row, 404);
        abort_unless($row->provider_reference !== null, 409);
        $this->reconcile((int) $account->organization_id, $row->id, $row->provider_reference);
        PortalAccess::binding($request->user(), $binding);

        return response()->json(['data' => DB::table('tripay_checkouts')->where('organization_id', $account->organization_id)
            ->where('customer_id', $account->customer_id)->where('id', $row->id)->first($this->portalFields())]);
    }

    private function portalFields(): array
    {
        return ['id', 'channel', 'principal_idr', 'fee_customer_idr', 'total_idr', 'pay_code', 'status', 'expires_at', 'created_at', 'updated_at'];
    }

    private function createCheckout(Request $request, int $organization, ?string $portalCustomer = null): JsonResponse
    {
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
        [$checkout, $customer, $items] = DB::transaction(function () use ($request, $organization, $input, $ids, $key, $portalCustomer): array {
            $this->lock($organization);
            if ($portalCustomer !== null) {
                PortalAccess::requireCustomer($request->user(), $organization, $portalCustomer);
            } else {
                foreach (['billing.read', 'payments.read', 'payments.verify'] as $permission) {
                    Access::requirePermission($request->user(), $organization, $permission);
                }
            }
            $old = DB::table('tripay_checkouts')->where('organization_id', $organization)->where('request_id', $key)->first();
            if ($old) {
                abort_if($portalCustomer !== null && $old->customer_id !== $portalCustomer, 404);
                $previous = DB::table('tripay_checkout_items')->where('organization_id', $organization)->where('checkout_id', $old->id)
                    ->orderBy('invoice_id')->pluck('invoice_id')->all();
                abort_unless($previous === $ids && $old->channel === $input['channel'], 409);
                if ($portalCustomer === null) {
                    foreach (DB::table('invoices')->where('organization_id', $organization)->whereIn('id', $previous)->pluck('subscription_id') as $subscription) {
                        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
                    }
                }

                return [$old, null, []];
            }
            $invoices = DB::table('invoices')->where('organization_id', $organization)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($invoices->count() === count($ids), 404);
            if ($portalCustomer !== null) {
                abort_unless(DB::table('subscriptions')->where('organization_id', $organization)->where('customer_id', $portalCustomer)
                    ->whereIn('id', $invoices->pluck('subscription_id'))->count() === $invoices->pluck('subscription_id')->unique()->count(), 404);
            } else {
                foreach ($invoices->pluck('subscription_id')->unique() as $subscription) {
                    MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
                }
            }
            abort_if($invoices->contains(fn ($invoice) => in_array($invoice->kind, ['reversal_recovery', 'manual_recovery'], true)), 409, 'Replacement collection is manual-only pending provider sandbox verification.');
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
        $reference = null;
        $matched = false;
        $responseValid = false;
        $responded = false;
        $data = [];
        try {
            $data = TriPay::create($checkout, $customer, $items);
            $responded = true;
            $candidate = $data['reference'] ?? null;
            if (($data['merchant_ref'] ?? null) === $checkout->id && is_string($candidate)
                && preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $candidate)) {
                $reference = $candidate;
                $matched = TriPay::matches($checkout, $data, $reference);
                $responseValid = $matched && ($data['status'] ?? null) === 'UNPAID'
                    && is_scalar($data['pay_code'] ?? null) && preg_match('/^[0-9]{1,100}$/D', (string) $data['pay_code']);
            }
        } catch (Throwable) {
            // Do not retry a create with unknown outcome. Any valid provider reference is preserved below.
        }
        if ($reference !== null && $responseValid) {
            try {
                DB::transaction(function () use ($organization, $checkout, $reference, $data): void {
                    $this->lock($organization);
                    $row = $this->checkout($organization, $checkout->id);
                    if ($row->status === 'creating') {
                        DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $row->id)->update([
                            'provider_reference' => $reference, 'fee_customer_idr' => (int) $data['fee_customer'],
                            'total_idr' => (int) $data['amount'], 'pay_code' => (string) $data['pay_code'],
                            'status' => 'unpaid', 'review_reason' => null, 'updated_at' => now(),
                        ]);
                    }
                });
            } catch (Throwable) {
                $this->reviewCreate($organization, $checkout->id, $reference, 'create_persist_failed');
            }
        } else {
            $reason = $reference === null
                ? ($responded ? 'create_response_invalid' : 'create_outcome_unknown')
                : (! $matched ? 'provider_terms_mismatch' : 'create_response_invalid');
            $this->reviewCreate($organization, $checkout->id, $reference, $reason);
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
        if ($input['status'] === 'REFUND') {
            $this->recordSignedReversalConcern($organization, $checkout->id, $input['reference']);
            $checkout = $this->checkout($organization, $checkout->id);
        }
        if ($checkout->provider_reference !== null && $checkout->provider_reference !== $input['reference']) {
            if ($input['status'] !== 'REFUND') {
                $this->recordSignedReferenceConflict($organization, $checkout->id, $input['reference'], $input['status']);
            }
            abort(409);
        }
        $this->reconcile($organization, $checkout->id, $input['reference']);

        return response()->json(['success' => true]);
    }

    public function refresh(Request $request, int $organization, string $checkout): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        Access::requirePermission($request->user(), $organization, 'payments.verify');
        abort_unless(TriPay::organization() === $organization, 403);
        $row = $this->checkout($organization, $checkout);
        $this->requireCheckoutScope($request, $organization, $row->id);
        $input = $request->validate(['reference' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,120}$/D']]);
        $reference = $row->provider_reference ?? ($input['reference'] ?? null);
        abort_unless($reference, 422);
        abort_unless(! isset($input['reference']) || $input['reference'] === $reference, 409);
        $this->reconcile($organization, $row->id, $reference);
        $this->requireCheckoutScope($request, $organization, $row->id);

        return response()->json(['data' => $this->checkout($organization, $row->id)]);
    }

    private function requireCheckoutScope(Request $request, int $organization, string $checkout): void
    {
        $subscriptions = DB::table('tripay_checkout_items as items')->join('invoices as invoice', function ($join): void {
            $join->on('invoice.organization_id', '=', 'items.organization_id')->on('invoice.id', '=', 'items.invoice_id');
        })->where('items.organization_id', $organization)->where('items.checkout_id', $checkout)->pluck('invoice.subscription_id')->unique();
        abort_unless($subscriptions->isNotEmpty(), 404);
        foreach ($subscriptions as $subscription) {
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        }
    }

    private function reviewCreate(int $organization, string $id, ?string $reference, string $reason): void
    {
        try {
            DB::transaction(function () use ($organization, $id, $reference, $reason): void {
                $this->lock($organization);
                $row = $this->checkout($organization, $id);
                if ($row->status !== 'creating') {
                    return;
                }
                $update = ['status' => 'review_required', 'review_reason' => $reason, 'updated_at' => now()];
                if ($reference !== null && $row->provider_reference === null) {
                    $conflict = DB::table('tripay_checkouts')->where('organization_id', $organization)
                        ->where('provider_reference', $reference)->where('id', '!=', $id)->exists();
                    if ($conflict) {
                        $update['review_reason'] = 'provider_reference_conflict';
                    } else {
                        $update['provider_reference'] = $reference;
                    }
                }
                DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $id)->update($update);
                Audit::record('tripay.create_review_required', null, $organization, $id, [
                    'reason' => $update['review_reason'], 'has_reference' => isset($update['provider_reference']),
                ]);
            });
        } catch (Throwable) {
            // Last resort: checkout stays `creating`, which still blocks duplicate VA attempts.
        }
    }

    private function recordSignedReversalConcern(int $organization, string $id, string $reference): void
    {
        DB::transaction(function () use ($organization, $id, $reference): void {
            $this->lock($organization);
            $row = $this->checkout($organization, $id);
            if ($row->status === 'reversed') {
                return;
            }
            if ($row->status === 'review_required' && $row->review_reason === 'provider_reversal') {
                return;
            }
            $referenceConflict = $row->provider_reference !== null && $row->provider_reference !== $reference;
            $already = $row->status === 'review_required' && $row->review_reason === 'provider_reversal_signed';
            $update = ['status' => 'review_required', 'review_reason' => 'provider_reversal_signed', 'updated_at' => now()];
            if ($row->provider_reference === null) {
                $conflict = DB::table('tripay_checkouts')->where('organization_id', $organization)
                    ->where('provider_reference', $reference)->where('id', '!=', $id)->exists();
                if ($conflict) {
                    $referenceConflict = true;
                } else {
                    $update['provider_reference'] = $reference;
                }
            }
            DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $id)->update($update);
            if (! $already) {
                $metadata = ['checkout_id' => $id, 'reference' => $reference, 'source' => 'signed_callback'];
                if ($referenceConflict) {
                    $metadata['reference_conflict'] = true;
                }
                Audit::record('tripay.provider_reversal_reported', null, $organization, $row->payment_id ?? $id, $metadata);
            }
        });
    }

    private function recordSignedReferenceConflict(int $organization, string $id, string $reference, string $status): void
    {
        DB::transaction(function () use ($organization, $id, $reference, $status): void {
            $this->lock($organization);
            $row = $this->checkout($organization, $id);
            if ($row->status === 'reversed') {
                return;
            }
            if ($row->provider_reference === null || $row->provider_reference === $reference) {
                return;
            }
            if ($row->status === 'review_required' && $row->review_reason === 'provider_reference_conflict') {
                return;
            }
            $update = ['status' => 'review_required', 'updated_at' => now()];
            if (! ($row->status === 'review_required' && TriPay::reversalConcern($row->review_reason))) {
                $update['review_reason'] = 'provider_reference_conflict';
            }
            DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $id)->update($update);
            Audit::record('tripay.provider_reference_conflict', null, $organization, $row->payment_id ?? $id, [
                'checkout_id' => $id, 'reference' => $reference, 'stored_reference' => $row->provider_reference,
                'callback_status' => $status, 'source' => 'signed_callback',
            ]);
        });
    }

    private function reconcile(int $organization, string $id, string $reference): void
    {
        // Authoritative detail is fetched outside the ledger transaction, never inferred from callback status.
        $data = TriPay::detail($reference);
        DB::transaction(function () use ($organization, $id, $reference, $data): void {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->lock($organization);
            $row = $this->checkout($organization, $id);
            abort_if($row->provider_reference !== null && $row->provider_reference !== $reference, 409, 'Provider reference mismatch.');
            if ($row->status === 'reversed') {
                return;
            }
            $query = DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $id);
            $status = $data['status'] ?? null;
            $matches = TriPay::matches($row, $data, $reference);
            $identityMatches = ($data['merchant_ref'] ?? null) === $row->id && ($data['reference'] ?? null) === $reference;

            if ($row->payment_id !== null) {
                $payment = DB::table('payments')->where('organization_id', $organization)->where('id', $row->payment_id)->first();
                if (! $payment) {
                    if (! TriPay::reversalConcern($row->review_reason)
                        && ($row->status !== 'review_required' || $row->review_reason !== 'payment_record_missing')) {
                        $query->update(['status' => 'review_required', 'review_reason' => 'payment_record_missing', 'updated_at' => now()]);
                        Audit::record('tripay.payment_record_missing', null, $organization, $row->payment_id, ['checkout_id' => $id]);
                    }

                    return;
                }
            }

            if ($row->provider_reference === null
                && DB::table('tripay_checkouts')->where('organization_id', $organization)
                    ->where('provider_reference', $reference)->where('id', '!=', $id)->exists()) {
                if (! ($row->status === 'review_required' && TriPay::reversalConcern($row->review_reason))
                    && ($row->status !== 'review_required' || $row->review_reason !== 'provider_reference_conflict')) {
                    $query->update(['status' => 'review_required', 'review_reason' => 'provider_reference_conflict', 'updated_at' => now()]);
                    Audit::record('tripay.provider_reference_conflict', null, $organization, $row->payment_id ?? $id, [
                        'checkout_id' => $id, 'reference' => $reference,
                    ]);
                }

                return;
            }

            if (! $matches) {
                if ($row->status === 'review_required' && TriPay::reversalConcern($row->review_reason)) {
                    return;
                }
                if ($row->status !== 'review_required' || $row->review_reason !== 'provider_terms_mismatch') {
                    $update = ['status' => 'review_required', 'review_reason' => 'provider_terms_mismatch', 'updated_at' => now()];
                    if ($identityMatches && $row->provider_reference === null) {
                        $update['provider_reference'] = $reference;
                    }
                    $query->update($update);
                    Audit::record('tripay.provider_terms_mismatch', null, $organization, $row->payment_id ?? $id, [
                        'checkout_id' => $id, 'reference' => $reference,
                    ]);
                }

                return;
            }

            $terms = ['provider_reference' => $reference, 'fee_customer_idr' => (int) $data['fee_customer'],
                'total_idr' => (int) $data['amount'], 'updated_at' => now()];

            if ($row->payment_id !== null) {
                if ($status === 'REFUND') {
                    if ($row->status !== 'review_required' || $row->review_reason !== 'provider_reversal') {
                        $query->update(['status' => 'review_required', 'review_reason' => 'provider_reversal', 'updated_at' => now()]);
                        Audit::record('tripay.provider_reversal_detected', null, $organization, $row->payment_id, ['checkout_id' => $id]);
                    }
                }
                // A later or stale PAID detail never clears a review or rewrites the immutable ledger.

                return;
            }

            if ($status === 'REFUND') {
                if ($row->status !== 'review_required' || $row->review_reason !== 'provider_reversal') {
                    $update = ['status' => 'review_required', 'review_reason' => 'provider_reversal', 'updated_at' => now()];
                    if ($identityMatches) {
                        $update['provider_reference'] = $reference;
                    }
                    $query->update($update);
                    Audit::record('tripay.provider_reversal_detected', null, $organization, $row->payment_id ?? $id, ['checkout_id' => $id]);
                }

                return;
            }

            if ($row->status === 'review_required' && $row->review_reason !== 'create_outcome_unknown') {
                // Ambiguous or reversal review is never auto-cleared by a later detail snapshot.
                return;
            }

            if ($status !== 'PAID') {
                $mapped = match ($status) {
                    'UNPAID' => in_array($row->status, ['expired', 'failed'], true) ? $row->status : 'unpaid',
                    'EXPIRED' => 'expired',
                    'FAILED' => 'failed',
                    default => null,
                };
                if ($mapped === null) {
                    if ($row->status !== 'review_required' || $row->review_reason !== 'provider_status_review') {
                        $query->update([...$terms, 'status' => 'review_required', 'review_reason' => 'provider_status_review']);
                        Audit::record('tripay.provider_status_review', null, $organization, $row->payment_id ?? $id, ['checkout_id' => $id]);
                    }

                    return;
                }
                $query->update([...$terms, 'status' => $mapped, 'review_reason' => null]);

                return;
            }
            $paidAt = filter_var($data['paid_at'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => now()->timestamp + 300]]);
            if ($paidAt === false || $paidAt < strtotime($row->created_at) - 300) {
                $query->update([...$terms, 'status' => 'review_required', 'review_reason' => 'invalid_paid_timestamp']);
                Audit::record('tripay.invalid_paid_timestamp', null, $organization, $row->payment_id ?? $id, ['checkout_id' => $id]);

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
                && InvoiceSettlement::eligible($organization, $invoices, $id);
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
