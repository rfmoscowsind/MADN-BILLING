<?php

namespace App\Domain\Network;

use App\Domain\Billing\RecurringBilling;
use App\Domain\Billing\ServiceHolds;
use App\Domain\Billing\SubscriptionChanges;
use App\Domain\Billing\TriPay;
use App\Domain\Identity\Audit;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class Provisioning
{
    public static function router(int $organization, string $nas, bool $readOnly = false): RouterOs
    {
        $config = config('network.targets')[$nas] ?? null;
        if ((! config('network.enabled') && (! $readOnly || ! config('network.discovery_enabled'))) || (int) config('network.organization_id') !== $organization || ! is_array($config)) {
            throw new RuntimeException('adapter_not_configured');
        }

        return new RouterOs($config);
    }

    public static function online(object $intent): bool
    {
        return CircuitAccess::applies($intent) ? CircuitAccess::router($intent)->online($intent)
            : self::router($intent->organization_id, $intent->nas_id)->online($intent);
    }

    public static function queue(object $intent): void
    {
        foreach (['mikrotik_local', 'radius'] as $target) {
            DB::table('provisioning_outbox')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $intent->organization_id, 'intent_id' => $intent->id,
                'version' => $intent->version, 'target' => $target, 'status' => 'pending', 'reason' => 'queued',
                'available_at' => now(), 'created_at' => now(),
            ]);
        }
    }

    public function sync(int $organization, int $limit = 20): array
    {
        if (! config('network.enabled') || (int) config('network.organization_id') !== $organization) {
            throw new RuntimeException('provisioning_disabled');
        }
        $profiles = ManagedNetworkProfiles::sync($organization, $limit);
        $ids = DB::table('provisioning_outbox')->where('organization_id', $organization)
            ->whereIn('status', ['pending', 'failed'])->where('available_at', '<=', now())
            ->distinct()->limit($limit)->pluck('intent_id');
        $counts = ['applied' => $profiles['applied'], 'failed' => $profiles['failed'], 'activated' => 0, 'restored' => 0];
        foreach ($ids as $id) {
            $version = null;
            try {
                // shortcut: serialize bounded network I/O per org; replace with per-intent fenced leases before scale rollout.
                DB::transaction(function () use ($organization, $id, &$version, &$counts): void {
                    DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
                    $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
                    if (! $intent || $intent->released_at !== null) {
                        return;
                    }
                    $version = $intent->version;
                    if ($intent->desired_state === 'enabled' && TriPay::disputed($organization, $intent->subscription_id)) {
                        throw new RuntimeException('provider_reversal_review');
                    }
                    $jobs = DB::table('provisioning_outbox')->where('organization_id', $organization)->where('intent_id', $id);
                    (clone $jobs)->where('version', '<', $version)->whereIn('status', ['pending', 'failed'])->update(['status' => 'superseded', 'reason' => 'newer_version']);
                    $current = (clone $jobs)->where('version', $version);
                    if (! (clone $current)->whereIn('status', ['pending', 'failed'])->where('available_at', '<=', now())->exists()) {
                        return;
                    }
                    if (CircuitAccess::applies($intent)) {
                        $mapping = DB::table('network_profile_mappings')->where('organization_id', $organization)->where('id', $intent->mapping_id)->first();
                        if (! $mapping) {
                            throw new RuntimeException('missing_circuit_mapping');
                        }
                        $circuit = CircuitAccess::router($intent);
                        CircuitAccess::applyMirror($intent);
                        $circuit->apply($intent, $mapping);
                    } else {
                        $router = self::router($organization, $intent->nas_id);
                        $ciphertext = DB::table('network_credentials')->where('organization_id', $organization)->where('intent_id', $id)->value('ciphertext');
                        if (! $ciphertext) {
                            throw new RuntimeException('missing_network_credential');
                        }
                        $password = Crypt::decryptString($ciphertext);
                        $mapping = DB::table('network_profile_mappings')->where('organization_id', $organization)->where('id', $intent->mapping_id)->first();
                        $config = config('network.targets')[$intent->nas_id];
                        if ($intent->auth_authority === 'radius' && ($config['radius_authority_verified'] ?? false) !== true) {
                            throw new RuntimeException('radius_authority_not_verified');
                        }
                        $restricted = $intent->desired_state === 'restricted';
                        $localProfile = $restricted ? ($config['restricted_local_profile'] ?? null) : $mapping->local_profile;
                        $radiusGroup = $restricted ? ($config['restricted_radius_group'] ?? null) : $mapping->radius_group;
                        if (! $localProfile || ! $radiusGroup) {
                            throw new RuntimeException('missing_restricted_profile');
                        }
                        $localDisabled = $intent->desired_state === 'disabled' || $intent->auth_authority !== 'local';
                        $radiusDisabled = $intent->desired_state === 'disabled' || $intent->auth_authority !== 'radius';
                        $router->assertAddressAvailable($intent);
                        $radius = new RadiusProjection;
                        // Always deny the non-authoritative authenticator first; never enable both.
                        if ($intent->auth_authority === 'local') {
                            $radius->apply($intent, $password, $radiusGroup, $radiusDisabled);
                            $router->apply($intent, $password, $localProfile, $localDisabled);
                        } else {
                            $router->apply($intent, $password, $localProfile, $localDisabled);
                            $radius->apply($intent, $password, $radiusGroup, $radiusDisabled);
                        }
                        $planChange = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('intent_id', $id)
                            ->where(function ($change) use ($intent, $version): void {
                                $change->where(fn ($forward) => $forward->where('status', 'network_pending')->where('intent_version', '<=', $version))
                                    ->orWhere(fn ($rollback) => $rollback->where('status', 'rollback_pending')->where('rollback_intent_version', '<=', $version)
                                        ->where('rollback_mapping_id', $intent->mapping_id));
                            })->exists();
                        if (($planChange || ! empty($intent->ipv6_pd_prefix)) && $intent->applied_version > 0 && $intent->applied_version < $version) {
                            $router->disconnectVerified($intent);
                            DB::table('network_intents')->where('organization_id', $organization)->where('id', $id)->update(['session_not_before' => now()]);
                        } elseif ($intent->applied_version > 0 && in_array($intent->applied_state, ['enabled', 'restricted'], true)
                            && $intent->applied_state !== $intent->desired_state) {
                            $router->disconnectVerified($intent);
                        }
                        if ($intent->desired_state === 'disabled') {
                            // The receipt timestamp is later used as confirmed service
                            // shutdown evidence. A write acknowledgement alone is not
                            // sufficient while an old PPP session remains active.
                            $router->assertDisabled($intent);
                            $radius->assertDisabled($intent);
                        } elseif ($intent->desired_state === 'restricted' && ! empty($intent->ipv6_pd_prefix)) {
                            $router->assertNoIpv6Delegation($intent);
                        }
                    }
                    (clone $current)->update(['status' => 'applied', 'reason' => 'readback_verified', 'applied_at' => now(), 'attempts' => DB::raw('attempts + 1')]);
                    DB::table('network_intents')->where('organization_id', $organization)->where('id', $id)
                        ->update(['applied_version' => $version, 'applied_state' => $intent->desired_state, 'applied_at' => now()]);
                    if ($intent->activation_verified_at) {
                        ServiceHolds::applied($intent);
                    }
                    Audit::record('network.projection_applied', null, $organization, $id, ['version' => $version]);
                    $counts['applied']++;
                });
            } catch (Throwable) {
                // Avoid leaking HTTP credentials or SQL bindings into the outbox or logs.
                if ($version !== null) {
                    DB::table('provisioning_outbox')->where('organization_id', $organization)->where('intent_id', $id)
                        ->where('version', $version)->whereIn('status', ['pending', 'failed'])
                        ->update(['status' => 'failed', 'reason' => 'adapter_or_readback_failed', 'attempts' => DB::raw('attempts + 1'), 'available_at' => now()->addMinutes(2)]);
                }
                $counts['failed']++;
            }
        }
        $pending = DB::table('network_intents')->where('organization_id', $organization)->whereNull('released_at')->where('desired_state', 'enabled')
            ->whereColumn('applied_version', 'version')->whereNotNull('installation_confirmed_at')
            ->where(function ($query): void {
                $query->whereNull('activation_verified_at')->orWhere(fn ($ipv6) => $ipv6->whereNotNull('ipv6_pd_prefix')->whereNull('ipv6_observed_at'))->orWhereExists(function ($pause): void {
                    $pause->selectRaw('1')->from('billing_pauses')->whereColumn('billing_pauses.organization_id', 'network_intents.organization_id')
                        ->whereColumn('billing_pauses.subscription_id', 'network_intents.subscription_id')->whereNull('end_on');
                })->orWhereExists(function ($change): void {
                    $change->selectRaw('1')->from('subscription_plan_changes')->whereColumn('subscription_plan_changes.organization_id', 'network_intents.organization_id')
                        ->whereColumn('subscription_plan_changes.intent_id', 'network_intents.id')
                        ->where(function ($pending): void {
                            $pending->where(fn ($forward) => $forward->where('subscription_plan_changes.status', 'network_pending')
                                ->whereColumn('subscription_plan_changes.intent_version', '<=', 'network_intents.version'))
                                ->orWhere(fn ($rollback) => $rollback->where('subscription_plan_changes.status', 'rollback_pending')
                                    ->whereColumn('subscription_plan_changes.rollback_intent_version', '<=', 'network_intents.version')
                                    ->whereColumn('subscription_plan_changes.rollback_mapping_id', 'network_intents.mapping_id'));
                        });
                });
            })->orderBy('id')->limit($limit)->get(['id']);
        foreach ($pending as $record) {
            $id = $record->id;
            try {
                DB::transaction(function () use ($organization, $id, &$counts): void {
                    DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
                    $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
                    if (! $intent || $intent->desired_state !== 'enabled' || $intent->applied_version !== $intent->version
                        || ! $intent->installation_confirmed_at || TriPay::disputed($organization, $intent->subscription_id)
                        || ! self::online($intent)) {
                        return;
                    }
                    if (! empty($intent->ipv6_pd_prefix)) {
                        DB::table('network_intents')->where('organization_id', $organization)->where('id', $id)->update(['ipv6_observed_at' => now()]);
                    }
                    $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $intent->subscription_id)->lockForUpdate()->first();
                    if ($intent->activation_verified_at) {
                        SubscriptionChanges::verified($intent);
                        if ($sub && $sub->status === 'active' && ! ServiceHolds::open($organization, $sub->id)->exists()
                            && DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $sub->id)->whereNull('end_on')->exists()) {
                            ServiceHolds::restored($intent);
                            $counts['restored']++;
                        }

                        return;
                    }
                    if (! $sub || $sub->status !== 'pending_installation') {
                        return;
                    }
                    RecurringBilling::enroll($sub, $intent);
                    DB::table('subscriptions')->where('organization_id', $organization)->where('id', $sub->id)
                        ->update(['status' => 'active', 'activation_intent_id' => $id, 'activated_at' => now(), 'updated_at' => now()]);
                    DB::table('network_intents')->where('organization_id', $organization)->where('id', $id)->update(['activation_verified_at' => now()]);
                    Audit::record('subscription.activation_verified', null, $organization, $sub->id, ['intent_id' => $id]);
                    $counts['activated']++;
                });
            } catch (Throwable) {
                $counts['failed']++;
            }
        }

        return $counts;
    }
}
