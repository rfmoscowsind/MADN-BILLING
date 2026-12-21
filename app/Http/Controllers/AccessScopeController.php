<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AccessScopeController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        $permissions = Access::permissions(Access::membership($request->user(), $organization));
        $readPermission = in_array('organization.read', $permissions, true) ? 'organization.read'
            : (in_array('customers.read', $permissions, true) ? 'customers.read' : 'billing.discounts');
        Access::requirePermission($request->user(), $organization, $readPermission);
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'kind' => ['sometimes', Rule::in(['area', 'pop'])], 'q' => ['nullable', 'string', 'max:100'],
        ]);
        $scope = MembershipScope::forUser($request->user(), $organization);
        $query = DB::table('organization_scope_nodes')->where('organization_id', $organization);
        if (! $scope['all']) {
            if (array_merge(...array_map(fn ($key) => $scope[$key], MembershipScope::DIMENSIONS)) === []) {
                $query->whereRaw('false');
            }
            $query->where(function ($nodes) use ($scope): void {
                foreach (['area' => 'area_ids', 'pop' => 'pop_ids'] as $kind => $key) {
                    $nodes->orWhere(function ($dimension) use ($scope, $kind, $key): void {
                        $dimension->where('kind', $kind);
                        if ($scope[$key] !== []) {
                            $dimension->whereIn('id', $scope[$key]);
                        }
                    });
                }
            });
        }
        if (isset($input['kind'])) {
            $query->where('kind', $input['kind']);
        }
        if (trim($input['q'] ?? '') !== '') {
            $query->whereRaw('strpos(lower(name), lower(?)) > 0', [trim($input['q'])]);
        }

        return response()->json(['data' => $query->orderBy('kind')->orderBy('name')->paginate(100), 'meta' => ['access_scope' => $scope]]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'scopes.manage');
        abort_unless(MembershipScope::all($request->user(), $organization), 403);
        $data = $request->validate(['kind' => ['required', Rule::in(['area', 'pop'])], 'name' => ['required', 'string', 'max:100']]);
        $id = DB::transaction(function () use ($request, $organization, $data): string {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            Access::requirePermission($request->user(), $organization, 'scopes.manage');
            abort_unless(MembershipScope::all($request->user(), $organization), 403);
            $id = (string) Str::uuid();
            DB::table('organization_scope_nodes')->insert(['id' => $id, 'organization_id' => $organization, ...$data, 'created_at' => now()]);
            Audit::record('scope.created', $request->user()->id, $organization, $id, ['kind' => $data['kind']]);

            return $id;
        });

        return response()->json(['data' => DB::table('organization_scope_nodes')->where('id', $id)->first()], 201);
    }

    public function assign(Request $request, int $organization, string $subscription): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'subscriptions.assign');
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        $data = $request->validate([
            'assigned_user_id' => ['present', 'nullable', 'uuid'],
            'expected_version' => ['required', 'integer', 'min:1', 'max:2147483646'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $organization, $subscription, $data): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            Access::requirePermission($request->user(), $organization, 'subscriptions.assign');
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            abort_unless((int) $sub->assignment_version === (int) $data['expected_version'], 409);
            $user = $data['assigned_user_id'];
            abort_unless($user === null || DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->exists(), 422);
            $scope = MembershipScope::forUser($request->user(), $organization);
            abort_if(! $scope['all'] && $scope['assignee_ids'] !== [] && ! in_array($user, $scope['assignee_ids'], true), 403);
            DB::table('subscriptions')->where('id', $subscription)->update([
                'assigned_user_id' => $user, 'assignment_version' => (int) $sub->assignment_version + 1, 'updated_at' => now(),
            ]);
            Audit::record('subscription.assigned', $request->user()->id, $organization, $subscription,
                ['assigned_user_id' => $user, 'reason' => $data['reason'], 'version' => (int) $sub->assignment_version + 1]);
        });

        return response()->json(['data' => DB::table('subscriptions')->where('id', $subscription)
            ->first(['id', 'assigned_user_id', 'assignment_version'])]);
    }

    public function assignees(Request $request, int $organization, string $subscription): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'subscriptions.assign');
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'q' => ['nullable', 'string', 'max:120']]);
        $scope = MembershipScope::forUser($request->user(), $organization);
        $query = DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.organization_id', $organization);
        if (! $scope['all'] && $scope['assignee_ids'] !== []) {
            $query->whereIn('u.id', $scope['assignee_ids']);
        }
        if (trim($input['q'] ?? '') !== '') {
            $query->whereRaw('strpos(lower(u.name), lower(?)) > 0', [trim($input['q'])]);
        }

        return response()->json(['data' => $query->orderBy('u.name')->orderBy('u.id')->paginate(50, ['u.id as user_id', 'u.name'])]);
    }
}
