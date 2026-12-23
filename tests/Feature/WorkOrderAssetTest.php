<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class WorkOrderAssetTest extends TestCase
{
    use DatabaseTransactions;
    use IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::fake();
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        parent::tearDown();
    }

    public function test_asset_crud_unique_serial_org_isolation_permission_and_assignment_conflict(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, $location, $subscription] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $response = $this->postJson("$base/assets", ['asset_type' => 'ont', 'serial' => 'ONT-SYNTH-001', 'label' => 'ONT demo', 'condition' => 'new', 'loan' => true]);
        $asset = $response->assertCreated()->assertJsonPath('data.state', 'stock')->json('data.id');
        $this->getJson("$base/assets")->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson("$base/assets/$asset")->assertOk()->assertJsonPath('data.serial', 'ONT-SYNTH-001');
        $this->postJson("$base/assets", ['asset_type' => 'router', 'serial' => 'ONT-SYNTH-001', 'label' => 'Duplikat'])->assertConflict();
        $this->postJson("$base/assets/$asset/assign", ['subscription_id' => $subscription])->assertOk()->assertJsonPath('data.state', 'assigned');
        $this->postJson("$base/assets/$asset/assign", ['subscription_id' => $subscription])->assertConflict();
        $this->getJson("$base/assets/$asset/movements")->assertOk()->assertJsonCount(2, 'data.data');

        $other = $this->identityUser();
        $otherOrg = $this->identityOrg($other);
        $this->identitySignIn($other);
        $this->getJson("/api/v1/organizations/$otherOrg/assets/$asset")->assertNotFound();
        $limited = $this->identityUser();
        $this->identitySignIn($owner);
        $this->memberFixture($org, $limited, []);
        $this->identitySignIn($limited);
        $this->getJson("$base/assets")->assertForbidden();
        $this->assertDatabaseHas('assets', ['id' => $asset, 'organization_id' => $org, 'current_subscription_id' => $subscription]);
    }

    public function test_return_requires_completed_retrieval_and_damage_is_flag_only(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $base = "/api/v1/organizations/$org";
        $fixture = $this->paidInstallFixture($org, true);
        $subscription = $fixture['sub'];
        $asset = $this->postJson("$base/assets", ['asset_type' => 'ont', 'serial' => 'ONT-DAMAGE-1', 'label' => 'ONT loan'])
            ->assertCreated()->json('data.id');
        $this->postJson("$base/assets/$asset/assign", ['subscription_id' => $subscription])->assertOk();
        $order = $this->postJson("$base/work-orders", ['kind' => 'retrieval', 'subscription_id' => $subscription, 'summary' => 'Ambil ONT'])->assertCreated()->json('data.id');
        $path = "$base/assets/$asset/return";
        $payload = ['work_order_id' => $order, 'condition' => 'damaged', 'note' => 'Casing retak saat pemeriksaan.'];
        $this->postJson($path, ['condition' => 'damaged', 'note' => 'Tidak ada order'])->assertUnprocessable();
        $this->postJson($path, $payload)->assertConflict();
        $before = [
            'invoices' => DB::table('invoices')->where('organization_id', $org)->where('id', $fixture['invoice'])->get()->map(fn ($row) => (array) $row)->all(),
            'payments' => DB::table('payments')->where('organization_id', $org)->where('id', $fixture['payment'])->get()->map(fn ($row) => (array) $row)->all(),
            'allocations' => DB::table('payment_allocations')->where('organization_id', $org)->where('payment_id', $fixture['payment'])->get()->map(fn ($row) => (array) $row)->all(),
            'subscription' => (array) DB::table('subscriptions')->where('organization_id', $org)->where('id', $subscription)->first(),
        ];
        $this->postJson("$base/work-orders/$order/assign", ['assigned_user_id' => $owner->id])->assertOk();
        $this->postJson("$base/work-orders/$order/state", ['state' => 'in_progress'])->assertOk();
        $this->postJson("$base/work-orders/$order/state", ['state' => 'waiting'])->assertOk();
        $this->postJson("$base/work-orders/$order/state", ['state' => 'completed', 'result_note' => 'Perangkat diterima dan diperiksa.'])->assertOk();
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('meta.flagged', true)->assertJsonPath('data.state', 'returned')->assertJsonPath('data.current_subscription_id', null);
        $movement = DB::table('asset_movements')->where('organization_id', $org)->where('asset_id', $asset)->where('kind', 'return')->first();
        $this->assertNotNull($movement);
        $this->assertTrue($movement->flagged);
        $this->assertSame($subscription, $movement->subscription_id);
        $after = [
            'invoices' => DB::table('invoices')->where('organization_id', $org)->where('id', $fixture['invoice'])->get()->map(fn ($row) => (array) $row)->all(),
            'payments' => DB::table('payments')->where('organization_id', $org)->where('id', $fixture['payment'])->get()->map(fn ($row) => (array) $row)->all(),
            'allocations' => DB::table('payment_allocations')->where('organization_id', $org)->where('payment_id', $fixture['payment'])->get()->map(fn ($row) => (array) $row)->all(),
            'subscription' => (array) DB::table('subscriptions')->where('organization_id', $org)->where('id', $subscription)->first(),
        ];
        $this->assertSame($before, $after);
        $this->assertSame('pending_installation', $after['subscription']['status']);
    }

    public function test_work_order_transition_audit_member_assignment_and_evidence_validation(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [, , $subscription] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $order = $this->postJson("$base/work-orders", ['kind' => 'install', 'subscription_id' => $subscription, 'summary' => 'Pasang perangkat'])->assertCreated()->json('data.id');
        $nonmember = $this->identityUser();
        $this->postJson("$base/work-orders/$order/assign", ['assigned_user_id' => $nonmember->id])->assertUnprocessable();
        $this->postJson("$base/work-orders/$order/state", ['state' => 'in_progress'])->assertConflict();
        $this->postJson("$base/work-orders/$order/assign", ['assigned_user_id' => $owner->id])->assertOk()->assertJsonPath('data.state', 'assigned');
        $this->postJson("$base/work-orders/$order/state", ['state' => 'waiting'])->assertConflict();
        $this->postJson("$base/work-orders/$order/state", ['state' => 'in_progress'])->assertOk();
        $this->postJson("$base/work-orders/$order/evidence", ['label' => 'Foto ONT', 'kind' => 'photo', 'sha256' => 'bad', 'note' => 'Uji'])->assertUnprocessable();
        $sha = str_repeat('a', 64);
        $this->postJson("$base/work-orders/$order/evidence", ['label' => 'Foto ONT', 'kind' => 'photo', 'sha256' => $sha, 'note' => 'Metadata saja'])->assertOk()->assertJsonPath('data.evidence.0.sha256', $sha);
        $this->postJson("$base/work-orders/$order/state", ['state' => 'waiting'])->assertOk();
        $this->postJson("$base/work-orders/$order/state", ['state' => 'completed', 'result_note' => 'Sinyal diverifikasi.'])->assertOk();
        $this->postJson("$base/work-orders/$order/state", ['state' => 'open'])->assertConflict();
        $this->getJson("$base/work-orders/$order/events")->assertOk()->assertJsonCount(5, 'data.data');
        $this->assertSame(3, DB::table('audit_events')->where('organization_id', $org)->where('subject_id', $order)->where('event', 'work_order.state_changed')->count());
        $this->assertDatabaseHas('work_order_events', ['organization_id' => $org, 'work_order_id' => $order, 'event' => 'assign']);
    }

    public function test_evidence_and_cuti_override_are_metadata_only_and_reasoned(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [, , $subscription] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $hold = (string) Str::uuid();
        DB::table('service_holds')->insert([
            'id' => $hold, 'organization_id' => $org, 'subscription_id' => $subscription, 'kind' => 'cuti',
            'reason' => 'Cuti pelanggan', 'created_by' => $owner->id, 'created_at' => now(),
        ]);
        $payload = ['kind' => 'retrieval', 'subscription_id' => $subscription, 'summary' => 'Pengambilan selama cuti'];
        $this->postJson("$base/work-orders", $payload)->assertConflict();
        $this->postJson("$base/work-orders", [...$payload, 'force' => true])->assertUnprocessable();
        $this->postJson("$base/work-orders", ['kind' => 'retrieval', 'summary' => 'Pengecualian tanpa layanan', 'force' => true, 'force_reason' => 'Alasan uji.'])->assertUnprocessable();
        $id = $this->postJson("$base/work-orders", [...$payload, 'force' => true, 'force_reason' => 'Pelanggan memberi persetujuan tertulis.'])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'subject_id' => $id, 'event' => 'work_order.cuti_override']);
        $override = DB::table('work_order_events')->where('organization_id', $org)->where('work_order_id', $id)->where('event', 'note')->first();
        $this->assertSame('Pelanggan memberi persetujuan tertulis.', json_decode($override->details, true, 512, JSON_THROW_ON_ERROR)['reason']);

        $other = $this->postJson("$base/work-orders", ['kind' => 'survey', 'subscription_id' => $subscription, 'summary' => 'Survei'])->assertCreated()->json('data.id');
        $sha = str_repeat('b', 64);
        $this->postJson("$base/work-orders/$other/evidence", ['label' => 'Dokumen', 'kind' => 'document', 'sha256' => $sha, 'note' => 'metadata'])
            ->assertOk()->assertJsonPath('data.evidence.0.sha256', $sha)->assertJsonMissingPath('data.evidence.0.url');
        $this->postJson("$base/work-orders/$other/evidence", ['label' => 'Dokumen', 'kind' => 'document', 'sha256' => $sha, 'url' => 'https://example.invalid/file'])->assertUnprocessable();
        $this->postJson("$base/work-orders/$other/evidence", ['label' => 'https://example.invalid/file', 'kind' => 'document', 'sha256' => $sha])->assertUnprocessable();
        $this->postJson("$base/work-orders/$other/evidence", ['label' => 'Dokumen', 'kind' => 'document', 'sha256' => $sha, 'note' => '//example.invalid/file'])->assertUnprocessable();
        $this->assertDatabaseHas('work_order_events', ['organization_id' => $org, 'work_order_id' => $other, 'event' => 'evidence']);
    }

    public function test_45_day_follow_up_lists_financial_holds_and_create_is_idempotent(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [, , $subscription] = $this->serviceFixture($org);
        DB::table('service_holds')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $org, 'subscription_id' => $subscription, 'kind' => 'financial',
            'reason' => 'Tunggakan', 'created_by' => $owner->id, 'created_at' => now()->subDays(46),
        ]);
        $base = "/api/v1/organizations/$org";
        $this->getJson("$base/work-orders/follow-ups")->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.subscription_id', $subscription);
        $path = "$base/work-orders/follow-ups/$subscription/create";
        $first = $this->postJson($path, [])->assertCreated()->json('data.id');
        $this->postJson($path, [])->assertOk()->assertJsonPath('data.id', $first);
        $this->getJson("$base/work-orders/follow-ups")->assertOk()->assertJsonCount(0, 'data.data');
        $this->assertDatabaseCount('work_orders', 1);
    }

    public function test_contract_capture_reads_work_order_collection_and_detail(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [, , $subscription] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $order = $this->postJson("$base/work-orders", [
            'kind' => 'install', 'subscription_id' => $subscription, 'summary' => 'Contract coverage install',
        ])->assertCreated()->json('data.id');
        $this->getJson("$base/work-orders")->assertOk()->assertJsonFragment(['id' => $order]);
        $this->getJson("$base/work-orders/$order")->assertOk()
            ->assertJsonPath('data.id', $order)->assertJsonPath('data.summary', 'Contract coverage install');
        Http::assertNothingSent();
    }

}
