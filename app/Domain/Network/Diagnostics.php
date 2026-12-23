<?php

namespace App\Domain\Network;

use App\Domain\Identity\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Diagnostics
{
    /**
     * Stores a bounded customer-side observation. No optical/device read is
     * performed here: optics require an authorized adapter that is not invoked
     * from the portal. Nothing in the stored or returned payload is a diagnosis.
     */
    public static function submit(int $organization, object $subscription, string $binding, string $actor, array $input): object
    {
        $id = (string) Str::uuid();
        $mbps = null;
        if (isset($input['speedtest_bytes'], $input['speedtest_duration_ms'])) {
            $mbps = round($input['speedtest_bytes'] * 8 / ($input['speedtest_duration_ms'] / 1000) / 1_000_000, 3);
        }
        DB::table('diagnostic_reports')->insert([
            'id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription->id,
            'customer_account_id' => $subscription->customer_id, 'portal_binding_id' => $binding, 'reported_by' => $actor,
            'network_path' => $input['network_path'], 'ssid' => $input['ssid'] ?? null,
            'signal_dbm' => $input['signal_dbm'] ?? null,
            'speedtest_direction' => $input['speedtest_direction'] ?? null,
            'speedtest_bytes' => $input['speedtest_bytes'] ?? null,
            'speedtest_duration_ms' => $input['speedtest_duration_ms'] ?? null,
            'speedtest_mbps' => $mbps, 'notes' => $input['notes'] ?? null,
            'cpe_optics' => null, 'cpe_optics_reason' => 'authorized_olt_acs_read_not_invoked_from_portal',
            'created_at' => now(),
        ]);
        Audit::record('portal.diagnostic_reported', $actor, $organization, $id, [
            'network_path' => $input['network_path'], 'speedtest_mbps' => $mbps, 'subscription_id' => $subscription->id,
        ]);

        return DB::table('diagnostic_reports')->where('organization_id', $organization)->where('id', $id)->first();
    }
}
