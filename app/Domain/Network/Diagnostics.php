<?php

namespace App\Domain\Network;

use App\Domain\Identity\Audit;
use Illuminate\Support\Facades\DB;
use Throwable;
use Illuminate\Support\Str;

final class Diagnostics
{
    /**
     * Store bounded customer observations and, when a live authorized mapping
     * exists, one read-only sample from the two bounded ONU inventories.
     * Nothing in the stored or returned payload is a diagnosis.
     */
    public static function submit(int $organization, object $subscription, string $binding, string $actor, array $input): object
    {
        $id = (string) Str::uuid();
        $mbps = null;
        if (isset($input['speedtest_bytes'], $input['speedtest_duration_ms'])) {
            $mbps = round($input['speedtest_bytes'] * 8 / ($input['speedtest_duration_ms'] / 1000) / 1_000_000, 3);
        }
        $adapter = new OltReadOnly;
        $cpeOptics = null;
        $opticsReason = null;
        if (! $adapter->isConfiguredFor($organization)) {
            $opticsReason = 'olt_not_configured';
        } else {
            $bindings = DB::table('observed_network_bindings')->where('organization_id', $organization)
                ->where('subscription_id', $subscription->id)->whereNull('released_at')->whereNotNull('serial')->limit(2)->get();
            if ($bindings->count() !== 1 || ! is_string($bindings[0]->serial ?? null)) {
                $opticsReason = 'onu_not_mapped';
            } else {
                try {
                    $cpeOptics = $adapter->opticsForSerial($organization, $bindings[0]->serial);
                } catch (Throwable $error) {
                    $opticsReason = $error->getMessage() === 'olt_serial_not_found' ? 'onu_not_mapped' : 'olt_read_failed';
                }
            }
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
            'cpe_optics' => $cpeOptics === null ? null : json_encode($cpeOptics, JSON_THROW_ON_ERROR),
            'cpe_optics_reason' => $opticsReason,
            'created_at' => now(),
        ]);
        Audit::record('portal.diagnostic_reported', $actor, $organization, $id, [
            'network_path' => $input['network_path'], 'speedtest_mbps' => $mbps, 'subscription_id' => $subscription->id,
        ]);

        $row = DB::table('diagnostic_reports')->where('organization_id', $organization)->where('id', $id)->first();
        if (is_string($row->cpe_optics)) {
            $row->cpe_optics = json_decode($row->cpe_optics, true, 512, JSON_THROW_ON_ERROR);
        }

        return $row;
    }
}
