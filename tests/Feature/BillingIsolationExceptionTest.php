<?php

namespace Tests\Feature;

use App\Domain\Billing\RecurringBilling;
use App\Domain\Billing\ServiceHolds;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BillingIsolationExceptionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'Asia/Jakarta'));
    }

    public function test_exception_is_explicit_scoped_versioned_and_audited(): void
    {
        [$owner, $org] = $this->owner();
        [$sub] = $this->subscription($org);
        $path = "/api/v1/organizations/$org/subscriptions/$sub/isolation-exception";
        $this->getJson($path)->assertOk()->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.active', false)->assertJsonPath('data.version', 0)->assertJsonPath('data.reason', null);
        $input = ['enabled' => true, 'expires_on' => '2027-01-06', 'reason' => 'Approved synthetic exception', 'expected_version' => 0];
        $this->putJson($path, [...$input, 'expires_on' => '2027-01-03'])->assertUnprocessable();
        $this->putJson($path, [...$input, 'reason' => ''])->assertUnprocessable();
        $this->putJson($path, $input)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.active', true)
            ->assertJsonPath('data.as_of_wib', '2027-01-04');
        $this->putJson($path, $input)->assertConflict();
        $this->putJson($path, [...$input, 'expected_version' => 1, 'enabled' => false])->assertUnprocessable();
        $this->putJson($path, ['enabled' => false, 'expires_on' => null, 'reason' => 'Exception ended', 'expected_version' => 1])
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.active', false);
        $this->assertSame(2, DB::table('audit_events')->where('organization_id', $org)
            ->where('event', 'billing.isolation_exception_updated')->where('subject_id', $sub)->count());
        $this->assertSame($owner->id, DB::table('billing_isolation_exceptions')->where('subscription_id', $sub)->value('updated_by'));
        $other = DB::table('organizations')->insertGetId(['name' => 'Other synthetic', 'slug' => 'other-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $other, 'user_id' => $owner->id, 'is_owner' => true]);
        $this->getJson("/api/v1/organizations/$other/subscriptions/$sub/isolation-exception")->assertNotFound();
        $this->putJson("/api/v1/organizations/$other/subscriptions/$sub/isolation-exception", $input)->assertNotFound();
        $this->assertDatabaseCount('billing_isolation_exceptions', 1);
        Http::assertNothingSent();
    }

    public function test_read_scope_does_not_grant_configuration_and_cancelled_service_cannot_change(): void
    {
        [$owner, $org] = $this->owner();
        [$sub] = $this->subscription($org, active: false);
        $path = "/api/v1/organizations/$org/subscriptions/$sub/isolation-exception";
        $input = ['enabled' => true, 'expires_on' => null, 'reason' => 'Synthetic decision', 'expected_version' => 0];
        $reader = $this->user('+6286200002702');
        $member = DB::table('organization_memberships')->insertGetId(['organization_id' => $org, 'user_id' => $reader->id, 'is_owner' => false]);
        $role = DB::table('organization_roles')->insertGetId(['organization_id' => $org, 'name' => 'Billing reader',
            'permissions' => json_encode(['billing.read', 'subscriptions.read'])]);
        DB::table('membership_roles')->insert(['organization_id' => $org, 'membership_id' => $member, 'role_id' => $role]);
        $this->signIn($reader);
        $this->getJson($path)->assertOk();
        $this->putJson($path, $input)->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['billing.read', 'billing.configure'])]);
        $this->getJson($path)->assertForbidden();
        $this->putJson($path, $input)->assertForbidden();
        $this->signIn($owner);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'cancelled']);
        $this->putJson($path, $input)->assertConflict();
        $this->assertDatabaseCount('billing_isolation_exceptions', 0);
    }

    public function test_exempt_service_keeps_billing_actual_active_days_and_other_service_isolates(): void
    {
        [, $org] = $this->owner();
        [$sub, $intent] = $this->subscription($org);
        [$other] = $this->subscription($org);
        $debt = $this->overdueInvoice($org, $sub);
        $this->overdueInvoice($org, $other);
        $this->saveException($org, $sub, null);
        $before = DB::table('invoices')->where('id', $debt)->first();
        $result = (new RecurringBilling)->run($org);
        $this->assertSame(1, $result['issued']);
        $this->assertSame(1, $result['holds_requested']);
        $this->assertSame(0, ServiceHolds::open($org, $sub)->count());
        $this->assertSame(1, ServiceHolds::open($org, $other)->where('kind', 'financial')->count());
        $this->assertSame(0, DB::table('billing_pauses')->where('subscription_id', $sub)->count());
        $this->assertSame(0, DB::table('provisioning_outbox')->where('intent_id', $intent)->count());
        $this->assertSame('enabled', DB::table('network_intents')->where('id', $intent)->value('desired_state'));
        $cycle = DB::table('billing_cycles')->where('subscription_id', $sub)->first();
        $calculation = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(31, $calculation['chargeable_days']);
        $this->assertSame(150000, $cycle->amount_idr);
        $this->assertEquals($before, DB::table('invoices')->where('id', $debt)->first());
        $again = (new RecurringBilling)->run($org);
        $this->assertSame(0, $again['issued']);
        $this->assertSame(0, $again['holds_requested']);
        Http::assertNothingSent();
    }

    public function test_expiry_is_inclusive_wib_then_requests_one_hold_without_claiming_pause(): void
    {
        [, $org] = $this->owner();
        [$sub, $intent] = $this->subscription($org);
        $debt = $this->overdueInvoice($org, $sub);
        DB::table('billing_accounts')->where('subscription_id', $sub)->update(['next_cycle_month' => '2027-02-01']);
        $this->saveException($org, $sub, '2027-01-04');
        $this->travelTo(CarbonImmutable::parse('2027-01-04 23:59:59', 'Asia/Jakarta'));
        $this->assertSame(0, (new RecurringBilling)->run($org)['holds_requested']);
        $path = "/api/v1/organizations/$org/subscriptions/$sub/isolation-exception";
        $this->getJson($path)->assertOk()->assertJsonPath('data.active', true);
        $this->travelTo(CarbonImmutable::parse('2027-01-05 00:00:00', 'Asia/Jakarta'));
        $this->getJson($path)->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.active', false)->assertJsonPath('data.version', 1);
        $this->assertSame(1, (new RecurringBilling)->run($org)['holds_requested']);
        $this->assertSame(0, (new RecurringBilling)->run($org)['holds_requested']);
        $this->assertDatabaseHas('financial_hold_debts', ['organization_id' => $org, 'invoice_id' => $debt]);
        $this->assertSame(2, DB::table('provisioning_outbox')->where('intent_id', $intent)->count());
        $this->assertSame(0, DB::table('billing_pauses')->where('subscription_id', $sub)->count());
        $this->assertNull(DB::table('invoices')->where('id', $debt)->value('paid_at'));
        Http::assertNothingSent();
    }

    public function test_exception_changes_never_release_existing_holds_or_request_reactivation(): void
    {
        [, $org] = $this->owner();
        [$sub, $intent] = $this->subscription($org);
        $this->overdueInvoice($org, $sub);
        DB::transaction(function () use ($org, $sub): void {
            DB::table('organizations')->where('id', $org)->lockForUpdate()->first();
            $subscription = DB::table('subscriptions')->where('id', $sub)->lockForUpdate()->first();
            foreach (['financial', 'manual', 'security', 'cuti'] as $kind) {
                ServiceHolds::add($org, $subscription, $kind, 'Synthetic existing '.$kind, null);
            }
        });
        $state = DB::table('network_intents')->where('id', $intent)->first();
        $outbox = DB::table('provisioning_outbox')->where('intent_id', $intent)->count();
        $this->saveException($org, $sub, null);
        $this->assertSame(1, (new RecurringBilling)->run($org)['blocked']);
        $this->putJson("/api/v1/organizations/$org/subscriptions/$sub/isolation-exception", [
            'enabled' => false, 'expires_on' => null, 'reason' => 'Synthetic exception ended', 'expected_version' => 1,
        ])->assertOk();
        $this->assertSame(4, ServiceHolds::open($org, $sub)->count());
        $this->assertEquals($state, DB::table('network_intents')->where('id', $intent)->first());
        $this->assertSame($outbox, DB::table('provisioning_outbox')->where('intent_id', $intent)->count());
        $this->assertDatabaseCount('billing_pauses', 0);
        $this->assertDatabaseCount('billing_cycles', 0);
    }

    public function test_postpaid_forecast_respects_exception_but_not_an_independent_hold(): void
    {
        [, $org] = $this->owner();
        [$sub] = $this->subscription($org, 'postpaid');
        $this->overdueInvoice($org, $sub);
        DB::table('billing_accounts')->where('subscription_id', $sub)->update(['next_cycle_month' => '2027-02-01']);
        $this->travelTo(CarbonImmutable::parse('2027-02-04 10:00:00', 'Asia/Jakarta'));
        $engine = new RecurringBilling;
        $this->assertSame('blocked', $engine->postpaidForecast($org, $sub)['status']);
        $this->saveException($org, $sub, '2027-02-06');
        $forecast = $engine->postpaidForecast($org, $sub);
        $this->assertSame('available', $forecast['status']);
        $this->assertSame(150000, $forecast['forecast']['estimated_total_idr']);
        $this->assertFalse($forecast['forecast']['payable']);
        $this->assertDatabaseCount('billing_cycles', 0);
        DB::table('service_holds')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org,
            'subscription_id' => $sub, 'kind' => 'security', 'reason' => 'Independent synthetic hold', 'created_at' => now()]);
        $this->assertSame('blocked', $engine->postpaidForecast($org, $sub)['status']);
    }

    public function test_migration_refuses_to_drop_recorded_exception_decisions(): void
    {
        $migration = require database_path('migrations/2026_12_20_000027_create_billing_isolation_exceptions.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('billing_isolation_exceptions'));
        $migration->up();
        [, $org] = $this->owner();
        [$sub] = $this->subscription($org, active: false);
        $this->saveException($org, $sub, null);
        try {
            $migration->down();
            $this->fail('Recorded exception decisions must survive rollback.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Preserve isolation exception decisions', $e->getMessage());
        }
        $this->assertDatabaseCount('billing_isolation_exceptions', 1);
    }

    private function saveException(int $org, string $sub, ?string $expires): void
    {
        $this->putJson("/api/v1/organizations/$org/subscriptions/$sub/isolation-exception", [
            'enabled' => true, 'expires_on' => $expires, 'reason' => 'Approved synthetic exception', 'expected_version' => 0,
        ])->assertOk()->assertJsonPath('data.active', true);
    }

    private function subscription(int $org, string $mode = 'prepaid', bool $active = true): array
    {
        $stamp = now();
        [$customer, $location, $product, $sub] = array_map(fn () => (string) Str::uuid(), range(1, 4));
        DB::table('customer_accounts')->insert(['id' => $customer, 'organization_id' => $org, 'name' => 'Synthetic exception customer',
            'segment' => 'residential', 'version' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::table('service_locations')->insert(['id' => $location, 'organization_id' => $org, 'customer_id' => $customer,
            'label' => 'Synthetic site', 'address' => 'Synthetic address', 'version' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::table('products')->insert(['id' => $product, 'organization_id' => $org, 'code' => 'qa-'.substr($product, 0, 8),
            'current_revision' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
        DB::table('product_revisions')->insert(['organization_id' => $org, 'product_id' => $product, 'revision' => 1,
            'name' => 'Synthetic service', 'billing_mode' => $mode, 'access_type' => 'pppoe', 'monthly_price_idr' => 150000,
            'download_kbps' => 10000, 'upload_kbps' => 10000, 'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true, 'created_at' => $stamp]);
        DB::table('subscriptions')->insert(['id' => $sub, 'organization_id' => $org, 'customer_id' => $customer,
            'location_id' => $location, 'product_id' => $product, 'product_revision' => 1, 'request_id' => (string) Str::uuid(),
            'created_at' => $stamp, 'updated_at' => $stamp]);
        if (! $active) {
            return [$sub, null];
        }
        // Synthetic committed state only; no device adapter or hardware acceptance is involved.
        [$domain, $nas, $pool, $mapping, $intent] = array_map(fn () => (string) Str::uuid(), range(1, 5));
        DB::table('routing_domains')->insert(['id' => $domain, 'organization_id' => $org, 'name' => 'QA '.$domain, 'created_at' => $stamp]);
        DB::table('nas_devices')->insert(['id' => $nas, 'organization_id' => $org, 'domain_id' => $domain,
            'name' => 'QA '.$nas, 'auth_authority' => 'local', 'created_at' => $stamp]);
        DB::table('ip_pools')->insert(['id' => $pool, 'organization_id' => $org, 'domain_id' => $domain,
            'name' => 'QA pool', 'network' => '192.0.2.0/24', 'created_at' => $stamp]);
        DB::table('network_profile_mappings')->insert(['id' => $mapping, 'organization_id' => $org, 'nas_id' => $nas,
            'product_id' => $product, 'product_revision' => 1, 'local_profile' => 'qa-profile', 'radius_group' => 'qa-group', 'created_at' => $stamp]);
        DB::table('network_intents')->insert(['id' => $intent, 'organization_id' => $org, 'subscription_id' => $sub,
            'domain_id' => $domain, 'nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => '192.0.2.5', 'pppoe_username' => 'qa-'.substr($sub, 0, 8), 'auth_authority' => 'local',
            'version' => 1, 'desired_state' => 'enabled', 'applied_version' => 1, 'applied_state' => 'enabled', 'applied_at' => $stamp,
            'installation_confirmed_at' => $stamp, 'first_period' => 'prorata', 'activation_verified_at' => $stamp, 'created_at' => $stamp]);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'active', 'activated_at' => $stamp, 'activation_intent_id' => $intent]);
        DB::table('billing_accounts')->insert(['organization_id' => $org, 'subscription_id' => $sub, 'anchor_day' => 10,
            'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'postpaid_issuance' => 'earned',
            'first_period' => 'prorata', 'activated_on' => '2026-12-10', 'next_cycle_month' => '2027-01-01', 'first_cycle' => false,
            'created_at' => $stamp, 'updated_at' => $stamp]);

        return [$sub, $intent];
    }

    private function overdueInvoice(int $org, string $sub): string
    {
        $id = (string) Str::uuid();
        DB::table('invoices')->insert(['id' => $id, 'organization_id' => $org, 'subscription_id' => $sub, 'kind' => 'recurring',
            'amount_idr' => 150000, 'issued_on' => '2026-12-10', 'due_on' => '2026-12-10', 'isolation_eligible_on' => '2026-12-14',
            'period_start' => '2026-12-10', 'period_end' => '2027-01-10', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function owner(): array
    {
        $owner = $this->user('+6286200002701');
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic billing exception', 'slug' => 'exception-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $owner->id, 'is_owner' => true]);
        $this->signIn($owner);

        return [$owner, $org];
    }

    private function user(string $phone): User
    {
        $user = User::create(['name' => 'Synthetic exception operator', 'phone' => $phone, 'password' => Hash::make('synthetic-password-long')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }
}
