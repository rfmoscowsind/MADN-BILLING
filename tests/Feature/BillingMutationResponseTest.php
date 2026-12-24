<?php

namespace Tests\Feature;

use App\Domain\Billing\ServiceHolds;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BillingMutationResponseTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'Asia/Jakarta'));
    }

    public static function releasableKinds(): array
    {
        return ['manual' => ['manual'], 'security' => ['security'], 'cuti' => ['cuti']];
    }

    #[DataProvider('releasableKinds')]
    public function test_hold_release_returns_the_complete_record_and_replay_preserves_other_holds(string $kind): void
    {
        $fixture = $this->fixture(['financial', 'manual', 'security', 'cuti']);
        ['org' => $org, 'sub' => $sub, 'owner' => $owner, 'holds' => $holds] = $fixture;
        $id = $holds[$kind];
        $path = "/api/v1/organizations/$org/subscriptions/$sub/holds/$id/release";
        $before = (array) DB::table('service_holds')->where('id', $id)->first();
        $others = DB::table('service_holds')->where('organization_id', $org)->where('id', '!=', $id)->orderBy('id')->get()->all();
        $ledger = $this->ledger($org);
        $intent = DB::table('network_intents')->where('id', $fixture['intent'])->first();
        $outbox = DB::table('provisioning_outbox')->where('organization_id', $org)->orderBy('id')->get()->all();

        $response = $this->postJson($path, ['reason' => 'Synthetic release approved'])->assertOk();
        $row = (array) DB::table('service_holds')->where('id', $id)->first();
        $this->assertSame($owner->id, $row['released_by']);
        $this->assertSame('Synthetic release approved', $row['release_reason']);
        $this->assertTrue(CarbonImmutable::parse($row['released_at'])->equalTo(now()));
        $response->assertExactJson(['data' => $row])->assertJsonCount(10, 'data');
        $preserved = $row;
        foreach (['released_at', 'released_by', 'release_reason'] as $column) {
            $preserved[$column] = null;
        }
        $this->assertSame($before, $preserved);

        $this->travel(1)->hours();
        $this->postJson($path, ['reason' => 'Synthetic release approved'])->assertOk()->assertExactJson(['data' => $row]);
        $this->postJson($path, ['reason' => 'Changed release reason'])->assertConflict();
        $this->assertSame($row, (array) DB::table('service_holds')->where('id', $id)->first());
        $this->assertSame(1, DB::table('audit_events')->where('organization_id', $org)->where('event', 'service.hold_released')->count());
        $this->assertEquals($others, DB::table('service_holds')->where('organization_id', $org)->where('id', '!=', $id)->orderBy('id')->get()->all());
        $this->assertEquals($intent, DB::table('network_intents')->where('id', $fixture['intent'])->first());
        $this->assertEquals($outbox, DB::table('provisioning_outbox')->where('organization_id', $org)->orderBy('id')->get()->all());
        $this->assertEquals($ledger, $this->ledger($org));
        Http::assertNothingSent();
    }

    public function test_financial_hold_release_remains_forbidden_without_any_mutation(): void
    {
        $fixture = $this->fixture(['financial', 'manual', 'security', 'cuti']);
        ['org' => $org, 'sub' => $sub, 'holds' => $holds] = $fixture;
        $before = $this->ledger($org);
        foreach (['service_holds', 'network_intents', 'provisioning_outbox', 'audit_events'] as $table) {
            $before[$table] = DB::table($table)->where('organization_id', $org)->orderBy('id')->get()->all();
        }
        $this->postJson("/api/v1/organizations/$org/subscriptions/$sub/holds/{$holds['financial']}/release", [
            'reason' => 'Synthetic manual attempt',
        ])->assertConflict();
        $after = $this->ledger($org);
        foreach (['service_holds', 'network_intents', 'provisioning_outbox', 'audit_events'] as $table) {
            $after[$table] = DB::table($table)->where('organization_id', $org)->orderBy('id')->get()->all();
        }
        $this->assertEquals($before, $after);
        Http::assertNothingSent();
    }

    public function test_last_hold_release_queues_one_projection_and_replay_keeps_the_same_record(): void
    {
        $fixture = $this->fixture(['manual']);
        ['org' => $org, 'sub' => $sub, 'holds' => $holds, 'intent' => $intent] = $fixture;
        $ledger = $this->ledger($org);
        $before = DB::table('network_intents')->where('id', $intent)->first();
        $count = DB::table('provisioning_outbox')->where('organization_id', $org)->count();
        $path = "/api/v1/organizations/$org/subscriptions/$sub/holds/{$holds['manual']}/release";
        $response = $this->postJson($path, ['reason' => 'Synthetic final hold released'])->assertOk();
        $row = (array) DB::table('service_holds')->where('id', $holds['manual'])->first();
        $response->assertExactJson(['data' => $row])->assertJsonCount(10, 'data');
        $this->postJson($path, ['reason' => 'Synthetic final hold released'])->assertOk()->assertExactJson(['data' => $row]);
        $this->assertDatabaseHas('network_intents', ['id' => $intent, 'desired_state' => 'enabled',
            'version' => $before->version + 1, 'applied_state' => 'restricted', 'applied_version' => $before->applied_version]);
        $this->assertSame($count + 2, DB::table('provisioning_outbox')->where('organization_id', $org)->count());
        $this->assertSame(2, DB::table('provisioning_outbox')->where('intent_id', $intent)->where('version', $before->version + 1)->count());
        $this->assertSame(1, DB::table('audit_events')->where('organization_id', $org)->where('event', 'service.hold_released')->count());
        $this->assertEquals($ledger, $this->ledger($org));
        Http::assertNothingSent();
    }

    public function test_discount_close_returns_the_complete_record_on_first_close_and_replay(): void
    {
        $fixture = $this->fixture(['manual']);
        ['org' => $org, 'sub' => $sub, 'owner' => $owner] = $fixture;
        $path = "/api/v1/organizations/$org/subscriptions/$sub/discounts";
        $id = $this->postJson($path, [
            'request_id' => (string) Str::uuid(), 'kind' => 'nominal', 'value' => 10000,
            'starts_on' => '2027-01-04', 'cycle_limit' => 2, 'reason' => 'Synthetic approved discount',
        ])->assertCreated()->json('data.id');
        $before = (array) DB::table('billing_discounts')->where('id', $id)->first();
        $ledger = $this->ledger($org);
        $holds = DB::table('service_holds')->where('organization_id', $org)->orderBy('id')->get()->all();
        $intent = DB::table('network_intents')->where('id', $fixture['intent'])->first();
        $outbox = DB::table('provisioning_outbox')->where('organization_id', $org)->orderBy('id')->get()->all();
        $response = $this->postJson("$path/$id/close", ['reason' => 'Synthetic discount ended'])->assertOk();
        $row = (array) DB::table('billing_discounts')->where('id', $id)->first();
        $this->assertSame($owner->id, $row['closed_by']);
        $this->assertSame('Synthetic discount ended', $row['close_reason']);
        $this->assertTrue(CarbonImmutable::parse($row['closed_at'])->equalTo(now()));
        $response->assertExactJson(['data' => $row])->assertJsonCount(15, 'data');
        $preserved = $row;
        foreach (['closed_at', 'closed_by', 'close_reason'] as $column) {
            $preserved[$column] = null;
        }
        $this->assertSame($before, $preserved);

        $this->travel(1)->hours();
        $this->postJson("$path/$id/close", ['reason' => 'Synthetic discount ended'])->assertOk()->assertExactJson(['data' => $row]);
        $this->postJson("$path/$id/close", ['reason' => 'Changed close reason'])->assertConflict();
        $this->assertSame($row, (array) DB::table('billing_discounts')->where('id', $id)->first());
        $this->assertSame(1, DB::table('audit_events')->where('organization_id', $org)->where('event', 'billing.discount_closed')->count());
        $this->assertEquals($ledger, $this->ledger($org));
        $this->assertEquals($holds, DB::table('service_holds')->where('organization_id', $org)->orderBy('id')->get()->all());
        $this->assertEquals($intent, DB::table('network_intents')->where('id', $fixture['intent'])->first());
        $this->assertEquals($outbox, DB::table('provisioning_outbox')->where('organization_id', $org)->orderBy('id')->get()->all());
        Http::assertNothingSent();
    }

    private function ledger(int $org): array
    {
        $snapshot = [];
        foreach (['invoices', 'payments', 'payment_allocations', 'payment_refunds', 'invoice_adjustments',
            'financial_hold_debts', 'billing_cycles', 'billing_pauses', 'billing_review_items'] as $table) {
            $snapshot[$table] = DB::table($table)->where('organization_id', $org)->get()->all();
        }

        return $snapshot;
    }

    private function fixture(array $kinds): array
    {
        $stamp = now();
        $owner = User::create(['name' => 'Synthetic response operator', 'phone' => '+6286200003301',
            'password' => Hash::make('synthetic-password-long')]);
        $owner->forceFill(['phone_verified_at' => $stamp])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic response QA', 'slug' => 'response-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $owner->id, 'is_owner' => true]);
        $this->actingAs($owner)->withSession(['auth_version' => $owner->auth_version, 'mfa_authenticated' => false]);
        [$customer, $location, $product, $sub, $domain, $nas, $pool, $mapping, $intent, $invoice] = array_map(fn () => (string) Str::uuid(), range(1, 10));
        DB::table('customer_accounts')->insert(['id' => $customer, 'organization_id' => $org, 'name' => 'Synthetic response customer',
            'segment' => 'residential', 'version' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::table('service_locations')->insert(['id' => $location, 'organization_id' => $org, 'customer_id' => $customer,
            'label' => 'Synthetic site', 'address' => 'Synthetic address', 'version' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::table('products')->insert(['id' => $product, 'organization_id' => $org, 'code' => 'qa-'.substr($product, 0, 8),
            'current_revision' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::table('product_revisions')->insert(['organization_id' => $org, 'product_id' => $product, 'revision' => 1,
            'name' => 'Synthetic service', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe', 'monthly_price_idr' => 150000,
            'download_kbps' => 10000, 'upload_kbps' => 10000, 'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true, 'created_at' => $stamp]);
        DB::table('subscriptions')->insert(['id' => $sub, 'organization_id' => $org, 'customer_id' => $customer,
            'location_id' => $location, 'product_id' => $product, 'product_revision' => 1, 'request_id' => (string) Str::uuid(),
            'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::table('routing_domains')->insert(['id' => $domain, 'organization_id' => $org, 'name' => 'QA '.$domain, 'created_at' => $stamp]);
        DB::table('nas_devices')->insert(['id' => $nas, 'organization_id' => $org, 'domain_id' => $domain,
            'name' => 'QA '.$nas, 'auth_authority' => 'local', 'created_at' => $stamp]);
        DB::table('ip_pools')->insert(['id' => $pool, 'organization_id' => $org, 'domain_id' => $domain,
            'name' => 'QA pool', 'network' => '192.0.2.0/24', 'created_at' => $stamp]);
        DB::table('network_profile_mappings')->insert(['id' => $mapping, 'organization_id' => $org, 'nas_id' => $nas,
            'product_id' => $product, 'product_revision' => 1, 'local_profile' => 'qa-profile', 'radius_group' => 'qa-group', 'created_at' => $stamp]);
        // Synthetic committed state only; this fixture does not contact a device or run a projection worker.
        DB::table('network_intents')->insert(['id' => $intent, 'organization_id' => $org, 'subscription_id' => $sub,
            'domain_id' => $domain, 'nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => '192.0.2.5', 'pppoe_username' => 'qa-'.substr($sub, 0, 8), 'auth_authority' => 'local',
            'version' => 1, 'desired_state' => 'enabled', 'applied_version' => 1, 'applied_state' => 'enabled', 'applied_at' => $stamp,
            'installation_confirmed_at' => $stamp, 'first_period' => 'prorata', 'activation_verified_at' => $stamp, 'created_at' => $stamp]);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'active', 'activated_at' => $stamp, 'activation_intent_id' => $intent]);
        DB::table('invoices')->insert(['id' => $invoice, 'organization_id' => $org, 'subscription_id' => $sub, 'kind' => 'recurring',
            'amount_idr' => 150000, 'issued_on' => '2026-12-10', 'due_on' => '2026-12-10', 'isolation_eligible_on' => '2026-12-14',
            'period_start' => '2026-12-10', 'period_end' => '2027-01-10', 'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::transaction(function () use ($org, $sub, $kinds, $owner): void {
            DB::table('organizations')->where('id', $org)->lockForUpdate()->first();
            $subscription = DB::table('subscriptions')->where('organization_id', $org)->where('id', $sub)->lockForUpdate()->first();
            foreach ($kinds as $kind) {
                ServiceHolds::add($org, $subscription, $kind, 'Synthetic '.$kind.' hold', $owner->id);
            }
        });
        DB::table('network_intents')->where('id', $intent)->update(['applied_state' => 'restricted', 'applied_version' => 2]);
        DB::table('billing_pauses')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org,
            'subscription_id' => $sub, 'start_on' => '2027-01-04', 'created_at' => $stamp]);
        $holds = DB::table('service_holds')->where('organization_id', $org)->where('subscription_id', $sub)->pluck('id', 'kind')->all();

        return compact('owner', 'org', 'sub', 'intent', 'holds');
    }
}
