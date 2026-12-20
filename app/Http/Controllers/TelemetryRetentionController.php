<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\TelemetryRetention;
use App\Domain\Network\NetworkScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class TelemetryRetentionController
{
    public function show(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'telemetry.read');

        return response()->json(['data' => TelemetryRetention::settings($organization)]);
    }

    public function update(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'telemetry.read');
        Access::requirePermission($request->user(), $organization, 'network.manage');
        $input = $request->validate(['preset' => ['required', Rule::in(array_keys(TelemetryRetention::PRESETS))],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'], 'reason' => ['required', 'string', 'min:1', 'max:500']]);
        $data = DB::transaction(function () use ($request, $organization, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            Access::requirePermission($request->user(), $organization, 'telemetry.read');
            Access::requirePermission($request->user(), $organization, 'network.manage');
            NetworkScope::requireAll($request->user(), $organization);
            $previous = TelemetryRetention::settings($organization);
            abort_unless($previous['version'] === (int) $input['expected_version'], 409);
            DB::table('telemetry_retention_settings')->updateOrInsert(['organization_id' => $organization], [
                'preset' => $input['preset'], 'version' => $previous['version'] + 1,
                'updated_by' => $request->user()->id, 'updated_at' => now(),
            ]);
            Audit::record('telemetry.retention_configured', $request->user()->id, $organization, (string) $organization,
                ['preset' => $input['preset'], 'version' => $previous['version'] + 1, 'reason' => $input['reason']]);

            return TelemetryRetention::settings($organization);
        });

        return response()->json(['data' => $data]);
    }
}
