<?php

namespace App\Http\Controllers;

use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\NocClient;
use App\Domain\Network\TopologyTelemetry;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class TopologyTelemetryController
{
    public function __construct(private NocClient $client) {}

    public function show(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization);
        if ($request->getContent() !== '' || array_diff(array_keys($request->query->all()), ['source'])) {
            throw ValidationException::withMessages(['query' => 'Send only the telemetry source without a request body.']);
        }
        $input = $request->validate(['source' => ['required', 'string', 'in:radius,routeros']]);
        $before = DB::transaction(fn (): array => $this->snapshot($request, $organization, $topology));
        $asOf = CarbonImmutable::now('UTC');
        $bindings = [];
        foreach ($before['services'] as $service) {
            if ($service['active'] && $service['binding'] !== null && $service['binding']->released_at === null) {
                $binding = $service['binding'];
                $bindings[] = [
                    'ref' => $binding->id, 'nas_id' => $binding->nas_id, 'username' => $binding->pppoe_username,
                    'ownership_start' => CarbonImmutable::parse($binding->created_at)->utc()->toISOString(),
                    'evidence_start' => $service['since'],
                ];
            }
        }
        // One bounded private process for the whole graph. Core locks never span telemetry I/O.
        $result = ['as_of' => $asOf->toISOString(), 'polls' => [], 'items' => []];
        if ($bindings !== []) {
            try {
                $result = $this->client->query([
                    'operation' => 'topology', 'organization_id' => $organization, 'source' => $input['source'],
                    'as_of' => $asOf->toISOString(), 'bindings' => $bindings,
                ]);
            } catch (RuntimeException) {
                abort(503);
            }
        }

        $data = DB::transaction(function () use ($request, $organization, $topology, $before, $asOf, $result, $input, $bindings): array {
            $after = $this->snapshot($request, $organization, $topology);
            abort_unless(hash_equals($before['signature'], $after['signature']), 409, 'Topology or service identity changed. Reload the saved topology.');
            $byBinding = array_column($result['items'], null, 'ref');
            $services = [];
            $active = [];
            foreach ($after['services'] as $terminal => $service) {
                $binding = $service['binding'];
                $current = $binding !== null && $binding->released_at === null;
                $applicability = ! $service['active'] ? 'inactive' : ($current ? 'current' : 'unbound');
                if ($service['active']) {
                    $active[(string) $terminal] = $service['subscription_id'];
                }
                $evidence = $applicability === 'current' ? ($byBinding[$binding->id] ?? null) : null;
                abort_if($applicability === 'current' && $evidence === null, 503);
                $evidence ??= [
                    'signal' => 'unknown', 'quality' => 'unknown',
                    'reason' => $applicability === 'inactive' ? 'inactive_service' : 'unbound_service',
                    'freshness' => 'missing', 'observed_at' => null, 'received_at' => null,
                    'evidence_id' => null, 'terminate_cause' => null,
                ];
                unset($evidence['ref']);
                foreach (['observed_at', 'received_at'] as $field) {
                    if ($evidence[$field] !== null) {
                        $evidence[$field] = CarbonImmutable::parse($evidence[$field])->utc()->toISOString();
                    }
                }
                $services[] = [
                    'component_id' => (string) $terminal, 'subscription_id' => $service['subscription_id'],
                    'binding_id' => $current ? $binding->id : null, 'nas_id' => $current ? $binding->nas_id : null,
                    'applicability' => $applicability, ...$evidence,
                ];
            }
            $polls = $result['polls'];
            foreach ($polls as &$poll) {
                foreach (['observed_at', 'received_at'] as $field) {
                    if ($poll[$field] !== null) {
                        $poll[$field] = CarbonImmutable::parse($poll[$field])->utc()->toISOString();
                    }
                }
            }
            unset($poll);

            return TopologyTelemetry::correlate(
                $topology, $after['version'], $after['document'], $active, $services, $polls,
                $input['source'], $asOf, count($bindings),
            );
        });

        return response()->json(['data' => $data]);
    }

    private function authorize(Request $request, int $organization): void
    {
        $user = $request->user()->fresh();
        abort_unless($user, 401);
        foreach (['network.read', 'subscriptions.read', 'telemetry.read'] as $permission) {
            Access::requirePermission($user, $organization, $permission);
        }
    }

    /** The signature and raw confirmed identity remain private to this one read. */
    private function snapshot(Request $request, int $organization, string $topology): array
    {
        DB::table('organizations')->where('id', $organization)->sharedLock()->first();
        $this->authorize($request, $organization);
        $row = DB::table('network_topologies')->where('organization_id', $organization)
            ->where('id', $topology)->sharedLock()->first();
        abort_unless($row, 404);
        abort_if($row->archived_at !== null, 409, 'Archived topology cannot supply current telemetry correlation.');
        $revision = DB::table('network_topology_revisions')->where('organization_id', $organization)
            ->where('topology_id', $topology)->where('version', $row->version)->value('created_at');
        abort_unless($revision !== null, 503);
        $rows = DB::table('network_topology_assignments as a')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'a.organization_id')->on('s.id', '=', 'a.subscription_id');
        })->where('a.organization_id', $organization)->where('a.topology_id', $topology)
            ->orderBy('s.id')->sharedLock()->limit(257)->get([
                's.id', 's.customer_id', 's.location_id', 's.status', 's.created_at', 's.updated_at',
                's.activated_at', 's.activation_intent_id', 'a.node_key', 'a.assigned_at', 'a.assigned_version',
            ]);
        abort_if($rows->count() > 256, 503);
        // Retain the last released marker so an unbound -> bound -> unbound race
        // also changes the snapshot. Reverification timestamps are not identity.
        $bindings = DB::table('observed_network_bindings')->where('organization_id', $organization)
            ->whereIn('subscription_id', $rows->pluck('id'))
            ->selectRaw('DISTINCT ON (subscription_id) *')->orderBy('subscription_id')
            ->orderByRaw('(released_at IS NULL) DESC')
            ->orderByRaw('GREATEST(created_at, COALESCE(released_at, created_at)) DESC')
            ->orderByDesc('created_at')->orderByDesc('id')->get()->keyBy('subscription_id');
        $nas = DB::table('nas_devices')->where('organization_id', $organization)
            ->whereIn('id', $bindings->pluck('nas_id')->unique())->pluck('id')->all();
        $services = [];
        $identity = [];
        foreach ($rows as $service) {
            $binding = $bindings->get($service->id);
            abort_if($binding !== null && ! in_array($binding->nas_id, $nas, true), 503);
            $since = CarbonImmutable::parse($revision)->utc();
            foreach ([$service->assigned_at, $service->created_at, $service->updated_at, $service->activated_at, $binding?->created_at, $binding?->released_at] as $date) {
                if ($date !== null) {
                    $since = $since->max(CarbonImmutable::parse($date)->utc());
                }
            }
            $identity[] = [
                (array) $service,
                $binding ? [$binding->id, $binding->nas_id, $binding->pppoe_username, $binding->serial,
                    $binding->acs_device_id, $binding->created_at, $binding->released_at] : null,
            ];
            $services[(string) $service->node_key] = [
                'subscription_id' => $service->id, 'active' => $service->status === 'active',
                'since' => $since->toISOString(), 'binding' => $binding,
            ];
        }
        ksort($services, SORT_STRING);

        return [
            'version' => (int) $row->version, 'document' => json_decode($row->document, true, 64, JSON_THROW_ON_ERROR),
            'services' => $services,
            'signature' => hash('sha256', json_encode([$row->id, $row->version, $row->archived_at, $revision, $identity], JSON_THROW_ON_ERROR)),
        ];
    }
}
