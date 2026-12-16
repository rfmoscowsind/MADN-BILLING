<?php

namespace Tests\Feature;

use App\Domain\Billing\RecurringBilling;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LegacyImportTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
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
