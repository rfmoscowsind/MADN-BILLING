<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class PortalTicketDnsTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_portal_ticket_chat_hides_internal_notes_and_resyncs_after_cursor(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, , $subscription] = $this->serviceFixture($org);
        $portal = $this->identityUser();
        $binding = $this->bind($org, $customer, $portal->id);

        $ticket = $this->postJson("/api/v1/organizations/$org/tickets", [
            'customer_account_id' => $customer, 'subscription_id' => $subscription,
            'subject' => 'Synthetic portal ticket', 'priority' => 'high',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/messages", ['kind' => 'internal_note', 'body' => 'Staff only note'])->assertCreated();
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/messages", ['kind' => 'reply', 'body' => 'Staff reply'])->assertCreated();

        $this->identitySignIn($portal);
        $this->getJson("/api/v1/me/portal/$binding/tickets")->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $ticket);
        $detail = $this->getJson("/api/v1/me/portal/$binding/tickets/$ticket")->assertOk()->json('data');
        $this->assertCount(1, $detail['messages']);
        $this->assertSame('reply', $detail['messages'][0]['kind']);
        $this->assertStringNotContainsString('Staff only note', json_encode($detail, JSON_THROW_ON_ERROR));
        $cursor = $detail['messages'][0]['created_at'];

        $this->postJson("/api/v1/me/portal/$binding/tickets/$ticket/messages", ['kind' => 'internal_note', 'body' => 'nope'])->assertUnprocessable();
        $this->travel(1)->seconds();
        $this->postJson("/api/v1/me/portal/$binding/tickets/$ticket/messages", ['body' => 'Customer follow up'])->assertCreated()
            ->assertJsonPath('data.kind', 'customer');
        $resynced = $this->getJson("/api/v1/me/portal/$binding/tickets/$ticket?after=".urlencode($cursor))->assertOk()->json('data.messages');
        $this->assertCount(1, $resynced);
        $this->assertSame('Customer follow up', $resynced[0]['body']);

        $created = $this->postJson("/api/v1/me/portal/$binding/tickets", [
            'subject' => 'Customer opened', 'priority' => 'normal', 'subscription_id' => $subscription, 'body' => 'Please help',
        ])->assertCreated()->json('data');
        $this->assertSame('open', $created['state']);
        $this->assertSame($customer, $created['customer_account_id']);
        $this->assertDatabaseHas('ticket_messages', ['ticket_id' => $created['id'], 'kind' => 'customer', 'body' => 'Please help']);

        DB::table('support_tickets')->where('organization_id', $org)->where('id', $created['id'])->update(['state' => 'closed', 'resolved_at' => now()]);
        $this->postJson("/api/v1/me/portal/$binding/tickets/{$created['id']}/messages", ['body' => 'Reopening'])->assertCreated();
        $this->assertSame('open', DB::table('support_tickets')->where('id', $created['id'])->value('state'));
        $this->assertDatabaseHas('ticket_state_history', ['ticket_id' => $created['id'], 'from_state' => 'closed', 'to_state' => 'open']);

        $this->identitySignIn($owner);
        [$otherCustomer, , $otherSubscription] = $this->serviceFixture($org);
        $otherPortal = $this->identityUser();
        $otherBinding = $this->bind($org, $otherCustomer, $otherPortal->id);
        $otherTicket = $this->postJson("/api/v1/organizations/$org/tickets", [
            'customer_account_id' => $otherCustomer, 'subscription_id' => $otherSubscription,
            'subject' => 'Other customer ticket', 'priority' => 'low',
        ])->assertCreated()->json('data.id');

        $this->identitySignIn($portal);
        $this->getJson("/api/v1/me/portal/$binding/tickets/$otherTicket")->assertNotFound();
        $this->postJson("/api/v1/me/portal/$binding/tickets/$otherTicket/messages", ['body' => 'intrude'])->assertNotFound();
        $this->identitySignIn($otherPortal);
        $this->getJson("/api/v1/me/portal/$otherBinding/tickets")->assertOk()->assertJsonPath('data.total', 1);
        Http::assertNothingSent();
    }

    public function test_portal_dns_selection_versions_profile_without_network_or_reconnect(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer, , $subscription] = $this->serviceFixture($org);
        $portal = $this->identityUser();
        $binding = $this->bind($org, $customer, $portal->id);

        $this->identitySignIn($portal);
        $base = "/api/v1/me/portal/$binding/services/$subscription/dns-profile";
        $this->getJson($base)->assertOk()->assertJsonPath('data', null)->assertJsonPath('meta.reason', 'not_configured');
        $this->putJson($base, ['mode' => 'adblock'])->assertCreated()
            ->assertJsonPath('data.mode', 'adblock')->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.sync_state', 'pending')->assertJsonPath('data.reason', 'no_resolver');

        $this->identitySignIn($owner);
        $this->postJson("/api/v1/organizations/$org/dns/resolvers", ['name' => 'primary', 'endpoint' => 'resolver-a.example.test:53', 'role' => 'primary', 'enabled' => true])->assertCreated();
        $this->postJson("/api/v1/organizations/$org/dns/resolvers", ['name' => 'secondary', 'endpoint' => 'resolver-b.example.test:53', 'role' => 'secondary', 'enabled' => true])->assertCreated();

        $this->identitySignIn($portal);
        $this->getJson($base)->assertOk()->assertJsonPath('data.mode', 'adblock')
            ->assertJsonPath('meta.resolvers_enabled', 2)->assertJsonPath('meta.reason', null);
        $this->putJson($base, ['mode' => 'adblock'])->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($base, ['mode' => 'security_only'])->assertOk()
            ->assertJsonPath('data.mode', 'security_only')->assertJsonPath('data.version', 2)->assertJsonPath('data.sync_state', 'pending');
        $this->putJson($base, ['mode' => 'safe_search_forced'])->assertUnprocessable();
        $profileId = DB::table('dns_profiles')->where('organization_id', $org)->where('subscription_id', $subscription)->value('id');
        $this->assertSame(2, DB::table('dns_profile_syncs')->where('dns_profile_id', $profileId)->where('version', 2)->count());
        $this->assertSame(2, DB::table('dns_profile_syncs')->where('dns_profile_id', $profileId)->where('version', 2)->where('state', 'pending')->count());

        $this->identitySignIn($owner);
        [$otherCustomer, , $otherSubscription] = $this->serviceFixture($org);
        $otherPortal = $this->identityUser();
        $otherBinding = $this->bind($org, $otherCustomer, $otherPortal->id);
        $this->identitySignIn($otherPortal);
        $this->getJson("/api/v1/me/portal/$otherBinding/services/$subscription/dns-profile")->assertNotFound();
        $this->putJson("/api/v1/me/portal/$otherBinding/services/$subscription/dns-profile", ['mode' => 'adblock'])->assertNotFound();
        $this->getJson("/api/v1/me/portal/$binding/services/$otherSubscription/dns-profile")->assertNotFound();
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
