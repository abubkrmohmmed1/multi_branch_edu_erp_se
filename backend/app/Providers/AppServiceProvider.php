<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Fly terminates TLS before forwarding the request to the HTTP container.
        if ($this->app->environment('production') && parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https') {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // Distinct rate limiter prefixes prevent cross-route ThrottleRequests signature collisions.
        RateLimiter::for('auth-login', function (Request $request) {
            return Limit::perMinute(10)->by('login|' . $request->ip());
        });

        RateLimiter::for('api-user', function (Request $request) {
            $erpUser = $request->attributes->get('erp_user');
            $key = $erpUser ? ('user|' . $erpUser['id']) : ('ip|' . $request->ip());
            return Limit::perMinute(120)->by('api|' . $key);
        });

        // Strict per-user AI rate limiters to prevent EDoS wallet/quota exhaustion.
        RateLimiter::for('ai-user', function (Request $request) {
            $erpUser = $request->attributes->get('erp_user');
            $key = $erpUser ? ('user|' . $erpUser['id']) : ('ip|' . $request->ip());

            return [
                Limit::perMinute(6)->by('ai-min|' . $key),
                Limit::perHour(30)->by('ai-hr|' . $key),
            ];
        });
    }
}
