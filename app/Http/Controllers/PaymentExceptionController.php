<?php

namespace App\Http\Controllers;

use App\Domain\Billing\PaymentCorrections;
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
        $refunds = DB::table('payment_refunds')
            ->where('organization_id', $organization)
            ->selectRaw('organization_id, payment_id, SUM(amount_idr) AS refunded_idr, COUNT(*) AS refund_count, MAX(returned_on) AS last_returned_on')
            ->groupBy('organization_id', 'payment_id');
        $corrections = DB::table('payment_corrections')->where('organization_id', $organization)
            ->selectRaw('organization_id, payment_id, SUM(unallocated_idr) AS correction_returned_idr')->groupBy('organization_id', 'payment_id');

        return response()->json(['data' => DB::table('payments as p')
            ->leftJoinSub($refunds, 'r', function ($join): void {
                $join->on('r.organization_id', '=', 'p.organization_id')->on('r.payment_id', '=', 'p.id');
            })->leftJoin('tripay_reversals as v', function ($join): void {
                $join->on('v.organization_id', '=', 'p.organization_id')->on('v.payment_id', '=', 'p.id');
            })->leftJoinSub($corrections, 'c', function ($join): void {
                $join->on('c.organization_id', '=', 'p.organization_id')->on('c.payment_id', '=', 'p.id');
            })->where('p.organization_id', $organization)->where('p.unallocated_idr', '>', 0)
            ->orderByDesc('p.verified_at')->orderBy('p.id')
            ->select('p.*')
            ->selectRaw('CAST(COALESCE(r.refunded_idr, 0) AS BIGINT) AS refunded_idr')
            ->selectRaw('CAST(p.unallocated_idr - COALESCE(r.refunded_idr, 0) - COALESCE(v.unallocated_idr, 0) - COALESCE(c.correction_returned_idr, 0) AS BIGINT) AS remaining_idr')
            ->selectRaw('CAST(COALESCE(c.correction_returned_idr, 0) AS BIGINT) AS correction_returned_idr')
            ->selectRaw('CAST(COALESCE(r.refund_count, 0) AS BIGINT) AS refund_count')
            ->selectRaw('COALESCE(v.unallocated_idr, 0) AS reversed_idr')
            ->addSelect('r.last_returned_on')
            ->paginate(50)
            ->through(fn ($row) => [
                ...(array) $row,
                'refunded_idr' => (int) $row->refunded_idr,
                'remaining_idr' => (int) $row->remaining_idr,
                'refund_count' => (int) $row->refund_count,
                'reversed_idr' => (int) $row->reversed_idr,
                'correction_returned_idr' => (int) $row->correction_returned_idr,
            ])]);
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

    public function refunds(Request $request, int $organization, string $payment): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        abort_unless(DB::table('payments')->where('organization_id', $organization)->where('id', $payment)->exists(), 404);

        return response()->json(['data' => DB::table('payment_refunds')
            ->where('organization_id', $organization)->where('payment_id', $payment)
            ->orderByDesc('returned_on')->orderByDesc('created_at')->orderBy('id')
            ->paginate(50)
            ->through(fn ($row) => [...(array) $row, 'amount_idr' => (int) $row->amount_idr])]);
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
            abort_if(DB::table('tripay_checkouts')->where('organization_id', $organization)
                ->where('payment_id', $receipt->id)->whereIn('status', ['review_required', 'reversed'])->exists(), 409, 'Provider reversal review pending.');
            abort_unless($receipt->unallocated_idr > 0, 409);
            $receivedDate = CarbonImmutable::parse($receipt->verified_at)->setTimezone('Asia/Jakarta')->toDateString();
            abort_if($input['returned_on'] < $receivedDate, 422);
            $refunds = DB::table('payment_refunds')->where('organization_id', $organization);
            $existing = (clone $refunds)->where('reference', $reference)->first();
            if ($existing) {
                abort_unless($existing->payment_id === $receipt->id && $existing->amount_idr === $amount
                    && $existing->reason === $input['reason'] && $existing->returned_on === $input['returned_on'], 409);

                return [$existing, false];
            }
            abort_if(PaymentCorrections::referenceUsed($organization, $reference), 409);
            $balances = PaymentCorrections::balances($receipt);
            abort_if($amount > $balances['unallocated_remaining_idr'] || $amount > $balances['principal_remaining_idr'], 409);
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
