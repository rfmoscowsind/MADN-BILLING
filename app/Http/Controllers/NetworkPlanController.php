<?php

namespace App\Http\Controllers;

use App\Domain\Billing\TriPay;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\AddressMode;
use App\Domain\Network\NetworkScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class NetworkPlanController
{
    private const TABLES = [
        'domains' => 'routing_domains',
        'nas' => 'nas_devices',
        'pools' => 'ip_pools',
        'mappings' => 'network_profile_mappings',
        'intents' => 'network_intents',
        'outbox' => 'provisioning_outbox',
        'exclusions' => 'ip_exclusions',
        'ipv6-pools' => 'ipv6_pools',
        'ipv6-reservations' => 'ipv6_reservations',
    ];

    public function index(Request $request, int $organization, string $resource): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        abort_unless(isset(self::TABLES[$resource]), 404);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        $query = $this->table($organization, self::TABLES[$resource]);
        if (! MembershipScope::all($request->user(), $organization)) {
            $query = match ($resource) {
                'nas' => $query->whereIn('id', NetworkScope::nasIds($request->user(), $organization)),
                'mappings' => $query->whereIn('nas_id', NetworkScope::nasIds($request->user(), $organization)),
                'intents' => $query->whereIn('subscription_id', MembershipScope::subscriptionIds($request->user(), $organization)),
                'outbox' => $query->whereIn('intent_id', NetworkScope::intentIds($request->user(), $organization)),
                'domains' => $query->whereIn('id', NetworkScope::domainIds($request->user(), $organization)),
                'ipv6-reservations' => $query->whereIn('intent_id', NetworkScope::intentIds($request->user(), $organization)),
                default => $query->whereIn('domain_id', NetworkScope::domainIds($request->user(), $organization)),
            };
        }

        return response()->json(['data' => $query->orderByDesc('created_at')->orderBy('id')->paginate(50)]);
    }

    public function availability(Request $request, int $organization, string $pool): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');

        $data = DB::transaction(function () use ($request, $organization, $pool): array {
            $this->lockOrganization($organization);
            $row = $this->table($organization, 'ip_pools')->where('id', $pool)
                ->whereIn('domain_id', NetworkScope::domainIds($request->user(), $organization))->first();
            abort_unless($row, 404);
            [$first, $last] = AddressMode::usableRange($row->network);
            $capacity = $last - $first + 1;
            if ($row->allocation_mode !== 'fixed') {
                return ['capacity' => $capacity, 'known_used' => null, 'remaining' => null, 'next_ip' => null, 'inventory_only' => true];
            }

            $ranges = [];
            $add = function (string $network) use (&$ranges, $first, $last): void {
                [$ip, $prefix] = array_pad(explode('/', $network), 2, 32);
                $start = ip2long($ip);
                $end = $start + (1 << (32 - (int) $prefix)) - 1;
                $start = max($start, $first);
                $end = min($end, $last);
                if ($start <= $end) {
                    $ranges[] = [$start, $end];
                }
            };
            foreach ($this->table($organization, 'ip_exclusions')->where('domain_id', $row->domain_id)
                ->whereRaw('network && CAST(? AS cidr)', [$row->network])->pluck('network') as $network) {
                $add($network);
            }
            foreach ($this->table($organization, 'network_intents')->whereNull('released_at')->where('domain_id', $row->domain_id)
                ->whereRaw('ip_address <<= CAST(? AS cidr)', [$row->network])->pluck('ip_address') as $ip) {
                $add($ip);
            }
            foreach ($this->table($organization, 'observed_network_bindings')->whereNull('released_at')
                ->whereIn('nas_id', $this->table($organization, 'nas_devices')->where('domain_id', $row->domain_id)->select('id'))
                ->whereRaw('observed_ip <<= CAST(? AS cidr)', [$row->network])->pluck('observed_ip') as $ip) {
                $add($ip);
            }
            sort($ranges);
            $cursor = $first;
            $used = 0;
            $next = null;
            foreach ($ranges as [$start, $end]) {
                if ($end < $cursor) {
                    continue;
                }
                if ($start > $cursor && $next === null) {
                    $next = $cursor;
                }
                $used += $end - max($start, $cursor) + 1;
                $cursor = $end + 1;
            }
            if ($next === null && $cursor <= $last) {
                $next = $cursor;
            }

            return ['capacity' => $capacity, 'known_used' => $used, 'remaining' => $capacity - $used,
                'next_ip' => $next === null ? null : long2ip($next), 'inventory_only' => true];
        });

        return response()->json(['data' => $data]);
    }

    public function create(Request $request, int $organization, string $resource): JsonResponse
    {
        NetworkScope::requireAll($request->user(), $organization);
        $this->authorizeWrite($request, $organization);
        abort_unless(in_array($resource, ['domains', 'nas', 'pools', 'mappings', 'exclusions', 'ipv6-pools', 'ipv6-reservations'], true), 404);
        $data = match ($resource) {
            'domains' => $request->validate(['name' => ['required', 'string', 'max:100']]),
            'nas' => $request->validate([
                'name' => ['required', 'string', 'max:100'],
                'domain_id' => ['required', 'uuid'],
                'auth_authority' => ['required', Rule::in(['local', 'radius'])],
            ]),
            'pools' => $request->validate([
                'name' => ['required', 'string', 'max:100'],
                'domain_id' => ['required', 'uuid'],
                'network' => ['required', 'string', 'max:18', 'regex:/^[0-9.]+\/(?:[89]|[12][0-9]|30)$/D'],
                'allocation_mode' => ['sometimes', Rule::in(['fixed', 'dynamic_pppoe'])],
                'dynamic_nas_id' => ['nullable', 'uuid', 'required_if:allocation_mode,dynamic_pppoe'],
                'external_pool_name' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', 'required_if:allocation_mode,dynamic_pppoe'],
            ]),
            'exclusions' => $request->validate([
                'pool_id' => ['required', 'uuid'],
                'network' => ['required', 'string', 'max:18', 'regex:/^[0-9.]+\/(?:[89]|[12][0-9]|3[012])$/D'],
                'reason' => ['required', 'string', 'max:250'],
            ]),
            'ipv6-pools' => $request->validate([
                'name' => ['required', 'string', 'max:100'],
                'domain_id' => ['required', 'uuid'],
                'network' => ['required', 'string', 'max:43'],
                'delegation_length' => ['required', 'integer', 'min:48', 'max:64'],
            ]),
            'ipv6-reservations' => $request->validate([
                'pool_id' => ['required', 'uuid'],
                'network' => ['required', 'string', 'max:43'],
                'kind' => ['required', Rule::in(['delegated', 'excluded'])],
                'intent_id' => ['nullable', 'uuid', 'required_if:kind,delegated'],
                'reason' => ['required', 'string', 'max:250'],
            ]),
            'mappings' => $request->validate([
                'nas_id' => ['required', 'uuid'],
                'product_id' => ['required', 'uuid'],
                'product_revision' => ['required', 'integer', 'min:1', 'max:2147483647'],
                'local_profile' => ['required', 'string', 'max:100'],
                'radius_group' => ['required', 'string', 'max:100'],
            ]),
        };
        if (in_array($resource, ['pools', 'exclusions'], true)) {
            $data['network'] = $this->network($data['network']);
        }
        if (in_array($resource, ['ipv6-pools', 'ipv6-reservations'], true)) {
            $data['network'] = $this->ipv6Network($data['network'], $resource === 'ipv6-pools' ? 64 : 128);
            if ($resource === 'ipv6-pools') {
                $data['delegation_length'] = (int) $data['delegation_length'];
                abort_if($data['delegation_length'] < (int) explode('/', $data['network'])[1], 422);
            } else {
                $data['intent_id'] = isset($data['intent_id']) ? strtolower($data['intent_id']) : null;
                abort_unless(($data['kind'] === 'delegated') === ($data['intent_id'] !== null), 422);
            }
        }
        if ($resource === 'pools') {
            $data['allocation_mode'] ??= 'fixed';
            $data['dynamic_nas_id'] = isset($data['dynamic_nas_id']) ? strtolower($data['dynamic_nas_id']) : null;
            $data['external_pool_name'] ??= null;
            abort_if($data['allocation_mode'] === 'fixed' && ($data['dynamic_nas_id'] !== null || $data['external_pool_name'] !== null), 422);
        }
        $row = DB::transaction(function () use ($request, $organization, $resource, $data): object {
            $this->lockOrganization($organization);
            if (in_array($resource, ['nas', 'pools'], true)) {
                abort_unless($this->table($organization, 'routing_domains')->where('id', $data['domain_id'])->exists(), 404);
            }
            if ($resource === 'pools') {
                if ($data['allocation_mode'] === 'dynamic_pppoe') {
                    abort_unless($this->table($organization, 'nas_devices')->where('id', $data['dynamic_nas_id'])
                        ->where('domain_id', $data['domain_id'])->exists(), 409);
                    abort_if($this->table($organization, 'observed_network_bindings')->whereNull('released_at')
                        ->whereIn('nas_id', $this->table($organization, 'nas_devices')->where('domain_id', $data['domain_id'])->select('id'))
                        ->whereRaw('observed_ip <<= CAST(? AS cidr)', [$data['network']])->exists(), 409);
                }
                abort_if($this->table($organization, 'ip_pools')->where('domain_id', $data['domain_id'])
                    ->whereRaw('network && CAST(? AS cidr)', [$data['network']])->exists(), 409);
                if ($data['allocation_mode'] === 'fixed') {
                    [$first, $last] = AddressMode::usableRange($data['network']);
                    abort_if($this->table($organization, 'observed_network_bindings')->whereNull('released_at')
                        ->whereIn('nas_id', $this->table($organization, 'nas_devices')->where('domain_id', $data['domain_id'])->select('id'))
                        ->whereIn('observed_ip', [long2ip($first - 1), long2ip($last + 1)])->exists(), 409,
                        'Pool boundaries conflict with a recorded binding.');
                }
            }
            if ($resource === 'exclusions') {
                $pool = $this->table($organization, 'ip_pools')->where('id', $data['pool_id'])->first();
                abort_unless($pool, 404);
                abort_unless($pool->allocation_mode === 'fixed', 409, 'Dynamic pools must match the approved external range.');
                abort_unless($this->table($organization, 'ip_pools')->where('id', $pool->id)
                    ->whereRaw('CAST(? AS cidr) <<= network', [$data['network']])->exists(), 422);
                $data['domain_id'] = $pool->domain_id;
                abort_if($this->table($organization, 'network_intents')->whereNull('released_at')->where('domain_id', $pool->domain_id)
                    ->whereRaw('ip_address <<= CAST(? AS cidr)', [$data['network']])->exists(), 409);
                abort_if($this->table($organization, 'observed_network_bindings')->whereNull('released_at')
                    ->whereIn('nas_id', $this->table($organization, 'nas_devices')->where('domain_id', $pool->domain_id)->select('id'))
                    ->whereRaw('observed_ip <<= CAST(? AS cidr)', [$data['network']])->exists(), 409, 'Exclusion overlaps a recorded binding.');
                abort_if($this->table($organization, 'ip_exclusions')->where('domain_id', $pool->domain_id)
                    ->whereRaw('network && CAST(? AS cidr)', [$data['network']])->exists(), 409);
            }
            if ($resource === 'ipv6-pools') {
                abort_unless($this->table($organization, 'routing_domains')->where('id', $data['domain_id'])->exists(), 404);
                abort_if($this->table($organization, 'ipv6_pools')->where('domain_id', $data['domain_id'])
                    ->where(fn ($q) => $q->where('name', $data['name'])->orWhereRaw('network && CAST(? AS cidr)', [$data['network']]))->exists(), 409);
            }
            if ($resource === 'ipv6-reservations') {
                $pool = $this->table($organization, 'ipv6_pools')->where('id', $data['pool_id'])->first();
                abort_unless($pool, 404);
                abort_unless($this->table($organization, 'ipv6_pools')->where('id', $pool->id)
                    ->whereRaw('CAST(? AS cidr) <<= network', [$data['network']])->exists(), 422);
                $data['domain_id'] = $pool->domain_id;
                if ($data['kind'] === 'delegated') {
                    Access::requirePermission($request->user(), $organization, 'subscriptions.read');
                    abort_unless((int) explode('/', $data['network'])[1] === $pool->delegation_length, 422);
                    $intent = $this->table($organization, 'network_intents')->where('id', $data['intent_id'])->first();
                    abort_unless($intent, 404);
                    abort_unless($intent->domain_id === $pool->domain_id && $intent->released_at === null, 409);
                    abort_if($this->table($organization, 'subscriptions')->where('id', $intent->subscription_id)->whereIn('status', ['cancelled', 'terminating', 'terminated'])->exists(), 409);
                    abort_if($this->table($organization, 'ipv6_reservations')->where('intent_id', $intent->id)->exists(), 409);
                }
                abort_if($this->table($organization, 'ipv6_reservations')->whereNull('released_at')->where('domain_id', $pool->domain_id)
                    ->whereRaw('network && CAST(? AS cidr)', [$data['network']])->exists(), 409);
            }
            if ($resource === 'mappings') {
                abort_unless($this->table($organization, 'nas_devices')->where('id', $data['nas_id'])->exists(), 404);
                abort_unless($this->table($organization, 'product_revisions')->where('product_id', $data['product_id'])
                    ->where('revision', $data['product_revision'])->exists(), 404);
            }
            $id = (string) Str::uuid();
            DB::table(self::TABLES[$resource])->insert([
                ...$data, 'id' => $id, 'organization_id' => $organization, 'created_at' => now(),
            ]);
            Audit::record('network.'.$resource.'.created', $request->user()->id, $organization, $id);

            return $this->table($organization, self::TABLES[$resource])->where('id', $id)->first();
        });

        return response()->json(['data' => $row], 201);
    }

    public function prepare(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        Access::requirePermission($request->user(), $organization, 'subscriptions.read');
        $input = $request->validate([
            'nas_id' => ['required', 'uuid'],
            'pool_id' => ['required', 'uuid'],
            'mapping_id' => ['required', 'uuid'],
            'access_mode' => ['sometimes', Rule::in(['pppoe_fixed', 'pppoe_dynamic', 'ipoe_fixed', 'static_fixed'])],
            'ip_address' => ['nullable', 'ipv4'],
            'pppoe_username' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._@-]*$/D'],
            'mac_address' => ['nullable', 'string', 'regex:/^(?:[0-9a-fA-F]{2}:){5}[0-9a-fA-F]{2}$/D'],
            'circuit_id' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9:._\/-]*$/D'],
        ]);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        NetworkScope::requireNas($request->user(), $organization, $input['nas_id']);
        $input['access_mode'] ??= 'pppoe_fixed';
        foreach (['ip_address', 'pppoe_username', 'mac_address', 'circuit_id'] as $key) {
            $input[$key] ??= null;
        }
        $dynamic = $input['access_mode'] === 'pppoe_dynamic';
        $ipoe = in_array($input['access_mode'], ['ipoe_fixed', 'static_fixed'], true);
        abort_unless(($dynamic ? $input['ip_address'] === null : $input['ip_address'] !== null)
            && ($ipoe ? $input['pppoe_username'] === null && $input['mac_address'] !== null && $input['circuit_id'] !== null
                : $input['pppoe_username'] !== null && $input['mac_address'] === null && $input['circuit_id'] === null), 422);
        if ($ipoe) {
            $input['mac_address'] = strtolower($input['mac_address']);
            abort_if((hexdec(substr($input['mac_address'], 0, 2)) & 1) !== 0 || $input['mac_address'] === '00:00:00:00:00:00', 422);
        }
        foreach (['nas_id', 'pool_id', 'mapping_id'] as $key) {
            $input[$key] = strtolower($input[$key]);
        }
        [$intent, $created] = DB::transaction(function () use ($request, $organization, $subscription, $input): array {
            $this->lockOrganization($organization);
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            NetworkScope::requireNas($request->user(), $organization, $input['nas_id']);
            $sub = $this->table($organization, 'subscriptions')->where('id', $subscription)->lockForUpdate()->first();
            abort_unless($sub, 404);
            $existing = $this->table($organization, 'network_intents')->where('subscription_id', $sub->id)->first();
            if ($existing) {
                foreach ($input as $key => $value) {
                    abort_unless($existing->{$key} === $value, 409);
                }

                return [$existing, false];
            }

            $order = $this->table($organization, 'installation_orders')->where('subscription_id', $sub->id)->lockForUpdate()->first();
            abort_unless($sub->status === 'pending_installation' && $sub->activated_at === null
                && $order && $order->status === 'ready_for_provisioning', 409);
            if ($order->installation_timing === 'before_install') {
                $paid = DB::table('invoices as i')->join('payment_allocations as a', function ($join): void {
                    $join->on('a.organization_id', '=', 'i.organization_id')->on('a.invoice_id', '=', 'i.id');
                })->where('i.organization_id', $organization)->where('i.subscription_id', $sub->id)
                    ->where('i.kind', 'installation')->whereNotNull('i.paid_at')
                    ->where('i.amount_idr', $order->installation_fee_idr)->whereColumn('a.amount_idr', 'i.amount_idr')->exists();
                abort_unless($paid, 409);
            }
            abort_if(TriPay::disputed($organization, $sub->id), 409, 'Provider payment reversal under review.');

            $terms = $this->table($organization, 'product_revisions')->where('product_id', $sub->product_id)
                ->where('revision', $sub->product_revision)->first();
            $dynamic = $input['access_mode'] === 'pppoe_dynamic';
            $ipoe = in_array($input['access_mode'], ['ipoe_fixed', 'static_fixed'], true);
            abort_unless($terms && $terms->access_type === ($input['access_mode'] === 'static_fixed' ? 'static' : ($ipoe ? 'ipoe' : 'pppoe')), 409);
            $nas = $this->table($organization, 'nas_devices')->where('id', $input['nas_id'])->first();
            $pool = $this->table($organization, 'ip_pools')->where('id', $input['pool_id'])->first();
            $mapping = $this->table($organization, 'network_profile_mappings')->where('id', $input['mapping_id'])->first();
            abort_unless($nas && $pool && $mapping, 404);
            abort_if($ipoe && $nas->auth_authority !== 'local', 409, 'Circuit access requires a verified local authority adapter.');
            abort_unless($nas->domain_id === $pool->domain_id && $mapping->nas_id === $nas->id
                && $mapping->product_id === $sub->product_id && $mapping->product_revision === $sub->product_revision, 409);
            abort_unless($dynamic ? $pool->allocation_mode === 'dynamic_pppoe' && $pool->dynamic_nas_id === $nas->id
                : $pool->allocation_mode === 'fixed', 409);
            if (! $dynamic) {
                abort_unless(AddressMode::contains($pool->network, $input['ip_address']), 422);
                abort_if($this->table($organization, 'ip_exclusions')->where('domain_id', $nas->domain_id)
                    ->whereRaw('CAST(? AS inet) <<= network', [$input['ip_address']])->exists(), 409);
            }
            $observed = $this->table($organization, 'observed_network_bindings')->whereNull('released_at');
            abort_if((clone $observed)->where('subscription_id', $sub->id)->exists(), 409);
            if ($input['pppoe_username'] !== null) {
                abort_if((clone $observed)->where('pppoe_username', $input['pppoe_username'])->exists(), 409);
            }
            $observed->whereIn('nas_id', $this->table($organization, 'nas_devices')->where('domain_id', $nas->domain_id)->select('id'));
            abort_if($dynamic ? $observed->whereRaw('observed_ip <<= CAST(? AS cidr)', [$pool->network])
                ->whereNotExists(function ($query) use ($pool): void {
                    $query->selectRaw('1')->from('network_intents as i')->whereColumn('i.organization_id', 'observed_network_bindings.organization_id')
                        ->whereColumn('i.subscription_id', 'observed_network_bindings.subscription_id')->whereColumn('i.pppoe_username', 'observed_network_bindings.pppoe_username')
                        ->whereColumn('i.nas_id', 'observed_network_bindings.nas_id')->where('i.pool_id', $pool->id)->where('i.access_mode', 'pppoe_dynamic')->where('observed_network_bindings.pppoe_source', 'nas');
                })->exists() : $observed->where('observed_ip', $input['ip_address'])->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('network_intents')->insert([
                ...$input, 'id' => $id, 'organization_id' => $organization, 'subscription_id' => $sub->id,
                'domain_id' => $nas->domain_id, 'auth_authority' => $nas->auth_authority, 'created_at' => now(),
                'dynamic_pool' => $dynamic ? $pool->external_pool_name : null, 'dynamic_network' => $dynamic ? $pool->network : null,
            ]);
            foreach (['mikrotik_local', 'radius'] as $target) {
                DB::table('provisioning_outbox')->insert([
                    'id' => (string) Str::uuid(), 'organization_id' => $organization, 'intent_id' => $id,
                    'version' => 1, 'target' => $target, 'created_at' => now(),
                ]);
            }
            Audit::record('network.intent_prepared', $request->user()->id, $organization, $id, ['mode' => 'plan_only']);

            return [$this->table($organization, 'network_intents')->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $intent], $created ? 201 : 200);
    }

    public function migrationPreview(Request $request, int $organization): JsonResponse
    {
        NetworkScope::requireAll($request->user(), $organization);
        Access::requirePermission($request->user(), $organization, 'network.read');

        return response()->json(['data' => $this->classify($organization, $this->observationInput($request))]);
    }

    public function batches(Request $request, int $organization): JsonResponse
    {
        NetworkScope::requireAll($request->user(), $organization);
        Access::requirePermission($request->user(), $organization, 'network.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => $this->table($organization, 'migration_batches')
            ->orderByDesc('created_at')->orderBy('id')->paginate(50)->through(fn ($row) => $this->batchData($row))]);
    }

    public function saveBatch(Request $request, int $organization): JsonResponse
    {
        NetworkScope::requireAll($request->user(), $organization);
        $this->authorizeWrite($request, $organization);
        $meta = $request->validate([
            'request_id' => ['required', 'uuid'],
            'source' => ['required', 'string', 'max:120'],
        ]);
        $observations = $this->observationInput($request);
        $key = strtolower($meta['request_id']);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $meta, $observations, $key): array {
            $this->lockOrganization($organization);
            $batches = $this->table($organization, 'migration_batches');
            $old = (clone $batches)->where('request_id', $key)->first();
            if ($old) {
                abort_unless($old->source === $meta['source']
                    && json_decode($old->observations, true, 512, JSON_THROW_ON_ERROR) == $observations, 409);

                return [$old, false];
            }
            $preview = $this->classify($organization, $observations);
            $id = (string) Str::uuid();
            DB::table('migration_batches')->insert([
                'id' => $id, 'organization_id' => $organization, 'request_id' => $key, 'source' => $meta['source'],
                'observations' => json_encode($observations, JSON_THROW_ON_ERROR),
                'preview' => json_encode($preview, JSON_THROW_ON_ERROR),
                'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            Audit::record('migration.snapshot_saved', $request->user()->id, $organization, $id, ['rows' => count($observations)]);

            return [(clone $batches)->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $this->batchData($row)], $created ? 201 : 200);
    }

    public function reviewBatch(Request $request, int $organization, string $batch): JsonResponse
    {
        NetworkScope::requireAll($request->user(), $organization);
        $this->authorizeWrite($request, $organization);
        Access::requirePermission($request->user(), $organization, 'network.review');
        $input = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $row = DB::transaction(function () use ($request, $organization, $batch, $input): object {
            $this->lockOrganization($organization);
            $query = $this->table($organization, 'migration_batches')->where('id', $batch);
            $row = $query->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->reviewed_at !== null) {
                abort_unless($row->review_note === $input['note'], 409);

                return $row;
            }
            $observations = json_decode($row->observations, true, 512, JSON_THROW_ON_ERROR);
            $current = $this->classify($organization, $observations);
            abort_unless($current == json_decode($row->preview, true, 512, JSON_THROW_ON_ERROR), 409);
            abort_if(collect($current['rows'])->contains(fn ($row) => $row['status'] === 'stale'), 409);
            $query->update(['reviewed_by' => $request->user()->id, 'review_note' => $input['note'], 'reviewed_at' => now()]);
            Audit::record('migration.snapshot_reviewed', $request->user()->id, $organization, $batch, ['binding' => false]);

            return $this->table($organization, 'migration_batches')->where('id', $batch)->first();
        });

        return response()->json(['data' => $this->batchData($row)]);
    }

    private function batchData(object $row): object
    {
        $row->observations = json_decode($row->observations, true, 512, JSON_THROW_ON_ERROR);
        $row->preview = json_decode($row->preview, true, 512, JSON_THROW_ON_ERROR);

        return $row;
    }

    private function observationInput(Request $request): array
    {
        $input = $request->validate([
            'observations' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'observations.*' => ['required', 'array:nas_id,pppoe_username,ip_address,observed_at'],
            'observations.*.nas_id' => ['required', 'uuid'],
            'observations.*.pppoe_username' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._@-]*$/D'],
            'observations.*.ip_address' => ['required', 'ipv4'],
            'observations.*.observed_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
        ]);

        return $input['observations'];
    }

    private function classify(int $organization, array $observations): array
    {
        $nasIds = array_map('strtolower', array_column($observations, 'nas_id'));
        $nas = $this->table($organization, 'nas_devices')->whereIn('id', $nasIds)->get()->keyBy('id');
        abort_unless($nas->count() === count(array_unique($nasIds)), 404);
        $names = array_column($observations, 'pppoe_username');
        $intents = $this->table($organization, 'network_intents')->whereNull('released_at')->whereIn('pppoe_username', $names)->get()->keyBy('pppoe_username');
        $dynamicPools = $this->table($organization, 'ip_pools')->where('allocation_mode', 'dynamic_pppoe')->whereIn('domain_id', $nas->pluck('domain_id')->unique())->get()->groupBy('domain_id');
        $reservations = $this->table($organization, 'network_intents')->whereNull('released_at')->whereIn('ip_address', array_column($observations, 'ip_address'))->get()
            ->keyBy(fn ($intent) => $intent->domain_id.':'.$intent->ip_address);
        $namesCount = array_count_values($names);
        $addressKeys = [];
        foreach ($observations as $i => $observation) {
            $addressKeys[] = $nas[$nasIds[$i]]->domain_id.':'.$observation['ip_address'];
        }
        $addressCounts = array_count_values($addressKeys);
        $exclusions = $this->table($organization, 'ip_exclusions')->whereIn('domain_id', $nas->pluck('domain_id')->unique())
            ->get(['domain_id', 'network'])->groupBy('domain_id');
        $rows = [];
        $now = now();
        foreach ($observations as $i => $observation) {
            $device = $nas[$nasIds[$i]];
            $known = $intents->get($observation['pppoe_username']);
            $reserved = $reservations->get($device->domain_id.':'.$observation['ip_address']);
            $age = $now->timestamp - strtotime($observation['observed_at']);
            $excluded = $exclusions->get($device->domain_id, collect())->contains(function ($range) use ($observation): bool {
                [$base, $prefix] = explode('/', $range->network);
                $mask = (0xFFFFFFFF << (32 - (int) $prefix)) & 0xFFFFFFFF;

                return (ip2long($observation['ip_address']) & $mask) === ip2long($base);
            });
            $dynamicPool = $dynamicPools->get($device->domain_id, collect())->first(fn ($pool) => AddressMode::contains($pool->network, $observation['ip_address']));
            $status = match (true) {
                $age < 0 || $age > 900 => 'stale',
                $namesCount[$observation['pppoe_username']] > 1 || $addressCounts[$addressKeys[$i]] > 1 => 'conflict',
                $known && ($known->nas_id !== $device->id || ! AddressMode::matches($known, $observation['ip_address'])) => 'conflict',
                $dynamicPool && (! $known || $known->pool_id !== $dynamicPool->id) => 'conflict',
                $reserved && (! $known || $reserved->id !== $known->id) => 'conflict',
                $excluded => 'conflict',
                $known !== null => 'candidate',
                default => 'unbound',
            };
            $rows[] = ['row' => $i, 'status' => $status, 'candidate_intent_id' => $status === 'candidate' ? $known->id : null];
        }

        return ['preview_only' => true, 'rows' => $rows];
    }

    private function ipv6Network(string $network, int $maxPrefix): string
    {
        abort_unless(preg_match('/^([0-9a-fA-F:]+)\/([0-9]{1,3})$/D', $network, $match), 422);
        $length = (int) $match[2];
        abort_unless($length >= 32 && $length <= $maxPrefix && filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6), 422);
        $packed = inet_pton($match[1]);
        // Only global-unicast and ULA prefixes. Never multicast, link-local or mapped IPv4.
        $first = ord($packed[0]);
        abort_unless(($first & 0xE0) === 0x20 || ($first & 0xFE) === 0xFC, 422);
        for ($i = 0; $i < 16; $i++) {
            $bits = max(0, min(8, $length - 8 * $i));
            $hostMask = (1 << (8 - $bits)) - 1;
            abort_if((ord($packed[$i]) & $hostMask) !== 0, 422);
        }

        return inet_ntop($packed).'/'.$length;
    }

    private function network(string $network): string
    {
        [$ip, $prefix] = explode('/', $network);
        abort_unless(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4), 422);
        $length = (int) $prefix;
        $base = ip2long($ip);
        $mask = (0xFFFFFFFF << (32 - $length)) & 0xFFFFFFFF;
        abort_unless(($base & $mask) === $base, 422);

        return long2ip($base).'/'.$length;
    }

    private function table(int $organization, string $table): Builder
    {
        return DB::table($table)->where('organization_id', $organization);
    }

    private function lockOrganization(int $organization): void
    {
        DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
    }

    private function authorizeWrite(Request $request, int $organization): void
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        Access::requirePermission($request->user(), $organization, 'network.manage');
    }
}
