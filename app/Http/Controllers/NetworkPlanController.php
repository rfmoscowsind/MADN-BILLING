<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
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
    ];

    public function index(Request $request, int $organization, string $resource): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        abort_unless(isset(self::TABLES[$resource]), 404);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => $this->table($organization, self::TABLES[$resource])
            ->orderByDesc('created_at')->orderBy('id')->paginate(50)]);
    }

    public function create(Request $request, int $organization, string $resource): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        abort_unless(in_array($resource, ['domains', 'nas', 'pools', 'mappings', 'exclusions'], true), 404);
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
            ]),
            'exclusions' => $request->validate([
                'pool_id' => ['required', 'uuid'],
                'network' => ['required', 'string', 'max:18', 'regex:/^[0-9.]+\/(?:[89]|[12][0-9]|3[012])$/D'],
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
        $row = DB::transaction(function () use ($request, $organization, $resource, $data): object {
            $this->lockOrganization($organization);
            if (in_array($resource, ['nas', 'pools'], true)) {
                abort_unless($this->table($organization, 'routing_domains')->where('id', $data['domain_id'])->exists(), 404);
            }
            if ($resource === 'pools') {
                abort_if($this->table($organization, 'ip_pools')->where('domain_id', $data['domain_id'])
                    ->whereRaw('network && CAST(? AS cidr)', [$data['network']])->exists(), 409);
            }
            if ($resource === 'exclusions') {
                $pool = $this->table($organization, 'ip_pools')->where('id', $data['pool_id'])->first();
                abort_unless($pool, 404);
                abort_unless($this->table($organization, 'ip_pools')->where('id', $pool->id)
                    ->whereRaw('CAST(? AS cidr) <<= network', [$data['network']])->exists(), 422);
                $data['domain_id'] = $pool->domain_id;
                abort_if($this->table($organization, 'network_intents')->where('domain_id', $pool->domain_id)
                    ->whereRaw('ip_address <<= CAST(? AS cidr)', [$data['network']])->exists(), 409);
                abort_if($this->table($organization, 'ip_exclusions')->where('domain_id', $pool->domain_id)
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
            'ip_address' => ['required', 'ipv4'],
            'pppoe_username' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._@-]*$/D'],
        ]);
        foreach (['nas_id', 'pool_id', 'mapping_id'] as $key) {
            $input[$key] = strtolower($input[$key]);
        }
        [$intent, $created] = DB::transaction(function () use ($request, $organization, $subscription, $input): array {
            $this->lockOrganization($organization);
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

            $terms = $this->table($organization, 'product_revisions')->where('product_id', $sub->product_id)
                ->where('revision', $sub->product_revision)->first();
            abort_unless($terms && $terms->access_type === 'pppoe', 409);
            $nas = $this->table($organization, 'nas_devices')->where('id', $input['nas_id'])->first();
            $pool = $this->table($organization, 'ip_pools')->where('id', $input['pool_id'])->first();
            $mapping = $this->table($organization, 'network_profile_mappings')->where('id', $input['mapping_id'])->first();
            abort_unless($nas && $pool && $mapping, 404);
            abort_unless($nas->domain_id === $pool->domain_id && $mapping->nas_id === $nas->id
                && $mapping->product_id === $sub->product_id && $mapping->product_revision === $sub->product_revision, 409);
            $usable = $this->table($organization, 'ip_pools')->where('id', $pool->id)
                ->whereRaw('CAST(? AS inet) <<= network AND host(CAST(? AS inet)) <> host(network(network)) AND host(CAST(? AS inet)) <> host(broadcast(network))',
                    [$input['ip_address'], $input['ip_address'], $input['ip_address']])->exists();
            abort_unless($usable, 422);
            abort_if($this->table($organization, 'ip_exclusions')->where('domain_id', $nas->domain_id)
                ->whereRaw('CAST(? AS inet) <<= network', [$input['ip_address']])->exists(), 409);

            abort_if($this->table($organization, 'observed_network_bindings')->whereNull('released_at')
                ->where(fn ($q) => $q->where('subscription_id', $sub->id)->orWhere('pppoe_username', $input['pppoe_username'])->orWhere(fn ($q) => $q->where('observed_ip', $input['ip_address'])->whereIn('nas_id', $this->table($organization, 'nas_devices')->where('domain_id', $nas->domain_id)->select('id'))))->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('network_intents')->insert([
                ...$input, 'id' => $id, 'organization_id' => $organization, 'subscription_id' => $sub->id,
                'domain_id' => $nas->domain_id, 'auth_authority' => $nas->auth_authority, 'created_at' => now(),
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
        Access::requirePermission($request->user(), $organization, 'network.read');

        return response()->json(['data' => $this->classify($organization, $this->observationInput($request))]);
    }

    public function batches(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => $this->table($organization, 'migration_batches')
            ->orderByDesc('created_at')->orderBy('id')->paginate(50)->through(fn ($row) => $this->batchData($row))]);
    }

    public function saveBatch(Request $request, int $organization): JsonResponse
    {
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
        $intents = $this->table($organization, 'network_intents')->whereIn('pppoe_username', $names)->get()->keyBy('pppoe_username');
        $reservations = $this->table($organization, 'network_intents')->whereIn('ip_address', array_column($observations, 'ip_address'))->get()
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
            $status = match (true) {
                $age < 0 || $age > 900 => 'stale',
                $namesCount[$observation['pppoe_username']] > 1 || $addressCounts[$addressKeys[$i]] > 1 => 'conflict',
                $known && ($known->nas_id !== $device->id || $known->ip_address !== $observation['ip_address']) => 'conflict',
                $reserved && (! $known || $reserved->id !== $known->id) => 'conflict',
                $excluded => 'conflict',
                $known !== null => 'candidate',
                default => 'unbound',
            };
            $rows[] = ['row' => $i, 'status' => $status, 'candidate_intent_id' => $status === 'candidate' ? $known->id : null];
        }

        return ['preview_only' => true, 'rows' => $rows];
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
