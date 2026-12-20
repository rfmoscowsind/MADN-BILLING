<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RadiusProjection
{
    public function apply(object $intent, string $password, string $group, bool $disabled): void
    {
        $db = DB::connection('aaa');
        if ($db->getDatabaseName() === DB::connection()->getDatabaseName()) {
            throw new RuntimeException('aaa_must_be_separate_database');
        }
        $db->transaction(function () use ($db, $intent, $password, $group, $disabled): void {
            $name = $intent->pppoe_username;
            // Serialize the username across workers, even before its ownership row exists.
            $db->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['madn:'.$name]);
            $dynamic = ($intent->access_mode ?? 'pppoe_fixed') === 'pppoe_dynamic';
            if (! $dynamic) {
                $db->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['madn-ip:'.$intent->ip_address]);
                if ($db->table('radreply')->where('attribute', 'Framed-IP-Address')->where('value', $intent->ip_address)->where('username', '<>', $name)->exists()) {
                    throw new RuntimeException('radius_address_conflict');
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
