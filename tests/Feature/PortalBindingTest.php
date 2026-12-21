<?php

namespace Tests\Feature;

use App\Domain\Identity\IdentitySession;
use App\Domain\Network\NocClient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class PortalBindingTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_explicit_verified_binding_is_required_and_release_revokes_access_immediately(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $service = $this->paidInstallFixture($org);
        $portal = $this->identityUser();
        DB::table('customer_accounts')->where('id', $service['customer'])->update(['phone' => $portal->phone]);
        $this->identitySignIn($portal);
        $this->getJson('/api/v1/me/portal')->assertOk()->assertJsonPath('data.accounts', []);
        $this->getJson("/api/v1/organizations/$org/customers")->assertNotFound();
        $this->identitySignIn($owner);
        $base = "/api/v1/organizations/$org/customers/{$service['customer']}/portal-bindings";
        $this->getJson($base)->assertOk()->assertJsonPath('data.total', 0);
        $input = ['request_id' => (string) Str::uuid(), 'user_id' => $portal->id, 'expected_customer_version' => 1,
            'verification_reference' => 'case-synthetic-1', 'identity_and_ownership_verified' => true];
        $this->postJson($base, [...$input, 'identity_and_ownership_verified' => false])->assertUnprocessable();
        $binding = $this->postJson($base, $input)->assertCreated()->json('data.id');
        $this->getJson($base)->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $binding)->assertJsonPath('data.data.0.released_at', null);
        $this->postJson($base, $input)->assertOk()->assertJsonPath('data.id', $binding);
        $this->postJson($base, [...$input, 'request_id' => (string) Str::uuid()])->assertConflict();
        $this->assertDatabaseMissing('organization_memberships', ['user_id' => $portal->id]);
        $this->identitySignIn($portal);
        $this->getJson('/api/v1/me/portal')->assertOk()->assertJsonPath('data.accounts.0.binding_id', $binding);
        $this->getJson("/api/v1/me/portal/$binding/services")->assertOk()->assertJsonPath('data.data.0.id', $service['sub'])
            ->assertJsonMissingPath('data.data.0.pppoe_username')->assertJsonMissingPath('data.data.0.assigned_user_id');
        $this->getJson("/api/v1/me/portal/$binding/invoices")->assertOk()->assertJsonPath('data.data.0.status', 'paid');
        $this->getJson("/api/v1/me/portal/$binding/payments")->assertOk()->assertJsonPath('data.data.0.amount_idr', 100000)
            ->assertJsonMissingPath('data.data.0.verified_by');
        $this->identitySignIn($owner);
        $this->postJson("$base/$binding/release", ['reason' => 'Verified access removal', 'confirmed' => true])->assertOk();
        $this->getJson($base)->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $binding)->assertJsonPath('data.data.0.release_reason', 'Verified access removal');
        $this->identitySignIn($portal);
        $this->getJson("/api/v1/me/portal/$binding/services")->assertNotFound();
        $this->getJson('/api/v1/me/portal')->assertOk()->assertJsonPath('data.accounts', []);
        $this->assertDatabaseHas('customer_accounts', ['id' => $service['customer']]);
    }

    public function test_self_portal_never_crosses_binding_customer_or_organization(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, , $sub] = $this->serviceFixture($org);
        [$otherCustomer, , $otherSub] = $this->serviceFixture($org);
        $portal = $this->identityUser();
        $other = $this->identityUser();
        $binding = $this->bind($org, $customer, $portal->id);
        $otherBinding = $this->bind($org, $otherCustomer, $other->id);
        $this->identitySignIn($portal);
        $this->getJson("/api/v1/me/portal/$binding/services")->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $sub);
        foreach (['services', 'invoices', 'payments'] as $path) {
            $this->getJson("/api/v1/me/portal/$otherBinding/$path")->assertNotFound();
        }
        $this->getJson("/api/v1/me/portal/$binding/services/$otherSub/usage?source=radius&from=2026-12-20T00:00:00Z&until=2026-12-20T01:00:00Z")->assertNotFound();
    }

    public function test_scoped_admin_cannot_bind_account_containing_an_out_of_scope_location(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $a = $this->areaFixture($org);
        $b = $this->areaFixture($org);
        [$customer] = $this->customerFixture($org, $a);
        $this->postJson("/api/v1/organizations/$org/customers/$customer/locations", ['label' => 'Elsewhere', 'address' => 'Synthetic other area', 'area_scope_id' => $b])->assertCreated();
        $staff = $this->identityUser();
        $portal = $this->identityUser();
        $this->memberFixture($org, $staff, ['customers.read', 'customers.bind'], ['all' => false, 'area_ids' => [$a]]);
        $this->identitySignIn($staff);
        $this->postJson("/api/v1/organizations/$org/customers/$customer/portal-bindings", ['request_id' => (string) Str::uuid(), 'user_id' => $portal->id,
            'expected_customer_version' => 1, 'verification_reference' => 'case-synthetic-2', 'identity_and_ownership_verified' => true])->assertForbidden();
        $this->assertDatabaseCount('customer_portal_bindings', 0);
    }

    public function test_portal_obeys_organization_mfa_without_becoming_a_staff_member(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer] = $this->customerFixture($org);
        $portal = $this->identityUser();
        $binding = $this->bind($org, $customer, $portal->id);
        DB::table('organizations')->where('id', $org)->update(['mfa_required' => true]);
        $this->identitySignIn($portal);
        $this->getJson('/api/v1/me/portal')->assertOk()->assertJsonPath('data.accounts', [])->assertJsonPath('data.mfa_required', true);
        $this->getJson("/api/v1/me/portal/$binding/services")->assertNotFound();
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $org, 'user_id' => $portal->id]);
    }

    public function test_payment_history_includes_proven_legacy_receipts_and_excludes_ambiguous_totals(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $owned = $this->paidInstallFixture($org);
        $foreign = $this->paidInstallFixture($org);
        DB::table('payments')->where('id', $owned['payment'])->update(['customer_id' => null]);
        $unallocated = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $unallocated, 'organization_id' => $org, 'request_id' => (string) Str::uuid(), 'method' => 'transfer',
            'reference' => 'synthetic-unallocated-'.Str::uuid(), 'amount_idr' => 75000, 'customer_id' => $owned['customer'],
            'unallocated_idr' => 75000, 'exception_reason' => 'Synthetic customer receipt awaiting allocation',
            'verified_by' => $owner->id, 'verified_at' => now(),
        ]);
        DB::table('payments')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $org, 'request_id' => (string) Str::uuid(), 'method' => 'cash',
            'reference' => 'synthetic-unlinked-'.Str::uuid(), 'amount_idr' => 20000, 'customer_id' => null,
            'verified_by' => $owner->id, 'verified_at' => now(),
        ]);
        $portal = $this->identityUser();
        $binding = $this->bind($org, $owned['customer'], $portal->id);
        $this->identitySignIn($portal);
        $url = "/api/v1/me/portal/$binding/payments";
        $rows = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.data')->json('data.data');
        $this->assertEqualsCanonicalizing([$owned['payment'], $unallocated], array_column($rows, 'id'));
        $this->assertSame(175000, array_sum(array_column($rows, 'amount_idr')));
        DB::table('payments')->where('id', $foreign['payment'])->update(['customer_id' => $owned['customer']]);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.data')->assertJsonMissing(['id' => $foreign['payment']]);
        DB::table('payment_allocations')->where('organization_id', $org)->where('invoice_id', $foreign['invoice'])
            ->update(['payment_id' => $owned['payment']]);
        $this->getJson($url)->assertOk()->assertJsonMissing(['id' => $owned['payment']]);
        DB::table('payments')->where('id', $owned['payment'])->update(['customer_id' => $owned['customer']]);
        $this->getJson($url)->assertOk()->assertJsonMissing(['id' => $owned['payment']]);
    }

    public function test_managed_pppoe_usage_uses_verified_activation_as_the_ownership_boundary(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        [$org, $binding, $sub, $intent] = $this->managedPortalFixture();
        $this->assertDatabaseMissing('observed_network_bindings', ['organization_id' => $org, 'subscription_id' => $sub]);
        DB::table('network_intents')->where('id', $intent->id)->update(['desired_state' => 'restricted', 'applied_state' => 'restricted']);
        $this->mock(NocClient::class, function (MockInterface $mock) use ($org, $intent): void {
            $mock->shouldReceive('query')->once()->withArgs(function (array $input) use ($org, $intent): bool {
                $this->assertSame($org, $input['organization_id']);
                $this->assertSame($intent->nas_id, $input['nas_id']);
                $this->assertSame($intent->pppoe_username, $input['username']);
                $this->assertSame('2026-12-20T09:30:00.000000Z', $input['ownership_start']);
                $this->assertSame($input['ownership_start'], $input['from']);
                $this->assertSame('2026-12-20T10:30:00.000000Z', $input['until']);

                return true;
            })->andReturn(['buckets' => [], 'interval_seconds' => 300]);
        });
        $url = "/api/v1/me/portal/$binding/services/$sub/usage?source=radius";
        $this->getJson($url.'&from=2026-12-20T08:00:00Z&until=2026-12-20T09:00:00Z')->assertUnprocessable();
        $this->getJson($url.'&from=2026-12-20T09:00:00Z&until=2026-12-20T10:30:00Z')->assertOk()
            ->assertJsonPath('data.ownership_start', '2026-12-20T09:30:00.000000Z')->assertJsonPath('data.buckets', [])
            ->assertJsonMissingPath('data.username')->assertJsonMissingPath('data.nas_id');
    }

    public function test_managed_usage_rechecks_network_ownership_after_the_collector_query(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        [, $binding, $sub, $intent] = $this->managedPortalFixture();
        $this->mock(NocClient::class, function (MockInterface $mock) use ($intent): void {
            $mock->shouldReceive('query')->once()->andReturnUsing(function () use ($intent): array {
                DB::table('network_intents')->where('id', $intent->id)->update(['activation_verified_at' => '2026-12-20 10:00:00+00']);

                return ['buckets' => [], 'interval_seconds' => 300];
            });
        });
        $this->getJson("/api/v1/me/portal/$binding/services/$sub/usage?source=routeros&from=2026-12-20T09:00:00Z&until=2026-12-20T10:30:00Z")
            ->assertNotFound()->assertJsonMissingPath('data.buckets');
    }

    public function test_managed_usage_rechecks_portal_binding_after_the_collector_query(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        [, $binding, $sub] = $this->managedPortalFixture();
        $this->mock(NocClient::class, function (MockInterface $mock) use ($binding): void {
            $mock->shouldReceive('query')->once()->andReturnUsing(function () use ($binding): array {
                DB::table('customer_portal_bindings')->where('id', $binding)->update(['released_at' => now(), 'released_by' => auth()->id(), 'release_reason' => 'Synthetic concurrent revocation']);

                return ['buckets' => [], 'interval_seconds' => 300];
            });
        });
        $this->getJson("/api/v1/me/portal/$binding/services/$sub/usage?source=radius&from=2026-12-20T09:00:00Z&until=2026-12-20T10:30:00Z")
            ->assertNotFound()->assertJsonMissingPath('data.buckets');
    }

    #[DataProvider('retainedRanges')]
    public function test_retained_usage_returns_only_complete_buckets_after_both_ownership_boundaries(
        int $resolution, string $from, string $verifiedAt, string $expectedFrom, string $expectedUntil
    ): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:34:00Z'));
        [$org, $binding, $sub, $intent] = $this->managedPortalFixture('2026-12-10T00:00:00Z', $verifiedAt);
        $bucket = ['bucket_utc' => $expectedFrom, 'samples' => 2, 'valid_intervals' => 1, 'repeated' => 0,
            'first' => 1, 'gap' => 0, 'reset' => 0, 'unknown' => 0, 'boundary_excluded' => 0,
            'download_bytes' => '1200', 'upload_bytes' => '200'];
        $received = null;
        $this->mock(NocClient::class, function (MockInterface $mock) use (&$received, $resolution, $bucket): void {
            $mock->shouldReceive('query')->once()->andReturnUsing(function (array $input) use (&$received, $resolution, $bucket): array {
                $received = $input;

                return ['buckets' => [$bucket], 'interval_seconds' => $resolution];
            });
        });
        $query = http_build_query(['source' => 'radius', 'from' => $from, 'until' => '2026-12-20T12:34:00Z', 'resolution_seconds' => $resolution]);
        $this->getJson("/api/v1/me/portal/$binding/services/$sub/usage?$query")->assertOk()
            ->assertJsonPath('data.interval_seconds', $resolution)->assertJsonPath('data.buckets.0.download_bytes', '1200')
            ->assertJsonPath('data.from', $expectedFrom)->assertJsonPath('data.until', $expectedUntil)
            ->assertJsonMissingPath('data.username')->assertJsonMissingPath('data.nas_id');
        $this->assertSame('rollups', $received['operation']);
        $this->assertSame($resolution, $received['resolution_seconds']);
        $this->assertSame($org, $received['organization_id']);
        $this->assertSame($intent->nas_id, $received['nas_id']);
        $this->assertSame($intent->pppoe_username, $received['username']);
        $this->assertSame(CarbonImmutable::parse($verifiedAt)->toISOString(), $received['ownership_start']);
        $this->assertSame($expectedFrom, $received['from']);
        $this->assertSame($expectedUntil, $received['until']);
    }

    public static function retainedRanges(): array
    {
        return [
            'seven days hourly' => [3600, '2026-12-13T12:34:00Z', '2026-12-15T09:17:00Z', '2026-12-15T10:00:00.000000Z', '2026-12-20T12:00:00.000000Z'],
            'thirty days daily' => [86400, '2026-11-20T12:34:00Z', '2026-12-15T09:17:00Z', '2026-12-16T00:00:00.000000Z', '2026-12-20T00:00:00.000000Z'],
            'minute fractional boundary' => [60, '2026-12-20T11:17:00.500000Z', '2026-12-20T11:17:00Z', '2026-12-20T11:18:00.000000Z', '2026-12-20T12:34:00.000000Z'],
        ];
    }

    public function test_retained_ranges_reject_unbounded_invalid_and_partial_ownership_windows_before_querying(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:34:00Z'));
        [, $binding, $sub] = $this->managedPortalFixture();
        $this->mock(NocClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('query'));
        $path = "/api/v1/me/portal/$binding/services/$sub/usage";
        $query = ['source' => 'radius', 'from' => '2026-12-01T00:00:00Z', 'until' => '2026-12-20T12:00:00Z'];
        $this->getJson($path.'?'.http_build_query($query))->assertUnprocessable();
        $this->getJson($path.'?'.http_build_query([...$query, 'resolution_seconds' => 60]))->assertUnprocessable();
        $this->getJson($path.'?'.http_build_query([...$query, 'resolution_seconds' => 300]))->assertUnprocessable();
        $this->getJson($path.'?'.http_build_query([...$query, 'from' => '2026-11-01T00:00:00Z', 'resolution_seconds' => 3600]))->assertUnprocessable();
        $this->getJson($path.'?'.http_build_query([...$query, 'until' => '2026-12-21T00:00:00Z', 'resolution_seconds' => 86400]))->assertUnprocessable();
        $this->getJson($path.'?'.http_build_query([...$query, 'from' => '2026-12-20T09:00:00Z', 'until' => '2026-12-20T09:45:00Z', 'resolution_seconds' => 3600]))->assertUnprocessable();
        $this->getJson($path.'?'.http_build_query([...$query, 'resolution_seconds' => 3600, 'username' => 'untrusted-selector']))->assertUnprocessable();
    }

    #[DataProvider('changedPortalAuthority')]
    public function test_usage_discards_data_when_account_or_session_authority_changes_during_the_read(string $change, int $status): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        [, $binding, $sub] = $this->managedPortalFixture();
        $this->mock(NocClient::class, function (MockInterface $mock) use ($change): void {
            $mock->shouldReceive('query')->once()->andReturnUsing(function () use ($change): array {
                $user = request()->user();
                match ($change) {
                    'account' => DB::table('users')->where('id', $user->id)->increment('auth_version'),
                    'phone' => DB::table('users')->where('id', $user->id)->update(['phone_verified_at' => null]),
                    'factor' => User::findOrFail($user->id)->forceFill(['mfa_secret' => 'JBSWY3DPEHPK3PXP'])->save(),
                    'session' => IdentitySession::revoke($user, request()->session()->getId()),
                };

                return ['buckets' => [], 'interval_seconds' => 300];
            });
        });
        $this->getJson("/api/v1/me/portal/$binding/services/$sub/usage?source=radius&from=2026-12-20T09:00:00Z&until=2026-12-20T10:30:00Z")
            ->assertStatus($status)->assertJsonMissingPath('data.buckets');
    }

    public static function changedPortalAuthority(): array
    {
        return ['account reset' => ['account', 401], 'phone unverified' => ['phone', 403],
            'factor changed' => ['factor', 401], 'single session revoked' => ['session', 401]];
    }

    public function test_retained_usage_rechecks_verified_portal_ownership_after_the_read(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        [, $binding, $sub] = $this->managedPortalFixture('2026-12-10T00:00:00Z', '2026-12-11T00:00:00Z');
        $this->mock(NocClient::class, function (MockInterface $mock) use ($binding): void {
            $mock->shouldReceive('query')->once()->andReturnUsing(function () use ($binding): array {
                DB::table('customer_portal_bindings')->where('id', $binding)->update(['verified_at' => '2026-12-20 11:00:00+00']);

                return ['buckets' => [], 'interval_seconds' => 3600];
            });
        });
        $this->getJson("/api/v1/me/portal/$binding/services/$sub/usage?source=radius&from=2026-12-13T00:00:00Z&until=2026-12-20T12:00:00Z&resolution_seconds=3600")
            ->assertNotFound()->assertJsonMissingPath('data.buckets');
    }

    public function test_confirmed_observed_binding_keeps_its_own_history_boundary_when_an_intent_also_exists(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        [$org, $binding, $sub, $intent] = $this->managedPortalFixture();
        DB::table('observed_network_bindings')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $org, 'subscription_id' => $sub, 'nas_id' => $intent->nas_id,
            'pppoe_username' => 'synthetic-observed-portal', 'serial' => 'SYNTHETIC-PORTAL', 'acs_device_id' => 'synthetic-portal',
            'observed_ip' => '192.0.2.20', 'note' => 'Synthetic observed identity', 'bound_by' => auth()->id(),
            'observed_at' => '2026-12-20 10:55:00+00', 'created_at' => '2026-12-20 11:00:00+00', 'updated_at' => now(),
        ]);
        $this->mock(NocClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('query')->once()->withArgs(function (array $input): bool {
                $this->assertSame('synthetic-observed-portal', $input['username']);
                $this->assertSame('2026-12-20T11:00:00.000000Z', $input['ownership_start']);
                $this->assertSame($input['ownership_start'], $input['from']);

                return true;
            })->andReturn(['buckets' => [], 'interval_seconds' => 300]);
        });
        $this->getJson("/api/v1/me/portal/$binding/services/$sub/usage?source=routeros&from=2026-12-20T09:00:00Z&until=2026-12-20T11:30:00Z")
            ->assertOk()->assertJsonPath('data.ownership_start', '2026-12-20T11:00:00.000000Z');
    }

    public function test_unverified_inactive_released_or_circuit_intents_do_not_imply_ppp_usage_ownership(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        [, $binding, $sub, $intent] = $this->managedPortalFixture();
        $this->mock(NocClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('query'));
        $url = "/api/v1/me/portal/$binding/services/$sub/usage?source=radius&from=2026-12-20T09:00:00Z&until=2026-12-20T10:30:00Z";
        DB::table('network_intents')->where('id', $intent->id)->update(['activation_verified_at' => null]);
        $this->getJson($url)->assertNotFound();
        DB::table('network_intents')->where('id', $intent->id)->update(['activation_verified_at' => '2026-12-20 09:30:00+00']);
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'terminating']);
        $this->getJson($url)->assertNotFound();
        DB::table('subscriptions')->where('id', $sub)->update(['status' => 'active']);
        foreach (['ipoe_fixed', 'static_fixed'] as $mode) {
            DB::table('network_intents')->where('id', $intent->id)->update([
                'access_mode' => $mode, 'pppoe_username' => null, 'mac_address' => '02:00:00:00:00:01', 'circuit_id' => 'synthetic-circuit',
            ]);
            $this->getJson($url)->assertNotFound();
        }
        DB::table('network_intents')->where('id', $intent->id)->update([
            'access_mode' => 'pppoe_fixed', 'pppoe_username' => $intent->pppoe_username, 'mac_address' => null, 'circuit_id' => null,
            'desired_state' => 'disabled', 'applied_state' => 'disabled', 'released_at' => now(), 'release_reference' => (string) Str::uuid(),
        ]);
        $this->getJson($url)->assertNotFound();
    }

    private function managedPortalFixture(string $activationAt = '2026-12-20T09:30:00Z', string $verifiedAt = '2026-12-20T09:00:00Z'): array
    {
        $clock = CarbonImmutable::now();
        $this->travelTo(CarbonImmutable::parse($activationAt)->min(CarbonImmutable::parse($verifiedAt))->subMinute());
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $service = $this->paidInstallFixture($org);
        $base = "/api/v1/organizations/$org";
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic portal'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic portal', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic portal', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", ['nas_id' => $nas, 'product_id' => $service['product'], 'product_revision' => 1,
            'local_profile' => 'synthetic-portal', 'radius_group' => 'synthetic-portal'])->assertCreated()->json('data.id');
        $id = $this->postJson("$base/subscriptions/{$service['sub']}/network-intent", ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => '192.0.2.10', 'pppoe_username' => 'synthetic-portal'])->assertCreated()->json('data.id');
        DB::table('network_intents')->where('id', $id)->update(['activation_verified_at' => $activationAt,
            'desired_state' => 'enabled', 'applied_version' => 1, 'applied_state' => 'enabled', 'applied_at' => $activationAt]);
        DB::table('subscriptions')->where('id', $service['sub'])->update(['status' => 'active', 'activated_at' => $activationAt, 'activation_intent_id' => $id]);
        $this->travelTo(CarbonImmutable::parse($verifiedAt));
        $portal = $this->identityUser();
        $binding = $this->bind($org, $service['customer'], $portal->id);
        $this->identitySignIn($portal);
        $this->travelTo($clock);

        return [$org, $binding, $service['sub'], DB::table('network_intents')->where('id', $id)->first()];
    }

    private function bind(int $org, string $customer, string $user): string
    {
        return $this->postJson("/api/v1/organizations/$org/customers/$customer/portal-bindings", [
            'request_id' => (string) Str::uuid(), 'user_id' => $user, 'expected_customer_version' => 1,
            'verification_reference' => 'case-'.Str::uuid(), 'identity_and_ownership_verified' => true,
        ])->assertCreated()->json('data.id');
    }
}
