<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class NotificationDeliveryTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        Http::preventStrayRequests();
        config(['notifications.channels.email' => false, 'notifications.channels.fcm' => false, 'notifications.channels.wa' => false]);
    }

    public function test_unconfigured_channels_stay_skipped_without_network(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer] = $this->serviceFixture($org);
        $this->putJson("/api/v1/organizations/$org/notification-templates/invoice.issued/email", [
            'subject' => 'Invoice {{invoice_number}}', 'body' => 'Amount {{amount}}', 'enabled' => true,
        ])->assertCreated();
        $id = $this->postJson("/api/v1/organizations/$org/notifications", [
            'event' => 'invoice.issued', 'dedup_key' => (string) Str::uuid(), 'customer_account_id' => $customer,
            'title' => 'Invoice', 'body' => 'New invoice',
        ])->assertCreated()->json('data.id');
        $email = DB::table('notification_deliveries')->where('notification_id', $id)->where('channel', 'email')->first();
        $this->assertSame('skipped', $email->state);
        $this->assertSame('channel not configured', $email->last_error);
        Http::assertNothingSent();
    }

    public function test_configured_email_is_sent_recorded_and_retry_requires_manage(): void
    {
        config([
            'notifications.channels.email' => true,
            'notifications.endpoints.email' => 'https://mail.example.test/send',
            'notifications.tokens.email' => 'synthetic-mail-token',
        ]);
        Http::fake(['mail.example.test/*' => Http::response(['ok' => true], 200)]);
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer] = $this->serviceFixture($org);
        $this->putJson("/api/v1/organizations/$org/notification-templates/invoice.issued/email", [
            'subject' => 'Invoice {{invoice_number}}', 'body' => 'Amount {{amount}}', 'enabled' => true,
        ])->assertCreated();
        $id = $this->postJson("/api/v1/organizations/$org/notifications", [
            'event' => 'invoice.issued', 'dedup_key' => (string) Str::uuid(), 'customer_account_id' => $customer,
            'title' => 'Invoice issued', 'body' => 'Please pay',
        ])->assertCreated()->json('data.id');
        $email = DB::table('notification_deliveries')->where('notification_id', $id)->where('channel', 'email')->first();
        $this->assertSame('sent', $email->state);
        $this->assertSame(1, (int) $email->attempt_count);
        $this->assertNotNull($email->attempted_at);
        Http::assertSent(fn ($request) => $request->url() === 'https://mail.example.test/send'
            && $request->hasHeader('Authorization', 'Bearer synthetic-mail-token')
            && $request->hasHeader('Idempotency-Key', $id.':email')
            && $request['event'] === 'invoice.issued' && $request['channel'] === 'email');

        $reader = $this->identityUser();
        $this->memberFixture($org, $reader, ['notifications.read']);
        $this->identitySignIn($reader);
        $this->postJson("/api/v1/organizations/$org/notifications/$id/deliveries/{$email->id}/retry")->assertForbidden();
        $this->identitySignIn($owner);
        $this->postJson("/api/v1/organizations/$org/notifications/$id/deliveries/{$email->id}/retry")->assertOk()
            ->assertJsonPath('data.state', 'sent')->assertJsonPath('data.attempt_count', 1);

        $other = $this->identityUser();
        $otherOrg = $this->identityOrg($other);
        $this->identitySignIn($other);
        $this->postJson("/api/v1/organizations/$otherOrg/notifications/$id/deliveries/{$email->id}/retry")->assertNotFound();
    }

    public function test_provider_failure_marks_failed_keeps_inbox_and_retry_succeeds(): void
    {
        config([
            'notifications.channels.email' => true,
            'notifications.endpoints.email' => 'https://mail.example.test/send',
        ]);
        $status = 503;
        Http::fake(function () use (&$status) { return Http::response(['ok' => $status === 200], $status); });
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $this->identitySignIn($owner);
        [$customer] = $this->serviceFixture($org);
        $this->putJson("/api/v1/organizations/$org/notification-templates/payment.verified/email", [
            'subject' => 'Payment', 'body' => 'Verified', 'enabled' => true,
        ])->assertCreated();
        $id = $this->postJson("/api/v1/organizations/$org/notifications", [
            'event' => 'payment.verified', 'dedup_key' => (string) Str::uuid(), 'customer_account_id' => $customer,
            'title' => 'Payment verified', 'body' => 'Thank you',
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('notifications', ['id' => $id]);
        $email = DB::table('notification_deliveries')->where('notification_id', $id)->where('channel', 'email')->first();
        $this->assertSame('failed', $email->state);
        $this->assertSame('provider returned HTTP 503', $email->last_error);
        $this->assertStringNotContainsString('mail.example.test', (string) $email->last_error);

        $status = 200;
        $this->postJson("/api/v1/organizations/$org/notifications/$id/deliveries/{$email->id}/retry")->assertOk()
            ->assertJsonPath('data.state', 'sent')->assertJsonPath('data.attempt_count', 2)
            ->assertJsonPath('data.last_error', null);
    }
}
