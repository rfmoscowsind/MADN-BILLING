<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\AddressMode;
use App\Domain\Network\GenieAcs;
use App\Domain\Network\NetworkScope;
use App\Domain\Network\OltReadOnly;
use App\Domain\Network\Provisioning;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class ObservedBindingController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');

        return response()->json(['data' => DB::table('observed_network_bindings')->where('organization_id', $organization)->whereNull('released_at')->whereIn('subscription_id', MembershipScope::subscriptionIds($request->user(), $organization))->orderByDesc('created_at')->paginate(50)]);
    }

    public function discover(Request $request, int $organization): JsonResponse
    {
        NetworkScope::requireAll($request->user(), $organization);
        Access::requirePermission($request->user(), $organization, 'network.read');
        $data = $this->input($request);

        return response()->json(['data' => Arr::only($this->observe($organization, $data), ['acs_device_id', 'serial', 'username', 'ip_address'])]);
    }

    public function bind(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization);
        $data = $this->input($request);
        $extra = $request->validate([
            'subscription_id' => ['required', 'uuid'], 'note' => ['required', 'string', 'max:500'],
            'confirmed' => ['required', 'accepted'], 'expected_serial' => ['present', 'nullable', 'string', 'max:128'],
            'expected_username' => ['present', 'nullable', 'string', 'max:64'], 'expected_ip' => ['present', 'nullable', 'ipv4'],
        ]);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $extra['subscription_id']);
        if ($data['pppoe_source'] === 'nas') {
            NetworkScope::requireNas($request->user(), $organization, $data['nas_id']);
        }
        $observed = $this->observe($organization, $data);
        abort_unless($observed['serial'] === $extra['expected_serial'] && $observed['username'] === $extra['expected_username']
            && $observed['ip_address'] === $extra['expected_ip'], 409);
        $hasPppoe = $data['pppoe_source'] === 'nas';
        $row = DB::transaction(function () use ($request, $organization, $data, $extra, $observed, $hasPppoe): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $extra['subscription_id']);
            if ($data['pppoe_source'] === 'nas') {
                NetworkScope::requireNas($request->user(), $organization, $data['nas_id']);
            }
            $capturedAt = $observed['observed_at'] === null ? null : CarbonImmutable::parse($observed['observed_at']);
            abort_if($capturedAt && ($capturedAt->isFuture() || $capturedAt->lt(now()->subSeconds(900))), 409, 'Observation expired before binding; read fresh evidence again.');
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $extra['subscription_id'])->lockForUpdate()->first();
            abort_unless($sub && ! in_array($sub->status, ['cancelled', 'terminating', 'terminated'], true), 404);
            if ($hasPppoe) {
                abort_unless(DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $sub->product_id)
                    ->where('revision', $sub->product_revision)->where('access_type', 'pppoe')->exists(), 409);
            }
            $intent = $hasPppoe ? DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', $sub->id)->first() : null;
            if ($intent) {
                abort_if($intent->nas_id !== $data['nas_id'] || $intent->pppoe_username !== $observed['username']
                    || ! AddressMode::matches($intent, $observed['ip_address']), 409);
            }
            if ($hasPppoe) {
                abort_if(DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', '<>', $sub->id)
                    ->where('pppoe_username', $observed['username'])->exists(), 409);
            }
            $nas = $hasPppoe ? DB::table('nas_devices')->where('organization_id', $organization)->where('id', $data['nas_id'])->first() : null;
            if ($nas) {
                abort_if(DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', '<>', $sub->id)
                    ->where('domain_id', $nas->domain_id)->where('ip_address', $observed['ip_address'])->exists(), 409);
                $pool = DB::table('ip_pools')->where('organization_id', $organization)->where('domain_id', $nas->domain_id)
                    ->whereRaw('CAST(? AS inet) <<= network', [$observed['ip_address']])->first();
                abort_if($pool && ! AddressMode::contains($pool->network, $observed['ip_address']), 409, 'Observed IP is not a usable pool address.');
                abort_if(DB::table('ip_exclusions')->where('organization_id', $organization)->where('domain_id', $nas->domain_id)
                    ->whereRaw('CAST(? AS inet) <<= network', [$observed['ip_address']])->exists(), 409, 'Observed IP is excluded.');
                abort_if($pool && $pool->allocation_mode === 'dynamic_pppoe'
                    && (! $intent || $intent->pool_id !== $pool->id || $intent->access_mode !== 'pppoe_dynamic'), 409);
                $bindings = DB::table('observed_network_bindings')->where('organization_id', $organization)->whereNull('released_at');
                abort_if((clone $bindings)->where('subscription_id', '<>', $sub->id)->where('observed_ip', $observed['ip_address'])
                    ->whereIn('nas_id', DB::table('nas_devices')->where('organization_id', $organization)->where('domain_id', $nas->domain_id)->select('id'))->exists(), 409);
            } else {
                $bindings = DB::table('observed_network_bindings')->where('organization_id', $organization)->whereNull('released_at');
            }
            $old = (clone $bindings)->where('subscription_id', $sub->id)->first();
            if ($old && $old->nas_id === $data['nas_id'] && $old->pppoe_source === $data['pppoe_source']
                && $old->device_source === $data['device_source'] && $old->pppoe_username === $observed['username']
                && $old->serial === $observed['serial'] && $old->acs_device_id === $observed['acs_device_id']
                && $old->observed_ip === $observed['ip_address']) {
                DB::table('observed_network_bindings')->where('organization_id', $organization)->where('id', $old->id)
                    ->update(['observed_at' => $capturedAt, 'updated_at' => now()]);
                Audit::record('migration.identity_reverified', $request->user()->id, $organization, $old->id);

                return DB::table('observed_network_bindings')->where('organization_id', $organization)->where('id', $old->id)->first();
            }
            abort_if($old, 409);
            if ($data['pppoe_source'] === 'nas') {
                abort_if((clone $bindings)->where('subscription_id', '<>', $sub->id)->where('pppoe_username', $observed['username'])->exists(), 409);
            }
            if ($observed['serial'] !== null) {
                abort_if((clone $bindings)->where('subscription_id', '<>', $sub->id)->where('serial', $observed['serial'])->exists(), 409);
            }
            if ($observed['acs_device_id'] !== null) {
                abort_if((clone $bindings)->where('subscription_id', '<>', $sub->id)->where('acs_device_id', $observed['acs_device_id'])->exists(), 409);
            }
            $id = (string) Str::uuid();
            DB::table('observed_network_bindings')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $sub->id,
                'nas_id' => $data['nas_id'], 'pppoe_source' => $data['pppoe_source'], 'device_source' => $data['device_source'],
                'pppoe_username' => $observed['username'], 'serial' => $observed['serial'], 'acs_device_id' => $observed['acs_device_id'],
                'observed_ip' => $observed['ip_address'], 'note' => $extra['note'], 'bound_by' => $request->user()->id,
                'observed_at' => $capturedAt, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('migration.identity_bound', $request->user()->id, $organization, $id, ['subscription_id' => $sub->id]);

            return DB::table('observed_network_bindings')->where('id', $id)->first();
        });

        return response()->json(['data' => $row], 201);
    }

    public function release(Request $request, int $organization, string $binding): JsonResponse
    {
        $this->authorize($request, $organization);
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $organization, $binding, $input): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $query = DB::table('observed_network_bindings')->where('organization_id', $organization)->where('id', $binding);
            $row = $query->lockForUpdate()->first();
            abort_unless($row, 404);
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
            if ($row->released_at) {
                abort_unless($row->release_reason === $input['reason'], 409);

                return;
            }
            $query->update(['released_at' => now(), 'released_by' => $request->user()->id, 'release_reason' => $input['reason'], 'updated_at' => now()]);
            Audit::record('migration.identity_unbound', $request->user()->id, $organization, $binding);
        });

        return response()->json(['data' => DB::table('observed_network_bindings')->where('organization_id', $organization)->where('id', $binding)->first()]);
    }

    private function input(Request $request): array
    {
        $request->merge(['pppoe_source' => $request->input('pppoe_source', 'nas'), 'device_source' => $request->input('device_source', 'acs')]);
        $data = $request->validate([
            'pppoe_source' => ['required', 'in:nas,none'], 'device_source' => ['required', 'in:none,acs,olt'],
            'nas_id' => ['nullable', 'required_if:pppoe_source,nas', 'uuid'],
            'kind' => ['nullable', 'required_if:device_source,acs', 'required_if:device_source,olt', 'required_if:pppoe_source,nas', 'in:serial,username'],
            'value' => ['nullable', 'required_if:device_source,acs', 'required_if:device_source,olt', 'required_if:pppoe_source,nas', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._@-]*$/D'],
        ]);
        $data['nas_id'] = $data['pppoe_source'] === 'nas' ? $data['nas_id'] : null;
        if ($data['device_source'] === 'olt' && ($data['pppoe_source'] !== 'none' || ($data['kind'] ?? null) !== 'serial')) {
            abort(422, 'OLT-only observation requires pppoe_source=none and kind=serial.');
        }
        if (($data['device_source'] === 'acs' && $data['pppoe_source'] === 'none' && ($data['kind'] ?? null) !== 'serial')
            || ($data['device_source'] === 'none' && $data['pppoe_source'] === 'nas' && ($data['kind'] ?? null) !== 'username')) {
            abort(422, 'Choose a serial for ACS-only binding or a PPPoE username for NAS-only binding.');
        }

        return $data;
    }

    private function observe(int $organization, array $data): array
    {
        if ($data['device_source'] === 'olt') {
            try {
                return (new OltReadOnly)->findSerial($organization, $data['value']);
            } catch (Throwable) {
                abort(503, 'Fresh unique read-only OLT serial observation unavailable.');
            }
        }
        if ($data['device_source'] === 'none' && $data['pppoe_source'] === 'none') {
            return ['acs_device_id' => null, 'serial' => null, 'username' => null, 'ip_address' => null, 'observed_at' => null];
        }
        if ($data['pppoe_source'] === 'nas') {
            abort_unless(DB::table('nas_devices')->where('organization_id', $organization)->where('id', $data['nas_id'])->exists(), 404);
        }
        try {
            if ($data['device_source'] === 'acs') {
                $acs = (new GenieAcs)->find($organization, $data['kind'], $data['value'], $data['pppoe_source'] === 'nas');
                if ($data['pppoe_source'] === 'none') {
                    return [...$acs, 'username' => null, 'ip_address' => null];
                }
                $ppp = Provisioning::router($organization, $data['nas_id'], true)->observe($acs['username']);
                $matches = $ppp['ip_address'] === $acs['ip_address'];
            } else {
                $ppp = Provisioning::router($organization, $data['nas_id'], true)->observe($data['value']);
                $acs = ['acs_device_id' => null, 'serial' => null, 'username' => $ppp['username'], 'ip_address' => $ppp['ip_address'], 'observed_at' => now()->toIso8601String()];
                $matches = true;
            }
        } catch (Throwable) {
            abort(503, $data['device_source'] === 'acs' ? 'Fresh unique ACS/NAS observation unavailable.' : 'Fresh unique NAS PPPoE observation unavailable.');
        }
        abort_unless($matches, 409);

        return $acs;
    }

    private function authorize(Request $request, int $organization): void
    {
        foreach (['network.read', 'network.manage', 'network.review', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
    }
}
