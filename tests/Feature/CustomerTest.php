<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CustomerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_account_locations_search_and_contact_are_independent_of_login(): void
    {
        $owner = $this->user('+6286200000101');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org/customers";
        $payload = ['name' => 'Synthetic business', 'segment' => 'business', 'phone' => '086200000101', 'email' => 'qa@example.test'];
        $customer = $this->postJson($base, [...$payload, 'user_id' => $owner->id, 'organization_id' => 999])
            ->assertCreated()->assertJsonPath('data.organization_id', $org)
            ->assertJsonPath('data.phone', $owner->phone)->assertJsonMissingPath('data.user_id')->json('data.id');
        $residential = $this->postJson($base, ['name' => 'Synthetic residential', 'segment' => 'residential', 'phone' => null, 'email' => null])
            ->assertCreated()->json('data.id');
        $this->getJson($base.'?q=BUSINESS&segment=business')->assertOk()
            ->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $customer);
        $this->getJson($base.'?segment=residential')->assertOk()
            ->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $residential);
        $this->getJson($base.'?q=086200000101')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson($base.'?q=%25')->assertOk()->assertJsonCount(0, 'data.data');

        $one = $this->postJson("$base/$customer/locations", ['label' => 'Office', 'address' => 'Synthetic address one'])
            ->assertCreated()->assertJsonPath('data.customer_id', $customer)->json('data.id');
        $two = $this->postJson("$base/$customer/locations", ['label' => 'Branch', 'address' => 'Synthetic address two'])
            ->assertCreated()->json('data.id');
        $this->assertNotSame($one, $two);
        $this->getJson("$base/$customer/locations")->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson("$base/$residential/locations")->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson("/api/v1/me")->assertOk()->assertJsonPath('data.id', $owner->id);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'customer.created', 'subject_id' => $customer]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'location.created', 'subject_id' => $one]);
    }

    public function test_updates_require_current_version_and_preserve_parent(): void
    {
        $owner = $this->user('+6286200000102');
        $org = $this->organization($owner);
        $this->signIn($owner);
        $base = "/api/v1/organizations/$org/customers";
        $payload = ['name' => 'Original', 'segment' => 'residential', 'phone' => null, 'email' => null];
        $customer = $this->postJson($base, $payload)->assertCreated()->json('data.id');
        $other = $this->postJson($base, [...$payload, 'name' => 'Other'])->assertCreated()->json('data.id');
        $this->patchJson("$base/$customer", $payload)->assertUnprocessable();
        $this->patchJson("$base/$customer", [...$payload, 'name' => 'Changed', 'expected_version' => 1])
            ->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson("$base/$customer", [...$payload, 'expected_version' => 1])->assertConflict();
        $this->getJson("$base/$customer")->assertOk()->assertJsonPath('data.name', 'Changed');

        $location = $this->postJson("$base/$customer/locations", ['label' => 'Site', 'address' => 'Original address'])
            ->assertCreated()->json('data.id');
        $input = ['label' => 'Changed site', 'address' => 'New address', 'expected_version' => 1, 'customer_id' => $other];
        $this->patchJson("$base/$other/locations/$location", $input)->assertNotFound();
        $this->patchJson("$base/$customer/locations/$location", $input)->assertOk()
            ->assertJsonPath('data.customer_id', $customer)->assertJsonPath('data.version', 2);
        $this->patchJson("$base/$customer/locations/$location", $input)->assertConflict();
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'location.updated', 'subject_id' => $location]);
        $this->deleteJson("$base/$customer")->assertStatus(405);
    }

    public function test_customer_roles_and_organization_scope_are_enforced(): void
    {
        $owner = $this->user('+6286200000103');
        $otherOwner = $this->user('+6286200000104');
        $reader = $this->user('+6286200000105');
        $manager = $this->user('+6286200000106');
        $a = $this->organization($owner);
        $b = $this->organization($otherOwner);
        $this->signIn($otherOwner);
        $payload = ['name' => 'Private synthetic record', 'segment' => 'business', 'phone' => null, 'email' => null];
        $foreign = $this->postJson("/api/v1/organizations/$b/customers", $payload)->assertCreated()->json('data.id');
        $this->signIn($owner);
        $base = "/api/v1/organizations/$a";
        $own = $this->postJson("$base/customers", $payload)->assertCreated()->json('data.id');
        $this->getJson("$base/customers/$foreign")->assertNotFound();
        $this->postJson("$base/customers/$foreign/locations", ['label' => 'Cross', 'address' => 'Denied'])->assertNotFound();
        $role = $this->postJson("$base/roles", ['name' => 'Read customers', 'permissions' => ['customers.read']])->assertCreated()->json('data.id');
        $role2 = $this->postJson("$base/roles", ['name' => 'Manage customers', 'permissions' => ['customers.read', 'customers.manage']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $reader->id, 'role_ids' => [$role]])->assertCreated();
        $this->postJson("$base/members", ['user_id' => $manager->id, 'role_ids' => [$role2]])->assertCreated();
        $this->signIn($reader);
        $this->getJson("$base/customers")->assertOk()->assertJsonCount(1, 'data.data');
        $this->postJson("$base/customers", $payload)->assertForbidden();
        $this->patchJson("$base/customers/$own", [...$payload, 'expected_version' => 1])->assertForbidden();
        $this->getJson("/api/v1/organizations/$b/customers")->assertNotFound();
        $this->signIn($manager);
        $this->postJson("$base/customers", [...$payload, 'segment' => 'unknown'])->assertUnprocessable();
        $this->postJson("$base/customers", [...$payload, 'phone' => 'invalid'])->assertUnprocessable();
        $this->postJson("$base/customers", $payload)->assertCreated();
        $this->getJson("$base/audit-events")->assertForbidden();
        $this->assertDatabaseCount('customer_accounts', 3);
    }

    public function test_location_database_constraint_rejects_wrong_organization(): void
    {
        $owner = $this->user('+6286200000107');
        $other = $this->user('+6286200000108');
        $a = $this->organization($owner);
        $b = $this->organization($other);
        $this->signIn($owner);
        $id = $this->postJson("/api/v1/organizations/$a/customers", [
            'name' => 'Synthetic', 'segment' => 'business', 'phone' => null, 'email' => null,
        ])->assertCreated()->json('data.id');

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('service_locations')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $b, 'customer_id' => $id,
            'label' => 'Invalid', 'address' => 'Invalid',
        ]));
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
