<?php

namespace App\Domain\Network;

use App\Domain\Identity\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class NasInventory
{
    public const FRESH_SECONDS = 900;

    public const PROFILE_FIELDS = '.id,name,rate-limit,parent-queue,local-address,on-up,on-down,comment';

    public static function save(int $organization, string $nas, string $actor, array $data): array
    {
        $id = (string) Str::uuid();
        $at = CarbonImmutable::now('UTC');
        DB::table('nas_inventory_snapshots')->insert([
            'id' => $id, 'organization_id' => $organization, 'nas_id' => $nas,
            'capabilities' => json_encode($data['capabilities'], JSON_THROW_ON_ERROR),
            'profiles' => json_encode($data['profiles'], JSON_THROW_ON_ERROR),
            'digest' => VerifiedAdapter::digest($data), 'observed_by' => $actor, 'observed_at' => $at,
        ]);
        Audit::record('network.nas_discovered', $actor, $organization, $nas, ['snapshot_id' => $id, 'profiles' => count($data['profiles'])]);

        return self::snapshot(DB::table('nas_inventory_snapshots')->where('id', $id)->first());
    }

    public static function latest(int $organization, string $nas): ?array
    {
        $row = DB::table('nas_inventory_snapshots')->where('organization_id', $organization)->where('nas_id', $nas)
            ->orderByDesc('observed_at')->orderByDesc('id')->first();

        return $row ? self::snapshot($row) : null;
    }

    private static function snapshot(object $row): array
    {
        $at = CarbonImmutable::parse($row->observed_at)->utc();
        $expires = $at->addSeconds(self::FRESH_SECONDS);

        return ['id' => $row->id, 'nas_id' => $row->nas_id, 'observed_at' => $at->toISOString(),
            'expires_at' => $expires->toISOString(), 'stale' => $expires->lt(now()) || $at->gt(now()->addSeconds(5)),
            'digest' => $row->digest, 'capabilities' => json_decode($row->capabilities, true, 24, JSON_THROW_ON_ERROR),
            'profiles' => json_decode($row->profiles, true, 24, JSON_THROW_ON_ERROR)];
    }

    public static function text(mixed $value, int $maximum): string
    {
        if (! is_string($value) || strlen($value) > $maximum || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('nas_inventory_invalid');
        }

        return $value;
    }

    public static function profile(array $row): array
    {
        $name = self::text($row['name'] ?? null, 100);
        $id = self::text($row['.id'] ?? null, 32);
        if ($name === '' || ! preg_match('/^\*[0-9a-fA-F]+$/D', $id)) {
            throw new RuntimeException('nas_inventory_invalid');
        }
        $opaque = [];
        foreach (['comment', 'on-up', 'on-down'] as $field) {
            $value = $row[$field] ?? '';
            if (! is_string($value) || strlen($value) > 65536 || str_contains($value, "\0")) {
                throw new RuntimeException('nas_inventory_invalid');
            }
            $opaque[$field] = $value;
        }
        $tag = ManagedNetworkProfiles::ownerTag($opaque['comment']);
        $fields = [];
        foreach (['rate-limit', 'parent-queue', 'local-address'] as $field) {
            $fields[$field] = self::text($row[$field] ?? '', 200);
        }

        return ['remote_id' => $id, 'name' => $name, 'rate_limit' => $fields['rate-limit'],
            'local_address' => $fields['local-address'], 'parent_queue' => $fields['parent-queue'],
            'has_scripts' => $opaque['on-up'] !== '' || $opaque['on-down'] !== '', 'ownership_tag' => $tag,
            'local_references' => null, 'fingerprint' => VerifiedAdapter::digest(['remote_id' => $id, 'name' => $name, ...$fields,
                'comment_digest' => hash('sha256', $opaque['comment']), 'up_digest' => hash('sha256', $opaque['on-up']),
                'down_digest' => hash('sha256', $opaque['on-down'])])];
    }
}
