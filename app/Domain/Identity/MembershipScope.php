<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MembershipScope
{
    public const DIMENSIONS = ['area_ids', 'pop_ids', 'nas_ids', 'assignee_ids'];

    public static function unrestricted(): array
    {
        return ['all' => true, 'area_ids' => [], 'pop_ids' => [], 'nas_ids' => [], 'assignee_ids' => []];
    }

    public static function of(object $membership): array
    {
        if ($membership->is_owner) {
            return self::unrestricted();
        }
        $scope = json_decode($membership->access_scope ?? '{}', true, 512, JSON_THROW_ON_ERROR);

        return ['all' => ($scope['all'] ?? false) === true, ...array_combine(self::DIMENSIONS,
            array_map(fn ($key) => array_values($scope[$key] ?? []), self::DIMENSIONS))];
    }

    public static function forUser(User $user, int $organization): array
    {
        return self::of(OrganizationAccess::membership($user, $organization));
    }

    public static function all(User $user, int $organization): bool
    {
        return self::forUser($user, $organization)['all'];
    }

    public static function contains(array $parent, array $child): bool
    {
        if ($parent['all']) {
            return true;
        }
        if (! self::hasRestrictions($parent)) {
            return false;
        }
        if ($child['all']) {
            return false;
        }
        foreach (self::DIMENSIONS as $dimension) {
            if ($parent[$dimension] !== [] && ($child[$dimension] === [] || array_diff($child[$dimension], $parent[$dimension]) !== [])) {
                return false;
            }
        }

        return true;
    }

    public static function validate(array $scope, int $organization): array
    {
        $result = ['all' => (bool) ($scope['all'] ?? false)];
        foreach (self::DIMENSIONS as $dimension) {
            $result[$dimension] = array_values(array_unique(array_map('strtolower', $scope[$dimension] ?? [])));
            sort($result[$dimension]);
        }
        if ($result['all'] && array_merge(...array_map(fn ($key) => $result[$key], self::DIMENSIONS)) !== []) {
            throw ValidationException::withMessages(['access_scope' => 'An unrestricted scope cannot include restrictions.']);
        }
        if (! $result['all'] && array_merge(...array_map(fn ($key) => $result[$key], self::DIMENSIONS)) === []) {
            throw ValidationException::withMessages(['access_scope' => 'A restricted scope requires at least one area, POP, NAS or assignment.']);
        }
        foreach (['area_ids' => 'area', 'pop_ids' => 'pop'] as $key => $kind) {
            if (DB::table('organization_scope_nodes')->where('organization_id', $organization)->where('kind', $kind)
                ->whereIn('id', $result[$key])->count() !== count($result[$key])) {
                throw ValidationException::withMessages(['access_scope' => 'Scope references must belong to this organization and dimension.']);
            }
        }
        if (DB::table('nas_devices')->where('organization_id', $organization)->whereIn('id', $result['nas_ids'])->count() !== count($result['nas_ids'])
            || DB::table('organization_memberships')->where('organization_id', $organization)
                ->whereIn('user_id', $result['assignee_ids'])->count() !== count($result['assignee_ids'])) {
            throw ValidationException::withMessages(['access_scope' => 'NAS and assignees must belong to this organization.']);
        }

        return $result;
    }

    public static function rules(): array
    {
        $rules = ['access_scope' => ['sometimes', 'array:all,area_ids,pop_ids,nas_ids,assignee_ids'], 'access_scope.all' => ['required_with:access_scope', 'boolean']];
        foreach (self::DIMENSIONS as $key) {
            $rules['access_scope.'.$key] = ['sometimes', 'array', 'list', 'max:100'];
            $rules['access_scope.'.$key.'.*'] = ['required', 'uuid', 'distinct'];
        }

        return $rules;
    }

    public static function subscriptionIds(User $user, int $organization): Builder
    {
        $scope = self::forUser($user, $organization);
        $query = DB::table('subscriptions as scope_s')->where('scope_s.organization_id', $organization)->select('scope_s.id');
        if ($scope['all']) {
            return $query;
        }
        if (array_merge(...array_map(fn ($key) => $scope[$key], self::DIMENSIONS)) === []) {
            return $query->whereRaw('false');
        }
        $query->whereExists(function (Builder $locations) use ($scope): void {
            $locations->selectRaw('1')->from('service_locations as scope_l')
                ->whereColumn('scope_l.organization_id', 'scope_s.organization_id')->whereColumn('scope_l.id', 'scope_s.location_id');
            self::locationDimensions($locations, $scope, 'scope_l');
        });
        if ($scope['assignee_ids'] !== []) {
            $query->whereIn('scope_s.assigned_user_id', $scope['assignee_ids']);
        }
        if ($scope['nas_ids'] !== []) {
            $query->where(function (Builder $network) use ($scope): void {
                $network->whereExists(function (Builder $intents) use ($scope): void {
                    $intents->selectRaw('1')->from('network_intents as scope_n')->whereColumn('scope_n.organization_id', 'scope_s.organization_id')
                        ->whereColumn('scope_n.subscription_id', 'scope_s.id')->whereIn('scope_n.nas_id', $scope['nas_ids']);
                })->orWhereExists(function (Builder $bindings) use ($scope): void {
                    $bindings->selectRaw('1')->from('observed_network_bindings as scope_b')->whereColumn('scope_b.organization_id', 'scope_s.organization_id')
                        ->whereColumn('scope_b.subscription_id', 'scope_s.id')->whereNull('scope_b.released_at')->whereIn('scope_b.nas_id', $scope['nas_ids']);
                });
            });
        }

        return $query;
    }

    public static function locationIds(User $user, int $organization): Builder
    {
        $scope = self::forUser($user, $organization);
        $query = DB::table('service_locations as visible_l')->where('visible_l.organization_id', $organization)->select('visible_l.id');
        if ($scope['all']) {
            return $query;
        }
        self::locationDimensions($query, $scope, 'visible_l');
        if ($scope['nas_ids'] !== [] || $scope['assignee_ids'] !== []) {
            $query->whereIn('visible_l.id', DB::table('subscriptions')->where('organization_id', $organization)
                ->whereIn('id', self::subscriptionIds($user, $organization))->select('location_id'));
        } elseif ($scope['area_ids'] === [] && $scope['pop_ids'] === []) {
            $query->whereRaw('false');
        }

        return $query;
    }

    public static function customerIds(User $user, int $organization): Builder
    {
        $query = DB::table('customer_accounts as visible_c')->where('visible_c.organization_id', $organization)->select('visible_c.id');
        if (! self::all($user, $organization)) {
            $query->whereIn('visible_c.id', DB::table('service_locations')->where('organization_id', $organization)
                ->whereIn('id', self::locationIds($user, $organization))->select('customer_id'));
        }

        return $query;
    }

    public static function constrain(Builder $query, User $user, int $organization, string $resource, string $column): Builder
    {
        $ids = match ($resource) {
            'customer' => self::customerIds($user, $organization),
            'location' => self::locationIds($user, $organization),
            'subscription' => self::subscriptionIds($user, $organization),
            default => throw new \InvalidArgumentException('Unsupported scoped resource.'),
        };

        return $query->whereIn($column, $ids);
    }

    public static function requireResource(User $user, int $organization, string $resource, string $id): void
    {
        $query = match ($resource) {
            'customer' => self::customerIds($user, $organization),
            'location' => self::locationIds($user, $organization),
            'subscription' => self::subscriptionIds($user, $organization),
            default => throw new \InvalidArgumentException('Unsupported scoped resource.'),
        };
        abort_unless(DB::query()->fromSub($query, 'allowed')->where('id', $id)->exists(), 404);
    }

    public static function restrictMembers(Builder $query, object $actor, string $alias = 'm'): Builder
    {
        $scope = self::of($actor);
        if ($scope['all']) {
            return $query;
        }
        if (! self::hasRestrictions($scope)) {
            return $query->whereRaw('false');
        }
        $query->where($alias.'.is_owner', false)->whereRaw("($alias.access_scope->>'all')::boolean = false");
        foreach (self::DIMENSIONS as $key) {
            if ($scope[$key] !== []) {
                $query->whereRaw("jsonb_array_length($alias.access_scope->'$key') > 0 AND $alias.access_scope->'$key' <@ ?::jsonb", [json_encode($scope[$key], JSON_THROW_ON_ERROR)]);
            }
        }

        return $query;
    }

    public static function assertLocationInput(User $user, int $organization, array $input, bool $existing = false): void
    {
        $scope = self::forUser($user, $organization);
        abort_if(! $scope['all'] && ! self::hasRestrictions($scope), 403);
        foreach (['area_scope_id' => ['area', 'area_ids'], 'pop_scope_id' => ['pop', 'pop_ids']] as $field => [$kind, $key]) {
            $id = $input[$field] ?? null;
            if ($id !== null) {
                abort_unless(DB::table('organization_scope_nodes')->where('organization_id', $organization)->where('kind', $kind)->where('id', $id)->exists(), 422);
            }
            if (! $scope['all'] && $scope[$key] !== []) {
                abort_unless(in_array($id, $scope[$key], true), 403);
            }
        }
        // An empty location cannot establish NAS or assignment ownership.
        abort_if(! $existing && ! $scope['all'] && ($scope['nas_ids'] !== [] || $scope['assignee_ids'] !== []), 403);
    }

    public static function guardRoute(object $membership): void
    {
        $scope = self::of($membership);
        if ($scope['all']) {
            return;
        }
        abort_unless(self::hasRestrictions($scope), 403);
        /** @var Request $request */
        $request = request();
        $action = $request->route()?->getActionName();
        if ($action === null) {
            return;
        }
        $implemented = [
            'CustomerController', 'SubscriptionController', 'InstallationOrderController', 'PortalBindingController',
            'CustomerLifecycleController', 'AccessScopeController', 'PlanChangeController', 'CompensationController',
            'PaymentCorrectionController', 'FinanceReportController', 'BillingController', 'TriPayController',
            'ServiceHoldController', 'BillingDiscountController', 'InvoiceAdjustmentController', 'BillingPolicyController',
            'NetworkPlanController', 'ProvisioningController', 'ProvisioningPreviewController', 'ObservedBindingController', 'NocController', 'NetworkProfileController',
            'HelpdeskController', 'NotificationController', 'HotspotVoucherController',
            'TicketAttachmentController', 'WorkOrderController', 'AssetController',
        ];
        foreach ($implemented as $controller) {
            if (str_starts_with($action, 'App\\Http\\Controllers\\'.$controller.'@')) {
                return;
            }
        }
        $safe = ['OrganizationController@show', 'OrganizationController@roles', 'OrganizationController@createRole',
            'OrganizationController@updateRole', 'OrganizationController@deleteRole', 'OrganizationController@members',
            'OrganizationController@addMember', 'OrganizationController@updateMember', 'OrganizationController@removeMember',
            'CatalogController@index', 'CatalogController@history'];
        abort_unless(in_array(str_replace('App\\Http\\Controllers\\', '', $action), $safe, true), 403);
    }

    private static function locationDimensions(Builder $query, array $scope, string $alias): void
    {
        foreach (['area_ids' => 'area_scope_id', 'pop_ids' => 'pop_scope_id'] as $key => $column) {
            if ($scope[$key] !== []) {
                $query->whereIn($alias.'.'.$column, $scope[$key]);
            }
        }
    }

    private static function hasRestrictions(array $scope): bool
    {
        foreach (self::DIMENSIONS as $dimension) {
            if ($scope[$dimension] !== []) {
                return true;
            }
        }

        return false;
    }
}
