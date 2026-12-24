<?php

namespace Tests\Feature;

use App\Domain\Identity\AccountRecovery;
use App\Domain\Identity\Totp;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class AccountRecoveryTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_offline_recovery_revokes_sessions_and_resets_lost_factors_once(): void
    {
        $user = $this->identityUser();
        $user->forceFill(['mfa_secret' => Totp::secret(), 'mfa_recovery_hashes' => Totp::hashes(['SYNTHETIC-CODE'])])->save();
        DB::table('sessions')->insert(['id' => 'synthetic-old-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $code = AccountRecovery::issue($user->id, 'recovery-case-synthetic', $user->phone);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertSame(2, $user->fresh()->auth_version);
        $this->assertNotNull($user->fresh()->mfa_secret);
        $data = ['user_id' => $user->id, 'code' => $code, 'password' => 'new-synthetic-password', 'password_confirmation' => 'new-synthetic-password'];
        $this->postJson('/api/v1/auth/recover-account', $data)->assertOk();
        $this->assertSame(3, $user->fresh()->auth_version);
        $this->assertNull($user->fresh()->mfa_secret);
        $this->assertNull($user->fresh()->mfa_recovery_hashes);
        $this->assertTrue(Hash::check('new-synthetic-password', $user->fresh()->password));
        $this->assertGuest();
        $this->postJson('/api/v1/auth/recover-account', $data)->assertUnprocessable();
        $this->assertSame(1, DB::table('audit_events')->where('event', 'identity.account_recovered')->count());
        $this->assertFalse(str_contains(DB::table('audit_events')->pluck('details')->implode(''), $code));
    }

    public function test_recovery_expiry_and_contested_phone_fail_without_changing_credentials(): void
    {
        $user = $this->identityUser();
        $other = $this->identityUser();
        $before = $user->password;
        $code = AccountRecovery::issue($user->id, 'expiry-case', $user->phone);
        DB::table('identity_assists')->where('user_id', $user->id)->update(['expires_at' => now()->subSecond()]);
        $this->postJson('/api/v1/auth/recover-account', ['user_id' => $user->id, 'code' => $code,
            'password' => 'new-synthetic-password', 'password_confirmation' => 'new-synthetic-password'])->assertUnprocessable();
        $this->assertSame($before, $user->fresh()->password);
        try {
            AccountRecovery::issue($user->id, 'contested-case', $other->phone);
            $this->fail('Contested phone was reassigned.');
        } catch (ValidationException) {
            $this->assertSame($other->phone, $other->fresh()->phone);
        }
    }

    public function test_tenant_owner_has_no_global_recovery_authority_and_online_owner_recovery_is_denied(): void
    {
        $owner = $this->identityUser();
        $this->identityOrg($owner);
        $owner->forceFill(['mfa_secret' => Totp::secret()])->save();
        $target = $this->identityUser();
        $this->identitySignIn($owner);
        $this->postJson('/api/v1/identity-recovery/assist', ['user_id' => $target->id, 'phone' => $target->phone,
            'case_reference' => 'case-denied', 'identity_and_phone_verified' => true, 'current_password' => 'synthetic-test-password', 'code' => '000000'])->assertForbidden();
        $operator = $this->identityUser();
        DB::table('identity_recovery_operators')->insert(['user_id' => $operator->id, 'case_reference' => 'grant-synthetic', 'granted_at' => now()]);
        try {
            AccountRecovery::issue($owner->id, 'cannot-reset-owner-online', $owner->phone, $operator);
            $this->fail('Online global operator reset an owner.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(1, $owner->fresh()->auth_version);
        $this->assertDatabaseCount('identity_assists', 0);
    }

    public function test_owner_recovery_requires_explicit_offline_authority_and_does_not_disable_mfa_policy(): void
    {
        $owner = $this->identityUser();
        $org = $this->identityOrg($owner);
        $owner->forceFill(['mfa_secret' => Totp::secret()])->save();
        DB::table('organizations')->where('id', $org)->update(['mfa_required' => true]);
        try {
            AccountRecovery::issue($owner->id, 'owner-case', $owner->phone);
            $this->fail('Owner recovered without offline authorization.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $code = AccountRecovery::issue($owner->id, 'owner-offline-case', $owner->phone, offlineOwner: true);
        $this->postJson('/api/v1/auth/recover-account', ['user_id' => $owner->id, 'code' => $code,
            'password' => 'new-synthetic-password', 'password_confirmation' => 'new-synthetic-password'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone' => $owner->phone, 'password' => 'new-synthetic-password'])->assertOk()->assertJsonPath('data.mfa_required', true);
        $this->getJson("/api/v1/organizations/$org")->assertForbidden();
        $this->postJson('/api/v1/me/mfa/enroll', ['current_password' => 'new-synthetic-password'])->assertOk();
        $this->assertDatabaseHas('organizations', ['id' => $org, 'mfa_required' => true]);
    }

    public function test_explicit_global_operator_must_reauthenticate_and_delivers_single_use_recovery(): void
    {
        $operator = $this->identityUser();
        $operator->forceFill(['mfa_secret' => Totp::secret()])->save();
        DB::table('identity_recovery_operators')->insert(['user_id' => $operator->id, 'case_reference' => 'grant-synthetic', 'granted_at' => now()]);
        $target = $this->identityUser();
        $target->forceFill(['mfa_secret' => Totp::secret()])->save();
        $this->identitySignIn($operator);
        $input = ['user_id' => $target->id, 'phone' => $target->phone, 'case_reference' => 'reviewed-synthetic-case',
            'identity_and_phone_verified' => true, 'current_password' => 'synthetic-test-password',
            'code' => Totp::codeAt($operator->mfa_secret, intdiv(now()->timestamp, 30))];
        $this->postJson('/api/v1/identity-recovery/assist', [...$input, 'current_password' => 'incorrect'])->assertUnprocessable();
        $this->assertSame(1, $target->fresh()->auth_version);
        $recovery = $this->postJson('/api/v1/identity-recovery/assist', $input)->assertCreated()->json('data.one_time_code');
        $this->postJson('/api/v1/identity-recovery/assist', $input)->assertUnprocessable();
        Auth::logout();
        $this->flushSession();
        $this->postJson('/api/v1/auth/recover-account', ['user_id' => $target->id, 'code' => $recovery,
            'password' => 'new-synthetic-password', 'password_confirmation' => 'new-synthetic-password'])->assertOk();
        $this->assertNull($target->fresh()->mfa_secret);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $operator->id, 'subject_id' => $target->id, 'event' => 'identity.account_recovery_issued']);
    }
}
