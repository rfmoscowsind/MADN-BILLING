<?php

namespace App\Http\Controllers;

use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\NetworkScope;
use App\Domain\Network\NocClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class NocController
{
    public function __construct(private NocClient $client) {}

    public function nas(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization);
        $this->queryKeys($request, ['page']);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('nas_devices')->where('organization_id', $organization)
            ->whereIn('id', NetworkScope::nasIds($request->user(), $organization))->orderBy('name')->orderBy('id')->paginate(50, ['id', 'name'])]);
    }

    public function health(Request $request, int $organization, string $nas): JsonResponse
    {
        $this->authorize($request, $organization);
        NetworkScope::requireNas($request->user(), $organization, $nas);
        $this->queryKeys($request, ['source']);
        $data = $request->validate(['source' => ['required', 'in:radius,routeros']]);

        return response()->json(['data' => $this->query([
            'operation' => 'health', 'organization_id' => $organization,
            'nas_id' => strtolower($nas), 'source' => $data['source'],
        ])]);
    }

    public function bindings(Request $request, int $organization, string $nas): JsonResponse
    {
        $this->authorize($request, $organization, true);
        NetworkScope::requireNas($request->user(), $organization, $nas);
        $this->queryKeys($request, ['page', 'q']);
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'q' => ['nullable', 'string', 'max:80']]);
        $query = $this->bindingsQuery($request, $organization, $nas)
            ->join('product_revisions as p', function ($join): void {
                $join->on('p.organization_id', '=', 's.organization_id')->on('p.product_id', '=', 's.product_id')->on('p.revision', '=', 's.product_revision');
            });
        if (($data['q'] ?? '') !== '') {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $data['q']).'%';
            $query->where(fn ($q) => $q->where('p.name', 'ilike', $term)->orWhereRaw('CAST(s.id AS text) ILIKE ?', [$term]));
        }
        $page = $query->orderByDesc('b.created_at')->orderBy('b.id')->paginate(50, [
            'b.id', 'b.subscription_id', 'p.name as product_name',
            'b.created_at as ownership_start', 'b.observed_at as verified_at',
        ]);
        $page->through(function (object $row): object {
            $row->ownership_start = $this->utc($row->ownership_start);
            $row->verified_at = $this->utc($row->verified_at);

            return $row;
        });

        return response()->json(['data' => $page]);
    }

    public function traffic(Request $request, int $organization, string $nas, string $binding): JsonResponse
    {
        return $this->serviceQuery($request, $organization, $nas, $binding, 'traffic');
    }

    public function rollups(Request $request, int $organization, string $nas, string $binding): JsonResponse
    {
        return $this->serviceQuery($request, $organization, $nas, $binding, 'rollups');
    }

    public function history(Request $request, int $organization, string $nas, string $binding): JsonResponse
    {
        return $this->serviceQuery($request, $organization, $nas, $binding, 'history');
    }

    public function topology(Request $request, int $organization, string $nas, string $binding): JsonResponse
    {
        $this->authorize($request, $organization, true);
        if ($request->getContent() !== '' || $request->query->all() !== []) {
            throw ValidationException::withMessages(['query' => 'This lookup accepts no query parameters or request body.']);
        }
        $data = DB::transaction(function () use ($request, $organization, $nas, $binding): ?array {
            DB::table('organizations')->where('id', $organization)->sharedLock()->first();
            $this->authorize($request, $organization, true);
            NetworkScope::requireNas($request->user(), $organization, $nas);
            $row = $this->bindingsQuery($request, $organization, $nas)->where('b.id', $binding)->sharedLock()->first(['b.subscription_id']);
            abort_unless($row, 404);
            $mapped = DB::table('network_topology_assignments as a')
                ->join('network_topologies as t', function ($join): void {
                    $join->on('t.organization_id', '=', 'a.organization_id')->on('t.id', '=', 'a.topology_id');
                })->join('network_topology_nodes as n', function ($join): void {
                    $join->on('n.organization_id', '=', 'a.organization_id')->on('n.topology_id', '=', 'a.topology_id')
                        ->on('n.node_key', '=', 'a.node_key');
                })->where('a.organization_id', $organization)->where('a.subscription_id', $row->subscription_id)
                ->whereNull('t.archived_at')->sharedLock()->first([
                    't.id as topology_id', 't.version', 't.name as topology_name', 'a.node_key as component_id', 'n.enclosure_key as enclosure_id',
                ]);
            if ($mapped === null) {
                return null;
            }

            return ['topology_id' => $mapped->topology_id, 'version' => (int) $mapped->version,
                'topology_name' => $mapped->topology_name, 'component_id' => $mapped->component_id, 'enclosure_id' => $mapped->enclosure_id];
        });

        return response()->json(['data' => $data]);
    }

    private function serviceQuery(Request $request, int $organization, string $nas, string $binding, string $operation): JsonResponse
    {
        $this->authorize($request, $organization, true);
        NetworkScope::requireNas($request->user(), $organization, $nas);
        $row = $this->bindingsQuery($request, $organization, $nas)->where('b.id', $binding)->first(['b.*']);
        abort_unless($row, 404);
        $this->queryKeys($request, $operation === 'history' ? ['source', 'from', 'until', 'limit', 'cursor'] : ['source', 'from', 'until', ...($operation === 'rollups' ? ['resolution_seconds'] : [])]);
        $data = $request->validate([
            'source' => ['required', $operation === 'history' ? 'in:radius' : 'in:radius,routeros'],
            'from' => ['required', 'string', 'max:40'], 'until' => ['required', 'string', 'max:40'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'string', 'min:1', 'max:4096'],
            'resolution_seconds' => [$operation === 'rollups' ? 'required' : 'prohibited', 'integer', 'in:60,3600,86400'],
        ]);
        $from = $this->instant($data['from'], 'from');
        $until = $this->instant($data['until'], 'until');
        $now = CarbonImmutable::now('UTC');
        $maxSeconds = $operation === 'rollups' ? (int) $data['resolution_seconds'] * 500 : ($operation === 'traffic' ? 86400 : 604800);
        if ($from->year < 2000 || $until <= $from || $from->diffInSeconds($until) > $maxSeconds || $until > $now->addSeconds(5)) {
            throw ValidationException::withMessages(['from' => 'Rentang waktu tidak valid atau terlalu panjang.']);
        }
        // Ownership begins at confirmation, not the mutable observation timestamp.
        $start = CarbonImmutable::parse($row->created_at)->utc();
        $from = $from->max($start);
        $until = $until->min($now);
        if ($until <= $from) {
            throw ValidationException::withMessages(['from' => 'Pilih rentang setelah binding layanan dikonfirmasi.']);
        }
        $input = [
            'operation' => $operation, 'organization_id' => $organization, 'nas_id' => strtolower($nas),
            'source' => $data['source'], 'username' => $row->pppoe_username,
            'ownership_start' => $start->toISOString(), 'from' => $from->toISOString(), 'until' => $until->toISOString(),
        ];
        if ($operation === 'rollups') {
            $input['resolution_seconds'] = (int) $data['resolution_seconds'];
        }
        $scope = [
            'version' => 1, 'organization' => $organization, 'nas' => strtolower($nas), 'binding' => strtolower($binding),
            'source' => $data['source'], 'ownership_start' => $input['ownership_start'],
            'from' => $this->instant($data['from'], 'from')->toISOString(), 'until' => $this->instant($data['until'], 'until')->toISOString(), 'limit' => (int) ($data['limit'] ?? 25),
        ];
        if ($operation === 'history') {
            $input['limit'] = $scope['limit'];
            if (isset($data['cursor'])) {
                try {
                    $decoded = json_decode(Crypt::decryptString($data['cursor']), true, 16, JSON_THROW_ON_ERROR);
                    if (! is_array($decoded) || ($decoded['scope'] ?? null) !== $scope || ! is_array($decoded['next'] ?? null)) {
                        throw new RuntimeException;
                    }
                    $frozenUntil = $this->instant($decoded['window_until'] ?? '', 'cursor');
                    if ($frozenUntil <= $from || $frozenUntil > $until) {
                        throw new RuntimeException;
                    }
                    $input['until'] = $frozenUntil->toISOString();
                    $input['cursor'] = $decoded['next'];
                } catch (Throwable) {
                    throw ValidationException::withMessages(['cursor' => 'Cursor tidak valid untuk layanan dan rentang ini.']);
                }
            }
        }
        $result = $this->query($input);
        // Recheck a release/cancellation that may have completed during the bounded read.
        abort_unless($this->bindingsQuery($request, $organization, $nas)->where('b.id', $binding)
            ->where('b.pppoe_username', $row->pppoe_username)->where('b.created_at', $row->created_at)->exists(), 404);
        if ($operation === 'history' && $result['next'] !== null) {
            $result['next'] = Crypt::encryptString(json_encode(['scope' => $scope, 'window_until' => $input['until'], 'next' => $result['next']], JSON_THROW_ON_ERROR));
        }

        return response()->json(['data' => [...$result, 'from' => $input['from'], 'until' => $input['until'], 'ownership_start' => $input['ownership_start']]]);
    }

    private function query(array $input): array
    {
        try {
            return $this->client->query($input);
        } catch (RuntimeException) {
            abort(503);
        }
    }

    private function authorize(Request $request, int $organization, bool $service = false): void
    {
        foreach (['telemetry.read', 'network.read', ...($service ? ['subscriptions.read'] : [])] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
    }

    private function requireNas(int $organization, string $nas): void
    {
        abort_unless(DB::table('nas_devices')->where('organization_id', $organization)->where('id', $nas)->exists(), 404);
    }

    private function bindingsQuery(Request $request, int $organization, string $nas): Builder
    {
        return DB::table('observed_network_bindings as b')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'b.organization_id')->on('s.id', '=', 'b.subscription_id');
        })->where('b.organization_id', $organization)->where('b.nas_id', $nas)->where('b.pppoe_source', 'nas')
            ->whereNull('b.released_at')->whereNotIn('s.status', ['cancelled', 'terminated'])
            ->whereIn('b.subscription_id', MembershipScope::subscriptionIds($request->user(), $organization));
    }

    private function queryKeys(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->all()), $allowed)) {
            throw ValidationException::withMessages(['query' => 'Parameter tidak didukung.']);
        }
    }

    private function instant(string $value, string $field): CarbonImmutable
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw ValidationException::withMessages([$field => 'Gunakan waktu ISO 8601 beserta zona waktunya.']);
        }

        return CarbonImmutable::parse($value)->utc();
    }

    private function utc(string $value): string
    {
        return CarbonImmutable::parse($value)->utc()->toISOString();
    }
}
