<?php

namespace App\Http\Controllers;

use App\Domain\Identity\PortalAccess;
use App\Domain\Network\NocClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PortalController
{
    public function __construct(private NocClient $client) {}

    public function index(Request $request): JsonResponse
    {
        $rows = PortalAccess::bindings($request->user())->orderBy('org.name')->orderBy('portal.id')->limit(101)
            ->get(['portal.id as binding_id', 'portal.organization_id', 'org.name as organization_name', 'portal.customer_id', 'customer.name as customer_name']);
        abort_if($rows->count() > 100, 422);
        $mfaRequired = DB::table('customer_portal_bindings as b')->join('organizations as o', 'o.id', '=', 'b.organization_id')
            ->where('b.user_id', $request->user()->id)->whereNull('b.released_at')->where('o.mfa_required', true)->exists();

        return response()->json(['data' => ['accounts' => $rows, 'mfa_required' => $mfaRequired]]);
    }

    public function services(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $this->page($request);
        $query = DB::table('subscriptions as s')->join('product_revisions as r', function ($join): void {
            $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')->on('r.revision', '=', 's.product_revision');
        })->join('service_locations as l', function ($join): void {
            $join->on('l.organization_id', '=', 's.organization_id')->on('l.id', '=', 's.location_id');
        })->where('s.organization_id', $account->organization_id)->where('s.customer_id', $account->customer_id);

        return response()->json(['data' => $query->orderByDesc('s.created_at')->orderBy('s.id')->paginate(50, [
            's.id', 's.status', 's.activated_at', 'l.label as location_label', 'r.name as product_name',
            'r.monthly_price_idr', 'r.download_kbps', 'r.upload_kbps', 'r.billing_mode',
        ])]);
    }

    public function invoices(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $this->page($request);

        return response()->json(['data' => DB::table('invoices as i')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'i.organization_id')->on('s.id', '=', 'i.subscription_id');
        })->where('i.organization_id', $account->organization_id)->where('s.customer_id', $account->customer_id)
            ->orderByDesc('i.issued_on')->orderBy('i.id')->paginate(50, [
                'i.id', 'i.subscription_id', 'i.kind', DB::raw("CASE WHEN i.paid_at IS NOT NULL THEN 'paid' WHEN i.waived_at IS NOT NULL THEN 'waived' ELSE 'open' END AS status"), 'i.net_idr', 'i.issued_on', 'i.due_on', 'i.period_start', 'i.period_end',
            ])]);
    }

    public function payments(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $this->page($request);

        $rows = DB::table('payments as p')->where('p.organization_id', $account->organization_id)
            ->where(function ($owned) use ($account): void {
                $owned->where('p.customer_id', $account->customer_id)->orWhere(function ($allocated) use ($account): void {
                    $allocated->whereNull('p.customer_id')->where('p.unallocated_idr', 0)
                        ->whereExists(function ($items) use ($account): void {
                            $items->selectRaw('1')->from('payment_allocations as pa')
                                ->join('invoices as i', fn ($join) => $join->on('i.organization_id', '=', 'pa.organization_id')->on('i.id', '=', 'pa.invoice_id'))
                                ->join('subscriptions as s', fn ($join) => $join->on('s.organization_id', '=', 'i.organization_id')->on('s.id', '=', 'i.subscription_id'))
                                ->whereColumn('pa.organization_id', 'p.organization_id')->whereColumn('pa.payment_id', 'p.id')
                                ->where('s.customer_id', $account->customer_id);
                        });
                });
            })->whereNotExists(function ($items) use ($account): void {
                $items->selectRaw('1')->from('payment_allocations as pa')
                    ->leftJoin('invoices as i', fn ($join) => $join->on('i.organization_id', '=', 'pa.organization_id')->on('i.id', '=', 'pa.invoice_id'))
                    ->leftJoin('subscriptions as s', fn ($join) => $join->on('s.organization_id', '=', 'i.organization_id')->on('s.id', '=', 'i.subscription_id'))
                    ->whereColumn('pa.organization_id', 'p.organization_id')->whereColumn('pa.payment_id', 'p.id')
                    ->where(fn ($foreign) => $foreign->whereNull('s.customer_id')->orWhere('s.customer_id', '<>', $account->customer_id));
            })->orderByDesc('p.verified_at')->orderBy('p.id')->paginate(50, [
                'p.id', 'p.method', 'p.amount_idr', 'p.gateway_fee_idr', 'p.verified_at',
            ]);
        PortalAccess::binding($request->user(), $binding);

        return response()->json(['data' => $rows]);
    }

    public function usage(Request $request, string $binding, string $subscription): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        abort_unless(DB::table('subscriptions')->where('organization_id', $account->organization_id)
            ->where('customer_id', $account->customer_id)->where('id', $subscription)->exists(), 404);
        if (array_diff(array_keys($request->all()), ['source', 'from', 'until', 'resolution_seconds']) !== []) {
            throw ValidationException::withMessages(['query' => 'Unsupported usage parameter.']);
        }
        $data = $request->validate([
            'source' => ['required', 'in:radius,routeros'], 'from' => ['required', 'string', 'max:40'],
            'until' => ['required', 'string', 'max:40'], 'resolution_seconds' => ['sometimes', 'integer', 'in:60,3600,86400'],
        ]);
        $from = $this->instant($data['from']);
        $until = $this->instant($data['until']);
        $now = CarbonImmutable::now('UTC');
        $resolution = isset($data['resolution_seconds']) ? (int) $data['resolution_seconds'] : null;
        $maximum = $resolution === null ? 86400 : $resolution * 500;
        abort_if($from->year < 2000 || $until <= $from || $from->diffInSeconds($until) > $maximum || $until > $now->addSeconds(5), 422);
        $network = $this->usageNetwork((int) $account->organization_id, $account->customer_id, $subscription);
        abort_unless($network, 404);
        $start = CarbonImmutable::parse($network->ownership_start)->utc()->max(CarbonImmutable::parse($account->verified_at)->utc());
        $from = $from->max($start);
        $until = $until->min($now);
        if ($resolution !== null) {
            // An aggregate is indivisible: never return the portion of a bucket
            // that predates ownership or has not finished in UTC.
            $boundary = CarbonImmutable::createFromTimestampUTC(intdiv($from->getTimestamp(), $resolution) * $resolution);
            $from = $boundary < $from ? $boundary->addSeconds($resolution) : $boundary;
            $until = CarbonImmutable::createFromTimestampUTC(intdiv($until->getTimestamp(), $resolution) * $resolution);
        }
        abort_if($until <= $from, 422);
        $input = ['operation' => $resolution === null ? 'traffic' : 'rollups', 'organization_id' => (int) $account->organization_id, 'nas_id' => $network->nas_id,
            'source' => $data['source'], 'username' => $network->pppoe_username, 'ownership_start' => $start->toISOString(),
            'from' => $from->toISOString(), 'until' => $until->toISOString()];
        if ($resolution !== null) {
            $input['resolution_seconds'] = $resolution;
        }
        try {
            $result = $this->client->query($input);
        } catch (RuntimeException) {
            abort(503);
        }
        $currentAccount = PortalAccess::binding($request->user(), $binding);
        abort_unless($currentAccount->organization_id === $account->organization_id
            && $currentAccount->customer_id === $account->customer_id && $currentAccount->verified_at === $account->verified_at, 404);
        $current = $this->usageNetwork((int) $account->organization_id, $account->customer_id, $subscription);
        abort_unless($current && $current == $network, 404);

        return response()->json(['data' => [...$result, 'from' => $input['from'], 'until' => $input['until'], 'ownership_start' => $input['ownership_start']]]);
    }

    private function usageNetwork(int $organization, string $customer, string $subscription): ?object
    {
        $observed = DB::table('observed_network_bindings as n')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'n.organization_id')->on('s.id', '=', 'n.subscription_id');
        })->where('n.organization_id', $organization)->where('n.subscription_id', $subscription)->where('s.customer_id', $customer)
            ->whereNull('n.released_at')->where('n.pppoe_source', 'nas')->whereNotNull('n.pppoe_username')
            ->first(['n.id', 'n.nas_id', 'n.pppoe_username', 'n.created_at as ownership_start', DB::raw("'observed' as ownership_source")]);
        if ($observed) {
            return $observed;
        }

        return DB::table('network_intents as n')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'n.organization_id')->on('s.id', '=', 'n.subscription_id')->on('s.activation_intent_id', '=', 'n.id');
        })->where('n.organization_id', $organization)->where('n.subscription_id', $subscription)->where('s.customer_id', $customer)
            ->where('s.status', 'active')->whereNull('n.released_at')->whereNotNull('n.activation_verified_at')
            ->whereIn('n.access_mode', ['pppoe_fixed', 'pppoe_dynamic'])->whereNotNull('n.pppoe_username')
            ->first(['n.id', 'n.nas_id', 'n.pppoe_username', 'n.activation_verified_at as ownership_start', DB::raw("'managed' as ownership_source")]);
    }

    private function page(Request $request): void
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
    }

    private function instant(string $value): CarbonImmutable
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw ValidationException::withMessages(['from' => 'Use ISO 8601 instants with timezones.']);
        }

        return CarbonImmutable::parse($value)->utc();
    }
}
