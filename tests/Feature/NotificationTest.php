<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class NotificationTest extends TestCase
{
    use DatabaseTransactions;
    use IdentityCustomerFixtures;

    public function test_safe_template_preview_dedup_delivery_failure_and_no_http(): void
    {
        Http::fake();
        $owner = $this->identityUser(); $org = $this->identityOrg($owner); $this->identitySignIn($owner);
        [$customer] = $this->customerFixture($org); $base = "/api/v1/organizations/$org";
        $this->putJson("$base/notification-templates/invoice.issued/in_app", ['subject' => 'Invoice {{invoice_number}}', 'body' => 'Halo {{customer_name}} amount {{amount}} due {{due_date}}', 'enabled' => true])->assertCreated();
        $this->putJson("$base/notification-templates/invoice.issued/email", ['subject' => 'Invoice {{invoice_number}}', 'body' => 'Email not sent', 'enabled' => true])->assertCreated();
        $this->putJson("$base/notification-templates/bad.event/email", ['subject' => '{{php_exec}}', 'body' => 'Nope', 'enabled' => true])->assertUnprocessable();
        $this->postJson("$base/notifications/preview", ['subject' => 'Hi {{customer_name}}', 'body' => 'Invoice {{invoice_number}}', 'values' => ['customer_name' => 'Synthetic', 'invoice_number' => 'INV-1']])
            ->assertOk()->assertJsonPath('data.subject', 'Hi Synthetic')->assertJsonPath('data.body', 'Invoice INV-1');
        $this->postJson("$base/notifications/preview", ['subject' => '{{amount}}', 'body' => 'x', 'values' => ['amount' => 1000.5]])->assertUnprocessable();
        $this->postJson("$base/notifications/preview", ['subject' => '{{php_exec}}', 'body' => 'x'])->assertUnprocessable();
        $dedup = 'test-'.Str::uuid();
        $payload = ['event' => 'invoice.issued', 'dedup_key' => $dedup, 'customer_account_id' => $customer, 'values' => ['invoice_number' => 'INV-1', 'customer_name' => 'Synthetic', 'amount' => 1000, 'due_date' => '2027-01-01']];
        $id = $this->postJson("$base/notifications", $payload)->assertCreated()->assertJsonPath('data.title', 'Invoice INV-1')->json('data.id');
        $this->postJson("$base/notifications", $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson("$base/notifications")->assertOk()->assertJsonFragment(['id' => $id]);
        $this->getJson("$base/notifications/$id/deliveries")->assertOk()->assertJsonFragment(['channel' => 'in_app', 'state' => 'sent'])->assertJsonFragment(['channel' => 'email', 'state' => 'skipped', 'last_error' => 'channel not configured']);
        $this->postJson("$base/notifications/$id/read", [])->assertOk()->assertJsonPath('data.read_at', fn ($value) => $value !== null);
        $this->assertDatabaseHas('notifications', ['id' => $id]);
        $this->putJson("$base/notification-templates/delivery.failure/email", ['subject' => 'Email', 'body' => 'not actually sent', 'enabled' => true])->assertCreated();
        \Illuminate\Support\Facades\DB::statement("ALTER TABLE notification_deliveries ADD CONSTRAINT notification_delivery_test_failure CHECK (channel <> 'email') NOT VALID");
        $failedDelivery = $this->postJson("$base/notifications", ['event' => 'delivery.failure', 'dedup_key' => 'failure-'.Str::uuid(), 'customer_account_id' => $customer, 'title' => 'Still in inbox', 'body' => 'delivery is best effort'])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('notifications', ['id' => $failedDelivery, 'title' => 'Still in inbox']);
        Http::assertNothingSent();
    }

    public function test_cross_organization_and_missing_permission_are_denied(): void
    {
        $owner = $this->identityUser(); $other = $this->identityUser(); $reader = $this->identityUser();
        $org = $this->identityOrg($owner); $otherOrg = $this->identityOrg($other); $this->identitySignIn($owner);
        [$customer] = $this->customerFixture($org); $base = "/api/v1/organizations/$org";
        $id = $this->postJson("$base/notifications", ['event' => 'test.event', 'dedup_key' => 'cross-'.Str::uuid(), 'customer_account_id' => $customer, 'title' => 'Synthetic', 'body' => 'Body'])->assertCreated()->json('data.id');
        $this->getJson("/api/v1/organizations/$otherOrg/notifications/$id/deliveries")->assertNotFound();
        $this->memberFixture($org, $reader, ['notifications.read']); $this->identitySignIn($reader);
        $this->postJson("$base/notifications", ['event' => 'test.event', 'dedup_key' => 'no-'.Str::uuid(), 'customer_account_id' => $customer, 'title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->getJson("$base/notifications")->assertOk();
    }

    public function test_contract_capture_reads_notification_templates(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        $base = "/api/v1/organizations/$org";
        $this->putJson("$base/notification-templates/coverage.event/in_app", [
            'subject' => 'Synthetic {{invoice_number}}', 'body' => 'Coverage template', 'enabled' => true,
        ])->assertCreated();
        $this->getJson("$base/notification-templates")->assertOk()
            ->assertJsonFragment(['event' => 'coverage.event', 'channel' => 'in_app']);
        Http::assertNothingSent();
    }

}
