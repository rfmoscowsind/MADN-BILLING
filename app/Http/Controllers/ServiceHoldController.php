<?php

namespace App\Http\Controllers;

use App\Domain\Billing\ServiceHolds;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ServiceHoldController
{
    public function index(Request $request, int $organization, string $subscription): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');
        Access::requirePermission($request->user(), $organization, 'subscriptions.read');
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        $this->subscription($organization, $subscription);

        return response()->json(['data' => DB::table('service_holds')->where('organization_id', $organization)->where('subscription_id', $subscription)->orderByDesc('created_at')->paginate(50)]);
    }

    public function store(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorize($request, $organization);
        $data = $request->validate(['kind' => ['required', Rule::in(['cuti', 'manual', 'security'])], 'reason' => ['required', 'string', 'max:500']]);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $subscription, $data): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            $sub = $this->subscription($organization, $subscription, true);
            abort_unless($sub->status === 'active', 409);
            $existing = ServiceHolds::open($organization, $subscription)->where('kind', $data['kind'])->first();
            if ($existing) {
                abort_unless($existing->reason === $data['reason'], 409);

                return [$existing, false];
            }
            ServiceHolds::add($organization, $sub, $data['kind'], $data['reason'], $request->user()->id);

            return [ServiceHolds::open($organization, $subscription)->where('kind', $data['kind'])->first(), true];
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function release(Request $request, int $organization, string $subscription, string $hold): JsonResponse
    {
        $this->authorize($request, $organization);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $row = DB::transaction(function () use ($request, $organization, $subscription, $hold, $data): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            $sub = $this->subscription($organization, $subscription, true);
            $query = DB::table('service_holds')->where('organization_id', $organization)->where('subscription_id', $subscription)->where('id', $hold);
            $row = $query->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->kind === 'financial', 409);
            if ($row->released_at) {
                abort_unless($row->release_reason === $data['reason'], 409);

                return $row;
            }
            $query->update(['released_at' => now(), 'released_by' => $request->user()->id, 'release_reason' => $data['reason']]);
            Audit::record('service.hold_released', $request->user()->id, $organization, $hold);
            ServiceHolds::desired($organization, $sub);

            // PostgreSQL updates can replace the builder's select list with ctid.
            // Read through a fresh tenant-scoped builder for the public response.
            return DB::table('service_holds')->where('organization_id', $organization)
                ->where('subscription_id', $subscription)->where('id', $hold)->first();
        });

        return response()->json(['data' => $row]);
    }

    public function reviews(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'billing.read');

        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('billing_review_items')->where('organization_id', $organization)
            ->whereIn('subscription_id', MembershipScope::subscriptionIds($request->user(), $organization))
            ->whereNull('resolved_at')->orderByDesc('created_at')->orderBy('id')->paginate(50)]);
    }

    private function subscription(int $organization, string $subscription, bool $lock = false): object
    {
        $query = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function authorize(Request $request, int $organization): void
    {
        foreach (['billing.read', 'subscriptions.read', 'billing.holds'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
    }
}
