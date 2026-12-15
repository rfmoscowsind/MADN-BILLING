<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class OrganizationAccess
{
    // Owner-only mutations are deliberately not grantable until delegated administration is designed.
    public const PERMISSIONS = ['organization.read', 'roles.read', 'members.read', 'audit.read'];

    public static function membership(User $user, int $organizationId): object
    {
        $membership = DB::table('organization_memberships')
            ->where('organization_id', $organizationId)
            ->where('user_id', $user->id)
            ->first();

        abort_unless($membership, 404);

        return $membership;
    }

    public static function owner(User $user, int $organizationId): object
    {
        $membership = self::membership($user, $organizationId);
        abort_unless($membership->is_owner, 403);

        return $membership;
    }

    public static function permissions(object $membership): array
    {
        if ($membership->is_owner) {
            return self::PERMISSIONS;
        }

        $permissions = [];
        $roles = DB::table('membership_roles as mr')
            ->join('organization_roles as r', function ($join): void {
                $join->on('mr.role_id', '=', 'r.id')->on('mr.organization_id', '=', 'r.organization_id');
            })
            ->where('mr.organization_id', $membership->organization_id)
            ->where('mr.membership_id', $membership->id)
            ->pluck('r.permissions');

        foreach ($roles as $role) {
            $permissions = array_merge($permissions, json_decode($role, true, 512, JSON_THROW_ON_ERROR));
        }

        return array_values(array_intersect(self::PERMISSIONS, array_unique($permissions)));
    }

    public static function requirePermission(User $user, int $organizationId, string $permission): object
    {
        $membership = self::membership($user, $organizationId);
        abort_unless(in_array($permission, self::permissions($membership), true), 403);

        return $membership;
    }
}
