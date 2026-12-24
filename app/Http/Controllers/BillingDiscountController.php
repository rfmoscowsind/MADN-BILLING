<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class BillingDiscountController
{
    public function index(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorize($request, $organization);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $this->subscription($organization, $subscription);

        return response()->json(['data' => $this->query($organization, $subscription)->orderByDesc('created_at')->orderBy('id')->paginate(50)]);
    }

    public function store(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['nominal', 'percent_bps'])],
            'value' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'cycle_limit' => ['present', 'nullable', 'integer', 'min:1', 'max:120'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        abort_if($input['kind'] === 'percent_bps' && (int) $input['value'] > 10000, 422);
        $key = strtolower($input['request_id']);
        $value = (int) $input['value'];
        $limit = isset($input['cycle_limit']) ? (int) $input['cycle_limit'] : null;
        [$row, $created] = DB::transaction(function () use ($request, $organization, $subscription, $input, $key, $value, $limit): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            $sub = $this->subscription($organization, $subscription);
            $old = DB::table('billing_discounts')->where('organization_id', $organization)->where('request_id', $key)->first();
            if ($old) {
                abort_unless($old->subscription_id === $subscription && $old->kind === $input['kind'] && $old->value === $value
                    && $old->starts_on === $input['starts_on'] && $old->cycle_limit === $limit && $old->reason === $input['reason'], 409);

                return [$old, false];
            }
            abort_if(in_array($sub->status, ['cancelled', 'terminating', 'terminated'], true) || $this->query($organization, $subscription)->whereNull('closed_at')->exists(), 409);
            abort_if($input['starts_on'] < now('Asia/Jakarta')->toDateString(), 422);
            $id = (string) Str::uuid();
            DB::table('billing_discounts')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription, 'request_id' => $key,
                'kind' => $input['kind'], 'value' => $value, 'starts_on' => $input['starts_on'], 'cycle_limit' => $limit,
                'reason' => $input['reason'], 'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            Audit::record('billing.discount_granted', $request->user()->id, $organization, $id, ['subscription_id' => $subscription]);

            return [$this->query($organization, $subscription)->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function close(Request $request, int $organization, string $subscription, string $discount): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $row = DB::transaction(function () use ($request, $organization, $subscription, $discount, $input): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            $this->subscription($organization, $subscription);
            $query = $this->query($organization, $subscription)->where('id', $discount);
            $row = $query->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->closed_at) {
                abort_unless($row->close_reason === $input['reason'], 409);

                return $row;
            }
            $query->update(['closed_at' => now(), 'closed_by' => $request->user()->id, 'close_reason' => $input['reason']]);
            Audit::record('billing.discount_closed', $request->user()->id, $organization, $discount);

            // PostgreSQL updates can replace the builder's select list with ctid.
            return $this->query($organization, $subscription)->where('id', $discount)->first();
        });

        return response()->json(['data' => $row]);
    }

    private function authorize(Request $request, int $organization, bool $write = false): void
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'subscriptions.read');
        if ($write) {
            Access::requirePermission($request->user(), $organization, 'billing.discounts');
        }
    }

    private function subscription(int $organization, string $subscription): object
    {
        $row = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function query(int $organization, string $subscription): Builder
    {
        return DB::table('billing_discounts')->where('organization_id', $organization)->where('subscription_id', $subscription);
    }
}
