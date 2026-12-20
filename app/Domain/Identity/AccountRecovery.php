<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class AccountRecovery
{
    public static function issue(string $userId, string $case, string $phone, ?User $operator = null, bool $offlineOwner = false): string
    {
        return DB::transaction(function () use ($userId, $case, $phone, $operator, $offlineOwner): string {
            $target = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $isOwner = DB::table('organization_memberships')->where('user_id', $target->id)->where('is_owner', true)->exists();
            $privileged = $isOwner || DB::table('identity_recovery_operators')->where('user_id', $target->id)->whereNull('revoked_at')->exists();
            if ($operator !== null) {
                abort_if($privileged || $operator->id === $target->id, 403);
                abort_unless(DB::table('identity_recovery_operators')->where('user_id', $operator->id)->whereNull('revoked_at')->lockForUpdate()->exists(), 403);
            } else {
                abort_if($privileged && ! $offlineOwner, 403);
            }
            if (User::where('phone', $phone)->whereKeyNot($target->id)->exists()) {
                throw ValidationException::withMessages(['phone' => 'The verified phone is already assigned. Resolve ownership offline; do not transfer it automatically.']);
            }
            IdentitySession::invalidateAll($target);
            $code = bin2hex(random_bytes(24));
            DB::table('identity_assists')->updateOrInsert(['user_id' => $target->id, 'purpose' => 'recover-account'], [
                'token_hash' => hash('sha256', $code), 'auth_version' => $target->auth_version,
                'expires_at' => now()->addMinutes(15), 'verified_recovery_phone' => $phone,
            ]);
            Audit::record('identity.account_recovery_issued', $operator?->id, subjectId: $target->id,
                details: ['case' => $case, 'source' => $operator === null ? 'operator_console' : 'global_recovery_operator', 'owner_offline' => $isOwner]);

            return $code;
        });
    }

    public static function complete(string $userId, string $code, string $password): void
    {
        DB::transaction(function () use ($userId, $code, $password): void {
            $user = User::whereKey($userId)->lockForUpdate()->first();
            if ($user === null) {
                IdentityAssist::invalid();
            }
            $assist = DB::table('identity_assists')->where('user_id', $user->id)->where('purpose', 'recover-account')->lockForUpdate()->first();
            if (! $assist || ! is_string($assist->verified_recovery_phone)) {
                IdentityAssist::invalid();
            }
            IdentityAssist::consume($user, 'recover-account', $code);
            if (User::where('phone', $assist->verified_recovery_phone)->whereKeyNot($user->id)->exists()) {
                IdentityAssist::invalid();
            }
            $user->forceFill([
                'password' => Hash::make($password), 'phone' => $assist->verified_recovery_phone, 'phone_verified_at' => now(),
                'mfa_secret' => null, 'mfa_recovery_hashes' => null, 'mfa_last_step' => null,
            ])->save();
            IdentitySession::invalidateAll($user);
            Audit::record('identity.account_recovered', $user->id, subjectId: $user->id, details: ['mfa_reenrollment_required_by_policy' => OrganizationAccess::requiresMfa($user)]);
        });
    }
}
