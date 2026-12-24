<?php

namespace Tests\Feature;

use App\Domain\Migration\BillingNewBatchPlanner;
use App\Domain\Migration\BillingNewReadiness;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class BillingNewReadinessTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame(getenv('PR8_TEST_DATABASE') ?: 'madn_test', DB::connection()->getDatabaseName());
    }

    public function test_review_lists_missing_fields_without_guessing_or_exposing_contacts(): void
    {
        $input = $this->snapshot();
        unset($input['customers'][0]['segment'], $input['customers'][0]['site_address']);
        $input['customers'][0]['site_label'] = null;
        $input['product_map'] = [];
        $original = $input;
        $report = (new BillingNewReadiness)->review($input);
        $this->assertSame('review_required', $report['status']);
        $this->assertFalse($report['ready_for_planning']);
        $this->assertTrue($report['independent_totals_match']);
        $this->assertEqualsCanonicalizing(['segment_required', 'site_label_required', 'site_address_required', 'product_mapping_required'], $report['services'][0]['blockers']);
        $this->assertSame(['customer_id' => 1, 'fields' => ['segment' => null, 'site_label' => null, 'site_address' => null]], $report['enrichment_required'][0]);
        $this->assertSame($original, $input);
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        foreach (['Private synthetic name', '+6287123456789', 'private@example.test', 'Synthetic explicit address'] as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
    }

    public function test_static_services_are_reviewed_and_never_silently_excluded_or_reclassified(): void
    {
        $input = $this->snapshot();
        $input['customers'][0]['access_type'] = 'static';
        $report = (new BillingNewReadiness)->review($input);
        $this->assertSame(1, $report['source_totals']['services']);
        $this->assertSame('static', $report['services'][0]['access_type']);
        $this->assertContains('static_adoption_review', $report['services'][0]['blockers']);
        $this->assertFalse($report['ready_for_planning']);
        $this->expectException(ValidationException::class);
        (new BillingNewBatchPlanner)->plan($input);
    }

    public function test_receipts_dates_duplicates_and_independent_totals_remain_blocking(): void
    {
        $input = $this->snapshot();
        $input['customers'][] = $input['customers'][0];
        $input['invoices'] = [
            ['id' => 1, 'customer_id' => 1, 'status' => 'pending', 'issued_on' => $input['cutoff_on'], 'due_date' => '2000-01-01', 'amount' => '10000', 'active_paid_count' => 1],
            ['id' => 1, 'customer_id' => 999, 'status' => 'pending', 'issued_on' => $input['cutoff_on'], 'due_date' => $input['cutoff_on'], 'amount' => '10000', 'active_paid_count' => 0],
        ];
        $report = (new BillingNewReadiness)->review($input);
        $this->assertFalse($report['independent_totals_match']);
        $this->assertContains('independent_totals_mismatch', $report['global_blockers']);
        $this->assertContains('duplicate_service', $report['services'][0]['blockers']);
        $this->assertContains('receipt_reconciliation_required', $report['invoice_issues'][0]['blockers']);
        $this->assertContains('invoice_date_review', $report['invoice_issues'][0]['blockers']);
        $this->assertContains('unlinked_invoice', $report['invoice_issues'][1]['blockers']);
        $this->assertFalse($report['ready_for_planning']);
    }

    public function test_fully_enriched_snapshot_is_only_ready_for_existing_authoritative_planner(): void
    {
        $input = $this->snapshot();
        $report = (new BillingNewReadiness)->review($input);
        $this->assertTrue($report['ready_for_planning']);
        $this->assertFalse($report['target_validation_performed']);
        $this->assertFalse($report['needs_batching']);
        $this->assertSame([], $report['blocker_counts']);
        $this->assertSame([], $report['enrichment_required']);
        $this->assertSame(1, (new BillingNewBatchPlanner)->plan($input)['manifest']['batch_count']);
    }

    public function test_unapproved_credential_fields_are_refused_before_creating_any_output(): void
    {
        $input = $this->snapshot();
        $input['customers'][0]['pppoe_password'] = 'synthetic-do-not-export';
        $this->expectException(ValidationException::class);
        (new BillingNewReadiness)->review($input);
    }

    public function test_review_api_requires_import_authority_and_never_stages_customer_rows(): void
    {
        $tables = ['customer_accounts', 'subscriptions', 'invoices', 'legacy_imports', 'network_intents'];
        $before = array_map(fn ($table) => DB::table($table)->count(), array_combine($tables, $tables));
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $path = "/api/v1/organizations/$org/migration/imports/billingnew/review";
        $this->postJson($path, $this->snapshot())->assertOk()->assertJsonPath('data.status', 'ready_for_planning');
        foreach ($tables as $table) {
            $this->assertDatabaseCount($table, $before[$table]);
        }
        $reader = $this->identityUser();
        $this->memberFixture($org, $reader, ['customers.read', 'subscriptions.read', 'catalog.read', 'billing.read', 'network.read']);
        $this->identitySignIn($reader);
        $this->postJson($path, $this->snapshot())->assertForbidden();
    }

    public function test_private_cli_produces_review_and_unfilled_worksheet_without_import(): void
    {
        $before = DB::table('legacy_imports')->count();
        $root = storage_path('framework/testing/readiness-'.Str::uuid());
        mkdir($root, 0700, true);
        $input = $this->snapshot();
        unset($input['customers'][0]['segment'], $input['customers'][0]['site_address']);
        file_put_contents($root.'/snapshot.json', json_encode($input, JSON_THROW_ON_ERROR));
        try {
            $this->artisan('legacy:review-billingnew', ['snapshot' => $root.'/snapshot.json', 'output' => $root.'/review'])->assertExitCode(0);
            $report = json_decode(file_get_contents($root.'/review/readiness.json'), true, 512, JSON_THROW_ON_ERROR);
            $worksheet = json_decode(file_get_contents($root.'/review/enrichment-required.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('review_required', $report['status']);
            $this->assertNull($worksheet['services'][0]['fields']['segment']);
            $this->assertNull($worksheet['services'][0]['fields']['site_address']);
            $this->assertSame(0700, fileperms($root.'/review') & 0777);
            $this->assertSame(0600, fileperms($root.'/review/readiness.json') & 0777);
            $this->assertDatabaseCount('legacy_imports', $before);
        } finally {
            (new Filesystem)->deleteDirectory($root);
        }
    }

    public function test_unmatched_admin_review_is_quarantined_and_restricted_members_cannot_read_or_stage_it(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $base = "/api/v1/organizations/$org";
        $path = "$base/migration/imports/billingnew/review";
        $input = $this->snapshot();
        $input['customers'][0]['access_type'] = 'static';
        $input['customers'][0]['segment'] = null;
        $input['customers'][0]['site_label'] = null;
        $input['customers'][0]['site_address'] = null;
        $input['customers'][] = [...$input['customers'][0], 'id' => 2, 'nama' => 'Another private synthetic name', 'nomor_hpwa' => '+6287123456790', 'paket_id' => 999, 'access_type' => 'pppoe'];
        $input['expected_totals'] = ['customers' => 2, 'locations' => 2, 'services' => 2, 'open_items' => 0, 'opening_idr' => 0];
        $tables = ['customer_accounts', 'service_locations', 'subscriptions', 'invoices', 'legacy_imports', 'legacy_import_keys', 'network_intents', 'billing_accounts', 'provisioning_outbox', 'observed_network_bindings', 'payments', 'installation_orders'];
        $before = array_map(fn ($table) => DB::table($table)->count(), array_combine($tables, $tables));
        $report = $this->postJson($path, $input)->assertOk()->assertJsonPath('data.status', 'review_required')->assertJsonPath('data.ready_for_planning', false)->assertJsonPath('data.source_totals.services', 2)->assertJsonPath('data.blocked_services', 2)->json('data');
        $this->assertContains('static_adoption_review', $report['services'][0]['blockers']);
        $this->assertContains('product_mapping_required', $report['services'][1]['blockers']);
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Another private synthetic name', $json);
        $this->assertStringNotContainsString('+6287123456790', $json);
        foreach ($tables as $table) {
            $this->assertDatabaseCount($table, $before[$table]);
        }
        $this->postJson("$base/migration/imports/billingnew", $input)->assertUnprocessable();
        foreach ($tables as $table) {
            $this->assertDatabaseCount($table, $before[$table]);
        }
        $area = $this->areaFixture($org);
        $staff = $this->identityUser();
        $this->memberFixture($org, $staff, ['customers.read', 'subscriptions.read', 'catalog.read', 'billing.read', 'network.read', 'customers.manage', 'subscriptions.manage', 'billing.issue', 'network.manage', 'network.review', 'migration.import'], ['all' => false, 'area_ids' => [$area]]);
        $this->identitySignIn($staff);
        $this->postJson($path, $input)->assertForbidden();
        $this->getJson("$base/migration/imports")->assertForbidden();
        $this->postJson("$base/migration/imports/billingnew", $input)->assertForbidden();
        foreach ($tables as $table) {
            $this->assertDatabaseCount($table, $before[$table]);
        }
    }

    private function snapshot(): array
    {
        return [
            'format' => 'billingnew-v1', 'source' => 'billingnew-synthetic', 'request_id' => (string) Str::uuid(),
            'cutoff_on' => now('Asia/Jakarta')->toDateString(),
            'expected_totals' => ['customers' => 1, 'locations' => 1, 'services' => 1, 'open_items' => 0, 'opening_idr' => 0],
            'product_map' => [['paket_id' => 1, 'access_type' => 'pppoe', 'product_id' => (string) Str::uuid(), 'product_revision' => 1]],
            'customers' => [['id' => 1, 'nama' => 'Private synthetic name', 'nomor_hpwa' => '+6287123456789', 'email' => 'private@example.test',
                'paket_id' => 1, 'access_type' => 'pppoe', 'deleted_at' => null, 'segment' => 'residential',
                'site_label' => 'Explicit synthetic site', 'site_address' => 'Synthetic explicit address']],
            'invoices' => [],
        ];
    }
}
