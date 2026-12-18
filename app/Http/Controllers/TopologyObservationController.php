<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\TopologyEvidence;
use App\Domain\Network\TopologyGraph;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

final class TopologyObservationController
{
    public function store(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = $this->input($request);
        [$data, $created] = DB::transaction(function () use ($request, $organization, $topology, $input): array {
            $row = $this->lockedTopology($organization, $topology, true);
            abort_unless($row->archived_at === null && (int) $row->version === $input['expected_version'], 409, 'Topology version changed or is archived. Reload before recording evidence.');
            $document = json_decode($row->document, true, 64, JSON_THROW_ON_ERROR);
            $graph = TopologyGraph::traversal($document);
            if (! isset($graph['nodes'][$input['component_id']])) {
                $this->invalid('component_id', 'Select a component in this topology revision.');
            }
            $this->measurementPoint($input, $graph);
            $hash = hash('sha256', json_encode([$request->user()->id, $input], JSON_THROW_ON_ERROR));
            $context = $this->serviceContext($organization, $topology);
            $minimum = $this->revisionTime($row);
            $asOf = CarbonImmutable::now('UTC');
            $old = DB::table('network_topology_observations')->where('organization_id', $organization)
                ->where('topology_id', $topology)->where('request_id', $input['request_id'])->first();
            if ($old) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'Request ID already belongs to another field report.');

                return [$this->present($old, $graph, $context, $asOf, $minimum), false];
            }
            $observed = CarbonImmutable::parse($input['observed_at']);
            if ($observed->greaterThan($asOf) || $observed->lessThan(CarbonImmutable::parse($minimum))) {
                $this->invalid('observed_at', 'Observation must be at or after this revision and not in the future.');
            }
            foreach ($context as $terminal => $service) {
                if (in_array($input['component_id'], $graph['paths'][$terminal], true) && $observed->lessThan(CarbonImmutable::parse($service['since']))) {
                    $this->invalid('observed_at', 'Observation predates a current downstream service assignment or confirmed identity.');
                }
            }
            $id = (string) Str::uuid();
            DB::table('network_topology_observations')->insert([
                'id' => $id, 'organization_id' => $organization, 'topology_id' => $topology, 'version' => $row->version,
                'component_id' => $input['component_id'], 'request_id' => $input['request_id'], 'request_hash' => $hash,
                'actor_id' => $request->user()->id, 'kind' => $input['kind'], 'status' => $input['status'] ?? null,
                'measurement' => isset($input['measurement']) ? json_encode($input['measurement'], JSON_THROW_ON_ERROR) : null,
                'note' => $input['note'], 'service_context' => json_encode((object) $context, JSON_THROW_ON_ERROR),
                'observed_at' => $observed->format('Y-m-d H:i:s.uP'), 'recorded_at' => $asOf->format('Y-m-d H:i:s.uP'),
            ]);
            Audit::record('network.topology.observation_recorded', $request->user()->id, $organization, $id, [
                'topology_id' => $topology, 'version' => (int) $row->version, 'component_id' => $input['component_id'],
                'kind' => $input['kind'], 'source' => 'manual_field_report',
            ]);

            return [$this->present($this->observations($row)->where('id', $id)->first(), $graph, $context, $asOf, $minimum), true];
        }, 3);
        unset($data['_eligible_services']);

        return response()->json(['data' => $data], $created ? 201 : 200);
    }

    public function index(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization);
        $this->readInput($request, ['cursor']);
        $cursor = $request->query('cursor');
        if ($request->query->has('cursor') && (! is_string($cursor) || strlen($cursor) > 4096 || $cursor === '')) {
            $this->invalid('cursor', 'Invalid observation cursor.');
        }
        $data = DB::transaction(function () use ($organization, $topology, $cursor): array {
            $row = $this->lockedTopology($organization, $topology);
            $asOf = CarbonImmutable::now('UTC');
            $highWater = (int) ($this->observations($row)->max('sequence') ?? 0);
            $after = null;
            if ($cursor !== null) {
                try {
                    $saved = json_decode(Crypt::decryptString($cursor), true, 16, JSON_THROW_ON_ERROR);
                    if (! is_array($saved) || ($saved['kind'] ?? null) !== 'topology-observations-v1'
                        || ($saved['organization'] ?? null) !== $organization || ($saved['topology'] ?? null) !== $topology
                        || ($saved['version'] ?? null) !== (int) $row->version || ! is_int($saved['high_water'] ?? null)
                        || $saved['high_water'] < 0 || ! is_array($saved['after'] ?? null) || count($saved['after']) !== 3) {
                        throw new InvalidArgumentException('Cursor scope changed.');
                    }
                    $asOf = CarbonImmutable::parse($this->timestamp($saved['as_of'] ?? null));
                    if ($asOf->greaterThan(CarbonImmutable::now('UTC'))) {
                        throw new InvalidArgumentException('Future cursor.');
                    }
                    $after = [$this->timestamp($saved['after'][0]), $this->timestamp($saved['after'][1]), TopologyGraph::uuid($saved['after'][2], 'cursor')];
                    $highWater = $saved['high_water'];
                } catch (Throwable) {
                    $this->invalid('cursor', 'Invalid cursor or topology revision changed. Reload field reports.');
                }
            }
            $query = $this->observations($row)->where('sequence', '<=', $highWater)->where('recorded_at', '<=', $asOf->format('Y-m-d H:i:s.uP'));
            if ($after !== null) {
                $query->whereRaw('(observed_at, recorded_at, id) < (CAST(? AS timestamptz), CAST(? AS timestamptz), CAST(? AS uuid))', $after);
            }
            $rows = $query->orderByDesc('observed_at')->orderByDesc('recorded_at')->orderByDesc('id')->limit(51)->get();
            $more = $rows->count() > 50;
            $rows = $rows->take(50);
            $graph = TopologyGraph::traversal(json_decode($row->document, true, 64, JSON_THROW_ON_ERROR));
            $context = $this->serviceContext($organization, $topology);
            $minimum = $this->revisionTime($row);
            $items = $rows->map(function (object $event) use ($graph, $context, $asOf, $minimum): array {
                $data = $this->present($event, $graph, $context, $asOf, $minimum);
                unset($data['_eligible_services']);

                return $data;
            })->values()->all();
            $next = null;
            if ($more) {
                $last = $rows->last();
                $next = Crypt::encryptString(json_encode([
                    'kind' => 'topology-observations-v1', 'organization' => $organization, 'topology' => $topology,
                    'version' => (int) $row->version, 'as_of' => $asOf->toISOString(), 'high_water' => $highWater,
                    'after' => [CarbonImmutable::parse($last->observed_at)->toISOString(), CarbonImmutable::parse($last->recorded_at)->toISOString(), $last->id],
                ], JSON_THROW_ON_ERROR));
            }

            return ['topology_id' => $topology, 'version' => (int) $row->version, 'as_of' => $asOf->toISOString(),
                'freshness_seconds' => TopologyEvidence::FRESHNESS_SECONDS, 'items' => $items, 'next_cursor' => $next];
        }, 3);

        return response()->json(['data' => $data]);
    }

    public function correlation(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization);
        $this->readInput($request, []);
        $data = DB::transaction(function () use ($organization, $topology): array {
            $row = $this->lockedTopology($organization, $topology);
            $asOf = CarbonImmutable::now('UTC');
            $document = json_decode($row->document, true, 64, JSON_THROW_ON_ERROR);
            $graph = TopologyGraph::traversal($document);
            $context = $this->serviceContext($organization, $topology);
            $minimum = $this->revisionTime($row);
            $latest = $this->observations($row)->where('kind', 'status')
                ->selectRaw('DISTINCT ON (component_id) *')->orderBy('component_id')
                ->orderByDesc('observed_at')->orderByDesc('recorded_at')->orderByDesc('id')->get();
            $presented = $latest->map(fn (object $event): array => $this->present($event, $graph, $context, $asOf, $minimum))->all();

            return TopologyEvidence::correlate($topology, (int) $row->version, $document, $context, $presented, $asOf);
        }, 3);

        return response()->json(['data' => $data]);
    }

    private function authorize(Request $request, int $organization, bool $write = false): void
    {
        foreach (['network.read', 'subscriptions.read', 'telemetry.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        if ($write) {
            Access::requirePermission($request->user(), $organization, 'network.manage');
        }
    }

    private function lockedTopology(int $organization, string $topology, bool $write = false): object
    {
        // Same lock order as topology and binding mutations. Reads finish a coherent, scoped snapshot.
        $organizationQuery = DB::table('organizations')->where('id', $organization);
        ($write ? $organizationQuery->lockForUpdate() : $organizationQuery->sharedLock())->first();
        $query = DB::table('network_topologies')->where('organization_id', $organization)->where('id', $topology);
        $row = ($write ? $query->lockForUpdate() : $query->sharedLock())->first();
        abort_unless($row, 404);

        return $row;
    }

    private function observations(object $topology): Builder
    {
        return DB::table('network_topology_observations')->where('organization_id', $topology->organization_id)
            ->where('topology_id', $topology->id)->where('version', $topology->version);
    }

    private function revisionTime(object $topology): string
    {
        return (string) DB::table('network_topology_revisions')->where('organization_id', $topology->organization_id)
            ->where('topology_id', $topology->id)->where('version', $topology->version)->value('created_at');
    }

    /** Private identity fingerprints contain no raw ACS, PPP, serial or IP values. */
    private function serviceContext(int $organization, string $topology): array
    {
        $services = DB::table('network_topology_assignments as a')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'a.organization_id')->on('s.id', '=', 'a.subscription_id');
        })->where('a.organization_id', $organization)->where('a.topology_id', $topology)->orderBy('s.id')->sharedLock()
            ->get(['s.*', 'a.node_key', 'a.assigned_at', 'a.assigned_version']);
        // Bind/release operations hold the same organization lock. Keep a bounded
        // lifecycle marker even when currently unbound: null -> bound -> null
        // must not make evidence about the earlier identity applicable again.
        $bindings = DB::table('observed_network_bindings')->where('organization_id', $organization)
            ->whereIn('subscription_id', $services->pluck('id'))
            ->selectRaw('DISTINCT ON (subscription_id) *')->orderBy('subscription_id')
            ->orderByRaw('(released_at IS NULL) DESC')
            ->orderByRaw('GREATEST(created_at, COALESCE(released_at, created_at)) DESC')
            ->orderByDesc('created_at')->orderByDesc('id')->get()->keyBy('subscription_id');
        $context = [];
        foreach ($services as $service) {
            $binding = $bindings->get($service->id);
            $since = CarbonImmutable::parse($service->assigned_at);
            foreach ([$service->created_at, $service->updated_at, $service->activated_at, $binding?->created_at, $binding?->released_at] as $date) {
                if ($date !== null && CarbonImmutable::parse($date)->greaterThan($since)) {
                    $since = CarbonImmutable::parse($date);
                }
            }
            $signature = hash('sha256', json_encode([
                $service->id, $service->customer_id, $service->location_id, $service->status, $service->activated_at,
                $service->activation_intent_id, $service->created_at, $service->updated_at, $service->assigned_at, $service->assigned_version,
                $binding ? [$binding->id, $binding->created_at, $binding->released_at, $binding->nas_id, $binding->pppoe_username, $binding->serial, $binding->acs_device_id] : null,
            ], JSON_THROW_ON_ERROR));
            $context[$service->node_key] = [
                'subscription_id' => $service->id, 'active' => $service->status === 'active',
                'signature' => $signature, 'since' => $since->toISOString(),
            ];
        }

        return $context;
    }

    private function present(object $event, array $graph, array $current, CarbonImmutable $asOf, string $minimum): array
    {
        $saved = json_decode($event->service_context, true, 64, JSON_THROW_ON_ERROR);
        $eligible = [];
        $excluded = 0;
        $observed = CarbonImmutable::parse($event->observed_at);
        foreach ($current as $terminal => $service) {
            $same = isset($saved[$terminal]) && hash_equals($saved[$terminal]['signature'], $service['signature']);
            $attributed = $same && $observed->greaterThanOrEqualTo(CarbonImmutable::parse($service['since']));
            if ($attributed && $service['active']) {
                $eligible[] = $service['subscription_id'];
            } elseif (! $attributed && in_array($event->component_id, $graph['paths'][$terminal], true)) {
                $excluded++;
            }
        }
        $applicable = true;
        if (($graph['nodes'][$event->component_id]['kind'] ?? null) === 'terminal') {
            $before = $saved[$event->component_id]['signature'] ?? null;
            $after = $current[$event->component_id]['signature'] ?? null;
            $applicable = $before === $after;
        }

        return [
            'id' => $event->id, 'topology_id' => $event->topology_id, 'version' => (int) $event->version,
            'component_id' => $event->component_id, 'kind' => $event->kind, 'source' => 'manual_field_report',
            'status' => $applicable ? $event->status : null,
            'measurement' => $applicable && $event->measurement !== null ? json_decode($event->measurement, true, 16, JSON_THROW_ON_ERROR) : null,
            'observed_at' => CarbonImmutable::parse($event->observed_at)->toISOString(),
            'recorded_at' => CarbonImmutable::parse($event->recorded_at)->toISOString(), 'note' => $applicable ? $event->note : null,
            'freshness' => TopologyEvidence::freshness($event->observed_at, $event->recorded_at, $asOf, $minimum),
            'applicability' => $applicable ? 'current' : 'identity_changed', 'excluded_service_count' => $excluded,
            '_eligible_services' => $eligible,
        ];
    }

    private function input(Request $request): array
    {
        abort_if(strlen($request->getContent()) > 65536, 413);
        if (! $request->isJson() || $request->query->all() !== []) {
            $this->invalid('input', 'Send one JSON object without query parameters.');
        }
        try {
            $input = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->invalid('input', 'Malformed field report JSON.');
        }
        $kind = is_array($input) ? ($input['kind'] ?? null) : null;
        if (! in_array($kind, ['status', 'opm'], true)) {
            $this->invalid('kind', 'Choose a manual status or OPM measurement.');
        }
        $fields = ['request_id', 'expected_version', 'component_id', 'kind', 'observed_at', 'note', $kind === 'status' ? 'status' : 'measurement'];
        if (array_is_list($input) || array_diff($fields, array_keys($input)) || array_diff(array_keys($input), $fields)) {
            $this->invalid('input', 'Unexpected or missing field report fields.');
        }
        try {
            $id = TopologyGraph::uuid($input['request_id'], 'request_id');
            $component = TopologyGraph::identifier($input['component_id'], 'component_id');
        } catch (InvalidArgumentException $exception) {
            $this->invalid('input', $exception->getMessage());
        }
        if (! is_int($input['expected_version']) || $input['expected_version'] < 1 || $input['expected_version'] > 2147483647) {
            $this->invalid('expected_version', 'A positive integer topology version is required.');
        }
        $note = $input['note'];
        if (! is_string($note) || trim($note) === '' || mb_strlen($note) > 500 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $note)) {
            $this->invalid('note', 'Provide a field note of 1 to 500 characters.');
        }
        $normalized = [
            'request_id' => $id, 'expected_version' => $input['expected_version'], 'component_id' => $component,
            'kind' => $kind, 'observed_at' => $this->timestamp($input['observed_at']), 'note' => trim($note),
        ];
        if ($kind === 'status') {
            if (! in_array($input['status'], ['normal', 'fault', 'los', 'unknown'], true)) {
                $this->invalid('status', 'Choose normal, fault, los or unknown.');
            }
            $normalized['status'] = $input['status'];
        } else {
            $measurement = $input['measurement'];
            $keys = ['point', 'port', 'direction', 'wavelength_nm', 'received_dbm'];
            if (! is_array($measurement) || array_is_list($measurement) || array_diff($keys, array_keys($measurement))
                || array_diff(array_keys($measurement), $keys)
                || ! in_array($measurement['point'], ['input', 'output'], true)
                || ! in_array($measurement['direction'], ['downstream', 'upstream'], true)
                || ! is_int($measurement['wavelength_nm']) || $measurement['wavelength_nm'] < 400 || $measurement['wavelength_nm'] > 2000
                || (! is_float($measurement['received_dbm']) && ! is_int($measurement['received_dbm']))
                || ! is_finite((float) $measurement['received_dbm']) || $measurement['received_dbm'] < -100 || $measurement['received_dbm'] > 50) {
                $this->invalid('measurement', 'Provide a valid measurement point, direction, wavelength and numeric optical power.');
            }
            if ($measurement['point'] === 'input' && $measurement['port'] !== null) {
                $this->invalid('measurement.port', 'Input measurements have no output port.');
            }
            if ($measurement['point'] === 'output') {
                try {
                    $measurement['port'] = TopologyGraph::identifier($measurement['port'], 'measurement.port');
                } catch (InvalidArgumentException $exception) {
                    $this->invalid('measurement.port', $exception->getMessage());
                }
            }
            $normalized['measurement'] = array_intersect_key($measurement, array_flip($keys));
            $normalized['measurement']['received_dbm'] = (float) $measurement['received_dbm'];
            // Canonical key order gives identical requests identical hashes.
            $normalized['measurement'] = array_replace(array_fill_keys($keys, null), $normalized['measurement']);
        }

        return $normalized;
    }

    private function measurementPoint(array $input, array $graph): void
    {
        if ($input['kind'] !== 'opm') {
            return;
        }
        $measurement = $input['measurement'];
        $component = $input['component_id'];
        if (($measurement['point'] === 'input' && $graph['nodes'][$component]['kind'] === 'root')
            || ($measurement['point'] === 'output' && ! in_array($measurement['port'], $graph['ports'][$component], true))) {
            $this->invalid('measurement.point', 'Measurement point does not exist on this component.');
        }
    }

    private function timestamp(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value, $parts)
            || ! checkdate((int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0), (int) ($parts[1] ?? 0))) {
            $this->invalid('observed_at', 'Use an RFC3339 timestamp with an explicit timezone.');
        }

        return CarbonImmutable::parse($value)->utc()->toISOString();
    }

    private function readInput(Request $request, array $allowed): void
    {
        if ($request->getContent() !== '' || array_diff(array_keys($request->query->all()), $allowed)) {
            $this->invalid('input', 'Unsupported query parameters or nonempty request body.');
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
