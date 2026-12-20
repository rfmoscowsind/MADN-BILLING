<?php

namespace App\Domain\Network;

use Illuminate\Support\Facades\DB;

final class TelemetryRetention
{
    public const PRESETS = [
        'hemat' => ['raw_days' => 7, 'minute_days' => 30, 'hour_months' => 6, 'day_years' => 1],
        'standard' => ['raw_days' => 30, 'minute_days' => 90, 'hour_months' => 12, 'day_years' => 2],
        'extended' => ['raw_days' => 90, 'minute_days' => 180, 'hour_months' => 24, 'day_years' => 5],
    ];

    public static function settings(int $organization): array
    {
        $row = DB::table('telemetry_retention_settings')->where('organization_id', $organization)->first();
        $preset = $row?->preset ?? 'standard';

        return ['preset' => $preset, 'version' => $row?->version ?? 0, ...self::PRESETS[$preset],
            'automatic_purge' => false, 'presets' => self::PRESETS,
            'required_before_purge' => ['capacity', 'aggregate_coverage', 'backup_restore'],
            'separate_history' => ['finance', 'audit', 'customers', 'closed_sessions']];
    }
}
