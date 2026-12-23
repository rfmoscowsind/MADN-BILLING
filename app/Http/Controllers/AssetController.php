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

final class AssetController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $query = DB::table('assets')->where('organization_id', $organization);
        if (!MembershipScope::all($request->user(), $organization)) {
            $visible = MembershipScope::subscriptionIds($request->user(), $organization);
            $query->where(function ($scope) use ($visible): void { $scope->whereNull('current_subscription_id')->orWhereIn('current_subscription_id', $visible); });
        }
        $rows = $query->orderBy('label')->orderBy('serial')->paginate(50);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'create');
        $data = $request->validate([
            'asset_type' => ['required', Rule::in(['ont', 'router', 'other'])],
            'serial' => ['required', 'string', 'max:120'], 'label' => ['required', 'string', 'max:160'],
            'condition' => ['sometimes', Rule::in(['new', 'good', 'damaged', 'faulty'])], 'loan' => ['sometimes', 'boolean'],
        ]);
        $id = DB::transaction(function () use ($request, $organization, $data): string {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'create');
            abort_if(DB::table('assets')->where('organization_id', $organization)->where('serial', $data['serial'])->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('assets')->insert([
                'id' => $id, 'organization_id' => $organization, 'asset_type' => $data['asset_type'], 'serial' => $data['serial'],
                'label' => trim($data['label']), 'condition' => $data['condition'] ?? 'new', 'state' => 'stock', 'loan' => $data['loan'] ?? true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('asset_movements')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $organization, 'asset_id' => $id, 'kind' => 'stock_in',
                'from_state' => null, 'to_state' => 'stock', 'note' => 'Aset ditambahkan ke inventaris.', 'recorded_by' => $request->user()->id, 'created_at' => now(),
            ]);
            Audit::record('asset.created', $request->user()->id, $organization, $id, ['asset_type' => $data['asset_type']]);

            return $id;
        });

        return response()->json(['data' => $this->asset($organization, $id)], 201);
    }

    public function show(Request $request, int $organization, string $asset): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        return response()->json(['data' => $this->asset($organization, $asset)]);
    }

    public function assign(Request $request, int $organization, string $asset): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'edit');
        $data = $request->validate(['subscription_id' => ['required', 'uuid'], 'work_order_id' => ['nullable', 'uuid']]);
        DB::transaction(function () use ($request, $organization, $asset, $data): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'edit');
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $data['subscription_id']);
            $subscription = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $data['subscription_id'])->lockForUpdate()->first();
            abort_unless($subscription, 404);
            $row = DB::table('assets')->where('organization_id', $organization)->where('id', $asset)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->state === 'assigned' || ($row->current_subscription_id !== null && $row->current_subscription_id !== $data['subscription_id']), 409);
            abort_unless(in_array($row->state, ['stock', 'returned'], true), 409);
            $order = null;
            if (! empty($data['work_order_id'])) {
                $order = DB::table('work_orders')->where('organization_id', $organization)->where('id', $data['work_order_id'])->lockForUpdate()->first();
                abort_unless($order, 404);
                abort_unless($order->subscription_id === $data['subscription_id'] && in_array($order->kind, ['install', 'relocation', 'maintenance'], true), 409);
                abort_unless(in_array($order->state, ['open', 'assigned', 'in_progress', 'waiting'], true), 409);
            }
            DB::table('assets')->where('organization_id', $organization)->where('id', $asset)->update([
                'state' => 'assigned', 'current_subscription_id' => $data['subscription_id'], 'updated_at' => now(),
            ]);
            DB::table('asset_movements')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $organization, 'asset_id' => $asset, 'kind' => 'assign',
                'from_state' => $row->state, 'to_state' => 'assigned', 'subscription_id' => $data['subscription_id'],
                'work_order_id' => $data['work_order_id'] ?? null, 'note' => 'Aset diberikan ke layanan.',
                'recorded_by' => $request->user()->id, 'created_at' => now(),
            ]);
            Audit::record('asset.assigned', $request->user()->id, $organization, $asset, ['subscription_id' => $data['subscription_id'], 'work_order_id' => $data['work_order_id'] ?? null]);
        });

        return response()->json(['data' => $this->asset($organization, $asset)]);
    }

    public function returnAsset(Request $request, int $organization, string $asset): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'edit');
        $data = $request->validate([
            'work_order_id' => ['required', 'uuid'], 'condition' => ['required', Rule::in(['new', 'good', 'damaged', 'faulty'])],
            'note' => ['required', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $organization, $asset, $data): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'edit');
            $row = DB::table('assets')->where('organization_id', $organization)->where('id', $asset)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless($row->state === 'assigned' && $row->current_subscription_id !== null, 409, 'Aset belum ditugaskan.');
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->current_subscription_id);
            $order = DB::table('work_orders')->where('organization_id', $organization)->where('id', $data['work_order_id'])->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_unless($order->kind === 'retrieval' && $order->subscription_id === $row->current_subscription_id && $order->state === 'completed', 409, 'Pengembalian memerlukan work order retrieval yang selesai.');
            DB::table('assets')->where('organization_id', $organization)->where('id', $asset)->update([
                'state' => 'returned', 'current_subscription_id' => null, 'condition' => $data['condition'], 'updated_at' => now(),
            ]);
            $flagged = in_array($data['condition'], ['damaged', 'faulty'], true);
            DB::table('asset_movements')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $organization, 'asset_id' => $asset, 'kind' => 'return',
                'from_state' => 'assigned', 'to_state' => 'returned', 'subscription_id' => $row->current_subscription_id,
                'work_order_id' => $order->id, 'note' => trim($data['note']), 'recorded_by' => $request->user()->id,
                'flagged' => in_array($data['condition'], ['damaged', 'faulty'], true), 'created_at' => now(),
            ]);
            Audit::record('asset.returned', $request->user()->id, $organization, $asset, ['condition' => $data['condition'], 'flagged' => $flagged, 'work_order_id' => $order->id]);
        });

        return response()->json(['data' => $this->asset($organization, $asset), 'meta' => ['flagged' => in_array($data['condition'], ['damaged', 'faulty'], true)]]);
    }

    public function movements(Request $request, int $organization, string $asset): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $this->asset($organization, $asset);
        $query = DB::table('asset_movements')->where('organization_id', $organization)->where('asset_id', $asset);
        if (! MembershipScope::all($request->user(), $organization)) {
            $visible = MembershipScope::subscriptionIds($request->user(), $organization);
            $query->where(function ($scope) use ($visible): void { $scope->whereNull('subscription_id')->orWhereIn('subscription_id', $visible); });
        }
        return response()->json(['data' => $query->orderByDesc('created_at')->paginate(50)]);
    }

    private function authorizeRead(Request $request, int $organization): void
    {
        Access::requirePermission($request->user(), $organization, 'assets.read');
    }

    private function authorizeManage(Request $request, int $organization, string $action): void
    {
        $permissions = Access::permissions(Access::membership($request->user(), $organization));
        abort_unless(in_array('assets.manage', $permissions, true) || in_array('assets.'.$action, $permissions, true), 403);
    }

    private function asset(int $organization, string $id): object
    {
        $row = DB::table('assets')->where('organization_id', $organization)->where('id', $id)->first();
        abort_unless($row, 404);
        if ($row->current_subscription_id !== null) MembershipScope::requireResource(request()->user(), $organization, 'subscription', $row->current_subscription_id);
        return $row;
    }
}
