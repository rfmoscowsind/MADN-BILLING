<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Boosters;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BoosterController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'boosters.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('booster_products')->where('organization_id', $organization)
            ->orderBy('code')->orderBy('id')->paginate(50)]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'boosters.manage');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9-]{1,39}$/D'],
            'name' => ['required', 'string', 'max:160'],
            'download_kbps' => ['required', 'integer', 'between:1,10000000'],
            'upload_kbps' => ['required', 'integer', 'between:1,10000000'],
            'price_idr' => ['required', 'integer', 'between:1,1000000000000'],
            'duration_hours' => ['required', 'integer', 'between:1,744'],
            'available' => ['sometimes', 'boolean'],
        ]);
        $id = (string) Str::uuid();
        DB::table('booster_products')->insert([
            'id' => $id, 'organization_id' => $organization, 'code' => $data['code'], 'name' => $data['name'],
            'download_kbps' => $data['download_kbps'], 'upload_kbps' => $data['upload_kbps'], 'price_idr' => $data['price_idr'],
            'duration_hours' => $data['duration_hours'], 'available' => $data['available'] ?? true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::record('booster.product_created', $request->user()->id, $organization, $id, ['code' => $data['code'], 'price_idr' => (int) $data['price_idr']]);

        return response()->json(['data' => DB::table('booster_products')->where('organization_id', $organization)->where('id', $id)->first()], 201);
    }

    public function update(Request $request, int $organization, string $product): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'boosters.manage');
        $exists = DB::table('booster_products')->where('organization_id', $organization)->where('id', $product)->exists();
        abort_unless($exists, 404);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'download_kbps' => ['sometimes', 'integer', 'between:1,10000000'],
            'upload_kbps' => ['sometimes', 'integer', 'between:1,10000000'],
            'price_idr' => ['sometimes', 'integer', 'between:1,1000000000000'],
            'duration_hours' => ['sometimes', 'integer', 'between:1,744'],
            'available' => ['sometimes', 'boolean'],
        ]);
        abort_if($data === [], 422, 'Tidak ada perubahan.');
        DB::transaction(function () use ($request, $organization, $product, $data): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            DB::table('booster_products')->where('organization_id', $organization)->where('id', $product)
                ->update([...$data, 'updated_at' => now()]);
            Audit::record('booster.product_updated', $request->user()->id, $organization, $product, $data);
        });

        return response()->json(['data' => DB::table('booster_products')->where('organization_id', $organization)->where('id', $product)->first()]);
    }

    public function orders(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'boosters.read');
        $data = $request->validate([
            'state' => ['sometimes', 'in:awaiting_payment,active,expired,cancelled'],
            'subscription_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $query = DB::table('booster_orders')->where('organization_id', $organization);
        if (isset($data['state'])) {
            $query->where('status', $data['state']);
        }
        if (isset($data['subscription_id'])) {
            $query->where('subscription_id', $data['subscription_id']);
        }

        return response()->json(['data' => $query->orderByDesc('created_at')->orderBy('id')->paginate(50)]);
    }

    public function reconcile(Request $request, int $organization, string $subscription): JsonResponse
    {
        $user = $request->user();
        Access::requirePermission($user, $organization, 'boosters.manage');
        MembershipScope::requireResource($user, $organization, 'subscription', $subscription);
        abort_unless(DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->exists(), 404);
        Boosters::reconcile($organization, $subscription);

        return response()->json(['data' => Boosters::effective($organization, $subscription)]);
    }
}
