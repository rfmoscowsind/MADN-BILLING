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

final class SubscriptionController
{
    public function index(Request $request, int $organization, string $customer, string $location): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $this->location($organization, $customer, $location);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => $this->query($organization, $customer, $location)
            ->orderByDesc('s.created_at')->orderBy('s.id')->paginate(50, $this->columns())]);
    }

    public function store(Request $request, int $organization, string $customer, string $location): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        Access::requirePermission($request->user(), $organization, 'subscriptions.manage');
        Access::requirePermission($request->user(), $organization, 'catalog.read');
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'product_id' => ['required', 'uuid'],
            'product_revision' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);
        $input['request_id'] = strtolower($input['request_id']);
        $input['product_id'] = strtolower($input['product_id']);
        $revision = (int) $input['product_revision'];
        [$id, $created] = DB::transaction(function () use ($request, $organization, $customer, $location, $input, $revision): array {
            $this->location($organization, $customer, $location, true);
            $scope = MembershipScope::forUser($request->user(), $organization);
            abort_if(! $scope['all'] && ($scope['nas_ids'] !== [] || $scope['assignee_ids'] !== []), 403);
            $old = DB::table('subscriptions')->where('organization_id', $organization)->where('location_id', $location)
                ->where('request_id', $input['request_id'])->first();
            if ($old) {
                abort_unless($old->product_id === $input['product_id'] && $old->product_revision === $revision, 409);

                return [$old->id, false];
            }
            $product = DB::table('products')->where('organization_id', $organization)->where('id', $input['product_id'])->lockForUpdate()->first();
            abort_unless($product, 404);
            abort_unless($product->current_revision === $revision, 409);
            abort_unless(DB::table('product_revisions')->where('organization_id', $organization)
                ->where('product_id', $product->id)->where('revision', $revision)->where('available', true)->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('subscriptions')->insert([
                'id' => $id, 'organization_id' => $organization, 'customer_id' => $customer, 'location_id' => $location,
                'product_id' => $product->id, 'product_revision' => $revision, 'request_id' => $input['request_id'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('subscription.requested', $request->user()->id, $organization, $id, ['product_revision' => $revision]);

            return [$id, true];
        });

        return response()->json(['data' => $this->query($organization, $customer, $location)->where('s.id', $id)->first($this->columns())], $created ? 201 : 200);
    }

    private function authorizeRead(Request $request, int $organization): void
    {
        Access::requirePermission($request->user(), $organization, 'customers.read');
        Access::requirePermission($request->user(), $organization, 'subscriptions.read');
    }

    private function location(int $organization, string $customer, string $location, bool $lock = false): void
    {
        MembershipScope::requireResource(request()->user(), $organization, 'location', $location);
        $query = DB::table('service_locations')->where('organization_id', $organization)
            ->where('customer_id', $customer)->where('id', $location);
        abort_unless(($lock ? $query->lockForUpdate() : $query)->first(), 404);
    }

    private function query(int $organization, string $customer, string $location): Builder
    {
        $query = DB::table('subscriptions as s')->join('product_revisions as r', function ($join): void {
            $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')
                ->on('r.revision', '=', 's.product_revision');
        })->where('s.organization_id', $organization)->where('s.customer_id', $customer)->where('s.location_id', $location);

        return MembershipScope::constrain($query, request()->user(), $organization, 'subscription', 's.id');
    }

    private function columns(): array
    {
        return ['s.*', 'r.name as product_name', 'r.billing_mode', 'r.access_type', 'r.monthly_price_idr', 'r.download_kbps',
            'r.upload_kbps', 'r.installation_fee_idr', 'r.installation_timing', 'r.postpaid_issuance', 'r.upgrade_mode'];
    }
}
