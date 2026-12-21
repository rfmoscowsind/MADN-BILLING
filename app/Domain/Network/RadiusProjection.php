<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RadiusProjection
{
    public function assertDisabled(object $intent): void
    {
        $db = DB::connection('aaa');
        if ($db->getDatabaseName() === DB::connection()->getDatabaseName()) {
            throw new RuntimeException('aaa_must_be_separate_database');
        }
        $owner = $db->table('madn_managed_identities')->where('username', $intent->pppoe_username)->first();
        $reject = $db->table('radcheck')->where('username', $intent->pppoe_username)->where('attribute', 'Auth-Type')->get(['op', 'value']);
        if (! $owner || $owner->intent_id !== $intent->id || $owner->version !== $intent->version
            || $reject->count() !== 1 || $reject[0]->op !== ':=' || $reject[0]->value !== 'Reject') {
            throw new RuntimeException('radius_disabled_readback_failed');
        }
    }

    public function apply(object $intent, string $password, string $group, bool $disabled): void
    {
        $db = DB::connection('aaa');
        if ($db->getDatabaseName() === DB::connection()->getDatabaseName()) {
            throw new RuntimeException('aaa_must_be_separate_database');
        }
        $db->transaction(function () use ($db, $intent, $password, $group, $disabled): void {
            Ipv6Delegation::configured($intent);
            $name = $intent->pppoe_username;
            // Serialize the username across workers, even before its ownership row exists.
            $db->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['madn:'.$name]);
            $dynamic = ($intent->access_mode ?? 'pppoe_fixed') === 'pppoe_dynamic';
            if (! $dynamic) {
                $db->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['madn-ip:'.$intent->ip_address]);
                $conflicts = $db->table('radreply')->where('attribute', 'Framed-IP-Address')->where('value', $intent->ip_address)->where('username', '<>', $name)->pluck('username');
                foreach ($conflicts as $conflict) {
                    $released = NetworkRelease::releasedProjection($intent, $conflict);
                    if (! $released) {
                        throw new RuntimeException('radius_address_conflict');
                    }
                    $this->assertDisabled($released);
                }
            }
            if ($db->table('radgroupreply')->where('groupname', $group)->whereIn('attribute', ['Framed-IP-Address', 'Framed-Pool'])->exists()) {
                throw new RuntimeException('radius_group_address_override');
            }
            $owned = $db->table('madn_managed_identities')->where('username', $name)->lockForUpdate()->first();
            if ($owned && ($owned->intent_id !== $intent->id || $owned->version > $intent->version)) {
                throw new RuntimeException('radius_owner_conflict');
            }
            // A core readback receipt rules out treating a lost projection as first creation.
            if (($intent->applied_version ?? 0) === $intent->version && (! $owned || $owned->version !== $intent->version)) {
                throw new RuntimeException('radius_projection_drift');
            }
            if (! $owned) {
                foreach (['radcheck', 'radreply', 'radusergroup'] as $table) {
                    if ($db->table($table)->where('username', $name)->exists()) {
                        throw new RuntimeException('unmanaged_radius_identity');
                    }
                }
            }
            if (! $db->table('radgroupreply')->where('groupname', $group)->exists()
                && ! $db->table('radgroupcheck')->where('groupname', $group)->exists()) {
                throw new RuntimeException('radius_group_not_found');
            }
            $checks = [['username' => $name, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => $password]];
            if ($disabled) {
                $checks[] = ['username' => $name, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject'];
            }
            $replies = [['username' => $name, 'attribute' => $dynamic ? 'Framed-Pool' : 'Framed-IP-Address', 'op' => ':=', 'value' => $dynamic ? $intent->dynamic_pool : $intent->ip_address]];
            if (! empty($intent->ipv6_pd_prefix)) {
                // Prefixes can overlap at different lengths, so a username lock
                // alone does not serialize concurrent reservations in AAA.
                $db->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['madn-ipv6-prefix']);
                $aaaPrefixes = $db->table('radreply')->where('attribute', 'Delegated-IPv6-Prefix')->where('username', '<>', $name)
                    ->get(['username', 'value']);
                foreach ($aaaPrefixes as $prefix) {
                    if (! Ipv6Delegation::overlaps($prefix->value, $intent->ipv6_pd_prefix)) {
                        continue;
                    }
                    $released = DB::table('network_intents as i')->join('ipv6_reservations as r', function ($join): void {
                        $join->on('r.organization_id', '=', 'i.organization_id')->on('r.intent_id', '=', 'i.id');
                    })->where('i.organization_id', $intent->organization_id)->where('i.nas_id', $intent->nas_id)
                        ->where('i.pppoe_username', $prefix->username)->whereNotNull('i.released_at')->whereNotNull('r.released_at')
                        ->where('r.network', $prefix->value)->where('i.applied_state', 'disabled')->first(['i.*']);
                    if (! $released) {
                        throw new RuntimeException('radius_ipv6_prefix_conflict');
                    }
                    $this->assertDisabled($released);
                }
                if ($db->table('radgroupreply')->where('groupname', $group)->whereIn('attribute', ['Delegated-IPv6-Prefix', 'Framed-IPv6-Prefix', 'Framed-IPv6-Pool', 'Mikrotik-Delegated-IPv6-Pool', 'Mikrotik-Group'])->exists()) {
                    throw new RuntimeException('radius_group_ipv6_override');
                }
                $mapping = DB::table('network_profile_mappings')->where('organization_id', $intent->organization_id)->where('id', $intent->mapping_id)->first();
                $profile = $intent->desired_state === 'restricted' ? (config('network.targets')[$intent->nas_id]['restricted_local_profile'] ?? '') : ($mapping->local_profile ?? '');
                if ($profile === '') {
                    throw new RuntimeException('ipv6_profile_not_mapped');
                }
                if (! $disabled && $intent->desired_state === 'enabled') {
                    $replies[] = ['username' => $name, 'attribute' => 'Delegated-IPv6-Prefix', 'op' => ':=', 'value' => $intent->ipv6_pd_prefix];
                }
                $replies[] = ['username' => $name, 'attribute' => 'Mikrotik-Group', 'op' => ':=', 'value' => $profile];
            }
            $groups = [['username' => $name, 'groupname' => $group, 'priority' => 1]];
            if ($owned && $owned->version === $intent->version) {
                // A retry may verify a prior successful target write. It must not
                // silently repair externally changed rows at the same version.
                foreach (['radcheck' => $checks, 'radreply' => $replies, 'radusergroup' => $groups] as $table => $rows) {
                    $actual = $db->table($table)->where('username', $name)->get(array_keys($rows[0]))->map(fn ($row) => (array) $row)->all();
                    if (count($actual) !== count($rows) || array_diff(array_map('serialize', $rows), array_map('serialize', $actual))) {
                        throw new RuntimeException('radius_projection_drift');
                    }
                }

                return;
            }
            foreach (['radcheck' => $checks, 'radreply' => $replies, 'radusergroup' => $groups] as $table => $rows) {
                $db->table($table)->where('username', $name)->delete();
                $db->table($table)->insert($rows);
                $actual = $db->table($table)->where('username', $name)->get(array_keys($rows[0]))->map(fn ($row) => (array) $row)->all();
                if (count($actual) !== count($rows) || array_diff(array_map('serialize', $rows), array_map('serialize', $actual))) {
                    throw new RuntimeException('radius_readback_mismatch');
                }
            }
            $db->table('madn_managed_identities')->updateOrInsert(['username' => $name], ['intent_id' => $intent->id, 'version' => $intent->version]);
        });
    }
}
