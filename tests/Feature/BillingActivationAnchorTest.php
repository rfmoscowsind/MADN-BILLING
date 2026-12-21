<?php

namespace Tests\Feature;

use App\Domain\Billing\RecurringBilling;
use App\Domain\Network\Provisioning;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class BillingActivationAnchorTest extends TestCase
{
    use DatabaseTransactions;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $this->travelTo(CarbonImmutable::parse('2027-01-30 17:30:00', 'UTC'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public static function monthEndCalendars(): array
    {
        return [
            'nonleap prepaid' => [2027, 28, 'prepaid'],
            'leap prepaid' => [2028, 29, 'prepaid'],
            'nonleap postpaid' => [2027, 28, 'postpaid'],
            'leap postpaid' => [2028, 29, 'postpaid'],
        ];
    }

    #[DataProvider('monthEndCalendars')]
    public function test_actual_wib_activation_pins_day_31_through_short_months(int $year, int $februaryEnd, string $mode): void
    {
        // UTC still says January 30; first verified activation is January 31 in WIB.
        $this->travelTo(CarbonImmutable::parse("$year-01-30 17:30:00", 'UTC'));
        $fixture = $this->fixture($mode);
        $this->savePolicy($fixture, ['anchor_mode' => 'activation_day']);
        $this->activate($fixture);
        $account = $this->account($fixture);
        $this->assertSame(31, $account->anchor_day);
        $this->assertSame('activation_day', $account->anchor_source);
        $this->assertSame("$year-01-31", $account->activated_on);
        $this->assertSame($mode === 'prepaid' ? "$year-01-01" : "$year-02-01", $account->next_cycle_month);

        if ($mode === 'postpaid') {
            $this->assertSame(['issued' => 0, 'zero_cycles' => 0, 'holds_requested' => 0, 'blocked' => 0], (new RecurringBilling)->run($fixture['org']));
        }
        $periods = [
            ["$year-01-31", "$year-02-$februaryEnd"],
            ["$year-02-$februaryEnd", "$year-03-31"],
            ["$year-03-31", "$year-04-30"],
        ];
        foreach ($periods as $index => [$start, $end]) {
            $issue = $mode === 'prepaid'
                ? ($index === 0 ? CarbonImmutable::parse($start, 'Asia/Jakarta') : CarbonImmutable::parse($start, 'Asia/Jakarta')->subDays(7))
                : CarbonImmutable::parse($end, 'Asia/Jakarta');
            $this->travelTo($issue->setTime(12, 0));
            $this->assertSame(['issued' => 1, 'zero_cycles' => 0, 'holds_requested' => 0, 'blocked' => 0], (new RecurringBilling)->run($fixture['org']));
            $invoice = DB::table('invoices')->where('organization_id', $fixture['org'])->where('subscription_id', $fixture['sub'])
                ->where('kind', 'recurring')->where('period_start', $start)->first();
            $this->assertNotNull($invoice);
            $this->assertSame($end, $invoice->period_end);
            $this->assertSame(150000, $invoice->amount_idr);
            $this->assertSame($mode === 'prepaid' ? $start : $end, $invoice->due_on);
            $this->settle($fixture, $invoice);
            // Scheduler replay cannot duplicate the calendar or ledger.
            $this->assertSame(['issued' => 0, 'zero_cycles' => 0, 'holds_requested' => 0, 'blocked' => 0], (new RecurringBilling)->run($fixture['org']));
            $this->assertSame(31, $this->account($fixture)->anchor_day);
        }
        $this->assertSame(3, DB::table('billing_cycles')->where('organization_id', $fixture['org'])->count());
        $this->assertSame(450000, (int) DB::table('payment_allocations')->where('organization_id', $fixture['org'])->sum('amount_idr'));
        Http::assertNothingSent();
    }

    public function test_omitted_mode_defaults_on_create_and_preserves_saved_mode_on_update(): void
    {
        $fixture = $this->fixture();
        $this->savePolicy($fixture)->assertJsonPath('data.anchor_mode', 'configured')->assertJsonPath('data.version', 1);
        $this->savePolicy($fixture, ['anchor_mode' => 'activation_day', 'expected_version' => 1])
            ->assertJsonPath('data.anchor_mode', 'activation_day')->assertJsonPath('data.version', 2);
        $this->savePolicy($fixture, ['anchor_day' => 20, 'expected_version' => 2])
            ->assertJsonPath('data.anchor_mode', 'activation_day')->assertJsonPath('data.anchor_day', 20)->assertJsonPath('data.version', 3);
        $this->putJson($fixture['base'].'/settings/billing', $this->policy(['anchor_mode' => 'configured', 'expected_version' => 2]))->assertConflict();
        $this->getJson($fixture['base'].'/settings/billing')->assertOk()
            ->assertJsonPath('data.anchor_mode', 'activation_day')->assertJsonPath('data.version', 3);
        $this->assertSame(0, DB::table('billing_accounts')->where('organization_id', $fixture['org'])->count());
    }

    public static function invalidModes(): array
    {
        return [['rolling'], [null], [['activation_day']]];
    }

    #[DataProvider('invalidModes')]
    public function test_invalid_mode_does_not_change_policy_or_audit(mixed $invalid): void
    {
        $fixture = $this->fixture();
        $this->savePolicy($fixture);
        $before = DB::table('billing_policies')->where('organization_id', $fixture['org'])->first();
        $events = DB::table('audit_events')->where('organization_id', $fixture['org'])->where('event', 'billing.policy_updated')->count();
        $this->putJson($fixture['base'].'/settings/billing', $this->policy(['anchor_mode' => $invalid, 'expected_version' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('anchor_mode', 'error.fields');
        $this->assertEquals($before, DB::table('billing_policies')->where('organization_id', $fixture['org'])->first());
        $this->assertSame($events, DB::table('audit_events')->where('organization_id', $fixture['org'])->where('event', 'billing.policy_updated')->count());
    }

    public static function customerAnchors(): array
    {
        return ['explicit day' => [12, 12, 'customer_override'], 'inherit activation' => [null, 31, 'activation_day']];
    }

    #[DataProvider('customerAnchors')]
    public function test_explicit_customer_day_wins_and_null_inherits_activation(?int $override, int $expected, string $source): void
    {
        $fixture = $this->fixture();
        $this->savePolicy($fixture, ['anchor_mode' => 'activation_day']);
        $this->putJson($fixture['base'].'/customers/'.$fixture['customer'].'/billing-policy', [
            'anchor_day' => $override, 'resume_mode' => null, 'expected_version' => 0,
        ])->assertOk();
        $this->getJson($fixture['base'].'/customers/'.$fixture['customer'].'/billing-policy')->assertOk()
            ->assertJsonPath('data.effective.anchor_mode', $override === null ? 'activation_day' : 'configured')
            ->assertJsonPath('data.effective.anchor_day', $override ?? 10);
        $this->activate($fixture);
        $this->assertSame($expected, $this->account($fixture)->anchor_day);
        $this->assertSame($source, $this->account($fixture)->anchor_source);
        $this->assertSame('fixed_prorata', $this->account($fixture)->resume_mode);
        Http::assertNothingSent();
    }

    public function test_policy_edits_and_ordinary_reconnect_leave_existing_calendar_pinned(): void
    {
        $fixture = $this->fixture();
        $this->savePolicy($fixture);
        $this->activate($fixture);
        $before = $this->account($fixture);
        $this->assertSame(10, $before->anchor_day);
        $this->assertSame('configured', $before->anchor_source);
        $this->savePolicy($fixture, ['anchor_mode' => 'activation_day', 'anchor_day' => 20, 'expected_version' => 1]);
        $this->putJson($fixture['base'].'/customers/'.$fixture['customer'].'/billing-policy', [
            'anchor_day' => 7, 'resume_mode' => null, 'expected_version' => 0,
        ])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-02-16 12:00:00', 'Asia/Jakarta'));
        config(['network.enabled' => true, 'network.organization_id' => $fixture['org'], 'network.targets' => []]);
        // A verified account without a hold is not enrolled again by a later worker pass.
        $this->assertSame(['applied' => 0, 'failed' => 0, 'activated' => 0, 'restored' => 0], (new Provisioning)->sync($fixture['org']));
        $this->assertEquals($before, $this->account($fixture));
        $new = [...$fixture, ...$this->subscription($fixture['base'], 'prepaid')];
        $this->activate($new);
        $this->assertSame(16, $this->account($new)->anchor_day);
        $this->assertSame('activation_day', $this->account($new)->anchor_source);
        $this->assertEquals($before, $this->account($fixture));
        Http::assertNothingSent();
    }

    public static function previews(): array
    {
        return ['activation day' => [null, 31, 'activation_day', '2028-01-31', '2028-02-29', 150000],
            'customer override' => [12, 12, 'customer_override', '2028-01-12', '2028-02-12', 58065]];
    }

    #[DataProvider('previews')]
    public function test_subscription_preview_uses_same_resolution_and_validates_date_before_parsing(?int $override, int $anchor, string $source, string $start, string $end, int $amount): void
    {
        $fixture = $this->fixture();
        $this->savePolicy($fixture, ['anchor_mode' => 'activation_day']);
        if ($override !== null) {
            $this->putJson($fixture['base'].'/customers/'.$fixture['customer'].'/billing-policy', [
                'anchor_day' => $override, 'resume_mode' => null, 'expected_version' => 0,
            ])->assertOk();
        }
        $path = $fixture['base'].'/subscriptions/'.$fixture['sub'].'/billing-preview';
        $input = ['cycle_month' => '2028-01', 'activation_date' => '2028-01-31',
            'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0,
            'anchor_day' => 4, 'billing_mode' => 'postpaid', 'monthly_price_idr' => 1];
        $this->postJson($path, $input)->assertOk()
            ->assertJsonPath('data.configured_anchor_mode', 'activation_day')
            ->assertJsonPath('data.resolved_anchor_day', $anchor)->assertJsonPath('data.anchor_source', $source)
            ->assertJsonPath('data.period_start', $start)->assertJsonPath('data.period_end_exclusive', $end)
            ->assertJsonPath('data.total_idr', $amount)->assertJsonPath('data.hypothetical_activation', true)
            ->assertJsonPath('data.product_revision', 1);
        $this->postJson($path, [...$input, 'activation_date' => '2028-02-30'])->assertUnprocessable()->assertJsonValidationErrors('activation_date', 'error.fields');
        $this->assertSame(0, DB::table('billing_accounts')->where('organization_id', $fixture['org'])->count());
        $this->assertSame(0, DB::table('invoices')->where('organization_id', $fixture['org'])->count());
    }

    public function test_mode_write_requires_authentication_permission_and_organization_scope(): void
    {
        $this->putJson('/api/v1/organizations/1/settings/billing', $this->policy(['anchor_mode' => 'activation_day']))->assertUnauthorized();
        $fixture = $this->fixture();
        $reader = $this->user();
        $role = $this->postJson($fixture['base'].'/roles', ['name' => 'Anchor policy reader', 'permissions' => ['billing.read', 'customers.read']])
            ->assertCreated()->json('data.id');
        $this->postJson($fixture['base'].'/members', ['user_id' => $reader->id, 'role_ids' => [$role]])->assertCreated();
        $this->signIn($reader);
        $this->putJson($fixture['base'].'/settings/billing', $this->policy(['anchor_mode' => 'activation_day']))->assertForbidden();
        $outsider = $this->user();
        $this->signIn($outsider);
        $this->putJson($fixture['base'].'/settings/billing', $this->policy(['anchor_mode' => 'activation_day']))->assertNotFound();
        $this->assertSame(0, DB::table('billing_policies')->where('organization_id', $fixture['org'])->count());
        $this->assertSame(0, DB::table('audit_events')->where('organization_id', $fixture['org'])->where('event', 'billing.policy_updated')->count());
    }

    public function test_migration_preserves_historical_calendars_without_inventing_provenance(): void
    {
        $fixture = $this->fixture();
        $migration = require database_path('migrations/2026_12_20_000028_add_billing_activation_anchor.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('billing_accounts', 'anchor_source'));
        DB::table('billing_policies')->insert(['organization_id' => $fixture['org'], 'anchor_day' => 31,
            'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('billing_accounts')->insert(['organization_id' => $fixture['org'], 'subscription_id' => $fixture['sub'],
            'anchor_day' => 31, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up', 'resume_mode' => 'fixed_prorata',
            'first_period' => 'prorata', 'activated_on' => '2027-01-31', 'next_cycle_month' => '2027-02-01',
            'created_at' => now(), 'updated_at' => now()]);
        $before = (array) $this->account($fixture);
        $migration->up();
        $after = (array) $this->account($fixture);
        $this->assertNull($after['anchor_source']);
        unset($after['anchor_source']);
        $this->assertSame($before, $after);
        $this->assertSame('configured', DB::table('billing_policies')->where('organization_id', $fixture['org'])->value('anchor_mode'));
        $migration->down();
        $this->assertSame($before, (array) $this->account($fixture));
        $migration->up();
    }

    public static function guardedRollbacks(): array
    {
        return ['opted-in policy' => [false], 'pinned activation account' => [true]];
    }

    #[DataProvider('guardedRollbacks')]
    public function test_rollback_refuses_activation_policy_or_pinned_activation_account(bool $account): void
    {
        $fixture = $this->fixture();
        $this->savePolicy($fixture, ['anchor_mode' => 'activation_day']);
        if ($account) {
            $this->activate($fixture);
            $this->savePolicy($fixture, ['anchor_mode' => 'configured', 'expected_version' => 1]);
        }
        $migration = require database_path('migrations/2026_12_20_000028_add_billing_activation_anchor.php');
        try {
            $migration->down();
            $this->fail('Rollback discarded an activation-derived calendar or policy.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Preserve activation-derived billing calendars and policies', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('billing_policies', 'anchor_mode'));
        $this->assertTrue(Schema::hasColumn('billing_accounts', 'anchor_source'));
        if ($account) {
            $this->assertSame(31, $this->account($fixture)->anchor_day);
            $this->assertSame('activation_day', $this->account($fixture)->anchor_source);
        }
    }

    public function test_configured_customer_override_can_roll_back_without_changing_pinned_day(): void
    {
        $fixture = $this->fixture();
        $this->savePolicy($fixture);
        $this->putJson($fixture['base'].'/customers/'.$fixture['customer'].'/billing-policy', [
            'anchor_day' => 12, 'resume_mode' => null, 'expected_version' => 0,
        ])->assertOk();
        $this->activate($fixture);
        $this->assertSame('customer_override', $this->account($fixture)->anchor_source);
        $migration = require database_path('migrations/2026_12_20_000028_add_billing_activation_anchor.php');
        $migration->down();
        $this->assertSame(12, $this->account($fixture)->anchor_day);
        $migration->up();
        $this->assertSame(12, $this->account($fixture)->anchor_day);
        $this->assertNull($this->account($fixture)->anchor_source);
    }

    private function policy(array $changes = []): array
    {
        return [...['anchor_day' => 10, 'lead_days' => 7, 'grace_days' => 3, 'rounding' => 'half_up',
            'resume_mode' => 'fixed_prorata', 'expected_version' => 0], ...$changes];
    }

    private function savePolicy(array $fixture, array $changes = []): TestResponse
    {
        return $this->putJson($fixture['base'].'/settings/billing', $this->policy($changes))->assertOk();
    }

    private function fixture(string $mode = 'prepaid'): array
    {
        $owner = $this->user();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic activation calendar', 'slug' => 'anchor-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $owner->id, 'is_owner' => true]);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org";

        return ['owner' => $owner, 'org' => $org, 'base' => $base, ...$this->subscription($base, $mode)];
    }

    private function subscription(string $base, string $mode): array
    {
        $tag = 'anchor-'.++$this->sequence;
        $customer = $this->postJson("$base/customers", ['name' => 'Synthetic anchor customer', 'segment' => 'residential', 'phone' => null, 'email' => null])
            ->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic site', 'address' => 'Synthetic address'])
            ->assertCreated()->json('data.id');
        $product = $this->postJson("$base/products", ['code' => $tag, 'name' => 'Synthetic internet', 'billing_mode' => $mode, 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');

        return compact('customer', 'product', 'sub', 'tag');
    }

    private function activate(array $fixture): void
    {
        ['base' => $base, 'sub' => $sub, 'product' => $product, 'tag' => $tag] = $fixture;
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free'])
            ->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $domain = $this->postJson("$base/network/domains", ['name' => $tag])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => $tag, 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => $tag, 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-anchor', 'radius_group' => 'synthetic-anchor'])->assertCreated()->json('data.id');
        $id = $this->postJson("$base/subscriptions/$sub/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => '192.0.2.20', 'pppoe_username' => $tag])->assertCreated()->json('data.id');

        // Synthetic verified-state fixture only. ProvisioningTest covers actual
        // adapter/readback admission; no network target is configured here.
        DB::transaction(function () use ($fixture, $sub, $id): void {
            DB::table('organizations')->where('id', $fixture['org'])->lockForUpdate()->first();
            $subscription = DB::table('subscriptions')->where('organization_id', $fixture['org'])->where('id', $sub)->lockForUpdate()->first();
            DB::table('network_intents')->where('organization_id', $fixture['org'])->where('id', $id)->update([
                'desired_state' => 'enabled', 'applied_state' => 'enabled', 'applied_version' => 1, 'applied_at' => now(),
                'installation_confirmed_at' => now()->subDays(2), 'installation_confirmed_by' => $fixture['owner']->id,
                'installation_note' => 'Synthetic earlier installation; activation is verified today',
                'first_period' => 'prorata', 'activation_verified_at' => now(),
            ]);
            DB::table('provisioning_outbox')->where('organization_id', $fixture['org'])->where('intent_id', $id)
                ->update(['status' => 'applied', 'reason' => 'synthetic_verified_state', 'applied_at' => now()]);
            RecurringBilling::enroll($subscription, DB::table('network_intents')->where('organization_id', $fixture['org'])->where('id', $id)->first());
            DB::table('subscriptions')->where('organization_id', $fixture['org'])->where('id', $sub)
                ->update(['status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $id, 'updated_at' => now()]);
        });
    }

    private function settle(array $fixture, object $invoice): void
    {
        $this->postJson($fixture['base'].'/payments/verify', [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice->id], 'method' => 'transfer',
            'reference' => 'QA-ANCHOR-'.$invoice->id, 'amount_idr' => $invoice->amount_idr, 'confirmed' => true,
        ])->assertCreated();
        $this->assertNotNull(DB::table('invoices')->where('organization_id', $fixture['org'])->where('id', $invoice->id)->value('paid_at'));
    }

    private function account(array $fixture): object
    {
        $account = DB::table('billing_accounts')->where('organization_id', $fixture['org'])->where('subscription_id', $fixture['sub'])->first();
        $this->assertNotNull($account);

        return $account;
    }

    private function user(): User
    {
        $user = User::create(['name' => 'Synthetic anchor operator', 'phone' => '+628620004'.str_pad((string) ++$this->sequence, 4, '0', STR_PAD_LEFT),
            'password' => Hash::make('synthetic-anchor-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }
}
