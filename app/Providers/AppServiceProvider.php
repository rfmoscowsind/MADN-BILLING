<?php

namespace App\Providers;

use App\Domain\Identity\Registration;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('auth-factor', function (Request $request): array {
            $pending = $request->session()->get('mfa_pending.user');
            $identity = $request->user()?->id ?? $pending ?? Registration::normalizePhone($request->input('phone'));
            $key = is_string($identity) ? hash('sha256', $identity) : 'unknown';

            return [
                Limit::perMinute(20)->by('factor-ip:'.$request->ip()),
                Limit::perMinute(8)->by('factor-identity:'.$key),
            ];
        });

        RateLimiter::for('network-credential', fn (Request $request) => Limit::perMinute(5)->by('network-credential:'.$request->user()->id));

        RateLimiter::for('auth-login', function (Request $request): array {
            $phone = Registration::normalizePhone($request->input('phone'));
            $identity = is_string($phone) ? hash('sha256', $phone) : 'invalid';

            return [
                Limit::perMinute(10)->by('login-ip:'.$request->ip()),
                Limit::perMinute(5)->by('login-identity:'.$request->ip().':'.$identity),
            ];
        });
    }
}
