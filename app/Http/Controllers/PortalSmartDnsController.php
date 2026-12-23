<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\PortalAccess;
use App\Domain\Network\SmartDnsPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class PortalSmartDnsController
{
    public function show(Request $request, string $binding, string $subscription): JsonResponse
    {
        [$org, $sub] = $this->service($request, $binding, $subscription);
        $profile = DB::table('dns_profiles')->where('organization_id', $org)->where('subscription_id', $sub)->first();
        $resolvers = DB::table('dns_resolvers')->where('organization_id', $org)->where('enabled', true)->count();
        $meta = ['resolvers_enabled' => $resolvers, 'modes' => SmartDnsPolicy::MODES];
        if (! $profile) {
            return response()->json(['data' => null, 'meta' => [...$meta, 'reason' => 'not_configured']]);
        }

        return response()->json(['data' => $this->payload($profile), 'meta' => [...$meta, 'reason' => $resolvers === 0 ? 'no_resolver' : null]]);
    }

    public function update(Request $request, string $binding, string $subscription): JsonResponse
    {
        [$org, $sub] = $this->service($request, $binding, $subscription);
        $data = $request->validate(['mode' => ['required', Rule::in(SmartDnsPolicy::MODES)], 'enabled' => ['sometimes', 'boolean']]);
        $enabled = (bool) ($data['enabled'] ?? true);
        [$profile, $created] = DB::transaction(function () use ($request, $org, $sub, $data, $enabled): array {
            DB::table('organizations')->where('id', $org)->lockForUpdate()->first();
            $profile = DB::table('dns_profiles')->where('organization_id', $org)->where('subscription_id', $sub)->lockForUpdate()->first();
            $now = now();
            if (! $profile) {
                $id = (string) Str::uuid();
                DB::table('dns_profiles')->insert([
                    'id' => $id, 'organization_id' => $org, 'subscription_id' => $sub,
                    'mode' => $data['mode'], 'enabled' => $enabled, 'version' => 1,
                    'source_identity' => SmartDnsPolicy::sourceIdentity($org, $sub), 'sync_state' => 'pending',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $profile = DB::table('dns_profiles')->where('id', $id)->first();
                $this->ensurePendingSyncs($org, $profile, 1);
                Audit::record('dns.profile.created', $request->user()->id, $org, $id, ['mode' => $data['mode'], 'version' => 1, 'source' => 'portal']);

                return [$profile, true];
            }
            $changed = $profile->mode !== $data['mode'] || (bool) $profile->enabled !== $enabled;
            if ($changed) {
                DB::table('dns_profile_syncs')->where('organization_id', $org)->where('dns_profile_id', $profile->id)
                    ->where('version', $profile->version)->where('state', '!=', 'drift')
                    ->update(['state' => 'drift', 'last_error' => 'profile version changed', 'updated_at' => $now]);
                DB::table('dns_profiles')->where('id', $profile->id)->update([
                    'mode' => $data['mode'], 'enabled' => $enabled, 'version' => $profile->version + 1,
                    'sync_state' => 'pending', 'synced_version' => null, 'last_synced_at' => null,
                    'last_error' => null, 'updated_at' => $now,
                ]);
                $profile = DB::table('dns_profiles')->where('id', $profile->id)->first();
                $this->ensurePendingSyncs($org, $profile, (int) $profile->version);
                Audit::record('dns.profile.updated', $request->user()->id, $org, $profile->id,
                    ['mode' => $data['mode'], 'enabled' => $enabled, 'version' => $profile->version, 'source' => 'portal']);
            }

            return [DB::table('dns_profiles')->where('id', $profile->id)->first(), false];
        });
        $resolvers = DB::table('dns_resolvers')->where('organization_id', $org)->where('enabled', true)->count();

        return response()->json(['data' => [...$this->payload($profile), 'reason' => $resolvers === 0 ? 'no_resolver' : null]], $created ? 201 : 200);
    }

    private function service(Request $request, string $binding, string $subscription): array
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $org = (int) $account->organization_id;
        $owned = DB::table('subscriptions')->where('organization_id', $org)
            ->where('customer_id', $account->customer_id)->where('id', $subscription)->exists();
        abort_unless($owned, 404);

        return [$org, $subscription];
    }

    private function payload(object $profile): array
    {
        return ['id' => $profile->id, 'subscription_id' => $profile->subscription_id, 'mode' => $profile->mode,
            'enabled' => (bool) $profile->enabled, 'version' => (int) $profile->version, 'sync_state' => $profile->sync_state,
            'synced_version' => $profile->synced_version, 'last_synced_at' => $profile->last_synced_at,
            'last_error' => $profile->last_error, 'updated_at' => $profile->updated_at];
    }

    private function ensurePendingSyncs(int $organization, object $profile, int $version): void
    {
        $policy = SmartDnsPolicy::forMode($profile->mode);
        $digest = SmartDnsPolicy::digest($policy);
        foreach (DB::table('dns_resolvers')->where('organization_id', $organization)->where('enabled', true)->pluck('id') as $resolver) {
            DB::table('dns_profile_syncs')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'organization_id' => $organization, 'dns_profile_id' => $profile->id,
                'resolver_id' => $resolver, 'version' => $version, 'state' => 'pending',
                'applied_policy' => json_encode($policy, JSON_THROW_ON_ERROR), 'digest' => $digest,
                'attempted_at' => now(), 'applied_at' => null, 'last_error' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
