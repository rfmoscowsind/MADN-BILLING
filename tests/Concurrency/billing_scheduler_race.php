<?php

use App\Domain\Billing\RecurringBilling;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$orgId = null;
$userId = null;
$tmpBase = sys_get_temp_dir().'/billing-scheduler-race-'.getmypid();
$exit = 1;
$output = [];

try {
    $now = CarbonImmutable::now('Asia/Jakarta');
    $today = $now->toDateString();
    $stamp = now();
    $orgId = DB::table('organizations')->insertGetId([
        'name' => 'Scheduler Race QA', 'slug' => 'scheduler-race-'.bin2hex(random_bytes(5)),
        'created_at' => $stamp, 'updated_at' => $stamp,
    ]);
    $userId = (string) Str::uuid();
    DB::table('users')->insert([
        'id' => $userId, 'name' => 'Scheduler Race QA', 'phone' => '+628'.sprintf('%08d', random_int(0, 99999999)),
        'password' => Hash::make('synthetic-password-long'), 'created_at' => $stamp, 'updated_at' => $stamp,
    ]);
    $customerId = (string) Str::uuid();
    DB::table('customer_accounts')->insert([
        'id' => $customerId, 'organization_id' => $orgId, 'name' => 'Scheduler Race Customer',
        'segment' => 'residential', 'version' => 1, 'created_at' => $stamp, 'updated_at' => $stamp,
    ]);
    $locationId = (string) Str::uuid();
    DB::table('service_locations')->insert([
        'id' => $locationId, 'organization_id' => $orgId, 'customer_id' => $customerId,
        'label' => 'Race site', 'address' => 'Synthetic race address', 'version' => 1,
        'created_at' => $stamp, 'updated_at' => $stamp,
    ]);
    $productId = (string) Str::uuid();
    DB::table('products')->insert([
        'id' => $productId, 'organization_id' => $orgId, 'code' => 'race-'.bin2hex(random_bytes(4)),
        'current_revision' => 1, 'created_at' => $stamp, 'updated_at' => $stamp,
    ]);
    DB::table('product_revisions')->insert([
        'organization_id' => $orgId, 'product_id' => $productId, 'revision' => 1, 'name' => 'Race plan',
        'billing_mode' => 'prepaid', 'access_type' => 'pppoe', 'monthly_price_idr' => 150000,
        'download_kbps' => 10000, 'upload_kbps' => 5000, 'installation_fee_idr' => 0,
        'installation_timing' => 'free', 'available' => true, 'created_at' => $stamp,
    ]);
    $domainId = (string) Str::uuid();
    DB::table('routing_domains')->insert([
        'id' => $domainId, 'organization_id' => $orgId, 'name' => 'Race domain', 'created_at' => $stamp,
    ]);
    $nasId = (string) Str::uuid();
    DB::table('nas_devices')->insert([
        'id' => $nasId, 'organization_id' => $orgId, 'domain_id' => $domainId, 'name' => 'Race NAS',
        'auth_authority' => 'local', 'created_at' => $stamp,
    ]);
    $poolId = (string) Str::uuid();
    DB::table('ip_pools')->insert([
        'id' => $poolId, 'organization_id' => $orgId, 'domain_id' => $domainId, 'name' => 'Race pool',
        'network' => '192.168.100.0/24', 'created_at' => $stamp,
    ]);
    $mappingId = (string) Str::uuid();
    DB::table('network_profile_mappings')->insert([
        'id' => $mappingId, 'organization_id' => $orgId, 'nas_id' => $nasId, 'product_id' => $productId,
        'product_revision' => 1, 'local_profile' => 'race-profile', 'radius_group' => 'race-group', 'created_at' => $stamp,
    ]);
    $subscriptionId = (string) Str::uuid();
    DB::table('subscriptions')->insert([
        'id' => $subscriptionId, 'organization_id' => $orgId, 'customer_id' => $customerId,
        'location_id' => $locationId, 'product_id' => $productId, 'product_revision' => 1,
        'request_id' => (string) Str::uuid(), 'status' => 'pending_installation',
        'created_at' => $stamp, 'updated_at' => $stamp,
    ]);
    $intentId = (string) Str::uuid();
    DB::table('network_intents')->insert([
        'id' => $intentId, 'organization_id' => $orgId, 'subscription_id' => $subscriptionId,
        'domain_id' => $domainId, 'nas_id' => $nasId, 'pool_id' => $poolId, 'mapping_id' => $mappingId,
        'ip_address' => '192.168.100.5', 'pppoe_username' => 'race-'.bin2hex(random_bytes(4)),
        'auth_authority' => 'local', 'version' => 1, 'desired_state' => 'enabled', 'created_at' => $stamp,
        'applied_version' => 1, 'applied_state' => 'enabled', 'applied_at' => $stamp,
        'installation_confirmed_at' => $stamp, 'installation_note' => 'Synthetic race fixture',
        'first_period' => 'prorata', 'activation_verified_at' => $stamp, 'access_mode' => 'pppoe_fixed',
    ]);
    DB::table('subscriptions')->where('id', $subscriptionId)->update([
        'status' => 'active', 'activated_at' => $stamp, 'activation_intent_id' => $intentId, 'updated_at' => $stamp,
    ]);
    DB::table('billing_accounts')->insert([
        'organization_id' => $orgId, 'subscription_id' => $subscriptionId,
        'anchor_day' => (int) $now->day, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
        'resume_mode' => 'fixed_prorata', 'postpaid_issuance' => 'earned', 'first_period' => 'prorata',
        'activated_on' => $today, 'next_cycle_month' => $now->startOfMonth()->toDateString(), 'first_cycle' => false,
        'created_at' => $stamp, 'updated_at' => $stamp,
    ]);
    $discountId = (string) Str::uuid();
    DB::table('billing_discounts')->insert([
        'id' => $discountId, 'organization_id' => $orgId, 'subscription_id' => $subscriptionId,
        'request_id' => (string) Str::uuid(), 'kind' => 'nominal', 'value' => 10000,
        'starts_on' => $today, 'cycle_limit' => 1, 'cycles_used' => 0, 'reason' => 'Race one-time discount',
        'created_by' => $userId, 'created_at' => $stamp,
    ]);

    $startFile = $tmpBase.'-start';
    $pids = [];
    for ($i = 0; $i < 2; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            DB::purge('pgsql');
            touch($tmpBase.'-ready-'.$i);
            while (! file_exists($startFile)) {
                usleep(1000);
            }
            try {
                $result = ['ok' => true, 'counts' => (new RecurringBilling)->run($orgId)];
            } catch (Throwable $e) {
                $result = ['ok' => false, 'class' => get_class($e), 'message' => $e->getMessage()];
            }
            file_put_contents($tmpBase.'-result-'.$i.'.json', json_encode($result));
            exit(0);
        }
        $pids[] = $pid;
    }
    while (! file_exists($tmpBase.'-ready-0') || ! file_exists($tmpBase.'-ready-1')) {
        usleep(1000);
    }
    touch($startFile);
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $results = [];
    for ($i = 0; $i < 2; $i++) {
        $results[$i] = json_decode(file_get_contents($tmpBase.'-result-'.$i.'.json'), true);
    }
    $invoices = DB::table('invoices')->where('organization_id', $orgId)->get();
    $cycles = DB::table('billing_cycles')->where('organization_id', $orgId)->get();
    $discount = DB::table('billing_discounts')->where('organization_id', $orgId)->first();
    $issued = array_sum(array_map(fn ($r) => (int) ($r['counts']['issued'] ?? 0), $results));
    $ok = count($invoices) === 1 && count($cycles) === 1 && $issued === 1
        && $results[0]['ok'] && $results[1]['ok']
        && (int) $discount->cycles_used === 1 && $discount->closed_at !== null
        && (int) $invoices[0]->amount_idr === 140000;
    $output = [
        'ok' => $ok,
        'results' => $results,
        'invoices' => count($invoices),
        'cycles' => count($cycles),
        'issued_total' => $issued,
        'amount_idr' => count($invoices) ? (int) $invoices[0]->amount_idr : null,
        'discount_cycles_used' => (int) $discount->cycles_used,
        'discount_closed' => $discount->closed_at !== null,
    ];
    $exit = $ok ? 0 : 1;
} catch (Throwable $e) {
    $output = ['ok' => false, 'class' => get_class($e), 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString()];
    $exit = 1;
} finally {
    foreach (glob($tmpBase.'-*') ?: [] as $file) {
        @unlink($file);
    }
    if ($orgId !== null) {
        try {
            DB::table('billing_review_items')->where('organization_id', $orgId)->delete();
            DB::table('financial_hold_debts')->where('organization_id', $orgId)->delete();
            DB::table('service_holds')->where('organization_id', $orgId)->delete();
            DB::table('billing_pauses')->where('organization_id', $orgId)->delete();
            DB::table('billing_rollovers')->where('organization_id', $orgId)->delete();
            DB::table('billing_cycles')->where('organization_id', $orgId)->delete();
            DB::table('invoices')->where('organization_id', $orgId)->delete();
            DB::table('billing_accounts')->where('organization_id', $orgId)->delete();
            DB::table('billing_discounts')->where('organization_id', $orgId)->delete();
            DB::table('audit_events')->where('organization_id', $orgId)->delete();
            DB::table('subscriptions')->where('organization_id', $orgId)->update([
                'status' => 'cancelled', 'activated_at' => null, 'activation_intent_id' => null,
            ]);
            DB::table('network_intents')->where('organization_id', $orgId)->delete();
            DB::table('subscriptions')->where('organization_id', $orgId)->delete();
            DB::table('network_profile_mappings')->where('organization_id', $orgId)->delete();
            DB::table('ip_pools')->where('organization_id', $orgId)->delete();
            DB::table('nas_devices')->where('organization_id', $orgId)->delete();
            DB::table('routing_domains')->where('organization_id', $orgId)->delete();
            DB::table('product_revisions')->where('organization_id', $orgId)->delete();
            DB::table('products')->where('organization_id', $orgId)->delete();
            DB::table('service_locations')->where('organization_id', $orgId)->delete();
            DB::table('customer_accounts')->where('organization_id', $orgId)->delete();
            DB::table('organization_memberships')->where('organization_id', $orgId)->delete();
            DB::table('organizations')->where('id', $orgId)->delete();
        } catch (Throwable) {
        }
    }
    if ($userId !== null) {
        try {
            DB::table('users')->where('id', $userId)->delete();
        } catch (Throwable) {
        }
    }
}

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit($exit);
