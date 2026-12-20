<?php

namespace App\Http\Controllers;

use App\Domain\Identity\IdentitySession;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\NasInventory;
use App\Domain\Network\NetworkScope;
use App\Domain\Network\Provisioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class NasInventoryController
{
    public function show(Request $request, int $organization, string $nas): JsonResponse
    {
        $this->authorize($request, $organization, $nas);

        return response()->json(['data' => NasInventory::latest($organization, $nas)]);
    }

    public function discover(Request $request, int $organization, string $nas): JsonResponse
    {
        $this->authorize($request, $organization, $nas);
        try {
            $data = Provisioning::router($organization, $nas, true)->inventory();
        } catch (RuntimeException) {
            abort(503, 'NAS inventory is unavailable. Verify the private read-only adapter configuration.');
        }
        $snapshot = DB::transaction(function () use ($request, $organization, $nas, $data): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorize($request, $organization, $nas);

            return NasInventory::save($organization, $nas, $request->user()->id, $data);
        });

        return response()->json(['data' => $snapshot], 201);
    }

    private function authorize(Request $request, int $organization, string $nas): void
    {
        $user = IdentitySession::current($request);
        foreach (['network.read', 'network.manage'] as $permission) {
            Access::requirePermission($user, $organization, $permission);
        }
        NetworkScope::requireAll($user, $organization);
        NetworkScope::requireNas($user, $organization, $nas);
    }
}
