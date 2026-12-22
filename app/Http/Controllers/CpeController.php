<?php

namespace App\Http\Controllers;

use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\CpeSnapshot;
use App\Domain\Network\NetworkScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class CpeController
{
    public function __construct(private CpeSnapshot $snapshots) {}

    public function show(Request $request, int $organization, string $nas, string $binding): JsonResponse
    {
        foreach (['telemetry.read', 'network.read', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        NetworkScope::requireNas($request->user(), $organization, $nas);
        $row = $this->bindings($organization, $nas)->where('b.id', $binding)->first(['b.*']);
        abort_unless($row, 404);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
        if ($request->query->all() !== [] || $request->getContent() !== '') {
            throw ValidationException::withMessages(['query' => 'Pembacaan CPE tidak menerima parameter tambahan.']);
        }
        try {
            $snapshot = $this->snapshots->read($organization, $row, $row->nas_id === null ? $nas : null);
        } catch (RuntimeException) {
            abort(503);
        }
        // Reverification or release while NBI is responding must not expose
        // the previous device's result under a changed binding.
        abort_unless($this->bindings($organization, $nas)->where('b.id', $binding)
            ->where('b.subscription_id', $row->subscription_id)
            ->where('b.pppoe_source', $row->pppoe_source)->where('b.device_source', $row->device_source)
            ->where('b.nas_id', $row->nas_id)->where('b.pppoe_username', $row->pppoe_username)->where('b.serial', $row->serial)
            ->where('b.acs_device_id', $row->acs_device_id)->where('b.created_at', $row->created_at)->exists(), 404);

        return response()->json(['data' => $snapshot]);
    }

    private function bindings(int $organization, string $nas): Builder
    {
        return DB::table('observed_network_bindings as b')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'b.organization_id')->on('s.id', '=', 'b.subscription_id');
        })->where('b.organization_id', $organization)->where(function ($query) use ($nas): void {
            $query->where('b.nas_id', $nas)->orWhere(function ($query): void {
                $query->whereNull('b.nas_id')->where('b.pppoe_source', 'none')->where('b.device_source', 'acs');
            });
        })->where('b.device_source', 'acs')->whereNull('b.released_at')->where('s.status', '<>', 'cancelled');
    }
}
