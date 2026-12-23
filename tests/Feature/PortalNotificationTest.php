<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class PortalNotificationTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_portal_inbox_lists_own_notifications_and_marks_read(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, , $subscription] = $this->serviceFixture($org);
        $portal = $this->identityUser();
        $binding = $this->bind($org, $customer, $portal->id);

        $byCustomer = $this->postJson("/api/v1/organizations/$org/notifications", [
            'event' => 'payment.verified', 'dedup_key' => (string) Str::uuid(),
            'customer_account_id' => $customer, 'title' => 'Payment received', 'body' => 'Invoice paid',
        ])->assertCreated()->json('data.id');
        $bySubscription = $this->postJson("/api/v1/organizations/$org/notifications", [
            'event' => 'invoice.issued', 'dedup_key' => (string) Str::uuid(),
            'subscription_id' => $subscription, 'title' => 'Invoice issued', 'body' => 'New invoice',
        ])->assertCreated()->json('data.id');

        $this->identitySignIn($portal);
        $this->getJson("/api/v1/me/portal/$binding/notifications")->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson("/api/v1/me/portal/$binding/notifications?unread=1")->assertOk()->assertJsonPath('data.total', 2);

        $this->postJson("/api/v1/me/portal/$binding/notifications/$byCustomer/read")->assertOk()
            ->assertJsonPath('data.id', $byCustomer);
        $this->assertNotNull(DB::table('notifications')->where('id', $byCustomer)->value('read_at'));
        $this->postJson("/api/v1/me/portal/$binding/notifications/$byCustomer/read")->assertOk();
        $this->getJson("/api/v1/me/portal/$binding/notifications?unread=1")->assertOk()->assertJsonPath('data.total', 1);
        $this->postJson("/api/v1/me/portal/$binding/notifications/$bySubscription/read")->assertOk();
        $this->getJson("/api/v1/me/portal/$binding/notifications?unread=1")->assertOk()->assertJsonPath('data.total', 0);

        $this->identitySignIn($owner);
        [$otherCustomer] = $this->serviceFixture($org);
        $otherNotification = $this->postJson("/api/v1/organizations/$org/notifications", [
            'event' => 'payment.verified', 'dedup_key' => (string) Str::uuid(),
            'customer_account_id' => $otherCustomer, 'title' => 'Other', 'body' => 'Other customer',
        ])->assertCreated()->json('data.id');

        $this->identitySignIn($portal);
        $this->getJson("/api/v1/me/portal/$binding/notifications")->assertOk()->assertJsonPath('data.total', 2);
        $this->postJson("/api/v1/me/portal/$binding/notifications/$otherNotification/read")->assertNotFound();

        $this->identitySignIn($owner);
        $otherPortal = $this->identityUser();
        $otherBinding = $this->bind($org, $otherCustomer, $otherPortal->id);
        $this->identitySignIn($otherPortal);
        $this->getJson("/api/v1/me/portal/$otherBinding/notifications")->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $otherNotification);
        Http::assertNothingSent();
    }

    private function bind(int $org, string $customer, string $user): string
    {
        return $this->postJson("/api/v1/organizations/$org/customers/$customer/portal-bindings", [
            'request_id' => (string) Str::uuid(), 'user_id' => $user, 'expected_customer_version' => 1,
            'verification_reference' => 'case-'.Str::uuid(), 'identity_and_ownership_verified' => true,
        ])->assertCreated()->json('data.id');
    }
}
