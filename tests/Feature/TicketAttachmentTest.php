<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class TicketAttachmentTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_upload_list_and_scoped_private_download(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer] = $this->customerFixture($org);
        $base = "/api/v1/organizations/$org";
        $ticket = $this->postJson("$base/tickets", ['customer_account_id' => $customer, 'subject' => 'Lampiran', 'priority' => 'normal'])
            ->assertCreated()->json('data.id');
        $bytes = "\x89PNG\r\n\x1a\n".Str::random(64);
        $row = $this->post("$base/tickets/$ticket/attachments", [
            'file' => UploadedFile::fake()->createWithContent('bukti.png', $bytes),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.filename', 'bukti.png')
            ->assertJsonPath('data.content_type', 'image/png')
            ->assertJsonPath('data.visibility', 'customer')
            ->assertJsonPath('data.byte_size', strlen($bytes))
            ->assertJsonPath('data.sha256', hash('sha256', $bytes))
            ->json('data');

        $this->getJson("$base/tickets/$ticket/attachments")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $row['id']);
        $download = $this->get("$base/ticket-attachments/{$row['id']}");
        $download->assertOk();
        $this->assertSame($bytes, $download->getContent());
        $this->assertSame('image/png', $download->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="bukti.png"', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        $this->assertSame('no-store, private', $download->headers->get('Cache-Control'));
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org, 'event' => 'helpdesk.attachment_stored', 'subject_id' => $row['id']]);

        // File content must match the declared extension.
        $this->post("$base/tickets/$ticket/attachments", [
            'file' => UploadedFile::fake()->createWithContent('palsu.txt', "\x00\x01binary"),
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("$base/tickets/$ticket/attachments", [
            'file' => UploadedFile::fake()->createWithContent('shell.exe', 'MZ'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->postJson("$base/tickets/$ticket/attachments", ['visibility' => 'customer'])->assertStatus(422);

        // Another organization cannot reach the ticket or the attachment.
        $other = $this->identityUser();
        $this->identityOrg($other);
        $this->identitySignIn($other);
        $this->get("$base/ticket-attachments/{$row['id']}")->assertNotFound();
        $this->getJson("$base/tickets/$ticket/attachments")->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_internal_attachments_require_internal_permission_and_scope_is_enforced(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer] = $this->customerFixture($org);
        $base = "/api/v1/organizations/$org";
        $ticket = $this->postJson("$base/tickets", ['customer_account_id' => $customer, 'subject' => 'Internal', 'priority' => 'normal'])
            ->assertCreated()->json('data.id');
        $png = "\x89PNG\r\n\x1a\n".Str::random(32);
        $internal = $this->post("$base/tickets/$ticket/attachments", [
            'visibility' => 'internal', 'file' => UploadedFile::fake()->createWithContent('catatan.png', $png),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.visibility', 'internal')->json('data.id');

        $reader = $this->identityUser();
        $this->identitySignIn($owner);
        $this->memberFixture($org, $reader, ['helpdesk.read']);
        $this->identitySignIn($reader);
        $this->getJson("$base/tickets/$ticket/attachments")->assertOk()->assertJsonCount(0, 'data');
        $this->get("$base/ticket-attachments/$internal")->assertNotFound();
        $this->post("$base/tickets/$ticket/attachments", [
            'file' => UploadedFile::fake()->createWithContent('balas.png', $png),
        ], ['Accept' => 'application/json'])->assertForbidden();

        $replier = $this->identityUser();
        $this->identitySignIn($owner);
        $this->memberFixture($org, $replier, ['helpdesk.read', 'helpdesk.reply']);
        $this->identitySignIn($replier);
        $visible = $this->post("$base/tickets/$ticket/attachments", [
            'file' => UploadedFile::fake()->createWithContent('balasan.png', $png),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->get("$base/ticket-attachments/$visible")->assertOk();
        $this->get("$base/ticket-attachments/$internal")->assertNotFound();
        $this->post("$base/tickets/$ticket/attachments", [
            'visibility' => 'internal', 'file' => UploadedFile::fake()->createWithContent('catatan2.png', $png),
        ], ['Accept' => 'application/json'])->assertForbidden();

        $staff = $this->identityUser();
        $this->identitySignIn($owner);
        $this->memberFixture($org, $staff, ['helpdesk.read', 'helpdesk.manage', 'helpdesk.internal']);
        $this->identitySignIn($staff);
        $this->getJson("$base/tickets/$ticket/attachments")->assertOk()->assertJsonCount(2, 'data');
        $this->get("$base/ticket-attachments/$internal")->assertOk();
        Http::assertNothingSent();
    }
}
