<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class BillingPolicyController
{
    public function show(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');

        return response()->json(['data' => DB::table('billing_policies')->where('organization_id', $organization)->first()]);
    }

    public function save(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'billing.configure');
        $input = $request->validate([
            'anchor_day' => ['required', 'integer', 'min:1', 'max:31'],
            'lead_days' => ['required', 'integer', 'min:0', 'max:30'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:30'],
            'rounding' => ['required', Rule::in(['floor', 'half_up'])],
            'resume_mode' => ['required', Rule::in(['fixed_prorata', 'fixed_free'])],
            'postpaid_issuance' => ['sometimes', Rule::in(['earned', 'lead'])],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ]);
        $row = $this->persist($request, $organization, null, $input);

        return response()->json(['data' => $row]);
    }

    public function customer(Request $request, int $organization, string $customer): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'customers.read');
        abort_unless(DB::table('customer_accounts')->where('organization_id', $organization)->where('id', $customer)->exists(), 404);
        $global = DB::table('billing_policies')->where('organization_id', $organization)->first();
        $override = DB::table('customer_billing_overrides')->where('organization_id', $organization)->where('customer_id', $customer)->first();

        return response()->json(['data' => [
            'global' => $global,
            'override' => $override,
            'effective' => $global ? [
                'anchor_day' => $override?->anchor_day ?? $global->anchor_day,
                'resume_mode' => $override?->resume_mode ?? $global->resume_mode,
                'lead_days' => $global->lead_days, 'grace_days' => $global->grace_days, 'rounding' => $global->rounding,
                'postpaid_issuance' => $global->postpaid_issuance,
            ] : null,
        ]]);
    }

    public function saveCustomer(Request $request, int $organization, string $customer): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'billing.configure');
        Access::requirePermission($request->user(), $organization, 'customers.read');
        $input = $request->validate([
            'anchor_day' => ['present', 'nullable', 'integer', 'min:1', 'max:31'],
            'resume_mode' => ['present', 'nullable', Rule::in(['fixed_prorata', 'fixed_free', 'rolling'])],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ]);
        $row = $this->persist($request, $organization, $customer, $input);

        return response()->json(['data' => $row]);
    }

    private function persist(Request $request, int $organization, ?string $customer, array $input): object
    {
        $expected = (int) $input['expected_version'];
        unset($input['expected_version']);

        return DB::transaction(function () use ($request, $organization, $customer, $input, $expected): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $keys = ['organization_id' => $organization];
            $table = 'billing_policies';
            if ($customer !== null) {
                abort_unless(DB::table('customer_accounts')->where('organization_id', $organization)->where('id', $customer)->exists(), 404);
                abort_unless(DB::table('billing_policies')->where('organization_id', $organization)->exists(), 409);
                $keys['customer_id'] = $customer;
                $table = 'customer_billing_overrides';
            }
            $query = DB::table($table)->where($keys);
            $old = $query->first();
            abort_unless(($old?->version ?? 0) === $expected, 409);
            $values = [...$input, 'version' => $expected + 1, 'updated_at' => now()];
            if ($old) {
                $query->update($values);
            } else {
                DB::table($table)->insert([...$keys, ...$values, 'created_at' => now()]);
            }
            Audit::record('billing.policy_updated', $request->user()->id, $organization, $customer, [
                'version' => $expected + 1, 'scope' => $customer === null ? 'organization' : 'customer',
                'settings' => $input,
            ]);

            return DB::table($table)->where($keys)->first();
        });
    }
}
