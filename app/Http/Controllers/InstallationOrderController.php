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
use Illuminate\Validation\ValidationException;

final class InstallationOrderController
{
    private const STATUSES = ['pending_approval', 'awaiting_installation_payment', 'ready_for_provisioning', 'cancelled'];

    public function index(Request $request, int $organization): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $input = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $query = $this->query($organization);
        if (! empty($input['status'])) {
            $query->where('o.status', $input['status']);
        }

        return response()->json(['data' => $query->orderByDesc('o.created_at')->orderBy('o.id')->paginate(50, $this->columns())]);
    }

    public function show(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $this->subscription($organization, $subscription);

        return response()->json(['data' => $this->query($organization)->where('o.subscription_id', $subscription)->first($this->columns())]);
    }

    public function store(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        Access::requirePermission($request->user(), $organization, 'orders.manage');
        $data = $request->validate([
            'installation_fee_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'installation_timing' => ['required', Rule::in(['free', 'before_install', 'after_install'])],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);
        $fee = (int) $data['installation_fee_idr'];
        $timing = $data['installation_timing'];
        if (($fee === 0) !== ($timing === 'free')) {
            throw ValidationException::withMessages(['installation_timing' => 'Biaya nol harus gratis; biaya positif harus sebelum atau sesudah pemasangan.']);
        }

        [$id, $created] = DB::transaction(function () use ($request, $organization, $subscription, $data, $fee, $timing): array {
            $sub = $this->subscription($organization, $subscription, true);
            $terms = DB::table('product_revisions')->where('organization_id', $organization)
                ->where('product_id', $sub->product_id)->where('revision', $sub->product_revision)->first();
            $override = $fee !== $terms->installation_fee_idr || $timing !== $terms->installation_timing;
            $reason = $override ? trim($data['override_reason'] ?? '') : null;
            if ($override && $reason === '') {
                throw ValidationException::withMessages(['override_reason' => 'Alasan wajib untuk perubahan biaya atau waktu bayar.']);
            }

            $old = $this->orders($organization)->where('subscription_id', $subscription)->first();
            if ($old) {
                abort_unless($old->installation_fee_idr === $fee && $old->installation_timing === $timing && $old->override_reason === $reason, 409);

                return [$old->id, false];
            }
            abort_unless($sub->status === 'pending_installation' && $sub->activated_at === null, 409);
            $id = (string) Str::uuid();
            DB::table('installation_orders')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription,
                'installation_fee_idr' => $fee, 'installation_timing' => $timing, 'override_reason' => $reason,
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('installation_order.created', $request->user()->id, $organization, $id, [
                'subscription_id' => $subscription, 'fee_idr' => $fee, 'timing' => $timing, 'overridden' => $override,
            ]);

            return [$id, true];
        });

        return response()->json(['data' => $this->readOrder($organization, $id)], $created ? 201 : 200);
    }

    public function approve(Request $request, int $organization, string $order): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        Access::requirePermission($request->user(), $organization, 'orders.approve');
        $expected = (int) $request->validate(['expected_version' => ['required', 'integer', 'min:1', 'max:2']])['expected_version'];

        DB::transaction(function () use ($request, $organization, $order, $expected): void {
            [$sub, $row] = $this->lockedOrder($organization, $order);
            $next = $row->installation_timing === 'before_install' ? 'awaiting_installation_payment' : 'ready_for_provisioning';
            if ($row->status === $next && $row->version === $expected + 1) {
                return;
            }
            abort_unless($row->status === 'pending_approval' && $row->version === $expected
                && $sub->status === 'pending_installation' && $sub->activated_at === null, 409);
            $this->orders($organization)->where('id', $order)->update([
                'status' => $next, 'version' => $expected + 1,
                'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('installation_order.approved', $request->user()->id, $organization, $order, ['status' => $next]);
        });

        return response()->json(['data' => $this->readOrder($organization, $order)]);
    }

    public function cancel(Request $request, int $organization, string $order): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        Access::requirePermission($request->user(), $organization, 'orders.manage');
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1', 'max:2'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $expected = (int) $data['expected_version'];

        DB::transaction(function () use ($request, $organization, $order, $data, $expected): void {
            [$sub, $row] = $this->lockedOrder($organization, $order);
            if ($row->status === 'cancelled' && $row->version === $expected + 1 && $row->cancel_reason === $data['reason']) {
                return;
            }
            abort_unless($row->status === 'pending_approval' && $row->version === $expected
                && $sub->status === 'pending_installation' && $sub->activated_at === null, 409);
            $this->orders($organization)->where('id', $order)->update([
                'status' => 'cancelled', 'version' => $expected + 1, 'cancel_reason' => $data['reason'], 'updated_at' => now(),
            ]);
            DB::table('subscriptions')->where('organization_id', $organization)->where('id', $sub->id)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
            Audit::record('installation_order.cancelled', $request->user()->id, $organization, $order, ['subscription_id' => $sub->id]);
        });

        return response()->json(['data' => $this->readOrder($organization, $order)]);
    }

    private function authorizeRead(Request $request, int $organization): void
    {
        foreach (['customers.read', 'subscriptions.read', 'orders.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
    }

    private function subscription(int $organization, string $id, bool $lock = false): object
    {
        MembershipScope::requireResource(request()->user(), $organization, 'subscription', $id);
        $query = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function orders(int $organization): Builder
    {
        return DB::table('installation_orders')->where('organization_id', $organization);
    }

    // Use the same subscription-first lock order as creation.
    private function lockedOrder(int $organization, string $id): array
    {
        $ref = $this->orders($organization)->where('id', $id)->first(['subscription_id']);
        abort_unless($ref, 404);
        $sub = $this->subscription($organization, $ref->subscription_id, true);
        $order = $this->orders($organization)->where('id', $id)->lockForUpdate()->first();
        abort_unless($order, 404);

        return [$sub, $order];
    }

    private function query(int $organization): Builder
    {
        $query = DB::table('installation_orders as o')
            ->join('subscriptions as s', function ($join): void {
                $join->on('s.organization_id', '=', 'o.organization_id')->on('s.id', '=', 'o.subscription_id');
            })
            ->join('customer_accounts as c', function ($join): void {
                $join->on('c.organization_id', '=', 's.organization_id')->on('c.id', '=', 's.customer_id');
            })
            ->join('service_locations as l', function ($join): void {
                $join->on('l.organization_id', '=', 's.organization_id')->on('l.customer_id', '=', 's.customer_id')->on('l.id', '=', 's.location_id');
            })
            ->join('product_revisions as r', function ($join): void {
                $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')->on('r.revision', '=', 's.product_revision');
            })
            ->where('o.organization_id', $organization);

        return MembershipScope::constrain($query, request()->user(), $organization, 'subscription', 'o.subscription_id');
    }

    private function columns(): array
    {
        return ['o.*', 's.status as subscription_status', 's.customer_id', 's.location_id', 's.product_revision',
            'c.name as customer_name', 'l.label as location_label', 'r.name as product_name'];
    }

    private function readOrder(int $organization, string $id): object
    {
        $row = $this->query($organization)->where('o.id', $id)->first($this->columns());
        abort_unless($row, 404);

        return $row;
    }
}
