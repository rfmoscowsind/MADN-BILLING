<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class IdentitySessionValid
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($request->session()->get('auth_version') !== $user->auth_version
            || ($user->mfa_secret !== null && $request->session()->get('mfa_authenticated') !== true)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(401);
        }

        return $next($request);
    }
}
