<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class BillingPolicyController
{
    public function isolationException(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeIsolationException($request, $organization);
        abort_unless(DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->exists(), 404);

        return response()->json(['data' => $this->isolationExceptionRecord($organization, $subscription)]);
    }

    public function saveIsolationException(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeIsolationException($request, $organization);
        Access::requirePermission($request->user(), $organization, 'billing.configure');
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'expires_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500'],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ]);
        $enabled = (bool) $input['enabled'];
        $expires = $input['expires_on'];
        abort_if((! $enabled && $expires !== null) || ($expires !== null && $expires < now('Asia/Jakarta')->toDateString()), 422);

        $row = DB::transaction(function () use ($request, $organization, $subscription, $input, $enabled, $expires): array {
            // The scheduler uses this same lock. Changing an exception never releases an existing hold.
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            abort_unless($sub, 404);
            abort_if($sub->status === 'cancelled', 409);
            $query = DB::table('billing_isolation_exceptions')->where('organization_id', $organization)->where('subscription_id', $subscription);
            $old = $query->first();
            $expected = (int) $input['expected_version'];
            abort_unless(($old?->version ?? 0) === $expected, 409);
            $values = [
                'enabled' => $enabled, 'expires_on' => $expires, 'reason' => $input['reason'],
                'version' => $expected + 1, 'updated_by' => $request->user()->id, 'updated_at' => now(),
            ];
            if ($old) {
                $query->update($values);
            } else {
                DB::table('billing_isolation_exceptions')->insert([
                    'organization_id' => $organization, 'subscription_id' => $subscription, ...$values, 'created_at' => now(),
                ]);
            }
            Audit::record('billing.isolation_exception_updated', $request->user()->id, $organization, $subscription, [
                'version' => $expected + 1, 'enabled' => $enabled, 'expires_on' => $expires, 'reason' => $input['reason'],
            ]);

            return $this->isolationExceptionRecord($organization, $subscription);
        });

        return response()->json(['data' => $row]);
    }

    private function authorizeIsolationException(Request $request, int $organization): void
    {
        foreach (['billing.read', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
    }

    private function isolationExceptionRecord(int $organization, string $subscription): array
    {
        $row = DB::table('billing_isolation_exceptions')->where('organization_id', $organization)->where('subscription_id', $subscription)->first();
        $today = now('Asia/Jakarta')->toDateString();
        $enabled = (bool) ($row?->enabled ?? false);
        $expires = $row?->expires_on;

        return [
            'subscription_id' => $subscription, 'enabled' => $enabled, 'expires_on' => $expires,
            'reason' => $row?->reason, 'version' => $row?->version ?? 0,
            'active' => $enabled && ($expires === null || $expires >= $today),
            'as_of_wib' => $today, 'updated_at' => $row ? CarbonImmutable::parse($row->updated_at)->toIso8601String() : null,
        ];
    }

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
            'anchor_mode' => ['sometimes', Rule::in(['configured', 'activation_day'])],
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
                'anchor_mode' => $override?->anchor_day !== null ? 'configured' : $global->anchor_mode,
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
