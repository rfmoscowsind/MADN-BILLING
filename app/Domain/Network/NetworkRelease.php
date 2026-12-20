<?php

namespace App\Domain\Network;

use App\Domain\Identity\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class NetworkRelease
{
    /** A disabled historical identity is not an address reservation after confirmed release. */
    public static function releasedProjection(object $next, string $username): ?object
    {
        return DB::table('network_intents as i')->join('network_release_events as r', function ($join): void {
            $join->on('r.organization_id', '=', 'i.organization_id')->on('r.intent_id', '=', 'i.id')
                ->on('r.id', '=', 'i.release_reference')->on('r.intent_version', '=', 'i.version');
        })->where('i.organization_id', $next->organization_id)->where('i.nas_id', $next->nas_id)
            ->where('i.ip_address', $next->ip_address)->where('i.pppoe_username', $username)
            ->whereNotNull('i.released_at')->where('i.desired_state', 'disabled')
            ->where('i.applied_state', 'disabled')->whereColumn('i.applied_version', 'i.version')->first(['i.*']);
    }

    /** Invoked by approved lifecycle finalization, never by ordinary disconnect or leave. */
    public static function confirmAndRelease(int $organization, string $subscription, int $expectedIntentVersion, string $terminationId, string $actorId): array
    {
        return DB::transaction(function () use ($organization, $subscription, $expectedIntentVersion, $terminationId, $actorId): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $subscriptionRow = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            if (! $subscriptionRow || ! in_array($subscriptionRow->status, ['cancelled', 'terminating', 'terminated'], true)) {
                throw new RuntimeException('approved_lifecycle_required');
            }
            $intent = DB::table('network_intents')->where('organization_id', $organization)
                ->where('subscription_id', $subscription)->lockForUpdate()->first();
            if (! $intent) {
                if (DB::table('observed_network_bindings')->where('organization_id', $organization)
                    ->where('subscription_id', $subscription)->whereNull('released_at')->exists()) {
                    throw new RuntimeException('external_deprovision_not_verified');
                }

                return ['status' => 'no_network_identity', 'release_id' => null];
            }
            if ($intent->released_at !== null) {
                $event = DB::table('network_release_events')->where('organization_id', $organization)
                    ->where('intent_id', $intent->id)->where('termination_id', $terminationId)->first();
                if (! $event || $event->intent_version !== $expectedIntentVersion) {
                    throw new RuntimeException('network_release_conflict');
                }

                return ['status' => 'released', 'release_id' => $event->id];
            }
            $unwritten = $intent->version === 1 && $intent->applied_version === 0 && $intent->activation_verified_at === null
                && ! DB::table('network_credentials')->where('organization_id', $organization)->where('intent_id', $intent->id)->exists()
                && ! DB::table('provisioning_outbox')->where('organization_id', $organization)->where('intent_id', $intent->id)
                    ->where(fn ($query) => $query->where('status', '<>', 'blocked')->orWhere('attempts', '>', 0))->exists()
                && ! DB::table('observed_network_bindings')->where('organization_id', $organization)->where('subscription_id', $subscription)->whereNull('released_at')->exists();
            if (! $unwritten && ($intent->version !== $expectedIntentVersion || $intent->desired_state !== 'disabled'
                || $intent->applied_state !== 'disabled' || $intent->applied_version !== $intent->version
                || $intent->applied_version < 1)) {
                throw new RuntimeException('network_deprovision_not_verified');
            }
            if ($intent->version !== $expectedIntentVersion || $intent->desired_state !== 'disabled') {
                throw new RuntimeException('network_deprovision_not_verified');
            }
            $targets = DB::table('provisioning_outbox')->where('organization_id', $organization)
                ->where('intent_id', $intent->id)->where('version', $intent->version)
                ->where('status', 'applied')->where('reason', 'readback_verified')->pluck('target')->sort()->values()->all();
            if (! $unwritten && $targets !== ['mikrotik_local', 'radius']) {
                throw new RuntimeException('network_deprovision_not_verified');
            }
            // Fresh independent readback immediately precedes inventory release.
            // This call never changes either authenticator or disconnects a session.
            if (! $unwritten) {
                if (CircuitAccess::applies($intent)) {
                    CircuitAccess::router($intent)->assertDisabled($intent);
                    CircuitAccess::assertMirrorDisabled($intent);
                } else {
                    Provisioning::router($organization, $intent->nas_id)->assertDisabled($intent);
                    (new RadiusProjection)->assertDisabled($intent);
                }
            }
            $id = (string) Str::uuid();
            $prefixes = DB::table('ipv6_reservations')->where('organization_id', $organization)
                ->where('intent_id', $intent->id)->whereNull('released_at')->pluck('network')->all();
            $resources = ['ipv4' => $intent->ip_address, 'ipv6' => $prefixes, 'mode' => $intent->access_mode,
                'verification' => $unwritten ? 'never_projected' : 'live_disabled_readback'];
            DB::table('network_release_events')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription,
                'intent_id' => $intent->id, 'intent_version' => $intent->version, 'termination_id' => $terminationId,
                'confirmed_by' => $actorId, 'released_resources' => json_encode($resources, JSON_THROW_ON_ERROR), 'verified_at' => now(),
            ]);
            DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent->id)
                ->update(['released_at' => now(), 'release_reference' => $id]);
            DB::table('ipv6_reservations')->where('organization_id', $organization)->where('intent_id', $intent->id)
                ->whereNull('released_at')->update(['released_at' => now(), 'release_reference' => $id]);
            DB::table('observed_network_bindings')->where('organization_id', $organization)->where('subscription_id', $subscription)
                ->whereNull('released_at')->update(['released_at' => now(), 'updated_at' => now()]);
            Audit::record('network.reservations_released', $actorId, $organization, $intent->id,
                ['version' => $intent->version, 'release_id' => $id, 'termination_id' => $terminationId]);

            return ['status' => 'released', 'release_id' => $id];
        });
    }
}
