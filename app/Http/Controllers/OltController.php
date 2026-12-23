<?php

namespace App\Http\Controllers;

use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\OltReadOnly;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class OltController
{
    public function index(Request $request, int $organization, OltReadOnly $olts): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        try {
            return response()->json(['data' => $olts->olts($organization)]);
        } catch (Throwable) {
            abort(503, 'Fresh read-only OLT inventory unavailable.');
        }
    }

    public function ons(Request $request, int $organization, string $olt, OltReadOnly $olts): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        try {
            return response()->json(['data' => $olts->ons($organization, $olt)]);
        } catch (Throwable) {
            abort(503, 'Fresh read-only OLT inventory unavailable.');
        }
    }
}
