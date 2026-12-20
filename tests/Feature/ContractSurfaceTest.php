<?php

namespace Tests\Feature;

use App\Domain\Identity\OrganizationAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ContractSurfaceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        config([
            'network.enabled' => false, 'network.discovery_enabled' => false, 'cpe.enabled' => false,
            'tripay.enabled' => false, 'tripay.sandbox' => true, 'tripay.channels' => ['BRIVA'],
        ]);
    }

    public function test_roles_list_returns_scoped_role_and_current_grantable_permissions(): void
    {
        $fixture = $this->fixture();
        $foreign = $this->fixture();
        [$reader, $role] = $this->member($fixture['organization'], ['roles.read']);
        $this->member($foreign['organization'], ['roles.read']);
        $this->signIn($reader);

        $this->getJson($fixture['base'].'/roles')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.per_page', 50)
            ->assertJsonPath('data.data.0.id', $role)->assertJsonPath('data.data.0.name', 'Synthetic surface reader')
            ->assertJsonPath('data.data.0.permissions', ['roles.read'])
            ->assertJsonPath('meta.grantable_permissions', OrganizationAccess::PERMISSIONS);
        $this->getJson($foreign['base'].'/roles')->assertNotFound();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => '[]']);
        $this->getJson($fixture['base'].'/roles')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_hold_list_requires_both_read_permissions_and_exact_subscription_scope(): void
    {
        $fixture = $this->fixture();
        $foreign = $this->fixture($fixture['owner']);
        $path = $fixture['base'].'/subscriptions/'.$fixture['subscription'].'/holds';
        $this->signIn($fixture['owner']);
        // A pending service with no requested holds is a valid, empty history.
        $this->getJson($path)->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.per_page', 50)->assertJsonCount(0, 'data.data');
        $this->getJson($foreign['base'].'/subscriptions/'.$fixture['subscription'].'/holds')->assertNotFound();
        [$reader, $role] = $this->member($fixture['organization'], ['billing.read']);
        $this->signIn($reader);
        $this->getJson($path)->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update([
            'permissions' => json_encode(['billing.read', 'subscriptions.read'], JSON_THROW_ON_ERROR),
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.total', 0);
        $this->assertDatabaseCount('service_holds', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
        Http::assertNothingSent();
    }

    public function test_tripay_list_is_scoped_read_only_and_reports_disabled_provider(): void
    {
        $fixture = $this->fixture();
        $foreign = $this->fixture();
        [$reader, $role] = $this->member($fixture['organization'], ['payments.read']);
        $this->signIn($reader);
        $path = $fixture['base'].'/payments/tripay';

        $this->getJson($path)->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.per_page', 50)->assertJsonCount(0, 'data.data')
            ->assertJsonPath('meta.enabled', false)->assertJsonPath('meta.sandbox', true)
            ->assertJsonPath('meta.channels', ['BRIVA']);
        $this->getJson($foreign['base'].'/payments/tripay')->assertNotFound();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => '["billing.read"]']);
        $this->getJson($path)->assertForbidden();
        $this->assertDatabaseCount('tripay_checkouts', 0);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_discount_close_is_scoped_authorized_and_idempotent_without_ledger_changes(): void
    {
        $fixture = $this->fixture();
        $foreign = $this->fixture($fixture['owner']);
        $this->signIn($fixture['owner']);
        $base = $fixture['base'].'/subscriptions/'.$fixture['subscription'].'/discounts';
        $discount = $this->postJson($base, [
            'request_id' => (string) Str::uuid(), 'kind' => 'nominal', 'value' => 10000,
            'starts_on' => now('Asia/Jakarta')->toDateString(), 'cycle_limit' => null,
            'reason' => 'Synthetic contract surface grant',
        ])->assertCreated()->assertJsonPath('data.closed_at', null)->json('data.id');
        $input = ['reason' => 'Synthetic contract surface closure'];
        $path = $base.'/'.$discount.'/close';
        $this->postJson($foreign['base'].'/subscriptions/'.$fixture['subscription'].'/discounts/'.$discount.'/close', $input)->assertNotFound();
        [$reader] = $this->member($fixture['organization'], ['billing.read', 'subscriptions.read']);
        $this->signIn($reader);
        $this->postJson($path, $input)->assertForbidden();
        $this->assertDatabaseHas('billing_discounts', ['id' => $discount, 'closed_at' => null]);
        $this->signIn($fixture['owner']);
        $closed = $this->postJson($path, $input)->assertOk()
            ->assertJsonPath('data.id', $discount)->assertJsonPath('data.subscription_id', $fixture['subscription'])
            ->assertJsonPath('data.closed_by', $fixture['owner']->id)->assertJsonPath('data.close_reason', $input['reason'])
            ->assertJsonPath('data.cycles_used', 0)->json('data');
        $this->assertNotNull($closed['closed_at']);
        $this->assertSame($closed, $this->postJson($path, $input)->assertOk()->json('data'));
        $this->postJson($path, ['reason' => 'Conflicting synthetic closure'])->assertConflict();
        $this->assertSame(1, DB::table('audit_events')->where('organization_id', $fixture['organization'])
            ->where('event', 'billing.discount_closed')->where('subject_id', $discount)->count());
        foreach (['invoices', 'payments', 'payment_allocations', 'billing_cycles', 'provisioning_outbox'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }

    private function fixture(?User $owner = null): array
    {
        $owner ??= $this->user();
        $organization = DB::table('organizations')->insertGetId([
            'name' => 'Synthetic contract surface', 'slug' => 'surface-'.Str::uuid(),
        ]);
        DB::table('organization_memberships')->insert(['organization_id' => $organization, 'user_id' => $owner->id, 'is_owner' => true]);
        [$customer, $location, $product, $subscription] = array_map(fn () => (string) Str::uuid(), range(1, 4));
        DB::table('customer_accounts')->insert([
            'id' => $customer, 'organization_id' => $organization, 'name' => 'Synthetic surface customer',
            'segment' => 'residential', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('service_locations')->insert([
            'id' => $location, 'organization_id' => $organization, 'customer_id' => $customer,
            'label' => 'Synthetic surface site', 'address' => 'Synthetic address',
            'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->insert([
            'id' => $product, 'organization_id' => $organization, 'code' => 'surface-'.substr($product, 0, 8),
            'current_revision' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_revisions')->insert([
            'organization_id' => $organization, 'product_id' => $product, 'revision' => 1,
            'name' => 'Synthetic surface service', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true, 'created_at' => now(),
        ]);
        DB::table('subscriptions')->insert([
            'id' => $subscription, 'organization_id' => $organization, 'customer_id' => $customer,
            'location_id' => $location, 'product_id' => $product, 'product_revision' => 1,
            'request_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['owner' => $owner, 'organization' => $organization, 'subscription' => $subscription, 'base' => '/api/v1/organizations/'.$organization];
    }

    private function member(int $organization, array $permissions): array
    {
        $user = $this->user();
        $membership = DB::table('organization_memberships')->insertGetId([
            'organization_id' => $organization, 'user_id' => $user->id, 'is_owner' => false,
        ]);
        $role = DB::table('organization_roles')->insertGetId([
            'organization_id' => $organization, 'name' => 'Synthetic surface reader',
            'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('membership_roles')->insert(['organization_id' => $organization, 'membership_id' => $membership, 'role_id' => $role]);

        return [$user, $role];
    }

    private function user(): User
    {
        $user = User::create([
            'name' => 'Synthetic contract surface identity', 'phone' => '+62863'.random_int(10000000, 99999999),
            'password' => Hash::make('synthetic-surface-password'),
        ]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }
}
