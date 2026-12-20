<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\AddressMode;
use App\Domain\Network\GenieAcs;
use App\Domain\Network\NetworkScope;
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
        $extra = $request->validate(['subscription_id' => ['required', 'uuid'], 'note' => ['required', 'string', 'max:500'], 'confirmed' => ['required', 'accepted'], 'expected_serial' => ['required', 'string', 'max:128'], 'expected_username' => ['required', 'string', 'max:64'], 'expected_ip' => ['required', 'ipv4']]);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $extra['subscription_id']);
        NetworkScope::requireNas($request->user(), $organization, $data['nas_id']);
        $observed = $this->observe($organization, $data);
        abort_unless($observed['serial'] === $extra['expected_serial'] && $observed['username'] === $extra['expected_username'] && $observed['ip_address'] === $extra['expected_ip'], 409);
        $row = DB::transaction(function () use ($request, $organization, $data, $extra, $observed): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $extra['subscription_id']);
            NetworkScope::requireNas($request->user(), $organization, $data['nas_id']);
            $capturedAt = CarbonImmutable::parse($observed['observed_at']);
            abort_if($capturedAt->isFuture() || $capturedAt->lt(now()->subSeconds(900)), 409, 'Observation expired before binding; read fresh evidence again.');
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $extra['subscription_id'])->lockForUpdate()->first();
            abort_unless($sub && ! in_array($sub->status, ['cancelled', 'terminating', 'terminated'], true), 404);
            abort_unless(DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $sub->product_id)->where('revision', $sub->product_revision)->where('access_type', 'pppoe')->exists(), 409);
            $intent = DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', $sub->id)->first();
            abort_if($intent && ($intent->nas_id !== $data['nas_id'] || $intent->pppoe_username !== $observed['username'] || ! AddressMode::matches($intent, $observed['ip_address'])), 409);
            abort_if(DB::table('network_intents')->where('organization_id', $organization)->where('subscription_id', '<>', $sub->id)->where('pppoe_username', $observed['username'])->exists(), 409);
            $nas = DB::table('nas_devices')->where('organization_id', $organization)->where('id', $data['nas_id'])->first();
            abort_if(DB::table('network_intents')->where('organization_id', $organization)->whereNull('released_at')->where('subscription_id', '<>', $sub->id)->where('domain_id', $nas->domain_id)->where('ip_address', $observed['ip_address'])->exists(), 409);
            $pool = DB::table('ip_pools')->where('organization_id', $organization)->where('domain_id', $nas->domain_id)
                ->whereRaw('CAST(? AS inet) <<= network', [$observed['ip_address']])->first();
            abort_if($pool && ! AddressMode::contains($pool->network, $observed['ip_address']), 409, 'Observed IP is not a usable pool address.');
            abort_if(DB::table('ip_exclusions')->where('organization_id', $organization)->where('domain_id', $nas->domain_id)
                ->whereRaw('CAST(? AS inet) <<= network', [$observed['ip_address']])->exists(), 409, 'Observed IP is excluded.');
            abort_if($pool && $pool->allocation_mode === 'dynamic_pppoe'
                && (! $intent || $intent->pool_id !== $pool->id || $intent->access_mode !== 'pppoe_dynamic'), 409);
            $bindings = DB::table('observed_network_bindings')->where('organization_id', $organization)->whereNull('released_at');
            abort_if((clone $bindings)->where('subscription_id', '<>', $sub->id)->where('observed_ip', $observed['ip_address'])->whereIn('nas_id', DB::table('nas_devices')->where('organization_id', $organization)->where('domain_id', $nas->domain_id)->select('id'))->exists(), 409);
            $old = (clone $bindings)->where('subscription_id', $sub->id)->first();
            if ($old && $old->nas_id === $data['nas_id'] && $old->pppoe_username === $observed['username'] && $old->serial === $observed['serial'] && $old->acs_device_id === $observed['acs_device_id'] && $old->observed_ip === $observed['ip_address']) {
                // Reverification cannot make cached source evidence newer.
                DB::table('observed_network_bindings')->where('organization_id', $organization)->where('id', $old->id)
                    ->update(['observed_at' => $capturedAt, 'updated_at' => now()]);
                Audit::record('migration.identity_reverified', $request->user()->id, $organization, $old->id);

                return DB::table('observed_network_bindings')->where('organization_id', $organization)->where('id', $old->id)->first();
            }
            abort_if($old || $bindings->where(fn ($q) => $q->where('pppoe_username', $observed['username'])->orWhere('serial', $observed['serial'])->orWhere('acs_device_id', $observed['acs_device_id']))->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('observed_network_bindings')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $sub->id,
                'nas_id' => $data['nas_id'], 'pppoe_username' => $observed['username'], 'serial' => $observed['serial'],
                'acs_device_id' => $observed['acs_device_id'], 'observed_ip' => $observed['ip_address'],
                'note' => $extra['note'], 'bound_by' => $request->user()->id, 'observed_at' => $capturedAt, 'created_at' => now(), 'updated_at' => now(),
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
        return $request->validate(['nas_id' => ['required', 'uuid'], 'kind' => ['required', 'in:serial,username'], 'value' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._@-]*$/D']]);
    }

    private function observe(int $organization, array $data): array
    {
        abort_unless(DB::table('nas_devices')->where('organization_id', $organization)->where('id', $data['nas_id'])->exists(), 404);
        try {
            $acs = (new GenieAcs)->find($organization, $data['kind'], $data['value']);
            $ppp = Provisioning::router($organization, $data['nas_id'], true)->observe($acs['username']);
        } catch (Throwable) {
            abort(503, 'Fresh unique ACS/NAS observation unavailable.');
        }
        abort_unless($ppp['ip_address'] === $acs['ip_address'], 409);

        return $acs;
    }

    private function authorize(Request $request, int $organization): void
    {
        foreach (['network.read', 'network.manage', 'network.review', 'subscriptions.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
    }
}
