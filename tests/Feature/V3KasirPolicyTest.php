<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class V3KasirPolicyTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    public function test_v3_cashier_can_read_but_cannot_change_compensation_or_retention_policy(): void
    {
        $this->assertSame(getenv('PR8_TEST_DATABASE') ?: 'madn_test', DB::connection()->getDatabaseName());
        $owner = $this->identityUser();
        $cashier = $this->identityUser();
        $org = $this->identityOrg($owner);
        $other = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $base = "/api/v1/organizations/$org";
        $this->memberFixture($org, $cashier, [
            'organization.read', 'customers.read', 'catalog.read', 'subscriptions.read',
            'orders.read', 'billing.read', 'payments.read', 'payments.verify',
            'network.read', 'telemetry.read',
        ], ['all' => true]);

        $policy = [
            'automatic_enabled' => false,
            'minimum_minutes' => null,
            'kind' => null,
            'value' => null,
            'detection_verified_reference' => null,
            'expected_version' => 0,
        ];
        $this->putJson("$base/settings/compensation", $policy)
            ->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson("$base/telemetry/retention", [
            'preset' => 'extended', 'expected_version' => 0, 'reason' => 'Synthetic V3 QA',
        ])->assertOk()->assertJsonPath('data.version', 1);

        $this->identitySignIn($cashier);
        $this->getJson("$base/billing/compensations")->assertOk();
        $this->getJson("$base/settings/compensation")->assertOk()->assertJsonPath('data.version', 1);
        $this->getJson("$base/telemetry/retention")->assertOk()->assertJsonPath('data.preset', 'extended');
        $this->postJson("$base/billing/compensations", [])->assertForbidden();
        $this->putJson("$base/settings/compensation", array_replace($policy, ['expected_version' => 1]))->assertForbidden();
        $this->putJson("$base/telemetry/retention", [
            'preset' => 'hemat', 'expected_version' => 1, 'reason' => 'Synthetic denied change',
        ])->assertForbidden();
        $this->getJson("$base/roles")->assertForbidden();
        $this->getJson("/api/v1/organizations/$other/settings/compensation")->assertNotFound();
        $this->getJson("/api/v1/organizations/$other/telemetry/retention")->assertNotFound();
        $this->assertDatabaseHas('compensation_policies', ['organization_id' => $org, 'version' => 1]);
        $this->assertDatabaseHas('telemetry_retention_settings', ['organization_id' => $org, 'version' => 1, 'preset' => 'extended']);
        $this->assertDatabaseCount('compensation_batches', 0);
    }
}
