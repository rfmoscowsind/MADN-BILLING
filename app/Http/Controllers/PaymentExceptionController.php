<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class PaymentExceptionController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('payments as p')
            ->leftJoin('payment_refunds as r', function ($join): void {
                $join->on('r.organization_id', '=', 'p.organization_id')->on('r.payment_id', '=', 'p.id');
            })->where('p.organization_id', $organization)->where('p.unallocated_idr', '>', 0)
            ->orderByDesc('p.verified_at')->orderBy('p.id')
            ->paginate(50, ['p.*', 'r.id as refund_id', 'r.reference as refund_reference', 'r.returned_on'])]);
    }

    public function record(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        Access::requirePermission($request->user(), $organization, 'payments.verify');
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'customer_id' => ['required', 'uuid'],
            'method' => ['required', Rule::in(['cash', 'transfer'])],
            'reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'amount_idr' => ['required', 'integer', 'min:1', 'max:50000000000000'],
            'reason' => ['required', 'string', 'max:500'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $key = strtolower($input['request_id']);
        $customer = strtolower($input['customer_id']);
        $reference = strtolower($input['reference']);
        $amount = (int) $input['amount_idr'];

        [$row, $created] = DB::transaction(function () use ($request, $organization, $input, $key, $customer, $reference, $amount): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            abort_unless(DB::table('customer_accounts')->where('organization_id', $organization)->where('id', $customer)->exists(), 404);
            $payments = DB::table('payments')->where('organization_id', $organization);
            $old = (clone $payments)->where('request_id', $key)->first();
            if ($old) {
                abort_unless($old->customer_id === $customer && $old->method === $input['method'] && $old->reference === $reference
                    && $old->amount_idr === $amount && $old->unallocated_idr === $amount && $old->exception_reason === $input['reason'], 409);

                return [$old, false];
            }
            abort_if((clone $payments)->where('method', $input['method'])->where('reference', $reference)->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('payments')->insert([
                'id' => $id, 'organization_id' => $organization, 'request_id' => $key, 'customer_id' => $customer,
                'method' => $input['method'], 'reference' => $reference, 'amount_idr' => $amount,
                'unallocated_idr' => $amount, 'exception_reason' => $input['reason'],
                'verified_by' => $request->user()->id, 'verified_at' => now(),
            ]);
            Audit::record('payment.unallocated_received', $request->user()->id, $organization, $id, ['amount_idr' => $amount]);

            return [(clone $payments)->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function refund(Request $request, int $organization, string $payment): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        Access::requirePermission($request->user(), $organization, 'payments.refund');
        $input = $request->validate([
            'amount_idr' => ['required', 'integer', 'min:1', 'max:50000000000000'],
            'reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'reason' => ['required', 'string', 'max:500'],
            'returned_on' => ['required', 'date_format:Y-m-d'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $amount = (int) $input['amount_idr'];
        $reference = strtolower($input['reference']);
        abort_if($input['returned_on'] > now('Asia/Jakarta')->toDateString(), 422);

        [$row, $created] = DB::transaction(function () use ($request, $organization, $payment, $input, $amount, $reference): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $receipt = DB::table('payments')->where('organization_id', $organization)->where('id', $payment)->lockForUpdate()->first();
            abort_unless($receipt, 404);
            abort_unless($receipt->unallocated_idr > 0 && $receipt->unallocated_idr === $amount, 409);
            $receivedDate = CarbonImmutable::parse($receipt->verified_at)->setTimezone('Asia/Jakarta')->toDateString();
            abort_if($input['returned_on'] < $receivedDate, 422);
            $refunds = DB::table('payment_refunds')->where('organization_id', $organization);
            $old = (clone $refunds)->where('payment_id', $receipt->id)->first();
            if ($old) {
                abort_unless($old->amount_idr === $amount && $old->reference === $reference
                    && $old->reason === $input['reason'] && $old->returned_on === $input['returned_on'], 409);

                return [$old, false];
            }
            abort_if((clone $refunds)->where('reference', $reference)->exists()
                || DB::table('invoice_adjustments')->where('organization_id', $organization)->where('reference', $reference)->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('payment_refunds')->insert([
                'id' => $id, 'organization_id' => $organization, 'payment_id' => $receipt->id,
                'amount_idr' => $amount, 'reference' => $reference, 'reason' => $input['reason'],
                'returned_on' => $input['returned_on'], 'recorded_by' => $request->user()->id, 'created_at' => now(),
            ]);
            Audit::record('payment.manual_refund_recorded', $request->user()->id, $organization, $id, [
                'payment_id' => $receipt->id, 'amount_idr' => $amount,
            ]);

            return [(clone $refunds)->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }
}
