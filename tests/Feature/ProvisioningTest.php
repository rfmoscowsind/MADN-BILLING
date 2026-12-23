<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingCalendar;
use App\Domain\Billing\RecurringBilling;
use App\Domain\Billing\ServiceHolds;
use App\Domain\Billing\TriPay;
use App\Domain\Network\Provisioning;
use App\Domain\Network\RadiusProjection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class ProvisioningTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['pgsql', 'aaa'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $this->assertSame('madn_aaa_test', DB::connection('aaa')->getDatabaseName());
        Http::preventStrayRequests();
        DB::connection('aaa')->table('radgroupreply')->insert([
            ['groupname' => 'existing-qa-group', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '5M/10M'],
            ['groupname' => 'restricted-qa-group', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '64k/64k'],
        ]);
    }

    public function test_worker_applies_disabled_dual_projection_then_requires_real_session_readback(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Jakarta'));
        $owner = $this->user('+6286200000801');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $network = $this->networkFixture($base, $product);
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'QA',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $id = $this->postJson("$base/subscriptions/$sub/network-intent", [
            ...$network, 'ip_address' => '192.168.100.5', 'pppoe_username' => 'qa-worker',
        ])->assertCreated()->json('data.id');
        $path = "$base/network/intents/$id";
        $this->postJson("$path/queue", ['expected_version' => 1])->assertStatus(503);
        config(['network.enabled' => true, 'network.organization_id' => $org, 'network.targets' => [
            $network['nas_id'] => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic',
                'restricted_local_profile' => 'restricted-qa-profile', 'restricted_radius_group' => 'restricted-qa-group'],
        ]]);
        $secret = null;
        $online = false;
        $failWrite = true;
        Http::fake(function ($request) use (&$secret, &$online, &$failWrite) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'GET') {
                return Http::response(match ($path) {
                    '/rest/ppp/profile' => [['name' => str_contains($request->url(), 'restricted-qa-profile') ? 'restricted-qa-profile' : 'existing-qa-profile']],
                    '/rest/ppp/secret' => $secret ? [$secret] : [],
                    '/rest/ppp/active' => $online ? [['.id' => '*B', 'name' => 'qa-worker', 'address' => '192.168.100.5', 'service' => 'pppoe']] : [],
                    default => throw new RuntimeException('Unexpected test route '.$path),
                });
            }
            if ($request->method() === 'DELETE') {
                $online = false;

                return Http::response([], 200);
            }
            if ($failWrite) {
                return Http::response([], 500);
            }
            $secret = ['.id' => '*A', ...$request->data()];

            return Http::response($secret);
        });
        $this->postJson("$path/queue", ['expected_version' => 1])->assertOk();
        $this->postJson("$path/credentials")->assertConflict();
        $this->postJson("$path/confirm-installation", ['expected_version' => 1, 'note' => 'QA', 'first_period' => 'prorata'])->assertConflict();
        $worker = new Provisioning;
        $this->assertSame(1, $worker->sync($org)['failed']);
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'applied_version' => 0]);
        $this->assertSame(2, DB::table('provisioning_outbox')->where('status', 'failed')->count());
        $failWrite = false;
        $this->travel(3)->minutes();
        $this->assertSame(1, $worker->sync($org)['applied']);
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'applied_state' => 'disabled', 'applied_version' => 1]);
        $this->assertSame('true', $secret['disabled']);
        $this->assertDatabaseHas('radcheck', ['username' => 'qa-worker', 'attribute' => 'Auth-Type', 'value' => 'Reject'], 'aaa');
        $credential = $this->postJson("$path/credentials")->assertOk()->json('data.password');
        $this->assertSame($credential, $secret['password']);
        $this->assertNotSame($credential, DB::table('network_credentials')->where('intent_id', $id)->value('ciphertext'));
        $this->putJson("$base/settings/billing", [
            'anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'resume_mode' => 'fixed_prorata', 'expected_version' => 0,
        ])->assertOk();
        $this->postJson("$path/confirm-installation", ['expected_version' => 1, 'note' => 'QA installed', 'first_period' => 'prorata'])->assertOk();
        $this->assertSame(1, $worker->sync($org)['applied']);
        $this->assertSame('false', $secret['disabled']);
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation']);
        $online = true;
        $this->assertSame(1, $worker->sync($org)['activated']);
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'active', 'activation_intent_id' => $id]);
        $this->assertSame(0, $worker->sync($org)['activated']);
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('2027-01-10', $invoice->period_start);
        $this->assertSame('2027-02-10', $invoice->period_end);
        $this->assertSame('2027-01-15', $invoice->due_on);
        $this->assertSame('2027-01-19', $invoice->isolation_eligible_on);
        $this->assertSame(125806, $invoice->amount_idr);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->travelTo(CarbonImmutable::parse('2027-01-18 23:59:00', 'Asia/Jakarta'));
        $this->assertSame(0, $billing->run($org)['holds_requested']);
        $this->travelTo(CarbonImmutable::parse('2027-01-19 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['holds_requested']);
        $this->assertSame(0, $billing->run($org)['holds_requested']);
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'desired_state' => 'restricted', 'applied_state' => 'enabled']);
        $cuti = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'Approved leave'])->assertCreated()->json('data.id');
        $this->assertSame(1, $worker->sync($org)['applied']);
        $this->assertSame('restricted-qa-profile', $secret['profile']);
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'start_on' => '2027-01-19', 'end_on' => null]);
        $this->assertDatabaseHas('billing_review_items', ['invoice_id' => $invoice->id, 'reason' => 'prepaid_period_interrupted']);
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice->id], 'method' => 'cash',
            'reference' => 'QA-RECURRING', 'amount_idr' => $invoice->amount_idr, 'confirmed' => true,
        ])->assertCreated();
        // This is the original financial-hold debt. Its own ongoing pause must
        // not deadlock collection/restoration; the unchanged amount is collected
        // and the interruption review remains for the verified final refund.
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'amount_idr' => 125806, 'credited_idr' => 0]);
        $this->assertDatabaseHas('billing_review_items', ['invoice_id' => $invoice->id, 'reason' => 'prepaid_period_interrupted', 'resolved_at' => null]);
        $this->assertSame(1, DB::table('service_holds')->where('subscription_id', $sub)->whereNull('released_at')->count());
        $this->assertDatabaseHas('service_holds', ['id' => $cuti, 'released_at' => null]);
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'desired_state' => 'restricted']);
        $this->travelTo(CarbonImmutable::parse('2027-01-21 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$cuti/release", ['reason' => 'Leave ended'])->assertOk();
        $this->assertSame(1, $worker->sync($org)['applied']);
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'end_on' => null]);
        $this->assertSame(1, $billing->run($org)['blocked']);
        $online = true;
        $this->assertSame(1, $worker->sync($org)['restored']);
        $this->assertSame(0, $worker->sync($org)['restored']);
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'end_on' => '2027-01-21']);
        $this->assertDatabaseHas('network_intents', ['id' => $id, 'applied_state' => 'enabled']);
        $this->assertSame(1, $billing->run($org)['blocked']);
        $this->assertDatabaseCount('invoices', 1);
        // Discount setup is independent from billing review and cannot change an existing invoice.
        $discounts = "$base/subscriptions/$sub/discounts";
        $grant = ['request_id' => (string) Str::uuid(), 'kind' => 'percent_bps', 'value' => 10000,
            'starts_on' => '2027-01-21', 'cycle_limit' => 1, 'reason' => 'One free month'];
        $promo = $this->postJson($discounts, $grant)->assertCreated()->json('data.id');
        $this->postJson($discounts, $grant)->assertOk()->assertJsonPath('data.id', $promo);
        $this->postJson($discounts, [...$grant, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->getJson($discounts)->assertOk()->assertJsonPath('data.data.0.cycles_used', 0);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'amount_idr' => 125806]);
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.delta_idr', 9677)
            ->assertJsonPath('data.corrected_idr', 116129)->assertJsonPath('data.kind', 'refund');
        $refund = ['expected_delta_idr' => 9677, 'reference' => 'qa-correction-01', 'returned_on' => '2027-01-21',
            'note' => 'Actual correction returned', 'confirmed' => true];
        $this->postJson("$reviewPath/resolve", [...$refund, 'expected_delta_idr' => 9678])->assertConflict();
        $this->postJson("$reviewPath/resolve", [...$refund, 'reference' => null])->assertUnprocessable();
        $adj = $this->postJson("$reviewPath/resolve", $refund)->assertCreated()->json('data.id');
        $this->postJson("$reviewPath/resolve", $refund)->assertOk()->assertJsonPath('data.id', $adj);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'amount_idr' => 125806, 'net_idr' => 116129, 'credited_idr' => 9677]);
        $this->assertDatabaseHas('payment_allocations', ['invoice_id' => $invoice->id, 'amount_idr' => 125806]);
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.net_received_idr', 116129)
            ->assertJsonPath('data.refunded_idr', 9677)->assertJsonPath('data.unallocated_open_idr', 0)
            ->assertJsonPath('data.net_invoiced_idr', 116129);
        $this->getJson("$base/billing/reviews")->assertOk()->assertJsonCount(0, 'data.data');
        $this->travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['zero_cycles']);
        $this->assertDatabaseHas('billing_discounts', ['id' => $promo, 'cycles_used' => 1, 'close_reason' => 'Cycle limit reached']);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame(0, $billing->run($org)['zero_cycles']);
        $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'period_start' => '2027-03-10', 'amount_idr' => 150000]);
        $this->travelBack();
    }

    public function test_radius_rejects_unmanaged_and_newer_identities(): void
    {
        $db = DB::connection('aaa');
        $db->table('radcheck')->insert(['username' => 'qa-unmanaged', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'existing']);
        $intent = (object) ['id' => (string) Str::uuid(), 'version' => 2, 'pppoe_username' => 'qa-unmanaged', 'ip_address' => '192.168.100.8'];
        $adapter = new RadiusProjection;
        try {
            $adapter->apply($intent, 'synthetic', 'existing-qa-group', false);
            $this->fail('Unmanaged user overwritten');
        } catch (RuntimeException $e) {
            $this->assertSame('unmanaged_radius_identity', $e->getMessage());
        }
        $intent->pppoe_username = 'qa-radius-owned';
        $adapter->apply($intent, 'synthetic', 'existing-qa-group', false);
        $this->assertDatabaseHas('radreply', ['username' => 'qa-radius-owned', 'value' => '192.168.100.8'], 'aaa');
        $this->assertDatabaseMissing('radcheck', ['username' => 'qa-radius-owned', 'attribute' => 'Auth-Type'], 'aaa');
        $collision = (object) ['id' => (string) Str::uuid(), 'version' => 1, 'pppoe_username' => 'qa-other', 'ip_address' => $intent->ip_address];
        try {
            $adapter->apply($collision, 'synthetic', 'existing-qa-group', false);
            $this->fail('Duplicate address accepted');
        } catch (RuntimeException $e) {
            $this->assertSame('radius_address_conflict', $e->getMessage());
        }
        $intent->version = 1;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('radius_owner_conflict');
        $adapter->apply($intent, 'synthetic', 'existing-qa-group', true);
    }

    public function test_binding_panel_exposes_none_for_pppoe_and_none_acs_olt_for_device_sources(): void
    {
        $html = file_get_contents(resource_path('js/ObservedBindingPanel.vue'));
        $this->assertIsString($html);
        $this->assertStringContainsString("pppoeSource=ref<'nas'|'none'>", $html);
        $this->assertStringContainsString("deviceSource=ref<'none'|'acs'|'olt'>", $html);
        $this->assertStringContainsString('<label>Sumber PPPoE<select', $html);
        $this->assertStringContainsString('<label>Sumber perangkat<select', $html);
        $this->assertStringContainsString('ACS / GenieACS', $html);
        $this->assertStringContainsString('OLT — adapter belum tersedia', $html);
        $this->assertStringContainsString('OLT dapat dipilih, tetapi belum ada adapter live', $html);
        $this->assertStringContainsString('reviewed.value=input', $html);
        $this->assertStringContainsString('...reviewed.value', $html);
    }

    public function test_observed_binding_accepts_no_sources_and_acs_only_and_rejects_unavailable_olt(): void
    {
        $owner = $this->user('+6286200000811');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$noneSub] = $this->subscriptionFixture($base);
        [$acsSub] = $this->subscriptionFixture($base, 'acs-only');
        [$nasSub, $nasProduct] = $this->subscriptionFixture($base, 'nas-only');
        $net = $this->networkFixture($base, $nasProduct);
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org,
            'network.targets' => [$net['nas_id'] => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic']],
            'network.acs' => ['url' => 'https://acs.qa.test', 'paths' => ['serial' => 'Device.Serial', 'username' => 'Device.Username', 'ip_address' => 'Device.IP']]]);
        Http::fake(function ($request) {
            if (str_starts_with($request->url(), 'https://acs.qa.test/devices')) {
                return Http::response([['_id' => 'qa-device-none-ppp', '_lastInform' => now()->toIso8601String(),
                    'Device' => ['Serial' => ['_value' => 'QA-ACS-ONLY', '_timestamp' => now()->toIso8601String()]]]]);
            }
            if (str_starts_with($request->url(), 'https://nas.qa.test/rest/ppp/active')) {
                return Http::response([['name' => 'qa-nas-only', 'address' => '192.0.2.44', 'service' => 'pppoe']]);
            }

            return Http::response([], 404);
        });
        $path = "$base/network/bindings";
        $this->postJson("$path/discover", ['pppoe_source' => 'none', 'device_source' => 'none'])->assertOk()
            ->assertJsonPath('data.serial', null)->assertJsonPath('data.username', null);
        $none = $this->postJson($path, ['pppoe_source' => 'none', 'device_source' => 'none', 'subscription_id' => $noneSub,
            'note' => 'Verified service ownership', 'confirmed' => true, 'expected_serial' => null, 'expected_username' => null, 'expected_ip' => null])
            ->assertCreated()->assertJsonPath('data.pppoe_source', 'none')->assertJsonPath('data.device_source', 'none');
        $this->assertDatabaseHas('observed_network_bindings', ['id' => $none->json('data.id'), 'nas_id' => null, 'observed_at' => null]);
        $acsInput = ['pppoe_source' => 'none', 'device_source' => 'acs', 'kind' => 'serial', 'value' => 'QA-ACS-ONLY'];
        $this->postJson("$path/discover", $acsInput)->assertOk()->assertJsonPath('data.serial', 'QA-ACS-ONLY')
            ->assertJsonPath('data.username', null)->assertJsonPath('data.ip_address', null);
        $this->postJson($path, [...$acsInput, 'subscription_id' => $acsSub, 'note' => 'ACS-only evidence', 'confirmed' => true,
            'expected_serial' => 'QA-ACS-ONLY', 'expected_username' => null, 'expected_ip' => null])->assertCreated()
            ->assertJsonPath('data.pppoe_source', 'none')->assertJsonPath('data.device_source', 'acs');
        $nasInput = ['pppoe_source' => 'nas', 'device_source' => 'none', 'nas_id' => $net['nas_id'], 'kind' => 'username', 'value' => 'qa-nas-only'];
        $this->postJson("$path/discover", $nasInput)->assertOk()->assertJsonPath('data.username', 'qa-nas-only')
            ->assertJsonPath('data.serial', null)->assertJsonPath('data.acs_device_id', null);
        $this->postJson($path, [...$nasInput, 'subscription_id' => $nasSub, 'note' => 'PPPoE-only evidence', 'confirmed' => true,
            'expected_serial' => null, 'expected_username' => 'qa-nas-only', 'expected_ip' => '192.0.2.44'])->assertCreated()
            ->assertJsonPath('data.pppoe_source', 'nas')->assertJsonPath('data.device_source', 'none');
        $this->postJson("$path/discover", ['pppoe_source' => 'none', 'device_source' => 'olt'])->assertStatus(422);
        $this->postJson("$path/discover", ['pppoe_source' => 'none', 'device_source' => 'olt', 'kind' => 'serial', 'value' => 'QA-OLT-0001'])->assertStatus(503);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
    }

    public function test_observed_binding_requires_fresh_acs_and_nas_agreement_and_preserves_network(): void
    {
        $owner = $this->user('+6286200000802');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        [$other] = $this->subscriptionFixture($base, 'other');
        $net = $this->networkFixture($base, $product);
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org, 'network.targets' => [
            $net['nas_id'] => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic'],
        ], 'network.acs' => ['url' => 'https://acs.qa.test', 'paths' => ['serial' => 'Device.Serial', 'username' => 'Device.Username', 'ip_address' => 'Device.IP']]]);
        $fresh = true;
        $ip = '192.168.100.15';
        $nasIp = $ip;
        Http::fake(function ($request) use (&$fresh, &$ip, &$nasIp) {
            $this->assertSame('GET', $request->method());
            if (str_starts_with($request->url(), 'https://acs.qa.test/devices')) {
                $time = $fresh ? now()->toIso8601String() : now()->subHours(2)->toIso8601String();

                return Http::response([['_id' => 'qa-device', '_lastInform' => $time, 'Device' => [
                    'Serial' => ['_value' => 'QA-SERIAL', '_timestamp' => $time],
                    'Username' => ['_value' => 'qa-legacy', '_timestamp' => $time],
                    'IP' => ['_value' => $ip, '_timestamp' => $time],
                ]]]);
            }

            return Http::response([['name' => 'qa-legacy', 'address' => $nasIp, 'service' => 'pppoe']]);
        });
        $path = "$base/network/bindings";
        $lookup = ['nas_id' => $net['nas_id'], 'kind' => 'serial', 'value' => 'QA-SERIAL'];
        $this->postJson("$path/discover", $lookup)->assertOk()->assertJsonPath('data.username', 'qa-legacy');
        $input = [...$lookup, 'subscription_id' => $sub, 'note' => 'QA owner evidence', 'confirmed' => true,
            'expected_serial' => 'QA-SERIAL', 'expected_username' => 'qa-legacy', 'expected_ip' => '192.168.100.15'];
        $ip = '192.168.100.16';
        $this->postJson($path, $input)->assertConflict();
        $ip = '192.168.100.15';
        $fresh = false;
        $this->postJson($path, $input)->assertStatus(503);
        $fresh = true;
        $this->postJson("$base/network/exclusions", ['pool_id' => $net['pool_id'], 'network' => '192.168.100.16/32', 'reason' => 'Gateway'])->assertCreated();
        foreach (['192.168.100.0', '192.168.100.255', '192.168.100.16'] as $forbidden) {
            $ip = $nasIp = $forbidden;
            $this->postJson($path, [...$input, 'expected_ip' => $forbidden])->assertConflict();
        }
        $ip = $nasIp = '192.168.100.15';
        $id = $this->postJson($path, $input)->assertCreated()->json('data.id');
        $this->postJson("$base/network/exclusions", ['pool_id' => $net['pool_id'], 'network' => '192.168.100.15/32', 'reason' => 'QA'])->assertConflict();
        $first = DB::table('observed_network_bindings')->where('id', $id)->value('observed_at');
        $this->travel(16)->minutes();
        $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertNotSame($first, DB::table('observed_network_bindings')->where('id', $id)->value('observed_at'));
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'migration.identity_reverified', 'subject_id' => $id]);
        $this->travelBack();
        $this->postJson($path, [...$input, 'subscription_id' => $other])->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.data');
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation']);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->postJson("$path/$id/release", ['reason' => 'QA unbind'])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.data');
        $second = $this->postJson($path, [...$input, 'subscription_id' => $other])->assertCreated()->json('data.id');
        $this->postJson("$path/$second/release", ['reason' => 'QA free address'])->assertOk();
        $this->postJson("$base/network/exclusions", ['pool_id' => $net['pool_id'], 'network' => '192.168.100.15/32', 'reason' => 'QA'])->assertCreated();
        $this->postJson($path, $input)->assertConflict();
        $ip = $nasIp = '192.0.2.0';
        $legacy = $this->postJson($path, [...$input, 'expected_ip' => $ip])->assertCreated()->json('data.id');
        $domain = DB::table('nas_devices')->where('id', $net['nas_id'])->value('domain_id');
        $pool = ['name' => 'QA new fixed pool', 'domain_id' => $domain, 'network' => '192.0.2.0/24'];
        $this->postJson("$base/network/pools", $pool)->assertConflict();
        $this->postJson("$path/$legacy/release", ['reason' => 'QA verified release'])->assertOk();
        $this->postJson("$base/network/pools", $pool)->assertCreated();
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
    }

    public static function rollingCases(): array
    {
        return [
            'partial unpaid correction' => ['2027-01-12', 9677],
            'full waiver' => ['2027-01-10', 0],
        ];
    }

    #[DataProvider('rollingCases')]
    public function test_rolling_prepaid_reconciles_prior_period_without_duplicate_charge(string $pauseDate, int $corrected): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('prepaid', 'rolling');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->first();
        $this->assertSame(150000, $old->amount_idr);
        $this->travelTo(CarbonImmutable::parse($pauseDate.' 12:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'Approved QA leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->first();
        $this->getJson("$base/billing/reviews/$review->id")->assertConflict();
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(0, $billing->run($org)['holds_requested']);
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'Leave ended'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->getJson("$base/billing/reviews/$review->id")->assertOk()->assertJsonPath('data.corrected_idr', $corrected)
            ->assertJsonPath('data.delta_idr', 150000 - $corrected)->assertJsonPath('data.kind', 'credit');
        $this->assertSame(1, $billing->run($org)['blocked']);
        $this->postJson("$base/billing/reviews/$review->id/resolve", [
            'expected_delta_idr' => 150000 - $corrected, 'note' => 'Approved recalculation', 'confirmed' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'amount_idr' => 150000, 'net_idr' => $corrected]);
        $this->getJson("$base/billing/reviews")->assertOk()->assertJsonCount(0, 'data.data');
        if ($corrected > 0) {
            $this->postJson("$base/payments/verify", [
                'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
                'reference' => 'qa-net-only', 'amount_idr' => $corrected, 'confirmed' => true,
            ])->assertCreated();
            $this->assertDatabaseHas('payment_allocations', ['invoice_id' => $old->id, 'amount_idr' => $corrected]);
        } else {
            $this->assertNotNull(DB::table('invoices')->where('id', $old->id)->value('waived_at'));
            $this->assertDatabaseHas('invoices', ['id' => $old->id, 'paid_at' => null]);
            $this->assertDatabaseCount('payments', 0);
        }
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('billing_accounts', ['subscription_id' => $sub, 'anchor_day' => 20, 'schedule_revision' => 2, 'activated_on' => '2027-01-10', 'charge_from' => '2027-01-20']);
        $this->assertDatabaseHas('billing_cycles', ['invoice_id' => $old->id, 'cutoff_on' => '2027-01-20', 'schedule_revision' => 1]);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'period_start' => '2027-01-20', 'period_end' => '2027-02-20', 'amount_idr' => 150000, 'schedule_revision' => 2]);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseCount('invoices', 2);
        $this->travelBack();
    }

    public function test_rolling_postpaid_closes_earned_stub_before_new_calendar(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'rolling');
        $billing = new RecurringBilling;
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->travelTo(CarbonImmutable::parse('2027-01-19 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-01-21 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->first();
        $this->assertSame(19355, $old->amount_idr);
        $this->assertDatabaseHas('billing_cycles', ['invoice_id' => $old->id, 'cutoff_on' => '2027-01-21', 'schedule_revision' => 1]);
        $this->assertSame('2027-01-21', $old->due_on);
        $this->assertSame('2027-01-25', $old->isolation_eligible_on);
        $this->assertDatabaseHas('billing_accounts', ['subscription_id' => $sub, 'anchor_day' => 21, 'schedule_revision' => 2, 'next_cycle_month' => '2027-02-01']);
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-postpaid-stub', 'amount_idr' => $old->amount_idr, 'confirmed' => true,
        ])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-02-21 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'period_start' => '2027-01-21', 'period_end' => '2027-02-21', 'amount_idr' => 150000, 'schedule_revision' => 2]);
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'due_on' => '2027-01-21']);
        $this->travelBack();
    }

    public function test_rolling_postpaid_lead_cutoff_stub_due_is_reconnect_date_and_history_stays_immutable(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'rolling', 'lead');
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA lead rolling leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA lead restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('2027-01-10', $old->period_start);
        $this->assertSame('2027-02-10', $old->period_end);
        $this->assertSame('2027-01-15', $old->issued_on);
        $this->assertSame('2027-01-15', $old->due_on);
        $this->assertSame('2027-01-19', $old->isolation_eligible_on);
        $this->assertSame('standard', $old->issuance_basis);
        $this->assertSame(9677, (int) $old->amount_idr);
        $this->assertDatabaseHas('billing_cycles', ['invoice_id' => $old->id, 'cutoff_on' => '2027-01-15', 'schedule_revision' => 1]);
        $cutoffCalc = json_decode(DB::table('billing_cycles')->where('invoice_id', $old->id)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('standard', $cutoffCalc['issuance_basis']);
        $this->assertFalse($cutoffCalc['lead_issued']);
        $this->assertSame(0, $cutoffCalc['unearned_days_at_issuance']);
        $this->assertSame('2027-02-03', $cutoffCalc['issue_on']);
        $this->assertSame('2027-02-10', $cutoffCalc['due_on']);
        $this->assertSame('2027-02-03', $cutoffCalc['scheduled_issue_on']);
        $this->assertSame('2027-02-10', $cutoffCalc['scheduled_due_on']);
        $this->assertSame('2027-01-15', $cutoffCalc['actual_issue_on']);
        $this->assertSame('2027-01-15', $cutoffCalc['actual_due_on']);
        $this->assertDatabaseHas('billing_accounts', ['subscription_id' => $sub, 'anchor_day' => 15, 'schedule_revision' => 2]);
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-lead-postpaid-stub', 'amount_idr' => $old->amount_idr, 'confirmed' => true,
        ])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'period_start' => '2027-01-15', 'period_end' => '2027-02-15', 'schedule_revision' => 2]);
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'due_on' => '2027-01-15', 'amount_idr' => 9677]);
        $this->travelBack();
    }

    public function test_postpaid_forecast_is_non_collectible_and_uses_actual_billing_snapshot(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata');
        $path = "$base/subscriptions/$sub/postpaid-forecast";
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-02 23:59:59', 'Asia/Jakarta'));
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'not_due')->assertJsonPath('data.forecast', null);
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.forecast.forecast_on', '2027-02-03')
            ->assertJsonPath('data.forecast.final_invoice_not_before', '2027-02-10')
            ->assertJsonPath('data.forecast.estimated_total_idr', 150000)
            ->assertJsonPath('data.forecast.payable', false);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseMissing('invoices', ['subscription_id' => $sub]);
        $this->assertDatabaseMissing('billing_cycles', ['subscription_id' => $sub]);
        $this->assertDatabaseHas('billing_accounts', ['subscription_id' => $sub, 'next_cycle_month' => '2027-02-01']);
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'blocked')->assertJsonPath('data.forecast', null);
        $this->travelTo(CarbonImmutable::parse('2027-02-05 00:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.forecast.estimated_chargeable_days', 29)->assertJsonPath('data.forecast.estimated_total_idr', 140323);
        $this->getJson("$base/subscriptions/".Str::uuid().'/postpaid-forecast')->assertNotFound();
        $this->travelTo(CarbonImmutable::parse('2027-02-10 00:00:00', 'Asia/Jakarta'));
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'awaiting_finalization');
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'amount_idr' => 140323]);
        $this->assertSame(1, DB::table('invoices')->where('subscription_id', $sub)->count());
        $this->travelBack();
    }

    public function test_postpaid_forecast_does_not_consume_grant_and_is_organization_scoped(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata');
        $grant = $this->postJson("$base/subscriptions/$sub/discounts", [
            'request_id' => (string) Str::uuid(), 'kind' => 'nominal', 'value' => 10000,
            'starts_on' => '2027-01-10', 'cycle_limit' => 1, 'reason' => 'QA forecast grant',
        ])->assertCreated()->json('data.id');
        $this->travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Jakarta'));
        $path = "$base/subscriptions/$sub/postpaid-forecast";
        for ($i = 0; $i < 2; $i++) {
            $this->getJson($path)->assertOk()->assertJsonPath('data.forecast.estimated_discount_idr', 10000)
                ->assertJsonPath('data.forecast.estimated_total_idr', 140000);
        }
        $this->assertDatabaseHas('billing_discounts', ['id' => $grant, 'cycles_used' => 0, 'closed_at' => null]);
        $owner = auth()->user();
        $other = $this->user('+6286200000892');
        $otherOrg = $this->organization($other);
        $this->signIn($other);
        $this->getJson($path)->assertNotFound();
        $this->getJson("/api/v1/organizations/$otherOrg/subscriptions/$sub/postpaid-forecast")->assertNotFound();
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $other->id, 'is_owner' => false]);
        $this->getJson($path)->assertForbidden();
        $this->signIn($owner);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, (new RecurringBilling)->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'amount_idr' => 140000]);
        $this->assertDatabaseHas('billing_discounts', ['id' => $grant, 'cycles_used' => 1, 'close_reason' => 'Cycle limit reached']);
        $this->travelBack();
    }

    public function test_postpaid_lead_unpaid_interruption_correction_blocks_hold_and_reconciles_va(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA postpaid leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->first();
        $this->assertSame('postpaid_period_interrupted', $review->reason);
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertConflict();
        $this->travelTo(CarbonImmutable::parse('2027-02-07 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.delta_idr', 9677)
            ->assertJsonPath('data.corrected_idr', 140323)->assertJsonPath('data.kind', 'credit')
            ->assertJsonPath('data.issuance_basis', 'postpaid_lead')
            ->assertJsonPath('data.calculation.issuance_basis', 'postpaid_lead')
            ->assertJsonPath('data.calculation.lead_issued', true)
            ->assertJsonPath('data.calculation.unearned_days_at_issuance', 7)
            ->assertJsonPath('data.calculation.issue_on', '2027-02-03')
            ->assertJsonPath('data.calculation.actual_issue_on', '2027-02-03');
        $subRow = DB::table('subscriptions')->where('id', $sub)->first();
        $checkout = (string) Str::uuid();
        DB::table('tripay_checkouts')->insert([
            'id' => $checkout, 'organization_id' => $org, 'customer_id' => $subRow->customer_id,
            'request_id' => (string) Str::uuid(), 'channel' => 'BRIVA', 'principal_idr' => 9677,
            'status' => 'unpaid', 'expires_at' => now()->addDay(), 'created_by' => auth()->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tripay_checkout_items')->insert([
            'organization_id' => $org, 'checkout_id' => $checkout, 'invoice_id' => $invoice->id, 'amount_idr' => 9677,
        ]);
        $resolve = ['expected_delta_idr' => 9677, 'note' => 'Approved postpaid correction', 'confirmed' => true];
        $this->postJson("$reviewPath/resolve", $resolve)->assertConflict();
        DB::table('tripay_checkouts')->where('id', $checkout)->update(['status' => 'expired', 'updated_at' => now()]);
        $this->travelTo(CarbonImmutable::parse('2027-02-15 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(0, $billing->run($org)['holds_requested']);
        $this->assertDatabaseMissing('service_holds', ['subscription_id' => $sub, 'kind' => 'financial']);
        $this->postJson("$reviewPath/resolve", $resolve)->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'amount_idr' => 150000, 'credited_idr' => 9677, 'net_idr' => 140323]);
        $this->assertDatabaseCount('payment_allocations', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->assertDatabaseCount('invoice_adjustments', 1);
        $this->getJson("$base/billing/reviews")->assertOk()->assertJsonCount(0, 'data.data');
        $this->assertSame(1, $billing->run($org)['holds_requested']);
        $this->assertDatabaseHas('service_holds', ['subscription_id' => $sub, 'kind' => 'financial', 'released_at' => null]);
        $this->travelBack();
    }

    public function test_postpaid_lead_paid_interruption_refund_requires_confirmed_external_return_and_permission(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $owner = auth()->user();
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice->id], 'method' => 'cash',
            'reference' => 'QA-POSTPAID-LEAD', 'amount_idr' => 150000, 'confirmed' => true,
        ])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA paid leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->travelTo(CarbonImmutable::parse('2027-02-07 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.kind', 'refund')
            ->assertJsonPath('data.delta_idr', 9677)->assertJsonPath('data.corrected_idr', 140323);
        $clerk = $this->user('+6286200000893');
        $role = $this->postJson("$base/roles", ['name' => 'Correction clerk', 'permissions' => ['billing.read', 'billing.adjust']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $clerk->id, 'role_ids' => [$role]])->assertCreated();
        $this->signIn($clerk);
        $refund = ['expected_delta_idr' => 9677, 'reference' => 'qa-lead-refund-1', 'returned_on' => '2027-02-07',
            'note' => 'Actual correction returned', 'confirmed' => true];
        $this->postJson("$reviewPath/resolve", $refund)->assertForbidden();
        $this->signIn($owner);
        $this->postJson("$reviewPath/resolve", [...$refund, 'reference' => null])->assertUnprocessable();
        $this->postJson("$reviewPath/resolve", [...$refund, 'confirmed' => false])->assertUnprocessable();
        $adj = $this->postJson("$reviewPath/resolve", $refund)->assertCreated()->json('data.id');
        $this->postJson("$reviewPath/resolve", $refund)->assertOk()->assertJsonPath('data.id', $adj);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'amount_idr' => 150000, 'credited_idr' => 9677, 'net_idr' => 140323]);
        $this->assertDatabaseHas('payment_allocations', ['invoice_id' => $invoice->id, 'amount_idr' => 150000]);
        $this->assertDatabaseHas('invoice_adjustments', ['id' => $adj, 'kind' => 'refund', 'amount_idr' => 9677, 'reference' => 'qa-lead-refund-1']);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.received_idr', 150000)
            ->assertJsonPath('data.refunded_idr', 9677)->assertJsonPath('data.net_received_idr', 140323)
            ->assertJsonPath('data.net_invoiced_idr', 140323);
        // Repeated interruption after the first correction must produce only an incremental delta.
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00:00', 'Asia/Jakarta'));
        $hold2 = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA paid leave 2'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $review2 = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->first();
        $this->travelTo(CarbonImmutable::parse('2027-02-09 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold2/release", ['reason' => 'QA restored 2'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review2Path = "$base/billing/reviews/$review2->id";
        $this->getJson($review2Path)->assertOk()->assertJsonPath('data.delta_idr', 4839)
            ->assertJsonPath('data.corrected_idr', 135484)->assertJsonPath('data.current_net_idr', 140323);
        $this->postJson("$review2Path/resolve", [
            'expected_delta_idr' => 4839, 'reference' => 'qa-lead-refund-2', 'returned_on' => '2027-02-09',
            'note' => 'Second actual correction returned', 'confirmed' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'amount_idr' => 150000, 'credited_idr' => 14516, 'net_idr' => 135484]);
        $this->assertSame(150000, (int) DB::table('payment_allocations')->where('invoice_id', $invoice->id)->sum('amount_idr'));
        $this->assertSame(14516, (int) DB::table('invoice_adjustments')->where('invoice_id', $invoice->id)->where('kind', 'refund')->sum('amount_idr'));
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.refunded_idr', 14516)
            ->assertJsonPath('data.net_received_idr', 135484)->assertJsonPath('data.net_invoiced_idr', 135484);
        Http::assertNothingSent();
        $this->travelBack();
    }

    public function test_postpaid_lead_rolling_cutoff_unions_pause_and_new_calendar_without_double_charge(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'rolling', 'lead');
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame(150000, (int) $old->amount_idr);
        $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA rolling leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-02-07 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.corrected_idr', 125806)
            ->assertJsonPath('data.delta_idr', 24194)->assertJsonPath('data.kind', 'credit');
        $this->assertSame(1, $billing->run($org)['blocked']);
        $this->postJson("$reviewPath/resolve", [
            'expected_delta_idr' => 24194, 'note' => 'Approved rolling cutoff correction', 'confirmed' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'amount_idr' => 150000, 'net_idr' => 125806]);
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-postpaid-rolling-net', 'amount_idr' => 125806, 'confirmed' => true,
        ])->assertCreated();
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseHas('billing_accounts', [
            'subscription_id' => $sub, 'anchor_day' => 7, 'schedule_revision' => 2,
            'next_cycle_month' => '2027-03-01', 'charge_from' => '2027-02-07',
        ]);
        $this->assertDatabaseHas('billing_cycles', ['invoice_id' => $old->id, 'cutoff_on' => '2027-02-07', 'schedule_revision' => 1]);
        $this->travelTo(CarbonImmutable::parse('2027-02-28 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', [
            'subscription_id' => $sub, 'period_start' => '2027-02-07', 'period_end' => '2027-03-07',
            'amount_idr' => 150000, 'schedule_revision' => 2, 'issuance_basis' => 'postpaid_lead',
        ]);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseCount('invoices', 2);
        $this->travelBack();
    }

    public function test_postpaid_lead_issuance_boundary_policy_pin_and_replay(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $billing = new RecurringBilling;
        $this->assertDatabaseHas('billing_accounts', ['subscription_id' => $sub, 'postpaid_issuance' => 'lead']);
        $previewInput = [
            'cycle_month' => '2027-02', 'activation_date' => '2027-01-10', 'excluded_intervals' => [],
            'discount_kind' => 'nominal', 'discount_value' => 0,
        ];
        $this->postJson("$base/subscriptions/$sub/billing-preview", $previewInput)->assertOk()
            ->assertJsonPath('data.issue_on', '2027-02-03')
            ->assertJsonPath('data.configured_postpaid_issuance', 'lead');
        $this->getJson("$base/subscriptions/$sub/postpaid-forecast")->assertOk()
            ->assertJsonPath('data.status', 'not_due')->assertJsonPath('data.forecast', null);
        $this->travelTo(CarbonImmutable::parse('2027-02-02 23:59:59', 'Asia/Jakarta'));
        $this->getJson("$base/subscriptions/$sub/postpaid-forecast")->assertOk()
            ->assertJsonPath('data.status', 'not_due')->assertJsonPath('data.forecast', null);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseMissing('invoices', ['subscription_id' => $sub]);
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->getJson("$base/subscriptions/$sub/postpaid-forecast")->assertOk()
            ->assertJsonPath('data.status', 'lead_issuance')->assertJsonPath('data.forecast', null);
        $settings = $this->getJson("$base/settings/billing")->assertOk()->json('data');
        $this->putJson("$base/settings/billing", [
            'anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'resume_mode' => 'fixed_prorata', 'postpaid_issuance' => 'earned', 'expected_version' => $settings['version'],
        ])->assertOk()->assertJsonPath('data.postpaid_issuance', 'earned');
        $this->postJson("$base/subscriptions/$sub/billing-preview", $previewInput)->assertOk()
            ->assertJsonPath('data.issue_on', '2027-02-10')
            ->assertJsonPath('data.configured_postpaid_issuance', 'earned');
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('2027-01-10', $invoice->period_start);
        $this->assertSame('2027-02-10', $invoice->period_end);
        $this->assertSame('2027-02-03', $invoice->issued_on);
        $this->assertSame('2027-02-10', $invoice->due_on);
        $this->assertSame('2027-02-14', $invoice->isolation_eligible_on);
        $this->assertSame(150000, (int) $invoice->amount_idr);
        $this->assertSame('postpaid_lead', $invoice->issuance_basis);
        $cycle = DB::table('billing_cycles')->where('invoice_id', $invoice->id)->first();
        $calc = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('postpaid_lead', $calc['issuance_basis']);
        $this->assertTrue($calc['lead_issued']);
        $this->assertSame(7, $calc['unearned_days_at_issuance']);
        $this->assertSame('2027-02-03', $calc['scheduled_issue_on']);
        $this->assertSame('2027-02-10', $calc['scheduled_due_on']);
        $this->assertSame('2027-02-03', $calc['actual_issue_on']);
        $this->assertSame('2027-02-10', $calc['actual_due_on']);
        $audit = DB::table('audit_events')->where('organization_id', $org)->where('event', 'invoice.recurring_issued')->first();
        $this->assertSame('postpaid_lead', json_decode($audit->details, true, 512, JSON_THROW_ON_ERROR)['issuance_basis']);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertSame(1, DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->count());
        $this->assertSame(1, DB::table('billing_cycles')->where('subscription_id', $sub)->count());
        $this->travelBack();
    }

    public function test_postpaid_earned_default_unchanged_and_late_policy_change_not_retroactive(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata');
        $this->assertDatabaseHas('billing_accounts', ['subscription_id' => $sub, 'postpaid_issuance' => 'earned']);
        $settings = $this->getJson("$base/settings/billing")->assertOk()->json('data');
        $this->putJson("$base/settings/billing", [
            'anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'resume_mode' => 'fixed_prorata', 'postpaid_issuance' => 'lead', 'expected_version' => $settings['version'],
        ])->assertOk();
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseMissing('invoices', ['subscription_id' => $sub]);
        $this->getJson("$base/subscriptions/$sub/postpaid-forecast")->assertOk()
            ->assertJsonPath('data.status', 'available')->assertJsonPath('data.forecast.payable', false);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', [
            'subscription_id' => $sub, 'period_start' => '2027-01-10', 'period_end' => '2027-02-10',
            'issuance_basis' => 'standard', 'amount_idr' => 150000,
        ]);
        $this->travelBack();
    }

    public function test_postpaid_lead_late_issuance_after_due_and_grace_wib(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-12 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('2027-01-10', $invoice->period_start);
        $this->assertSame('2027-02-10', $invoice->period_end);
        $this->assertSame('2027-02-12', $invoice->issued_on);
        $this->assertSame('2027-02-12', $invoice->due_on);
        $this->assertSame('2027-02-16', $invoice->isolation_eligible_on);
        $this->assertSame('standard', $invoice->issuance_basis);
        $cycle = DB::table('billing_cycles')->where('invoice_id', $invoice->id)->first();
        $calc = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('standard', $calc['issuance_basis']);
        $this->assertFalse($calc['lead_issued']);
        $this->assertSame(0, $calc['unearned_days_at_issuance']);
        $this->assertSame('2027-02-03', $calc['issue_on']);
        $this->assertSame('2027-02-10', $calc['due_on']);
        $this->assertSame('2027-02-03', $calc['scheduled_issue_on']);
        $this->assertSame('2027-02-10', $calc['scheduled_due_on']);
        $this->assertSame('2027-02-12', $calc['actual_issue_on']);
        $this->assertSame('2027-02-12', $calc['actual_due_on']);
        $this->travelTo(CarbonImmutable::parse('2027-02-15 23:59:00', 'Asia/Jakarta'));
        $this->assertSame(0, $billing->run($org)['holds_requested']);
        $this->travelTo(CarbonImmutable::parse('2027-02-16 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['holds_requested']);
        $this->assertSame(1, DB::table('invoices')->where('subscription_id', $sub)->count());
        $this->travelBack();
    }

    public function test_postpaid_lead_month_end_leap_lead_zero_and_midperiod_activation(): void
    {
        $baseInput = [
            'anchor_day' => 31, 'billing_mode' => 'postpaid', 'postpaid_issuance' => 'lead', 'monthly_price_idr' => 150000,
            'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0,
        ];
        $monthEnd = BillingCalendar::preview([...$baseInput, 'cycle_month' => '2027-02', 'activation_date' => '2026-12-31']);
        $this->assertSame('2027-01-31', $monthEnd['period_start']);
        $this->assertSame('2027-02-28', $monthEnd['period_end_exclusive']);
        $this->assertSame('2027-02-21', $monthEnd['issue_on']);
        $this->assertSame('2027-02-28', $monthEnd['due_on']);
        $this->assertSame(28, $monthEnd['period_days']);
        $this->assertSame(150000, $monthEnd['total_idr']);
        $earned = BillingCalendar::preview([...$baseInput, 'postpaid_issuance' => 'earned', 'cycle_month' => '2027-02', 'activation_date' => '2026-12-31']);
        $this->assertSame('2027-02-28', $earned['issue_on']);
        $clamped = BillingCalendar::preview([...$baseInput, 'lead_days' => 30, 'cycle_month' => '2027-03', 'activation_date' => '2027-03-10']);
        $this->assertSame('2027-03-10', $clamped['issue_on']);
        $leap = BillingCalendar::preview([...$baseInput, 'cycle_month' => '2028-02', 'activation_date' => '2027-12-31']);
        $this->assertSame('2028-01-31', $leap['period_start']);
        $this->assertSame('2028-02-29', $leap['period_end_exclusive']);
        $this->assertSame('2028-02-22', $leap['issue_on']);
        $this->assertSame(29, $leap['period_days']);
        $zeroLead = BillingCalendar::preview([
            ...$baseInput, 'anchor_day' => 10, 'lead_days' => 0, 'cycle_month' => '2027-02', 'activation_date' => '2027-01-10',
        ]);
        $this->assertSame('2027-02-10', $zeroLead['issue_on']);
        $this->assertSame('2027-02-10', $zeroLead['due_on']);
        $this->assertSame('2027-02-14', $zeroLead['isolation_eligible_on']);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead', 31, 7);
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-01-23 23:59:59', 'Asia/Jakarta'));
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->travelTo(CarbonImmutable::parse('2027-01-24 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('2026-12-31', $invoice->period_start);
        $this->assertSame('2027-01-31', $invoice->period_end);
        $this->assertSame('2027-01-24', $invoice->issued_on);
        $this->assertSame(53226, (int) $invoice->amount_idr);
        $this->assertSame('postpaid_lead', $invoice->issuance_basis);
        $this->travelBack();
    }

    public function test_postpaid_lead_short_month_never_issues_before_period_start_and_caps_exposure(): void
    {
        $baseInput = [
            'anchor_day' => 10, 'billing_mode' => 'postpaid', 'postpaid_issuance' => 'lead', 'monthly_price_idr' => 150000,
            'lead_days' => 30, 'grace_days' => 3, 'rounding' => 'half_up',
            'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0,
        ];
        $postpaid = BillingCalendar::preview([...$baseInput, 'cycle_month' => '2027-03', 'activation_date' => '2027-01-10']);
        $this->assertSame('2027-02-10', $postpaid['period_start']);
        $this->assertSame('2027-03-10', $postpaid['period_end_exclusive']);
        $this->assertSame('2027-02-10', $postpaid['issue_on']);
        $this->assertSame(28, $postpaid['period_days']);
        $earned = BillingCalendar::preview([...$baseInput, 'postpaid_issuance' => 'earned', 'cycle_month' => '2027-03', 'activation_date' => '2027-01-10']);
        $this->assertSame('2027-03-10', $earned['issue_on']);
        $prepaid = BillingCalendar::preview([...$baseInput, 'billing_mode' => 'prepaid', 'cycle_month' => '2027-03', 'activation_date' => '2027-01-10']);
        $this->assertSame('2027-03-10', $prepaid['period_start']);
        $this->assertSame('2027-02-08', $prepaid['issue_on']);

        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead', 10, 30);
        DB::table('billing_accounts')->where('organization_id', $org)->where('subscription_id', $sub)
            ->update(['next_cycle_month' => '2027-03-01', 'first_cycle' => false]);
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-09 23:59:59', 'Asia/Jakarta'));
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseMissing('invoices', ['subscription_id' => $sub]);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('2027-02-10', $invoice->period_start);
        $this->assertSame('2027-03-10', $invoice->period_end);
        $this->assertSame('2027-02-10', $invoice->issued_on);
        $this->assertSame('2027-03-10', $invoice->due_on);
        $this->assertSame(150000, (int) $invoice->amount_idr);
        $calc = json_decode(DB::table('billing_cycles')->where('invoice_id', $invoice->id)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2027-02-10', $calc['issue_on']);
        $this->assertSame(28, $calc['unearned_days_at_issuance']);
        $this->assertSame(28, $calc['period_days']);
        $this->assertSame('2027-02-10', $calc['scheduled_issue_on']);
        $this->assertSame('2027-03-10', $calc['scheduled_due_on']);
        $this->assertSame('2027-02-10', $calc['actual_issue_on']);
        $this->assertSame('2027-03-10', $calc['actual_due_on']);
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice->id], 'method' => 'cash',
            'reference' => 'qa-lead30-first', 'amount_idr' => 150000, 'confirmed' => true,
        ])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-03-15 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $next = DB::table('invoices')->where('subscription_id', $sub)->where('period_start', '2027-03-10')->first();
        $this->assertSame('2027-03-15', $next->issued_on);
        $nextCalc = json_decode(DB::table('billing_cycles')->where('invoice_id', $next->id)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(26, $nextCalc['unearned_days_at_issuance']);
        $this->assertSame(31, $nextCalc['period_days']);
        $this->travelBack();
    }

    public function test_postpaid_forecast_reports_blockers_before_lead_issuance_status(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $path = "$base/subscriptions/$sub/postpaid-forecast";
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'not_due');
        $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA lead blocker'])->assertCreated()->json('data.id');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'blocked')->assertJsonPath('data.forecast', null);
        $this->fakeAppliedState($id, 'restricted');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->fakeAppliedState($id, 'enabled');
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'not_due');
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'lead_issuance');
        $this->travelTo(CarbonImmutable::parse('2027-02-10 00:00:00', 'Asia/Jakarta'));
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'awaiting_finalization');
        $this->travelBack();
    }

    public function test_discount_consumed_once_and_not_restored_by_correction(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('prepaid', 'fixed_prorata');
        $grant = $this->postJson("$base/subscriptions/$sub/discounts", [
            'request_id' => (string) Str::uuid(), 'kind' => 'nominal', 'value' => 10000,
            'starts_on' => '2027-01-10', 'cycle_limit' => 1, 'reason' => 'QA one-time discount',
        ])->assertCreated()->json('data.id');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame(140000, (int) $invoice->amount_idr);
        $this->assertDatabaseHas('billing_discounts', ['id' => $grant, 'cycles_used' => 1, 'close_reason' => 'Cycle limit reached']);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseHas('billing_discounts', ['id' => $grant, 'cycles_used' => 1]);
        $this->travelTo(CarbonImmutable::parse('2027-01-12 12:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA leave'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.corrected_idr', 101290)
            ->assertJsonPath('data.delta_idr', 38710)->assertJsonPath('data.kind', 'credit');
        $this->postJson("$reviewPath/resolve", ['expected_delta_idr' => 38710, 'note' => 'QA discounted correction', 'confirmed' => true])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'amount_idr' => 140000, 'credited_idr' => 38710, 'net_idr' => 101290]);
        $this->assertDatabaseHas('billing_discounts', ['id' => $grant, 'cycles_used' => 1, 'close_reason' => 'Cycle limit reached']);
        $this->assertNotNull(DB::table('billing_discounts')->where('id', $grant)->value('closed_at'));
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice->id], 'method' => 'cash',
            'reference' => 'qa-discount-net', 'amount_idr' => 101290, 'confirmed' => true,
        ])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'period_start' => '2027-02-10', 'amount_idr' => 150000]);
        $this->assertDatabaseHas('billing_discounts', ['id' => $grant, 'cycles_used' => 1]);
        $this->travelBack();
    }

    public function test_floor_rounding_applies_to_issued_cycle_and_preview(): void
    {
        $previewBase = [
            'cycle_month' => '2027-01', 'anchor_day' => 10, 'billing_mode' => 'prepaid', 'activation_date' => '2027-01-20',
            'monthly_price_idr' => 150000, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'floor',
            'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0,
        ];
        $this->assertSame(101612, BillingCalendar::preview($previewBase)['total_idr']);
        $this->assertSame(101613, BillingCalendar::preview([...$previewBase, 'rounding' => 'half_up'])['total_idr']);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('prepaid', 'fixed_prorata', 'earned', 10, 7, 'floor');
        $this->assertSame(1, (new RecurringBilling)->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame(101612, (int) $invoice->amount_idr);
        $calc = json_decode(DB::table('billing_cycles')->where('invoice_id', $invoice->id)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(21, $calc['chargeable_days']);
        $this->assertSame(101612, $calc['subtotal_idr']);
        $this->assertSame('floor', $calc['inputs']['rounding']);
        $this->travelBack();
    }

    public function test_complete_waiver_marks_invoice_waived_and_creates_no_financial_hold(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('prepaid', 'rolling');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA full waiver'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.corrected_idr', 0)
            ->assertJsonPath('data.delta_idr', 150000)->assertJsonPath('data.kind', 'credit');
        $this->postJson("$reviewPath/resolve", ['expected_delta_idr' => 150000, 'note' => 'Full waiver', 'confirmed' => true])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'amount_idr' => 150000, 'credited_idr' => 150000, 'net_idr' => 0, 'paid_at' => null]);
        $this->assertNotNull(DB::table('invoices')->where('id', $old->id)->value('waived_at'));
        $this->assertDatabaseCount('payments', 0);
        $this->assertTrue(ServiceHolds::unreviewedDebt($org, $sub)->where('id', $old->id)->doesntExist());
        $this->assertSame(0, DB::table('service_holds')->where('subscription_id', $sub)->where('kind', 'financial')->count());
        $this->travelBack();
    }

    public function test_postpaid_earned_interruption_uses_actual_pause_and_never_flags_lead_review(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata');
        $billing = new RecurringBilling;
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA earned pause'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->assertDatabaseCount('billing_review_items', 0);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->travelTo(CarbonImmutable::parse('2027-02-10 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('standard', $invoice->issuance_basis);
        $this->assertSame(125806, (int) $invoice->amount_idr);
        $calc = json_decode(DB::table('billing_cycles')->where('invoice_id', $invoice->id)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($calc['lead_issued']);
        $this->assertSame(0, $calc['unearned_days_at_issuance']);
        $this->assertSame(26, $calc['chargeable_days']);
        $this->assertDatabaseCount('billing_review_items', 0);
        $this->travelTo(CarbonImmutable::parse('2027-02-11 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA earned after issue'])->assertCreated();
        $this->fakeAppliedState($id, 'restricted');
        $this->assertDatabaseCount('billing_review_items', 0);
        $this->travelBack();
    }

    public function test_first_period_free_until_anchor_records_zero_cycle_then_bills_next_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('prepaid', 'fixed_prorata', 'earned', 10, 7, 'half_up', 'free_until_anchor');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['zero_cycles']);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseHas('billing_cycles', ['subscription_id' => $sub, 'period_start' => '2027-01-10', 'period_end' => '2027-02-10', 'amount_idr' => 0]);
        $this->assertDatabaseHas('billing_accounts', ['subscription_id' => $sub, 'next_cycle_month' => '2027-02-01', 'first_cycle' => false]);
        $this->travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'period_start' => '2027-02-10', 'period_end' => '2027-03-10', 'amount_idr' => 150000]);
        $this->travelBack();
    }

    public function test_fixed_free_resume_extends_pause_to_next_anchor(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('prepaid', 'fixed_free');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA fixed free'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'start_on' => '2027-01-15', 'end_on' => '2027-02-10']);
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.corrected_idr', 24194)
            ->assertJsonPath('data.delta_idr', 125806)->assertJsonPath('data.kind', 'credit');
        $this->postJson("$reviewPath/resolve", ['expected_delta_idr' => 125806, 'note' => 'Fixed free correction', 'confirmed' => true])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'amount_idr' => 150000, 'credited_idr' => 125806, 'net_idr' => 24194]);
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-fixed-free-net', 'amount_idr' => 24194, 'confirmed' => true,
        ])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', ['subscription_id' => $sub, 'period_start' => '2027-02-10', 'period_end' => '2027-03-10', 'amount_idr' => 150000]);
        $this->travelBack();
    }

    public function test_correction_blocks_all_active_va_states_and_allows_closed_states(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA VA states'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->travelTo(CarbonImmutable::parse('2027-02-07 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $subRow = DB::table('subscriptions')->where('id', $sub)->first();
        $checkout = (string) Str::uuid();
        DB::table('tripay_checkouts')->insert([
            'id' => $checkout, 'organization_id' => $org, 'customer_id' => $subRow->customer_id,
            'request_id' => (string) Str::uuid(), 'channel' => 'BRIVA', 'principal_idr' => 9677,
            'status' => 'creating', 'expires_at' => now()->addDay(), 'created_by' => auth()->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tripay_checkout_items')->insert([
            'organization_id' => $org, 'checkout_id' => $checkout, 'invoice_id' => $invoice->id, 'amount_idr' => 9677,
        ]);
        $resolve = ['expected_delta_idr' => 9677, 'note' => 'VA reconciled', 'confirmed' => true];
        foreach (['creating', 'unpaid', 'review_required'] as $status) {
            DB::table('tripay_checkouts')->where('id', $checkout)->update(['status' => $status]);
            $this->postJson("$reviewPath/resolve", $resolve)->assertConflict();
        }
        foreach (['expired', 'failed', 'exception'] as $status) {
            DB::table('tripay_checkouts')->where('id', $checkout)->update(['status' => $status]);
            $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.delta_idr', 9677);
        }
        DB::table('tripay_checkouts')->where('id', $checkout)->update(['status' => 'expired']);
        $this->postJson("$reviewPath/resolve", $resolve)->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'net_idr' => 140323]);
        $this->travelBack();
    }

    public function test_paid_rolling_prepaid_refund_correction_and_new_calendar_no_duplicate(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('prepaid', 'rolling');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-paid-rolling', 'amount_idr' => 150000, 'confirmed' => true,
        ])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-01-12 12:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA paid rolling'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.kind', 'refund')
            ->assertJsonPath('data.corrected_idr', 9677)->assertJsonPath('data.delta_idr', 140323);
        $this->postJson("$reviewPath/resolve", [
            'expected_delta_idr' => 140323, 'reference' => 'qa-paid-rolling-refund', 'returned_on' => '2027-01-20',
            'note' => 'Paid rolling refund verified', 'confirmed' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'amount_idr' => 150000, 'credited_idr' => 140323, 'net_idr' => 9677]);
        $this->assertNotNull(DB::table('invoices')->where('id', $old->id)->value('paid_at'));
        $this->assertSame(150000, (int) DB::table('payment_allocations')->where('invoice_id', $old->id)->sum('amount_idr'));
        $this->assertDatabaseHas('invoice_adjustments', ['invoice_id' => $old->id, 'kind' => 'refund', 'amount_idr' => 140323, 'reference' => 'qa-paid-rolling-refund']);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.received_idr', 150000)
            ->assertJsonPath('data.refunded_idr', 140323)->assertJsonPath('data.net_received_idr', 9677)
            ->assertJsonPath('data.net_invoiced_idr', 9677);
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', [
            'subscription_id' => $sub, 'period_start' => '2027-01-20', 'period_end' => '2027-02-20',
            'amount_idr' => 150000, 'schedule_revision' => 2,
        ]);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseCount('invoices', 2);
        $this->travelBack();
    }

    public function test_postpaid_lead_unearned_counts_only_chargeable_future_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        DB::table('billing_pauses')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $org, 'subscription_id' => $sub,
            'start_on' => '2027-02-05', 'end_on' => '2027-02-07', 'created_at' => now(),
        ]);
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('postpaid_lead', $invoice->issuance_basis);
        $this->assertSame(140323, (int) $invoice->amount_idr);
        $calc = json_decode(DB::table('billing_cycles')->where('invoice_id', $invoice->id)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(29, $calc['chargeable_days']);
        $this->assertSame(31, $calc['period_days']);
        $this->assertSame(5, $calc['unearned_days_at_issuance']);
        $this->assertSame('2027-02-03', $calc['actual_issue_on']);
        $this->assertSame('2027-02-10', $calc['actual_due_on']);
        $this->travelBack();
    }

    public function test_postpaid_forecast_not_due_for_no_payable_cycle_and_free_first_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead', 10, 30, 'half_up', 'free_until_anchor');
        $path = "$base/subscriptions/$sub/postpaid-forecast";
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'not_due')->assertJsonPath('data.forecast', null);
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['zero_cycles']);
        $this->assertDatabaseCount('invoices', 0);
        $cycle = DB::table('billing_cycles')->where('subscription_id', $sub)->first();
        $calc = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('standard', $calc['issuance_basis']);
        $this->assertFalse($calc['lead_issued']);
        $this->assertSame(0, $calc['unearned_days_at_issuance']);
        $this->assertSame(0, $calc['chargeable_days']);
        $this->travelBack();
    }

    public function test_historical_adjustment_without_issuance_basis_reads_safely(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA legacy adjustment'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-02-07 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $adj = $this->postJson("$reviewPath/resolve", [
            'expected_delta_idr' => 9677, 'note' => 'QA legacy read adjustment', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $stored = json_decode(DB::table('invoice_adjustments')->where('id', $adj)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('postpaid_lead', $stored['issuance_basis']);
        unset($stored['issuance_basis']);
        DB::table('invoice_adjustments')->where('id', $adj)->update(['calculation' => json_encode($stored, JSON_THROW_ON_ERROR)]);
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.resolved', true)
            ->assertJsonPath('data.adjustment.calculation.issuance_basis', 'postpaid_lead');
        $after = json_decode(DB::table('invoice_adjustments')->where('id', $adj)->value('calculation'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('issuance_basis', $after);
        $this->postJson("$reviewPath/resolve", [
            'expected_delta_idr' => 9677, 'note' => 'QA legacy read adjustment', 'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.calculation.issuance_basis', 'postpaid_lead');
        $this->travelBack();
    }

    public function test_correction_preserves_historical_snapshot_and_handles_legacy_cycle_fields(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $billing = new RecurringBilling;
        $this->travelTo(CarbonImmutable::parse('2027-02-03 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $cycle = DB::table('billing_cycles')->where('invoice_id', $invoice->id)->first();
        $legacy = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
        unset($legacy['inputs']['postpaid_issuance'], $legacy['issuance_basis'], $legacy['lead_issued'],
            $legacy['unearned_days_at_issuance'], $legacy['scheduled_issue_on'], $legacy['scheduled_due_on'],
            $legacy['actual_issue_on'], $legacy['actual_due_on']);
        DB::table('billing_cycles')->where('id', $cycle->id)->update(['calculation' => json_encode($legacy, JSON_THROW_ON_ERROR)]);
        $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA legacy cycle'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-02-07 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $invoice->id)->whereNull('resolved_at')->first();
        $this->getJson("$base/billing/reviews/$review->id")->assertOk()
            ->assertJsonPath('data.corrected_idr', 140323)
            ->assertJsonPath('data.delta_idr', 9677)
            ->assertJsonPath('data.issuance_basis', 'postpaid_lead')
            ->assertJsonPath('data.calculation.issuance_basis', 'postpaid_lead')
            ->assertJsonPath('data.calculation.lead_issued', true)
            ->assertJsonPath('data.calculation.unearned_days_at_issuance', 0)
            ->assertJsonPath('data.calculation.issue_on', '2027-02-03')
            ->assertJsonPath('data.calculation.due_on', '2027-02-10');
        $this->travelBack();
    }

    public function test_repeated_same_day_rolling_restore_does_not_zero_credit_replacement(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('prepaid', 'rolling');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->travelTo(CarbonImmutable::parse('2027-01-12 12:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA first rolling pause'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA first restore'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $firstAdjustment = $this->postJson("$reviewPath/resolve", [
            'expected_delta_idr' => 140323, 'note' => 'Approved first rolling correction', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-rolling-first-net', 'amount_idr' => 9677, 'confirmed' => true,
        ])->assertCreated();
        $this->assertSame(1, $billing->run($org)['issued']);
        $firstRollover = DB::table('billing_rollovers')->where('subscription_id', $sub)->first();
        $replacement = DB::table('invoices')->where('subscription_id', $sub)->where('schedule_revision', 2)->first();
        $this->assertNotNull($replacement);
        $this->assertSame(150000, (int) $replacement->amount_idr);
        $this->assertSame('2027-01-20', $replacement->period_start);
        $this->assertNull(DB::table('billing_cycles')->where('invoice_id', $replacement->id)->value('cutoff_on'));
        // Same-day second restriction/restoration after the first rollover was processed: date-only pause [Jan20, Jan20) has zero days.
        $hold2 = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA same-day second pause'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->postJson("$base/subscriptions/$sub/holds/$hold2/release", ['reason' => 'QA same-day second restore'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'start_on' => '2027-01-20', 'end_on' => '2027-01-20']);
        $this->assertDatabaseCount('billing_rollovers', 1);
        $sameRollover = DB::table('billing_rollovers')->where('subscription_id', $sub)->first();
        $this->assertSame($firstRollover->id, $sameRollover->id);
        $this->assertNotNull($sameRollover->processed_at);
        $this->assertNull(DB::table('billing_cycles')->where('invoice_id', $replacement->id)->value('cutoff_on'));
        $this->assertDatabaseHas('invoices', ['id' => $replacement->id, 'amount_idr' => 150000, 'credited_idr' => 0, 'net_idr' => 150000]);
        $this->assertDatabaseMissing('billing_review_items', ['invoice_id' => $replacement->id, 'reason' => 'rolling_resume_review']);
        $sameDayReview = DB::table('billing_review_items')->where('invoice_id', $replacement->id)->whereNull('resolved_at')->first();
        $this->assertNotNull($sameDayReview);
        $sameDayPath = "$base/billing/reviews/$sameDayReview->id";
        $this->getJson($sameDayPath)->assertOk()->assertJsonPath('data.corrected_idr', 150000)
            ->assertJsonPath('data.delta_idr', 0)->assertJsonPath('data.kind', 'no_change');
        $this->postJson("$sameDayPath/resolve", [
            'expected_delta_idr' => 0, 'note' => 'Same-day date-only pause needs no credit', 'confirmed' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $replacement->id, 'amount_idr' => 150000, 'credited_idr' => 0, 'net_idr' => 150000]);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'credited_idr' => 140323, 'net_idr' => 9677]);
        $this->assertDatabaseHas('invoice_adjustments', ['id' => $firstAdjustment, 'invoice_id' => $old->id, 'kind' => 'credit', 'amount_idr' => 140323]);
        $this->assertDatabaseHas('invoice_adjustments', ['invoice_id' => $replacement->id, 'kind' => 'no_change', 'amount_idr' => 0]);
        $this->assertTrue(DB::table('invoice_adjustments')->where('invoice_id', $replacement->id)->where('amount_idr', '>', 0)->doesntExist());
        $this->travelBack();
    }

    public function test_repeated_same_day_postpaid_lead_rolling_restore_does_not_zero_credit_replacement(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-28 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('postpaid', 'rolling', 'lead', 28, 30);
        $billing = new RecurringBilling;
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->travelTo(CarbonImmutable::parse('2027-01-29 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->assertSame('postpaid_lead', $old->issuance_basis);
        $this->assertSame(150000, (int) $old->amount_idr);
        $this->assertSame('2027-01-28', $old->period_start);
        $this->assertSame('2027-02-28', $old->period_end);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA first postpaid rolling pause'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-02-28 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA first postpaid restore'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.corrected_idr', 62903)
            ->assertJsonPath('data.delta_idr', 87097)->assertJsonPath('data.kind', 'credit');
        $firstAdjustment = $this->postJson("$reviewPath/resolve", [
            'expected_delta_idr' => 87097, 'note' => 'Approved first postpaid rolling correction', 'confirmed' => true,
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-postpaid-rolling-first-net', 'amount_idr' => 62903, 'confirmed' => true,
        ])->assertCreated();
        $this->assertSame(1, $billing->run($org)['issued']);
        $firstRollover = DB::table('billing_rollovers')->where('subscription_id', $sub)->first();
        $replacement = DB::table('invoices')->where('subscription_id', $sub)->where('schedule_revision', 2)->first();
        $this->assertNotNull($replacement);
        $this->assertSame(150000, (int) $replacement->amount_idr);
        $this->assertSame('2027-02-28', $replacement->period_start);
        $this->assertSame('postpaid_lead', $replacement->issuance_basis);
        $this->assertNull(DB::table('billing_cycles')->where('invoice_id', $replacement->id)->value('cutoff_on'));
        // Same-day second restriction/restoration after the first rollover was processed: date-only pause [Feb28, Feb28) has zero days.
        $hold2 = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA same-day second postpaid pause'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->postJson("$base/subscriptions/$sub/holds/$hold2/release", ['reason' => 'QA same-day second postpaid restore'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'start_on' => '2027-02-28', 'end_on' => '2027-02-28']);
        $this->assertDatabaseCount('billing_rollovers', 1);
        $sameRollover = DB::table('billing_rollovers')->where('subscription_id', $sub)->first();
        $this->assertSame($firstRollover->id, $sameRollover->id);
        $this->assertNotNull($sameRollover->processed_at);
        $this->assertNull(DB::table('billing_cycles')->where('invoice_id', $replacement->id)->value('cutoff_on'));
        $this->assertDatabaseHas('invoices', ['id' => $replacement->id, 'amount_idr' => 150000, 'credited_idr' => 0, 'net_idr' => 150000]);
        $this->assertDatabaseMissing('billing_review_items', ['invoice_id' => $replacement->id, 'reason' => 'rolling_resume_review']);
        $sameDayReview = DB::table('billing_review_items')->where('invoice_id', $replacement->id)->whereNull('resolved_at')->first();
        $this->assertNotNull($sameDayReview);
        $sameDayPath = "$base/billing/reviews/$sameDayReview->id";
        $this->getJson($sameDayPath)->assertOk()->assertJsonPath('data.corrected_idr', 150000)
            ->assertJsonPath('data.delta_idr', 0)->assertJsonPath('data.kind', 'no_change')
            ->assertJsonPath('data.issuance_basis', 'postpaid_lead');
        $this->postJson("$sameDayPath/resolve", [
            'expected_delta_idr' => 0, 'note' => 'Same-day date-only pause needs no credit', 'confirmed' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('invoices', ['id' => $replacement->id, 'amount_idr' => 150000, 'credited_idr' => 0, 'net_idr' => 150000]);
        $this->assertSame(0, $billing->run($org)['issued']);
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseHas('invoices', ['id' => $old->id, 'credited_idr' => 87097, 'net_idr' => 62903]);
        $this->assertDatabaseHas('invoice_adjustments', ['id' => $firstAdjustment, 'invoice_id' => $old->id, 'kind' => 'credit', 'amount_idr' => 87097]);
        $this->assertDatabaseHas('invoice_adjustments', ['invoice_id' => $replacement->id, 'kind' => 'no_change', 'amount_idr' => 0]);
        $this->assertTrue(DB::table('invoice_adjustments')->where('invoice_id', $replacement->id)->where('amount_idr', '>', 0)->doesntExist());
        $this->travelBack();
    }

    public function test_fixed_free_restore_exactly_on_anchor_does_not_waive_next_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $id] = $this->activeBillingFixture('prepaid', 'fixed_free');
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $old = DB::table('invoices')->where('subscription_id', $sub)->where('kind', 'recurring')->first();
        $this->travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Jakarta'));
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'cuti', 'reason' => 'QA fixed free boundary'])->assertCreated()->json('data.id');
        $this->fakeAppliedState($id, 'restricted');
        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        $this->postJson("$base/subscriptions/$sub/holds/$hold/release", ['reason' => 'QA restored on anchor'])->assertOk();
        $this->fakeAppliedState($id, 'enabled');
        // Date-only "free remainder" ends at the anchor boundary; it must not waive the new period that starts today.
        $this->assertDatabaseHas('billing_pauses', ['subscription_id' => $sub, 'start_on' => '2027-01-15', 'end_on' => '2027-02-10']);
        $review = DB::table('billing_review_items')->where('invoice_id', $old->id)->whereNull('resolved_at')->first();
        $reviewPath = "$base/billing/reviews/$review->id";
        $this->getJson($reviewPath)->assertOk()->assertJsonPath('data.corrected_idr', 24194)
            ->assertJsonPath('data.delta_idr', 125806)->assertJsonPath('data.kind', 'credit');
        $this->postJson("$reviewPath/resolve", [
            'expected_delta_idr' => 125806, 'note' => 'Fixed free remainder only', 'confirmed' => true,
        ])->assertCreated();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$old->id], 'method' => 'cash',
            'reference' => 'qa-fixed-free-boundary', 'amount_idr' => 24194, 'confirmed' => true,
        ])->assertCreated();
        $this->assertSame(1, $billing->run($org)['issued']);
        $this->assertDatabaseHas('invoices', [
            'subscription_id' => $sub, 'period_start' => '2027-02-10', 'period_end' => '2027-03-10',
            'amount_idr' => 150000, 'schedule_revision' => 1,
        ]);
        $this->travelBack();
    }

    public function test_reversal_of_active_service_waits_for_earned_period_and_preserves_independent_holds(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta'));
        [$org, $base, $sub, $intent] = $this->activeBillingFixture('postpaid', 'fixed_prorata', 'lead');
        $customer = DB::table('subscriptions')->where('id', $sub)->value('customer_id');
        DB::table('customer_accounts')->where('id', $customer)->update(['email' => 'qa@example.test']);
        config(['tripay.enabled' => true, 'tripay.sandbox' => true, 'tripay.organization_id' => $org,
            'tripay.reversal_resolution_enabled' => true, 'tripay.merchant_code' => 'QA',
            'tripay.api_key' => 'synthetic-test-token', 'tripay.private_key' => 'synthetic-test-signing-key', 'tripay.channels' => ['BRIVA']]);
        $this->travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Jakarta'));
        $billing = new RecurringBilling;
        $this->assertSame(1, $billing->run($org)['issued']);
        $invoice = DB::table('invoices')->where('subscription_id', $sub)->first();
        $this->assertSame(150000, $invoice->amount_idr);
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$status, &$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => [
                'merchant_ref' => $checkoutId, 'reference' => 'QA-ACTIVE-REVERSAL', 'payment_method' => 'BRIVA',
                'amount' => 154000, 'fee_customer' => 4000, 'fee_merchant' => 0, 'total_fee' => 4000,
                'amount_received' => 150000, 'status' => $status, 'pay_code' => '1234567890', 'paid_at' => now()->timestamp,
            ]]);
        });
        $id = $this->postJson("$base/payments/tripay", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice->id], 'channel' => 'BRIVA',
        ])->assertCreated()->json('data.id');
        $status = 'PAID';
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()->assertJsonPath('data.status', 'paid');
        $status = 'REFUND';
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()->assertJsonPath('data.review_reason', 'provider_reversal');
        $path = "$base/payments/tripay/$id/reversal";
        $body = ['principal_idr' => 150000, 'evidence_reference' => 'qa-active-settlement', 'reversed_on' => '2027-02-03',
            'replacement_due_on' => '2027-02-10', 'note' => 'Synthetic full settlement reconciliation', 'confirmed' => true];
        $this->postJson($path, $body)->assertConflict();
        $this->assertDatabaseCount('tripay_reversals', 0);
        $this->assertTrue(TriPay::disputed($org, $sub));
        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        $before = DB::table('network_intents')->where('id', $intent)->first();
        $outbox = DB::table('provisioning_outbox')->count();
        $result = $this->postJson($path, $body)->assertCreated()->assertJsonCount(1, 'data.replacements')->json('data');
        $replacement = $result['replacements'][0]['replacement_invoice_id'];
        $this->assertEquals($before, DB::table('network_intents')->where('id', $intent)->first());
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'active']);
        $this->assertDatabaseCount('service_holds', 0);
        $this->assertDatabaseCount('provisioning_outbox', $outbox);
        $this->assertFalse(TriPay::disputed($org, $sub));
        $this->travelTo(CarbonImmutable::parse('2027-02-15 10:00:00', 'Asia/Jakarta'));
        $billing->run($org);
        $this->assertDatabaseCount('service_holds', 0);
        $this->assertFalse(ServiceHolds::unreviewedDebt($org, $sub)->where('id', $replacement)->exists());
        $hold = $this->postJson("$base/subscriptions/$sub/holds", ['kind' => 'manual', 'reason' => 'Independent QA hold'])->assertCreated()->json('data.id');
        $held = DB::table('network_intents')->where('id', $intent)->first();
        $outbox = DB::table('provisioning_outbox')->count();
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$replacement], 'method' => 'cash',
            'reference' => 'qa-active-replacement', 'amount_idr' => 150000, 'confirmed' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('service_holds', ['id' => $hold, 'released_at' => null]);
        $this->assertEquals($held, DB::table('network_intents')->where('id', $intent)->first());
        $this->assertDatabaseCount('provisioning_outbox', $outbox);
        $this->travelBack();
    }

    private function activeBillingFixture(string $mode, string $resume, string $postpaidIssuance = 'earned', int $anchor = 10, int $lead = 7, string $rounding = 'half_up', string $firstPeriod = 'prorata'): array
    {
        $owner = $this->user('+6286200000891');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base, 'rolling-test', $mode);
        $network = $this->networkFixture($base, $product);
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'QA',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $intent = $this->postJson("$base/subscriptions/$sub/network-intent", [
            ...$network, 'ip_address' => '192.168.100.5', 'pppoe_username' => 'qa-rollover',
        ])->assertCreated()->json('data.id');
        $this->putJson("$base/settings/billing", [
            'anchor_day' => $anchor, 'lead_days' => $lead, 'grace_days' => 3, 'rounding' => $rounding,
            'resume_mode' => 'fixed_prorata', 'postpaid_issuance' => $postpaidIssuance, 'expected_version' => 0,
        ])->assertOk();
        $record = DB::table('subscriptions')->where('id', $sub)->first();
        $this->putJson("$base/customers/$record->customer_id/billing-policy", [
            'anchor_day' => null, 'resume_mode' => $resume, 'expected_version' => 0,
        ])->assertOk();
        // Synthetic verified-state fixture: worker/transport lifecycle is exercised separately above.
        DB::table('network_intents')->where('id', $intent)->update([
            'desired_state' => 'enabled', 'applied_state' => 'enabled', 'applied_version' => 1, 'applied_at' => now(),
            'installation_confirmed_at' => now(), 'installation_confirmed_by' => $owner->id, 'installation_note' => 'QA',
            'activation_verified_at' => now(), 'first_period' => $firstPeriod,
        ]);
        RecurringBilling::enroll($record, DB::table('network_intents')->where('id', $intent)->first());
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $intent]);

        return [$org, $base, $sub, $intent];
    }

    private function fakeAppliedState(string $id, string $state): void
    {
        $row = DB::table('network_intents')->where('id', $id)->first();
        $this->assertSame($state, $row->desired_state);
        DB::table('network_intents')->where('id', $id)->update(['applied_state' => $state, 'applied_version' => $row->version, 'applied_at' => now()]);
        if ($state === 'restricted') {
            ServiceHolds::applied($row);
        } else {
            ServiceHolds::restored($row);
        }
    }

    public function test_dynamic_pool_projection_and_verified_session_require_approved_exact_range(): void
    {
        $owner = $this->user('+6286200000911');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base);
        $network = $this->networkFixture($base, $product);
        $domain = DB::table('nas_devices')->where('id', $network['nas_id'])->value('domain_id');
        $poolInput = ['name' => 'Dynamic QA', 'domain_id' => $domain, 'network' => '192.0.2.0/24', 'allocation_mode' => 'dynamic_pppoe',
            'dynamic_nas_id' => $network['nas_id'], 'external_pool_name' => 'qa-dynamic'];
        $pool = $this->postJson("$base/network/pools", $poolInput)->assertCreated()->json('data.id');
        $this->postJson("$base/network/pools", [...$poolInput, 'name' => 'Overlapping', 'network' => '192.0.2.0/25'])->assertConflict();
        $this->postJson("$base/network/exclusions", ['pool_id' => $pool, 'network' => '192.0.2.5/32', 'reason' => 'QA'])->assertConflict();
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'QA',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $input = [...$network, 'pool_id' => $pool, 'access_mode' => 'pppoe_dynamic', 'pppoe_username' => 'qa-dynamic-user'];
        $path = "$base/subscriptions/$sub/network-intent";
        $this->postJson($path, [...$input, 'ip_address' => '192.0.2.10'])->assertUnprocessable();
        $this->postJson($path, [...$input, 'pool_id' => $network['pool_id']])->assertConflict();
        $id = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.ip_address', null)
            ->assertJsonPath('data.dynamic_pool', 'qa-dynamic')->json('data.id');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson("$base/network/intents/$id/manifest")->assertOk()->assertJsonPath('data.targets.0.pool_name', 'qa-dynamic');
        config(['network.enabled' => true, 'network.organization_id' => $org, 'network.targets' => [
            $network['nas_id'] => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic',
                'dynamic_pools' => ['qa-dynamic' => '192.0.2.0/24']],
        ]]);
        $secret = null;
        $address = null;
        $drift = true;
        Http::fake(function ($request) use (&$secret, &$address, &$drift) {
            if ($request->method() === 'GET') {
                return Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
                    '/rest/ip/pool' => [['name' => 'qa-dynamic', 'ranges' => $drift ? '192.0.2.5-192.0.2.254' : '192.0.2.1-192.0.2.254', 'next-pool' => 'none']],
                    '/rest/ppp/profile' => [['name' => 'existing-qa-profile']],
                    '/rest/ppp/secret' => $secret ? [$secret] : [],
                    '/rest/ppp/active' => $address ? [['name' => 'qa-dynamic-user', 'address' => $address, 'service' => 'pppoe']] : [],
                    default => throw new RuntimeException('Unexpected test route'),
                });
            }
            $secret = ['.id' => '*A', ...$request->data()];

            return Http::response($secret);
        });
        $this->postJson("$base/network/intents/$id/queue", ['expected_version' => 1])->assertOk();
        $worker = new Provisioning;
        $this->assertSame(1, $worker->sync($org)['failed']);
        $this->assertNull($secret);
        $this->assertDatabaseMissing('radreply', ['username' => 'qa-dynamic-user'], 'aaa');
        $drift = false;
        $this->travel(3)->minutes();
        $this->assertSame(1, $worker->sync($org)['applied']);
        $this->assertSame('qa-dynamic', $secret['remote-address']);
        $this->assertDatabaseHas('radreply', ['username' => 'qa-dynamic-user', 'attribute' => 'Framed-Pool', 'value' => 'qa-dynamic'], 'aaa');
        $this->putJson("$base/settings/billing", [
            'anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'expected_version' => 0,
        ])->assertOk();
        $this->postJson("$base/network/intents/$id/confirm-installation", ['expected_version' => 1, 'note' => 'QA', 'first_period' => 'prorata'])->assertOk();
        $this->assertSame(1, $worker->sync($org)['applied']);
        $address = '198.51.100.4';
        $this->assertSame(0, $worker->sync($org)['activated']);
        $address = '192.0.2.255';
        $this->assertSame(0, $worker->sync($org)['activated']);
        $address = '192.0.2.10';
        $this->assertSame(1, $worker->sync($org)['activated']);
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'active']);
        $this->travelBack();
    }

    public function test_ipoe_reserves_mac_and_circuit_but_waits_for_verified_circuit_capability(): void
    {
        $owner = $this->user('+6286200000912');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base, 'ipoe', 'prepaid', 'ipoe');
        $network = $this->networkFixture($base, $product);
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'QA',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $input = [...$network, 'access_mode' => 'ipoe_fixed', 'ip_address' => '192.168.100.5',
            'mac_address' => '02:AA:00:00:00:01', 'circuit_id' => 'qa-port/vlan-100'];
        $path = "$base/subscriptions/$sub/network-intent";
        $this->postJson($path, [...$input, 'mac_address' => '01:AA:00:00:00:01'])->assertUnprocessable();
        $this->postJson($path, [...$input, 'circuit_id' => null])->assertUnprocessable();
        $id = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.mac_address', '02:aa:00:00:00:01')->json('data.id');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('provisioning_outbox', 2);
        $this->getJson("$base/network/intents/$id/manifest")->assertOk()->assertJsonCount(2, 'data.targets')
            ->assertJsonPath('data.blocked_reason', 'dedicated_circuit_capability_not_verified');
        $this->postJson("$base/network/intents/$id/queue", ['expected_version' => 1])->assertConflict();
        $this->postJson("$base/network/intents/$id/confirm-installation", ['expected_version' => 1, 'note' => 'QA', 'first_period' => 'prorata'])->assertConflict();
        [$customer, $location] = $this->locationFixture($base);
        $second = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');
        $order = $this->postJson("$base/subscriptions/$second/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'QA',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $secondPath = "$base/subscriptions/$second/network-intent";
        $this->postJson($secondPath, [...$input, 'ip_address' => '192.168.100.6', 'circuit_id' => 'qa-port/vlan-101'])->assertConflict();
        $this->postJson($secondPath, [...$input, 'ip_address' => '192.168.100.6', 'mac_address' => '02:AA:00:00:00:02'])->assertConflict();
        $this->postJson($secondPath, [...$input, 'mac_address' => '02:AA:00:00:00:02', 'circuit_id' => 'qa-port/vlan-101'])->assertConflict();
        $this->postJson($secondPath, [...$input, 'ip_address' => '192.168.100.6', 'mac_address' => '02:AA:00:00:00:02', 'circuit_id' => 'qa-port/vlan-101'])->assertCreated();
        $this->assertDatabaseCount('network_credentials', 0);
        $this->assertDatabaseCount('provisioning_outbox', 4);
        $this->assertSame(4, DB::table('provisioning_outbox')->where('status', 'blocked')->count());
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'status' => 'pending_installation']);
        Http::assertNothingSent();
    }

    public function test_provider_reversal_blocks_provisioning_gate_queue_confirm_and_enable_sync(): void
    {
        $owner = $this->user('+628****0895');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";
        [$sub, $product] = $this->subscriptionFixture($base, 'reversal-gate');
        $network = $this->networkFixture($base, $product);
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $invoice = $this->postJson("$base/installation-orders/$order/invoice", [
            'due_on' => now('Asia/Jakarta')->addDays(3)->toDateString(),
        ])->assertCreated()->json('data.id');
        $customer = DB::table('subscriptions')->where('id', $sub)->value('customer_id');
        $payment = (string) Str::uuid();
        $checkout = (string) Str::uuid();
        $now = now();
        DB::table('payments')->insert([
            'id' => $payment, 'organization_id' => $org, 'request_id' => $checkout, 'method' => 'tripay',
            'reference' => 'QA-REVERSAL-REF', 'customer_id' => $customer, 'amount_idr' => 100000,
            'gateway_fee_idr' => 4000, 'verified_by' => null, 'verified_at' => $now,
            'unallocated_idr' => 0, 'exception_reason' => null,
        ]);
        DB::table('payment_allocations')->insert([
            'organization_id' => $org, 'payment_id' => $payment, 'invoice_id' => $invoice, 'amount_idr' => 100000,
        ]);
        DB::table('invoices')->where('organization_id', $org)->where('id', $invoice)->update(['paid_at' => $now, 'updated_at' => $now]);
        DB::table('installation_orders')->where('organization_id', $org)->where('id', $order)
            ->update(['status' => 'ready_for_provisioning', 'version' => 3, 'updated_at' => $now]);
        DB::table('tripay_checkouts')->insert([
            'id' => $checkout, 'organization_id' => $org, 'customer_id' => $customer, 'request_id' => (string) Str::uuid(),
            'channel' => 'BRIVA', 'provider_reference' => 'QA-REVERSAL-REF', 'principal_idr' => 100000,
            'fee_customer_idr' => 4000, 'total_idr' => 104000, 'pay_code' => '1234567890',
            'status' => 'review_required', 'review_reason' => 'provider_reversal', 'expires_at' => $now->copy()->addDay(),
            'created_by' => $owner->id, 'payment_id' => $payment, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('tripay_checkout_items')->insert([
            'organization_id' => $org, 'checkout_id' => $checkout, 'invoice_id' => $invoice, 'amount_idr' => 100000,
        ]);
        $input = [...$network, 'ip_address' => '192.168.100.5', 'pppoe_username' => 'qa-reversal-gate'];
        $path = "$base/subscriptions/$sub/network-intent";
        $this->postJson($path, $input)->assertConflict();

        DB::table('tripay_checkouts')->where('id', $checkout)->update(['status' => 'paid']);
        $intent = $this->postJson($path, $input)->assertCreated()->json('data.id');
        DB::table('tripay_checkouts')->where('id', $checkout)->update(['status' => 'review_required']);
        $intentPath = "$base/network/intents/$intent";
        $this->postJson("$intentPath/queue", ['expected_version' => 1])->assertConflict();
        $this->postJson("$intentPath/confirm-installation", [
            'expected_version' => 1, 'note' => 'QA reversal', 'first_period' => 'prorata',
        ])->assertConflict();

        DB::table('network_intents')->where('organization_id', $org)->where('id', $intent)->update([
            'desired_state' => 'enabled', 'version' => 2, 'applied_version' => 1, 'applied_state' => 'disabled',
            'applied_at' => $now, 'installation_confirmed_at' => $now, 'installation_confirmed_by' => $owner->id,
            'installation_note' => 'QA reversal', 'first_period' => 'prorata',
        ]);
        Provisioning::queue(DB::table('network_intents')->where('organization_id', $org)->where('id', $intent)->first());
        config(['network.enabled' => true, 'network.organization_id' => $org, 'network.targets' => [
            $network['nas_id'] => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic',
                'restricted_local_profile' => 'restricted-qa-profile', 'restricted_radius_group' => 'restricted-qa-group'],
        ]]);
        $this->assertSame(1, (new Provisioning)->sync($org)['failed']);
        $this->assertDatabaseHas('network_intents', ['id' => $intent, 'applied_version' => 1, 'applied_state' => 'disabled']);
        $this->assertDatabaseHas('provisioning_outbox', ['intent_id' => $intent, 'version' => 2, 'status' => 'failed']);
        Http::assertNothingSent();
    }

    private function networkFixture(string $base, string $product): array
    {
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic routing domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic pool', 'domain_id' => $domain, 'network' => '192.168.100.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", [
            'nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1, 'local_profile' => 'existing-qa-profile', 'radius_group' => 'existing-qa-group',
        ])->assertCreated()->json('data.id');

        return ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping];
    }

    private function subscriptionFixture(string $base, string $code = 'test', string $mode = 'prepaid', string $access = 'pppoe'): array
    {
        [$customer, $location] = $this->locationFixture($base);
        $product = $this->postJson("$base/products", ['code' => $code, ...$this->terms(), 'billing_mode' => $mode, 'access_type' => $access])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');

        return [$sub, $product];
    }

    private function terms(): array
    {
        return [
            'name' => 'Synthetic internet', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install', 'available' => true,
        ];
    }

    private function locationFixture(string $base): array
    {
        $customer = $this->postJson("$base/customers", [
            'name' => 'Synthetic', 'segment' => 'residential', 'phone' => null, 'email' => null,
        ])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", [
            'label' => 'Test site', 'address' => 'Synthetic address',
        ])->assertCreated()->json('data.id');

        return [$customer, $location];
    }

    private function user(string $phone): User
    {
        $user = User::create(['name' => 'Synthetic', 'phone' => $phone, 'password' => Hash::make('test-password-long')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function organization(User $owner): int
    {
        $id = DB::table('organizations')->insertGetId(['name' => 'Synthetic', 'slug' => 'customer-'.bin2hex(random_bytes(6))]);
        DB::table('organization_memberships')->insert(['organization_id' => $id, 'user_id' => $owner->id, 'is_owner' => true]);

        return $id;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }
}
