<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Compensation;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CompensationController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $query = DB::table('compensation_batches as b')->where('b.organization_id', $organization);
        if (! MembershipScope::all($request->user(), $organization)) {
            $query->whereNotExists(function ($query) use ($request, $organization): void {
                $query->selectRaw('1')->from('compensation_grants as g')->whereColumn('g.batch_id', 'b.id')
                    ->whereColumn('g.organization_id', 'b.organization_id')
                    ->whereNotIn('g.subscription_id', MembershipScope::subscriptionIds($request->user(), $organization));
            });
        }

        return response()->json(['data' => $query->orderByDesc('b.created_at')->orderBy('b.id')->paginate(20, ['b.id'])
            ->through(fn ($row) => Compensation::record($organization, $row->id))]);
    }

    public function preview(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization);
        $input = $this->selector($request);
        $ids = Compensation::selected($request->user(), $organization, $input);
        $invoices = Compensation::invoiceTargets($organization, $ids, $input);

        return response()->json(['data' => ['subscription_ids' => $ids, 'count' => count($ids), 'target_hash' => Compensation::targetHash($ids, $invoices),
            'application' => $input['application'], 'invoice_targets' => $invoices, 'cap_to_cycle' => true, 'existing_invoices_unchanged' => true]]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = [...$this->selector($request), ...$request->validate([
            'request_id' => ['required', 'uuid'], 'incident_reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'evidence_reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'source' => ['required', Rule::in(['manual', 'verified_automatic'])],
            'outage_minutes' => ['required', 'integer', 'min:1', 'max:525600'],
            'kind' => ['required', Rule::in(['nominal', 'percent_bps', 'free_days'])],
            'value' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'starts_on' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500'],
            'expected_count' => ['required', 'integer', 'min:1', 'max:1000'],
            'expected_target_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'impact_verified' => ['required', 'accepted'], 'cap_to_cycle' => ['required', 'accepted'],
        ])];
        $this->checkValue($input);
        foreach (['request_id', 'incident_reference', 'evidence_reference'] as $field) {
            $input[$field] = strtolower($input[$field]);
        }
        [$row, $created] = DB::transaction(function () use ($request, $organization, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorize($request, $organization, true);

            return Compensation::grant($request->user(), $organization, $input);
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function policy(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        abort_unless(MembershipScope::all($request->user(), $organization), 403);

        return response()->json(['data' => DB::table('compensation_policies')->where('organization_id', $organization)->first()]);
    }

    public function savePolicy(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.configure');
        Access::requirePermission($request->user(), $organization, 'billing.read');
        abort_unless(MembershipScope::all($request->user(), $organization), 403);
        $input = $request->validate([
            'automatic_enabled' => ['required', 'boolean'], 'minimum_minutes' => ['present', 'nullable', 'integer', 'min:1', 'max:525600'],
            'kind' => ['present', 'nullable', Rule::in(['nominal', 'percent_bps', 'free_days'])],
            'value' => ['present', 'nullable', 'integer', 'min:1', 'max:1000000000000'],
            'detection_verified_reference' => ['present', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ]);
        if ($input['automatic_enabled']) {
            abort_unless($input['minimum_minutes'] && $input['kind'] && $input['value'] && $input['detection_verified_reference'], 422);
            $this->checkValue($input);
        }
        $row = DB::transaction(function () use ($request, $organization, $input): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            Access::requirePermission($request->user(), $organization, 'billing.configure');
            Access::requirePermission($request->user(), $organization, 'billing.read');
            abort_unless(MembershipScope::all($request->user(), $organization), 403);
            $query = DB::table('compensation_policies')->where('organization_id', $organization);
            $old = $query->first();
            abort_unless(($old?->version ?? 0) === (int) $input['expected_version'], 409);
            $values = $input;
            unset($values['expected_version']);
            $values = [...$values, 'version' => (int) $input['expected_version'] + 1, 'updated_by' => $request->user()->id, 'updated_at' => now()];
            $old ? $query->update($values) : DB::table('compensation_policies')->insert(['organization_id' => $organization, ...$values, 'created_at' => now()]);
            Audit::record('billing.compensation_policy_updated', $request->user()->id, $organization, null, ['automatic_enabled' => (bool) $input['automatic_enabled'], 'version' => $values['version']]);

            return DB::table('compensation_policies')->where('organization_id', $organization)->first();
        });

        return response()->json(['data' => $row]);
    }

    private function selector(Request $request): array
    {
        $input = $request->validate([
            'scope' => ['required', Rule::in(['subscriptions', 'customer', 'area', 'pon', 'odp'])],
            'application' => ['sometimes', Rule::in(['next_eligible_cycle', 'postpaid_reconciliation'])],
            'reconciliation_on' => ['required_if:application,postpaid_reconciliation', 'date_format:Y-m-d'],
            'subscription_ids' => ['required_if:scope,subscriptions', 'array', 'list', 'min:1', 'max:1000'], 'subscription_ids.*' => ['uuid', 'distinct'],
            'customer_id' => ['required_if:scope,customer', 'uuid'], 'area_id' => ['required_if:scope,area', 'uuid'],
            'topology_id' => ['required_if:scope,pon,odp', 'uuid'], 'topology_version' => ['required_if:scope,pon,odp', 'integer', 'min:1'],
            'enclosure_id' => ['required_if:scope,odp', 'string', 'max:64'],
        ]);
        $input['application'] ??= 'next_eligible_cycle';
        abort_if($input['application'] === 'next_eligible_cycle' && isset($input['reconciliation_on']), 422);

        return $input;
    }

    private function checkValue(array $input): void
    {
        abort_if(($input['kind'] === 'percent_bps' && (int) $input['value'] > 10000)
            || ($input['kind'] === 'free_days' && (int) $input['value'] > 366), 422);
    }

    private function authorize(Request $request, int $organization, bool $write = false): void
    {
        foreach (['billing.read', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        if ($write) {
            Access::requirePermission($request->user(), $organization, 'billing.discounts');
        }
    }
}
