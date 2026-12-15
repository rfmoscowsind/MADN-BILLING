<?php

namespace App\Domain\Identity;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class IdentitySession
{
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

    // Must be called while the user row is locked in the same transaction.
    public static function invalidateAll(User $user): void
    {
        $user->forceFill(['auth_version' => $user->auth_version + 1, 'remember_token' => null])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('identity_assists')->where('user_id', $user->id)->delete();
    }
}
