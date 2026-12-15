<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OrganizationController
{
    public function show(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'organization.read');

        return response()->json(['data' => DB::table('organizations')->where('id', $organization)->first(['id', 'name', 'slug'])]);
    }

    public function roles(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'roles.read');

        return response()->json([
            'data' => $this->rolesQuery($organization)->orderBy('id')->paginate(50)->through(fn ($row) => $this->roleData($row)),
            'meta' => ['grantable_permissions' => Access::PERMISSIONS],
        ]);
    }

    public function createRole(Request $request, int $organization): JsonResponse
    {
        Access::owner($request->user(), $organization);
        $data = $this->roleInput($request, $organization);

        $id = DB::transaction(function () use ($request, $organization, $data) {
            $id = DB::table('organization_roles')->insertGetId([
                'organization_id' => $organization,
                'name' => $data['name'],
                'permissions' => json_encode($data['permissions'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            Audit::record('role.created', $request->user()->id, $organization, (string) $id, ['permissions' => $data['permissions']]);

            return $id;
        });

        return response()->json(['data' => $this->roleData($this->rolesQuery($organization)->where('id', $id)->first())], 201);
    }

    public function updateRole(Request $request, int $organization, int $role): JsonResponse
    {
        Access::owner($request->user(), $organization);
        abort_unless($this->rolesQuery($organization)->where('id', $role)->exists(), 404);
        $data = $this->roleInput($request, $organization, $role);

        DB::transaction(function () use ($request, $organization, $role, $data): void {
            $updated = $this->rolesQuery($organization)->where('id', $role)->update([
                'name' => $data['name'],
                'permissions' => json_encode($data['permissions'], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            abort_unless($updated, 404);
            Audit::record('role.updated', $request->user()->id, $organization, (string) $role, ['permissions' => $data['permissions']]);
        });

        return response()->json(['data' => $this->roleData($this->rolesQuery($organization)->where('id', $role)->first())]);
    }

    public function deleteRole(Request $request, int $organization, int $role): JsonResponse
    {
        Access::owner($request->user(), $organization);
        DB::transaction(function () use ($request, $organization, $role): void {
            abort_unless($this->rolesQuery($organization)->where('id', $role)->delete(), 404);
            Audit::record('role.deleted', $request->user()->id, $organization, (string) $role);
        });

        return response()->json(['data' => null]);
    }

    public function members(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'members.read');

        $members = DB::table('organization_memberships as m')
            ->join('users as u', 'm.user_id', '=', 'u.id')
            ->where('m.organization_id', $organization)
            ->orderBy('m.id')->paginate(50, ['m.id', 'm.user_id', 'm.is_owner', 'u.name']);

        $assignments = DB::table('membership_roles as mr')
            ->join('organization_roles as r', function ($join): void {
                $join->on('mr.role_id', '=', 'r.id')->on('mr.organization_id', '=', 'r.organization_id');
            })
            ->where('mr.organization_id', $organization)
            ->whereIn('mr.membership_id', $members->getCollection()->pluck('id'))
            ->orderBy('r.name')
            ->get(['mr.membership_id', 'r.id', 'r.name'])
            ->groupBy('membership_id');

        return response()->json(['data' => $members->through(function ($member) use ($assignments) {
            $member->roles = $assignments->get($member->id, collect())->map(fn ($role) => [
                'id' => $role->id,
                'name' => $role->name,
            ])->values();

            return $member;
        })]);
    }

    public function addMember(Request $request, int $organization): JsonResponse
    {
        Access::owner($request->user(), $organization);
        $data = $request->validate(['user_id' => ['required', 'uuid'], ...$this->roleAssignmentRules()]);

        $id = DB::transaction(function () use ($request, $organization, $data) {
            abort_unless(DB::table('users')->where('id', $data['user_id'])->whereNotNull('phone_verified_at')->exists(), 404);
            $id = DB::table('organization_memberships')->insertGetId([
                'organization_id' => $organization,
                'user_id' => $data['user_id'],
                'is_owner' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->replaceRoles($organization, $id, $data['role_ids']);
            Audit::record('membership.added', $request->user()->id, $organization, (string) $id, ['role_ids' => $data['role_ids']]);

            return $id;
        });

        return response()->json(['data' => ['id' => $id, 'user_id' => $data['user_id'], 'role_ids' => $data['role_ids']]], 201);
    }

    public function updateMember(Request $request, int $organization, int $membership): JsonResponse
    {
        Access::owner($request->user(), $organization);
        $data = $request->validate($this->roleAssignmentRules());

        DB::transaction(function () use ($request, $organization, $membership, $data): void {
            $row = DB::table('organization_memberships')->where('organization_id', $organization)->where('id', $membership)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->is_owner, 409, 'Owner membership cannot be edited.');
            $this->replaceRoles($organization, $membership, $data['role_ids']);
            Audit::record('membership.roles_updated', $request->user()->id, $organization, (string) $membership, ['role_ids' => $data['role_ids']]);
        });

        return response()->json(['data' => ['id' => $membership, 'role_ids' => $data['role_ids']]]);
    }

    public function removeMember(Request $request, int $organization, int $membership): JsonResponse
    {
        Access::owner($request->user(), $organization);
        DB::transaction(function () use ($request, $organization, $membership): void {
            $row = DB::table('organization_memberships')->where('organization_id', $organization)->where('id', $membership)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->is_owner, 409, 'Owner membership cannot be removed.');
            DB::table('organization_memberships')->where('id', $membership)->where('organization_id', $organization)->delete();
            Audit::record('membership.removed', $request->user()->id, $organization, (string) $membership);
        });

        return response()->json(['data' => null]);
    }

    public function audit(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'audit.read');

        return response()->json(['data' => DB::table('audit_events')->where('organization_id', $organization)
            ->orderByDesc('id')->paginate(50)->through(function ($row) {
                $row->details = json_decode($row->details, true, 512, JSON_THROW_ON_ERROR);

                return $row;
            })]);
    }

    private function rolesQuery(int $organization)
    {
        return DB::table('organization_roles')->where('organization_id', $organization);
    }

    private function roleData(object $row): array
    {
        return ['id' => $row->id, 'name' => $row->name, 'permissions' => json_decode($row->permissions, true, 512, JSON_THROW_ON_ERROR)];
    }

    private function roleInput(Request $request, int $organization, ?int $role = null): array
    {
        $unique = Rule::unique('organization_roles', 'name')->where('organization_id', $organization);
        if ($role !== null) {
            $unique->ignore($role);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:100', $unique],
            'permissions' => ['present', 'array', 'list', 'max:'.count(Access::PERMISSIONS)],
            'permissions.*' => ['required', 'string', 'distinct', Rule::in(Access::PERMISSIONS)],
        ]);
    }

    private function roleAssignmentRules(): array
    {
        return ['role_ids' => ['present', 'array', 'list', 'max:50'], 'role_ids.*' => ['required', 'integer', 'min:1', 'distinct']];
    }

    private function replaceRoles(int $organization, int $membership, array $roleIds): void
    {
        $roleIds = array_map('intval', $roleIds);
        if ($this->rolesQuery($organization)->whereIn('id', $roleIds)->count() !== count($roleIds)) {
            throw ValidationException::withMessages(['role_ids' => 'One or more roles are outside this organization.']);
        }

        DB::table('membership_roles')->where('organization_id', $organization)->where('membership_id', $membership)->delete();
        if ($roleIds !== []) {
            DB::table('membership_roles')->insert(array_map(fn ($role) => [
                'organization_id' => $organization,
                'membership_id' => $membership,
                'role_id' => $role,
            ], $roleIds));
        }
    }
}
