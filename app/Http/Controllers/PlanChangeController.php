<?php

namespace App\Http\Controllers;

use App\Domain\Billing\SubscriptionChanges;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PlanChangeController
{
    public function options(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorize($request, $organization, $subscription);
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'q' => ['sometimes', 'nullable', 'string', 'max:120']]);
        $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->first();
        $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $sub->activation_intent_id)->first();
        abort_unless($intent && $sub->status === 'active', 409);
        $terms = DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $sub->product_id)->where('revision', $sub->product_revision)->first();
        $query = DB::table('network_profile_mappings as m')->join('product_revisions as r', function ($join): void {
            $join->on('r.organization_id', '=', 'm.organization_id')->on('r.product_id', '=', 'm.product_id')->on('r.revision', '=', 'm.product_revision');
        })->join('products as p', function ($join): void {
            $join->on('p.organization_id', '=', 'r.organization_id')->on('p.id', '=', 'r.product_id')->on('p.current_revision', '=', 'r.revision');
        })->where('m.organization_id', $organization)->where('m.nas_id', $intent->nas_id)->where('r.available', true)
            ->where('r.access_type', $terms->access_type)->where('r.billing_mode', $terms->billing_mode)
            ->where(fn ($query) => $query->where('r.product_id', '<>', $sub->product_id)->orWhere('r.revision', '<>', $sub->product_revision));
        if (! empty($input['q'])) {
            $query->whereRaw('strpos(lower(r.name), lower(?)) > 0', [$input['q']]);
        }

        return response()->json(['data' => $query->orderBy('r.name')->orderBy('r.product_id')->paginate(50,
            ['m.id as mapping_id', 'r.product_id', 'r.revision as product_revision', 'r.name', 'r.monthly_price_idr', 'r.download_kbps', 'r.upload_kbps'])]);
    }

    public function index(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorize($request, $organization, $subscription);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $rows = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->orderByDesc('created_at')->orderBy('id')->paginate(50)->through(fn ($row) => SubscriptionChanges::record($organization, $row->id));

        return response()->json(['data' => $rows]);
    }

    public function preview(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorize($request, $organization, $subscription);

        return response()->json(['data' => SubscriptionChanges::quote($organization, $subscription, $this->input($request))]);
    }

    public function store(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorize($request, $organization, $subscription);
        foreach (['subscriptions.manage', 'billing.issue', 'network.provision'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        $input = [...$this->input($request), ...$request->validate([
            'request_id' => ['required', 'uuid'], 'expected_charge_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'expected_intent_version' => ['required', 'integer', 'min:1', 'max:2147483646'],
            'reason' => ['required', 'string', 'max:500'],
        ])];
        $input['request_id'] = strtolower($input['request_id']);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $subscription, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorize($request, $organization, $subscription);
            foreach (['subscriptions.manage', 'billing.issue', 'network.provision'] as $permission) {
                Access::requirePermission($request->user(), $organization, $permission);
            }

            return SubscriptionChanges::request($organization, $subscription, $input, $request->user()->id);
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    private function input(Request $request): array
    {
        $input = $request->validate([
            'product_id' => ['required', 'uuid'], 'product_revision' => ['required', 'integer', 'min:1', 'max:2147483646'],
            'mapping_id' => ['required', 'uuid'], 'mode' => ['sometimes', Rule::in(['pay_first', 'next_bill', 'next_period'])],
        ]);
        $input['product_id'] = strtolower($input['product_id']);
        $input['mapping_id'] = strtolower($input['mapping_id']);

        return $input;
    }

    public function cancel(Request $request, int $organization, string $subscription, string $change): JsonResponse
    {
        $this->authorize($request, $organization, $subscription);
        Access::requirePermission($request->user(), $organization, 'subscriptions.manage');
        Access::requirePermission($request->user(), $organization, 'billing.adjust');
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $row = DB::transaction(function () use ($request, $organization, $subscription, $change, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorize($request, $organization, $subscription);
            Access::requirePermission($request->user(), $organization, 'subscriptions.manage');
            Access::requirePermission($request->user(), $organization, 'billing.adjust');

            return SubscriptionChanges::cancel($organization, $subscription, $change, $input['reason'], $request->user()->id);
        });

        return response()->json(['data' => $row]);
    }

    public function rollback(Request $request, int $organization, string $subscription, string $change): JsonResponse
    {
        $this->authorize($request, $organization, $subscription);
        $input = $request->validate([
            'request_id' => ['required', 'uuid'], 'expected_intent_version' => ['required', 'integer', 'min:1', 'max:2147483646'],
            'original_mapping_id' => ['nullable', 'uuid'], 'reason' => ['required', 'string', 'max:500'], 'confirmed' => ['required', 'accepted'],
        ]);
        $input['request_id'] = strtolower($input['request_id']);
        if (isset($input['original_mapping_id'])) {
            $input['original_mapping_id'] = strtolower($input['original_mapping_id']);
        }
        [$row, $created] = DB::transaction(function () use ($request, $organization, $subscription, $change, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorize($request, $organization, $subscription);
            foreach (['subscriptions.manage', 'billing.adjust', 'network.provision'] as $permission) {
                Access::requirePermission($request->user(), $organization, $permission);
            }

            return SubscriptionChanges::rollback($organization, $subscription, $change, $input, $request->user()->id);
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    private function authorize(Request $request, int $organization, string $subscription): void
    {
        foreach (['billing.read', 'subscriptions.read', 'catalog.read', 'network.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
    }
}
