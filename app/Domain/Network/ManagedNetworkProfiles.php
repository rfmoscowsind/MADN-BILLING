<?php

namespace App\Domain\Network;

use App\Domain\Identity\Audit;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ManagedNetworkProfiles
{
    public static function rate(string $value): string
    {
        if (! preg_match('/^([1-9][0-9]*)([kM]?)\/([1-9][0-9]*)([kM]?)$/D', $value, $parts)) {
            throw new RuntimeException('unsupported_profile_rate');
        }
        $unit = ['' => 1, 'k' => 1000, 'M' => 1000000];

        return ((int) $parts[1] * $unit[$parts[2]]).'/'.((int) $parts[3] * $unit[$parts[4]]);
    }

    public static function snapshot(object $mapping): array
    {
        $local = Provisioning::router($mapping->organization_id, $mapping->nas_id, true)->profileSnapshot($mapping->local_profile);
        $aaa = self::aaa();
        $checks = $aaa->table('radgroupcheck')->where('groupname', $mapping->radius_group)->orderBy('attribute')->orderBy('id')->get(['attribute', 'op', 'value'])->map(fn ($row) => (array) $row)->all();
        $replies = $aaa->table('radgroupreply')->where('groupname', $mapping->radius_group)->orderBy('attribute')->orderBy('id')->get(['attribute', 'op', 'value'])->map(fn ($row) => (array) $row)->all();
        if (count($checks) > 0 || count($replies) > 1 || ($replies && ($replies[0]['attribute'] !== 'Mikrotik-Rate-Limit' || $replies[0]['op'] !== ':='))) {
            throw new RuntimeException('unsupported_external_profile_attributes');
        }
        if ($replies) {
            $replies[0]['value'] = self::rate($replies[0]['value']);
        }
        $owner = $aaa->table('madn_managed_profiles')->where('groupname', $mapping->radius_group)->first(['organization_id', 'mapping_id', 'version']);
        self::assertUsers($mapping);

        return ['local' => $local, 'radius' => $replies, 'radius_owner' => $owner ? (array) $owner : null];
    }

    private static function assertUsers(object $mapping): void
    {
        $aaa = self::aaa();
        $users = $aaa->table('radusergroup')->where('groupname', $mapping->radius_group)->limit(10001)->pluck('username')->all();
        if (count($users) > 10000 || $aaa->table('radusergroup as u')->leftJoin('madn_managed_identities as i', 'i.username', '=', 'u.username')
            ->where('u.groupname', $mapping->radius_group)->whereNull('i.intent_id')->exists()) {
            throw new RuntimeException('external_profile_has_unmanaged_users');
        }

        if ($users !== [] && DB::table('network_intents')->where('organization_id', $mapping->organization_id)
            ->where('nas_id', $mapping->nas_id)->where('mapping_id', $mapping->id)->whereIn('pppoe_username', $users)->count() !== count(array_unique($users))) {
            throw new RuntimeException('external_profile_has_other_service_users');
        }
    }

    public static function preview(int $organization, string $mappingId, string $mode, string $requestId, string $reason, string $actor): object
    {
        return DB::transaction(function () use ($organization, $mappingId, $mode, $requestId, $reason, $actor): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $old = DB::table('network_profile_operations')->where('organization_id', $organization)->where('request_id', $requestId)->first();
            if ($old) {
                if ($old->mapping_id !== $mappingId || $old->mode !== $mode || $old->reason !== $reason) {
                    throw new RuntimeException('profile_request_conflict');
                }

                return $old;
            }
            $mapping = self::mapping($organization, $mappingId);
            $target = config('network.targets')[$mapping->nas_id] ?? [];
            $gateway = $target['ppp_local_address'] ?? '';
            if (! filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new RuntimeException('profile_gateway_not_configured');
            }
            $product = DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $mapping->product_id)->where('revision', $mapping->product_revision)->first();
            if (! $product || $product->access_type !== 'pppoe') {
                throw new RuntimeException('profile_access_type_unsupported');
            }
            $owned = DB::table('managed_network_profiles')->where('organization_id', $organization)->where('mapping_id', $mappingId)->first();
            if (($mode === 'reconcile') !== ($owned !== null) || ($owned && $owned->version !== $owned->applied_version)) {
                throw new RuntimeException('profile_ownership_conflict');
            }
            $snapshot = self::snapshot($mapping);
            $rate = ($product->upload_kbps * 1000).'/'.($product->download_kbps * 1000);
            $version = $owned ? $owned->version + 1 : 1;
            if ($mode === 'create' && ($snapshot['local'] !== null || $snapshot['radius'] !== [] || $snapshot['radius_owner'] !== null)) {
                throw new RuntimeException('external_profile_already_exists');
            }
            if ($mode === 'adopt' && ($snapshot['local'] === null || $snapshot['radius'] === [] || $snapshot['radius_owner'] !== null
                || $snapshot['local']['rate-limit'] !== $rate || $snapshot['local']['local-address'] !== $gateway
                || $snapshot['radius'][0]['value'] !== $rate || str_contains($snapshot['local']['comment'], 'madn-profile:'))) {
                throw new RuntimeException('external_profile_not_compatible');
            }
            if ($mode === 'reconcile' && ($snapshot['local'] === null || self::ownerTag($snapshot['local']['comment']) !== self::tag($mappingId, $owned->version)
                || ($snapshot['radius_owner']['mapping_id'] ?? null) !== $mappingId || ($snapshot['radius_owner']['organization_id'] ?? null) !== $organization
                || ($snapshot['radius_owner']['version'] ?? null) !== $owned->version)) {
                throw new RuntimeException('profile_ownership_drift');
            }
            $comment = self::tag($mappingId, $version);
            if ($mode === 'adopt' && $snapshot['local']['comment'] !== '') {
                $comment = $snapshot['local']['comment']."\n".$comment;
            } elseif ($mode === 'reconcile') {
                $previous = self::tag($mappingId, $owned->version);
                $comment = substr($snapshot['local']['comment'], 0, -strlen($previous)).$comment;
            }
            $desired = ['name' => $mapping->local_profile, 'rate-limit' => $rate, 'local-address' => $gateway, 'comment' => $comment];
            $id = (string) Str::uuid();
            DB::table('network_profile_operations')->insert(['id' => $id, 'organization_id' => $organization, 'mapping_id' => $mappingId,
                'nas_id' => $mapping->nas_id, 'request_id' => $requestId, 'mode' => $mode, 'version' => $version,
                'desired' => json_encode($desired, JSON_THROW_ON_ERROR), 'preview' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'preview_sha256' => self::digest($snapshot), 'reason' => $reason, 'created_by' => $actor,
                'created_at' => now(), 'expires_at' => now()->addMinutes(15)]);
            Audit::record('network.profile_previewed', $actor, $organization, $id, ['mode' => $mode, 'mapping_id' => $mappingId]);

            return DB::table('network_profile_operations')->where('id', $id)->first();
        });
    }

    public static function confirm(int $organization, string $id, string $digest, string $actor): object
    {
        return DB::transaction(function () use ($organization, $id, $digest, $actor): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $row = DB::table('network_profile_operations')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
            if (! $row || ! hash_equals($row->preview_sha256, $digest)) {
                throw new RuntimeException('profile_preview_conflict');
            }
            if ($row->status !== 'preview') {
                return $row;
            }
            if (now()->gt($row->expires_at)) {
                throw new RuntimeException('profile_preview_expired');
            }
            $mapping = self::mapping($organization, $row->mapping_id);
            if (self::digest(self::snapshot($mapping)) !== $row->preview_sha256) {
                throw new RuntimeException('profile_preview_changed');
            }
            if ($row->mode === 'reconcile') {
                $changed = DB::table('managed_network_profiles')->where('organization_id', $organization)->where('mapping_id', $row->mapping_id)
                    ->where('version', $row->version - 1)->whereColumn('version', 'applied_version')->update(['version' => $row->version]);
                if ($changed !== 1) {
                    throw new RuntimeException('profile_version_conflict');
                }
            } else {
                DB::table('managed_network_profiles')->insert(['mapping_id' => $mapping->id, 'organization_id' => $organization, 'nas_id' => $mapping->nas_id,
                    'local_profile' => $mapping->local_profile, 'radius_group' => $mapping->radius_group, 'version' => $row->version]);
            }
            DB::table('network_profile_operations')->where('id', $id)->update(['status' => 'queued', 'confirmed_by' => $actor, 'confirmed_at' => now(), 'available_at' => now()]);
            Audit::record('network.profile_confirmed', $actor, $organization, $id);

            return DB::table('network_profile_operations')->where('id', $id)->first();
        });
    }

    public static function sync(int $organization, int $limit): array
    {
        $counts = ['applied' => 0, 'failed' => 0];
        $operations = DB::table('network_profile_operations')->where('organization_id', $organization)
            ->whereIn('status', ['queued', 'failed'])->where('available_at', '<=', now())->orderBy('created_at')->limit($limit)->pluck('id');
        foreach ($operations as $id) {
            try {
                DB::transaction(function () use ($organization, $id, &$counts): void {
                    DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
                    $op = DB::table('network_profile_operations')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
                    if (! $op || ! in_array($op->status, ['queued', 'failed'], true) || now()->lt($op->available_at)) {
                        return;
                    }
                    $mapping = self::mapping($organization, $op->mapping_id);
                    if ((config('network.targets')[$mapping->nas_id]['profile_management_verified'] ?? false) !== true) {
                        throw new RuntimeException('profile_management_not_verified');
                    }
                    $desired = json_decode($op->desired, true, 512, JSON_THROW_ON_ERROR);
                    $preview = json_decode($op->preview, true, 512, JSON_THROW_ON_ERROR);
                    $router = Provisioning::router($organization, $mapping->nas_id);
                    $router->applyManagedProfile($mapping, $op, $desired, $preview['local']);
                    self::applyRadius($mapping, $op, $desired['rate-limit'], $preview);
                    DB::table('managed_network_profiles')->where('organization_id', $organization)->where('mapping_id', $mapping->id)
                        ->where('version', $op->version)->update(['applied_version' => $op->version, 'applied_at' => now()]);
                    DB::table('network_profile_operations')->where('id', $id)->update(['status' => 'applied', 'applied_at' => now(), 'last_error' => null, 'attempts' => DB::raw('attempts+1')]);
                    Audit::record('network.profile_applied', null, $organization, $id, ['version' => $op->version]);
                    $counts['applied']++;
                });
            } catch (Throwable) {
                DB::table('network_profile_operations')->where('organization_id', $organization)->where('id', $id)->whereIn('status', ['queued', 'failed'])
                    ->update(['status' => 'failed', 'last_error' => 'profile_adapter_or_readback_failed', 'attempts' => DB::raw('attempts+1'), 'available_at' => now()->addMinutes(2)]);
                $counts['failed']++;
            }
        }

        return $counts;
    }

    private static function applyRadius(object $mapping, object $op, string $rate, array $preview): void
    {
        $aaa = self::aaa();
        $aaa->transaction(function () use ($aaa, $mapping, $op, $rate, $preview): void {
            $aaa->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['madn-profile:'.$mapping->radius_group]);
            self::assertUsers($mapping);
            $owner = $aaa->table('madn_managed_profiles')->where('groupname', $mapping->radius_group)->lockForUpdate()->first();
            $actual = $aaa->table('radgroupreply')->where('groupname', $mapping->radius_group)->orderBy('attribute')->orderBy('id')
                ->get(['attribute', 'op', 'value'])->map(fn ($row) => (array) $row)->all();
            if (count($actual) === 1 && $actual[0]['attribute'] === 'Mikrotik-Rate-Limit') {
                $actual[0]['value'] = self::rate($actual[0]['value']);
            }
            $wanted = [['attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => $rate]];
            if ($aaa->table('radgroupcheck')->where('groupname', $mapping->radius_group)->exists()
                || ($owner && ($owner->organization_id !== $mapping->organization_id || $owner->mapping_id !== $mapping->id || $owner->version > $op->version))) {
                throw new RuntimeException('radius_profile_ownership_conflict');
            }
            if ($owner && $owner->version === $op->version) {
                if ($actual !== $wanted) {
                    throw new RuntimeException('radius_profile_readback_drift');
                }

                return;
            }
            if (self::digest($actual) !== self::digest($preview['radius']) || (($preview['radius_owner'] === null) !== ($owner === null))
                || ($owner && $owner->version !== $op->version - 1)) {
                throw new RuntimeException('radius_profile_preview_changed');
            }
            if ($op->mode !== 'adopt') {
                $aaa->table('radgroupreply')->where('groupname', $mapping->radius_group)->delete();
                $aaa->table('radgroupreply')->insert(['groupname' => $mapping->radius_group, ...$wanted[0]]);
            }
            $aaa->table('madn_managed_profiles')->updateOrInsert(['groupname' => $mapping->radius_group], [
                'organization_id' => $mapping->organization_id, 'mapping_id' => $mapping->id, 'version' => $op->version,
                'adopted' => $op->mode === 'adopt' || ($owner->adopted ?? false), 'updated_at' => now(),
            ]);
            $read = $aaa->table('radgroupreply')->where('groupname', $mapping->radius_group)->get(['attribute', 'op', 'value'])->map(fn ($row) => (array) $row)->all();
            if (count($read) !== 1 || $read[0]['attribute'] !== $wanted[0]['attribute'] || $read[0]['op'] !== ':=' || self::rate($read[0]['value']) !== $rate) {
                throw new RuntimeException('radius_profile_readback_failed');
            }
        });
    }

    public static function tag(string $mapping, int $version): string
    {
        return 'madn-profile:'.$mapping.':v'.$version;
    }

    public static function ownerTag(string $comment): ?string
    {
        return preg_match('/(?:^|\n)(madn-profile:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}:v[1-9][0-9]{0,8})$/D', $comment, $parts)
            ? $parts[1] : null;
    }

    public static function digest(array $snapshot): string
    {
        $canonical = function (array $data) use (&$canonical): array {
            if (! array_is_list($data)) {
                ksort($data);
            }
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $data[$key] = $canonical($value);
                }
            }

            return $data;
        };

        return hash('sha256', json_encode($canonical($snapshot), JSON_THROW_ON_ERROR));
    }

    private static function mapping(int $organization, string $id): object
    {
        $mapping = DB::table('network_profile_mappings')->where('organization_id', $organization)->where('id', $id)->first();
        if (! $mapping || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $mapping->local_profile)
            || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $mapping->radius_group)) {
            throw new RuntimeException('invalid_profile_mapping');
        }

        return $mapping;
    }

    private static function aaa(): Connection
    {
        $aaa = DB::connection('aaa');
        if ($aaa->getDatabaseName() === DB::connection()->getDatabaseName()) {
            throw new RuntimeException('aaa_must_be_separate_database');
        }

        return $aaa;
    }
}
