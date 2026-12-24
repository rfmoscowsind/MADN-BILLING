<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Compensation;
use App\Domain\Billing\InvoiceCorrection;
use App\Domain\Billing\PaymentCorrections;
use App\Domain\Billing\ServiceHolds;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class InvoiceAdjustmentController
{
    public function preview(Request $request, int $organization, string $review): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        $row = $this->review($request, $organization, $review);
        if ($row->resolved_at) {
            return response()->json(['data' => ['resolved' => true, 'adjustment' => $this->adjustment($organization, $row->adjustment_id)]]);
        }
        $invoice = $this->invoice($organization, $row->invoice_id);

        return response()->json(['data' => ['resolved' => false, ...InvoiceCorrection::preview($organization, $invoice)]]);
    }

    public function resolve(Request $request, int $organization, string $review): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'billing.adjust');
        $input = $request->validate([
            'expected_delta_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'note' => ['required', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'returned_on' => ['nullable', 'date_format:Y-m-d'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $reference = isset($input['reference']) ? strtolower($input['reference']) : null;
        $returnedOn = $input['returned_on'] ?? null;
        $amount = (int) $input['expected_delta_idr'];
        [$adjustment, $created] = DB::transaction(function () use ($request, $organization, $review, $input, $reference, $returnedOn, $amount): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            Access::requirePermission($request->user(), $organization, 'billing.read');
            Access::requirePermission($request->user(), $organization, 'billing.adjust');
            $row = $this->review($request, $organization, $review);
            if ($row->resolved_at) {
                $old = $this->adjustment($organization, $row->adjustment_id);
                abort_unless($old->amount_idr === $amount && $old->note === $input['note']
                    && $old->reference === $reference && $old->returned_on === $returnedOn, 409);
                if ($old->kind === 'refund') {
                    Access::requirePermission($request->user(), $organization, 'payments.refund');
                }

                return [$old, false];
            }
            $invoice = $this->invoice($organization, $row->invoice_id, true);
            $preview = InvoiceCorrection::preview($organization, $invoice);
            abort_unless($preview['delta_idr'] === $amount, 409, 'Correction has changed; review again.');
            if ($preview['kind'] === 'refund') {
                Access::requirePermission($request->user(), $organization, 'payments.refund');
                $paidOn = CarbonImmutable::parse($invoice->paid_at)->setTimezone('Asia/Jakarta')->toDateString();
                abort_unless($reference && $returnedOn && $returnedOn >= $paidOn && $returnedOn <= now('Asia/Jakarta')->toDateString(), 422);
                abort_if(PaymentCorrections::referenceUsed($organization, $reference), 409);
                $allocated = DB::table('payment_allocations')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->value('amount_idr');
                abort_unless($allocated && $amount <= PaymentCorrections::invoiceRemaining($organization, $invoice->id, $allocated), 409);
            } else {
                abort_if($reference !== null || $returnedOn !== null, 422);
            }
            if ($preview['kind'] !== 'no_change') {
                abort_if(DB::table('tripay_reversal_items')->where('organization_id', $organization)->where('original_invoice_id', $invoice->id)->exists(), 409, 'Correction of a reversed receipt requires separate reconciliation.');
                // Do not change the payable or refunded amount under a still-live or ambiguous provider payment code.
                abort_if(DB::table('tripay_checkout_items as i')->join('tripay_checkouts as c', function ($join): void {
                    $join->on('i.organization_id', '=', 'c.organization_id')->on('i.checkout_id', '=', 'c.id');
                })->where('i.organization_id', $organization)->where('i.invoice_id', $invoice->id)
                    ->whereIn('c.status', ['creating', 'unpaid', 'review_required'])->exists(), 409, 'Reconcile active VA first.');
            }
            $id = (string) Str::uuid();
            DB::table('invoice_adjustments')->insert([
                'id' => $id, 'organization_id' => $organization, 'invoice_id' => $invoice->id,
                'kind' => $preview['kind'], 'amount_idr' => $amount, 'reference' => $reference,
                'returned_on' => $returnedOn, 'note' => $input['note'], 'calculation' => json_encode($preview, JSON_THROW_ON_ERROR),
                'recorded_by' => $request->user()->id, 'created_at' => now(),
            ]);
            DB::table('invoices')->where('organization_id', $organization)->where('id', $invoice->id)->update([
                'credited_idr' => $invoice->credited_idr + $amount,
                'waived_at' => $invoice->paid_at === null && $preview['corrected_idr'] === 0 ? ($invoice->waived_at ?? now()) : $invoice->waived_at,
                'updated_at' => now(),
            ]);
            if ($preview['compensations'] !== []) {
                $cycle = DB::table('billing_cycles')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->value('id');
                Compensation::consume($organization, $cycle, $preview['compensations']);
            }
            DB::table('billing_review_items')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'adjustment_id' => $id]);
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $invoice->subscription_id)->lockForUpdate()->first();
            ServiceHolds::releaseFinancialIfSettled($organization, $sub);
            Audit::record('invoice.correction_recorded', $request->user()->id, $organization, $id, [
                'invoice_id' => $invoice->id, 'kind' => $preview['kind'], 'amount_idr' => $amount,
                'issuance_basis' => $invoice->issuance_basis,
            ]);

            return [$this->adjustment($organization, $id), true];
        });

        return response()->json(['data' => $adjustment], $created ? 201 : 200);
    }

    private function review(Request $request, int $organization, string $review): object
    {
        $row = DB::table('billing_review_items')->where('organization_id', $organization)->where('id', $review)->first();
        abort_unless($row, 404);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);

        return $row;
    }

    private function invoice(int $organization, string $invoice, bool $lock = false): object
    {
        $query = DB::table('invoices')->where('organization_id', $organization)->where('id', $invoice);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function adjustment(int $organization, string $id): object
    {
        $row = DB::table('invoice_adjustments')->where('organization_id', $organization)->where('id', $id)->first();
        abort_unless($row, 404);
        $row->calculation = json_decode($row->calculation, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($row->calculation) && ! array_key_exists('issuance_basis', $row->calculation)) {
            // Historical stored adjustments predate issuance_basis; read safely without rewriting history.
            $basis = DB::table('invoices')->where('organization_id', $organization)->where('id', $row->invoice_id)->value('issuance_basis');
            $row->calculation['issuance_basis'] = $basis ?? 'standard';
        }

        return $row;
    }
}
