<?php

namespace App\Http\Controllers;

use App\Domain\Billing\BillingCalendar;
use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BillingController
{
    public function preview(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        $input = $request->validate([
            'cycle_month' => ['required', 'date_format:Y-m', 'regex:/^20[0-9]{2}-(0[1-9]|1[0-2])$/D'],
            'anchor_day' => ['required', 'integer', 'min:1', 'max:31'],
            'billing_mode' => ['required', Rule::in(['prepaid', 'postpaid'])],
            'activation_date' => ['required', 'date_format:Y-m-d'],
            'monthly_price_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'lead_days' => ['required', 'integer', 'min:0', 'max:30'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:30'],
            'rounding' => ['required', Rule::in(['floor', 'half_up'])],
            'excluded_intervals' => ['present', 'array', 'list', 'max:100'],
            'excluded_intervals.*' => ['required', 'array:start,end'],
            'excluded_intervals.*.start' => ['required', 'date_format:Y-m-d'],
            'excluded_intervals.*.end' => ['required', 'date_format:Y-m-d'],
            'discount_kind' => ['required', Rule::in(['nominal', 'percent_bps'])],
            'discount_value' => ['required', 'integer', 'min:0', 'max:1000000000000'],
        ]);
        foreach ($input['excluded_intervals'] as $hold) {
            if ($hold['end'] <= $hold['start']) {
                throw ValidationException::withMessages(['excluded_intervals' => 'End must be after start (exclusive).']);
            }
        }
        if ($input['discount_kind'] === 'percent_bps' && (int) $input['discount_value'] > 10000) {
            throw ValidationException::withMessages(['discount_value' => 'Maximum 10000 basis points.']);
        }

        return response()->json(['data' => BillingCalendar::preview($input)]);
    }

    public function invoices(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'status' => ['nullable', Rule::in(['open', 'paid'])],
        ]);
        $query = DB::table('invoices as i')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'i.organization_id')->on('s.id', '=', 'i.subscription_id');
        })->join('customer_accounts as c', function ($join): void {
            $join->on('c.organization_id', '=', 's.organization_id')->on('c.id', '=', 's.customer_id');
        })->where('i.organization_id', $organization);
        if (($filters['status'] ?? null) === 'open') {
            $query->whereNull('i.paid_at');
        } elseif (($filters['status'] ?? null) === 'paid') {
            $query->whereNotNull('i.paid_at');
        }

        return response()->json(['data' => $query->orderByDesc('i.issued_on')->orderBy('i.id')
            ->paginate(50, ['i.*', 's.customer_id', 'c.name as customer_name'])]);
    }

    public function issueInstallation(Request $request, int $organization, string $order): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'billing.issue');
        $data = $request->validate(['due_on' => ['required', 'date_format:Y-m-d']]);
        $today = now('Asia/Jakarta')->toDateString();
        [$invoice, $created] = DB::transaction(function () use ($request, $organization, $order, $data, $today): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $row = DB::table('installation_orders')->where('organization_id', $organization)->where('id', $order)->first();
            abort_unless($row, 404);
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $row->subscription_id)->lockForUpdate()->first();
            $row = DB::table('installation_orders')->where('organization_id', $organization)->where('id', $order)->lockForUpdate()->first();
            $query = DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $sub->id)->where('kind', 'installation');
            $existing = $query->first();
            if ($existing) {
                abort_unless($existing->due_on === $data['due_on'], 409);

                return [$existing, false];
            }
            abort_unless($row->status === 'awaiting_installation_payment' && $sub->status === 'pending_installation', 409);
            abort_if($data['due_on'] < $today, 422);
            $id = (string) Str::uuid();
            DB::table('invoices')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $sub->id,
                'kind' => 'installation', 'issued_on' => $today, 'due_on' => $data['due_on'],
                'amount_idr' => $row->installation_fee_idr, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('invoice.issued', $request->user()->id, $organization, $id, ['amount_idr' => $row->installation_fee_idr, 'kind' => 'installation']);

            return [$query->first(), true];
        });

        return response()->json(['data' => $invoice], $created ? 201 : 200);
    }

    public function payments(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('payments')->where('organization_id', $organization)
            ->orderByDesc('verified_at')->orderBy('id')->paginate(50)]);
    }

    public function verify(Request $request, int $organization): JsonResponse
    {
        foreach (['billing.read', 'payments.read', 'payments.verify'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'invoice_ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'invoice_ids.*' => ['required', 'uuid'],
            'method' => ['required', Rule::in(['cash', 'transfer'])],
            'reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'amount_idr' => ['required', 'integer', 'min:1', 'max:50000000000000'],
            'confirmed' => ['required', 'accepted'],
            'excess_reason' => ['nullable', 'string', 'max:500'],
        ]);
        $ids = array_map('strtolower', $input['invoice_ids']);
        sort($ids);
        abort_unless(count(array_unique($ids)) === count($ids), 422);
        $key = strtolower($input['request_id']);
        $reference = strtolower($input['reference']);
        $amount = (int) $input['amount_idr'];
        [$payment, $created] = DB::transaction(function () use ($request, $organization, $ids, $input, $key, $reference, $amount): array {
            // Serialize the small manual ledger per organization before checking replay and allocations.
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $payments = DB::table('payments')->where('organization_id', $organization);
            $old = (clone $payments)->where('request_id', $key)->first();
            if ($old) {
                $allocated = DB::table('payment_allocations')->where('organization_id', $organization)
                    ->where('payment_id', $old->id)->orderBy('invoice_id')->pluck('invoice_id')->all();
                abort_unless($old->amount_idr === $amount && $old->method === $input['method']
                    && $old->reference === $reference && $allocated === $ids
                    && $old->exception_reason === ($input['excess_reason'] ?? null), 409);

                return [$old, false];
            }
            abort_if((clone $payments)->where('method', $input['method'])->where('reference', $reference)->exists(), 409);
            $invoices = DB::table('invoices')->where('organization_id', $organization)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($invoices->count() === count($ids), 404);
            abort_if($invoices->contains(fn ($invoice) => $invoice->paid_at !== null), 409);
            $excess = $amount - (int) $invoices->sum('amount_idr');
            abort_if($excess < 0 || ($excess > 0 && empty($input['excess_reason'])) || ($excess === 0 && ! empty($input['excess_reason'])), 409);

            $subs = DB::table('subscriptions')->where('organization_id', $organization)
                ->whereIn('id', $invoices->pluck('subscription_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($subs->pluck('customer_id')->unique()->count() === 1, 409);
            $orders = DB::table('installation_orders')->where('organization_id', $organization)
                ->whereIn('subscription_id', $subs->keys())->orderBy('subscription_id')->lockForUpdate()->get()->keyBy('subscription_id');
            foreach ($invoices as $invoice) {
                $sub = $subs[$invoice->subscription_id];
                $order = $orders->get($sub->id);
                abort_unless($sub->status === 'pending_installation' && $order && $order->status === 'awaiting_installation_payment'
                    && $order->installation_fee_idr === $invoice->amount_idr, 409);
            }
            $id = (string) Str::uuid();
            $now = now();
            DB::table('payments')->insert([
                'id' => $id, 'organization_id' => $organization, 'request_id' => $key, 'method' => $input['method'],
                'reference' => $reference, 'amount_idr' => $amount, 'customer_id' => $subs->first()->customer_id,
                'unallocated_idr' => $excess, 'exception_reason' => $excess > 0 ? $input['excess_reason'] : null,
                'verified_by' => $request->user()->id, 'verified_at' => $now,
            ]);
            foreach ($invoices as $invoice) {
                DB::table('payment_allocations')->insert([
                    'organization_id' => $organization, 'payment_id' => $id, 'invoice_id' => $invoice->id, 'amount_idr' => $invoice->amount_idr,
                ]);
                DB::table('invoices')->where('organization_id', $organization)->where('id', $invoice->id)
                    ->update(['paid_at' => $now, 'updated_at' => $now]);
                DB::table('installation_orders')->where('organization_id', $organization)->where('subscription_id', $invoice->subscription_id)
                    ->update(['status' => 'ready_for_provisioning', 'version' => 3, 'updated_at' => $now]);
                Audit::record('invoice.paid', $request->user()->id, $organization, $invoice->id, ['payment_id' => $id]);
            }
            Audit::record('payment.verified', $request->user()->id, $organization, $id, ['amount_idr' => $amount, 'invoice_count' => count($ids), 'unallocated_idr' => $excess]);

            return [(clone $payments)->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $payment], $created ? 201 : 200);
    }

    public function summary(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'payments.read');
        $today = now('Asia/Jakarta')->toDateString();
        $invoices = DB::table('invoices')->where('organization_id', $organization);
        $open = (clone $invoices)->whereNull('paid_at');

        $receipts = DB::table('payments')->where('organization_id', $organization);
        $received = (int) (clone $receipts)->sum('amount_idr');
        $unallocated = (int) (clone $receipts)->sum('unallocated_idr');
        $refunded = (int) DB::table('payment_refunds')->where('organization_id', $organization)->sum('amount_idr');

        return response()->json(['data' => [
            'as_of_wib' => $today,
            'invoiced_idr' => (int) (clone $invoices)->sum('amount_idr'),
            'received_idr' => $received,
            'allocated_idr' => $received - $unallocated,
            'unallocated_open_idr' => $unallocated - $refunded,
            'refunded_idr' => $refunded,
            'net_received_idr' => $received - $refunded,
            'outstanding_idr' => (int) (clone $open)->sum('amount_idr'),
            'overdue_idr' => (int) (clone $open)->where('due_on', '<', $today)->sum('amount_idr'),
            'due_today_idr' => (int) (clone $open)->where('due_on', $today)->sum('amount_idr'),
            'open_count' => (clone $open)->count(),
        ]]);
    }
}
