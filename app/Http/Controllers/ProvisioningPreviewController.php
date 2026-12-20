<?php

namespace App\Http\Controllers;

use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Identity\MembershipScope;
use App\Domain\Network\CircuitAccess;
use RuntimeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ProvisioningPreviewController
{
    public function show(Request $request, int $organization, string $intent): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');

        return response()->json(['data' => $this->manifest($request, $organization, $intent)]);
    }

    public function compare(Request $request, int $organization, string $intent): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        $manifest = $this->manifest($request, $organization, $intent);
        $input = $request->validate([
            'observations' => ['present', 'array', 'list', 'max:2'],
            'observations.*' => ['required', 'array:target,version,username,ip_address,pool_name,profile,disabled,observed_at'],
            'observations.*.target' => ['required', 'distinct', Rule::in(['mikrotik_local', 'radius'])],
            'observations.*.version' => ['required', 'integer', 'min:1'],
            'observations.*.username' => ['required', 'string', 'max:64'],
            'observations.*.ip_address' => ['present', 'nullable', 'ipv4'],
            'observations.*.pool_name' => ['nullable', 'string', 'max:100'],
            'observations.*.profile' => ['required', 'string', 'max:100'],
            'observations.*.disabled' => ['required', 'boolean'],
            'observations.*.observed_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
        ]);
        $observed = collect($input['observations'])->keyBy('target');
        $rows = [];
        foreach ($manifest['targets'] as $target) {
            $actual = $observed->get($target['target']);
            $diff = [];
            $status = 'unknown';
            if ($actual) {
                $age = now()->timestamp - strtotime($actual['observed_at']);
                if ($age < 0 || $age > 900) {
                    $status = 'stale';
                } else {
                    foreach (['version', 'username', 'ip_address', 'pool_name', 'profile', 'disabled'] as $field) {
                        $value = match ($field) {
                            'version' => (int) $actual[$field],
                            'disabled' => (bool) $actual[$field],
                            default => $actual[$field] ?? null,
                        };
                        if ($value !== $target[$field]) {
                            $diff[] = $field;
                        }
                    }
                    $status = $diff ? 'drift' : 'match';
                }
            }
            $rows[] = ['target' => $target['target'], 'status' => $status, 'different_fields' => $diff];
        }

        return response()->json(['data' => ['preview_only' => true, 'applied_verified' => false, 'rows' => $rows]]);
    }

    private function manifest(Request $request, int $organization, string $intent): array
    {
        $row = DB::table('network_intents as i')->join('network_profile_mappings as m', function ($join): void {
            $join->on('m.organization_id', '=', 'i.organization_id')->on('m.nas_id', '=', 'i.nas_id')->on('m.id', '=', 'i.mapping_id');
        })->where('i.organization_id', $organization)->where('i.id', $intent)->first([
            'i.*', 'm.local_profile', 'm.radius_group',
        ]);
        abort_unless($row, 404);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);

        if (CircuitAccess::applies($row)) {
            $blocked = null;
            try {
                CircuitAccess::configuration($row);
            } catch (RuntimeException) {
                $blocked = 'dedicated_circuit_capability_not_verified';
            }
            $common = ['version' => $row->version, 'username' => $row->mac_address, 'ip_address' => $row->ip_address,
                'pool_name' => null, 'profile' => $row->local_profile, 'disabled' => $row->desired_state === 'disabled'];

            return ['intent_id' => $row->id, 'nas_id' => $row->nas_id, 'auth_authority' => $row->auth_authority, 'plan_only' => true,
                'access_mode' => $row->access_mode, 'circuit_id' => $row->circuit_id, 'blocked_reason' => $blocked,
                'targets' => [['target' => 'mikrotik_local', ...$common, 'projection' => 'dedicated_vlan_queue_guard'],
                    ['target' => 'radius', ...$common, 'disabled' => true, 'projection' => 'non_authoritative_metadata']],
            ];
        }

        $common = [
            'version' => $row->version, 'username' => $row->pppoe_username,
            'ip_address' => $row->ip_address, 'pool_name' => $row->dynamic_pool, 'disabled' => $row->desired_state === 'disabled',
        ];

        $config = config('network.targets')[$row->nas_id] ?? [];
        $localProfile = $row->desired_state === 'restricted' ? ($config['restricted_local_profile'] ?? '') : $row->local_profile;
        $radiusGroup = $row->desired_state === 'restricted' ? ($config['restricted_radius_group'] ?? '') : $row->radius_group;

        return [
            'intent_id' => $row->id, 'nas_id' => $row->nas_id, 'auth_authority' => $row->auth_authority,
            'plan_only' => true, 'targets' => [
                ['target' => 'mikrotik_local', ...$common, 'profile' => $localProfile, 'disabled' => $common['disabled'] || $row->auth_authority !== 'local'],
                ['target' => 'radius', ...$common, 'profile' => $radiusGroup, 'disabled' => $common['disabled'] || $row->auth_authority !== 'radius'],
            ],
        ];
    }
}
