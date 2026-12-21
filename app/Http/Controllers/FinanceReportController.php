<?php

namespace App\Http\Controllers;

use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class FinanceReportController
{
    public function report(Request $request, int $organization): JsonResponse
    {
        $filters = $this->filters($request, $organization);
        $base = $this->invoices($request, $organization, $filters);
        $from = $filters['from'];
        $to = $filters['to'];
        $period = $this->invoices($request, $organization, $filters, true)->whereBetween('i.due_on', [$from, $to])->whereNotIn('i.kind', ['reversal_recovery', 'manual_recovery']);
        $collection = $this->collection($period);
        $areas = (clone $period)->selectRaw('l.area_scope_id AS area_id, COALESCE(a.name, ?) AS area_name', ['Unassigned'])
            ->selectRaw($this->collectionSql())->groupBy('l.area_scope_id', 'a.name')->orderBy('area_name')->get()
            ->map(fn ($row) => ['area_id' => $row->area_id, 'area_name' => $row->area_name, ...$this->collectionDto($row)]);
        $cohorts = [];
        foreach (['due_today', 'due_soon', 'grace', 'overdue', 'isolation'] as $cohort) {
            $query = $this->cohortQuery(clone $base, $cohort, $filters['soon_days']);
            $row = $query->selectRaw('COUNT(*) AS count, COUNT(DISTINCT i.subscription_id) AS service_count, COALESCE(SUM(i.net_idr),0) AS amount_idr')->first();
            $cohorts[$cohort] = array_map('intval', (array) $row);
        }
        $paymentBase = $this->payments($request, $organization, $filters);
        $payments = $this->paymentDates(clone $paymentBase, $from, $to);
        $receipt = $payments->selectRaw('COALESCE(SUM(p.amount_idr),0) AS principal_idr, COALESCE(SUM(p.gateway_fee_idr),0) AS gateway_fee_idr, COALESCE(SUM(p.unallocated_idr),0) AS unallocated_idr')->first();
        $receipt = array_map('intval', (array) $receipt);
        $returns = $this->returns($organization)->whereIn('payment_id', (clone $paymentBase)->select('p.id'));
        $returned = DB::query()->fromSub($returns, 'returned')->whereBetween('occurred_on', [$from, $to])
            ->selectRaw("COALESCE(SUM(principal_idr) FILTER (WHERE kind = 'refund'),0) AS refunded_principal_idr, COALESCE(SUM(principal_idr) FILTER (WHERE kind = 'reversal'),0) AS reversed_principal_idr, COALESCE(SUM(gateway_fee_idr),0) AS returned_gateway_fee_idr")->first();
        $receipt = [...$receipt, ...array_map('intval', (array) $returned)];
        $receipt['net_principal_idr'] = $receipt['principal_idr'] - $receipt['refunded_principal_idr'] - $receipt['reversed_principal_idr'];
        $methods = $this->paymentDates(clone $paymentBase, $from, $to)->selectRaw('p.method, COUNT(*) AS count, SUM(p.amount_idr) AS principal_idr, SUM(p.gateway_fee_idr) AS gateway_fee_idr')
            ->groupBy('p.method')->orderBy('p.method')->get()->map(fn ($row) => ['method' => $row->method, 'count' => (int) $row->count,
                'principal_idr' => (int) $row->principal_idr, 'gateway_fee_idr' => (int) $row->gateway_fee_idr]);
        $issued = (clone $base)->whereBetween('i.issued_on', [$from, $to])->whereNotIn('i.kind', ['reversal_recovery', 'manual_recovery'])
            ->selectRaw('i.issued_on AS date, SUM(i.net_idr) AS amount')->groupBy('i.issued_on')->get()->keyBy('date');
        $received = $this->paymentDates(clone $paymentBase, $from, $to)->selectRaw("(p.verified_at AT TIME ZONE 'Asia/Jakarta')::date AS date, SUM(p.amount_idr) AS amount, SUM(p.gateway_fee_idr) AS fee")
            ->groupByRaw("(p.verified_at AT TIME ZONE 'Asia/Jakarta')::date")->get()->keyBy('date');
        $returnDaily = DB::query()->fromSub($this->returns($organization)->whereIn('payment_id', (clone $paymentBase)->select('p.id')), 'returned')
            ->whereBetween('occurred_on', [$from, $to])->selectRaw("occurred_on AS date, COALESCE(SUM(principal_idr) FILTER (WHERE kind = 'refund'),0) AS refunds, COALESCE(SUM(principal_idr) FILTER (WHERE kind = 'reversal'),0) AS reversals")
            ->groupBy('occurred_on')->get()->keyBy('date');
        $daily = [];
        for ($day = CarbonImmutable::parse($from, 'Asia/Jakarta'); $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();
            $daily[] = ['date' => $date, 'issued_idr' => (int) ($issued[$date]->amount ?? 0),
                'received_principal_idr' => (int) ($received[$date]->amount ?? 0), 'gateway_fee_idr' => (int) ($received[$date]->fee ?? 0),
                'refunded_principal_idr' => (int) ($returnDaily[$date]->refunds ?? 0), 'reversed_principal_idr' => (int) ($returnDaily[$date]->reversals ?? 0)];
        }

        return response()->json(['data' => ['as_of_wib' => now('Asia/Jakarta')->toDateString(), 'period' => compact('from', 'to'),
            'collection' => $collection, 'cohorts' => $cohorts, 'receipts' => $receipt, 'areas' => $areas, 'methods' => $methods, 'daily' => $daily,
            'filters' => $filters, 'collection_basis' => 'invoice_due_dates_net_of_returns_including_recovery',
            'cohort_basis' => 'current_open_invoices', 'isolation_basis' => 'open_financial_hold',
            'receipt_scope' => 'complete_receipts_only', 'method_filter_scope' => 'receipts_and_returns']]);
    }

    public function cohort(Request $request, int $organization, string $cohort): JsonResponse
    {
        abort_unless(in_array($cohort, ['due_today', 'due_soon', 'grace', 'overdue', 'isolation'], true), 404);
        $filters = $this->filters($request, $organization);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $rows = $this->cohortQuery($this->invoices($request, $organization, $filters), $cohort, $filters['soon_days'])
            ->join('customer_accounts as c', function ($join): void {
                $join->on('c.organization_id', '=', 's.organization_id')->on('c.id', '=', 's.customer_id');
            })->orderBy('i.due_on')->orderBy('i.id')->paginate(50, ['i.id', 'i.subscription_id', 'i.kind', 'i.due_on', 'i.net_idr', 's.customer_id', 'c.name as customer_name', 'l.area_scope_id']);

        return response()->json(['data' => $rows]);
    }

    private function filters(Request $request, int $organization): array
    {
        foreach (['billing.read', 'payments.read', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        $input = $request->validate(['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d'],
            'area_id' => ['sometimes', 'uuid'], 'method' => ['sometimes', Rule::in(['cash', 'transfer', 'tripay'])],
            'soon_days' => ['sometimes', 'integer', 'min:1', 'max:30']]);
        $from = $input['from'] ?? now('Asia/Jakarta')->startOfMonth()->toDateString();
        $to = $input['to'] ?? now('Asia/Jakarta')->endOfMonth()->toDateString();
        abort_unless($to >= $from && CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) < 366, 422);
        if (isset($input['area_id'])) {
            abort_unless(DB::table('organization_scope_nodes')->where('organization_id', $organization)->where('kind', 'area')->where('id', $input['area_id'])->exists(), 404);
        }

        return [...$input, 'from' => $from, 'to' => $to, 'soon_days' => (int) ($input['soon_days'] ?? 7)];
    }

    private function invoices(Request $request, int $organization, array $filters, bool $settlements = false): Builder
    {
        $query = DB::table('invoices as i')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'i.organization_id')->on('s.id', '=', 'i.subscription_id');
        })->join('service_locations as l', function ($join): void {
            $join->on('l.organization_id', '=', 's.organization_id')->on('l.id', '=', 's.location_id');
        })->leftJoin('organization_scope_nodes as a', function ($join): void {
            $join->on('a.organization_id', '=', 'l.organization_id')->on('a.id', '=', 'l.area_scope_id');
        })->where('i.organization_id', $organization);
        MembershipScope::constrain($query, $request->user(), $organization, 'subscription', 's.id');
        if (isset($filters['area_id'])) {
            $query->where('l.area_scope_id', $filters['area_id']);
        }
        if (! $settlements) {
            return $query;
        }
        $returned = $this->invoiceReturns($organization);

        return $query->leftJoin('payment_allocations as pa', function ($join): void {
            $join->on('pa.organization_id', '=', 'i.organization_id')->on('pa.invoice_id', '=', 'i.id');
        })->leftJoinSub($returned, 'ret', fn ($join) => $join->on('ret.invoice_id', '=', 'i.id'))
            ->leftJoinSub($this->recoveries($organization, $returned), 'rec', fn ($join) => $join->on('rec.invoice_id', '=', 'i.id'));
    }

    private function invoiceReturns(int $organization): Builder
    {
        $returned = DB::table('payment_correction_items')->where('organization_id', $organization)->select(['invoice_id', 'amount_idr'])
            ->unionAll(DB::table('invoice_adjustments')->where('organization_id', $organization)->where('kind', 'refund')->select(['invoice_id', 'amount_idr']))
            ->unionAll(DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->select(['invoice_id', 'amount_idr']))
            ->unionAll(DB::table('tripay_reversal_items as r')->join('payment_allocations as a', function ($join): void {
                $join->on('a.organization_id', '=', 'r.organization_id')->on('a.invoice_id', '=', 'r.original_invoice_id');
            })->where('r.organization_id', $organization)->select(['r.original_invoice_id as invoice_id', 'a.amount_idr']));

        return DB::query()->fromSub($returned, 'return_items')->selectRaw('invoice_id, SUM(amount_idr) AS amount_idr')->groupBy('invoice_id');
    }

    private function recoveries(int $organization, Builder $returned): Builder
    {
        // Attribute every recovery generation to its original bill; subsequent returns
        // reduce settled principal again without counting replacement debt as new revenue.
        $sql = 'WITH RECURSIVE return_totals AS ('.$returned->toSql().'),
            recovery_edges AS (
                SELECT invoice_id AS parent_id, recovery_invoice_id AS child_id FROM payment_correction_items
                WHERE organization_id = ? AND recovery_invoice_id IS NOT NULL
                UNION ALL
                SELECT original_invoice_id AS parent_id, replacement_invoice_id AS child_id FROM tripay_reversal_items
                WHERE organization_id = ?
            ), recovery_tree AS (
                SELECT parent_id AS root_id, child_id AS invoice_id, ARRAY[parent_id, child_id] AS visited FROM recovery_edges
                UNION ALL
                SELECT tree.root_id, edge.child_id, tree.visited || edge.child_id
                FROM recovery_tree tree JOIN recovery_edges edge ON edge.parent_id = tree.invoice_id
                WHERE NOT edge.child_id = ANY(tree.visited)
            )
            SELECT tree.root_id AS invoice_id,
                SUM(CASE WHEN inv.paid_at IS NOT NULL THEN GREATEST(0, COALESCE(pa.amount_idr,0) - COALESCE(ret.amount_idr,0)) ELSE 0 END) AS amount_idr,
                SUM(CASE WHEN inv.paid_at IS NULL AND inv.waived_at IS NULL THEN inv.net_idr ELSE 0 END) AS open_idr
            FROM recovery_tree tree JOIN invoices inv ON inv.id = tree.invoice_id AND inv.organization_id = ?
            LEFT JOIN payment_allocations pa ON pa.organization_id = inv.organization_id AND pa.invoice_id = inv.id
            LEFT JOIN return_totals ret ON ret.invoice_id = inv.id
            GROUP BY tree.root_id';

        return DB::query()->fromRaw('('.$sql.') AS recovery_totals', [...$returned->getBindings(), $organization, $organization, $organization])->select('*');
    }

    private function collectionSql(): string
    {
        $invoiced = 'COALESCE(SUM(i.net_idr),0)';
        $settled = 'COALESCE(SUM(CASE WHEN i.paid_at IS NOT NULL THEN GREATEST(0, LEAST(i.net_idr, COALESCE(pa.amount_idr,0) - COALESCE(ret.amount_idr,0) + COALESCE(rec.amount_idr,0))) ELSE 0 END),0)';

        return $invoiced.' AS invoiced_idr, '.$settled.' AS settled_idr,
            COALESCE(SUM((CASE WHEN i.paid_at IS NULL AND i.waived_at IS NULL THEN i.net_idr ELSE 0 END) + COALESCE(rec.open_idr,0)),0) AS outstanding_idr,
            FLOOR(10000::numeric * '.$settled.' / NULLIF('.$invoiced.',0)) AS rate_bps';
    }

    private function collection(Builder $query): array
    {
        return $this->collectionDto($query->selectRaw($this->collectionSql())->first());
    }

    private function collectionDto(object $row): array
    {
        $invoiced = (int) $row->invoiced_idr;
        $settled = (int) $row->settled_idr;

        return ['invoiced_idr' => $invoiced, 'settled_idr' => $settled, 'outstanding_idr' => (int) $row->outstanding_idr,
            'rate_bps' => $row->rate_bps === null ? null : (int) $row->rate_bps];
    }

    private function cohortQuery(Builder $query, string $cohort, int $soonDays): Builder
    {
        $today = now('Asia/Jakarta')->toDateString();
        $query->whereNull('i.paid_at')->whereNull('i.waived_at');

        return match ($cohort) {
            'due_today' => $query->where('i.due_on', $today),
            'due_soon' => $query->where('i.due_on', '>', $today)->where('i.due_on', '<=', now('Asia/Jakarta')->addDays($soonDays)->toDateString()),
            'grace' => $query->where('i.due_on', '<', $today)->where(function ($grace) use ($today): void {
                $grace->where('i.isolation_eligible_on', '>', $today)->orWhere(function ($plan) use ($today): void {
                    $plan->where('i.kind', 'plan_change')->whereExists(function ($account) use ($today): void {
                        $account->selectRaw('1')->from('billing_accounts as ba')->join('subscription_plan_changes as pc', function ($join): void {
                            $join->on('pc.organization_id', '=', 'ba.organization_id')->on('pc.subscription_id', '=', 'ba.subscription_id');
                        })->whereColumn('ba.organization_id', 'i.organization_id')->whereColumn('ba.subscription_id', 'i.subscription_id')
                            ->whereColumn('pc.invoice_id', 'i.id')->where('pc.status', 'applied')
                            ->whereRaw('i.due_on + ba.grace_days + 1 > CAST(? AS date)', [$today]);
                    });
                });
            }),
            'overdue' => $query->where('i.due_on', '<', $today),
            'isolation' => $query->whereExists(function ($holds): void {
                $holds->selectRaw('1')->from('service_holds as h')->whereColumn('h.organization_id', 'i.organization_id')
                    ->whereColumn('h.subscription_id', 'i.subscription_id')->where('h.kind', 'financial')->whereNull('h.released_at');
            }),
        };
    }

    private function payments(Request $request, int $organization, array $filters): Builder
    {
        $query = DB::table('payments as p')->where('p.organization_id', $organization);
        if (isset($filters['method'])) {
            $query->where('p.method', $filters['method']);
        }
        if (! MembershipScope::all($request->user(), $organization) || isset($filters['area_id'])) {
            $allowed = DB::table('subscriptions as s')->join('service_locations as l', function ($join): void {
                $join->on('l.organization_id', '=', 's.organization_id')->on('l.id', '=', 's.location_id');
            })->where('s.organization_id', $organization)->select('s.id');
            MembershipScope::constrain($allowed, $request->user(), $organization, 'subscription', 's.id');
            if (isset($filters['area_id'])) {
                $allowed->where('l.area_scope_id', $filters['area_id']);
            }
            $query->where('p.unallocated_idr', 0)->whereExists(function ($items): void {
                $items->selectRaw('1')->from('payment_allocations as pa')->whereColumn('pa.organization_id', 'p.organization_id')->whereColumn('pa.payment_id', 'p.id');
            })->whereNotExists(function ($items) use ($allowed): void {
                $items->selectRaw('1')->from('payment_allocations as pa')->join('invoices as i', function ($join): void {
                    $join->on('i.organization_id', '=', 'pa.organization_id')->on('i.id', '=', 'pa.invoice_id');
                })->whereColumn('pa.organization_id', 'p.organization_id')->whereColumn('pa.payment_id', 'p.id')->whereNotIn('i.subscription_id', $allowed);
            });
        }

        return $query;
    }

    private function paymentDates(Builder $query, string $from, string $to): Builder
    {
        return $query->where('p.verified_at', '>=', CarbonImmutable::parse($from, 'Asia/Jakarta')->utc()->toIso8601String())
            ->where('p.verified_at', '<', CarbonImmutable::parse($to, 'Asia/Jakarta')->addDay()->utc()->toIso8601String());
    }

    private function returns(int $organization): Builder
    {
        $rows = DB::table('payment_corrections')->where('organization_id', $organization)
            ->select(['payment_id', 'kind', 'principal_idr', 'gateway_fee_idr', 'occurred_on'])
            ->unionAll(DB::table('payment_refunds')->where('organization_id', $organization)
                ->selectRaw("payment_id, 'refund' AS kind, amount_idr AS principal_idr, 0 AS gateway_fee_idr, returned_on AS occurred_on"))
            ->unionAll(DB::table('installation_cancellation_refunds')->where('organization_id', $organization)
                ->selectRaw("payment_id, 'refund' AS kind, amount_idr AS principal_idr, 0 AS gateway_fee_idr, returned_on AS occurred_on"))
            ->unionAll(DB::table('invoice_adjustments as a')->join('payment_allocations as pa', function ($join): void {
                $join->on('pa.organization_id', '=', 'a.organization_id')->on('pa.invoice_id', '=', 'a.invoice_id');
            })->where('a.organization_id', $organization)->where('a.kind', 'refund')
                ->selectRaw("pa.payment_id, 'refund' AS kind, a.amount_idr AS principal_idr, 0 AS gateway_fee_idr, a.returned_on AS occurred_on"))
            ->unionAll(DB::table('tripay_reversals')->where('organization_id', $organization)
                ->selectRaw("payment_id, 'reversal' AS kind, principal_idr, 0 AS gateway_fee_idr, reversed_on AS occurred_on"));

        return DB::query()->fromSub($rows, 'return_union')->select('*');
    }
}
