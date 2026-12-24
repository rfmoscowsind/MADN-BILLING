<?php

namespace App\Http\Controllers;

use App\Domain\Billing\PaymentCorrections;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PaymentCorrectionController
{
    public function index(Request $request, int $organization, string $payment): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        $receipt = PaymentCorrections::requireReceipt($request->user(), $organization, $payment);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $allocations = DB::table('payment_allocations as a')->join('invoices as i', function ($join): void {
            $join->on('i.organization_id', '=', 'a.organization_id')->on('i.id', '=', 'a.invoice_id');
        })->where('a.organization_id', $organization)->where('a.payment_id', $payment)->orderBy('i.due_on')->orderBy('i.id')
            ->get(['i.id as invoice_id', 'i.subscription_id', 'i.kind', 'i.due_on', 'i.amount_idr as invoice_amount_idr', 'a.amount_idr as allocated_idr'])
            ->map(fn ($row) => [...(array) $row, 'remaining_idr' => PaymentCorrections::invoiceRemaining($organization, $row->invoice_id, $row->allocated_idr)]);

        return response()->json(['data' => ['balance' => PaymentCorrections::balances($receipt),
            'receipt' => ['id' => $receipt->id, 'reference' => $receipt->reference, 'method' => $receipt->method, 'amount_idr' => $receipt->amount_idr, 'verified_at' => $receipt->verified_at],
            'allocations' => $allocations, 'records' => DB::table('payment_corrections')
                ->where('organization_id', $organization)->where('payment_id', $payment)->orderByDesc('created_at')->orderBy('id')->paginate(50)
                ->through(fn ($row) => PaymentCorrections::dto($organization, $row->id))]]);
    }

    public function store(Request $request, int $organization, string $payment): JsonResponse
    {
        foreach (['billing.read', 'billing.adjust', 'payments.read', 'payments.verify', 'payments.refund'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        $input = $request->validate([
            'request_id' => ['required', 'uuid'], 'kind' => ['required', Rule::in(['refund', 'reversal'])],
            'unallocated_idr' => ['required', 'integer', 'min:0', 'max:50000000000000'],
            'gateway_fee_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'items' => ['present', 'array', 'list', 'max:50'], 'items.*' => ['required', 'array:invoice_id,amount_idr'],
            'items.*.invoice_id' => ['required', 'uuid', 'distinct'], 'items.*.amount_idr' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'evidence_reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'occurred_on' => ['required', 'date_format:Y-m-d'], 'recovery_due_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500'], 'external_funds_verified' => ['required', 'accepted'],
            'approved' => ['required', 'accepted'],
        ]);
        $input['request_id'] = strtolower($input['request_id']);
        $input['evidence_reference'] = strtolower($input['evidence_reference']);
        $input['items'] = array_map(fn ($item) => ['invoice_id' => strtolower($item['invoice_id']), 'amount_idr' => (int) $item['amount_idr']], $input['items']);
        abort_unless(count(array_unique(array_column($input['items'], 'invoice_id'))) === count($input['items']), 422);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $payment, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            foreach (['billing.read', 'billing.adjust', 'payments.read', 'payments.verify', 'payments.refund'] as $permission) {
                Access::requirePermission($request->user(), $organization, $permission);
            }

            return PaymentCorrections::record($request->user(), $organization, $payment, $input);
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }
}
