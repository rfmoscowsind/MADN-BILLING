<?php

namespace App\Http\Controllers;

use App\Domain\Billing\InvoiceCorrection;
use App\Domain\Billing\PaymentCorrections;
use App\Domain\Billing\TriPay;
use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProviderReversalController
{
    public function show(Request $request, int $organization, string $checkout): JsonResponse
    {
        foreach (['payments.read', 'billing.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        $check = $this->checkout($organization, $checkout);
        $receipt = $check->payment_id ? DB::table('payments')->where('organization_id', $organization)->where('id', $check->payment_id)->first() : null;
        $row = DB::table('tripay_reversals')->where('organization_id', $organization)->where('checkout_id', $checkout)->first();

        return response()->json(['data' => $row ? $this->record($organization, $row) : null,
            'meta' => ['replacement_required' => $receipt ? $receipt->unallocated_idr === 0 : null,
                'enabled' => (bool) config('tripay.reversal_resolution_enabled') && (bool) config('tripay.enabled')
                && (int) config('tripay.organization_id') === $organization]]);
    }

    public function resolve(Request $request, int $organization, string $checkout): JsonResponse
    {
        foreach (['billing.read', 'billing.adjust', 'payments.read', 'payments.verify', 'payments.refund'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        abort_unless(config('tripay.reversal_resolution_enabled') && TriPay::organization() === $organization, 403);
        $input = $request->validate([
            'principal_idr' => ['required', 'integer', 'min:1', 'max:50000000000000'],
            'evidence_reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'reversed_on' => ['required', 'date_format:Y-m-d'],
            'replacement_due_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['required', 'string', 'max:500'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $reference = strtolower($input['evidence_reference']);
        $due = $input['replacement_due_on'] ?? null;
        $current = $this->checkout($organization, $checkout);
        $prior = DB::table('tripay_reversals')->where('organization_id', $organization)->where('checkout_id', $checkout)->first();
        if ($prior) {
            $this->assertReplay($prior, $input, $reference, $due);

            return response()->json(['data' => $this->record($organization, $prior)]);
        }
        abort_unless($current->status === 'review_required' && $current->review_reason === 'provider_reversal'
            && $current->provider_reference && $current->payment_id, 409, 'A matching confirmed provider reversal and existing receipt are required.');
        // Read provider evidence, never issue a provider mutation. REFUND alone does not prove principal moved.
        $detail = TriPay::detail($current->provider_reference);
        abort_unless(($detail['status'] ?? null) === 'REFUND' && TriPay::matches($current, $detail, $current->provider_reference), 409);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $checkout, $current, $detail, $input, $reference, $due): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $check = $this->checkout($organization, $checkout);
            $events = DB::table('tripay_reversals')->where('organization_id', $organization);
            $prior = (clone $events)->where('checkout_id', $checkout)->first();
            if ($prior) {
                $this->assertReplay($prior, $input, $reference, $due);

                return [$prior, false];
            }
            abort_unless($check->status === 'review_required' && $check->review_reason === 'provider_reversal'
                && $check->provider_reference === $current->provider_reference && $check->payment_id === $current->payment_id
                && TriPay::matches($check, $detail, $current->provider_reference), 409);
            $receipt = DB::table('payments')->where('organization_id', $organization)->where('id', $check->payment_id)->lockForUpdate()->first();
            abort_unless($receipt && $receipt->method === 'tripay' && $receipt->request_id === $checkout
                && $receipt->reference === $check->provider_reference && $receipt->customer_id === $check->customer_id
                && $receipt->amount_idr === $check->principal_idr && $receipt->amount_idr === (int) $input['principal_idr']
                && $receipt->gateway_fee_idr === $check->fee_customer_idr, 409, 'Only exact full-principal reversals can be recorded here.');
            $today = now('Asia/Jakarta')->toDateString();
            $received = CarbonImmutable::parse($receipt->verified_at)->setTimezone('Asia/Jakarta')->toDateString();
            abort_unless($input['reversed_on'] >= $received && $input['reversed_on'] <= $today, 422);
            abort_if((clone $events)->where(fn ($q) => $q->where('payment_id', $receipt->id)->orWhere('evidence_reference', $reference))->exists(), 409);
            abort_if(DB::table('payment_refunds')->where('organization_id', $organization)->where('payment_id', $receipt->id)->exists(), 409,
                'Existing external refunds need separate reconciliation.');
            abort_unless(PaymentCorrections::balances($receipt)['principal_remaining_idr'] === $receipt->amount_idr
                && ! PaymentCorrections::referenceUsed($organization, $reference), 409, 'Existing corrections require manual line-level reconciliation.');
            $allocations = DB::table('payment_allocations')->where('organization_id', $organization)->where('payment_id', $receipt->id)->get()->keyBy('invoice_id');
            $invoices = DB::table('invoices')->where('organization_id', $organization)->whereIn('id', $allocations->keys())->orderBy('id')->lockForUpdate()->get();
            $unallocated = (int) $receipt->unallocated_idr;
            abort_unless($invoices->count() === $allocations->count() && (int) $allocations->sum('amount_idr') + $unallocated === $receipt->amount_idr
                && in_array($unallocated, [0, $receipt->amount_idr], true), 409, 'Ambiguous allocation requires separate review.');
            abort_unless($invoices->isEmpty() ? $due === null : ($due && $due >= $today), 422);
            $snapshot = DB::table('tripay_checkout_items')->where('organization_id', $organization)->where('checkout_id', $checkout)->get()->keyBy('invoice_id');
            if ($invoices->isNotEmpty()) {
                abort_unless($snapshot->count() === $invoices->count(), 409);
            }
            foreach ($invoices as $invoice) {
                $amount = $allocations[$invoice->id]->amount_idr;
                $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $invoice->subscription_id)->first();
                abort_unless($sub && $sub->customer_id === $receipt->customer_id && $sub->status !== 'cancelled'
                    && $invoice->paid_at && ! $invoice->waived_at && $invoice->credited_idr === 0
                    && $invoice->amount_idr === $amount && ($snapshot[$invoice->id]->amount_idr ?? null) === $amount
                    && in_array($invoice->kind, ['installation', 'legacy_opening', 'recurring'], true)
                    && ! TriPay::disputedInvoice($organization, $invoice->id, $checkout), 409);
                abort_if(DB::table('invoice_adjustments')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->where('amount_idr', '>', 0)->exists()
                    || DB::table('billing_review_items')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->whereNull('resolved_at')->exists(), 409,
                    'Existing invoice corrections require separate review.');
                if ($invoice->kind === 'recurring') {
                    abort_unless($invoice->period_end <= $today && InvoiceCorrection::preview($organization, $invoice)['delta_idr'] === 0, 409,
                        'Wait for a final, reconciled service period.');
                }
            }
            $id = (string) Str::uuid();
            DB::table('tripay_reversals')->insert([
                'id' => $id, 'organization_id' => $organization, 'checkout_id' => $checkout, 'payment_id' => $receipt->id,
                'principal_idr' => $receipt->amount_idr, 'unallocated_idr' => $unallocated, 'evidence_reference' => $reference,
                'reversed_on' => $input['reversed_on'], 'replacement_due_on' => $due, 'note' => $input['note'],
                'recorded_by' => $request->user()->id, 'created_at' => now(),
            ]);
            foreach ($invoices as $invoice) {
                $replacement = (string) Str::uuid();
                DB::table('invoices')->insert([
                    'id' => $replacement, 'organization_id' => $organization, 'subscription_id' => $invoice->subscription_id,
                    'kind' => 'reversal_recovery', 'amount_idr' => $invoice->net_idr, 'issued_on' => $today, 'due_on' => $due,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('tripay_reversal_items')->insert([
                    'organization_id' => $organization, 'reversal_id' => $id, 'original_invoice_id' => $invoice->id,
                    'replacement_invoice_id' => $replacement,
                ]);
            }
            // No hold, network state, original invoice, payment or allocation is rewritten.
            DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $checkout)
                ->update(['status' => 'reversed', 'review_reason' => null, 'updated_at' => now()]);
            Audit::record('tripay.reversal_reconciled', $request->user()->id, $organization, $id, [
                'checkout_id' => $checkout, 'payment_id' => $receipt->id, 'principal_idr' => $receipt->amount_idr,
                'replacement_count' => $invoices->count(), 'service_policy' => 'no_automatic_isolation',
            ]);

            return [(clone $events)->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $this->record($organization, $row)], $created ? 201 : 200);
    }

    private function checkout(int $organization, string $checkout): object
    {
        $row = DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $checkout)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function assertReplay(object $row, array $input, string $reference, ?string $due): void
    {
        abort_unless($row->principal_idr === (int) $input['principal_idr'] && $row->evidence_reference === $reference
            && $row->reversed_on === $input['reversed_on'] && $row->replacement_due_on === $due && $row->note === $input['note'], 409);
    }

    private function record(int $organization, object $row): array
    {
        return [...(array) $row, 'replacements' => DB::table('tripay_reversal_items as r')->join('invoices as i', function ($join): void {
            $join->on('i.organization_id', '=', 'r.organization_id')->on('i.id', '=', 'r.replacement_invoice_id');
        })->where('r.organization_id', $organization)->where('r.reversal_id', $row->id)
            ->orderBy('r.original_invoice_id')->get(['r.original_invoice_id', 'r.replacement_invoice_id', 'i.amount_idr', 'i.due_on', 'i.paid_at'])];
    }
}
