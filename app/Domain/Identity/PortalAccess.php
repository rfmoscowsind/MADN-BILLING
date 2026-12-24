<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalAccess
{
    public static function bindings(User $user): Builder
    {
        $current = IdentitySession::current(request());
        abort_unless($current->id === $user->id, 401);
        $user = $current;
        abort_unless($user->phone_verified_at !== null, 403);
        $query = DB::table('customer_portal_bindings as portal')
            ->join('organizations as org', 'org.id', '=', 'portal.organization_id')
            ->join('customer_accounts as customer', function ($join): void {
                $join->on('customer.organization_id', '=', 'portal.organization_id')->on('customer.id', '=', 'portal.customer_id');
            })->where('portal.user_id', $user->id)->whereNull('portal.released_at');
        if ($user->mfa_secret === null) {
            $query->where('org.mfa_required', false);
        }

        return $query;
    }

    public static function binding(User $user, string $id): object
    {
        $row = self::bindings($user)->where('portal.id', $id)->first(['portal.*', 'org.name as organization_name', 'customer.name as customer_name']);
        abort_unless($row, 404);

        return $row;
    }

    public static function requireCustomer(User $user, int $organization, string $customer): object
    {
        $row = self::bindings($user)->where('portal.organization_id', $organization)->where('portal.customer_id', $customer)->first(['portal.*']);
        abort_unless($row, 404);

        return $row;
    }
}
