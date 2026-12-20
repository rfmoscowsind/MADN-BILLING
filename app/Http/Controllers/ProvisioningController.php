<?php

namespace App\Http\Controllers;

use App\Domain\Billing\TriPay;
use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\Provisioning;
use App\Domain\Network\CircuitAccess;
use App\Domain\Network\Ipv6Delegation;
use App\Domain\Network\NetworkScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

final class ProvisioningController
{
    public function capabilities(Request $request, int $organization, string $nas): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        NetworkScope::requireNas($request->user(), $organization, $nas);
        $target = config('network.targets')[$nas] ?? [];
        $enabled = (bool) config('network.enabled') && (int) config('network.organization_id') === $organization && $target !== [];

        return response()->json(['data' => ['execution_enabled' => $enabled,
            'managed_profiles_configured' => $enabled && ($target['profile_management_verified'] ?? false) === true,
            'radius_authority_configured' => $enabled && ($target['radius_authority_verified'] ?? false) === true,
            'circuit_access_configured' => $enabled && ($target['circuit_access']['verified'] ?? false) === true,
            'ipv6_pd_configured' => $enabled && ($target['ipv6_pd_verified'] ?? false) === true && ($target['radius_authority_verified'] ?? false) === true,
            'supported_modes' => ['pppoe_fixed', 'pppoe_dynamic', 'ipoe_fixed', 'static_fixed'],
            'circuit_authority' => 'local', 'ipv6_pd_authority' => 'radius', 'live_state_verified' => false,
        ]]);
    }

    public function enableIpv6(Request $request, int $organization, string $intent): JsonResponse
    {
        $this->authorize($request, $organization, 'network.provision');
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1', 'max:2147483646'], 'reason' => ['required', 'string', 'max:500']]);
        $row = DB::transaction(function () use ($request, $organization, $intent, $data): object {
            $row = $this->lock($request, $organization, $intent, 'network.provision');
            abort_if($row->released_at !== null || CircuitAccess::applies($row), 409);
            abort_unless(DB::table('subscriptions')->where('organization_id', $organization)->where('id', $row->subscription_id)->whereIn('status', ['pending_installation', 'active'])->exists(), 409);
            $reservation = DB::table('ipv6_reservations')->where('organization_id', $organization)->where('intent_id', $intent)
                ->where('kind', 'delegated')->whereNull('released_at')->first();
            abort_unless($reservation, 409, 'Reserve a delegated IPv6 prefix first.');
            if ($row->ipv6_pd_prefix === $reservation->network) {
                abort_unless($row->version === (int) $data['expected_version'] || $row->version === (int) $data['expected_version'] + 1, 409);

                return $row;
            }
            abort_unless($row->version === (int) $data['expected_version'] && $row->ipv6_pd_prefix === null, 409);
            $unwritten = $row->version === 1 && $row->applied_version === 0
                && ! DB::table('network_credentials')->where('organization_id', $organization)->where('intent_id', $intent)->exists()
                && ! DB::table('provisioning_outbox')->where('organization_id', $organization)->where('intent_id', $intent)
                    ->where('status', '<>', 'blocked')->exists();
            abort_unless($unwritten || $row->applied_version === $row->version, 409, 'Wait for the current network version to finish.');
            $row->ipv6_pd_prefix = $reservation->network;
            try {
                Ipv6Delegation::configured($row);
            } catch (RuntimeException) {
                abort(409, 'Verified RADIUS IPv6-PD capability and an approved exclusive prefix range are required.');
            }
            $version = $unwritten ? $row->version : $row->version + 1;
            DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)
                ->update(['ipv6_pd_prefix' => $reservation->network, 'version' => $version, 'ipv6_observed_at' => null]);
            $row = DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)->first();
            if (! $unwritten) {
                Provisioning::queue($row);
            }
            Audit::record('network.ipv6_pd_requested', $request->user()->id, $organization, $intent, ['version' => $version, 'reason' => $data['reason']]);

            return $row;
        });

        return response()->json(['data' => $row]);
    }

    public function queue(Request $request, int $organization, string $intent): JsonResponse
    {
        $this->authorize($request, $organization, 'network.provision');
        $request->validate(['expected_version' => ['required', 'integer', 'in:1']]);
        $row = DB::transaction(function () use ($request, $organization, $intent): object {
            $row = $this->lock($request, $organization, $intent, 'network.provision');
            abort_if(TriPay::disputed($organization, $row->subscription_id), 409, 'Provider payment reversal under review.');
            $this->configured($row);
            abort_unless($row->version === 1 && $row->desired_state === 'disabled', 409);
            if (CircuitAccess::applies($row)) {
                $pending = DB::table('provisioning_outbox')->where('organization_id', $organization)->where('intent_id', $intent)->where('version', 1);
                if (! $pending->exists()) {
                    Provisioning::queue($row);
                } else {
                    (clone $pending)->where('status', 'blocked')->update(['status' => 'pending', 'reason' => 'queued', 'available_at' => now()]);
                }
                Audit::record('network.provisioning_queued', $request->user()->id, $organization, $intent);

                return $row;
            }
            $credentials = DB::table('network_credentials')->where('organization_id', $organization)->where('intent_id', $intent);
            if (! $credentials->exists()) {
                DB::table('network_credentials')->insert([
                    'organization_id' => $organization, 'intent_id' => $intent, 'ciphertext' => Crypt::encryptString(bin2hex(random_bytes(16))),
                ]);
                DB::table('provisioning_outbox')->where('organization_id', $organization)->where('intent_id', $intent)
                    ->where('version', 1)->where('status', 'blocked')->update(['status' => 'pending', 'reason' => 'queued', 'available_at' => now()]);
                Audit::record('network.provisioning_queued', $request->user()->id, $organization, $intent);
            }

            return $row;
        });

        return response()->json(['data' => $row]);
    }

    public function credentials(Request $request, int $organization, string $intent): JsonResponse
    {
        $this->authorize($request, $organization, 'network.credentials');
        $result = DB::transaction(function () use ($request, $organization, $intent): array {
            $row = $this->lock($request, $organization, $intent, 'network.credentials');
            abort_if(CircuitAccess::applies($row), 404);
            abort_unless($row->applied_version === $row->version && $row->applied_version > 0, 409);
            $ciphertext = DB::table('network_credentials')->where('organization_id', $organization)->where('intent_id', $intent)->value('ciphertext');
            abort_unless($ciphertext, 404);
            Audit::record('network.credentials_viewed', $request->user()->id, $organization, $intent);

            return ['username' => $row->pppoe_username, 'password' => Crypt::decryptString($ciphertext)];
        });

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request, int $organization, string $intent): JsonResponse
    {
        $this->authorize($request, $organization, 'network.activate');
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'in:1'],
            'note' => ['required', 'string', 'max:500'],
            'first_period' => ['required', Rule::in(['prorata', 'free_until_anchor'])],
        ]);
        $row = DB::transaction(function () use ($request, $organization, $intent, $input): object {
            $row = $this->lock($request, $organization, $intent, 'network.activate');
            abort_if(TriPay::disputed($organization, $row->subscription_id), 409, 'Provider payment reversal under review.');
            $this->configured($row);
            if ($row->version === 2 && $row->installation_note === $input['note'] && $row->first_period === $input['first_period']) {
                return $row;
            }
            abort_unless($row->version === 1 && $row->applied_version === 1 && $row->applied_state === 'disabled', 409);
            abort_unless(DB::table('billing_policies')->where('organization_id', $organization)->exists(), 409);
            DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)->update([
                'desired_state' => 'enabled', 'version' => 2, 'installation_note' => $input['note'],
                'installation_confirmed_at' => now(), 'installation_confirmed_by' => $request->user()->id, 'first_period' => $input['first_period'],
            ]);
            $row = DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)->first();
            Provisioning::queue($row);
            Audit::record('network.installation_confirmed', $request->user()->id, $organization, $intent);

            return $row;
        });

        return response()->json(['data' => $row]);
    }

    private function lock(Request $request, int $organization, string $intent, string $permission): object
    {
        DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
        $this->authorize($request, $organization, $permission);
        $row = DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)->lockForUpdate()->first();
        abort_unless($row, 404);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);

        return $row;
    }

    private function authorize(Request $request, int $organization, string $permission): void
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        Access::requirePermission($request->user(), $organization, $permission);
    }

    private function configured(object $row): void
    {
        abort_if($row->released_at !== null, 409, 'Network reservation was released.');
        abort_unless(DB::table('subscriptions')->where('organization_id', $row->organization_id)->where('id', $row->subscription_id)->whereIn('status', ['pending_installation', 'active'])->exists(), 409);
        if (CircuitAccess::applies($row)) {
            try {
                CircuitAccess::configuration($row);
            } catch (RuntimeException) {
                abort(409, 'Trusted dedicated circuit capability has not been verified.');
            }
        }
        abort_if($row->auth_authority === 'radius' && (config('network.targets')[$row->nas_id]['radius_authority_verified'] ?? false) !== true, 409, 'RADIUS authority lab verification required.');
        try {
            Ipv6Delegation::configured($row);
            Provisioning::router($row->organization_id, $row->nas_id);
        } catch (RuntimeException) {
            abort(503);
        }
    }
}
