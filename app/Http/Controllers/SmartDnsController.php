<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\SmartDnsPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class SmartDnsController
{
    public function showProfile(Request $request, int $organization, string $subscription): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        $this->subscription($organization, $subscription);
        $profile = DB::table('dns_profiles')->where('organization_id', $organization)->where('subscription_id', $subscription)->first();

        return response()->json(['data' => $profile ? $this->profilePayload($profile, $organization) : null,
            'meta' => ['reason' => $profile ? null : 'not_configured']]);
    }

    public function saveProfile(Request $request, int $organization, string $subscription): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'dns.manage');
        $data = $request->validate(['mode' => ['required', Rule::in(SmartDnsPolicy::MODES)], 'enabled' => ['required', 'boolean']]);
        $result = DB::transaction(function () use ($request, $organization, $subscription, $data): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            $this->subscription($organization, $subscription, true);
            $profile = DB::table('dns_profiles')->where('organization_id', $organization)->where('subscription_id', $subscription)->lockForUpdate()->first();
            $now = now();
            if (! $profile) {
                $id = (string) Str::uuid();
                DB::table('dns_profiles')->insert(['id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription,
                    'mode' => $data['mode'], 'enabled' => $data['enabled'], 'version' => 1,
                    'source_identity' => SmartDnsPolicy::sourceIdentity($organization, $subscription), 'sync_state' => 'pending',
                    'created_at' => $now, 'updated_at' => $now]);
                $profile = DB::table('dns_profiles')->where('id', $id)->first();
                $this->ensurePendingSyncs($organization, $profile, 1);
                Audit::record('dns.profile.created', $request->user()->id, $organization, $id, ['mode' => $data['mode'], 'version' => 1]);
                $created = true;
            } else {
                $changed = $profile->mode !== $data['mode'] || (bool) $profile->enabled !== $data['enabled'];
                if ($changed) {
                    DB::table('dns_profile_syncs')->where('organization_id', $organization)->where('dns_profile_id', $profile->id)
                        ->where('version', $profile->version)->where('state', '!=', 'drift')
                        ->update(['state' => 'drift', 'last_error' => 'profile version changed', 'updated_at' => $now]);
                    DB::table('dns_profiles')->where('id', $profile->id)->update(['mode' => $data['mode'], 'enabled' => $data['enabled'],
                        'version' => $profile->version + 1, 'sync_state' => 'pending', 'synced_version' => null,
                        'last_synced_at' => null, 'last_error' => null, 'updated_at' => $now]);
                    Audit::record('dns.profile.updated', $request->user()->id, $organization, $profile->id,
                        ['mode' => $data['mode'], 'enabled' => $data['enabled'], 'version' => $profile->version + 1]);
                }
                $profile = DB::table('dns_profiles')->where('id', $profile->id)->first();
                if ($changed) $this->ensurePendingSyncs($organization, $profile, (int) $profile->version);
                $created = false;
            }

            return [$profile, $created];
        });

        return response()->json(['data' => $this->profilePayload($result[0], $organization)], $result[1] ? 201 : 200);
    }

    public function reconcile(Request $request, int $organization, string $subscription): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'dns.manage');
        $profile = DB::transaction(function () use ($request, $organization, $subscription): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
            $this->subscription($organization, $subscription, true);
            $profile = DB::table('dns_profiles')->where('organization_id', $organization)->where('subscription_id', $subscription)->lockForUpdate()->first();
            abort_unless($profile, 404);
            $identity = SmartDnsPolicy::sourceIdentity($organization, $subscription);
            if ($identity !== $profile->source_identity) {
                DB::table('dns_profile_syncs')->where('organization_id', $organization)->where('dns_profile_id', $profile->id)
                    ->where('state', '!=', 'drift')->update(['state' => 'drift', 'last_error' => 'source identity changed', 'updated_at' => now()]);
                DB::table('dns_profiles')->where('id', $profile->id)->update(['source_identity' => $identity, 'version' => $profile->version + 1,
                    'sync_state' => 'pending', 'synced_version' => null, 'last_synced_at' => null,
                    'last_error' => 'source identity changed', 'updated_at' => now()]);
                Audit::record('dns.profile.source_identity_changed', $request->user()->id, $organization, $profile->id,
                    ['version' => $profile->version + 1]);
            } else {
                Audit::record('dns.profile.reconciled', $request->user()->id, $organization, $profile->id, ['version' => $profile->version]);
            }
            return DB::table('dns_profiles')->where('id', $profile->id)->first();
        });

        return response()->json(['data' => $this->profilePayload($profile, $organization)]);
    }

    public function profiles(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'dns.read');
        $filters = $request->validate(['sync_state' => ['sometimes', Rule::in(['pending', 'synced', 'drift', 'failed'])],
            'mode' => ['sometimes', Rule::in(SmartDnsPolicy::MODES)]]);
        $query = DB::table('dns_profiles')->where('organization_id', $organization)
            ->whereIn('subscription_id', MembershipScope::subscriptionIds($request->user(), $organization));
        foreach ($filters as $key => $value) $query->where($key, $value);
        $page = $query->orderBy('subscription_id')->paginate(50);
        $page->getCollection()->transform(fn ($profile) => $this->profilePayload($profile, $organization));
        return response()->json(['data' => $page]);
    }

    public function resolvers(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'dns.read');
        return response()->json(['data' => DB::table('dns_resolvers')->where('organization_id', $organization)->orderBy('role')->orderBy('name')->get()]);
    }

    public function createResolver(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'dns.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:100'],
            'endpoint' => ['required', 'string', 'max:255', 'regex:/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?|\[[0-9A-Fa-f:]+\]):[1-9][0-9]{0,4}$/D'],
            'role' => ['required', Rule::in(['primary', 'secondary'])], 'enabled' => ['required', 'boolean']]);
        $row = DB::transaction(function () use ($request, $organization, $data): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $id = (string) Str::uuid();
            DB::table('dns_resolvers')->insert([...$data, 'id' => $id, 'organization_id' => $organization, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('dns_profiles')->where('organization_id', $organization)->update(['sync_state' => 'pending', 'synced_version' => null, 'last_synced_at' => null, 'updated_at' => now()]);
            foreach (DB::table('dns_profiles')->where('organization_id', $organization)->get() as $profile) {
                $this->ensurePendingSyncs($organization, $profile, (int) $profile->version);
            }
            Audit::record('dns.resolver.created', $request->user()->id, $organization, $id, ['name' => $data['name'], 'role' => $data['role']]);
            return DB::table('dns_resolvers')->where('organization_id', $organization)->where('id', $id)->first();
        });
        return response()->json(['data' => $row], 201);
    }

    public function reportSync(Request $request, int $organization, string $profile): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'dns.manage');
        $data = $request->validate(['resolver_id' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'applied_policy' => ['required', 'array:mode,block_ads,block_security,safe_search,recursion,blocklists'],
            'applied_policy.mode' => ['required', Rule::in(SmartDnsPolicy::MODES)], 'applied_policy.block_ads' => ['required', 'boolean'],
            'applied_policy.block_security' => ['required', 'boolean'], 'applied_policy.safe_search' => ['required', 'boolean'],
            'applied_policy.recursion' => ['required', 'boolean'], 'applied_policy.blocklists' => ['required', 'array', 'list'],
            'applied_policy.blocklists.*' => ['required', Rule::in(['ads', 'security'])], 'digest' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/D']]);
        $profileRow = DB::transaction(function () use ($request, $organization, $profile, $data): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $row = DB::table('dns_profiles')->where('organization_id', $organization)->where('id', $profile)->lockForUpdate()->first();
            abort_unless($row, 404);
            MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
            $resolver = DB::table('dns_resolvers')->where('organization_id', $organization)->where('id', $data['resolver_id'])->lockForUpdate()->first();
            abort_unless($resolver, 404);
            $this->ensurePendingSyncs($organization, $row, (int) $row->version);
            $computed = SmartDnsPolicy::digest($data['applied_policy']);
            abort_unless(hash_equals($computed, $data['digest']), 422, 'Digest kebijakan DNS tidak cocok.');
            $expected = SmartDnsPolicy::digest(SmartDnsPolicy::forMode($row->mode));
            $matches = $data['version'] === (int) $row->version && hash_equals($expected, $computed);
            $state = $matches ? 'synced' : 'drift';
            $existing = DB::table('dns_profile_syncs')->where('dns_profile_id', $profile)->where('resolver_id', $resolver->id)
                ->where('version', $data['version'])->lockForUpdate()->first();
            $now = now();
            if (! $existing || $existing->digest !== $computed || $existing->state !== $state || json_decode($existing->applied_policy, true) != $data['applied_policy']) {
                $values = ['state' => $state, 'applied_policy' => json_encode($data['applied_policy'], JSON_THROW_ON_ERROR), 'digest' => $computed,
                    'attempted_at' => $now, 'applied_at' => $matches ? $now : null, 'last_error' => $matches ? null : 'resolver version or policy differs', 'updated_at' => $now];
                if ($existing) DB::table('dns_profile_syncs')->where('id', $existing->id)->update($values);
                else DB::table('dns_profile_syncs')->insert([...$values, 'id' => (string) Str::uuid(), 'organization_id' => $organization,
                    'dns_profile_id' => $profile, 'resolver_id' => $resolver->id, 'version' => $data['version'], 'created_at' => $now]);
                Audit::record('dns.profile.resolver_reported', $request->user()->id, $organization, $profile,
                    ['resolver_id' => $resolver->id, 'version' => $data['version'], 'state' => $state]);
            }
            $enabled = DB::table('dns_resolvers')->where('organization_id', $organization)->where('enabled', true)->pluck('id')->all();
            $reports = DB::table('dns_profile_syncs')->where('organization_id', $organization)->where('dns_profile_id', $profile)
                ->whereIn('resolver_id', $enabled)->where('version', $row->version)->get();
            if ($enabled === []) {
                $profileState = 'pending'; $syncedVersion = null; $lastSynced = null; $error = null;
            } elseif (count($reports) === count($enabled) && $reports->every(fn ($sync) => $sync->state === 'synced' && hash_equals($expected, $sync->digest))) {
                $profileState = 'synced'; $syncedVersion = $row->version; $lastSynced = $now; $error = null;
            } else {
                $profileState = 'drift'; $syncedVersion = null; $lastSynced = null;
                $error = 'resolver agreement incomplete';
                DB::table('dns_profile_syncs')->where('organization_id', $organization)->where('dns_profile_id', $profile)
                    ->where('version', $row->version)->whereIn('resolver_id', $enabled)->where(function ($q) use ($expected) {
                        $q->where('state', '!=', 'synced')->orWhere('digest', '!=', $expected);
                    })->update(['state' => 'drift', 'last_error' => 'resolver version or policy differs', 'updated_at' => $now]);
            }
            DB::table('dns_profiles')->where('organization_id', $organization)->where('id', $profile)
                ->update(['sync_state' => $profileState, 'synced_version' => $syncedVersion, 'last_synced_at' => $lastSynced,
                    'last_error' => $error, 'updated_at' => $now]);
            return DB::table('dns_profiles')->where('id', $profile)->first();
        });
        return response()->json(['data' => $this->profilePayload($profileRow, $organization)]);
    }

    public function syncs(Request $request, int $organization, string $profile): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'dns.read');
        $row = DB::table('dns_profiles')->where('organization_id', $organization)->where('id', $profile)->first();
        abort_unless($row, 404);
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
        return response()->json(['data' => DB::table('dns_profile_syncs')->where('organization_id', $organization)
            ->where('dns_profile_id', $profile)->orderByDesc('version')->orderBy('resolver_id')->get()]);
    }

    private function ensurePendingSyncs(int $organization, object $profile, int $version): void
    {
        $policy = SmartDnsPolicy::forMode($profile->mode);
        $digest = SmartDnsPolicy::digest($policy);
        foreach (DB::table('dns_resolvers')->where('organization_id', $organization)->where('enabled', true)->pluck('id') as $resolver) {
            DB::table('dns_profile_syncs')->insertOrIgnore(['id' => (string) Str::uuid(), 'organization_id' => $organization,
                'dns_profile_id' => $profile->id, 'resolver_id' => $resolver, 'version' => $version, 'state' => 'pending',
                'applied_policy' => json_encode($policy, JSON_THROW_ON_ERROR), 'digest' => $digest, 'attempted_at' => now(),
                'applied_at' => null, 'last_error' => null, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function profilePayload(object $profile, int $organization): array
    {
        $resolvers = DB::table('dns_resolvers')->where('organization_id', $organization)->where('enabled', true)->count();
        return [...(array) $profile, 'reason' => $resolvers === 0 ? 'no_resolver' : null];
    }

    private function subscription(int $organization, string $id, bool $lock = false): object
    {
        $query = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);
        return $row;
    }
}
