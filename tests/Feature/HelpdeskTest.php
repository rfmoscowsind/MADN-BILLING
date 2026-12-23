<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class HelpdeskTest extends TestCase
{
    use DatabaseTransactions;
    use IdentityCustomerFixtures;

    public function test_ticket_sla_message_audit_transitions_and_assignment(): void
    {
        $owner = $this->identityUser(); $org = $this->identityOrg($owner); $this->identitySignIn($owner);
        [$customer, , $subscription] = $this->serviceFixture($org);
        $base = "/api/v1/organizations/$org";
        $ticket = $this->postJson("$base/tickets", ['customer_account_id' => $customer, 'subscription_id' => $subscription, 'subject' => 'Synthetic request', 'priority' => 'urgent'])
            ->assertCreated()->assertJsonPath('data.state', 'open')->json('data.id');
        $this->assertDatabaseHas('support_tickets', ['id' => $ticket, 'priority' => 'urgent']);
        $row = DB::table('support_tickets')->where('id', $ticket)->first();
        $this->assertEqualsWithDelta(3600, strtotime($row->first_response_due_at) - strtotime($row->created_at), 2);
        $this->postJson("$base/tickets/$ticket/messages", ['kind' => 'internal_note', 'body' => 'Staff only'])->assertCreated();
        $this->assertNull(DB::table('support_tickets')->where('id', $ticket)->value('first_response_at'));
        $this->postJson("$base/tickets/$ticket/messages", ['kind' => 'reply', 'body' => 'Customer reply'])->assertCreated();
        $this->assertNotNull(DB::table('support_tickets')->where('id', $ticket)->value('first_response_at'));
        $this->postJson("$base/tickets/$ticket/state", ['state' => 'resolved'])->assertConflict();
        foreach (['assigned','in_progress','waiting','resolved','closed','open'] as $state) {
            $this->postJson("$base/tickets/$ticket/state", ['state' => $state])->assertOk()->assertJsonPath('data.state', $state);
        }
        $this->getJson("$base/tickets/$ticket/history")->assertOk()->assertJsonCount(7, 'data');
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'helpdesk.state_changed', 'subject_id' => $ticket]);
        $this->getJson("$base/tickets/$ticket")->assertOk()->assertJsonCount(2, 'data.messages');
    }

    public function test_cross_organization_missing_permission_and_nonmember_assignment_are_denied(): void
    {
        $owner = $this->identityUser(); $other = $this->identityUser(); $reader = $this->identityUser();
        $org = $this->identityOrg($owner); $otherOrg = $this->identityOrg($other); $this->identitySignIn($owner);
        [$customer] = $this->customerFixture($org);
        $ticket = $this->postJson("/api/v1/organizations/$org/tickets", ['customer_account_id' => $customer, 'subject' => 'Scoped', 'priority' => 'normal'])->assertCreated()->json('data.id');
        $this->identitySignIn($other);
        [$foreignCustomer] = $this->customerFixture($otherOrg);
        $foreign = $this->postJson("/api/v1/organizations/$otherOrg/tickets", ['customer_account_id' => $foreignCustomer, 'subject' => 'Other', 'priority' => 'normal'])->assertCreated()->json('data.id');
        $this->identitySignIn($owner);
        $this->getJson("/api/v1/organizations/$org/tickets/$foreign")->assertNotFound();
        $this->memberFixture($org, $reader, ['helpdesk.read']);
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/assign", ['assigned_user_id' => $other->id])->assertUnprocessable();
        $editor = $this->identityUser();
        $this->memberFixture($org, $editor, ['helpdesk.read','helpdesk.edit']);
        $this->identitySignIn($editor);
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/state", ['state' => 'assigned'])->assertOk();
        $this->identitySignIn($reader);
        $this->identitySignIn($reader);
        $this->postJson("/api/v1/organizations/$org/tickets", ['customer_account_id' => $customer, 'subject' => 'Denied', 'priority' => 'normal'])->assertForbidden();
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/assign", ['assigned_user_id' => $other->id])->assertForbidden();
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/messages", ['kind' => 'customer', 'body' => 'read only cannot reply'])->assertForbidden();
        $staff = $this->identityUser(); $this->identitySignIn($owner);
        $this->memberFixture($org, $staff, ['helpdesk.read','helpdesk.manage']);
        $this->identitySignIn($staff);
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/assign", ['assigned_user_id' => $other->id])->assertUnprocessable();
    }

    public function test_customer_scoped_reader_never_receives_internal_notes(): void
    {
        $owner = $this->identityUser(); $reader = $this->identityUser(); $org = $this->identityOrg($owner); $this->identitySignIn($owner);
        $area = $this->areaFixture($org); [$customer] = $this->customerFixture($org, $area);
        $ticket = $this->postJson("/api/v1/organizations/$org/tickets", ['customer_account_id' => $customer, 'subject' => 'Scoped', 'priority' => 'normal'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/messages", ['kind' => 'internal_note', 'body' => 'never leak'])->assertCreated();
        $this->postJson("/api/v1/organizations/$org/tickets/$ticket/messages", ['kind' => 'reply', 'body' => 'safe reply'])->assertCreated();
        $this->memberFixture($org, $reader, ['helpdesk.read','helpdesk.reply'], ['all' => false, 'area_ids' => [$area]]);
        $this->identitySignIn($reader);
        $base = "/api/v1/organizations/$org/tickets/$ticket";
        $this->postJson("$base/messages", ['kind' => 'internal_note', 'body' => 'cannot write'])->assertForbidden();
        $this->postJson("$base/messages", ['kind' => 'customer', 'body' => 'customer follow-up'])->assertCreated();
        $this->getJson($base)->assertOk()->assertJsonCount(2, 'data.messages')->assertJsonMissing(['body' => 'never leak'])->assertJsonFragment(['body' => 'customer follow-up']);
    }

    public function test_contract_capture_reads_ticket_collection(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer] = $this->customerFixture($org);
        $base = "/api/v1/organizations/$org";
        $ticket = $this->postJson("$base/tickets", [
            'customer_account_id' => $customer, 'subject' => 'Contract coverage ticket', 'priority' => 'normal',
        ])->assertCreated()->json('data.id');
        $this->getJson("$base/tickets")->assertOk()->assertJsonFragment(['id' => $ticket]);
        Http::assertNothingSent();
    }

}
