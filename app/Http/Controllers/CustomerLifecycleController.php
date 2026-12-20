<?php

namespace App\Http\Controllers;

use App\Domain\Billing\RecurringBilling;
use App\Domain\Identity\Audit;
use App\Domain\Identity\IdentitySession;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\NetworkRelease;
use App\Domain\Network\Provisioning;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class CustomerLifecycleController
{
    public function cancellation(Request $request, int $organization, string $order): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'orders.read');
        $row = DB::table('installation_orders')->where('organization_id', $organization)->where('id', $order)->first();
        abort_unless($row, 404);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
        $cancellation = DB::table('installation_cancellations')->where('organization_id', $organization)->where('order_id', $order)->first();

        return response()->json(['data' => $cancellation === null ? null : $this->cancellationData($organization, $cancellation)]);
    }

    public function cancelApproved(Request $request, int $organization, string $order): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'orders.read');
        Access::requirePermission($request->user(), $organization, 'orders.cancel_approved');
        $data = $request->validate([
            'request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:2', 'max:2147483646'],
            'approved_refund_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'installation_cost_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'reason' => ['required', 'string', 'max:500'], 'confirmed' => ['required', 'accepted'],
        ]);
        if ((int) $data['approved_refund_idr'] > 0) {
            Access::requirePermission($request->user(), $organization, 'payments.refund');
        }
        [$row, $created] = DB::transaction(function () use ($request, $organization, $order, $data): array {
            $this->lockOrganization($organization);
            Access::requirePermission($request->user(), $organization, 'orders.cancel_approved');
            if ((int) $data['approved_refund_idr'] > 0) {
                Access::requirePermission($request->user(), $organization, 'payments.refund');
            }
            $orderRef = DB::table('installation_orders')->where('organization_id', $organization)->where('id', $order)->first();
            abort_unless($orderRef, 404);
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $orderRef->subscription_id);
            $old = DB::table('installation_cancellations')->where('organization_id', $organization)->where('request_id', strtolower($data['request_id']))->first();
            if ($old) {
                abort_unless($old->order_id === $order && (int) $old->approved_refund_idr === (int) $data['approved_refund_idr']
                    && (int) $old->installation_cost_idr === (int) $data['installation_cost_idr'] && $old->reason === $data['reason'], 409);

                return [$old, false];
            }
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $orderRef->subscription_id)->lockForUpdate()->first();
            $current = DB::table('installation_orders')->where('organization_id', $organization)->where('id', $order)->lockForUpdate()->first();
            abort_unless($sub->status === 'pending_installation' && $sub->activated_at === null && $current->approved_at !== null
                && in_array($current->status, ['awaiting_installation_payment', 'ready_for_provisioning'], true)
                && (int) $current->version === (int) $data['expected_version'], 409);
            $invoice = DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $sub->id)->where('kind', 'installation')->lockForUpdate()->first();
            $allocation = $invoice === null ? null : DB::table('payment_allocations')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->first();
            $refund = (int) $data['approved_refund_idr'];
            $cost = (int) $data['installation_cost_idr'];
            abort_if($refund > 0 && ($invoice === null || $invoice->paid_at === null || $allocation === null), 409);
            if ($allocation) {
                $payment = DB::table('payments')->where('organization_id', $organization)->where('id', $allocation->payment_id)->lockForUpdate()->first();
                abort_if($refund > $this->remainingInvoicePrincipal($organization, $invoice->id, (int) $allocation->amount_idr) || $refund > $this->remainingPaymentPrincipal($organization, $payment), 409);
            } elseif ($invoice) {
                abort_if($cost > (int) $invoice->net_idr, 422);
                $credit = (int) $invoice->net_idr - $cost;
                if ($credit > 0) {
                    DB::table('invoice_adjustments')->insert([
                        'id' => (string) Str::uuid(), 'organization_id' => $organization, 'invoice_id' => $invoice->id,
                        'kind' => 'credit', 'amount_idr' => $credit, 'reference' => null, 'returned_on' => null,
                        'note' => $data['reason'], 'calculation' => json_encode(['basis' => 'approved_installation_cancellation', 'retained_cost_idr' => $cost], JSON_THROW_ON_ERROR),
                        'recorded_by' => $request->user()->id, 'created_at' => now(),
                    ]);
                    DB::table('invoices')->where('id', $invoice->id)->update([
                        'credited_idr' => (int) $invoice->credited_idr + $credit, 'waived_at' => $cost === 0 ? now() : null, 'updated_at' => now(),
                    ]);
                }
            } else {
                abort_if($cost > 0, 422, 'Issue the agreed installation invoice before retaining an unpaid cost.');
            }
            $id = (string) Str::uuid();
            DB::table('installation_cancellations')->insert([
                'id' => $id, 'organization_id' => $organization, 'order_id' => $order, 'subscription_id' => $sub->id,
                'request_id' => strtolower($data['request_id']), 'invoice_id' => $invoice?->id, 'payment_id' => $allocation?->payment_id,
                'approved_refund_idr' => $refund, 'installation_cost_idr' => $cost, 'reason' => $data['reason'],
                'approved_by' => $request->user()->id, 'approved_at' => now(),
            ]);
            DB::table('installation_orders')->where('id', $order)->update([
                'status' => 'cancelled', 'version' => (int) $current->version + 1, 'cancel_reason' => $data['reason'], 'updated_at' => now(),
            ]);
            DB::table('subscriptions')->where('id', $sub->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->disableIntent($organization, $sub->id);
            Audit::record('installation.cancellation_approved', $request->user()->id, $organization, $id, [
                'order_id' => $order, 'subscription_id' => $sub->id, 'refund_idr' => $refund, 'installation_cost_idr' => $cost, 'reason' => $data['reason'],
            ]);

            return [DB::table('installation_cancellations')->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $this->cancellationData($organization, $row)], $created ? 201 : 200);
    }

    public function refundCancellation(Request $request, int $organization, string $cancellation): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'orders.read');
        Access::requirePermission($request->user(), $organization, 'payments.refund');
        $data = $request->validate([
            'amount_idr' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'returned_on' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500'],
            'funds_returned_manually' => ['required', 'accepted'],
        ]);
        abort_if($data['returned_on'] > now('Asia/Jakarta')->toDateString(), 422);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $cancellation, $data): array {
            $this->lockOrganization($organization);
            Access::requirePermission($request->user(), $organization, 'payments.refund');
            $parent = DB::table('installation_cancellations')->where('organization_id', $organization)->where('id', $cancellation)->lockForUpdate()->first();
            abort_unless($parent, 404);
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $parent->subscription_id);
            $reference = strtolower($data['reference']);
            $old = DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->where('reference', $reference)->first();
            if ($old) {
                abort_unless($old->cancellation_id === $cancellation && (int) $old->amount_idr === (int) $data['amount_idr']
                    && $old->returned_on === $data['returned_on'] && $old->reason === $data['reason'], 409);

                return [$old, false];
            }
            abort_unless($parent->payment_id !== null && $parent->invoice_id !== null, 409);
            foreach (['payment_refunds' => 'reference', 'invoice_adjustments' => 'reference', 'payment_corrections' => 'evidence_reference', 'tripay_reversals' => 'evidence_reference'] as $table => $field) {
                abort_if(DB::table($table)->where('organization_id', $organization)->where($field, $reference)->exists(), 409);
            }
            $payment = DB::table('payments')->where('organization_id', $organization)->where('id', $parent->payment_id)->lockForUpdate()->first();
            abort_unless($payment, 409);
            abort_if($data['returned_on'] < CarbonImmutable::parse($payment->verified_at)->setTimezone('Asia/Jakarta')->toDateString(), 422);
            $refunded = (int) DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->where('cancellation_id', $cancellation)->sum('amount_idr');
            $amount = (int) $data['amount_idr'];
            abort_if($refunded + $amount > (int) $parent->approved_refund_idr || $amount > $this->remainingPaymentPrincipal($organization, $payment), 409);
            $allocated = (int) DB::table('payment_allocations')->where('organization_id', $organization)->where('invoice_id', $parent->invoice_id)->where('payment_id', $payment->id)->value('amount_idr');
            abort_if($amount > $this->remainingInvoicePrincipal($organization, $parent->invoice_id, $allocated), 409);
            $id = (string) Str::uuid();
            DB::table('installation_cancellation_refunds')->insert([
                'id' => $id, 'organization_id' => $organization, 'cancellation_id' => $cancellation, 'payment_id' => $parent->payment_id,
                'invoice_id' => $parent->invoice_id, 'amount_idr' => $amount, 'reference' => $reference,
                'returned_on' => $data['returned_on'], 'reason' => $data['reason'], 'recorded_by' => $request->user()->id, 'created_at' => now(),
            ]);
            Audit::record('installation.cancellation_refund_recorded', $request->user()->id, $organization, $id,
                ['cancellation_id' => $cancellation, 'payment_id' => $payment->id, 'amount_idr' => $amount]);

            return [DB::table('installation_cancellation_refunds')->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function releaseCancelledNetwork(Request $request, int $organization, string $cancellation): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'orders.cancel_approved');
        Access::requirePermission($request->user(), $organization, 'network.provision');
        $data = $request->validate(['expected_intent_version' => ['required', 'integer', 'min:0'], 'confirmed' => ['required', 'accepted']]);
        $result = DB::transaction(function () use ($request, $organization, $cancellation, $data): array {
            $this->lockOrganization($organization);
            $row = DB::table('installation_cancellations')->where('organization_id', $organization)->where('id', $cancellation)->first();
            abort_unless($row, 404);
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
            DB::table('subscriptions')->where('organization_id', $organization)->where('id', $row->subscription_id)->lockForUpdate()->first();

            $actor = IdentitySession::current($request);
            Access::requirePermission($actor, $organization, 'orders.cancel_approved');
            Access::requirePermission($actor, $organization, 'network.provision');
            try {
                $result = NetworkRelease::confirmAndRelease($organization, $row->subscription_id, (int) $data['expected_intent_version'], $row->id, $actor->id);
            } catch (\RuntimeException) {
                abort(409);
            }
            $actor = IdentitySession::current($request);
            Access::requirePermission($actor, $organization, 'orders.cancel_approved');
            Access::requirePermission($actor, $organization, 'network.provision');
            MembershipScope::requireResource($actor, $organization, 'subscription', $row->subscription_id);

            return ['status' => $result['status'], 'release_id' => $result['release_id']];
        });

        return response()->json(['data' => $result]);
    }

    public function termination(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeSubscription($request, $organization, $subscription);

        return response()->json([
            'data' => DB::table('service_terminations')->where('organization_id', $organization)->where('subscription_id', $subscription)->first(),
            'meta' => [
                'subscription_status' => DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->value('status'),
                'network_intent' => DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', $subscription)
                    ->first(['id', 'version', 'desired_state', 'applied_version', 'applied_state', 'released_at']),
            ],
        ]);
    }

    public function terminate(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeSubscription($request, $organization, $subscription, true);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'], 'expected_status' => ['required', Rule::in(['active', 'legacy_unbound'])],
            'expected_intent_version' => ['present', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'], 'confirmed' => ['required', 'accepted'],
        ]);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $subscription, $data): array {
            $this->lockOrganization($organization);
            $this->authorizeSubscription($request, $organization, $subscription, true);
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            $old = DB::table('service_terminations')->where('organization_id', $organization)->where('request_id', strtolower($data['request_id']))->first();
            if ($old) {
                abort_unless($old->subscription_id === $subscription && $old->reason === $data['reason'], 409);

                return [$old, false];
            }
            abort_unless($sub->status === $data['expected_status'], 409);
            $intent = DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', $subscription)->lockForUpdate()->first();
            abort_unless(($intent === null && $data['expected_intent_version'] === null)
                || ($intent !== null && (int) $intent->version === (int) $data['expected_intent_version']), 409);
            $intent = $this->disableIntent($organization, $subscription);
            $id = (string) Str::uuid();
            DB::table('service_terminations')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription, 'request_id' => strtolower($data['request_id']),
                'intent_id' => $intent?->id, 'expected_intent_version' => $intent?->version,
                'reason' => $data['reason'], 'approved_by' => $request->user()->id, 'approved_at' => now(),
            ]);
            DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'terminating', 'updated_at' => now()]);
            Audit::record('subscription.termination_approved', $request->user()->id, $organization, $subscription,
                ['termination_id' => $id, 'reason' => $data['reason'], 'desired_intent_version' => $intent?->version]);

            return [DB::table('service_terminations')->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function completeTermination(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeSubscription($request, $organization, $subscription, true);
        Access::requirePermission($request->user(), $organization, 'network.provision');
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $row = DB::transaction(function () use ($request, $organization, $subscription): object {
            $this->lockOrganization($organization);
            $this->authorizeSubscription($request, $organization, $subscription, true);
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            $query = DB::table('service_terminations')->where('organization_id', $organization)->where('subscription_id', $subscription);
            $row = (clone $query)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->status === 'terminated') {
                return $row;
            }
            Access::requirePermission($request->user(), $organization, 'network.provision');
            try {
                $release = NetworkRelease::confirmAndRelease($organization, $subscription, (int) ($row->expected_intent_version ?? 0), $row->id, $request->user()->id);
            } catch (\RuntimeException) {
                abort(409);
            }
            $this->authorizeSubscription($request, $organization, $subscription, true);
            Access::requirePermission(IdentitySession::current($request), $organization, 'network.provision');
            $disabledAt = isset($release['disabled_applied_at']) ? CarbonImmutable::parse($release['disabled_applied_at'])->utc() : null;
            if ($disabledAt === null) {
                // A never-active reservation has no earned-service shutdown instant.
                // An enrolled or previously active service must supply real evidence.
                abort_if($sub->activated_at !== null || DB::table('billing_accounts')->where('organization_id', $organization)
                    ->where('subscription_id', $subscription)->exists(), 409);
                $effectiveAt = CarbonImmutable::parse($row->approved_at)->utc();
            } else {
                abort_if($disabledAt->greaterThan(CarbonImmutable::now())
                    || $disabledAt->lessThan(CarbonImmutable::parse($row->approved_at)), 409);
                $effectiveAt = $disabledAt;
            }
            $billing = RecurringBilling::finalizeTermination($organization, $sub, $effectiveAt->setTimezone('Asia/Jakarta')->toDateString());
            $query->update(['status' => 'terminated', 'terminated_at' => $effectiveAt, 'completed_by' => $request->user()->id]);
            DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'terminated', 'updated_at' => now()]);
            Audit::record('subscription.terminated', $request->user()->id, $organization, $subscription,
                ['termination_id' => $row->id, 'disabled_applied_at' => $disabledAt?->toISOString(), 'billing' => $billing]);

            return $query->first();
        });

        return response()->json(['data' => $row]);
    }

    public function recordOntReturn(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeSubscription($request, $organization, $subscription, true);
        $data = $request->validate([
            'status' => ['required', Rule::in(['returned', 'not_applicable'])],
            'reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'], 'confirmed' => ['required', 'accepted'],
        ]);
        $row = DB::transaction(function () use ($request, $organization, $subscription, $data): object {
            $this->lockOrganization($organization);
            $this->authorizeSubscription($request, $organization, $subscription, true);
            $query = DB::table('service_terminations')->where('organization_id', $organization)->where('subscription_id', $subscription);
            $row = (clone $query)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->ont_return_status !== 'pending') {
                abort_unless($row->ont_return_status === $data['status'] && $row->ont_return_reference === $data['reference'], 409);

                return $row;
            }
            $query->update(['ont_return_status' => $data['status'], 'ont_return_reference' => $data['reference'],
                'ont_return_recorded_at' => now(), 'ont_return_recorded_by' => $request->user()->id]);
            Audit::record('subscription.ont_return_recorded', $request->user()->id, $organization, $subscription, ['termination_id' => $row->id, 'status' => $data['status']]);

            return $query->first();
        });

        return response()->json(['data' => $row]);
    }

    private function authorizeSubscription(Request $request, int $organization, string $subscription, bool $write = false): void
    {
        $actor = IdentitySession::current($request);
        Access::requirePermission($actor, $organization, 'subscriptions.read');
        if ($write) {
            Access::requirePermission($actor, $organization, 'subscriptions.terminate');
        }
        MembershipScope::requireResource($actor, $organization, 'subscription', $subscription);
    }

    private function lockOrganization(int $organization): void
    {
        DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
    }

    private function disableIntent(int $organization, string $subscription): ?object
    {
        $query = DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', $subscription);
        $intent = (clone $query)->lockForUpdate()->first();
        if ($intent === null) {
            return $intent;
        }
        abort_if($intent->released_at !== null, 409);
        if (NetworkRelease::neverProjected($intent)) {
            return $intent;
        }
        // Even an already disabled service needs this approval's own version and
        // verified completion time; an older cuti/security receipt is not its cutoff.
        $query->update(['desired_state' => 'disabled', 'version' => (int) $intent->version + 1]);
        $intent = $query->first();
        Provisioning::queue($intent);

        return $intent;
    }

    private function cancellationData(int $organization, object $row): array
    {
        $refunded = (int) DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->where('cancellation_id', $row->id)->sum('amount_idr');
        $intent = DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', $row->subscription_id)->first(['id', 'version', 'desired_state', 'applied_version', 'applied_state', 'released_at']);

        return [...(array) $row, 'refunded_idr' => $refunded, 'refund_remaining_idr' => (int) $row->approved_refund_idr - $refunded, 'network_intent' => $intent];
    }

    private function remainingInvoicePrincipal(int $organization, string $invoice, int $allocated): int
    {
        $refunded = (int) DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->where('invoice_id', $invoice)->sum('amount_idr');
        $refunded += (int) DB::table('invoice_adjustments')->where('organization_id', $organization)->where('invoice_id', $invoice)->where('kind', 'refund')->sum('amount_idr');
        $refunded += (int) DB::table('payment_correction_items')->where('organization_id', $organization)->where('invoice_id', $invoice)->sum('amount_idr');
        if (DB::table('tripay_reversal_items')->where('organization_id', $organization)->where('original_invoice_id', $invoice)->exists()) {
            return 0;
        }

        return max(0, $allocated - $refunded);
    }

    private function remainingPaymentPrincipal(int $organization, object $payment): int
    {
        $refunds = (int) DB::table('payment_refunds')->where('organization_id', $organization)->where('payment_id', $payment->id)->sum('amount_idr');
        $refunds += (int) DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->where('payment_id', $payment->id)->sum('amount_idr');
        $refunds += (int) DB::table('payment_corrections')->where('organization_id', $organization)->where('payment_id', $payment->id)->sum('principal_idr');
        $refunds += (int) DB::table('tripay_reversals')->where('organization_id', $organization)->where('payment_id', $payment->id)->sum('principal_idr');
        $refunds += (int) DB::table('invoice_adjustments as a')->join('payment_allocations as p', function ($join): void {
            $join->on('p.organization_id', '=', 'a.organization_id')->on('p.invoice_id', '=', 'a.invoice_id');
        })->where('a.organization_id', $organization)->where('p.payment_id', $payment->id)->where('a.kind', 'refund')->sum('a.amount_idr');

        return max(0, (int) $payment->amount_idr - $refunds);
    }
}
