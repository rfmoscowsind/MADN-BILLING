<?php

namespace App\Http\Controllers;

use App\Domain\Billing\BillingCalendar;
use App\Domain\Billing\InvoiceSettlement;
use App\Domain\Billing\PaymentCorrections;
use App\Domain\Billing\RecurringBilling;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BillingController
{
    public function preview(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');

        return response()->json(['data' => BillingCalendar::preview($this->previewInput($request))]);
    }

    public function previewSubscription(Request $request, int $organization, string $subscription): JsonResponse
    {
        foreach (['billing.read', 'customers.read', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        $sub = DB::table('subscriptions as s')
            ->join('product_revisions as r', function ($join): void {
                $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')
                    ->on('r.revision', '=', 's.product_revision');
            })->where('s.organization_id', $organization)->where('s.id', $subscription)
            ->first(['s.*', 'r.billing_mode', 'r.monthly_price_idr', 'r.resume_mode as product_resume_mode', 'r.postpaid_issuance as product_postpaid_issuance']);
        abort_unless($sub, 404);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        abort_if($sub->status === 'cancelled', 409);
        $policy = DB::table('billing_policies as p')->leftJoin('customer_billing_overrides as o', function ($join) use ($sub): void {
            $join->on('o.organization_id', '=', 'p.organization_id')->where('o.customer_id', $sub->customer_id);
        })->where('p.organization_id', $organization)->first([
            'p.*', 'o.anchor_day as override_anchor', 'o.resume_mode as override_resume', 'o.version as override_version',
        ]);
        abort_unless($policy, 409);
        // Simulation only; the server pins terms and settings, not client-supplied prices.
        $request->merge([
            'anchor_day' => $policy->override_anchor ?? $policy->anchor_day,
            'billing_mode' => $sub->billing_mode, 'monthly_price_idr' => $sub->monthly_price_idr,
            'lead_days' => $policy->lead_days, 'grace_days' => $policy->grace_days, 'rounding' => $policy->rounding,
            'postpaid_issuance' => $sub->product_postpaid_issuance ?? $policy->postpaid_issuance ?? 'earned',
        ]);
        $validated = $this->previewInput($request);
        $anchor = RecurringBilling::initialAnchor($policy, CarbonImmutable::parse($validated['activation_date'], 'Asia/Jakarta'));
        $validated['anchor_day'] = $anchor['anchor_day'];

        return response()->json(['data' => [
            ...BillingCalendar::preview($validated),
            'subscription_id' => $sub->id, 'product_revision' => $sub->product_revision,
            'policy_version' => $policy->version, 'override_version' => $policy->override_version,
            'configured_resume_mode' => $policy->override_resume ?? $sub->product_resume_mode ?? $policy->resume_mode,
            'configured_postpaid_issuance' => $sub->product_postpaid_issuance ?? $policy->postpaid_issuance,
            'configured_anchor_mode' => $policy->anchor_mode ?? 'configured',
            'resolved_anchor_day' => $anchor['anchor_day'], 'anchor_source' => $anchor['anchor_source'],
            'resume_policy_applied' => false, 'hypothetical_activation' => true,
        ]]);
    }

    public function postpaidForecast(Request $request, int $organization, string $subscription): JsonResponse
    {
        foreach (['billing.read', 'customers.read', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);

        return response()->json(['data' => (new RecurringBilling)->postpaidForecast($organization, $subscription)]);
    }

    private function previewInput(Request $request): array
    {
        $input = $request->validate([
            'cycle_month' => ['required', 'date_format:Y-m', 'regex:/^20[0-9]{2}-(0[1-9]|1[0-2])$/D'],
            'anchor_day' => ['required', 'integer', 'min:1', 'max:31'],
            'billing_mode' => ['required', Rule::in(['prepaid', 'postpaid'])],
            'postpaid_issuance' => ['sometimes', Rule::in(['earned', 'lead'])],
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

        return $input;
    }

    public function invoices(Request $request, int $organization): JsonResponse
    {
        [$query, $filters] = $this->filteredInvoices($request, $organization);

        return response()->json(['data' => $query->paginate(50, ['i.*', 's.customer_id', 'c.name as customer_name'])
            ->appends(array_intersect_key($filters, array_flip(['status', 'due_from', 'due_to'])))]);
    }

    public function exportInvoices(Request $request, int $organization): Response
    {
        [$query] = $this->filteredInvoices($request, $organization, true);
        $rows = $this->exportRows($query, [
            'i.id', 'c.name as customer_name', 'i.kind', 'i.issued_on', 'i.due_on',
            'i.amount_idr', 'i.credited_idr', 'i.net_idr', 'i.paid_at', 'i.waived_at',
        ]);

        return $this->csvDownload($rows, [
            'invoice_id', 'customer_name', 'kind', 'issued_on', 'due_on', 'amount_idr', 'credited_idr', 'net_idr', 'status',
        ], 'madn-invoices.csv', fn (object $row): array => [
            $row->id, $row->customer_name, $row->kind, $row->issued_on, $row->due_on,
            (int) $row->amount_idr, (int) $row->credited_idr, (int) $row->net_idr,
            $row->paid_at !== null ? 'paid' : ($row->waived_at !== null ? 'waived' : 'open'),
        ]);
    }

    private function filteredInvoices(Request $request, int $organization, bool $export = false): array
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        $filters = $request->validate([
            'page' => $export ? ['missing'] : ['sometimes', 'integer', 'min:1', 'max:100000'],
            'status' => ['nullable', Rule::in(['open', 'paid', 'waived'])],
            'due_from' => ['nullable', 'date_format:Y-m-d', 'date'],
            'due_to' => ['nullable', 'date_format:Y-m-d', 'date'],
        ]);
        if (isset($filters['due_from'], $filters['due_to']) && $filters['due_to'] < $filters['due_from']) {
            throw ValidationException::withMessages(['due_to' => 'End date must be on or after start date.']);
        }
        $query = DB::table('invoices as i')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'i.organization_id')->on('s.id', '=', 'i.subscription_id');
        })->join('customer_accounts as c', function ($join): void {
            $join->on('c.organization_id', '=', 's.organization_id')->on('c.id', '=', 's.customer_id');
        })->where('i.organization_id', $organization);
        MembershipScope::constrain($query, $request->user(), $organization, 'subscription', 's.id');
        if (($filters['status'] ?? null) === 'open') {
            $query->whereNull('i.paid_at')->whereNull('i.waived_at');
        } elseif (($filters['status'] ?? null) === 'paid') {
            $query->whereNotNull('i.paid_at');
        } elseif (($filters['status'] ?? null) === 'waived') {
            $query->whereNotNull('i.waived_at');
        }
        if (isset($filters['due_from'])) {
            $query->where('i.due_on', '>=', $filters['due_from']);
        }
        if (isset($filters['due_to'])) {
            $query->where('i.due_on', '<=', $filters['due_to']);
        }

        return [$query->orderByDesc('i.issued_on')->orderBy('i.id'), $filters];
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
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $row->subscription_id)->lockForUpdate()->first();
            $row = DB::table('installation_orders')->where('organization_id', $organization)->where('id', $order)->lockForUpdate()->first();
            $query = DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $sub->id)->where('kind', 'installation');
            $existing = $query->first();
            if ($existing) {
                abort_unless($existing->due_on === $data['due_on'], 409);

                return [$existing, false];
            }
            $before = $row->status === 'awaiting_installation_payment' && $sub->status === 'pending_installation';
            $after = $row->status === 'ready_for_provisioning' && $row->installation_timing === 'after_install' && $sub->status === 'active';
            abort_unless($before || $after, 409);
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
        [$query, $filters] = $this->filteredPayments($request, $organization);

        return response()->json(['data' => $query->paginate(50)
            ->appends(array_intersect_key($filters, array_flip(['method', 'verified_from', 'verified_to'])))]);
    }

    public function exportPayments(Request $request, int $organization): Response
    {
        [$query] = $this->filteredPayments($request, $organization, true);
        $columns = ['payment_id', 'method', 'reference', 'amount_idr', 'gateway_fee_idr', 'unallocated_idr', 'verified_at'];
        $rows = $this->exportRows($query, ['id', 'method', 'reference', 'amount_idr', 'gateway_fee_idr', 'unallocated_idr', 'verified_at']);

        return $this->csvDownload($rows, $columns, 'madn-payments.csv', fn (object $row): array => [
            $row->id, $row->method, $row->reference, (int) $row->amount_idr,
            (int) $row->gateway_fee_idr, (int) $row->unallocated_idr, $row->verified_at,
        ]);
    }

    private function filteredPayments(Request $request, int $organization, bool $export = false): array
    {
        Access::requirePermission($request->user(), $organization, 'payments.read');
        $filters = $request->validate([
            'page' => $export ? ['missing'] : ['sometimes', 'integer', 'min:1', 'max:100000'],
            'method' => ['nullable', Rule::in(['cash', 'transfer', 'tripay'])],
            'verified_from' => ['nullable', 'date_format:Y-m-d', 'date'],
            'verified_to' => ['nullable', 'date_format:Y-m-d', 'date'],
        ]);
        if (isset($filters['verified_from'], $filters['verified_to']) && $filters['verified_to'] < $filters['verified_from']) {
            throw ValidationException::withMessages(['verified_to' => 'End date must be on or after start date.']);
        }
        $query = DB::table('payments')->where('organization_id', $organization);
        if (! MembershipScope::all($request->user(), $organization)) {
            $query->where('unallocated_idr', 0)->whereExists(function ($items): void {
                $items->selectRaw('1')->from('payment_allocations as a')->whereColumn('a.organization_id', 'payments.organization_id')->whereColumn('a.payment_id', 'payments.id');
            })->whereNotExists(function ($items) use ($request, $organization): void {
                $items->selectRaw('1')->from('payment_allocations as a')->join('invoices as i', function ($join): void {
                    $join->on('i.organization_id', '=', 'a.organization_id')->on('i.id', '=', 'a.invoice_id');
                })->whereColumn('a.organization_id', 'payments.organization_id')->whereColumn('a.payment_id', 'payments.id')
                    ->whereNotIn('i.subscription_id', MembershipScope::subscriptionIds($request->user(), $organization));
            });
        }
        if (isset($filters['method'])) {
            $query->where('method', $filters['method']);
        }
        // Calendar dates are WIB; compare timestamp bounds without truncating the
        // indexed column or losing the last day's fractional seconds.
        if (isset($filters['verified_from'])) {
            $query->where('verified_at', '>=', CarbonImmutable::parse($filters['verified_from'], 'Asia/Jakarta')
                ->startOfDay()->utc()->toIso8601String());
        }
        if (isset($filters['verified_to'])) {
            $query->where('verified_at', '<', CarbonImmutable::parse($filters['verified_to'], 'Asia/Jakarta')
                ->startOfDay()->addDay()->utc()->toIso8601String());
        }

        return [$query->orderByDesc('verified_at')->orderBy('id'), $filters];
    }

    private function exportRows(Builder $query, array $columns): Collection
    {
        // A single bounded SELECT gives a consistent result and detects overflow
        // before producing any CSV. Never silently truncate a financial export.
        $rows = $query->limit(10001)->get($columns);
        if ($rows->count() > 10000) {
            throw ValidationException::withMessages(['export' => 'At most 10000 rows may be exported. Narrow the filters.']);
        }

        return $rows;
    }

    private function csvDownload(Collection $rows, array $columns, string $filename, callable $values): Response
    {
        $stream = fopen('php://temp/maxmemory:2097152', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Could not prepare CSV export.');
        }
        try {
            if (fputcsv($stream, $columns, ',', '"', '', "\r\n") === false) {
                throw new \RuntimeException('Could not prepare CSV export.');
            }
            foreach ($rows as $row) {
                $cells = array_map(fn ($cell) => is_int($cell) ? $cell : $this->csvText((string) ($cell ?? '')), $values($row));
                if (fputcsv($stream, $cells, ',', '"', '', "\r\n") === false) {
                    throw new \RuntimeException('Could not prepare CSV export.');
                }
            }
            rewind($stream);
            $content = stream_get_contents($stream);
            if ($content === false) {
                throw new \RuntimeException('Could not prepare CSV export.');
            }
        } finally {
            fclose($stream);
        }

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function csvText(string $value): string
    {
        // Controls become spaces only in the export, never in stored records.
        // Detect formulas even behind whitespace or invisible format prefixes.
        $text = preg_replace('/\p{Cc}/u', ' ', $value);
        if ($text === null) {
            throw new \RuntimeException('Could not encode CSV text.');
        }

        return preg_match('/^[\s\p{Z}\p{Cf}]*[=+\-@]/u', $text) === 1 ? "'".$text : $text;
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
                PaymentCorrections::requireReceipt($request->user(), $organization, $old->id);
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
            foreach ($invoices as $invoice) {
                MembershipScope::requireResource($request->user(), $organization, 'subscription', $invoice->subscription_id);
            }
            abort_if($invoices->contains(fn ($invoice) => $invoice->paid_at !== null || $invoice->waived_at !== null), 409);
            $excess = $amount - (int) $invoices->sum('net_idr');
            abort_if($excess < 0 || ($excess > 0 && empty($input['excess_reason'])) || ($excess === 0 && ! empty($input['excess_reason'])), 409);

            $subs = DB::table('subscriptions')->where('organization_id', $organization)
                ->whereIn('id', $invoices->pluck('subscription_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($subs->pluck('customer_id')->unique()->count() === 1, 409);
            DB::table('installation_orders')->where('organization_id', $organization)
                ->whereIn('subscription_id', $subs->keys())->orderBy('subscription_id')->lockForUpdate()->get();
            abort_unless(InvoiceSettlement::eligible($organization, $invoices), 409);
            $id = (string) Str::uuid();
            $now = now();
            DB::table('payments')->insert([
                'id' => $id, 'organization_id' => $organization, 'request_id' => $key, 'method' => $input['method'],
                'reference' => $reference, 'amount_idr' => $amount, 'customer_id' => $subs->first()->customer_id,
                'unallocated_idr' => $excess, 'exception_reason' => $excess > 0 ? $input['excess_reason'] : null,
                'verified_by' => $request->user()->id, 'verified_at' => $now,
            ]);
            InvoiceSettlement::allocate($organization, $id, $invoices, $request->user()->id);
            Audit::record('payment.verified', $request->user()->id, $organization, $id, ['amount_idr' => $amount, 'invoice_count' => count($ids), 'unallocated_idr' => $excess]);

            return [(clone $payments)->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $payment], $created ? 201 : 200);
    }

    public function summary(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'payments.read');
        abort_unless(MembershipScope::all($request->user(), $organization), 403);
        $today = now('Asia/Jakarta')->toDateString();
        $row = DB::selectOne(
            'WITH i AS (
                SELECT COALESCE(SUM(amount_idr) FILTER (WHERE kind <> \'reversal_recovery\'), 0) AS invoiced_idr,
                    COALESCE(SUM(amount_idr) FILTER (WHERE kind = \'legacy_opening\'), 0) AS opening_balance_idr,
                    COALESCE(SUM(amount_idr) FILTER (WHERE kind NOT IN (\'legacy_opening\', \'reversal_recovery\')), 0) AS new_billed_idr,
                    COALESCE(SUM(credited_idr), 0) AS credited_idr,
                    COALESCE(SUM(net_idr) FILTER (WHERE kind <> \'reversal_recovery\'), 0) AS net_invoiced_idr,
                    COALESCE(SUM(amount_idr) FILTER (WHERE kind = \'reversal_recovery\'), 0) AS recovery_issued_idr,
                    COALESCE(SUM(net_idr) FILTER (WHERE paid_at IS NULL AND waived_at IS NULL), 0) AS outstanding_idr,
                    COALESCE(SUM(net_idr) FILTER (WHERE paid_at IS NULL AND waived_at IS NULL AND due_on < CAST(? AS date)), 0) AS overdue_idr,
                    COALESCE(SUM(net_idr) FILTER (WHERE paid_at IS NULL AND waived_at IS NULL AND due_on = CAST(? AS date)), 0) AS due_today_idr,
                    COUNT(*) FILTER (WHERE paid_at IS NULL AND waived_at IS NULL) AS open_count
                FROM invoices WHERE organization_id = ?
            ), p AS (
                SELECT COALESCE(SUM(amount_idr), 0) AS received_idr,
                    COALESCE(SUM(unallocated_idr), 0) AS unallocated_idr,
                    COALESCE(SUM(gateway_fee_idr), 0) AS gateway_fee_idr
                FROM payments WHERE organization_id = ?
            ), r AS (
                SELECT COALESCE(SUM(amount_idr), 0) AS refunded_idr
                FROM payment_refunds WHERE organization_id = ?
            ), a AS (
                SELECT COALESCE(SUM(amount_idr) FILTER (WHERE kind = \'refund\'), 0) AS allocated_refunded_idr
                FROM invoice_adjustments WHERE organization_id = ?
            ), v AS (
                SELECT COALESCE(SUM(principal_idr), 0) AS reversed_principal_idr,
                    COALESCE(SUM(unallocated_idr), 0) AS reversed_unallocated_idr
                FROM tripay_reversals WHERE organization_id = ?
            )
            SELECT i.*, p.received_idr, p.received_idr - p.unallocated_idr AS allocated_idr,
                p.unallocated_idr - r.refunded_idr - v.reversed_unallocated_idr AS unallocated_open_idr,
                v.reversed_principal_idr, v.reversed_unallocated_idr,
                p.received_idr - p.unallocated_idr - (v.reversed_principal_idr - v.reversed_unallocated_idr) AS effective_allocated_idr,
                r.refunded_idr + a.allocated_refunded_idr AS refunded_idr, a.allocated_refunded_idr,
                p.received_idr - r.refunded_idr - a.allocated_refunded_idr - v.reversed_principal_idr AS net_received_idr, p.gateway_fee_idr,
                p.received_idr + p.gateway_fee_idr AS customer_paid_idr
            FROM i CROSS JOIN p CROSS JOIN r CROSS JOIN a CROSS JOIN v',
            [$today, $today, $organization, $organization, $organization, $organization, $organization],
        );

        $data = array_map('intval', (array) $row);
        $cancelled = (int) DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->sum('amount_idr');
        $manual = DB::table('payment_corrections')->where('organization_id', $organization)
            ->selectRaw("COALESCE(SUM(principal_idr) FILTER (WHERE kind = 'refund'),0) AS refunded, COALESCE(SUM(principal_idr) FILTER (WHERE kind = 'reversal'),0) AS reversed, COALESCE(SUM(unallocated_idr) FILTER (WHERE kind = 'refund'),0) AS unallocated_refund, COALESCE(SUM(unallocated_idr) FILTER (WHERE kind = 'reversal'),0) AS unallocated_reversal, COALESCE(SUM(gateway_fee_idr),0) AS fee_returned")->first();
        $data['refunded_idr'] += $cancelled + (int) $manual->refunded;
        $data['allocated_refunded_idr'] += $cancelled + (int) $manual->refunded - (int) $manual->unallocated_refund;
        $data['reversed_principal_idr'] += (int) $manual->reversed;
        $data['reversed_unallocated_idr'] += (int) $manual->unallocated_reversal;
        $data['effective_allocated_idr'] -= (int) $manual->reversed - (int) $manual->unallocated_reversal;
        $data['unallocated_open_idr'] -= (int) $manual->unallocated_refund + (int) $manual->unallocated_reversal;
        $data['net_received_idr'] -= $cancelled + (int) $manual->refunded + (int) $manual->reversed;
        $data['gateway_fee_returned_idr'] = (int) $manual->fee_returned;
        $recovery = (int) DB::table('invoices')->where('organization_id', $organization)->where('kind', 'manual_recovery')->sum('amount_idr');
        $data['invoiced_idr'] -= $recovery;
        $data['new_billed_idr'] -= $recovery;
        $data['net_invoiced_idr'] -= $recovery;
        $data['recovery_issued_idr'] += $recovery;

        return response()->json(['data' => [
            'as_of_wib' => $today,
            ...$data,
        ]]);
    }
}
