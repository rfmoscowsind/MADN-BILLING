<?php

namespace Tests\Feature;

use App\Domain\Identity\MembershipScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class IdentityDelegationTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_scope_filters_locations_services_and_denies_unknown_aggregate_routes(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $a = $this->areaFixture($org);
        $b = $this->areaFixture($org);
        [$customerA, $locationA, $subA] = $this->serviceFixture($org, $a);
        [$customerB, $locationB, $subB] = $this->serviceFixture($org, $b);
        $member = $this->identityUser();
        $this->memberFixture($org, $member, ['organization.read', 'customers.read', 'subscriptions.read', 'orders.read', 'billing.read', 'payments.read'], ['all' => false, 'area_ids' => [$a]]);
        $this->identitySignIn($member);
        $base = "/api/v1/organizations/$org";
        $this->getJson("$base/customers")->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $customerA);
        $this->getJson("$base/customers/$customerB")->assertNotFound();
        $this->getJson("$base/customers/$customerB/locations")->assertNotFound();
        $this->getJson("$base/customers/$customerA/locations/$locationA/subscriptions")->assertOk()->assertJsonPath('data.data.0.id', $subA);
        $this->getJson("$base/subscriptions/$subB/installation-order")->assertNotFound();
        $this->getJson("$base/audit-events")->assertForbidden();
        $this->getJson("$base/access-scopes")->assertOk()->assertJsonCount(1, 'data.data');
        $this->assertDatabaseHas('subscriptions', ['id' => $subB, 'location_id' => $locationB]);
    }

    public function test_area_pop_and_assignment_restrictions_are_conjunctive(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $area = $this->areaFixture($org);
        $pop = $this->areaFixture($org, 'pop');
        [$customer, $location, $sub] = $this->serviceFixture($org, $area);
        $member = $this->identityUser();
        [$membership, $role] = $this->memberFixture($org, $member, ['customers.read', 'subscriptions.read', 'orders.read']);
        DB::table('service_locations')->where('id', $location)->update(['pop_scope_id' => $pop]);
        DB::table('subscriptions')->where('id', $sub)->update(['assigned_user_id' => $member->id]);
        $this->putJson("/api/v1/organizations/$org/members/$membership/roles", ['role_ids' => [$role], 'access_scope' => ['all' => false, 'area_ids' => [$area], 'pop_ids' => [$pop], 'assignee_ids' => [$member->id]]])->assertOk();
        $this->identitySignIn($member);
        $this->getJson("/api/v1/organizations/$org/customers")->assertOk()->assertJsonCount(1, 'data.data');
        DB::table('subscriptions')->where('id', $sub)->update(['assigned_user_id' => $owner->id]);
        $this->getJson("/api/v1/organizations/$org/customers")->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson("/api/v1/organizations/$org/subscriptions/$sub/installation-order")->assertNotFound();
    }

    public function test_delegated_admin_cannot_grant_permissions_or_scopes_above_their_own(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $area = $this->areaFixture($org);
        $otherArea = $this->areaFixture($org);
        $delegate = $this->identityUser();
        [$delegateMembership, $delegateRole] = $this->memberFixture($org, $delegate,
            ['roles.read', 'roles.manage', 'members.read', 'members.manage', 'customers.read', 'customers.manage'], ['all' => false, 'area_ids' => [$area]]);
        $staff = $this->identityUser();
        $this->identitySignIn($delegate);
        $base = "/api/v1/organizations/$org";
        $this->postJson("$base/roles", ['name' => 'Cannot grant finance', 'permissions' => ['payments.refund']])->assertForbidden();
        $reader = $this->postJson("$base/roles", ['name' => 'Delegated reader', 'permissions' => ['customers.read']])->assertCreated()->json('data.id');
        $this->postJson("$base/members", ['user_id' => $staff->id, 'role_ids' => [$reader], 'access_scope' => ['all' => true]])->assertForbidden();
        $this->postJson("$base/members", ['user_id' => $staff->id, 'role_ids' => [$reader], 'access_scope' => ['all' => false, 'area_ids' => [$otherArea]]])->assertForbidden();
        $member = $this->postJson("$base/members", ['user_id' => $staff->id, 'role_ids' => [$reader]])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('organization_memberships', ['id' => $member, 'is_owner' => false]);
        $this->putJson("$base/members/$delegateMembership/roles", ['role_ids' => [$reader], 'expected_version' => 1])->assertForbidden();
        $this->patchJson("$base/roles/$delegateRole", ['name' => 'Cannot change own authority', 'permissions' => [], 'expected_version' => 1])->assertForbidden();
        $this->putJson("$base/members/$member/roles", ['role_ids' => [$reader]])->assertUnprocessable();
        $this->putJson("$base/members/$member/roles", ['role_ids' => [$reader], 'expected_version' => 1])->assertOk();
        $this->putJson("$base/members/$member/roles", ['role_ids' => [$reader], 'expected_version' => 1])->assertConflict();
        $this->getJson("$base/members")->assertOk()->assertJsonCount(2, 'data.data');
    }

    public function test_role_used_outside_delegated_scope_cannot_be_edited_or_deleted(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $area = $this->areaFixture($org);
        $delegate = $this->identityUser();
        $this->memberFixture($org, $delegate, ['roles.read', 'roles.manage', 'customers.read'], ['all' => false, 'area_ids' => [$area]]);
        [, $sharedRole] = $this->memberFixture($org, $this->identityUser(), ['customers.read']);
        $this->identitySignIn($delegate);
        $this->patchJson("/api/v1/organizations/$org/roles/$sharedRole", ['name' => 'Escaped scope', 'permissions' => [], 'expected_version' => 1])->assertForbidden();
        $this->deleteJson("/api/v1/organizations/$org/roles/$sharedRole")->assertForbidden();
        $this->assertDatabaseHas('organization_roles', ['id' => $sharedRole, 'version' => 1]);
    }

    public function test_create_permission_does_not_allow_edit_and_scoped_creation_requires_owned_location(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $area = $this->areaFixture($org);
        $clerk = $this->identityUser();
        $this->memberFixture($org, $clerk, ['customers.read', 'customers.create'], ['all' => false, 'area_ids' => [$area]]);
        $this->identitySignIn($clerk);
        $base = "/api/v1/organizations/$org/customers";
        $data = ['name' => 'Scoped synthetic', 'segment' => 'residential', 'phone' => null, 'email' => null];
        $this->postJson($base, $data)->assertUnprocessable();
        $customer = $this->postJson($base, [...$data, 'initial_location' => ['label' => 'In area', 'address' => 'Synthetic', 'area_scope_id' => $area]])
            ->assertCreated()->json('data.id');
        $this->patchJson("$base/$customer", [...$data, 'expected_version' => 1])->assertForbidden();
        $this->getJson($base)->assertOk()->assertJsonCount(1, 'data.data');
    }

    public function test_scope_selector_is_available_to_customer_clerk_and_filters_dimensions(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $area = $this->areaFixture($org);
        $this->areaFixture($org);
        $pop = $this->areaFixture($org, 'pop');
        $clerk = $this->identityUser();
        $this->memberFixture($org, $clerk, ['customers.read', 'customers.create'], ['all' => false, 'area_ids' => [$area], 'pop_ids' => [$pop]]);
        $this->identitySignIn($clerk);
        $path = "/api/v1/organizations/$org/access-scopes";
        $this->getJson($path.'?kind=area')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $area);
        $this->getJson($path.'?kind=pop')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $pop);
        $this->getJson($path.'?q=not-present')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson($path.'?page=0')->assertUnprocessable();
        $this->postJson($path, ['kind' => 'area', 'name' => 'Not authorized'])->assertForbidden();
    }

    public function test_missing_scope_metadata_cannot_delegate_or_create_resources(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $area = $this->areaFixture($org);
        $delegate = $this->identityUser();
        [$membership, $role] = $this->memberFixture($org, $delegate,
            ['roles.read', 'roles.manage', 'members.read', 'members.manage', 'customers.read', 'customers.manage']);
        $target = $this->identityUser();
        DB::table('organization_memberships')->where('id', $membership)->update(['access_scope' => '{}']);
        $deny = MembershipScope::of(DB::table('organization_memberships')->where('id', $membership)->first());
        $narrow = ['all' => false, 'area_ids' => [$area], 'pop_ids' => [], 'nas_ids' => [], 'assignee_ids' => []];
        $this->assertFalse(MembershipScope::contains($deny, $narrow));
        $this->identitySignIn($delegate);
        $base = "/api/v1/organizations/$org";
        $this->getJson("$base/members")->assertForbidden();
        $this->postJson("$base/roles", ['name' => 'Denied missing scope', 'permissions' => ['customers.read']])->assertForbidden();
        $this->postJson("$base/members", ['user_id' => $target->id, 'role_ids' => [$role], 'access_scope' => $narrow])->assertForbidden();
        $this->postJson("$base/customers", ['name' => 'Denied missing scope', 'segment' => 'residential', 'phone' => null, 'email' => null,
            'initial_location' => ['label' => 'Synthetic site', 'address' => 'Synthetic road', 'area_scope_id' => $area]])->assertForbidden();
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $org, 'user_id' => $target->id]);
        $this->assertDatabaseMissing('customer_accounts', ['organization_id' => $org, 'name' => 'Denied missing scope']);
        $this->assertDatabaseMissing('organization_roles', ['organization_id' => $org, 'name' => 'Denied missing scope']);
    }

    public function test_multiple_role_actions_keep_one_membership_scope_for_reads_and_writes(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $a = $this->areaFixture($org);
        $b = $this->areaFixture($org);
        [$owned] = $this->customerFixture($org, $a);
        [$other] = $this->customerFixture($org, $b);
        $staff = $this->identityUser();
        [$membership, $readRole] = $this->memberFixture($org, $staff, ['customers.read'], ['all' => false, 'area_ids' => [$a]]);
        $base = "/api/v1/organizations/$org";
        $editRole = $this->postJson("$base/roles", ['name' => 'Scoped editing action', 'permissions' => ['customers.edit']])->assertCreated()->json('data.id');
        $this->putJson("$base/members/$membership/roles", ['role_ids' => [$readRole, $editRole], 'expected_version' => 1])->assertOk();
        $this->identitySignIn($staff);
        $this->getJson("$base/customers")->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $owned);
        $this->getJson("$base/customers/$other")->assertNotFound();
        $input = ['name' => 'Scoped update', 'segment' => 'residential', 'phone' => null, 'email' => null, 'expected_version' => 1];
        $this->patchJson("$base/customers/$other", $input)->assertNotFound();
        $this->patchJson("$base/customers/$owned", $input)->assertOk()->assertJsonPath('data.name', 'Scoped update');
        $this->assertDatabaseHas('customer_accounts', ['id' => $other, 'name' => 'Synthetic customer', 'version' => 1]);
    }

    public function test_assignment_selector_and_update_obey_assignee_scope_and_version(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, $location, $sub] = $this->serviceFixture($org);
        $first = $this->identityUser();
        $second = $this->identityUser();
        $this->memberFixture($org, $first, []);
        $this->memberFixture($org, $second, []);
        $delegate = $this->identityUser();
        $this->memberFixture($org, $delegate, ['subscriptions.assign'], ['all' => false, 'assignee_ids' => [$first->id, $second->id]]);
        DB::table('subscriptions')->where('id', $sub)->update(['assigned_user_id' => $first->id]);
        $this->identitySignIn($delegate);
        $path = "/api/v1/organizations/$org/subscriptions/$sub";
        $options = $this->getJson($path.'/assignment-options')->assertOk()->assertJsonCount(2, 'data.data')->json('data.data');
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($options, 'user_id'));
        $input = ['assigned_user_id' => $second->id, 'expected_version' => 1, 'reason' => 'Verified service handoff'];
        $this->putJson($path.'/assignment', [...$input, 'assigned_user_id' => $owner->id])->assertForbidden();
        $this->putJson($path.'/assignment', [...$input, 'assigned_user_id' => null])->assertForbidden();
        $this->putJson($path.'/assignment', $input)->assertOk()->assertJsonPath('data.assignment_version', 2);
        $this->putJson($path.'/assignment', $input)->assertConflict();
        $this->assertDatabaseHas('subscriptions', ['id' => $sub, 'assigned_user_id' => $second->id]);
    }
}
