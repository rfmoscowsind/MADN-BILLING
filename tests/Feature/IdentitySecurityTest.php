<?php

namespace Tests\Feature;

use App\Domain\Identity\IdentityAssist;
use App\Domain\Identity\Totp;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class IdentitySecurityTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'test-password-long';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_rfc6238_sha1_vectors_and_base32_setup_key(): void
    {
        $secret = bin2hex('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', Totp::setupKey($secret));
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $expected) {
            $this->assertSame($expected, Totp::codeAt($secret, intdiv($time, 30)));
        }
    }

    public function test_enrollment_challenge_replay_recovery_and_session_version(): void
    {
        $user = $this->user('+6286100000001');
        $this->signedIn($user);
        $this->postJson('/api/v1/me/mfa/enroll', ['current_password' => 'wrong'])->assertUnprocessable();
        $start = $this->postJson('/api/v1/me/mfa/enroll', ['current_password' => self::PASSWORD])->assertOk();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $start->json('data.setup_key'));
        $encrypted = session('mfa_enrollment.secret');
        $pending = Crypt::decryptString($encrypted);
        $this->assertNotSame($pending, $encrypted);
        $code = Totp::codeAt($pending, intdiv(now()->timestamp, 30));
        $confirmed = $this->postJson('/api/v1/me/mfa/confirm', ['code' => $code])->assertOk();
        $codes = $confirmed->json('data.recovery_codes');
        $this->assertCount(8, $codes);
        $user->refresh();
        $this->assertSame($pending, $user->mfa_secret);
        $this->assertNotSame($pending, DB::table('users')->where('id', $user->id)->value('mfa_secret'));
        $this->assertNotContains($codes[0], $user->mfa_recovery_hashes);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.mfa_enabled', true)->assertJsonMissingPath('data.mfa_secret');
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => self::PASSWORD])->assertStatus(202)->assertJsonPath('data.mfa_challenge_required', true);
        $this->assertGuest();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/mfa/verify', ['code' => $code])->assertUnprocessable();
        $this->travel(30)->seconds();
        $new = Totp::codeAt($pending, intdiv(now()->timestamp, 30));
        $this->postJson('/api/v1/auth/mfa/verify', ['code' => $new])->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => self::PASSWORD])->assertStatus(202);
        $this->postJson('/api/v1/auth/mfa/verify', ['code' => $codes[0]])->assertOk();
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => self::PASSWORD])->assertStatus(202);
        $this->postJson('/api/v1/auth/mfa/verify', ['code' => $codes[0]])->assertUnprocessable();
        $this->postJson('/api/v1/auth/mfa/verify', ['code' => $codes[1]])->assertOk();
        $this->assertCount(6, $user->fresh()->mfa_recovery_hashes);

        $this->withSession(['auth_version' => 1])->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertGuest();
        $this->travelBack();
    }

    public function test_forced_mfa_is_organization_scoped_and_owner_cannot_disable_own_factor(): void
    {
        $owner = $this->user('+6286100000002');
        $member = $this->user('+6286100000003');
        $secret = Totp::secret();
        $owner->forceFill(['mfa_secret' => $secret])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic', 'slug' => 'mfa-'.bin2hex(random_bytes(4))]);
        $other = DB::table('organizations')->insertGetId(['name' => 'Other', 'slug' => 'mfa-'.bin2hex(random_bytes(4))]);
        foreach ([[$org, $owner, true], [$org, $member, false], [$other, $member, true]] as [$id, $user, $isOwner]) {
            DB::table('organization_memberships')->insert(['organization_id' => $id, 'user_id' => $user->id, 'is_owner' => $isOwner]);
        }
        $this->signedIn($owner, true);
        $code = Totp::codeAt($secret, intdiv(now()->timestamp, 30));
        $payload = ['current_password' => self::PASSWORD, 'code' => $code, 'mfa_required' => true];
        $this->patchJson("/api/v1/organizations/$other/settings/mfa", $payload)->assertNotFound();
        $this->patchJson("/api/v1/organizations/$org/settings/mfa", $payload)->assertOk();
        $this->postJson('/api/v1/me/mfa/disable', $payload)->assertConflict();
        $this->signedIn($member);
        $this->getJson("/api/v1/organizations/$org")->assertForbidden();
        $this->getJson("/api/v1/organizations/$other")->assertOk();
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.mfa_required', true)
            ->assertJsonCount(1, 'data.organizations');
        $this->patchJson("/api/v1/organizations/$other/settings/mfa", $payload)->assertUnprocessable();
        $this->signedIn($owner->fresh(), true);
        $this->travel(30)->seconds();
        $payload['code'] = Totp::codeAt($secret, intdiv(now()->timestamp, 30));
        $payload['mfa_required'] = false;
        $this->patchJson("/api/v1/organizations/$org/settings/mfa", $payload)->assertOk();
        $this->travelBack();
    }

    public function test_manual_phone_assistance_is_one_time_and_no_unverified_membership(): void
    {
        $user = $this->user('+6286100000004', false);
        $owner = $this->user('+6286100000005');
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic', 'slug' => 'verify-'.bin2hex(random_bytes(4))]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $owner->id, 'is_owner' => true]);
        $this->signedIn($owner);
        $this->postJson("/api/v1/organizations/$org/members", ['user_id' => $user->id, 'role_ids' => []])->assertNotFound();
        $code = IdentityAssist::issue($user->id, 'verify-phone', 'QA-VERIFY');
        $this->assertNotSame($code, DB::table('identity_assists')->where('user_id', $user->id)->value('token_hash'));
        $this->signedIn($user);
        $this->postJson('/api/v1/me/mfa/enroll', ['current_password' => self::PASSWORD])->assertForbidden();
        $this->postJson('/api/v1/me/phone/verify', ['current_password' => 'wrong', 'code' => $code])->assertUnprocessable();
        $this->postJson('/api/v1/me/phone/verify', ['current_password' => self::PASSWORD, 'code' => $code])->assertOk();
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.phone_verified', true);
        $this->postJson('/api/v1/me/phone/verify', ['current_password' => self::PASSWORD, 'code' => $code])->assertConflict();
        $this->assertDatabaseMissing('identity_assists', ['user_id' => $user->id]);
        $this->signedIn($owner);
        $this->postJson("/api/v1/organizations/$org/members", ['user_id' => $user->id, 'role_ids' => []])->assertCreated();
    }

    public function test_password_reset_is_single_use_revokes_sessions_and_preserves_factor(): void
    {
        $user = $this->user('+6286100000006');
        $other = $this->user('+6286100000007');
        $secret = Totp::secret();
        $user->forceFill(['mfa_secret' => $secret])->save();
        DB::table('sessions')->insert(['id' => 'old-qa-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $old = IdentityAssist::issue($user->id, 'reset-password', 'QA-OLD');
        $code = IdentityAssist::issue($user->id, 'reset-password', 'QA-RESET');
        $payload = ['phone' => $user->phone, 'code' => $code, 'password' => 'new-test-password', 'password_confirmation' => 'new-test-password'];
        $this->postJson('/api/v1/auth/reset-password', [...$payload, 'phone' => $other->phone])->assertUnprocessable();
        $this->postJson('/api/v1/auth/reset-password', [...$payload, 'code' => $old])->assertUnprocessable();
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertOk();
        $this->assertGuest();
        $this->assertSame($secret, $user->fresh()->mfa_secret);
        $this->assertTrue(Hash::check('new-test-password', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'old-qa-session']);
        $this->assertDatabaseMissing('identity_assists', ['user_id' => $user->id]);
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => self::PASSWORD])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'new-test-password'])->assertStatus(202);
        $this->assertGuest();
    }

    public function test_expired_assistance_and_disabled_registration(): void
    {
        $user = $this->user('+6286100000008');
        $code = IdentityAssist::issue($user->id, 'reset-password', 'QA-EXPIRED');
        $this->travel(16)->minutes();
        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => $user->phone, 'code' => $code, 'password' => 'new-test-password', 'password_confirmation' => 'new-test-password',
        ])->assertUnprocessable();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
        $this->travelBack();
        config(['identity.public_registration' => false]);
        $this->postJson('/api/v1/auth/register', [])->assertForbidden();
    }

    public function test_recovery_code_replacement_and_optional_factor_disable(): void
    {
        $user = $this->user('+6286100000009');
        $codes = Totp::recoveryCodes();
        $user->forceFill(['mfa_secret' => Totp::secret(), 'mfa_recovery_hashes' => Totp::hashes($codes)])->save();
        $this->signedIn($user, true);
        $this->postJson('/api/v1/me/mfa/recovery-codes', ['current_password' => 'wrong', 'code' => $codes[0]])->assertUnprocessable();
        $new = $this->postJson('/api/v1/me/mfa/recovery-codes', [
            'current_password' => self::PASSWORD, 'code' => $codes[0],
        ])->assertOk()->json('data.recovery_codes');
        $this->assertCount(8, $new);
        $this->assertSame(Totp::hashes($new), $user->fresh()->mfa_recovery_hashes);
        $this->postJson('/api/v1/me/mfa/disable', ['current_password' => self::PASSWORD, 'code' => $codes[1]])->assertUnprocessable();
        $this->postJson('/api/v1/me/mfa/disable', ['current_password' => self::PASSWORD, 'code' => $new[0]])->assertOk();
        $this->assertNull($user->fresh()->mfa_secret);
        $this->assertNull($user->fresh()->mfa_recovery_hashes);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => self::PASSWORD])->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_pending_challenge_and_enrollment_expire(): void
    {
        $user = $this->user('+6286100000010');
        $secret = Totp::secret();
        $user->forceFill(['mfa_secret' => $secret])->save();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => self::PASSWORD])->assertStatus(202);
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/auth/mfa/verify', ['code' => Totp::codeAt($secret, intdiv(now()->timestamp, 30))])->assertUnauthorized();
        $this->assertGuest();
        $other = $this->user('+6286100000011');
        $this->signedIn($other);
        $this->postJson('/api/v1/me/mfa/enroll', ['current_password' => self::PASSWORD])->assertOk();
        $pending = Crypt::decryptString(session('mfa_enrollment.secret'));
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/me/mfa/confirm', ['code' => Totp::codeAt($pending, intdiv(now()->timestamp, 30))])->assertConflict();
        $this->assertNull($other->fresh()->mfa_secret);
        $this->travelBack();
    }

    public function test_operator_must_confirm_manual_assistance(): void
    {
        $user = $this->user('+6286100000012', false);
        $this->artisan('madn:identity-assist', [
            'user' => $user->id, 'purpose' => 'verify-phone', '--case' => 'QA-DECLINED',
        ])->expectsConfirmation('Verified account identity and phone possession out of band, and authorized this exact purpose?', 'no')
            ->assertFailed();
        $this->assertDatabaseMissing('identity_assists', ['user_id' => $user->id]);
    }

    private function signedIn(User $user, bool $mfa = false): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => $mfa]);
    }

    private function user(string $phone, bool $verified = true): User
    {
        $user = User::create(['name' => 'Synthetic', 'phone' => $phone, 'password' => Hash::make(self::PASSWORD)]);
        $user->forceFill(['phone_verified_at' => $verified ? now() : null])->save();

        return $user;
    }
}
