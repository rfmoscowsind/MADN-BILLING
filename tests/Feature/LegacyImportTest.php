<?php

namespace Tests\Feature;

use App\Domain\Billing\RecurringBilling;
use App\Domain\Migration\BillingNewBatchPlanner;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class LegacyImportTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(getenv('PR8_TEST_DATABASE') ?: 'madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_import_dry_run_control_totals_atomic_commit_and_opening_collection(): void
    {
        [$org, $base, $product] = $this->fixture('+6286200000921');
        $input = $this->payload($product);
        $path = "$base/migration/imports";
        $this->postJson($path, [...$input, 'expected_totals' => [...$input['expected_totals'], 'opening_idr' => 174999]])->assertUnprocessable();
        $this->assertDatabaseCount('legacy_imports', 0);
        $draft = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.totals.opening_idr', 175000)
            ->assertJsonCount(0, 'data.conflicts')->assertJsonCount(3, 'data.services')->json('data');
        $this->assertDatabaseCount('customer_accounts', 0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $draft['id']);
        $confirm = ['expected_digest' => $draft['digest'], 'note' => 'QA export totals reconciled', 'confirmed' => true];
        $commit = "$path/{$draft['id']}/commit";
        $this->postJson($commit, [...$confirm, 'expected_digest' => str_repeat('0', 64)])->assertConflict();
        $this->postJson($commit, $confirm)->assertOk()->assertJsonCount(8, 'data.mapping');
        $this->postJson($commit, $confirm)->assertOk()->assertJsonCount(8, 'data.mapping');
        $this->assertDatabaseCount('customer_accounts', 1);
        $this->assertDatabaseHas('customer_accounts', ['organization_id' => $org, 'phone' => '+6286200000929']);
        $this->assertDatabaseCount('service_locations', 2);
        $this->assertSame(3, DB::table('subscriptions')->where('status', 'legacy_unbound')->whereNull('activated_at')->count());
        $this->assertSame(175000, (int) DB::table('invoices')->where('kind', 'legacy_opening')->sum('amount_idr'));
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('installation_orders', 0);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('billing_accounts', 0);
        $sub = DB::table('subscriptions')->first()->id;
        $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 0, 'installation_timing' => 'free',
        ])->assertConflict();
        $this->assertSame(0, (new RecurringBilling)->run($org)['issued']);
        $duplicate = $this->postJson($path, [...$input, 'request_id' => (string) Str::uuid()])->assertCreated()
            ->assertJsonCount(8, 'data.conflicts')->json('data');
        $this->postJson("$path/{$duplicate['id']}/commit", [...$confirm, 'expected_digest' => $duplicate['digest']])->assertConflict();
        $this->assertDatabaseCount('invoices', 2);
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.opening_balance_idr', 175000)
            ->assertJsonPath('data.new_billed_idr', 0)->assertJsonPath('data.outstanding_idr', 175000);
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => DB::table('invoices')->pluck('id')->all(),
            'method' => 'cash', 'reference' => 'qa-opening-collection', 'amount_idr' => 175000, 'confirmed' => true,
        ])->assertCreated();
        $this->getJson("$base/finance/summary")->assertOk()->assertJsonPath('data.opening_balance_idr', 175000)
            ->assertJsonPath('data.new_billed_idr', 0)->assertJsonPath('data.outstanding_idr', 0)->assertJsonPath('data.net_received_idr', 175000);
        $this->assertSame(3, DB::table('subscriptions')->where('status', 'legacy_unbound')->count());
        Http::assertNothingSent();
    }

    public function test_import_rejects_cross_tenant_mapping_duplicates_and_unapproved_actor(): void
    {
        [$org, $base, $product] = $this->fixture('+6286200000922');
        $input = $this->payload($product);
        $input['customers'][0]['locations'][0]['services'][1]['legacy_id'] = 'S1';
        $path = "$base/migration/imports";
        $draft = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.conflicts.0.reason', 'duplicate_source_key_in_batch')->json('data');
        $this->postJson("$path/{$draft['id']}/commit", ['expected_digest' => $draft['digest'], 'note' => 'QA', 'confirmed' => true])->assertConflict();
        [$other, $otherBase] = $this->fixture('+6286200000923');
        $this->getJson("$path/{$draft['id']}")->assertNotFound();
        $foreign = $this->postJson("$otherBase/migration/imports", $this->payload($product))->assertCreated()
            ->assertJsonPath('data.conflicts.0.reason', 'mapping_not_found')->json('data');
        $this->postJson("$otherBase/migration/imports/{$foreign['id']}/commit", ['expected_digest' => $foreign['digest'], 'note' => 'QA', 'confirmed' => true])->assertConflict();
        $member = User::create(['name' => 'QA viewer', 'phone' => '+6286200000924', 'password' => Hash::make('synthetic-long-password')]);
        $member->forceFill(['phone_verified_at' => now()])->save();
        DB::table('organization_memberships')->insert(['organization_id' => $other, 'user_id' => $member->id, 'is_owner' => false]);
        $this->actingAs($member)->withSession(['auth_version' => $member->auth_version, 'mfa_authenticated' => false]);
        $this->getJson("$otherBase/migration/imports")->assertForbidden();
        $this->postJson("$otherBase/migration/imports", $this->payload($product))->assertForbidden();
        $this->assertDatabaseCount('customer_accounts', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('legacy_import_keys', 0);
    }

    public function test_billingnew_snapshot_maps_actual_legacy_columns_and_rejects_uncertain_balances(): void
    {
        [$org, $base, $product] = $this->fixture('+6286200000931');
        $path = "$base/migration/imports/billingnew";
        $row = ['id' => 11, 'nama' => 'Synthetic legacy', 'nomor_hpwa' => '086200000939', 'email' => null,
            'paket_id' => 7, 'access_type' => 'pppoe', 'deleted_at' => null, 'segment' => 'residential',
            'site_label' => 'QA site', 'site_address' => 'Operator supplied synthetic location'];
        $invoice = ['id' => 90, 'customer_id' => 11, 'status' => 'pending', 'issued_on' => '2026-11-01',
            'due_date' => '2026-11-10', 'amount' => '150000.00', 'active_paid_count' => 0];
        $input = ['format' => 'billingnew-v1', 'request_id' => (string) Str::uuid(), 'source' => 'billingnew-qa',
            'cutoff_on' => '2026-12-01', 'expected_totals' => ['customers' => 1, 'locations' => 1, 'services' => 1, 'open_items' => 1, 'opening_idr' => 150000],
            'product_map' => [['paket_id' => 7, 'access_type' => 'pppoe', 'product_id' => $product, 'product_revision' => 1]],
            'customers' => [$row], 'invoices' => [$invoice]];
        $this->postJson($path, [...$input, 'invoices' => [[...$invoice, 'active_paid_count' => 1]]])->assertUnprocessable();
        $this->postJson($path, [...$input, 'invoices' => [[...$invoice, 'amount' => '150000.50']]])->assertUnprocessable();
        $this->postJson($path, [...$input, 'invoices' => [[...$invoice, 'status' => 'paid']]])->assertUnprocessable();
        $this->postJson($path, [...$input, 'invoices' => [[...$invoice, 'customer_id' => 99]]])->assertUnprocessable();
        $this->postJson($path, [...$input, 'customers' => [[...$row, 'deleted_at' => '2026-11-01']]])->assertUnprocessable();
        $this->postJson($path, [...$input, 'customers' => [[...$row, 'password_pppoe' => 'synthetic-should-not-import']]])->assertUnprocessable();
        $this->postJson($path, [...$input, 'customers' => [[...$row, 'paket_id' => 8]]])->assertUnprocessable();
        $this->postJson($path, [...$input, 'expected_totals' => [...$input['expected_totals'], 'opening_idr' => 149999]])->assertUnprocessable();
        $this->assertDatabaseCount('legacy_imports', 0);
        $draft = $this->postJson($path, $input)->assertCreated()->assertJsonPath('data.totals.opening_idr', 150000)
            ->assertJsonPath('data.services.0.service_key', 'service-11')->assertJsonCount(0, 'data.conflicts')->json('data');
        $this->assertDatabaseCount('subscriptions', 0);
        $this->postJson("$base/migration/imports/{$draft['id']}/commit", [
            'expected_digest' => $draft['digest'], 'note' => 'QA source reconciled', 'confirmed' => true,
        ])->assertOk()->assertJsonCount(4, 'data.mapping');
        $this->assertDatabaseHas('legacy_import_keys', ['source' => 'billingnew-qa', 'kind' => 'invoice', 'external_id' => 'invoice-90']);
        $this->assertDatabaseHas('subscriptions', ['organization_id' => $org, 'status' => 'legacy_unbound']);
        $this->assertDatabaseHas('invoices', ['organization_id' => $org, 'kind' => 'legacy_opening', 'amount_idr' => 150000]);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_billingnew_source_labels_cannot_reopen_overlapping_legacy_identities(): void
    {
        [$org, $base, $product] = $this->fixture('+628****0932');
        $path = "$base/migration/imports/billingnew";
        $payload = function (string $source, int $customerId, int $invoiceId) use ($product): array {
            $row = ['id' => $customerId, 'nama' => 'Synthetic legacy '.$customerId, 'nomor_hpwa' => '0862000009'.str_pad((string) $customerId, 2, '0', STR_PAD_LEFT),
                'email' => null, 'paket_id' => 7, 'access_type' => 'pppoe', 'deleted_at' => null, 'segment' => 'residential',
                'site_label' => 'QA site', 'site_address' => 'Operator supplied synthetic location'];
            $invoice = ['id' => $invoiceId, 'customer_id' => $customerId, 'status' => 'pending', 'issued_on' => '2026-11-01',
                'due_date' => '2026-11-10', 'amount' => '150000.00', 'active_paid_count' => 0];

            return ['format' => 'billingnew-v1', 'request_id' => (string) Str::uuid(), 'source' => $source,
                'cutoff_on' => '2026-12-01', 'expected_totals' => ['customers' => 1, 'locations' => 1, 'services' => 1, 'open_items' => 1, 'opening_idr' => 150000],
                'product_map' => [['paket_id' => 7, 'access_type' => 'pppoe', 'product_id' => $product, 'product_revision' => 1]],
                'customers' => [$row], 'invoices' => [$invoice]];
        };
        $first = $payload('billingnew-qa', 11, 90);
        $draft = $this->postJson($path, $first)->assertCreated()->assertJsonCount(0, 'data.conflicts')->json('data');
        $this->postJson("$base/migration/imports/{$draft['id']}/commit", [
            'expected_digest' => $draft['digest'], 'note' => 'QA source reconciled', 'confirmed' => true,
        ])->assertOk();
        $this->assertDatabaseCount('invoices', 1);

        $overlap = $this->postJson($path, $payload('billingnew-other', 11, 90))->assertCreated()->json('data');
        $this->assertContains('overlapping_billingnew_source_identity', array_column($overlap['conflicts'], 'reason'));
        $this->assertContains('billingnew-qa', array_column($overlap['conflicts'], 'source'));
        $this->postJson("$base/migration/imports/{$overlap['id']}/commit", [
            'expected_digest' => $overlap['digest'], 'note' => 'QA overlapping source', 'confirmed' => true,
        ])->assertConflict();
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('customer_accounts', 1);
        $this->assertDatabaseHas('legacy_import_keys', ['source' => 'billingnew-qa', 'kind' => 'invoice', 'external_id' => 'invoice-90']);

        $fresh = $this->postJson($path, $payload('billingnew-other', 12, 91))->assertCreated()->assertJsonCount(0, 'data.conflicts')->json('data');
        $this->postJson("$base/migration/imports/{$fresh['id']}/commit", [
            'expected_digest' => $fresh['digest'], 'note' => 'QA distinct source identity', 'confirmed' => true,
        ])->assertOk();
        $this->assertDatabaseCount('invoices', 2);
        $this->assertDatabaseCount('customer_accounts', 2);
        $this->assertDatabaseHas('invoices', ['organization_id' => $org, 'kind' => 'legacy_opening', 'amount_idr' => 150000]);
        $this->getJson("$base/migration/imports/{$draft['id']}")->assertOk()->assertJsonCount(4, 'data.mapping');
    }

    public function test_committed_batch_reconciliation_detects_ledger_drift_and_binding_age_without_adoption(): void
    {
        [$org, $base, $product] = $this->fixture('+6286200000938');
        $draft = $this->postJson("$base/migration/imports", $this->payload($product))->assertCreated()->json('data');
        $path = "$base/migration/imports/{$draft['id']}";
        $this->getJson("$path/reconciliation")->assertConflict();
        $this->postJson("$path/commit", ['expected_digest' => $draft['digest'], 'note' => 'QA reconciled source', 'confirmed' => true])->assertOk();
        $report = "$path/reconciliation";
        $this->getJson($report)->assertOk()->assertJsonPath('data.inventory_only', true)
            ->assertJsonPath('data.integrity_ok', true)->assertJsonPath('data.matched_opening_idr', 175000)
            ->assertJsonPath('data.open_original_idr', 175000)->assertJsonPath('data.open_recovery_idr', 0)
            ->assertJsonPath('data.services.0.binding_state', 'none')->assertJsonPath('data.services.0.status', 'legacy_unbound')
            ->assertJsonCount(3, 'data.services')->assertJsonCount(0, 'data.conflicts');
        $sub = DB::table('legacy_import_keys')->where('import_id', $draft['id'])->where('kind', 'subscription')->where('external_id', 'S1')->value('entity_id');
        $invoice = DB::table('legacy_import_keys')->where('import_id', $draft['id'])->where('kind', 'invoice')->where('external_id', 'I1')->value('entity_id');
        $this->postJson("$base/payments/verify", ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice],
            'method' => 'cash', 'reference' => 'qa-reconcile-payment', 'amount_idr' => 100000, 'confirmed' => true])->assertCreated();
        $domain = $this->postJson("$base/network/domains", ['name' => 'QA reconciliation domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'QA reconciliation NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $binding = (string) Str::uuid();
        DB::table('observed_network_bindings')->insert(['id' => $binding, 'organization_id' => $org, 'subscription_id' => $sub,
            'nas_id' => $nas, 'pppoe_username' => 'qa-reconciliation', 'serial' => 'QA-RECON', 'acs_device_id' => 'QA-RECON-1',
            'observed_ip' => '192.0.2.10', 'note' => 'Synthetic recorded evidence', 'bound_by' => auth()->id(),
            'observed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->getJson($report)->assertOk()->assertJsonPath('data.open_original_idr', 75000)
            ->assertJsonPath('data.services.0.binding_state', 'recent_record')->assertJsonPath('data.services.0.open_original_idr', 0)->json('data');
        $this->assertSame(['operator_cutover_and_live_verification_required'], $r['services'][0]['blockers']);
        DB::table('observed_network_bindings')->where('id', $binding)->update(['observed_at' => now()->subMinutes(16)]);
        $this->getJson($report)->assertOk()->assertJsonPath('data.services.0.binding_state', 'stale_record')
            ->assertJsonPath('data.services.0.blockers.0', 'fresh_binding_required');
        $other = DB::table('legacy_import_keys')->where('import_id', $draft['id'])->where('kind', 'invoice')->where('external_id', 'I2')->value('entity_id');
        DB::table('invoices')->where('id', $other)->update(['due_on' => '2026-11-11']);
        $this->getJson($report)->assertOk()->assertJsonPath('data.integrity_ok', false)->assertJsonPath('data.open_original_idr', null)
            ->assertJsonPath('data.conflicts.0.reason', 'opening_invoice_mismatch')->assertJsonPath('data.services.2.open_original_idr', null);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('billing_accounts', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
        $this->assertDatabaseCount('payments', 1);
        [$foreign, $foreignBase] = $this->fixture('+6286200000939');
        $this->getJson("$foreignBase/migration/imports/{$draft['id']}/reconciliation")->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_import_reconciliation_tracks_linked_reversal_recovery_separately(): void
    {
        [$org, $base, $product] = $this->fixture('+6286200000940');
        $draft = $this->postJson("$base/migration/imports", $this->payload($product))->assertCreated()->json('data');
        $path = "$base/migration/imports/{$draft['id']}";
        $this->postJson("$path/commit", ['expected_digest' => $draft['digest'], 'note' => 'QA opening ledger', 'confirmed' => true])->assertOk();
        $invoice = DB::table('legacy_import_keys')->where('import_id', $draft['id'])->where('kind', 'invoice')->where('external_id', 'I1')->value('entity_id');
        DB::table('customer_accounts')->where('organization_id', $org)->update(['email' => 'synthetic@example.test']);
        config(['tripay.enabled' => true, 'tripay.sandbox' => true, 'tripay.organization_id' => $org,
            'tripay.reversal_resolution_enabled' => true, 'tripay.merchant_code' => 'QA',
            'tripay.api_key' => 'synthetic-test-token', 'tripay.private_key' => 'synthetic-test-signing-key', 'tripay.channels' => ['BRIVA']]);
        $status = 'UNPAID';
        $checkoutId = null;
        Http::fake(function ($request) use (&$status, &$checkoutId) {
            if (str_ends_with($request->url(), '/transaction/create')) {
                $checkoutId = $request['merchant_ref'];
            }

            return Http::response(['success' => true, 'data' => [
                'merchant_ref' => $checkoutId, 'reference' => 'QA-LEGACY-REVERSAL', 'payment_method' => 'BRIVA',
                'amount' => 104000, 'fee_customer' => 4000, 'fee_merchant' => 0, 'total_fee' => 4000,
                'amount_received' => 100000, 'status' => $status, 'pay_code' => '1234567890', 'paid_at' => now()->timestamp,
            ]]);
        });
        $id = $this->postJson("$base/payments/tripay", ['request_id' => (string) Str::uuid(),
            'invoice_ids' => [$invoice], 'channel' => 'BRIVA'])->assertCreated()->json('data.id');
        $status = 'PAID';
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()->assertJsonPath('data.status', 'paid');
        $report = "$path/reconciliation";
        $this->getJson($report)->assertOk()->assertJsonPath('data.open_original_idr', 75000)->assertJsonPath('data.open_recovery_idr', 0);
        $status = 'REFUND';
        $this->postJson("$base/payments/tripay/$id/refresh")->assertOk()->assertJsonPath('data.review_reason', 'provider_reversal');
        $data = $this->getJson($report)->assertOk()->json('data');
        $this->assertContains('provider_review', $data['services'][0]['blockers']);
        $today = now('Asia/Jakarta')->toDateString();
        $result = $this->postJson("$base/payments/tripay/$id/reversal", ['principal_idr' => 100000,
            'evidence_reference' => 'qa-legacy-settlement', 'reversed_on' => $today, 'replacement_due_on' => $today,
            'note' => 'Synthetic confirmed reversal', 'confirmed' => true])->assertCreated()->json('data');
        $replacement = $result['replacements'][0]['replacement_invoice_id'];
        $this->getJson($report)->assertOk()->assertJsonPath('data.integrity_ok', true)
            ->assertJsonPath('data.matched_opening_idr', 175000)->assertJsonPath('data.open_original_idr', 75000)
            ->assertJsonPath('data.open_recovery_idr', 100000)->assertJsonPath('data.services.0.open_recovery_idr', 100000);
        $this->postJson("$base/payments/verify", ['request_id' => (string) Str::uuid(), 'invoice_ids' => [$replacement],
            'method' => 'cash', 'reference' => 'qa-legacy-recovery', 'amount_idr' => 100000, 'confirmed' => true])->assertCreated();
        $this->getJson($report)->assertOk()->assertJsonPath('data.open_recovery_idr', 0)->assertJsonPath('data.open_original_idr', 75000)
            ->assertJsonPath('data.services.0.status', 'legacy_unbound');
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('billing_accounts', 0);
    }

    public function test_offline_billingnew_plan_splits_104_services_and_preserves_all_opening_balances(): void
    {
        [$org, $base, $product] = $this->fixture('+6286200000941');
        $ipoe = $this->postJson("$base/products", [
            'code' => 'legacy-ipoe-qa', 'name' => 'Synthetic IPoE', 'billing_mode' => 'prepaid', 'access_type' => 'ipoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true,
        ])->assertCreated()->json('data.id');
        $snapshot = $this->batchSnapshot($product, $ipoe);
        $planner = new BillingNewBatchPlanner;
        $plan = $planner->plan($snapshot);
        $this->assertSame(2, $plan['manifest']['batch_count']);
        $this->assertSame($snapshot['expected_totals'], $plan['manifest']['source_totals']);
        $this->assertSame([100, 4], array_column(array_column($plan['manifest']['batches'], 'expected_totals'), 'services'));
        $this->assertSame([200, 8], array_column(array_column($plan['manifest']['batches'], 'expected_totals'), 'open_items'));
        $reordered = [...$snapshot, 'customers' => array_reverse($snapshot['customers']),
            'invoices' => array_reverse($snapshot['invoices']), 'product_map' => array_reverse($snapshot['product_map'])];
        $this->assertSame($plan, $planner->plan($reordered));
        $this->assertDatabaseCount('legacy_imports', 0);
        foreach ($plan['batches'] as $index => $batch) {
            $meta = $plan['manifest']['batches'][$index];
            $this->assertSame($meta['sha256'], hash('sha256', $batch['bytes']));
            $this->assertSame($meta['bytes'], strlen($batch['bytes']));
            $this->assertLessThanOrEqual(524288, $meta['bytes']);
            $this->assertSame($snapshot['source'], $batch['payload']['source']);
            $draft = $this->postJson("$base/migration/imports/billingnew", json_decode($batch['bytes'], true, 512, JSON_THROW_ON_ERROR))
                ->assertCreated()->assertJsonCount(0, 'data.conflicts')->json('data');
            $this->postJson("$base/migration/imports/{$draft['id']}/commit", [
                'expected_digest' => $draft['digest'], 'note' => 'Synthetic batch control totals', 'confirmed' => true,
            ])->assertOk();
            $this->getJson("$base/migration/imports/{$draft['id']}/reconciliation")->assertOk()->assertJsonPath('data.integrity_ok', true)
                ->assertJsonPath('data.open_original_idr', $meta['expected_totals']['opening_idr']);
        }
        $this->assertDatabaseCount('customer_accounts', 104);
        $this->assertDatabaseCount('service_locations', 104);
        $this->assertDatabaseCount('subscriptions', 104);
        $this->assertDatabaseCount('invoices', 208);
        $this->assertSame(2080000, (int) DB::table('invoices')->sum('amount_idr'));
        $this->assertSame(104, DB::table('subscriptions')->where('status', 'legacy_unbound')->count());
        $this->assertSame(97, DB::table('subscriptions')->where('product_id', $product)->count());
        $this->assertSame(7, DB::table('subscriptions')->where('product_id', $ipoe)->count());
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('billing_accounts', 0);
        Http::assertNothingSent();
    }

    public function test_offline_billingnew_plan_fails_closed_on_unsupported_or_unreconciled_rows(): void
    {
        $planner = new BillingNewBatchPlanner;
        $base = $this->batchSnapshot((string) Str::uuid(), (string) Str::uuid());
        $cases = [];
        foreach ([
            ['customers', 0, 'access_type', 'static'],
            ['customers', 0, 'password_pppoe', 'synthetic-forbidden-field'],
            ['customers', 0, 'deleted_at', '2026-11-01'],
            ['customers', 0, 'paket_id', 999],
            ['invoices', 0, 'active_paid_count', 1],
            ['invoices', 0, 'customer_id', 999],
            ['invoices', 0, 'amount', '10000.50'],
            ['invoices', 0, 'issued_on', '2026-12-02'],
            ['invoices', 1, 'id', $base['invoices'][0]['id']],
            ['customers', 1, 'id', $base['customers'][0]['id']],
        ] as [$collection, $index, $field, $value]) {
            $changed = $base;
            $changed[$collection][$index][$field] = $value;
            $cases[] = $changed;
        }
        $changed = $base;
        $changed['expected_totals']['opening_idr']--;
        $cases[] = $changed;
        $changed = $base;
        $changed['product_map'][] = $changed['product_map'][0];
        $cases[] = $changed;
        $changed = $base;
        $changed['raw_password'] = 'synthetic-forbidden-field';
        $cases[] = $changed;
        $changed = $base;
        foreach ($changed['invoices'] as &$invoice) {
            $invoice['customer_id'] = 1;
        }
        unset($invoice);
        $cases[] = $changed;
        foreach ($cases as $index => $snapshot) {
            try {
                $planner->plan($snapshot);
                $this->fail("Invalid snapshot case $index accepted.");
            } catch (\InvalidArgumentException|ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertDatabaseCount('legacy_imports', 0);
        Http::assertNothingSent();
    }

    public function test_offline_billingnew_command_writes_private_files_and_refuses_overwrite(): void
    {
        $root = sys_get_temp_dir().'/madn-plan-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($root, 0700));
        $input = $root.'/input.json';
        $output = $root.'/output';
        $bad = $root.'/bad';
        try {
            $snapshot = $this->batchSnapshot((string) Str::uuid(), (string) Str::uuid());
            file_put_contents($input, json_encode($snapshot, JSON_THROW_ON_ERROR));
            $this->artisan('legacy:plan-billingnew', ['snapshot' => $input, 'output' => $output])->assertSuccessful();
            $manifest = json_decode(file_get_contents($output.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(2, $manifest['batch_count']);
            $this->assertSame(0700, fileperms($output) & 0777);
            $this->assertSame(0600, fileperms($output.'/manifest.json') & 0777);
            foreach ($manifest['batches'] as $batch) {
                $path = $output.'/'.$batch['file'];
                $this->assertSame(0600, fileperms($path) & 0777);
                $this->assertSame($batch['sha256'], hash_file('sha256', $path));
                $this->assertSame($batch['bytes'], filesize($path));
            }
            $before = hash_file('sha256', $output.'/manifest.json');
            $this->artisan('legacy:plan-billingnew', ['snapshot' => $input, 'output' => $output])->assertFailed();
            $this->assertSame($before, hash_file('sha256', $output.'/manifest.json'));
            $snapshot['customers'][0]['access_type'] = 'static';
            file_put_contents($input, json_encode($snapshot, JSON_THROW_ON_ERROR));
            $this->artisan('legacy:plan-billingnew', ['snapshot' => $input, 'output' => $bad])->assertFailed();
            $this->assertDirectoryDoesNotExist($bad);
            $this->assertDatabaseCount('legacy_imports', 0);
            Http::assertNothingSent();
        } finally {
            foreach ([$output.'/batch-001.json', $output.'/batch-002.json', $output.'/manifest.json', $input] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_dir($output)) {
                rmdir($output);
            }
            rmdir($root);
        }
    }

    private function batchSnapshot(string $pppoe, string $ipoe): array
    {
        $customers = [];
        $invoices = [];
        for ($id = 1; $id <= 104; $id++) {
            $customers[] = [
                'id' => $id, 'nama' => 'Synthetic service '.$id, 'nomor_hpwa' => null, 'email' => null,
                'paket_id' => $id <= 97 ? 7 : 8, 'access_type' => $id <= 97 ? 'pppoe' : 'ipoe',
                'deleted_at' => null, 'segment' => 'residential', 'site_label' => 'QA site', 'site_address' => 'Synthetic address',
            ];
            foreach ([0, 1] as $n) {
                $invoices[] = ['id' => $id * 2 + $n, 'customer_id' => $id, 'status' => 'pending',
                    'issued_on' => '2026-11-01', 'due_date' => '2026-11-10', 'amount' => '10000.00', 'active_paid_count' => 0];
            }
        }

        return ['format' => 'billingnew-v1', 'request_id' => (string) Str::uuid(), 'source' => 'billingnew-qa-batches',
            'cutoff_on' => '2026-12-01', 'expected_totals' => ['customers' => 104, 'locations' => 104, 'services' => 104, 'open_items' => 208, 'opening_idr' => 2080000],
            'product_map' => [
                ['paket_id' => 7, 'access_type' => 'pppoe', 'product_id' => $pppoe, 'product_revision' => 1],
                ['paket_id' => 8, 'access_type' => 'ipoe', 'product_id' => $ipoe, 'product_revision' => 1],
            ], 'customers' => $customers, 'invoices' => $invoices];
    }

    private function fixture(string $phone): array
    {
        $owner = User::create(['name' => 'QA owner', 'phone' => $phone, 'password' => Hash::make('synthetic-long-password')]);
        $owner->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic import', 'slug' => 'legacy-'.bin2hex(random_bytes(6))]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $owner->id, 'is_owner' => true]);
        $this->actingAs($owner)->withSession(['auth_version' => $owner->auth_version, 'mfa_authenticated' => false]);
        $base = "/api/v1/organizations/$org";
        $product = $this->postJson("$base/products", [
            'code' => 'legacy-qa', 'name' => 'Synthetic', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true,
        ])->assertCreated()->json('data.id');

        return [$org, $base, $product];
    }

    private function payload(string $product): array
    {
        $service = ['product_id' => $product, 'product_revision' => 1, 'open_items' => []];

        return [
            'request_id' => (string) Str::uuid(), 'source' => 'synthetic-export', 'cutoff_on' => '2026-12-01',
            'expected_totals' => ['customers' => 1, 'locations' => 2, 'services' => 3, 'open_items' => 2, 'opening_idr' => 175000],
            'customers' => [[
                'legacy_id' => 'C1', 'name' => 'Synthetic customer', 'segment' => 'residential', 'phone' => '086200000929', 'email' => null,
                'locations' => [
                    ['legacy_id' => 'L1', 'label' => 'Site A', 'address' => 'Synthetic A', 'services' => [
                        ['legacy_id' => 'S1', ...$service, 'open_items' => [['legacy_id' => 'I1', 'issued_on' => '2026-11-01', 'due_on' => '2026-11-10', 'outstanding_idr' => 100000]]],
                        ['legacy_id' => 'S2', ...$service],
                    ]],
                    ['legacy_id' => 'L2', 'label' => 'Site B', 'address' => 'Synthetic B', 'services' => [
                        ['legacy_id' => 'S3', ...$service, 'open_items' => [['legacy_id' => 'I2', 'issued_on' => '2026-11-01', 'due_on' => '2026-11-10', 'outstanding_idr' => 75000]]],
                    ]],
                ],
            ]],
        ];
    }
}
