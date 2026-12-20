<?php

namespace App\Http\Controllers;

use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\ManagedNetworkProfiles;
use App\Domain\Network\NetworkScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class NetworkProfileController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('network_profile_operations')->where('organization_id', $organization)
            ->whereIn('nas_id', NetworkScope::nasIds($request->user(), $organization))
            ->orderByDesc('created_at')->orderBy('id')->paginate(50)->through(fn ($row) => $this->data($row))]);
    }

    public function preview(Request $request, int $organization, string $mapping): JsonResponse
    {
        $this->authorize($request, $organization);
        abort_unless(DB::table('network_profile_mappings')->where('organization_id', $organization)->where('id', $mapping)->exists(), 404);
        $data = $request->validate(['request_id' => ['required', 'uuid'], 'mode' => ['required', 'in:create,adopt,reconcile'], 'reason' => ['required', 'string', 'max:500']]);
        try {
            $row = DB::transaction(function () use ($request, $organization, $mapping, $data): object {
                DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
                $this->authorize($request, $organization);

                return ManagedNetworkProfiles::preview($organization, $mapping, $data['mode'], strtolower($data['request_id']), $data['reason'], $request->user()->id);
            });
        } catch (RuntimeException $error) {
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }
            abort(409, 'Profil belum kompatibel, belum terkonfigurasi, atau kepemilikan berubah. Periksa konfigurasi NAS dan baca ulang profil.');
        }

        return response()->json(['data' => $this->data($row)], 201);
    }

    public function confirm(Request $request, int $organization, string $operation): JsonResponse
    {
        $this->authorize($request, $organization);
        abort_unless(DB::table('network_profile_operations')->where('organization_id', $organization)->where('id', $operation)->exists(), 404);
        $data = $request->validate(['expected_preview_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'], 'confirmed' => ['required', 'accepted']]);
        try {
            $row = DB::transaction(function () use ($request, $organization, $operation, $data): object {
                DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
                $this->authorize($request, $organization);

                return ManagedNetworkProfiles::confirm($organization, $operation, $data['expected_preview_sha256'], $request->user()->id);
            });
        } catch (RuntimeException $error) {
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }
            abort(409, 'Preview kedaluwarsa atau profil berubah. Buat preview baru sebelum konfirmasi.');
        }

        return response()->json(['data' => $this->data($row)]);
    }

    private function authorize(Request $request, int $organization): void
    {
        foreach (['network.read', 'network.manage', 'network.review'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        NetworkScope::requireAll($request->user(), $organization);
    }

    private function data(object $row): object
    {
        $row->desired = json_decode($row->desired, true, 512, JSON_THROW_ON_ERROR);
        $row->preview = json_decode($row->preview, true, 512, JSON_THROW_ON_ERROR);

        return $row;
    }
}
