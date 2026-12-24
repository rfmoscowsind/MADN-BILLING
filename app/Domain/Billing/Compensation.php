<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Network\TopologyGraph;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Compensation
{
    public static function selected(User $actor, int $organization, array $input): array
    {
        $query = DB::table('subscriptions as s')->join('service_locations as l', function ($join): void {
            $join->on('l.organization_id', '=', 's.organization_id')->on('l.id', '=', 's.location_id');
        })->where('s.organization_id', $organization)->whereIn('s.status', ($input['application'] ?? 'next_eligible_cycle') === 'postpaid_reconciliation'
            ? ['active', 'terminating', 'terminated'] : ['active']);
        MembershipScope::constrain($query, $actor, $organization, 'subscription', 's.id');
        if ($input['scope'] === 'subscriptions') {
            $ids = array_values(array_unique($input['subscription_ids'] ?? []));
            abort_unless($ids && count($ids) === count($input['subscription_ids']), 422);
            $query->whereIn('s.id', $ids);
        } elseif ($input['scope'] === 'customer') {
            $query->where('s.customer_id', $input['customer_id'] ?? '');
        } elseif ($input['scope'] === 'area') {
            $query->where('l.area_scope_id', $input['area_id'] ?? '');
        } else {
            $topology = DB::table('network_topologies')->where('organization_id', $organization)->where('id', $input['topology_id'] ?? '')->whereNull('archived_at')->first();
            abort_unless($topology && $topology->version === (int) ($input['topology_version'] ?? 0), 409, 'Review the current topology revision.');
            $document = json_decode($topology->document, true, 512, JSON_THROW_ON_ERROR);
            $assignments = $document['assignments'];
            if ($input['scope'] === 'odp') {
                $graph = TopologyGraph::traversal($document);
                $enclosure = $input['enclosure_id'] ?? '';
                abort_unless(($graph['enclosures'][$enclosure]['kind'] ?? null) === 'odp', 404);
                $nodes = array_column(array_filter($document['nodes'], fn ($node) => $node['enclosure_id'] === $enclosure), 'id');
                $assignments = array_filter($assignments, fn ($item) => array_intersect($graph['paths'][$item['terminal']] ?? [], $nodes));
            }
            $query->whereIn('s.id', array_column($assignments, 'subscription_id'));
        }
        $rows = $query->orderBy('s.id')->limit(1001)->get(['s.id', 's.customer_id']);
        if ($input['scope'] === 'subscriptions') {
            abort_unless($rows->count() === count($ids), 404);
        }
        abort_unless($rows->isNotEmpty() && $rows->count() <= 1000, 422, 'Select between 1 and 1000 eligible services.');

        return $rows->pluck('id')->all();
    }

    public static function invoiceTargets(int $organization, array $ids, array $input): array
    {
        if (($input['application'] ?? 'next_eligible_cycle') !== 'postpaid_reconciliation') {
            return [];
        }
        $date = $input['reconciliation_on'];
        abort_if($date > now('Asia/Jakarta')->toDateString(), 422);
        $rows = DB::table('invoices as i')->join('billing_cycles as c', function ($join): void {
            $join->on('c.organization_id', '=', 'i.organization_id')->on('c.invoice_id', '=', 'i.id');
        })->where('i.organization_id', $organization)->whereIn('i.subscription_id', $ids)->where('i.kind', 'recurring')
            ->where('i.issuance_basis', 'postpaid_lead')->where('i.net_idr', '>', 0)
            ->where('i.period_start', '<=', $date)->where('i.period_end', '>', $date)
            ->where(fn ($query) => $query->whereNull('c.cutoff_on')->orWhere('c.cutoff_on', '>', $date))
            ->orderBy('i.subscription_id')->get(['i.id as invoice_id', 'i.subscription_id', 'i.period_start', 'i.period_end', 'i.net_idr', 'i.paid_at']);
        abort_unless($rows->count() === count($ids) && $rows->pluck('subscription_id')->unique()->count() === count($ids), 422,
            'Every selected service requires exactly one eligible early-issued postpaid invoice for the reviewed date.');

        return $rows->map(fn ($row) => ['subscription_id' => $row->subscription_id, 'invoice_id' => $row->invoice_id,
            'period_start' => $row->period_start, 'period_end' => $row->period_end, 'net_idr' => $row->net_idr, 'paid' => $row->paid_at !== null])->all();
    }

    public static function targetHash(array $ids, array $invoices): string
    {
        return hash('sha256', json_encode($invoices === [] ? $ids : ['subscription_ids' => $ids, 'invoice_ids' => array_column($invoices, 'invoice_id')], JSON_THROW_ON_ERROR));
    }

    public static function grant(User $actor, int $organization, array $input): array
    {
        return DB::transaction(function () use ($actor, $organization, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $canonical = $input;
            unset($canonical['request_id']);
            $prior = DB::table('compensation_batches')->where('organization_id', $organization)->where('request_id', $input['request_id'])->first();
            if ($prior) {
                abort_if(DB::table('compensation_grants')->where('organization_id', $organization)->where('batch_id', $prior->id)
                    ->whereNotIn('subscription_id', MembershipScope::subscriptionIds($actor, $organization))->exists(), 404);
                $saved = json_decode($prior->selector, true, 512, JSON_THROW_ON_ERROR);
                $saved['application'] ??= 'next_eligible_cycle';
                abort_unless($saved == $canonical, 409);

                return [self::record($organization, $prior->id), false];
            }
            abort_if($input['starts_on'] < now('Asia/Jakarta')->toDateString(), 422);
            abort_if($input['application'] === 'postpaid_reconciliation' && $input['starts_on'] !== now('Asia/Jakarta')->toDateString(), 422,
                'An invoice reconciliation is approved for today; select the affected service date separately.');
            $kind = $input['kind'];
            $value = (int) $input['value'];
            if ($input['source'] === 'verified_automatic') {
                $policy = DB::table('compensation_policies')->where('organization_id', $organization)->first();
                abort_unless($policy && $policy->automatic_enabled && $policy->detection_verified_reference
                    && $input['outage_minutes'] >= $policy->minimum_minutes
                    && $kind === $policy->kind && $value === $policy->value, 409, 'The explicitly verified automatic rule is not satisfied.');
            }
            $ids = self::selected($actor, $organization, $input);
            $targets = self::invoiceTargets($organization, $ids, $input);
            abort_unless(count($ids) === (int) $input['expected_count'], 409, 'The affected service set changed.');
            abort_unless(hash_equals(self::targetHash($ids, $targets), $input['expected_target_hash']), 409, 'The affected service or invoice identities changed; preview again.');
            abort_if(DB::table('compensation_grants')->where('organization_id', $organization)->whereIn('subscription_id', $ids)
                ->where('incident_reference', $input['incident_reference'])->exists(), 409, 'An incident may compensate each service only once.');
            $id = (string) Str::uuid();
            DB::table('compensation_batches')->insert([
                'id' => $id, 'organization_id' => $organization, 'request_id' => $input['request_id'],
                'incident_reference' => $input['incident_reference'], 'evidence_reference' => $input['evidence_reference'],
                'source' => $input['source'], 'outage_minutes' => $input['outage_minutes'], 'scope' => $input['scope'],
                'selector' => json_encode($canonical, JSON_THROW_ON_ERROR), 'kind' => $kind, 'value' => $value, 'starts_on' => $input['starts_on'],
                'reason' => $input['reason'], 'approved_by' => $actor->id, 'created_at' => now(),
            ]);
            $targetInvoices = array_column($targets, 'invoice_id', 'subscription_id');
            foreach ($ids as $subscription) {
                $invoice = $targetInvoices[$subscription] ?? null;
                DB::table('compensation_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organization,
                    'batch_id' => $id, 'subscription_id' => $subscription, 'incident_reference' => $input['incident_reference'], 'target_invoice_id' => $invoice]);
                if ($invoice !== null) {
                    DB::table('billing_review_items')->insertOrIgnore(['id' => (string) Str::uuid(), 'organization_id' => $organization,
                        'subscription_id' => $subscription, 'invoice_id' => $invoice, 'reason' => 'postpaid_compensation', 'created_at' => now()]);
                }
            }
            Audit::record('billing.compensation_approved', $actor->id, $organization, $id, ['count' => count($ids), 'kind' => $kind, 'value' => $value, 'source' => $input['source']]);

            return [self::record($organization, $id), true];
        });
    }

    public static function deductions(int $organization, string $subscription, string $start, int $available, int $monthly, int $days, int $chargeable, string $rounding): array
    {
        $grants = DB::table('compensation_grants as g')->join('compensation_batches as b', function ($join): void {
            $join->on('b.organization_id', '=', 'g.organization_id')->on('b.id', '=', 'g.batch_id');
        })->where('g.organization_id', $organization)->where('g.subscription_id', $subscription)->whereNull('g.consumed_at')
            ->whereNull('g.target_invoice_id')->where('b.starts_on', '<=', $start)->orderBy('b.created_at')->orderBy('g.id')->get(['g.id', 'b.kind', 'b.value']);

        return self::calculate($grants, $available, $monthly, $days, $chargeable, $rounding);
    }

    public static function reconciliation(int $organization, string $invoice, int $available, int $monthly, int $days, int $chargeable, string $rounding): array
    {
        $grants = DB::table('compensation_grants as g')->join('compensation_batches as b', function ($join): void {
            $join->on('b.organization_id', '=', 'g.organization_id')->on('b.id', '=', 'g.batch_id');
        })->where('g.organization_id', $organization)->where('g.target_invoice_id', $invoice)->whereNull('g.consumed_at')
            ->orderBy('b.created_at')->orderBy('g.id')->get(['g.id', 'b.kind', 'b.value']);

        return self::calculate($grants, $available, $monthly, $days, $chargeable, $rounding, true);
    }

    public static function reconciledAmount(int $organization, string $invoice): int
    {
        return (int) DB::table('compensation_grants')->where('organization_id', $organization)->where('target_invoice_id', $invoice)
            ->whereNotNull('consumed_at')->sum('applied_idr');
    }

    private static function calculate(iterable $grants, int $available, int $monthly, int $days, int $chargeable, string $rounding, bool $finalReview = false): array
    {
        $items = [];
        foreach ($grants as $grant) {
            if ($available <= 0 && ! $finalReview) {
                break;
            }
            $amount = match ($grant->kind) {
                'percent_bps' => intdiv($available * $grant->value + ($rounding === 'half_up' ? 5000 : 0), 10000),
                'free_days' => intdiv($monthly * min($chargeable, $grant->value) + ($rounding === 'half_up' ? intdiv($days, 2) : 0), $days),
                default => (int) $grant->value,
            };
            $amount = min($available, $amount);
            if ($amount > 0 || $finalReview) {
                $items[] = ['grant_id' => $grant->id, 'amount_idr' => $amount];
                $available -= $amount;
            }
        }

        return $items;
    }

    public static function consume(int $organization, string $cycle, array $items): void
    {
        foreach ($items as $item) {
            $updated = DB::table('compensation_grants')->where('organization_id', $organization)->where('id', $item['grant_id'])
                ->whereNull('consumed_at')->update(['cycle_id' => $cycle, 'applied_idr' => $item['amount_idr'], 'consumed_at' => now()]);
            abort_unless($updated === 1, 409);
        }
    }

    public static function record(int $organization, string $id): array
    {
        $row = DB::table('compensation_batches')->where('organization_id', $organization)->where('id', $id)->first();
        abort_unless($row, 404);

        return [...(array) $row, 'selector' => json_decode($row->selector, true, 512, JSON_THROW_ON_ERROR),
            'grants' => DB::table('compensation_grants')->where('organization_id', $organization)->where('batch_id', $id)->orderBy('subscription_id')->get()];
    }
}
