<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class IdentitySession
{
    /** Recheck a session after bounded external I/O using fresh account state. */
    public static function current(Request $request): User
    {
        $user = User::find($request->user()?->id);
        abort_unless($user && $request->session()->get('auth_version') === $user->auth_version
            && ! self::isRevoked($user, $request->session()->getId())
            && ($user->mfa_secret === null || $request->session()->get('mfa_authenticated') === true), 401);

        return $user;
    }

    public static function establish(Request $request, User $user, bool $mfa = false): void
    {
        Auth::login($user);
        self::rotate($request, $user, $mfa);
    }

    public static function rotate(Request $request, User $user, bool $mfa): void
    {
        Auth::setUser($user);
        $request->session()->forget(['mfa_pending', 'mfa_enrollment']);
        $request->session()->regenerate(true);
        $request->session()->put([
            'auth_version' => $user->auth_version,
            'mfa_authenticated' => $mfa,
        ]);
    }

    // The caller records this decision, deletes the session and audits in one transaction.
    public static function revoke(User $user, string $sessionId): int
    {
        DB::table('identity_session_revocations')->insertOrIgnore([
            'session_ref' => hash('sha256', $sessionId),
            'user_id' => $user->id,
            'revoked_at' => now(),
        ]);

        return DB::table('sessions')->where('id', $sessionId)->where('user_id', $user->id)->delete();
    }

    public static function isRevoked(User $user, string $sessionId): bool
    {
        return DB::table('identity_session_revocations')->where('user_id', $user->id)
            ->where('session_ref', hash('sha256', $sessionId))->exists();
    }

    // Must be called while the user row is locked in the same transaction.
    public static function invalidateAll(User $user): void
    {
        $user->forceFill(['auth_version' => $user->auth_version + 1, 'remember_token' => null])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('identity_assists')->where('user_id', $user->id)->delete();
    }
}
