<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class IdentityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_registration_creates_unbound_user_with_normalized_phone_and_hashed_password(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Synthetic User',
            'phone' => '081234567890',
            'password' => 'test-password-long',
            'password_confirmation' => 'test-password-long',
            'is_owner' => true,
            'organization_id' => 1,
        ])->assertCreated()->assertJsonPath('data.phone', '+6281234567890')
            ->assertJsonPath('data.organizations', [])->assertJsonMissingPath('data.password');

        $id = $response->json('data.id');
        $this->assertTrue(Hash::check('test-password-long', User::findOrFail($id)->password));
        $this->assertDatabaseMissing('organization_memberships', ['user_id' => $id]);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $id, 'event' => 'identity.registered']);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertGuest();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_phone_required_password_validation_and_duplicate_normalization(): void
    {
        $payload = ['name' => 'Synthetic User', 'password' => 'test-password-long', 'password_confirmation' => 'test-password-long'];
        $this->postJson('/api/v1/auth/register', $payload)->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['phone']]]);
        $this->postJson('/api/v1/auth/register', [...$payload, 'phone' => 'not-a-number'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/register', [...$payload, 'phone' => '081111111111', 'password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable();
        $this->user('+6281111111111');
        $this->postJson('/api/v1/auth/register', [...$payload, 'phone' => '081111111111'])->assertConflict();
        $this->assertGuest();
    }

    public function test_login_is_generic_and_session_is_authenticated(): void
    {
        $user = $this->user('+6282222222222');
        $wrong = $this->postJson('/api/v1/auth/login', ['phone' => '082222222222', 'password' => 'wrong'])->assertUnprocessable();
        $unknown = $this->postJson('/api/v1/auth/login', ['phone' => '083333333333', 'password' => 'wrong'])->assertUnprocessable();
        $this->assertSame($wrong->json(), $unknown->json());
        $this->postJson('/api/v1/auth/login', ['phone' => '082222222222', 'password' => 'test-password-long'])->assertOk()->assertJsonPath('data.id', $user->id);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $user->id, 'event' => 'identity.logged_in']);
    }

    public function test_owner_can_create_custom_roles_and_multi_role_membership_without_cross_org_access(): void
    {
        $owner = $this->user('+6284444444444');
        $otherOwner = $this->user('+6285555555555');
        $member = $this->user('+6286666666666');
        [$a, $ownerMembership] = $this->organization($owner);
        [$b] = $this->organization($otherOwner);
        $this->signedIn($otherOwner);
        $foreignRole = $this->postJson("/api/v1/organizations/$b/roles", ['name' => 'Foreign', 'permissions' => ['audit.read']])->assertCreated()->json('data.id');
        $this->signedIn($owner);
        $this->getJson("/api/v1/organizations/$b")->assertNotFound();
        $this->postJson("/api/v1/organizations/$a/roles", ['name' => 'Escalation', 'permissions' => ['owner']])->assertUnprocessable();
        $role1 = $this->postJson("/api/v1/organizations/$a/roles", ['name' => 'Reader', 'permissions' => ['organization.read']])->assertCreated()->json('data.id');
        $role2 = $this->postJson("/api/v1/organizations/$a/roles", ['name' => 'Auditor', 'permissions' => ['audit.read']])->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/organizations/$a/roles/$foreignRole", ['name' => 'Foreign edit', 'permissions' => []])->assertNotFound();
        $this->postJson("/api/v1/organizations/$a/members", ['user_id' => $member->id, 'role_ids' => [$foreignRole]])->assertUnprocessable();
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $a, 'user_id' => $member->id]);
        $id = $this->postJson("/api/v1/organizations/$a/members", ['user_id' => $member->id, 'role_ids' => [$role1, $role2], 'is_owner' => true])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('organization_memberships', ['id' => $id, 'is_owner' => false]);
        $this->putJson("/api/v1/organizations/$a/members/$ownerMembership/roles", ['role_ids' => []])->assertConflict();
        $this->deleteJson("/api/v1/organizations/$a/members/$ownerMembership")->assertConflict();

        $this->signedIn($member);
        $this->getJson("/api/v1/organizations/$a")->assertOk();
        $this->getJson("/api/v1/organizations/$a/audit-events")->assertOk();
        $this->getJson("/api/v1/organizations/$a/members")->assertForbidden();
        $this->getJson("/api/v1/organizations/$b")->assertNotFound();
        $this->postJson("/api/v1/organizations/$a/roles", ['name' => 'Self escalation', 'permissions' => []])->assertForbidden();

        $this->signedIn($owner);
        $this->putJson("/api/v1/organizations/$a/members/$id/roles", ['role_ids' => [$role1]])->assertOk();
        $this->assertDatabaseHas('audit_events', ['organization_id' => $a, 'event' => 'membership.roles_updated', 'actor_id' => $owner->id]);
        $this->signedIn($member);
        $this->getJson("/api/v1/organizations/$a/audit-events")->assertForbidden();

        $this->signedIn($owner);
        $this->deleteJson("/api/v1/organizations/$a/roles/$role1")->assertOk();
        $this->signedIn($member);
        $this->getJson("/api/v1/organizations/$a")->assertForbidden();
        $this->signedIn($owner);
        $this->deleteJson("/api/v1/organizations/$a/members/$id")->assertOk();
        $this->signedIn($member);
        $this->getJson("/api/v1/organizations/$a")->assertNotFound();
    }

    public function test_database_rejects_cross_organization_membership_role(): void
    {
        $aUser = $this->user('+6287777777777');
        $bUser = $this->user('+6288888888888');
        [$a, $membership] = $this->organization($aUser);
        [$b] = $this->organization($bUser);
        $this->signedIn($bUser);
        $role = $this->postJson("/api/v1/organizations/$b/roles", ['name' => 'Foreign', 'permissions' => []])->assertCreated()->json('data.id');

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('membership_roles')->insert(['organization_id' => $a, 'membership_id' => $membership, 'role_id' => $role]));
    }

    public function test_session_revocation_is_self_scoped(): void
    {
        $user = $this->user('+6289999999999');
        $other = $this->user('+6281212121212');
        config(['session.driver' => 'database']);
        $this->signedIn($user);
        foreach (['owned-session' => $user->id, 'foreign-session' => $other->id] as $id => $userId) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => now()->timestamp]);
        }
        $this->getJson('/api/v1/me/sessions')->assertOk()
            ->assertJsonFragment(['id' => hash('sha256', 'owned-session')])
            ->assertJsonMissing(['id' => 'owned-session'])
            ->assertJsonMissing(['id' => hash('sha256', 'foreign-session')]);
        $this->deleteJson('/api/v1/me/sessions/owned-session')->assertNotFound();
        $this->deleteJson('/api/v1/me/sessions/'.hash('sha256', 'foreign-session'))->assertNotFound();
        $this->deleteJson('/api/v1/me/sessions/'.hash('sha256', 'owned-session'))->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 'owned-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'foreign-session']);
    }

    public function test_owner_bootstrap_is_console_only_and_cannot_be_repeated(): void
    {
        $this->artisan('madn:bootstrap-owner')
            ->expectsQuestion('Organization name', 'Synthetic ISP')
            ->expectsQuestion('Organization slug', 'synthetic-isp')
            ->expectsQuestion('Owner name', 'Synthetic Owner')
            ->expectsQuestion('Owner phone', '081313131313')
            ->expectsQuestion('Owner password (at least 12 characters)', 'test-password-long')
            ->expectsQuestion('Confirm password', 'test-password-long')
            ->expectsConfirmation('Verified the owner identity and phone possession out of band?', 'yes')
            ->assertSuccessful();
        $user = User::where('phone', '+6281313131313')->firstOrFail();
        $this->assertDatabaseHas('organization_memberships', ['user_id' => $user->id, 'is_owner' => true]);
        $this->artisan('madn:bootstrap-owner')->assertFailed();
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['phone' => '081414141414', 'password' => 'wrong'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['phone' => '+6281414141414', 'password' => 'wrong'])->assertTooManyRequests();
    }

    public function test_member_list_contains_only_its_organization_assignments_and_preserves_roles(): void
    {
        $owner = $this->user('+6286000000101');
        $otherOwner = $this->user('+6286000000102');
        $member = $this->user('+6286000000103');
        [$a] = $this->organization($owner);
        [$b] = $this->organization($otherOwner);

        $this->signedIn($otherOwner);
        $foreign = $this->postJson("/api/v1/organizations/$b/roles", ['name' => 'Other role', 'permissions' => ['audit.read']])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/organizations/$b/members", ['user_id' => $member->id, 'role_ids' => [$foreign]])->assertCreated();

        $this->signedIn($owner);
        $reader = $this->postJson("/api/v1/organizations/$a/roles", ['name' => 'Reader', 'permissions' => ['members.read']])->assertCreated()->json('data.id');
        $auditor = $this->postJson("/api/v1/organizations/$a/roles", ['name' => 'Auditor', 'permissions' => ['audit.read']])->assertCreated()->json('data.id');
        $id = $this->postJson("/api/v1/organizations/$a/members", ['user_id' => $member->id, 'role_ids' => [$reader, $auditor]])->assertCreated()->json('data.id');
        $rows = $this->getJson("/api/v1/organizations/$a/members")->assertOk()->json('data.data');
        $selected = collect($rows)->firstWhere('id', $id);
        $this->assertSame([['id' => $auditor, 'name' => 'Auditor'], ['id' => $reader, 'name' => 'Reader']], $selected['roles']);
        $this->assertNotContains($foreign, array_column($selected['roles'], 'id'));
        $this->assertCount(2, $rows);
        $this->deleteJson("/api/v1/organizations/$a/roles/$auditor")->assertOk();

        $this->signedIn($member);
        $rows = $this->getJson("/api/v1/organizations/$a/members")->assertOk()->json('data.data');
        $this->assertSame([['id' => $reader, 'name' => 'Reader']], collect($rows)->firstWhere('id', $id)['roles']);
        $this->putJson("/api/v1/organizations/$a/members/$id/roles", ['role_ids' => [$reader, $foreign]])->assertForbidden();
        $this->getJson("/api/v1/organizations/$a/audit-events")->assertForbidden();
    }

    private function signedIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }

    private function user(string $phone): User
    {
        $user = User::create(['name' => 'Synthetic User', 'phone' => $phone, 'password' => Hash::make('test-password-long')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function organization(User $owner): array
    {
        $id = DB::table('organizations')->insertGetId(['name' => 'Synthetic ISP', 'slug' => 'test-'.bin2hex(random_bytes(8))]);
        $membership = DB::table('organization_memberships')->insertGetId(['organization_id' => $id, 'user_id' => $owner->id, 'is_owner' => true]);

        return [$id, $membership];
    }
}
