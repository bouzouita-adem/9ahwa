<?php

namespace App\Providers;

use App\Support\ExactOriginCorsService;
use Fruitcake\Cors\CorsService;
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
        $this->app->bind(CorsService::class, ExactOriginCorsService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiters();
    }

    /**
     * Define named rate limiters for sensitive endpoints.
     *
     * Throttle keys include the authenticated user's ID so limits are
     * per-owner, not per-IP. This prevents a shared IP (e.g., NAT gateway)
     * from blocking unrelated staff, and prevents an attacker who rotates
     * IPs from bypassing the limit.
     */
    private function configureRateLimiters(): void
    {
        // Re-authentication uses the same owner's password for every target.
        RateLimiter::for('employee-password-reset', function (Request $request) {
            $key = $request->user()
                ? 'owner:' . $request->user()->id
                : 'ip:' . $request->ip();

            return Limit::perHour(5)->by($key);
        });
    }
}
