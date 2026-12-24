<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class IdentityAssist
{
    public const PURPOSES = ['verify-phone', 'reset-password'];

    public static function issue(string $userId, string $purpose, string $case): string
    {
        return DB::transaction(function () use ($userId, $purpose, $case): string {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            if (! in_array($purpose, self::PURPOSES, true)
                || ($purpose === 'verify-phone' && $user->phone_verified_at !== null)
                || ($purpose === 'reset-password' && $user->phone_verified_at === null)) {
                throw ValidationException::withMessages(['purpose' => 'Assistance is not available for this account state.']);
            }

            $code = bin2hex(random_bytes(24));
            DB::table('identity_assists')->updateOrInsert(
                ['user_id' => $user->id, 'purpose' => $purpose],
                [
                    'token_hash' => hash('sha256', $code),
                    'auth_version' => $user->auth_version,
                    'expires_at' => now()->addMinutes(15),
                ],
            );
            Audit::record('identity.assist_issued', null, subjectId: $user->id, details: [
                'purpose' => $purpose, 'case' => $case, 'source' => 'operator_console',
            ]);

            return $code;
        });
    }

    // The caller holds the user row lock. No credential or code is written to audit.
    public static function consume(User $user, string $purpose, string $code): void
    {
        $row = DB::table('identity_assists')->where('user_id', $user->id)
            ->where('purpose', $purpose)->lockForUpdate()->first();
        if (! $row || (int) $row->auth_version !== $user->auth_version
            || now()->greaterThanOrEqualTo($row->expires_at)
            || ! hash_equals($row->token_hash, hash('sha256', $code))) {
            self::invalid();
        }

        DB::table('identity_assists')->where('user_id', $user->id)->where('purpose', $purpose)->delete();
    }

    public static function invalid(): never
    {
        throw ValidationException::withMessages(['code' => 'Kode bantuan tidak valid atau sudah kedaluwarsa.']);
    }
}
