<?php

namespace App\Domain\Network;

use App\Domain\Identity\MembershipScope;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class NetworkScope
{
    public static function nasIds(User $user, int $organization): Builder
    {
        $scope = MembershipScope::forUser($user, $organization);
        $query = DB::table('nas_devices as allowed_nas')->where('allowed_nas.organization_id', $organization)->select('allowed_nas.id');
        if ($scope['all']) {
            return $query;
        }
        if ($scope['nas_ids'] !== []) {
            $query->whereIn('allowed_nas.id', $scope['nas_ids']);
        }
        if ($scope['area_ids'] === [] && $scope['pop_ids'] === [] && $scope['assignee_ids'] === []) {
            return $scope['nas_ids'] === [] ? $query->whereRaw('false') : $query;
        }

        // Area, POP and assignment remain conjunctive. A NAS shared with an allowed
        // service does not expose the other services attached to that NAS.
        return $query->where(function (Builder $visible) use ($user, $organization): void {
            $visible->whereExists(function (Builder $intents) use ($user, $organization): void {
                $intents->selectRaw('1')->from('network_intents as allowed_intent')
                    ->whereColumn('allowed_intent.organization_id', 'allowed_nas.organization_id')
                    ->whereColumn('allowed_intent.nas_id', 'allowed_nas.id')
                    ->whereIn('allowed_intent.subscription_id', MembershipScope::subscriptionIds($user, $organization));
            })->orWhereExists(function (Builder $bindings) use ($user, $organization): void {
                $bindings->selectRaw('1')->from('observed_network_bindings as allowed_binding')
                    ->whereColumn('allowed_binding.organization_id', 'allowed_nas.organization_id')
                    ->whereColumn('allowed_binding.nas_id', 'allowed_nas.id')->whereNull('allowed_binding.released_at')
                    ->whereIn('allowed_binding.subscription_id', MembershipScope::subscriptionIds($user, $organization));
            });
        });
    }

    public static function domainIds(User $user, int $organization): Builder
    {
        return DB::table('nas_devices')->where('organization_id', $organization)
            ->whereIn('id', self::nasIds($user, $organization))->select('domain_id');
    }

    public static function intentIds(User $user, int $organization): Builder
    {
        return DB::table('network_intents')->where('organization_id', $organization)
            ->whereIn('subscription_id', MembershipScope::subscriptionIds($user, $organization))->select('id');
    }

    public static function requireNas(User $user, int $organization, string $nas): void
    {
        abort_unless(DB::query()->fromSub(self::nasIds($user, $organization), 'visible')->where('id', $nas)->exists(), 404);
    }

    public static function requireAll(User $user, int $organization): void
    {
        abort_unless(MembershipScope::all($user, $organization), 403, 'Organization-wide network configuration requires an unrestricted scope.');
    }
}
