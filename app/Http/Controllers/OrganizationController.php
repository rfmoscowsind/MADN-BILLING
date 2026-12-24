<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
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
        $actor = Access::requirePermission($request->user(), $organization, 'roles.read');

        return response()->json([
            'data' => $this->rolesQuery($organization)->orderBy('id')->paginate(50)->through(fn ($row) => $this->roleData($row)),
            'meta' => ['grantable_permissions' => Access::grantable($actor)],
        ]);
    }

    public function createRole(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'roles.manage');
        $data = $this->roleInput($request, $organization);

        $id = DB::transaction(function () use ($request, $organization, $data) {
            $actor = $this->lockActor($request, $organization);
            $this->assertGrant($actor, $data['permissions']);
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
        Access::requirePermission($request->user(), $organization, 'roles.manage');
        abort_unless($this->rolesQuery($organization)->where('id', $role)->exists(), 404);
        $data = $this->roleInput($request, $organization, $role);

        DB::transaction(function () use ($request, $organization, $role, $data): void {
            $actor = $this->lockActor($request, $organization);
            $existing = $this->manageableRole($actor, $organization, $role);
            $this->assertGrant($actor, $data['permissions']);
            abort_if(isset($data['expected_version']) && (int) $data['expected_version'] !== (int) $existing->version, 409);
            abort_if(! $actor->is_owner && ! isset($data['expected_version']), 422);
            $updated = $this->rolesQuery($organization)->where('id', $role)->update([
                'name' => $data['name'],
                'permissions' => json_encode($data['permissions'], JSON_THROW_ON_ERROR),
                'version' => (int) $existing->version + 1,
                'updated_at' => now(),
            ]);
            abort_unless($updated, 404);
            Audit::record('role.updated', $request->user()->id, $organization, (string) $role, ['permissions' => $data['permissions']]);
        });

        return response()->json(['data' => $this->roleData($this->rolesQuery($organization)->where('id', $role)->first())]);
    }

    public function deleteRole(Request $request, int $organization, int $role): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'roles.manage');
        DB::transaction(function () use ($request, $organization, $role): void {
            $actor = $this->lockActor($request, $organization);
            $this->manageableRole($actor, $organization, $role);
            abort_unless($this->rolesQuery($organization)->where('id', $role)->delete(), 404);
            Audit::record('role.deleted', $request->user()->id, $organization, (string) $role);
        });

        return response()->json(['data' => null]);
    }

    public function members(Request $request, int $organization): JsonResponse
    {
        $actor = Access::requirePermission($request->user(), $organization, 'members.read');

        $query = DB::table('organization_memberships as m')
            ->join('users as u', 'm.user_id', '=', 'u.id')
            ->where('m.organization_id', $organization);
        $members = MembershipScope::restrictMembers($query, $actor)->orderBy('m.id')->paginate(50, ['m.id', 'm.user_id', 'm.is_owner', 'm.access_scope', 'm.version', 'u.name']);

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
            $member->access_scope = json_decode($member->access_scope, true, 512, JSON_THROW_ON_ERROR);
            $member->roles = $assignments->get($member->id, collect())->map(fn ($role) => [
                'id' => $role->id,
                'name' => $role->name,
            ])->values();

            return $member;
        })]);
    }

    public function addMember(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'members.manage');
        $data = $request->validate(['user_id' => ['required', 'uuid'], ...$this->roleAssignmentRules()]);

        $id = DB::transaction(function () use ($request, $organization, $data) {
            $actor = $this->lockActor($request, $organization);
            $scope = isset($data['access_scope']) ? MembershipScope::validate($data['access_scope'], $organization) : MembershipScope::of($actor);
            abort_unless(MembershipScope::contains(MembershipScope::of($actor), $scope), 403);
            $this->assertRolesGrantable($actor, $organization, $data['role_ids']);
            abort_unless(DB::table('users')->where('id', $data['user_id'])->whereNotNull('phone_verified_at')->exists(), 404);
            $id = DB::table('organization_memberships')->insertGetId([
                'organization_id' => $organization,
                'user_id' => $data['user_id'],
                'is_owner' => false,
                'access_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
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
        Access::requirePermission($request->user(), $organization, 'members.manage');
        $data = $request->validate($this->roleAssignmentRules());

        DB::transaction(function () use ($request, $organization, $membership, $data): void {
            $actor = $this->lockActor($request, $organization);
            $row = $this->manageableMember($actor, $organization, $membership);
            abort_unless($row, 404);
            abort_if($row->is_owner, 409, 'Owner membership cannot be edited.');
            $this->assertRolesGrantable($actor, $organization, $data['role_ids']);
            $scope = isset($data['access_scope']) ? MembershipScope::validate($data['access_scope'], $organization) : MembershipScope::of($row);
            abort_unless(MembershipScope::contains(MembershipScope::of($actor), $scope), 403);
            abort_if(isset($data['expected_version']) && (int) $data['expected_version'] !== (int) $row->version, 409);
            abort_if(! $actor->is_owner && ! isset($data['expected_version']), 422);
            $this->replaceRoles($organization, $membership, $data['role_ids']);
            DB::table('organization_memberships')->where('id', $membership)->update([
                'access_scope' => json_encode($scope, JSON_THROW_ON_ERROR), 'version' => (int) $row->version + 1, 'updated_at' => now(),
            ]);
            Audit::record('membership.roles_updated', $request->user()->id, $organization, (string) $membership, ['role_ids' => $data['role_ids']]);
        });

        return response()->json(['data' => ['id' => $membership, 'role_ids' => $data['role_ids']]]);
    }

    public function removeMember(Request $request, int $organization, int $membership): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'members.manage');
        DB::transaction(function () use ($request, $organization, $membership): void {
            $actor = $this->lockActor($request, $organization);
            $row = $this->manageableMember($actor, $organization, $membership);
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
        return ['id' => $row->id, 'name' => $row->name, 'version' => (int) $row->version, 'permissions' => json_decode($row->permissions, true, 512, JSON_THROW_ON_ERROR)];
    }

    private function roleInput(Request $request, int $organization, ?int $role = null): array
    {
        $unique = Rule::unique('organization_roles', 'name')->where('organization_id', $organization);
        if ($role !== null) {
            $unique->ignore($role);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:100', $unique],
            'expected_version' => ['sometimes', 'integer', 'min:1', 'max:2147483646'],
            'permissions' => ['present', 'array', 'list', 'max:'.count(Access::PERMISSIONS)],
            'permissions.*' => ['required', 'string', 'distinct', Rule::in(Access::PERMISSIONS)],
        ]);
    }

    private function roleAssignmentRules(): array
    {
        return ['role_ids' => ['present', 'array', 'list', 'max:50'], 'role_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'expected_version' => ['sometimes', 'integer', 'min:1', 'max:2147483646'], ...MembershipScope::rules()];
    }

    private function lockActor(Request $request, int $organization): object
    {
        DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();

        return Access::requirePermission($request->user(), $organization,
            in_array($request->route()?->getActionMethod(), ['createRole', 'updateRole', 'deleteRole'], true) ? 'roles.manage' : 'members.manage');
    }

    private function assertGrant(object $actor, array $permissions): void
    {
        abort_unless(array_diff($permissions, Access::grantable($actor)) === [], 403);
    }

    private function assertRolesGrantable(object $actor, int $organization, array $roles): void
    {
        $rows = $this->rolesQuery($organization)->whereIn('id', $roles)->get();
        abort_unless($rows->count() === count($roles), 422);
        foreach ($rows as $role) {
            $this->assertGrant($actor, json_decode($role->permissions, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    private function manageableMember(object $actor, int $organization, int $id): object
    {
        $row = DB::table('organization_memberships')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        abort_if($row->is_owner, 409);
        if (! $actor->is_owner) {
            abort_if((int) $actor->id === (int) $row->id, 403);
            abort_unless(MembershipScope::contains(MembershipScope::of($actor), MembershipScope::of($row)), 403);
            $this->assertGrant($actor, Access::permissions($row));
        }

        return $row;
    }

    private function manageableRole(object $actor, int $organization, int $role): object
    {
        $row = $this->rolesQuery($organization)->where('id', $role)->lockForUpdate()->first();
        abort_unless($row, 404);
        if (! $actor->is_owner) {
            $this->assertGrant($actor, json_decode($row->permissions, true, 512, JSON_THROW_ON_ERROR));
            $members = DB::table('membership_roles')->where('organization_id', $organization)->where('role_id', $role)->pluck('membership_id');
            foreach ($members as $id) {
                $this->manageableMember($actor, $organization, (int) $id);
            }
        }

        return $row;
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
