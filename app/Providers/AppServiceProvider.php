<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $resolveKey = function (Request $request, string $prefix): string {
            $user = $request->user();

            if ($user !== null && $user->getAuthIdentifier() !== null) {
                return $prefix.':user:'.$user->getAuthIdentifier();
            }

            $bearer = $request->bearerToken();

            if (is_string($bearer) && $bearer !== '') {
                return $prefix.':token:'.substr(hash('sha256', $bearer), 0, 40);
            }

            return $prefix.':ip:'.$request->ip();
        };

        $loginLimiter = function (Request $request) use ($resolveKey) {
            $phone = strtolower((string) $request->input('phone'));
            $fingerprint = (string) $request->input('device_fingerprint');

            return [
                Limit::perMinute(max(1, (int) config('rate_limits.login_per_minute', 10)))
                    ->by($resolveKey($request, 'login')),
                Limit::perMinute(max(1, (int) config('rate_limits.login_device_per_minute', 5)))
                    ->by('device:'.sha1($phone.'|'.$fingerprint)),
            ];
        };

        RateLimiter::for('api/login', $loginLimiter);
        RateLimiter::for('login', $loginLimiter);

        RateLimiter::for('api/products', function (Request $request) use ($resolveKey) {
            return Limit::perMinute(max(1, (int) config('rate_limits.products_per_minute', 60)))
                ->by($resolveKey($request, 'products'));
        });

        RateLimiter::for('api/search', function (Request $request) use ($resolveKey) {
            return Limit::perMinute(max(1, (int) config('rate_limits.search_per_minute', 30)))
                ->by($resolveKey($request, 'search'));
        });
    }
}
