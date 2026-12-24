<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class OrganizationAccess
{
    public const PERMISSIONS = ['organization.read', 'roles.read', 'roles.manage', 'roles.create', 'roles.edit', 'roles.delete', 'members.read', 'members.manage', 'members.create', 'members.edit', 'members.delete', 'scopes.manage', 'audit.read', 'customers.read', 'customers.manage', 'customers.create', 'customers.edit', 'customers.bind', 'catalog.read', 'catalog.manage', 'catalog.create', 'catalog.edit', 'subscriptions.read', 'subscriptions.manage', 'subscriptions.create', 'subscriptions.assign', 'subscriptions.terminate', 'orders.read', 'orders.manage', 'orders.create', 'orders.edit', 'orders.approve', 'orders.cancel_approved', 'billing.read', 'billing.issue', 'payments.read', 'payments.verify', 'network.read', 'telemetry.read', 'network.manage', 'network.create', 'network.edit', 'network.delete', 'billing.configure', 'payments.refund', 'network.review', 'network.provision', 'network.credentials', 'network.activate', 'dns.read', 'dns.manage', 'billing.holds', 'billing.discounts', 'billing.adjust', 'migration.import', 'boosters.read', 'boosters.manage', 'helpdesk.read', 'helpdesk.manage', 'helpdesk.create', 'helpdesk.edit', 'helpdesk.delete', 'helpdesk.reply', 'helpdesk.internal', 'notifications.read', 'notifications.manage', 'hotspot.read', 'hotspot.manage', 'workorders.read', 'workorders.manage', 'assets.read', 'assets.manage'];

    public static function membership(User $user, int $organizationId): object
    {
        $membership = DB::table('organization_memberships as m')
            ->join('organizations as o', 'm.organization_id', '=', 'o.id')
            ->where('m.organization_id', $organizationId)
            ->where('m.user_id', $user->id)
            ->first(['m.*', 'o.mfa_required']);

        abort_unless($membership, 404);
        abort_unless($user->phone_verified_at !== null, 403);
        abort_if($membership->mfa_required && $user->mfa_secret === null, 403);

        return $membership;
    }

    public static function requiresMfa(User $user): bool
    {
        return DB::table('organization_memberships as m')
            ->join('organizations as o', 'm.organization_id', '=', 'o.id')
            ->where('m.user_id', $user->id)->where('o.mfa_required', true)->exists();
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
        $permissions = self::permissions($membership);
        $method = request()->route()?->getActionMethod();
        $action = match ($method) {
            'store', 'create', 'createRole', 'addMember', 'storeLocation' => 'create',
            'message', 'assign', 'state' => 'edit',
            'update', 'updateRole', 'updateMember', 'updateLocation', 'publish', 'cancel' => 'edit',
            'deleteRole', 'removeMember', 'destroy' => 'delete', default => null,
        };
        $granular = $action !== null && str_ends_with($permission, '.manage')
            ? substr($permission, 0, -strlen('manage')).$action : $permission;
        abort_unless(in_array($permission, $permissions, true) || in_array($granular, $permissions, true), 403);
        MembershipScope::guardRoute($membership);

        return $membership;
    }

    public static function grantable(object $membership): array
    {
        $permissions = self::permissions($membership);
        foreach ($permissions as $permission) {
            if (str_ends_with($permission, '.manage')) {
                foreach (['create', 'edit', 'delete'] as $action) {
                    $permissions[] = substr($permission, 0, -strlen('manage')).$action;
                }
            }
        }

        return array_values(array_intersect(self::PERMISSIONS, array_unique($permissions)));
    }
}
