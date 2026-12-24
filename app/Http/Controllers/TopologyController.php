<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\TopologyGraph;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

final class TopologyController
{
    private const ELIGIBLE_STATES = ['pending_installation', 'active', 'cuti'];

    public function index(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization);
        $this->readInput($request, ['page', 'state']);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'state' => ['sometimes', 'in:active,archived']]);
        $query = $this->topologies($organization);
        $request->query('state', 'active') === 'archived' ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        $page = $query->orderByDesc('updated_at')->orderBy('id')->paginate(50, ['id', 'version', 'name', 'olt_ref', 'pon_ref', 'archived_at', 'created_at', 'updated_at']);
        $page->setCollection($page->getCollection()->map(fn (object $row): array => $this->summary($row)));

        return response()->json(['data' => $page]);
    }

    public function show(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization);
        $this->readInput($request, []);
        $row = $this->topologies($organization)->where('id', $topology)->first();
        abort_unless($row, 404);

        return response()->json(['data' => $this->detail($row)]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = $this->mutation($request, ['request_id', 'reason', 'document']);
        try {
            $requestId = TopologyGraph::uuid($input['request_id'], 'request_id');
            $document = $this->document($input['document']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['document' => $exception->getMessage()]);
        }
        $reason = $this->reason($input['reason']);
        $hash = hash('sha256', json_encode([$request->user()->id, $document, $reason], JSON_THROW_ON_ERROR));
        [$row, $created] = DB::transaction(function () use ($request, $organization, $requestId, $document, $reason, $hash): array {
            $this->lockOrganization($organization);
            $old = $this->topologies($organization)->where('request_id', $requestId)->first();
            if ($old) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'Request ID already belongs to another topology request.');

                return [$old, false];
            }
            $this->availableReferences($organization, $document);
            $this->validateAssignments($organization, $document, [], null);
            $id = (string) Str::uuid();
            $at = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP');
            DB::table('network_topologies')->insert([
                'id' => $id, 'organization_id' => $organization, 'request_id' => $requestId, 'request_hash' => $hash,
                'name' => $document['name'], 'olt_ref' => $document['olt_ref'], 'pon_ref' => $document['pon_ref'],
                'version' => 1, 'document' => json_encode($document, JSON_THROW_ON_ERROR),
                'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
                'created_at' => $at, 'updated_at' => $at,
            ]);
            $this->revision($organization, $id, 1, 'active', $reason, $request->user()->id, $document, $at);
            $this->project($organization, $id, 1, $document, $at);
            Audit::record('network.topology.created', $request->user()->id, $organization, $id, [
                'version' => 1, 'reason' => $reason, 'nodes' => count($document['nodes']), 'assignments' => count($document['assignments']),
            ]);

            return [$this->topologies($organization)->where('id', $id)->first(), true];
        }, 3);

        return response()->json(['data' => $this->detail($row)], $created ? 201 : 200);
    }

    public function update(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = $this->mutation($request, ['expected_version', 'reason', 'document']);
        $version = $this->version($input['expected_version']);
        $reason = $this->reason($input['reason']);
        try {
            $document = $this->document($input['document']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['document' => $exception->getMessage()]);
        }
        $row = DB::transaction(function () use ($request, $organization, $topology, $version, $reason, $document): object {
            $this->lockOrganization($organization);
            $old = $this->topologies($organization)->where('id', $topology)->lockForUpdate()->first();
            abort_unless($old, 404);
            abort_unless($old->archived_at === null && (int) $old->version === $version && $version < 2147483647, 409, 'Topology version changed or is archived. Reload before editing.');
            $previous = json_decode($old->document, true, 64, JSON_THROW_ON_ERROR);
            $this->availableReferences($organization, $document, $old->id);
            $this->validateAssignments($organization, $document, $previous['assignments'], $old->id);
            $next = $version + 1;
            $at = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP');
            $this->topologies($organization)->where('id', $old->id)->update([
                'name' => $document['name'], 'olt_ref' => $document['olt_ref'], 'pon_ref' => $document['pon_ref'],
                'version' => $next, 'document' => json_encode($document, JSON_THROW_ON_ERROR),
                'updated_by' => $request->user()->id, 'updated_at' => $at,
            ]);
            $this->revision($organization, $old->id, $next, 'active', $reason, $request->user()->id, $document, $at);
            $this->project($organization, $old->id, $next, $document, $at);
            Audit::record('network.topology.revised', $request->user()->id, $organization, $old->id, [
                'previous_version' => $version, 'version' => $next, 'reason' => $reason,
                'nodes' => count($document['nodes']), 'assignments' => count($document['assignments']),
            ]);

            return $this->topologies($organization)->where('id', $old->id)->first();
        }, 3);

        return response()->json(['data' => $this->detail($row)]);
    }

    public function archive(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = $this->mutation($request, ['expected_version', 'reason']);
        $version = $this->version($input['expected_version']);
        $reason = $this->reason($input['reason']);
        $row = DB::transaction(function () use ($request, $organization, $topology, $version, $reason): object {
            $this->lockOrganization($organization);
            $old = $this->topologies($organization)->where('id', $topology)->lockForUpdate()->first();
            abort_unless($old, 404);
            abort_unless((int) $old->version === $version, 409, 'Topology version changed. Reload before archiving.');
            if ($old->archived_at !== null) {
                return $old;
            }
            abort_unless($version < 2147483647, 409);
            abort_if(DB::table('network_topology_assignments')->where('organization_id', $organization)->where('topology_id', $old->id)->exists(), 409, 'Remove documented service assignments explicitly before archiving.');
            $next = $version + 1;
            $at = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP');
            $this->topologies($organization)->where('id', $old->id)->update([
                'version' => $next, 'archived_at' => $at, 'updated_at' => $at, 'updated_by' => $request->user()->id,
            ]);
            $this->revision($organization, $old->id, $next, 'archived', $reason, $request->user()->id, json_decode($old->document, true, 64, JSON_THROW_ON_ERROR), $at);
            Audit::record('network.topology.archived', $request->user()->id, $organization, $old->id, [
                'previous_version' => $version, 'version' => $next, 'reason' => $reason,
            ]);

            return $this->topologies($organization)->where('id', $old->id)->first();
        }, 3);

        return response()->json(['data' => $this->detail($row)]);
    }

    public function revisions(Request $request, int $organization, string $topology): JsonResponse
    {
        $this->authorize($request, $organization);
        Access::requirePermission($request->user(), $organization, 'audit.read');
        $this->readInput($request, ['page']);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        abort_unless($this->topologies($organization)->where('id', $topology)->exists(), 404);
        $page = DB::table('network_topology_revisions')->where('organization_id', $organization)->where('topology_id', $topology)
            ->orderByDesc('version')->paginate(10, ['version', 'state', 'reason', 'actor_id', 'created_at', 'document']);
        $page->setCollection($page->getCollection()->map(fn (object $row): array => [
            'version' => (int) $row->version, 'state' => $row->state, 'reason' => $row->reason, 'actor_id' => $row->actor_id,
            'created_at' => CarbonImmutable::parse($row->created_at)->toISOString(),
            'document' => json_decode($row->document, true, 64, JSON_THROW_ON_ERROR),
        ]));

        return response()->json(['data' => $page]);
    }

    public function serviceCandidates(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization);
        $this->readInput($request, ['page', 'q', 'topology_id']);
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'topology_id' => ['sometimes', 'uuid'],
        ]);
        $topology = isset($input['topology_id']) ? strtolower($input['topology_id']) : null;
        if ($topology !== null) {
            abort_unless($this->topologies($organization)->where('id', $topology)->exists(), 404);
        }
        $query = $this->serviceQuery($organization)
            ->leftJoin('network_topology_assignments as a', function ($join): void {
                $join->on('a.organization_id', '=', 's.organization_id')->on('a.subscription_id', '=', 's.id');
            })->where(function ($query) use ($topology): void {
                $query->where(function ($q): void {
                    $q->whereNull('a.topology_id')->whereIn('s.status', self::ELIGIBLE_STATES);
                });
                if ($topology !== null) {
                    $query->orWhere('a.topology_id', $topology);
                }
            });
        $search = trim($input['q'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where(fn ($q) => $q->whereRaw('CAST(s.id AS text) ILIKE ?', [$pattern])->orWhere('p.name', 'ilike', $pattern));
        }

        return response()->json(['data' => $query->orderBy('s.id')->paginate(50, [
            's.id', 's.status', 'p.name as product_name', 'a.topology_id', 'a.node_key as terminal',
        ])]);
    }

    private function authorize(Request $request, int $organization, bool $write = false): void
    {
        foreach (['network.read', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        if ($write) {
            Access::requirePermission($request->user(), $organization, 'network.manage');
        }
    }

    private function readInput(Request $request, array $allowed): void
    {
        if ($request->getContent() !== '' || array_diff(array_keys($request->query->all()), $allowed)) {
            throw ValidationException::withMessages(['input' => 'Unsupported query parameters or nonempty request body.']);
        }
    }

    private function mutation(Request $request, array $fields): array
    {
        abort_if(strlen($request->getContent()) > 262144, 413);
        if (! $request->isJson() || $request->query->all() !== []) {
            throw ValidationException::withMessages(['input' => 'Send one JSON object without query parameters.']);
        }
        try {
            $input = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($input) || array_is_list($input) || array_diff($fields, array_keys($input)) || array_diff(array_keys($input), $fields)) {
                throw new InvalidArgumentException('Missing or unsupported request fields.');
            }
        } catch (JsonException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['input' => 'Invalid topology JSON object or fields.']);
        }

        return $input;
    }

    private function document(mixed $document): array
    {
        if (! is_array($document) || array_is_list($document)) {
            throw new InvalidArgumentException('document must be an object.');
        }

        return TopologyGraph::normalize($document);
    }

    private function reason(mixed $reason): string
    {
        if (! is_string($reason) || trim($reason) === '' || mb_strlen(trim($reason)) > 500 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $reason)) {
            throw ValidationException::withMessages(['reason' => 'Give a reason with 1 to 500 characters.']);
        }

        return trim($reason);
    }

    private function version(mixed $version): int
    {
        if (! is_int($version) || $version < 1 || $version > 2147483647) {
            throw ValidationException::withMessages(['expected_version' => 'Use a positive integer version from the current topology.']);
        }

        return $version;
    }

    private function topologies(int $organization): Builder
    {
        return DB::table('network_topologies')->where('organization_id', $organization);
    }

    private function lockOrganization(int $organization): void
    {
        abort_unless(DB::table('organizations')->where('id', $organization)->lockForUpdate()->first(), 404);
    }

    private function availableReferences(int $organization, array $document, ?string $exclude = null): void
    {
        $query = $this->topologies($organization)->whereNull('archived_at')
            ->whereRaw('lower(olt_ref) = ?', [strtolower($document['olt_ref'])])->whereRaw('lower(pon_ref) = ?', [strtolower($document['pon_ref'])]);
        if ($exclude !== null) {
            $query->where('id', '!=', $exclude);
        }
        abort_if($query->exists(), 409, 'This OLT/PON reference already has an active documented topology.');
    }

    private function validateAssignments(int $organization, array $document, array $previous, ?string $topology): void
    {
        $ids = array_column($document['assignments'], 'subscription_id');
        if ($ids === []) {
            return;
        }
        $subscriptions = DB::table('subscriptions')->where('organization_id', $organization)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $old = array_column($previous, 'subscription_id', 'terminal');
        foreach ($document['assignments'] as $assignment) {
            $subscription = $subscriptions->get($assignment['subscription_id']);
            abort_unless($subscription, 404);
            $same = ($old[$assignment['terminal']] ?? null) === $assignment['subscription_id'];
            abort_unless($same || in_array($subscription->status, self::ELIGIBLE_STATES, true), 409, 'An inactive service cannot receive a new or moved topology assignment.');
        }
        $occupied = DB::table('network_topology_assignments')->where('organization_id', $organization)->whereIn('subscription_id', $ids);
        if ($topology !== null) {
            $occupied->where('topology_id', '!=', $topology);
        }
        abort_if($occupied->exists(), 409, 'A service is already mapped to another topology.');
    }

    private function revision(int $organization, string $topology, int $version, string $state, string $reason, string $actor, array $document, string $at): void
    {
        DB::table('network_topology_revisions')->insert([
            'organization_id' => $organization, 'topology_id' => $topology, 'version' => $version,
            'state' => $state, 'reason' => $reason, 'actor_id' => $actor,
            'document' => json_encode($document, JSON_THROW_ON_ERROR), 'created_at' => $at,
        ]);
    }

    private function project(int $organization, string $topology, int $version, array $document, string $at): void
    {
        $old = DB::table('network_topology_assignments')->where('organization_id', $organization)->where('topology_id', $topology)->get()->keyBy('node_key');
        DB::table('network_topology_assignments')->where('organization_id', $organization)->where('topology_id', $topology)->delete();
        DB::table('network_topology_nodes')->where('organization_id', $organization)->where('topology_id', $topology)->delete();
        foreach ($document['nodes'] as $node) {
            DB::table('network_topology_nodes')->insert([
                'organization_id' => $organization, 'topology_id' => $topology, 'node_key' => $node['id'],
                'kind' => $node['kind'], 'label' => $node['label'], 'enclosure_key' => $node['enclosure_id'],
            ]);
        }
        foreach ($document['assignments'] as $assignment) {
            $prior = $old->get($assignment['terminal']);
            $same = $prior && $prior->subscription_id === $assignment['subscription_id'];
            DB::table('network_topology_assignments')->insert([
                'organization_id' => $organization, 'topology_id' => $topology, 'node_key' => $assignment['terminal'],
                'node_kind' => 'terminal', 'subscription_id' => $assignment['subscription_id'],
                'assigned_version' => $same ? $prior->assigned_version : $version, 'assigned_at' => $same ? $prior->assigned_at : $at,
            ]);
        }
    }

    private function summary(object $row): array
    {
        return [
            'id' => $row->id, 'version' => (int) $row->version, 'state' => $row->archived_at === null ? 'active' : 'archived',
            'name' => $row->name, 'olt_ref' => $row->olt_ref, 'pon_ref' => $row->pon_ref,
            'created_at' => CarbonImmutable::parse($row->created_at)->toISOString(),
            'updated_at' => CarbonImmutable::parse($row->updated_at)->toISOString(),
        ];
    }

    private function detail(object $row): array
    {
        $document = json_decode($row->document, true, 64, JSON_THROW_ON_ERROR);
        $records = $this->serviceQuery((int) $row->organization_id)->whereIn('s.id', array_column($document['assignments'], 'subscription_id'))
            ->get(['s.id', 's.status', 'p.name as product_name'])->keyBy('id');
        $services = [];
        foreach ($document['assignments'] as $assignment) {
            $record = $records->get($assignment['subscription_id']);
            abort_unless($record, 503);
            $services[] = [
                ...$assignment, 'status' => $record->status, 'product_name' => $record->product_name,
                'attention' => in_array($record->status, self::ELIGIBLE_STATES, true) ? null : 'inactive',
            ];
        }

        return [...$this->summary($row), 'document' => $document, 'capacity' => TopologyGraph::capacity($document, $services), 'services' => $services];
    }

    private function serviceQuery(int $organization): Builder
    {
        return DB::table('subscriptions as s')->join('product_revisions as p', function ($join): void {
            $join->on('p.organization_id', '=', 's.organization_id')->on('p.product_id', '=', 's.product_id')->on('p.revision', '=', 's.product_revision');
        })->where('s.organization_id', $organization);
    }
}
